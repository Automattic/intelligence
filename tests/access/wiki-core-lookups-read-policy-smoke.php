<?php
/**
 * Smoke: core WordPress REST routes and lookups respect the wiki read policy.
 *
 * Simulates core REST dispatch (case-insensitive route matching, matched
 * handler, before/after callbacks) with the hooks registered by
 * Intelligence_Wiki_Private_Access and checks:
 *
 * - Private wiki: anonymous and subscriber callers are refused on every
 *   spelling of the wiki routes (case, trailing slash, sub-routes, embeds),
 *   wiki-only terms are left out of term lists, term archives, taxonomy
 *   sitemaps, and term REST routes, counts exclude wiki posts, and REST
 *   queries drop wiki posts. Editors keep access.
 * - Public wiki: pages citing restricted sources are refused on mixed-case
 *   single-item routes, are never a canonical or old-slug redirect target,
 *   are skipped by previous/next links, and are dropped from admin queries
 *   and the editor link search.
 * - Wiki taxonomies (wiki_category, wiki_tag): in the private wiki their
 *   REST routes are refused, their term archives resolve to a 404, their
 *   terms are left out of term queries and term search, and they are
 *   dropped from taxonomy sitemaps. Editors and the public wiki keep them.
 *
 *   php tests/access/wiki-core-lookups-read-policy-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}
if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}

// ---------------------------------------------------------------------
// WordPress doubles.
// ---------------------------------------------------------------------

class WP_Post {
	public int $ID;
	public string $post_type   = 'wiki';
	public string $post_title  = '';
	public string $post_name   = '';
	public string $post_status = 'publish';
	public int $post_parent    = 0;

	public function __construct( array $data ) {
		foreach ( $data as $key => $value ) {
			$this->{$key} = $value;
		}
	}
}

class WP_Term {
	public int $term_id;
	public int $term_taxonomy_id;
	public string $taxonomy;
	public string $name;
	public string $slug;
	public int $count;

	public function __construct( array $data ) {
		foreach ( $data as $key => $value ) {
			$this->{$key} = $value;
		}
	}
}

class WP_Error {
	private string $code;
	public array $data;
	public function __construct( string $code = '', string $message = '', $data = array() ) {
		unset( $message );
		$this->code = $code;
		$this->data = (array) $data;
	}
	public function get_error_code(): string {
		return $this->code;
	}
}

class WP_Query {
	public array $posts       = array();
	public int $found_posts   = 0;
	public int $max_num_pages = 1;
	public array $vars        = array();
	public bool $main         = false;
	public bool $singular     = false;
	public bool $is_404       = false;
	public bool $is_feed      = false;
	public bool $is_embed     = false;
	public bool $is_tax       = false;
	public bool $is_category  = false;
	public bool $is_tag       = false;
	public $queried_object    = null;
	public $post              = null;
	public int $post_count    = 0;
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
	public function set_404(): void {
		$this->is_404 = true;
	}
	public function get_queried_object() {
		return $this->queried_object;
	}
}

class WP_REST_Request {
	private string $method;
	private string $route;
	private array $params     = array();
	private array $url_params = array();
	public function __construct( string $method, string $route, array $params = array() ) {
		$this->method = $method;
		$this->route  = $route;
		$this->params = $params;
	}
	public function get_method(): string {
		return $this->method;
	}
	public function get_route(): string {
		return $this->route;
	}
	public function get_param( string $key ) {
		return $this->url_params[ $key ] ?? $this->params[ $key ] ?? null;
	}
	public function set_url_params( array $params ): void {
		$this->url_params = $params;
	}
	public function get_url_params(): array {
		return $this->url_params;
	}
}

class WP_REST_Controller {}
class WP_REST_Posts_Controller extends WP_REST_Controller {}
class WP_REST_Revisions_Controller extends WP_REST_Controller {}
class WP_REST_Terms_Controller extends WP_REST_Controller {}
class WP_REST_Comments_Controller extends WP_REST_Controller {}
class WP_REST_Block_Renderer_Controller extends WP_REST_Controller {}
class WP_REST_Search_Controller extends WP_REST_Controller {}

function __( $text, $_domain = 'default' ) {
	return $text;
}
function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}
function is_admin(): bool {
	return ! empty( $GLOBALS['intel_is_admin'] );
}
function wp_is_serving_rest_request(): bool {
	return ! empty( $GLOBALS['intel_is_rest'] );
}
function sanitize_key( $key ): string {
	return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}
function sanitize_title( $title ): string {
	return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( trim( (string) $title ) ) ), '-' );
}
function untrailingslashit( $value ): string {
	return rtrim( (string) $value, '/\\' );
}
function wp_strip_all_tags( $text ): string {
	return strip_tags( (string) $text );
}
function esc_url_raw( $url ): string {
	return trim( (string) $url );
}
function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags );
}
function wp_parse_id_list( $list ): array {
	return array_values( array_unique( array_map( 'absint', is_array( $list ) ? $list : preg_split( '/[\s,]+/', (string) $list ) ) ) );
}
function absint( $value ): int {
	return abs( (int) $value );
}
function get_option( $key, $default_value = false ) {
	return $GLOBALS['intel_options'][ $key ] ?? $default_value;
}
function get_current_user_id(): int {
	return (int) ( $GLOBALS['intel_user']['id'] ?? 0 );
}
function current_user_can( $capability ): bool {
	return in_array( $capability, (array) ( $GLOBALS['intel_user']['caps'] ?? array() ), true );
}
function rest_authorization_required_code(): int {
	return get_current_user_id() > 0 ? 403 : 401;
}
function get_post_type_object( $_type ) {
	return (object) array(
		'name'           => 'wiki',
		'show_in_rest'   => true,
		'rest_namespace' => 'wp/v2',
		'rest_base'      => 'wiki',
	);
}
function get_taxonomy( $taxonomy ) {
	$bases = array(
		'wiki_category' => 'wiki-categories',
		'wiki_tag'      => 'wiki-tags',
	);
	if ( ! isset( $bases[ $taxonomy ] ) ) {
		return false;
	}
	return (object) array(
		'name'           => $taxonomy,
		'show_in_rest'   => true,
		'rest_namespace' => 'wp/v2',
		'rest_base'      => $bases[ $taxonomy ],
	);
}
function get_object_taxonomies( $_type ): array {
	return array( 'category', 'post_tag' );
}
function status_header( $code ): void {
	$GLOBALS['intel_status'] = (int) $code;
}
function nocache_headers(): void {}
function get_post( $post_id ) {
	return $GLOBALS['intel_posts'][ (int) $post_id ] ?? null;
}
function get_term( $term_id ) {
	foreach ( $GLOBALS['intel_terms'] as $term ) {
		if ( (int) $term_id === $term->term_id ) {
			return apply_filters( 'get_term', clone $term, $term->taxonomy );
		}
	}
	return null;
}
function get_post_meta( $post_id, $key = '', $_single = false ) {
	return $GLOBALS['intel_meta'][ (int) $post_id ][ $key ] ?? '';
}
function update_meta_cache( $_type, $_ids ): void {}
function get_query_var( $key ) {
	return $GLOBALS['intel_query_vars'][ $key ] ?? '';
}
function url_to_postid( $url ): int {
	foreach ( $GLOBALS['intel_posts'] as $post ) {
		if ( 'https://example.test/wiki/' . $post->post_name . '/' === $url ) {
			return $post->ID;
		}
	}
	return 0;
}
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ): void {
	add_filter( $hook, $callback, $priority, $accepted_args );
}
function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ): void {
	$GLOBALS['intel_filters'][ $hook ][ $priority ][] = compact( 'callback', 'accepted_args' );
}
function apply_filters( $hook, $value, ...$args ) {
	if ( empty( $GLOBALS['intel_filters'][ $hook ] ) ) {
		return $value;
	}
	ksort( $GLOBALS['intel_filters'][ $hook ] );
	foreach ( $GLOBALS['intel_filters'][ $hook ] as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			$value = call_user_func_array( $entry['callback'], array_slice( array_merge( array( $value ), $args ), 0, (int) $entry['accepted_args'] ) );
		}
	}
	return $value;
}

/**
 * Database double answering the term statistics and restricted-candidate queries.
 */
