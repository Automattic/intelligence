<?php
/**
 * Smoke: public knowledge-graph reads only expose facts from published pages.
 *
 * The `acme` root holds a published page (21), a draft page (22), and a page
 * that was published when its graph rows were stored and is then trashed
 * (23). Graph rows exist for all three, as left behind by an extraction that
 * predates published-only selection. Facts unique to the draft page carry the
 * marker "quasar", facts unique to the trashed page carry "nimbus". One
 * shared entity ("Acme Platform") was last recorded against the draft page
 * but is also referenced by a relation on the published page.
 *
 * Anonymous public-mode readers must see the published page's facts and none
 * of the markers, page IDs, or page URLs of the draft or trashed page across
 * the graph REST routes, analytics, graph abilities, brain retrieval, and
 * recent-signals graph context. Privileged readers keep full visibility.
 * Extraction dry-runs list published candidates only, and status/trash/delete
 * lifecycle hooks prune rows sourced from a page that leaves publish.
 *
 *   php tests/access/graph-publish-status-read-policy-smoke.php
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
	public string $post_password     = '';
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
class Intelligence_Graph_Status_Test_WPDB {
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
		$set     = $this->set( $table );
		$before  = count( $this->{$set} );
		$column  = (string) array_key_first( $where );
		$value   = (string) $where[ $column ];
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
			return array_values( array_filter( $this->{$this->set( $query )}, static fn( array $row ): bool => (int) $row['page_id'] === (int) $args[0] ) );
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

$GLOBALS['wpdb']          = new Intelligence_Graph_Status_Test_WPDB();
$GLOBALS['intel_filters'] = array();
$GLOBALS['intel_actions'] = array();
$GLOBALS['intel_meta']    = array();
$GLOBALS['intel_options'] = array(
	'intelligence_wiki_visibility' => 'public',
	'blog_public'                  => '1',
);
$GLOBALS['intel_user']    = array();
$GLOBALS['intel_posts']   = array(
	20 => new WP_Post( array( 'ID' => 20, 'post_title' => 'Acme', 'post_name' => 'acme', 'post_parent' => 0, 'post_content' => 'Acme root.' ) ),
	21 => new WP_Post( array( 'ID' => 21, 'post_title' => 'Acme Roadmap', 'post_name' => 'roadmap', 'post_parent' => 20, 'post_content' => 'The Acme roadmap runs on the Acme platform.' ) ),
	22 => new WP_Post( array( 'ID' => 22, 'post_title' => 'Acme Next Steps', 'post_name' => 'next-steps', 'post_status' => 'draft', 'post_parent' => 20, 'post_content' => 'Acme plans the Quasar deal.' ) ),
	23 => new WP_Post( array( 'ID' => 23, 'post_title' => 'Acme Partners', 'post_name' => 'partners', 'post_parent' => 20, 'post_content' => 'Acme partners with Nimbus.' ) ),
	24 => new WP_Post( array( 'ID' => 24, 'post_title' => 'Acme Vault', 'post_name' => 'vault', 'post_parent' => 20, 'post_password' => 'hunter2', 'post_content' => 'Acme vault figures.' ) ),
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

function intel_status_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

echo "=== graph-publish-status-read-policy-smoke ===\n";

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
			'graph_config'  => array(
				'enabled'             => true,
				'entity_types'        => array( 'project', 'product', 'company' ),
				'relation_predicates' => array( 'runs-on' => array( 'label' => 'Runs on' ) ),
			),
		);
		return $brains;
	}
);
Intelligence_Wiki_Graph_Page_Lifecycle::register();

echo "\n[extraction selects published pages only]\n";
$dry_run  = Intelligence_Wiki_Graph_Extractor::dry_run( array( 'root' => 'acme' ) );
$page_ids = array_map( 'intval', array_column( (array) ( $dry_run['pages'] ?? array() ), 'id' ) );
intel_status_assert( ! empty( $dry_run['success'] ), 'dry-run succeeds for the configured root' );
intel_status_assert( in_array( 21, $page_ids, true ) && in_array( 23, $page_ids, true ), 'dry-run lists published pages as candidates' );
intel_status_assert( ! in_array( 22, $page_ids, true ), 'dry-run does not list the draft page as a candidate' );
intel_status_assert( ! in_array( 24, $page_ids, true ), 'dry-run does not list the password-protected page as a candidate' );

// Graph rows as left by an extraction that also indexed the draft page.
$store = 'Intelligence_Wiki_Graph_Store';
$store::upsert_entity( 'acme', array( 'canonical_id' => 'acme-roadmap', 'label' => 'Acme Roadmap', 'type' => 'project', 'page_id' => 21 ) );
$store::upsert_entity( 'acme', array( 'canonical_id' => 'acme-platform', 'label' => 'Acme Platform', 'type' => 'product', 'page_id' => 22, 'aliases' => array( 'Quasar Platform' ) ) );
$store::upsert_entity( 'acme', array( 'canonical_id' => 'quasar', 'label' => 'Quasar', 'type' => 'company', 'page_id' => 22 ) );
$store::upsert_entity( 'acme', array( 'canonical_id' => 'nimbus', 'label' => 'Nimbus', 'type' => 'company', 'page_id' => 23 ) );
$store::upsert_relation( 'acme', array( 'subject' => 'acme-roadmap', 'predicate' => 'runs-on', 'object' => 'acme-platform', 'page_id' => 21, 'provenance' => array( 'provider' => 'wiki', 'source_id' => 'page-21', 'quote' => 'The Acme roadmap runs on the Acme platform.' ) ) );
// Edge between two otherwise public entities, extracted from the draft page.
$store::upsert_relation( 'acme', array( 'subject' => 'acme-roadmap', 'predicate' => 'blocked-by', 'object' => 'acme-platform', 'page_id' => 22, 'provenance' => array( 'provider' => 'wiki', 'source_id' => 'page-22', 'quote' => 'Quasar deal blocks the platform.' ) ) );
$store::upsert_relation( 'acme', array( 'subject' => 'acme-roadmap', 'predicate' => 'codename', 'object_kind' => 'literal', 'object' => 'Quasar Codename', 'page_id' => 22 ) );
$store::upsert_relation( 'acme', array( 'subject' => 'acme-roadmap', 'predicate' => 'acquires', 'object' => 'quasar', 'page_id' => 22, 'provenance' => array( 'provider' => 'wiki', 'source_id' => 'page-22', 'quote' => 'Acme plans the Quasar deal.' ) ) );
$store::upsert_relation( 'acme', array( 'subject' => 'acme-roadmap', 'predicate' => 'partners-with', 'object' => 'nimbus', 'page_id' => 23, 'provenance' => array( 'provider' => 'wiki', 'source_id' => 'page-23', 'quote' => 'Acme partners with Nimbus.' ) ) );
intel_status_assert( 4 === count( $GLOBALS['wpdb']->entities ) && 5 === count( $GLOBALS['wpdb']->relations ), 'graph rows seeded for published, draft, and soon-trashed pages' );

$rest_data = static fn( $response ) => $response->data;
$recent    = new ReflectionMethod( 'Intelligence_Wiki_Brain_Recent_Signals_Ability', 'graph_signals' );

$paths = array(
	'REST graph'           => static fn() => $rest_data( Intelligence_Rest_Wiki_Controller::get_graph( new WP_REST_Request( array( 'root' => 'acme', 'limit' => 0 ) ) ) ),
	'REST global graph'    => static fn() => $rest_data( Intelligence_Rest_Wiki_Controller::get_global_graph( new WP_REST_Request( array( 'roots' => 'acme', 'mode' => 'full' ) ) ) ),
	'REST graph analytics' => static fn() => $rest_data( Intelligence_Rest_Wiki_Controller::get_graph_analytics( new WP_REST_Request( array( 'root' => 'acme', 'limit' => 25, 'stale_days' => 30 ) ) ) ),
	'graph search'         => static fn() => Intelligence_Wiki_Graph_Search_Entities_Ability::execute( array( 'root' => 'acme', 'query' => '' ) ),
	'graph search (query)' => static fn() => Intelligence_Wiki_Graph_Search_Entities_Ability::execute( array( 'root' => 'acme', 'query' => 'platform' ) ),
	'graph related'        => static fn() => array(
		Intelligence_Wiki_Graph_Related_Entities_Ability::execute( array( 'root' => 'acme', 'entity' => 'acme-roadmap' ) ),
		Intelligence_Wiki_Graph_Related_Entities_Ability::execute( array( 'root' => 'acme', 'entity' => 'acme-platform' ) ),
		Intelligence_Wiki_Graph_Related_Entities_Ability::execute( array( 'root' => 'acme', 'entity' => 'quasar' ) ),
		Intelligence_Wiki_Graph_Related_Entities_Ability::execute( array( 'root' => 'acme', 'entity' => 'nimbus' ) ),
	),
	'brain retrieve'       => static fn() => Intelligence_Wiki_Brain_Retrieve_Ability::execute( array( 'root' => 'acme', 'query' => 'Acme', 'entity' => 'acme-roadmap' ) )['graph'],
	'brain retrieve (shared entity)' => static fn() => Intelligence_Wiki_Brain_Retrieve_Ability::execute( array( 'root' => 'acme', 'query' => 'platform', 'entity' => 'acme-platform' ) )['graph'],
	'recent signals graph' => static fn() => $recent->invoke( null, 'acme', array(), 25 ),
);

$hidden_markers = static function ( string $json, array $pages, array $words ): array {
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

// The soon-trashed page is still published at this point.
echo "\n[anonymous: draft page facts hidden, published facts shown]\n";
$GLOBALS['intel_user'] = array();
foreach ( $paths as $label => $path ) {
	$json  = (string) json_encode( $path() );
	$found = $hidden_markers( $json, array( 22 ), array( 'quasar' ) );
	intel_status_assert( empty( $found ), "{$label} hides draft-page facts" . ( $found ? ' (found: ' . implode( ', ', $found ) . ')' : '' ) );
}

$graph       = $paths['REST graph']();
$node_ids    = array_column( $graph['nodes'], 'id' );
$predicates  = array_column( $graph['edges'], 'predicate' );
$platform    = $graph['nodes'][ array_search( 'acme-platform', $node_ids, true ) ] ?? array();
intel_status_assert( in_array( 'acme-roadmap', $node_ids, true ) && in_array( 'nimbus', $node_ids, true ), 'graph keeps entities from published pages' );
intel_status_assert( in_array( 'runs-on', $predicates, true ) && in_array( 'partners-with', $predicates, true ), 'graph keeps edges extracted from published pages' );
intel_status_assert( ! in_array( 'blocked-by', $predicates, true ), 'edge between public entities extracted from the draft page is dropped' );
intel_status_assert( 'acme-platform' === ( $platform['id'] ?? '' ) && 0 === $platform['page_id'] && '' === $platform['page_url'], 'shared entity kept without the draft page ID or URL' );
intel_status_assert( ! isset( $graph['omitted'] ) && ! isset( $graph['diagnostics'] ), 'graph does not report omission counts to anonymous callers' );

$related = Intelligence_Wiki_Graph_Related_Entities_Ability::execute( array( 'root' => 'acme', 'entity' => 'quasar' ) );
intel_status_assert( false === $related['success'] && 'Entity not found in root.' === $related['message'], 'draft-only entity is reported as not found' );
$related = Intelligence_Wiki_Graph_Related_Entities_Ability::execute( array( 'root' => 'acme', 'entity' => 'acme-platform' ) );
intel_status_assert( true === $related['success'] && array( 'runs-on' ) === array_column( $related['relations'], 'predicate' ), 'shared entity related view keeps only the published relation' );
intel_status_assert( array() === $related['entity']['aliases'] && ! isset( $related['entity']['page_url'] ), 'shared entity related view drops draft-page aliases and URL' );

$analytics = $paths['REST graph analytics']();
$quotes    = (string) json_encode( $analytics );
intel_status_assert( str_contains( $quotes, 'runs on the Acme platform' ), 'analytics keeps the published page quote' );

echo "\n[privileged readers keep full visibility]\n";
$GLOBALS['intel_user'] = array( 'id' => 7, 'caps' => array( 'read', 'edit_pages' ) );
$editor_graph          = $paths['REST graph']();
$editor_predicates     = array_column( $editor_graph['edges'], 'predicate' );
intel_status_assert( in_array( 'blocked-by', $editor_predicates, true ) && in_array( 'acquires', $editor_predicates, true ), 'editor graph still includes draft-page edges' );
intel_status_assert( str_contains( (string) json_encode( $paths['graph search']() ), 'Quasar' ), 'editor graph search still includes draft-page entities' );

echo "\n[trashed page: facts hidden on read, rows pruned by lifecycle hooks]\n";
$GLOBALS['intel_user']                  = array();
$GLOBALS['intel_posts'][23]->post_status = 'trash';
foreach ( $paths as $label => $path ) {
	$json  = (string) json_encode( $path() );
	$found = $hidden_markers( $json, array( 22, 23 ), array( 'quasar', 'nimbus' ) );
	intel_status_assert( empty( $found ), "{$label} hides draft and trashed page facts before pruning" . ( $found ? ' (found: ' . implode( ', ', $found ) . ')' : '' ) );
}

do_action( 'transition_post_status', 'trash', 'publish', $GLOBALS['intel_posts'][23] );
do_action( 'trashed_post', 23 );
$remaining_pages = array_unique( array_merge( array_column( $GLOBALS['wpdb']->relations, 'page_id' ), array_column( $GLOBALS['wpdb']->entities, 'page_id' ) ) );
intel_status_assert( ! in_array( 23, array_map( 'intval', $remaining_pages ), true ), 'leaving publish prunes relation and entity rows sourced from the page' );
intel_status_assert( ! in_array( 'nimbus', array_column( $GLOBALS['wpdb']->entities, 'canonical_id' ), true ), 'entity referenced only by the trashed page is removed' );

foreach ( $paths as $label => $path ) {
	$json  = (string) json_encode( $path() );
	$found = $hidden_markers( $json, array( 22, 23 ), array( 'quasar', 'nimbus' ) );
	intel_status_assert( empty( $found ), "{$label} hides draft and trashed page facts after pruning" . ( $found ? ' (found: ' . implode( ', ', $found ) . ')' : '' ) );
}
$graph = $paths['REST graph']();
intel_status_assert( in_array( 'runs-on', array_column( $graph['edges'], 'predicate' ), true ), 'published page facts still appear after pruning' );

echo "\n[draft deletion prunes rows but keeps entities other pages reference]\n";
do_action( 'before_delete_post', 22 );
$entity_ids = array_column( $GLOBALS['wpdb']->entities, 'canonical_id' );
intel_status_assert( ! in_array( 22, array_map( 'intval', array_column( $GLOBALS['wpdb']->relations, 'page_id' ) ), true ), 'deleting the draft prunes its relations' );
intel_status_assert( ! in_array( 'quasar', $entity_ids, true ) && in_array( 'acme-platform', $entity_ids, true ), 'unreferenced draft entity removed, shared entity kept' );

echo "\n[non-wiki posts and status changes that stay published are ignored]\n";
$relation_count = count( $GLOBALS['wpdb']->relations );
do_action( 'transition_post_status', 'publish', 'publish', $GLOBALS['intel_posts'][21] );
do_action( 'transition_post_status', 'draft', 'publish', new WP_Post( array( 'ID' => 21, 'post_type' => 'post', 'post_title' => 'x', 'post_name' => 'x', 'post_parent' => 0, 'post_content' => '' ) ) );
intel_status_assert( count( $GLOBALS['wpdb']->relations ) === $relation_count, 'published page rows untouched' );

echo "\n[a published page gaining a password has its rows pruned]\n";
$before                                   = clone $GLOBALS['intel_posts'][21];
$GLOBALS['intel_posts'][21]->post_password = 'hunter2';
do_action( 'post_updated', 21, $GLOBALS['intel_posts'][21], $before );
intel_status_assert( ! in_array( 21, array_map( 'intval', array_column( $GLOBALS['wpdb']->relations, 'page_id' ) ), true ), 'setting a password prunes relations sourced from the page' );

echo "\nAll graph publish-status read policy smoke tests passed.\n";
