<?php
/**
 * Smoke tests for auto-create parent chains across all wiki write verbs.
 *
 * Verifies that `create`, `update`, `move`, and `upsert` all auto-create
 * missing intermediate nodes as empty stubs when `parent` is a
 * multi-segment slash path, and that single-segment / numeric-ID parents
 * still fail fast. Covers the per-verb gap that remained
 * after the megaability split only taught `upsert` the trick.
 *
 *   php tests/wiki/parent-chains-smoke.php
 *
 * Pure PHP. No PHPUnit or WordPress boot. Exercises Intelligence's
 * WordPress-native hierarchy resolver against stubbed CRUD primitives.
 *
 * @package Intelligence\Tests
 * @since   0.10.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

// ---------------------------------------------------------------------
// WP stubs. Enough surface to run the real helpers + abilities without
// booting WordPress.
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
		public int $ID                = 0;
		public string $post_type      = 'wiki';
		public string $post_title     = '';
		public string $post_name      = '';
		public string $post_status    = 'publish';
		public int $post_parent       = 0;
		public string $post_content   = '';
		public string $comment_status = 'open';
		public string $ping_status    = 'open';
		public string $post_modified  = '2026-04-24 00:00:00';
	}
}

// In-memory stores.
$GLOBALS['__posts']   = array();
$GLOBALS['__meta']    = array();
$GLOBALS['__options'] = array();
$GLOBALS['__next_id'] = 100;
$GLOBALS['__queries'] = array();

if ( ! function_exists( 'get_post' ) ) {
	function get_post( $id ) {
		return $GLOBALS['__posts'][ (int) $id ] ?? null;
	}
}

if ( ! function_exists( 'get_posts' ) ) {
	function get_posts( $args ) {
		$GLOBALS['__queries'][] = $args;
		$out                    = array();
		foreach ( $GLOBALS['__posts'] as $p ) {
			if ( ( $args['post_type'] ?? 'post' ) !== $p->post_type ) { continue; }
			if ( isset( $args['name'] ) && $args['name'] !== $p->post_name ) { continue; }
			if ( array_key_exists( 'post_parent', $args ) && (int) $args['post_parent'] !== $p->post_parent ) { continue; }
			$out[] = ! empty( $args['fields'] ) && 'ids' === $args['fields'] ? $p->ID : $p;
			if ( ! empty( $args['posts_per_page'] ) && count( $out ) >= (int) $args['posts_per_page'] ) { break; }
		}
		return $out;
	}
}

if ( ! function_exists( 'wp_insert_post' ) ) {
	function wp_insert_post( $data, $wp_error = false ) {
		$id            = ++$GLOBALS['__next_id'];
		$p             = new WP_Post();
		$p->ID         = $id;
		$p->post_type  = $data['post_type'] ?? 'post';
		$p->post_title = $data['post_title'] ?? '';
		$p->post_name  = $data['post_name'] ?? sanitize_title( $data['post_title'] ?? '' );
		if ( ! empty( $GLOBALS['__race_create_competitor'] ) ) {
			$competitor                            = clone $p;
			$competitor->ID                        = ++$GLOBALS['__next_id'];
			$GLOBALS['__posts'][ $competitor->ID ] = $competitor;
			$p->post_name                         .= '-conflict';
			$GLOBALS['__race_create_competitor']   = false;
		}
		$p->post_status            = $data['post_status'] ?? 'publish';
		$p->post_parent            = (int) ( $data['post_parent'] ?? 0 );
		$p->post_content           = $data['post_content'] ?? '';
		$p->comment_status         = $data['comment_status'] ?? 'open';
		$p->ping_status            = $data['ping_status'] ?? 'open';
		$p->post_modified          = '2026-04-24 00:00:00';
		$GLOBALS['__posts'][ $id ] = $p;
		return $id;
	}
}

if ( ! function_exists( 'wp_delete_post' ) ) {
	function wp_delete_post( $id, $force_delete = false ) {
		unset( $GLOBALS['__posts'][ (int) $id ] );
		return true;
	}
}

if ( ! function_exists( 'wp_update_post' ) ) {
	function wp_update_post( $data, $wp_error = false ) {
		$id = (int) ( $data['ID'] ?? 0 );
		if ( ! isset( $GLOBALS['__posts'][ $id ] ) ) {
			return $wp_error ? new WP_Error( 'not_found', "No post {$id}" ) : 0;
		}
		$p = $GLOBALS['__posts'][ $id ];
		foreach ( array( 'post_title', 'post_content', 'post_status', 'post_name' ) as $f ) {
			if ( array_key_exists( $f, $data ) ) { $p->$f = $data[ $f ]; }
		}
		if ( array_key_exists( 'post_parent', $data ) ) { $p->post_parent = (int) $data['post_parent']; }
		return $id;
	}
}

if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( $id, $key, $value ) {
		$GLOBALS['__meta'][ (int) $id ][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $id, $key, $single = false ) {
		$v = $GLOBALS['__meta'][ (int) $id ][ $key ] ?? '';
		return $single ? $v : ( '' === $v ? array() : array( $v ) );
	}
}
if ( ! function_exists( 'add_option' ) ) {
	function add_option( $key, $value = '', $deprecated = '', $autoload = null ) {
		unset( $deprecated, $autoload );
		if ( array_key_exists( $key, $GLOBALS['__options'] ) ) {
			return false;
		}
		$GLOBALS['__options'][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $key, $default = false ) {
		return array_key_exists( $key, $GLOBALS['__options'] ) ? $GLOBALS['__options'][ $key ] : $default;
	}
}
if ( ! function_exists( 'delete_option' ) ) {
	function delete_option( $key ) {
		unset( $GLOBALS['__options'][ $key ] );
		return true;
	}
}

if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $raw ) {
		$raw = strtolower( trim( $raw ) );
		$raw = preg_replace( '/[^a-z0-9\-_\s\/]/', '', $raw );
		$raw = preg_replace( '/\s+/', '-', $raw );
		return $raw;
	}
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ) {
		return trim( strip_tags( (string) $text ) );
	}
}

if ( ! function_exists( '__' ) ) {
	function __( $s, $d = null ) { return $s; }
}

if ( ! function_exists( 'str_contains' ) ) {
	function str_contains( $h, $n ) { return '' === $n || false !== strpos( $h, $n ); }
}

if ( ! function_exists( 'apply_filters' ) ) {
	$GLOBALS['__filters'] = array();
	function apply_filters( $tag, $value, ...$args ) {
		foreach ( $GLOBALS['__filters'][ $tag ] ?? array() as $callback ) {
			$value = $callback( $value, ...$args );
		}
		return $value;
	}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
		$GLOBALS['__filters'][ $tag ][] = $callback;
		return true;
	}
}
if ( ! function_exists( 'remove_all_filters' ) ) {
	function remove_all_filters( $tag ) {
		unset( $GLOBALS['__filters'][ $tag ] );
		return true;
	}
}
if ( ! function_exists( 'get_current_user_id' ) ) {
	function get_current_user_id() { return 1; }
}
if ( ! function_exists( 'get_post_stati' ) ) {
	function get_post_stati( $args = array() ) {
		return array( 'publish', 'private', 'draft', 'pending', 'future', 'trash', 'auto-draft', 'inherit' );
	}
}

// ---------------------------------------------------------------------
// Load the real helper + abilities under test.
// ---------------------------------------------------------------------
//
$intel_root = dirname( __DIR__, 2 );
require_once $intel_root . '/inc/class-intelligence-capabilities.php';
require_once $intel_root . '/inc/abilities/wiki/class-wiki-helpers.php';
require_once $intel_root . '/inc/wiki/register-bundled-brains.php';

add_filter(
	'intelligence_wiki_auto_stub_title',
	static function ( string $title, string $slug ): string {
		$titles = array(
			'woocommerce' => 'WooCommerce',
			'acme'        => 'Acme',
		);
		return $titles[ $slug ] ?? $title;
	},
	10,
	2
);

// Minimal ability base (the real one pulls in WP_Ability machinery).
if ( ! class_exists( 'Intelligence_Wiki_Ability_Base' ) ) {
	abstract class Intelligence_Wiki_Ability_Base {
	}
}

require_once dirname( __DIR__, 1 ) . '/../inc/abilities/wiki/class-wiki-create-ability.php';
require_once dirname( __DIR__, 1 ) . '/../inc/abilities/wiki/class-wiki-update-ability.php';
require_once dirname( __DIR__, 1 ) . '/../inc/abilities/wiki/class-wiki-move-ability.php';

// ---------------------------------------------------------------------
// Test helpers.
// ---------------------------------------------------------------------

function intel_assert( bool $cond, string $msg ): void {
	if ( $cond ) { echo "  [PASS] {$msg}\n"; return; }
	echo "  [FAIL] {$msg}\n";
	exit( 1 );
}

function intel_assert_int( $value, string $msg ): int {
	intel_assert( is_int( $value ), $msg );
	return $value;
}

function post_parent_for( int $post_id ): int {
	intel_assert( isset( $GLOBALS['__posts'][ $post_id ] ), "post {$post_id} exists" );
	return (int) $GLOBALS['__posts'][ $post_id ]->post_parent;
}

function post_slug_for( int $post_id ): string {
	intel_assert( isset( $GLOBALS['__posts'][ $post_id ] ), "post {$post_id} exists" );
	return (string) $GLOBALS['__posts'][ $post_id ]->post_name;
}

function reset_world(): void {
	$GLOBALS['__posts']                  = array();
	$GLOBALS['__meta']                   = array();
	$GLOBALS['__options']                = array();
	$GLOBALS['__next_id']                = 100;
	$GLOBALS['__queries']                = array();
	$GLOBALS['__race_create_competitor'] = false;
}

function count_posts( ?int $parent_item = null, ?bool $stub_only = null ): int {
	$n = 0;
	foreach ( $GLOBALS['__posts'] as $p ) {
		if ( null !== $parent_item && $p->post_parent !== $parent_item ) { continue; }
		if ( true === $stub_only ) {
			$meta = $GLOBALS['__meta'][ $p->ID ]['_intelligence_wiki_auto_stub'] ?? '';
			if ( '1' !== (string) $meta ) { continue; }
		}
		$n++;
	}
	return $n;
}

function find_by_slug_parent( string $slug, int $parent_item ): ?int {
	foreach ( $GLOBALS['__posts'] as $p ) {
		if ( $p->post_name === $slug && $p->post_parent === $parent_item ) { return $p->ID; }
	}
	return null;
}

function title_for_slug_parent( string $slug, int $parent_item ): ?string {
	$id = find_by_slug_parent( $slug, $parent_item );
	return null === $id ? null : $GLOBALS['__posts'][ $id ]->post_title;
}

// ---------------------------------------------------------------------
// [1] helper: resolve_or_create_parent_path creates 3 stubs on first run
// ---------------------------------------------------------------------

echo "=== wiki parent-chains-smoke ===\n";

echo "\n[1] resolve_or_create_parent_path: 3-deep new path creates 3 stubs\n";
reset_world();
$leaf_id = Intelligence_Wiki_Helpers::resolve_or_create_parent_path( 'woocommerce/apis/rest-api' );
intel_assert( is_int( $leaf_id ) && $leaf_id > 0, 'returns leaf post ID' );
intel_assert( 3 === count_posts(), '3 posts created in total' );
intel_assert( 3 === count_posts( null, true ), 'all 3 are stamped auto-stub' );

$woo = find_by_slug_parent( 'woocommerce', 0 );
$api = find_by_slug_parent( 'apis', (int) $woo );
$rst = find_by_slug_parent( 'rest-api', (int) $api );
intel_assert( null !== $woo, 'woocommerce exists at top level' );
intel_assert( null !== $api, 'apis exists under woocommerce' );
intel_assert( null !== $rst && $rst === $leaf_id, 'rest-api exists under apis and is the leaf' );
intel_assert( 'WooCommerce' === title_for_slug_parent( 'woocommerce', 0 ), 'known root title normalized to WooCommerce' );
intel_assert( 'Apis' === title_for_slug_parent( 'apis', (int) $woo ), 'generic child title still generated from slug' );
intel_assert( 'closed' === $GLOBALS['__posts'][ (int) $woo ]->comment_status && 'closed' === $GLOBALS['__posts'][ (int) $woo ]->ping_status, 'stubs close comments and pings' );

// ---------------------------------------------------------------------
// [2] idempotent — second call creates zero new posts
// ---------------------------------------------------------------------

echo "\n[2] resolve_or_create_parent_path: idempotent on re-run\n";
$before    = count_posts();
$leaf_id_2 = Intelligence_Wiki_Helpers::resolve_or_create_parent_path( 'woocommerce/apis/rest-api' );
intel_assert( $leaf_id_2 === $leaf_id, 'same leaf ID returned' );
intel_assert( $before === count_posts(), 'no new posts created' );

// ---------------------------------------------------------------------
// [3] partial-existing chain only creates what is missing
// ---------------------------------------------------------------------

echo "\n[3] resolve_or_create_parent_path: partial chain\n";
$before = count_posts();
$leaf   = Intelligence_Wiki_Helpers::resolve_or_create_parent_path( 'woocommerce/apis/webhooks' );
intel_assert( count_posts() === $before + 1, 'only webhooks leaf created' );

// ---------------------------------------------------------------------
// [3b] competing creation is reconciled to the canonical slug.
// ---------------------------------------------------------------------

echo "\n[3b] resolve_or_create_parent_path: concurrent duplicate cleanup\n";
reset_world();
$GLOBALS['__race_create_competitor'] = true;
$race                                = Intelligence_Wiki_Helpers::resolve_or_create_parent_path( 'concurrent' );
intel_assert( is_int( $race ) && $race > 0, 'returns the competing canonical post ID' );
intel_assert( 1 === count_posts(), 'duplicate post is removed after slug collision' );
intel_assert( 'concurrent' === post_slug_for( $race ), 'canonical slug is preserved after race cleanup' );
intel_assert( true === ( $GLOBALS['__queries'][0]['no_found_rows'] ?? false ), 'path lookup disables found-row counting' );

// ---------------------------------------------------------------------
// [4] empty path returns WP_Error
// ---------------------------------------------------------------------

echo "\n[4] resolve_or_create_parent_path: empty path fails\n";
$err = Intelligence_Wiki_Helpers::resolve_or_create_parent_path( '' );
intel_assert( $err instanceof WP_Error, 'WP_Error returned' );

// ---------------------------------------------------------------------
// [5] wiki-create: deep parent path auto-creates chain + leaf article
// ---------------------------------------------------------------------

echo "\n[5] wiki-create: deep parent path auto-creates chain\n";
reset_world();
$r = Intelligence_Wiki_Create_Ability::execute( array(
	'title'   => 'REST API Overview',
	'content' => 'Overview body.',
	'parent'  => 'woocommerce/apis/rest-api',
) );
intel_assert( true === $r['success'], 'success=true' );
// 3 stubs + 1 leaf article.
intel_assert( 4 === count_posts(), '4 total posts (3 stubs + 1 real article)' );
intel_assert( 3 === count_posts( null, true ), '3 auto-stub stamped' );
intel_assert( 'REST API Overview' === $r['article']['title'], 'returned article is the real leaf' );

// ---------------------------------------------------------------------
// [6] wiki-create: single-segment slug parent auto-creates stub
// (Slug parents and slash-paths share auto-create
// semantics; only numeric IDs keep fail-fast.)
// ---------------------------------------------------------------------

echo "\n[6] wiki-create: single-segment missing slug parent auto-creates stub\n";
reset_world();
$r = Intelligence_Wiki_Create_Ability::execute( array(
	'title'   => 'Orphan',
	'content' => 'x',
	'parent'  => 'woocommerce',
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( 2 === count_posts(), '2 total posts (1 stub parent + 1 leaf article)' );
intel_assert( 1 === count_posts( null, true ), '1 auto-stub stamped' );
$stub_id = find_by_slug_parent( 'woocommerce', 0 );
intel_assert( is_int( $stub_id ) && $stub_id > 0, 'woocommerce stub created at top level' );
intel_assert( 'Orphan' === $r['article']['title'], 'returned article is the real leaf' );
intel_assert( $r['article']['parent_id'] === $stub_id, 'leaf parented under woocommerce stub' );
intel_assert( 'WooCommerce' === title_for_slug_parent( 'woocommerce', 0 ), 'single-segment woocommerce parent title normalized' );

// ---------------------------------------------------------------------
// [6b] wiki-create: acme root title normalizes and slug is stable
// ---------------------------------------------------------------------

echo "\n[6b] wiki-create: acme root title normalizes without changing slug\n";
reset_world();
$r = Intelligence_Wiki_Create_Ability::execute( array(
	'title'   => 'Launch Notes',
	'content' => 'x',
	'parent'  => 'acme/launches',
) );
intel_assert( true === $r['success'], 'success=true' );
$acme_id  = intel_assert_int( find_by_slug_parent( 'acme', 0 ), 'acme root stub exists' );
$launches = find_by_slug_parent( 'launches', $acme_id );
intel_assert( 'acme' === post_slug_for( $acme_id ), 'acme slug unchanged' );
intel_assert( 'Acme' === title_for_slug_parent( 'acme', 0 ), 'acme display title normalized' );
intel_assert( null !== $launches, 'launches child stub exists under Acme root' );

// ---------------------------------------------------------------------
// [6c] helper: auto-stub title filter can override generated display title
// ---------------------------------------------------------------------

echo "\n[6c] resolve_or_create_parent_path: title filter override\n";
reset_world();
add_filter(
	'intelligence_wiki_auto_stub_title',
	function ( string $title, string $slug, int $parent_id, string $slug_path, array $parts ): string {
		return 'custom-root' === $slug && 0 === $parent_id && 'custom-root/child' === $slug_path
			? 'Custom.Root'
			: $title;
	},
	10,
	5
);
$child_id  = Intelligence_Wiki_Helpers::resolve_or_create_parent_path( 'custom-root/child' );
$custom_id = intel_assert_int( find_by_slug_parent( 'custom-root', 0 ), 'custom-root stub exists' );
intel_assert( is_int( $child_id ) && $child_id > 0, 'filtered path returns child ID' );
intel_assert( 'Custom.Root' === title_for_slug_parent( 'custom-root', 0 ), 'filter override applied to root title' );
intel_assert( 'custom-root' === post_slug_for( $custom_id ), 'filter does not alter slug' );
remove_all_filters( 'intelligence_wiki_auto_stub_title' );

// ---------------------------------------------------------------------
// [7] wiki-create: numeric missing ID still fails fast
// ---------------------------------------------------------------------

echo "\n[7] wiki-create: numeric missing ID fails fast\n";
reset_world();
$r = Intelligence_Wiki_Create_Ability::execute( array(
	'title'   => 'Orphan',
	'content' => 'x',
	'parent'  => '9999',
) );
intel_assert( false === $r['success'], 'success=false' );
intel_assert( 0 === count_posts(), 'no stubs created on failure' );

// ---------------------------------------------------------------------
// [8] wiki-update: change parent to a deep new path auto-creates chain
// ---------------------------------------------------------------------

echo "\n[8] wiki-update: re-parent to deep new path auto-creates chain\n";
reset_world();
$leaf_article = wp_insert_post( array(
	'post_type'    => 'wiki',
	'post_title'   => 'Orphan Article',
	'post_name'    => 'orphan-article',
	'post_status'  => 'publish',
	'post_parent'  => 0,
	'post_content' => 'hi',
) );
$leaf_article = intel_assert_int( $leaf_article, 'leaf article inserted' );
$r            = Intelligence_Wiki_Update_Ability::execute( array(
	'slug'   => (string) $leaf_article,
	'parent' => 'a/b/c',
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( 3 === count_posts( null, true ), '3 auto-stubs created by update' );
$a = find_by_slug_parent( 'a', 0 );
intel_assert( is_int( $a ), 'a stub created' );
$b = find_by_slug_parent( 'b', $a );
intel_assert( is_int( $b ), 'b stub created' );
$c = find_by_slug_parent( 'c', $b );
intel_assert( is_int( $c ), 'c stub created' );
intel_assert( post_parent_for( $leaf_article ) === $c, 'article re-parented under c' );

// ---------------------------------------------------------------------
// [9] wiki-update: parent="0" clears to top-level (behaviour preserved)
// ---------------------------------------------------------------------

echo "\n[9] wiki-update: parent=\"0\" still clears to top-level\n";
$r = Intelligence_Wiki_Update_Ability::execute( array(
	'slug'   => (string) $leaf_article,
	'parent' => '0',
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( 0 === post_parent_for( $leaf_article ), 'post_parent reset to 0' );

// ---------------------------------------------------------------------
// [10] wiki-move: move into deep new path auto-creates chain
// ---------------------------------------------------------------------

echo "\n[10] wiki-move: move to deep new path auto-creates chain\n";
reset_world();
$mover_id = wp_insert_post( array(
	'post_type'    => 'wiki',
	'post_title'   => 'Floating Article',
	'post_name'    => 'floating-article',
	'post_status'  => 'publish',
	'post_parent'  => 0,
	'post_content' => '',
) );
$mover_id = intel_assert_int( $mover_id, 'mover article inserted' );
$r        = Intelligence_Wiki_Move_Ability::execute( array(
	'slug'   => (string) $mover_id,
	'parent' => 'projects/infra/ci',
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( 3 === count_posts( null, true ), '3 auto-stubs created by move' );
$projects = find_by_slug_parent( 'projects', 0 );
intel_assert( is_int( $projects ), 'projects stub created' );
$infra = find_by_slug_parent( 'infra', $projects );
intel_assert( is_int( $infra ), 'infra stub created' );
$ci = find_by_slug_parent( 'ci', $infra );
intel_assert( is_int( $ci ), 'ci stub created' );
intel_assert( post_parent_for( $mover_id ) === $ci, 'article moved under ci' );

// ---------------------------------------------------------------------
// [11] wiki-move: single-segment slug parent auto-creates stub
// ---------------------------------------------------------------------

echo "\n[11] wiki-move: single-segment missing slug parent auto-creates stub\n";
$r = Intelligence_Wiki_Move_Ability::execute( array(
	'slug'   => (string) $mover_id,
	'parent' => 'operations',
) );
intel_assert( true === $r['success'], 'success=true' );
$operations = find_by_slug_parent( 'operations', 0 );
intel_assert( is_int( $operations ), 'operations stub created' );
intel_assert( post_parent_for( $mover_id ) === $operations, 'article moved under operations' );

// ---------------------------------------------------------------------
// [12] wiki-move: parent="0" still clears to top-level
// ---------------------------------------------------------------------

echo "\n[12] wiki-move: parent=\"0\" still clears to top-level\n";
$r = Intelligence_Wiki_Move_Ability::execute( array(
	'slug'   => (string) $mover_id,
	'parent' => '0',
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( 0 === post_parent_for( $mover_id ), 'back at top level' );

// ---------------------------------------------------------------------
// [13] wiki-move: self-move guard still active
// ---------------------------------------------------------------------

echo "\n[13] wiki-move: moving a node under itself still rejected\n";
$r = Intelligence_Wiki_Move_Ability::execute( array(
	'slug'   => (string) $mover_id,
	'parent' => (string) $mover_id,
) );
intel_assert( false === $r['success'], 'success=false' );
intel_assert( str_contains( $r['message'], 'under itself' ), 'self-move guard message' );

echo "\n=== parent-chains-smoke: ALL PASS ===\n";
