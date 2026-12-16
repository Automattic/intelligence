<?php
/**
 * Smoke test: wiki_upsert updates keep the stored status and stay in scope.
 *
 *   php tests/wiki/upsert-existing-status-smoke.php
 *
 * Covers:
 *   - pipeline updates (title match or numeric slug inside the mount) keep
 *     a draft/private article's status instead of the create default;
 *   - a step-config `post_status` applies, but an automated update never
 *     makes an existing article more visible;
 *   - unmounted flows may only target, by numeric ID, articles the same
 *     flow wrote (Data Machine post-tracking provenance);
 *   - direct ability updates without `status` keep the stored status, and
 *     an explicit `status` from a direct caller still applies.
 *
 * Refs BET-163.
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Core\Database\Jobs {
	class Jobs {
		public function get_job( int $job_id ): ?array {
			return $GLOBALS['__jobs'][ $job_id ] ?? null;
		}
	}
}

namespace {
	require_once __DIR__ . '/_write-path-handler.php';

	echo "upsert-existing-status-smoke\n";

	$mount_config = array(
		'fixed_parent_path' => 'team-notes',
		'source_visibility' => 'public',
	);

	echo "\n[1] mounted pipeline update keeps a private article private\n";
	wpw_reset();
	$root    = wpw_post( 'team-notes' );
	$section = wpw_post( 'decisions', $root );
	$private = wpw_post( 'layoff-plan', $section, 'private' );
	$draft   = wpw_post( 'unreleased-roadmap', $section, 'draft' );

	$r = wpw_handler_run(
		array(
			'title'       => 'Layoff Plan',
			'content'     => 'Refreshed body.',
			'parent_path' => 'decisions',
		),
		$mount_config
	);
	wpw_assert( ! empty( $r['success'] ), 'title-match update succeeds' );
	wpw_assert( 'private' === $GLOBALS['__posts'][ $private ]->post_status, 'private article stays private' );
	wpw_assert( 'Refreshed body.' === $GLOBALS['__posts'][ $private ]->post_content, 'content is updated' );

	echo "\n[2] mounted numeric slug update keeps a draft article draft\n";
	$r = wpw_handler_run(
		array(
			'title'       => 'Roadmap',
			'content'     => 'Refreshed roadmap.',
			'parent_path' => 'decisions',
			'slug'        => (string) $draft,
		),
		$mount_config
	);
	wpw_assert( ! empty( $r['success'] ), 'numeric slug update inside the mount succeeds' );
	wpw_assert( 'draft' === $GLOBALS['__posts'][ $draft ]->post_status, 'draft article stays draft' );

	echo "\n[3] configured status cannot raise an existing article's visibility\n";
	$r = wpw_handler_run(
		array(
			'title'       => 'Layoff Plan',
			'content'     => 'Third body.',
			'parent_path' => 'decisions',
		),
		$mount_config + array( 'post_status' => 'publish' )
	);
	wpw_assert( ! empty( $r['success'] ), 'update with configured publish status succeeds' );
	wpw_assert( 'private' === $GLOBALS['__posts'][ $private ]->post_status, 'configured publish does not widen a private article' );

	$r = wpw_handler_run(
		array(
			'title'       => 'Layoff Plan',
			'content'     => 'Fourth body.',
			'parent_path' => 'decisions',
		),
		$mount_config + array( 'post_status' => 'draft' )
	);
	wpw_assert( 'draft' === $GLOBALS['__posts'][ $private ]->post_status, 'configured draft status lowers visibility' );

	$r = wpw_handler_run(
		array(
			'title'       => 'Fresh Decision',
			'content'     => 'New page body.',
			'parent_path' => 'decisions',
		),
		$mount_config + array( 'post_status' => 'pending' )
	);
	$fresh = wpw_find_path( 'team-notes/decisions/fresh-decision' );
	wpw_assert( $fresh > 0 && 'pending' === $GLOBALS['__posts'][ $fresh ]->post_status, 'configured status applies on create' );

	echo "\n[4] unmounted flows target numeric IDs only for their own pages\n";
	$GLOBALS['__jobs'] = array( 77 => array( 'flow_id' => 5 ) );
	$other             = wpw_post( 'hr', 0, 'private' );
	$r                 = wpw_handler_run(
		array(
			'title'   => 'HR',
			'content' => 'Rewritten.',
			'slug'    => (string) $other,
			'job_id'  => 77,
		),
		array( 'source_visibility' => 'public' )
	);
	wpw_assert( empty( $r['success'] ), 'numeric ID of a page from another flow is rejected' );
	wpw_assert( 'Body for hr.' === $GLOBALS['__posts'][ $other ]->post_content, 'page from another flow is untouched' );
	wpw_assert( 'private' === $GLOBALS['__posts'][ $other ]->post_status, 'page from another flow keeps its status' );

	$r = wpw_handler_run(
		array(
			'title'       => 'Nested',
			'content'     => 'Nested body.',
			'parent_path' => (string) $other,
			'job_id'      => 77,
		),
		array( 'source_visibility' => 'public' )
	);
	wpw_assert( empty( $r['success'] ), 'numeric parent ID of a page from another flow is rejected' );

	$own = wpw_post( 'flow-digest', 0, 'draft', array( '_datamachine_post_flow_id' => 5 ) );
	$r   = wpw_handler_run(
		array(
			'title'   => 'Flow Digest',
			'content' => 'Digest refresh.',
			'slug'    => (string) $own,
			'job_id'  => 77,
		),
		array( 'source_visibility' => 'public' )
	);
	wpw_assert( ! empty( $r['success'] ), 'numeric ID of a page this flow wrote is allowed' );
	wpw_assert( 'Digest refresh.' === $GLOBALS['__posts'][ $own ]->post_content, 'own page is updated' );
	wpw_assert( 'draft' === $GLOBALS['__posts'][ $own ]->post_status, 'own page keeps its status' );

	$r = wpw_handler_run(
		array(
			'title'   => 'Flow Digest',
			'content' => 'Digest refresh.',
			'slug'    => (string) $own,
			'job_id'  => 78,
		),
		array( 'source_visibility' => 'public' )
	);
	wpw_assert( empty( $r['success'] ), 'numeric ID is rejected when the flow cannot be resolved' );

	echo "\n[5] direct ability updates\n";
	wpw_reset();
	$page = wpw_post( 'handbook', 0, 'private' );
	$r    = Intelligence_Wiki_Upsert_Ability::execute(
		array(
			'title'   => 'Handbook',
			'content' => 'Updated handbook.',
		)
	);
	wpw_assert( ! empty( $r['success'] ), 'direct upsert update succeeds' );
	wpw_assert( 'private' === $GLOBALS['__posts'][ $page ]->post_status, 'update without status keeps the stored status' );

	$r = Intelligence_Wiki_Upsert_Ability::execute(
		array(
			'title'   => 'Handbook',
			'content' => 'Published handbook.',
			'status'  => 'publish',
		)
	);
	wpw_assert( 'publish' === $GLOBALS['__posts'][ $page ]->post_status, 'explicit status from a direct caller applies' );

	$r = Intelligence_Wiki_Upsert_Ability::execute(
		array(
			'title'   => 'Brand New',
			'content' => 'New body.',
		)
	);
	$new = wpw_find_path( 'brand-new' );
	wpw_assert( $new > 0 && 'publish' === $GLOBALS['__posts'][ $new ]->post_status, 'create without status uses the default' );

	echo "\nAll upsert-existing-status checks passed.\n";
}
