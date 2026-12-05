<?php
/**
 * Smoke tests for MCP missing source-content guard.
 *
 *   php tests/mcp/missing-source-content-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace Automattic\PhpMcpClient\Client {
	if ( ! class_exists( McpClient::class, false ) ) {
		class McpClient {}
	}
}

namespace DataMachine\Core {
	if ( ! class_exists( ExecutionContext::class, false ) ) {
		class ExecutionContext {
			/** @var array<int,array{level:string,message:string,context:array}> */
			public array $logs = array();

			public function log( string $level, string $message, array $context = array() ): void {
				$this->logs[] = compact( 'level', 'message', 'context' );
			}

			public function getJobId(): int {
				return 676;
			}

			public function getFlowStepId(): string {
				return 'mcp-fetch-smoke';
			}

			public function getAgentId(): ?int {
				return null;
			}
		}
	}
}

namespace DataMachine\Core\Steps {
	if ( ! trait_exists( HandlerRegistrationTrait::class, false ) ) {
		trait HandlerRegistrationTrait {
			public static function registerHandler( string $slug, string $type, string $class, string $label, string $description, bool $requires_auth = false, $auth_provider = null, $settings_class = null, $extra = null ): void {}
		}
	}
}

namespace DataMachine\Core\Steps\Fetch {
	use DataMachine\Core\ExecutionContext;

	if ( ! class_exists( FreshCandidateCollector::class, false ) ) {
		class FreshCandidateCollector {
			public function __construct( ExecutionContext $context, int $max_items = 0 ) {}
			public function offer( string $identifier, mixed $payload = null ): bool { return true; }
			public function isFull(): bool { return false; }
			public function markExhausted(): void {}
			public function count(): int { return 0; }
			public function getAccepted(): array { return array(); }
			public function getDiagnostics(): array { return array(); }
		}
	}
}

