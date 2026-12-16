<?php
/**
 * Smoke: public wiki reads return only what the read policy allows.
 *
 * Fixture under the `acme` root of a public wiki: a public page (21), a page
 * citing a source-restricted record (22, marker "zephyr"), a
 * password-protected page (23, marker "quokka"), a draft child of the public
 * page (24, marker "wombat"), and a public child of the restricted page (25).
 * The brain definition carries workflow and source-coverage configuration.
 *
 * Anonymous callers must not receive brain configuration, password-protected
 * page bodies, omission counters, or titles/slugs/IDs of pages they cannot
 * read through wiki reads, children, parent titles, chronology, the tree and
 * related blocks, or wikilinks. On a private wiki, wiki blocks render empty
 * for principals who cannot view the wiki. Intelligence readers keep full
 * results.
 *
 *   php tests/access/public-read-policy-hardening-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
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
	public string $post_password = '';
	public int $post_parent;
	public string $post_content;
	public int $post_author             = 1;
	public string $post_modified        = '2026-05-01 12:00:00';
	public string $post_modified_gmt    = '2026-05-01 12:00:00';
	public string $post_date            = '2026-05-01 12:00:00';
	public string $post_date_gmt        = '2026-05-01 12:00:00';
	public int $menu_order              = 0;

	public function __construct( array $data ) {
		foreach ( $data as $key => $value ) {
			$this->{$key} = $value;
		}
	}
}

class WP_Error {
	private string $message;
	public function __construct( string $_code = '', string $message = '' ) {
		$this->message = $message;
	}
	public function get_error_message(): string {
		return $this->message;
	}
}

class WP_Query {
	public array $posts = array();
	public int $found_posts = 0;
	public int $max_num_pages = 1;
	public function __construct( array $args ) {
		$this->posts       = get_posts( $args );
		$this->found_posts = count( $this->posts );
	}
}

class WP_REST_Request {
	private array $params;
	public function __construct( array $params = array() ) {
		$this->params = $params;
	}
	public function get_param( string $key ) {
		return $this->params[ $key ] ?? null;
	}
}

class WP_REST_Response {
	public $data;
	public int $status;
	public array $headers = array();
	public function __construct( $data = null, int $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}
	public function header( string $key, $value ): void {
		$this->headers[ $key ] = $value;
	}
	public function get_data() {
		return $this->data;
	}
}

class WP_CLI {
	public static array $log = array();
	public static function log( string $message ): void {
		self::$log[] = $message;
	}
	public static function success( string $message ): void {
		self::$log[] = $message;
	}
	public static function error( string $message ): void {
		self::$log[] = $message;
	}
}

function __( $text, $_domain = 'default' ) {
	return $text;
}
function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}
function sanitize_title( $title ): string {
	return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( trim( (string) $title ) ) ), '-' );
}
function sanitize_key( $key ): string {
	return (string) preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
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
	return 'https://example.test/wiki/' . ( $post_id instanceof WP_Post ? $post_id->ID : (int) $post_id );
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
function get_post( $post_id = null ) {
	if ( null === $post_id ) {
		return $GLOBALS['intel_current_post'] ?? null;
	}
	if ( $post_id instanceof WP_Post ) {
		return $post_id;
	}
	return $GLOBALS['intel_posts'][ (int) $post_id ] ?? null;
}
function post_password_required( $post = null ): bool {
	$post = $post instanceof WP_Post ? $post : get_post( $post );
	return $post instanceof WP_Post && '' !== $post->post_password && empty( $GLOBALS['intel_unlocked'][ $post->ID ] );
}
function get_page_by_path( $path, $_output = null, $_type = 'wiki' ) {
	$leaf = basename( (string) $path );
	foreach ( $GLOBALS['intel_posts'] as $post ) {
		if ( $leaf === $post->post_name ) {
			return $post;
		}
	}
	return null;
}
function is_singular( $_types = '' ): bool {
	return isset( $GLOBALS['intel_current_post'] );
}
function get_post_type_archive_link( $_type ): string {
	return 'https://example.test/wiki/';
}
function wp_count_posts( $_type ): object {
	$published = array_filter( $GLOBALS['intel_posts'], static fn( $post ): bool => 'publish' === $post->post_status );
	return (object) array( 'publish' => count( $published ) );
}
function _n( $single, $plural, $number, $_domain = 'default' ) {
	return 1 === (int) $number ? $single : $plural;
}
function esc_html( $text ): string {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}
function esc_html__( $text, $_domain = 'default' ): string {
	return esc_html( $text );
}
function esc_attr( $text ): string {
	return esc_html( $text );
}
function esc_attr__( $text, $_domain = 'default' ): string {
	return esc_html( $text );
}
function esc_url( $url ): string {
	return esc_html( $url );
}
function get_post_meta( $post_id, $key = '', $_single = false ) {
	return $GLOBALS['intel_meta'][ (int) $post_id ][ $key ] ?? '';
}
function update_post_meta( $post_id, $key, $value ): bool {
	$GLOBALS['intel_meta'][ (int) $post_id ][ $key ] = $value;
	return true;
}
function get_posts( array $args = array() ): array {
	$query   = strtolower( (string) ( $args['s'] ?? '' ) );
	$status  = $args['post_status'] ?? 'publish';
	$limit   = (int) ( $args['posts_per_page'] ?? 20 );
	$include = array_map( 'intval', (array) ( $args['post__in'] ?? array() ) );
	$out     = array();
	foreach ( $GLOBALS['intel_posts'] as $post ) {
		if ( 'any' !== $status && ! in_array( $post->post_status, (array) $status, true ) ) {
			continue;
		}
		if ( ! empty( $include ) && ! in_array( $post->ID, $include, true ) ) {
			continue;
		}
		if ( isset( $args['post_parent'] ) && (int) $args['post_parent'] !== $post->post_parent ) {
			continue;
		}
		if ( isset( $args['post_parent__in'] ) && ! in_array( $post->post_parent, array_map( 'intval', (array) $args['post_parent__in'] ), true ) ) {
			continue;
		}
		if ( isset( $args['name'] ) && (string) $args['name'] !== $post->post_name ) {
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
 * In-memory graph tables.
 */
