<?php
/**
 * Smoke: readable wiki pages do not reveal an unreadable ancestor.
 *
 * In public mode, page 9 is readable but its parent (5) cites a
 * source-restricted record. Principals who may not read 5 get a
 * query-string permalink for 9 (used by REST `link`, feeds, sitemaps, and
 * archives), REST `parent` 0 without an `up` link, `parent` /
 * `parent_exclude` collection args that ignore 5, and a redirect from the
 * ancestor path to the query-string form. Readers of 5 keep the
 * hierarchical permalink and parent.
 *
 *   php tests/access/wiki-child-ancestors-read-policy-smoke.php
 *
 * @package Intelligence\Tests
 */

require_once dirname( __DIR__ ) . '/support/wiki-related-access-harness.php';

echo "=== wiki-child-ancestors-read-policy-smoke ===\n";
intel_related_require_policy();

/**
 * Prepared REST response for a wiki page.
 *
 * @param int $post_id Wiki post ID.
 */
function intel_child_rest( int $post_id ): WP_REST_Response {
	$post     = get_post( $post_id );
	$response = new WP_REST_Response(
		array(
			'id'     => $post_id,
			'parent' => $post->post_parent,
			'link'   => get_permalink( $post ),
		)
	);
	if ( $post->post_parent > 0 ) {
		$response->add_link( 'up', 'https://example.test/wp-json/wp/v2/wiki/' . $post->post_parent );
	}
	return apply_filters( 'rest_prepare_wiki', $response, $post, null );
}

echo "\n[public] anonymous reader\n";
intel_related_as( 'anonymous', 'public' );

$link = get_permalink( 9 );
intel_related_assert( 'https://example.test/?p=9&post_type=wiki' === $link, 'permalink uses the query-string form' );
intel_related_assert( 'https://example.test/wiki/roadmap/' === get_permalink( 7 ), 'pages without unreadable ancestors keep their permalink' );

$response = intel_child_rest( 9 );
intel_related_assert( 0 === $response->get_data()['parent'], 'REST parent hides the unreadable ancestor' );
intel_related_assert( ! str_contains( $response->get_data()['link'], 'project-nightingale' ), 'REST link omits the ancestor slug' );
intel_related_assert( ! isset( $response->links['up'] ), 'REST up link removed' );

$args = apply_filters( 'rest_wiki_query', array( 'post_parent__in' => array( 5 ) ), null );
intel_related_assert( array() === $args['post_parent__in'] && array( 0 ) === $args['post__in'], '`parent` naming an unreadable page matches nothing' );
$args = apply_filters( 'rest_wiki_query', array( 'post_parent__in' => array( 5, 7 ) ), null );
intel_related_assert( array( 7 ) === $args['post_parent__in'] && ! isset( $args['post__in'] ), '`parent` keeps readable IDs' );
$args = apply_filters( 'rest_wiki_query', array( 'post_parent__not_in' => array( 5 ) ), null );
intel_related_assert( array() === $args['post_parent__not_in'], '`parent_exclude` ignores unreadable IDs' );

$GLOBALS['intel_request'] = array(
	'singular' => true,
	'object'   => get_post( 9 ),
);
intel_related_assert( $link === Intelligence_Wiki_Related_Access::hidden_ancestor_redirect_url(), 'ancestor path redirects to the query-string form' );
$GLOBALS['intel_request']['feed']   = true;
$GLOBALS['intel_query_vars']['feed'] = 'feed';
intel_related_assert( $link . '&feed=rss2' === Intelligence_Wiki_Related_Access::hidden_ancestor_redirect_url(), 'ancestor path feed redirects to the query-string feed' );
$GLOBALS['intel_request']['feed'] = false;
$GLOBALS['intel_query_vars']      = array();
$_GET['p']                        = '9';
intel_related_assert( null === Intelligence_Wiki_Related_Access::hidden_ancestor_redirect_url(), 'query-string form does not redirect' );
unset( $_GET['p'] );
$GLOBALS['intel_request']['object'] = get_post( 7 );
intel_related_assert( null === Intelligence_Wiki_Related_Access::hidden_ancestor_redirect_url(), 'pages without unreadable ancestors do not redirect' );
$GLOBALS['intel_request'] = array();

foreach ( array( 'team member', 'administrator' ) as $principal ) {
	echo "\n[public] {$principal}\n";
	intel_related_as( $principal, 'public' );
	intel_related_assert( 'https://example.test/wiki/project-nightingale/overview/' === get_permalink( 9 ), "{$principal}: hierarchical permalink kept" );
	$response = intel_child_rest( 9 );
	intel_related_assert( 5 === $response->get_data()['parent'] && isset( $response->links['up'] ), "{$principal}: REST parent and up link kept" );
	$args = apply_filters( 'rest_wiki_query', array( 'post_parent__in' => array( 5 ) ), null );
	intel_related_assert( array( 5 ) === $args['post_parent__in'], "{$principal}: `parent` arg unchanged" );
}

echo "\n[private] team member\n";
intel_related_as( 'team member', 'private' );
intel_related_assert( 'https://example.test/wiki/project-nightingale/overview/' === get_permalink( 9 ), 'team member: hierarchical permalink kept in private mode' );

echo "\n=== wiki-child-ancestors-read-policy-smoke: ALL PASS ===\n";
