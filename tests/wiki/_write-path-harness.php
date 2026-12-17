<?php
/**
 * Shared in-memory harness for wiki write-path smokes.
 *
 * Loads the real wiki helpers, path resolver, provenance store, and the
 * create / update / move / observe / upsert abilities against a small
 * in-memory WordPress stand-in. Data Machine is absent, so upserts take
 * the direct WordPress write path.
 *
 * Not a smoke itself (no `-smoke.php` suffix); required by:
 *   tests/wiki/auto-parent-status-smoke.php
 *   tests/wiki/pipeline-write-root-smoke.php
 *   tests/wiki/pipeline-source-visibility-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private string $code;
		private string $msg;
		private $data;
		public function __construct( string $code = '', string $msg = '', $data = null ) {
			$this->code = $code;
			$this->msg  = $msg;
			$this->data = $data;
		}
		public function get_error_message() { return $this->msg; }
		public function get_error_code() { return $this->code; }
		public function get_error_data() { return $this->data; }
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
		public string $post_date_gmt  = '2026-04-24 00:00:00';
		public string $post_date      = '2026-04-24 00:00:00';
	}
}

if ( ! defined( 'DAY_IN_SECONDS' ) ) {
	define( 'DAY_IN_SECONDS', 86400 );
}

function is_wp_error( $v ) { return $v instanceof WP_Error; }
function __( $s, $d = null ) { return $s; }
function wp_slash( $v ) { return $v; }
function esc_url_raw( $url ) { return (string) $url; }
function wp_parse_url( $url, $component = -1 ) { return -1 === $component ? parse_url( (string) $url ) : parse_url( (string) $url, $component ); }
function wp_json_encode( $v, $flags = 0 ) { return json_encode( $v, $flags ); }
function get_date_from_gmt( $date ) { return $date; }
function current_time( $type ) { return '2026-04-24 00:00:00'; }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) ); }
function sanitize_text_field( $v ) { return trim( strip_tags( (string) $v ) ); }
function wp_strip_all_tags( $text ) { return trim( strip_tags( (string) $text ) ); }
function get_current_user_id() { return 1; }
function current_user_can( $cap, ...$args ) { return $GLOBALS['__can'] ?? true; }
function get_post_stati( $args = array() ) {
	$stati = array( 'publish', 'private', 'draft', 'pending', 'future', 'trash', 'auto-draft', 'inherit' );
	return array_combine( $stati, $stati );
}
function sanitize_title( $raw ) {
	$raw = strtolower( trim( (string) $raw ) );
	$raw = preg_replace( '/[^a-z0-9\-_\s]/', '', $raw );
	return preg_replace( '/\s+/', '-', $raw );
}

$GLOBALS['__filters'] = array();
function apply_filters( $tag, $value, ...$args ) {
	foreach ( $GLOBALS['__filters'][ $tag ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}
	return $value;
}
function add_filter( $tag, $callback, $priority = 10, $accepted_args = 1 ) {
	$GLOBALS['__filters'][ $tag ][] = $callback;
	return true;
}
function do_action( $tag, ...$args ) {
	$GLOBALS['__actions'][] = array( $tag, $args );
}

function wpw_reset(): void {
	$GLOBALS['__posts']   = array();
	$GLOBALS['__meta']    = array();
	$GLOBALS['__options'] = array();
	$GLOBALS['__actions'] = array();
	$GLOBALS['__next_id'] = 100;
}
wpw_reset();

function get_post( $id ) {
	if ( $id instanceof WP_Post ) {
		return $id;
	}
	return $GLOBALS['__posts'][ (int) $id ] ?? null;
}
function get_post_field( $field, $id ) {
	$post = get_post( $id );
	return $post ? $post->$field : '';
}
function get_posts( $args ) {
	$out = array();
	foreach ( $GLOBALS['__posts'] as $p ) {
		if ( ( $args['post_type'] ?? 'post' ) !== $p->post_type ) { continue; }
		if ( isset( $args['name'] ) && $args['name'] !== $p->post_name ) { continue; }
		if ( array_key_exists( 'post_parent', $args ) && (int) $args['post_parent'] !== $p->post_parent ) { continue; }
		if ( isset( $args['post_parent__in'] ) && ! in_array( $p->post_parent, array_map( 'intval', (array) $args['post_parent__in'] ), true ) ) { continue; }
		if ( isset( $args['post__in'] ) && ! in_array( $p->ID, array_map( 'intval', (array) $args['post__in'] ), true ) ) { continue; }
		if ( isset( $args['meta_key'] ) && (string) ( $GLOBALS['__meta'][ $p->ID ][ $args['meta_key'] ] ?? '' ) !== (string) ( $args['meta_value'] ?? '' ) ) { continue; }
		$status = $args['post_status'] ?? 'publish';
		if ( 'any' !== $status && ! in_array( $p->post_status, (array) $status, true ) ) { continue; }
		$out[] = ( 'ids' === ( $args['fields'] ?? '' ) ) ? $p->ID : $p;
		if ( ! empty( $args['posts_per_page'] ) && $args['posts_per_page'] > 0 && count( $out ) >= (int) $args['posts_per_page'] ) { break; }
	}
	return $out;
}
function wp_insert_post( $data, $wp_error = false ) {
	$id                = ++$GLOBALS['__next_id'];
	$p                 = new WP_Post();
	$p->ID             = $id;
	$p->post_type      = $data['post_type'] ?? 'post';
	$p->post_title     = (string) ( $data['post_title'] ?? '' );
	$p->post_name      = (string) ( $data['post_name'] ?? sanitize_title( $data['post_title'] ?? '' ) );
	$p->post_status    = (string) ( $data['post_status'] ?? 'draft' );
	$p->post_parent    = (int) ( $data['post_parent'] ?? 0 );
	$p->post_content   = (string) ( $data['post_content'] ?? '' );
	$p->comment_status = (string) ( $data['comment_status'] ?? 'open' );
	$p->ping_status    = (string) ( $data['ping_status'] ?? 'open' );
	$GLOBALS['__posts'][ $id ] = $p;
	foreach ( (array) ( $data['meta_input'] ?? array() ) as $key => $value ) {
		$GLOBALS['__meta'][ $id ][ $key ] = $value;
	}
	return $id;
}
function wp_update_post( $data, $wp_error = false ) {
	$id = (int) ( $data['ID'] ?? 0 );
	if ( ! isset( $GLOBALS['__posts'][ $id ] ) ) {
		return $wp_error ? new WP_Error( 'not_found', "No post {$id}" ) : 0;
	}
	$p = $GLOBALS['__posts'][ $id ];
	foreach ( array( 'post_title', 'post_content', 'post_status', 'post_name' ) as $f ) {
		if ( array_key_exists( $f, $data ) ) { $p->$f = (string) $data[ $f ]; }
	}
	if ( array_key_exists( 'post_parent', $data ) ) { $p->post_parent = (int) $data['post_parent']; }
	foreach ( (array) ( $data['meta_input'] ?? array() ) as $key => $value ) {
		$GLOBALS['__meta'][ $id ][ $key ] = $value;
	}
	return $id;
}
function wp_delete_post( $id, $force = false ) {
	unset( $GLOBALS['__posts'][ (int) $id ] );
	return true;
}
function update_post_meta( $id, $key, $value ) {
	$GLOBALS['__meta'][ (int) $id ][ $key ] = $value;
	return true;
}
function delete_post_meta( $id, $key ) {
	unset( $GLOBALS['__meta'][ (int) $id ][ $key ] );
	return true;
}
function get_post_meta( $id, $key = '', $single = false ) {
	$v = $GLOBALS['__meta'][ (int) $id ][ $key ] ?? '';
	return $single ? $v : ( '' === $v ? array() : array( $v ) );
}
function add_option( $key, $value = '', $deprecated = '', $autoload = null ) {
	if ( array_key_exists( $key, $GLOBALS['__options'] ) ) {
		return false;
	}
	$GLOBALS['__options'][ $key ] = $value;
	return true;
}
function get_option( $key, $default = false ) {
	return array_key_exists( $key, $GLOBALS['__options'] ) ? $GLOBALS['__options'][ $key ] : $default;
}
function delete_option( $key ) {
	unset( $GLOBALS['__options'][ $key ] );
	return true;
}

if ( ! function_exists( 'doing_action' ) ) {
	function doing_action( $hook = null ) { return false; }
}
if ( ! function_exists( 'did_action' ) ) {
	function did_action( $hook ) { return 0; }
}
if ( ! function_exists( 'wp_doing_cron' ) ) {
	function wp_doing_cron() { return false; }
}
if ( ! function_exists( 'user_can' ) ) {
	/**
	 * Per-user capability double: `$GLOBALS['__user_can']` may hold a
	 * callable( $user_id, $cap, ...$args ): bool; default allows everything.
	 */
	function user_can( $user_id, $cap, ...$args ) {
		$check = $GLOBALS['__user_can'] ?? null;
		return is_callable( $check ) ? (bool) $check( (int) $user_id, (string) $cap, ...$args ) : true;
	}
}

