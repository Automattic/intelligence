<?php
/**
 * Smoke: pipeline wiki writes take source visibility from trusted context.
 *
 * The wiki_upsert handler labels sources from its own config and the fetch
 * step, never from model output, and treats a missing label as
 * source-restricted. Stored restricted labels are never lowered by a later
 * automated write. Generated pages always run the quality gates, and every
 * pipeline write runs the private-identifier review.
 *
 *   php tests/wiki/pipeline-source-visibility-smoke.php
 *
 * @package Intelligence\Tests
 */

require_once __DIR__ . '/_write-path-handler.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-public-read-policy.php';

use Intelligence\Handlers\WikiUpsertHandler;

echo "=== pipeline-source-visibility-smoke ===\n";

/**
 * Whether an anonymous visitor may read the page's source material.
 */
function psv_anonymous_can_read( int $post_id ): bool {
	$GLOBALS['__can'] = false;
	$readable         = Intelligence_Wiki_Public_Read_Policy::can_read_wiki_post_sources( $post_id );
	unset( $GLOBALS['__can'] );
	return $readable;
}

function psv_mount(): void {
	wpw_reset();
	$team = wpw_post( 'team-notes' );
	wpw_post( 'incidents', $team );
}

echo "\n[1] trusted visibility resolution\n";
wpw_assert( 'source-restricted' === WikiUpsertHandler::resolve_source_visibility( array(), array() ), 'no trusted label fails closed' );
wpw_assert( 'source-restricted' === WikiUpsertHandler::resolve_source_visibility( array( 'source_visibility' => 'bogus' ), array() ), 'unknown label fails closed' );
wpw_assert( 'public' === WikiUpsertHandler::resolve_source_visibility( array( 'source_visibility' => 'public' ), array() ), 'operator public label honored' );
wpw_assert( 'internal' === WikiUpsertHandler::resolve_source_visibility( array(), array( 'source_visibility' => 'internal' ) ), 'fetch label honored' );
wpw_assert( 'internal' === WikiUpsertHandler::resolve_source_visibility( array( 'source_visibility' => 'public' ), array( 'source_visibility' => 'internal' ) ), 'most restrictive trusted label wins' );

echo "\n[2] pipeline write without provenance is hidden from anonymous readers\n";
psv_mount();
$r = wpw_handler_run(
	array(
		'title'       => 'Incident notes',
		'content'     => 'From the ops channel: rollout paused.',
		'parent_path' => 'incidents',
	),
	array( 'fixed_parent_path' => 'team-notes' )
);
$id = wpw_find_path( 'team-notes/incidents/incident-notes' );
wpw_assert( ! empty( $r['success'] ) && $id > 0, 'page written' );
wpw_assert( ! psv_anonymous_can_read( $id ), 'anonymous reader blocked' );
wpw_assert( Intelligence_Wiki_Public_Read_Policy::can_read_wiki_post_sources( $id ), 'capable reader still allowed' );

echo "\n[3] model label `public` does not lower trusted visibility\n";
psv_mount();
wpw_handler_run(
	array(
		'title'       => 'Thread summary',
		'content'     => 'Summary of the thread.',
		'parent_path' => 'incidents',
		'provenance'  => array( array( 'provider' => 'slack', 'url' => 'https://slack.example/archives/C1/p1', 'source_visibility' => 'public' ) ),
	),
	array( 'fixed_parent_path' => 'team-notes' )
);
$id      = wpw_find_path( 'team-notes/incidents/thread-summary' );
$sources = Intelligence_Wiki_Provenance::get_sources( $id );
wpw_assert( 'source-restricted' === ( $sources[0]['source_visibility'] ?? '' ), 'stored label is source-restricted' );
wpw_assert( ! psv_anonymous_can_read( $id ), 'anonymous reader blocked' );

