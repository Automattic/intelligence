<?php
/**
 * Smoke tests for search normalizer diagnostics.
 *
 * Runs via:
 *
 *   php tests/search/search-normalizer-diagnostics-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ) {
		return strip_tags( (string) $text );
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/search/class-intelligence-search-result.php';
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-mcp-response.php';
require_once dirname( __DIR__, 2 ) . '/inc/search/class-intelligence-search-normalizer.php';

function intel_search_diag_assert( bool $cond, string $message ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

echo "=== search-normalizer-diagnostics-smoke ===\n";

$raw = array(
	'tickets' => array(
		array(
			'id'  => 50781,
			'url' => 'https://example.test',
		),
	),
);

$normalized = Intelligence_Search_Normalizer::normalize( $raw, 'trac', 'Trac' );
$diagnostic = Intelligence_Search_Normalizer::normalize_with_diagnostics( $raw, 'trac', 'Trac' );

intel_search_diag_assert( array() === $normalized, 'default normalize still drops id+url-only rows' );
intel_search_diag_assert( array() === $diagnostic['results'], 'diagnostic path returns no displayable results' );
intel_search_diag_assert( 1 === (int) $diagnostic['diagnostics']['items_seen'], 'diagnostics count one wrapped item seen' );
intel_search_diag_assert( 0 === (int) $diagnostic['diagnostics']['normalized_count'], 'diagnostics count zero normalized items' );
intel_search_diag_assert( 1 === (int) $diagnostic['diagnostics']['dropped_count'], 'diagnostics count one dropped item' );
intel_search_diag_assert( 'tickets' === (string) $diagnostic['diagnostics']['wrapper_key'], 'diagnostics record tickets wrapper key' );
intel_search_diag_assert( 1 === (int) ( $diagnostic['diagnostics']['drop_reasons']['missing_display_fields'] ?? 0 ), 'diagnostics record missing_display_fields drop reason' );

$displayable = Intelligence_Search_Normalizer::normalize_with_diagnostics(
	array(
		'items' => array(
			array(
				'id'      => 50782,
				'url'     => 'https://example.test/ticket/50782',
				'summary' => 'REST API ticket has a display title',
			),
		),
	),
	'trac',
	'Trac'
);

intel_search_diag_assert( 1 === count( $displayable['results'] ), 'displayable wrapped row still normalizes' );
intel_search_diag_assert( 0 === (int) $displayable['diagnostics']['dropped_count'], 'displayable wrapped row is not counted as dropped' );
intel_search_diag_assert( 'items' === (string) $displayable['diagnostics']['wrapper_key'], 'items wrapper key is reported' );

$diagnostics_only = Intelligence_Search_Normalizer::normalize_with_diagnostics(
	array(
		'diagnostics' => array(
			array(
				'severity' => 'warning',
				'code'     => 'provider_unavailable',
				'message'  => 'Slack provider is unavailable.',
			),
		),
	),
	'slack',
	'Slack'
);

intel_search_diag_assert( array() === $diagnostics_only['results'], 'diagnostics-only wrapper does not produce search results' );
intel_search_diag_assert( 1 === (int) $diagnostics_only['diagnostics']['dropped_count'], 'diagnostics-only wrapper records one dropped diagnostic item' );
intel_search_diag_assert( 1 === (int) ( $diagnostics_only['diagnostics']['drop_reasons']['diagnostic_item'] ?? 0 ), 'diagnostics-only wrapper records diagnostic_item drop reason' );

$diagnostic_list = Intelligence_Search_Normalizer::normalize_with_diagnostics(
	array(
		array(
			'severity' => 'error',
			'code'     => 'mcp_provider_unreachable',
			'message'  => 'Provider search failed.',
		),
	),
	'mcp',
	'MCP'
);

intel_search_diag_assert( array() === $diagnostic_list['results'], 'top-level diagnostic list does not produce search results' );
intel_search_diag_assert( '$' === (string) $diagnostic_list['diagnostics']['wrapper_key'], 'top-level diagnostic list still reports root wrapper' );

$diagnostic_with_result_url = Intelligence_Search_Normalizer::normalize_with_diagnostics(
	array(
		array(
			'severity' => 'info',
			'code'     => 'status_note',
			'message'  => 'Issue includes a provider diagnostic note.',
			'url'      => 'https://example.test/issue/123',
		),
	),
	'github',
	'GitHub'
);

intel_search_diag_assert( 1 === count( $diagnostic_with_result_url['results'] ), 'diagnostic-shaped item with a result URL remains displayable' );
intel_search_diag_assert( 'https://example.test/issue/123' === (string) ( $diagnostic_with_result_url['results'][0]['read_ref'] ?? '' ), 'permalink becomes the default read ref' );

$result_with_explicit_read_ref = Intelligence_Search_Normalizer::normalize(
	array(
		'results' => array(
			array(
				'id'       => 'opaque-search-id',
				'title'    => 'Readable result',
				'url'      => 'https://example.test/readable-result',
				'read_ref' => 'docs:readable-result',
			),
		),
	),
	'docs',
	'Docs'
);
intel_search_diag_assert( 'docs:readable-result' === (string) ( $result_with_explicit_read_ref[0]['read_ref'] ?? '' ), 'explicit read_ref is preserved over permalink' );

echo "\nAll search normalizer diagnostics smoke tests passed.\n";