$wpw_root = dirname( __DIR__, 2 );
if ( ! class_exists( 'Intelligence_Wiki_Ability_Base' ) ) {
	require_once $wpw_root . '/inc/abilities/wiki/class-wiki-ability-base.php';
}
require_once $wpw_root . '/inc/class-intelligence-capabilities.php';
require_once $wpw_root . '/inc/class-intelligence-access-provenance.php';
require_once $wpw_root . '/inc/class-intelligence-runtime-capabilities.php';
require_once $wpw_root . '/inc/abilities/wiki/class-wiki-helpers.php';
require_once $wpw_root . '/inc/wiki/class-intelligence-wiki-provenance.php';
require_once $wpw_root . '/inc/wiki/class-intelligence-wiki-upsert-schema.php';
require_once $wpw_root . '/inc/abilities/wiki/class-wiki-create-ability.php';
require_once $wpw_root . '/inc/abilities/wiki/class-wiki-update-ability.php';
require_once $wpw_root . '/inc/abilities/wiki/class-wiki-move-ability.php';
require_once $wpw_root . '/inc/abilities/wiki/class-wiki-observe-ability.php';
require_once $wpw_root . '/inc/abilities/wiki/class-wiki-upsert-ability.php';

function wpw_assert( bool $cond, string $msg ): void {
	if ( $cond ) {
		echo "  [PASS] {$msg}\n";
		return;
	}
	echo "  [FAIL] {$msg}\n";
	exit( 1 );
}

