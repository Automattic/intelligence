<?php
/**
 * Smoke tests: wiki abilities reject unknown input keys.
 *
 * Regression case: `intelligence/wiki-create` was called with
 * `{"title":"X","parent_id":165,...}`. The real key is `parent`, so the
 * article landed at the wiki root. This harness asserts:
 *   - every wiki write ability registers `additionalProperties: false`
 *     (so `WP_Ability::validate_input()` rejects unknown keys on
 *     REST/MCP), while keeping taxonomy keys merged into `properties`
 *   - `Intelligence_Ability_Invoker::invoke_internal()` (which skips
 *     WP_Ability validation) rejects unknown keys with an invalid-input
 *     error naming the key, and writes nothing
 *   - valid input, including `parent`, is not rejected by the guard
 *
 *   php tests/wiki/write-ability-unknown-keys-smoke.php
 *
 * Pure PHP, no PHPUnit, no WP boot.
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

// ---------------------------------------------------------------------
// WP stubs.
// ---------------------------------------------------------------------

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
		public function get_error_data( $code = '' ) { return null; }
	}
}
if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public int $ID = 0;
		public string $post_type = 'wiki';
		public string $post_title = '';
		public string $post_name = '';
		public string $post_status = 'publish';
		public int $post_parent = 0;
		public string $post_content = '';
		public string $post_modified = '2026-01-01 00:00:00';
	}
}

$GLOBALS['__posts']        = array();
$GLOBALS['__writes']       = 0;
$GLOBALS['__registered']   = array();
$GLOBALS['__next_post_id'] = 500;

function is_wp_error( $v ) { return $v instanceof WP_Error; }
function __( $text, $domain = '' ) { return $text; }
function doing_action( $hook = null ) { return 'wp_abilities_api_init' === $hook; }
function did_action( $hook ) { return 0; }
function add_action( ...$args ) { return true; }
function add_filter( ...$args ) { return true; }
function apply_filters( $hook, $value, ...$args ) { return $value; }
function current_user_can( $cap ) { return true; }
function sanitize_title( $s ) { return strtolower( trim( preg_replace( '/[^a-z0-9]+/i', '-', (string) $s ), '-' ) ); }
function esc_url_raw( $url ) { return (string) $url; }
function wp_strip_all_tags( $s ) { return strip_tags( (string) $s ); }
function wp_get_ability( $slug ) {
	// Any delegated write (e.g. datamachine/upsert-post) counts as a write.
	$GLOBALS['__writes']++;
	return null;
}
function wp_register_ability( string $name, array $args ) {
	$GLOBALS['__registered'][ $name ] = $args;
	return true;
}
function get_post( $id ) { return $GLOBALS['__posts'][ (int) $id ] ?? null; }
function get_posts( $args ) { return array(); }
function wp_insert_post( $data, $wp_error = false ) {
	$GLOBALS['__writes']++;
	$p               = new WP_Post();
	$p->ID           = $GLOBALS['__next_post_id']++;
	$p->post_title   = (string) ( $data['post_title'] ?? '' );
	$p->post_name    = sanitize_title( $p->post_title );
	$p->post_content = (string) ( $data['post_content'] ?? '' );
	$p->post_parent  = (int) ( $data['post_parent'] ?? 0 );
	$GLOBALS['__posts'][ $p->ID ] = $p;
	return $p->ID;
}
function wp_update_post( $data, $wp_error = false ) {
	$GLOBALS['__writes']++;
	$id = (int) ( $data['ID'] ?? 0 );
	if ( ! isset( $GLOBALS['__posts'][ $id ] ) ) {
		return $wp_error ? new WP_Error( 'not_found', "No post {$id}" ) : 0;
	}
	foreach ( array( 'post_title', 'post_content' ) as $field ) {
		if ( array_key_exists( $field, $data ) ) {
			$GLOBALS['__posts'][ $id ]->$field = (string) $data[ $field ];
		}
	}
	if ( array_key_exists( 'post_parent', $data ) ) {
		$GLOBALS['__posts'][ $id ]->post_parent = (int) $data['post_parent'];
	}
	return $id;
}

class Intelligence_Capabilities {
	public static function read_capability(): string { return 'read'; }
}

class Intelligence_Runtime_Capabilities {
	public static function has_data_machine(): bool { return true; }
}

// Minimal helper stand-in. term_properties mirrors the real shape so the
// registered schema carries the taxonomy keys merged by the base class.
class Intelligence_Wiki_Helpers {
	public const CLAIM_KINDS  = array( 'other' );
	public const SOURCE_RANKS = array( 'canonical', 'primary', 'secondary' );
	public const VISIBILITIES = array( 'public', 'internal', 'sensitive' );

	public static function term_properties( bool $write = false ): array {
		$properties = array( 'terms' => array( 'type' => 'object' ) );
		if ( $write ) {
			$properties['terms_mode']           = array( 'type' => 'string', 'enum' => array( 'replace', 'merge' ) );
			$properties['create_missing_terms'] = array( 'type' => 'boolean', 'default' => false );
		}
		return $properties;
	}
	public static function normalize_terms( $raw, bool $assign = false, bool $create = false ) { return is_array( $raw ) ? $raw : array(); }
	public static function apply_terms( int $post_id, array $terms, string $mode ) { return true; }
	public static function terms_error( $error ): array { return array( 'success' => false, 'message' => $error->get_error_message() ); }
	public static function resolve_create_status( array $input ): string { return (string) ( $input['status'] ?? 'publish' ); }
	public static function sanitize_write_status( $status ) { return is_string( $status ) ? $status : null; }
	public static function resolve_write_parent( string $ref ) {
		$id = (int) $ref;
		return isset( $GLOBALS['__posts'][ $id ] ) ? $id : new WP_Error( 'not_found', "Parent not found: {$ref}" );
	}
	public static function resolve_article_id( string $identifier ) {
		$id = (int) $identifier;
		return isset( $GLOBALS['__posts'][ $id ] ) ? $id : new WP_Error( 'not_found', "Wiki article not found: {$identifier}" );
	}
	public static function format_article( $post ): array {
		return array(
			'id'     => $post->ID,
			'title'  => $post->post_title,
			'slug'   => $post->post_name,
			'parent' => $post->post_parent,
		);
	}
}

$root = dirname( __DIR__, 2 );
require_once $root . '/inc/ability/class-intelligence-ability-invoker.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-upsert-schema.php';
require_once $root . '/inc/abilities/wiki/class-wiki-ability-base.php';

$abilities = array(
	'create'          => 'Intelligence_Wiki_Create_Ability',
	'update'          => 'Intelligence_Wiki_Update_Ability',
	'upsert'          => 'Intelligence_Wiki_Upsert_Ability',
	'append'          => 'Intelligence_Wiki_Append_Ability',
	'move'            => 'Intelligence_Wiki_Move_Ability',
	'move-batch'      => 'Intelligence_Wiki_Move_Batch_Ability',
	'patch'           => 'Intelligence_Wiki_Patch_Ability',
	'replace-section' => 'Intelligence_Wiki_Replace_Section_Ability',
	'delete'          => 'Intelligence_Wiki_Delete_Ability',
	'observe'         => 'Intelligence_Wiki_Observe_Ability',
);
$read_abilities = array(
	'tree'                   => 'Intelligence_Wiki_Tree_Ability',
	'read'                   => 'Intelligence_Wiki_Read_Ability',
	'list'                   => 'Intelligence_Wiki_List_Ability',
	'search'                 => 'Intelligence_Wiki_Search_Ability',
	'chronology'             => 'Intelligence_Wiki_Chronology_Ability',
	'timeline'               => 'Intelligence_Wiki_Timeline_Ability',
	'brain-list'             => 'Intelligence_Wiki_Brain_List_Ability',
	'brain-retrieve'         => 'Intelligence_Wiki_Brain_Retrieve_Ability',
	'brain-recent-signals'   => 'Intelligence_Wiki_Brain_Recent_Signals_Ability',
	'graph-search-entities'  => 'Intelligence_Wiki_Graph_Search_Entities_Ability',
	'graph-related-entities' => 'Intelligence_Wiki_Graph_Related_Entities_Ability',
);
foreach ( $read_abilities as $file => $class ) {
	require_once $root . "/inc/abilities/wiki/class-wiki-{$file}-ability.php";
	$class::register();
}
foreach ( $abilities as $file => $class ) {
	require_once $root . "/inc/abilities/wiki/class-wiki-{$file}-ability.php";
	$class::register();
}

function intel_assert( bool $cond, string $message ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

function seed_post( int $id, string $content = 'body', string $title = 'Seed' ): int {
	$p               = new WP_Post();
	$p->ID           = $id;
	$p->post_title   = $title;
	$p->post_name    = sanitize_title( $title );
	$p->post_content = $content;
	$GLOBALS['__posts'][ $id ] = $p;
	return $id;
}

/**
 * Assert an internal invocation is rejected naming $key without any write.
 */
