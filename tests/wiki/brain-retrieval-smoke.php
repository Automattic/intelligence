<?php
/**
 * Smoke tests for root-scoped wiki brain retrieval.
 *
 * Runs via:
 *
 *   php tests/wiki/brain-retrieval-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public int $ID;
		public string $post_title;
		public string $post_name;
		public string $post_status;
		public int $post_parent;
		public string $post_content;
		public string $post_modified;

		public function __construct( array $data ) {
			$this->ID            = (int) ( $data['ID'] ?? 0 );
			$this->post_title    = (string) ( $data['post_title'] ?? '' );
			$this->post_name     = (string) ( $data['post_name'] ?? '' );
			$this->post_status   = (string) ( $data['post_status'] ?? 'publish' );
			$this->post_parent   = (int) ( $data['post_parent'] ?? 0 );
			$this->post_content  = (string) ( $data['post_content'] ?? '' );
			$this->post_modified = (string) ( $data['post_modified'] ?? '2026-04-28 12:00:00' );
		}
	}
}

function __( $text, $_domain = 'default' ) { return $text; }

function sanitize_title( string $title ): string {
	$title = strtolower( trim( $title ) );
	$title = preg_replace( '/[^a-z0-9]+/', '-', $title );
	return trim( (string) $title, '-' );
}

function get_post_stati(): array { return array( 'publish' => 'publish', 'draft' => 'draft', 'private' => 'private' ); }
function has_blocks( string $_content ): bool { return false; }
function do_blocks( string $content ): string { return $content; }
function wp_strip_all_tags( string $text ): string { return strip_tags( $text ); }
function esc_url_raw( string $url ): string { return filter_var( $url, FILTER_SANITIZE_URL ) ? filter_var( $url, FILTER_SANITIZE_URL ) : ''; }
function current_time( string $_type ): string { return '2026-04-28 12:00:00'; }
function dbDelta( string $_sql ): void {}

function wp_json_encode( $value ): string {
	$encoded = json_encode( $value );
	return false === $encoded ? '' : $encoded;
}

function get_option( string $key, $default_value = false ) { return $GLOBALS['intel_options'][ $key ] ?? $default_value; }
function update_option( string $key, $value, $_autoload = null ): bool { $GLOBALS['intel_options'][ $key ] = $value; return true; }
function get_permalink( int $post_id ): string { return 'https://example.test/wiki/' . $post_id; }

function get_post( $post_id ) {
	return $GLOBALS['intel_posts'][ (int) $post_id ] ?? null;
}

function get_posts( array $args = array() ): array {
	$query  = strtolower( (string) ( $args['s'] ?? '' ) );
	$status = $args['post_status'] ?? 'publish';
	$limit  = (int) ( $args['posts_per_page'] ?? 20 );
	$out    = array();

	foreach ( $GLOBALS['intel_posts'] as $post ) {
		if ( 'wiki' !== ( $post->post_type ?? 'wiki' ) ) {
			continue;
		}
		if ( 'any' !== $status && $post->post_status !== $status ) {
			continue;
		}
		$haystack = strtolower( $post->post_title . ' ' . $post->post_content );
		if ( '' !== $query && false === strpos( $haystack, $query ) ) {
			continue;
		}
		$out[] = $post;
		if ( count( $out ) >= $limit ) {
			break;
		}
	}

	return $out;
}

function get_post_meta( int $post_id, string $key, bool $_single = false ) {
	if ( isset( $GLOBALS['intel_meta_reads'] ) && in_array( $key, array( Intelligence_Wiki_Provenance::META_PROVENANCE, Intelligence_Wiki_Provenance::META_FRESHNESS ), true ) ) {
		++$GLOBALS['intel_meta_reads'];
		$GLOBALS['intel_meta_reads_by_key'][ $key ][] = $post_id;
	}

	return $GLOBALS['intel_meta'][ $post_id ][ $key ] ?? '';
}

function update_post_meta( int $post_id, string $key, $value ): bool {
	$GLOBALS['intel_meta'][ $post_id ][ $key ] = $value;
	return true;
}

function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['intel_filters'][ $hook ][ $priority ][] = compact( 'callback', 'accepted_args' );
}

function apply_filters( string $hook, $value, ...$args ) {
	if ( empty( $GLOBALS['intel_filters'][ $hook ] ) ) {
		return $value;
	}

	ksort( $GLOBALS['intel_filters'][ $hook ] );
	foreach ( $GLOBALS['intel_filters'][ $hook ] as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			$value = call_user_func_array(
				$entry['callback'],
				array_slice( array_merge( array( $value ), $args ), 0, (int) $entry['accepted_args'] )
			);
		}
	}

	return $value;
}

class Intelligence_Brain_Retrieval_Test_WPDB {
	public string $prefix = 'wp_';
	public array $entities = array();
	public array $relations = array();
	private int $entity_next_id = 1;
	private int $relation_next_id = 1;

	public function get_charset_collate(): string { return 'DEFAULT CHARSET=utf8mb4'; }
	public function prepare( string $query, ...$args ): array { return array( 'query' => $query, 'args' => $args ); }

	public function insert( string $table, array $data ): bool {
		if ( str_contains( $table, 'entities' ) ) {
			$data['id'] = $this->entity_next_id++;
			$this->entities[] = $data;
			return true;
		}
		$data['id'] = $this->relation_next_id++;
		$this->relations[] = $data;
		return true;
	}

	public function update( string $table, array $data, array $where ): bool {
		$rows = str_contains( $table, 'entities' ) ? 'entities' : 'relations';
		foreach ( $this->{$rows} as &$row ) {
			if ( (int) $row['id'] === (int) $where['id'] ) {
				$row = array_merge( $row, $data );
				return true;
			}
		}
		return false;
	}

	public function get_row( $prepared, $_output = ARRAY_A ) {
		$query = $prepared['query'];
		$args  = $prepared['args'];
		if ( str_contains( $query, 'intelligence_wiki_graph_entities' ) ) {
			foreach ( $this->entities as $row ) {
				if ( $row['root_slug'] === $args[0] && $row['canonical_id'] === $args[1] ) {
					return $row;
				}
			}
			return null;
		}
		foreach ( $this->relations as $row ) {
			if ( $row['root_slug'] === $args[0] && $row['relation_key'] === $args[1] ) {
				return $row;
			}
		}
		return null;
	}

	public function get_results( $prepared, $_output = ARRAY_A ): array {
		$query = $prepared['query'];
		$args  = $prepared['args'];
		if ( str_contains( $query, 'intelligence_wiki_graph_entities' ) ) {
			$rows = array_values( array_filter( $this->entities, static fn( $row ): bool => $row['root_slug'] === $args[0] ) );
			if ( str_contains( $query, 'LIKE' ) ) {
				$needles = array_map(
					static fn( $value ): string => trim( str_replace( '\\', '', (string) $value ), '%' ),
					array_slice( $args, 1 )
				);
				$rows    = array_values( array_filter(
					$rows,
					static function ( $row ) use ( $needles ): bool {
						$haystack = strtolower( (string) ( $row['canonical_id'] ?? '' ) . ' ' . ( $row['label'] ?? '' ) . ' ' . ( $row['type'] ?? '' ) . ' ' . ( $row['aliases'] ?? '' ) );
						foreach ( $needles as $needle ) {
							if ( '' !== $needle && str_contains( $haystack, strtolower( $needle ) ) ) {
								return true;
							}
						}

						return false;
					}
				) );
			}
			usort( $rows, static fn( $a, $b ): int => strcmp( $a['label'], $b['label'] ) );
			$limit = str_contains( $query, 'LIMIT' ) ? (int) end( $args ) : 0;
			return $limit > 0 ? array_slice( $rows, 0, $limit ) : $rows;
		}
		$rows = array_values( array_filter(
			$this->relations,
			static fn( $row ): bool => $row['root_slug'] === $args[0] && ( $row['subject_id'] === $args[1] || $row['object_id'] === $args[2] )
		) );
		return array_slice( $rows, 0, (int) $args[3] );
	}
}

function intel_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

$GLOBALS['wpdb']          = new Intelligence_Brain_Retrieval_Test_WPDB();
$GLOBALS['intel_options'] = array();
$GLOBALS['intel_filters'] = array();
$GLOBALS['intel_meta']    = array();
$GLOBALS['intel_posts']   = array(
	10 => new WP_Post( array( 'ID' => 10, 'post_title' => 'WooCommerce', 'post_name' => 'woocommerce', 'post_content' => 'Root', 'post_parent' => 0 ) ),
	11 => new WP_Post( array( 'ID' => 11, 'post_title' => 'Woo Store API', 'post_name' => 'store-api', 'post_content' => 'The Store API powered cart and checkout work.', 'post_parent' => 10 ) ),
	12 => new WP_Post( array( 'ID' => 12, 'post_title' => 'WooCommerce platform overview', 'post_name' => 'platform-overview', 'post_content' => 'WooCommerce platform overview and release notes.', 'post_parent' => 10 ) ),
	20 => new WP_Post( array( 'ID' => 20, 'post_title' => 'Acme', 'post_name' => 'acme', 'post_content' => 'Root', 'post_parent' => 0 ) ),
	21 => new WP_Post( array( 'ID' => 21, 'post_title' => 'Acme Store API', 'post_name' => 'store-api', 'post_content' => 'Different Store API note.', 'post_parent' => 20 ) ),
	22 => new WP_Post( array( 'ID' => 22, 'post_title' => 'Reliability State', 'post_name' => 'reliability-state', 'post_content' => 'Reliability state for 2025 and 2026 reviews performance incidents, latency regressions, and outage mitigation work.', 'post_parent' => 20 ) ),
	23 => new WP_Post( array( 'ID' => 23, 'post_title' => 'Acme Growth Planning', 'post_name' => 'growth-planning', 'post_content' => 'Notes about growth challenges, funnel analysis, and planning tradeoffs.', 'post_parent' => 20 ) ),
	24 => new WP_Post( array( 'ID' => 24, 'post_title' => 'Acme Growth Experiments', 'post_name' => 'growth-experiments', 'post_content' => 'Experiment notes mention growth challenges, onboarding patterns, and activation.', 'post_parent' => 20 ) ),
	25 => new WP_Post( array( 'ID' => 25, 'post_title' => 'Acme Growth Reporting', 'post_name' => 'growth-reporting', 'post_content' => 'Reporting notes mention growth challenges, dashboards, and trend review.', 'post_parent' => 20 ) ),
	30 => new WP_Post( array( 'ID' => 30, 'post_title' => 'Jetpack', 'post_name' => 'jetpack', 'post_content' => 'Root', 'post_parent' => 0 ) ),
	31 => new WP_Post( array( 'ID' => 31, 'post_title' => 'Jetpack overview', 'post_name' => 'overview', 'post_content' => 'Jetpack release and platform overview.', 'post_parent' => 30 ) ),
	32 => new WP_Post( array( 'ID' => 32, 'post_title' => 'Jetpack Widgets feature notes', 'post_name' => 'jetpack-widgets-notes', 'post_content' => 'Getting up to speed with Widgets. Widgets ownership signals and feature notes.', 'post_parent' => 30 ) ),
);

require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-roots.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-provenance.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-brains.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/register-bundled-brains.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-store.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-canonicalizer.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-schema.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-ability-base.php';
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-helpers.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-brain-retrieve-ability.php';

echo "Wiki brain retrieval smoke\n";

add_filter(
	'intelligence_wiki_roots',
	function ( array $roots ): array {
		foreach ( array( 'woocommerce' => 'WooCommerce', 'acme' => 'Acme', 'jetpack' => 'Jetpack' ) as $root => $title ) {
			$roots[ $root ] = array(
				'slug'          => $root,
				'display_title' => $title,
				'type'          => 'domain',
				'description'   => $title . ' test root.',
			);
		}

		return $roots;
	}
);

add_filter(
	'intelligence_wiki_brains',
	function ( array $brains ): array {
		foreach ( array( 'woocommerce' => 'WooCommerce', 'acme' => 'Acme', 'jetpack' => 'Jetpack' ) as $root => $title ) {
			$brains[ $root ] = array(
				'root'          => $root,
				'agent'         => $root . '-wiki',
				'display_title' => $title . ' Wiki Brain',
				'root_meta'     => array(
					'slug'          => $root,
					'display_title' => $title,
					'type'          => 'domain',
				),
			);
		}

		return $brains;
	}
);

Intelligence_Wiki_Provenance::upsert_source( 11, array( 'provider' => 'docs', 'source_id' => 'src-11', 'url' => 'https://example.test/source/11', 'title' => 'Store API source' ) );
Intelligence_Wiki_Provenance::mark_freshness( 11, array( 'last_checked_at' => '2026-04-28 10:00:00', 'refresh_priority' => 70, 'stale_reason' => 'new source' ) );
Intelligence_Wiki_Provenance::upsert_source( 22, array( 'provider' => 'docs', 'source_id' => 'src-22', 'url' => 'https://example.test/source/22', 'title' => 'Reliability source' ) );
Intelligence_Wiki_Provenance::mark_freshness( 22, array( 'last_checked_at' => '2026-05-18 10:00:00', 'refresh_priority' => 80, 'stale_reason' => 'fresh' ) );
Intelligence_Wiki_Provenance::upsert_source( 32, array( 'provider' => 'docs', 'source_id' => 'src-32', 'url' => 'https://example.test/source/32', 'title' => 'Getting up to speed with Widgets' ) );

Intelligence_Wiki_Graph_Store::upsert_entity( 'woocommerce', array( 'canonical_id' => 'store-api', 'label' => 'Store API', 'type' => 'api', 'aliases' => array( 'REST Store API' ), 'page_id' => 11 ) );
Intelligence_Wiki_Graph_Store::upsert_entity( 'woocommerce', array( 'canonical_id' => 'cart-block', 'label' => 'Cart Block', 'type' => 'block', 'page_id' => 11 ) );
Intelligence_Wiki_Graph_Store::upsert_relation( 'woocommerce', array( 'subject' => 'store-api', 'predicate' => 'used_by', 'object' => 'cart-block', 'page_id' => 11, 'provenance' => array( 'provider' => 'docs', 'source_id' => 'src-11' ) ) );
Intelligence_Wiki_Graph_Store::upsert_entity( 'acme', array( 'canonical_id' => 'store-api', 'label' => 'Store API', 'type' => 'project', 'page_id' => 21 ) );
Intelligence_Wiki_Graph_Store::upsert_entity( 'acme', array( 'canonical_id' => 'reader', 'label' => 'Reader', 'type' => 'feature', 'page_id' => 21 ) );
Intelligence_Wiki_Graph_Store::upsert_relation( 'acme', array( 'subject' => 'store-api', 'predicate' => 'documented_by', 'object' => 'reader', 'page_id' => 21, 'provenance' => array( 'provider' => 'acme', 'source_id' => 'src-21' ) ) );
Intelligence_Wiki_Graph_Store::upsert_entity( 'woocommerce', array( 'canonical_id' => 'runbook-template', 'label' => 'Runbook Template', 'type' => 'document', 'page_id' => 11 ) );
Intelligence_Wiki_Graph_Store::upsert_entity( 'woocommerce', array( 'canonical_id' => 'misleading-related-context', 'label' => 'Misleading Related Context', 'type' => 'concept', 'page_id' => 11 ) );
Intelligence_Wiki_Graph_Store::upsert_relation( 'woocommerce', array( 'subject' => 'runbook-template', 'predicate' => 'related_to', 'object' => 'misleading-related-context', 'page_id' => 11, 'provenance' => array( 'provider' => 'docs', 'source_id' => 'src-weak' ) ) );

echo "\n[1] Retrieval enforces root scope for article search\n";
$result = Intelligence_Wiki_Brain_Retrieve_Ability::execute( array( 'root' => 'woocommerce', 'query' => 'Store API', 'limit' => 5 ) );
intel_assert( true === $result['success'], 'retrieval succeeds for known root' );
intel_assert( 'woocommerce' === $result['root'], 'root is normalized' );
intel_assert( 1 === $result['count'], 'only one article result returned for woocommerce root' );
intel_assert( 'woocommerce/store-api' === ( $result['articles'][0]['path'] ?? '' ), 'article result is scoped to woocommerce path' );
intel_assert( 'acme/store-api' !== ( $result['articles'][0]['path'] ?? '' ), 'acme article does not leak into woocommerce retrieval' );
intel_assert( 'strong' === ( $result['diagnostics']['result_quality'] ?? '' ), 'exact primary article matches report strong quality' );

echo "\n[2] Retrieval includes provenance and freshness metadata\n";
intel_assert( 'docs' === ( $result['articles'][0]['sources'][0]['provider'] ?? '' ), 'article source provenance is returned' );
intel_assert( 'new source' === ( $result['articles'][0]['freshness']['stale_reason'] ?? '' ), 'article freshness metadata is returned' );
intel_assert( false !== strpos( (string) ( $result['articles'][0]['snippet'] ?? '' ), 'Store API' ), 'query-aware snippet is returned' );

echo "\n[2b] Retrieval avoids fallback and metadata work once primary results fill the limit\n";
$GLOBALS['intel_meta_reads']        = 0;
$GLOBALS['intel_meta_reads_by_key'] = array();
$primary_full = Intelligence_Wiki_Brain_Retrieve_Ability::execute( array( 'root' => 'acme', 'query' => 'growth challenges', 'limit' => 2, 'include_graph' => false ) );
intel_assert( true === $primary_full['success'], 'primary-filled retrieval succeeds' );
intel_assert( 2 === $primary_full['count'], 'primary query fills the requested article limit' );
intel_assert( 1 === count( $primary_full['diagnostics']['article_queries'] ?? array() ), 'fallback article searches are skipped when primary root results are sufficient' );
intel_assert( 0 === ( $primary_full['diagnostics']['fallback_query_count'] ?? -1 ), 'fallback query count reflects attempted fallback searches' );
intel_assert( false === ( $primary_full['diagnostics']['fallback_used'] ?? true ), 'fallback usage remains false when no fallback query runs' );
// The read decision checks provenance for candidates (and their parents)
// before they are counted or ranked; hydration (freshness, returned
// provenance, snippets) still runs only for returned articles.
$returned_ids  = array_map( 'intval', array_column( $primary_full['articles'], 'id' ) );
$freshness_ids = $GLOBALS['intel_meta_reads_by_key'][ Intelligence_Wiki_Provenance::META_FRESHNESS ] ?? array();
intel_assert( 2 === count( $returned_ids ) && $returned_ids === $freshness_ids, 'freshness is loaded only for returned articles' );

echo "\n[3] Retrieval folds in root-scoped graph context\n";
intel_assert( 'store-api' === ( $result['graph']['entities'][0]['canonical_id'] ?? '' ), 'graph entity search returns canonical entity' );
intel_assert( 'woocommerce' === ( $result['graph']['entities'][0]['root'] ?? '' ), 'graph entity belongs to requested root' );
intel_assert( 'https://example.test/wiki/11' === ( $result['graph']['entities'][0]['page_url'] ?? '' ), 'graph entity includes linked wiki page URL' );
intel_assert( 'store-api' === ( $result['graph']['entity']['canonical_id'] ?? '' ), 'graph related lookup resolves entity' );
intel_assert( 'cart-block' === ( $result['graph']['relations'][0]['object_id'] ?? '' ), 'graph relation is returned' );
intel_assert( 'woocommerce' === ( $result['graph']['relations'][0]['root'] ?? '' ), 'graph relation belongs to requested root' );
intel_assert( 'docs' === ( $result['graph']['relations'][0]['provenance']['provider'] ?? '' ), 'graph relation provenance is returned' );
intel_assert( 'src-11' === ( $result['graph']['relations'][0]['provenance']['source_id'] ?? '' ), 'graph relation provenance source ID is returned' );
intel_assert( 'https://example.test/wiki/11' === ( $result['graph']['relations'][0]['page_url'] ?? '' ), 'graph relation includes linked wiki page URL' );

echo "\n[4] Retrieval graph context does not leak across roots\n";
$acme_result = Intelligence_Wiki_Brain_Retrieve_Ability::execute( array( 'root' => 'acme', 'query' => 'Store API', 'limit' => 5 ) );
intel_assert( true === $acme_result['success'], 'retrieval succeeds for alternate root with matching entity ID' );
intel_assert( 'acme' === ( $acme_result['graph']['entities'][0]['root'] ?? '' ), 'alternate root graph entity stays in alternate root' );
intel_assert( 'reader' === ( $acme_result['graph']['relations'][0]['object_id'] ?? '' ), 'alternate root returns its own relation' );
intel_assert( 'acme' === ( $acme_result['graph']['relations'][0]['provenance']['provider'] ?? '' ), 'alternate root returns its own provenance' );
intel_assert( 'cart-block' !== ( $acme_result['graph']['relations'][0]['object_id'] ?? '' ), 'woocommerce relation does not leak into alternate root retrieval' );

echo "\n[5] Unknown roots fail closed\n";
$bad = Intelligence_Wiki_Brain_Retrieve_Ability::execute( array( 'root' => 'unknown', 'query' => 'Store API' ) );
intel_assert( false === $bad['success'], 'unknown root is rejected' );

echo "\n[6] Retrieval does not auto-expand weak first graph matches\n";
$weak = Intelligence_Wiki_Brain_Retrieve_Ability::execute( array( 'root' => 'woocommerce', 'query' => 'operations runbook', 'limit' => 5 ) );
intel_assert( true === $weak['success'], 'weak broad graph retrieval succeeds' );
intel_assert( 'runbook-template' === ( $weak['graph']['entities'][0]['canonical_id'] ?? '' ), 'weak graph entity match is still returned for inspection' );
intel_assert( null === ( $weak['graph']['entity'] ?? null ), 'weak first graph match is not auto-expanded as the selected entity' );
intel_assert( array() === ( $weak['graph']['relations'] ?? array() ), 'weak first graph match does not add misleading related context' );

echo "\n[7] Broad retrieval falls back to bounded token searches\n";
$broad = Intelligence_Wiki_Brain_Retrieve_Ability::execute( array( 'root' => 'acme', 'query' => 'reliability performance incidents latency outage regression mitigation 2025 2026', 'limit' => 5, 'include_graph' => false ) );
intel_assert( true === $broad['success'], 'broad reliability retrieval succeeds' );
intel_assert( 1 === $broad['count'], 'fallback returns the reliability article when exact full-string search misses' );
intel_assert( 'acme/reliability-state' === ( $broad['articles'][0]['path'] ?? '' ), 'fallback result stays scoped to acme root' );
intel_assert( 'docs' === ( $broad['articles'][0]['sources'][0]['provider'] ?? '' ), 'fallback result preserves source provenance' );
intel_assert( 'fresh' === ( $broad['articles'][0]['freshness']['stale_reason'] ?? '' ), 'fallback result preserves freshness metadata' );
intel_assert( true === ( $broad['diagnostics']['fallback_used'] ?? false ), 'diagnostics report fallback usage' );
intel_assert( false !== strpos( (string) ( $broad['diagnostics']['article_queries'][1]['query'] ?? '' ), 'reliability' ), 'diagnostics include attempted fallback query' );
intel_assert( 'weak' === ( $broad['diagnostics']['result_quality'] ?? '' ), 'fallback-only article matches do not report strong quality' );

echo "\n[8] Retrieval relaxes entity phrases before broad single-token matches\n";
$entity_fallback = Intelligence_Wiki_Brain_Retrieve_Ability::execute( array( 'root' => 'jetpack', 'query' => 'What changed recently in Jetpack Widgets?', 'entity' => 'Jetpack Widgets', 'limit' => 5, 'include_graph' => false ) );
intel_assert( true === $entity_fallback['success'], 'entity fallback retrieval succeeds' );
intel_assert( 'jetpack/jetpack-widgets-notes' === ( $entity_fallback['articles'][0]['path'] ?? '' ), 'entity phrase fallback ranks the Widgets page ahead of generic Jetpack results' );
intel_assert( true === ( $entity_fallback['diagnostics']['fallback_used'] ?? false ), 'diagnostics report fallback for entity phrase retrieval' );
intel_assert( 'Jetpack Widgets' === ( $entity_fallback['diagnostics']['article_queries'][1]['query'] ?? '' ), 'diagnostics include explicit entity fallback before token fallbacks' );
intel_assert( true === ( $entity_fallback['diagnostics']['coverage_gap'] ?? false ), 'fallback-only entity retrieval reports a coverage gap' );
intel_assert( in_array( 'disclose_weak_corpus_coverage', $entity_fallback['diagnostics']['suggested_next_actions'] ?? array(), true ), 'fallback-only entity retrieval suggests weak coverage disclosure' );

echo "\n[9] Retrieval classifies person lookups and suggests adjacent search on misses\n";
$person_miss = Intelligence_Wiki_Brain_Retrieve_Ability::execute( array( 'root' => 'woocommerce', 'query' => 'who is Jane Doe?', 'limit' => 5, 'include_graph' => false ) );
intel_assert( true === $person_miss['success'], 'person miss retrieval succeeds' );
intel_assert( 'person' === ( $person_miss['diagnostics']['query_type'] ?? '' ), 'diagnostics classify who-is questions as person lookups' );
intel_assert( 'empty' === ( $person_miss['diagnostics']['result_quality'] ?? '' ), 'person miss reports empty article quality' );
intel_assert( true === ( $person_miss['diagnostics']['coverage_gap'] ?? false ), 'person miss reports a coverage gap' );
intel_assert( in_array( 'search_adjacent_brains', $person_miss['diagnostics']['suggested_next_actions'] ?? array(), true ), 'person miss suggests adjacent brain search' );

echo "\n[10] Retrieval classifies acronym lookups and suggests expansion on misses\n";
$acronym_miss = Intelligence_Wiki_Brain_Retrieve_Ability::execute( array( 'root' => 'woocommerce', 'query' => 'XYZ', 'limit' => 5, 'include_graph' => false ) );
intel_assert( true === $acronym_miss['success'], 'acronym miss retrieval succeeds' );
intel_assert( 'acronym' === ( $acronym_miss['diagnostics']['query_type'] ?? '' ), 'diagnostics classify short uppercase queries as acronyms' );
intel_assert( true === ( $acronym_miss['diagnostics']['coverage_gap'] ?? false ), 'acronym miss reports a coverage gap' );
intel_assert( in_array( 'expand_acronym', $acronym_miss['diagnostics']['suggested_next_actions'] ?? array(), true ), 'acronym miss suggests acronym expansion' );

echo "\n[11] Runtime wiki-brain scope overrides broad retrieval input\n";
add_filter( 'intelligence_wiki_ability_scoped_root', static fn() => 'woocommerce' );
$scoped = Intelligence_Wiki_Brain_Retrieve_Ability::execute( array( 'root' => 'acme', 'query' => 'Store API', 'agent_slug' => 'woocommerce-wiki' ) );
intel_assert( false === $scoped['success'], 'scoped wiki brain cannot retrieve another root directly' );
intel_assert( 'woocommerce' === ( $scoped['root'] ?? '' ), 'scoped denial returns owning root' );
intel_assert( false !== strpos( (string) ( $scoped['message'] ?? '' ), 'consult_agent' ), 'scoped denial points to peer agent consultation' );

echo "\n[12] Tool registration surface is wired\n";
$source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/inc/abilities/wiki/register.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Host smoke reads source text outside a WP runtime.
intel_assert( false !== strpos( $source, 'class-wiki-brain-retrieve-ability.php' ), 'ability file is loaded by wiki register file' );
intel_assert( false !== strpos( $source, 'Intelligence_Wiki_Brain_Retrieve_Ability::register_tool' ), 'ability registers Data Machine tool surface' );

echo "Wiki brain retrieval smoke passed.\n";
