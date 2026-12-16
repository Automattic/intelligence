<?php
/**
 * Shared WordPress doubles for the wiki related-object read-policy smokes.
 *
 * Fixture (all wiki unless noted):
 * - 5   "Project Nightingale" (slug `project-nightingale`), published, cites a
 *       source-restricted record.
 * - 7   "Roadmap" (slug `roadmap`), published, no restricted sources.
 * - 9   "Overview" (slug `overview`), published child of 5.
 * - 11  "Draft plan", draft.
 * - 6   attachment of 5; 8 attachment of 7; 12 attachment of 11.
 * - 13  revision of 5.
 * - 20  regular post.
 * - comment 2 on 5, comment 3 on 7.
 *
 * Users: 0 anonymous, 3 subscriber, 4 team member (Intelligence read cap),
 * 1 administrator.
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

class WP_Post {
	public int $ID;
	public string $post_type     = 'wiki';
	public string $post_title    = '';
	public string $post_name     = '';
	public string $post_status   = 'publish';
	public string $post_password = '';
	public int $post_parent      = 0;
	public int $post_author      = 2;
	public string $post_content  = '';

	public function __construct( array $data ) {
		foreach ( $data as $key => $value ) {
			$this->{$key} = $value;
		}
	}
}

class WP_Comment {
	public string $comment_ID;
	public string $comment_post_ID;

	public function __construct( int $id, int $post_id ) {
		$this->comment_ID      = (string) $id;
		$this->comment_post_ID = (string) $post_id;
	}
}

class WP_Error {
	private string $code;
	public function __construct( string $code = '', string $_message = '', $_data = null ) {
		$this->code = $code;
	}
	public function get_error_code(): string {
		return $this->code;
	}
}

class WP_Query {
	public array $vars        = array();
	public int $found_posts   = 0;
	public int $max_num_pages = 1;
	public bool $main         = false;
	public bool $singular     = false;
	public function __construct( array $args = array() ) {
		$this->vars = $args;
	}
	public function get( string $key ) {
		return $this->vars[ $key ] ?? '';
	}
	public function set( string $key, $value ): void {
		$this->vars[ $key ] = $value;
	}
	public function is_main_query(): bool {
		return $this->main;
	}
	public function is_singular(): bool {
		return $this->singular;
	}
}

class WP_User_Query {
	public array $query_vars = array();
	public function __construct( array $args = array() ) {
		$this->query_vars = $args;
	}
	public function get( string $key ) {
		return $this->query_vars[ $key ] ?? null;
	}
	public function set( string $key, $value ): void {
		$this->query_vars[ $key ] = $value;
	}
}

class WP_REST_Request {
	private array $url_params;
	public function __construct( array $url_params = array() ) {
		$this->url_params = $url_params;
	}
	public function get_url_params(): array {
		return $this->url_params;
	}
}

class WP_REST_Response {
	private $data;
	public array $links = array();
	public function __construct( $data = null ) {
		$this->data = $data;
	}
	public function get_data() {
		return $this->data;
	}
	public function set_data( $data ): void {
		$this->data = $data;
	}
	public function add_link( string $rel, string $href ): void {
		$this->links[ $rel ][] = $href;
	}
	public function remove_link( string $rel ): void {
		unset( $this->links[ $rel ] );
	}
}

class WP_REST_Controller {}
class WP_REST_Posts_Controller extends WP_REST_Controller {}
class WP_REST_Attachments_Controller extends WP_REST_Posts_Controller {}
class WP_REST_Comments_Controller extends WP_REST_Controller {}

/**
 * Database double. Records queries and answers the restricted-candidate
 * lookup and the hidden-ID subquery used by the find-posts dialog.
 */
class wpdb {
	public string $posts    = 'wp_posts';
	public string $postmeta = 'wp_postmeta';
	public string $comments = 'wp_comments';
	public array $queries   = array();

	public function prepare( string $query, ...$args ): string {
		return $query;
	}
	public function get_col( $query ): array {
		$this->queries[] = (string) $query;
		if ( str_contains( (string) $query, 'meta_value LIKE' ) ) {
			return array( 5 );
		}
		if ( str_contains( (string) $query, 'SELECT hp.ID' ) ) {
			$ids = array();
			foreach ( $GLOBALS['intel_posts'] as $post ) {
				if ( Intelligence_Wiki_Related_Access::is_hidden( $post ) ) {
					$ids[] = $post->ID;
				}
			}
			return $ids;
		}
		return array();
	}
	public function get_results( $_query ): array {
		return array();
	}
}

function __( $text, $_domain = 'default' ) {
	return $text;
}
function wp_strip_all_tags( $text ): string {
	return strip_tags( (string) $text );
}
function esc_url_raw( $url ): string {
	return trim( (string) $url );
}
function sanitize_title( $title ): string {
	return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( trim( (string) $title ) ) ), '-' );
}
function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags );
}
function esc_sql( $value ) {
	return addslashes( (string) $value );
}
function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}
function sanitize_key( $key ): string {
	return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}
