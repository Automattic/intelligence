<?php
/**
 * Remote source searcher — federates search across MCP providers.
 *
 * Calls each configured provider's best search-shaped tool via
 * Intelligence_Context_Client, passes the raw response through the
 * generic normalizer, and returns unified results. Knows nothing about
 * specific providers or context servers — anyone's MCP server that
 * exposes a `search` tool works.
 *
 * Tool selection + param building is delegated to
 * Intelligence_Provider_Tool_Resolver so the read lane can share the
 * same scoring brain. This class now just orchestrates dispatch,
 * interleave, and dedup.
 *
 * @package Intelligence\Search
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../class-intelligence-mcp-limits.php';

use Automattic\PhpMcpClient\Client\McpClient;

/**
 * Remote MCP search dispatcher.
 *
 * @since 1.0.0
 */
class Intelligence_Search_Remote {

	/**
	 * Per-provider timeout for a single search call.
	 */
	private const PROVIDER_TIMEOUT = 20.0;

	/**
	 * Per-server limit for an unscoped federated search.
	 */
	private const FEDERATED_SERVER_TIMEOUT = 10.0;

	/**
	 * Total remote-search limit when every configured server is in scope.
	 */
	private const FEDERATED_TOTAL_TIMEOUT = 30.0;

	/**
	 * Search all configured remote providers for a query.
	 *
	 * Returns [ 'results' => array[], 'stats' => array ] where stats records
	 * per-provider outcomes (count, error, skipped reason) so the orchestrator
	 * and user can see what happened.
	 *
	 * @since 1.0.0
	 *
	 * @param string $query Search query.
	 * @param array  $opts  {
	 *     @type string[] $providers   Restrict to these provider slugs. Empty = all configured.
	 *     @type int      $per_source  Max results per provider. Default 10.
	 *     @type string   $agent_slug  Agent slug.
	 *     @type string   $server_key  Named context server (e.g. 'example'). Empty = all servers.
	 *     @type array    $window      Resolved time window { after, before } for date-param
	 *                                 push-down when the tool schema exposes conventional
	 *                                 date input names.
	 *     @type array    $operators   Normalized operator map (e.g. from, assignee, team, channel, thread).
	 *                                 Translators registered via
	 *                                 `intelligence_search_operator_translators` rewrite
	 *                                 these into provider-native query syntax. Operators
	 *                                 unclaimed by any translator surface as
	 *                                 `<provider>:operators` stat entries.
	 * }
	 * @param array<string,callable> $foreground Blocking local lanes, each returning
	 *                                           { results, stats }. An inline search
	 *                                           runs them while its remote lanes wait
	 *                                           on their servers; otherwise they run
	 *                                           first and become a continuation's
	 *                                           initial evidence.
	 * @return array { results: array[], stats: array, foreground?: array<string,array> }
	 */
	public static function search( string $query, array $opts = array(), array $foreground = array() ): array {
		if ( ! empty( $opts['remote_inline'] ) && empty( $opts['_intelligence_workflow_branch'] ) && class_exists( 'Intelligence_Search_Remote_Workflow' ) ) {
			return self::search_inline( $query, $opts, $foreground );
		}
		if ( ! empty( $foreground ) ) {
			$done    = array_map( static fn( callable $task ): array => (array) $task(), $foreground );
			$results = array_merge( ...array_values( array_map( static fn( array $lane ): array => (array) ( $lane['results'] ?? array() ), $done ) ) );
			$stats   = array_merge( ...array_values( array_map( static fn( array $lane ): array => (array) ( $lane['stats'] ?? array() ), $done ) ) );
			// Remote branches and continuations don't carry Agents API ownership.
			// Keep private conversation evidence in the foreground response only.
			$opts['_intelligence_initial_results'] = array_values( array_filter( $results, static fn( array $result ): bool => 'conversations' !== ( $result['source_type'] ?? '' ) ) );
			unset( $stats['conversations'] );
			$opts['_intelligence_initial_stats'] = $stats;

			return array( 'foreground' => $done ) + self::search( $query, $opts );
		}
		if ( class_exists( 'Intelligence_Search_Remote_Workflow' ) && Intelligence_Search_Remote_Workflow::available( $opts ) ) {
			return Intelligence_Search_Remote_Workflow::search(
				$query,
				$opts,
				static function () use ( $query, $opts ): array {
					$opts['_intelligence_workflow_branch'] = true;
					return Intelligence_Search_Remote::search( $query, $opts );
				}
			);
		}
		$query     = trim( $query );
		$operators = is_array( $opts['operators'] ?? null ) ? $opts['operators'] : array();

		// Operator-only searches (e.g. `--from=@user --in-channel=#room`)
		// are legitimate when at least one operator is set. Provider
		// translators handle the case where they need to inject a default
		// "match-all" body into their native syntax.
		if ( '' === $query && empty( array_filter( $operators ) ) ) {
			return array(
				'results' => array(),
				'stats'   => array(),
			);
		}

		$restrict        = array_filter( (array) ( $opts['providers'] ?? array() ) );
		$per_source      = max( 1, (int) ( $opts['per_source'] ?? 10 ) );
		$agent_slug      = (string) ( $opts['agent_slug'] ?? '' );
		$server_key      = (string) ( $opts['server_key'] ?? '' );
		$window          = is_array( $opts['window'] ?? null ) ? $opts['window'] : array();
		$debug_plan      = ! empty( $opts['debug_plan'] );
		$exhaustive      = ! empty( $opts['exhaustive'] );
		$max_pages       = max( 1, (int) ( $opts['max_pages'] ?? 10 ) );
		$only_tools      = array_values( array_filter( array_map( 'strval', (array) ( $opts['tools'] ?? array() ) ) ) );
		$configured      = empty( $restrict ) && class_exists( 'Intelligence_Sources' )
			? array_values( array_unique( array_filter( array_map( 'strval', Intelligence_Sources::configured( $agent_slug ) ) ) ) )
			: array();
		$configured_plan = ! empty( $configured ) && class_exists( 'Intelligence_Source_Inventory' )
			? Intelligence_Source_Inventory::execution_plan( $configured, $agent_slug )
			: array();
		// Compile configured ownership before any health checks. An empty plan
		// deliberately retains discovery-based all-server routing for unknown scopes.
		$execution_plan    = array();
		$execution_servers = array();
		if ( ! empty( $restrict ) && class_exists( 'Intelligence_Source_Inventory' ) ) {
			$execution_plan    = Intelligence_Source_Inventory::execution_plan( $restrict, $agent_slug );
			$execution_servers = '' === $server_key ? array_keys( $execution_plan ) : array();
			if ( '' === $server_key && 1 === count( $execution_servers ) ) {
				$server_key = (string) $execution_servers[0];
			}
		}

		// Intelligence_Context_Client::connect_all handles all-servers dispatch
		// when server_key is empty, otherwise connects to one.
		//
		// Returns shape: { results, stats, available_providers } — the third
		// key is what the orchestrator uses to compute unmatched filters
		// across all connected servers (so an unknown --in filter is reported, not silently ignored).
		$run = function ( McpClient $client, array $available_providers, string $active_server = '', array $provider_discovery = array() ) use ( $query, $restrict, $configured, $configured_plan, $execution_plan, $per_source, $agent_slug, $window, $operators, $debug_plan, $exhaustive, $max_pages, $only_tools ) {
			$scope_map         = class_exists( 'Intelligence_Source_Inventory' ) ? Intelligence_Source_Inventory::resolve_search_scopes( $restrict, $agent_slug, $active_server ) : array_combine( $restrict, $restrict );
			$server_restrict   = $execution_plan[ $active_server ] ?? array_values( $scope_map );
			$server_configured = empty( $configured_plan ) ? $configured : ( $configured_plan[ $active_server ] ?? array() );
			$targets           = self::target_providers( $available_providers, $server_restrict, $server_configured );
			$discovery         = self::search_discovery_diagnostics( $provider_discovery, $available_providers, $server_restrict, $server_configured, $targets );

			$results = array();
			$stats   = array();

			foreach ( $targets as $provider ) {
				$requested_scopes = array_keys( array_filter( $scope_map, static fn( string $native ): bool => $native === $provider ) );
				$routing          = self::provider_health_available()
					? Intelligence_Provider_Health::route( $active_server, $provider, $agent_slug, $exhaustive )
					: array(
						'dispatch' => true,
						'decision' => 'probe',
						'reason'   => 'health_unavailable',
					);
				if ( empty( $routing['dispatch'] ) ) {
					$stats[ $provider ]                     = Intelligence_Provider_Health::skipped_stat( $active_server, $provider, $routing );
					$stats[ $provider ]['requested_scopes'] = $requested_scopes;
					continue;
				}
				$outcome = self::search_provider( $client, $provider, $query, $per_source, $agent_slug, $active_server, $window, $operators, $debug_plan, $exhaustive, $max_pages, $only_tools );
				$exposed = empty( $available_providers ) || in_array( $provider, $available_providers, true );
				self::record_provider_health( $active_server, $provider, $agent_slug, $outcome );

				$stats[ $provider ] = array(
					'count'            => count( $outcome['results'] ),
					'error'            => $outcome['error'],
					'server'           => $active_server,
					'provider_exposed' => $exposed,
					'requested_scopes' => $requested_scopes,
					'routing'          => $routing,
				);
				if ( ! empty( $discovery ) ) {
					$stats[ $provider ]['discovery'] = $discovery;
				}
				foreach ( array( 'failure_class', 'timed_out', 'next_steps', 'skipped' ) as $field ) {
					if ( isset( $outcome[ $field ] ) ) {
						$stats[ $provider ][ $field ] = $outcome[ $field ];
					}
				}
				if ( ! empty( $outcome['partial'] ) ) {
					$stats[ $provider ]['partial'] = true;
				}
				if ( ! empty( $outcome['tools'] ) ) {
					$stats[ $provider ]['tools'] = $outcome['tools'];
				}

				if ( $debug_plan && ! empty( $outcome['debug'] ) ) {
					$stats[ $provider ]['debug'] = $outcome['debug'];
				}
				if ( ! empty( $outcome['pagination'] ) ) {
					$stats[ $provider ]['pagination'] = $outcome['pagination'];
				}
				if ( ! empty( $outcome['scope_refusals'] ) ) {
					$stats[ $provider ]['scope_refusals'] = $outcome['scope_refusals'];
				}

				// Surface unmatched operators per provider so users see
				// when a `--from`/`--assignee`/`--team`/`--in-channel` flag was passed but
				// no translator claimed it for this source. Mirrors the
				// `--in=<unknown>` unmatched-filter pattern.
				if ( ! empty( $outcome['operators'] ) ) {
					$stats[ $provider . ':operators' ] = $outcome['operators'];
				}

				if ( ! empty( $outcome['results'] ) ) {
					$results = array_merge( $results, $outcome['results'] );
				}
			}

			return array(
				'results'             => $results,
				'stats'               => $stats,
				'available_providers' => array_values( array_unique( array_merge( $available_providers, $targets ) ) ),
				'provider_discovery'  => $discovery,
			);
		};

		if ( '' !== $server_key && empty( $opts['_intelligence_provider_lane'] ) ) {
			$pooled = self::search_provider_lanes( $query, $opts, $server_key, $restrict );
			if ( null !== $pooled ) {
				return $pooled;
			}
		}

		if ( '' !== $server_key ) {
			$server_routing = self::provider_health_available()
				? Intelligence_Provider_Health::route( $server_key, '*', $agent_slug, $exhaustive )
				: array( 'dispatch' => true );
			if ( empty( $server_routing['dispatch'] ) ) {
				return array(
					'results' => array(),
					'stats'   => array( $server_key . ':status' => Intelligence_Provider_Health::skipped_stat( $server_key, '', $server_routing ) ),
				);
			}
			$timeout = self::scoped_server_timeout();
			$out     = Intelligence_Context_Client::connect(
				function ( McpClient $client, array $providers, string $active_server = '', array $provider_discovery = array() ) use ( $run, $server_key ) {
					unset( $active_server );
					return $run( $client, $providers, $server_key, $provider_discovery );
				},
				$agent_slug,
				$server_key,
				$timeout
			);
			$normalized = self::normalize_connect_result( $out );
			if ( empty( $out['success'] ) && ! empty( $out['error'] ) ) {
				$normalized['stats'][ $server_key . ':status' ] = array(
					'count'  => 0,
					'error'  => 'unreachable: ' . (string) $out['error'],
					'server' => $server_key,
				);
				if ( ! empty( $out['timed_out'] ) ) {
					$normalized['stats'][ $server_key . ':status' ]['timed_out']     = true;
					$normalized['stats'][ $server_key . ':status' ]['failure_class'] = (string) ( $out['failure_class'] ?? 'timeout_budget' );
					$normalized['stats'][ $server_key . ':status' ]['next_steps']    = self::timeout_next_steps( '', $server_key );
				}
				// A provider lane's connection failure belongs to the server, not
				// the provider, and one lane's slow cold start says nothing about the
				// server's other lanes: only a failure that is not a timeout is
				// recorded, against this lane's provider.
				$lane_provider = ! empty( $opts['_intelligence_provider_lane'] ) && 1 === count( $restrict ) ? (string) reset( $restrict ) : '*';
				if ( '*' === $lane_provider || empty( $out['timed_out'] ) ) {
					self::record_server_health( $server_key, $agent_slug, $out, $lane_provider );
				}
			}

			// Single-server path: unmatched = restrict tokens this server
			// doesn't expose. Mirrors the all-servers loop below so behavior
			// is consistent regardless of whether --server-key was passed.
			if ( ! empty( $restrict ) ) {
				$resolved_restrict       = class_exists( 'Intelligence_Source_Inventory' ) ? array_values( Intelligence_Source_Inventory::resolve_search_scopes( $restrict, $agent_slug, $server_key ) ) : $restrict;
				$single_server_providers = isset( $out['available_providers'] )
					? (array) $out['available_providers']
					: array();
				$unmatched               = array_values( array_diff( $resolved_restrict, $single_server_providers ) );
				$server_status           = $normalized['stats'][ $server_key . ':status' ] ?? array();
				foreach ( $unmatched as $token ) {
					// A failed connection says nothing about provider exposure:
					// carry the server's failure instead of "not exposed".
					$normalized['stats'][ $token ] = ! empty( $server_status['error'] )
						? self::server_failure_stat( (array) $server_status, $server_key )
						: self::unmatched_filter_stat( $token, array( $server_key ) );
				}
			}

			return $normalized;
		}

		// All servers: connect_all returns a top-level envelope where each
		// per-server callback return value is nested under the 'results' key
		// (alongside 'success' and 'servers'). See connect_all() in
		// class-intelligence-context-client.php. Iterating the envelope
		// directly walked 'success'/'servers'/'results' as if they were
		// servers, which silently dropped every remote hit.
		$skipped_servers = array();
		$planned_servers = $execution_servers;
		$config_loader   = explode( ' ', 'Intelligence_Context_Client all_server_configs' );
		$server_configs  = is_callable( $config_loader ) ? (array) call_user_func( $config_loader, $agent_slug ) : array();
		if ( empty( $planned_servers ) ) {
			$planned_servers = array_keys( $server_configs );
		}
		if ( ! empty( $server_configs ) ) {
			// Only a server with a load-provider tool can search its providers.
			$planned_servers   = array_values(
				array_filter(
					$planned_servers,
					static fn( $key ): bool => Intelligence_Context_Client::serves_provider_search( (array) ( $server_configs[ $key ] ?? array() ) )
				)
			);
			$execution_servers = $planned_servers;
			if ( empty( $planned_servers ) ) {
				return array(
					'results' => array(),
					'stats'   => array(),
				);
			}
		}
		if ( self::provider_health_available() ) {
			foreach ( $planned_servers as $planned_server ) {
				$routing = Intelligence_Provider_Health::route( (string) $planned_server, '*', $agent_slug, $exhaustive );
				if ( empty( $routing['dispatch'] ) ) {
					$skipped_servers[ (string) $planned_server . ':status' ] = Intelligence_Provider_Health::skipped_stat( (string) $planned_server, '', $routing );
				}
			}
			$execution_servers = array_values( array_map( 'strval', array_diff( $planned_servers, array_map( static fn( string $key ): string => substr( $key, 0, -7 ), array_keys( $skipped_servers ) ) ) ) );
			if ( empty( $execution_servers ) ) {
				return array(
					'results' => array(),
					'stats'   => $skipped_servers,
				);
			}
		}

		$per_server = Intelligence_Context_Client::connect_all(
			function ( McpClient $client, array $providers, string $key, array $provider_discovery = array() ) use ( $run ) {
				return $run( $client, $providers, $key, $provider_discovery );
			},
			$agent_slug,
			'',
			self::federated_server_timeout(),
			self::federated_total_timeout(),
			$execution_servers
		);

		$results = array();
		$stats   = $skipped_servers;

		$server_outcomes = is_array( $per_server['results'] ?? null )
			? $per_server['results']
			: array();

		// Track per-server connection state so the footer can distinguish
		// "server connected, exposed N providers, contributed 0 results" from
		// "server unreachable" . Sourced from
		// connect_all's `servers` envelope; falls back to inferring from
		// outcome shape when the envelope isn't populated.
		$server_status = is_array( $per_server['servers'] ?? null )
			? $per_server['servers']
			: array();

		// Union of every connected server's available_providers, used to
		// compute restrict tokens that no server exposes.
		$all_available  = array();
		$connected_keys = array();

		foreach ( $server_outcomes as $key => $outcome ) {
			if ( ! is_array( $outcome ) ) {
				continue;
			}
			// connect_all keeps failed connection envelopes in results so callers
			// can inspect them. They did not run the callback, however, and must
			// remain eligible for the per-server unavailable diagnostic below.
			if ( isset( $outcome['success'], $outcome['error'] ) && false === $outcome['success'] ) {
				continue;
			}
			$connected_keys[] = $key;
			if ( ! empty( $outcome['results'] ) ) {
				$results = array_merge( $results, $outcome['results'] );
			}
			if ( ! empty( $outcome['stats'] ) && is_array( $outcome['stats'] ) ) {
				foreach ( $outcome['stats'] as $p => $s ) {
					$stats[ $key . '/' . $p ] = $s;
				}
			}
			if ( ! empty( $outcome['available_providers'] ) && is_array( $outcome['available_providers'] ) ) {
				$all_available = array_merge( $all_available, $outcome['available_providers'] );
			}

			// Server connected (callback ran) but contributed nothing —
			// surface as a non-fatal note so the user can tell connectivity
			// from coverage. Cheaper than counting at the orchestrator and
			// keeps the lane self-describing.
			$contributed = (int) array_sum( array_map(
				static function ( $s ) {
					return (int) ( $s['count'] ?? 0 );
				},
				is_array( $outcome['stats'] ?? null ) ? $outcome['stats'] : array()
			) );
			$exposed     = is_array( $outcome['available_providers'] ?? null )
				? count( $outcome['available_providers'] )
				: 0;
			if ( 0 === $contributed && empty( $outcome['stats'] ) ) {
				$provider_discovery_empty = 0 === $exposed;
				$status                   = array(
					'count'  => 0,
					'error'  => sprintf(
						'server connected, exposed %d provider(s), no provider matched filters',
						$exposed
					),
					'server' => $key,
					// Keep ordinary no-hit coverage quiet, but not availability failures.
					'silent' => empty( $restrict ) && ! $provider_discovery_empty,
				);

				if ( $provider_discovery_empty ) {
					$intelligence_cmd     = self::intelligence_cli_command_prefix();
					$status['diagnostic'] = 'mcp-provider-discovery-empty';
					$status['error']     .= '; inspect provider availability with '
						. "`{$intelligence_cmd} sources doctor --tools` or `{$intelligence_cmd} mcp tools`";
					$status['next_steps'] = array(
						"{$intelligence_cmd} sources doctor --tools",
						"{$intelligence_cmd} mcp tools",
					);
					if ( ! empty( $outcome['provider_discovery'] ) ) {
						$status['discovery'] = $outcome['provider_discovery'];
					}
				}

				$stats[ $key . ':status' ] = $status;
			}
		}

		// Servers in connect_all's envelope that DIDN'T appear in $server_outcomes
		// (handshake failed). Surface them so a totally-unreachable server isn't
		// silent.
		foreach ( $server_status as $key => $info ) {
			if ( in_array( $key, $connected_keys, true ) ) {
				continue;
			}
			$err                       = (string) ( $info['error'] ?? 'connection failed' );
			$stats[ $key . ':status' ] = array(
				'count'  => 0,
				'error'  => 'unreachable: ' . $err,
				'server' => $key,
			);
			if ( ! empty( $info['timed_out'] ) ) {
				$stats[ $key . ':status' ]['timed_out']     = true;
				$stats[ $key . ':status' ]['failure_class'] = (string) ( $info['failure_class'] ?? 'timeout_budget' );
				$stats[ $key . ':status' ]['next_steps']    = self::timeout_next_steps( '', $key );
			}
			self::record_server_health( (string) $key, $agent_slug, (array) $info );
		}

		// Restrict tokens that no connected server exposes get
		// an explicit "unmatched" stats entry instead of silently disappearing.
		// Without this, --in=slack against a config that has no Slack-providing
		// MCP server reads identically to "Slack returned 0 results."
		if ( ! empty( $restrict ) ) {
			$stats = self::silence_non_owner_provider_skips( $stats, $restrict );

			$all_available     = array_values( array_unique( $all_available ) );
			$resolved_restrict = class_exists( 'Intelligence_Source_Inventory' ) ? array_values( Intelligence_Source_Inventory::resolve_search_scopes( $restrict, $agent_slug ) ) : $restrict;
			$unmatched         = array_values( array_diff( $resolved_restrict, $all_available ) );
			foreach ( $unmatched as $token ) {
				// Attribute the token only to the server(s) the execution plan
				// says own it, and only when that owner failed to connect.
				$failed_owner = '';
				foreach ( $execution_plan as $owner => $owned ) {
					$owner = (string) $owner;
					if ( in_array( $token, (array) $owned, true ) && ! in_array( $owner, $connected_keys, true ) && ! empty( $stats[ $owner . ':status' ]['error'] ) ) {
						$failed_owner = $owner;
						break;
					}
				}
				$stats[ $token ] = '' !== $failed_owner
					? self::server_failure_stat( (array) $stats[ $failed_owner . ':status' ], $failed_owner )
					: self::unmatched_filter_stat( $token, $connected_keys );
			}
		}

		return array(
			'results' => $results,
			'stats'   => $stats,
		);
	}

