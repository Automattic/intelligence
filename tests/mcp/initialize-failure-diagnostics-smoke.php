<?php
/**
 * Smoke tests for degraded MCP initialize responses.
 *
 * Run:
 *   php tests/mcp/initialize-failure-diagnostics-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace Automattic\PhpMcpClient\Client {
	class ClientCapabilities {}

	class McpClient {
		public static array $scenarios = array();
		public static array $list_calls = array();
		private string $server_key;
		private array $scenario;

		public function __construct( $transport, $capabilities, string $name, string $version ) {
			unset( $transport, $capabilities, $name, $version );
			$this->server_key = array_key_first( self::$scenarios );
			$this->scenario = self::$scenarios[ $this->server_key ];
			self::$scenarios = array_slice( self::$scenarios, 1, null, true );
		}

		public function connect( float $timeout = 30.0 ): void {
			unset( $timeout );
		}

		public function getServerInfo(): object {
			return new class( $this->scenario ) {
				private array $scenario;
				public function __construct( array $scenario ) { $this->scenario = $scenario; }
				public function getCapabilities(): object {
					return new class( $this->scenario ) {
						private array $scenario;
						public function __construct( array $scenario ) { $this->scenario = $scenario; }
						public function getExperimental(): array { return $this->scenario['experimental'] ?? array(); }
						public function hasTools(): bool { return ! empty( $this->scenario['tools'] ); }
					};
				}
				public function getInstructions(): string { return (string) ( $this->scenario['instructions'] ?? '' ); }
			};
		}

		public function listTools( ?string $cursor = null, float $timeout = 30.0 ): array {
			unset( $cursor, $timeout );
			self::$list_calls[] = $this->server_key;
			return array( 'tools' => array() );
		}
	}
}

namespace Automattic\PhpMcpClient\Transport {
	abstract class AbstractTransport {
		protected bool $connected = false;
	}
}

namespace Automattic\PhpMcpClient\Exception {
	class TransportException extends \RuntimeException {}
}

namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'INTELLIGENCE_VERSION', 'test' );

	function apply_filters( string $hook, $value ) {
		unset( $hook );
		return $value;
	}

	class Intelligence_Config {
		public static function allows_privileged_servers( string $agent_slug = '' ): bool {
			unset( $agent_slug );
			return true;
		}
		public static function get( string $agent_slug = '' ): array {
			unset( $agent_slug );
			return array(
				'context_servers' => array(
					'healthy' => array( 'transport' => 'streamable-http', 'url' => 'https://example.test/healthy', 'server_label' => 'Healthy' ),
					'tool-less' => array( 'transport' => 'streamable-http', 'url' => 'https://example.test/tool-less', 'server_label' => 'Tool-less' ),
					'fallback' => array( 'transport' => 'streamable-http', 'url' => 'https://example.test/fallback', 'server_label' => 'Fallback' ),
				),
			);
		}
	}

	require_once __DIR__ . '/../../inc/class-intelligence-context-client.php';

	\Automattic\PhpMcpClient\Client\McpClient::$scenarios = array(
		'healthy' => array( 'tools' => true ),
		'tool-less' => array(),
		'fallback' => array(
			'experimental' => array( 'connectionFailed' => array( 'code' => 'ENOTFOUND' ) ),
			'instructions' => 'MCP WordPress Remote Proxy Server (Connection Failed: ENOTFOUND)',
		),
	);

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

	$healthy = Intelligence_Context_Client::connect( static fn() => array( 'success' => true ), '', 'healthy' );
	$assert( ! empty( $healthy['success'] ), 'normal tools capability reaches discovery and callback' );

	$tool_less = Intelligence_Context_Client::connect( static fn() => array( 'success' => true ), '', 'tool-less' );
	$assert( 'tools_unsupported' === ( $tool_less['failure_class'] ?? '' ), 'genuinely tool-less server is not reported as an initialization failure' );
	$assert( 'mcp_tools_unsupported' === ( $tool_less['diagnostic'] ?? '' ), 'genuinely tool-less server has a distinct diagnostic code' );

	$fallback = Intelligence_Context_Client::connect( static fn() => array( 'success' => true ), '', 'fallback' );
	$assert( 'initialization_connection_failed' === ( $fallback['failure_class'] ?? '' ), 'fallback initialize response is classified as an initialization failure' );
	$assert( 'mcp_initialization_connection_failed' === ( $fallback['diagnostic'] ?? '' ), 'fallback initialize response has a stable diagnostic code' );
	$assert( 'ENOTFOUND' === ( $fallback['error_code'] ?? '' ), 'fallback initialize response preserves the upstream failure code' );
	$assert( false !== strpos( (string) ( $fallback['error'] ?? '' ), 'Connection Failed: ENOTFOUND' ), 'fallback initialize response preserves failure instructions' );
	$assert( ! in_array( 'fallback', \Automattic\PhpMcpClient\Client\McpClient::$list_calls, true ), 'fallback initialize response never reaches tools/list' );

	require_once __DIR__ . '/../../inc/cli/class-intelligence-mcp-command.php';
	$status_row = new ReflectionMethod( Intelligence_MCP_Command::class, 'build_status_server_row' );
	$row = $status_row->invoke(
		new Intelligence_MCP_Command(),
		'fallback',
		array( 'server_label' => 'Fallback', 'transport' => 'streamable-http' ),
		array(
			'success'                     => false,
			'error'                       => $fallback['error'],
			'failure_class'               => $fallback['failure_class'],
			'error_code'                  => $fallback['error_code'],
			'diagnostic'                  => $fallback['diagnostic'],
			'initialization_instructions' => $fallback['initialization_instructions'],
			'next_steps'                  => $fallback['next_steps'],
		),
		array()
	);
	$assert( 'mcp_initialization_connection_failed' === ( $row['diagnostics'][0]['code'] ?? '' ), 'status retains the initialization failure diagnostic code' );
	$assert( 'ENOTFOUND' === ( $row['diagnostics'][0]['error_code'] ?? '' ), 'status retains the upstream initialization failure code' );
	$assert( $fallback['next_steps'] === ( $row['diagnostics'][0]['next_commands'] ?? array() ), 'status retains actionable diagnostics commands' );

	echo "\nInitialize failure diagnostics smoke: {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