class wpdb {
	public string $posts              = 'wp_posts';
	public string $postmeta           = 'wp_postmeta';
	public string $term_taxonomy      = 'wp_term_taxonomy';
	public string $term_relationships = 'wp_term_relationships';

	public function prepare( string $query, ...$args ): string {
		return $query;
	}
	public function get_results( $query ): array {
		if ( ! str_contains( (string) $query, 'wiki_published' ) ) {
			return array();
		}
		// term_taxonomy_id 11: wiki-only tag; 12: tag shared with a published post.
		return array(
			(object) array( 'term_taxonomy_id' => 11, 'count' => 1, 'wiki_published' => 1, 'other' => 0 ),
			(object) array( 'term_taxonomy_id' => 12, 'count' => 3, 'wiki_published' => 1, 'other' => 2 ),
		);
	}
	public function get_col( $query ): array {
		if ( ! str_contains( (string) $query, 'meta_value LIKE' ) ) {
			return array();
		}
		return array( 456 );
	}
}

$GLOBALS['wpdb']             = new wpdb();
$GLOBALS['intel_filters']    = array();
$GLOBALS['intel_status']     = 200;
$GLOBALS['intel_query_vars'] = array();
$GLOBALS['intel_user']       = array();
$GLOBALS['intel_options']    = array(
	'intelligence_wiki_visibility' => 'private',
	'blog_public'                  => '1',
);
$GLOBALS['intel_posts']      = array(
	123 => new WP_Post( array( 'ID' => 123, 'post_name' => 'acme-merger-notes', 'post_title' => 'Acme merger notes' ) ),
	456 => new WP_Post( array( 'ID' => 456, 'post_name' => 'acme-incident', 'post_title' => 'Acme incident' ) ),
	789 => new WP_Post( array( 'ID' => 789, 'post_name' => 'hello-world', 'post_type' => 'post' ) ),
);
$GLOBALS['intel_meta']       = array(
	456 => array( '_intelligence_wiki_provenance' => array( array( 'provider' => 'slack', 'source_id' => 'thread-1', 'source_visibility' => 'internal' ) ) ),
);
$GLOBALS['intel_terms']      = array(
	new WP_Term( array( 'term_id' => 1, 'term_taxonomy_id' => 11, 'taxonomy' => 'post_tag', 'name' => 'acme-merger', 'slug' => 'acme-merger', 'count' => 1 ) ),
	new WP_Term( array( 'term_id' => 2, 'term_taxonomy_id' => 12, 'taxonomy' => 'post_tag', 'name' => 'news', 'slug' => 'news', 'count' => 3 ) ),
);

