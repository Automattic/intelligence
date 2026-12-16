<?php
/**
 * Intelligence Source Inventory
 *
 * Presents the full search/read source surface: local lanes, persisted
 * subscriptions, first-party searchable abilities, and MCP-backed providers.
 * Provider meaning stays discovery-driven; this class only reports generic
 * capabilities and configuration state.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-intelligence-conversation-source.php';

class Intelligence_Source_Inventory {

	/**
	 * Resolve a uniquely configured provider owner without probing other servers.
	 *
	 * Server configurations may declare a provider inventory as `providers` or
	 * `provider_owners`; absent or conflicting declarations deliberately return
	 * empty so callers retain the safe all-server probing behavior.
	 */
	public static function unique_owner( string $provider, string $agent_slug = '' ): string {
		$owners = self::execution_servers( array( $provider ), $agent_slug );
		return 1 === count( $owners ) ? $owners[0] : '';
	}

	/**
	 * Build an explicit provider/server execution plan from configured ownership.
	 *
	 * Returns an empty plan unless every requested provider has a declared owner.
	 * That preserves discovery-based all-server routing when configuration is absent
	 * or ambiguous, while allowing explicit scopes to avoid unrelated health checks.
	 *
	 * @param string[] $providers Provider slugs explicitly requested by the caller.
	 * @param string   $agent_slug Agent slug.
	 * @return string[] Configured server keys to execute.
	 */
	public static function execution_servers( array $providers, string $agent_slug = '' ): array {
		return array_keys( self::execution_plan( $providers, $agent_slug ) );
	}

	/** Resolve user-facing search scopes without changing native provider routing. */
	public static function resolve_search_scopes( array $providers, string $agent_slug = '', string $server_key = '' ): array {
		$resolved             = array();
		$server_config_loader = explode( ' ', 'Intelligence_Context_Client all_server_configs' );
		$servers              = is_callable( $server_config_loader ) ? call_user_func( $server_config_loader, $agent_slug ) : array();
		foreach ( $servers as $server => $config ) {
			if ( '' !== $server_key && $server_key !== $server ) {
				continue;
			}
			foreach ( (array) ( $config['search_provider_aliases'] ?? array() ) as $alias => $provider ) {
				$alias    = strtolower( trim( (string) $alias ) );
				$provider = strtolower( trim( (string) $provider ) );
				if ( '' !== $alias && '' !== $provider ) {
					$resolved[ $alias ] = $provider;
				}
			}
		}

		foreach ( $providers as $provider ) {
			$provider = strtolower( trim( (string) $provider ) );
			if ( '' !== $provider ) {
				$resolved[ $provider ] = $resolved[ $provider ] ?? $provider;
			}
		}

		return $resolved;
	}

	/**
	 * Build explicit server/provider targets from configured ownership.
	 *
	 * @param string[] $providers Provider slugs explicitly requested by the caller.
	 * @param string   $agent_slug Agent slug.
	 * @return array<string,string[]> Server keys mapped to requested provider slugs.
	 */
	public static function execution_plan( array $providers, string $agent_slug = '' ): array {
		$providers            = array_values( array_unique( array_filter( array_map( static fn( $provider ): string => strtolower( trim( (string) $provider ) ), $providers ) ) ) );
		$server_config_loader = explode( ' ', 'Intelligence_Context_Client all_server_configs' );
		if ( empty( $providers ) || ! is_callable( $server_config_loader ) ) {
			return array();
		}

		$owners = array_fill_keys( $providers, array() );
		foreach ( call_user_func( $server_config_loader, $agent_slug ) as $server => $config ) {
			$aliases  = self::resolve_search_scopes( $providers, $agent_slug, (string) $server );
			$declared = $config['provider_owners'] ?? $config['providers'] ?? array();
			if ( is_string( $declared ) ) {
				$declared = explode( ',', $declared );
			}
			if ( ! is_array( $declared ) ) {
				continue;
			}
			$is_list = array_is_list( $declared );
			foreach ( $declared as $key => $value ) {
				$candidate = strtolower( trim( (string) ( $is_list ? $value : $key ) ) );
				foreach ( $providers as $requested ) {
					$native = $aliases[ $requested ] ?? $requested;
					if ( $native === $candidate ) {
						$owners[ $requested ][] = array(
							'server'   => (string) $server,
							'provider' => $native,
						);
					}
				}
			}
		}

		$plan = array();
		foreach ( $owners as $provider => $provider_owners ) {
			if ( empty( $provider_owners ) ) {
				return array();
			}
			foreach ( $provider_owners as $owner ) {
				$plan[ $owner['server'] ][] = $owner['provider'];
			}
		}

		foreach ( $plan as $server => $server_providers ) {
			$plan[ $server ] = array_values( array_unique( $server_providers ) );
		}

		return $plan;
	}

	/**
	 * Local Intelligence-owned lanes.
	 *
	 * @var array<string,array<string,mixed>>
	 */
	private const LOCAL_SOURCES = array(
		'wiki'   => array(
			'label' => 'Wiki',
			'read'  => true,
		),
		'memory' => array(
			'label' => 'Memory',
			'read'  => true,
		),
	);

	/**
	 * Build a unified inventory of available Intelligence search/read lanes.
	 *
	 * @param string $agent_slug Agent slug.
	 * @param array  $options    Inventory options.
	 * @return array{success:bool,rows:array<int,array>,servers:array,errors:array}
	 */
	public static function get( string $agent_slug = '', array $options = array() ): array {
		$agent_slug  = class_exists( 'Intelligence_Config' ) ? Intelligence_Config::resolve_slug( $agent_slug ) : $agent_slug;
		$server_key  = (string) ( $options['server'] ?? '' );
		$provider    = strtolower( (string) ( $options['provider'] ?? '' ) );
		$kind_filter = self::normalize_filter_list( $options['kind'] ?? array() );
		$check_tools = ! array_key_exists( 'check_tools', $options ) || (bool) $options['check_tools'];

		$rows   = array();
		$errors = array();

		foreach ( self::local_rows() as $row ) {
			self::append_row( $rows, $row, $provider, $kind_filter );
		}

		foreach ( self::ability_rows() as $row ) {
			self::append_row( $rows, $row, $provider, $kind_filter );
		}

		$subscriptions = Intelligence_Sources::configured_subscriptions( $agent_slug );
		foreach ( self::subscription_rows( $subscriptions ) as $row ) {
			self::append_row( $rows, $row, $provider, $kind_filter );
		}

		$remote = self::remote_rows( $agent_slug, $server_key, $provider, $check_tools );
		$rows   = self::reconcile_subscription_availability( $rows, $remote['rows'] );
		foreach ( $remote['rows'] as $row ) {
			self::append_row( $rows, $row, $provider, $kind_filter );
		}

		if ( ! empty( $remote['errors'] ) ) {
			$errors = array_merge( $errors, $remote['errors'] );
		}

		$result = array(
			'success' => empty( $errors ),
			'rows'    => self::sort_rows( $rows ),
			'servers' => $remote['servers'],
			'errors'  => $errors,
		);

		// Diagnostics can echo configured values (connection errors, URLs): scrub credentials.
		if ( class_exists( 'Intelligence_Config_Redaction' ) && self::has_callable_method( 'Intelligence_Context_Client', 'all_server_configs' ) ) {
			$secrets = Intelligence_Config_Redaction::secret_values( (array) Intelligence_Context_Client::all_server_configs( $agent_slug ) );
			$result  = Intelligence_Config_Redaction::scrub( $result, $secrets );
		}

		return $result;
	}

	/**
	 * Make persisted subscriptions reflect the live provider capability checked in
	 * this inventory request. A subscription is configuration, not evidence that
	 * its provider can currently execute a search.
	 *
	 * @param array<int,array> $rows        Existing local, ability, and subscription rows.
	 * @param array<int,array> $remote_rows Live MCP provider rows.
	 * @return array<int,array>
	 */
	private static function reconcile_subscription_availability( array $rows, array $remote_rows ): array {
		$coverage = array();
		foreach ( $remote_rows as $remote_row ) {
			$provider = (string) ( $remote_row['provider'] ?? '' );
			if ( '' === $provider ) {
				continue;
			}
			$coverage[ $provider ][] = $remote_row;
		}

		foreach ( $rows as &$row ) {
			if ( 'subscription' !== (string) ( $row['kind'] ?? '' ) ) {
				continue;
			}
			$provider = (string) ( $row['provider'] ?? '' );
			if ( empty( $coverage[ $provider ] ) ) {
				continue;
			}

			$provider_rows = $coverage[ $provider ];
			if ( ! empty( array_filter( $provider_rows, static fn( array $provider_row ): bool => ! empty( $provider_row['search'] ) ) ) ) {
				continue;
			}

			$discovery_failed = array_values( array_filter( $provider_rows, static fn( array $provider_row ): bool => 'discovery-failed' === (string) ( $provider_row['status'] ?? '' ) ) );
			$load_failed      = array_values( array_filter( $provider_rows, static fn( array $provider_row ): bool => 'load-failed' === (string) ( $provider_row['status'] ?? '' ) ) );
			$row['search']    = false;
			if ( ! empty( $discovery_failed ) ) {
				$row['status']   = 'discovery-failed';
				$row['details'] .= ' Provider discovery failed; search is unavailable.';
			} elseif ( ! empty( $load_failed ) ) {
				$row['status']   = 'load-failed';
				$row['details'] .= ' Provider tool loading failed; search is unavailable.';
			} else {
				$row['status']   = 'raw-only';
				$row['details'] .= ' The live provider exposes no search tool.';
			}
		}
		unset( $row );

		return $rows;
	}

	/**
	 * Local source inventory rows.
	 *
	 * @return array<int,array>
	 */
	private static function local_rows(): array {
		$rows = array();
		foreach ( self::LOCAL_SOURCES as $slug => $meta ) {
			$rows[] = array(
				'id'           => $slug,
				'kind'         => 'local',
				'name'         => $slug,
				'label'        => (string) $meta['label'],
				'provider'     => '',
				'server'       => '',
				'status'       => 'available',
				'search'       => true,
				'read'         => $meta['read'],
				'configured'   => true,
				'dynamic'      => false,
				'subscription' => null,
				'details'      => 'Local Intelligence source.',
			);
		}

		return $rows;
	}

	/** Report the bundled conversation source even when Agents API is inactive. */
	public static function conversation_row(): array {
		$search = Intelligence_Conversation_Source::is_searchable();
		$read   = null !== Intelligence_Conversation_Source::ability( Intelligence_Conversation_Source::READ_ABILITY );
		$slug   = Intelligence_Conversation_Source::SLUG;
		return array(
			'id'           => 'ability/' . $slug,
			'kind'         => 'ability',
			'name'         => $slug,
			'label'        => Intelligence_Conversation_Source::LABEL,
			'provider'     => $slug,
			'server'       => '',
			'status'       => $search ? 'available' : 'not-configured',
			'search'       => $search,
			'read'         => $search && $read,
			'configured'   => $search,
			'dynamic'      => false,
			'subscription' => null,
			'details'      => $search ? 'Owner-scoped Agents API conversation history.' : 'Requires Agents API conversation search and a searchable conversation store.',
		);
	}

	/**
	 * First-party searchable ability rows.
	 *
	 * @return array<int,array>
	 */
	private static function ability_rows(): array {
		$rows = array( self::conversation_row() );
		if ( ! class_exists( 'Intelligence_Search_Abilities' ) ) {
			return $rows;
		}

		foreach ( Intelligence_Search_Abilities::discover() as $candidate ) {
			$slug = (string) ( $candidate['slug'] ?? '' );
			if ( '' === $slug || Intelligence_Conversation_Source::SLUG === $slug ) {
				continue;
			}

			$rows[] = array(
				'id'           => 'ability/' . $slug,
				'kind'         => 'ability',
				'name'         => $slug,
				'label'        => (string) ( $candidate['label'] ?? self::label_from_slug( $slug ) ),
				'provider'     => $slug,
				'server'       => '',
				'status'       => 'searchable',
				'search'       => true,
				'read'         => false,
				'configured'   => true,
				'dynamic'      => false,
				'subscription' => null,
				'details'      => 'First-party Intelligence ability source.',
			);
		}

		return $rows;
	}

	/**
	 * Persisted subscription rows.
	 *
	 * @param array<int,array> $subscriptions Configured subscriptions.
	 * @return array<int,array>
	 */
	private static function subscription_rows( array $subscriptions ): array {
		$rows = array();
		foreach ( $subscriptions as $subscription ) {
			$provider = (string) ( $subscription['provider'] ?? '' );
			$type     = (string) ( $subscription['type'] ?? '' );
			$target   = (string) ( $subscription['target'] ?? '' );
			if ( '' === $provider || '' === $type || '' === $target ) {
				continue;
			}

			$rows[] = array(
				'id'           => 'subscription/' . $provider . '/' . $type . '/' . $target,
				'kind'         => 'subscription',
				'name'         => $provider . ':' . $target,
				'label'        => self::source_label( $provider ),
				'provider'     => $provider,
				'server'       => '',
				'status'       => 'configured',
				'search'       => true,
				'read'         => self::has_read_resolver( $provider ),
				'configured'   => true,
				'dynamic'      => false,
				'subscription' => array(
					'provider' => $provider,
					'type'     => $type,
					'target'   => $target,
				),
				'details'      => sprintf( 'Persisted %s subscription: %s.', $type, $target ),
			);
		}

		return $rows;
	}

	/**
	 * Remote MCP provider rows.
	 *
	 * @param string $agent_slug  Agent slug.
	 * @param string $server_key  Optional server filter.
	 * @param string $provider_filter Optional provider filter.
	 * @param bool   $check_tools Whether to load provider tools.
	 * @return array{rows:array<int,array>,servers:array,errors:array}
	 */
	private static function remote_rows( string $agent_slug, string $server_key, string $provider_filter, bool $check_tools ): array {
		$servers = Intelligence_Context_Client::all_server_configs( $agent_slug );
		if ( empty( $servers ) ) {
			return array(
				'rows'    => array(),
				'servers' => array(),
				'errors'  => array(),
			);
		}

		$rows     = array();
		$callback = function ( $client, array $available_providers, string $active_server ) use ( $agent_slug, $provider_filter, $check_tools ) {
			$server_rows = array();
			$providers   = array_values( array_unique( array_filter( array_map( 'strval', $available_providers ) ) ) );

			if ( '' !== $provider_filter && empty( $providers ) ) {
				$providers = array( $provider_filter );
			} elseif ( '' !== $provider_filter ) {
				$providers = array_values( array_filter(
					$providers,
					static fn( string $provider ): bool => strtolower( $provider ) === $provider_filter
				) );
			}

			foreach ( $providers as $provider ) {
				$coverage = self::remote_provider_coverage( $client, $provider, $agent_slug, $active_server, $check_tools );
				$status   = self::status_from_coverage( $coverage );

				$server_rows[] = array(
					'id'           => 'mcp/' . $active_server . '/' . $provider,
					'kind'         => 'mcp-provider',
					'name'         => $provider,
					'label'        => self::source_label( $provider ),
					'provider'     => $provider,
					'server'       => $active_server,
					'status'       => $status,
					'search'       => (bool) ( $coverage['search'] ?? false ),
					'read'         => (bool) ( $coverage['read'] ?? false ),
					'configured'   => false,
					'dynamic'      => true,
					'subscription' => null,
					'capabilities' => $coverage,
					'details'      => self::coverage_details( $coverage ),
				);
			}

			return array(
				'success' => true,
				'rows'    => $server_rows,
			);
		};

		$run_callback = static fn() => Intelligence_Context_Client::connect_all( $callback, $agent_slug, $server_key );
		$run          = self::has_callable_method( 'Intelligence_Context_Client', 'without_cli_logs' )
			? Intelligence_Context_Client::without_cli_logs( $run_callback )
			: $run_callback();

		$errors = array();
		foreach ( (array) ( $run['results'] ?? array() ) as $outcome ) {
			if ( is_array( $outcome['rows'] ?? null ) ) {
				$rows = array_merge( $rows, $outcome['rows'] );
			}
		}

		foreach ( (array) ( $run['servers'] ?? array() ) as $key => $info ) {
			if ( empty( $info['success'] ) ) {
				$errors[] = sprintf( '%s: %s', (string) $key, (string) ( $info['error'] ?? 'connection failed' ) );
			}
		}

		if ( empty( $run['servers'] ) && ! empty( $run['error'] ) ) {
			$errors[] = (string) $run['error'];
		}

		return array(
			'rows'    => $rows,
			'servers' => (array) ( $run['servers'] ?? array() ),
			'errors'  => $errors,
		);
	}

	/**
	 * Inspect one MCP provider's generic capabilities.
	 *
	 * @param mixed  $client Connected client.
	 * @param string    $provider Provider slug.
	 * @param string    $agent_slug Agent slug.
	 * @param string    $server_key Server key.
	 * @param bool      $check_tools Whether to load tools.
	 * @return array<string,mixed>
	 */
	private static function remote_provider_coverage( $client, string $provider, string $agent_slug, string $server_key, bool $check_tools ): array {
		$coverage = array(
			'search'              => false,
			'read'                => self::has_read_resolver( $provider ),
			'search_tools'        => 0,
			'read_tools'          => 0,
			'raw_tools'           => 0,
			'operator_translator' => self::has_operator_translator( $provider ),
			'read_resolver'       => self::has_read_resolver( $provider ),
		);

		if ( ! $check_tools ) {
			$coverage['search'] = true;
			return $coverage;
		}

		$tools = Intelligence_Context_Client::load_provider( $client, $provider, 30.0, 1, $agent_slug, $server_key );
		if ( isset( $tools['error'] ) ) {
			$coverage['error'] = (string) $tools['error'];
			return $coverage;
		}

		$search_tools = class_exists( 'Intelligence_Provider_Tool_Resolver' )
			? Intelligence_Provider_Tool_Resolver::pick( $tools, Intelligence_Provider_Tool_Resolver::INTENT_SEARCH )
			: array();
		$read_tools   = class_exists( 'Intelligence_Provider_Tool_Resolver' )
			? self::unique_tools_by_name( array_merge(
				Intelligence_Provider_Tool_Resolver::pick( $tools, Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_ID ),
				Intelligence_Provider_Tool_Resolver::pick( $tools, Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_URL )
			) )
			: array();

		$coverage['search_tools'] = count( $search_tools );
		$coverage['read_tools']   = count( $read_tools );
		$coverage['raw_tools']    = max( 0, count( self::named_tools( $tools ) ) - count( self::unique_tools_by_name( array_merge( $search_tools, $read_tools ) ) ) );
		$coverage['search']       = count( $search_tools ) > 0;
		$coverage['read']         = count( $read_tools ) > 0 || ! empty( $coverage['read_resolver'] );

		return $coverage;
	}

	/**
	 * Convert capability booleans into a status label.
	 *
	 * @param array $coverage Capability map.
	 * @return string
	 */
	private static function status_from_coverage( array $coverage ): string {
		if ( ! empty( $coverage['error'] ) ) {
			return 'load-failed';
		}
		if ( ! empty( $coverage['search'] ) && ! empty( $coverage['read'] ) ) {
			return 'searchable-readable';
		}
		if ( ! empty( $coverage['search'] ) ) {
			return 'searchable';
		}
		if ( ! empty( $coverage['read'] ) ) {
			return 'readable';
		}

		return 'available';
	}

	/**
	 * Human-readable capability details.
	 *
	 * @param array $coverage Capability map.
	 * @return string
	 */
	private static function coverage_details( array $coverage ): string {
		if ( ! empty( $coverage['error'] ) ) {
			return 'Provider exposed by MCP server, but tool loading failed: ' . (string) $coverage['error'];
		}

		return sprintf(
			'MCP-backed provider; search tools: %d, read tools: %d, read resolver: %s, operator translator: %s.',
			(int) ( $coverage['search_tools'] ?? 0 ),
			(int) ( $coverage['read_tools'] ?? 0 ),
			! empty( $coverage['read_resolver'] ) ? 'yes' : 'no',
			! empty( $coverage['operator_translator'] ) ? 'yes' : 'no'
		);
	}

	/**
	 * Append a row if it matches filters.
	 *
	 * @param array<int,array> $rows Rows accumulator.
	 * @param array            $row Candidate row.
	 * @param string           $provider_filter Provider filter.
	 * @param string[]         $kind_filter Kind filter.
	 */
	private static function append_row( array &$rows, array $row, string $provider_filter, array $kind_filter ): void {
		if ( '' !== $provider_filter && strtolower( (string) ( $row['provider'] ?? $row['name'] ?? '' ) ) !== $provider_filter ) {
			return;
		}
		if ( ! empty( $kind_filter ) && ! in_array( (string) ( $row['kind'] ?? '' ), $kind_filter, true ) ) {
			return;
		}

		$rows[] = $row;
	}

	/**
	 * Sort rows by broad usefulness.
	 *
	 * @param array<int,array> $rows Rows.
	 * @return array<int,array>
	 */
	private static function sort_rows( array $rows ): array {
		$order = array(
			'local'        => 10,
			'subscription' => 20,
			'mcp-provider' => 30,
			'ability'      => 40,
		);

		usort( $rows, static function ( array $a, array $b ) use ( $order ): int {
			$ak = $order[ (string) ( $a['kind'] ?? '' ) ] ?? 99;
			$bk = $order[ (string) ( $b['kind'] ?? '' ) ] ?? 99;
			if ( $ak !== $bk ) {
				return $ak <=> $bk;
			}

			return strcmp( (string) ( $a['id'] ?? '' ), (string) ( $b['id'] ?? '' ) );
		} );

		return $rows;
	}

	/**
	 * Normalize comma-separated or array filters.
	 *
	 * @param mixed $value Filter input.
	 * @return string[]
	 */
	private static function normalize_filter_list( $value ): array {
		if ( is_string( $value ) ) {
			$value = explode( ',', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}

		return array_values( array_unique( array_filter( array_map( static fn( $item ): string => trim( (string) $item ), $value ) ) ) );
	}

	/**
	 * Whether a provider has an operator translator.
	 *
	 * @param string $provider Provider slug.
	 * @return bool
	 */
	private static function has_operator_translator( string $provider ): bool {
		if ( ! class_exists( 'Intelligence_Search_Operator_Translator' ) ) {
			return false;
		}

		$result = Intelligence_Search_Operator_Translator::apply( $provider, '', array() );
		return ! empty( $result['had_match'] );
	}

	/**
	 * Whether a provider has URL read resolvers.
	 *
	 * @param string $provider Provider slug.
	 * @return bool
	 */
	private static function has_read_resolver( string $provider ): bool {
		if ( ! class_exists( 'Intelligence_Read_Url_Matchers' ) ) {
			return false;
		}

		foreach ( Intelligence_Read_Url_Matchers::all_resolvers() as $resolver ) {
			if ( strtolower( (string) ( $resolver['provider'] ?? '' ) ) === strtolower( $provider ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Return named tool definitions.
	 *
	 * @param array $tools Tool definitions.
	 * @return array<int,array>
	 */
	private static function named_tools( array $tools ): array {
		return array_values( array_filter( $tools, static function ( $tool ) {
			return is_array( $tool ) && '' !== (string) ( $tool['name'] ?? '' );
		} ) );
	}

	/**
	 * Deduplicate tool lists by declared name.
	 *
	 * @param array $tools Tool definitions.
	 * @return array<int,array>
	 */
	private static function unique_tools_by_name( array $tools ): array {
		$seen = array();
		$out  = array();
		foreach ( $tools as $tool ) {
			$name = is_array( $tool ) ? (string) ( $tool['name'] ?? '' ) : '';
			if ( '' === $name || isset( $seen[ $name ] ) ) {
				continue;
			}
			$seen[ $name ] = true;
			$out[]         = $tool;
		}

		return $out;
	}

	/**
	 * Human label fallback.
	 *
	 * @param string $slug Slug.
	 * @return string
	 */
	private static function label_from_slug( string $slug ): string {
		return ucwords( str_replace( array( '-', '_' ), ' ', $slug ) );
	}

	/**
	 * Return a source label with a fallback for standalone smoke tests.
	 *
	 * @param string $source Source slug.
	 * @return string
	 */
	private static function source_label( string $source ): string {
		if ( class_exists( 'Intelligence_Sources' ) && self::has_callable_method( 'Intelligence_Sources', 'label_for' ) ) {
			return Intelligence_Sources::label_for( $source );
		}

		return self::label_from_slug( $source );
	}

	/**
	 * Check a method dynamically so older soft-dependency versions still degrade.
	 *
	 * @param string $class_name Class name.
	 * @param string $method     Method name.
	 */
	private static function has_callable_method( string $class_name, string $method ): bool {
		return is_callable( array( $class_name, $method ) );
	}
}
