<?php
/**
 * Smoke tests for staging wiki edits and deciding them, using the real Agents
 * API store and resolver.
 *
 *   php tests/wiki/pending-action-smoke.php
 *
 * @package Intelligence\Tests
 * @since   0.12.0
 */

namespace {
	require_once dirname( __DIR__ ) . '/_agents-api-approvals.php';
}

namespace DataMachine\Abilities\Content {
	class CanonicalDiffPreview {
		public static function build( array $args ): array {
			return array(
				'actionId'           => $args['action_id'] ?? '',
				'diffType'           => $args['diff_type'] ?? 'edit',
				'originalContent'    => $args['original_content'] ?? '',
				'replacementContent' => $args['replacement_content'] ?? '',
				'summary'            => $args['summary'] ?? '',
				'items'              => $args['items'] ?? array(),
				'status'             => 'pending',
			);
		}
	}
}

namespace {

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

// ---------------------------------------------------------------------
// WP stubs.
// ---------------------------------------------------------------------

if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public int $ID = 0;
		public string $post_title = '';
		public string $post_name = '';
		public string $post_status = 'publish';
		public int $post_parent = 0;
		public string $post_content = '';
		public string $post_modified = '2026-04-24 00:00:00';
	}
}

$GLOBALS['__posts']   = &$GLOBALS['__agents_api_smoke_posts'];
$GLOBALS['__trashed']       = array();

if ( ! function_exists( 'get_posts' ) ) {
	function get_posts( $args ) { return $GLOBALS['__posts_query_result'] ?? array(); }
}
if ( ! function_exists( 'wp_update_post' ) ) {
	function wp_update_post( $data, $wp_error = false ) {
		$id = (int) ( $data['ID'] ?? 0 );
		if ( ! isset( $GLOBALS['__posts'][ $id ] ) ) {
			return $wp_error ? new WP_Error( 'not_found', "No post {$id}" ) : 0;
		}
		if ( array_key_exists( 'post_content', $data ) ) {
			$GLOBALS['__posts'][ $id ]->post_content = (string) $data['post_content'];
		}
		if ( array_key_exists( 'post_parent', $data ) ) {
			$GLOBALS['__posts'][ $id ]->post_parent = (int) $data['post_parent'];
		}
		if ( array_key_exists( 'post_title', $data ) ) {
			$GLOBALS['__posts'][ $id ]->post_title = (string) $data['post_title'];
		}
		return $id;
	}
}
if ( ! function_exists( 'wp_trash_post' ) ) {
	function wp_trash_post( $id ) {
		if ( ! isset( $GLOBALS['__posts'][ (int) $id ] ) ) {
			return false;
		}
		$GLOBALS['__trashed'][] = (int) $id;
		return $GLOBALS['__posts'][ (int) $id ];
	}
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $s ) { return strtolower( preg_replace( '/[^a-z0-9_]/i', '', (string) $s ) ); }
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }
}

// ---------------------------------------------------------------------
// Plugin helper stubs.
// ---------------------------------------------------------------------

if ( ! class_exists( 'Intelligence_Wiki_Helpers' ) ) {
	class Intelligence_Wiki_Helpers {
		public static function is_withheld( int $post_id ): bool { return false; }
		public static function resolve_article_id( string $identifier ) {
			if ( is_numeric( $identifier ) ) {
				$id = (int) $identifier;
				if ( isset( $GLOBALS['__posts'][ $id ] ) ) {
					return $id;
				}
				return new WP_Error( 'not_found', "No wiki article with ID {$identifier}." );
			}
			return new WP_Error( 'not_found', "Wiki article not found: {$identifier}" );
		}
		public static function resolve_write_parent( string $parent_ref ) {
			// Numeric IDs name an exact post, as in production; slug-path
			// parent creation is out of scope for this smoke.
			if ( ctype_digit( $parent_ref ) ) {
				return self::resolve_article_id( $parent_ref );
			}
			return new WP_Error( 'not_found', "Wiki article not found: {$parent_ref}" );
		}
		public static function format_article( $post ): array {
			return array(
				'id'       => $post->ID,
				'title'    => $post->post_title,
				'slug'     => $post->post_name,
				'path'     => $post->post_name,
				'modified' => $post->post_modified,
			);
		}
		public static function sanitize_write_status( $s ) {
			return in_array( $s, array( 'publish', 'private', 'draft', 'pending' ), true ) ? $s : null;
		}
	}
}
require_once dirname( __DIR__, 1 ) . '/../inc/abilities/wiki/class-wiki-ability-base.php';
require_once dirname( __DIR__, 1 ) . '/../inc/abilities/wiki/class-wiki-update-ability.php';
require_once dirname( __DIR__, 1 ) . '/../inc/abilities/wiki/class-wiki-append-ability.php';
require_once dirname( __DIR__, 1 ) . '/../inc/abilities/wiki/class-wiki-patch-ability.php';
require_once dirname( __DIR__, 1 ) . '/../inc/abilities/wiki/class-wiki-replace-section-ability.php';
require_once dirname( __DIR__, 1 ) . '/../inc/abilities/wiki/class-wiki-delete-ability.php';
require_once dirname( __DIR__, 1 ) . '/../inc/abilities/wiki/class-wiki-move-ability.php';
require_once dirname( __DIR__, 1 ) . '/../inc/abilities/wiki/class-wiki-action-handlers.php';
require_once dirname( __DIR__, 1 ) . '/../inc/abilities/wiki/class-wiki-upsert-ability.php';

