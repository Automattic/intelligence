<?php
/**
 * Smoke tests for permission-aware access/provenance metadata contracts.
 *
 * Runs via:
 *
 *   php tests/access/access-provenance-contract-smoke.php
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

if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( $url ) {
		return trim( (string) $url );
	}
}

if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() {
		return 42;
	}
}

if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $capability ) {
		return ! empty( $GLOBALS['intel_can_edit_pages'] ) && 'edit_pages' === $capability;
	}
}

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $post_id, $key, $single = false ) {
		$value = $GLOBALS['intel_post_meta'][ (int) $post_id ][ $key ] ?? '';
		if ( $single && is_array( $value ) && array_key_exists( 0, $value ) ) {
			return $value[0];
		}

		return $value;
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-access-provenance.php';
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/search/class-intelligence-search-result.php';
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-mcp-response.php';
require_once dirname( __DIR__, 2 ) . '/inc/search/class-intelligence-search-normalizer.php';
require_once dirname( __DIR__, 2 ) . '/inc/read/class-intelligence-read-envelope.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-provenance.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-public-read-policy.php';

function intel_access_assert( bool $cond, string $message ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

echo "=== access-provenance-contract-smoke ===\n";

$normalized = Intelligence_Search_Normalizer::normalize(
	array(
		'items' => array(
			array(
				'id'                => 'abc',
				'title'             => 'Permission-aware source',
				'url'               => 'https://example.test/source/abc',
				'source_visibility' => 'internal',
				'principal'         => array(
					'type' => 'agent',
					'id'   => 'runtime-principal',
				),
				'provenance'        => array(
					array(
						'provider'          => 'docs',
						'source_id'         => 'abc',
						'source_visibility' => 'internal',
					),
				),
			),
		),
	),
	'docs',
	'Docs'
);

intel_access_assert( 1 === count( $normalized ), 'search normalizer keeps displayable result' );
intel_access_assert( 'internal' === ( $normalized[0]['access']['source_visibility'] ?? '' ), 'search result exposes normalized source visibility' );
intel_access_assert( 'runtime-principal' === ( $normalized[0]['access']['principal']['id'] ?? '' ), 'search result exposes principal metadata' );
intel_access_assert( 'docs' === ( $normalized[0]['access']['provenance'][0]['provider'] ?? '' ), 'search result exposes provenance records' );

$read = Intelligence_Read_Envelope::build(
	array(
		'ref'     => 'docs:abc',
		'source'  => 'docs',
		'id'      => 'abc',
		'title'   => 'Permission-aware read',
		'body'    => 'Readable body',
		'access'  => array(
			'provenance' => array(
				array( 'source_visibility' => 'private' ),
			),
		),
	)
);

intel_access_assert( Intelligence_Access_Provenance::VISIBILITY_PRIVATE_SITE === ( $read['access']['source_visibility'] ?? '' ), 'read envelope aggregates visibility from provenance' );

$record = Intelligence_Wiki_Provenance::normalize_source_record(
	array(
		'provider'          => 'docs',
		'source_id'         => 'abc',
		'source_visibility' => 'source-restricted',
		'fetched_by'        => array(
			'type' => 'wp-user',
			'id'   => 42,
		),
	)
);

intel_access_assert( 'source-restricted' === $record['source_visibility'], 'wiki provenance stores source visibility' );
intel_access_assert( '42' === (string) ( $record['principal']['id'] ?? '' ), 'wiki provenance stores principal metadata' );

$post_id = 77;
if ( function_exists( 'wp_insert_post' ) ) {
	$post_id = (int) wp_insert_post(
		array(
			'post_type'    => 'wiki',
			'post_status'  => 'publish',
			'post_title'   => 'Access provenance smoke',
			'post_content' => 'Access provenance smoke.',
		)
	);
}

if ( function_exists( 'update_post_meta' ) ) {
	update_post_meta( $post_id, Intelligence_Wiki_Provenance::META_PROVENANCE, array( $record ) );
}

$GLOBALS['intel_post_meta'] = array(
	$post_id => array(
		Intelligence_Wiki_Provenance::META_PROVENANCE => array( array( $record ) ),
	),
);
$GLOBALS['intel_can_edit_pages'] = false;

intel_access_assert( false === Intelligence_Wiki_Public_Read_Policy::can_read_wiki_post_sources( $post_id ), 'source-restricted wiki source blocks public read' );
intel_access_assert( 'wiki_source_visibility_restricted' === ( Intelligence_Wiki_Public_Read_Policy::restricted_source_diagnostics( $post_id )[0]['code'] ?? '' ), 'restricted source denial exposes diagnostics' );

$GLOBALS['intel_can_edit_pages'] = true;
if ( function_exists( 'add_filter' ) ) {
	add_filter(
		'user_has_cap',
		static function ( $allcaps ) {
			$allcaps['edit_pages'] = true;
			return $allcaps;
		}
	);
}
intel_access_assert( true === Intelligence_Wiki_Public_Read_Policy::can_read_wiki_post_sources( $post_id ), 'editor principal can read source-restricted wiki source' );

echo "\nAll access provenance contract smoke tests passed.\n";