function assert_rejects_unknown_key( string $slug, array $input, string $key ): void {
	$writes_before = $GLOBALS['__writes'];
	$posts_before  = count( $GLOBALS['__posts'] );
	$env           = Intelligence_Ability_Invoker::invoke_internal( $slug, $input );

	intel_assert( false === $env['ok'], "{$slug}: ok=false" );
	intel_assert( Intelligence_Ability_Invoker::REASON_INVALID_INPUT === $env['reason'], "{$slug}: reason=invalid_input" );
	intel_assert( str_contains( $env['error'], $key ), "{$slug}: error names `{$key}` ({$env['error']})" );
	intel_assert( is_array( $env['result'] ) && 'intelligence_invalid_input' === ( $env['result']['error_code'] ?? '' ), "{$slug}: result carries invalid-input error_code" );
	intel_assert( false === $env['result']['success'] && 'rejected' === $env['result']['outcome'], "{$slug}: result is a rejected mutation" );
	intel_assert( in_array( $key, $env['result']['invalid_keys'], true ), "{$slug}: invalid_keys lists `{$key}`" );
	intel_assert( $writes_before === $GLOBALS['__writes'], "{$slug}: no write attempted" );
	intel_assert( $posts_before === count( $GLOBALS['__posts'] ), "{$slug}: no post created" );
}

