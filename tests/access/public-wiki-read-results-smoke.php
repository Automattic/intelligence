<?php
/**
 * Smoke: public wiki read results apply the published-status and
 * source-provenance read policy.
 *
 * With `intelligence_wiki_visibility=public`, a published page citing only
 * public sources (page 21) sits next to a published page citing a
 * source-restricted record (page 22, marker "zephyr") and a draft page
 * (page 23, marker "quokka") under the `acme` root. Anonymous callers of
 * corpus-retrieve (lexical and extension results), wiki-brain-recent-signals,
 * wiki-tree, wiki-timeline, and wiki-chronology, plus `/wp/v2/wiki/<id>` and
 * the `/wiki/<path>/` front end, must not receive either marker or the
 * restricted provenance, while page 21 still appears. Anonymous
 * `wiki-timeline materialize=true` writes nothing. Editors keep full results.
 *
 *   php tests/access/public-wiki-read-results-smoke.php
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
	public string $post_type = 'wiki';
	public string $post_title;
	public string $post_name;
	public string $post_status = 'publish';
	public int $post_parent;
	public string $post_content;
	public int $post_author          = 1;
	public string $post_modified     = '2026-05-01 12:00:00';
	public string $post_modified_gmt = '2026-05-01 12:00:00';
	public string $post_date         = '2026-05-01 12:00:00';
	public string $post_date_gmt     = '2026-05-01 12:00:00';
	public int $menu_order           = 0;

	public function __construct( array $data ) {
		foreach ( $data as $key => $value ) {
			$this->{$key} = $value;
		}
	}
}

class WP_Error {
	private string $code;
	private string $message;
	public array $data;
	public function __construct( string $code = '', string $message = '', $data = array() ) {
		$this->code    = $code;
		$this->message = $message;
		$this->data    = (array) $data;
	}
	public function get_error_code(): string {
		return $this->code;
	}
	public function get_error_message(): string {
		return $this->message;
	}
}

class WP_Query {
	public array $posts      = array();
	public int $found_posts  = 0;
	public int $max_num_pages = 1;
	public array $vars       = array();
	public bool $main        = false;
	public bool $singular    = false;
	public bool $is_404      = false;
	public bool $is_feed     = false;
	public bool $is_embed    = false;
	public $post             = null;
	public int $post_count   = 0;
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
}

class WP_REST_Request {
	private string $route;
	public function __construct( string $route ) {
		$this->route = $route;
	}
	public function get_route(): string {
		return $this->route;
	}
}

function __( $text, $_domain = 'default' ) {
	return $text;
}
function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}
function is_admin(): bool {
	return false;
}
function sanitize_title( $title ): string {
	return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( trim( (string) $title ) ) ), '-' );
}
function sanitize_key( $key ): string {
	return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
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
function wp_trim_words( $text, $_count = 55, $_more = null ): string {
	return (string) $text;
}
function current_time( $_type ): string {
	return '2026-05-01 12:00:00';
}
function dbDelta( $_sql ): void {}
function post_type_exists( $_type ): bool {
	return true;
}
function has_blocks( $_content ): bool {
	return false;
}
function do_blocks( $content ): string {
	return (string) $content;
}
function get_post_stati(): array {
	return array(
		'publish' => 'publish',
		'draft'   => 'draft',
		'private' => 'private',
	);
}
function get_object_taxonomies( $_type ): array {
	return array();
}
function wp_get_object_terms( $_id, $_taxonomies ): array {
	return array();
}
function get_permalink( $post_id ): string {
	return 'https://example.test/wiki/' . (int) $post_id;
}
function get_option( $key, $default_value = false ) {
	return $GLOBALS['intel_options'][ $key ] ?? $default_value;
}
function update_option( $key, $value, $_autoload = null ): bool {
	$GLOBALS['intel_options'][ $key ] = $value;
	return true;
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
function status_header( $code ): void {
	$GLOBALS['intel_status'] = (int) $code;
}
function nocache_headers(): void {}
function get_post( $post_id ) {
	return $GLOBALS['intel_posts'][ (int) $post_id ] ?? null;
}
function get_page_by_path( $path, $_output = null, $_type = 'wiki' ) {
	foreach ( $GLOBALS['intel_posts'] as $post ) {
		if ( 0 === $post->post_parent && $path === $post->post_name ) {
			return $post;
		}
	}
	return null;
}
function get_post_meta( $post_id, $key = '', $_single = false ) {
	return $GLOBALS['intel_meta'][ (int) $post_id ][ $key ] ?? '';
}
function update_post_meta( $post_id, $key, $value ): bool {
	$GLOBALS['intel_meta'][ (int) $post_id ][ $key ] = $value;
	return true;
}
function intel_public_results_status_matches( WP_Post $post, $status ): bool {
	return 'any' === $status || in_array( $post->post_status, (array) $status, true );
}
function get_posts( array $args = array() ): array {
	$query   = strtolower( (string) ( $args['s'] ?? '' ) );
	$status  = $args['post_status'] ?? 'publish';
	$limit   = (int) ( $args['posts_per_page'] ?? 20 );
	$include = array_map( 'intval', (array) ( $args['post__in'] ?? array() ) );
	$out     = array();
	foreach ( $GLOBALS['intel_posts'] as $post ) {
		if ( ! intel_public_results_status_matches( $post, $status ) ) {
			continue;
		}
		if ( ! empty( $include ) && ! in_array( $post->ID, $include, true ) ) {
			continue;
		}
		if ( isset( $args['post_parent__in'] ) && ! in_array( $post->post_parent, array_map( 'intval', (array) $args['post_parent__in'] ), true ) ) {
			continue;
		}
		if ( '' !== $query && false === strpos( strtolower( $post->post_title . ' ' . $post->post_content ), $query ) ) {
			continue;
		}
		$out[] = $post;
		if ( $limit > 0 && count( $out ) >= $limit ) {
			break;
		}
	}
	return 'ids' === ( $args['fields'] ?? '' ) ? array_map( static fn( $post ): int => $post->ID, $out ) : $out;
}
function add_action( $_hook, $_callback, $_priority = 10, $_accepted_args = 1 ): void {}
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
 * In-memory posts, postmeta, and timeline table.
 */
