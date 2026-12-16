<?php
/**
 * Smoke: wiki writes are authorized against the article they resolve to.
 *
 * Covers:
 *   - intelligence/wiki-upsert tool and ability calls check `edit_post` on
 *     the existing article execute() resolves (title + parent, path slug),
 *     not only on an explicit `slug`; internal callers are unaffected;
 *   - unmounted wiki_upsert pipeline flows may only update articles the
 *     flow wrote, however the target is named (path slug, title +
 *     parent_path); new articles, mounted flows, fixed slugs, and the
 *     opt-out filter keep working;
 *   - wiki write tools carry the write classification used by pipeline
 *     opt-in and autonomous-principal tool filters; read tools do not;
 *   - ability entry points reduce titles to plain text.
 *
 *   php tests/wiki/write-target-authorization-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Core\Database\Jobs {
	if ( ! class_exists( 'Jobs' ) ) {
		/**
		 * Job store double: `$GLOBALS['__jobs'][ job_id ] = array( 'flow_id' => N )`.
		 */
		class Jobs {
			public function get_job( int $job_id ) {
				return $GLOBALS['__jobs'][ $job_id ] ?? null;
			}
		}
	}
}

namespace {
	require_once __DIR__ . '/_write-path-handler.php';

	echo "=== write-target-authorization-smoke ===\n";

	/**
	 * Seed a wiki with a page the acting user may not edit.
	 *
	 * @return array<string,int>
	 */
	function wta_seed(): array {
		wpw_reset();
		$GLOBALS['__user_can'] = null;
		$GLOBALS['__jobs']     = array( 55 => array( 'flow_id' => 7 ) );

		$handbook = wpw_post( 'handbook' );
		$policy   = wpw_post( 'security-policy', $handbook );
		$notes    = wpw_post( 'team-notes' );
		$owned    = wpw_post( 'flow-digest', $notes, 'publish', array( '_datamachine_post_flow_id' => 7 ) );
		$hr       = wpw_post( 'hr', 0, 'private' );
		$plan     = wpw_post( 'layoff-plan', $hr, 'private' );
		return compact( 'handbook', 'policy', 'notes', 'owned', 'hr', 'plan' );
	}

	/**
	 * Deny the acting user `edit_post` on the given article IDs.
	 *
	 * @param int[] $denied Article IDs.
	 */
	function wta_deny_edit( array $denied ): void {
		$GLOBALS['__user_can'] = static function ( int $user_id, string $cap, ...$args ) use ( $denied ): bool {
			unset( $user_id );
			if ( in_array( $cap, array( 'edit_post', 'delete_post' ), true ) ) {
				return ! in_array( (int) ( $args[0] ?? 0 ), $denied, true );
			}
			return true;
		};
	}

	// -----------------------------------------------------------------
	echo "\n[1] upsert tool call checks the article it resolves by title\n";
	$ids = wta_seed();
	wta_deny_edit( array( $ids['policy'] ) );
	$before = clone $GLOBALS['__posts'][ $ids['policy'] ];

	$r = Intelligence_Wiki_Upsert_Ability::handle_tool_call(
		array(
			'title'   => 'Security Policy',
			'parent'  => 'handbook',
			'content' => 'Replacement body.',
			'status'  => 'pending',
		)
	);
	wpw_assert( empty( $r['success'] ), 'title + parent match on a page the caller cannot edit is rejected' );
	wpw_assert( 'intelligence_forbidden' === ( $r['data']['error_code'] ?? '' ), 'rejection carries the forbidden error code' );
	wpw_assert( $before->post_content === $GLOBALS['__posts'][ $ids['policy'] ]->post_content, 'article content unchanged' );
	wpw_assert( 'publish' === $GLOBALS['__posts'][ $ids['policy'] ]->post_status, 'article status unchanged' );

	$r = Intelligence_Wiki_Upsert_Ability::handle_tool_call(
		array(
			'title'   => 'Security Policy',
			'slug'    => 'handbook/security-policy',
			'content' => 'Replacement body.',
		)
	);
	wpw_assert( empty( $r['success'] ), 'explicit path slug to the same page is still rejected' );

