<?php
/**
 * Table-driven smoke: every wiki read path applies the same per-item
 * source-provenance decision.
 *
 * One restricted-page fixture (page 22, citing a source-restricted record)
 * sits next to one public page (page 21) under the `acme` brain root. Each
 * read path — direct read, local search, wiki search, list, brain retrieval,
 * graph search, graph related, REST (list/search/read/graph), CLI graph view,
 * and bundle export — is serialized and scanned for the restricted marker
 * ("zephyr"), which appears only in the restricted page body, its title, and
 * graph entities/relations derived from it. Unauthorized principals must not
 * see it anywhere (including snippets, relation labels, and entity metadata);
 * authorized principals must.
 *
 *   php tests/access/restricted-provenance-read-paths-smoke.php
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
function get_post( $post_id ) {
	return $GLOBALS['intel_posts'][ (int) $post_id ] ?? null;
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
class Intelligence_Restricted_Paths_Test_WPDB {
	public string $prefix   = 'wp_';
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
		$query = $prepared['query'];
		$args  = $prepared['args'];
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

$GLOBALS['wpdb']          = new Intelligence_Restricted_Paths_Test_WPDB();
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
);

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
require_once $root . '/inc/wiki/register-bundle-extras-import.php';

function intel_paths_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

echo "=== restricted-provenance-read-paths-smoke ===\n";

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
			'root'          => 'acme',
			'agent'         => 'acme-wiki',
			'display_title' => 'Acme Wiki Brain',
		);
		return $brains;
	}
);

// The single restricted-page fixture plus one permitted neighbour.
Intelligence_Wiki_Provenance::upsert_source( 21, array( 'provider' => 'docs', 'source_id' => 'public-1', 'title' => 'Public roadmap', 'source_visibility' => 'public' ) );
Intelligence_Wiki_Provenance::upsert_source( 22, array( 'provider' => 'slack', 'source_id' => 'group-a:thread-9', 'title' => 'Private thread', 'source_visibility' => 'source-restricted' ) );

Intelligence_Wiki_Graph_Store::upsert_entity( 'acme', array( 'canonical_id' => 'acme-roadmap', 'label' => 'Acme Roadmap', 'type' => 'project', 'page_id' => 21 ) );
Intelligence_Wiki_Graph_Store::upsert_entity( 'acme', array( 'canonical_id' => 'zephyr', 'label' => 'Zephyr', 'type' => 'company', 'page_id' => 22 ) );
// Relation stored on the public page but pointing at the restricted entity.
Intelligence_Wiki_Graph_Store::upsert_relation( 'acme', array( 'subject' => 'acme-roadmap', 'predicate' => 'targets', 'object' => 'zephyr', 'page_id' => 21, 'provenance' => array( 'provider' => 'docs', 'source_id' => 'public-1' ) ) );
// Relation derived from the restricted page itself.
Intelligence_Wiki_Graph_Store::upsert_relation( 'acme', array( 'subject' => 'acme-roadmap', 'predicate' => 'acquires', 'object' => 'acme-roadmap', 'page_id' => 22, 'provenance' => array( 'provider' => 'slack', 'source_id' => 'group-a:thread-9', 'title' => 'Zephyr deal thread' ) ) );

$rest_data = static function ( $response ) {
	return array(
		'status'  => $response->status,
		'data'    => $response->data,
		'headers' => $response->headers,
	);
};

// Each path returns its full serialized response for the current principal.
$paths = array(
	'direct read'   => static fn() => Intelligence_Wiki_Read_Ability::execute( array( 'slug' => '22' ) ),
	'local search'  => static fn() => Intelligence_Search_Local::wiki( 'acme', 20 ),
	'wiki search'   => static fn() => Intelligence_Wiki_Search_Ability::execute( array( 'query' => 'acme' ) ),
	'list'          => static fn() => Intelligence_Wiki_List_Ability::execute( array() ),
	'brain retrieve' => static fn() => Intelligence_Wiki_Brain_Retrieve_Ability::execute( array( 'root' => 'acme', 'query' => 'Acme', 'entity' => 'acme-roadmap' ) ),
	'graph search'  => static fn() => Intelligence_Wiki_Graph_Search_Entities_Ability::execute( array( 'root' => 'acme', 'query' => '' ) ),
	'graph related' => static fn() => array(
		Intelligence_Wiki_Graph_Related_Entities_Ability::execute( array( 'root' => 'acme', 'entity' => 'acme-roadmap' ) ),
		Intelligence_Wiki_Graph_Related_Entities_Ability::execute( array( 'root' => 'acme', 'entity' => 'zephyr' ) ),
	),
	'REST list'     => static fn() => $rest_data( Intelligence_Rest_Wiki_Controller::list_articles( new WP_REST_Request( array( 'per_page' => 20, 'page' => 1 ) ) ) ),
	'REST search'   => static fn() => $rest_data( Intelligence_Rest_Wiki_Controller::search_articles( new WP_REST_Request( array( 'q' => 'acme', 'limit' => 20 ) ) ) ),
	'REST read'     => static fn() => $rest_data( Intelligence_Rest_Wiki_Controller::get_article( new WP_REST_Request( array( 'id' => 22 ) ) ) ),
	'REST graph'    => static fn() => $rest_data( Intelligence_Rest_Wiki_Controller::get_graph( new WP_REST_Request( array( 'root' => 'acme', 'limit' => 0 ) ) ) ),
	'REST global graph' => static fn() => $rest_data( Intelligence_Rest_Wiki_Controller::get_global_graph( new WP_REST_Request( array( 'roots' => 'acme', 'mode' => 'full' ) ) ) ),
	'REST graph analytics' => static fn() => $rest_data( Intelligence_Rest_Wiki_Controller::get_graph_analytics( new WP_REST_Request( array( 'root' => 'acme', 'limit' => 25, 'stale_days' => 30 ) ) ) ),
	'CLI graph view' => static function () {
		WP_CLI::$log = array();
		( new Intelligence_Wiki_Graph_Command() )->view( array(), array( 'root' => 'acme', 'limit' => 0 ) );
		return WP_CLI::$log;
	},
	'export'        => static fn() => intelligence_collect_wiki_export_files_for_root( 'acme' ),
);

$exposes_restricted = static function ( callable $path ): bool {
	return false !== stripos( (string) json_encode( $path() ), 'zephyr' );
};

// Group scope: the restricted source belongs to group A. Principals carry
// their current group memberships; `*` is a global scope.
add_filter(
	'intelligence_wiki_restricted_sources_readable',
	static function ( bool $readable, array $sources ): bool {
		$groups = $GLOBALS['intel_user']['groups'] ?? null;
		if ( null === $groups ) {
			return $readable;
		}
		foreach ( $sources as $record ) {
			$group = strstr( (string) ( $record['source_id'] ?? '' ), ':', true );
			if ( Intelligence_Access_Provenance::is_restricted_visibility( $record['source_visibility'] ?? '' ) && ! in_array( '*', $groups, true ) && ! in_array( $group, $groups, true ) ) {
				return false;
			}
		}
		return true;
	},
	10,
	2
);

$principals = array(
	'anonymous'          => array( 'expected' => false, 'user' => array() ),
	'reader (no cap)'    => array( 'expected' => false, 'user' => array( 'id' => 5, 'caps' => array( 'read' ) ) ),
	'editor (read cap)'  => array( 'expected' => true, 'user' => array( 'id' => 7, 'caps' => array( 'read', 'edit_pages' ) ) ),
	'group A member'     => array( 'expected' => true, 'user' => array( 'id' => 8, 'caps' => array( 'read' ), 'groups' => array( 'group-a' ) ) ),
	'group B member'     => array( 'expected' => false, 'user' => array( 'id' => 9, 'caps' => array( 'read', 'edit_pages' ), 'groups' => array( 'group-b' ) ) ),
	'global scope'       => array( 'expected' => true, 'user' => array( 'id' => 10, 'caps' => array( 'read' ), 'groups' => array( '*' ) ) ),
);

foreach ( $principals as $label => $principal ) {
	echo "\n[{$label}]\n";
	$GLOBALS['intel_user'] = $principal['user'];
	foreach ( $paths as $path_label => $path ) {
		$exposed = $exposes_restricted( $path );
		intel_paths_assert(
			$principal['expected'] === $exposed,
			sprintf( '%s %s the restricted page', $path_label, $principal['expected'] ? 'shows' : 'hides' )
		);
	}
}

echo "\n[mixed responses keep permitted items with bounded diagnostics]\n";
// Omission counts are reported only to principals holding the read capability;
// a group-scoped editor still has the restricted page filtered out.
$GLOBALS['intel_user'] = array( 'id' => 9, 'caps' => array( 'read', 'edit_pages' ), 'groups' => array( 'group-b' ) );
$list                  = Intelligence_Wiki_List_Ability::execute( array() );
$list_ids              = array_map( 'intval', array_column( $list['results'], 'id' ) );
intel_paths_assert( in_array( 21, $list_ids, true ) && ! in_array( 22, $list_ids, true ), 'list keeps the permitted page and drops the restricted one' );
intel_paths_assert( 1 === ( $list['omitted'] ?? 0 ), 'list reports one omission' );
intel_paths_assert( 'wiki_source_restricted_omitted' === ( $list['diagnostics'][0]['code'] ?? '' ), 'list omission diagnostic is coded' );
intel_paths_assert( array( 'severity', 'code', 'message', 'omitted' ) === array_keys( $list['diagnostics'][0] ), 'omission diagnostic carries a count only, no item identity' );
$search = Intelligence_Wiki_Search_Ability::execute( array( 'query' => 'acme' ) );
intel_paths_assert( 1 === ( $search['omitted'] ?? 0 ) && ! empty( $search['results'] ), 'wiki search returns permitted results plus an omission count' );
$graph = Intelligence_Wiki_Graph_Store::visual_graph( 'acme' );
intel_paths_assert( 1 === count( $graph['nodes'] ) && ( $graph['omitted'] ?? 0 ) > 0, 'graph view keeps the permitted node and reports omissions' );
$read = Intelligence_Wiki_Read_Ability::execute( array( 'slug' => '22' ) );
intel_paths_assert( false === $read['success'] && 'wiki_source_visibility_restricted' === ( $read['diagnostics'][0]['code'] ?? '' ), 'direct read denies with the restricted-source diagnostic' );

echo "\n[authorized callers get the same record and provenance everywhere]\n";
$GLOBALS['intel_user'] = array( 'id' => 7, 'caps' => array( 'read', 'edit_pages' ) );
$read                  = Intelligence_Wiki_Read_Ability::execute( array( 'slug' => '22' ) );
$brain                 = Intelligence_Wiki_Brain_Retrieve_Ability::execute( array( 'root' => 'acme', 'query' => 'Zephyr', 'include_graph' => false ) );
$local                 = Intelligence_Search_Local::wiki( 'zephyr', 20 );
intel_paths_assert( true === $read['success'] && 'source-restricted' === ( $read['article']['access']['source_visibility'] ?? '' ), 'direct read returns the record with restricted provenance' );
intel_paths_assert( ( $read['article']['sources'] ?? null ) === ( $brain['articles'][0]['sources'] ?? array() ), 'brain retrieval returns the same provenance as direct read' );
intel_paths_assert( 'source-restricted' === ( $local[0]['access']['source_visibility'] ?? '' ), 'local search returns the same restricted provenance' );

echo "\n[membership revocation takes effect on the next request]\n";
$GLOBALS['intel_user'] = array( 'id' => 8, 'caps' => array( 'read' ), 'groups' => array( 'group-a' ) );
intel_paths_assert( $exposes_restricted( $paths['wiki search'] ), 'group A member sees the restricted page before revocation' );
$GLOBALS['intel_user']['groups'] = array();
foreach ( $paths as $path_label => $path ) {
	intel_paths_assert( ! $exposes_restricted( $path ), "{$path_label} hides the restricted page after revocation" );
}

echo "\nAll restricted provenance read-path smoke tests passed.\n";
