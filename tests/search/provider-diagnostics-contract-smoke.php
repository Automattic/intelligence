<?php
/**
 * Smoke tests for the canonical provider diagnostics contract.
 *
 * Run:
 *   php tests/search/provider-diagnostics-contract-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-provider-diagnostics.php';
require_once dirname( __DIR__, 2 ) . '/inc/read/class-intelligence-read-envelope.php';

function intel_provider_diag_assert( bool $cond, string $message ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

echo "=== provider-diagnostics-contract-smoke ===\n";

$search = Intelligence_Provider_Diagnostics::from_search_stats(
	array(
		'wiki'           => array(
			'count' => 0,
			'error' => '',
		),
		'example:status' => array(
			'count'      => 0,
			'error'      => 'server connected, exposed 0 provider(s), no provider matched filters',
			'server'     => 'example',
			'diagnostic' => 'mcp-provider-discovery-empty',
			'next_steps' => array( 'wp intelligence sources doctor --tools' ),
		),
		'blog'           => array(
			'count'     => 0,
			'error'     => 'no connected MCP server exposes provider "blog" (consulted: example)',
			'unmatched' => true,
		),
	)
);

$providers = array_column( $search['providers'], null, 'provider' );
$codes     = array_column( $search['diagnostics'], 'code' );

intel_provider_diag_assert( 'local' === ( $providers['wiki']['source_mode'] ?? '' ), 'local search source is reported as local' );
intel_provider_diag_assert( 'available' === ( $providers['wiki']['status'] ?? '' ), 'searched local source with zero hits remains available' );
intel_provider_diag_assert( 'not_exposed' === ( $providers['blog']['status'] ?? '' ), 'unmatched provider reports not_exposed status' );
intel_provider_diag_assert( in_array( 'mcp_provider_discovery_empty', $codes, true ), 'connected server with zero providers becomes a structured diagnostic' );
intel_provider_diag_assert( in_array( 'provider_unavailable', $codes, true ), 'unavailable provider becomes a structured diagnostic' );

$fallback = Intelligence_Provider_Diagnostics::from_search_stats(
	array(
		'example/slack' => array(
			'count'     => 1,
			'error'     => '',
			'discovery' => array(
				'status'                        => 'schema_mismatch',
				'fallback_used'                 => true,
				'fallback_provider_source'      => 'configured_sources',
				'discovered_providers'          => array(),
				'fallback_configured_providers' => array( 'slack' ),
			),
		),
	)
);
intel_provider_diag_assert( true === ( $fallback['providers'][0]['capabilities']['discovery']['fallback_used'] ?? false ), 'JSON provider contract retains configured discovery fallback metadata' );

$outcomes          = Intelligence_Provider_Diagnostics::from_search_stats(
	array(
		'wporg/slack'   => array( 'count' => 0, 'error' => '', 'skipped' => 'provider-not-exposed-by-server' ),
		'example/slack' => array( 'count' => 1, 'error' => '' ),
	)
);
$outcome_providers = array_column( $outcomes['providers'], null, 'provider' );
intel_provider_diag_assert( 'searched' === ( $outcome_providers['slack']['outcome'] ?? '' ), 'successful search outranks a sibling routing skip' );

$timeout_success = Intelligence_Provider_Diagnostics::from_search_stats(
	array(
		'wporg/slack'   => array( 'count' => 0, 'error' => 'Context-server request time budget exhausted.', 'timed_out' => true ),
		'example/slack' => array( 'count' => 1, 'error' => '' ),
	)
);
intel_provider_diag_assert( 'searched' === ( $timeout_success['providers'][0]['outcome'] ?? '' ), 'successful search outranks a sibling timeout' );

$failure_success = Intelligence_Provider_Diagnostics::from_search_stats(
	array(
		'wporg/slack'   => array( 'count' => 0, 'error' => 'Could not load provider.' ),
		'example/slack' => array( 'count' => 1, 'error' => '' ),
	)
);
intel_provider_diag_assert( 'searched' === ( $failure_success['providers'][0]['outcome'] ?? '' ), 'successful search outranks a sibling failure' );

$zero_searches = Intelligence_Provider_Diagnostics::from_search_stats(
	array(
		'wporg/slack'   => array( 'count' => 0, 'error' => '' ),
		'example/slack' => array( 'count' => 0, 'error' => '' ),
	)
);
intel_provider_diag_assert( 'searched_zero' === ( $zero_searches['providers'][0]['outcome'] ?? '' ), 'all successful zero-hit searches aggregate as searched_zero' );

$read = Intelligence_Read_Envelope::error(
	'github:123',
	'Provider `github` exposes no fetch-shaped tool for this intent and no search-shaped fallback tool.',
	array(
		'source' => 'github',
		'via'    => Intelligence_Read_Envelope::VIA_SOURCE_ID,
	)
);

intel_provider_diag_assert( is_array( $read['providers'] ?? null ), 'read error envelope includes providers array' );
intel_provider_diag_assert( 'no_read_tool' === ( $read['providers'][0]['status'] ?? '' ), 'read no-fetch error maps to no_read_tool status' );
intel_provider_diag_assert( 'no_read_tool' === ( $read['diagnostics'][0]['code'] ?? '' ), 'read no-fetch error maps to no_read_tool diagnostic' );
intel_provider_diag_assert( ! array_key_exists( 'outcome', $read['providers'][0] ?? array() ), 'read providers omit search-only outcomes' );

$warnings = array();
set_error_handler(
	static function ( int $severity, string $message ) use ( &$warnings ): bool {
		$warnings[] = $message;
		return true;
	}
);
$normal_read = Intelligence_Provider_Diagnostics::merge(
	array(
		'providers' => array(
			array(
				'provider' => 'blog',
				'readable' => true,
				'status'   => 'available',
			),
		),
	),
	array(
		'providers' => array(
			array(
				'provider'    => 'blog',
				'diagnostics' => array(
					array(
						'code'     => 'read_search_fallback_failed',
						'provider' => 'blog',
						'message'  => 'Search fallback returned no matching item.',
					),
				),
			),
		),
	)
);
restore_error_handler();

intel_provider_diag_assert( empty( $warnings ), 'sparse normal read provider rows merge without PHP warnings' );
intel_provider_diag_assert( 'available' === ( $normal_read['providers'][0]['status'] ?? '' ), 'normal read provider status is preserved after sparse merge' );
intel_provider_diag_assert( 'read_search_fallback_failed' === ( $normal_read['providers'][0]['diagnostics'][0]['code'] ?? '' ), 'structured provider diagnostics are preserved after sparse merge' );

echo "\nAll provider diagnostics contract smoke tests passed.\n";
