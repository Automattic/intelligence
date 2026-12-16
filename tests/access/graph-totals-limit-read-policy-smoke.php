<?php
/**
 * Smoke: graph totals and node limits respect the wiki read policy.
 *
 * The `acme` root holds a public page (21), a page citing a source-restricted
 * record (22), and a draft page (23). Graph rows exist for all three. Stored
 * totals count every row, so anonymous public-mode readers must not receive
 * them on `/wiki/graph/<root>` or `/wiki/graph` (summary and full), while
 * privileged readers keep them. Anonymous readers also get a bounded node
 * limit (default 200, max 500, filterable); privileged readers keep the
 * requested limit, including zero for all.
 *
 *   php tests/access/graph-totals-limit-read-policy-smoke.php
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
	public function get_var( $prepared ) {
		// Faithful COUNT(*) ... WHERE root_slug = %s.
		if ( is_array( $prepared ) && str_contains( $prepared['query'], 'COUNT(*)' ) ) {
			$set = str_contains( $prepared['query'], 'entities' ) ? $this->entities : $this->relations;
			return count( array_filter( $set, static fn( $r ) => $r['root_slug'] === $prepared['args'][0] ) );
		}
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
			return str_contains( $query, 'LIMIT %d' ) ? array_slice( $rows, 0, (int) end( $args ) ) : $rows;
		}
		$rows = array_values( array_filter( $this->relations, static fn( $row ): bool => $row['root_slug'] === $args[0] ) );
		if ( str_contains( $query, 'subject_id = %s' ) ) {
			$rows = array_values( array_filter( $rows, static fn( $row ): bool => $row['subject_id'] === $args[1] || $row['object_id'] === $args[2] ) );
		}
		return str_contains( $query, 'LIMIT %d' ) ? array_slice( $rows, 0, (int) end( $args ) ) : $rows;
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

function intel_graph_limits_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

echo "=== graph-totals-limit-read-policy-smoke ===\n";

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



$GLOBALS['intel_posts'][23] = new WP_Post( array( 'ID' => 23, 'post_title' => 'Draft', 'post_name' => 'draft', 'post_parent' => 20, 'post_status' => 'draft', 'post_content' => 'draft' ) );
for ( $i = 0; $i < 5; $i++ ) {
	Intelligence_Wiki_Graph_Store::upsert_entity( 'acme', array( 'canonical_id' => 'hidden-' . $i, 'label' => 'Hidden ' . $i, 'type' => 'company', 'page_id' => 0 === $i % 2 ? 22 : 23 ) );
}

$privileged = array(
	'id'   => 1,
	'caps' => array( 'read', 'edit_pages', 'edit_others_pages', 'read_private_pages', Intelligence_Capabilities::READ ),
);

echo "\n[1] /wiki/graph/<root> totals\n";
$GLOBALS['intel_user'] = array();
intel_graph_limits_assert( true === Intelligence_Rest_Wiki_Controller::can_read_public_graph(), 'anonymous public-mode reader may read the graph' );
$graph = Intelligence_Rest_Wiki_Controller::get_graph( new WP_REST_Request( array( 'root' => 'acme', 'limit' => 0 ) ) )->data;
intel_graph_limits_assert( ! empty( $graph['nodes'] ), 'anonymous reader still sees readable nodes' );
intel_graph_limits_assert( ! array_key_exists( 'totals', $graph ), 'anonymous reader gets no stored totals' );
intel_graph_limits_assert( ! str_contains( (string) wp_json_encode( $graph ), 'Hidden' ), 'anonymous reader sees no unreadable entities' );

$GLOBALS['intel_user'] = $privileged;
$graph                 = Intelligence_Rest_Wiki_Controller::get_graph( new WP_REST_Request( array( 'root' => 'acme', 'limit' => 0 ) ) )->data;
intel_graph_limits_assert( isset( $graph['totals']['entities'] ) && 7 === (int) $graph['totals']['entities'], 'privileged reader keeps stored entity totals' );
intel_graph_limits_assert( isset( $graph['totals']['relations'] ) && 2 === (int) $graph['totals']['relations'], 'privileged reader keeps stored relation totals' );

echo "\n[2] /wiki/graph totals (summary and full)\n";
foreach ( array( 'summary', 'full' ) as $mode ) {
	$GLOBALS['intel_user'] = array();
	$global                = Intelligence_Rest_Wiki_Controller::get_global_graph( new WP_REST_Request( array( 'roots' => 'acme', 'mode' => $mode ) ) )->data;
	intel_graph_limits_assert( ! array_key_exists( 'totals', $global ), "anonymous {$mode} graph has no stored totals" );
	intel_graph_limits_assert( ! array_key_exists( 'totals', (array) ( $global['roots']['acme'] ?? array() ) ), "anonymous {$mode} graph has no per-root totals" );

	$GLOBALS['intel_user'] = $privileged;
	$global                = Intelligence_Rest_Wiki_Controller::get_global_graph( new WP_REST_Request( array( 'roots' => 'acme', 'mode' => $mode ) ) )->data;
	intel_graph_limits_assert( 7 === (int) ( $global['totals']['entities'] ?? -1 ), "privileged {$mode} graph keeps stored totals" );
	intel_graph_limits_assert( 7 === (int) ( $global['roots']['acme']['totals']['entities'] ?? -1 ), "privileged {$mode} graph keeps per-root totals" );
}

echo "\n[3] node limits\n";
for ( $i = 0; $i < 620; $i++ ) {
	Intelligence_Wiki_Graph_Store::upsert_entity( 'acme', array( 'canonical_id' => sprintf( 'public-%04d', $i ), 'label' => sprintf( 'Public %04d', $i ), 'type' => 'topic', 'page_id' => 21 ) );
}

$GLOBALS['intel_user'] = array();
intel_graph_limits_assert( 200 === Intelligence_Wiki_Public_Read_Policy::graph_limit( 0 ), 'anonymous limit 0 selects the default' );
intel_graph_limits_assert( 500 === Intelligence_Wiki_Public_Read_Policy::graph_limit( 100000 ), 'anonymous limit is capped at the maximum' );
intel_graph_limits_assert( 12 === Intelligence_Wiki_Public_Read_Policy::graph_limit( 12 ), 'anonymous smaller limits are kept' );
$graph = Intelligence_Rest_Wiki_Controller::get_graph( new WP_REST_Request( array( 'root' => 'acme', 'limit' => 0 ) ) )->data;
intel_graph_limits_assert( count( $graph['nodes'] ) <= 200, 'anonymous graph without limit returns at most the default node count' );
$graph = Intelligence_Rest_Wiki_Controller::get_graph( new WP_REST_Request( array( 'root' => 'acme', 'limit' => 100000 ) ) )->data;
intel_graph_limits_assert( count( $graph['nodes'] ) <= 500 && count( $graph['nodes'] ) > 200, 'anonymous graph with a large limit returns at most the maximum node count' );

add_filter(
	'intelligence_public_wiki_graph_limits',
	static fn(): array => array(
		'default' => 50,
		'max'     => 80,
	)
);
intel_graph_limits_assert( 50 === Intelligence_Wiki_Public_Read_Policy::graph_limit( 0 ) && 80 === Intelligence_Wiki_Public_Read_Policy::graph_limit( 1000 ), 'limits are filterable' );
$GLOBALS['intel_filters']['intelligence_public_wiki_graph_limits'] = array();

$GLOBALS['intel_user'] = $privileged;
intel_graph_limits_assert( 0 === Intelligence_Wiki_Public_Read_Policy::graph_limit( 0 ), 'privileged limit 0 still means all' );
$graph = Intelligence_Rest_Wiki_Controller::get_graph( new WP_REST_Request( array( 'root' => 'acme', 'limit' => 0 ) ) )->data;
intel_graph_limits_assert( count( $graph['nodes'] ) > 500, 'privileged graph without limit returns every node' );

echo "\nAll graph totals and limit read-policy checks passed.\n";
