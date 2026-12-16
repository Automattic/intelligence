<?php
/**
 * Smoke: public graph reads only show entity labels, aliases, and facts
 * contributed by pages the reader may read.
 *
 * The `falcon` root holds a published page (31), a published page citing a
 * source-restricted record (32), and a published page whose content is later
 * edited (33). Page 31 and page 32 both describe "Project Falcon"; page 32
 * gives it a label and alias carrying the marker "takeover" and relates it to
 * an entity marked "globex". Rows with no source page carry the marker
 * "zephyr".
 *
 * Anonymous public-mode readers must not see any marker, whatever order the
 * pages were written in, across entity search, related entities, brain
 * retrieval, graph nodes and edges, analytics, and recent signals. Editing a
 * page removes the relations, quotes, and aliases extracted from it.
 *
 *   php tests/access/graph-entity-contribution-read-policy-smoke.php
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
	public string $post_type         = 'wiki';
	public string $post_title;
	public string $post_name;
	public string $post_status       = 'publish';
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
	private string $message;
	public function __construct( string $_code = '', string $message = '' ) {
		$this->message = $message;
	}
	public function get_error_message(): string {
		return $this->message;
	}
}

class WP_Query {
	public array $posts      = array();
	public int $found_posts  = 0;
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
	return 'https://example.test/wiki/page-' . (int) $post_id;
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
		if ( 'any' === $status && 'trash' === $post->post_status ) {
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
function add_action( $hook, $callback, $priority = 10, $accepted_args = 1 ): void {
	$GLOBALS['intel_actions'][ $hook ][] = compact( 'callback', 'accepted_args' );
}
function do_action( $hook, ...$args ): void {
	foreach ( $GLOBALS['intel_actions'][ $hook ] ?? array() as $entry ) {
		call_user_func_array( $entry['callback'], array_slice( $args, 0, (int) $entry['accepted_args'] ) );
	}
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
 * In-memory graph tables.
 */
class Intelligence_Graph_Contribution_Test_WPDB {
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
	private function set( string $table_or_query ): string {
		return str_contains( $table_or_query, 'graph_entities' ) ? 'entities' : 'relations';
	}
	public function insert( string $table, array $data ): bool {
		$data['id']                     = $this->next_id++;
		$this->{$this->set( $table )}[] = $data;
		return true;
	}
	public function update( string $table, array $data, array $where ): bool {
		$set = $this->set( $table );
		foreach ( $this->{$set} as &$row ) {
			if ( (int) $row['id'] === (int) $where['id'] ) {
				$row = array_merge( $row, $data );
				return true;
			}
		}
		return false;
	}
	public function delete( string $table, array $where, $_format = null ): int {
		$set          = $this->set( $table );
		$before       = count( $this->{$set} );
		$column       = (string) array_key_first( $where );
		$value        = (string) $where[ $column ];
		$this->{$set} = array_values( array_filter( $this->{$set}, static fn( array $row ): bool => (string) $row[ $column ] !== $value ) );
		return $before - count( $this->{$set} );
	}
	public function get_var( $prepared ) {
		$set = $this->set( $prepared['query'] );
		return count( array_filter( $this->{$set}, static fn( array $row ): bool => $row['root_slug'] === $prepared['args'][0] ) );
	}
	public function get_row( $prepared, $_output = ARRAY_A ) {
		$set = $this->set( $prepared['query'] );
		$key = 'entities' === $set ? 'canonical_id' : 'relation_key';
		foreach ( $this->{$set} as $row ) {
			if ( $row['root_slug'] === $prepared['args'][0] && $row[ $key ] === $prepared['args'][1] ) {
				return $row;
			}
		}
		return null;
	}
	public function get_results( $prepared, $_output = ARRAY_A ): array {
		$query = $prepared['query'];
		$args  = $prepared['args'];
		if ( str_contains( $query, 'WHERE page_id = %d' ) ) {
			$needle = str_replace( '\\', '', trim( (string) ( $args[1] ?? '' ), '%' ) );
			return array_values(
				array_filter(
					$this->{$this->set( $query )},
					static fn( array $row ): bool => (int) $row['page_id'] === (int) $args[0] || ( '' !== $needle && str_contains( (string) ( $row['contributions'] ?? '' ), $needle ) )
				)
			);
		}
		$rows = array_values( array_filter( $this->{$this->set( $query )}, static fn( array $row ): bool => $row['root_slug'] === $args[0] ) );
		if ( 'entities' === $this->set( $query ) ) {
			usort( $rows, static fn( $a, $b ): int => strcmp( $a['label'], $b['label'] ) );
			return $rows;
		}
		if ( str_contains( $query, 'subject_id = %s' ) ) {
			$rows = array_values( array_filter( $rows, static fn( $row ): bool => $row['subject_id'] === $args[1] || $row['object_id'] === $args[2] ) );
		}
		return $rows;
	}
}

