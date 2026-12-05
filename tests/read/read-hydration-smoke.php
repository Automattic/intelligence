<?php
/**
 * Smoke tests for shared read hydration and MCP response decoding.
 *
 * Run:
 *   php tests/read/read-hydration-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}
if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $flags = 0 ) {
		return json_encode( $data, $flags );
	}
}

require_once __DIR__ . '/../../inc/read/class-intelligence-read-envelope.php';
require_once __DIR__ . '/../../inc/class-intelligence-mcp-response.php';
require_once __DIR__ . '/../../inc/read/class-intelligence-read-hydration.php';

function intel_hydration_assert( bool $cond, string $message, array $context = array() ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}" . ( empty( $context ) ? '' : ': ' . wp_json_encode( $context ) ) . "\n";
	exit( 1 );
}

echo "=== read-hydration-smoke ===\n";

$ctx = array(
	'ref'      => 'docs:alpha',
	'provider' => 'docs',
	'id'       => 'alpha',
	'url'      => 'https://docs.example.test/alpha',
	'via'      => Intelligence_Read_Envelope::VIA_SOURCE_ID,
	'extra'    => array( 'comment_id' => '42' ),
);
$tool = array( 'name' => 'get-doc' );

$raw = wp_json_encode(
	array(
		'content' => array(
			array(
				'type' => 'text',
				'text' => wp_json_encode(
					array(
						'data' => array(
							'title'      => 'Alpha',
							'body'       => 'Body with comment 42 and more content.',
							'updated_at' => '2026-01-02T03:04:05Z',
						)
					)
				),
			),
		),
	)
);

$decoded = Intelligence_MCP_Response::decode( $raw );
intel_hydration_assert( 'Alpha' === ( $decoded['title'] ?? '' ), 'MCP content/data wrappers decode once to provider data', $decoded );

$full = Intelligence_Read_Hydration::from_mcp_response( $ctx, $tool, $raw );
intel_hydration_assert( ! empty( $full['success'] ), 'full hydration builds a read envelope', $full );
intel_hydration_assert( 'full' === ( $full['metadata']['_intelligence_read_hydration']['mode'] ?? '' ), 'full hydration mode is explicit', $full );
intel_hydration_assert( false === ( $full['metadata']['_intelligence_read_hydration']['preview_only'] ?? true ), 'full hydration is not preview-only', $full );
intel_hydration_assert( true === ( $full['metadata']['comment_fragment']['resolved'] ?? false ), 'comment fragment metadata survives central hydration', $full );

$structured = Intelligence_Read_Envelope::build(
	array(
		'ref' => 'docs:structured',
		'body' => 'Structured evidence body.',
		'evidence' => array( 'schema' => 'intelligence/structured-evidence/v1' ),
	)
);
intel_hydration_assert( 'intelligence/structured-evidence/v1' === ( $structured['evidence']['schema'] ?? '' ), 'read envelopes preserve a provider-neutral evidence schema', $structured );

$bounded = Intelligence_Read_Hydration::from_mcp_response( $ctx, $tool, $raw, array( 'max_body_chars' => 12 ) );
intel_hydration_assert( strlen( $bounded['body'] ) <= 15, 'bounded hydration caps body text', $bounded );
intel_hydration_assert( 12 === (int) ( $bounded['metadata']['_intelligence_read_hydration']['bounded']['max_body_chars'] ?? 0 ), 'bounded hydration records cap metadata', $bounded );

$preview = Intelligence_Read_Hydration::from_search_result_preview(
	$ctx,
	array( 'name' => 'search' ),
	array(
		'source_label' => 'Docs',
		'id'           => 'alpha',
		'title'        => 'Alpha',
		'snippet'      => 'Preview only.',
		'permalink'    => 'https://docs.example.test/alpha',
	)
);
intel_hydration_assert( 'search-preview' === ( $preview['metadata']['_intelligence_read_hydration']['mode'] ?? '' ), 'search fallback mode is preview-only', $preview );
intel_hydration_assert( 'snippet' === ( $preview['metadata']['_intelligence_read_hydration']['content_kind'] ?? '' ), 'search fallback content is explicitly a snippet', $preview );
intel_hydration_assert( true === ( $preview['metadata']['_intelligence_read_hydration']['preview_only'] ?? false ), 'search fallback marks preview_only', $preview );

echo "\nAll read hydration smoke tests passed.\n";
