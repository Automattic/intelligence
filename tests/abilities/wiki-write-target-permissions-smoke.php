<?php
/**
 * Smoke test: wiki write abilities check per-article capabilities.
 *
 *   php tests/abilities/wiki-write-target-permissions-smoke.php
 *
 * The type-level capability (`edit_pages` / `delete_pages`) is not enough:
 * the registered permission callbacks, chat tool calls, and pending-action
 * resolution must also check `edit_post` / `delete_post` on the target and
 * destination parent, and `publish_pages` for public or private statuses.
 * Internal callers that run `execute()` directly are unaffected.
 *
 * Refs BET-175.
 *
 * @package Intelligence\Tests
 */

// ---------- WP stubs ----------
define( 'ABSPATH', __DIR__ . '/' );

function __( $t, $d = '' ) { return $t; }
function add_filter( ...$a ) { return true; }
function add_action( ...$a ) { return true; }
function apply_filters( $h, $v, ...$rest ) { return $v; }
function do_action( ...$a ) {}
function doing_action( $h ) { return false; }
function did_action( $h ) { return 0; }
function get_current_user_id() { return 5; }
function sanitize_key( $s ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $s ) ); }
function sanitize_title( $s ) { return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $s ) ), '-' ); }
function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
function wp_strip_all_tags( $t ) { return strip_tags( (string) $t ); }
function is_wp_error( $v ) { return $v instanceof WP_Error; }
function get_option( $k, $d = false ) { return $d; }
function get_post_stati( $a = array() ) { return array_fill_keys( array( 'publish', 'future', 'draft', 'pending', 'private', 'trash', 'auto-draft' ), 1 ); }
class WP_Error {
	public function __construct( public $c = '', public $m = '', public $d = null ) {}
	public function get_error_message() { return $this->m; }
	public function get_error_code() { return $this->c; }
}
class WP_Post {
	public $ID;
	public $post_type   = 'wiki';
	public $post_name   = '';
	public $post_status = 'publish';
	public $post_parent = 0;
}

/**
 * Capability model: user 5 may edit pages and only the posts in
 * `__editable`; `publish_pages` and `delete_post` are toggled per scenario.
 */
function wtp_can( int $user_id, string $cap, ...$args ): bool {
	if ( 5 !== $user_id ) {
		return false;
	}
	$post_id = (int) ( $args[0] ?? 0 );
	switch ( $cap ) {
		case 'edit_pages':
		case 'delete_pages':
			return true;
		case 'publish_pages':
			return ! empty( $GLOBALS['__publish'] );
		case 'edit_post':
			return in_array( $post_id, $GLOBALS['__editable'], true );
		case 'delete_post':
			return in_array( $post_id, $GLOBALS['__deletable'], true );
	}
	return false;
}
function current_user_can( $cap, ...$args ) { return wtp_can( 5, (string) $cap, ...$args ); }
function user_can( $user, $cap, ...$args ) { return wtp_can( (int) $user, (string) $cap, ...$args ); }

$GLOBALS['__posts'] = array();
function wtp_post( int $id, string $slug, int $parent = 0 ): void {
	$p                         = new WP_Post();
	$p->ID                     = $id;
	$p->post_name              = $slug;
	$p->post_parent            = $parent;
	$GLOBALS['__posts'][ $id ] = $p;
}
function get_post( $id ) { return $GLOBALS['__posts'][ (int) $id ] ?? null; }
function get_posts( $args ) {
	$out = array();
	foreach ( $GLOBALS['__posts'] as $p ) {
		if ( isset( $args['name'] ) && $p->post_name !== $args['name'] ) { continue; }
		if ( array_key_exists( 'post_parent', $args ) && $p->post_parent !== (int) $args['post_parent'] ) { continue; }
		$out[] = 'ids' === ( $args['fields'] ?? '' ) ? $p->ID : $p;
	}
	return $out;
}

class Intelligence_Ability_Invoker {
	public static function register_internal_callback( ...$a ) {}
}

$src = dirname( __DIR__, 2 );
require_once $src . '/inc/class-intelligence-capabilities.php';
require_once $src . '/inc/abilities/wiki/class-wiki-helpers.php';
require_once $src . '/inc/abilities/wiki/class-wiki-ability-base.php';
require_once $src . '/inc/wiki/class-intelligence-wiki-upsert-schema.php';
foreach ( array( 'update', 'move', 'move-batch', 'delete', 'append', 'patch', 'replace-section', 'create', 'observe', 'upsert' ) as $verb ) {
	require_once $src . "/inc/abilities/wiki/class-wiki-{$verb}-ability.php";
}
require_once $src . '/inc/abilities/wiki/class-wiki-action-handlers.php';

