<?php
/**
 * Smoke: parents auto-created for a wiki write never outrank the article.
 *
 * Create, update, move, upsert, and observe all create missing parents.
 * A private article gets private parents, other non-public articles get
 * draft parents, and published articles keep publishing their parents.
 * Existing published parents are never downgraded.
 *
 *   php tests/wiki/auto-parent-status-smoke.php
 *
 * @package Intelligence\Tests
 */

require_once __DIR__ . '/_write-path-harness.php';

echo "=== auto-parent-status-smoke ===\n";

echo "\n[1] status mapping\n";
wpw_assert( 'publish' === Intelligence_Wiki_Helpers::auto_parent_status( 'publish' ), 'publish -> publish' );
wpw_assert( 'private' === Intelligence_Wiki_Helpers::auto_parent_status( 'private' ), 'private -> private' );
wpw_assert( 'draft' === Intelligence_Wiki_Helpers::auto_parent_status( 'draft' ), 'draft -> draft' );
wpw_assert( 'draft' === Intelligence_Wiki_Helpers::auto_parent_status( 'pending' ), 'pending -> draft' );
wpw_assert( 'draft' === Intelligence_Wiki_Helpers::auto_parent_status( 'future' ), 'future -> draft' );

echo "\n[2] create: private article under a new path\n";
wpw_reset();
$r = Intelligence_Wiki_Create_Ability::execute( array(
	'title'   => 'Breach review',
	'content' => 'Body.',
	'parent'  => 'customers/acme-corp',
	'status'  => 'private',
) );
wpw_assert( ! empty( $r['success'] ), 'create succeeded' );
wpw_assert( 'private' === wpw_status( 'customers' ), 'top parent is private' );
wpw_assert( 'private' === wpw_status( 'customers/acme-corp' ), 'intermediate parent is private' );
wpw_assert( array() === wpw_public_ids(), 'no published page is visible to anonymous readers' );

echo "\n[3] create: draft article under a new path\n";
wpw_reset();
$r = Intelligence_Wiki_Create_Ability::execute( array(
	'title'   => 'Plan',
	'content' => 'Body.',
	'parent'  => 'projects/secret-launch',
	'status'  => 'draft',
) );
wpw_assert( ! empty( $r['success'] ), 'create succeeded' );
wpw_assert( 'draft' === wpw_status( 'projects' ) && 'draft' === wpw_status( 'projects/secret-launch' ), 'parents are drafts' );
wpw_assert( array() === wpw_public_ids(), 'no published page is visible' );

echo "\n[4] create: published article still publishes its parents\n";
wpw_reset();
$r = Intelligence_Wiki_Create_Ability::execute( array(
	'title'   => 'Overview',
	'content' => 'Body.',
	'parent'  => 'docs/guides',
	'status'  => 'publish',
) );
wpw_assert( ! empty( $r['success'] ), 'create succeeded' );
wpw_assert( 'publish' === wpw_status( 'docs' ) && 'publish' === wpw_status( 'docs/guides' ), 'parents are published' );

echo "\n[5] existing published parent is not downgraded\n";
wpw_reset();
$docs = wpw_post( 'docs' );
Intelligence_Wiki_Create_Ability::execute( array(
	'title'   => 'Internal',
	'content' => 'Body.',
	'parent'  => 'docs/internal-notes',
	'status'  => 'private',
) );
wpw_assert( 'publish' === $GLOBALS['__posts'][ $docs ]->post_status, 'existing published parent stays published' );
wpw_assert( 'private' === wpw_status( 'docs/internal-notes' ), 'new parent below it is private' );

echo "\n[6] published write through a non-public auto-stub publishes it; curated pages untouched\n";
wpw_reset();
Intelligence_Wiki_Create_Ability::execute( array(
	'title'   => 'Hidden',
	'content' => 'Body.',
	'parent'  => 'team/space',
	'status'  => 'draft',
) );
$curated = wpw_post( 'curated', 0, 'draft' );
Intelligence_Wiki_Create_Ability::execute( array(
	'title'   => 'Public page',
	'content' => 'Body.',
	'parent'  => 'team/space',
	'status'  => 'publish',
) );
Intelligence_Wiki_Create_Ability::execute( array(
	'title'   => 'Under curated',
	'content' => 'Body.',
	'parent'  => 'curated/child',
	'status'  => 'publish',
) );
wpw_assert( 'publish' === wpw_status( 'team' ) && 'publish' === wpw_status( 'team/space' ), 'auto-stubs on a published path are published' );
wpw_assert( 'draft' === $GLOBALS['__posts'][ $curated ]->post_status, 'hand-made draft parent keeps its status' );

