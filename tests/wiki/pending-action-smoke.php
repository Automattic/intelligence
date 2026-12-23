<?php
/**
 * Smoke tests for the wiki verbs' adoption of DM's unified
 * PendingActionStore lane.
 *
 * Exercises:
 *   - stage_preview() validation (missing kind → structured error)
 *   - each destructive verb's preview path:
 *       * returns a well-formed envelope (staged=true, action_id, preview)
 *       * stores apply_input with `preview` stripped
 *       * does NOT mutate post content
 *   - Action_Handlers filter registration: all 6 kinds appended with
 *     apply + can_resolve callbacks
 *   - apply callback round-trips: strips preview, re-invokes execute(),
 *     DOES mutate (closes the accept loop)
 *   - can_resolve_wiki_edit gates correctly — edit_post for normal
 *     verbs, delete_post for wiki_delete, missing context → WP_Error
 *   - regression guard: direct path (no preview flag) unchanged
 *
 *   php tests/wiki/pending-action-smoke.php
 *
 * Pure PHP, no PHPUnit. Matches the style of tests/wiki/append-ability-smoke.php.
 *
 * @package Intelligence\Tests
 * @since   0.12.0
 */

// ---------------------------------------------------------------------
// DM stubs — must be declared before any global code, hence a bracketed
// namespace up top. The wiki base class calls PendingActionHelper::stage()
// and CanonicalDiffPreview::build() via fully-qualified names.
// ---------------------------------------------------------------------

namespace DataMachine\Engine\AI\Actions {
	class PendingActionStore {
		public static function generate_id(): string {
			return sprintf(
				'act_%08x-%04x-%04x-%04x-%012x',
				mt_rand( 0, 0xffffffff ),
				mt_rand( 0, 0xffff ),
				mt_rand( 0, 0xffff ),
				mt_rand( 0, 0xffff ),
				mt_rand( 0, 0xffffffffffff )
			);
		}
		public static function store( string $id, array $payload ): bool {
			$GLOBALS['__pending_store'][ $id ] = $payload;
			return true;
		}
		public static function get( string $id ): ?array {
			return $GLOBALS['__pending_store'][ $id ] ?? null;
		}
		public static function delete( string $id ): bool {
			unset( $GLOBALS['__pending_store'][ $id ] );
			return true;
		}
	}
	class PendingActionHelper {
		public static function stage( array $args ): array {
			$kind        = $args['kind'] ?? '';
			$apply_input = $args['apply_input'] ?? array();
			$action_id   = $args['action_id'] ?? PendingActionStore::generate_id();

			if ( '' === $kind || empty( $apply_input ) ) {
				return array( 'staged' => false, 'error' => 'invalid' );
			}

			PendingActionStore::store( $action_id, array(
				'kind'         => $kind,
				'summary'      => $args['summary'] ?? '',
				'apply_input'  => $apply_input,
				'preview_data' => $args['preview_data'] ?? array(),
				'context'      => $args['context'] ?? array(),
			) );

			return array(
				'staged'       => true,
				'action_id'    => $action_id,
				'kind'         => $kind,
				'summary'      => $args['summary'] ?? '',
				'preview'      => $args['preview_data'] ?? array(),
				'resolve_with' => 'resolve_pending_action',
			);
		}
	}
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

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $v ) { return $v instanceof WP_Error; }
}
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private string $code;
		private string $msg;
		public function __construct( string $code = '', string $msg = '' ) {
			$this->code = $code;
			$this->msg  = $msg;
		}
		public function get_error_message() { return $this->msg; }
		public function get_error_code() { return $this->code; }
	}
}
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

$GLOBALS['__posts']         = array();
$GLOBALS['__trashed']       = array();
$GLOBALS['__current_cap']   = array();
$GLOBALS['__pending_store'] = array();
$GLOBALS['__filters']       = array();