function wtp_assert( bool $cond, string $msg ): void {
	echo ( $cond ? '  [PASS] ' : '  [FAIL] ' ) . $msg . "\n";
	if ( ! $cond ) {
		exit( 1 );
	}
}

/**
 * Run an ability's registered permission callback.
 */
function wtp_allowed( string $class, array $input ): bool {
	$method = new ReflectionMethod( 'Intelligence_Wiki_Ability_Base', 'build_permission_callback' );
	$config   = ( new ReflectionMethod( $class, 'config' ) )->invoke( null );
	$callback = $method->invoke( null, $config );
	return true === $callback( $input );
}

// Wiki: /team (10) owned by the user, /secret (20) and /secret/plan (21) not.
wtp_post( 10, 'team' );
wtp_post( 11, 'notes', 10 );
wtp_post( 20, 'secret' );
wtp_post( 21, 'plan', 20 );
$GLOBALS['__editable']  = array( 10, 11 );
$GLOBALS['__deletable'] = array( 11 );
$GLOBALS['__publish']   = false;

echo "wiki-write-target-permissions-smoke\n";

echo "\n[1] target article requires edit_post / delete_post\n";
wtp_assert( wtp_allowed( 'Intelligence_Wiki_Update_Ability', array( 'slug' => 'team/notes', 'content' => 'x' ) ), 'update of an editable article is allowed' );
wtp_assert( ! wtp_allowed( 'Intelligence_Wiki_Update_Ability', array( 'slug' => '21', 'content' => 'x' ) ), 'update of a non-editable article by ID is denied' );
wtp_assert( ! wtp_allowed( 'Intelligence_Wiki_Update_Ability', array( 'slug' => 'secret/plan', 'content' => 'x' ) ), 'update of a non-editable article by path is denied' );
foreach ( array( 'Append', 'Patch', 'Replace_Section', 'Move' ) as $verb ) {
	wtp_assert( ! wtp_allowed( "Intelligence_Wiki_{$verb}_Ability", array( 'slug' => '21' ) ), "{$verb} of a non-editable article is denied" );
	wtp_assert( wtp_allowed( "Intelligence_Wiki_{$verb}_Ability", array( 'slug' => '11' ) ), "{$verb} of an editable article is allowed" );
}
wtp_assert( wtp_allowed( 'Intelligence_Wiki_Delete_Ability', array( 'slug' => '11' ) ), 'delete of a deletable article is allowed' );
wtp_assert( ! wtp_allowed( 'Intelligence_Wiki_Delete_Ability', array( 'slug' => '10' ) ), 'delete without delete_post is denied' );
wtp_assert( ! wtp_allowed( 'Intelligence_Wiki_Upsert_Ability', array( 'slug' => '21', 'title' => 't', 'content' => 'c', 'status' => 'draft' ) ), 'upsert targeting a non-editable article is denied' );
wtp_assert( wtp_allowed( 'Intelligence_Wiki_Update_Ability', array( 'slug' => 'team/missing', 'content' => 'x' ) ), 'unresolved targets are left to execute() to report' );

echo "\n[2] destination parent requires edit_post\n";
wtp_assert( ! wtp_allowed( 'Intelligence_Wiki_Move_Ability', array( 'slug' => '11', 'parent' => 'secret' ) ), 'move under a non-editable parent is denied' );
wtp_assert( wtp_allowed( 'Intelligence_Wiki_Move_Ability', array( 'slug' => '11', 'parent' => '10' ) ), 'move under an editable parent is allowed' );
wtp_assert( ! wtp_allowed( 'Intelligence_Wiki_Update_Ability', array( 'slug' => '11', 'parent' => '20' ) ), 'update reparenting under a non-editable parent is denied' );
wtp_assert( ! wtp_allowed( 'Intelligence_Wiki_Create_Ability', array( 'title' => 'x', 'content' => 'y', 'parent' => 'secret', 'status' => 'draft' ) ), 'create under a non-editable parent is denied' );
wtp_assert(
	! wtp_allowed( 'Intelligence_Wiki_Move_Batch_Ability', array( 'moves' => array( array( 'slug' => '11', 'parent' => '10' ), array( 'slug' => '11', 'parent' => '20' ) ) ) ),
	'move-batch with one non-editable parent is denied'
);
wtp_assert(
	! wtp_allowed( 'Intelligence_Wiki_Move_Batch_Ability', array( 'moves' => array( array( 'slug' => '21', 'parent' => '10' ) ) ) ),
	'move-batch with a non-editable target is denied'
);
wtp_assert(
	wtp_allowed( 'Intelligence_Wiki_Move_Batch_Ability', array( 'moves' => array( array( 'slug' => '11', 'parent' => '10' ) ) ) ),
	'move-batch inside editable articles is allowed'
);