	/**
	 * Search several providers on one server concurrently, one lane per provider.
	 *
	 * Each lane is exactly the single-provider search this method would run on
	 * its own, on the server's shared connection, so per-provider results and
	 * stats are unchanged. Lanes overlap their network waits through the bounded pool,
	 * making wall time roughly the slowest provider rather than the sum.
	 *
	 * @param string   $query      Query.
	 * @param array    $opts       Search options.
	 * @param string   $server_key Server every lane targets.
	 * @param string[] $restrict   Requested provider scopes.
	 * @return array|null Merged search output, or null when pooling does not apply.
	 */
	private static function search_provider_lanes( string $query, array $opts, string $server_key, array $restrict ): ?array {
		$providers = array_values( array_unique( array_map( 'strval', $restrict ) ) );
		if (
			count( $providers ) < 2
			|| ! class_exists( \Fiber::class )
			|| ! class_exists( 'Intelligence_Search_Remote_Concurrency' )
			|| Intelligence_Search_Remote_Concurrency::default_cap() < 2
		) {
			return null;
		}

		$targets = array();
		foreach ( $providers as $provider ) {
			$targets[] = array(
				'server'   => $server_key,
				'provider' => $provider,
			);
		}
		return self::run_lanes( $query, $opts, $targets, max( self::federated_total_timeout(), self::scoped_server_timeout() ) );
	}