echo "=== wiki write-ability-unknown-keys-smoke ===\n";

// -----------------------------------------------------------------
echo "\n[1] registered schemas are closed and keep declared keys\n";
foreach ( $abilities as $file => $class ) {
	$name = $class::NAME;
	intel_assert( isset( $GLOBALS['__registered'][ $name ] ), "{$name}: registered" );
	$schema = $GLOBALS['__registered'][ $name ]['input_schema'];
	intel_assert( false === ( $schema['additionalProperties'] ?? null ), "{$name}: additionalProperties === false" );
	intel_assert( $schema === $class::input_schema(), "{$name}: invoker guard uses the registered schema" );
	foreach ( (array) ( $schema['required'] ?? array() ) as $required ) {
		intel_assert( isset( $schema['properties'][ $required ] ), "{$name}: required `{$required}` is a declared property" );
	}
}
foreach ( array( 'create', 'update', 'upsert' ) as $file ) {
	$props = $GLOBALS['__registered'][ $abilities[ $file ]::NAME ]['input_schema']['properties'];
	foreach ( array( 'terms', 'terms_mode', 'create_missing_terms' ) as $key ) {
		intel_assert( isset( $props[ $key ] ), "{$file}: taxonomy key `{$key}` still declared" );
	}
}
foreach ( array( 'create', 'upsert', 'observe' ) as $file ) {
	$props = $GLOBALS['__registered'][ $abilities[ $file ]::NAME ]['input_schema']['properties'];
	intel_assert( isset( $props['agent_slug'] ), "{$file}: agent_slug (read by resolve_create_status) declared" );
}
foreach ( array( 'update', 'append', 'move', 'patch', 'replace-section', 'delete' ) as $file ) {
	$props = $GLOBALS['__registered'][ $abilities[ $file ]::NAME ]['input_schema']['properties'];
	intel_assert( isset( $props['preview'] ), "{$file}: preview declared" );
}
$batch_items = $GLOBALS['__registered']['intelligence/wiki-move-batch']['input_schema']['properties']['moves']['items'];
intel_assert( false === ( $batch_items['additionalProperties'] ?? null ), 'move-batch: moves[] items are closed too' );

