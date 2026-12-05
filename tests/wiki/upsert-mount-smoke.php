<?php
/**
 * Smoke tests for the wiki_upsert handler's mount-point contract
 *.
 *
 * `fixed_parent_path` is a MOUNT, not a fallback default. The AI's
 * `parent_path` is treated as a sub-path RELATIVE to the mount; both
 * are joined under the mount before the underlying ability sees a
 * single `parent` reference. The AI writes inside the mount.
 *
 * Two surfaces exercised here:
 *   1. The pure `compose_parent_path()` join rule.
 *   2. The dynamic `registerTools()` description, which adapts to the
 *      flow's mount so the AI is told the right scope.
 *
 *   php tests/wiki/upsert-mount-smoke.php
 *
 * Pure PHP. No PHPUnit, no WP boot. Stubs the heavy DM parent class
 * + `HandlerRegistrationTrait` so the handler file can load without
 * dragging in DM core.
 *
 * @package Intelligence\Tests
 * @since   0.13.2
 */

// ---------------------------------------------------------------------
// DM core stubs — just enough to load the handler file.
// ---------------------------------------------------------------------

namespace DataMachine\Core\Steps {
	if ( ! trait_exists( 'HandlerRegistrationTrait' ) ) {
		trait HandlerRegistrationTrait {
			protected static function registerHandler( ...$args ) {
				// no-op for unit tests — registration is integration-tested elsewhere
			}
		}
	}
}

namespace DataMachine\Core\Steps\Upsert\Handlers {
	if ( ! class_exists( 'UpsertHandler' ) ) {
		abstract class UpsertHandler {
			public function __construct() {}

			protected function errorResponse( string $message, array $data = array() ): array {
				return array( 'success' => false, 'error' => $message ) + $data;
			}
		}
	}
}

// ---------------------------------------------------------------------
// Translation + ABSPATH stubs.
// ---------------------------------------------------------------------

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	if ( ! function_exists( '__' ) ) {
		function __( string $s, string $domain = 'default' ): string { return $s; }
	}

	if ( ! function_exists( 'sanitize_text_field' ) ) {
		function sanitize_text_field( string $s ): string { return $s; }
	}

	if ( ! function_exists( 'sanitize_title' ) ) {
		function sanitize_title( string $s ): string { return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( $s ) ), '-' ); }
	}
}

// ---------------------------------------------------------------------
// Load the real handler.
// ---------------------------------------------------------------------

namespace {
	$intel_root = dirname( __DIR__, 2 );
	require_once $intel_root . '/inc/handlers/class-wiki-upsert-handler.php';

	use Intelligence\Handlers\WikiUpsertHandler;

	function ums_assert( bool $cond, string $msg ): void {
		if ( $cond ) { echo "  [PASS] {$msg}\n"; return; }
		echo "  [FAIL] {$msg}\n";
		exit( 1 );
	}

	// -----------------------------------------------------------------
	// [1] compose_parent_path: mount + ai sub-path → joined
	// -----------------------------------------------------------------

	echo "[1] compose_parent_path: mount + ai sub-path → joined\n";
	ums_assert(
		'woocommerce/extensions/checkout' === WikiUpsertHandler::compose_parent_path( 'woocommerce', 'extensions/checkout' ),
		'mount=woocommerce + ai=extensions/checkout → woocommerce/extensions/checkout'
	);
	ums_assert(
		'woocommerce/extensions' === WikiUpsertHandler::compose_parent_path( 'woocommerce', 'extensions' ),
		'mount=woocommerce + ai=extensions → woocommerce/extensions'
	);

	// -----------------------------------------------------------------
	// [2] compose_parent_path: empty AI sub-path → write at mount root
	// -----------------------------------------------------------------

	echo "\n[2] compose_parent_path: empty AI sub-path → write at mount root\n";
	ums_assert(
		'woocommerce' === WikiUpsertHandler::compose_parent_path( 'woocommerce', '' ),
		'mount=woocommerce + ai=(empty) → woocommerce'
	);
	ums_assert(
		'briefings/2026-04-26' === WikiUpsertHandler::compose_parent_path( 'briefings/2026-04-26', '' ),
		'multi-segment mount + empty ai → mount as-is'
	);

	// -----------------------------------------------------------------
	// [3] compose_parent_path: no mount → free-range (AI absolute)
	// -----------------------------------------------------------------

	echo "\n[3] compose_parent_path: no mount → free-range mode\n";
	ums_assert(
		'extensions' === WikiUpsertHandler::compose_parent_path( '', 'extensions' ),
		'mount=(empty) + ai=extensions → extensions (absolute)'
	);
	ums_assert(
		'projects/intelligence/mcp' === WikiUpsertHandler::compose_parent_path( '', 'projects/intelligence/mcp' ),
		'mount=(empty) + ai=multi-segment → AI path absolute'
	);
	ums_assert(
		'' === WikiUpsertHandler::compose_parent_path( '', '' ),
		'mount=(empty) + ai=(empty) → empty (top-level)'
	);

	// -----------------------------------------------------------------
	// [4] compose_parent_path: slash normalization
	// -----------------------------------------------------------------

