<?php
/**
 * Smoke tests for Intelligence's Data Machine MCP contract adapter.
 *
 *   php tests/mcp/datamachine-contract-adapter-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace Automattic\PhpMcpClient\Client {
	if ( ! class_exists( __NAMESPACE__ . '\\McpClient' ) ) {
		class McpClient {}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error {
			public function __construct(
				private string $code = '',
				private string $message = '',
				private $data = null
			) {}

			public function get_error_code(): string {
				return $this->code;
			}

			public function get_error_message(): string {
				return $this->message;
			}

			public function get_error_data() {
				return $this->data;
			}
		}
	}

	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( $thing ): bool {
			return $thing instanceof WP_Error;
		}
	}

	$GLOBALS['intelligence_dm_mcp_filters'] = array();
	$GLOBALS['intelligence_dm_mcp_servers'] = array();

	if ( ! function_exists( 'add_filter' ) ) {
		function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
			$GLOBALS['intelligence_dm_mcp_filters'][ $hook ][ $priority ][] = array( $callback, $accepted_args );
		}
	}

	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( string $hook, $value, ...$args ) {
			if ( empty( $GLOBALS['intelligence_dm_mcp_filters'][ $hook ] ) ) {
				return $value;
			}

			ksort( $GLOBALS['intelligence_dm_mcp_filters'][ $hook ], SORT_NUMERIC );
			foreach ( $GLOBALS['intelligence_dm_mcp_filters'][ $hook ] as $callbacks ) {
				foreach ( $callbacks as [ $callback, $accepted_args ] ) {
					$value = $callback( ...array_slice( array_merge( array( $value ), $args ), 0, $accepted_args ) );
				}
			}

			return $value;
		}
	}

	function datamachine_mcp_register_server( string $server_id, array $config ): bool {
		$config['server_id'] = $server_id;
		$GLOBALS['intelligence_dm_mcp_servers'][ $server_id ] = $config;
		return true;
	}

	function datamachine_mcp_servers(): array {
		return array_merge(
			apply_filters( 'datamachine_mcp_servers', array() ),
			$GLOBALS['intelligence_dm_mcp_servers']
		);
	}

	function datamachine_mcp_connect( string $server_id, array $context = array() ) {
		$servers = datamachine_mcp_servers();
		if ( ! isset( $servers[ $server_id ] ) ) {
			return new WP_Error( 'datamachine_mcp_server_not_registered', 'Server not registered.' );
		}

		$connector = apply_filters( 'datamachine_mcp_connector', null, $servers[ $server_id ], $context );
		if ( ! is_callable( $connector ) ) {
			return new WP_Error( 'datamachine_mcp_connector_missing', 'No MCP connector is available.' );
		}

		return $connector( $servers[ $server_id ], $context );
	}

	class Intelligence_Context_Client {
		public static array $connect_calls = array();
		public static bool $fail_connect = false;

		public static function all_server_configs( string $agent_slug = '' ): array {
			return array(
				'example' => array(
					'transport'          => 'streamable-http',
					'url'                => 'https://mcp.example.test',
					'auth_provider'      => '' !== $agent_slug ? 'acme' : '',
					'load_provider_tool' => 'load-provider',
					'headers'            => array( 'Authorization' => 'Bearer secret' ),
				),
			);
		}

		public static function connect( callable $callback, string $agent_slug = '', string $server_key = '' ): array {
			self::$connect_calls[] = compact( 'agent_slug', 'server_key' );

			if ( self::$fail_connect ) {
				return array(
					'success' => false,
					'error'   => 'fixture connection failed',
				);
			}

			return $callback( new \Automattic\PhpMcpClient\Client\McpClient(), array( 'docs' ) );
		}

		public static function auth_token_fingerprint( array $sc ): string {
			unset( $sc );
			return substr( hash( 'sha256', 'fixture-token' ), 0, 16 );
		}
	}

	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-datamachine-mcp-adapter.php';

	$pass     = 0;
	$fail     = 0;
	$failures = array();

	function smoke_assert( string $label, bool $condition, string $detail = '' ): void {
		global $pass, $fail, $failures;
		if ( $condition ) {
			++$pass;
			echo "  PASS: {$label}\n";
			return;
		}

		++$fail;
		$failures[] = array( 'label' => $label, 'detail' => $detail );
		echo "  FAIL: {$label}" . ( $detail ? "\n    {$detail}" : '' ) . "\n";
	}

	echo "[1] Adapter registers Intelligence context servers with Data Machine\n";
	Intelligence_DataMachine_MCP_Adapter::register();
	$servers = datamachine_mcp_servers();
	smoke_assert( 'registered server is exposed', isset( $servers['example'] ) );
	smoke_assert( 'runtime marker is present', true === ( $servers['example']['intelligence_runtime'] ?? false ) );
	smoke_assert( 'existing config is preserved', 'load-provider' === ( $servers['example']['load_provider_tool'] ?? '' ) );

	echo "[2] Data Machine connector delegates to Intelligence_Context_Client\n";
	$connection = Intelligence_DataMachine_MCP_Adapter::connect( 'example', 'agent-one' );
	$expected_server_id = 'example.intelligence.agent-agent-one.user-0.auth-acme.token-' . substr( hash( 'sha256', 'fixture-token' ), 0, 16 );
	smoke_assert( 'connection handle returned', is_array( $connection ) && isset( $connection['client'], $connection['providers'] ) );
	smoke_assert( 'request-local registration uses token-scoped server id', isset( $GLOBALS['intelligence_dm_mcp_servers'][ $expected_server_id ] ) );
	$result = is_array( $connection ) && isset( $connection['client'], $connection['providers'] )
		? array( get_class( $connection['client'] ), $connection['providers'] )
		: array();
	smoke_assert( 'connection exposes client and providers', array( 'Automattic\\PhpMcpClient\\Client\\McpClient', array( 'docs' ) ) === $result );
	smoke_assert( 'agent/server context is preserved', array( 'agent_slug' => 'agent-one', 'server_key' => 'example' ) === Intelligence_Context_Client::$connect_calls[0] );
	smoke_assert( 'unmarked MCP config is not claimed', null === apply_filters( 'datamachine_mcp_connector', null, array( 'server_id' => 'example' ), array( 'server_key' => 'example' ) ) );

	echo "[3] Intelligence connection failures become WP_Error for Data Machine\n";
	Intelligence_Context_Client::$fail_connect = true;
	$failed = Intelligence_DataMachine_MCP_Adapter::connect( 'example', 'agent-one' );
	smoke_assert( 'failure is converted to WP_Error', is_wp_error( $failed ) );
	smoke_assert( 'failure message is preserved', is_wp_error( $failed ) && 'fixture connection failed' === $failed->get_error_message() );

	echo "\n=== Results ===\n";
	echo "Passed: {$pass}\n";
	echo "Failed: {$fail}\n";

	if ( $fail > 0 ) {
		foreach ( $failures as $failure ) {
			echo " - {$failure['label']} {$failure['detail']}\n";
		}
		exit( 1 );
	}
}