	/**
	 * Search every planned server and provider in this process, concurrently.
	 *
	 * For callers that own a long-lived process (the CLI): every lane starts at
	 * once instead of waiting for queued background branches, and the call
	 * returns complete remote coverage.
	 *
	 * @param string                 $query      Query.
	 * @param array                  $opts       Search options.
	 * @param array<string,callable> $foreground Blocking local lanes run while remote lanes wait.
	 * @return array{results: array, stats: array, foreground: array<string,array>}
	 */
	private static function search_inline( string $query, array $opts, array $foreground = array() ): array {
		unset( $opts['remote_inline'], $opts['_intelligence_initial_results'], $opts['_intelligence_initial_stats'] );
		$plan = Intelligence_Search_Remote_Workflow::targets( $opts, true );
		$out  = self::run_lanes( $query, $opts, $plan['targets'], max( self::federated_total_timeout(), self::scoped_server_timeout() ), $foreground );

		return array(
			'results'    => $out['results'],
			'stats'      => array_merge( $plan['stats'], $out['stats'] ),
			'foreground' => $out['foreground'],
		);
	}

	/**
	 * Run one search lane per target through the bounded concurrency pool.
	 *
	 * @param string           $query   Query.
	 * @param array            $opts    Search options.
	 * @param array<int,array> $targets Lanes of {server, provider}; provider '' searches the whole server.
	 * @param float            $budget  Seconds before unstarted lanes are reported as timed out.
	 * @param array<string,callable> $foreground Blocking local lanes run while remote lanes wait.
	 * @return array{results: array, stats: array, foreground: array<string,array>}
	 */
	private static function run_lanes( string $query, array $opts, array $targets, float $budget, array $foreground = array() ): array {
		$targets   = self::split_tool_lanes( $targets, (string) ( $opts['agent_slug'] ?? '' ) );
		$lane_opts = array_merge(
			$opts,
			array(
				'_intelligence_provider_lane'   => true,
				'_intelligence_workflow_branch' => true,
			)
		);
		$run       = static fn(): array => Intelligence_Search_Remote_Concurrency::run(
			$targets,
			static function ( array $target ) use ( $query, $lane_opts ): array {
				$lane_opts['server_key'] = $target['server'];
				$lane_opts['providers']  = '' === $target['provider'] ? array() : array( $target['provider'] );
				$lane_opts['tools']      = isset( $target['tool'] ) ? array( $target['tool'] ) : array();
				return self::search( $query, $lane_opts );
			},
			array(
				'deadline'        => microtime( true ) + $budget,
				// Lanes of one server share its connection; the cap bounds calls per server.
				'group'           => static fn( array $target ): string => (string) $target['server'],
				// A lane the bridge refused for capacity reports it as an unreachable server.
				'is_backpressure' => static function ( array $lane ): bool {
					foreach ( (array) ( $lane['stats'] ?? array() ) as $stat ) {
						if ( is_array( $stat ) && false !== stripos( (string) ( $stat['error'] ?? '' ), 'concurrency limit' ) ) {
							return true;
						}
					}
					return false;
				},
				'idle'            => $foreground,
			)
		);
		// Lanes of one fan-out share each bridge's verification.
		$pool = class_exists( 'Intelligence_Context_Bridge_Manager' )
			? Intelligence_Context_Bridge_Manager::reuse_verification( $run )
			: $run();

		$results    = array();
		$stats      = array();
		$tool_lanes = array();
		foreach ( $pool['completed'] as $entry ) {
			$lane = $entry['result'];
			if ( isset( $entry['target']['tool'] ) ) {
				$tool_lanes[ $entry['target']['provider'] ][ $entry['target']['tool'] ] = $lane;
				continue;
			}
			$results = array_merge( $results, (array) ( $lane['results'] ?? array() ) );
			$stats   = array_merge( $stats, (array) ( $lane['stats'] ?? array() ) );
		}
		foreach ( $pool['unfinished'] as $target ) {
			$key  = '' === $target['provider'] ? $target['server'] . ':status' : $target['provider'];
			$stat = array(
				'count'         => 0,
				'error'         => 'Remote search time budget exhausted before this provider ran.',
				'server'        => $target['server'],
				'failure_class' => 'timeout_budget',
				'timed_out'     => true,
				'next_steps'    => self::timeout_next_steps( $target['provider'], $target['server'] ),
			);
			if ( isset( $target['tool'] ) ) {
				$tool_lanes[ $target['provider'] ][ $target['tool'] ] = array(
					'results' => array(),
					'stats'   => array( $key => $stat ),
				);
				continue;
			}
			$stats[ $key ] = $stat;
		}
		$per_source = max( 1, (int) ( $opts['per_source'] ?? 10 ) );
		foreach ( $tool_lanes as $provider => $lanes ) {
			$merged  = self::merge_tool_lanes( (string) $provider, $lanes, $per_source );
			$results = array_merge( $results, $merged['results'] );
			$stats   = array_merge( $stats, $merged['stats'] );
		}

		return array(
			'results'    => $results,
			'stats'      => $stats,
			'foreground' => (array) ( $pool['idle'] ?? array() ),
		);
	}