function get_option( $key, $default_value = false ) {
	return $GLOBALS['intel_options'][ $key ] ?? $default_value;
}
function get_current_user_id(): int {
	return (int) ( $GLOBALS['intel_user']['id'] ?? 0 );
}
function current_user_can( $capability, ...$args ): bool {
	if ( in_array( $capability, array( 'edit_post', 'edit_comment' ), true ) ) {
		return in_array( 'edit_others_pages', (array) ( $GLOBALS['intel_user']['caps'] ?? array() ), true );
	}
	if ( in_array( $capability, array( 'read_post', 'read_page' ), true ) ) {
		$caps = apply_filters( 'map_meta_cap', array( 'read' ), $capability, get_current_user_id(), $args );
		return ! in_array( 'do_not_allow', $caps, true );
	}
	return in_array( $capability, (array) ( $GLOBALS['intel_user']['caps'] ?? array() ), true );
}
function wp_doing_cron(): bool {
	return false;
}
function get_post_type_object( $_type ) {
	return (object) array(
		'name' => 'wiki',
		'cap'  => (object) array( 'read_post' => 'read_page' ),
	);
}
function get_post( $post_id ) {
	return $GLOBALS['intel_posts'][ (int) $post_id ] ?? null;
}
function get_comment( $comment_id ) {
	return $GLOBALS['intel_comments'][ (int) $comment_id ] ?? null;
}
function get_post_meta( $post_id, $key = '', $_single = false ) {
	return $GLOBALS['intel_meta'][ (int) $post_id ][ $key ] ?? '';
}
function update_meta_cache( $_type, $_ids ): void {}
function get_post_ancestors( $post ): array {
	$ancestors = array();
	$post      = $post instanceof WP_Post ? $post : get_post( (int) $post );
	while ( $post instanceof WP_Post && $post->post_parent > 0 ) {
		$ancestors[] = $post->post_parent;
		$post        = get_post( $post->post_parent );
	}
	return $ancestors;
}
function home_url( $path = '' ): string {
	return 'https://example.test' . $path;
}
function add_query_arg( $args, $url, $url_for_pair = null ) {
	if ( ! is_array( $args ) ) {
		$args = array( $args => $url );
		$url  = (string) $url_for_pair;
	}
	return $url . ( str_contains( $url, '?' ) ? '&' : '?' ) . http_build_query( $args );
}
function get_query_var( $key ) {
	return $GLOBALS['intel_query_vars'][ $key ] ?? '';
}
function get_default_feed(): string {
	return 'rss2';
}
function is_singular( $_type = '' ): bool {
	return ! empty( $GLOBALS['intel_request']['singular'] );
}
function is_preview(): bool {
	return false;
}
function is_feed(): bool {
	return ! empty( $GLOBALS['intel_request']['feed'] );
}
function is_embed(): bool {
	return false;
}
function get_queried_object() {
	return $GLOBALS['intel_request']['object'] ?? null;
}
/**
 * Hierarchical permalink built from ancestor slugs, passed through `post_type_link`.
 */
function get_permalink( $post ) {
	$post = $post instanceof WP_Post ? $post : get_post( (int) $post );
	$path = array( $post->post_name );
	foreach ( get_post_ancestors( $post ) as $ancestor_id ) {
		array_unshift( $path, get_post( $ancestor_id )->post_name );
	}
	return apply_filters( 'post_type_link', home_url( '/wiki/' . implode( '/', $path ) . '/' ), $post, false, false );
}
function count_user_posts( $user_id, $post_type = 'post', $public_only = false ) {
	$count = 0;
	foreach ( $GLOBALS['intel_posts'] as $post ) {
		if ( (int) $user_id === $post->post_author && in_array( $post->post_type, (array) $post_type, true ) && 'publish' === $post->post_status ) {
			++$count;
		}
	}
	return apply_filters( 'get_usernumposts', (string) $count, $user_id, $post_type, $public_only );
}
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ): void {
	add_filter( $hook, $callback, $priority, $accepted_args );
}
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ): void {
	$GLOBALS['intel_filters'][ $hook ][ $priority ][] = compact( 'callback', 'accepted_args' );
}
function do_action( $hook, ...$args ): void {
	apply_filters( $hook, ...( $args ?: array( null ) ) );
}
function apply_filters( $hook, $value, ...$args ) {
	if ( empty( $GLOBALS['intel_filters'][ $hook ] ) ) {
		return $value;
	}
	ksort( $GLOBALS['intel_filters'][ $hook ] );
	foreach ( $GLOBALS['intel_filters'][ $hook ] as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			$result = call_user_func_array( $entry['callback'], array_slice( array_merge( array( $value ), $args ), 0, (int) $entry['accepted_args'] ) );
			$value  = null === $result ? $value : $result;
		}
	}
	return $value;
}