class Intelligence_Public_Results_Test_WPDB {
	public string $prefix     = 'wp_';
	public string $posts      = 'wp_posts';
	public string $postmeta   = 'wp_postmeta';
	public string $last_error = '';
	public array $timeline    = array();
	public int $writes        = 0;
	private int $next_id      = 1;

	public function get_charset_collate(): string {
		return '';
	}
	public function prepare( string $query, ...$args ): array {
		if ( 1 === count( $args ) && is_array( $args[0] ) ) {
			$args = $args[0];
		}
		return array(
			'query' => $query,
			'args'  => $args,
		);
	}
	public function insert( string $_table, array $data ): bool {
		++$this->writes;
		$data['id']       = $this->next_id++;
		$this->timeline[] = $data;
		return true;
	}
	public function update( string $_table, array $data, array $where ): bool {
		++$this->writes;
		foreach ( $this->timeline as &$row ) {
			if ( (int) $row['id'] === (int) $where['id'] ) {
				$row = array_merge( $row, $data );
			}
		}
		return true;
	}
	public function get_var( $_prepared ) {
		return 0;
	}
	public function get_row( $prepared, $_output = ARRAY_A ) {
		foreach ( $this->timeline as $row ) {
			if ( $row['root_slug'] === $prepared['args'][0] && $row['event_key'] === $prepared['args'][1] ) {
				return $row;
			}
		}
		return null;
	}
	public function get_results( $prepared, $_output = null ): array {
		$query = $prepared['query'];
		$args  = $prepared['args'];
		if ( str_contains( $query, 'timeline_events' ) ) {
			return $this->timeline;
		}
		if ( str_contains( $query, 'wp_postmeta' ) && ! str_contains( $query, 'p.post_parent' ) ) {
			return array();
		}
		if ( str_contains( $query, 'p.post_parent' ) ) {
			// Tree rows: honor the status clause and the scoped parent filters.
			$status = 'any';
			foreach ( $args as $arg ) {
				if ( is_string( $arg ) && isset( get_post_stati()[ $arg ] ) ) {
					$status = $arg;
				}
			}
			$rows = array();
			foreach ( $GLOBALS['intel_posts'] as $post ) {
				if ( ! intel_public_results_status_matches( $post, $status ) ) {
					continue;
				}
				$rows[] = (object) array(
					'ID'          => $post->ID,
					'post_parent' => $post->post_parent,
					'post_name'   => $post->post_name,
					'post_title'  => $post->post_title,
					'post_status' => $post->post_status,
				);
			}
			return $rows;
		}
		// Chronology projection rows.
		$rows = array();
		foreach ( $args as $id ) {
			$post = $GLOBALS['intel_posts'][ (int) $id ] ?? null;
			if ( $post ) {
				$rows[] = (object) array(
					'ID'                => $post->ID,
					'post_title'        => $post->post_title,
					'post_name'         => $post->post_name,
					'post_parent'       => $post->post_parent,
					'post_status'       => $post->post_status,
					'post_date_gmt'     => $post->post_date_gmt,
					'post_modified_gmt' => $post->post_modified_gmt,
				);
			}
		}
		return $rows;
	}
}

