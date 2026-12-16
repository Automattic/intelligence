<?php
/**
 * Smoke: admin-ajax post pickers follow the wiki read policy.
 *
 * The media modal (`query-attachments`) runs a filtered WP_Query, so
 * attachments of unreadable wiki pages are dropped by `the_posts`. The
 * find-posts dialog (`find_posts`) runs `get_posts()` with filters
 * suppressed, so its query is scoped through `pre_get_posts` to readable
 * wiki pages. Principals who may read the wiki keep every result.
 *
 *   php tests/access/wiki-admin-ajax-read-policy-smoke.php
 *
 * @package Intelligence\Tests
 */

require_once dirname( __DIR__ ) . '/support/wiki-related-access-harness.php';

echo "=== wiki-admin-ajax-read-policy-smoke ===\n";
intel_related_require_policy();

/**
 * Run the find-posts dialog hooks over a query for the given post types.
 *
 * @param mixed $post_type Queried post types.
 * @return int[] Excluded IDs.
 */
function intel_ajax_find_posts_excluded( $post_type ): array {
	unset( $GLOBALS['intel_filters']['pre_get_posts'] );
	do_action( 'wp_ajax_find_posts' );
	$query = new WP_Query(
		array(
			'post_type'        => $post_type,
			'post_status'      => 'any',
			'suppress_filters' => true,
		)
	);
	do_action( 'pre_get_posts', $query );
	return array_values( array_filter( array_map( 'intval', (array) $query->get( 'post__not_in' ) ) ) );
}

/**
 * Attachments kept by the media modal query.
 *
 * @return int[]
 */
function intel_ajax_media_modal_ids(): array {
	$query = new WP_Query(
		array(
			'post_type'   => 'attachment',
			'post_status' => 'inherit,private',
		)
	);
	$posts = apply_filters( 'the_posts', array( get_post( 6 ), get_post( 8 ), get_post( 12 ) ), $query );
	return array_map( static fn( WP_Post $post ): int => $post->ID, $posts );
}

foreach ( array( 'private', 'public' ) as $visibility ) {
	echo "\n[{$visibility}] principal without wiki read access\n";
	intel_related_as( 'subscriber', $visibility );

	$excluded = intel_ajax_find_posts_excluded( array( 'post', 'page', 'wiki' ) );
	intel_related_assert( in_array( 5, $excluded, true ), 'find_posts: unreadable wiki page excluded' );
	intel_related_assert( in_array( 11, $excluded, true ), 'find_posts: draft wiki page excluded' );
	intel_related_assert( ! in_array( 20, $excluded, true ), 'find_posts: regular posts kept' );
	intel_related_assert( ( 'public' === $visibility ) === ! in_array( 7, $excluded, true ), 'find_posts: readable wiki page kept only when the wiki is readable' );
	intel_related_assert( in_array( 5, intel_ajax_find_posts_excluded( 'any' ), true ), 'find_posts: `any` post type scoped too' );
	intel_related_assert( array() === intel_ajax_find_posts_excluded( array( 'post' ) ), 'find_posts: queries without wiki untouched' );

	$media = intel_ajax_media_modal_ids();
	intel_related_assert( ! in_array( 6, $media, true ) && ! in_array( 12, $media, true ), 'query-attachments: attachments of unreadable pages omitted' );

	echo "\n[{$visibility}] privileged principals\n";
	foreach ( array( 'team member', 'administrator' ) as $principal ) {
		intel_related_as( $principal, $visibility );
		intel_related_assert( array() === intel_ajax_find_posts_excluded( array( 'post', 'page', 'wiki' ) ), "{$principal}: find_posts unchanged" );
		intel_related_assert( array( 6, 8, 12 ) === intel_ajax_media_modal_ids(), "{$principal}: query-attachments unchanged" );
	}
}

echo "\n=== wiki-admin-ajax-read-policy-smoke: ALL PASS ===\n";