$root = dirname( __DIR__, 2 );
require_once $root . '/inc/class-intelligence-capabilities.php';
require_once $root . '/inc/class-intelligence-access-provenance.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-post-type.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-taxonomies.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-provenance.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-public-read-policy.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-private-access.php';

Intelligence_Wiki_Private_Access::register();

/**
 * Core-style route table: registered pattern => controller.
 */
$GLOBALS['intel_routes'] = array(
	'/wp/v2/wiki'                                                     => new WP_REST_Posts_Controller(),
	'/wp/v2/wiki/(?P<id>[\d]+)'                                       => new WP_REST_Posts_Controller(),
	'/wp/v2/wiki/(?P<parent>[\d]+)/revisions'                         => new WP_REST_Revisions_Controller(),
	'/wp/v2/wiki/(?P<id>[\d]+)/autosaves'                             => new WP_REST_Revisions_Controller(),
	'/wp/v2/posts'                                                    => new WP_REST_Posts_Controller(),
	'/wp/v2/tags'                                                     => new WP_REST_Terms_Controller(),
	'/wp/v2/tags/(?P<id>[\d]+)'                                       => new WP_REST_Terms_Controller(),
	'/wp/v2/wiki-tags'                                                => new WP_REST_Terms_Controller(),
	'/wp/v2/wiki-tags/(?P<id>[\d]+)'                                  => new WP_REST_Terms_Controller(),
	'/wp/v2/wiki-categories'                                          => new WP_REST_Terms_Controller(),
	'/wp/v2/wiki-categories/(?P<id>[\d]+)'                            => new WP_REST_Terms_Controller(),
	'/wp/v2/comments'                                                 => new WP_REST_Comments_Controller(),
	'/wp/v2/search'                                                   => new WP_REST_Search_Controller(),
	'/wp/v2/block-renderer/(?P<name>[a-z0-9-]+/[a-z0-9-]+)'           => new WP_REST_Block_Renderer_Controller(),
);

/**
 * Dispatch like WP_REST_Server::dispatch(): pre-dispatch filter, the
 * case-insensitive match from match_request_to_handler(), then
 * respond_to_request() filters. Returns a status code.
 */
function intel_dispatch( WP_REST_Request $request ): int {
	$result = apply_filters( 'rest_pre_dispatch', null, null, $request );
	if ( $result instanceof WP_Error ) {
		return (int) $result->data['status'];
	}

	foreach ( $GLOBALS['intel_routes'] as $route => $controller ) {
		if ( ! preg_match( '@^' . $route . '$@i', $request->get_route(), $matches ) ) {
			continue;
		}
		$request->set_url_params( array_filter( $matches, 'is_string', ARRAY_FILTER_USE_KEY ) );
		$handler  = array( 'callback' => array( $controller, 'callback' ) );
		$response = apply_filters( 'rest_request_before_callbacks', null, $handler, $request );
		$result   = apply_filters( 'rest_dispatch_request', $GLOBALS['intel_dispatch_override'] ?? null, $request, $route, $handler );
		if ( null === $result && isset( $GLOBALS['intel_callback'] ) ) {
			$GLOBALS['intel_callback_result'] = ( $GLOBALS['intel_callback'] )();
		}
		apply_filters( 'rest_request_after_callbacks', $response, $handler, $request );
		return $result instanceof WP_Error ? (int) $result->data['status'] : 200;
	}

	return 404;
}