// Named `wpdb` so the template's hierarchy scan accepts it.
class wpdb {
	public string $prefix   = 'wp_';
	public string $posts    = 'wp_posts';
	public string $postmeta = 'wp_postmeta';
	public array $entities  = array();
	public array $relations = array();
	private int $next_id    = 1;

	public function get_charset_collate(): string {
		return '';
	}
	public function esc_like( string $text ): string {
		return addcslashes( $text, '_%\\' );
	}
	public function prepare( string $query, ...$args ): array {
		return array(
			'query' => $query,
			'args'  => $args,
		);
	}
	public function insert( string $table, array $data ): bool {
		$data['id'] = $this->next_id++;
		if ( str_contains( $table, 'entities' ) ) {
			$this->entities[] = $data;
		} else {
			$this->relations[] = $data;
		}
		return true;
	}
	public function update( string $table, array $data, array $where ): bool {
		$set = str_contains( $table, 'entities' ) ? 'entities' : 'relations';
		foreach ( $this->{$set} as &$row ) {
			if ( (int) $row['id'] === (int) $where['id'] ) {
				$row = array_merge( $row, $data );
				return true;
			}
		}
		return false;
	}
	public function get_var( $_prepared ) {
		return 0;
	}
	public function get_row( $prepared, $_output = ARRAY_A ) {
		$args = $prepared['args'];
		$set  = str_contains( $prepared['query'], 'entities' ) ? $this->entities : $this->relations;
		$key  = str_contains( $prepared['query'], 'entities' ) ? 'canonical_id' : 'relation_key';
		foreach ( $set as $row ) {
			if ( $row['root_slug'] === $args[0] && $row[ $key ] === $args[1] ) {
				return $row;
			}
		}
		return null;
	}
	public function get_results( $prepared, $_output = ARRAY_A ): array {
		// Unprepared tree hierarchy scan used by the wiki template.
		if ( is_string( $prepared ) ) {
			$rows = array();
			foreach ( $GLOBALS['intel_posts'] as $post ) {
				if ( 'publish' === $post->post_status ) {
					$rows[] = array(
						'ID'            => $post->ID,
						'post_parent'   => $post->post_parent,
						'post_name'     => $post->post_name,
						'post_title'    => $post->post_title,
						'post_status'   => $post->post_status,
						'post_password' => $post->post_password,
					);
				}
			}
			return $rows;
		}
		$query = $prepared['query'];
		$args  = $prepared['args'];
		// Projected chronology rows and meta.
		if ( str_contains( $query, 'wp_postmeta' ) ) {
			return array();
		}
		if ( str_contains( $query, 'wp_posts' ) ) {
			$ids = array_map( 'intval', is_array( $args[0] ?? null ) ? $args[0] : $args );
			$out = array();
			foreach ( $ids as $id ) {
				$post = $GLOBALS['intel_posts'][ $id ] ?? null;
				if ( $post instanceof WP_Post ) {
					$out[] = (object) array(
						'ID'                => $post->ID,
						'post_title'        => $post->post_title,
						'post_name'         => $post->post_name,
						'post_parent'       => $post->post_parent,
						'post_status'       => $post->post_status,
						'post_password'     => $post->post_password,
						'post_date_gmt'     => $post->post_date_gmt,
						'post_modified_gmt' => $post->post_modified_gmt,
					);
				}
			}
			return $out;
		}
		if ( str_contains( $query, 'entities' ) ) {
			$rows = array_values( array_filter( $this->entities, static fn( $row ): bool => $row['root_slug'] === $args[0] ) );
			usort( $rows, static fn( $a, $b ): int => strcmp( $a['label'], $b['label'] ) );
			return $rows;
		}
		$rows = array_values( array_filter( $this->relations, static fn( $row ): bool => $row['root_slug'] === $args[0] ) );
		if ( str_contains( $query, 'subject_id = %s' ) ) {
			$rows = array_values( array_filter( $rows, static fn( $row ): bool => $row['subject_id'] === $args[1] || $row['object_id'] === $args[2] ) );
		}
		return $rows;
	}
}

