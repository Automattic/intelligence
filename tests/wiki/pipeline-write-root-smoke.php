<?php
/**
 * Smoke: pipeline wiki writes stay inside their mount.
 *
 * The wiki_upsert handler passes its mount to intelligence/wiki-upsert as
 * `scope_root`. Model-chosen slugs, numeric IDs, generated-identity matches,
 * and similar-page (canonical URL) matches must resolve inside that root;
 * anything else is rejected or staged before a post or parent stub is
 * written. Staged maintenance reparents re-check the live scope root when
 * applied.
 *
 *   php tests/wiki/pipeline-write-root-smoke.php
 *
 * @package Intelligence\Tests
 */

require_once __DIR__ . '/_write-path-handler.php';

echo "=== pipeline-write-root-smoke ===\n";

/**
 * Seed a small wiki: a pipeline mount plus a hand-curated area elsewhere.
 */
function wpr_seed(): array {
	wpw_reset();
	$team     = wpw_post( 'team-notes' );
	$section  = wpw_post( 'decisions', $team );
	$existing = wpw_post( 'existing-choice', $section );
	$handbook = wpw_post( 'handbook' );
	$policy   = wpw_post( 'security-policy', $handbook );
	return compact( 'team', 'section', 'existing', 'handbook', 'policy' );
}

echo "\n[1] is_within_write_root\n";
$ids = wpr_seed();
wpw_assert( Intelligence_Wiki_Helpers::is_within_write_root( 'team-notes', 'team-notes' ), 'root itself is inside' );
wpw_assert( Intelligence_Wiki_Helpers::is_within_write_root( 'team-notes/a/b', 'team-notes' ), 'descendant path is inside' );
wpw_assert( ! Intelligence_Wiki_Helpers::is_within_write_root( 'team-notes-archive/a', 'team-notes' ), 'sibling prefix is outside' );
wpw_assert( ! Intelligence_Wiki_Helpers::is_within_write_root( 'handbook/x', 'team-notes' ), 'other root is outside' );
wpw_assert( Intelligence_Wiki_Helpers::is_within_write_root( $ids['existing'], 'team-notes' ), 'in-root post ID is inside' );
wpw_assert( ! Intelligence_Wiki_Helpers::is_within_write_root( $ids['policy'], 'team-notes' ), 'out-of-root post ID is outside' );
wpw_assert( ! Intelligence_Wiki_Helpers::is_within_write_root( 99999, 'team-notes' ), 'unknown post ID is outside' );
wpw_assert( Intelligence_Wiki_Helpers::is_within_write_root( $ids['existing'], $ids['team'] ), 'root may be a post ID' );

echo "\n[2] handler: model slug pointing at an existing page in another root is rejected\n";
$ids    = wpr_seed();
$before = $GLOBALS['__posts'][ $ids['policy'] ]->post_content;
$r      = wpw_handler_run(
	array(
		'title'       => 'Security Policy',
		'content'     => 'Replacement body.',
		'parent_path' => 'decisions',
		'slug'        => 'handbook/security-policy',
	),
	array( 'fixed_parent_path' => 'team-notes' )
);
wpw_assert( empty( $r['success'] ), 'write rejected' );
wpw_assert( 'team-notes' === ( wpw_last_ability_input()['scope_root'] ?? '' ), 'handler passes its mount as scope_root' );
wpw_assert( $before === $GLOBALS['__posts'][ $ids['policy'] ]->post_content, 'out-of-root page content unchanged' );

echo "\n[3] handler: model slug creating a new path in another root is rejected without stubs\n";
$ids   = wpr_seed();
$count = count( $GLOBALS['__posts'] );
$r     = wpw_handler_run(
	array(
		'title'       => 'Planted',
		'content'     => 'Body.',
		'parent_path' => 'decisions',
		'slug'        => 'elsewhere/planted',
	),
	array( 'fixed_parent_path' => 'team-notes' )
);
wpw_assert( empty( $r['success'] ), 'write rejected' );
wpw_assert( $count === count( $GLOBALS['__posts'] ), 'no post or parent stub created' );
wpw_assert( 0 === wpw_find_path( 'elsewhere' ), 'no stub outside the mount' );

echo "\n[4] handler: numeric slug for an out-of-root post is rejected\n";
$ids    = wpr_seed();
$before = $GLOBALS['__posts'][ $ids['policy'] ]->post_content;
$parent = $GLOBALS['__posts'][ $ids['policy'] ]->post_parent;
$r      = wpw_handler_run(
	array(
		'title'       => 'Security Policy',
		'content'     => 'Replacement body.',
		'parent_path' => 'decisions',
		'slug'        => (string) $ids['policy'],
	),
	array( 'fixed_parent_path' => 'team-notes' )
);
wpw_assert( empty( $r['success'] ), 'write rejected' );
wpw_assert( $before === $GLOBALS['__posts'][ $ids['policy'] ]->post_content, 'out-of-root page content unchanged' );
wpw_assert( $parent === $GLOBALS['__posts'][ $ids['policy'] ]->post_parent, 'out-of-root page not reparented' );