$GLOBALS['wpdb']          = new Intelligence_Public_Results_Test_WPDB();
$GLOBALS['intel_filters'] = array();
$GLOBALS['intel_meta']    = array();
$GLOBALS['intel_status']  = 200;
$GLOBALS['intel_options'] = array(
	'intelligence_wiki_visibility' => 'public',
	'blog_public'                  => '1',
);
$GLOBALS['intel_user']    = array();
$GLOBALS['intel_posts']   = array(
	20 => new WP_Post( array( 'ID' => 20, 'post_title' => 'Acme', 'post_name' => 'acme', 'post_parent' => 0, 'post_content' => 'Acme root.' ) ),
	21 => new WP_Post( array( 'ID' => 21, 'post_title' => 'Acme Public Roadmap Launched', 'post_name' => 'public-roadmap', 'post_parent' => 20, 'post_content' => 'Acme launched the public roadmap in production.' ) ),
	22 => new WP_Post( array( 'ID' => 22, 'post_title' => 'Acme Zephyr Acquisition Launched', 'post_name' => 'zephyr-acquisition', 'post_parent' => 20, 'post_content' => 'Acme launched the Zephyr acquisition in production.' ) ),
	23 => new WP_Post( array( 'ID' => 23, 'post_title' => 'Acme Quokka Draft Launched', 'post_name' => 'quokka-draft', 'post_parent' => 20, 'post_status' => 'draft', 'post_content' => 'Acme launched the Quokka draft in production.' ) ),
);

$root = dirname( __DIR__, 2 );
require_once $root . '/inc/class-intelligence-capabilities.php';
require_once $root . '/inc/class-intelligence-access-provenance.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-post-type.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-roots.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-provenance.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-brains.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-public-read-policy.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-private-access.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-timeline-store.php';
require_once $root . '/inc/abilities/wiki/class-wiki-ability-base.php';
require_once $root . '/inc/abilities/wiki/class-wiki-helpers.php';
require_once $root . '/inc/abilities/class-corpus-retrieve-ability.php';
require_once $root . '/inc/abilities/wiki/class-wiki-chronology-ability.php';
require_once $root . '/inc/abilities/wiki/class-wiki-brain-recent-signals-ability.php';
require_once $root . '/inc/abilities/wiki/class-wiki-tree-ability.php';
require_once $root . '/inc/abilities/wiki/class-wiki-timeline-ability.php';

function intel_public_results_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

echo "=== public-wiki-read-results-smoke ===\n";

