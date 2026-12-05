<?php
/**
 * Smoke test for `wp intelligence sources doctor` provider diagnostics.
 *
 * Run:
 *   php tests/cli/sources-doctor-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace WP_CLI\Utils {
	function format_items( $format, $items, $fields ) {
		unset( $format, $fields );
		foreach ( $items as $item ) {
			\WP_CLI::log( implode( ' | ', array_map( 'strval', $item ) ) );
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	if ( ! class_exists( 'WP_CLI' ) ) {
		class WP_CLI {
			public static $lines = array();

			public static function log( $message = '' ) {
				self::$lines[] = (string) $message;
			}

			public static function error( $message ) {
				throw new \RuntimeException( (string) $message );
			}

			public static function warning( $message ) {
				self::$lines[] = 'WARNING: ' . (string) $message;
			}

			public static function success( $message ) {
				self::$lines[] = 'Success: ' . (string) $message;
			}
		}
	}

	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $data, $flags = 0 ) {
			return json_encode( $data, $flags );
		}
	}

	if ( ! class_exists( 'Intelligence_Sources' ) ) {
		class Intelligence_Sources {
			public static function configured_subscriptions( string $agent_slug = '' ): array {
				unset( $agent_slug );
				return array(
					array(
						'provider' => 'slack',
						'type'     => 'channel',
						'target'   => 'team-updates',
					),
					array(
						'provider' => 'github',
						'type'     => 'repo',
						'target'   => 'Automattic/intelligence',
					),
				);
			}
		}
	}

	if ( ! class_exists( 'Intelligence_UpdateConfigAbility' ) ) {
		class Intelligence_UpdateConfigAbility {
			public static $last_input = array();

			public static function execute( array $input ): array {
				self::$last_input = $input;
				return array(
					'success' => true,
					'config'  => array(
						'subscriptions' => $input['subscriptions'] ?? array(),
					),
				);
			}
		}
	}

	if ( ! class_exists( 'Intelligence_SearchAbility' ) ) {
		class Intelligence_SearchAbility {
			public static function execute( array $input ): array {
				unset( $input );
				$stats = array(
					'wiki' => array( 'count' => 2, 'error' => '' ),
				);
				for ( $i = 1; $i <= 31; ++$i ) {
					$stats[ 'example/provider-' . $i ] = array(
						'count'  => 0,
						'error'  => 'Context-server request time budget exhausted.',
						'server' => 'example',
					);
				}

				return array(
					'success' => true,
					'results' => array( array( 'title' => 'Local wiki hit' ), array( 'title' => 'Second local wiki hit' ) ),
					'stats'   => $stats,
				);
			}
		}
	}

	if ( ! class_exists( 'Intelligence_Context_Client' ) ) {
		class Intelligence_Context_Client {
			public static function without_cli_logs( callable $callback ) {
				return $callback();
			}

			public static $loaded              = array();
			public static $searchable          = true;
			public static $server_configs      = null;
			public static $available_providers = null;
			public static $provider_discovery  = null;

			public static function connection_cache_key( string $server_key, string $agent_slug, array $config ): string {
				unset( $agent_slug, $config );
				return $server_key;
			}

			public static function default_server_configs(): array {
				return array(
					'example' => array(
						'server_label'       => 'Example',
						'load_provider_tool' => 'context-example-load-provider',
					),
					'wporg'   => array(
						'server_label'       => 'WP.org',
						'load_provider_tool' => 'wporg-load-provider',
					),
				);
			}

			public static function default_available_providers(): array {
				return array(
					'example' => array( 'slack', 'linear' ),
					'wporg'   => array( 'github', 'trac' ),
				);
			}

			public static function all_server_configs( string $agent_slug = '' ): array {
				unset( $agent_slug );
				return is_array( self::$server_configs ) ? self::$server_configs : self::default_server_configs();
			}

			public static function fake_tools(): array {
				$read_tool = array(
					'name'        => 'get',
					'inputSchema' => array( 'properties' => array( 'id' => array( 'type' => 'string' ) ) ),
				);
				if ( ! self::$searchable ) {
					return array( $read_tool );
				}
				return array(
					array(
						'name'        => 'search',
						'inputSchema' => array( 'properties' => array( 'query' => array( 'type' => 'string' ) ) ),
					),
					$read_tool,
				);
			}

			public static function discovery_for( string $key, array $config, array $available ): array {
				if ( is_array( self::$provider_discovery ) && isset( self::$provider_discovery[ $key ] ) ) {
					return self::$provider_discovery[ $key ];
				}
				if ( empty( $config['load_provider_tool'] ) ) {
					return array(
						'status'                     => 'not_applicable',
						'load_provider_tool_present' => false,
						'provider_enum_found'        => false,
						'provider_enum_count'        => 0,
						'schema_shape'               => 'none',
					);
				}
				$found = ! empty( $available );
				return array(
					'status'                     => $found ? 'healthy' : 'empty_enum',
					'load_provider_tool_present' => true,
					'provider_enum_found'        => true,
					'provider_enum_count'        => count( $available ),
					'schema_shape'               => 'properties.provider.enum',
				);
			}

			public static function connect_all( callable $callback, string $agent_slug = '', string $server_key = '' ): array {
				unset( $agent_slug );
				$available_by_server = is_array( self::$available_providers ) ? self::$available_providers : self::default_available_providers();
				$servers             = array();
				$results             = array();

				foreach ( self::all_server_configs() as $key => $config ) {
					if ( '' !== $server_key && $server_key !== $key ) {
						continue;
					}

					$client          = new class() {
						public function listTools(): array {
							return array( 'tools' => Intelligence_Context_Client::fake_tools() );
						}
					};
					$available       = $available_by_server[ $key ] ?? array();
					$result          = $callback( $client, $available, $key, self::discovery_for( $key, $config, $available ) );
					$results[ $key ] = $result;
					$servers[ $key ] = array(
						'success' => ! empty( $result['success'] ),
						'error'   => $result['error'] ?? '',
						'label'   => (string) ( $config['server_label'] ?? strtoupper( $key ) ),
					);
				}

				return array(
					'success' => true,
					'servers' => $servers,
					'results' => $results,
				);
			}

			public static function context_provider( string $slug, string $agent_slug = '', string $server_key = '' ): string {
				unset( $agent_slug, $server_key );
				return $slug;
			}

			public static function load_provider( $client, string $provider, float $timeout = 30.0, int $retries = 1, string $agent_slug = '', string $server_key = '' ): array {
				unset( $client, $timeout, $retries, $agent_slug );
				$config = self::all_server_configs()[ $server_key ] ?? array();
				if ( empty( $config['load_provider_tool'] ) ) {
					return array( 'error' => 'No load-provider tool configured.' );
				}
				self::$loaded[] = array( $server_key, $provider );
				return self::fake_tools();
			}
		}
	}

	if ( ! class_exists( 'Intelligence_Provider_Tool_Resolver' ) ) {
		class Intelligence_Provider_Tool_Resolver {
			const INTENT_SEARCH       = 'search';
			const INTENT_FETCH_BY_ID  = 'fetch-by-id';
			const INTENT_FETCH_BY_URL = 'fetch-by-url';

			public static function pick( array $tools, string $intent, array $context = array() ): array {
				unset( $context );
				$name = self::INTENT_SEARCH === $intent ? 'search' : 'get';
				return array_values( array_filter( $tools, static function ( $tool ) use ( $name ) {
					return $name === ( $tool['name'] ?? '' );
				} ) );
			}
		}
	}

	if ( ! class_exists( 'Intelligence_Search_Operator_Translator' ) ) {
		class Intelligence_Search_Operator_Translator {
			public static function apply( string $provider, string $query, array $operators, array $context = array() ): array {
				unset( $query, $operators, $context );
				return array(
					'query'     => '',
					'consumed'  => array(),
					'had_match' => 'slack' === $provider,
				);
			}
		}
	}

	if ( ! class_exists( 'Intelligence_Read_Url_Matchers' ) ) {
		class Intelligence_Read_Url_Matchers {
			public static function all_resolvers(): array {
				return array(
					array( 'provider' => 'github' ),
				);
			}
		}
	}

	require_once __DIR__ . '/../../inc/class-intelligence-provider-diagnostics.php';
	require_once __DIR__ . '/../../inc/cli/class-intelligence-command.php';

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

	WP_CLI::$lines = array();
	( new Intelligence_Command() )->sources( array( 'doctor' ), array( 'provider' => 'slack' ) );
	$output = implode( "\n", WP_CLI::$lines );

	$assert( false !== strpos( $output, 'subscriptions | configured | ok | 2 subscription(s), 1 provider(s)' ), 'provider filter counts configured subscriptions' );
	$assert( false !== strpos( $output, 'server | example | ok | exposes 2 provider(s)' ), 'doctor reports compact matching server summary by default' );
	$assert( false === strpos( $output, 'exposes 2 provider(s): slack, linear' ), 'doctor omits provider names from server summary by default' );
	$assert( false !== strpos( $output, 'provider | slack | ok | 1 subscription(s); example/slack: searchable' ), 'doctor verifies configured provider search capability by default' );
	$assert( false === strpos( $output, 'wporg/slack' ), 'doctor does not claim providers absent from another server enum' );
	$assert( array( array( 'example', 'slack' ) ) === Intelligence_Context_Client::$loaded, 'doctor loads the same generic tool surface used for search capability checks' );

	Intelligence_Context_Client::$loaded = array();
	WP_CLI::$lines                       = array();
	( new Intelligence_Command() )->sources( array( 'doctor' ), array( 'provider' => 'slack', 'inventory' => true ) );
	$provider_inventory_output = implode( "\n", WP_CLI::$lines );
	$assert( array( array( 'example', 'slack' ) ) === Intelligence_Context_Client::$loaded, 'provider-scoped inventory does not load unrelated providers' );
	$assert( false === strpos( $provider_inventory_output, 'mcp-provider | linear | discovered' ), 'provider-scoped inventory does not render unrelated providers' );

	Intelligence_Context_Client::$loaded = array();
	WP_CLI::$lines                       = array();
	( new Intelligence_Command() )->sources( array( 'doctor' ), array( 'provider' => 'slack', 'inventory' => true, 'server' => 'wporg' ) );
	$provider_server_output = implode( "\n", WP_CLI::$lines );
	$assert( array() === Intelligence_Context_Client::$loaded, 'provider-scoped inventory with a non-owning server loads no unrelated providers' );
	$assert( false !== strpos( $provider_server_output, 'provider | slack | unavailable' ) && false === strpos( $provider_server_output, 'mcp-provider | trac | discovered' ), 'provider-scoped inventory with a server preserves unavailable diagnostics without discovery rows' );

	Intelligence_Context_Client::$loaded = array();
	WP_CLI::$lines                       = array();
	( new Intelligence_Command() )->sources( array( 'doctor' ), array( 'provider' => 'slack', 'inventory' => true, 'no-tools' => true ) );
	$provider_no_tools_output = implode( "\n", WP_CLI::$lines );
	$assert( array() === Intelligence_Context_Client::$loaded, 'provider-scoped inventory with no-tools loads no providers' );
	$assert( false === strpos( $provider_no_tools_output, 'mcp-provider | linear | discovered' ), 'provider-scoped inventory with no-tools does not render discovery rows' );

	Intelligence_Context_Client::$loaded     = array();
	Intelligence_Context_Client::$searchable = false;
	WP_CLI::$lines                           = array();
	( new Intelligence_Command() )->sources( array( 'doctor' ), array( 'provider' => 'slack' ) );
	$unsearchable_output = implode( "\n", WP_CLI::$lines );
	$assert( false !== strpos( $unsearchable_output, 'provider | slack | no-search-tool | 1 subscription(s); example/slack: readable' ), 'doctor exposes a provider that is connected but not searchable' );
	Intelligence_Context_Client::$searchable = true;

	Intelligence_Context_Client::$loaded              = array();
	Intelligence_Context_Client::$server_configs      = array(
		'acme' => array(
			'server_label'       => 'WordPress.com MCP',
			'load_provider_tool' => '',
		),
	);
	Intelligence_Context_Client::$available_providers = array(
		'acme' => array(),
	);
	WP_CLI::$lines                                    = array();
	( new Intelligence_Command() )->sources( array( 'doctor' ), array( 'provider' => 'slack' ) );
	$direct_output = implode( "\n", WP_CLI::$lines );
	$assert( false !== strpos( $direct_output, 'server | acme | ok | exposes 0 provider(s)' ), 'direct-mode server still reports an empty provider enum' );
	$assert( false !== strpos( $direct_output, 'provider | slack | ok | 1 subscription(s); acme/slack: searchable' ), 'direct-mode server reports real provider coverage instead of load-failed' );
	$assert( false === strpos( $direct_output, 'load-failed' ) && false === strpos( $direct_output, 'No load-provider tool configured.' ), 'direct-mode server does not render a two-step load-provider failure' );

	Intelligence_Context_Client::$loaded              = array();
	Intelligence_Context_Client::$server_configs      = array(
		'example' => array(
			'server_label'       => 'Example',
			'load_provider_tool' => 'context-example-load-provider',
		),
	);
	Intelligence_Context_Client::$available_providers = array(
		'example' => array(),
	);
	WP_CLI::$lines                                    = array();
	( new Intelligence_Command() )->sources( array( 'doctor' ), array( 'provider' => 'slack' ) );
	$empty_output = implode( "\n", WP_CLI::$lines );
	$assert( false !== strpos( $empty_output, 'server | example | ok | exposes 0 provider(s)' ), 'two-step server with an empty enum is reported as exposing none' );
	$assert( false !== strpos( $empty_output, 'provider | slack | unavailable | 1 subscription(s); not exposed by connected servers' ) && false === strpos( $empty_output, 'example/slack' ), 'two-step empty enum marks providers not-exposed and contributes no rows' );

	Intelligence_Context_Client::$loaded              = array();
	Intelligence_Context_Client::$available_providers = array(
		'example' => array(),
	);
	Intelligence_Context_Client::$provider_discovery  = array(
		'example' => array(
			'status'                     => 'schema_mismatch',
			'load_provider_tool_present' => true,
			'provider_enum_found'        => false,
			'provider_enum_count'        => 0,
			'schema_shape'               => 'properties.provider',
		),
	);
	WP_CLI::$lines                                    = array();
	( new Intelligence_Command() )->sources( array( 'doctor' ), array( 'provider' => 'slack' ) );
	$unknown_output = implode( "\n", WP_CLI::$lines );
	$assert( false !== strpos( $unknown_output, 'provider | slack | discovery-failed | 1 subscription(s); example/slack: discovery-failed' ), 'two-step discovery failure is reported as unknown, not not-exposed' );
	$assert( false === strpos( $unknown_output, 'not exposed by connected servers' ), 'unknown provider list is not silently classified as not-exposed' );

	WP_CLI::$lines = array();
	( new Intelligence_Command() )->sources( array( 'doctor' ), array( 'provider' => 'slack', 'format' => 'json' ) );
	$unknown_json = json_decode( implode( "\n", WP_CLI::$lines ), true );
	$unknown_diag = null;
	foreach ( (array) ( $unknown_json['diagnostics'] ?? array() ) as $diagnostic ) {
		if ( 'discovery_failed' === ( $diagnostic['code'] ?? '' ) ) {
			$unknown_diag = $diagnostic;
			break;
		}
	}
	$assert( is_array( $unknown_diag ), 'discovery-failed provider emits a canonical diagnostic' );
	$assert( 'error' === ( $unknown_diag['severity'] ?? '' ), 'discovery-failed diagnostic is severity error' );
	$slack_provider = null;
	foreach ( (array) ( $unknown_json['providers'] ?? array() ) as $provider_row ) {
		if ( 'slack' === ( $provider_row['provider'] ?? '' ) ) {
			$slack_provider = $provider_row;
			break;
		}
	}
	$assert( is_array( $slack_provider ) && 'discovery_failed' === ( $slack_provider['status'] ?? '' ), 'discovery-failed maps to its own canonical status, not unknown' );
	$assert( false === strpos( (string) wp_json_encode( $unknown_json ), 'The live provider exposes no search tool.' ), 'discovery-failed contract does not claim the provider exposes no search tool' );
	Intelligence_Context_Client::$server_configs      = null;
	Intelligence_Context_Client::$available_providers = null;
	Intelligence_Context_Client::$provider_discovery  = null;

	WP_CLI::$lines = array();
	( new Intelligence_Command() )->sources( array( 'list' ), array( 'discover' => true, 'server' => 'example' ) );
	$list_output = implode( "\n", WP_CLI::$lines );

	$assert( false !== strpos( $list_output, 'subscription | slack:team-updates | configured | yes | no | ' ), 'list --discover includes configured source subscriptions' );
	$assert( false !== strpos( $list_output, 'mcp-provider | linear | searchable-readable | yes | yes | example' ), 'list --discover includes MCP-backed provider discovery' );
	$assert( false === strpos( $list_output, 'wporg' ), 'list --discover honors server filter' );

	WP_CLI::$lines                       = array();
	Intelligence_Context_Client::$loaded = array();
	( new Intelligence_Command() )->sources( array( 'doctor' ), array( 'provider' => 'slack', 'tools' => true ) );
	$tool_output = implode( "\n", WP_CLI::$lines );

	$assert( array( array( 'example', 'slack' ) ) === Intelligence_Context_Client::$loaded, 'doctor loads only matching provider tools when requested' );
	$assert( false !== strpos( $tool_output, 'example/slack: searchable (search tools: 1, read tools: 1; operator translator: yes; read resolver: no; raw/action-ish tools: 0/0)' ), 'doctor reports coverage capability classes' );

	WP_CLI::$lines                       = array();
	Intelligence_Context_Client::$loaded = array();
	( new Intelligence_Command() )->sources( array( 'doctor' ), array( 'tools' => true ) );
	$coverage_output = implode( "\n", WP_CLI::$lines );

	$assert( array( array( 'example', 'slack' ), array( 'wporg', 'github' ) ) === Intelligence_Context_Client::$loaded, 'default doctor loads only configured providers' );
	$assert( false === strpos( $coverage_output, 'mcp-provider | linear | discovered' ), 'default doctor does not render unrelated discovered providers' );
	$assert( false !== strpos( $coverage_output, 'provider | github | ok | 1 subscription(s); wporg/github: searchable (search tools: 1, read tools: 1; operator translator: no; read resolver: yes; raw/action-ish tools: 0/0)' ), 'doctor reports read resolver coverage' );

	WP_CLI::$lines = array();
	( new Intelligence_Command() )->sources( array( 'doctor' ), array( 'format' => 'json' ) );
	$default_json = json_decode( implode( "\n", WP_CLI::$lines ), true );
	$assert( 'configured' === ( $default_json['scope'] ?? '' ) && false === ( $default_json['inventory'] ?? true ), 'default doctor json identifies configured-only coverage' );

	WP_CLI::$lines                       = array();
	Intelligence_Context_Client::$loaded = array();
	( new Intelligence_Command() )->sources( array( 'doctor' ), array( 'inventory' => true ) );
	$inventory_output = implode( "\n", WP_CLI::$lines );
	$assert( array( array( 'example', 'slack' ), array( 'example', 'linear' ), array( 'wporg', 'github' ), array( 'wporg', 'trac' ) ) === Intelligence_Context_Client::$loaded, 'inventory adds unrelated discovered providers to configured coverage' );
	$assert( false === strpos( $inventory_output, 'exposes 2 provider(s): slack, linear' ), 'inventory keeps provider names hidden without verbose' );

	WP_CLI::$lines                       = array();
	Intelligence_Context_Client::$loaded = array();
	( new Intelligence_Command() )->sources( array( 'doctor' ), array( 'inventory' => true, 'verbose' => true, 'format' => 'json' ) );
	$json_output = json_decode( implode( "\n", WP_CLI::$lines ), true );
	$assert( array( array( 'example', 'slack' ), array( 'example', 'linear' ), array( 'wporg', 'github' ), array( 'wporg', 'trac' ) ) === Intelligence_Context_Client::$loaded, 'inventory loads every discovered provider' );
	$assert( is_array( $json_output['rows'] ?? null ), 'doctor json keeps compatibility rows' );
	$server_rows = array_filter( $json_output['rows'], static fn( array $row ): bool => 'server' === ( $row['kind'] ?? '' ) && 'example' === ( $row['name'] ?? '' ) );
	$server_row  = reset( $server_rows );
	$assert( false !== strpos( (string) ( $server_row['details'] ?? '' ), 'slack, linear' ), 'verbose inventory includes provider names in server summary' );
	$assert( 'configured-and-discovered' === ( $json_output['scope'] ?? '' ) && true === ( $json_output['inventory'] ?? false ), 'inventory json identifies optional discovered coverage' );
	$assert( is_array( $json_output['providers'] ?? null ), 'doctor json includes canonical providers array' );
	$assert( is_array( $json_output['diagnostics'] ?? null ), 'doctor json includes canonical diagnostics array' );
	$linear_provider = null;
	foreach ( (array) $json_output['providers'] as $provider_row ) {
		if ( 'linear' === ( $provider_row['provider'] ?? '' ) ) {
			$linear_provider = $provider_row;
			break;
		}
	}
	$assert( is_array( $linear_provider ) && 'discovered' === ( $linear_provider['status'] ?? '' ), 'doctor json reports discovered unconfigured MCP provider' );
	$assert( ! array_key_exists( 'outcome', $linear_provider ?? array() ), 'doctor json omits search-only provider outcomes' );

	WP_CLI::$lines = array();
	( new Intelligence_Command() )->sources( array( 'doctor' ), array( 'provider' => 'linear' ) );
	$missing_output = implode( "\n", WP_CLI::$lines );

	$assert( false !== strpos( $missing_output, 'provider | linear | not-configured | No configured subscription uses this provider slug.' ), 'doctor reports provider filter not configured' );

	WP_CLI::$lines = array();
	( new Intelligence_Command() )->sources( array( 'status' ), array( 'provider' => 'linear', 'format' => 'json' ) );
	$status_json = json_decode( implode( "\n", WP_CLI::$lines ), true );
	$codes       = array_column( (array) ( $status_json['diagnostics'] ?? array() ), 'code' );
	$assert( in_array( 'not_configured', $codes, true ), 'sources status json includes not_configured diagnostic' );

	WP_CLI::$lines = array();
	( new Intelligence_Command() )->search( array( 'Acme test parity' ), array( 'format' => 'json' ) );
	$search_json  = json_decode( implode( "\n", WP_CLI::$lines ), true );
	$search_codes = array_column( (array) ( $search_json['diagnostics'] ?? array() ), 'code' );
	$assert( 2 === count( (array) ( $search_json['results'] ?? array() ) ), 'search json preserves local wiki hits alongside provider failures' );
	$assert( 32 === count( (array) ( $search_json['providers'] ?? array() ) ), 'search json retains providers derived from stats instead of replacing them with source rows' );
	$assert( 31 === count( (array) ( $search_json['diagnostics'] ?? array() ) ), 'search json retains more than 30 provider diagnostics from stats' );
	$assert( 31 === count( array_filter( $search_codes, static fn( string $code ): bool => 'server_timeout' === $code ) ), 'search json classifies request-budget failures as timeouts' );

	WP_CLI::$lines                                = array();
	Intelligence_UpdateConfigAbility::$last_input = array();
	$GLOBALS['argv']                              = array(
		'wp',
		'intelligence',
		'sources',
		'import',
		'--agent=jane-wiki',
		'--json=[{"provider":"docs","type":"query_set","target":"jane-history"}]',
	);
	( new Intelligence_Command() )->sources( array( 'import' ), array( 'agent' => 'jane-wiki' ) );
	$assert( 'jane-wiki' === ( Intelligence_UpdateConfigAbility::$last_input['agent_slug'] ?? '' ), 'sources import preserves agent slug when json falls back to argv' );
	$assert( array( array( 'provider' => 'docs', 'type' => 'query_set', 'target' => 'jane-history' ) ) === ( Intelligence_UpdateConfigAbility::$last_input['subscriptions'] ?? array() ), 'sources import reads json from argv fallback' );
	$assert( in_array( 'Success: Imported 1 subscription(s).', WP_CLI::$lines, true ), 'sources import reports successful import' );

	echo "\n";
	echo "Sources doctor smoke: {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
