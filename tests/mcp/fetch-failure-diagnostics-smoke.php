<?php
/**
 * Smoke tests for MCP fetch failure diagnostics.
 *
 *   php tests/mcp/fetch-failure-diagnostics-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace Automattic\PhpMcpClient\Client {
	if ( ! class_exists( __NAMESPACE__ . '\\McpClient' ) ) {
		class McpClient {}
	}
}

namespace DataMachine\Core {
	if ( ! class_exists( __NAMESPACE__ . '\\ExecutionContext' ) ) {
		class ExecutionContext {
			public array $logs = array();

			public function log( string $level, string $message, array $context = array() ): void {
				$this->logs[] = compact( 'level', 'message', 'context' );
			}

			public function getJobId(): int {
				return 123;
			}

			public function getFlowStepId(): string {
				return 'step-test';
			}

			public function getAgentId(): ?int {
				return null;
			}
		}
	}
}

namespace DataMachine\Core\Steps\Fetch {
	if ( ! class_exists( __NAMESPACE__ . '\\FreshCandidateCollector' ) ) {
		class FreshCandidateCollector {
			public function __construct( $context, int $max_items ) {
				unset( $context, $max_items );
			}

			public function markExhausted(): void {}

			public function count(): int {
				return 0;
			}

			public function getAccepted(): array {
				return array();
			}

			public function getDiagnostics(): array {
				return array( 'accepted' => 0 );
			}

			public function offer( string $identifier, $item ): bool {
				unset( $identifier, $item );
				return false;
			}

			public function isFull(): bool {
				return false;
			}
		}
	}
}

namespace DataMachine\Core\Steps\Fetch\Handlers {
	if ( ! class_exists( __NAMESPACE__ . '\\FetchHandler' ) ) {
		class FetchHandler {
			public function __construct( string $type = '' ) {
				unset( $type );
			}
		}
	}
}

namespace DataMachine\Core\Steps {
	if ( ! trait_exists( __NAMESPACE__ . '\\HandlerRegistrationTrait' ) ) {
		trait HandlerRegistrationTrait {
			public static function registerHandler( ...$args ): void {
				unset( $args );
			}
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	if ( ! function_exists( '__' ) ) {
		function __( string $text, string $domain = '' ): string {
			unset( $domain );
			return $text;
		}
	}

	if ( ! function_exists( 'absint' ) ) {
		function absint( $maybeint ) {
			return abs( (int) $maybeint );
		}
	}

	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $data, $flags = 0 ) {
			return json_encode( $data, $flags );
		}
	}

	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error {}
	}

	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( $thing ): bool {
			return $thing instanceof WP_Error;
		}
	}

	$GLOBALS['mcp_fetch_failure_actions'] = array();
	function do_action( string $hook, ...$args ): void {
		if ( 'datamachine_fail_job' === $hook ) {
			$GLOBALS['mcp_fetch_failure_actions'][] = $args;
		}
	}

	class Intelligence_Context_Client {
		public static array $servers = array(
			'example' => array(
				'load_provider_tool' => 'load-provider',
			),
		);

		public static array $load_provider_result = array();
		public static array $execute_tool_result  = array();

		public static function all_server_configs( string $agent_slug = '' ): array {
			unset( $agent_slug );
			return self::$servers;
		}

		public static function connect( callable $callback, string $agent_slug = '', string $server_key = '' ): array {
			unset( $agent_slug, $server_key );
			return $callback( new \Automattic\PhpMcpClient\Client\McpClient(), array() );
		}

		public static function context_provider( string $slug, string $agent_slug = '', string $server_key = '' ): string {
			unset( $agent_slug, $server_key );
			return $slug;
		}

		public static function load_provider( $client, string $provider, float $timeout = 45.0, int $retries = 2, string $agent_slug = '', string $server_key = '' ): array {
			unset( $client, $provider, $timeout, $retries, $agent_slug, $server_key );
			return self::$load_provider_result;
		}

		public static function execute_tool_result( $client, string $provider, string $tool, array $params = array(), float $timeout = 30.0, string $agent_slug = '', string $server_key = '' ): array {
			unset( $client, $provider, $tool, $params, $timeout, $agent_slug, $server_key );
			return self::$execute_tool_result;
		}

		public static function safe_call_result( $client, string $tool, array $params, float $timeout = 30.0 ): array {
			unset( $client, $tool, $params, $timeout );
			return self::$execute_tool_result;
		}
	}

	function datamachine_mcp_connect( string $server_id, array $context = array() ): array {
		$server_key = (string) ( $context['server_key'] ?? $server_id );
		$agent_slug = (string) ( $context['agent_slug'] ?? '' );

		return Intelligence_Context_Client::connect(
			static fn( $client, array $providers ) => array(
				'client'    => $client,
				'providers' => $providers,
			),
			$agent_slug,
			$server_key
		);
	}

	class Intelligence_DataMachine_MCP_Adapter {
		public static function connect( string $server_key, string $agent_slug = '' ) {
			return datamachine_mcp_connect(
				$server_key,
				array(
					'agent_slug' => $agent_slug,
					'server_key' => $server_key,
				)
			);
		}
	}

	require_once dirname( __DIR__, 2 ) . '/inc/handlers/class-mcp-fetch-handler.php';

	class Testable_MCP_Fetch_Handler extends \Intelligence\Handlers\MCPFetchHandler {
		public function __construct() {}

		public function run( array $config, \DataMachine\Core\ExecutionContext $context ): array {
			return $this->executeFetch( $config, $context );
		}
	}

	$pass     = 0;
	$fail     = 0;
	$failures = array();

	function smoke_assert( string $label, bool $cond, string $detail = '' ): void {
		global $pass, $fail, $failures;
		if ( $cond ) {
			++$pass;
			echo "  ✓ {$label}\n";
			return;
		}

		++$fail;
		$failures[] = array( 'label' => $label, 'detail' => $detail );
		echo "  ✗ {$label}" . ( $detail ? "\n      {$detail}" : '' ) . "\n";
	}

	function run_mcp_fetch( array $config ): array {
		$GLOBALS['mcp_fetch_failure_actions'] = array();
		$context                              = new \DataMachine\Core\ExecutionContext();
		$handler                              = new Testable_MCP_Fetch_Handler();
		$handler->run( $config, $context );

		return array(
			'context' => $context,
			'action'  => $GLOBALS['mcp_fetch_failure_actions'][0] ?? array(),
		);
	}

	echo "[1] timeout transport errors include actionable diagnostics\n";
	Intelligence_Context_Client::$load_provider_result = array(
		array(
			'name'        => 'search',
			'inputSchema' => array( 'properties' => array() ),
		),
	);
	Intelligence_Context_Client::$execute_tool_result  = array(
		'success'           => false,
		'error'             => 'ETIMEDOUT while calling upstream MCP server',
		'failure_class'     => 'timeout_transport',
		'raw_error_excerpt' => 'RuntimeException: ETIMEDOUT while calling upstream MCP server',
	);
	$result = run_mcp_fetch(
		array(
			'server'   => 'example',
			'provider' => 'docs',
			'tool'     => 'search',
			'params'   => array(
				'query' => 'REST API',
				'token' => 'secret-token',
			),
		)
	);
	$artifact = $result['action'][2] ?? array();
	smoke_assert( 'job failed as mcp_fetch_failed', 'mcp_fetch_failed' === ( $result['action'][1] ?? '' ), json_encode( $result['action'] ) );
	smoke_assert( 'failure class preserved', 'timeout_transport' === ( $artifact['failure_class'] ?? '' ), json_encode( $artifact ) );
	smoke_assert( 'retry policy receives error_message', 'ETIMEDOUT while calling upstream MCP server' === ( $artifact['error_message'] ?? '' ), json_encode( $artifact ) );
	smoke_assert( 'provider agnostic identity preserved', 'example' === ( $artifact['server'] ?? '' ) && 'docs' === ( $artifact['provider'] ?? '' ) && 'search' === ( $artifact['tool'] ?? '' ), json_encode( $artifact ) );
	smoke_assert( 'params are summarized and redacted', '[redacted]' === ( $artifact['params_summary']['token'] ?? '' ), json_encode( $artifact ) );
	smoke_assert( 'raw error excerpt included', str_contains( (string) ( $artifact['raw_error_excerpt'] ?? '' ), 'ETIMEDOUT' ), json_encode( $artifact ) );

	echo "\n[2] missing loaded tool is classified before execution\n";
	Intelligence_Context_Client::$load_provider_result = array(
		array(
			'name'        => 'other-tool',
			'inputSchema' => array( 'properties' => array() ),
		),
	);
	Intelligence_Context_Client::$execute_tool_result  = array( 'success' => true, 'text' => '[]' );
	$result   = run_mcp_fetch( array( 'server' => 'example', 'provider' => 'docs', 'tool' => 'missing-tool', 'params' => array() ) );
	$artifact = $result['action'][2] ?? array();
	smoke_assert( 'missing tool class preserved', 'missing_tool' === ( $artifact['failure_class'] ?? '' ), json_encode( $artifact ) );
	smoke_assert( 'available tool excerpt included', str_contains( (string) ( $artifact['raw_error_excerpt'] ?? '' ), 'other-tool' ), json_encode( $artifact ) );

	echo "\n[3] auth/access errors keep dedicated job reason\n";
	Intelligence_Context_Client::$load_provider_result = array( 'error' => 'Access forbidden for configured provider' );
	$result                                            = run_mcp_fetch( array( 'server' => 'example', 'provider' => 'docs', 'tool' => 'search', 'params' => array() ) );
	$artifact                                          = $result['action'][2] ?? array();
	smoke_assert( 'auth reason is distinct from generic fetch failure', 'mcp_provider_access_forbidden' === ( $result['action'][1] ?? '' ), json_encode( $result['action'] ) );
	smoke_assert( 'auth failure class preserved', 'auth_access' === ( $artifact['failure_class'] ?? '' ), json_encode( $artifact ) );
	smoke_assert( 'auth retry context receives error_message', str_contains( (string) ( $artifact['error_message'] ?? '' ), 'Access forbidden for configured provider' ), json_encode( $artifact ) );

	echo "\n[4] provider overload exposes retry-visible error context\n";
	Intelligence_Context_Client::$load_provider_result = array( 'error' => 'Streamable HTTP MCP request failed with HTTP 503: Service unavailable' );
	$result                                            = run_mcp_fetch( array( 'server' => 'example', 'provider' => 'kb', 'tool' => 'search', 'params' => array() ) );
	$artifact                                          = $result['action'][2] ?? array();
	smoke_assert( 'provider overload keeps generic fetch reason', 'mcp_fetch_failed' === ( $result['action'][1] ?? '' ), json_encode( $result['action'] ) );
	smoke_assert( 'provider overload exposes retry-visible message', str_contains( (string) ( $artifact['error_message'] ?? '' ), 'HTTP 503' ), json_encode( $artifact ) );

	echo "\nSummary: {$pass} passed, {$fail} failed\n";
	if ( $fail > 0 ) {
		echo "\nFailures:\n";
		foreach ( $failures as $failure ) {
			echo '- ' . $failure['label'] . ( $failure['detail'] ? ': ' . $failure['detail'] : '' ) . "\n";
		}
		exit( 1 );
	}
}