$GLOBALS['wpdb']          = new wpdb();
$GLOBALS['intel_filters'] = array();
$GLOBALS['intel_meta']    = array();
$GLOBALS['intel_options'] = array(
	'intelligence_wiki_visibility' => 'public',
	'blog_public'                  => '1',
);
$GLOBALS['intel_user']    = array();
$GLOBALS['intel_posts']   = array(
	20 => new WP_Post( array( 'ID' => 20, 'post_title' => 'Acme', 'post_name' => 'acme', 'post_parent' => 0, 'post_content' => 'Acme root.' ) ),
	21 => new WP_Post( array( 'ID' => 21, 'post_title' => 'Acme Public Roadmap', 'post_name' => 'public-roadmap', 'post_parent' => 20, 'post_content' => 'Acme roadmap notes are public.' ) ),
	22 => new WP_Post( array( 'ID' => 22, 'post_title' => 'Acme Zephyr Acquisition', 'post_name' => 'zephyr-acquisition', 'post_parent' => 20, 'post_content' => 'Acme plans the Zephyr acquisition in private discussions.' ) ),
	23 => new WP_Post( array( 'ID' => 23, 'post_title' => 'Acme Quokka Vault', 'post_name' => 'quokka-vault', 'post_parent' => 20, 'post_password' => 'hunter2', 'post_content' => 'Acme keeps the Quokka figures behind a password.' ) ),
	24 => new WP_Post( array( 'ID' => 24, 'post_title' => 'Acme Wombat Draft', 'post_name' => 'wombat-draft', 'post_parent' => 21, 'post_status' => 'draft', 'post_content' => 'Acme Wombat plans are not published yet.' ) ),
	25 => new WP_Post( array( 'ID' => 25, 'post_title' => 'Acme Ibex Notes', 'post_name' => 'ibex-notes', 'post_parent' => 22, 'post_content' => 'Acme ibex notes are public.' ) ),
);

// Data Machine backlinks double: pages 21, 22, 23 and 24 link to the current page.
class Intelligence_Ability_Invoker {
	public static function invoke( string $_slug, array $_input = array() ): array {
		$backlinks = array();
		foreach ( array( 21, 22, 23, 24 ) as $id ) {
			$post        = $GLOBALS['intel_posts'][ $id ];
			$backlinks[] = array(
				'source_id'  => $id,
				'title'      => $post->post_title,
				'permalink'  => 'https://example.test/wiki/' . $id,
				'link_count' => 1,
			);
		}
		return array(
			'ok'     => true,
			'result' => array(
				'success'   => true,
				'backlinks' => $backlinks,
			),
		);
	}
}
if ( ! defined( 'DATAMACHINE_VERSION' ) ) {
	define( 'DATAMACHINE_VERSION', 'test' );
}

