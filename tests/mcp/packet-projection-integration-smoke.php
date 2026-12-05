<?php
/**
 * Integration smoke: drive Data Machine's DataPacketPromptProjector
 * with the Intelligence MCP projection filter actually registered, so
 * the three-arg filter signature ($projected, $canonical, $context)
 * is exercised exactly as Data Machine invokes it in production.
 *
 *   php tests/mcp/packet-projection-integration-smoke.php
 *
 * Skips with a clear message if the Data Machine source checkout is
 * not available locally.
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

$candidate_paths = array(
	__DIR__ . '/../../../data-machine/inc/Engine/AI/DataPacketPromptProjector.php',
	__DIR__ . '/../../../../data-machine/inc/Engine/AI/DataPacketPromptProjector.php',
	dirname( __DIR__, 3 ) . '/data-machine/inc/Engine/AI/DataPacketPromptProjector.php',
);

$dm_projector_path = null;
foreach ( $candidate_paths as $candidate ) {
	if ( is_file( $candidate ) ) {
		$dm_projector_path = $candidate;
		break;
	}
}

if ( null === $dm_projector_path ) {
	echo "[SKIP] Data Machine source not found locally — integration smoke skipped.\n";
	exit( 0 );
}

$intelligence_test_filters = array();

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
		global $intelligence_test_filters;
		$intelligence_test_filters[ $hook ][ $priority ][] = array(
			'callback'      => $callback,
			'accepted_args' => $accepted_args,
		);
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook, $value, ...$args ) {
		global $intelligence_test_filters;
		if ( empty( $intelligence_test_filters[ $hook ] ) ) {
			return $value;
		}

		ksort( $intelligence_test_filters[ $hook ] );
		foreach ( $intelligence_test_filters[ $hook ] as $callbacks ) {
			foreach ( $callbacks as $filter ) {
				$accepted_args = max( 1, (int) $filter['accepted_args'] );
				$filter_args   = array_slice( array_merge( array( $value ), $args ), 0, $accepted_args );
				$value         = $filter['callback']( ...$filter_args );
			}
		}

		return $value;
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $flags = 0 ) {
		return json_encode( $data, $flags );
	}
}

require_once __DIR__ . '/../../inc/handlers/class-intelligence-mcp-packet-projector.php';
require_once $dm_projector_path;

\Intelligence\Handlers\Intelligence_MCP_Packet_Projector::register();

$failed = 0;
$total  = 0;

function assert_integration( string $name, bool $condition, string $detail = '' ): void {
	global $failed, $total;
	++$total;
	if ( $condition ) {
		echo "  [PASS] $name\n";
		return;
	}
	echo "  [FAIL] $name" . ( '' !== $detail ? " - $detail" : '' ) . "\n";
	++$failed;
}

echo "Intelligence MCP projector — Data Machine integration smoke\n";

$raw = array(
	'id'               => 42,
	'title'            => 'Compaction works',
	'url'              => 'https://example.com/post/42',
	'matching_content' => array( 'first <em>hit</em>', 'second hit' ),
);

$canonical = array(
	array(
		'type'     => 'fetch',
		'data'     => array(
			'title' => 'Compaction works',
			'body'  => wp_json_encode( $raw ),
		),
		'metadata' => array(
			'source_type'     => 'mcp',
			'item_identifier' => 'mcp_demo_demo_demo_42',
			'mcp_server'      => 'demo',
			'mcp_provider'    => 'demo',
			'mcp_tool'        => 'demo',
			'mcp_raw_item'    => $raw,
		),
	),
);
$canonical_before = $canonical;

$context  = array(
	'job_id'           => 999,
	'pipeline_id'      => 7,
	'flow_id'          => 11,
	'flow_step_id'     => 'flow_step_ai',
	'pipeline_step_id' => 'pipeline_step_ai',
);
$projected = \DataMachine\Engine\AI\DataPacketPromptProjector::project( $canonical, $context );

assert_integration( 'canonical packet untouched after DM projection', $canonical_before === $canonical );
assert_integration( 'integration projected body dropped', ! isset( $projected[0]['data']['body'] ) );
assert_integration( 'integration matching_content cleaned', 'first hit' === ( $projected[0]['data']['matching_content'][0] ?? '' ) );
assert_integration( 'integration url promoted', 'https://example.com/post/42' === ( $projected[0]['data']['url'] ?? '' ) );
assert_integration( 'integration mcp_raw_item stripped', ! isset( $projected[0]['metadata']['mcp_raw_item'] ) );
assert_integration( 'integration provenance preserved', 'demo' === ( $projected[0]['metadata']['mcp_server'] ?? '' ) );

$canonical_bytes = strlen( wp_json_encode( $canonical, JSON_UNESCAPED_UNICODE ) );
$projected_bytes = strlen( wp_json_encode( $projected, JSON_UNESCAPED_UNICODE ) );
assert_integration(
	'projected JSON smaller via DM projector path',
	$projected_bytes < $canonical_bytes,
	"canonical=$canonical_bytes projected=$projected_bytes"
);

echo "\n$total assertions, $failed failures\n";
if ( $failed > 0 ) {
	exit( 1 );
}