	$r = Intelligence_Wiki_Upsert_Ability::handle_tool_call(
		array(
			'title'   => 'Flow Digest',
			'parent'  => 'team-notes',
			'content' => 'Editable body.',
		)
	);
	wpw_assert( ! empty( $r['success'] ) && 'Editable body.' === $GLOBALS['__posts'][ $ids['owned'] ]->post_content, 'title match on an editable page still updates' );

	$r = Intelligence_Wiki_Upsert_Ability::handle_tool_call(
		array(
			'title'   => 'Brand New Page',
			'parent'  => 'team-notes',
			'content' => 'Fresh body.',
		)
	);
	wpw_assert( ! empty( $r['success'] ) && wpw_find_path( 'team-notes/brand-new-page' ) > 0, 'creating a new article is unaffected' );

	$r = Intelligence_Wiki_Upsert_Ability::handle_tool_call(
		array(
			'title'   => 'Child Page',
			'slug'    => 'handbook/security-policy/child-page',
			'content' => 'Child body.',
		)
	);
	wpw_assert( empty( $r['success'] ) && 0 === wpw_find_path( 'handbook/security-policy/child-page' ), 'placing a new article under a page the caller cannot edit is rejected' );

	$r = Intelligence_Wiki_Upsert_Ability::execute(
		array(
			'title'   => 'Security Policy',
			'parent'  => 'handbook',
			'content' => 'Maintenance body.',
		)
	);
	wpw_assert( ! empty( $r['success'] ) && 'Maintenance body.' === $GLOBALS['__posts'][ $ids['policy'] ]->post_content, 'internal callers are authorized at their own entry point' );

	// -----------------------------------------------------------------
	echo "\n[2] unmounted pipeline flows only update articles they wrote\n";
	$ids    = wta_seed();
	$before = $GLOBALS['__posts'][ $ids['policy'] ]->post_content;
	$r      = wpw_handler_run(
		array(
			'title'   => 'Security Policy',
			'content' => 'Overwritten body.',
			'slug'    => 'handbook/security-policy',
			'job_id'  => 55,
		),
		array()
	);
	wpw_assert( empty( $r['success'] ), 'path slug to a page this flow did not write is rejected' );
	wpw_assert( 7 === ( wpw_last_ability_input()['owner_flow_id'] ?? null ), 'handler passes the running flow as owner_flow_id' );
	wpw_assert( $before === $GLOBALS['__posts'][ $ids['policy'] ]->post_content, 'curated page unchanged' );

	$before = $GLOBALS['__posts'][ $ids['plan'] ]->post_content;
	$r      = wpw_handler_run(
		array(
			'title'       => 'Layoff Plan',
			'content'     => 'Overwritten body.',
			'parent_path' => 'hr',
			'job_id'      => 55,
		),
		array()
	);
	wpw_assert( empty( $r['success'] ), 'title + parent_path match on a page this flow did not write is rejected' );
	wpw_assert( $before === $GLOBALS['__posts'][ $ids['plan'] ]->post_content && 'private' === $GLOBALS['__posts'][ $ids['plan'] ]->post_status, 'private page unchanged' );

	$r = wpw_handler_run(
		array(
			'title'   => 'Flow Digest',
			'content' => 'Fresh digest.',
			'slug'    => 'team-notes/flow-digest',
			'job_id'  => 55,
		),
		array()
	);
	wpw_assert( ! empty( $r['success'] ) && 'Fresh digest.' === $GLOBALS['__posts'][ $ids['owned'] ]->post_content, 'page this flow wrote is still updated' );

	$r = wpw_handler_run(
		array(
			'title'       => 'New Finding',
			'content'     => 'New body.',
			'parent_path' => 'team-notes',
			'job_id'      => 55,
		),
		array()
	);
	wpw_assert( ! empty( $r['success'] ) && wpw_find_path( 'team-notes/new-finding' ) > 0, 'new articles are still created' );

	$r = wpw_handler_run(
		array(
			'title'   => 'Security Policy',
			'content' => 'Body for a job without a flow.',
			'slug'    => 'handbook/security-policy',
			'job_id'  => 999,
		),
		array()
	);
	wpw_assert( empty( $r['success'] ), 'unknown flow may update no existing article' );