function intel_assert( bool $cond, string $message ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

function seed_post( int $id, string $content, string $title = 'Test Article', int $parent_item = 0 ): int {
	$p                         = new WP_Post();
	$p->ID                     = $id;
	$p->post_title             = $title;
	$p->post_name              = 'test-' . $id;
	$p->post_content           = $content;
	$p->post_parent            = $parent_item;
	$p->post_modified          = '2026-04-24 00:00:00';
	$GLOBALS['__posts'][ $id ] = $p;
	return $id;
}

echo "=== wiki pending-action-smoke ===\n";

// =====================================================================
echo "\n[1] stage_preview validates kind + apply_input\n";
$r = Intelligence_Wiki_Ability_Base::stage_preview( array(
	'post_id'     => 1,
	'summary'     => 'x',
	'apply_input' => array( 'slug' => '1' ),
	// kind deliberately omitted
) );
intel_assert( false === $r['success'], 'missing kind → success=false' );
intel_assert( str_contains( $r['message'], 'stage_preview requires' ), 'surfaces internal-error message' );

// =====================================================================
echo "\n[2] wiki-append preview path stages, does NOT mutate\n";
$id     = seed_post( 201, 'existing body' );
$before = $GLOBALS['__posts'][ $id ]->post_content;
$r      = Intelligence_Wiki_Append_Ability::execute( array(
	'slug'    => (string) $id,
	'content' => 'added line',
	'preview' => true,
) );
intel_assert( true === $r['success'], 'success=true (envelope)' );
intel_assert( ! empty( $r['is_preview'] ), 'is_preview flag set' );
intel_assert( true === $r['staged'], 'envelope.staged=true' );
intel_assert( str_starts_with( $r['action_id'], 'act_' ), 'action_id minted' );
intel_assert( 'wiki_append' === $r['kind'], 'kind=wiki_append' );
intel_assert( $before === $GLOBALS['__posts'][ $id ]->post_content, 'post_content UNCHANGED in preview mode' );
intel_assert( 'pending' === intel_action( $r['action_id'] )->get_status(), 'payload landed in store' );
$stored = intel_action( $r['action_id'] )->to_array();
intel_assert( 'wiki_append' === $stored['kind'], 'stored kind matches' );
intel_assert( ! array_key_exists( 'preview', $stored['apply_input'] ), 'apply_input has preview stripped' );
intel_assert( 'added line' === $stored['apply_input']['content'], 'apply_input preserves content' );
intel_assert( $id === $stored['metadata']['datamachine']['context']['post_id'], 'context.post_id recorded' );

// =====================================================================
echo "\n[3] wiki-patch preview — localized diff items, unchanged body\n";
$id     = seed_post( 202, 'Hello WORLD here' );
$before = $GLOBALS['__posts'][ $id ]->post_content;
$r      = Intelligence_Wiki_Patch_Ability::execute( array(
	'slug'    => (string) $id,
	'find'    => 'WORLD',
	'replace' => 'universe',
	'preview' => true,
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( 'wiki_patch' === $r['kind'], 'kind=wiki_patch' );
intel_assert( $before === $GLOBALS['__posts'][ $id ]->post_content, 'body unchanged' );
intel_assert( 'WORLD' === $r['preview']['originalContent'], 'preview.originalContent = find' );
intel_assert( 'universe' === $r['preview']['replacementContent'], 'preview.replacementContent = replace' );
intel_assert( count( $r['preview']['items'] ) === 1, 'one item in preview' );

// =====================================================================
echo "\n[4] wiki-patch preview still fails multi-match loudly (validation runs first)\n";
$id = seed_post( 203, 'X and X' );
$r  = Intelligence_Wiki_Patch_Ability::execute( array(
	'slug'    => (string) $id,
	'find'    => 'X',
	'replace' => 'Y',
	'preview' => true,
) );
intel_assert( false === $r['success'], 'multi-match short-circuits before staging' );
intel_assert( 2 === $r['occurrences'], 'occurrences reported' );

// =====================================================================
echo "\n[5] wiki-replace-section preview — section body in diff, heading preserved\n";
$id = seed_post( 204, "# Top\n\n## Mid\n\nold body\n\n## Next\n\nkeep" );
$r  = Intelligence_Wiki_Replace_Section_Ability::execute( array(
	'slug'    => (string) $id,
	'heading' => '## Mid',
	'content' => 'new body',
	'preview' => true,
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( 'wiki_replace_section' === $r['kind'], 'kind correct' );
// Section body includes the surrounding blank lines between heading and
// next heading — preview snapshot preserves them byte-for-byte so the
// apply path reproduces exact bytes. Assert by substring match.
intel_assert( str_contains( $r['preview']['originalContent'], 'old body' ), 'old section body captured' );
intel_assert( 'new body' === $r['preview']['replacementContent'], 'new section body captured' );
intel_assert( str_contains( $GLOBALS['__posts'][ $id ]->post_content, 'old body' ), 'real content still old' );

// =====================================================================
echo "\n[6] wiki-update preview — original and new markdown both captured\n";
$id = seed_post( 205, 'original content' );
$r  = Intelligence_Wiki_Update_Ability::execute( array(
	'slug'    => (string) $id,
	'content' => 'new content',
	'preview' => true,
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( 'wiki_update' === $r['kind'], 'kind=wiki_update' );
intel_assert( 'original content' === $r['preview']['originalContent'], 'original md captured' );
intel_assert( 'new content' === $r['preview']['replacementContent'], 'new md captured' );
intel_assert( 'original content' === $GLOBALS['__posts'][ $id ]->post_content, 'body untouched' );

// =====================================================================
echo "\n[7] wiki-delete preview — trash deferred, orphan warning in summary\n";
$id                              = seed_post( 206, 'soon trashed', 'Parent' );
$GLOBALS['__posts_query_result'] = array( 999 );  // fake child
$r                               = Intelligence_Wiki_Delete_Ability::execute( array(
	'slug'    => (string) $id,
	'preview' => true,
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( 'wiki_delete' === $r['kind'], 'kind=wiki_delete' );
intel_assert( str_contains( $r['summary'], 'orphan' ), 'orphan warning in summary' );
intel_assert( empty( $GLOBALS['__trashed'] ), 'wp_trash_post NOT called in preview' );
$GLOBALS['__posts_query_result'] = array();  // reset

// =====================================================================
echo "\n[8] wiki-move preview — old + new parent names in summary/items\n";
$old_parent = seed_post( 300, '', 'Old Parent' );
$new_parent = seed_post( 301, '', 'New Parent' );
$id         = seed_post( 302, 'child body', 'Child', $old_parent );
$r          = Intelligence_Wiki_Move_Ability::execute( array(
	'slug'    => (string) $id,
	'parent'  => (string) $new_parent,
	'preview' => true,
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( 'wiki_move' === $r['kind'], 'kind=wiki_move' );
intel_assert( str_contains( $r['summary'], 'Old Parent' ), 'summary shows old parent' );
intel_assert( str_contains( $r['summary'], 'New Parent' ), 'summary shows new parent' );
intel_assert( $old_parent === $GLOBALS['__posts'][ $id ]->post_parent, 'post_parent unchanged' );

// =====================================================================
echo "\n[9] an accepted edit is applied once, for someone who may edit the article\n";
Intelligence_Wiki_Action_Handlers::register();
Intelligence_Wiki_Upsert_Ability::register_pending_action_handlers();
$GLOBALS['intel_user_caps'] = array(
	1 => array( 'manage_options', 'edit_post:401', 'edit_post:402', 'delete_post:403' ),
	2 => array( 'edit_post:400', 'edit_post:403', 'edit_post:404', 'edit_post:410' ),
	3 => array( 'edit_post:400' ),
);
/** Stage a verb as a user and return the action ID. */
function stage_as( int $user, string $verb, array $input ): string {
	$GLOBALS['intel_user'] = $user;
	return $verb::execute( $input + array( 'preview' => true ) )['action_id'];
}
seed_post( 400, 'body one' );
$action = stage_as( 2, Intelligence_Wiki_Append_Ability::class, array( 'slug' => '400', 'content' => 'two' ) );
intel_assert( str_starts_with( $action, 'act_' ), 'the action is stored under an act_ ID' );
intel_assert( is_wp_error( intel_decide( $action, 'accepted', 3, array( 'resolver' => 'system:wiki-graph-maintain' ) ) ), 'an editor it was not raised for is refused, whatever their context claims' );
intel_assert( is_wp_error( intel_decide( $action, 'accepted', 1 ) ), 'a manager who cannot edit the article is refused' );
intel_assert( 'body one' === get_post( 400 )->post_content && 'pending' === intel_action( $action )->get_status(), 'a refusal changes nothing' );
$result = intel_decide( $action, 'accepted', 2, array( 'reason' => 'made up' ) );
intel_assert( ! is_wp_error( $result ) && ! isset( $result['review'] ), 'the person it was raised for can accept it, and their context is not kept as a review' );
intel_assert( "body one\n\ntwo" === get_post( 400 )->post_content, 'the edit is applied' );
intel_assert( is_wp_error( intel_decide( $action, 'accepted', 2 ) ), 'accepting twice is refused' );
intel_assert( "body one\n\ntwo" === get_post( 400 )->post_content, 'the edit is not applied twice' );

// =====================================================================
echo "\n[10] a rejected edit is not applied\n";
seed_post( 401, 'keep me' );
$action = stage_as( 1, Intelligence_Wiki_Append_Ability::class, array( 'slug' => '401', 'content' => 'no' ) );
intel_assert( ! is_wp_error( intel_decide( $action, 'rejected' ) ), 'rejection succeeds' );
intel_assert( 'rejected' === intel_action( $action )->get_status() && 'keep me' === get_post( 401 )->post_content, 'nothing is applied' );

// =====================================================================
echo "\n[11] approval covers only the exact stored input, once\n";
seed_post( 402, 'original' );
$action   = intel_action( stage_as( 1, Intelligence_Wiki_Append_Ability::class, array( 'slug' => '402', 'content' => 'approved' ) ) );
$handler  = apply_filters( 'wp_agent_pending_action_handlers', array() )['wiki_append'];
$accepted = AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision::accepted();
$context  = array( 'receipt' => new AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Receipt( $action->get_action_id(), 'wiki_append', $action->get_apply_input(), 'user:1' ) );
$changed  = $action->to_array();

$changed['apply_input']['content'] = 'swapped';

$changed = AgentsAPI\AI\Approvals\WP_Agent_Pending_Action::from_array( $changed );
intel_assert( is_wp_error( $handler->handle_pending_action( $changed, $accepted, array(), $context ) ), 'changed input is refused' );
intel_assert( is_wp_error( $handler->handle_pending_action( $action, $accepted ) ), 'a missing receipt is refused' );
intel_assert( 'original' === get_post( 402 )->post_content, 'neither is applied' );
$handler->handle_pending_action( $action, $accepted, array(), $context );
intel_assert( is_wp_error( $handler->handle_pending_action( $action, $accepted, array(), $context ) ), 'a used receipt is refused' );
intel_assert( "original\n\napproved" === get_post( 402 )->post_content, 'the edit is applied once' );

// =====================================================================
echo "\n[12] a delete needs delete_post, and a move needs its new parent\n";
seed_post( 403, 'delete me' );
$action = stage_as( 2, Intelligence_Wiki_Delete_Ability::class, array( 'slug' => '403' ) );
intel_assert( is_wp_error( intel_decide( $action, 'accepted', 2 ) ), 'edit_post alone does not allow a delete' );
intel_assert( ! is_wp_error( intel_decide( $action, 'accepted' ) ) && in_array( 403, $GLOBALS['__trashed'], true ), 'delete_post does' );

seed_post( 404, 'child' );
seed_post( 410, '' );
seed_post( 411, '' );
$action = stage_as( 2, Intelligence_Wiki_Move_Ability::class, array( 'slug' => '404', 'parent' => '411' ) );
intel_assert( is_wp_error( intel_decide( $action, 'accepted', 2 ) ), 'a move under a parent they cannot edit is refused' );
intel_assert( ! is_wp_error( intel_decide( $action, 'rejected', 2 ) ) && 0 === get_post( 404 )->post_parent, 'they can still reject it' );
$action = stage_as( 2, Intelligence_Wiki_Move_Ability::class, array( 'slug' => '404', 'parent' => '410' ) );
intel_assert( ! is_wp_error( intel_decide( $action, 'accepted', 2 ) ) && 410 === get_post( 404 )->post_parent, 'a move under a parent they can edit is applied' );

// =====================================================================
echo "\n[13] generated pages and private identifiers\n";
/** Stage an action of any kind, raised for a user. */
function stage_kind( int $user, string $kind, array $context = array() ): string {
	return DataMachine\Engine\AI\Actions\PendingActionHelper::stage(
		array(
			'action_id'   => Intelligence_Pending_Actions::generate_id(),
			'kind'        => $kind,
			'summary'     => 'x',
			'apply_input' => array( 'input' => array( 'title' => 'x' ) ),
			'user_id'     => $user,
			'context'     => $context,
		)
	)['action_id'];
}
$action = stage_kind( 2, 'intelligence_wiki_generated_page_decision' );
intel_assert( is_wp_error( intel_decide( $action, 'accepted', 2 ) ) && 'pending' === intel_action( $action )->get_status(), 'accepting a generated page needs edit_pages' );
intel_assert( ! is_wp_error( intel_decide( $action, 'rejected', 2 ) ), 'rejecting one does not' );
$action = stage_kind( 1, 'intelligence_wiki_private_identifier_review' );
intel_assert( is_wp_error( intel_decide( $action, 'accepted' ) ) && 'pending' === intel_action( $action )->get_status(), 'a private identifier review cannot be accepted' );
intel_assert( ! is_wp_error( intel_decide( $action, 'rejected' ) ), 'it can be rejected' );

// =====================================================================
echo "\n[13b] maintenance changes and imports\n";
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-maintenance-pending-action.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/import/class-pending-wiki-import-handler.php';
Intelligence_Pending_Wiki_Import_Handler::register();
add_filter(
	'wp_agent_pending_action_handlers',
	static fn( array $handlers ): array => $handlers + array(
		'wiki_maintain_mutation' => Intelligence_Pending_Actions::handler( '__return_true', array( Intelligence_Wiki_Maintenance_Pending_Action::class, 'may_decide_pending_action' ) ),
	)
);
function __return_true(): bool { return true; }
$cases = array(
	array( 'wiki_maintain_mutation', array( 'mutation_action' => 'trash', 'post_id' => 13 ), 'edit_post:13', 'delete_post:13' ),
	array( 'wiki_maintain_mutation', array( 'mutation_action' => 'create_section_and_reparent', 'parent_id' => 20, 'post_id' => 13 ), 'edit_post:13', 'edit_post:20' ),
	array( 'wiki_import', array(), 'edit_pages', 'manage_options' ),
);
foreach ( $cases as list( $kind, $context, $too_little, $needed ) ) {
	$action                        = stage_kind( 5, $kind, $context );
	$GLOBALS['intel_user_caps'][5] = array( $too_little );
	intel_assert( is_wp_error( intel_decide( $action, 'rejected', 5 ) ), "{$kind}: {$too_little} is not enough" );
	$GLOBALS['intel_user_caps'][5] = array( $needed );
	intel_assert( ! is_wp_error( intel_decide( $action, 'rejected', 5 ) ), "{$kind}: {$needed} is" );
}

// =====================================================================
echo "\n[14] direct path (no preview) — wiki-append unchanged from pre-staging behavior\n";
$id = seed_post( 700, 'existing' );
$r  = Intelligence_Wiki_Append_Ability::execute( array(
	'slug'    => (string) $id,
	'content' => 'added',
	// no preview
) );
intel_assert( true === $r['success'], 'direct path still works' );
intel_assert( "existing\n\nadded" === $GLOBALS['__posts'][ $id ]->post_content, 'direct path mutates as before' );
intel_assert( empty( $r['staged'] ), 'no envelope fields leaked onto direct result' );

echo "\n=== pending-action-smoke: ALL PASS ===\n";

}  // end global namespace