// -----------------------------------------------------------------
echo "\n[2] wiki-create with parent_id is rejected, names parent_id, creates nothing\n";
seed_post( 165, 'parent body', 'Parent' );
assert_rejects_unknown_key(
	'intelligence/wiki-create',
	array( 'title' => 'X', 'parent_id' => 165, 'content' => 'Body' ),
	'parent_id'
);
$env = Intelligence_Ability_Invoker::invoke_internal( 'intelligence/wiki-create', array( 'title' => 'X', 'parent_id' => 165, 'content' => 'Body' ) );
intel_assert( str_contains( $env['error'], 'did you mean "parent"' ), 'create: hint suggests `parent`' );
intel_assert( str_contains( $env['error'], 'parent_id is not a valid property of Object.' ), 'create: core-style wording included' );

// -----------------------------------------------------------------
echo "\n[3] update / upsert / append reject unknown keys without writing\n";
seed_post( 200, 'existing body', 'Existing' );
assert_rejects_unknown_key( 'intelligence/wiki-update', array( 'slug' => '200', 'content' => 'new', 'parent_id' => 165 ), 'parent_id' );
intel_assert( 'existing body' === $GLOBALS['__posts'][200]->post_content, 'update: content untouched' );
assert_rejects_unknown_key( 'intelligence/wiki-upsert', array( 'title' => 'Y', 'content' => 'Body', 'parent_slug' => 'parent' ), 'parent_slug' );
assert_rejects_unknown_key( 'intelligence/wiki-append', array( 'slug' => '200', 'content' => 'more', 'body' => 'more' ), 'body' );
intel_assert( 'existing body' === $GLOBALS['__posts'][200]->post_content, 'append: content untouched' );
assert_rejects_unknown_key( 'intelligence/wiki-move', array( 'slug' => '200', 'parent_id' => 165 ), 'parent_id' );
intel_assert( 0 === $GLOBALS['__posts'][200]->post_parent, 'move: parent untouched' );

// Multiple unknown keys are all named.
$env = Intelligence_Ability_Invoker::invoke_internal( 'intelligence/wiki-create', array( 'title' => 'X', 'content' => 'B', 'foo' => 1, 'bar' => 2 ) );
intel_assert( str_contains( $env['error'], 'foo' ) && str_contains( $env['error'], 'bar' ), 'create: every unknown key named' );

// -----------------------------------------------------------------
echo "\n[4] valid input (including `parent`) passes the guard\n";
$writes_before = $GLOBALS['__writes'];
$env           = Intelligence_Ability_Invoker::invoke_internal(
	'intelligence/wiki-create',
	array(
		'title'                => 'X',
		'parent'               => '165',
		'content'              => 'Body',
		'status'               => 'publish',
		'terms'                => array( 'category' => array( 'news' ) ),
		'create_missing_terms' => true,
	)
);
intel_assert( true === $env['ok'], 'create: ok=true' );
intel_assert( ! empty( $env['result']['success'] ), 'create: success=true' );
$created_id = (int) ( $env['result']['article']['id'] ?? 0 );
intel_assert( $created_id > 0 && 165 === $GLOBALS['__posts'][ $created_id ]->post_parent, 'create: article landed under post 165' );
intel_assert( $writes_before + 1 === $GLOBALS['__writes'], 'create: exactly one write' );

$env = Intelligence_Ability_Invoker::invoke_internal( 'intelligence/wiki-update', array( 'slug' => '200', 'content' => 'rewritten', 'parent' => '165', 'terms_mode' => 'merge' ) );
intel_assert( true === $env['ok'] && ! empty( $env['result']['success'] ), 'update: valid input succeeds' );
intel_assert( 165 === $GLOBALS['__posts'][200]->post_parent, 'update: parent applied' );

$env = Intelligence_Ability_Invoker::invoke_internal( 'intelligence/wiki-append', array( 'slug' => '200', 'content' => 'tail', 'separator' => "\n" ) );
intel_assert( true === $env['ok'] && ! empty( $env['result']['success'] ), 'append: valid input succeeds' );
intel_assert( "rewritten\ntail" === $GLOBALS['__posts'][200]->post_content, 'append: content appended' );