$root = dirname( __DIR__, 2 );
require_once $root . '/inc/class-intelligence-capabilities.php';
require_once $root . '/inc/class-intelligence-access-provenance.php';
require_once $root . '/inc/search/class-intelligence-search-result.php';
require_once $root . '/inc/search/class-intelligence-search-local.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-roots.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-provenance.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-brains.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-graph-store.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-graph-canonicalizer.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-graph-schema.php';
require_once $root . '/inc/abilities/wiki/class-wiki-ability-base.php';
require_once $root . '/inc/abilities/wiki/class-wiki-helpers.php';
require_once $root . '/inc/abilities/wiki/class-wiki-read-ability.php';
require_once $root . '/inc/abilities/wiki/class-wiki-search-ability.php';
require_once $root . '/inc/abilities/wiki/class-wiki-list-ability.php';
require_once $root . '/inc/abilities/wiki/class-wiki-brain-retrieve-ability.php';
require_once $root . '/inc/abilities/wiki/class-wiki-graph-search-entities-ability.php';
require_once $root . '/inc/abilities/wiki/class-wiki-graph-related-entities-ability.php';
require_once $root . '/inc/api/class-intelligence-rest-wiki-controller.php';
require_once $root . '/inc/cli/class-intelligence-wiki-graph-command.php';
require_once $root . '/inc/abilities/wiki/class-wiki-brain-recent-signals-ability.php';
require_once $root . '/inc/abilities/wiki/class-wiki-chronology-ability.php';
require_once $root . '/inc/abilities/class-corpus-retrieve-ability.php';
require_once $root . '/inc/class-intelligence-runtime-capabilities.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-template.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-wikilink-render.php';


function intel_hardening_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

echo "=== public-read-policy-hardening-smoke ===\n";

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
add_filter(
	'intelligence_wiki_brains',
	static function ( array $brains ): array {
		$brains['acme'] = array(
			'root'            => 'acme',
			'agent'           => 'acme-wiki',
			'display_title'   => 'Acme Wiki Brain',
			'workflows'       => array(
				'maintain' => array(
					'pipeline_id' => 77,
					'flow_id'     => 78,
					'prompt'      => 'internal-maintain-prompt',
				),
			),
			'source_coverage' => array(
				'lanes' => array(
					array(
						'source'  => 'slack',
						'channel' => 'internal-lane-channel',
						'queries' => array( 'internal-lane-query' ),
					),
				),
			),
		);
		return $brains;
	}
);

Intelligence_Wiki_Provenance::upsert_source( 21, array( 'provider' => 'docs', 'source_id' => 'public-1', 'title' => 'Public roadmap', 'source_visibility' => 'public' ) );
Intelligence_Wiki_Provenance::upsert_source( 22, array( 'provider' => 'slack', 'source_id' => 'group-a:thread-9', 'title' => 'Private thread', 'source_visibility' => 'source-restricted' ) );
Intelligence_Wiki_Graph_Store::upsert_entity( 'acme', array( 'canonical_id' => 'acme-roadmap', 'label' => 'Acme Roadmap', 'type' => 'project', 'page_id' => 21 ) );
Intelligence_Wiki_Graph_Store::upsert_entity( 'acme', array( 'canonical_id' => 'zephyr', 'label' => 'Zephyr', 'type' => 'company', 'page_id' => 22 ) );

$anonymous = array();
$editor    = array( 'id' => 7, 'caps' => array( 'read', 'edit_pages' ) );
$markers   = array( 'zephyr', 'quokka', 'wombat' );
$found_markers = static function ( $value ) use ( $markers ): array {
	$json = strtolower( (string) json_encode( $value ) );
	return array_values( array_filter( $markers, static fn( string $marker ): bool => str_contains( $json, $marker ) ) );
};

