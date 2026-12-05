<?php
/**
 * Smoke tests for wiki provenance and freshness metadata.
 *
 * Runs via:
 *
 *   php tests/wiki/provenance-freshness-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public int $ID = 0;
		public string $post_type = 'wiki';
		public string $post_status = 'publish';
		public string $post_name = '';
		public string $post_title = '';
		public int $post_parent = 0;
		public string $post_content = '';
		public string $post_modified = '2026-04-28 00:00:00';
	}
}

$GLOBALS['intel_meta']  = array();
$GLOBALS['intel_posts'] = array();
$GLOBALS['intel_meta_write_result'] = true;

function __( string $text, string $domain = '' ): string { return $text; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
class WP_Error {
	private string $code;
	public function __construct( string $code, string $message, array $data = array() ) { $this->code = $code; }
	public function get_error_code(): string { return $this->code; }
}

function get_post_meta( int $post_id, string $key, bool $single = false ) {
	$value = $GLOBALS['intel_meta'][ $post_id ][ $key ] ?? ( $single ? '' : array() );
	return $single ? $value : array( $value );
}

function update_post_meta( int $post_id, string $key, $value ) {
	if ( false === $GLOBALS['intel_meta_write_result'] ) {
		return false;
	}
	$GLOBALS['intel_meta'][ $post_id ][ $key ] = $value;
	return true;
}

function get_posts( array $args = array() ): array {
	$posts = array_values( $GLOBALS['intel_posts'] );
	usort( $posts, static fn ( $a, $b ) => $a->ID <=> $b->ID );
	return $posts;
}

function get_post( $post_id ) {
	return $GLOBALS['intel_posts'][ (int) $post_id ] ?? null;
}

function wp_strip_all_tags( string $text ): string {
	return strip_tags( $text );
}

function esc_url_raw( string $url ): string {
	$clean = filter_var( $url, FILTER_SANITIZE_URL );
	return false === $clean ? '' : $clean;
}

function wp_parse_url( string $url, int $component = -1 ) {
	return parse_url( $url, $component );
}

function sanitize_title( string $title ): string {
	$title = strtolower( trim( $title ) );
	$title = preg_replace( '/[^a-z0-9]+/', '-', $title );
	return trim( (string) $title, '-' );
}

function apply_filters( string $hook, $value, ...$args ) {
	return $value;
}

function intel_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-roots.php';
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-helpers.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-provenance.php';

echo "Wiki provenance/freshness smoke\n";

$root             = new WP_Post();
$root->ID         = 1;
$root->post_name  = 'woocommerce';
$root->post_title = 'WooCommerce';

$page              = new WP_Post();
$page->ID          = 2;
$page->post_name   = 'hpos';
$page->post_title  = 'HPOS';
$page->post_parent = 1;

$other             = new WP_Post();
$other->ID         = 3;
$other->post_name  = 'personal';
$other->post_title = 'Personal';

$acme             = new WP_Post();
$acme->ID         = 4;
$acme->post_name  = 'acme';
$acme->post_title = 'Acme';

$raw_page              = new WP_Post();
$raw_page->ID          = 5;
$raw_page->post_name   = 'checkout-refund-rejection-reason-visibility';
$raw_page->post_title  = 'Checkout Refund rejection reason visibility';
$raw_page->post_parent = 4;

$GLOBALS['intel_posts'] = array(
	1 => $root,
	2 => $page,
	3 => $other,
	4 => $acme,
	5 => $raw_page,
);

$source = Intelligence_Wiki_Provenance::upsert_source( 2, array(
	'provider'         => 'docs',
	'source_id'        => 'thread-123',
	'url'              => 'https://example.com/thread/123?x=1',
	'title'            => '<b>HPOS launch thread</b>',
	'section'          => '## Launch',
	'fetched_at'       => '2026-04-28 10:00:00 UTC',
	'last_verified_at' => '2026-04-28T11:00:00Z',
	'confidence'       => 1.5,
	'status'           => 'active',
) );

intel_assert( 'docs' === $source['provider'], 'source provider is stored' );
intel_assert( 'thread-123' === $source['source_id'], 'source ID is stored' );
intel_assert( 'https://example.com/thread/123?x=1' === $source['url'], 'clickable source URL is preserved' );
intel_assert( 'HPOS launch thread' === $source['title'], 'source title is cleaned' );
intel_assert( 1.0 === $source['confidence'], 'confidence is clamped to 1.0' );

Intelligence_Wiki_Provenance::upsert_source( 2, array(
	'provider'         => 'docs',
	'source_id'        => 'thread-123',
	'title'            => 'HPOS launch thread updated',
	'section'          => '## Launch',
	'last_verified_at' => '2026-04-29T00:00:00Z',
	'confidence'       => 0.8,
) );

$sources = Intelligence_Wiki_Provenance::get_sources( 2 );
intel_assert( 1 === count( $sources ), 'upserting same source updates instead of duplicating' );
intel_assert( 'HPOS launch thread updated' === $sources[0]['title'], 'source title updates on repeated upsert' );
intel_assert( 0.8 === $sources[0]['confidence'], 'source confidence updates on repeated upsert' );
intel_assert( '2026-04-28T10:00:00+00:00' === $sources[0]['fetched_at'], 'partial source updates preserve existing fetched_at' );

Intelligence_Wiki_Provenance::upsert_source( 2, array(
	'provider'  => 'github',
	'source_id' => 'pr-999',
	'url'       => 'https://github.com/woocommerce/woocommerce/pull/999',
	'title'     => 'GitHub PR',
	'section'   => '## Follow-up',
) );

$launch_sources = Intelligence_Wiki_Provenance::get_sources( 2, '## Launch' );
intel_assert( 1 === count( $launch_sources ), 'section-filtered source list returns matching section only' );
intel_assert( 'docs' === $launch_sources[0]['provider'], 'section-filtered source list keeps expected provider' );

$freshness = Intelligence_Wiki_Provenance::mark_freshness( 2, array(
	'last_checked_at'             => '2026-04-28T12:00:00Z',
	'last_updated_from_source_at' => '2026-04-28T12:30:00Z',
	'source_queries'              => array( 'docs:hpos', 'github:hpos', 'docs:hpos' ),
	'topic_ids'                   => array( 'woocommerce:hpos' ),
	'stale_reason'                => 'new_source_since_last_update',
	'refresh_priority'            => 120,
	'new_source_since_update'     => true,
) );

intel_assert( '2026-04-28T12:00:00+00:00' === $freshness['last_checked_at'], 'last_checked_at normalizes to ISO timestamp' );
intel_assert( array( 'docs:hpos', 'github:hpos' ) === $freshness['source_queries'], 'source query IDs are deduped' );
intel_assert( 100 === $freshness['refresh_priority'], 'refresh priority is clamped to 100' );
intel_assert( true === $freshness['new_source_since_update'], 'new source marker is stored' );

$stored_freshness = Intelligence_Wiki_Provenance::get_freshness( 2 );
intel_assert( 'new_source_since_last_update' === $stored_freshness['stale_reason'], 'freshness metadata reads back from post meta' );

$partial_freshness = Intelligence_Wiki_Provenance::mark_freshness( 2, array( 'stale_reason' => 'verified_outdated' ) );
intel_assert( array( 'docs:hpos', 'github:hpos' ) === $partial_freshness['source_queries'], 'partial freshness updates preserve source query IDs' );
intel_assert( 'verified_outdated' === $partial_freshness['stale_reason'], 'partial freshness updates replace provided stale reason' );

$GLOBALS['intel_meta_write_result'] = false;
$failed_source = Intelligence_Wiki_Provenance::upsert_source( 2, array( 'provider' => 'docs', 'source_id' => 'write-failure' ) );
$failed_freshness = Intelligence_Wiki_Provenance::mark_freshness( 2, array( 'stale_reason' => 'write_failure' ) );
$failed_identity = Intelligence_Wiki_Provenance::mark_generated_identity( 2, array( 'root' => 'woocommerce', 'target_path' => 'woocommerce/hpos' ) );
intel_assert( is_wp_error( $failed_source ) && 'intelligence_wiki_metadata_write_unknown' === $failed_source->get_error_code(), 'provenance metadata failure is reported as unknown' );
intel_assert( is_wp_error( $failed_freshness ) && 'intelligence_wiki_metadata_write_unknown' === $failed_freshness->get_error_code(), 'freshness metadata failure is reported as unknown' );
intel_assert( is_wp_error( $failed_identity ) && 'intelligence_wiki_metadata_write_unknown' === $failed_identity->get_error_code(), 'generated identity metadata failure is reported as unknown' );
$GLOBALS['intel_meta_write_result'] = true;

$candidates = Intelligence_Wiki_Provenance::stale_candidates( array( 'root' => 'woocommerce' ) );
intel_assert( 1 === count( $candidates ), 'stale candidate list can be scoped by root' );
intel_assert( 'woocommerce/hpos' === $candidates[0]['path'], 'stale candidate includes wiki path' );
intel_assert( 2 === count( $candidates[0]['sources'] ), 'stale candidate includes supporting sources' );

$none = Intelligence_Wiki_Provenance::stale_candidates( array( 'root' => 'personal' ) );
intel_assert( array() === $none, 'stale candidate root filter excludes other roots' );

$source_matches = Intelligence_Wiki_Provenance::find_posts_by_source(
	array(
		'provider'  => 'docs',
		'source_id' => 'thread-123',
		'section'   => '## Launch',
	),
	'woocommerce'
);
intel_assert( array( 2 ) === $source_matches, 'source identity lookup finds matching page in root' );

$wrong_root_matches = Intelligence_Wiki_Provenance::find_posts_by_source(
	array(
		'provider'  => 'docs',
		'source_id' => 'thread-123',
		'section'   => '## Launch',
	),
	'personal'
);
intel_assert( array() === $wrong_root_matches, 'source identity lookup respects root scope' );

echo "Wiki provenance/freshness smoke passed.\n";
