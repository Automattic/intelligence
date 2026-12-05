<?php
/**
 * Smoke tests for Intelligence_Wiki_Move_Batch_Ability.
 *
 * Verifies:
 *   - Empty batch returns success with zero counts.
 *   - Mixed batch with successful moves, no_change moves, and per-item
 *     errors all surface correctly in results[] + summary.
 *   - Per-item error does not abort the batch.
 *   - Auto-parent-chains inherited from single-move (multi-segment slash
 *     path auto-creates stubs).
 *   - Self-move guard inherited.
 *   - Malformed inputs (non-array, missing slug) rejected cleanly.
 *
 *   php tests/wiki/move-batch-smoke.php
 *
 * Pure PHP, matches the lightweight style of parent-chains-smoke.
 *
 * @package Intelligence\Tests
 * @since   0.10.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

// ---------------------------------------------------------------------
// WP stubs (identical scaffolding to parent-chains-smoke).
// ---------------------------------------------------------------------

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $v ) { return $v instanceof WP_Error; }
}
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private string $code;
		private string $msg;
		private array $data;
		public function __construct( string $code = '', string $msg = '', array $data = array() ) {
			$this->code = $code;
			$this->msg  = $msg;
			$this->data = $data;
		}
		public function get_error_message() { return $this->msg; }
		public function get_error_code() { return $this->code; }
		public function get_error_data( string $code = '' ): array { return $this->data; }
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
		public string $post_modified = '2026-04-24 00:00:00';
	}
}

$GLOBALS['__posts']   = array();
$GLOBALS['__meta']    = array();
$GLOBALS['__options'] = array();
$GLOBALS['__next_id'] = 100;

if ( ! function_exists( 'get_post' ) ) {
	function get_post( $id ) { return $GLOBALS['__posts'][ (int) $id ] ?? null; }
}
if ( ! function_exists( 'get_posts' ) ) {
	function get_posts( $args ) {
		$out = array();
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
		$id               = ++$GLOBALS['__next_id'];
		$p                = new WP_Post();
		$p->ID            = $id;
		$p->post_type     = $data['post_type'] ?? 'post';
		$p->post_title    = $data['post_title'] ?? '';
		$p->post_name     = $data['post_name'] ?? sanitize_title( $data['post_title'] ?? '' );
		$p->post_status   = $data['post_status'] ?? 'publish';
		$p->post_parent   = (int) ( $data['post_parent'] ?? 0 );
		$p->post_content  = $data['post_content'] ?? '';
		$GLOBALS['__posts'][ $id ] = $p;
		return $id;
	}
}
if ( ! function_exists( 'wp_update_post' ) ) {
	function wp_update_post( $data, $wp_error = false ) {
		if ( $GLOBALS['__mutation_error'] ?? null ) { return $GLOBALS['__mutation_error']; }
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
if ( ! function_exists( '__' ) ) { function __( $s, $d = null ) { return $s; } }
if ( ! function_exists( 'str_contains' ) ) {
	function str_contains( $h, $n ) { return '' === $n || false !== strpos( $h, $n ); }
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $tag, $value ) { return $value; }
}
if ( ! function_exists( 'get_post_stati' ) ) {
	function get_post_stati( $args = array() ) {
		return array( 'publish', 'private', 'draft', 'pending', 'future', 'trash', 'auto-draft', 'inherit' );
	}
}

// ---------------------------------------------------------------------
// Load real helpers + the move + move-batch abilities.
// ---------------------------------------------------------------------
//
// Intelligence_Wiki_Helpers delegates path resolution to DM core's
// ResolvePostByPath; load it from the sibling DM
// checkout via the shared bootstrap.
require_once __DIR__ . '/_load-dm-resolve.php';

require_once dirname( __DIR__, 1 ) . '/../inc/abilities/wiki/class-wiki-helpers.php';

if ( ! class_exists( 'Intelligence_Wiki_Ability_Base' ) ) {
	abstract class Intelligence_Wiki_Ability_Base {
	}
}

require_once dirname( __DIR__, 1 ) . '/../inc/abilities/wiki/class-wiki-move-ability.php';
require_once dirname( __DIR__, 1 ) . '/../inc/abilities/wiki/class-wiki-move-batch-ability.php';

function intel_assert( bool $cond, string $msg ): void {
	if ( $cond ) { echo "  [PASS] {$msg}\n"; return; }
	echo "  [FAIL] {$msg}\n";
	exit( 1 );
}

function reset_world(): void {
	$GLOBALS['__posts']   = array();
	$GLOBALS['__meta']    = array();
	$GLOBALS['__options'] = array();
	$GLOBALS['__next_id'] = 100;
	$GLOBALS['__mutation_error'] = null;
}

function seed_article( string $slug, int $parent_item = 0, string $title = '' ): int {
	if ( '' === $title ) { $title = ucwords( str_replace( '-', ' ', $slug ) ); }
	return wp_insert_post( array(
		'post_type'    => 'wiki',
		'post_title'   => $title,
		'post_name'    => $slug,
		'post_status'  => 'publish',
		'post_parent'  => $parent_item,
		'post_content' => '',
	) );
}

function find_by_slug_parent( string $slug, int $parent_item ): ?int {
	foreach ( $GLOBALS['__posts'] as $p ) {
		if ( $p->post_name === $slug && $p->post_parent === $parent_item ) { return $p->ID; }
	}
	return null;
}

echo "=== wiki move-batch-smoke ===\n";

$move_batch_config = ( new ReflectionMethod( Intelligence_Wiki_Move_Batch_Ability::class, 'config' ) )->invoke( null );
intel_assert( array( 'rejected', 'committed', 'unknown' ) === $move_batch_config['output_schema']['properties']['outcome']['enum'], 'batch output schema validates durable outcomes' );
intel_assert( isset( $move_batch_config['output_schema']['properties']['results']['items']['properties']['retry_safe'] ), 'batch output schema validates per-item retry safety' );
intel_assert( array( 'slug', 'action', 'outcome', 'retry_safe' ) === $move_batch_config['output_schema']['properties']['results']['items']['required'], 'batch output schema requires per-item durable outcomes' );

// -----------------------------------------------------------------
echo "\n[1] missing moves key → success=false\n";
$r = Intelligence_Wiki_Move_Batch_Ability::execute( array() );
intel_assert( false === $r['success'], 'success=false on missing moves' );
intel_assert( str_contains( $r['message'], 'required' ), 'message mentions required' );
intel_assert( 'rejected' === $r['outcome'] && true === $r['retry_safe'] && isset( $r['error_code'] ), 'invalid batch has a typed rejected outcome' );

// -----------------------------------------------------------------
echo "\n[2] moves is not an array → success=false\n";
$r = Intelligence_Wiki_Move_Batch_Ability::execute( array( 'moves' => 'nope' ) );
intel_assert( false === $r['success'], 'success=false on non-array moves' );

// -----------------------------------------------------------------
echo "\n[3] empty moves[] → success=true with zero counts\n";
$r = Intelligence_Wiki_Move_Batch_Ability::execute( array( 'moves' => array() ) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( 0 === $r['summary']['total'], 'total=0' );
intel_assert( 0 === $r['summary']['moved'], 'moved=0' );
intel_assert( array() === $r['results'], 'results[] empty' );

// -----------------------------------------------------------------
echo "\n[4] single valid move\n";
reset_world();
$proj = seed_article( 'projects' );
$old  = seed_article( 'misplaced', 0 );
$r    = Intelligence_Wiki_Move_Batch_Ability::execute( array(
	'moves' => array(
		array( 'slug' => (string) $old, 'parent' => (string) $proj ),
	),
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( 1 === $r['summary']['moved'], 'moved=1' );
intel_assert( 0 === $r['summary']['no_change'], 'no_change=0' );
intel_assert( 0 === $r['summary']['error'], 'error=0' );
intel_assert( 'moved' === $r['results'][0]['action'], 'item action=moved' );
intel_assert( 'committed' === $r['results'][0]['outcome'] && true === $r['results'][0]['retry_safe'], 'moved item has a typed committed outcome' );
intel_assert( $proj === $GLOBALS['__posts'][ $old ]->post_parent, 'post actually re-parented' );

// -----------------------------------------------------------------
echo "\n[5] no_change — already-correct parent\n";
reset_world();
$proj = seed_article( 'projects' );
$art  = seed_article( 'already-in-place', $proj );
$r    = Intelligence_Wiki_Move_Batch_Ability::execute( array(
	'moves' => array(
		array( 'slug' => (string) $art, 'parent' => (string) $proj ),
	),
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( 0 === $r['summary']['moved'], 'moved=0' );
intel_assert( 1 === $r['summary']['no_change'], 'no_change=1' );
intel_assert( 'no_change' === $r['results'][0]['action'], 'item action=no_change' );
intel_assert( 'committed' === $r['results'][0]['outcome'] && true === $r['results'][0]['retry_safe'], 'no-change item has a typed committed outcome' );

// -----------------------------------------------------------------
echo "\n[6] mixed batch: moved + no_change + error\n";
reset_world();
$proj = seed_article( 'projects' );
$a    = seed_article( 'needs-move', 0 );          // → moved
$b    = seed_article( 'stays-put', $proj );       // → no_change
$r    = Intelligence_Wiki_Move_Batch_Ability::execute( array(
	'moves' => array(
		array( 'slug' => (string) $a, 'parent' => (string) $proj ),
		array( 'slug' => (string) $b, 'parent' => (string) $proj ),
		array( 'slug' => 'nonexistent', 'parent' => (string) $proj ),
	),
) );
intel_assert( true === $r['success'], 'success=true — batch completed' );
intel_assert( 3 === $r['summary']['total'], 'total=3' );
intel_assert( 1 === $r['summary']['moved'], 'moved=1' );
intel_assert( 1 === $r['summary']['no_change'], 'no_change=1' );
intel_assert( 1 === $r['summary']['error'], 'error=1' );
intel_assert( 'error' === $r['results'][2]['action'], 'third item is error' );
intel_assert( ! empty( $r['results'][2]['reason'] ), 'error carries reason' );
intel_assert( 'rejected' === $r['results'][2]['outcome'] && true === $r['results'][2]['retry_safe'] && isset( $r['results'][2]['error_code'] ), 'rejected item has typed outcome and error metadata' );

// -----------------------------------------------------------------
echo "\n[7] per-item error does not abort subsequent items\n";
reset_world();
$proj = seed_article( 'projects' );
$c    = seed_article( 'will-move', 0 );
$r    = Intelligence_Wiki_Move_Batch_Ability::execute( array(
	'moves' => array(
		array( 'slug' => 'bogus', 'parent' => (string) $proj ),
		array( 'slug' => (string) $c, 'parent' => (string) $proj ),
	),
) );
intel_assert( 1 === $r['summary']['error'], 'first item error' );
intel_assert( 1 === $r['summary']['moved'], 'second item still moved' );
intel_assert( $proj === $GLOBALS['__posts'][ $c ]->post_parent, 'second post actually re-parented after first errored' );

// -----------------------------------------------------------------
echo "\n[8] auto-parent-chains — multi-segment path creates stubs\n";
reset_world();
$art = seed_article( 'floating', 0 );
$r   = Intelligence_Wiki_Move_Batch_Ability::execute( array(
	'moves' => array(
		array( 'slug' => (string) $art, 'parent' => 'projects/infra/ci' ),
	),
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( 1 === $r['summary']['moved'], 'moved=1' );
$ci = find_by_slug_parent( 'ci', find_by_slug_parent( 'infra', find_by_slug_parent( 'projects', 0 ) ) );
intel_assert( null !== $ci, 'ci stub auto-created 3-deep' );
intel_assert( $GLOBALS['__posts'][ $art ]->post_parent === $ci, 'article re-parented under ci' );
intel_assert( '1' === $GLOBALS['__meta'][ $ci ]['_intelligence_wiki_auto_stub'], 'ci stamped auto-stub' );

// -----------------------------------------------------------------
echo "\n[9] auto-parent-chains are shared across items in one batch\n";
reset_world();
$art_a = seed_article( 'article-a', 0 );
$art_b = seed_article( 'article-b', 0 );
$r     = Intelligence_Wiki_Move_Batch_Ability::execute( array(
	'moves' => array(
		array( 'slug' => (string) $art_a, 'parent' => 'woocommerce/apis' ),
		array( 'slug' => (string) $art_b, 'parent' => 'woocommerce/apis' ),
	),
) );
intel_assert( 2 === $r['summary']['moved'], 'both moved' );
$woo  = find_by_slug_parent( 'woocommerce', 0 );
$apis = find_by_slug_parent( 'apis', (int) $woo );
intel_assert( null !== $woo && null !== $apis, 'chain created' );
// Both articles ended up under the same apis stub — the second batch
// item saw the first item's auto-created stubs and reused them (idempotent).
intel_assert( $GLOBALS['__posts'][ $art_a ]->post_parent === $apis, 'article-a under apis' );
intel_assert( $GLOBALS['__posts'][ $art_b ]->post_parent === $apis, 'article-b under same apis' );
// Exactly two auto-stubs created (woocommerce + apis), not four.
$stub_count = 0;
foreach ( $GLOBALS['__meta'] as $id => $meta ) {
	if ( '1' === ( $meta['_intelligence_wiki_auto_stub'] ?? '' ) ) { $stub_count++; }
}
intel_assert( 2 === $stub_count, 'only 2 stubs created total (no duplicates across batch items)' );

// -----------------------------------------------------------------
echo "\n[10] self-move guard inherited\n";
reset_world();
$art = seed_article( 'self-ref', 0 );
$r   = Intelligence_Wiki_Move_Batch_Ability::execute( array(
	'moves' => array(
		array( 'slug' => (string) $art, 'parent' => (string) $art ),
	),
) );
intel_assert( 1 === $r['summary']['error'], 'self-move becomes per-item error' );
intel_assert( str_contains( $r['results'][0]['reason'], 'under itself' ), 'self-move reason surfaced' );
intel_assert( 'rejected' === $r['results'][0]['outcome'] && true === $r['results'][0]['retry_safe'], 'pre-write self-move rejection is safe to retry' );
intel_assert( true === $r['success'], 'batch itself still success=true' );

// -----------------------------------------------------------------
echo "\n[11] unknown per-item result makes batch unsafe to replay\n";
reset_world();
$proj = seed_article( 'projects' );
$art  = seed_article( 'uncertain-move', 0 );
$GLOBALS['__mutation_error'] = new WP_Error( 'mdi_after_state_not_observed', 'Post-commit observation failed' );
$r = Intelligence_Wiki_Move_Batch_Ability::execute( array(
	'moves' => array(
		array( 'slug' => (string) $art, 'parent' => (string) $proj ),
	),
) );
intel_assert( false === $r['success'] && 'unknown' === $r['outcome'] && false === $r['retry_safe'], 'unknown write outcome marks the batch unsafe to replay' );
intel_assert( 'unknown' === $r['results'][0]['outcome'] && false === $r['results'][0]['retry_safe'] && 'mdi_after_state_not_observed' === $r['results'][0]['error_code'], 'unknown storage outcome is retained per item' );

// -----------------------------------------------------------------
echo "\n[12] parent=\"0\" clears to top-level\n";
reset_world();
$proj = seed_article( 'projects' );
$art  = seed_article( 'nested', $proj );
$r    = Intelligence_Wiki_Move_Batch_Ability::execute( array(
	'moves' => array(
		array( 'slug' => (string) $art, 'parent' => '0' ),
	),
) );
intel_assert( 1 === $r['summary']['moved'], 'cleared to top' );
intel_assert( 0 === $GLOBALS['__posts'][ $art ]->post_parent, 'post_parent=0' );

// -----------------------------------------------------------------
echo "\n[13] malformed item (missing slug) becomes per-item error\n";
reset_world();
$proj = seed_article( 'projects' );
$r    = Intelligence_Wiki_Move_Batch_Ability::execute( array(
	'moves' => array(
		array( 'parent' => (string) $proj ),
		array( 'slug' => '', 'parent' => (string) $proj ),
	),
) );
intel_assert( 2 === $r['summary']['error'], 'both malformed items captured as errors' );
intel_assert( true === $r['success'], 'batch itself still success=true' );

echo "\n=== move-batch-smoke: ALL PASS ===\n";