function intel_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

function intel_wiki_route_spellings(): array {
	return array(
		'/wp/v2/wiki',
		'/wp/v2/wiki/',
		'/wp/v2/WIKI',
		'/wp/v2/Wiki/123',
		'/wp/v2/wIkI/123/',
		'/WP/V2/wiki/123',
		'/wp/v2/WiKi/123/revisions',
		'/wp/v2/wiki/123/AUTOSAVES',
	);
}

echo "=== wiki-core-lookups-read-policy-smoke ===\n";

// ---------------------------------------------------------------------
// Private wiki.
// ---------------------------------------------------------------------

$principals = array(
	'anonymous'  => array( array(), 401 ),
	'subscriber' => array( array( 'id' => 5, 'caps' => array( 'read' ) ), 403 ),
);

foreach ( $principals as $label => $principal ) {
	echo "\n[private wiki, {$label}: core REST]\n";
	$GLOBALS['intel_user'] = $principal[0];
	foreach ( intel_wiki_route_spellings() as $route ) {
		intel_assert( $principal[1] === intel_dispatch( new WP_REST_Request( 'GET', untrailingslashit( $route ) ) ), "GET {$route} is refused ({$principal[1]})" );
	}
	$matched = apply_filters( 'rest_dispatch_request', null, new WP_REST_Request( 'GET', '/unrelated/spelling' ), '/wp/v2/wiki/(?P<id>[\d]+)', array( 'callback' => array( new WP_REST_Posts_Controller(), 'callback' ) ) );
	intel_assert( $matched instanceof WP_Error, 'the matched wiki route is refused whatever the request spelling' );
	intel_assert( $principal[1] === intel_dispatch( new WP_REST_Request( 'GET', '/wp/v2/tags', array( 'post' => 123 ) ) ), 'GET /wp/v2/tags?post=<wiki id> is refused' );
	intel_assert( $principal[1] === intel_dispatch( new WP_REST_Request( 'GET', '/wp/v2/comments', array( 'post' => array( 123 ) ) ) ), 'GET /wp/v2/comments?post=<wiki id> is refused' );
	intel_assert( 404 === intel_dispatch( new WP_REST_Request( 'GET', '/wp/v2/tags/1' ) ), 'GET /wp/v2/tags/<wiki-only term> is not found' );
	intel_assert( 200 === intel_dispatch( new WP_REST_Request( 'GET', '/wp/v2/tags/2' ) ), 'GET /wp/v2/tags/<shared term> is served' );
	intel_assert( 200 === intel_dispatch( new WP_REST_Request( 'GET', '/wp/v2/tags', array( 'post' => 789 ) ) ), 'GET /wp/v2/tags?post=<post id> is served' );
	intel_assert( 200 === intel_dispatch( new WP_REST_Request( 'GET', '/wp/v2/posts' ) ), 'other REST routes stay open' );
	intel_assert( $principal[1] === intel_dispatch( new WP_REST_Request( 'GET', '/wp/v2/block-renderer/intelligence/wiki-tree' ) ), 'wiki block rendering over REST is refused' );
	$GLOBALS['intel_dispatch_override'] = array( 'cached' => true );
	intel_assert( $principal[1] === intel_dispatch( new WP_REST_Request( 'GET', '/wp/v2/WIKI' ) ), 'a result supplied by another dispatch filter does not bypass the wiki gate' );
	unset( $GLOBALS['intel_dispatch_override'] );
}

echo "\n[private wiki, anonymous: REST data layer]\n";
$GLOBALS['intel_user']    = array();
$GLOBALS['intel_is_rest'] = true;
$query                    = new WP_Query( array( 'post_type' => array( 'post', 'wiki' ), 'posts_per_page' => 10 ) );
$query->found_posts       = 3;
$kept                     = Intelligence_Wiki_Private_Access::filter_restricted_posts( array( get_post( 123 ), get_post( 456 ), get_post( 789 ) ), $query );
intel_assert( array( 789 ) === array_map( static fn( $post ): int => $post->ID, $kept ) && 1 === $query->found_posts, 'REST queries (search, embeds, missed routes) return no wiki posts' );
$GLOBALS['intel_is_rest'] = false;

