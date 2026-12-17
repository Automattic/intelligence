<?php
/**
 * Smoke: the wiki read policy scopes secondary post queries, attachment
 * lookups, and 404 permalink guesses.
 *
 * Covers non-main wiki queries (Query Loop blocks, widgets, `get_posts()`
 * with filters suppressed), page-cache exclusion when wiki posts are
 * rendered for an authorized viewer, attachment queries behind the gallery
 * and playlist shortcodes (`get_children()` by parent and `include` IDs),
 * and core's 404 permalink guess.
 *
 *   php tests/access/wiki-secondary-queries-read-policy-smoke.php
 *
 * @package Intelligence\Tests
 */

require_once dirname( __DIR__ ) . '/support/wiki-related-access-harness.php';

function is_admin(): bool {
	return ! empty( $GLOBALS['intel_is_admin'] );
}
function wp_is_serving_rest_request(): bool {
	return ! empty( $GLOBALS['intel_is_rest'] );
}
function nocache_headers(): void {
	$GLOBALS['intel_nocache'] = true;
}
function get_post_types( $_args = array() ): array {
	$types = array(
		'post'       => 'post',
		'page'       => 'page',
		'attachment' => 'attachment',
	);
	if ( 'public' === $GLOBALS['intel_options']['intelligence_wiki_visibility'] || ! empty( $GLOBALS['intel_wiki_searchable'] ) ) {
		$types['wiki'] = 'wiki';
	}
	return $types;
}
function is_post_type_viewable( $_type ): bool {
	return true;
}
function get_post_stati(): array {
	return array( 'publish' => 'publish', 'draft' => 'draft' );
}
function is_post_status_viewable( $status ): bool {
	return 'publish' === $status;
}
function trailingslashit( $value ): string {
	return rtrim( (string) $value, '/' ) . '/';
}
function user_trailingslashit( $value, $_type = '' ): string {
	return trailingslashit( $value );
}
function get_post_comments_feed_link( $post_id, $_feed = '' ): string {
	return get_permalink( $post_id ) . 'feed/';
}

/**
 * Database double that answers the 404 guess lookup from the post fixtures.
 */
class Intel_Guess_Wpdb extends wpdb {
	public function esc_like( $text ): string {
		return addcslashes( (string) $text, '_%\\' );
	}
	public function get_var( $query ) {
		$this->queries[] = (string) $query;
		preg_match( "/post_name LIKE (\S+)%/", (string) $query, $like );
		preg_match( "/post_type IN \('([^)]*)'\)/", (string) $query, $types );
		preg_match( '/ID NOT IN \(([\d,]+)\)/', (string) $query, $not_in );
		$prefix  = $GLOBALS['intel_guess_name'];
		$types   = isset( $types[1] ) ? explode( "', '", $types[1] ) : array();
		$exclude = isset( $not_in[1] ) ? array_map( 'intval', explode( ',', $not_in[1] ) ) : array();
		foreach ( $GLOBALS['intel_posts'] as $post ) {
			if ( 'publish' === $post->post_status && in_array( $post->post_type, $types, true ) && ! in_array( $post->ID, $exclude, true ) && str_starts_with( $post->post_name, $prefix ) ) {
				return (string) $post->ID;
			}
		}
		return null;
	}
}
$GLOBALS['wpdb'] = new Intel_Guess_Wpdb();

echo "=== wiki-secondary-queries-read-policy-smoke ===\n";
intel_related_require_policy();
Intelligence_Wiki_Private_Access::register();

const INTEL_CONTRIBUTOR = array(
	'id'   => 10,
	'caps' => array( 'read', 'edit_posts' ),
);

/**
 * Run pre_get_posts on a secondary query and return it.
 *
 * @param array $vars Query vars.
 */
function intel_prepared( array $vars ): WP_Query {
	$query = new WP_Query( $vars );
	do_action( 'pre_get_posts', $query );
	return $query;
}

/**
 * Run the_posts for a secondary query and return the kept IDs.
 *
 * @param int[] $ids Post IDs returned by the database.
 * @return int[]
 */
function intel_secondary_results( array $ids ): array {
	$posts = array_map( 'get_post', $ids );
	return array_map( static fn( WP_Post $post ): int => $post->ID, apply_filters( 'the_posts', $posts, new WP_Query( array( 'post_type' => 'wiki' ) ) ) );
}

/**
 * Switch to the contributor principal.
 *
 * @param string $visibility Wiki visibility mode.
 */
function intel_as_contributor( string $visibility ): void {
	intel_related_as( 'anonymous', $visibility );
	$GLOBALS['intel_user'] = INTEL_CONTRIBUTOR;
	Intelligence_Wiki_Private_Access::reset_cache();
}

// ---------------------------------------------------------------------
// Secondary wiki queries.
// ---------------------------------------------------------------------

