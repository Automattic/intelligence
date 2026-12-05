<?php
/**
 * Smoke tests for MCP fetch result post-processing.
 *
 *   php tests/mcp/fetch-post-processing-smoke.php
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
				return 456;
			}

			public function getFlowStepId(): string {
				return 'step-post-process';
			}

			public function getAgentId(): ?int {
				return null;
			}
		}
	}
}

namespace DataMachine\Core\Steps\Fetch {
	if ( ! class_exists( __NAMESPACE__ . '\\FreshCandidateCollector' ) ) {
		class FreshCandidateCollector {}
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

	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $data, $flags = 0 ) {
			return json_encode( $data, $flags );
		}
	}

	if ( ! function_exists( 'absint' ) ) {
		function absint( $maybeint ) {
			return abs( (int) $maybeint );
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

	$GLOBALS['mcp_fetch_post_process_filters'] = array();
	$GLOBALS['mcp_fetch_post_process_actions'] = array();

	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
		$GLOBALS['mcp_fetch_post_process_filters'][ $hook ][ $priority ][] = array(
			'callback'      => $callback,
			'accepted_args' => $accepted_args,
		);
	}

	function apply_filters( string $hook, $value, ...$args ) {
		$callbacks = $GLOBALS['mcp_fetch_post_process_filters'][ $hook ] ?? array();
		ksort( $callbacks );
		foreach ( $callbacks as $group ) {
			foreach ( $group as $registration ) {
				$value = $registration['callback']( ...array_slice( array_merge( array( $value ), $args ), 0, $registration['accepted_args'] ) );
			}
		}
		return $value;
	}

	function do_action( string $hook, ...$args ): void {
		if ( 'datamachine_fail_job' === $hook ) {
			$GLOBALS['mcp_fetch_post_process_actions'][] = $args;
		}
	}

	class Intelligence_Context_Client {
		public static array $servers = array(
			'direct' => array(),
		);

		public static array $tool_result = array();

		public static function all_server_configs( string $agent_slug = '' ): array {
			unset( $agent_slug );
			return self::$servers;
		}

		public static function safe_call_result( $client, string $tool, array $params, float $timeout = 30.0 ): array {
			unset( $client, $tool, $params, $timeout );
			return self::$tool_result;
		}
	}

	function datamachine_mcp_connect( string $server_id, array $context = array() ): array {
		unset( $server_id, $context );
		return array(
			'client'    => new \Automattic\PhpMcpClient\Client\McpClient(),
			'providers' => array(),
		);
	}

	class Intelligence_DataMachine_MCP_Adapter {
		public static function connect( string $server_key, string $agent_slug = '' ) {
			unset( $server_key, $agent_slug );
			return datamachine_mcp_connect( 'direct' );
		}
	}

	require_once dirname( __DIR__, 2 ) . '/inc/handlers/class-mcp-fetch-handler.php';

	class Testable_MCP_Fetch_Post_Process_Handler extends \Intelligence\Handlers\MCPFetchHandler {
		public function __construct() {}

		public function run( array $config, \DataMachine\Core\ExecutionContext $context ): array {
			return $this->executeFetch( $config, $context );
		}
	}

	$failures = 0;
	$assert   = static function ( bool $condition, string $message, string $detail = '' ) use ( &$failures ): void {
		if ( $condition ) {
			echo "  [PASS] {$message}\n";
			return;
		}

		++$failures;
		echo "  [FAIL] {$message}" . ( $detail ? "\n      {$detail}" : '' ) . "\n";
	};

	$run = static function (): array {
		$GLOBALS['mcp_fetch_post_process_actions'] = array();
		$context = new \DataMachine\Core\ExecutionContext();
		$handler = new Testable_MCP_Fetch_Post_Process_Handler();
		$result  = $handler->run(
			array(
				'server' => 'direct',
				'tool'   => 'search',
			),
			$context
		);

		return array( $result, $context, $GLOBALS['mcp_fetch_post_process_actions'] );
	};

	echo "MCP fetch post-processing smoke\n";

	Intelligence_Context_Client::$tool_result = array(
		'success' => true,
		'text'    => wp_json_encode(
			array(
				array(
					'title' => 'Original title',
					'body'  => 'Original body',
				)
			)
		),
	);

	list( $default_result ) = $run();
	$assert( 'Original title' === ( $default_result['items'][0]['title'] ?? '' ), 'default result title is unchanged', wp_json_encode( $default_result ) );
	$assert( 'Original body' === ( $default_result['items'][0]['content'] ?? '' ), 'default result content is unchanged', wp_json_encode( $default_result ) );

	add_filter(
		'intelligence_mcp_fetch_item',
		static function ( $item, array $filter_context ) {
			$item['content'] .= ' transformed by item filter';
			$item['metadata']['filter_context_provider'] = (string) ( $filter_context['provider'] ?? '' );
			$item['metadata']['filter_context_tool']     = (string) ( $filter_context['tool'] ?? '' );
			return $item;
		},
		10,
		2
	);
	add_filter(
		'intelligence_mcp_fetch_result',
		static function ( array $result, array $filter_context ): array {
			$result['diagnostics']['post_processed_by'] = 'smoke';
			$result['diagnostics']['context_server_key'] = (string) ( $filter_context['server_key'] ?? '' );
			return $result;
		},
		10,
		2
	);

	list( $filtered_result ) = $run();
	$assert( str_contains( (string) ( $filtered_result['items'][0]['content'] ?? '' ), 'transformed by item filter' ), 'item filter can transform normalized content', wp_json_encode( $filtered_result ) );
	$assert( 'search' === ( $filtered_result['items'][0]['metadata']['filter_context_tool'] ?? '' ), 'item filter receives tool context', wp_json_encode( $filtered_result ) );
	$assert( 'smoke' === ( $filtered_result['diagnostics']['post_processed_by'] ?? '' ), 'result filter can transform diagnostics', wp_json_encode( $filtered_result ) );
	$assert( 'direct' === ( $filtered_result['diagnostics']['context_server_key'] ?? '' ), 'result filter receives server context', wp_json_encode( $filtered_result ) );

	$GLOBALS['mcp_fetch_post_process_filters'] = array();
	add_filter(
		'intelligence_mcp_fetch_result',
		static function ( array $result ): array {
			unset( $result );
			return array(
				'success'        => false,
				'error'          => 'Provider-specific post-processing rejected every item.',
				'failure_class'  => 'post_process_rejected_items',
				'failure_reason' => 'post_process_failed',
			);
		},
		10,
		1
	);

	list( $failed_result, , $actions ) = $run();
	$failed = $actions[0] ?? array();
	$assert( array() === $failed_result, 'post-processor failure returns no fetch items', wp_json_encode( $failed_result ) );
	$assert( 'post_process_failed' === ( $failed[1] ?? '' ), 'post-processor failure marks job failed with custom reason', wp_json_encode( $failed ) );
	$assert( 'post_process_rejected_items' === ( $failed[2]['failure_class'] ?? '' ), 'post-processor failure preserves failure class', wp_json_encode( $failed ) );

	if ( $failures > 0 ) {
		exit( 1 );
	}

	echo "MCP fetch post-processing smoke passed.\n";
}
