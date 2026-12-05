<?php
/**
 * Smoke test for provider-declared remote search routing.
 *
 * Run:
 *   php tests/search/unavailable-provider-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace Automattic\PhpMcpClient\Client {
	if ( ! class_exists( __NAMESPACE__ . '\\McpClient' ) ) {
		// phpcs:ignore Squiz.Classes.ClassDeclaration.OpenBraceNewLine
		class McpClient {
			public function __construct( $transport = null, $capabilities = null, string $client_name = '', string $client_version = '' ) {
				unset( $transport, $capabilities, $client_name, $client_version );
			}

			public function connect( float $timeout = 30.0 ): void {
				unset( $timeout );
			}

			public function listTools(): array {
				return array( 'tools' => array() );
			}

			public function callTool( string $tool_name, array $args, float $timeout = 30.0 ): array {
				unset( $tool_name, $args, $timeout );
				return array();
			}
		}
	}
}

namespace {

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	$GLOBALS['intelligence_unavailable_provider_providers']           = array();
	$GLOBALS['intelligence_unavailable_provider_loaded']              = array();
	$GLOBALS['intelligence_unavailable_provider_executed']            = array();
	$GLOBALS['intelligence_unavailable_provider_servers']             = array( 'example' );
	$GLOBALS['intelligence_unavailable_provider_errors']              = array();
	$GLOBALS['intelligence_unavailable_provider_timeouts']            = array();
	$GLOBALS['intelligence_unavailable_provider_explicit_timeouts']   = array();
	$GLOBALS['intelligence_unavailable_provider_unavailable_servers'] = array();
	$GLOBALS['intelligence_unavailable_provider_cold_start_seconds']  = array();
	$GLOBALS['intelligence_unavailable_provider_tool_results']        = array();
	$GLOBALS['intelligence_unavailable_provider_zero_results']        = false;
	$GLOBALS['intelligence_unavailable_provider_configured']          = array();
	$GLOBALS['intelligence_unavailable_provider_subscriptions']       = array();
	$GLOBALS['intelligence_unavailable_provider_discovery']           = array();

	if ( ! class_exists( 'Intelligence_Context_Client' ) ) {
		class Intelligence_Context_Client {
			public static function all_server_configs( string $agent_slug = '' ): array {
				unset( $agent_slug );
				return array_fill_keys( (array) $GLOBALS['intelligence_unavailable_provider_servers'], array( 'load_provider_tool' => 'load-provider' ) );
			}

			public static function serves_provider_search( array $sc ): bool { return '' !== (string) ( $sc['load_provider_tool'] ?? '' ); }

			public static function connect_all( callable $callback, string $agent_slug = '', string $server_key = '', float $per_server_timeout = 0.0, float $total_timeout = 0.0 ): array {
				unset( $agent_slug, $server_key );
				$GLOBALS['intelligence_unavailable_provider_timeouts'][] = array( $per_server_timeout, $total_timeout );
				$servers = (array) $GLOBALS['intelligence_unavailable_provider_servers'];
				$results = array();
				$status  = array();

				foreach ( $servers as $server ) {
					if ( in_array( $server, (array) $GLOBALS['intelligence_unavailable_provider_unavailable_servers'], true ) ) {
						$status[ $server ]  = array(
							'success'       => false,
							'error'         => 'Federated search time budget exhausted before connecting.',
							'label'         => strtoupper( $server ),
							'failure_class' => 'timeout_budget',
							'timed_out'     => true,
						);
						$results[ $server ] = array(
							'success' => false,
							'error'   => 'Federated search time budget exhausted before connecting.',
						);
						continue;
					}
					$providers = $GLOBALS['intelligence_unavailable_provider_providers'][ $server ]
						?? $GLOBALS['intelligence_unavailable_provider_providers'];
					$discovery = $GLOBALS['intelligence_unavailable_provider_discovery'][ $server ]
						?? $GLOBALS['intelligence_unavailable_provider_discovery'];
					if ( empty( $discovery ) ) {
						$discovery = array(
							'status'                     => empty( $providers ) ? 'empty_enum' : 'healthy',
							'load_provider_tool_present' => true,
							'provider_enum_found'        => true,
							'provider_enum_count'        => count( (array) $providers ),
							'schema_shape'               => 'properties.provider.enum',
						);
					}
					$results[ $server ] = $callback( new \Automattic\PhpMcpClient\Client\McpClient(), (array) $providers, $server, (array) $discovery );
					$status[ $server ]  = array(
						'success' => true,
						'error'   => '',
						'label'   => strtoupper( $server ),
					);
				}

				return array(
					'success' => true,
					'servers' => $status,
					'results' => $results,
				);
			}

			public static function connect( callable $callback, string $agent_slug = '', string $server_key = '', float $timeout = 0.0 ): array {
				unset( $agent_slug );
				$GLOBALS['intelligence_unavailable_provider_explicit_timeouts'][] = $timeout;
				$cold_start_seconds = (float) ( $GLOBALS['intelligence_unavailable_provider_cold_start_seconds'][ $server_key ] ?? 0.0 );
				if ( $cold_start_seconds > $timeout ) {
					return array(
						'success'       => false,
						'error'         => 'Context-server request timed out during cold bridge startup.',
						'failure_class' => 'timeout_budget',
						'timed_out'     => true,
					);
				}
				if ( in_array( $server_key, (array) $GLOBALS['intelligence_unavailable_provider_unavailable_servers'], true ) ) {
					return array(
						'success'       => false,
						'error'         => 'Context-server request timed out during provider discovery.',
						'failure_class' => 'timeout_budget',
						'timed_out'     => true,
					);
				}
				$providers = $GLOBALS['intelligence_unavailable_provider_providers'][ $server_key ]
					?? $GLOBALS['intelligence_unavailable_provider_providers'];
				$discovery = $GLOBALS['intelligence_unavailable_provider_discovery'][ $server_key ]
					?? $GLOBALS['intelligence_unavailable_provider_discovery'];
				return $callback( new \Automattic\PhpMcpClient\Client\McpClient(), (array) $providers, $server_key, (array) $discovery );
			}

			public static function load_provider( $client, $provider, $timeout, $retries, $agent_slug, $server_key ) {
				unset( $client, $timeout, $retries, $agent_slug );
				$GLOBALS['intelligence_unavailable_provider_loaded'][] = array( $server_key, $provider );

				$declared = $GLOBALS['intelligence_unavailable_provider_providers'][ $server_key ]
					?? $GLOBALS['intelligence_unavailable_provider_providers'];
				if ( ! empty( $declared ) && ! in_array( $provider, (array) $declared, true ) ) {
					if ( isset( $GLOBALS['intelligence_unavailable_provider_errors'][ $server_key ][ $provider ] ) ) {
						return array( 'error' => $GLOBALS['intelligence_unavailable_provider_errors'][ $server_key ][ $provider ] );
					}

					return array( 'error' => 'provider not exposed by server' );
				}

				if ( 'slack' !== $provider ) {
					return array( 'error' => 'provider unavailable' );
				}

				return array(
					array(
						'name'        => 'search-messages',
						'description' => 'Search messages',
						'inputSchema' => array(
							'type'       => 'object',
							'properties' => array(
								'query' => array( 'type' => 'string' ),
							),
						),
					),
				);
			}

			public static function execute_tool_result( $client, $provider, $tool_name, $params, $timeout, $agent_slug, $server_key ): array {
				unset( $client, $timeout, $agent_slug );
				$GLOBALS['intelligence_unavailable_provider_executed'][] = array( $server_key, $provider, $tool_name, $params );
				$outcome = $GLOBALS['intelligence_unavailable_provider_tool_results'][ $server_key ][ $provider ] ?? null;
				if ( is_array( $outcome ) ) {
					return $outcome;
				}
				return array(
					'success' => true,
					'text'    => wp_json_encode(
						! empty( $GLOBALS['intelligence_unavailable_provider_zero_results'] )
							? array( 'items' => array() )
							: array(
							'items' => array(
								array(
									'id'        => 'msg-1',
									'title'     => 'Slack result',
									'url'       => 'https://example.test/slack/msg-1',
									'text'      => 'Matched from declared provider',
									'timestamp' => '2026-04-30T00:00:00Z',
								),
							)
						),
					),
				);
			}
		}
	}

	if ( ! class_exists( 'Intelligence_Sources' ) ) {
		class Intelligence_Sources {
			public static function configured( string $agent_slug = '' ): array {
				unset( $agent_slug );
				return (array) $GLOBALS['intelligence_unavailable_provider_configured'];
			}

			public static function configured_subscriptions( string $agent_slug = '' ): array {
				unset( $agent_slug );
				return (array) $GLOBALS['intelligence_unavailable_provider_subscriptions'];
			}
		}
	}

	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $data ) {
			return json_encode( $data );
		}
	}

	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( string $hook, $value, ...$args ) {
			unset( $hook, $args );
			return $value;
		}
	}

	if ( ! function_exists( 'intelligence_unavailable_provider_smoke_global' ) ) {
		function intelligence_unavailable_provider_smoke_global( string $key ) {
			return $GLOBALS[ $key ] ?? null;
		}
	}

	if ( ! class_exists( 'Intelligence_Provider_Tool_Resolver' ) ) {
		class Intelligence_Provider_Tool_Resolver {
			const INTENT_SEARCH = 'search';

			public static function pick( $tools, $intent ) {
				unset( $intent );
				return $tools;
			}

			public static function build_params( $tool, $intent, $opts ) {
				unset( $tool, $intent );
				return array( 'query' => $opts['query'] ?? '' );
			}

			public static function pagination_spec( $tool ): array {
				unset( $tool );
				return array();
			}
		}
	}

	if ( ! class_exists( 'Intelligence_Search_Operator_Translator' ) ) {
		class Intelligence_Search_Operator_Translator {
			public static function normalize( array $operators ): array {
				return $operators;
			}

			public static function apply( string $provider, string $query, array $operators, array $context = array() ): array {
				unset( $provider, $operators, $context );
				return array(
					'query'     => $query,
					'consumed'  => array(),
					'had_match' => false,
				);
			}

			public static function unmatched( array $operators, array $consumed ): array {
				return array_values( array_diff( array_keys( $operators ), $consumed ) );
			}

			public static function scope_exclusions( string $provider, string $server_key, string $tool_name ): array {
				unset( $provider, $server_key, $tool_name );
				return array();
			}
		}
	}

	if ( ! class_exists( 'Intelligence_Search_Window' ) ) {
		class Intelligence_Search_Window {
			public static function resolve( array $input ): array {
				unset( $input );
				return array();
			}

			public static function filter( array $results, array $window ): array {
				unset( $window );
				return $results;
			}

			public static function is_active( array $window ): bool {
				unset( $window );
				return false;
			}
		}
	}

	if ( ! class_exists( 'Intelligence_Search_Local' ) ) {
		class Intelligence_Search_Local {
			public static function wiki( string $query, int $limit, array $window ): array {
				unset( $query, $limit, $window );
				return array();
			}

			public static function memory( string $query, int $limit, string $agent_slug ): array {
				unset( $query, $limit, $agent_slug );
				return array();
			}
		}
	}

	if ( ! class_exists( 'Intelligence_Search_Normalizer' ) ) {
		class Intelligence_Search_Normalizer {
			public static function normalize_with_diagnostics( string $raw, string $provider, string $label ): array {
				unset( $label );
				$decoded = json_decode( $raw, true );
				$items   = is_array( $decoded['items'] ?? null ) ? $decoded['items'] : array();
				$results = array();

				foreach ( $items as $item ) {
					$results[] = array(
						'id'          => (string) ( $item['id'] ?? '' ),
						'title'       => (string) ( $item['title'] ?? '' ),
						'snippet'     => (string) ( $item['text'] ?? '' ),
						'permalink'   => (string) ( $item['url'] ?? '' ),
						'source_type' => $provider,
					);
				}

				return array(
					'results'     => $results,
					'diagnostics' => array(
						'items_seen'       => count( $items ),
						'normalized_count' => count( $results ),
					),
				);
			}
		}
	}

	require_once __DIR__ . '/../../inc/class-intelligence-provider-diagnostics.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-provider-health.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-search-remote.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-search.php';

	$pass = 0;
	$fail = 0;

	$assert = function ( bool $cond, string $msg ) use ( &$pass, &$fail ) {
		if ( $cond ) {
			$pass++;
			echo "  ok  {$msg}\n";
		} else {
			$fail++;
			echo "  FAIL  {$msg}\n";
		}
	};

	$result = Intelligence_Search_Remote::search(
		'launch',
		array(
			'providers'  => array( 'slack' ),
			'agent_slug' => 'test',
		)
	);

	$loaded   = (array) intelligence_unavailable_provider_smoke_global( 'intelligence_unavailable_provider_loaded' );
	$executed = (array) intelligence_unavailable_provider_smoke_global( 'intelligence_unavailable_provider_executed' );

	$assert( array( array( 'example', 'slack' ) ) === array_values( $loaded ), 'unknown provider enum still tries requested provider' );
	$assert( 1 === count( $executed ), 'unknown provider enum executes requested provider search tool' );
	$assert( 1 === count( $result['results'] ?? array() ), 'unknown provider enum can return normalized results' );
	$assert( isset( $result['stats']['example/slack'] ), 'unknown provider enum emits server-prefixed execution stats' );
	$assert( false === isset( $result['stats']['slack']['unmatched'] ), 'unknown provider enum is not reported as unmatched before provider load' );

	$GLOBALS['intelligence_unavailable_provider_loaded']    = array();
	$GLOBALS['intelligence_unavailable_provider_executed']  = array();
	$GLOBALS['intelligence_unavailable_provider_providers'] = array();

	$empty_discovery = Intelligence_Search_Remote::search(
		'launch',
		array(
			'agent_slug' => 'test',
		)
	);

	$empty_status = $empty_discovery['stats']['example:status'] ?? array();
	$assert( array() === array_values( (array) intelligence_unavailable_provider_smoke_global( 'intelligence_unavailable_provider_loaded' ) ), 'empty provider discovery does not load arbitrary providers' );
	$assert( false === ( $empty_status['silent'] ?? false ), 'empty provider discovery is not silent' );
	$assert( 'mcp-provider-discovery-empty' === ( $empty_status['diagnostic'] ?? '' ), 'empty provider discovery reports structured diagnostic code' );
	$assert( in_array( 'wp intelligence sources doctor --tools', (array) ( $empty_status['next_steps'] ?? array() ), true ), 'empty provider discovery suggests sources doctor diagnostics' );
	$assert( 'empty_enum' === ( $empty_status['discovery']['status'] ?? '' ), 'empty enum status retains typed discovery diagnostics' );
	$assert( true === ( $empty_status['discovery']['provider_enum_found'] ?? false ), 'empty enum is distinguished from a missing enum' );

	$GLOBALS['intelligence_unavailable_provider_loaded']     = array();
	$GLOBALS['intelligence_unavailable_provider_executed']   = array();
	$GLOBALS['intelligence_unavailable_provider_configured'] = array( 'slack' );
	$GLOBALS['intelligence_unavailable_provider_discovery']  = array(
		'status'                     => 'schema_mismatch',
		'load_provider_tool_present' => true,
		'provider_enum_found'        => false,
		'provider_enum_count'        => 0,
		'schema_shape'               => 'properties.provider',
	);

	$configured_fallback = Intelligence_Search_Remote::search( 'launch', array( 'agent_slug' => 'test' ) );
	$configured_stat     = $configured_fallback['stats']['example/slack'] ?? array();
	$assert( array( array( 'example', 'slack' ) ) === array_values( (array) intelligence_unavailable_provider_smoke_global( 'intelligence_unavailable_provider_loaded' ) ), 'schema mismatch broad search tries only the configured provider' );
	$assert( 1 === count( $configured_fallback['results'] ?? array() ), 'configured provider fallback can return results' );
	$assert( true === ( $configured_stat['discovery']['fallback_used'] ?? false ), 'configured fallback is typed in provider stats' );
	$assert( 'configured_sources' === ( $configured_stat['discovery']['fallback_provider_source'] ?? '' ), 'configured fallback reports its provider source' );
	$assert( array( 'slack' ) === ( $configured_stat['discovery']['fallback_configured_providers'] ?? array() ), 'configured fallback provider list is bounded and explicit' );
	$assert( array() === ( $configured_stat['discovery']['discovered_providers'] ?? null ), 'configured fallback distinguishes the empty discovered provider list' );

	$GLOBALS['intelligence_unavailable_provider_loaded']    = array();
	$GLOBALS['intelligence_unavailable_provider_executed']  = array();
	$GLOBALS['intelligence_unavailable_provider_discovery'] = array(
		'status'                     => 'transient_failure',
		'load_provider_tool_present' => true,
		'provider_enum_found'        => false,
		'provider_enum_count'        => 0,
		'schema_shape'               => 'unavailable',
		'error'                      => str_repeat( 'temporarily unavailable ', 20 ),
	);
	$transient_fallback                                     = Intelligence_Search_Remote::search( 'launch', array( 'agent_slug' => 'test' ) );
	$transient_stat = $transient_fallback['stats']['example/slack'] ?? array();
	$assert( array( array( 'example', 'slack' ) ) === array_values( (array) intelligence_unavailable_provider_smoke_global( 'intelligence_unavailable_provider_loaded' ) ), 'transient discovery failure falls back to configured providers' );
	$assert( 'transient_failure' === ( $transient_stat['discovery']['status'] ?? '' ), 'transient discovery failure remains distinguishable in JSON stats' );
	$assert( strlen( (string) ( $transient_stat['discovery']['error'] ?? '' ) ) <= 240, 'transient discovery error metadata is bounded' );

	$GLOBALS['intelligence_unavailable_provider_loaded']     = array();
	$GLOBALS['intelligence_unavailable_provider_executed']   = array();
	$GLOBALS['intelligence_unavailable_provider_configured'] = array( 'github' );
	$GLOBALS['intelligence_unavailable_provider_providers']  = array( 'slack' );
	$GLOBALS['intelligence_unavailable_provider_discovery']  = array(
		'status'                     => 'healthy',
		'load_provider_tool_present' => true,
		'provider_enum_found'        => true,
		'provider_enum_count'        => 1,
		'schema_shape'               => 'properties.provider.enum',
	);
	$healthy_broad = Intelligence_Search_Remote::search( 'launch', array( 'agent_slug' => 'test' ) );
	$healthy_stat  = $healthy_broad['stats']['example/slack'] ?? array();
	$assert( array( array( 'example', 'slack' ) ) === array_values( (array) intelligence_unavailable_provider_smoke_global( 'intelligence_unavailable_provider_loaded' ) ), 'healthy broad search ignores unrelated configured fallback candidates' );
	$assert( ! isset( $healthy_stat['discovery'] ), 'healthy discovery keeps normal search stats quiet' );

	$GLOBALS['intelligence_unavailable_provider_configured'] = array();
	$GLOBALS['intelligence_unavailable_provider_providers']  = array();
	$GLOBALS['intelligence_unavailable_provider_discovery']  = array();

	$GLOBALS['intelligence_unavailable_provider_loaded']    = array();
	$GLOBALS['intelligence_unavailable_provider_executed']  = array();
	$GLOBALS['intelligence_unavailable_provider_providers'] = array( 'github' );

	$absent = Intelligence_Search_Remote::search(
		'launch',
		array(
			'providers'  => array( 'slack' ),
			'agent_slug' => 'test',
		)
	);

	$loaded_absent   = (array) intelligence_unavailable_provider_smoke_global( 'intelligence_unavailable_provider_loaded' );
	$executed_absent = (array) intelligence_unavailable_provider_smoke_global( 'intelligence_unavailable_provider_executed' );

	$assert( array( array( 'example', 'slack' ) ) === array_values( $loaded_absent ), 'provider absent from explicit enum is probed via load-provider' );
	$assert( 0 === count( $executed_absent ), 'provider absent from explicit enum is not executed' );
	$assert( 'provider not exposed by server' === ( $absent['stats']['example/slack']['error'] ?? '' ), 'provider absent from explicit enum reports load-provider failure' );
	$assert( ! isset( $absent['stats']['slack']['unmatched'] ), 'provider absent from explicit enum is not treated as unmatched before load-provider runs' );

	$GLOBALS['intelligence_unavailable_provider_loaded']    = array();
	$GLOBALS['intelligence_unavailable_provider_executed']  = array();
	$GLOBALS['intelligence_unavailable_provider_providers'] = array( 'slack' );

	$declared = Intelligence_Search_Remote::search(
		'launch',
		array(
			'providers'  => array( 'slack' ),
			'agent_slug' => 'test',
		)
	);

	$loaded_declared   = (array) intelligence_unavailable_provider_smoke_global( 'intelligence_unavailable_provider_loaded' );
	$executed_declared = (array) intelligence_unavailable_provider_smoke_global( 'intelligence_unavailable_provider_executed' );

	$assert( array( array( 'example', 'slack' ) ) === array_values( $loaded_declared ), 'declared provider is loaded' );
	$assert( 1 === count( $executed_declared ), 'declared provider search tool is executed' );
	$assert( 1 === count( $declared['results'] ?? array() ), 'declared provider returns normalized result' );
	$assert( 'Slack result' === ( $declared['results'][0]['title'] ?? '' ), 'normalized result title is preserved' );
	$assert( isset( $declared['stats']['example/slack'] ), 'declared provider stats are server-prefixed' );
	$removed_used_key   = 'fallback' . '_used';
	$removed_source_key = 'fallback' . '_source';
	$assert( ! isset( $declared['stats']['example/slack'][ $removed_used_key ] ), 'declared provider stats omit removed compatibility marker' );
	$assert( ! isset( $declared['stats']['example/slack'][ $removed_source_key ] ), 'declared provider stats omit removed compatibility source' );

	$GLOBALS['intelligence_unavailable_provider_loaded']    = array();
	$GLOBALS['intelligence_unavailable_provider_executed']  = array();
	$GLOBALS['intelligence_unavailable_provider_servers']   = array( 'example' );
	$GLOBALS['intelligence_unavailable_provider_providers'] = array();

	$empty_surface = Intelligence_Search_Remote::search(
		'launch',
		array(
			'agent_slug' => 'test',
		)
	);

	$empty_status         = $empty_surface['stats']['example:status'] ?? array();
	$loaded_empty_surface = (array) intelligence_unavailable_provider_smoke_global( 'intelligence_unavailable_provider_loaded' );
	$assert( array() === array_values( $loaded_empty_surface ), 'empty provider surface does not probe providers' );
	$assert( false === ( $empty_status['silent'] ?? null ), 'empty provider surface status is not silent' );
	$assert( 'mcp-provider-discovery-empty' === ( $empty_status['diagnostic'] ?? '' ), 'empty provider surface is marked with the MCP discovery diagnostic' );
	$assert( in_array( 'wp intelligence mcp tools', (array) ( $empty_status['next_steps'] ?? array() ), true ), 'empty provider surface suggests MCP inspection commands' );

	$GLOBALS['intelligence_unavailable_provider_loaded']    = array();
	$GLOBALS['intelligence_unavailable_provider_executed']  = array();
	$GLOBALS['intelligence_unavailable_provider_providers'] = array( 'github' );

	$load_failed = Intelligence_Search_Remote::search(
		'launch',
		array(
			'providers'  => array( 'github' ),
			'agent_slug' => 'test',
		)
	);

	$loaded_failed   = (array) intelligence_unavailable_provider_smoke_global( 'intelligence_unavailable_provider_loaded' );
	$executed_failed = (array) intelligence_unavailable_provider_smoke_global( 'intelligence_unavailable_provider_executed' );

	$assert( array( array( 'example', 'github' ) ) === array_values( $loaded_failed ), 'declared unavailable provider is loaded once' );
	$assert( 0 === count( $executed_failed ), 'unavailable provider search tool is not executed' );
	$assert( 'provider unavailable' === ( $load_failed['stats']['example/github']['error'] ?? '' ), 'unavailable provider reports load error cleanly' );

	$all_failed = Intelligence_Search::run(
		'launch',
		array(
			'sources'           => array( 'github' ),
			'include_abilities' => false,
			'agent_slug'        => 'test',
		)
	);
	$assert( false === ( $all_failed['success'] ?? true ), 'all selected provider failures return an unsuccessful search response' );

	$unscoped_all_failed = Intelligence_Search::run(
		'launch',
		array(
			'include_abilities' => false,
			'agent_slug'        => 'test',
		)
	);
	$assert( false === ( $unscoped_all_failed['success'] ?? true ), 'local zero-result lanes do not mask an unscoped remote federation failure' );

	$GLOBALS['intelligence_unavailable_provider_providers'] = array( 'slack', 'github' );
	$mixed = Intelligence_Search::run(
		'launch',
		array(
			'sources'           => array( 'slack', 'github' ),
			'include_abilities' => false,
			'agent_slug'        => 'test',
		)
	);
	$assert( true === ( $mixed['success'] ?? false ), 'a successful provider preserves mixed search success' );

	$GLOBALS['intelligence_unavailable_provider_providers']    = array( 'slack' );
	$GLOBALS['intelligence_unavailable_provider_zero_results'] = true;
	$zero_results = Intelligence_Search::run(
		'launch',
		array(
			'sources'           => array( 'slack' ),
			'include_abilities' => false,
			'agent_slug'        => 'test',
		)
	);
	$GLOBALS['intelligence_unavailable_provider_zero_results'] = false;
	$assert( true === ( $zero_results['success'] ?? false ), 'a searched provider returning zero results remains successful' );

	// Fresh, explicit provider capability state routes ordinary federation before
	// provider load. This exercises the full Search -> Remote -> diagnostics path.
	Intelligence_Provider_Health::reset_memory();
	$GLOBALS['intelligence_unavailable_provider_loaded']    = array();
	$GLOBALS['intelligence_unavailable_provider_executed']  = array();
	$GLOBALS['intelligence_unavailable_provider_servers']   = array( 'example' );
	$GLOBALS['intelligence_unavailable_provider_providers'] = array( 'slack', 'github' );
	Intelligence_Provider_Health::record(
		'example',
		'github',
		array(
			'search_capable' => false,
			'reason'         => 'no_search_tool',
			'failure_class'  => 'missing_tool',
			'message'        => 'Provider exposes zero search-shaped tools.',
		),
		'test'
	);
	$health_mixed           = Intelligence_Search::run( 'launch', array(
		'sources'           => array( 'slack', 'github' ),
		'include_abilities' => false,
		'agent_slug'        => 'test',
	) );
	$health_mixed_providers = array_column( (array) ( $health_mixed['providers'] ?? array() ), null, 'provider' );
	$assert( array( array( 'example', 'slack' ) ) === array_values( (array) $GLOBALS['intelligence_unavailable_provider_loaded'] ), 'mixed health dispatch loads only the provider not proven unavailable' );
	$assert( 1 === count( (array) $GLOBALS['intelligence_unavailable_provider_executed'] ), 'mixed health dispatch executes only the ready search-capable provider' );
	$assert( true === ( $health_mixed['success'] ?? false ), 'mixed ready and unavailable coverage remains a partial success' );
	$assert( 'searched' === ( $health_mixed_providers['slack']['outcome'] ?? '' ), 'mixed health JSON reports searched coverage separately' );
	$assert( 'not_searched' === ( $health_mixed_providers['github']['outcome'] ?? '' ), 'mixed health JSON reports unavailable coverage as not searched' );
	$assert( 'skip' === ( $health_mixed['stats']['example/github']['routing']['decision'] ?? '' ), 'mixed health JSON preserves the auditable pre-dispatch decision' );

	$GLOBALS['intelligence_unavailable_provider_loaded']   = array();
	$GLOBALS['intelligence_unavailable_provider_executed'] = array();
	Intelligence_Provider_Health::record(
		'example',
		'slack',
		array(
			'authentication_ready' => false,
			'reason'               => 'provider_authentication_required',
			'failure_class'        => 'auth_access',
			'message'              => 'Provider authentication is unavailable.',
		),
		'test'
	);
	$health_unavailable = Intelligence_Search::run( 'launch', array(
		'sources'           => array( 'slack', 'github' ),
		'include_abilities' => false,
		'agent_slug'        => 'test',
	) );
	$health_codes       = array_column( (array) ( $health_unavailable['diagnostics'] ?? array() ), 'code' );
	$assert( array() === array_values( (array) $GLOBALS['intelligence_unavailable_provider_loaded'] ), 'all-unavailable health performs no provider loads' );
	$assert( array() === array_values( (array) $GLOBALS['intelligence_unavailable_provider_executed'] ), 'all-unavailable health performs no provider requests' );
	$assert( false === ( $health_unavailable['success'] ?? true ), 'all-unavailable coverage fails distinctly from a successful zero-result search' );
	$assert( in_array( 'no_search_tool', $health_codes, true ), 'all-unavailable JSON preserves zero-tool capability evidence' );
	$assert( in_array( 'provider_authentication_required', $health_codes, true ), 'all-unavailable JSON preserves authentication evidence' );

	$GLOBALS['intelligence_unavailable_provider_loaded']   = array();
	$GLOBALS['intelligence_unavailable_provider_executed'] = array();
	$health_exhaustive                                     = Intelligence_Search::run( 'launch', array(
		'sources'           => array( 'slack', 'github' ),
		'include_abilities' => false,
		'agent_slug'        => 'test',
		'exhaustive'        => true,
	) );
	$assert( 2 === count( (array) $GLOBALS['intelligence_unavailable_provider_loaded'] ), 'exhaustive mode probes every selected provider despite health cooldowns' );
	$assert( 'exhaustive_probe' === ( $health_exhaustive['stats']['example/slack']['routing']['decision'] ?? '' ), 'exhaustive JSON audits the health bypass decision' );
	Intelligence_Provider_Health::reset_memory();

	$partial_timeout = Intelligence_Search::finalize(
		'launch',
		array(),
		array(
			array(
				'id'          => 'partial-result',
				'title'       => 'Partial result',
				'snippet'     => 'A sibling provider tool timed out.',
				'permalink'   => 'https://example.test/partial-result',
				'source_type' => 'slack',
			),
		),
		array(
			'example/slack' => array(
				'count'     => 1,
				'error'     => 'Provider search tool time budget exhausted.',
				'timed_out' => true,
				'results'   => array( 'partial-result' ),
			),
		)
	);
	$assert( true === ( $partial_timeout['success'] ?? false ), 'provider results plus sibling timeout diagnostics remain a partial success' );

	$GLOBALS['intelligence_unavailable_provider_loaded']    = array();
	$GLOBALS['intelligence_unavailable_provider_executed']  = array();
	$GLOBALS['intelligence_unavailable_provider_errors']    = array(
		'wporg' => array(
			'slack' => 'MCP error -32602: Input validation error: Invalid option: expected one of "trac"|"github"|"make"',
		),
	);
	$GLOBALS['intelligence_unavailable_provider_servers']   = array( 'example', 'wporg' );
	$GLOBALS['intelligence_unavailable_provider_providers'] = array(
		'example' => array( 'slack' ),
		'wporg'   => array( 'trac', 'github', 'make' ),
	);

	$multi_server = Intelligence_Search_Remote::search(
		'launch',
		array(
			'providers'  => array( 'slack' ),
			'agent_slug' => 'test',
		)
	);

	$loaded_multi   = (array) intelligence_unavailable_provider_smoke_global( 'intelligence_unavailable_provider_loaded' );
	$executed_multi = (array) intelligence_unavailable_provider_smoke_global( 'intelligence_unavailable_provider_executed' );

	$assert( array( array( 'example', 'slack' ), array( 'wporg', 'slack' ) ) === array_values( $loaded_multi ), 'explicit provider is probed on connected servers even when absent from one enum' );
	$assert( 1 === count( $executed_multi ), 'provider absent from a server enum is not executed there' );
	$assert( isset( $multi_server['stats']['example/slack'] ), 'matching server emits provider stats' );
	$assert( '' === ( $multi_server['stats']['wporg/slack']['error'] ?? null ), 'non-matching server does not report a user-facing error after another server handles the provider' );
	$assert( true === ( $multi_server['stats']['wporg/slack']['silent'] ?? false ), 'non-matching server skip is silent after another server handles the provider' );
	$assert( 'provider-not-exposed-by-server' === ( $multi_server['stats']['wporg/slack']['skipped'] ?? '' ), 'non-matching server skip preserves structured routing diagnostics' );

	$multi_server_response = Intelligence_Search::run(
		'launch',
		array(
			'sources'           => array( 'slack' ),
			'include_abilities' => false,
			'agent_slug'        => 'test',
		)
	);
	$multi_server_provider = array_column( (array) ( $multi_server_response['providers'] ?? array() ), null, 'provider' )['slack'] ?? array();
	$assert( 'available' === ( $multi_server_provider['status'] ?? '' ), 'Intelligence_Search reports an available provider when one server succeeds' );
	$assert( 'searched' === ( $multi_server_provider['outcome'] ?? '' ), 'Intelligence_Search reconciles skipped and successful server outcomes' );
	$assert( array( 'example', 'wporg' ) === ( $multi_server_provider['servers'] ?? array() ), 'Intelligence_Search dedupes all consulted provider servers' );

	$GLOBALS['intelligence_unavailable_provider_loaded']              = array();
	$GLOBALS['intelligence_unavailable_provider_executed']            = array();
	$GLOBALS['intelligence_unavailable_provider_errors']              = array();
	$GLOBALS['intelligence_unavailable_provider_servers']             = array( 'example', 'wporg' );
	$GLOBALS['intelligence_unavailable_provider_unavailable_servers'] = array();
	$GLOBALS['intelligence_unavailable_provider_providers']           = array(
		'example' => array( 'github' ),
		'wporg'   => array( 'trac', 'github', 'make' ),
	);

	$multi_absent = Intelligence_Search_Remote::search(
		'launch',
		array(
			'providers'  => array( 'slack' ),
			'agent_slug' => 'test',
		)
	);

	$assert( 'provider not exposed by server' === ( $multi_absent['stats']['example/slack']['error'] ?? '' ), 'non-exposed provider remains an error when no connected server handles it' );
	$assert( 'provider not exposed by server' === ( $multi_absent['stats']['wporg/slack']['error'] ?? '' ), 'all non-exposed server diagnostics remain visible when no server handles provider' );

	// An unscoped search must retain a healthy lane when another configured
	// server never becomes available. The stub reports the timeout outcome
	// deterministically instead of sleeping, so this pins aggregation and
	// diagnostics without making the smoke suite slow or flaky.
	$GLOBALS['intelligence_unavailable_provider_loaded']              = array();
	$GLOBALS['intelligence_unavailable_provider_executed']            = array();
	$GLOBALS['intelligence_unavailable_provider_timeouts']            = array();
	$GLOBALS['intelligence_unavailable_provider_servers']             = array( 'example', 'hung' );
	$GLOBALS['intelligence_unavailable_provider_unavailable_servers'] = array( 'hung' );
	$GLOBALS['intelligence_unavailable_provider_providers']           = array(
		'example' => array( 'slack' ),
	);

	$isolated = Intelligence_Search_Remote::search(
		'launch',
		array(
			'providers'  => array( 'slack' ),
			'agent_slug' => 'test',
		)
	);

	$budget = $GLOBALS['intelligence_unavailable_provider_timeouts'][0] ?? array();
	$assert( 1 === count( $isolated['results'] ?? array() ), 'healthy server results survive an unavailable sibling server' );
	$assert( isset( $isolated['stats']['example/slack'] ), 'healthy server retains provider execution diagnostics' );
	$assert( true === ( $isolated['stats']['hung:status']['timed_out'] ?? false ), 'unavailable server reports a structured timeout diagnostic' );
	$assert( 'timeout_budget' === ( $isolated['stats']['hung:status']['failure_class'] ?? '' ), 'unavailable server preserves timeout failure classification' );
	$assert( 10.0 === ( $budget[0] ?? null ) && 30.0 === ( $budget[1] ?? null ), 'unscoped search passes bounded per-server and aggregate budgets to the generic client' );

	// Explicit-server search must give connection and discovery enough time to
	// enclose one provider operation. The deterministic double records the
	// supplied budget and returns the timeout immediately, without sleeping.
	$GLOBALS['intelligence_unavailable_provider_explicit_timeouts'] = array();
	Intelligence_Provider_Health::reset_memory();
	$explicit_timeout = Intelligence_Search_Remote::search(
		'launch',
		array(
			'providers'  => array( 'slack' ),
			'agent_slug' => 'test',
			'server_key' => 'hung',
		)
	);
	$explicit_budget  = $GLOBALS['intelligence_unavailable_provider_explicit_timeouts'][0] ?? null;
	$assert( 20.0 === $explicit_budget, 'explicit server search passes a budget no shorter than the provider operation into connection and discovery setup' );
	$assert( true === ( $explicit_timeout['stats']['hung:status']['timed_out'] ?? false ), 'explicit server timeout returns structured timeout diagnostics' );
	$assert( 'timeout_budget' === ( $explicit_timeout['stats']['hung:status']['failure_class'] ?? '' ), 'explicit server timeout preserves budget failure classification' );

	// A cold bridge that exceeds the federated 10-second slice remains usable
	// for an explicit server when it starts within the scoped operation budget.
	$GLOBALS['intelligence_unavailable_provider_loaded']              = array();
	$GLOBALS['intelligence_unavailable_provider_executed']            = array();
	$GLOBALS['intelligence_unavailable_provider_explicit_timeouts']   = array();
	$GLOBALS['intelligence_unavailable_provider_servers']             = array( 'example' );
	$GLOBALS['intelligence_unavailable_provider_unavailable_servers'] = array();
	$GLOBALS['intelligence_unavailable_provider_cold_start_seconds']  = array( 'example' => 11.0 );
	$GLOBALS['intelligence_unavailable_provider_providers']           = array( 'example' => array( 'slack' ) );

	$cold_explicit = Intelligence_Search_Remote::search(
		'launch',
		array(
			'providers'  => array( 'slack' ),
			'agent_slug' => 'test',
			'server_key' => 'example',
		)
	);

	$cold_explicit_budget = $GLOBALS['intelligence_unavailable_provider_explicit_timeouts'][0] ?? null;
	$assert( 20.0 === $cold_explicit_budget, 'explicit server search allows a cold connection beyond the unscoped 10-second slice' );
	$assert( 1 === count( $GLOBALS['intelligence_unavailable_provider_executed'] ), 'cold explicit server connection reaches provider search within the scoped operation budget' );
	$assert( 1 === count( $cold_explicit['results'] ?? array() ), 'cold explicit server connection returns provider results' );

	// A provider timeout must retain healthy evidence and identify the exact
	// provider/server combination with commands that narrow a retry.
	$GLOBALS['intelligence_unavailable_provider_loaded']              = array();
	$GLOBALS['intelligence_unavailable_provider_executed']            = array();
	$GLOBALS['intelligence_unavailable_provider_servers']             = array( 'example', 'slow' );
	$GLOBALS['intelligence_unavailable_provider_unavailable_servers'] = array();
	$GLOBALS['intelligence_unavailable_provider_providers']           = array(
		'example' => array( 'slack' ),
		'slow'    => array( 'slack' ),
	);
	$GLOBALS['intelligence_unavailable_provider_tool_results']        = array(
		'slow' => array(
			'slack' => array(
				'success'       => false,
				'error'         => 'Context-server request time budget exhausted.',
				'failure_class' => 'timeout_budget',
			),
		),
	);

	$provider_timeout    = Intelligence_Search::run(
		'launch',
		array(
			'sources'           => array( 'slack' ),
			'include_abilities' => false,
			'agent_slug'        => 'test',
		)
	);
	$timeout_stat        = $provider_timeout['stats']['slow/slack'] ?? array();
	$timeout_diagnostics = array_values(
		array_filter(
			(array) ( $provider_timeout['diagnostics'] ?? array() ),
			static function ( $diagnostic ): bool {
				return 'server_timeout' === ( $diagnostic['code'] ?? '' )
					&& 'slack' === ( $diagnostic['provider'] ?? '' )
					&& 'slow' === ( $diagnostic['server'] ?? '' );
			}
		)
	);
	$timeout_commands    = (array) ( $timeout_diagnostics[0]['next_commands'] ?? array() );
	$assert( 1 === count( $provider_timeout['results'] ?? array() ), 'provider timeout preserves results from a healthy sibling server' );
	$assert( true === ( $timeout_stat['timed_out'] ?? false ) && 'timeout_budget' === ( $timeout_stat['failure_class'] ?? '' ), 'provider timeout remains structured in remote stats' );
	$assert( 1 === count( $timeout_diagnostics ), 'provider timeout becomes a provider-level diagnostic with its server' );
	$assert( in_array( 'wp intelligence search "<query>" --in=slack', $timeout_commands, true ), 'provider timeout suggests narrowing with --in' );
	$assert( in_array( 'wp intelligence search "<query>" --server=slow', $timeout_commands, true ), 'provider timeout suggests narrowing with --server' );
	$assert( in_array( 'wp intelligence search "<query>" --local', $timeout_commands, true ), 'provider timeout suggests a local-only fallback' );

	if ( ! function_exists( 'intelligence_wp_cli_command_prefix' ) ) {
		function intelligence_wp_cli_command_prefix(): string {
			return 'studio wp';
		}
	}
	$timeout_prefix    = new ReflectionMethod( Intelligence_Search_Remote::class, 'timeout_next_steps' );
	$launcher_commands = $timeout_prefix->invoke( null, 'slack', 'slow' );
	$assert( in_array( 'studio wp intelligence sources doctor --tools', $launcher_commands, true ), 'diagnostics do not duplicate the Intelligence command token' );
	$assert( in_array( 'studio wp intelligence search "<query>" --in=slack --server=slow', $launcher_commands, true ), 'diagnostics preserve Studio routing' );

	echo "\n";
	echo "Unavailable-provider smoke: {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
