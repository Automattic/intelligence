<?php
/**
 * Smoke tests for read's search-backed hydration fallback.
 *
 * Runs via:
 *
 *   php tests/read/search-backed-fallback-smoke.php
 *
 * @package Intelligence\Tests
 * @since 0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $flags = 0 ) {
		return json_encode( $data, $flags );
	}
}

require_once dirname( __DIR__, 1 ) . '/../inc/read/class-intelligence-read-envelope.php';
require_once dirname( __DIR__, 1 ) . '/../inc/class-intelligence-mcp-response.php';
require_once dirname( __DIR__, 1 ) . '/../inc/read/class-intelligence-read-hydration.php';
require_once dirname( __DIR__, 1 ) . '/../inc/read/class-intelligence-read-remote.php';

function intel_assert( bool $cond, string $message ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

function intel_private_static( string $method, array $args ) {
	$ref = new ReflectionMethod( 'Intelligence_Read_Remote', $method );
	return $ref->invokeArgs( null, $args );
}

echo "=== search-backed-fallback-smoke ===\n";

$ctx = array(
	'ref'      => 'codesearch:src/agents/class-agents-store.php',
	'provider' => 'codesearch',
	'id'       => 'src/agents/class-agents-store.php',
	'url'      => '',
	'via'      => Intelligence_Read_Envelope::VIA_SOURCE_ID,
	'extra'    => array(),
);

echo "\n[1] path-shaped refs add generic path hint\n";
$tool = array(
	'name'        => 'search',
	'description' => 'Search code.',
	'inputSchema' => array(
		'type'       => 'object',
		'properties' => array(
			'query' => array( 'type' => 'string' ),
			'type'  => array( 'type' => 'string', 'enum' => array( 'text', 'path' ) ),
		),
	),
);
$hints = intel_private_static( 'search_fallback_hints', array( $tool, $ctx ) );
intel_assert( 'path' === ( $hints['type'] ?? '' ), 'type=path inferred for slash-bearing source id' );

echo "\n[2] best hit prefers exact path match\n";
$hits = array(
	array(
		'id'        => 'unrelated',
		'title'     => 'unrelated.php',
		'snippet'   => 'wrong file',
		'permalink' => '',
		'meta'      => array( 'path' => 'src/other.php' ),
	),
	array(
		'id'        => 'class.agents-store.php',
		'title'     => 'class.agents-store.php',
		'snippet'   => 'class AgentsStore lives here',
		'permalink' => '',
		'meta'      => array( 'path' => 'src/agents/class-agents-store.php' ),
	),
);
$best = intel_private_static( 'best_search_fallback_hit', array( $hits, $ctx ) );
intel_assert( 'class AgentsStore lives here' === ( $best['snippet'] ?? '' ), 'exact path match beats first result' );

echo "\n[3] envelope marks fallback as search-backed\n";
$envelope = intel_private_static( 'build_search_backed_envelope', array( $ctx, $tool, $best ) );
intel_assert( ! empty( $envelope['success'] ), 'fallback envelope is a usable success' );
intel_assert( $ctx['id'] === ( $envelope['resolved']['id'] ?? '' ), 'resolved id preserves requested source id' );
intel_assert( 'search' === ( $envelope['resolved']['tool'] ?? '' ), 'resolved tool is search' );
intel_assert( 'class AgentsStore lives here' === ( $envelope['body'] ?? '' ), 'body is normalized search snippet' );
intel_assert( 'text' === ( $envelope['body_format'] ?? '' ), 'body format is text' );
intel_assert( 'search-preview' === ( $envelope['metadata']['_intelligence_read_hydration']['mode'] ?? '' ), 'metadata declares search-preview hydration' );
intel_assert( true === ( $envelope['metadata']['_intelligence_read_hydration']['preview_only'] ?? false ), 'metadata marks fallback as preview only' );
intel_assert( 'snippet' === ( $envelope['metadata']['_intelligence_read_hydration']['content_kind'] ?? '' ), 'metadata marks fallback body as snippet' );

echo "\nAll search-backed fallback smoke tests passed.\n";