	/**
	 * Give each search tool of a multi-tool provider its own lane.
	 *
	 * A provider such as GitHub answers through several equally ranked search
	 * tools. Within one lane they run one after another on a single
	 * connection; as separate lanes they run side by side. The tool set comes
	 * from the provider's cached catalogue, so a provider seen for the first
	 * time runs as one lane and splits from then on.
	 *
	 * @param array<int,array> $targets    Lane targets.
	 * @param string           $agent_slug Agent slug.
	 * @return array<int,array> Lane targets, multi-tool providers expanded per tool.
	 */
	private static function split_tool_lanes( array $targets, string $agent_slug ): array {
		$split = array();
		foreach ( $targets as $target ) {
			$tools = '' === (string) ( $target['provider'] ?? '' )
				? array()
				: self::cached_search_tools( $agent_slug, (string) $target['server'], (string) $target['provider'] );
			if ( count( $tools ) < 2 ) {
				$split[] = $target;
				continue;
			}
			foreach ( $tools as $tool ) {
				$split[] = $target + array( 'tool' => $tool );
			}
		}

		return $split;
	}

	/**
	 * Combine one provider's per-tool lanes into the result a single lane gives.
	 *
	 * Results interleave across tools exactly as within one lane, so every tool
	 * stays represented within the per-source cap.
	 *
	 * @param string              $provider   Provider slug.
	 * @param array<string,array> $lanes      Lane output keyed by tool name.
	 * @param int                 $per_source Per-provider result cap.
	 * @return array{results: array<int,array>, stats: array<string,array>}
	 */
	private static function merge_tool_lanes( string $provider, array $lanes, int $per_source ): array {
		$per_tool = array();
		$stats    = array();
		$stat     = array();
		$errors   = array();
		$tools    = array();
		foreach ( $lanes as $tool => $lane ) {
			$per_tool[] = (array) ( $lane['results'] ?? array() );
			foreach ( (array) ( $lane['stats'] ?? array() ) as $key => $lane_stat ) {
				if ( $key !== $provider ) {
					$stats[ $key ] = $lane_stat;
					continue;
				}
				$lane_stat = (array) $lane_stat;
				$stat      = empty( $stat ) ? $lane_stat : $stat;
				if ( '' !== (string) ( $lane_stat['error'] ?? '' ) ) {
					$errors[] = (string) $lane_stat['error'];
					if ( empty( $stat['failure_class'] ) && ! empty( $lane_stat['failure_class'] ) ) {
						$stat['failure_class'] = $lane_stat['failure_class'];
					}
					if ( ! empty( $lane_stat['next_steps'] ) ) {
						$stat['next_steps'] = $lane_stat['next_steps'];
					}
				}
				if ( ! empty( $lane_stat['timed_out'] ) ) {
					$stat['timed_out'] = true;
				}
				$tools += isset( $lane_stat['tools'] ) && is_array( $lane_stat['tools'] )
					? $lane_stat['tools']
					: array(
						$tool => array_filter(
							array(
								'count' => (int) ( $lane_stat['count'] ?? 0 ),
								'error' => (string) ( $lane_stat['error'] ?? '' ),
							)
						),
					);
			}
		}
		$results = self::interleave_and_dedupe( $per_tool, $per_source );
		if ( ! empty( $stat ) ) {
			$stat['count'] = count( $results );
			$stat['error'] = implode( '; ', array_values( array_unique( $errors ) ) );
			$stat['tools'] = $tools;
			if ( ! empty( $results ) && ! empty( $errors ) ) {
				$stat['partial'] = true;
			}
			$stats[ $provider ] = $stat;
		}

		return array(
			'results' => $results,
			'stats'   => $stats,
		);
	}

