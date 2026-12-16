<?php
/**
 * Smoke: user lists do not count wiki pages while the private wiki is closed.
 *
 * Core lists users with published posts in REST post types to principals
 * without `list_users` (`has_published_posts`), and counts posts per type for
 * single-user reads. While the private wiki is closed to the principal, wiki
 * pages are not treated as published posts; principals who may view the wiki,
 * and public-mode wikis, keep core behavior.
 *
 *   php tests/access/wiki-authors-read-policy-smoke.php
 *
 * @package Intelligence\Tests
 */

require_once dirname( __DIR__ ) . '/support/wiki-related-access-harness.php';

echo "=== wiki-authors-read-policy-smoke ===\n";
intel_related_require_policy();

/**
 * Run pre_get_users over a query.
 *
 * @param array $args Query args.
 * @return WP_User_Query
 */
function intel_authors_query( array $args ): WP_User_Query {
	$query = new WP_User_Query( $args );
	do_action( 'pre_get_users', $query );
	return $query;
}

echo "\n[private] principals without wiki access\n";
foreach ( array( 'anonymous', 'subscriber' ) as $principal ) {
	intel_related_as( $principal, 'private' );

	$query = intel_authors_query( array( 'has_published_posts' => array( 'post', 'page', 'wiki' ) ) );
	intel_related_assert( array( 'post', 'page' ) === $query->get( 'has_published_posts' ), "{$principal}: REST user list no longer counts wiki pages" );
	intel_related_assert( null === $query->get( 'include' ), "{$principal}: other post types still qualify users" );

	$query = intel_authors_query( array( 'has_published_posts' => array( 'wiki' ) ) );
	intel_related_assert( array( 0 ) === $query->get( 'include' ), "{$principal}: wiki-only author filter matches no user" );

	$query = intel_authors_query( array( 'has_published_posts' => true ) );
	intel_related_assert( true === $query->get( 'has_published_posts' ), "{$principal}: public-type filter left to core" );

	intel_related_assert( '0' === (string) count_user_posts( 2, 'wiki', true ), "{$principal}: wiki pages not counted for a wiki author" );
	intel_related_assert( '0' === (string) count_user_posts( 2, array( 'post', 'wiki' ), true ), "{$principal}: mixed counts exclude wiki pages" );
	intel_related_assert( '1' === (string) count_user_posts( 1, array( 'post', 'wiki' ), true ), "{$principal}: other post types still counted" );
}

echo "\n[private] principals with wiki access\n";
foreach ( array( 'team member', 'administrator' ) as $principal ) {
	intel_related_as( $principal, 'private' );
	$query = intel_authors_query( array( 'has_published_posts' => array( 'post', 'page', 'wiki' ) ) );
	intel_related_assert( array( 'post', 'page', 'wiki' ) === $query->get( 'has_published_posts' ), "{$principal}: user list unchanged" );
	intel_related_assert( '3' === (string) count_user_posts( 2, 'wiki', true ), "{$principal}: wiki pages counted" );
}

echo "\n[public] wiki authors are public\n";
intel_related_as( 'anonymous', 'public' );
$query = intel_authors_query( array( 'has_published_posts' => array( 'post', 'page', 'wiki' ) ) );
intel_related_assert( array( 'post', 'page', 'wiki' ) === $query->get( 'has_published_posts' ), 'anonymous: public wiki authors listed as in core' );

echo "\n=== wiki-authors-read-policy-smoke: ALL PASS ===\n";
