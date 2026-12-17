<?php
/**
 * Smoke test for stale MCP bridge session detection below connect().
 *
 * Run:
 *   php tests/mcp/stale-session-signal-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace Automattic\PhpMcpClient\Client {
	if ( ! class_exists( __NAMESPACE__ . '\\McpClient' ) ) {
		class McpClient {
			public string $mode = 'load-error';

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

				if ( 'throw-streamable-expired' === $this->mode ) {
					throw new \RuntimeException( 'Streamable HTTP MCP request failed with HTTP 500: {"jsonrpc":"2.0","error":{"code":-32603,"message":"Missing or expired MCP session. Send initialize first."},"id":null}' );
				}

				if ( 'throw-session-not-found' === $this->mode ) {
					throw new \RuntimeException( 'Session not found' );
				}

				if ( 'execute-closed' === $this->mode ) {
					return array(
						'content' => array(
							array(
								'type' => 'text',
								'text' => 'MCP bridge connection closed',
							),
						),
					);
				}

				if ( 'execute-json-payload' === $this->mode ) {
					return array(
						'content' => array(
							array(
								'type' => 'text',
								'text' => '{"tickets":[{"description":"A real ticket mentioning an expired session should not look like bridge failure."}]}',
							),
						),
					);
				}

				return array(
					'isError' => true,
					'content' => array(
						array(
							'type' => 'text',
							'text' => 'Invalid or expired session',
						),
					),
				);
			}
		}
	}

	if ( ! class_exists( __NAMESPACE__ . '\\ClientCapabilities' ) ) {
		class ClientCapabilities {}
	}
}

namespace Automattic\PhpMcpClient\Transport {
	if ( ! class_exists( __NAMESPACE__ . '\\StdioTransport' ) ) {
		class StdioTransport {
			public function __construct( string $command = '', array $args = array() ) {
				unset( $command, $args );
			}
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	if ( ! defined( 'INTELLIGENCE_VERSION' ) ) {
		define( 'INTELLIGENCE_VERSION', 'test' );
	}

	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $value, int $flags = 0, int $depth = 512 ) {
			return json_encode( $value, $flags, $depth );
		}
	}

	if ( ! class_exists( 'Intelligence_Config' ) ) {
		class Intelligence_Config {
			public static function allows_privileged_servers( string $agent_slug = '' ): bool {
				unset( $agent_slug );
				return true;
			}
			public static function get( string $agent_slug = '' ): array {
				unset( $agent_slug );
				return array(
					'context_servers' => array(
						'test' => array(
							'command'           => 'test',
							'load_provider_tool' => 'load-provider',
							'execute_tool_tool'  => 'execute-tool',
						),
					),
				);
			}
		}
	}

	require_once __DIR__ . '/../../inc/class-intelligence-context-client.php';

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

	$client = new \Automattic\PhpMcpClient\Client\McpClient();

	try {
		Intelligence_Context_Client::load_provider( $client, 'slack', 1.0, 0, 'test', 'test' );
		$assert( false, 'load_provider stale is surfaced' );
	} catch ( \Intelligence_Stale_Bridge_Session_Exception $e ) {
		$assert( false !== stripos( $e->getMessage(), 'expired session' ), 'load_provider stale is surfaced' );
	}

	$client->mode = 'throw-session-not-found';
	try {
		Intelligence_Context_Client::load_provider( $client, 'slack', 1.0, 0, 'test', 'test' );
		$assert( false, 'load_provider stale exception is surfaced' );
	} catch ( \Intelligence_Stale_Bridge_Session_Exception $e ) {
		$assert( false !== stripos( $e->getMessage(), 'Session not found' ), 'load_provider stale exception is surfaced' );
	}

	$client->mode = 'throw-streamable-expired';
	try {
		Intelligence_Context_Client::load_provider( $client, 'slack', 1.0, 0, 'test', 'test' );
		$assert( false, 'streamable HTTP expired session is surfaced' );
	} catch ( \Intelligence_Stale_Bridge_Session_Exception $e ) {
		$assert( false !== stripos( $e->getMessage(), 'Missing or expired MCP session' ), 'streamable HTTP expired session is surfaced' );
	}

	$client->mode = 'execute-closed';
	try {
		Intelligence_Context_Client::execute_tool( $client, 'slack', 'messages/get', array(), 1.0, 'test', 'test' );
		$assert( false, 'execute_tool stale response is surfaced' );
	} catch ( \Intelligence_Stale_Bridge_Session_Exception $e ) {
		$assert( false !== stripos( $e->getMessage(), 'connection closed' ), 'execute_tool stale response is surfaced' );
	}

	$client->mode = 'execute-json-payload';
	try {
		$payload = Intelligence_Context_Client::execute_tool( $client, 'trac', 'get-report', array(), 1.0, 'test', 'test' );
		$assert( false !== stripos( $payload, 'expired session' ), 'execute_tool ignores stale phrase inside JSON payload' );
	} catch ( \Intelligence_Stale_Bridge_Session_Exception $e ) {
		unset( $e );
		$assert( false, 'execute_tool ignores stale phrase inside JSON payload' );
	}

	$classify = new ReflectionMethod( 'Intelligence_Context_Client', 'is_stale_bridge_session_error' );
	$assert( true === $classify->invoke( null, 'MCP bridge connection closed' ), 'a bare bridge close is still a stale session' );
	$assert( false === $classify->invoke( null, 'MCP server exited during startup (code=1): Error: Cannot find module /nope/dist/index.js' ), 'a server that exited during startup is not a stale session' );
	$assert( false === $classify->invoke( null, 'WordPress.org connection failed: MCP server failed to start (ENOENT): spawn node ENOENT; MCP bridge connection closed' ), 'a server that failed to start is not a stale session even alongside a close' );

	echo "\n";
	echo "Stale-session signal smoke: {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