	/**
	 * Search tools of a provider, from its cached tool catalogue.
	 *
	 * @param string $agent_slug Agent slug.
	 * @param string $server_key Context server key.
	 * @param string $provider   Provider slug.
	 * @return string[]
	 */
	private static function cached_search_tools( string $agent_slug, string $server_key, string $provider ): array {
		$tools = Intelligence_Context_Client::cached_provider_tools( $provider, $agent_slug, $server_key );
		if ( empty( $tools ) ) {
			return array();
		}
		$picked = Intelligence_Provider_Tool_Resolver::pick( $tools, Intelligence_Provider_Tool_Resolver::INTENT_SEARCH );

		return array_values( array_filter( array_map( static fn( array $tool ): string => (string) ( $tool['name'] ?? '' ), $picked ) ) );
	}

	/**
	 * Resolve the maximum time one unscoped server can consume.
	 *
	 * @return float Seconds.
	 */
	private static function federated_server_timeout(): float {
		$timeout = self::FEDERATED_SERVER_TIMEOUT;
		if ( function_exists( 'apply_filters' ) ) {
			$timeout = (float) apply_filters( 'intelligence_federated_search_server_timeout', $timeout );
		}

		return max( 1.0, $timeout );
	}

	/**
	 * Resolve the total budget for a single explicitly selected server.
	 *
	 * The connection and discovery work encloses a provider operation, so it
	 * must not expire before that operation's own bounded budget. The
	 * federated timeout filter remains the extension point for larger limits.
	 *
	 * @return float Seconds.
	 */
	private static function scoped_server_timeout(): float {
		return max( self::PROVIDER_TIMEOUT, self::federated_server_timeout() );
	}

	/**
	 * Resolve the total remote budget for an unscoped federated search.
	 *
	 * @return float Seconds.
	 */
	private static function federated_total_timeout(): float {
		$timeout = self::FEDERATED_TOTAL_TIMEOUT;
		if ( function_exists( 'apply_filters' ) ) {
			$timeout = (float) apply_filters( 'intelligence_federated_search_total_timeout', $timeout );
		}

		return max( 1.0, $timeout );
	}

	/**
	 * Resolve a complete user-facing Intelligence command prefix for diagnostics.
	 *
	 * Search smoke tests load this class without the full plugin bootstrap, so
	 * fall back to the portable bare command only when the shared helper is absent.
	 *
	 * @since 1.0.0
	 *
	 * @return string Intelligence command prefix.
	 */
	private static function intelligence_cli_command_prefix(): string {
		if ( function_exists( 'intelligence_wp_cli_command_prefix' ) ) {
			return intelligence_wp_cli_command_prefix() . ' intelligence';
		}

		return 'wp intelligence';
	}

	/**
	 * Provide bounded-search recovery commands for a slow remote lane.
	 *
	 * @param string $provider Provider slug when the timeout occurred after provider selection.
	 * @param string $server_key Context server key.
	 * @return string[]
	 */
	private static function timeout_next_steps( string $provider, string $server_key ): array {
		$intelligence_cmd = self::intelligence_cli_command_prefix();
		$commands         = array(
			"{$intelligence_cmd} sources doctor --tools",
			"{$intelligence_cmd} search \"<query>\" --local",
		);

		if ( '' !== $server_key ) {
			$commands[] = "{$intelligence_cmd} search \"<query>\" --server={$server_key}";
		}
		if ( '' !== $provider ) {
			$commands[] = "{$intelligence_cmd} search \"<query>\" --in={$provider}";
			if ( '' !== $server_key ) {
				$commands[] = "{$intelligence_cmd} search \"<query>\" --in={$provider} --server={$server_key}";
			}
		}

		return $commands;
	}

	/**
	 * Resolve which providers to try on a connected server.
	 *
	 * An empty provider enum from a two-step MCP server means "unknown", not
	 * "none". The diagnostic MCP command already treats that shape by trying
	 * the requested provider and letting load-provider answer. Search needs the
	 * same behavior; otherwise a stale-session reconnect that loses provider
	 * enum detail makes `--in=slack` fail before Slack is even loaded.
	 *
	 * @param string[] $available_providers Provider enum discovered from the server.
	 * @param string[] $restrict Requested provider filter.
	 * @param string[] $configured Configured subscription providers for broad fallback.
	 * @return string[] Provider slugs to load/search.
	 */
	private static function target_providers( array $available_providers, array $restrict, array $configured = array() ): array {
		$available_providers = array_values( array_unique( array_filter( array_map( 'strval', $available_providers ) ) ) );
		$restrict            = array_values( array_unique( array_filter( array_map( 'strval', $restrict ) ) ) );
		$configured          = array_values( array_unique( array_filter( array_map( 'strval', $configured ) ) ) );

		if ( empty( $restrict ) ) {
			return ! empty( $available_providers ) ? $available_providers : $configured;
		}

		if ( empty( $available_providers ) ) {
			return $restrict;
		}

		// A non-empty enum is useful diagnostics, but it is not the authority for
		// explicit user intent. Some upstream MCP servers can load providers that
		// are omitted from a filtered or stale discovery schema, so let
		// load-provider make the final call and surface its error if unavailable.
		return $restrict;
	}

	/** Build typed discovery/fallback metadata only when discovery is abnormal. */
	private static function search_discovery_diagnostics( array $diagnostics, array $discovered, array $restrict, array $configured, array $targets ): array {
		$status = (string) ( $diagnostics['status'] ?? ( empty( $discovered ) ? 'unknown_empty' : 'healthy' ) );
		if ( 'healthy' === $status && ! empty( $discovered ) ) {
			return array();
		}

		$fallback = empty( $restrict ) && empty( $discovered ) && ! empty( $configured );
		$out      = array(
			'status'                        => $status,
			'load_provider_tool_present'    => (bool) ( $diagnostics['load_provider_tool_present'] ?? true ),
			'provider_enum_found'           => (bool) ( $diagnostics['provider_enum_found'] ?? false ),
			'provider_enum_count'           => (int) ( $diagnostics['provider_enum_count'] ?? count( $discovered ) ),
			'schema_shape'                  => (string) ( $diagnostics['schema_shape'] ?? 'unknown' ),
			'discovered_providers'          => array_slice( array_values( array_unique( array_map( 'strval', $discovered ) ) ), 0, 25 ),
			'fallback_used'                 => $fallback,
			'fallback_provider_source'      => $fallback ? 'configured_sources' : ( ! empty( $restrict ) ? 'explicit_filter' : '' ),
			'fallback_configured_providers' => $fallback ? array_slice( array_values( array_unique( array_map( 'strval', $targets ) ) ), 0, 25 ) : array(),
		);
		if ( isset( $diagnostics['error'] ) ) {
			$out['error'] = substr( trim( (string) $diagnostics['error'] ), 0, 240 );
		}
		return $out;
	}

	/**
	 * Build a "filter unmatched" stats entry.
	 *
	 * Used when a `--in=<token>` restrict value didn't match any connected
	 * MCP server's exposed providers. The error string is intentionally
	 * actionable — it tells the user the filter ran against zero servers
	 * (so "no results" was guaranteed) and lists which servers WERE consulted.
	 *
	 * @param string   $token         The unmatched restrict token.
	 * @param string[] $consulted_keys Server keys that connected successfully.
	 * @return array
	 */
	private static function unmatched_filter_stat( string $token, array $consulted_keys ): array {
		$consulted = empty( $consulted_keys )
			? 'no MCP servers'
			: implode( ', ', $consulted_keys );
		return array(
			'count'     => 0,
			'error'     => sprintf(
				'no connected MCP server exposes provider "%s" (consulted: %s)',
				$token,
				$consulted
			),
			'unmatched' => true,
		);
	}

	/**
	 * Build a provider stats entry that carries its owning server's failure.
	 *
	 * Used instead of unmatched_filter_stat() when the server that owns a
	 * restrict token failed (busy, unreachable, timed out, unauthenticated), so
	 * the token is reported as that failure rather than as a missing provider.
	 *
	 * @param array  $status Server ':status' stats entry with a non-empty error.
	 * @param string $server Owning server key.
	 * @return array
	 */
	private static function server_failure_stat( array $status, string $server ): array {
		$stat = array(
			'count'  => 0,
			'error'  => (string) $status['error'],
			'server' => $server,
		);
		foreach ( array( 'failure_class', 'timed_out', 'next_steps', 'diagnostic', 'skipped' ) as $field ) {
			if ( isset( $status[ $field ] ) ) {
				$stat[ $field ] = $status[ $field ];
			}
		}
		return $stat;
	}