$GLOBALS['wpdb']          = new Intelligence_Graph_Contribution_Test_WPDB();
$GLOBALS['intel_filters'] = array();
$GLOBALS['intel_actions'] = array();
$GLOBALS['intel_meta']    = array();
$GLOBALS['intel_options'] = array(
	'intelligence_wiki_visibility' => 'public',
	'blog_public'                  => '1',
);
$GLOBALS['intel_user']    = array();
$GLOBALS['intel_posts']   = array(
	30 => new WP_Post( array( 'ID' => 30, 'post_title' => 'Falcon', 'post_name' => 'falcon', 'post_parent' => 0, 'post_content' => 'Falcon root.' ) ),
	31 => new WP_Post( array( 'ID' => 31, 'post_title' => 'Falcon Team', 'post_name' => 'team', 'post_parent' => 30, 'post_content' => 'The Falcon team leads Project Falcon.' ) ),
	32 => new WP_Post( array( 'ID' => 32, 'post_title' => 'Falcon Deal', 'post_name' => 'deal', 'post_parent' => 30, 'post_content' => 'Project Falcon is the takeover of Globex.' ) ),
	33 => new WP_Post( array( 'ID' => 33, 'post_title' => 'Falcon Ops', 'post_name' => 'ops', 'post_parent' => 30, 'post_content' => 'Falcon Ops runs Project Falcon. Falcon Ops reports weekly.' ) ),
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
require_once $root . '/inc/wiki/class-intelligence-wiki-graph-page-lifecycle.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-graph-canonicalizer.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-graph-schema.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-graph-extractor.php';
require_once $root . '/inc/abilities/wiki/class-wiki-ability-base.php';
require_once $root . '/inc/abilities/wiki/class-wiki-helpers.php';
require_once $root . '/inc/abilities/wiki/class-wiki-brain-retrieve-ability.php';
require_once $root . '/inc/abilities/wiki/class-wiki-brain-recent-signals-ability.php';
require_once $root . '/inc/abilities/wiki/class-wiki-graph-search-entities-ability.php';
require_once $root . '/inc/abilities/wiki/class-wiki-graph-related-entities-ability.php';
require_once $root . '/inc/api/class-intelligence-rest-wiki-controller.php';

function intel_contrib_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

echo "=== graph-entity-contribution-read-policy-smoke ===\n";

add_filter(
	'intelligence_wiki_roots',
	static function ( array $roots ): array {
		$roots['falcon'] = array(
			'slug'          => 'falcon',
			'display_title' => 'Falcon',
			'type'          => 'domain',
		);
		return $roots;
	}
);
add_filter(
	'intelligence_wiki_brains',
	static function ( array $brains ): array {
		$brains['falcon'] = array(
			'root'          => 'falcon',
			'agent'         => 'falcon-wiki',
			'display_title' => 'Falcon Wiki Brain',
			'graph_config'  => array(
				'enabled'             => true,
				'entity_types'        => array( 'project', 'team', 'company' ),
				'relation_predicates' => array( 'leads' => array( 'label' => 'Leads' ) ),
			),
		);
		return $brains;
	}
);
Intelligence_Wiki_Graph_Page_Lifecycle::register();
Intelligence_Wiki_Provenance::upsert_source( 31, array( 'provider' => 'docs', 'source_id' => 'team-doc', 'title' => 'Team doc', 'source_visibility' => 'public' ) );
Intelligence_Wiki_Provenance::upsert_source( 32, array( 'provider' => 'slack', 'source_id' => 'deal-thread', 'title' => 'Deal thread', 'source_visibility' => 'internal' ) );

$store  = 'Intelligence_Wiki_Graph_Store';
$writes = array(
	31 => static function () use ( $store ): void {
		$store::upsert_entity( 'falcon', array( 'canonical_id' => 'project-falcon', 'label' => 'Project Falcon', 'type' => 'project', 'aliases' => array( 'Falcon' ), 'page_id' => 31 ) );
		$store::upsert_entity( 'falcon', array( 'canonical_id' => 'falcon-team', 'label' => 'Falcon Team', 'type' => 'team', 'page_id' => 31 ) );
		$store::upsert_relation( 'falcon', array( 'subject' => 'falcon-team', 'predicate' => 'leads', 'object' => 'project-falcon', 'page_id' => 31, 'provenance' => array( 'provider' => 'docs', 'source_id' => 'team-doc', 'quote' => 'The Falcon team leads Project Falcon.' ) ) );
	},
	32 => static function () use ( $store ): void {
		$store::upsert_entity( 'falcon', array( 'canonical_id' => 'project-falcon', 'label' => 'Falcon Takeover Programme', 'type' => 'project', 'aliases' => array( 'ACME-takeover' ), 'page_id' => 32 ) );
		$store::upsert_entity( 'falcon', array( 'canonical_id' => 'globex', 'label' => 'Globex', 'type' => 'company', 'page_id' => 32 ) );
		$store::upsert_relation( 'falcon', array( 'subject' => 'project-falcon', 'predicate' => 'acquires', 'object' => 'globex', 'page_id' => 32, 'provenance' => array( 'provider' => 'slack', 'source_id' => 'deal-thread', 'quote' => 'Project Falcon is the takeover of Globex.' ) ) );
	},
	33 => static function () use ( $store ): void {
		$store::upsert_entity( 'falcon', array( 'canonical_id' => 'project-falcon', 'label' => 'Project Falcon', 'type' => 'project', 'aliases' => array( 'Falcon Programme' ), 'page_id' => 33 ) );
		$store::upsert_entity( 'falcon', array( 'canonical_id' => 'falcon-ops', 'label' => 'Falcon Ops', 'type' => 'team', 'page_id' => 33 ) );
		$store::upsert_relation( 'falcon', array( 'subject' => 'falcon-ops', 'predicate' => 'runs', 'object' => 'project-falcon', 'page_id' => 33, 'provenance' => array( 'provider' => 'docs', 'source_id' => 'ops-doc', 'quote' => 'Falcon Ops runs Project Falcon.' ) ) );
		$store::upsert_relation( 'falcon', array( 'subject' => 'falcon-ops', 'predicate' => 'reports', 'object_kind' => 'literal', 'object' => 'weekly cadence', 'page_id' => 33, 'provenance' => array( 'provider' => 'docs', 'source_id' => 'ops-doc', 'quote' => 'Falcon Ops reports weekly.' ) ) );
	},
	0  => static function () use ( $store ): void {
		$store::upsert_entity( 'falcon', array( 'canonical_id' => 'zephyr', 'label' => 'Zephyr', 'type' => 'company' ) );
		$store::upsert_relation( 'falcon', array( 'subject' => 'falcon-team', 'predicate' => 'partners-with', 'object' => 'zephyr', 'provenance' => array( 'provider' => 'docs', 'quote' => 'Falcon team partners with Zephyr.' ) ) );
		$store::upsert_relation( 'falcon', array( 'subject' => 'project-falcon', 'predicate' => 'codename', 'object_kind' => 'literal', 'object' => 'Zephyr Line', 'provenance' => array( 'provider' => 'docs', 'quote' => 'Codename Zephyr Line.' ) ) );
	},
);

$rest_data = static fn( $response ) => $response->data;
$recent    = new ReflectionMethod( 'Intelligence_Wiki_Brain_Recent_Signals_Ability', 'graph_signals' );
$paths     = array(
	'REST graph'                => static fn() => $rest_data( Intelligence_Rest_Wiki_Controller::get_graph( new WP_REST_Request( array( 'root' => 'falcon', 'limit' => 0 ) ) ) ),
	'REST global graph'         => static fn() => $rest_data( Intelligence_Rest_Wiki_Controller::get_global_graph( new WP_REST_Request( array( 'roots' => 'falcon', 'mode' => 'full' ) ) ) ),
	'REST graph analytics'      => static fn() => $rest_data( Intelligence_Rest_Wiki_Controller::get_graph_analytics( new WP_REST_Request( array( 'root' => 'falcon', 'limit' => 25, 'stale_days' => 30 ) ) ) ),
	'graph search'              => static fn() => Intelligence_Wiki_Graph_Search_Entities_Ability::execute( array( 'root' => 'falcon', 'query' => '' ) ),
	'graph search (Falcon)'     => static fn() => Intelligence_Wiki_Graph_Search_Entities_Ability::execute( array( 'root' => 'falcon', 'query' => 'Falcon' ) ),
	'graph search (alias)'      => static fn() => Intelligence_Wiki_Graph_Search_Entities_Ability::execute( array( 'root' => 'falcon', 'query' => 'ACME-takeover' ) ),
	'graph related'             => static fn() => array(
		Intelligence_Wiki_Graph_Related_Entities_Ability::execute( array( 'root' => 'falcon', 'entity' => 'project-falcon' ) ),
		Intelligence_Wiki_Graph_Related_Entities_Ability::execute( array( 'root' => 'falcon', 'entity' => 'falcon-team' ) ),
		Intelligence_Wiki_Graph_Related_Entities_Ability::execute( array( 'root' => 'falcon', 'entity' => 'globex' ) ),
		Intelligence_Wiki_Graph_Related_Entities_Ability::execute( array( 'root' => 'falcon', 'entity' => 'zephyr' ) ),
	),
	'graph related (alias)'     => static fn() => Intelligence_Wiki_Graph_Related_Entities_Ability::execute( array( 'root' => 'falcon', 'entity' => 'ACME-takeover' ) ),
	'brain retrieve'            => static fn() => Intelligence_Wiki_Brain_Retrieve_Ability::execute( array( 'root' => 'falcon', 'query' => 'Falcon', 'entity' => 'project-falcon' ) )['graph'],
	'brain retrieve (alias)'    => static fn() => Intelligence_Wiki_Brain_Retrieve_Ability::execute( array( 'root' => 'falcon', 'query' => 'ACME-takeover' ) )['graph'],
	'recent signals graph'      => static fn() => $recent->invoke( null, 'falcon', array(), 25 ),
);

$markers = static function ( string $json, array $words, array $pages ): array {
	$found = array();
	foreach ( $words as $word ) {
		if ( false !== stripos( $json, $word ) ) {
			$found[] = $word;
		}
	}
	foreach ( $pages as $page_id ) {
		if ( str_contains( $json, 'page-' . $page_id ) || preg_match( '/"page_id":' . $page_id . '\b/', $json ) ) {
			$found[] = 'page ' . $page_id;
		}
	}
	return $found;
};

$reset = static function (): void {
	$GLOBALS['wpdb']->entities  = array();
	$GLOBALS['wpdb']->relations = array();
};

// Drop echoed request inputs so only returned graph data is inspected.
$without_inputs = static function ( $value ) use ( &$without_inputs ) {
	if ( ! is_array( $value ) ) {
		return $value;
	}
	unset( $value['query'], $value['input'] );
	return array_map( $without_inputs, $value );
};

foreach ( array( 'restricted page first' => array( 32, 31, 33, 0 ), 'restricted page last' => array( 31, 0, 33, 32 ) ) as $order_label => $order ) {
	echo "\n[anonymous, {$order_label}: restricted and unattributed contributions hidden]\n";
	$reset();
	$GLOBALS['intel_user'] = array();
	foreach ( $order as $page_id ) {
		$writes[ $page_id ]();
	}

	foreach ( $paths as $label => $path ) {
		$json  = (string) json_encode( $without_inputs( $path() ) );
		$found = $markers( $json, array( 'takeover', 'globex', 'zephyr' ), array( 32 ) );
		intel_contrib_assert( empty( $found ), "{$label} hides restricted and unattributed contributions" . ( $found ? ' (found: ' . implode( ', ', $found ) . ')' : '' ) );
	}

	$search  = Intelligence_Wiki_Graph_Search_Entities_Ability::execute( array( 'root' => 'falcon', 'query' => 'Falcon' ) );
	$falcon  = array_values( array_filter( $search['entities'], static fn( array $e ): bool => 'project-falcon' === $e['canonical_id'] ) )[0] ?? array();
	intel_contrib_assert( 'Project Falcon' === ( $falcon['label'] ?? '' ), 'shared entity shows the label a readable page wrote' );
	intel_contrib_assert( in_array( 'Falcon', $falcon['aliases'] ?? array(), true ) && in_array( 'Falcon Programme', $falcon['aliases'] ?? array(), true ), 'shared entity keeps aliases from readable pages' );
	intel_contrib_assert( in_array( (int) ( $falcon['page_id'] ?? 0 ), array( 31, 33 ), true ) && ! isset( $falcon['contributions'] ), 'shared entity points at a readable page and omits per-page provenance' );

	$alias = $paths['graph search (alias)']();
	intel_contrib_assert( array() === $alias['entities'], 'restricted alias does not match any entity' );
	$related = $paths['graph related (alias)']();
	intel_contrib_assert( false === $related['success'], 'restricted alias does not resolve to an entity' );

	$graph      = $paths['REST graph']();
	$predicates = array_column( $graph['edges'], 'predicate' );
	intel_contrib_assert( in_array( 'leads', $predicates, true ) && in_array( 'runs', $predicates, true ), 'graph keeps edges from readable pages' );
	intel_contrib_assert( ! in_array( 'partners-with', $predicates, true ), 'edge without a source page is dropped' );

	echo "\n[privileged, {$order_label}: full visibility]\n";
	$GLOBALS['intel_user'] = array( 'id' => 7, 'caps' => array( 'read', 'edit_pages' ) );
	$json                  = (string) json_encode( $paths['graph search (Falcon)']() );
	intel_contrib_assert( str_contains( $json, 'ACME-takeover' ), 'editor search still includes restricted-page aliases' );
	$json = (string) json_encode( $paths['REST graph']() );
	intel_contrib_assert( str_contains( $json, 'partners-with' ) && str_contains( $json, 'Globex' ), 'editor graph still includes unattributed and restricted facts' );
	$GLOBALS['intel_user'] = array();
}

echo "\n[editing a page removes its relations, quotes, and aliases]\n";
$before                             = clone $GLOBALS['intel_posts'][33];
$GLOBALS['intel_posts'][33]->post_content = 'Falcon Ops reports weekly.';
do_action( 'post_updated', 33, $GLOBALS['intel_posts'][33], $before );
$after_edit = array(
	'REST graph'           => $paths['REST graph'],
	'REST global graph'    => $paths['REST global graph'],
	'REST graph analytics' => $paths['REST graph analytics'],
	'graph search'         => $paths['graph search (Falcon)'],
	'graph related'        => $paths['graph related'],
	'brain retrieve'       => $paths['brain retrieve'],
	'recent signals graph' => $paths['recent signals graph'],
);
foreach ( $after_edit as $label => $path ) {
	$json  = (string) json_encode( $path() );
	$found = $markers( $json, array( 'Falcon Ops runs', 'Falcon Programme', '"runs"', 'weekly cadence' ), array( 33 ) );
	intel_contrib_assert( empty( $found ), "{$label} drops facts from the edited page" . ( $found ? ' (found: ' . implode( ', ', $found ) . ')' : '' ) );
}
intel_contrib_assert( ! in_array( 33, array_map( 'intval', array_column( $GLOBALS['wpdb']->relations, 'page_id' ) ), true ), 'edited page relation rows are removed' );
$stored = array_column( $GLOBALS['wpdb']->entities, null, 'canonical_id' );
intel_contrib_assert( ! isset( $stored['falcon-ops'] ), 'entity only the edited page described is removed' );
intel_contrib_assert( ! str_contains( (string) $stored['project-falcon']['aliases'], 'Falcon Programme' ) && ! str_contains( (string) $stored['project-falcon']['contributions'], '"page_id":33,' ), 'shared entity no longer stores the edited page aliases' );
intel_contrib_assert( 'Falcon Takeover Programme' !== $paths['graph search (Falcon)']()['entities'][0]['label'], 'shared entity label still comes from a readable page' );

$count = count( $GLOBALS['wpdb']->relations );
do_action( 'post_updated', 31, $GLOBALS['intel_posts'][31], clone $GLOBALS['intel_posts'][31] );
intel_contrib_assert( count( $GLOBALS['wpdb']->relations ) === $count, 'saving a page without content changes keeps its rows' );

echo "\n[extraction confines rows to the pages it read]\n";
$scope   = new ReflectionMethod( 'Intelligence_Wiki_Graph_Extractor', 'scope_candidate_to_pages' );
$parsed  = array(
	'success' => true,
	'payload' => array(
		'root'      => 'falcon',
		'entities'  => array(
			array( 'canonical_id' => 'falcon-team', 'label' => 'Falcon Team', 'type' => 'team', 'page_id' => 31 ),
			array( 'canonical_id' => 'project-falcon', 'label' => 'Project Falcon', 'type' => 'project', 'page_id' => 31 ),
			array( 'canonical_id' => 'globex', 'label' => 'Globex', 'type' => 'company', 'page_id' => 999 ),
			array( 'canonical_id' => 'zephyr', 'label' => 'Zephyr', 'type' => 'company' ),
		),
		'relations' => array(
			array( 'subject' => 'falcon-team', 'predicate' => 'leads', 'object' => 'project-falcon', 'page_id' => 33 ),
			array( 'subject' => 'project-falcon', 'predicate' => 'acquires', 'object' => 'globex', 'page_id' => 31 ),
			array( 'subject' => 'falcon-team', 'predicate' => 'leads', 'object' => 'project-falcon' ),
		),
	),
);
$multi   = $scope->invoke( null, $parsed, array( 'pages' => array( array( 'id' => 31 ), array( 'id' => 33 ) ) ) );
intel_contrib_assert( array( 'falcon-team', 'project-falcon' ) === array_column( $multi['payload']['entities'], 'canonical_id' ), 'entities with an unknown or missing page are dropped' );
intel_contrib_assert( array( 33 ) === array_column( $multi['payload']['relations'], 'page_id' ), 'relations with an unknown page, a missing page, or a dropped endpoint are dropped' );
$single  = $scope->invoke( null, $parsed, array( 'pages' => array( array( 'id' => 31 ) ) ) );
intel_contrib_assert( array( 31, 31, 31, 31 ) === array_column( $single['payload']['entities'], 'page_id' ), 'single-page extraction attributes rows to that page' );
intel_contrib_assert( array( 31, 31, 31 ) === array_column( $single['payload']['relations'], 'page_id' ), 'single-page extraction attributes relations to that page' );

echo "\nAll graph entity contribution read policy smoke tests passed.\n";