echo "\n[private wiki, anonymous: terms]\n";
$apply_clauses = static fn( array $args ): string => apply_filters( 'terms_clauses', array( 'where' => '1=1' ), array( 'post_tag' ), $args )['where'];
intel_assert( str_contains( $apply_clauses( array() ), 'NOT IN (11)' ), 'term lists and searches leave out the wiki-only term' );
intel_assert( ! str_contains( $apply_clauses( array() ), '12' ), 'term lists keep terms shared with other content' );
intel_assert( str_contains( $apply_clauses( array( 'hide_empty' => true ) ), 'NOT IN (11)' ), 'taxonomy sitemaps (hide_empty) leave out the wiki-only term' );
intel_assert( str_contains( $apply_clauses( array( 'object_ids' => array( 123 ) ) ), 'NOT IN (11)' ), 'terms of a wiki post are not listed' );
intel_assert( 2 === get_term( 2 )->count, 'term counts exclude wiki posts' );
intel_assert( 0 === get_term( 1 )->count, 'wiki-only term reports no count' );

$GLOBALS['wp_query']                 = new WP_Query( array( 'tag' => 'acme-merger' ) );
$GLOBALS['wp_query']->main           = true;
$GLOBALS['wp_query']->is_tag         = true;
$GLOBALS['wp_query']->queried_object = get_term( 1 );
Intelligence_Wiki_Private_Access::handle_request();
intel_assert( $GLOBALS['wp_query']->is_404 && 404 === $GLOBALS['intel_status'], 'archive of a wiki-only term resolves to a 404' );

$GLOBALS['intel_status']             = 200;
$GLOBALS['wp_query']                 = new WP_Query( array( 'tag' => 'news' ) );
$GLOBALS['wp_query']->main           = true;
$GLOBALS['wp_query']->is_tag         = true;
$GLOBALS['wp_query']->queried_object = get_term( 2 );
Intelligence_Wiki_Private_Access::handle_request();
intel_assert( ! $GLOBALS['wp_query']->is_404 && 200 === $GLOBALS['intel_status'], 'archive of a shared term renders normally' );

$GLOBALS['intel_is_admin'] = true;
intel_assert( str_contains( $apply_clauses( array() ), 'NOT IN (11)' ), 'admin term lists (tag cloud, tag search) leave out the wiki-only term' );
intel_assert( '1=1' === $apply_clauses( array( 'get' => 'all', 'number' => 1 ) ), 'admin term lookups behind term writes (term_exists, get_term_by) are untouched' );
intel_assert( '1=1' === $apply_clauses( array( 'get' => 'all', 'fields' => 'id=>parent' ) ), 'the cached term hierarchy is built from every term' );
$GLOBALS['intel_is_admin'] = false;
intel_assert( '1=1' === $apply_clauses( array( 'fields' => 'id=>parent' ) ), 'front-end term hierarchy lookups are untouched' );
$GLOBALS['intel_is_rest']  = true;
intel_assert( str_contains( $apply_clauses( array() ), 'NOT IN (11)' ), 'term queries in other REST callbacks (block renderer, rendered content) leave out the wiki-only term' );
intel_assert( '1=1' === $apply_clauses( array( 'get' => 'all', 'number' => 1 ) ), 'REST term lookups behind term writes are untouched' );
$GLOBALS['intel_callback'] = static fn(): string => apply_filters( 'terms_clauses', array( 'where' => '1=1' ), array( 'post_tag' ), array() )['where'];
intel_assert( 200 === intel_dispatch( new WP_REST_Request( 'GET', '/wp/v2/tags', array( 'search' => 'acme' ) ) ) && str_contains( $GLOBALS['intel_callback_result'], 'NOT IN (11)' ), 'GET /wp/v2/tags?search= leaves out the wiki-only term' );
intel_assert( 200 === intel_dispatch( new WP_REST_Request( 'GET', '/wp/v2/search', array( 'type' => 'term', 'search' => 'acme' ) ) ) && str_contains( $GLOBALS['intel_callback_result'], 'NOT IN (11)' ), 'GET /wp/v2/search?type=term leaves out the wiki-only term' );
intel_dispatch( new WP_REST_Request( 'POST', '/wp/v2/tags', array( 'name' => 'acme-merger' ) ) );
intel_assert( '1=1' === $GLOBALS['intel_callback_result'], 'term writes over REST keep seeing every term' );
intel_assert( str_contains( $apply_clauses( array() ), 'NOT IN (11)' ), 'term filtering resumes after the term REST write callback' );
unset( $GLOBALS['intel_callback'] );
$GLOBALS['intel_is_rest'] = false;