	/**
	 * Downgrade non-owning server provider-load failures.
	 *
	 * Explicit provider filters are probed on every connected server because a
	 * stale or filtered discovery enum is not authoritative. When one server does
	 * handle the requested provider, a sibling server's "not exposed" response is
	 * expected routing information, not a user-facing search error.
	 *
	 * @param array    $stats    Server-prefixed stats.
	 * @param string[] $restrict Requested provider filters.
	 * @return array
	 */
	private static function silence_non_owner_provider_skips( array $stats, array $restrict ): array {
		$restricted = array_values( array_unique( array_filter( array_map( 'strval', $restrict ) ) ) );
		$handled    = array_fill_keys( $restricted, false );

		foreach ( $stats as $key => $info ) {
			if ( ! is_array( $info ) || ! str_contains( (string) $key, '/' ) ) {
				continue;
			}

			$provider = (string) substr( (string) $key, strpos( (string) $key, '/' ) + 1 );
			if ( ! array_key_exists( $provider, $handled ) ) {
				continue;
			}

			if ( ! self::is_non_owner_provider_skip( $info ) ) {
				$handled[ $provider ] = true;
			}
		}

		foreach ( $stats as $key => $info ) {
			if ( ! is_array( $info ) || ! str_contains( (string) $key, '/' ) ) {
				continue;
			}

			$provider = (string) substr( (string) $key, strpos( (string) $key, '/' ) + 1 );
			if ( empty( $handled[ $provider ] ) || ! self::is_non_owner_provider_skip( $info ) ) {
				continue;
			}

			$stats[ $key ]['error']       = '';
			$stats[ $key ]['skip_reason'] = 'provider-not-exposed-by-server';
			$stats[ $key ]['skipped']     = 'provider-not-exposed-by-server';
			$stats[ $key ]['silent']      = true;
		}

		return $stats;
	}

	/**
	 * Whether a provider load failure came from a server that does not own it.
	 *
	 * @param array $info Provider stat entry.
	 * @return bool
	 */
	private static function is_non_owner_provider_skip( array $info ): bool {
		$error = (string) ( $info['error'] ?? '' );
		if ( '' === $error ) {
			return false;
		}

		if ( false === ( $info['provider_exposed'] ?? true ) ) {
			return true;
		}

		return 'provider not exposed by server' === $error;
	}

	/** Persist only explicit capability/readiness evidence from a provider boundary. */
	private static function record_provider_health( string $server, string $provider, string $agent_slug, array $outcome ): void {
		if ( ! self::provider_health_available() ) {
			return;
		}

		$error         = (string) ( $outcome['error'] ?? '' );
		$failure_class = (string) ( $outcome['failure_class'] ?? '' );
		$state         = array();
		if ( ! empty( $outcome['window_truncated'] ) ) {
			// The caller's deadline cut this provider short; its health is unknown.
			return;
		}
		if ( 'no-text-search' === $error ) {
			$state = array(
				'search_capable' => false,
				'reason'         => 'no_search_tool',
				'failure_class'  => 'missing_tool',
				'message'        => 'Provider exposes no search-shaped tool.',
			);
		} elseif ( in_array( $failure_class, array( 'auth_access', 'authentication', 'authorization' ), true ) ) {
			$state = array(
				'authentication_ready' => false,
				'reason'               => 'provider_authentication_required',
				'failure_class'        => $failure_class,
				'message'              => $error,
			);
		} elseif ( 'configuration' === $failure_class ) {
			$state = array(
				'authentication_ready' => false,
				'reason'               => 'provider_configuration_missing',
				'failure_class'        => $failure_class,
				'message'              => $error,
			);
		} elseif ( in_array( $failure_class, array( 'transport', 'transport_error', 'timeout_transport', 'timeout_budget' ), true ) ) {
			$state = array(
				'transport_ready' => false,
				'reason'          => 'provider_transport_unavailable',
				'failure_class'   => $failure_class,
				'message'         => $error,
			);
		} elseif ( '' === $error ) {
			$state = array(
				'search_capable'       => true,
				'authentication_ready' => true,
				'transport_ready'      => true,
				'reason'               => 'provider_ready',
			);
		}

		if ( ! empty( $state ) ) {
			Intelligence_Provider_Health::record( $server, $provider, $state, $agent_slug );
		}
	}

	/** Persist a server cooldown only for explicit authentication/transport classes. */
	private static function record_server_health( string $server, string $agent_slug, array $outcome, string $transport_scope = '*' ): void {
		if ( ! self::provider_health_available() ) {
			return;
		}

		$failure_class = (string) ( $outcome['failure_class'] ?? '' );
		$error         = (string) ( $outcome['error'] ?? '' );
		if ( in_array( $failure_class, array( 'auth_access', 'authentication', 'authorization', 'configuration' ), true ) ) {
			Intelligence_Provider_Health::record(
				$server,
				'*',
				array(
					'authentication_ready' => false,
					'reason'               => 'configuration' === $failure_class ? 'provider_configuration_missing' : 'provider_authentication_required',
					'failure_class'        => $failure_class,
					'message'              => $error,
				),
				$agent_slug
			);
		} elseif ( ! empty( $outcome['timed_out'] ) || in_array( $failure_class, array( 'transport', 'transport_error', 'timeout_transport', 'timeout_budget', 'initialization_connection_failed' ), true ) ) {
			Intelligence_Provider_Health::record(
				$server,
				$transport_scope,
				array(
					'transport_ready' => false,
					'reason'          => 'provider_transport_unavailable',
					'failure_class'   => '' !== $failure_class ? $failure_class : 'transport_error',
					'message'         => $error,
				),
				$agent_slug
			);
		}
	}

	/** Whether the optional health primitive is loaded in this runtime. */
	private static function provider_health_available(): bool {
		$route = explode( ' ', 'Intelligence_Provider_Health route' );
		return is_callable( $route );
	}