echo "\n[7] update: private article moved under a new path\n";
wpw_reset();
$leaf = wpw_post( 'secret', 0, 'private' );
$r    = Intelligence_Wiki_Update_Ability::execute( array(
	'slug'   => (string) $leaf,
	'parent' => 'clients/globex',
) );
wpw_assert( ! empty( $r['success'] ), 'update succeeded' );
wpw_assert( 'private' === wpw_status( 'clients' ) && 'private' === wpw_status( 'clients/globex' ), 'parents inherit private status' );

echo "\n[8] update: status override bounds new parents\n";
wpw_reset();
$leaf = wpw_post( 'roadmap', 0, 'publish' );
Intelligence_Wiki_Update_Ability::execute( array(
	'slug'   => (string) $leaf,
	'parent' => 'hidden/area',
	'status' => 'draft',
) );
wpw_assert( 'draft' === wpw_status( 'hidden' ) && 'draft' === wpw_status( 'hidden/area' ), 'parents follow the new draft status' );

echo "\n[9] move: draft article moved under a new path\n";
wpw_reset();
$leaf = wpw_post( 'notes', 0, 'draft' );
$r    = Intelligence_Wiki_Move_Ability::execute( array(
	'slug'   => (string) $leaf,
	'parent' => 'people/jane-doe',
) );
wpw_assert( ! empty( $r['success'] ), 'move succeeded' );
wpw_assert( 'draft' === wpw_status( 'people' ) && 'draft' === wpw_status( 'people/jane-doe' ), 'parents are drafts' );
wpw_assert( array() === wpw_public_ids(), 'no published page is visible' );

echo "\n[10] upsert: private article under a new path\n";
wpw_reset();
$r = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'   => 'Incident',
	'content' => 'Body.',
	'slug'    => 'incidents/2026/outage',
	'status'  => 'private',
) );
wpw_assert( ! empty( $r['success'] ), 'upsert succeeded' );
wpw_assert( 'private' === wpw_status( 'incidents' ) && 'private' === wpw_status( 'incidents/2026' ), 'parents are private' );
wpw_assert( 'private' === wpw_status( 'incidents/2026/outage' ), 'leaf is private' );
wpw_assert( array() === wpw_public_ids(), 'no published page is visible' );

echo "\n[11] observe: private observation calendar parents\n";
wpw_reset();
$parent = Intelligence_Wiki_Helpers::resolve_or_create_observation_parent( '2026-03-04', 'private' );
wpw_assert( is_int( $parent ) && $parent > 0, 'calendar parent resolved' );
foreach ( array( 'observations', 'observations/2026', 'observations/2026/2026-03', 'observations/2026/2026-03/2026-03-04' ) as $path ) {
	wpw_assert( 'private' === wpw_status( $path ), "{$path} is private" );
}
Intelligence_Wiki_Helpers::resolve_or_create_observation_parent( '2026-03-05', 'publish' );
wpw_assert( 'publish' === wpw_status( 'observations/2026/2026-03/2026-03-05' ), 'published observation day is published' );
wpw_assert( 'publish' === wpw_status( 'observations/2026/2026-03' ), 'shared calendar month is published for a published observation' );
wpw_assert( 'private' === wpw_status( 'observations/2026/2026-03/2026-03-04' ), 'private day stays private' );

echo "\n[12] observe ability: draft observation gets draft calendar parents\n";
wpw_reset();
$r = Intelligence_Wiki_Observe_Ability::execute( array(
	'title'       => 'Saw a thing',
	'content'     => 'Observation body.',
	'source'      => 'https://example.com/source',
	'observed_on' => '2026-05-06',
	'claim_kind'  => Intelligence_Wiki_Helpers::CLAIM_KINDS[0],
	'references'  => array( 'thing' ),
	'status'      => 'draft',
) );
wpw_assert( ! empty( $r['success'] ), 'observe succeeded: ' . ( $r['message'] ?? '' ) );
wpw_assert( 'draft' === wpw_status( 'observations' ) && 'draft' === wpw_status( 'observations/2026/2026-05/2026-05-06' ), 'calendar parents are drafts' );
wpw_assert( array() === wpw_public_ids(), 'no published page is visible' );

echo "\n=== auto-parent-status-smoke: ALL PASS ===\n";