$wiki_tax_clause = "tt.taxonomy NOT IN ('wiki_category','wiki_tag')";
$wiki_tax_routes = array( '/wp/v2/wiki-tags', '/wp/v2/wiki-tags/', '/wp/v2/WIKI-TAGS', '/wp/v2/wiki-tags/3', '/wp/v2/Wiki-Categories', '/wp/v2/wiki-categories/4/' );
$sitemap_taxes   = array( 'category' => 1, 'post_tag' => 1, 'wiki_category' => 1, 'wiki_tag' => 1 );
foreach ( $principals as $label => $principal ) {
	echo "\n[private wiki, {$label}: wiki taxonomies]\n";
	$GLOBALS['intel_user'] = $principal[0];
	foreach ( $wiki_tax_routes as $route ) {
		intel_assert( $principal[1] === intel_dispatch( new WP_REST_Request( 'GET', untrailingslashit( $route ) ) ), "GET {$route} is refused ({$principal[1]})" );
	}
	$matched = apply_filters( 'rest_dispatch_request', null, new WP_REST_Request( 'GET', '/unrelated/spelling' ), '/wp/v2/wiki-tags/(?P<id>[\d]+)', array( 'callback' => array( new WP_REST_Terms_Controller(), 'callback' ) ) );
	intel_assert( $matched instanceof WP_Error, 'the matched wiki taxonomy route is refused whatever the request spelling' );

	$tax_clauses = static fn( array $taxonomies ): string => apply_filters( 'terms_clauses', array( 'where' => '1=1' ), $taxonomies, array() )['where'];
	intel_assert( str_contains( $tax_clauses( array( 'wiki_tag' ) ), $wiki_tax_clause ), 'wiki_tag term queries return no terms' );
	intel_assert( str_contains( $tax_clauses( array( 'wiki_category', 'category' ) ), $wiki_tax_clause ), 'mixed term queries leave out wiki_category terms' );
	intel_assert( str_contains( $tax_clauses( array() ), $wiki_tax_clause ), 'all-taxonomy term queries leave out wiki terms' );
	intel_assert( ! str_contains( $tax_clauses( array( 'post_tag' ) ), 'wiki_tag' ), 'core-only term queries are not touched by the wiki taxonomy clause' );

	$GLOBALS['intel_is_rest']  = true;
	$GLOBALS['intel_callback'] = static fn(): string => apply_filters( 'terms_clauses', array( 'where' => '1=1' ), array( 'post_tag', 'wiki_tag', 'wiki_category' ), array() )['where'];
	intel_assert( 200 === intel_dispatch( new WP_REST_Request( 'GET', '/wp/v2/search', array( 'type' => 'term', 'search' => 'acme' ) ) ) && str_contains( $GLOBALS['intel_callback_result'], $wiki_tax_clause ), 'GET /wp/v2/search?type=term leaves out wiki terms' );
	$GLOBALS['intel_callback'] = static fn(): string => apply_filters( 'terms_clauses', array( 'where' => '1=1' ), array( 'wiki_tag' ), array( 'hide_empty' => true ) )['where'];
	foreach ( array( 'core/tag-cloud', 'core/categories' ) as $block ) {
		foreach ( array( 'GET', 'POST' ) as $method ) {
			intel_assert( 200 === intel_dispatch( new WP_REST_Request( $method, '/wp/v2/block-renderer/' . $block, array( 'attributes' => array( 'taxonomy' => 'wiki_tag' ) ) ) ) && str_contains( $GLOBALS['intel_callback_result'], $wiki_tax_clause ), "{$method} block-renderer/{$block} lists no wiki terms" );
		}
	}
	$GLOBALS['intel_callback'] = static fn(): string => apply_filters( 'terms_clauses', array( 'where' => '1=1' ), array( 'wiki_category' ), array( 'hierarchical' => true ) )['where'];
	intel_assert( 200 === intel_dispatch( new WP_REST_Request( 'POST', '/wp/v2/posts', array( 'content' => '<!-- wp:categories {"taxonomy":"wiki_category"} /-->' ) ) ) && str_contains( $GLOBALS['intel_callback_result'], $wiki_tax_clause ), 'blocks rendered in a REST post response list no wiki terms' );
	unset( $GLOBALS['intel_callback'] );
	$GLOBALS['intel_is_rest'] = false;

	$GLOBALS['intel_is_admin'] = true;
	intel_assert( str_contains( $tax_clauses( array( 'wiki_tag' ) ), $wiki_tax_clause ), 'admin tag cloud and tag search list no wiki terms' );
	$GLOBALS['intel_is_admin'] = false;

	foreach ( array( 'query var' => array( 'wiki_tag' => 'acme-merger' ), 'taxonomy + term' => array( 'taxonomy' => 'wiki_category', 'term' => 'acme' ) ) as $shape => $vars ) {
		$GLOBALS['intel_status'] = 200;
		$GLOBALS['wp_query']     = new WP_Query( $vars );
		$GLOBALS['wp_query']->main   = true;
		$GLOBALS['wp_query']->is_tax = true;
		Intelligence_Wiki_Private_Access::filter_main_query( $GLOBALS['wp_query'] );
		intel_assert( array( 0 ) === $GLOBALS['wp_query']->get( 'post__in' ), "wiki term archive ({$shape}) loads no posts" );
		Intelligence_Wiki_Private_Access::handle_request();
		intel_assert( $GLOBALS['wp_query']->is_404 && 404 === $GLOBALS['intel_status'], "wiki term archive ({$shape}) resolves to a 404" );
	}
	$GLOBALS['intel_status'] = 200;

	$GLOBALS['wp_query']                 = new WP_Query( array() );
	$GLOBALS['wp_query']->main           = true;
	$GLOBALS['wp_query']->is_tax         = true;
	$GLOBALS['wp_query']->queried_object = new WP_Term( array( 'term_id' => 3, 'term_taxonomy_id' => 33, 'taxonomy' => 'wiki_tag', 'name' => 'acme', 'slug' => 'acme', 'count' => 1 ) );
	Intelligence_Wiki_Private_Access::handle_request();
	intel_assert( $GLOBALS['wp_query']->is_404, 'a queried wiki term resolves to a 404 even if the query vars were rewritten' );
	$GLOBALS['intel_status'] = 200;

	$kept_taxes = apply_filters( 'wp_sitemaps_taxonomies', $sitemap_taxes );
	intel_assert( array( 'category', 'post_tag' ) === array_keys( $kept_taxes ), 'wiki taxonomies are dropped from taxonomy sitemaps' );
}