$upsert_schema = Intelligence_Wiki_Upsert_Ability::input_schema();
$upsert_input  = array(
	'title'             => 'Y',
	'content'           => 'Body',
	'parent'            => 'parent',
	'slug'              => 'y',
	'status'            => 'draft',
	'agent_slug'        => 'brain',
	'source_url'        => 'https://example.com',
	'original_date_gmt' => '2026-01-01 00:00:00',
	'provenance'        => array(),
	'freshness'         => array(),
	'generated_page'    => array(),
	'quality_gates'     => false,
	'terms'             => array(),
	'terms_mode'        => 'merge',
	'create_missing_terms' => false,
);
intel_assert( array() === Intelligence_Ability_Invoker::unknown_input_keys( $upsert_schema, $upsert_input ), 'upsert: every read key is declared' );
$env = Intelligence_Ability_Invoker::invoke_internal( 'intelligence/wiki-upsert', array( 'title' => 'Y', 'content' => 'Body', 'parent' => 'parent' ) );
intel_assert( Intelligence_Ability_Invoker::REASON_INVALID_INPUT !== $env['reason'], 'upsert: valid input reaches execute()' );

// -----------------------------------------------------------------
echo "\n[4b] read/search abilities: closed schemas declare every runtime key\n";
foreach ( $read_abilities as $file => $class ) {
	$name = $class::NAME;
	intel_assert( isset( $GLOBALS['__registered'][ $name ] ), "{$name}: registered" );
	$schema = $GLOBALS['__registered'][ $name ]['input_schema'];
	intel_assert( false === ( $schema['additionalProperties'] ?? null ), "{$name}: additionalProperties === false" );
	intel_assert( $schema === $class::input_schema(), "{$name}: invoker guard uses the registered schema" );
	foreach ( (array) ( $schema['required'] ?? array() ) as $required ) {
		intel_assert( isset( $schema['properties'][ $required ] ), "{$name}: required `{$required}` is a declared property" );
	}
}
// Abilities that resolve a scoped wiki-brain root read agent_id/agent_slug.
foreach ( array( 'tree', 'read', 'list', 'search', 'brain-retrieve', 'brain-recent-signals', 'graph-search-entities', 'graph-related-entities' ) as $file ) {
	$props = $GLOBALS['__registered'][ $read_abilities[ $file ]::NAME ]['input_schema']['properties'];
	intel_assert( isset( $props['agent_id'], $props['agent_slug'] ), "{$file}: agent_id + agent_slug (scoped root) declared" );
}
foreach ( array( 'list', 'search', 'chronology' ) as $file ) {
	$props = $GLOBALS['__registered'][ $read_abilities[ $file ]::NAME ]['input_schema']['properties'];
	intel_assert( isset( $props['terms'] ), "{$file}: taxonomy `terms` still declared" );
}
intel_assert( isset( $GLOBALS['__registered']['intelligence/wiki-brain-recent-signals']['input_schema']['properties']['topic'] ), 'brain-recent-signals: `topic` alias declared' );
// The real local read delegation input stays valid.
intel_assert( array() === Intelligence_Ability_Invoker::unknown_input_keys( Intelligence_Wiki_Read_Ability::input_schema(), array( 'slug' => 'a/b', 'status' => 'any' ) ), 'read: read-local delegation input is declared' );
$env = Intelligence_Ability_Invoker::invoke_internal( 'intelligence/wiki-read', array( 'slug' => 'a', 'post_id' => 5 ) );
intel_assert( Intelligence_Ability_Invoker::REASON_INVALID_INPUT === $env['reason'] && str_contains( $env['error'], 'post_id' ), 'read: unknown key rejected and named' );

// -----------------------------------------------------------------
echo "\n[5] open schemas and unregistered schemas are not guarded\n";
intel_assert( array() === Intelligence_Ability_Invoker::unknown_input_keys( array( 'type' => 'object', 'properties' => array() ), array( 'x' => 1 ) ), 'open schema: no unknown keys reported' );
Intelligence_Ability_Invoker::register_internal_callback( 'test/open', static fn( array $input ): array => array( 'success' => true, 'input' => $input ) );
$env = Intelligence_Ability_Invoker::invoke_internal( 'test/open', array( 'anything' => 1 ) );
intel_assert( true === $env['ok'], 'callback without schema still runs' );

echo "\n=== write-ability-unknown-keys-smoke: ALL PASS ===\n";
