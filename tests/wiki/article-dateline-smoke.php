<?php
/**
 * Smoke tests for the generic wiki article dateline view model.
 *
 * Runs via:
 *
 *   php tests/wiki/article-dateline-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

$GLOBALS['intel_posts']     = array();
$GLOBALS['intel_post_meta'] = array();

function __( string $text, string $domain = '' ): string {
	unset( $domain );
	return $text;
}

function apply_filters( string $hook, $value, ...$args ) {
	unset( $hook, $args );
	return $value;
}

function get_post_meta( int $post_id, string $key, bool $single = false ) {
	unset( $single );
	return $GLOBALS['intel_post_meta'][ $post_id ][ $key ] ?? '';
}

function get_post( int $post_id ) {
	return $GLOBALS['intel_posts'][ $post_id ] ?? null;
}

function intel_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

class WP_Post {
	public int $ID;
	public string $post_date_gmt;

	public function __construct( int $id, string $post_date_gmt = '' ) {
		$this->ID            = $id;
		$this->post_date_gmt = $post_date_gmt;
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-helpers.php';

echo "Wiki article dateline smoke\n";

$GLOBALS['intel_posts'][7] = new WP_Post( 7, '2026-05-01 00:00:00' );
$GLOBALS['intel_post_meta'][7][ Intelligence_Wiki_Helpers::META_ORIGINAL_DATE_GMT ] = '2026-06-01 12:00:00';
$source = Intelligence_Wiki_Helpers::article_dateline( 7 );
intel_assert( 'source' === ( $source['source'] ?? '' ), 'source metadata wins when present' );
intel_assert( 'Source date' === ( $source['label'] ?? '' ), 'source dateline has source label' );

$published = Intelligence_Wiki_Helpers::format_dateline( new WP_Post( 8, '2026-06-02 03:04:05' ) );
intel_assert( 'published' === ( $published['source'] ?? '' ), 'post date is fallback dateline' );
intel_assert( 'Published' === ( $published['label'] ?? '' ), 'fallback dateline has published label' );

intel_assert( null === Intelligence_Wiki_Helpers::article_dateline( 0 ), 'invalid post returns null' );

echo "Wiki article dateline smoke passed.\n";