	/**
	 * Search a single provider.
	 *
	 * @param McpClient $client        Connected MCP client.
	 * @param string    $provider      Provider slug.
	 * @param string    $query         Search query.
	 * @param int       $per_source    Max results.
	 * @param string    $agent_slug    Agent slug.
	 * @param string    $server_key    Active server key.
	 * @param array     $window        Time window { after, before } for date push-down.
	 * @param array     $operators     Normalized search operators.
	 * @param bool      $debug_plan    Whether to collect per-tool debug entries.
	 * @param bool      $exhaustive    Whether to follow pagination.
	 * @param int       $max_pages     Pagination cap per tool.
	 * @param string[]  $only_tools    Search tools this call is limited to; empty runs every search tool.
	 * @return array { results: array[], error: string }
	 */
	private static function search_provider( McpClient $client, string $provider, string $query, int $per_source, string $agent_slug, string $server_key, array $window = array(), array $operators = array(), bool $debug_plan = false, bool $exhaustive = false, int $max_pages = 10, array $only_tools = array() ): array {
		$tools = Intelligence_Context_Client::load_provider( $client, $provider, 30.0, 1, $agent_slug, $server_key );

		if ( empty( $tools ) || isset( $tools['error'] ) ) {
			return array(
				'results'       => array(),
				'error'         => $tools['error'] ?? 'Could not load provider.',
				'failure_class' => (string) ( $tools['failure_class'] ?? '' ),
			);
		}

		// Find every tool tied at the highest score. Providers that expose
		// multiple equally-search-shaped tools (GitHub-style: search-issues,
		// search-code, search-pull-requests, search-repositories) get all
		// of them called; single-search-tool providers stay efficient with
		// one call. Fully generic — no provider name logic.
		$top_tools = Intelligence_Provider_Tool_Resolver::pick(
			$tools,
			Intelligence_Provider_Tool_Resolver::INTENT_SEARCH
		);
		if ( empty( $top_tools ) ) {
			return array(
				'results' => array(),
				'error'   => 'no-text-search',
			);
		}
		if ( ! empty( $only_tools ) ) {
			$top_tools = array_values( array_filter( $top_tools, static fn( array $tool ): bool => in_array( (string) ( $tool['name'] ?? '' ), $only_tools, true ) ) );
			if ( empty( $top_tools ) ) {
				return array(
					'results' => array(),
					'error'   => 'no-text-search',
				);
			}
		}

		// Apply operator translators BEFORE building the per-tool params.
		// Translators are registered per-provider via
		// `intelligence_search_operator_translators` and rewrite the
		// canonical operator vocabulary (`from`, `assignee`, `team`,
		// `channel`, `thread`, `has`, `state`, `is`, `mentions`) into the provider's native
		// query syntax. The CLI knows none of those native syntaxes;
		// translators own that knowledge end-to-end.
		$effective_query = $query;
		$consumed        = array();
		$extra           = array();
		$scope_classes   = array();
		$had_match       = false;
		if ( ! empty( $operators ) ) {
			$translation     = Intelligence_Search_Operator_Translator::apply(
				$provider,
				$query,
				$operators,
				array(
					'server_key' => $server_key,
					'agent_slug' => $agent_slug,
					'tools'      => $top_tools,
				)
			);
			$effective_query = (string) $translation['query'];
			$consumed        = (array) $translation['consumed'];
			$extra           = $translation['extra'];
			$scope_classes   = (array) $translation['scope_classes'];
			$had_match       = (bool) $translation['had_match'];
		}

		/**
		 * Translate a normalized search window after operator translation and
		 * before each selected tool receives its parameters.
		 *
		 * @param array  $translation { query: string, extra: array }.
		 * @param string $provider Provider slug.
		 * @param array  $window Normalized search window.
		 * @param array  $context Server, agent, and selected-tool context.
		 */
		$window_translation = array(
			'query' => $effective_query,
			'extra' => $extra,
		);
		if ( function_exists( 'apply_filters' ) ) {
			$window_translation = apply_filters(
				'intelligence_search_window_translation',
				$window_translation,
				$provider,
				$window,
				array(
					'server_key' => $server_key,
					'agent_slug' => $agent_slug,
					'tools'      => $top_tools,
				)
			);
		}
		if ( is_string( $window_translation['query'] ?? null ) && is_array( $window_translation['extra'] ?? null ) ) {
			$effective_query = $window_translation['query'];
			$extra           = $window_translation['extra'];
		}

		// Compute this before building debug entries so debug plans show the
		// exact normalized operator state delivered to each provider.
		$unmatched_ops = array();
		if ( ! empty( $operators ) ) {
			$unmatched_ops = $had_match
				? Intelligence_Search_Operator_Translator::unmatched( $operators, $consumed )
				: array_keys( $operators );
		}

		$per_tool_results = array();
		$errors           = array();
		$failure_class    = '';
		$timed_out        = false;
		$window_truncated = false;
		$tool_outcomes    = array();
		$any_response     = false;
		$debug_entries    = array();
		$pagination       = array();
		$scope_refusals   = array();

		// Ask each tool for per_source items; we'll interleave (round-robin)
		// before trimming so every tool gets representation in the final
		// cut. Sequential merge + slice would let the first tool's results
		// dominate when per_source is small (e.g. GitHub's search-code
		// returning 30 hits would crowd out search-issues and search-PRs
		// at limit=10).
		foreach ( $top_tools as $tool ) {
			$tool_name  = (string) ( $tool['name'] ?? '' );
			$exclusions = Intelligence_Search_Operator_Translator::scope_exclusions( $provider, $server_key, $tool_name );
			foreach ( $scope_classes as $scope_class ) {
				$scope_class = (string) $scope_class;
				if ( ! isset( $exclusions[ $scope_class ] ) ) {
					continue;
				}
				$refusal          = array(
					'server'      => $server_key,
					'provider'    => $provider,
					'tool'        => $tool_name,
					'scope_class' => $scope_class,
					'exclusion'   => $exclusions[ $scope_class ],
				);
				$scope_refusals[] = $refusal;
				if ( $debug_plan ) {
					$debug_entries[] = $refusal + array(
						'scope_exclusions' => $exclusions,
						'skipped'          => 'scope-refused',
						'requests_sent'    => 0,
					);
				}
				continue 2;
			}
			$params = Intelligence_Provider_Tool_Resolver::build_params(
				$tool,
				Intelligence_Provider_Tool_Resolver::INTENT_SEARCH,
				array(
					'query'      => $effective_query,
					'per_source' => $per_source,
					'window'     => $window,
					'extra'      => $extra,
				)
			);

			$spec                = $exhaustive ? Intelligence_Provider_Tool_Resolver::pagination_spec( $tool ) : array();
			$page                = 0;
			$seen_cursors        = array();
			$seen_results        = array();
			$normalized          = array();
			$provider_total_hits = null;
			$continuation        = '';
			$termination         = $exhaustive ? '' : 'single-page';
			$last_normalization  = array( 'diagnostics' => array() );
			$tool_error          = '';
			$tool_failure_class  = '';
			$tool_timed_out      = false;

			do {
				++$page;
				$execution = Intelligence_Context_Client::execute_tool_result( $client, $provider, $tool['name'], $params, self::PROVIDER_TIMEOUT, $agent_slug, $server_key );
				if ( empty( $execution['success'] ) ) {
					$error                   = (string) ( $execution['error'] ?? 'empty response from ' . $tool['name'] );
					$execution_failure_class = (string) ( $execution['failure_class'] ?? '' );
					$errors[]                = $error;
					$tool_error              = $error;
					$tool_failure_class      = $execution_failure_class;
					$tool_timed_out          = 'timeout_budget' === $execution_failure_class || str_contains( strtolower( $error ), 'timed out' ) || str_contains( strtolower( $error ), 'time budget exhausted' );
					$window_truncated        = $window_truncated || ( $tool_timed_out && true === ( $execution['window_truncated'] ?? false ) );
					$timed_out               = $timed_out || $tool_timed_out;
					$failure_class           = $timed_out ? 'timeout_budget' : ( '' !== $execution_failure_class ? $execution_failure_class : $failure_class );
					$termination             = 'provider-error';
					break;
				}
				$raw = (string) ( $execution['text'] ?? '' );
				if ( '' === $raw ) {
					$errors[]    = 'empty response from ' . $tool['name'];
					$tool_error  = 'empty response from ' . $tool['name'];
					$termination = 'provider-error';
					break;
				}
				$any_response       = true;
				$last_normalization = Intelligence_Search_Normalizer::normalize_with_diagnostics( $raw, $provider, ucfirst( $provider ) );
				$response_meta      = self::response_metadata_from_raw( $raw );
				$continuation       = $response_meta['continuation'];
				if ( null !== $response_meta['provider_total_hits'] ) {
					$provider_total_hits = $response_meta['provider_total_hits'];
				}
				$new = self::append_unique_results( $normalized, $seen_results, $last_normalization['results'] );
				if ( ! $exhaustive ) {
					break;
				}
				if ( empty( $spec ) ) {
					if ( null !== $provider_total_hits && count( $normalized ) >= $provider_total_hits ) {
						$termination = 'provider-total-reached';
					} else {
						$termination = count( $last_normalization['results'] ) < $per_source ? 'single-page-short' : 'single-page-capacity';
					}
					break;
				}
				if ( count( $normalized ) >= $per_source ) {
					$termination = 'max-results';
					break;
				}
				if ( 0 === $new ) {
					$termination = 'no-new-results';
					break;
				}
				if ( '' === $continuation ) {
					$termination = 'no-cursor';
					break;
				}
				if ( isset( $seen_cursors[ $continuation ] ) ) {
					$termination = 'repeated-cursor';
					break;
				}
				if ( $page >= $max_pages ) {
					$termination = 'max-pages';
					break;
				}
				$seen_cursors[ $continuation ] = true;
				$params[ $spec['param'] ]      = $continuation;
			} while ( true );
			if ( $exhaustive ) {
				$pagination[ $tool['name'] ] = array(
					'supported'     => ! empty( $spec ),
					'pages'         => $page,
					'requested_cap' => $per_source,
					'result_count'  => count( $normalized ),
					'continuation'  => $continuation,
					'termination'   => $termination,
				);
				if ( null !== $provider_total_hits ) {
					$pagination[ $tool['name'] ]['provider_total_hits'] = $provider_total_hits;
				}
			}
			$normalization = $last_normalization;

			if ( $debug_plan ) {
				$debug_entries[] = array(
					'server'           => $server_key,
					'provider'         => $provider,
					'tool'             => $tool['name'],
					'params'           => $params,
					'operators'        => $operators,
					'consumed'         => array_values( $consumed ),
					'unmatched'        => array_values( $unmatched_ops ),
					'items_seen'       => (int) ( $normalization['diagnostics']['items_seen'] ?? 0 ),
					'normalized_count' => (int) ( $normalization['diagnostics']['normalized_count'] ?? 0 ),
					'dropped_count'    => (int) ( $normalization['diagnostics']['dropped_count'] ?? 0 ),
					'drop_reasons'     => (array) ( $normalization['diagnostics']['drop_reasons'] ?? array() ),
					'wrapper_key'      => (string) ( $normalization['diagnostics']['wrapper_key'] ?? '' ),
				);
			}

			if ( ! empty( $normalized ) ) {
				$per_tool_results[ $tool['name'] ] = $normalized;
			}
			$tool_outcomes[ $tool['name'] ] = array_filter(
				array(
					'count'         => count( $normalized ),
					'error'         => $tool_error,
					'failure_class' => $tool_failure_class,
					'timed_out'     => $tool_timed_out,
				),
				static fn( $value ) => '' !== $value && false !== $value
			);
		}

		// Round-robin interleave: take the i-th result from each tool in
		// turn. Dedup across tools as we build. Stop once we have enough.
		$all_results = self::interleave_and_dedupe( array_values( $per_tool_results ), $per_source );

		// Keep tool failures visible even when another tool returned partial
		// evidence, especially for timeout diagnostics and narrowing hints.
		$error = ! empty( $errors ) ? implode( '; ', array_values( array_unique( $errors ) ) ) : '';
		if ( ! $any_response && ! empty( $errors ) && ! $timed_out ) {
			$error = 'Empty response from provider search tool(s).';
		}

		// Unmatched operators are those asked for but not consumed by any
		// translator that claimed this provider). When NO translator
		// claimed the provider, every passed operator is unmatched —
		// this lets the orchestrator say e.g. "github exposes search
		// but no translator knows how to translate --from for it"
		// instead of silently ignoring the flag.
		$op_stat = array();
		if ( ! empty( $consumed ) || ! empty( $unmatched_ops ) ) {
			$op_stat = array(
				'consumed'  => array_values( $consumed ),
				'unmatched' => array_values( $unmatched_ops ),
				'had_match' => $had_match,
			);
		}

		return array(
			'results'          => $all_results,
			'error'            => $error,
			'operators'        => $op_stat,
			'debug'            => $debug_entries,
			'pagination'       => $pagination,
			'scope_refusals'   => $scope_refusals,
			// A complete scope refusal performs no provider request. Preserve the
			// existing skipped taxonomy so aggregation cannot report a zero-hit search.
			'skipped'          => ! $any_response && empty( $errors ) && ! empty( $scope_refusals ) ? 'scope-refused' : '',
			'failure_class'    => $failure_class,
			'timed_out'        => $timed_out,
			'window_truncated' => $window_truncated,
			'partial'          => ! empty( $all_results ) && ! empty( $errors ),
			'next_steps'       => $timed_out ? self::timeout_next_steps( $provider, $server_key ) : array(),
			'tools'            => $tool_outcomes,
		);
	}