echo "\n[brain configuration]\n";
$config_keys = array( 'workflows', 'source_coverage', 'internal-lane', 'internal-maintain-prompt', 'pipeline_id', 'flow_id', 'acme-wiki' );
$GLOBALS['intel_user'] = $anonymous;
$retrieve = Intelligence_Wiki_Brain_Retrieve_Ability::execute( array( 'root' => 'acme', 'query' => 'Acme', 'include_graph' => false ) );
$signals  = Intelligence_Wiki_Brain_Recent_Signals_Ability::execute( array( 'root' => 'acme' ) );
foreach ( array( 'brain retrieve' => $retrieve, 'brain recent signals' => $signals ) as $label => $response ) {
	$json  = (string) json_encode( $response );
	$found = array_values( array_filter( $config_keys, static fn( string $key ): bool => str_contains( $json, $key ) ) );
	intel_hardening_assert( ! empty( $response['success'] ) && empty( $found ), "{$label} omits brain configuration for anonymous callers" . ( $found ? ' (found: ' . implode( ', ', $found ) . ')' : '' ) );
	intel_hardening_assert( 'Acme Wiki Brain' === ( $response['brain']['display_title'] ?? '' ), "{$label} keeps the public brain identity" );
}
$GLOBALS['intel_user'] = $editor;
$retrieve = Intelligence_Wiki_Brain_Retrieve_Ability::execute( array( 'root' => 'acme', 'query' => 'Acme', 'include_graph' => false ) );
$signals  = Intelligence_Wiki_Brain_Recent_Signals_Ability::execute( array( 'root' => 'acme' ) );
intel_hardening_assert( isset( $retrieve['brain']['workflows'], $retrieve['brain']['source_coverage'] ), 'brain retrieve keeps the full definition for Intelligence readers' );
intel_hardening_assert( isset( $signals['brain']['workflows'], $signals['brain']['source_coverage'] ), 'brain recent signals keeps the full definition for Intelligence readers' );

echo "\n[password-protected pages]\n";
// Queries match only the password-protected page body; the marker is its title.
$password_paths = array(
	'wiki read'            => static fn() => Intelligence_Wiki_Read_Ability::execute( array( 'slug' => '23' ) ),
	'wiki search'          => static fn() => Intelligence_Wiki_Search_Ability::execute( array( 'query' => 'figures' ) ),
	'wiki list'            => static fn() => Intelligence_Wiki_List_Ability::execute( array() ),
	'brain retrieve'       => static fn() => Intelligence_Wiki_Brain_Retrieve_Ability::execute( array( 'root' => 'acme', 'query' => 'figures', 'include_graph' => false ) ),
	'brain recent signals' => static fn() => Intelligence_Wiki_Brain_Recent_Signals_Ability::execute( array( 'root' => 'acme' ) ),
	'local search'         => static fn() => Intelligence_Search_Local::wiki( 'figures', 20 ),
	'corpus retrieve'      => static fn() => Intelligence_Corpus_Retrieve_Ability::execute( array( 'query' => 'figures' ) ),
);
foreach ( array( 'anonymous' => $anonymous, 'subscriber' => array( 'id' => 5, 'caps' => array( 'read' ) ) ) as $principal => $user ) {
	$GLOBALS['intel_user'] = $user;
	foreach ( $password_paths as $label => $path ) {
		intel_hardening_assert( ! in_array( 'quokka', $found_markers( $path() ), true ), "{$label} returns nothing from the password-protected page ({$principal})" );
	}
}
$GLOBALS['intel_user']        = $anonymous;
$GLOBALS['intel_unlocked'][23] = true;
$unlocked                      = Intelligence_Wiki_Read_Ability::execute( array( 'slug' => '23' ) );
intel_hardening_assert( ! empty( $unlocked['success'] ), 'wiki read returns the page once its password unlocks it' );
unset( $GLOBALS['intel_unlocked'][23] );
$GLOBALS['intel_user'] = $editor;
foreach ( array( 'wiki read', 'wiki search', 'local search', 'corpus retrieve' ) as $label ) {
	intel_hardening_assert( in_array( 'quokka', $found_markers( $password_paths[ $label ]() ), true ), "{$label} still returns the password-protected page to Intelligence readers" );
}