namespace DataMachine\Core\Steps\Fetch\Handlers {
	if ( ! class_exists( FetchHandler::class, false ) ) {
		abstract class FetchHandler {
			public function __construct( string $slug ) {}
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
	}

	if ( ! function_exists( '__' ) ) {
		function __( string $text, string $domain = 'default' ): string { unset( $domain ); return $text; }
	}

	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $data, $flags = 0 ) { return json_encode( $data, $flags ); }
	}

	if ( ! function_exists( 'absint' ) ) {
		function absint( $value ): int { return abs( (int) $value ); }
	}

	if ( ! function_exists( 'do_action' ) ) {
		function do_action( string $hook, ...$args ): void {
			$GLOBALS['mcp_missing_source_actions'][] = array(
				'hook' => $hook,
				'args' => $args,
			);
		}
	}

	require_once dirname( __DIR__, 2 ) . '/inc/handlers/class-mcp-fetch-handler.php';

	$failures = 0;
	$assert   = static function ( bool $condition, string $message, string $detail = '' ) use ( &$failures ): void {
		if ( $condition ) {
			echo "  [PASS] {$message}\n";
			return;
		}

		++$failures;
		echo "  [FAIL] {$message}" . ( '' !== $detail ? "\n    {$detail}" : '' ) . "\n";
	};

	$handler   = new \Intelligence\Handlers\MCPFetchHandler();
	$normalize = new \ReflectionMethod( $handler, 'normalizeResult' );
	$validate = new \ReflectionMethod( $handler, 'validateUsableResultItems' );

	$validate_result = static function ( array $result ) use ( $handler, $validate ): array {
		$GLOBALS['mcp_missing_source_actions'] = array();
		$context                              = new \DataMachine\Core\ExecutionContext();
		$valid                                = (bool) $validate->invokeArgs( $handler, array( &$result, $context, 'test-server', 'test-provider', 'search' ) );
		return array(
			'valid'   => $valid,
			'result'  => $result,
			'context' => $context,
		);
	};

	echo "MCP missing source-content guard smoke\n";

	$metadata_only = (array) $normalize->invoke(
		$handler,
		wp_json_encode( array(
			array(
				'id'         => 'item-1',
				'title'      => 'Metadata-only result',
				'url'        => 'https://example.com/item-1',
				'snippet'    => 'Search snippet only',
				'created_at' => '2026-05-21T00:00:00Z',
			),
		) ),
		'test-server',
		'test-provider',
		'search'
	);

	$assert( '' === ( $metadata_only['items'][0]['content'] ?? null ), 'metadata-only normalized item has no pseudo-content' );
	$assert( 'missing_source_content' === ( $metadata_only['items'][0]['metadata']['source_content_status'] ?? null ), 'metadata-only item declares missing source content' );
	$metadata_only_validation = $validate_result( $metadata_only );
	$assert( false === $metadata_only_validation['valid'], 'metadata-only packet fails before AI relevance' );
	$assert( 'datamachine_fail_job' === ( $GLOBALS['mcp_missing_source_actions'][0]['hook'] ?? null ), 'missing source content fails the fetch job' );
	$assert( 'missing_source_content' === ( $GLOBALS['mcp_missing_source_actions'][0]['args'][1] ?? null ), 'failure reason is missing_source_content' );

	$usable = (array) $normalize->invoke(
		$handler,
		wp_json_encode( array(
			array(
				'id'    => 'item-2',
				'title' => 'Hydrated result',
				'url'   => 'https://example.com/item-2',
				'body'  => 'Full provider-normalized source body.',
			),
		) ),
		'test-server',
		'test-provider',
		'search'
	);
	$assert( 'Full provider-normalized source body.' === ( $usable['items'][0]['content'] ?? null ), 'usable body remains packet content' );
	$usable_validation = $validate_result( $usable );
	$assert( true === $usable_validation['valid'], 'usable source content can reach AI relevance' );
	$assert( empty( $GLOBALS['mcp_missing_source_actions'] ), 'usable source content does not fail the fetch job' );

	$partial = (array) $normalize->invoke(
		$handler,
		wp_json_encode( array(
			array(
				'id'    => 'item-4',
				'title' => 'Hydrated result in mixed packet',
				'url'   => 'https://example.com/item-4',
				'body'  => 'Full hydrated source content from one result.',
			),
			array(
				'id'      => 'item-5',
				'title'   => 'Metadata-only result in mixed packet',
				'url'     => 'https://example.com/item-5',
				'snippet' => 'Search snippet only',
			),
		) ),
		'test-server',
		'test-provider',
		'search'
	);
	$partial_validation = $validate_result( $partial );
	$assert( true === $partial_validation['valid'], 'mixed packet with usable content does not fail the fetch job' );
	$assert( 1 === count( $partial_validation['result']['items'] ?? array() ), 'mixed packet drops only unusable items' );
	$assert( 'https://example.com/item-4' === ( $partial_validation['result']['items'][0]['metadata']['source_url'] ?? null ), 'mixed packet preserves usable hydrated item' );
	$assert( 1 === ( $partial_validation['result']['diagnostics']['usable_source_content_items'] ?? null ), 'mixed packet records usable item count' );
	$assert( 1 === ( $partial_validation['result']['diagnostics']['dropped_source_content_items'] ?? null ), 'mixed packet records dropped item count' );
	$assert( 'https://example.com/item-5' === ( $partial_validation['result']['diagnostics']['missing_source_content_items'][0]['source_url'] ?? null ), 'mixed packet records bounded dropped item diagnostics' );
	$assert( empty( $GLOBALS['mcp_missing_source_actions'] ), 'mixed packet does not fail the fetch job' );

	$declared_unhydrated = (array) $normalize->invoke(
		$handler,
		wp_json_encode( array(
			array(
				'id'               => 'item-3',
				'title'            => 'Declared unhydrated result',
				'url'              => 'https://example.com/item-3',
				'body'             => 'Placeholder body from provider.',
				'hydration_status' => 'unhydrated',
			),
		) ),
		'test-server',
		'test-provider',
		'search'
	);
	$declared_unhydrated_validation = $validate_result( $declared_unhydrated );
	$assert( false === $declared_unhydrated_validation['valid'], 'declared unhydrated packet fails even with placeholder content' );
	$assert( 'missing_source_content' === ( $GLOBALS['mcp_missing_source_actions'][0]['args'][1] ?? null ), 'declared unhydrated packet uses missing_source_content reason' );

	$empty_validation = $validate_result( array( 'items' => array() ) );
	$assert( true === $empty_validation['valid'], 'empty provider result remains a clean no-item result' );

	if ( $failures > 0 ) {
		exit( 1 );
	}

	echo "MCP missing source-content guard smoke passed.\n";
}