if ( ! function_exists( 'get_post' ) ) {
	function get_post( $id ) { return $GLOBALS['__posts'][ (int) $id ] ?? null; }
}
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
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $cap, $object_id = null ) {
		$key = $cap . ( null !== $object_id ? ':' . $object_id : '' );
		return ! empty( $GLOBALS['__current_cap'][ $key ] );
	}
}
if ( ! function_exists( 'user_can' ) ) {
	function user_can( $user_id, $cap, $object_id = null ) {
		$key = $user_id . ':' . $cap . ( null !== $object_id ? ':' . $object_id : '' );
		return ! empty( $GLOBALS['__current_cap'][ $key ] );
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value, ...$args ) {
		if ( empty( $GLOBALS['__filters'][ $hook ] ) ) {
			return $value;
		}
		foreach ( $GLOBALS['__filters'][ $hook ] as $cb ) {
			$value = $cb( $value, ...$args );
		}
		return $value;
	}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $cb, $priority = 10, $accepted = 1 ) {
		$GLOBALS['__filters'][ $hook ][] = $cb;
		return true;
	}
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $s ) { return strtolower( preg_replace( '/[^a-z0-9_]/i', '', (string) $s ) ); }
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() { return $GLOBALS['__current_uid'] ?? 1; }
}
if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = '' ) { return $text; }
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
intel_assert( isset( $GLOBALS['__pending_store'][ $r['action_id'] ] ), 'payload landed in store' );
$stored = $GLOBALS['__pending_store'][ $r['action_id'] ];
intel_assert( 'wiki_append' === $stored['kind'], 'stored kind matches' );
intel_assert( ! array_key_exists( 'preview', $stored['apply_input'] ), 'apply_input has preview stripped' );
intel_assert( 'added line' === $stored['apply_input']['content'], 'apply_input preserves content' );
intel_assert( $id === $stored['context']['post_id'], 'context.post_id recorded' );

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
echo "\n[9] Action_Handlers::register_handlers appends all 6 kinds\n";
Intelligence_Wiki_Action_Handlers::register();
$handlers = apply_filters( 'datamachine_pending_action_handlers', array() );
foreach ( array( 'wiki_update', 'wiki_append', 'wiki_patch', 'wiki_replace_section', 'wiki_delete', 'wiki_move' ) as $kind ) {
	intel_assert( isset( $handlers[ $kind ] ), "{$kind} registered" );
	intel_assert( is_callable( $handlers[ $kind ]['apply'] ), "{$kind}.apply is callable" );
	intel_assert( is_callable( $handlers[ $kind ]['can_resolve'] ), "{$kind}.can_resolve is callable" );
}

// =====================================================================
echo "\n[10] apply callback strips `preview` and mutates — closes the accept loop\n";
$id     = seed_post( 400, 'body one' );
$apply  = $handlers['wiki_append']['apply'];
// Simulate what ResolvePendingActionAbility does on accept: pull apply_input
// from the staged payload, dispatch to the registered apply callback.
$result = $apply( array( 'slug' => (string) $id, 'content' => 'two', 'preview' => true ) );
intel_assert( true === $result['success'], 'apply returns success=true' );
intel_assert( "body one\n\ntwo" === $GLOBALS['__posts'][ $id ]->post_content, 'post mutated on apply' );
intel_assert( empty( $result['is_preview'] ), 'apply result has no is_preview — direct path ran' );

// =====================================================================
echo "\n[11] can_resolve_wiki_edit — edit_post cap gates normal kinds\n";
$GLOBALS['__current_cap'] = array();  // nothing allowed
$payload                  = array(
	'kind'    => 'wiki_update',
	'context' => array( 'post_id' => 500 ),
);
$denied                   = Intelligence_Wiki_Action_Handlers::can_resolve_wiki_edit( $payload, 'accepted', 0 );
intel_assert( is_wp_error( $denied ), 'no cap → WP_Error' );
intel_assert( 'intelligence_forbidden' === $denied->get_error_code(), 'error code = forbidden' );

$GLOBALS['__current_cap']['edit_post:500'] = true;
$allowed                                   = Intelligence_Wiki_Action_Handlers::can_resolve_wiki_edit( $payload, 'accepted', 0 );
intel_assert( true === $allowed, 'edit_post granted → true' );

// =====================================================================
echo "\n[12] can_resolve_wiki_edit — wiki_delete requires delete_post, not edit_post\n";
$GLOBALS['__current_cap'] = array( 'edit_post:600' => true );  // edit only
$payload                  = array(
	'kind'    => 'wiki_delete',
	'context' => array( 'post_id' => 600 ),
);
$denied                   = Intelligence_Wiki_Action_Handlers::can_resolve_wiki_edit( $payload, 'accepted', 0 );
intel_assert( is_wp_error( $denied ), 'edit_post alone does NOT authorize wiki_delete' );

$GLOBALS['__current_cap']['delete_post:600'] = true;
$allowed                                     = Intelligence_Wiki_Action_Handlers::can_resolve_wiki_edit( $payload, 'accepted', 0 );
intel_assert( true === $allowed, 'delete_post authorizes wiki_delete' );

// =====================================================================
echo "\n[13] missing context.post_id in payload → structured WP_Error\n";
$missing = Intelligence_Wiki_Action_Handlers::can_resolve_wiki_edit(
	array( 'kind' => 'wiki_update', 'context' => array() ),
	'accepted',
	0
);
intel_assert( is_wp_error( $missing ), 'returns WP_Error' );
intel_assert( 'intelligence_invalid_pending_action' === $missing->get_error_code(), 'code = invalid_pending_action' );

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