echo "\n[private wiki, editor]\n";
$GLOBALS['intel_user'] = array( 'id' => 7, 'caps' => array( 'read', 'edit_pages', 'read_private_pages' ) );
foreach ( array( '/wp/v2/wiki', '/wp/v2/WIKI', '/wp/v2/Wiki/123', '/wp/v2/wiki/123/revisions' ) as $route ) {
	intel_assert( 200 === intel_dispatch( new WP_REST_Request( 'GET', $route ) ), "editor GET {$route} is served" );
}
intel_assert( 200 === intel_dispatch( new WP_REST_Request( 'GET', '/wp/v2/tags/1' ) ), 'editor reads the wiki-only term' );
intel_assert( '1=1' === $apply_clauses( array() ), 'editor term lists are untouched' );
intel_assert( 1 === get_term( 1 )->count, 'editor term counts are untouched' );
foreach ( $wiki_tax_routes as $route ) {
	intel_assert( 200 === intel_dispatch( new WP_REST_Request( 'GET', untrailingslashit( $route ) ) ), "editor GET {$route} is served" );
}
intel_assert( '1=1' === apply_filters( 'terms_clauses', array( 'where' => '1=1' ), array( 'wiki_tag' ), array() )['where'], 'editor wiki term lists are untouched' );
$GLOBALS['wp_query']         = new WP_Query( array( 'wiki_tag' => 'acme-merger' ) );
$GLOBALS['wp_query']->main   = true;
$GLOBALS['wp_query']->is_tax = true;
Intelligence_Wiki_Private_Access::filter_main_query( $GLOBALS['wp_query'] );
intel_assert( '' === $GLOBALS['wp_query']->get( 'post__in' ), 'editor wiki term archive is not emptied' );
intel_assert( 'wiki' === $GLOBALS['wp_query']->get( 'post_type' ), 'editor wiki term archive lists wiki posts' );

// ---------------------------------------------------------------------
// Public wiki.
// ---------------------------------------------------------------------

$GLOBALS['intel_options']['intelligence_wiki_visibility'] = 'public';
Intelligence_Wiki_Private_Access::reset_cache();

echo "\n[public wiki, anonymous]\n";
$GLOBALS['intel_user'] = array();
foreach ( array( '/wp/v2/wiki/456', '/wp/v2/WIKI/456', '/wp/v2/Wiki/456/', '/wp/v2/wIkI/456/revisions' ) as $route ) {
	intel_assert( 401 === intel_dispatch( new WP_REST_Request( 'GET', untrailingslashit( $route ) ) ), "GET {$route} (restricted page) is refused" );
}
intel_assert( 200 === intel_dispatch( new WP_REST_Request( 'GET', '/wp/v2/WIKI/123' ) ), 'mixed-case GET of a readable page is served' );
intel_assert( 401 === intel_dispatch( new WP_REST_Request( 'GET', '/wp/v2/tags', array( 'post' => 456 ) ) ), 'GET /wp/v2/tags?post=<restricted id> is refused' );
intel_assert( '1=1' === $apply_clauses( array() ), 'public wiki term lists are untouched' );
foreach ( $wiki_tax_routes as $route ) {
	intel_assert( 200 === intel_dispatch( new WP_REST_Request( 'GET', untrailingslashit( $route ) ) ), "public wiki GET {$route} is served" );
}
intel_assert( '1=1' === apply_filters( 'terms_clauses', array( 'where' => '1=1' ), array( 'wiki_tag' ), array() )['where'], 'public wiki term lists keep wiki terms' );
intel_assert( $sitemap_taxes === apply_filters( 'wp_sitemaps_taxonomies', $sitemap_taxes ), 'public wiki keeps wiki taxonomies in sitemaps' );