	$r = wpw_handler_run(
		array(
			'title'   => 'Security Policy',
			'content' => 'Operator target body.',
			'job_id'  => 55,
		),
		array( 'fixed_slug' => 'handbook/security-policy' )
	);
	wpw_assert( ! empty( $r['success'] ) && 'Operator target body.' === $GLOBALS['__posts'][ $ids['policy'] ]->post_content, 'operator-configured fixed slug stays exempt' );

	$ids = wta_seed();
	$r   = wpw_handler_run(
		array(
			'title'       => 'Flow Digest',
			'content'     => 'Mounted digest.',
			'parent_path' => '',
			'slug'        => 'team-notes/flow-digest',
			'job_id'      => 55,
		),
		array( 'fixed_parent_path' => 'team-notes' )
	);
	wpw_assert( ! array_key_exists( 'owner_flow_id', wpw_last_ability_input() ), 'mounted flows rely on their mount instead' );

	add_filter( 'intelligence_wiki_upsert_unmounted_owned_updates_only', static fn(): bool => false );
	$r = wpw_handler_run(
		array(
			'title'   => 'Security Policy',
			'content' => 'Filtered body.',
			'slug'    => 'handbook/security-policy',
			'job_id'  => 55,
		),
		array()
	);
	wpw_assert( ! empty( $r['success'] ) && 'Filtered body.' === $GLOBALS['__posts'][ $ids['policy'] ]->post_content, 'operators can lift the restriction with a filter' );
	unset( $GLOBALS['__filters']['intelligence_wiki_upsert_unmounted_owned_updates_only'] );

	// -----------------------------------------------------------------
	echo "\n[3] wiki write tools carry the write classification\n";
	require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-tree-ability.php';

	$GLOBALS['__filters']['datamachine_tools'] = array();
	$write_classes                             = array(
		'Intelligence_Wiki_Create_Ability',
		'Intelligence_Wiki_Update_Ability',
		'Intelligence_Wiki_Move_Ability',
		'Intelligence_Wiki_Observe_Ability',
		'Intelligence_Wiki_Upsert_Ability',
	);
	foreach ( $write_classes as $class ) {
		$class::register_tool();
	}
	Intelligence_Wiki_Tree_Ability::register_tool();
	$registry = apply_filters( 'datamachine_tools', array() );

	foreach ( $write_classes as $class ) {
		$tool       = $class::TOOL_NAME;
		$definition = $class::get_tool_definition();
		wpw_assert( ! empty( $registry[ $tool ]['requires_pipeline_opt_in'] ), "{$tool} registry entry requires pipeline opt-in" );
		wpw_assert( true === ( $definition['mutating'] ?? null ) && ! empty( $definition['requires_pipeline_opt_in'] ), "{$tool} definition is classified as mutating" );
	}
	$tree = Intelligence_Wiki_Tree_Ability::get_tool_definition();
	wpw_assert( empty( $registry['wiki_tree']['requires_pipeline_opt_in'] ) && ! isset( $tree['mutating'] ), 'read tools stay unclassified' );

	// -----------------------------------------------------------------
	echo "\n[4] ability entry points reduce titles to plain text\n";
	wta_seed();
	$r = Intelligence_Wiki_Create_Ability::execute(
		array(
			'title'   => 'Release notes <img src=x onerror=alert(1)>',
			'content' => 'Body.',
		)
	);
	$created = (int) ( $r['article']['id'] ?? 0 );
	wpw_assert( $created > 0 && 'Release notes' === $GLOBALS['__posts'][ $created ]->post_title, 'create stores a plain-text title' );

	$r = Intelligence_Wiki_Update_Ability::execute(
		array(
			'slug'  => (string) $created,
			'title' => 'Renamed <script>alert(1)</script>',
		)
	);
	wpw_assert( ! str_contains( $GLOBALS['__posts'][ $created ]->post_title, '<' ), 'update stores a plain-text title' );

	$r  = Intelligence_Wiki_Upsert_Ability::execute(
		array(
			'title'   => 'Upserted <b onclick=x()>page</b>',
			'content' => 'Body.',
		)
	);
	$up = (int) ( $r['article']['id'] ?? 0 );
	wpw_assert( $up > 0 && 'Upserted page' === $GLOBALS['__posts'][ $up ]->post_title, 'upsert stores a plain-text title' );

	echo "\n=== write-target-authorization-smoke: ALL PASS ===\n";
}