echo "\n[private wiki] secondary wiki queries for principals without wiki access\n";
foreach ( array( 'anonymous', 'subscriber', 'contributor' ) as $principal ) {
	'contributor' === $principal ? intel_as_contributor( 'private' ) : intel_related_as( $principal, 'private' );

	$query = intel_prepared( array( 'post_type' => 'wiki', 'posts_per_page' => 5 ) );
	intel_related_assert( array( 0 ) === $query->get( 'post__in' ), "{$principal}: a Query Loop over the wiki loads no rows" );

	$query = intel_prepared( array( 'post_type' => 'wiki', 'suppress_filters' => true ) );
	intel_related_assert( array( 0 ) === $query->get( 'post__in' ), "{$principal}: get_posts() with filters suppressed loads no wiki rows" );

	$query = intel_prepared( array( 'post_type' => array( 'post', 'wiki' ) ) );
	intel_related_assert( array( 'post' ) === $query->get( 'post_type' ) && '' === $query->get( 'post__in' ), "{$principal}: mixed queries keep other post types only" );

	$query = intel_prepared( array( 'wiki' => 'roadmap' ) );
	intel_related_assert( array( 0 ) === $query->get( 'post__in' ), "{$principal}: a wiki slug query loads no rows" );

	intel_related_assert( array( 20 ) === intel_secondary_results( array( 7, 9, 20 ) ), "{$principal}: front-end secondary results drop every wiki post" );

	$GLOBALS['intel_is_admin'] = true;
	intel_related_assert( array( 20 ) === intel_secondary_results( array( 7, 20 ) ), "{$principal}: admin-context results drop every wiki post" );
	$GLOBALS['intel_is_admin'] = false;

	$query = intel_prepared( array( 'post_type' => 'post' ) );
	intel_related_assert( '' === $query->get( 'post__in' ) && 'post' === $query->get( 'post_type' ), "{$principal}: queries for other post types are untouched" );
}
intel_related_assert( ! defined( 'DONOTCACHEPAGE' ) && empty( $GLOBALS['intel_nocache'] ), 'pages without wiki posts stay cacheable' );

echo "\n[private wiki] filter opt-out\n";
intel_related_as( 'anonymous', 'private' );
$opt_out = static fn(): bool => false;
add_filter( 'intelligence_wiki_query_read_policy_applies', $opt_out );
$query = intel_prepared( array( 'post_type' => 'wiki' ) );
intel_related_assert( '' === $query->get( 'post__in' ), 'intelligence_wiki_query_read_policy_applies can leave a query unscoped' );
unset( $GLOBALS['intel_filters']['intelligence_wiki_query_read_policy_applies'] );

echo "\n[private wiki] main query stays on its own gate\n";
$query       = new WP_Query( array( 'post_type' => 'wiki' ) );
$query->main = true;
Intelligence_Wiki_Private_Access::filter_secondary_query( $query );
intel_related_assert( '' === $query->get( 'post__in' ), 'filter_secondary_query leaves the main query to filter_main_query' );

echo "\n[private wiki] authorized viewers\n";
foreach ( array( 'team member', 'administrator' ) as $principal ) {
	intel_related_as( $principal, 'private' );
	$query = intel_prepared( array( 'post_type' => 'wiki' ) );
	intel_related_assert( '' === $query->get( 'post__in' ) && '' === $query->get( 'post__not_in' ), "{$principal}: secondary wiki queries are untouched" );
	intel_related_assert( array( 7, 9, 20 ) === intel_secondary_results( array( 7, 9, 20 ) ), "{$principal}: secondary results keep wiki posts" );
}
intel_related_assert( defined( 'DONOTCACHEPAGE' ) && DONOTCACHEPAGE, 'pages rendering private wiki posts for an authorized viewer are kept out of page caches' );

echo "\n[public wiki] secondary queries and source-restricted pages\n";
foreach ( array( 'anonymous', 'subscriber' ) as $principal ) {
	intel_related_as( $principal, 'public' );
	$query = intel_prepared( array( 'post_type' => 'wiki', 'suppress_filters' => true ) );
	intel_related_assert( in_array( 5, (array) $query->get( 'post__not_in' ), true ) && '' === $query->get( 'post__in' ), "{$principal}: wiki queries exclude the restricted page" );
	$query = intel_prepared( array( 'post_type' => 'wiki', 'post__in' => array( 5, 7 ) ) );
	intel_related_assert( array( 7 ) === $query->get( 'post__in' ), "{$principal}: explicit IDs lose the restricted page" );
	$query = intel_prepared( array( 'post_type' => 'wiki', 'post__in' => array( 5 ) ) );
	intel_related_assert( array( 0 ) === $query->get( 'post__in' ), "{$principal}: a query for only the restricted page loads no rows" );
	intel_related_assert( array( 7, 20 ) === intel_secondary_results( array( 5, 7, 20 ) ), "{$principal}: secondary results keep readable pages only" );
}
intel_related_as( 'team member', 'public' );
$query = intel_prepared( array( 'post_type' => 'wiki' ) );
intel_related_assert( '' === $query->get( 'post__not_in' ), 'team member: public wiki queries are untouched' );

// ---------------------------------------------------------------------
// Attachment lookups behind gallery and playlist shortcodes.
// ---------------------------------------------------------------------

/**
 * Attachment query as get_posts() / get_children() build it.
 *
 * @param array $vars Extra query vars.
 */
