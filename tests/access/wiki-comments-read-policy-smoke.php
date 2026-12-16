<?php
/**
 * Smoke: comments on wiki pages follow their page's read policy.
 *
 * Covers comment queries (REST list, widgets and blocks via
 * `comments_clauses`), comment feeds (`comment_feed_where`), and single
 * comment REST reads. Principals who may read the page keep its comments.
 *
 *   php tests/access/wiki-comments-read-policy-smoke.php
 *
 * @package Intelligence\Tests
 */

require_once dirname( __DIR__ ) . '/support/wiki-related-access-harness.php';

echo "=== wiki-comments-read-policy-smoke ===\n";
intel_related_require_policy();

$comments_controller = array( new WP_REST_Comments_Controller(), 'get_item' );
$base_clauses        = array(
	'fields' => 'wp_comments.comment_ID',
	'where'  => "( comment_approved = '1' )",
);

/**
 * Single comment REST read result.
 *
 * @param int   $comment_id Comment ID.
 * @param array $handler    Matched handler.
 * @return mixed
 */
function intel_comments_read( int $comment_id, array $handler ) {
	return apply_filters( 'rest_dispatch_request', null, new WP_REST_Request( array( 'id' => (string) $comment_id ) ), '/wp/v2/comments/(?P<id>[\d]+)', array( 'callback' => $handler ) );
}

foreach ( array( 'private', 'public' ) as $visibility ) {
	echo "\n[{$visibility}] principals without wiki read access\n";
	foreach ( array( 'anonymous', 'subscriber' ) as $principal ) {
		intel_related_as( $principal, $visibility );

		$clauses = apply_filters( 'comments_clauses', $base_clauses, null );
		intel_related_assert( str_starts_with( $clauses['where'], $base_clauses['where'] . ' AND wp_comments.comment_post_ID NOT IN (' ), "{$principal}: comment queries exclude comments on unreadable pages" );
		intel_related_assert( str_contains( $clauses['where'], 'SELECT hp.ID' ) && str_contains( $clauses['where'], "post_type = 'attachment'" ), "{$principal}: exclusion covers pages and their attachments" );

		$where = apply_filters( 'comment_feed_where', "WHERE comment_post_ID = '5' AND comment_approved = '1'", null );
		intel_related_assert( str_contains( $where, 'AND wp_comments.comment_post_ID NOT IN (' ), "{$principal}: comment feeds exclude comments on unreadable pages" );
		$where = apply_filters( 'comment_feed_where', '', null );
		intel_related_assert( str_starts_with( $where, 'WHERE 1=1 AND ' ), "{$principal}: empty feed clause stays valid SQL" );

		$hidden = $GLOBALS['wpdb']->get_col( Intelligence_Wiki_Related_Access::hidden_post_ids_subquery() );
		intel_related_assert( in_array( 5, $hidden, true ) && in_array( 6, $hidden, true ), "{$principal}: the restricted page and its attachment are excluded" );
		intel_related_assert( ! in_array( 20, $hidden, true ), "{$principal}: regular posts keep their comments" );

		$result = intel_comments_read( 2, $comments_controller );
		intel_related_assert( $result instanceof WP_Error && 'rest_comment_invalid_id' === $result->get_error_code(), "{$principal}: single comment on an unreadable page is refused as not found" );
	}

	intel_related_as( 'anonymous', $visibility );
	$result = intel_comments_read( 3, $comments_controller );
	if ( 'public' === $visibility ) {
		intel_related_assert( null === $result, 'anonymous: comment on a readable public page proceeds' );
	} else {
		intel_related_assert( $result instanceof WP_Error, 'anonymous: comment on a private wiki page is refused' );
	}

	echo "\n[{$visibility}] privileged principals\n";
	foreach ( array( 'team member', 'administrator' ) as $principal ) {
		intel_related_as( $principal, $visibility );
		$clauses = apply_filters( 'comments_clauses', $base_clauses, null );
		intel_related_assert( $base_clauses === $clauses, "{$principal}: comment queries unchanged" );
		intel_related_assert( "WHERE comment_approved = '1'" === apply_filters( 'comment_feed_where', "WHERE comment_approved = '1'", null ), "{$principal}: comment feeds unchanged" );
		intel_related_assert( null === intel_comments_read( 2, $comments_controller ), "{$principal}: single comment read proceeds" );
	}
}

echo "\n=== wiki-comments-read-policy-smoke: ALL PASS ===\n";