	/** Add page results while retaining generic normalized identity semantics. */
	private static function append_unique_results( array &$results, array &$seen, array $page_results ): int {
		$new = 0;
		foreach ( $page_results as $item ) {
			$key = self::dedupe_key( $item );
			if ( '' !== $key && isset( $seen[ $key ] ) ) {
				continue;
			}
			if ( '' !== $key ) {
				$seen[ $key ] = true;
			}
			$results[] = $item;
			++$new;
		}
		return $new;
	}

	/** Extract declared totals and continuation from JSON and MCP content wrappers. */
	private static function response_metadata_from_raw( string $raw ): array {
		$data = json_decode( $raw, true, Intelligence_MCP_Limits::JSON_DEPTH );
		if ( ! is_array( $data ) ) {
			return array(
				'continuation'        => '',
				'provider_total_hits' => null,
			);
		}
		if ( is_array( $data['content'] ?? null ) ) {
			foreach ( $data['content'] as $content ) {
				if ( is_array( $content ) && is_string( $content['text'] ?? null ) ) {
					$decoded = json_decode( $content['text'], true, Intelligence_MCP_Limits::JSON_DEPTH );
					if ( is_array( $decoded ) ) {
						$data = $decoded;
						break;
					}
				}
			}
		}
		$continuation = self::first_metadata_scalar( $data, array( 'next_cursor', 'nextCursor', 'page_token', 'next_page_token', 'continuation_token' ) );
		$total        = self::first_metadata_total( $data );
		foreach ( array( 'pagination', 'page_info', 'meta', 'result' ) as $wrapper ) {
			if ( ! is_array( $data[ $wrapper ] ?? null ) ) {
				continue;
			}
			$continuation = '' !== $continuation ? $continuation : self::first_metadata_scalar( $data[ $wrapper ], array( 'next_cursor', 'nextCursor', 'page_token', 'next_page_token', 'continuation_token' ) );
			$total        = null !== $total ? $total : self::first_metadata_total( $data[ $wrapper ] );
		}
		return array(
			'continuation'        => $continuation,
			'provider_total_hits' => $total,
		);
	}

	private static function first_metadata_scalar( array $data, array $keys ): string {
		foreach ( $keys as $key ) {
			if ( isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) && '' !== trim( (string) $data[ $key ] ) ) {
				return (string) $data[ $key ];
			}
		}
		return '';
	}

	private static function first_metadata_total( array $data ): ?int {
		foreach ( array( 'total', 'total_count', 'total_hits', 'total_results' ) as $key ) {
			if ( isset( $data[ $key ] ) && is_numeric( $data[ $key ] ) ) {
				return (int) $data[ $key ];
			}
		}
		return null;
	}

	/**
	 * Interleave results from multiple tools in round-robin order, deduping
	 * as we go, up to a cap.
	 *
	 * Each tool contributes its 1st result before any tool contributes its
	 * 2nd, so the final cut spans all tools evenly. Sequential merge-and-
	 * slice would let a prolific first tool crowd out the rest when the
	 * cap is smaller than the first tool's result count.
	 *
	 * Dedup key priority (generic — no provider-specific keys):
	 *   1. permalink (same URL = same item)
	 *   2. source_type + id
	 *   3. source_type + normalized title fingerprint
	 *
	 * @param array<int, array[]> $per_tool_results Results grouped by tool, in tool-call order.
	 * @param int                 $cap              Maximum combined results to return.
	 * @return array[]
	 */
	private static function interleave_and_dedupe( array $per_tool_results, int $cap ): array {
		if ( empty( $per_tool_results ) ) {
			return array();
		}

		$seen = array();
		$out  = array();

		$max_len = 0;
		foreach ( $per_tool_results as $group ) {
			if ( count( $group ) > $max_len ) {
				$max_len = count( $group );
			}
		}

		for ( $i = 0; $i < $max_len; $i++ ) {
			foreach ( $per_tool_results as $group ) {
				if ( ! isset( $group[ $i ] ) ) {
					continue;
				}
				$r = $group[ $i ];

				$key = self::dedupe_key( $r );
				if ( '' !== $key ) {
					if ( isset( $seen[ $key ] ) ) {
						continue;
					}
					$seen[ $key ] = true;
				}

				$out[] = $r;
				if ( count( $out ) >= $cap ) {
					return $out;
				}
			}
		}

		return $out;
	}

	/**
	 * Build a dedup key for a result, preferring the most reliable signal.
	 *
	 * @param array $r Normalized result.
	 * @return string Key, or empty string when no reliable signal is available.
	 */
	private static function dedupe_key( array $r ): string {
		$permalink = (string) ( $r['permalink'] ?? '' );
		$source    = (string) ( $r['source_type'] ?? '' );
		$id        = (string) ( $r['id'] ?? '' );
		$title     = (string) ( $r['title'] ?? '' );

		if ( '' !== $permalink ) {
			return 'u:' . $permalink;
		}
		if ( '' !== $id ) {
			return 'i:' . $source . ':' . $id;
		}
		if ( '' !== $title ) {
			return 't:' . $source . ':' . md5( strtolower( trim( $title ) ) );
		}
		return '';
	}

	/**
	 * Normalize a connect() result to { results, stats } shape.
	 *
	 * @param mixed $out Value returned by the connect callback.
	 * @return array
	 */
	private static function normalize_connect_result( $out ): array {
		if ( is_array( $out ) && isset( $out['results'] ) && isset( $out['stats'] ) ) {
			return $out;
		}

		return array(
			'results' => array(),
			'stats'   => array(),
		);
	}
}
