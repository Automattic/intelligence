<?php
/**
 * Smoke test for `wp intelligence mcp exec` result-envelope handling.
 *
 * Run:
 *   php tests/cli/mcp-exec-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	if ( ! class_exists( 'WP_CLI' ) ) {
		class WP_CLI {
			public static array $lines = array();

			public static function log( $message = '' ): void {
				self::$lines[] = (string) $message;
			}

			public static function error( $message ): void {
				throw new \RuntimeException( (string) $message );
			}
		}
	}

	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $data, $flags = 0 ) {
			return json_encode( $data, $flags );
		}
	}

	if ( ! class_exists( 'Intelligence_Context_Client' ) ) {
		class Intelligence_MCP_Exec_Fixture_Client {
			public function listTools(): array {
				return Intelligence_Context_Client::$direct_tools;
			}
		}

		class Intelligence_Context_Client {
			public static array $execution = array();
			public static array $direct_execution = array();
			public static array $direct_tools = array();
			public static array $calls = array();

			public static function all_server_configs( string $agent_slug = '' ): array {
				unset( $agent_slug );
				return array(
					'gateway' => array(
						'load_provider_tool'  => 'load-provider',
						'execute_tool_tool'   => 'execute-tool',
					),
					'stdio' => array( 'transport' => 'stdio' ),
					'http'  => array( 'transport' => 'streamable-http' ),
				);
			}

			public static function connect( callable $callback, string $agent_slug = '', string $server_key = '' ): array {
				unset( $agent_slug );
				return $callback( new Intelligence_MCP_Exec_Fixture_Client(), 'gateway' === $server_key ? array( 'chat' ) : array() );
			}

			public static function context_provider( string $provider, string $agent_slug = '', string $server_key = '' ): string {
				unset( $agent_slug, $server_key );
				return $provider;
			}

			public static function load_provider( $client, string $provider, float $timeout = 45.0, int $retries = 2, string $agent_slug = '', string $server_key = '' ): array {
				unset( $client, $provider, $timeout, $retries, $agent_slug, $server_key );
				return array(
					array(
						'name'        => 'messages/get',
						'inputSchema' => array(
							'type'       => 'object',
							'properties' => array(),
						),
					),
				);
			}

			public static function execute_tool_result( $client, string $provider, string $tool, array $params = array(), float $timeout = 60.0, string $agent_slug = '', string $server_key = '' ): array {
				unset( $client, $provider, $tool, $params, $timeout, $agent_slug, $server_key );
				return self::$execution;
			}

			public static function safe_call_result( $client, string $tool, array $params = array(), float $timeout = 60.0 ): array {
				unset( $client, $timeout );
				self::$calls[] = array( $tool, $params );
				return self::$direct_execution;
			}
		}
	}

	require_once __DIR__ . '/../../inc/cli/class-intelligence-mcp-command.php';

	$pass = 0;
	$fail = 0;
	$assert = static function ( bool $condition, string $message ) use ( &$pass, &$fail ): void {
		if ( $condition ) {
			++$pass;
			echo "  ok  {$message}\n";
			return;
		}

		++$fail;
		echo "  FAIL  {$message}\n";
	};

	$exec_doc = ( new ReflectionMethod( Intelligence_MCP_Command::class, 'exec' ) )->getDocComment();
	$assert( false !== $exec_doc && str_contains( $exec_doc, 'Direct MCP server: <server> <tool>.' ), 'exec help documents the direct-server form' );
	$assert( false !== $exec_doc && str_contains( $exec_doc, 'Two-step provider server: <server> <provider> <tool>.' ), 'exec help documents the two-step form' );

	$exec = static function ( array $execution, string $format = 'json', array $args = array( 'gateway', 'chat', 'messages/get' ), string $params = '{}' ): array {
		Intelligence_Context_Client::$execution = $execution;
		WP_CLI::$lines                           = array();

		try {
			( new Intelligence_MCP_Command() )->exec( $args, array( 'params' => $params, 'format' => $format ) );
			return array( 'output' => WP_CLI::$lines, 'error' => '' );
		} catch ( \RuntimeException $e ) {
			return array( 'output' => WP_CLI::$lines, 'error' => $e->getMessage() );
		}
	};

	echo "[1] successful JSON stays JSON\n";
	$result = $exec( array( 'success' => true, 'text' => '{"answer":42}' ) );
	$assert( '' === $result['error'], 'JSON result does not exit with an error' );
	$assert( array( 'answer' => 42 ) === json_decode( implode( "\n", $result['output'] ), true ), 'JSON result is pretty-printed JSON' );

	echo "\n[2] successful text stays text\n";
	$result = $exec( array( 'success' => true, 'text' => 'plain provider text' ), 'text' );
	$assert( '' === $result['error'], 'text result does not exit with an error' );
	$assert( array( 'plain provider text' ) === $result['output'], 'text result is emitted unchanged' );

	echo "\n[3] successful empty text is not a failure\n";
	$result = $exec( array( 'success' => true, 'text' => '' ), 'text' );
	$assert( '' === $result['error'], 'empty successful text does not exit with an error' );
	$assert( array( '' ) === $result['output'], 'empty successful text remains distinguishable from failure' );

	echo "\n[4] provider failures retain bounded, safe diagnostics\n";
	$result = $exec( array( 'success' => false, 'failure_class' => 'timeout_transport', 'error' => 'HTTP 503 upstream unavailable', 'raw_error_excerpt' => 'RuntimeException: authorization="Bearer super-secret" ' . str_repeat( 'x', 600 ) ) );
	$assert( str_contains( $result['error'], 'timeout_transport' ) && str_contains( $result['error'], 'HTTP 503 upstream unavailable' ), 'provider failure includes actionable class and message' );
	$assert( str_contains( $result['error'], 'RuntimeException' ) && ! str_contains( $result['error'], 'super-secret' ) && strlen( $result['error'] ) <= 560, 'provider failure preserves a redacted, bounded upstream excerpt' );

	echo "\n[5] MCP isError responses exit non-zero with diagnostics\n";
	$result = $exec( array( 'success' => false, 'is_error' => true, 'failure_class' => 'bad_params', 'error' => 'Invalid params: channel is required' ) );
	$assert( str_contains( $result['error'], 'bad_params' ) && str_contains( $result['error'], 'is_error' ) && str_contains( $result['error'], 'channel is required' ), 'MCP isError is surfaced through WP_CLI::error' );

	echo "\n[6] direct stdio execution validates then calls the listed tool\n";
	Intelligence_Context_Client::$direct_tools = array(
		'tools' => array(
			array( 'name' => 'search_tools', 'inputSchema' => array( 'type' => 'object', 'properties' => array( 'query' => array( 'type' => 'string', 'minLength' => 1 ) ), 'required' => array( 'query' ), 'additionalProperties' => false ) ),
		),
	);
	Intelligence_Context_Client::$direct_execution = array( 'success' => true, 'text' => '{"tools":[]}' );
	Intelligence_Context_Client::$calls            = array();
	$result = $exec( array(), 'json', array( 'stdio', 'search_tools' ), '{"query":"revenue"}' );
	$assert( '' === $result['error'] && array( 'tools' => array() ) === json_decode( implode( "\n", $result['output'] ), true ), 'direct stdio result is emitted as JSON' );
	$assert( array( array( 'search_tools', array( 'query' => 'revenue' ) ) ) === Intelligence_Context_Client::$calls, 'direct stdio calls the requested tool with validated parameters' );

	echo "\n[7] direct streamable HTTP rejects invalid parameters before the call\n";
	Intelligence_Context_Client::$calls = array();
	$result = $exec( array(), 'json', array( 'http', 'search_tools' ), '{"extra":true}' );
	$assert( str_contains( $result['error'], 'missing required property "query"' ), 'direct HTTP reports schema validation failure' );
	$assert( array() === Intelligence_Context_Client::$calls, 'direct HTTP does not call a tool with invalid parameters' );

	echo "\n[8] direct MCP failures use the provider failure envelope\n";
	Intelligence_Context_Client::$direct_execution = array( 'success' => false, 'is_error' => true, 'failure_class' => 'bad_params', 'error' => 'upstream invalid params' );
	$result = $exec( array(), 'json', array( 'http', 'search_tools' ), '{"query":"revenue"}' );
	$assert( str_contains( $result['error'], 'MCP tool execution failed (bad_params, is_error): upstream invalid params' ), 'direct MCP isError surfaces through the shared failure formatter' );

	echo "\nMCP exec smoke: {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