/**
 * Create a wiki post directly.
 */
function wpw_post( string $slug, int $parent = 0, string $status = 'publish', array $meta = array() ): int {
	$id = wp_insert_post(
		array(
			'post_type'    => 'wiki',
			'post_title'   => ucwords( str_replace( '-', ' ', $slug ) ),
			'post_name'    => $slug,
			'post_parent'  => $parent,
			'post_status'  => $status,
			'post_content' => "Body for {$slug}.",
			'meta_input'   => $meta,
		)
	);
	return (int) $id;
}

/**
 * Find a wiki post ID by slug path, or 0.
 */
function wpw_find_path( string $path ): int {
	$parent = 0;
	foreach ( explode( '/', trim( $path, '/' ) ) as $slug ) {
		$found = 0;
		foreach ( $GLOBALS['__posts'] as $p ) {
			if ( 'wiki' === $p->post_type && $p->post_name === $slug && $p->post_parent === $parent ) {
				$found = $p->ID;
				break;
			}
		}
		if ( 0 === $found ) {
			return 0;
		}
		$parent = $found;
	}
	return $parent;
}

function wpw_status( string $path ): string {
	$id = wpw_find_path( $path );
	return $id > 0 ? $GLOBALS['__posts'][ $id ]->post_status : '(missing)';
}

/**
 * IDs of wiki posts an anonymous visitor could list (published only).
 */
function wpw_public_ids(): array {
	return array_values( array_map(
		static fn( $p ) => $p->ID,
		array_filter( $GLOBALS['__posts'], static fn( $p ) => 'wiki' === $p->post_type && 'publish' === $p->post_status )
	) );
}
