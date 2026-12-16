<?php
/**
 * Smoke tests for wiki graph entity/relation storage and retrieval.
 *
 * Runs via:
 *
 *   php tests/wiki/graph-storage-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

function __( $text, $_domain = 'default' ) { return $text; }

function sanitize_title( string $title ): string {
	$title = strtolower( trim( $title ) );
	$title = preg_replace( '/[^a-z0-9]+/', '-', $title );
	return trim( (string) $title, '-' );
}

function get_option( string $key, $default_value = false ) {
	return $GLOBALS['intel_options'][ $key ] ?? $default_value;
}

function update_option( string $key, $value, $_autoload = null ): bool {
	$GLOBALS['intel_options'][ $key ] = $value;
	return true;
}

// Stored totals are reported to principals that may see omitted results.
function current_user_can( string $capability ): bool {
	return 'edit_pages' === $capability;
}

function current_time( string $_type ): string {
	return '2026-04-28 12:00:00';
}

function wp_json_encode( $value ): string {
	$encoded = json_encode( $value );
	return false === $encoded ? '' : $encoded;
}

function get_permalink( int $post_id ): string {
	return 'https://example.test/wiki/' . $post_id;
}

function wp_strip_all_tags( string $text ): string {
	return strip_tags( $text );
}

function esc_url_raw( string $url ): string {
	$clean = filter_var( $url, FILTER_SANITIZE_URL );
	return false === $clean ? '' : $clean;
}

function dbDelta( string $_sql ): void {}
function get_post_meta( int $_post_id, string $_key = '', bool $_single = false ) { return ''; }

class WP_CLI {
	public static array $logs = array();

	public static function log( string $message ): void {
		self::$logs[] = $message;
	}

	public static function success( string $message ): void {
		self::$logs[] = 'Success: ' . $message;
	}

	public static function error( string $message ): void {
		throw new RuntimeException( $message );
	}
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

class Intelligence_Graph_Test_WPDB {
	public string $prefix = 'wp_';
	public array $entities = array();
	public array $relations = array();
	private int $entity_next_id = 1;
	private int $relation_next_id = 1;

	public function get_charset_collate(): string {
		return 'DEFAULT CHARSET=utf8mb4';
	}

	public function prepare( string $query, ...$args ): array {
		return array( 'query' => $query, 'args' => $args );
	}

	public function insert( string $table, array $data, ?array $formats = null ): bool {
		if ( str_contains( $table, 'entities' ) ) {
			$data['id'] = $this->entity_next_id++;
			$this->entities[] = $data;
			return true;
		}

		if ( null === $formats && isset( $data['object_id'] ) ) {
			$data['object_id'] = (string) (int) $data['object_id'];
		}

		$data['id'] = $this->relation_next_id++;
		$this->relations[] = $data;
		return true;
	}

	public function update( string $table, array $data, array $where, ?array $formats = null, ?array $_where_formats = null ): bool {
		$rows = str_contains( $table, 'entities' ) ? 'entities' : 'relations';
		if ( 'relations' === $rows && null === $formats && isset( $data['object_id'] ) ) {
			$data['object_id'] = (string) (int) $data['object_id'];
		}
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
			$root  = $args[0];
			$limit = isset( $args[1] ) ? (int) $args[1] : 0;
			$rows  = array_values( array_filter( $this->entities, static fn( $row ): bool => $row['root_slug'] === $root ) );
			usort( $rows, static fn( $a, $b ): int => strcmp( $a['label'], $b['label'] ) );
			return $limit > 0 ? array_slice( $rows, 0, $limit ) : $rows;
		}

		$root = $args[0];
		if ( count( $args ) >= 4 ) {
			$subject = $args[1];
			$object  = $args[2];
			$limit   = (int) $args[3];
			$rows    = array_values( array_filter(
				$this->relations,
				static fn( $row ): bool => $row['root_slug'] === $root && ( $row['subject_id'] === $subject || $row['object_id'] === $object )
			) );
		} else {
			$limit = isset( $args[1] ) ? (int) $args[1] : 0;
			$rows  = array_values( array_filter(
				$this->relations,
				static fn( $row ): bool => $row['root_slug'] === $root
			) );
		}
		if ( str_contains( $query, 'ORDER BY updated_at DESC' ) ) {
			usort( $rows, static fn( $a, $b ): int => strcmp( (string) $b['updated_at'], (string) $a['updated_at'] ) );
		} else {
			usort( $rows, static fn( $a, $b ): int => strcmp( (string) $b['confidence'], (string) $a['confidence'] ) );
		}
		return $limit > 0 ? array_slice( $rows, 0, $limit ) : $rows;
	}

	public function get_var( $prepared ) {
		$query = $prepared['query'];
		$args  = $prepared['args'];
		$root  = (string) ( $args[0] ?? '' );
		$rows  = str_contains( $query, 'intelligence_wiki_graph_entities' ) ? $this->entities : $this->relations;

		return count( array_filter( $rows, static fn( $row ): bool => $row['root_slug'] === $root ) );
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

$GLOBALS['wpdb']          = new Intelligence_Graph_Test_WPDB();
$GLOBALS['intel_options'] = array();
$GLOBALS['intel_filters'] = array();

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-roots.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/register-bundled-brains.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-provenance.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-brains.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-store.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-canonicalizer.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-schema.php';
require_once dirname( __DIR__, 2 ) . '/inc/cli/class-intelligence-wiki-graph-command.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-ability-base.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-graph-search-entities-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-graph-related-entities-ability.php';

add_filter(
	'intelligence_wiki_roots',
	static function ( array $roots ): array {
		foreach ( array( 'woocommerce' => 'WooCommerce', 'acme' => 'Acme' ) as $root => $title ) {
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

add_filter( 'intelligence_wiki_brains', static function ( array $brains ) use ( &$graph_config ): array {
	$brains['woocommerce']['root']                  = 'woocommerce';
	$brains['woocommerce']['agent']                 = 'woocommerce-wiki';
	$brains['woocommerce']['root_meta']['slug']     = 'woocommerce';
	$brains['acme']['root']                = 'acme';
	$brains['acme']['agent']               = 'acme-wiki';
	$brains['acme']['root_meta']['slug']   = 'acme';
	$brains['woocommerce']['graph_config'] = $graph_config;
	return $brains;
} );

echo "Wiki graph storage smoke\n";

echo "\n[1] Entity upsert is idempotent and aliases merge\n";
$first = Intelligence_Wiki_Graph_Store::upsert_entity( 'woocommerce', array(
	'canonical_id' => 'store-api',
	'label'        => 'Store API',
	'type'         => 'api',
	'aliases'      => array( 'Blocks API' ),
	'page_id'      => 101,
) );
intel_assert( true === $first['success'], 'first entity upsert succeeds' );
intel_assert( 1 === count( $GLOBALS['wpdb']->entities ), 'one entity row created' );

$second = Intelligence_Wiki_Graph_Store::upsert_entity( 'woocommerce', array(
	'canonical_id' => 'Store API',
	'label'        => 'Woo Store API',
	'type'         => 'api',
	'aliases'      => array( 'store api', 'REST Store API' ),
	'page_id'      => 102,
) );
intel_assert( true === $second['success'], 'second entity upsert succeeds' );
intel_assert( 1 === count( $GLOBALS['wpdb']->entities ), 'same canonical entity updates existing row' );
$second_entity = $second['entity'] ?? array();
intel_assert( 'Woo Store API' === ( $second_entity['label'] ?? null ), 'label updates on idempotent upsert' );
intel_assert( in_array( 'Blocks API', $second_entity['aliases'] ?? array(), true ), 'existing alias preserved' );
intel_assert( in_array( 'REST Store API', $second_entity['aliases'] ?? array(), true ), 'incoming alias added' );
intel_assert( 'https://example.test/wiki/102' === ( $second_entity['page_url'] ?? null ), 'entity includes clickable page URL when linked' );

echo "\n[1b] Canonical resolver collapses redundant prefixes and known product synonyms\n";
$payments_first = Intelligence_Wiki_Graph_Store::upsert_entity( 'woocommerce', array(
	'canonical_id' => 'woocommerce:product:woocommerce_payments',
	'label'        => 'WooPayments',
	'type'         => 'product',
	'aliases'      => array( 'WooCommerce Payments' ),
	'page_id'      => 103,
) );
intel_assert( true === $payments_first['success'], 'first synonym entity upsert succeeds' );
intel_assert( 'woocommerce:product:woopayments' === ( $payments_first['entity']['canonical_id'] ?? null ), 'known synonym is normalized to preferred canonical ID' );

$payments_second = Intelligence_Wiki_Graph_Store::upsert_entity( 'woocommerce', array(
	'canonical_id' => 'woocommerce:product:woo-payments',
	'label'        => 'WooPayments',
	'type'         => 'product',
	'aliases'      => array( 'Woo Payments' ),
	'page_id'      => 104,
) );
intel_assert( true === $payments_second['success'], 'second synonym entity upsert succeeds' );
intel_assert( 2 === count( $GLOBALS['wpdb']->entities ), 'synonym upsert merges into existing canonical row' );
$payments_entity = $payments_second['entity'] ?? array();
intel_assert( 'woocommerce:product:woopayments' === ( $payments_entity['canonical_id'] ?? null ), 'synonym variant keeps preferred canonical ID' );
intel_assert( in_array( 'woocommerce:product:woo-payments', $payments_entity['aliases'] ?? array(), true ), 'old canonical variant is retained as an alias' );
intel_assert( in_array( 'Woo Payments', $payments_entity['aliases'] ?? array(), true ), 'variant spelling is retained as an alias' );

echo "\n[2] Root scoping keeps identical IDs separate\n";
$other_root = Intelligence_Wiki_Graph_Store::upsert_entity( 'acme', array(
	'canonical_id' => 'store-api',
	'label'        => 'Different Store API',
	'type'         => 'project',
) );
intel_assert( true === $other_root['success'], 'same canonical ID can exist in another root' );
intel_assert( 3 === count( $GLOBALS['wpdb']->entities ), 'second root gets separate row' );
$other_root_entity = $other_root['entity'] ?? array();
intel_assert( 'project' === ( $other_root_entity['type'] ?? null ), 'other-root entity does not collide with woocommerce row' );

echo "\n[3] Extraction schema validates strict output and rejects invalid edges\n";
$payload = array(
	'root'      => 'woocommerce',
	'entities'  => array(
		array( 'canonical_id' => 'store-api', 'label' => 'Store API', 'type' => 'api', 'aliases' => array( 'REST Store API' ), 'page_id' => 101 ),
		array( 'canonical_id' => 'cart-block', 'label' => 'Cart Block', 'type' => 'block', 'aliases' => array( 'Cart' ), 'page_id' => 201 ),
		array( 'canonical_id' => 'checkout-block', 'label' => 'Checkout Block', 'type' => 'block' ),
	),
	'relations' => array(
		array(
			'subject'     => 'store-api',
			'predicate'   => 'used_by',
			'object'      => 'cart-block',
			'object_kind' => 'entity',
			'confidence'  => 0.92,
			'metadata'    => array(
				'alignment'   => 'green',
				'status'      => 'active',
				'detail'      => '<strong>Store API supports Cart Block rendering.</strong>',
				'occurred_at' => '2026-04-15T12:00:00Z',
				'domain'      => 'Woo',
				'actor'       => 'Woo Core',
				'role'        => 'team',
			),
			'provenance'  => array(
				'provider'         => 'docs',
				'source_id'        => '123',
				'url'              => 'https://example.test/source',
				'title'            => '<b>Launch note</b>',
				'evidence_snippet' => '<p>Store API powers Cart Block rendering.</p>',
			),
			'page_id'     => 101,
		),
	),
);

$graph_config = array(
	'enabled'             => true,
	'extraction_state'    => 'configured',
	'entity_types'        => array(
		'api'   => array(
			'slug'                  => 'api',
			'aliases'               => array( 'interface' ),
			'redundant_id_prefixes' => array( 'endpoint' ),
		),
		'block' => array( 'slug' => 'block' ),
	),
	'relation_predicates' => array(
		'used-by' => array( 'slug' => 'used-by' ),
	),
	'confidence_floor'    => 0.75,
	'write_policy'        => array(
		'requires_provenance' => true,
	),
);

$normalized_brain = Intelligence_Wiki_Brains::get( 'woocommerce' );
$normalized_api   = $normalized_brain['graph_config']['entity_types']['api'] ?? array();
intel_assert( in_array( 'interface', $normalized_api['aliases'] ?? array(), true ), 'brain normalizer preserves graph entity type aliases' );
intel_assert( in_array( 'endpoint', $normalized_api['redundant_id_prefixes'] ?? array(), true ), 'brain normalizer preserves graph entity redundant ID prefixes' );

$valid = Intelligence_Wiki_Graph_Schema::validate_extraction( $payload, 'woocommerce' );
intel_assert( true === $valid['success'], 'valid extraction passes schema' );
$valid_relations = $valid['relations'] ?? array();
intel_assert( 'woocommerce:api:store-api' === ( $valid_relations[0]['subject'] ?? null ), 'relation subject canonicalized to root:type:slug' );

$configured_valid = Intelligence_Wiki_Graph_Schema::validate_extraction( $payload, 'woocommerce', $graph_config );
intel_assert( true === $configured_valid['success'], 'valid extraction passes configured graph policy' );
intel_assert( 'green' === ( $configured_valid['relations'][0]['metadata']['alignment'] ?? null ), 'relation metadata alignment validates' );
intel_assert( 'Store API supports Cart Block rendering.' === ( $configured_valid['relations'][0]['metadata']['detail'] ?? null ), 'relation metadata detail is normalized' );

$bad_metadata = $payload;
$bad_metadata['relations'][0]['metadata']['alignment'] = 'blue';
$bad_config_metadata = Intelligence_Wiki_Graph_Schema::validate_extraction( $bad_metadata, 'woocommerce', $graph_config );
intel_assert( false === $bad_config_metadata['success'], 'invalid relation metadata alignment is rejected' );

$alias_config = $graph_config;
$alias_config['entity_types']['strategic-signal'] = array(
	'slug'    => 'strategic-signal',
	'aliases' => array( 'strategy-signal' ),
);
$alias_payload = $payload;
$alias_payload['entities'][] = array( 'canonical_id' => 'strategy-signal:ai-roadmap', 'label' => 'AI roadmap', 'type' => 'strategy-signal' );
$alias_payload['relations'][] = array(
	'subject'     => 'strategy-signal:ai-roadmap',
	'predicate'   => 'used_by',
	'object'      => 'cart-block',
	'object_kind' => 'entity',
	'confidence'  => 0.92,
	'provenance'  => array(
		'provider'         => 'docs',
		'source_id'        => '124',
		'evidence_snippet' => 'The AI roadmap is used by Cart Block planning.',
	),
	'page_id'     => 101,
);
$alias_valid = Intelligence_Wiki_Graph_Schema::validate_extraction( $alias_payload, 'woocommerce', $alias_config );
intel_assert( true === $alias_valid['success'], 'configured entity type alias passes graph policy' );
intel_assert( 'woocommerce:strategic-signal:ai-roadmap' === ( $alias_valid['entities'][3]['canonical_id'] ?? null ), 'entity type alias canonicalizes entity ID' );
intel_assert( 'strategic-signal' === ( $alias_valid['entities'][3]['type'] ?? null ), 'entity type alias canonicalizes entity type' );
intel_assert( 'woocommerce:strategic-signal:ai-roadmap' === ( $alias_valid['relations'][1]['subject'] ?? null ), 'entity type alias canonicalizes relation endpoint' );

$bad_type = $payload;
$bad_type['entities'][0]['type'] = 'unknown';
$bad_config_type = Intelligence_Wiki_Graph_Schema::validate_extraction( $bad_type, 'woocommerce', $graph_config );
intel_assert( false === $bad_config_type['success'], 'unconfigured entity type is rejected by graph config' );

$bad_config_predicate = $payload;
$bad_config_predicate['relations'][0]['predicate'] = 'depends-on';
$bad_config_relation = Intelligence_Wiki_Graph_Schema::validate_extraction( $bad_config_predicate, 'woocommerce', $graph_config );
intel_assert( false === $bad_config_relation['success'], 'unconfigured relation predicate is rejected by graph config' );

$bad_config_confidence = $payload;
$bad_config_confidence['relations'][0]['confidence'] = 0.5;
$bad_config_floor = Intelligence_Wiki_Graph_Schema::validate_extraction( $bad_config_confidence, 'woocommerce', $graph_config );
intel_assert( false === $bad_config_floor['success'], 'confidence below configured floor is rejected by graph config' );

$bad_provider_config = $graph_config;
$bad_provider_config['write_policy']['allowed_providers'] = array( 'github' );
$bad_config_provider = Intelligence_Wiki_Graph_Schema::validate_extraction( $payload, 'woocommerce', $bad_provider_config );
intel_assert( false === $bad_config_provider['success'], 'unconfigured provenance provider is rejected by graph config' );

$invalid = $payload;
$invalid['relations'][0]['object'] = 'missing-entity';
$bad = Intelligence_Wiki_Graph_Schema::validate_extraction( $invalid, 'woocommerce' );
intel_assert( false === $bad['success'], 'relation to missing entity is rejected before write' );

$unknown = $payload;
$unknown['relations'][0]['extra'] = 'nope';
$bad_unknown = Intelligence_Wiki_Graph_Schema::validate_extraction( $unknown, 'woocommerce' );
intel_assert( false === $bad_unknown['success'], 'unknown relation fields are rejected' );

echo "\n[4] Extraction upsert writes entities, relations, confidence, provenance\n";
$missing_config = Intelligence_Wiki_Graph_Store::upsert_extraction( 'woocommerce', $payload );
intel_assert( false === $missing_config['success'], 'extraction upsert rejects missing graph config' );
intel_assert( 0 === count( $GLOBALS['wpdb']->relations ), 'missing graph config does not write relations' );

$written = Intelligence_Wiki_Graph_Store::upsert_extraction( 'woocommerce', $payload, $graph_config );
intel_assert( true === $written['success'], 'extraction upsert succeeds' );
intel_assert( 5 === count( $GLOBALS['wpdb']->entities ), 'canonicalized extraction merges same-label existing entities' );
intel_assert( 1 === count( $GLOBALS['wpdb']->relations ), 'one relation row written' );
$written_relations = $written['relations'] ?? array();
intel_assert( 'used_by' === ( $written_relations[0]['predicate'] ?? null ), 'predicate normalized to snake-ish token' );
intel_assert( 0.92 === ( $written_relations[0]['confidence'] ?? null ), 'confidence preserved' );
intel_assert( 'docs' === ( $written_relations[0]['provenance']['provider'] ?? null ), 'source provenance provider stored' );
intel_assert( '123' === ( $written_relations[0]['provenance']['source_id'] ?? null ), 'source provenance ID stored' );
intel_assert( 'Launch note' === ( $written_relations[0]['provenance']['title'] ?? null ), 'source provenance title normalized' );
intel_assert( 'Store API powers Cart Block rendering.' === ( $written_relations[0]['provenance']['evidence_snippet'] ?? null ), 'source evidence snippet stored' );
intel_assert( 'green' === ( $written_relations[0]['metadata']['alignment'] ?? null ), 'relation metadata alignment stored' );
intel_assert( 'Store API supports Cart Block rendering.' === ( $written_relations[0]['metadata']['detail'] ?? null ), 'relation metadata detail stored' );
intel_assert( 'https://example.test/wiki/101' === ( $written_relations[0]['page_url'] ?? null ), 'relation includes clickable page URL when linked' );

echo "\n[5] Retrieval abilities search by alias and read related entities by root\n";
$search = Intelligence_Wiki_Graph_Search_Entities_Ability::execute( array( 'root' => 'woocommerce', 'query' => 'REST Store API', 'limit' => 5 ) );
intel_assert( true === $search['success'], 'entity search ability succeeds' );
intel_assert( 1 === $search['count'], 'entity search matches merged direct and extraction aliases within root' );
$search_entities = $search['entities'] ?? array();
intel_assert( in_array( (string) ( $search_entities[0]['canonical_id'] ?? '' ), array( 'store-api', 'woocommerce:api:store-api' ), true ), 'entity search returns a matching canonical ID' );

$related = Intelligence_Wiki_Graph_Related_Entities_Ability::execute( array( 'root' => 'woocommerce', 'entity' => 'REST Store API' ) );
intel_assert( true === $related['success'], 'related entities ability succeeds by alias' );
intel_assert( in_array( (string) ( $related['entity']['canonical_id'] ?? '' ), array( 'store-api', 'woocommerce:api:store-api' ), true ), 'related lookup resolves alias to a canonical entity' );
intel_assert( 1 === $related['count'], 'related lookup returns root-scoped relation' );
$related_relations = $related['relations'] ?? array();
intel_assert( 'woocommerce:block:cart-block' === ( $related_relations[0]['object_id'] ?? null ), 'related relation points to expected canonical object' );

$cross_root = Intelligence_Wiki_Graph_Related_Entities_Ability::execute( array( 'root' => 'acme', 'entity' => 'REST Store API' ) );
intel_assert( false === $cross_root['success'], 'alias from woocommerce does not leak into acme root' );

echo "\n[5b] Entity search ranks after full root matching, not alphabetical pre-limit\n";
foreach ( range( 1, 6 ) as $index ) {
	Intelligence_Wiki_Graph_Store::upsert_entity( 'acme', array(
		'canonical_id' => 'alpha-fixture-' . $index,
		'label'        => 'Alpha Fixture ' . $index,
		'type'         => 'concept',
		'page_id'      => 501,
	) );
}
Intelligence_Wiki_Graph_Store::upsert_entity( 'acme', array(
	'canonical_id' => 'zebra-operations-runbook',
	'label'        => 'Zebra Operations Runbook',
	'type'         => 'process',
	'aliases'      => array( 'Incident Operations Runbook' ),
	'page_id'      => 501,
) );
Intelligence_Wiki_Graph_Store::upsert_entity( 'acme', array(
	'canonical_id' => 'incident-archive',
	'label'        => 'Incident Archive',
	'type'         => 'document',
	'page_id'      => 501,
) );

$late_match = Intelligence_Wiki_Graph_Search_Entities_Ability::execute( array( 'root' => 'acme', 'query' => 'Incident Operations Runbook', 'limit' => 1 ) );
intel_assert( true === $late_match['success'], 'late alphabetical entity search succeeds' );
intel_assert( 'zebra-operations-runbook' === ( $late_match['entities'][0]['canonical_id'] ?? '' ), 'matching entity beyond the first alphabetical slice is found' );

$broad_match = Intelligence_Wiki_Graph_Search_Entities_Ability::execute( array( 'root' => 'acme', 'query' => 'incident operations runbook', 'limit' => 2 ) );
intel_assert( 'zebra-operations-runbook' === ( $broad_match['entities'][0]['canonical_id'] ?? '' ), 'broad operational query ranks the multi-term operational match first' );
intel_assert( 'incident-archive' !== ( $broad_match['entities'][0]['canonical_id'] ?? '' ), 'single-token broad-query match does not outrank operational context' );

$bad_edge = Intelligence_Wiki_Graph_Store::upsert_relation( 'woocommerce', array(
	'subject'     => 'store-api',
	'predicate'   => 'depends_on',
	'object'      => 'does-not-exist',
	'object_kind' => 'entity',
) );
intel_assert( false === $bad_edge['success'], 'store rejects invalid relation object at write time' );
intel_assert( 1 === count( $GLOBALS['wpdb']->relations ), 'invalid edge did not write a row' );

$payments_relation = Intelligence_Wiki_Graph_Store::upsert_relation( 'woocommerce', array(
	'subject'     => 'woocommerce:product:woo-payments',
	'predicate'   => 'depends_on',
	'object'      => 'woocommerce:api:store-api',
	'object_kind' => 'entity',
	'page_id'     => 104,
	'provenance'  => array( 'provider' => 'docs', 'source_id' => '125' ),
) );
intel_assert( true === $payments_relation['success'], 'relation endpoints resolve through canonical aliases' );
intel_assert( 'woocommerce:product:woopayments' === ( $payments_relation['relation']['subject_id'] ?? null ), 'relation subject uses preferred canonical ID' );
intel_assert( 2 === count( $GLOBALS['wpdb']->relations ), 'canonical relation endpoint writes one additional row' );

echo "\n[6] Visual graph shaping exposes only stored root-scoped facts\n";
$visual = Intelligence_Wiki_Graph_Store::visual_graph( 'woocommerce', 10 );
intel_assert( true === $visual['success'], 'visual graph read succeeds' );
intel_assert( 'woocommerce' === ( $visual['root'] ?? null ), 'visual graph is root scoped' );
intel_assert( 4 === ( $visual['counts']['nodes'] ?? null ), 'visual graph includes stored nodes for the requested root' );
intel_assert( 2 === ( $visual['counts']['edges'] ?? null ), 'visual graph includes stored edges for the requested root' );
$visual_edges = $visual['edges'] ?? array();
$used_by_edges = array_values( array_filter( $visual_edges, static fn( $edge ): bool => 'used_by' === ( $edge['predicate'] ?? '' ) ) );
intel_assert( 'store-api' === ( $used_by_edges[0]['source'] ?? null ), 'visual edge source is the stored canonical subject' );
intel_assert( 'woocommerce:block:cart-block' === ( $used_by_edges[0]['target'] ?? null ), 'visual edge target is the stored canonical object' );
intel_assert( 'Store API' === ( $used_by_edges[0]['source_label'] ?? null ), 'visual edge includes readable source label' );
intel_assert( 'Cart Block' === ( $used_by_edges[0]['target_label'] ?? null ), 'visual edge includes readable target label' );
intel_assert( 'https://example.test/source' === ( $used_by_edges[0]['source_url'] ?? null ), 'visual edge exposes provenance source URL' );
intel_assert( 'Launch note' === ( $used_by_edges[0]['source_title'] ?? null ), 'visual edge exposes provenance source title' );
intel_assert( 'Store API powers Cart Block rendering.' === ( $used_by_edges[0]['evidence_snippet'] ?? null ), 'visual edge exposes provenance evidence snippet' );
intel_assert( 'green' === ( $used_by_edges[0]['alignment'] ?? null ), 'visual edge exposes relation metadata alignment' );
intel_assert( 'active' === ( $used_by_edges[0]['status'] ?? null ), 'visual edge exposes relation metadata status' );
intel_assert( 'Store API supports Cart Block rendering.' === ( $used_by_edges[0]['detail'] ?? null ), 'visual edge exposes relation metadata detail' );
intel_assert( '2026-04-15T12:00:00Z' === ( $used_by_edges[0]['occurred_at'] ?? null ), 'visual edge exposes relation metadata timestamp' );
intel_assert( isset( $used_by_edges[0]['importance'] ), 'visual edge exposes read-side importance score' );
$visual_nodes = $visual['nodes'] ?? array();
intel_assert( isset( $visual_nodes[0]['degree'] ), 'visual nodes expose graph degree' );
intel_assert( isset( $visual_nodes[0]['importance'] ), 'visual nodes expose read-side importance score' );

$other_visual = Intelligence_Wiki_Graph_Store::visual_graph( 'acme', 10 );
intel_assert( true === $other_visual['success'], 'other root visual graph read succeeds' );
intel_assert( 0 === ( $other_visual['counts']['edges'] ?? null ), 'visual graph does not leak relations across roots' );

echo "\n[6b] Global visual graph defaults to root summaries\n";
$global_match = Intelligence_Wiki_Graph_Store::upsert_entity( 'acme', array(
	'canonical_id' => 'acme:api:store-api',
	'label'        => 'Store API',
	'type'         => 'api',
	'page_id'      => 301,
) );
intel_assert( true === $global_match['success'], 'matching cross-root entity writes' );
$global = Intelligence_Wiki_Graph_Store::global_visual_graph( array( 'woocommerce', 'acme' ), 10 );
intel_assert( true === $global['success'], 'global visual graph read succeeds' );
intel_assert( 'all' === ( $global['root'] ?? null ), 'global graph root is all' );
intel_assert( 'summary' === ( $global['mode'] ?? null ), 'global graph defaults to summary mode' );
intel_assert( 2 === ( $global['counts']['roots'] ?? null ), 'global graph includes both roots' );
intel_assert( 0 === ( $global['counts']['stored_edges'] ?? null ), 'summary graph does not eagerly include stored edges' );
intel_assert( 0 === ( $global['counts']['cross_brain_edges'] ?? null ), 'summary graph does not derive cross-brain bridges' );
intel_assert( 0 === count( $global['nodes'] ?? array() ), 'summary graph does not eagerly include nodes' );
intel_assert( 0 === count( $global['edges'] ?? array() ), 'summary graph does not eagerly include edges' );
intel_assert( 4 === ( $global['roots']['woocommerce']['totals']['entities'] ?? null ), 'summary graph includes root entity totals' );
intel_assert( 2 === ( $global['roots']['woocommerce']['totals']['relations'] ?? null ), 'summary graph includes root relation totals' );

$expanded_global = Intelligence_Wiki_Graph_Store::global_visual_graph(
	array( 'woocommerce', 'acme' ),
	10,
	array( 'expand_roots' => array( 'woocommerce' ) )
);
intel_assert( 'summary' === ( $expanded_global['mode'] ?? null ), 'selected expansion stays in summary mode' );
intel_assert( array( 'woocommerce' ) === ( $expanded_global['expanded_roots'] ?? null ), 'selected expansion reports expanded roots' );
intel_assert( 4 === ( $expanded_global['counts']['nodes'] ?? null ), 'selected expansion includes requested root nodes' );
intel_assert( 2 === ( $expanded_global['counts']['stored_edges'] ?? null ), 'selected expansion includes requested root stored edges' );
intel_assert( true === ( $expanded_global['roots']['woocommerce']['expanded'] ?? null ), 'selected root summary is marked expanded' );
intel_assert( false === ( $expanded_global['roots']['acme']['expanded'] ?? true ), 'unselected root summary is not marked expanded' );

echo "\n[6c] Full global visual graph opt-in preserves eager graph payload\n";
$global = Intelligence_Wiki_Graph_Store::global_visual_graph( array( 'woocommerce', 'acme' ), 10, array( 'mode' => 'full' ) );
intel_assert( 'full' === ( $global['mode'] ?? null ), 'global graph full mode is explicit' );
intel_assert( 2 === ( $global['counts']['stored_edges'] ?? null ), 'full global graph preserves stored edges' );
intel_assert( 1 === ( $global['counts']['cross_brain_edges'] ?? null ), 'full global graph derives one cross-brain bridge' );
$global_edges = $global['edges'] ?? array();
$derived_edges = array_values( array_filter( $global_edges, static fn( $edge ): bool => ! empty( $edge['cross_brain'] ) ) );
intel_assert( 'same_entity_across_brains' === ( $derived_edges[0]['predicate'] ?? null ), 'derived bridge is marked with cross-brain predicate' );
intel_assert( str_starts_with( (string) ( $derived_edges[0]['source'] ?? '' ), 'woocommerce::' ), 'derived bridge uses root-qualified source node' );
intel_assert( str_starts_with( (string) ( $derived_edges[0]['target'] ?? '' ), 'acme::' ), 'derived bridge uses root-qualified target node' );

echo "\n[7] Temporal analytics summarize relation recency, confidence, and provenance\n";
$literal_relation = Intelligence_Wiki_Graph_Store::upsert_relation( 'woocommerce', array(
	'subject'      => 'woocommerce:block:checkout-block',
	'predicate'    => 'mentions',
	'object_kind'  => 'literal',
	'object_label' => 'Checkout migration window',
	'confidence'   => 0.6,
	'page_id'      => 201,
) );
intel_assert( true === $literal_relation['success'], 'literal relation writes for analytics fixture' );

$literal_visual = Intelligence_Wiki_Graph_Store::visual_graph( 'woocommerce', 10 );
intel_assert( 2 === ( $literal_visual['counts']['edges'] ?? null ), 'visual graph hides literal-only edges by default' );
intel_assert( 4 === ( $literal_visual['counts']['nodes'] ?? null ), 'visual graph hides literal object nodes by default' );

$GLOBALS['wpdb']->relations[0]['updated_at'] = '2026-04-20 09:00:00';
$GLOBALS['wpdb']->relations[1]['updated_at'] = '2026-04-01 09:00:00';

$analytics = Intelligence_Wiki_Graph_Store::temporal_analytics( 'woocommerce', array( 'limit' => 5, 'stale_days' => 10 ) );
intel_assert( true === $analytics['success'], 'temporal analytics read succeeds' );
intel_assert( 3 === ( $analytics['counts']['relations'] ?? null ), 'analytics counts stored root relations' );
intel_assert( 1 === ( $analytics['counts']['stale'] ?? null ), 'analytics reports stale relations from configured age window' );
intel_assert( 1 === ( $analytics['counts']['unverified'] ?? null ), 'analytics reports relations without provenance as unverified' );
intel_assert( '2026-04-28 12:00:00' === ( $analytics['recent_relations'][0]['updated_at'] ?? null ), 'recent relations are ordered by updated timestamp' );
$provider_names = array_column( $analytics['providers'] ?? array(), 'provider' );
intel_assert( in_array( 'docs', $provider_names, true ), 'provider recency summary includes provenance provider' );
$confidence = $analytics['confidence'] ?? array();
intel_assert( '2026-04-28' === ( $confidence[0]['date'] ?? null ), 'confidence buckets are grouped by relation update date' );

Intelligence_Wiki_Graph_Store::upsert_entity( 'woocommerce', array(
	'canonical_id' => 'woocommerce:ticket:ticket-31591',
	'label'        => 'Ticket 31591 duplicate shape',
	'type'         => 'ticket',
) );
Intelligence_Wiki_Graph_Store::upsert_entity( 'woocommerce', array(
	'canonical_id' => 'woocommerce:ticket:31591',
	'label'        => 'Ticket 31591',
	'type'         => 'ticket',
) );
$warning_analytics = Intelligence_Wiki_Graph_Store::temporal_analytics( 'woocommerce', array( 'limit' => 5, 'stale_days' => 10 ) );
intel_assert( 1 === ( $warning_analytics['counts']['warnings'] ?? null ), 'canonicalized duplicate-shape writes avoid adding a second duplicate warning' );

$command = new Intelligence_Wiki_Graph_Command();
$command->analytics( array(), array( 'root' => 'woocommerce', 'format' => 'json', 'stale-days' => 10 ) );
$cli_analytics = json_decode( (string) end( WP_CLI::$logs ), true );
intel_assert( true === ( $cli_analytics['success'] ?? false ), 'CLI analytics outputs JSON success envelope' );

echo "\n[8] CLI fixture writes are gated and bundle-constrained\n";

$write_without_fixture_failed = false;
try {
	$command->extract( array(), array( 'root' => 'woocommerce', 'write' => true ) );
} catch ( RuntimeException $e ) {
	$write_without_fixture_failed = false !== strpos( $e->getMessage(), 'requires --fixture' );
}
intel_assert( $write_without_fixture_failed, 'CLI rejects --write without --fixture' );

$write_dry_run_failed = false;
try {
	$command->extract( array(), array( 'root' => 'woocommerce', 'write' => true, 'dry-run' => true, 'fixture' => 'unused.json' ) );
} catch ( RuntimeException $e ) {
	$write_dry_run_failed = false !== strpos( $e->getMessage(), 'cannot be combined' );
}
intel_assert( $write_dry_run_failed, 'CLI rejects --write combined with --dry-run' );

$fixture_path = tempnam( sys_get_temp_dir(), 'intel-graph-' );
file_put_contents( $fixture_path, wp_json_encode( $payload ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI smoke writes a temporary fixture.
$command->extract( array(), array( 'root' => 'woocommerce', 'write' => true, 'fixture' => $fixture_path ) );
unlink( $fixture_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- CLI smoke removes a temporary fixture.
intel_assert( 3 === count( $GLOBALS['wpdb']->relations ), 'CLI fixture write upserts without duplicating existing relation' );

$bad_fixture = $payload;
$bad_fixture['relations'][0]['confidence'] = 0.1;
$bad_fixture_path = tempnam( sys_get_temp_dir(), 'intel-graph-bad-' );
file_put_contents( $bad_fixture_path, wp_json_encode( $bad_fixture ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- CLI smoke writes a temporary fixture.
$command->extract( array(), array( 'root' => 'woocommerce', 'write' => true, 'fixture' => $bad_fixture_path ) );
unlink( $bad_fixture_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- CLI smoke removes a temporary fixture.
$last_output = json_decode( (string) end( WP_CLI::$logs ), true );
intel_assert( false === ( $last_output['success'] ?? true ), 'CLI fixture write reports config validation rejection' );
intel_assert( 3 === count( $GLOBALS['wpdb']->relations ), 'rejected CLI fixture does not write relations' );

echo "\nAll wiki graph storage smoke tests passed.\n";