$GLOBALS['wpdb']             = new wpdb();
$GLOBALS['intel_filters']    = array();
$GLOBALS['intel_query_vars'] = array();
$GLOBALS['intel_request']    = array();
$GLOBALS['intel_user']       = array();
$GLOBALS['intel_options']    = array(
	'intelligence_wiki_visibility' => 'private',
	'blog_public'                  => '1',
);
$GLOBALS['intel_posts']      = array(
	5  => new WP_Post( array( 'ID' => 5, 'post_name' => 'project-nightingale', 'post_title' => 'Project Nightingale' ) ),
	7  => new WP_Post( array( 'ID' => 7, 'post_name' => 'roadmap', 'post_title' => 'Roadmap' ) ),
	9  => new WP_Post( array( 'ID' => 9, 'post_name' => 'overview', 'post_title' => 'Overview', 'post_parent' => 5 ) ),
	11 => new WP_Post( array( 'ID' => 11, 'post_name' => 'draft-plan', 'post_title' => 'Draft plan', 'post_status' => 'draft' ) ),
	6  => new WP_Post( array( 'ID' => 6, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_name' => 'nightingale-scan', 'post_parent' => 5 ) ),
	8  => new WP_Post( array( 'ID' => 8, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_name' => 'roadmap-scan', 'post_parent' => 7 ) ),
	12 => new WP_Post( array( 'ID' => 12, 'post_type' => 'attachment', 'post_status' => 'inherit', 'post_name' => 'draft-scan', 'post_parent' => 11 ) ),
	13 => new WP_Post( array( 'ID' => 13, 'post_type' => 'revision', 'post_status' => 'inherit', 'post_name' => '5-revision-v1', 'post_parent' => 5 ) ),
	20 => new WP_Post( array( 'ID' => 20, 'post_type' => 'post', 'post_name' => 'hello-world', 'post_author' => 1 ) ),
);
$GLOBALS['intel_meta']       = array(
	5 => array( '_intelligence_wiki_provenance' => array( array( 'provider' => 'slack', 'source_id' => 'thread-1', 'source_visibility' => 'source-restricted' ) ) ),
);
$GLOBALS['intel_comments']   = array(
	2 => new WP_Comment( 2, 5 ),
	3 => new WP_Comment( 3, 7 ),
);

$intel_root = dirname( __DIR__, 2 );
require_once $intel_root . '/inc/class-intelligence-capabilities.php';
require_once $intel_root . '/inc/class-intelligence-access-provenance.php';
require_once $intel_root . '/inc/wiki/class-intelligence-wiki-post-type.php';
require_once $intel_root . '/inc/wiki/class-intelligence-wiki-provenance.php';
require_once $intel_root . '/inc/wiki/class-intelligence-wiki-public-read-policy.php';
require_once $intel_root . '/inc/wiki/class-intelligence-wiki-private-access.php';
if ( file_exists( $intel_root . '/inc/wiki/class-intelligence-wiki-related-access.php' ) ) {
	require_once $intel_root . '/inc/wiki/class-intelligence-wiki-related-access.php';
}

/**
 * Principals used by the related-access smokes.
 */
const INTEL_RELATED_PRINCIPALS = array(
	'anonymous'     => array(),
	'subscriber'    => array(
		'id'   => 3,
		'caps' => array( 'read' ),
	),
	'team member'   => array(
		'id'   => 4,
		'caps' => array( 'read', 'intelligence_read' ),
	),
	'administrator' => array(
		'id'   => 1,
		'caps' => array( 'read', 'edit_pages', 'edit_others_pages', 'list_users', 'intelligence_read' ),
	),
);

/**
 * Switch the current principal and visibility mode, resetting request caches.
 *
 * @param string $principal  Key of INTEL_RELATED_PRINCIPALS.
 * @param string $visibility Wiki visibility mode.
 */
function intel_related_as( string $principal, string $visibility ): void {
	$GLOBALS['intel_user']                                     = INTEL_RELATED_PRINCIPALS[ $principal ];
	$GLOBALS['intel_options']['intelligence_wiki_visibility'] = $visibility;
	Intelligence_Wiki_Private_Access::reset_cache();
}

/**
 * Assert, fail fast.
 *
 * @param bool   $condition Condition.
 * @param string $message   Message.
 */
function intel_related_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

/**
 * Require the related-access policy (absent on code without it).
 */
function intel_related_require_policy(): void {
	intel_related_assert( class_exists( 'Intelligence_Wiki_Related_Access' ), 'related-object read policy is available' );
	if ( empty( $GLOBALS['intel_filters']['map_meta_cap'] ) ) {
		Intelligence_Wiki_Related_Access::register();
	}
}