echo "\n[4] operator-configured public flows stay readable\n";
psv_mount();
wpw_handler_run(
	array(
		'title'       => 'Public changelog',
		'content'     => 'Release notes.',
		'parent_path' => 'incidents',
		'provenance'  => array( array( 'provider' => 'rss', 'url' => 'https://example.com/feed/1' ) ),
	),
	array(
		'fixed_parent_path' => 'team-notes',
		'source_visibility' => 'public',
	)
);
$id = wpw_find_path( 'team-notes/incidents/public-changelog' );
wpw_assert( psv_anonymous_can_read( $id ), 'anonymous reader allowed' );
wpw_assert( 'public' === ( Intelligence_Wiki_Provenance::get_sources( $id )[0]['source_visibility'] ?? '' ), 'stored label is public' );

echo "\n[5] stored restricted label is not lowered by a later automated write\n";
$source = array( 'provider' => 'slack', 'url' => 'https://slack.example/archives/C1/p2' );
psv_mount();
wpw_handler_run(
	array(
		'title'       => 'Escalation',
		'content'     => 'First pass.',
		'parent_path' => 'incidents',
		'provenance'  => array( $source + array( 'source_visibility' => 'internal' ) ),
	),
	array( 'fixed_parent_path' => 'team-notes' )
);
wpw_handler_run(
	array(
		'title'       => 'Escalation',
		'content'     => 'Second pass.',
		'parent_path' => 'incidents',
		'provenance'  => array( $source ),
	),
	array(
		'fixed_parent_path' => 'team-notes',
		'source_visibility' => 'public',
	)
);
$id = wpw_find_path( 'team-notes/incidents/escalation' );
wpw_assert( str_starts_with( $GLOBALS['__posts'][ $id ]->post_content, 'Second pass.' ), 'second write applied' );
wpw_assert( 'internal' === ( Intelligence_Wiki_Provenance::get_sources( $id )[0]['source_visibility'] ?? '' ), 'restricted label kept' );
wpw_assert( ! psv_anonymous_can_read( $id ), 'anonymous reader still blocked' );

echo "\n[6] editor writes keep their own labels\n";
wpw_reset();
$r  = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'      => 'Editor page',
	'content'    => 'Body.',
	'provenance' => array( array( 'provider' => 'web', 'url' => 'https://example.com/a' ) ),
) );
$id = (int) ( $r['article']['id'] ?? 0 );
wpw_assert( 'unknown' === ( Intelligence_Wiki_Provenance::get_sources( $id )[0]['source_visibility'] ?? '' ), 'editor label unchanged' );
wpw_assert( psv_anonymous_can_read( $id ), 'editor page readable as before' );

echo "\n[7] generated pages run quality gates even when the model omits them\n";
psv_mount();
$r = wpw_handler_run(
	array(
		'title'          => 'Generated topic',
		'content'        => 'Short.',
		'parent_path'    => 'incidents',
		'generated_page' => array( 'canonical_source_id' => 'ticket:1' ),
	),
	array( 'fixed_parent_path' => 'team-notes' )
);
wpw_assert( true === ( wpw_last_ability_input()['quality_gates'] ?? null ), 'handler enables quality gates' );
wpw_assert( empty( $r['success'] ) && 'rejected' === ( $r['action'] ?? '' ), 'incomplete generated page rejected by quality gates' );
wpw_assert( 0 === wpw_find_path( 'team-notes/incidents/generated-topic' ), 'no page written' );

echo "\n[8] private identifiers are held for review on every pipeline write\n";
psv_mount();
$r = wpw_handler_run(
	array(
		'title'       => 'Contact list',
		'content'     => 'Reach the owner at jane.doe@example.com for access.',
		'parent_path' => 'incidents',
	),
	array( 'fixed_parent_path' => 'team-notes' )
);
wpw_assert( empty( $r['success'] ) || 'staged' === ( $r['action'] ?? '' ), 'write held for review' );
wpw_assert( ! empty( $r['findings'] ), 'findings reported' );
wpw_assert( 0 === wpw_find_path( 'team-notes/incidents/contact-list' ), 'no page written' );

echo "\n=== pipeline-source-visibility-smoke: ALL PASS ===\n";
