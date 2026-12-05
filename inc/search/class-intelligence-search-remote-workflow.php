<?php
/**
 * Agents API workflow adapter for explicitly selected remote search targets.
 *
 * Intelligence owns the target request and its normalized output. This adapter
 * only compiles those requests into generic workflow branches and exposes the
 * request-controller operation identity to callers.
 *
 * @package Intelligence\Search
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Search_Remote_Workflow {

	/** Opaque Agents API runtime key that scopes this plugin's workflow runs (Automattic/agents-api#567). */
	public const RUNTIME_KEY = 'intelligence';

	/** @var \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Request_Controller|null */
	private static $controller = null;

	/** Whether the installed soft dependency exposes the complete substrate. */
	public static function available( array $opts = array() ): bool {
		if ( ! empty( $opts['_intelligence_workflow_branch'] ) ) {
			return false;
		}

		return class_exists( '\\AgentsAPI\\AI\\Workflows\\WP_Agent_Workflow_Request_Controller' )
			&& class_exists( '\\AgentsAPI\\AI\\Workflows\\WP_Agent_Workflow_Spec' )
			&& class_exists( '\\AgentsAPI\\AI\\Workflows\\WP_Agent_Workflow_Runner' )
			&& class_exists( '\\AgentsAPI\\AI\\Workflows\\WP_Agent_Workflow_Run_Awaiter' )
			&& class_exists( '\\AgentsAPI\\AI\\Workflows\\WP_Agent_Workflow_Run_Result' )
			&& interface_exists( '\\AgentsAPI\\AI\\Workflows\\WP_Agent_Workflow_Run_Recorder' )
			&& function_exists( '\\AgentsAPI\\AI\\Workflows\\register_workflow_step_type' )
			// Without an async branch executor, Agents API correctly falls back to
			// in-process work; Intelligence keeps its established bounded sync path.
			&& function_exists( 'as_enqueue_async_action' )
			&& apply_filters( 'wp_agent_workflow_step_executor', null, array( 'type' => 'parallel' ), array() ) instanceof \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Branch_Executor;
	}

	/**
	 * Start/reconnect explicit provider branches through the request controller.
	 *
	 * @param string   $query Query.
	 * @param array    $opts Search options.
	 * @param callable $fallback Existing synchronous dispatcher.
	 * @return array
	 */
	public static function search( string $query, array $opts, callable $fallback ): array {
		// Public/anonymous callers have no durable principal to bind a capability
		// to, so keep their existing safe, non-resumable bounded search path.
		if ( class_exists( 'Intelligence_Search_Continuations' ) && null === Intelligence_Search_Continuations::principal() ) {
			return $fallback();
		}
		$operation_id = self::operation_id( $query, $opts );
		try {
			return self::start( $query, $opts, $fallback, $operation_id );
		} catch ( \Throwable $e ) {
			return self::admission_failure( $e, $query, $operation_id );
		}
	}

	/** Start a remote workflow after the public boundary has installed fatal degradation. */
	private static function start( string $query, array $opts, callable $fallback, string $operation_id ): array {
		$controller = self::controller();
		if ( null === $controller ) {
			return self::unavailable( 'workflow_controller_unavailable' );
		}

		$plan = self::targets( $opts );
		if ( empty( $plan['targets'] ) ) {
			return array(
				'results' => array(),
				'stats'   => $plan['stats'],
			);
		}

		// One branch per server. A branch runs all of its server's providers
		// concurrently (Intelligence_Search_Remote::search_provider_lanes), so a
		// drain that executes branches one at a time still overlaps providers.
		$by_server = array();
		foreach ( $plan['targets'] as $target ) {
			$by_server[ $target['server'] ][] = $target['provider'];
		}
		$branches = array();
		foreach ( $by_server as $server => $providers ) {
			$server     = (string) $server;
			$target_id  = hash(
				'sha256',
				(string) wp_json_encode(
					array(
						'server'    => $server,
						'providers' => $providers,
					)
				)
			);
			$branches[] = array(
				'role'                    => 'target-' . substr( $target_id, 0, 24 ),
				'goal_focus'              => 'Search one server\'s remote providers within a bounded budget.',
				'shared_context_contract' => 'Use the immutable request context.',
				'expected_output'         => array( 'shape' => 'Intelligence remote search response' ),
				'required'                => false,
				'continue_on_error'       => true,
				'steps'                   => array(
					array(
						'id'        => 'search-' . substr( $target_id, 0, 24 ),
						'type'      => 'intelligence_remote_search',
						'query'     => $query,
						'server'    => $server,
						'provider'  => implode( ',', $providers ),
						'providers' => $providers,
						'options'   => $opts,
					),
				),
			);
		}

		$spec = \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Spec::from_array(
			array(
				'id'       => 'intelligence/remote-search',
				'version'  => '1',
				'inputs'   => array(),
				'triggers' => array( array( 'type' => 'on_demand' ) ),
				'steps'    => array(
					array(
						'id'       => 'remote-targets',
						'type'     => 'parallel',
						'context'  => array(),
						'branches' => $branches,
					),
				),
			)
		);
		if ( is_wp_error( $spec ) ) {
			return $fallback();
		}
		$response = $controller->start(
			$operation_id,
			$spec,
			array(),
			array(
				'runtime' => self::RUNTIME_KEY,
				'await'   => array( 'time_limit_ms' => max( 0, min( 20000, (int) ( $opts['workflow_wait_ms'] ?? 5000 ) ) ) ),
			)
		);
		if ( is_wp_error( $response ) ) {
			return self::unavailable( 'workflow_controller_failed: ' . $response->get_error_message(), $plan['stats'] );
		}
		$reconnectable    = ! empty( $response['reconnectable'] );
		$out              = self::collect( (array) ( $response['result'] ?? array() ) );
		$out['stats']     = array_merge( self::pending_stats( $plan['targets'], $response ), $plan['stats'], $out['stats'] );
		$out['operation'] = self::with_drain_diagnostic(
			array(
				'id'            => $response['operation_id'] ?? $operation_id,
				'run_id'        => $response['run_id'] ?? '',
				'status'        => $response['status'] ?? 'running',
				'reconnectable' => $reconnectable,
				'cancelable'    => $reconnectable,
			),
			$response
		);
		if ( class_exists( 'Intelligence_Search_Continuations' ) && $reconnectable ) {
			$token = Intelligence_Search_Continuations::create( (string) $out['operation']['id'], $query, $opts, $out['operation'], (array) ( $opts['_intelligence_initial_results'] ?? array() ), (array) ( $opts['_intelligence_initial_stats'] ?? array() ) );
			if ( '' !== $token ) {
				$out['operation']['id']           = $token;
				$out['operation']['continuation'] = $token;
			} else {
				$out['stats']['_remote_workflow:continuation'] = array(
					'count'         => 0,
					'error'         => 'continuation_persistence_failed',
					'failure_class' => 'persistence',
				);
				unset( $out['operation'] ); // Do not expose an unowned, non-durable controller ID.
			}
		}
		return $out;
	}

	/** Register the consumer-owned workflow step without adding Intelligence semantics upstream. */
	public static function register(): void {
		if ( ! self::available( array( 'providers' => array( 'probe' ) ) ) || ! function_exists( 'add_filter' ) ) {
			return;
		}
		\AgentsAPI\AI\Workflows\register_workflow_step_type(
			'intelligence_remote_search',
			array(
				'handler'  => array( __CLASS__, 'run_branch' ),
				'required' => array( 'provider' ),
			)
		);
		add_filter(
			'wp_agent_workflow_run_recorder',
			array( __CLASS__, 'resolve_recorder' ),
			10,
			3
		);
	}

	/**
	 * Scoped recorder resolution (Automattic/agents-api#567): answer only for
	 * runs this plugin owns, so other runtimes on the same site resolve their own.
	 *
	 * @param mixed  $recorder Recorder resolved by an earlier hook, if any.
	 * @param string $runtime  Owning runtime key stamped on the run.
	 * @param string $run_id   Run being resolved.
	 * @return mixed
	 */
	public static function resolve_recorder( $recorder, $runtime = '', $run_id = '' ) {
		unset( $run_id );
		if ( self::RUNTIME_KEY === $runtime ) {
			return self::recorder();
		}
		return $recorder;
	}

	/** Execute one isolated provider target inside an Agents API branch. */
	public static function run_branch( array $step, array $context ): array {
		unset( $context );
		$options                                  = is_array( $step['options'] ?? null ) ? $step['options'] : array();
		$options['providers']                     = is_array( $step['providers'] ?? null )
			? array_values( array_map( 'strval', $step['providers'] ) )
			: array( (string) ( $step['provider'] ?? '' ) );
		$options['server_key']                    = (string) ( $step['server'] ?? '' );
		$options['_intelligence_workflow_branch'] = true;
		return Intelligence_Search_Remote::search( (string) ( $step['query'] ?? '' ), $options );
	}

	/** Cancel an exposed remote operation when the request controller is available. */
	public static function cancel( string $operation_id ): array|\WP_Error {
		if ( class_exists( 'Intelligence_Search_Continuations' ) && 43 === strlen( $operation_id ) ) {
			$controller = self::controller();
			return null === $controller ? new \WP_Error( 'intelligence_search_continuation_unavailable', 'Search continuation storage is unavailable.' ) : Intelligence_Search_Continuations::cancel( $operation_id, $controller );
		}
		if ( ! self::owns_operation( $operation_id ) ) {
			return new \WP_Error( 'intelligence_remote_operation_forbidden', 'The remote workflow operation belongs to a different principal session.' );
		}
		$controller = self::controller();
		if ( null === $controller ) {
			return new \WP_Error( 'intelligence_remote_operation_unavailable', 'Remote workflow control is unavailable.' );
		}
		$response = $controller->cancel( $operation_id );
		if ( ! is_array( $response ) ) {
			return $response;
		}
		return self::operation_response( $response, $operation_id );
	}

	/** Return reconnectable state for a previously returned operation identity. */
	public static function status( string $operation_id, int $wait = 0 ): array|\WP_Error {
		if ( class_exists( 'Intelligence_Search_Continuations' ) && 43 === strlen( $operation_id ) ) {
			return self::continue( $operation_id, $wait );
		}
		if ( ! self::owns_operation( $operation_id ) ) {
			return new \WP_Error( 'intelligence_remote_operation_forbidden', 'The remote workflow operation belongs to a different principal session.' );
		}
		$controller = self::controller();
		if ( null === $controller ) {
			return new \WP_Error( 'intelligence_remote_operation_unavailable', 'Remote workflow control is unavailable.' );
		}
		$wait = max( 0, min( 20, $wait ) );
		if ( 0 !== $wait ) {
			$response = $controller->reconnect( $operation_id, array( 'await' => array( 'time_limit_ms' => $wait * 1000 ) ) );
		} else {
			$response = $controller->get_status( $operation_id );
			// Background reconciliation has already completed this run, but the
			// request controller has not yet recorded its terminal response.
			if ( is_array( $response ) && empty( $response['terminal'] ) ) {
				$run = self::recorder()->find( (string) ( $response['run_id'] ?? '' ) );
				if ( null !== $run && self::terminal_run( $run ) ) {
					$response = $controller->reconnect( $operation_id );
				}
			}
		}
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		return self::operation_response( $response, $operation_id );
	}

	/** Resume an authorized opaque continuation; a zero wait performs no advance. */
	public static function continue( string $token, int $wait = 0 ): array|\WP_Error {
		if ( ! class_exists( 'Intelligence_Search_Continuations' ) ) {
			return new \WP_Error( 'intelligence_search_continuation_unavailable', 'Search continuation storage is unavailable.' );
		}
		$controller = self::controller();
		if ( null === $controller ) {
			return new \WP_Error( 'intelligence_search_continuation_unavailable', 'Remote workflow control is unavailable.' );
		}
		$out = Intelligence_Search_Continuations::resume(
			$token,
			$wait,
			$controller,
			static function ( array $out, array $state ): array {
				$response = (array) ( $out['_controller_response'] ?? array() );
				$run      = self::recorder()->find( (string) ( $response['run_id'] ?? '' ) );
				if ( null === $run || ! class_exists( 'Intelligence_Search' ) ) {
					$out['success']                          = false;
					$out['stats']['_remote_workflow:status'] = array(
						'count'         => 0,
						'error'         => 'workflow_run_unavailable',
						'failure_class' => 'workflow',
					);
					return $out;
				}
				$record             = $run->to_array();
				$collected          = self::collect( (array) ( $record['output'] ?? array() ) );
				$merged             = self::merge( (array) ( $state['initial_results'] ?? array() ), (array) ( $state['initial_stats'] ?? array() ), $collected['results'], $collected['stats'] );
				$final              = Intelligence_Search::finalize( (string) ( $state['query'] ?? '' ), (array) ( $state['opts'] ?? array() ), $merged['results'], $merged['stats'], $out['remote_operation'] );
				$final['operation'] = $out['operation'];
				return $final;
			},
			// Background workers may finish a run after its request returned. A plain
			// status read then records that terminal outcome, as status() does for
			// operation ids, instead of reporting a finished run as running forever.
			static function ( array $response ): bool {
				$run = self::recorder()->find( (string) ( $response['run_id'] ?? '' ) );
				return null !== $run && self::terminal_run( $run );
			}
		);
		if ( is_wp_error( $out ) ) {
			return $out;
		}
		return $out;
	}

	private static function controller(): ?\AgentsAPI\AI\Workflows\WP_Agent_Workflow_Request_Controller {
		if ( null !== self::$controller ) {
			return self::$controller;
		}
		$controller = apply_filters( 'intelligence_search_remote_workflow_controller', null );
		if ( $controller instanceof \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Request_Controller ) {
			self::$controller = $controller;
			return self::$controller;
		}
		$recorder = self::recorder();
		if ( null === $recorder ) {
			return null;
		}
		self::$controller = new \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Request_Controller(
			new \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Runner( $recorder ),
			$recorder,
			new \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Run_Awaiter(),
			'intelligence_remote_search_workflow'
		);
		return self::$controller;
	}

	/** Resolve one recorder instance per request; the filter recreates the same durable store in workers. */
	private static function recorder() {
		if ( ! interface_exists( '\\AgentsAPI\\AI\\Workflows\\WP_Agent_Workflow_Run_Recorder' ) ) {
			return null;
		}

		// The recorder implements an optional interface, so defer its declaration.
		if ( ! class_exists( 'Intelligence_Search_Workflow_Recorder' ) ) {
			require_once __DIR__ . '/class-intelligence-search-workflow-recorder.php';
		}
		return new Intelligence_Search_Workflow_Recorder();
	}

	/** Compile provider discovery into concrete server/provider targets before branch dispatch. */
	/**
	 * Plan one target per (server, provider) for a remote search.
	 *
	 * Broad search uses persisted provider inventory only. With
	 * `$foreground_discovery`, a server whose inventory is unknown gets one
	 * server-wide target (provider '') whose search discovers its providers.
	 *
	 * @return array{targets: array<int,array>, stats: array<string,array>}
	 */
	public static function targets( array $opts, bool $foreground_discovery = false ): array {
		$requested  = array_values( array_unique( array_filter( array_map( 'strval', (array) ( $opts['providers'] ?? array() ) ) ) ) );
		$server_key = (string) ( $opts['server_key'] ?? '' );
		$servers    = Intelligence_Context_Client::all_server_configs( (string) ( $opts['agent_slug'] ?? '' ) );
		if ( '' !== $server_key ) {
			$servers = array_intersect_key( $servers, array_flip( array( $server_key ) ) );
		}
		$targets = array();
		$stats   = array();
		// Broad search uses persisted provider inventory only. Never make foreground
		// connection/discovery work before local results can be returned.
		$cached          = function_exists( 'get_transient' ) ? (array) get_transient( 'intelligence_context_providers_' . (string) ( $opts['agent_slug'] ?? '' ) ) : array();
		$configured      = class_exists( 'Intelligence_Sources' ) ? Intelligence_Sources::configured( (string) ( $opts['agent_slug'] ?? '' ) ) : array();
		$configured_plan = ! empty( $configured ) && class_exists( 'Intelligence_Source_Inventory' )
			? Intelligence_Source_Inventory::execution_plan( $configured, (string) ( $opts['agent_slug'] ?? '' ) )
			: array();
		foreach ( $servers as $server => $config ) {
			$declared_inventory  = $config['provider_owners'] ?? $config['providers'] ?? null;
			$inventory_available = null !== $declared_inventory;
			$inventory           = self::provider_slugs( (array) $declared_inventory );
			if ( ! Intelligence_Context_Client::serves_provider_search( $config ) ) {
				$owned = array_values( array_intersect( $requested, $inventory ) );
				// Only a server that owns a requested provider leaves a gap worth reporting.
				$stats[ $server . ':status' ] = array(
					'count'     => 0,
					'error'     => empty( $owned ) ? '' : 'Server has no load-provider tool, so it cannot search its providers.',
					'server'    => $server,
					'silent'    => empty( $owned ),
					'skipped'   => 'not_searchable',
					'discovery' => array(
						'status'              => 'not_searchable',
						'requested_providers' => $owned,
					),
				);
				continue;
			}
			if ( ! empty( $requested ) ) {
				// The cached aggregate cannot establish which server owns a provider.
				// Do not fan an explicit scope out to servers with unknown inventory.
				$providers = array_values( array_intersect( $requested, $inventory ) );
				if ( ! $inventory_available && '' !== $server_key ) {
					// --server intentionally remains a diagnostic escape hatch when
					// discovery was unavailable for the selected server.
					$providers = $requested;
				}
			} else {
				$providers = $inventory_available ? $inventory : self::provider_slugs( $cached );
			}
			if ( empty( $providers ) ) {
				$server_configured = empty( $configured_plan ) ? $configured : ( $configured_plan[ $server ] ?? array() );
				if ( empty( $requested ) && ! $inventory_available ) {
					$providers = self::provider_slugs( $server_configured );
				}
			}
			if ( empty( $providers ) && empty( $requested ) && ! $inventory_available && $foreground_discovery ) {
				$targets[] = self::target( (string) $server, '' );
				continue;
			}
			foreach ( $providers as $provider ) {
				$targets[] = self::target( (string) $server, (string) $provider );
			}
			if ( ! empty( $requested ) && ! $inventory_available ) {
				$stats[ $server . ':inventory' ] = array(
					'count'     => 0,
					'error'     => 'Provider inventory is unavailable; explicit provider routing requires discovery confirmation.',
					'server'    => $server,
					'discovery' => array(
						'status'               => 'inventory_unavailable',
						'discovered_providers' => array(),
						'requested_providers'  => $requested,
						'override_used'        => '' !== $server_key,
					),
				);
			} elseif ( $inventory_available && empty( $inventory ) ) {
				$stats[ $server . ':inventory' ] = array(
					'count'     => 0,
					'error'     => 'Provider inventory is known to be empty for this server.',
					'server'    => $server,
					'discovery' => array(
						'status'               => 'inventory_empty',
						'discovered_providers' => array(),
						'requested_providers'  => $requested,
					),
				);
			} elseif ( empty( $providers ) && ! empty( $requested ) && $inventory_available ) {
				// A known inventory without the requested provider is out of scope, not
				// a transport failure: this server could never serve the search.
				$stats[ $server . ':status' ] = array(
					'count'     => 0,
					'error'     => 'Server does not expose the requested provider(s).',
					'server'    => $server,
					'silent'    => true,
					'discovery' => array(
						'status'               => 'not_applicable',
						'discovered_providers' => array_slice( $inventory, 0, 25 ),
						'requested_providers'  => $requested,
					),
				);
			} elseif ( empty( $providers ) ) {
				$stats[ $server . ':status' ] = array(
					'count'  => 0,
					'error'  => 'No cached provider inventory is available for asynchronous broad search.',
					'server' => $server,
				);
			} elseif ( empty( $requested ) && ! $inventory_available && ! empty( $configured ) ) {
				$stats[ $server . ':discovery' ] = array(
					'count'     => 0,
					'server'    => $server,
					'silent'    => true,
					'discovery' => array(
						'status'                        => 'cached_inventory_empty',
						'discovered_providers'          => array(),
						'fallback_used'                 => true,
						'fallback_provider_source'      => 'configured_sources',
						'fallback_configured_providers' => array_slice( $providers, 0, 25 ),
					),
				);
			}
		}
		// Unknown inventory only matters when a requested provider is left uncovered.
		// Once other servers serve every requested provider, an undiscovered server
		// is reported quietly instead of as failed coverage.
		if ( ! empty( $requested ) && array() === array_diff( $requested, array_column( $targets, 'provider' ) ) ) {
			foreach ( $stats as $key => $info ) {
				if ( 'inventory_unavailable' === ( $info['discovery']['status'] ?? '' ) ) {
					$stats[ $key ]['silent'] = true;
				}
			}
		}
		return array(
			'targets' => $targets,
			'stats'   => $stats,
		);
	}

	/** Build the normalized server/provider tuple used by every branch plan. */
	private static function target( string $server, string $provider ): array {
		return array(
			'server'   => $server,
			'provider' => $provider,
		);
	}

	/** Normalize list, slug-keyed inventory, and metadata-wrapped provider cache shapes. */
	private static function provider_slugs( array $inventory ): array {
		$slugs = array();
		foreach ( $inventory as $key => $value ) {
			if ( is_string( $value ) ) {
				$slugs[] = $value;
				continue;
			}
			if ( is_string( $key ) && '' !== $key ) {
				$slugs[] = $key;
				continue;
			}
			if ( is_array( $value ) && isset( $value['slug'] ) && is_scalar( $value['slug'] ) ) {
				$slugs[] = (string) $value['slug'];
			}
		}
		return array_values( array_unique( array_filter( array_map( 'trim', $slugs ) ) ) );
	}

	/** A fresh invocation is isolated by principal/session unless the caller intentionally supplies an idempotency key. */
	private static function operation_id( string $query, array $opts ): string {
		$idempotency = trim( (string) ( $opts['idempotency_key'] ?? '' ) );
		$scope       = self::principal_scope();
		if ( '' !== $idempotency ) {
			return 'intelligence-search-' . $scope . '-' . hash( 'sha256', $idempotency );
		}
		$nonce = function_exists( 'wp_generate_uuid4' ) ? wp_generate_uuid4() : uniqid( '', true );
		return 'intelligence-search-' . $scope . '-' . $nonce;
	}

	private static function owns_operation( string $operation_id ): bool {
		return str_starts_with( $operation_id, 'intelligence-search-' . self::principal_scope() . '-' );
	}

	private static function principal_scope(): string {
		if ( class_exists( 'Intelligence_Search_Continuations' ) ) {
			$principal = Intelligence_Search_Continuations::principal();
			if ( null !== $principal ) {
				return $principal['token'];
			}
		}
		$principal = (string) get_current_user_id();
		$session   = (string) wp_get_session_token();
		return hash( 'sha256', $principal . "\0" . $session );
	}

	private static function terminal_run( \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Run_Result $run ): bool {
		return in_array(
			$run->get_status(),
			array(
				\AgentsAPI\AI\Workflows\WP_Agent_Workflow_Run_Result::STATUS_SUCCEEDED,
				\AgentsAPI\AI\Workflows\WP_Agent_Workflow_Run_Result::STATUS_FAILED,
				\AgentsAPI\AI\Workflows\WP_Agent_Workflow_Run_Result::STATUS_SKIPPED,
				\AgentsAPI\AI\Workflows\WP_Agent_Workflow_Run_Result::STATUS_CANCELLED,
			),
			true
		);
	}

	private static function unavailable( string $error, array $stats = array() ): array {
		$stats['_remote_workflow:status'] = array(
			'count'         => 0,
			'error'         => $error,
			'failure_class' => 'workflow',
			'server'        => 'remote-workflow',
		);
		return array(
			'results' => array(),
			'stats'   => $stats,
		);
	}

	/** Convert workflow admission failures into bounded, provider-neutral coverage diagnostics. */
	private static function admission_failure( \Throwable $error, string $query, string $operation_id ): array {
		$message   = self::bounded_message( $error->getMessage() );
		$lock_wait = str_contains( strtolower( $message ), 'lock' )
			&& ( str_contains( strtolower( $message ), 'timed out' ) || str_contains( strtolower( $message ), 'timeout' ) );
		$wp_cmd    = function_exists( 'intelligence_wp_cli_command_prefix' ) ? intelligence_wp_cli_command_prefix() : 'wp';
		$retry     = $wp_cmd . ' intelligence search ' . escapeshellarg( $query );
		$stat      = array(
			'count'         => 0,
			'error'         => '' !== $message ? $message : 'Remote workflow admission failed.',
			'failure_class' => $lock_wait ? 'timeout_budget' : 'workflow_exception',
			'diagnostic'    => $lock_wait ? 'remote_workflow_run_control_timeout' : 'remote_workflow_exception',
			'server'        => 'remote-workflow',
			'operation_id'  => $operation_id,
			'status_path'   => '/wp-json/intelligence/v1/search/operations/' . rawurlencode( $operation_id ),
			'next_steps'    => array( $retry ),
		);
		if ( $lock_wait ) {
			$stat['timed_out'] = true;
		}

		return array(
			'results'   => array(),
			'stats'     => array( '_remote_workflow:status' => $stat ),
			'operation' => array(
				'id'            => $operation_id,
				'run_id'        => '',
				'status'        => 'admission_failed',
				'reconnectable' => true,
				'cancelable'    => false,
				'status_path'   => $stat['status_path'],
			),
		);
	}

	/** Keep exception detail useful without returning traces or unbounded upstream text. */
	private static function bounded_message( string $message ): string {
		$normalized = preg_replace( '/\s+/', ' ', $message );
		$message    = trim( null !== $normalized ? $normalized : $message );
		return strlen( $message ) > 240 ? substr( $message, 0, 237 ) . '...' : $message;
	}

	private static function pending_stats( array $targets, array $response ): array {
		if ( ! empty( $response['terminal'] ) ) {
			return array();
		}
		$stats = array();
		foreach ( $targets as $target ) {
			$stats[ $target['server'] . '/' . $target['provider'] ] = array(
				'count'   => 0,
				'error'   => '',
				'server'  => $target['server'],
				'pending' => true,
			);
		}
		return $stats;
	}

	/** Normalize controller status and cancellation responses into Intelligence output. */
	/**
	 * Attach an Agents API drain diagnostic that stalled a non-terminal run.
	 *
	 * The request controller reports the scoped drain it ran under `drain`. When
	 * that drain could not execute queued work and flagged the cause actionable
	 * (for example, Action Scheduler refusing to claim), the operation is stalled
	 * rather than slow; callers need the reason instead of an endless "pending".
	 * Older Agents API releases omit the field, which leaves the operation as-is.
	 *
	 * @param array<string,mixed> $operation Normalized operation shape.
	 * @param array<string,mixed> $response  Request controller response.
	 * @return array<string,mixed>
	 */
	public static function with_drain_diagnostic( array $operation, array $response ): array {
		$diagnostic = is_array( $response['drain']['diagnostic'] ?? null ) ? $response['drain']['diagnostic'] : null;
		if ( ! empty( $response['terminal'] ) || null === $diagnostic || empty( $diagnostic['actionable'] ) ) {
			return $operation;
		}
		$operation['stalled']    = true;
		$operation['diagnostic'] = array(
			'code'    => (string) ( $diagnostic['code'] ?? 'workflow_drain_stalled' ),
			'message' => self::bounded_message( (string) ( $diagnostic['message'] ?? 'Queued remote work could not run.' ) ),
		);
		return $operation;
	}

	private static function operation_response( array $response, string $operation_id ): array {
		$operation = self::with_drain_diagnostic(
			array(
				'id'            => $response['operation_id'] ?? $operation_id,
				'run_id'        => $response['run_id'] ?? '',
				'status'        => $response['status'] ?? 'running',
				'reconnectable' => ! empty( $response['reconnectable'] ),
				'cancelable'    => ! empty( $response['reconnectable'] ),
			),
			$response
		);
		if ( ! empty( $response['terminal'] ) && class_exists( 'Intelligence_Search' ) ) {
			$run = self::recorder()->find( $operation['run_id'] );
			if ( null === $run ) {
				return self::unavailable( 'workflow_run_unavailable' );
			}
			$record  = $run->to_array();
			$out     = self::collect( (array) ( $record['output'] ?? array() ) );
			$context = self::search_context( $record );
			$out     = Intelligence_Search::finalize( $context['query'], $context['opts'], $out['results'], $out['stats'], $operation );
			// Operation endpoints retain their established field while the search
			// payload keeps its additive remote_operation response contract.
			$out['operation'] = $operation;
			return $out;
		}
		$out              = self::collect( (array) ( $response['result'] ?? array() ) );
		$out['success']   = true;
		$out['operation'] = $operation;
		return $out;
	}

	/** Recover the frozen query controls from the replayable workflow specification. */
	private static function search_context( array $result ): array {
		$context = array(
			'query' => '',
			'opts'  => array(),
		);
		$walk    = static function ( $value ) use ( &$walk, &$context ): void {
			if ( ! is_array( $value ) || '' !== $context['query'] ) {
				return;
			}
			if ( 'intelligence_remote_search' === ( $value['type'] ?? '' ) ) {
				$context['query'] = (string) ( $value['query'] ?? '' );
				$context['opts']  = is_array( $value['options'] ?? null ) ? $value['options'] : array();
				return;
			}
			foreach ( $value as $nested ) {
				$walk( $nested );
			}
		};
		$walk( $result );
		return $context;
	}

	/** Extract branch-normalized responses without exposing workflow internals in results. */
	private static function collect( array $result ): array {
		$results = array();
		$stats   = array();
		$seen    = array();
		$walk    = static function ( $value ) use ( &$walk, &$results, &$stats, &$seen ): void {
			if ( ! is_array( $value ) ) {
				return;
			}
			if ( isset( $value['results'], $value['stats'] ) && is_array( $value['results'] ) && is_array( $value['stats'] ) ) {
				foreach ( $value['results'] as $item ) {
					$key = is_array( $item )
						? wp_json_encode( $item )
						: wp_json_encode( array( $item ) );
					if ( ! isset( $seen[ $key ] ) ) {
						$seen[ $key ] = true;
						$results[]    = $item;
					}
				}
				$stats = array_merge( $stats, $value['stats'] );
				return;
			}
			foreach ( $value as $nested ) {
				$walk( $nested );
			}
		};
		$walk( $result );
		return array(
			'results' => $results,
			'stats'   => $stats,
		);
	}

	/** Combine frozen local evidence with terminal branch output without duplicates. */
	private static function merge( array $initial_results, array $initial_stats, array $remote_results, array $remote_stats ): array {
		$results = array();
		$seen    = array();
		foreach ( array_merge( $initial_results, $remote_results ) as $result ) {
			$key = (string) wp_json_encode( is_array( $result ) ? $result : array( $result ) );
			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$results[]    = $result; }
		}
		return array(
			'results' => $results,
			'stats'   => array_merge( $initial_stats, $remote_stats ),
		);
	}
}