echo "\n[3] publish and private statuses require publish_pages\n";
wtp_assert( ! wtp_allowed( 'Intelligence_Wiki_Update_Ability', array( 'slug' => '11', 'status' => 'publish' ) ), 'update to publish without publish_pages is denied' );
wtp_assert( ! wtp_allowed( 'Intelligence_Wiki_Update_Ability', array( 'slug' => '11', 'status' => 'private' ) ), 'update to private without publish_pages is denied' );
wtp_assert( wtp_allowed( 'Intelligence_Wiki_Update_Ability', array( 'slug' => '11', 'status' => 'draft' ) ), 'update to draft is allowed' );
wtp_assert( ! wtp_allowed( 'Intelligence_Wiki_Create_Ability', array( 'title' => 'x', 'content' => 'y' ) ), 'create with the publish default is denied without publish_pages' );
wtp_assert( wtp_allowed( 'Intelligence_Wiki_Create_Ability', array( 'title' => 'x', 'content' => 'y', 'status' => 'draft' ) ), 'create as draft is allowed' );
wtp_assert( ! wtp_allowed( 'Intelligence_Wiki_Observe_Ability', array( 'title' => 'x', 'content' => 'y' ) ), 'observe with the publish default is denied without publish_pages' );
$GLOBALS['__publish'] = true;
wtp_assert( wtp_allowed( 'Intelligence_Wiki_Update_Ability', array( 'slug' => '11', 'status' => 'publish' ) ), 'update to publish with publish_pages is allowed' );
wtp_assert( wtp_allowed( 'Intelligence_Wiki_Create_Ability', array( 'title' => 'x', 'content' => 'y', 'parent' => 'team' ) ), 'create under an editable parent with publish_pages is allowed' );
$GLOBALS['__publish'] = false;

echo "\n[4] chat tool calls apply the same checks\n";
$r = Intelligence_Wiki_Update_Ability::handle_tool_call( array( 'slug' => '21', 'content' => 'x' ) );
wtp_assert( empty( $r['success'] ) && 'intelligence_forbidden' === ( $r['data']['error_code'] ?? '' ), 'tool call against a non-editable article is denied' );
$r = Intelligence_Wiki_Delete_Ability::handle_tool_call( array( 'slug' => '10' ) );
wtp_assert( empty( $r['success'] ) && 'intelligence_forbidden' === ( $r['data']['error_code'] ?? '' ), 'tool delete without delete_post is denied' );

echo "\n[5] pending-action resolution re-checks the replayed input\n";
$payload = array(
	'kind'        => 'wiki_move',
	'context'     => array( 'post_id' => 11 ),
	'apply_input' => array( 'slug' => '11', 'parent' => '20' ),
);
wtp_assert( true !== Intelligence_Wiki_Action_Handlers::can_resolve_wiki_edit( $payload, 'accepted', 5 ), 'accepting a move under a non-editable parent is denied' );
wtp_assert( true === Intelligence_Wiki_Action_Handlers::can_resolve_wiki_edit( $payload, 'rejected', 5 ), 'rejecting it is still allowed' );
$payload['apply_input']['parent'] = '10';
wtp_assert( true === Intelligence_Wiki_Action_Handlers::can_resolve_wiki_edit( $payload, 'accepted', 5 ), 'accepting a move under an editable parent is allowed' );
$payload = array(
	'kind'        => 'wiki_update',
	'context'     => array( 'post_id' => 11 ),
	'apply_input' => array( 'slug' => '11', 'status' => 'publish' ),
);
wtp_assert( true !== Intelligence_Wiki_Action_Handlers::can_resolve_wiki_edit( $payload, 'accepted', 5 ), 'accepting a publish without publish_pages is denied' );

echo "\nAll wiki-write-target-permissions checks passed.\n";