add_filter(
	'intelligence_wiki_roots',
	static function ( array $roots ): array {
		$roots['acme'] = array(
			'slug'          => 'acme',
			'display_title' => 'Acme',
			'type'          => 'domain',
		);
		return $roots;
	}
);

foreach ( array( 21, 22, 23 ) as $page_id ) {
	update_post_meta( $page_id, '_datamachine_source_url', 'https://example.test/source/' . $page_id );
}
Intelligence_Wiki_Provenance::upsert_source( 21, array( 'provider' => 'docs', 'source_id' => 'public-1', 'title' => 'Public roadmap', 'source_visibility' => 'public' ) );
Intelligence_Wiki_Provenance::upsert_source( 22, array( 'provider' => 'slack', 'source_id' => 'private-thread-9', 'url' => 'https://example.test/private/thread-9', 'title' => 'Private thread', 'quote' => 'internal note', 'source_visibility' => 'source-restricted' ) );

// Extension retrieval results referencing each page plus a non-wiki result
// carrying restricted source records.
$GLOBALS['intel_extension_results'] = false;
add_filter(
	'intelligence_corpus_retrieve_results',
	static function ( $result ) {
		if ( ! $GLOBALS['intel_extension_results'] ) {
			return $result;
		}
		$wiki = static fn( int $id, string $title ): array => array(
			'id'       => 'wiki:' . $id,
			'corpus'   => 'wiki',
			'document' => array(
				'id'    => (string) $id,
				'type'  => 'wiki',
				'title' => $title,
			),
			'metadata' => array( 'sources' => Intelligence_Wiki_Provenance::get_sources( $id ) ),
		);
		return array(
			'results' => array(
				$wiki( 21, 'Acme Public Roadmap' ),
				$wiki( 22, 'Acme Zephyr Acquisition' ),
				$wiki( 23, 'Acme Quokka Draft' ),
				array(
					'id'        => 'chunk:7',
					'corpus'    => 'docs',
					'document'  => array( 'type' => 'doc', 'title' => 'Chunk citing Zephyr' ),
					'citations' => array( array( 'source' => array( 'source_id' => 'private-thread-9', 'source_visibility' => 'source-restricted' ) ) ),
				),
				array(
					'id'        => 'chunk:8',
					'corpus'    => 'docs',
					'document'  => array( 'type' => 'doc', 'title' => 'Chunk citing a Quokka page' ),
					'citations' => array( array( 'document' => array( 'type' => 'wiki', 'id' => '23' ) ) ),
				),
			),
			'count'   => 5,
		);
	}
);

$abilities = array(
	'corpus-retrieve lexical'   => static fn() => Intelligence_Corpus_Retrieve_Ability::execute( array( 'query' => 'launched', 'status' => 'any' ) ),
	'corpus-retrieve extension' => static function () {
		$GLOBALS['intel_extension_results'] = true;
		$result                             = Intelligence_Corpus_Retrieve_Ability::execute( array( 'query' => 'launched' ) );
		$GLOBALS['intel_extension_results'] = false;
		return $result;
	},
	'wiki-brain-recent-signals' => static fn() => Intelligence_Wiki_Brain_Recent_Signals_Ability::execute( array( 'root' => 'acme', 'since' => '2026-04-01', 'until' => '2026-05-31', 'status' => 'any', 'include_graph' => false ) ),
	'wiki-tree'                 => static fn() => Intelligence_Wiki_Tree_Ability::execute( array( 'status' => 'any' ) ),
	'wiki-timeline'             => static fn() => Intelligence_Wiki_Timeline_Ability::execute( array( 'root' => 'acme', 'since' => '2026-01-01', 'until' => '2026-12-31', 'group' => 'month' ) ),
	'wiki-chronology'           => static fn() => Intelligence_Wiki_Chronology_Ability::execute( array( 'since' => '2026-04-01', 'until' => '2026-05-31', 'mode' => 'any', 'status' => 'any' ) ),
);