echo "\n[omission counters]\n";
$GLOBALS['intel_user'] = $anonymous;
$oracles = array(
	'wiki search'  => static fn( string $q ) => Intelligence_Wiki_Search_Ability::execute( array( 'query' => $q ) ),
	'brain retrieve' => static fn( string $q ) => Intelligence_Wiki_Brain_Retrieve_Ability::execute( array( 'root' => 'acme', 'query' => $q, 'include_graph' => false ) ),
	'graph search' => static fn( string $q ) => Intelligence_Wiki_Graph_Search_Entities_Ability::execute( array( 'root' => 'acme', 'query' => $q ) ),
	'corpus retrieve' => static fn( string $q ) => Intelligence_Corpus_Retrieve_Ability::execute( array( 'query' => $q ) ),
);
foreach ( $oracles as $label => $path ) {
	// Echoed query strings are normalized; everything else must match.
	$restricted = str_replace( 'zephyr', 'QUERY', (string) json_encode( $path( 'zephyr' ) ) );
	$nothing    = str_replace( 'zzznomatch', 'QUERY', (string) json_encode( $path( 'zzznomatch' ) ) );
	intel_hardening_assert( $restricted === $nothing, "{$label}: a restricted-only match looks like no match" );
}
$list = Intelligence_Wiki_List_Ability::execute( array() );
intel_hardening_assert( ! isset( $list['omitted'] ) && ! isset( $list['diagnostics'] ), 'wiki list reports no omission counter to anonymous callers' );

$responses = array();
foreach ( array( 'missing' => '999', 'draft' => '24', 'restricted' => '22', 'password' => '23' ) as $label => $slug ) {
	$response = Intelligence_Wiki_Read_Ability::execute( array( 'slug' => $slug ) );
	unset( $response['slug'] );
	$responses[ $label ] = (string) json_encode( $response );
}
intel_hardening_assert( 1 === count( array_unique( $responses ) ), 'wiki read responds identically for missing, draft, restricted and password-protected pages' );

$GLOBALS['intel_user'] = array( 'id' => 9, 'caps' => array( 'read', 'edit_pages' ) );
add_filter( 'intelligence_wiki_restricted_sources_readable', static fn( bool $readable ): bool => empty( $GLOBALS['intel_user']['restricted'] ) ? $readable : false );
$GLOBALS['intel_user']['restricted'] = true;
$search = Intelligence_Wiki_Search_Ability::execute( array( 'query' => 'zephyr' ) );
intel_hardening_assert( 1 === ( $search['omitted'] ?? 0 ), 'Intelligence readers still receive omission counts' );

echo "\n[references to pages the reader cannot read]\n";
$GLOBALS['intel_user'] = $anonymous;
$read_root = Intelligence_Wiki_Read_Ability::execute( array( 'slug' => '20' ) );
$read_21   = Intelligence_Wiki_Read_Ability::execute( array( 'slug' => '21' ) );
$read_25   = Intelligence_Wiki_Read_Ability::execute( array( 'slug' => '25' ) );
intel_hardening_assert( empty( $found_markers( $read_root['article']['children'] ?? array() ) ) && empty( $found_markers( $read_21['article']['children'] ?? array() ) ), 'wiki read children omit pages the reader cannot read' );
intel_hardening_assert( in_array( 21, array_map( 'intval', array_column( (array) ( $read_root['article']['children'] ?? array() ), 'id' ) ), true ), 'wiki read children keep readable pages' );
intel_hardening_assert( ! empty( $read_25['success'] ) && 0 === (int) $read_25['article']['parent_id'] && '' === $read_25['article']['parent_title'], 'wiki read drops the ID and title of an unreadable parent' );

$chronology_restricted = Intelligence_Wiki_Chronology_Ability::execute( array( 'parent' => '22' ) );
$chronology_missing    = Intelligence_Wiki_Chronology_Ability::execute( array( 'parent' => '999' ) );
intel_hardening_assert( false === $chronology_restricted['success'] && str_replace( '22', '999', (string) json_encode( $chronology_restricted ) ) === (string) json_encode( $chronology_missing ), 'chronology treats an unreadable parent like a missing one' );

$GLOBALS['intel_current_post'] = $GLOBALS['intel_posts'][21];
$blocks = array(
	'tree'        => Intelligence_Wiki_Template::render_tree( array( 'mode' => 'full' ) ),
	'children'    => Intelligence_Wiki_Template::render_children(),
	'breadcrumbs' => Intelligence_Wiki_Template::render_breadcrumbs(),
	'backlinks'   => Intelligence_Wiki_Template::render_backlinks(),
);
foreach ( $blocks as $label => $html ) {
	$found = $found_markers( $html );
	intel_hardening_assert( empty( $found ) && ! str_contains( $html, 'ibex' ), "{$label} block omits pages the reader cannot read" . ( $found ? ' (found: ' . implode( ', ', $found ) . ')' : '' ) );
}
intel_hardening_assert( str_contains( $blocks['tree'], 'Acme Public Roadmap' ), 'tree block keeps readable pages' );
intel_hardening_assert( str_contains( $blocks['backlinks'], 'Acme Public Roadmap' ), 'backlinks block keeps readable linking pages' );
intel_hardening_assert( str_contains( $blocks['tree'], '2 articles' ), 'tree block counts only readable pages' );