$GLOBALS['intel_query_vars'] = array( 'p' => 456 );
intel_assert( false === apply_filters( 'redirect_canonical', 'https://example.test/wiki/acme-incident/', 'https://example.test/?p=456' ), '?p=<restricted id> issues no redirect' );
$GLOBALS['intel_query_vars'] = array();
intel_assert( false === apply_filters( 'redirect_canonical', 'https://example.test/wiki/acme-incident/', 'https://example.test/acme-inc' ), '404 permalink guesses never redirect to a restricted page' );
$GLOBALS['intel_query_vars'] = array( 'p' => 123 );
intel_assert( 'https://example.test/wiki/acme-merger-notes/' === apply_filters( 'redirect_canonical', 'https://example.test/wiki/acme-merger-notes/', 'https://example.test/?p=123' ), '?p=<readable id> still redirects' );
$GLOBALS['intel_query_vars'] = array();
intel_assert( 0 === apply_filters( 'old_slug_redirect_post_id', 456 ) && 123 === apply_filters( 'old_slug_redirect_post_id', 123 ), 'old slugs never redirect to a restricted page' );

$where = apply_filters( 'get_previous_post_where', 'WHERE p.post_type = \'wiki\'', false, '', 'category', get_post( 123 ) );
intel_assert( str_contains( $where, 'p.ID NOT IN (456)' ), 'previous post link skips the restricted page' );
$where = apply_filters( 'get_next_post_where', 'WHERE p.post_type = \'wiki\'', false, '', 'category', get_post( 123 ) );
intel_assert( str_contains( $where, 'p.ID NOT IN (456)' ), 'next post link skips the restricted page' );
$where = apply_filters( 'get_next_post_where', 'WHERE p.post_type = \'post\'', false, '', 'category', get_post( 789 ) );
intel_assert( 'WHERE p.post_type = \'post\'' === $where, 'adjacent links of other post types are untouched' );

echo "\n[public wiki, contributor in admin]\n";
$GLOBALS['intel_user']     = array( 'id' => 9, 'caps' => array( 'read', 'edit_posts' ) );
$GLOBALS['intel_is_admin'] = true;
$links                     = apply_filters(
	'wp_link_query',
	array(
		array( 'ID' => 123, 'title' => 'Acme merger notes' ),
		array( 'ID' => 456, 'title' => 'Acme incident' ),
		array( 'ID' => 789, 'title' => 'Hello world' ),
	),
	array()
);
intel_assert( array( 123, 789 ) === array_column( $links, 'ID' ), 'editor link search skips the restricted page' );
$admin_query = new WP_Query( array( 'post_type' => 'wiki' ) );
$kept        = Intelligence_Wiki_Private_Access::filter_restricted_posts( array( get_post( 123 ), get_post( 456 ) ), $admin_query );
intel_assert( array( 123 ) === array_map( static fn( $post ): int => $post->ID, $kept ), 'admin-context queries drop the restricted page' );
$GLOBALS['intel_is_admin'] = false;

echo "\n[public wiki, editor]\n";
$GLOBALS['intel_user'] = array( 'id' => 7, 'caps' => array( 'read', 'edit_pages', 'read_private_pages' ) );
Intelligence_Wiki_Private_Access::reset_cache();
intel_assert( 200 === intel_dispatch( new WP_REST_Request( 'GET', '/wp/v2/WIKI/456' ) ), 'editor reads the restricted page' );
$GLOBALS['intel_query_vars'] = array( 'p' => 456 );
intel_assert( 'https://example.test/wiki/acme-incident/' === apply_filters( 'redirect_canonical', 'https://example.test/wiki/acme-incident/', '' ), 'editor still gets the canonical redirect' );
$GLOBALS['intel_query_vars'] = array();
$where                       = apply_filters( 'get_next_post_where', 'WHERE 1=1', false, '', 'category', get_post( 123 ) );
intel_assert( 'WHERE 1=1' === $where, 'editor adjacent links are untouched' );

echo "\nAll wiki core lookup read policy smoke tests passed.\n";
