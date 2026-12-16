<?php
/**
 * Smoke test for bounded context-server setup and provider discovery.
 *
 * Run:
 *   php tests/mcp/request-deadline-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace Automattic\PhpMcpClient\Client {
	if ( ! class_exists( __NAMESPACE__ . '\\McpClient' ) ) {
		class McpClient {
			public static array $connect_timeouts = array();
			public static array $discovery_timeouts = array();

			public function __construct( $transport = null, $capabilities = null, string $client_name = '', string $client_version = '' ) {
				unset( $transport, $capabilities, $client_name, $client_version );
			}

			public function connect( float $timeout = 30.0 ): void {
				self::$connect_timeouts[] = $timeout;
			}

			public function listTools( ?string $cursor = null, float $timeout = 30.0 ): array {
				unset( $cursor );
				self::$discovery_timeouts[] = $timeout;
				throw new \RuntimeException( 'MCP request timed out during provider discovery.' );
			}
		}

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
	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( string $hook, $value ) {
			unset( $hook );
			return $value;
		}
	}
	if ( ! function_exists( 'get_option' ) ) {
		function get_option( string $key, $default_value = false ) {
			unset( $key );
			return $default_value;
		}
	}
	// Shell access is granted, so command servers may start. Studio without a
	// recorded host path has no bridge script, so setup uses the direct
	// stdio fallback.
	if ( ! class_exists( 'Intelligence_Environment' ) ) {
		class Intelligence_Environment {
			public static function is_studio(): bool {
				return true;
			}

			public static function has_shell(): bool {
				return true;
			}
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
						'hung' => array(
							'command'            => 'test',
							'args'               => array(),
							'proxy'              => array(),
							'server_label'       => 'Hung MCP',
							'load_provider_tool' => 'load-provider',
						),
					),
				);
			}
		}
	}

	require_once __DIR__ . '/../../inc/class-intelligence-context-client.php';

	$result = Intelligence_Context_Client::connect( static fn() => array( 'success' => true ), 'test', 'hung', 0.25 );
	$connect_timeout = \Automattic\PhpMcpClient\Client\McpClient::$connect_timeouts[0] ?? 0.0;
	$discovery_timeout = \Automattic\PhpMcpClient\Client\McpClient::$discovery_timeouts[0] ?? 0.0;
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

	$assert( $connect_timeout > 0.0 && $connect_timeout <= 0.25, 'connection setup receives the configured bounded request budget' );
	$assert( $discovery_timeout > 0.0 && $discovery_timeout <= 0.25, 'provider discovery receives the remaining shared request budget' );
	$assert( true === ( $result['timed_out'] ?? false ), 'provider discovery timeout is structured' );
	$assert( 'timeout_budget' === ( $result['failure_class'] ?? '' ), 'provider discovery timeout has truthful budget classification' );

	$failure = new \ReflectionMethod( Intelligence_Context_Client::class, 'connection_failure_result' );
	$elapsed = $failure->invoke( null, 'Hung MCP', 'connection refused', 0.25, microtime( true ) - 1.0 );
	$assert( true === ( $elapsed['timed_out'] ?? false ), 'elapsed deadline classifies an explicit-server setup failure without relying on exception text' );
	$assert( 'timeout_budget' === ( $elapsed['failure_class'] ?? '' ), 'elapsed deadline preserves the timeout budget classification' );

	$remaining = new \ReflectionMethod( Intelligence_Context_Client::class, 'remaining_connect_timeout' );
	$handshake_budget = $remaining->invoke( null, 0.25, microtime( true ) - 1.0 );
	$assert( 0.0 === $handshake_budget, 'startup-consumed request budget leaves no time for a subsequent MCP handshake' );

	$nested = Intelligence_Context_Request_Deadline::run(
		0.25,
		static fn(): array => Intelligence_Context_Client::connect( static fn() => array( 'success' => true ), 'test', 'hung', 0.0 )
	);
	$nested_timeout = end( \Automattic\PhpMcpClient\Client\McpClient::$connect_timeouts ) ?: 0.0;
	$assert( $nested_timeout > 0.0 && $nested_timeout <= 0.25 && true === ( $nested['timed_out'] ?? false ), 'a zero explicit timeout inherits the enclosing deadline during connection setup' );

	$exhausted = Intelligence_Context_Request_Deadline::run(
		PHP_FLOAT_MIN,
		static fn(): array => Intelligence_Context_Client::connect( static fn() => array( 'success' => true ), 'test', 'hung', 0.0 )
	);
	$assert( true === ( $exhausted['timed_out'] ?? false ) && 'timeout_budget' === ( $exhausted['failure_class'] ?? '' ), 'an exhausted enclosing deadline returns the structured timeout result before connection setup' );

	echo "\nRequest-deadline smoke: {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