	echo "\n[4] compose_parent_path: slash normalization\n";
	ums_assert(
		'woocommerce/extensions' === WikiUpsertHandler::compose_parent_path( '/woocommerce/', '/extensions/' ),
		'leading + trailing slashes on both inputs stripped'
	);
	ums_assert(
		'woocommerce/extensions' === WikiUpsertHandler::compose_parent_path( 'woocommerce', '/extensions' ),
		'leading slash on AI sub-path normalized'
	);
	ums_assert(
		'woocommerce/extensions' === WikiUpsertHandler::compose_parent_path( 'woocommerce/', 'extensions' ),
		'trailing slash on mount normalized'
	);
	ums_assert(
		'woocommerce' === WikiUpsertHandler::compose_parent_path( '  woocommerce  ', '' ),
		'whitespace on mount stripped'
	);
	ums_assert(
		'woocommerce/extensions' === WikiUpsertHandler::compose_parent_path( 'woocommerce', '  extensions  ' ),
		'whitespace on AI sub-path stripped'
	);
	ums_assert(
		'woocommerce/extensions' === WikiUpsertHandler::compose_parent_path( 'woocommerce', 'woocommerce/extensions' ),
		'mounted prefix collapses to the root-relative section path'
	);
	ums_assert(
		'acme/support/mobile' === WikiUpsertHandler::compose_parent_path( 'acme', 'acme/acme/support/mobile' ),
		'repeated mounted prefix collapses to the root-relative section path'
	);
	ums_assert(
		'woocommerce/extensions' === WikiUpsertHandler::compose_parent_path( 'woocommerce', 'wiki/extensions' ),
		'generic wiki wrapper collapses to the root-relative section path'
	);
	ums_assert(
		'acme/support/mobile' === WikiUpsertHandler::compose_parent_path( 'acme', 'wiki/acme/support/mobile' ),
		'generic wiki wrapper before mounted prefix collapses to the root-relative section path'
	);
	ums_assert(
		'woocommerce/extensions' === WikiUpsertHandler::compose_parent_path( 'woocommerce', 'woocommerce/wiki/extensions' ),
		'mounted prefix plus wiki wrapper collapses to the root-relative section path'
	);
	$generated_page = WikiUpsertHandler::normalize_generated_page_paths(
		array( 'target_path' => 'woocommerce/wiki/extensions/payments' ),
		'woocommerce'
	);
	ums_assert(
		'woocommerce/extensions/payments' === $generated_page['target_path'],
		'generated_page target_path collapses structural wrappers under the mount'
	);
	ums_assert(
		'woocommerce' === $generated_page['root'],
		'generated_page root is forced to the handler mount'
	);
	$generated_page_root_only = WikiUpsertHandler::normalize_generated_page_paths(
		array( 'root' => 'issues' ),
		'gutenberg'
	);
	ums_assert(
		'gutenberg' === $generated_page_root_only['root'],
		'generated_page root is forced even when target_path is omitted'
	);

	// -----------------------------------------------------------------
	// [5] registerTools: dynamic parent_path description per mount
	// -----------------------------------------------------------------

	echo "\n[5] registerTools: parent_path description adapts to mount\n";

	$tools = WikiUpsertHandler::registerTools( array(), 'wiki_upsert', array( 'fixed_parent_path' => 'woocommerce' ) );
	ums_assert(
		isset( $tools['wiki_upsert']['parameters']['properties']['parent_path']['description'] ),
		'parent_path description present on registered tool'
	);
	$desc = $tools['wiki_upsert']['parameters']['properties']['parent_path']['description'];
	ums_assert(
		str_contains( $desc, 'inside the flow mount "woocommerce/"' ),
		'mounted flow description names the mount'
	);
	ums_assert(
		str_contains( $desc, 'Work inside /woocommerce as the canonical root.' ),
		'mounted flow description provides positive root context'
	);
	ums_assert(
		! str_contains( $desc, 'parent must already exist' ),
		'stale "must already exist" line not in mounted-flow description'
	);

	// Same handler, different (or missing) mount → different description.
	$tools_unmounted = WikiUpsertHandler::registerTools( array(), 'wiki_upsert', array() );
	$desc_unmounted  = $tools_unmounted['wiki_upsert']['parameters']['properties']['parent_path']['description'];
	ums_assert(
		! str_contains( $desc_unmounted, 'MOUNT POINT' ),
		'free-range description does not mention mount'
	);
	ums_assert(
		str_contains( $desc_unmounted, 'auto-created as empty stubs' ),
		'free-range description still mentions auto-create'
	);

	// Mount with leading/trailing slashes — description should normalize.
	$tools_slashed = WikiUpsertHandler::registerTools( array(), 'wiki_upsert', array( 'fixed_parent_path' => '/briefings/' ) );
	$desc_slashed  = $tools_slashed['wiki_upsert']['parameters']['properties']['parent_path']['description'];
	ums_assert(
		str_contains( $desc_slashed, '"briefings/"' ),
		'mount normalized in description (no leading/trailing slash)'
	);
	ums_assert(
		isset( $tools['wiki_upsert']['parameters']['properties']['provenance']['items']['properties']['url'] ),
		'provenance array declares item schema for OpenAI tool validation'
	);
	ums_assert(
		in_array( 'section', $tools['wiki_upsert']['parameters']['properties']['provenance']['items']['required'] ?? array(), true ),
		'provenance source records require section for generated-page quality gates'
	);
	ums_assert(
		isset( $tools['wiki_upsert']['parameters']['properties']['freshness']['properties']['source_queries']['items'] ),
		'freshness nested arrays declare item schemas for OpenAI tool validation'
	);
	ums_assert(
		str_contains( $tools['wiki_upsert']['parameters']['properties']['generated_page']['description'], 'root-relative path' ),
		'generated_page target_path description permits root-relative computed target paths'
	);

	// Wrong handler slug → tools unchanged.
	$untouched = WikiUpsertHandler::registerTools( array( 'foo' => 'bar' ), 'other_handler', array( 'fixed_parent_path' => 'x' ) );
	ums_assert(
		array( 'foo' => 'bar' ) === $untouched,
		'non-wiki_upsert handler slug → tools array untouched'
	);

	echo "\n=== upsert-mount-smoke: ALL PASS ===\n";
}