function intel_attachment_query( array $vars ): WP_Query {
	return intel_prepared(
		array_merge(
			array(
				'post_type'        => 'attachment',
				'post_status'      => 'inherit',
				'post_mime_type'   => 'image',
				'suppress_filters' => true,
			),
			$vars
		)
	);
}

foreach ( array( 'private', 'public' ) as $visibility ) {
	echo "\n[{$visibility}] gallery and playlist attachment lookups\n";
	foreach ( array( 'anonymous', 'subscriber', 'contributor' ) as $principal ) {
		'contributor' === $principal ? intel_as_contributor( $visibility ) : intel_related_as( $principal, $visibility );

		$query = intel_attachment_query( array( 'post_parent' => 5 ) );
		intel_related_assert( array( 0 ) === $query->get( 'post__in' ), "{$principal}: [gallery id=<restricted page>] loads no attachments" );

		$query = intel_attachment_query( array( 'post__in' => array( 6 ) ) );
		intel_related_assert( array( 0 ) === $query->get( 'post__in' ), "{$principal}: [gallery include=<its attachment>] loads no attachments" );

		$query    = intel_attachment_query( array( 'post__in' => array( 6, 8 ) ) );
		$expected = 'public' === $visibility ? array( 8 ) : array( 0 );
		intel_related_assert( $expected === $query->get( 'post__in' ), "{$principal}: [playlist ids=...] keeps readable attachments only ({$visibility})" );

		$query = intel_attachment_query( array( 'post_parent__in' => array( 5, 7 ) ) );
		if ( 'public' === $visibility ) {
			intel_related_assert( array( 7 ) === $query->get( 'post_parent__in' ), "{$principal}: unreadable parents are dropped from post_parent__in" );
		} else {
			intel_related_assert( array( 0 ) === $query->get( 'post__in' ), "{$principal}: post_parent__in of unreadable parents loads nothing" );
		}

		$query = intel_attachment_query( array() );
		intel_related_assert( in_array( 6, (array) $query->get( 'post__not_in' ), true ), "{$principal}: open attachment lookups exclude attachments of unreadable pages" );

		$query = intel_attachment_query( array( 'post_parent' => 20 ) );
		intel_related_assert( '' === $query->get( 'post__in' ), "{$principal}: attachments of regular posts are untouched" );
	}

	foreach ( array( 'team member', 'administrator' ) as $principal ) {
		intel_related_as( $principal, $visibility );
		$query = intel_attachment_query( array( 'post_parent' => 5 ) );
		intel_related_assert( '' === $query->get( 'post__in' ), "{$principal}: gallery of the page loads its attachments" );
		$query = intel_attachment_query( array( 'post__in' => array( 6, 8 ) ) );
		intel_related_assert( array( 6, 8 ) === $query->get( 'post__in' ), "{$principal}: include IDs are untouched" );
	}
}

// ---------------------------------------------------------------------
// 404 permalink guess.
// ---------------------------------------------------------------------

/**
 * Run the guess short-circuit for a requested name.
 *
 * @param string $name Requested name.
 * @return mixed
 */
function intel_guess( string $name ) {
	$GLOBALS['intel_guess_name']         = $name;
	$GLOBALS['intel_query_vars']['name'] = $name;
	$result                              = apply_filters( 'pre_redirect_guess_404_permalink', null );
	$GLOBALS['intel_query_vars']         = array();
	return $result;
}

echo "\n[public wiki] 404 permalink guess\n";
foreach ( array( 'anonymous', 'subscriber' ) as $principal ) {
	intel_related_as( $principal, 'public' );
	intel_related_assert( false === intel_guess( 'p' ), "{$principal}: a prefix of the restricted page does not redirect to it" );
	intel_related_assert( false === intel_guess( 'project-night' ), "{$principal}: a longer prefix does not redirect to it" );
	intel_related_assert( 'https://example.test/wiki/roadmap/' === intel_guess( 'road' ), "{$principal}: a prefix of a readable page still redirects" );
}
foreach ( array( 'team member', 'administrator' ) as $principal ) {
	intel_related_as( $principal, 'public' );
	intel_related_assert( null === intel_guess( 'p' ), "{$principal}: core runs its own guess" );
}
intel_related_as( 'anonymous', 'public' );
intel_related_assert( 'https://example.test/' === apply_filters( 'pre_redirect_guess_404_permalink', 'https://example.test/' ), 'an earlier short-circuit is kept' );

echo "\n[private wiki] 404 permalink guess\n";
intel_related_as( 'anonymous', 'private' );
intel_related_assert( null === intel_guess( 'road' ), 'core guess runs when the wiki is not a guess candidate' );
$GLOBALS['intel_wiki_searchable'] = true;
intel_related_assert( false === intel_guess( 'road' ), 'a searchable private wiki is never a guess target' );
intel_related_assert( 'https://example.test/wiki/hello-world/' === intel_guess( 'hello' ), 'other post types are still guessed' );
unset( $GLOBALS['intel_wiki_searchable'] );

echo "\n=== wiki-secondary-queries-read-policy-smoke: ALL PASS ===\n";