$restricted_markers = array( 'zephyr', 'quokka', 'private-thread-9', 'example.test/private', 'internal note', '"source_visibility":"source-restricted"' );
$exposed_markers    = static function ( $value ) use ( $restricted_markers ): array {
	$json = strtolower( (string) json_encode( $value, JSON_UNESCAPED_SLASHES ) );
	return array_values( array_filter( $restricted_markers, static fn( string $marker ): bool => str_contains( $json, $marker ) ) );
};
$shows_public_page  = static fn( $value ): bool => str_contains( strtolower( (string) json_encode( $value ) ), 'public roadmap' );

echo "\n[editor materializes the timeline]\n";
$GLOBALS['intel_user'] = array( 'id' => 7, 'caps' => array( 'read', 'edit_pages' ) );
$materialized          = Intelligence_Wiki_Timeline_Ability::execute( array( 'root' => 'acme', 'since' => '2026-01-01', 'until' => '2026-12-31', 'group' => 'month', 'materialize' => true ) );
intel_public_results_assert( 2 === ( $materialized['materialized']['written'] ?? 0 ), 'editor materialize writes events for published pages' );
intel_public_results_assert( 2 === ( $materialized['total'] ?? 0 ), 'editor timeline reads every stored event' );

echo "\n[anonymous public reads]\n";
$GLOBALS['intel_user'] = array();
intel_public_results_assert( Intelligence_Wiki_Public_Read_Policy::can_use_public_read_ability(), 'public read abilities are available to anonymous callers' );
foreach ( $abilities as $label => $ability ) {
	$result = $ability();
	intel_public_results_assert( ! empty( $result['success'] ), "{$label} succeeds" );
	intel_public_results_assert( array() === $exposed_markers( $result ), "{$label} omits restricted and unpublished pages and provenance" );
	intel_public_results_assert( $shows_public_page( $result ), "{$label} still returns the published public page" );
}

$extension = $abilities['corpus-retrieve extension']();
intel_public_results_assert( 1 === $extension['count'] && 'wiki:21' === ( $extension['results'][0]['id'] ?? '' ), 'extension results keep only the readable wiki result' );
intel_public_results_assert( ! isset( $extension['diagnostics']['exclusions']['read_restricted'] ), 'extension results do not report an omitted count to anonymous callers' );

$timeline = $abilities['wiki-timeline']();
intel_public_results_assert( ! isset( $timeline['omitted'] ) && ! isset( $timeline['diagnostics'] ), 'timeline does not report omissions to anonymous callers' );

$writes  = $GLOBALS['wpdb']->writes;
$anon_mt = Intelligence_Wiki_Timeline_Ability::execute( array( 'root' => 'acme', 'since' => '2026-01-01', 'until' => '2026-12-31', 'group' => 'month', 'materialize' => true ) );
intel_public_results_assert( $writes === $GLOBALS['wpdb']->writes, 'anonymous materialize=true writes nothing' );
intel_public_results_assert( true === ( $anon_mt['materialized']['skipped'] ?? false ) && ! isset( $anon_mt['materialized']['written'] ), 'anonymous materialize=true reports the skip' );
intel_public_results_assert( array() === $exposed_markers( $anon_mt ), 'anonymous materialize=true response omits restricted events' );

echo "\n[anonymous core REST and front end]\n";
$rest = Intelligence_Wiki_Private_Access::filter_rest_dispatch( null, null, new WP_REST_Request( '/wp/v2/wiki/22' ) );
intel_public_results_assert( $rest instanceof WP_Error && 401 === ( $rest->data['status'] ?? 0 ), 'GET /wp/v2/wiki/<restricted id> is refused' );
$rest = Intelligence_Wiki_Private_Access::filter_rest_dispatch( null, null, new WP_REST_Request( '/wp/v2/wiki/22/revisions' ) );
intel_public_results_assert( $rest instanceof WP_Error, 'nested /wp/v2/wiki/<restricted id> routes are refused' );
intel_public_results_assert( null === Intelligence_Wiki_Private_Access::filter_rest_dispatch( null, null, new WP_REST_Request( '/wp/v2/wiki/21' ) ), 'GET /wp/v2/wiki/<public id> is served' );
intel_public_results_assert( null === Intelligence_Wiki_Private_Access::filter_rest_dispatch( null, null, new WP_REST_Request( '/wp/v2/pages/22' ) ), 'other REST routes are untouched' );