$GLOBALS['intel_current_post'] = $GLOBALS['intel_posts'][25];
$crumbs                        = Intelligence_Wiki_Template::render_breadcrumbs();
intel_hardening_assert( empty( $found_markers( $crumbs ) ) && str_contains( $crumbs, 'https://example.test/wiki/20' ), 'breadcrumbs skip an unreadable ancestor and keep readable ones' );

$GLOBALS['intel_current_post'] = $GLOBALS['intel_posts'][20];
$wikilink_content              = 'See [[public-roadmap]], [[quokka-vault]], [[wombat-draft]] and [[zephyr-acquisition]].';
$links                         = Intelligence_Wiki_Wikilink_Render::render( $wikilink_content );
intel_hardening_assert( str_contains( $links, 'https://example.test/wiki/21' ), 'wikilinks to readable pages render as links' );
intel_hardening_assert( ! preg_match( '#wiki/2[234]|Acme (Quokka|Wombat|Zephyr)#', $links ), 'wikilinks to unreadable pages render as plain text' );

// The render cache is per request, and each request has one principal.
Intelligence_Wiki_Template::reset_render_cache();
$GLOBALS['intel_user'] = $editor;
$GLOBALS['intel_current_post'] = $GLOBALS['intel_posts'][21];
$editor_tree  = Intelligence_Wiki_Template::render_tree( array( 'mode' => 'full' ) );
$editor_read  = Intelligence_Wiki_Read_Ability::execute( array( 'slug' => '25' ) );
$editor_backlinks = Intelligence_Wiki_Template::render_backlinks();
$GLOBALS['intel_current_post'] = $GLOBALS['intel_posts'][20];
$editor_links = Intelligence_Wiki_Wikilink_Render::render( $wikilink_content );
intel_hardening_assert( str_contains( $editor_tree, 'Zephyr' ) && str_contains( $editor_tree, 'Quokka' ), 'Intelligence readers still see every published page in the tree' );
intel_hardening_assert( str_contains( $editor_backlinks, 'Zephyr' ) && str_contains( $editor_backlinks, 'Wombat' ), 'Intelligence readers still see every linking page' );
intel_hardening_assert( 22 === (int) $editor_read['article']['parent_id'] && 'Acme Zephyr Acquisition' === $editor_read['article']['parent_title'], 'Intelligence readers still see parent titles' );
intel_hardening_assert( str_contains( $editor_links, 'https://example.test/wiki/22' ) && str_contains( $editor_links, 'https://example.test/wiki/23' ), 'Intelligence readers still get links to every page' );

echo "\n[private wiki blocks]\n";
$GLOBALS['intel_options']['intelligence_wiki_visibility'] = 'private';
$GLOBALS['intel_current_post']                           = $GLOBALS['intel_posts'][21];
$block_renders = array(
	'tree'           => static fn() => Intelligence_Wiki_Template::render_tree( array( 'mode' => 'full' ) ),
	'semantic graph' => static fn() => Intelligence_Wiki_Template::render_semantic_graph( array( 'root' => 'acme' ) ),
	'children'       => static fn() => Intelligence_Wiki_Template::render_children(),
	'breadcrumbs'    => static fn() => Intelligence_Wiki_Template::render_breadcrumbs(),
	'backlinks'      => static fn() => Intelligence_Wiki_Template::render_backlinks(),
);
foreach ( array( 'contributor' => array( 'id' => 11, 'caps' => array( 'read', 'edit_posts' ) ), 'anonymous' => $anonymous ) as $principal => $user ) {
	$GLOBALS['intel_user'] = $user;
	foreach ( $block_renders as $label => $render ) {
		intel_hardening_assert( '' === $render(), "{$label} block renders empty on a private wiki ({$principal})" );
	}
}
Intelligence_Wiki_Template::reset_render_cache();
$GLOBALS['intel_user'] = $editor;
intel_hardening_assert( str_contains( $block_renders['tree'](), 'Acme Public Roadmap' ), 'Intelligence readers still see the tree block on a private wiki' );

echo "\nAll public read policy hardening smoke tests passed.\n";