echo "\n[5] handler: in-root writes keep working\n";
$ids = wpr_seed();
$r   = wpw_handler_run(
	array(
		'title'       => 'New Choice',
		'content'     => 'Body.',
		'parent_path' => 'decisions/q3',
	),
	array( 'fixed_parent_path' => 'team-notes' )
);
wpw_assert( ! empty( $r['success'] ), 'relative parent_path write succeeded' );
wpw_assert( wpw_find_path( 'team-notes/decisions/q3/new-choice' ) > 0, 'article created under the mount' );

$r = wpw_handler_run(
	array(
		'title'       => 'Existing Choice',
		'content'     => 'Updated body.',
		'parent_path' => 'decisions',
		'slug'        => (string) $ids['existing'],
	),
	array( 'fixed_parent_path' => 'team-notes' )
);
wpw_assert( ! empty( $r['success'] ), 'numeric in-root slug write succeeded' );
wpw_assert( 'Updated body.' === $GLOBALS['__posts'][ $ids['existing'] ]->post_content, 'in-root page updated' );

$r = wpw_handler_run(
	array(
		'title'   => 'Team Notes',
		'content' => 'Overview body.',
	),
	array( 'fixed_parent_path' => 'team-notes' )
);
wpw_assert( ! empty( $r['success'] ), 'mount root overview write succeeded' );
wpw_assert( 'Overview body.' === $GLOBALS['__posts'][ $ids['team'] ]->post_content, 'mount root page updated' );

$r = wpw_handler_run(
	array(
		'title'       => 'Refresh',
		'content'     => 'Refreshed body.',
		'parent_path' => 'decisions',
	),
	array(
		'fixed_parent_path' => 'team-notes',
		'fixed_slug'        => (string) $ids['existing'],
	)
);
wpw_assert( ! empty( $r['success'] ), 'operator fixed_slug inside the mount still writes' );

echo "\n[6] unscoped ability writes are unchanged\n";
$ids = wpr_seed();
$r   = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'   => 'Security Policy',
	'content' => 'Editor update.',
	'slug'    => 'handbook/security-policy',
) );
wpw_assert( ! empty( $r['success'] ), 'editor write without scope_root succeeded' );
wpw_assert( 'Editor update.' === $GLOBALS['__posts'][ $ids['policy'] ]->post_content, 'editor write updated the page' );

echo "\n[7] canonical-URL match outside the root is not updated\n";
wpw_reset();
$projects = wpw_post( 'projects' );
$intel    = wpw_post( 'intel', $projects );
$other    = wpw_post( 'other', $projects );
$outside  = wpw_post( 'pr-notes', $other );
$GLOBALS['__posts'][ $outside ]->post_content = 'Notes about https://github.com/acme/repo/pull/7 from another team.';
$before = $GLOBALS['__posts'][ $outside ]->post_content;
$r      = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'          => 'Checkout retry fix',
	'content'        => 'Summary of https://github.com/acme/repo/pull/7 and its rollout.',
	'slug'           => 'projects/intel/changes/checkout-retry-fix',
	'scope_root'     => 'projects/intel',
	'generated_page' => array( 'canonical_source_id' => 'github:acme/repo#7' ),
	'provenance'     => array( array( 'provider' => 'github', 'url' => 'https://github.com/acme/repo/pull/7', 'section' => 'Summary' ) ),
) );
wpw_assert( in_array( $r['action'] ?? '', array( 'staged', 'rejected' ), true ), 'write staged or rejected, not applied' );
wpw_assert( $before === $GLOBALS['__posts'][ $outside ]->post_content, 'out-of-root page content unchanged' );
wpw_assert( 0 === wpw_find_path( 'projects/intel/changes' ), 'no parent stub created for the held write' );

echo "\n[8] generated-identity match outside the root is ignored\n";
wpw_reset();
$projects = wpw_post( 'projects' );
$intel    = wpw_post( 'intel', $projects );
$other    = wpw_post( 'other', $projects );
$outside  = wpw_post( 'claimed', $other );
Intelligence_Wiki_Provenance::mark_generated_identity( $outside, array(
	'root'                => 'projects',
	'canonical_source_id' => 'ticket:42',
	'source_hash'         => 'abc',
	'target_path'         => 'projects/other/claimed',
) );
$before = $GLOBALS['__posts'][ $outside ]->post_content;
$r      = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'          => 'Ticket forty two',
	'content'        => 'Fresh generated body for the ticket.',
	'slug'           => 'projects/intel/tickets/ticket-forty-two',
	'scope_root'     => 'projects/intel',
	'generated_page' => array( 'canonical_source_id' => 'ticket:42' ),
) );
wpw_assert( $before === $GLOBALS['__posts'][ $outside ]->post_content, 'out-of-root page content unchanged' );
wpw_assert( $other === $GLOBALS['__posts'][ $outside ]->post_parent, 'out-of-root page not moved' );

echo "\n=== pipeline-write-root-smoke: ALL PASS ===\n";