$listing              = new WP_Query( array( 'post_type' => 'wiki', 'posts_per_page' => 10 ) );
$listing->found_posts = 2;
$listed               = Intelligence_Wiki_Private_Access::filter_restricted_posts( array( get_post( 21 ), get_post( 22 ) ), $listing );
intel_public_results_assert( array( 21 ) === array_map( static fn( $post ): int => $post->ID, $listed ) && 1 === $listing->found_posts, 'wiki queries (list, feed, search, sitemap, REST list) drop the restricted page' );

$GLOBALS['wp_query']         = new WP_Query( array( 'post_type' => 'wiki', 'wiki' => 'acme/zephyr-acquisition' ) );
$GLOBALS['wp_query']->main     = true;
$GLOBALS['wp_query']->singular = true;
$GLOBALS['wp_query']->posts    = Intelligence_Wiki_Private_Access::filter_restricted_posts( array( get_post( 22 ) ), $GLOBALS['wp_query'] );
Intelligence_Wiki_Private_Access::handle_request();
intel_public_results_assert( array() === $GLOBALS['wp_query']->posts && $GLOBALS['wp_query']->is_404 && 404 === $GLOBALS['intel_status'], '/wiki/<restricted path>/ resolves to a 404' );

$GLOBALS['intel_status']       = 200;
$GLOBALS['wp_query']           = new WP_Query( array( 'post_type' => 'wiki', 'wiki' => 'acme/public-roadmap' ) );
$GLOBALS['wp_query']->main     = true;
$GLOBALS['wp_query']->singular = true;
$GLOBALS['wp_query']->posts    = Intelligence_Wiki_Private_Access::filter_restricted_posts( array( get_post( 21 ) ), $GLOBALS['wp_query'] );
Intelligence_Wiki_Private_Access::handle_request();
intel_public_results_assert( 1 === count( $GLOBALS['wp_query']->posts ) && ! $GLOBALS['wp_query']->is_404 && 200 === $GLOBALS['intel_status'], '/wiki/<public path>/ renders normally' );
intel_public_results_assert( false === Intelligence_Wiki_Private_Access::filter_embeddable( true, get_post( 22 ) ) && true === Intelligence_Wiki_Private_Access::filter_embeddable( true, get_post( 21 ) ), 'only the restricted page loses oEmbed' );

echo "\n[editors keep full results]\n";
$GLOBALS['intel_user'] = array( 'id' => 7, 'caps' => array( 'read', 'edit_pages' ) );
foreach ( array( 'corpus-retrieve lexical', 'wiki-brain-recent-signals', 'wiki-tree', 'wiki-chronology' ) as $label ) {
	$exposed = $exposed_markers( $abilities[ $label ]() );
	intel_public_results_assert( in_array( 'zephyr', $exposed, true ) && in_array( 'quokka', $exposed, true ), "{$label} returns restricted and draft pages to editors" );
}
intel_public_results_assert( in_array( 'zephyr', $exposed_markers( $abilities['wiki-timeline']() ), true ), 'wiki-timeline returns restricted events to editors' );
intel_public_results_assert( 5 === $abilities['corpus-retrieve extension']()['count'], 'extension results are unchanged for editors' );
intel_public_results_assert( null === Intelligence_Wiki_Private_Access::filter_rest_dispatch( null, null, new WP_REST_Request( '/wp/v2/wiki/22' ) ), 'editors read /wp/v2/wiki/<restricted id>' );
intel_public_results_assert( 2 === count( Intelligence_Wiki_Private_Access::filter_restricted_posts( array( get_post( 21 ), get_post( 22 ) ), new WP_Query() ) ), 'editors see the restricted page on the front end' );

echo "\nAll public wiki read results smoke tests passed.\n";
