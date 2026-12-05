<?php
/**
 * Smoke tests for wiki article dateline presentation metadata.
 *
 * Runs via:
 *
 *   php tests/wiki/dateline-contract-smoke.php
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
		public string $post_date_gmt = '2026-04-27 12:30:00';

		public function __construct( array $data = array() ) {
			foreach ( $data as $key => $value ) {
				$this->{$key} = $value;
			}
		}
	}
}

$GLOBALS['intel_posts'] = array();
$GLOBALS['intel_meta']  = array();

function get_post( $post_id ) {
	return $GLOBALS['intel_posts'][ (int) $post_id ] ?? null;
}

function get_post_meta( int $post_id, string $key, bool $single = false ) {
	unset( $single );
	return $GLOBALS['intel_meta'][ $post_id ][ $key ] ?? '';
}

function __( string $text, string $domain = 'default' ): string {
	unset( $domain );
	return $text;
}

function intel_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-helpers.php';

echo "Wiki dateline contract smoke\n";

$post                       = new WP_Post(
	array(
		'ID'            => 1,
		'post_name'     => 'source-backed',
		'post_title'    => 'Source Backed',
		'post_date_gmt' => '2026-04-27 12:30:00',
	)
);
$GLOBALS['intel_posts'][1]  = $post;
$GLOBALS['intel_meta'][1]   = array( '_datamachine_original_date_gmt' => '2020-09-24 06:12:53' );
$source_article             = Intelligence_Wiki_Helpers::format_article( $post );
$source_dateline            = $source_article['dateline'] ?? null;
intel_assert( is_array( $source_dateline ), 'format_article exposes dateline metadata' );
intel_assert( 'source' === $source_dateline['type'], 'source metadata is reported as source type' );
intel_assert( 'Source date' === $source_dateline['label'], 'source metadata carries presentation label' );
intel_assert( '2020-09-24 06:12:53' === $source_dateline['date_gmt'], 'source metadata normalizes GMT date' );
intel_assert( '2020-09-24T06:12:53+00:00' === $source_dateline['datetime'], 'source metadata exposes HTML datetime' );
intel_assert( ! array_key_exists( 'meta_key', $source_dateline ), 'dateline contract does not expose storage meta keys' );

$fallback_post                      = new WP_Post(
	array(
		'ID'            => 2,
		'post_name'     => 'published-backed',
		'post_title'    => 'Published Backed',
		'post_date_gmt' => '2026-04-27 12:30:00',
	)
);
$GLOBALS['intel_posts'][2]          = $fallback_post;
$fallback_article                   = Intelligence_Wiki_Helpers::format_article( $fallback_post );
$fallback_dateline                  = $fallback_article['dateline'] ?? null;
intel_assert( is_array( $fallback_dateline ), 'published fallback exposes dateline metadata' );
intel_assert( 'published' === $fallback_dateline['type'], 'published fallback is reported as published type' );
intel_assert( 'Published' === $fallback_dateline['label'], 'published fallback carries presentation label' );
intel_assert( '2026-04-27 12:30:00' === $fallback_dateline['date_gmt'], 'published fallback uses post_date_gmt' );
intel_assert( '2026-04-27T12:30:00+00:00' === $fallback_dateline['datetime'], 'published fallback exposes HTML datetime' );

$invalid_post                      = new WP_Post(
	array(
		'ID'            => 3,
		'post_name'     => 'undated',
		'post_title'    => 'Undated',
		'post_date_gmt' => '0000-00-00 00:00:00',
	)
);
$GLOBALS['intel_posts'][3]         = $invalid_post;
$invalid_article                   = Intelligence_Wiki_Helpers::format_article( $invalid_post );
intel_assert( null === $invalid_article['dateline'], 'invalid dates produce a null dateline' );

echo "Wiki dateline contract smoke passed.\n";
