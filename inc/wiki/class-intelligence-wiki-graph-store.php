<?php
/**
 * Root-scoped wiki knowledge graph storage helpers.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Intelligence_Wiki_Graph_Normalizer' ) ) {
	require_once __DIR__ . '/class-intelligence-wiki-graph-normalizer.php';
}

if ( ! class_exists( 'Intelligence_Wiki_Graph_Projector' ) ) {
	require_once __DIR__ . '/class-intelligence-wiki-graph-projector.php';
}

if ( ! class_exists( 'Intelligence_Wiki_Graph_Search' ) ) {
	require_once __DIR__ . '/class-intelligence-wiki-graph-search.php';
}

if ( ! class_exists( 'Intelligence_Wiki_Graph_Row_Formatter' ) ) {
	require_once __DIR__ . '/class-intelligence-wiki-graph-row-formatter.php';
}

if ( ! class_exists( 'Intelligence_Wiki_Graph_Quality' ) ) {
	require_once __DIR__ . '/class-intelligence-wiki-graph-quality.php';
}

if ( ! class_exists( 'Intelligence_Wiki_Graph_Tables' ) ) {
	require_once __DIR__ . '/class-intelligence-wiki-graph-tables.php';
}

if ( ! class_exists( 'Intelligence_Wiki_Graph_Relation_Payload' ) ) {
	require_once __DIR__ . '/class-intelligence-wiki-graph-relation-payload.php';
}

if ( ! class_exists( 'Intelligence_Wiki_Graph_Entity_Candidates' ) ) {
	require_once __DIR__ . '/class-intelligence-wiki-graph-entity-candidates.php';
}

if ( ! class_exists( 'Intelligence_Wiki_Graph_Reader' ) ) {
	require_once __DIR__ . '/class-intelligence-wiki-graph-reader.php';
}

if ( ! class_exists( 'Intelligence_Wiki_Graph_Temporal_Analytics' ) ) {
	require_once __DIR__ . '/class-intelligence-wiki-graph-temporal-analytics.php';
}

if ( ! class_exists( 'Intelligence_Wiki_Public_Read_Policy' ) ) {
	require_once __DIR__ . '/class-intelligence-wiki-public-read-policy.php';
}

/**
 * Stores extracted wiki entities and relations in root-scoped custom tables.
 */
class Intelligence_Wiki_Graph_Store {

	/**
	 * Ensure both graph tables exist.
	 */
	public static function ensure_schema(): void {
		Intelligence_Wiki_Graph_Tables::ensure_schema();
	}

	/**
	 * Upsert one root-scoped entity.
	 *
	 * Alias merge rule: aliases are a case-insensitive union of existing
	 * aliases, incoming aliases, and the previous/incoming labels. The
	 * canonical ID remains the stable identity; aliases only help lookup.
	 * The label and aliases each page wrote are also recorded per page so
	 * read policy only shows values contributed by pages the reader may read.
	 *
	 * @param string $root Root slug.
	 * @param array  $entity Entity payload.
	 * @return array{success:bool,entity?:array,message?:string}
	 */
	public static function upsert_entity( string $root, array $entity ): array {
		$root = self::normalize_root( $root );
		if ( '' === $root ) {
			return array(
				'success' => false,
				'message' => 'Known wiki root is required.',
			);
		}

		$raw_id       = (string) ( $entity['canonical_id'] ?? $entity['id'] ?? $entity['label'] ?? '' );
		$canonical_id = self::normalize_id( $raw_id );
		$label        = trim( (string) ( $entity['label'] ?? '' ) );
		if ( '' === $canonical_id || '' === $label ) {
			return array(
				'success' => false,
				'message' => 'Entity canonical_id and label are required.',
			);
		}

		self::ensure_schema();

		$type    = self::normalize_type( (string) ( $entity['type'] ?? 'concept' ) );
		$page_id = max( 0, (int) ( $entity['page_id'] ?? 0 ) );
		$now     = self::now();
		$aliases = self::merge_aliases(
			(array) ( $entity['aliases'] ?? array() ),
			array(),
			array_filter( array_merge( array( $raw_id, $canonical_id, $label ), (array) ( $entity['source_labels'] ?? array() ) ) )
		);

		$canonical_id = self::resolve_entity_canonical_id_for_write( $root, $type, $canonical_id, $label, $aliases );

		$existing      = self::get_entity( $root, $canonical_id );
		$contributions = Intelligence_Wiki_Graph_Normalizer::add_contribution(
			(array) ( $existing['contributions'] ?? array() ),
			$page_id,
			$label,
			array_merge( $aliases, array( $canonical_id ) )
		);
		$aliases       = self::merge_aliases(
			$existing['aliases'] ?? array(),
			$aliases,
			array_filter( array( $existing['label'] ?? '', $raw_id, $canonical_id, $label ) )
		);

		global $wpdb;
		$data = array(
			'root_slug'     => $root,
			'canonical_id'  => $canonical_id,
			'label'         => $label,
			'type'          => $type,
			'aliases'       => wp_json_encode( array_values( $aliases ) ),
			'contributions' => wp_json_encode( $contributions ),
			'page_id'       => $page_id,
			'updated_at'    => $now,
		);

		if ( $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				self::entities_table(),
				$data,
				array( 'id' => (int) $existing['id'] )
			);
		} else {
			$data['created_at'] = $now;
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert( self::entities_table(), $data );
		}

		return array(
			'success' => true,
			'entity'  => self::get_entity( $root, $canonical_id ),
		);
	}

	/**
	 * Upsert one root-scoped relation.
	 *
	 * @param string $root Root slug.
	 * @param array  $relation Relation payload.
	 * @return array{success:bool,relation?:array,message?:string}
	 */
	public static function upsert_relation( string $root, array $relation ): array {
		$root = self::normalize_root( $root );
		if ( '' === $root ) {
			return array(
				'success' => false,
				'message' => 'Known wiki root is required.',
			);
		}

		$normalized = self::normalize_relation( $root, $relation );
		if ( ! $normalized['success'] ) {
			return array(
				'success' => false,
				'message' => (string) ( $normalized['message'] ?? 'Relation is invalid.' ),
			);
		}

		self::ensure_schema();

		global $wpdb;
		$rel      = (array) $normalized['relation'];
		$existing = self::get_relation_by_key( $root, $rel['relation_key'] );
		$now      = self::now();

		$data = array(
			'root_slug'    => $root,
			'relation_key' => $rel['relation_key'],
			'subject_id'   => $rel['subject_id'],
			'predicate'    => $rel['predicate'],
			'object_kind'  => $rel['object_kind'],
			'object_id'    => $rel['object_id'],
			'object_label' => $rel['object_label'],
			'confidence'   => $rel['confidence'],
			'provenance'   => wp_json_encode( $rel['provenance'] ),
			'page_id'      => $rel['page_id'],
			'updated_at'   => $now,
		);

		$formats = array(
			'%s', // root_slug.
			'%s', // relation_key.
			'%s', // subject_id.
			'%s', // predicate.
			'%s', // object_kind.
			'%s', // object_id stores graph canonical IDs, not numeric post IDs.
			'%s', // object_label.
			'%f', // confidence.
			'%s', // provenance.
			'%d', // page_id.
			'%s', // updated_at.
		);

		if ( $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( self::relations_table(), $data, array( 'id' => (int) $existing['id'] ), $formats, array( '%d' ) );
		} else {
			$data['created_at'] = $now;
			$formats[]          = '%s'; // created_at.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert( self::relations_table(), $data, $formats );
		}

		return array(
			'success'  => true,
			'relation' => self::get_relation_by_key( $root, $rel['relation_key'] ),
		);
	}

	/**
	 * Return the stable storage key for a relation candidate without writing it.
	 *
	 * @param string $root Root slug.
	 * @param array  $relation Relation payload.
	 * @return string Empty when the relation is not shape-valid enough to key.
	 */
	public static function relation_key_for( string $root, array $relation ): string {
		$root = self::normalize_root( $root );
		if ( '' === $root ) {
			return '';
		}

		$subject_id = self::resolve_relation_endpoint_for_write( $root, (string) ( $relation['subject'] ?? $relation['subject_id'] ?? '' ) );
		$predicate  = self::normalize_predicate( (string) ( $relation['predicate'] ?? '' ) );
		if ( '' === $subject_id || '' === $predicate ) {
			return '';
		}

		$object      = $relation['object'] ?? $relation['object_id'] ?? $relation['object_label'] ?? '';
		$object_kind = Intelligence_Wiki_Graph_Relation_Payload::object_kind( $relation );
		if ( ! in_array( $object_kind, array( 'entity', 'literal' ), true ) ) {
			return '';
		}

		$object_id    = '';
		$object_label = '';
		if ( 'entity' === $object_kind ) {
			$object_id = self::resolve_relation_endpoint_for_write( $root, (string) $object );
			if ( '' === $object_id ) {
				return '';
			}
		} else {
			$object_label = trim( (string) $object );
			if ( '' === $object_label ) {
				return '';
			}
		}

		$page_id = Intelligence_Wiki_Graph_Relation_Payload::page_id( $relation );
		return Intelligence_Wiki_Graph_Relation_Payload::key( $root, $subject_id, $predicate, $object_kind, $object_id, $object_label, $page_id );
	}

	/**
	 * Whether a relation key is already stored for a root.
	 *
	 * @param string $root Root slug.
	 * @param string $key Relation key.
	 */
	public static function relation_exists( string $root, string $key ): bool {
		$root = self::normalize_root( $root );
		$key  = trim( $key );
		if ( '' === $root || '' === $key ) {
			return false;
		}
		if ( ! function_exists( 'get_option' ) ) {
			return false;
		}

		return Intelligence_Wiki_Graph_Reader::relation_exists( $root, $key );
	}

	/**
	 * Upsert a validated extraction payload.
	 *
	 * @param string $root Root slug.
	 * @param array  $payload Graph extraction payload.
	 * @param array  $graph_config Optional normalized brain graph config.
	 * @return array
	 */
	public static function upsert_extraction( string $root, array $payload, array $graph_config = array() ): array {
		$ready = self::validate_graph_config_for_write( $graph_config );
		if ( ! $ready['success'] ) {
			return $ready;
		}

		$validated = Intelligence_Wiki_Graph_Schema::validate_extraction( $payload, $root, $graph_config );
		if ( ! $validated['success'] ) {
			return $validated;
		}

		$written_entities  = array();
		$written_relations = array();
		$errors            = array();

		foreach ( $validated['entities'] as $entity ) {
			$result = self::upsert_entity( $root, $entity );
			if ( $result['success'] && isset( $result['entity'] ) ) {
				$written_entities[] = $result['entity'];
			} else {
				$errors[] = (string) ( $result['message'] ?? 'Entity write failed.' );
			}
		}

		foreach ( $validated['relations'] as $relation ) {
			$result = self::upsert_relation( $root, $relation );
			if ( $result['success'] && isset( $result['relation'] ) ) {
				$written_relations[] = $result['relation'];
			} else {
				$errors[] = (string) ( $result['message'] ?? 'Relation write failed.' );
			}
		}

		return array(
			'success'   => empty( $errors ),
			'entities'  => $written_entities,
			'relations' => $written_relations,
			'errors'    => $errors,
		);
	}

	/**
	 * Ensure writes are constrained by an active brain bundle graph config.
	 *
	 * @param array $graph_config Normalized brain graph config.
	 * @return array<string,mixed>
	 */
	private static function validate_graph_config_for_write( array $graph_config ): array {
		if ( empty( $graph_config ) ) {
			return array(
				'success' => false,
				'message' => 'Graph writes require active brain bundle graph config.',
			);
		}

		if ( empty( $graph_config['enabled'] ) || 'configured' !== (string) ( $graph_config['extraction_state'] ?? '' ) ) {
			return array(
				'success' => false,
				'message' => 'Graph writes require an enabled and configured brain graph config.',
			);
		}

		if ( empty( $graph_config['entity_types'] ) || empty( $graph_config['relation_predicates'] ) ) {
			return array(
				'success' => false,
				'message' => 'Graph writes require configured entity types and relation predicates.',
			);
		}

		return array( 'success' => true );
	}

	/**
	 * Search entities by canonical ID, label, type, or alias within one root.
	 *
	 * Matching runs against the read-policy projection of each entity, so a
	 * label or alias only matches when a page the current principal may read
	 * contributed it, and entities hidden from the principal are skipped.
	 * Returned rows are unprojected; output paths still apply
	 * Intelligence_Wiki_Public_Read_Policy::filter_graph_entities(). Internal
	 * write-time resolution passes `$readable_only` false to match against
	 * every stored value.
	 *
	 * @param string $root Root slug.
	 * @param string $query Optional query.
	 * @param int    $limit Max rows.
	 * @param bool   $readable_only Whether to match against read-policy projections only.
	 * @return array<int,array>
	 */
	public static function search_entities( string $root, string $query = '', int $limit = 20, bool $readable_only = true ): array {
		$root = self::normalize_root( $root );
		if ( '' === $root ) {
			return array();
		}

		self::ensure_schema();

		global $wpdb;
		$limit     = max( 1, min( 100, $limit ) );
		$query     = trim( $query );
		$has_query = '' !== $query;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.PreparedSQL -- Table name from $wpdb->prefix, not user input.
		if ( $has_query ) {
			$prefilter = self::entity_search_sql_prefilter( $query );
			$sql       = 'SELECT * FROM ' . self::entities_table() . ' WHERE root_slug = %s';
			$args      = array( $root );
			if ( ! empty( $prefilter['where'] ) ) {
				$sql .= ' AND (' . implode( ' OR ', $prefilter['where'] ) . ')';
				$args = array_merge( $args, $prefilter['args'] );
			}
			$sql .= ' ORDER BY label ASC';

			$rows = $wpdb->get_results(
				$wpdb->prepare( $sql, ...$args ),
				ARRAY_A
			);
		} else {
			$rows = $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM ' . self::entities_table() . ' WHERE root_slug = %s ORDER BY label ASC LIMIT %d',
					$root,
					$limit
				),
				ARRAY_A
			);
		}
		// phpcs:enable WordPress.DB.PreparedSQL

		$out = array();
		foreach ( (array) $rows as $row ) {
			$entity  = Intelligence_Wiki_Graph_Row_Formatter::entity( $row );
			$visible = $readable_only ? Intelligence_Wiki_Public_Read_Policy::readable_graph_entity( $entity ) : $entity;
			if ( null === $visible ) {
				continue;
			}
			if ( $has_query ) {
				$score = Intelligence_Wiki_Graph_Search::entity_score( $visible, $query );
				if ( $score <= 0 ) {
					continue;
				}
				$entity['match_score'] = $score;
			}

			$out[] = $entity;
		}

		if ( $has_query ) {
			usort(
				$out,
				static function ( array $a, array $b ): int {
					$score = (int) ( $b['match_score'] ?? 0 ) <=> (int) ( $a['match_score'] ?? 0 );
					if ( 0 !== $score ) {
						return $score;
					}

					return strcasecmp( (string) ( $a['label'] ?? '' ), (string) ( $b['label'] ?? '' ) );
				}
			);
		}

		$out = array_slice( $out, 0, $limit );
		foreach ( $out as &$entity ) {
			if ( isset( $entity['match_score'] ) ) {
				unset( $entity['match_score'] );
			}
		}
		unset( $entity );

		return $out;
	}

	/**
	 * Build a conservative SQL prefilter for graph entity searches.
	 *
	 * PHP scoring remains authoritative; this only avoids loading root entities
	 * that cannot contain the query phrase or any meaningful term in indexed text.
	 *
	 * @param string $query Search phrase.
	 * @return array{where:array<int,string>,args:array<int,string>}
	 */
	private static function entity_search_sql_prefilter( string $query ): array {
		$needles = array();
		$phrase  = self::normalize_graph_search_sql_needle( $query );
		if ( '' !== $phrase ) {
			$needles[] = $phrase;
		}

		foreach ( self::graph_search_sql_terms( $query ) as $term ) {
			$needles[] = $term;
		}

		$needles = array_values( array_unique( array_filter( $needles ) ) );
		if ( empty( $needles ) ) {
			return array(
				'where' => array(),
				'args'  => array(),
			);
		}

		global $wpdb;
		$where = array();
		$args  = array();
		foreach ( $needles as $needle ) {
			$like    = '%' . ( is_object( $wpdb ) && method_exists( $wpdb, 'esc_like' ) ? $wpdb->esc_like( $needle ) : addcslashes( $needle, '_%\\' ) ) . '%';
			$where[] = '(canonical_id LIKE %s OR label LIKE %s OR type LIKE %s OR aliases LIKE %s)';
			$args[]  = $like;
			$args[]  = $like;
			$args[]  = $like;
			$args[]  = $like;
		}

		return array(
			'where' => $where,
			'args'  => $args,
		);
	}

	/**
	 * Normalize a query string for SQL LIKE prefiltering.
	 */
	private static function normalize_graph_search_sql_needle( string $value ): string {
		$value = strtolower( trim( $value ) );
		$value = preg_replace( '/[^a-z0-9]+/', ' ', $value );
		return trim( (string) preg_replace( '/\s+/', ' ', (string) $value ) );
	}

	/**
	 * Return meaningful terms for graph entity SQL prefiltering.
	 *
	 * @return array<int,string>
	 */
	private static function graph_search_sql_terms( string $query ): array {
		$stopwords   = array_flip( array( 'a', 'an', 'and', 'are', 'about', 'be', 'been', 'by', 'did', 'do', 'does', 'for', 'from', 'how', 'in', 'is', 'of', 'on', 'or', 'our', 'the', 'to', 'was', 'we', 'were', 'what', 'when', 'where', 'which', 'who', 'why', 'with' ) );
		$terms       = array();
		$split_terms = preg_split( '/\s+/', self::normalize_graph_search_sql_needle( $query ) );
		foreach ( false === $split_terms ? array() : $split_terms as $term ) {
			if ( strlen( $term ) < 2 || isset( $stopwords[ $term ] ) ) {
				continue;
			}
			$terms[ $term ] = true;
		}

		return array_keys( $terms );
	}

	/**
	 * Whether a search result is strong enough for automatic related expansion.
	 *
	 * @param array  $entity Entity output.
	 * @param string $query Search phrase.
	 */
	public static function entity_is_strong_query_match( array $entity, string $query ): bool {
		return Intelligence_Wiki_Graph_Search::is_strong_entity_match( $entity, $query );
	}

	/**
	 * Return relations touching an entity within one root.
	 *
	 * @param string $root Root slug.
	 * @param string $entity Entity canonical ID, label, or alias.
	 * @param int    $limit Max rows.
	 * @return array{entity:?array,relations:array<int,array>}
	 */
	public static function related_entities( string $root, string $entity, int $limit = 20 ): array {
		$root = self::normalize_root( $root );
		if ( '' === $root ) {
			return array(
				'entity'    => null,
				'relations' => array(),
			);
		}

		$found = self::find_entity( $root, $entity );
		if ( ! $found ) {
			return array(
				'entity'    => null,
				'relations' => array(),
			);
		}

		self::ensure_schema();

		global $wpdb;
		$limit = max( 1, min( 100, $limit ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.PreparedSQL -- Table name from $wpdb->prefix, not user input.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::relations_table() . ' WHERE root_slug = %s AND (subject_id = %s OR object_id = %s) ORDER BY confidence DESC, updated_at DESC LIMIT %d',
				$root,
				$found['canonical_id'],
				$found['canonical_id'],
				$limit
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL

		return array(
			'entity'    => $found,
			'relations' => array_map( array( 'Intelligence_Wiki_Graph_Row_Formatter', 'relation' ), (array) $rows ),
		);
	}

	/**
	 * Return a root-scoped visual graph payload from stored entities/relations.
	 *
	 * This is deliberately read-only: it shapes facts already present in the
	 * graph tables for UI/API consumers without extracting or inventing edges.
	 *
	 * Principals that cannot see omitted results get a bounded read (see
	 * Intelligence_Wiki_Public_Read_Policy::graph_limit()) and no stored totals.
	 *
	 * @param string $root Root slug.
	 * @param int    $limit Maximum entity nodes to include. Zero means all.
	 * @return array{success:bool,root:string,nodes:array<int,array>,edges:array<int,array>,counts:array<string,int>,totals?:array{entities:int,relations:int},message?:string,omitted?:int,diagnostics?:array<int,array<string,mixed>>}
	 */
	public static function visual_graph( string $root, int $limit = 0 ): array {
		$root = self::normalize_root( $root );
		if ( '' === $root ) {
			return array(
				'success' => false,
				'root'    => '',
				'nodes'   => array(),
				'edges'   => array(),
				'counts'  => array(
					'nodes' => 0,
					'edges' => 0,
				),
				'message' => 'Known wiki root is required.',
			);
		}

		self::ensure_schema();

		global $wpdb;
		$limit  = Intelligence_Wiki_Public_Read_Policy::graph_limit( $limit );
		$totals = self::reportable_root_totals( $root );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.PreparedSQL -- Table name from $wpdb->prefix, not user input.
		$entity_rows = $limit > 0
			? $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM ' . self::entities_table() . ' WHERE root_slug = %s ORDER BY label ASC LIMIT %d',
					$root,
					$limit * 4
				),
				ARRAY_A
			)
			: $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM ' . self::entities_table() . ' WHERE root_slug = %s ORDER BY label ASC',
					$root
				),
				ARRAY_A
			);
		// phpcs:enable WordPress.DB.PreparedSQL

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.PreparedSQL -- Table name from $wpdb->prefix, not user input.
		$relation_rows = $limit > 0
			? $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM ' . self::relations_table() . ' WHERE root_slug = %s ORDER BY confidence DESC, updated_at DESC LIMIT %d',
					$root,
					$limit * 6
				),
				ARRAY_A
			)
			: $wpdb->get_results(
				$wpdb->prepare(
					'SELECT * FROM ' . self::relations_table() . ' WHERE root_slug = %s ORDER BY confidence DESC, updated_at DESC',
					$root
				),
				ARRAY_A
			);
		// phpcs:enable WordPress.DB.PreparedSQL

		// Relations, nodes, and edge labels derived from pages the principal may
		// not read (unpublished, or citing restricted sources) are dropped before
		// projection so degrees, labels, and evidence snippets cannot disclose them.
		$entities           = array_map( array( 'Intelligence_Wiki_Graph_Row_Formatter', 'entity' ), (array) $entity_rows );
		$readable_relations = Intelligence_Wiki_Public_Read_Policy::filter_graph_relations(
			$root,
			array_map( array( 'Intelligence_Wiki_Graph_Row_Formatter', 'relation' ), (array) $relation_rows ),
			$entities
		);
		$relations          = $readable_relations['items'];
		$omitted            = $readable_relations['omitted'];
		$degrees            = Intelligence_Wiki_Graph_Projector::relation_degrees( $relations );

		$readable_entities = Intelligence_Wiki_Public_Read_Policy::filter_graph_entities( $entities );
		$omitted          += $readable_entities['omitted'];

		$nodes    = array();
		$node_ids = array();
		foreach ( $readable_entities['items'] as $entity ) {
			$node_id              = (string) $entity['canonical_id'];
			$degree               = (int) ( $degrees[ $node_id ] ?? 0 );
			$nodes[ $node_id ]    = array(
				'id'         => $node_id,
				'label'      => $entity['label'],
				'type'       => $entity['type'],
				'page_id'    => $entity['page_id'],
				'page_url'   => $entity['page_url'] ?? '',
				'degree'     => $degree,
				'importance' => Intelligence_Wiki_Graph_Projector::node_importance( $degree, (int) $entity['page_id'] ),
			);
			$node_ids[ $node_id ] = true;
		}

		uasort(
			$nodes,
			static function ( array $a, array $b ): int {
				$importance = $b['importance'] <=> $a['importance'];
				return 0 !== $importance ? $importance : strcmp( (string) $a['label'], (string) $b['label'] );
			}
		);
		if ( $limit > 0 ) {
			$nodes = array_slice( $nodes, 0, $limit, true );
		}
		$node_ids = array_fill_keys( array_keys( $nodes ), true );

		if ( empty( $nodes ) ) {
			return array(
				'success' => true,
				'root'    => $root,
				'nodes'   => array(),
				'edges'   => array(),
				'counts'  => array(
					'nodes' => 0,
					'edges' => 0,
				),
			) + self::totals_field( $totals ) + self::omission_fields( $omitted );
		}

		$edges = array();
		foreach ( $relations as $relation ) {
			$source = (string) $relation['subject_id'];
			if ( ! isset( $node_ids[ $source ] ) ) {
				continue;
			}

			if ( 'entity' === $relation['object_kind'] ) {
				$target = (string) $relation['object_id'];
				if ( ! isset( $node_ids[ $target ] ) ) {
					continue;
				}
			} else {
				continue;
			}

			$provenance = (array) ( $relation['provenance'] ?? array() );
			$metadata   = (array) ( $relation['metadata'] ?? array() );

			$edges[] = array(
				'id'               => $relation['relation_key'],
				'source'           => $source,
				'target'           => $target,
				'source_label'     => (string) ( $nodes[ $source ]['label'] ?? $source ),
				'target_label'     => (string) ( $nodes[ $target ]['label'] ?? $target ),
				'label'            => $relation['predicate'],
				'predicate'        => $relation['predicate'],
				'confidence'       => $relation['confidence'],
				'importance'       => Intelligence_Wiki_Graph_Projector::edge_importance( $relation, $degrees ),
				'page_id'          => $relation['page_id'],
				'page_url'         => $relation['page_url'] ?? '',
				'provenance'       => $provenance,
				'metadata'         => $metadata,
				'alignment'        => (string) ( $metadata['alignment'] ?? '' ),
				'status'           => (string) ( $metadata['status'] ?? '' ),
				'detail'           => (string) ( $metadata['detail'] ?? '' ),
				'occurred_at'      => (string) ( $metadata['occurred_at'] ?? '' ),
				'resolved_at'      => (string) ( $metadata['resolved_at'] ?? '' ),
				'domain'           => (string) ( $metadata['domain'] ?? '' ),
				'actor'            => (string) ( $metadata['actor'] ?? '' ),
				'role'             => (string) ( $metadata['role'] ?? '' ),
				'source_url'       => (string) ( $provenance['url'] ?? ( $relation['page_url'] ?? '' ) ),
				'source_title'     => (string) ( $provenance['title'] ?? '' ),
				'evidence_snippet' => Intelligence_Wiki_Graph_Projector::relation_evidence_snippet( $provenance ),
				'updated_at'       => (string) ( $relation['updated_at'] ?? '' ),
			);

			if ( $limit > 0 && count( $edges ) >= $limit * 2 ) {
				break;
			}
		}

		return array(
			'success' => true,
			'root'    => $root,
			'nodes'   => array_values( $nodes ),
			'edges'   => $edges,
			'counts'  => array(
				'nodes' => count( $nodes ),
				'edges' => count( $edges ),
			),
		) + self::totals_field( $totals ) + self::omission_fields( $omitted );
	}

	/**
	 * Stored entity/relation totals for a root, or null when the current
	 * principal may not see them (they include facts hidden by the read policy).
	 *
	 * @param string $root Normalized root slug.
	 * @return array{entities:int,relations:int}|null
	 */
	private static function reportable_root_totals( string $root ): ?array {
		return Intelligence_Wiki_Public_Read_Policy::can_see_graph_totals() ? self::root_graph_totals( $root ) : null;
	}

	/**
	 * Totals field to merge into a graph payload.
	 *
	 * @param array{entities:int,relations:int}|null $totals Reportable totals.
	 * @return array{totals?:array{entities:int,relations:int}}
	 */
	private static function totals_field( ?array $totals ): array {
		return null === $totals ? array() : array( 'totals' => $totals );
	}

	/**
	 * Restricted-omission fields to merge into a graph payload.
	 *
	 * @param int $omitted Restricted items omitted.
	 * @return array{omitted?:int,diagnostics?:array<int,array<string,mixed>>}
	 */
	private static function omission_fields( int $omitted ): array {
		$omitted = Intelligence_Wiki_Public_Read_Policy::reportable_omitted( $omitted );
		if ( $omitted <= 0 ) {
			return array();
		}

		return array(
			'omitted'     => $omitted,
			'diagnostics' => Intelligence_Wiki_Public_Read_Policy::omission_diagnostics( $omitted ),
		);
	}

	/**
	 * Return graph data across multiple wiki brain roots.
	 *
	 * Root-scoped node IDs are preserved by prefixing each visual node with the
	 * source root. Cross-brain bridges are derived only when the normalized
	 * entity identity matches across roots; they are marked as derived so callers
	 * can display them differently from stored facts.
	 *
	 * @param array<int,string>   $roots Root slugs to include. Defaults to configured brains.
	 * @param int                 $limit Per-root graph limit. Zero means all.
	 * @param array<string,mixed> $options Global graph options. `mode=full` restores the eager payload;
	 *                                     `expand_roots` expands selected roots.
	 * @return array<string,mixed>
	 */
	public static function global_visual_graph( array $roots = array(), int $limit = 0, array $options = array() ): array {
		$roots = self::normalize_global_roots( $roots );
		if ( empty( $roots ) ) {
			return array(
				'success' => true,
				'root'    => 'all',
				'mode'    => 'summary',
				'nodes'   => array(),
				'edges'   => array(),
				'counts'  => array(
					'nodes'             => 0,
					'edges'             => 0,
					'stored_edges'      => 0,
					'cross_brain_edges' => 0,
					'roots'             => 0,
				),
				'totals'  => array(
					'entities'  => 0,
					'relations' => 0,
				),
				'roots'   => array(),
			);
		}

		$limit = Intelligence_Wiki_Public_Read_Policy::graph_limit( $limit );
		$mode  = self::normalize_global_graph_mode( (string) ( $options['mode'] ?? '' ) );
		if ( 'full' === $mode ) {
			return array_merge(
				self::build_global_visual_graph( $roots, $limit ),
				array(
					'mode'           => 'full',
					'expanded_roots' => $roots,
				)
			);
		}

		$expanded_roots = self::normalize_global_roots( (array) ( $options['expand_roots'] ?? $options['expanded_roots'] ?? array() ), false );
		$root_lookup    = array_fill_keys( $roots, true );
		$expanded_roots = array_values( array_filter(
			$expanded_roots,
			static fn( string $root ): bool => isset( $root_lookup[ $root ] )
		) );

		$expanded_graph = empty( $expanded_roots )
			? array(
				'nodes'  => array(),
				'edges'  => array(),
				'counts' => array(
					'nodes'             => 0,
					'edges'             => 0,
					'stored_edges'      => 0,
					'cross_brain_edges' => 0,
				),
				'roots'  => array(),
			)
			: self::build_global_visual_graph( $expanded_roots, $limit );

		$root_counts     = array();
		$total_entities  = 0;
		$total_relations = 0;
		$report_totals   = Intelligence_Wiki_Public_Read_Policy::can_see_graph_totals();
		foreach ( $roots as $root ) {
			$totals   = $report_totals ? self::root_graph_totals( $root ) : null;
			$expanded = isset( $expanded_graph['roots'][ $root ] );
			if ( null !== $totals ) {
				$total_entities  += (int) $totals['entities'];
				$total_relations += (int) $totals['relations'];
			}

			$root_counts[ $root ] = array(
				'nodes' => $expanded ? (int) ( $expanded_graph['roots'][ $root ]['nodes'] ?? 0 ) : 0,
				'edges' => $expanded ? (int) ( $expanded_graph['roots'][ $root ]['edges'] ?? 0 ) : 0,
			) + self::totals_field( $totals ) + array(
				'expanded' => $expanded,
			);
		}

		$result = array(
			'success' => true,
			'root'    => 'all',
			'mode'    => 'summary',
			'nodes'   => array_values( (array) ( $expanded_graph['nodes'] ?? array() ) ),
			'edges'   => array_values( (array) ( $expanded_graph['edges'] ?? array() ) ),
			'counts'  => array(
				'nodes'             => (int) ( $expanded_graph['counts']['nodes'] ?? 0 ),
				'edges'             => (int) ( $expanded_graph['counts']['edges'] ?? 0 ),
				'stored_edges'      => (int) ( $expanded_graph['counts']['stored_edges'] ?? 0 ),
				'cross_brain_edges' => (int) ( $expanded_graph['counts']['cross_brain_edges'] ?? 0 ),
				'roots'             => count( $root_counts ),
			),
		) + self::totals_field(
			$report_totals
				? array(
					'entities'  => $total_entities,
					'relations' => $total_relations,
				)
				: null
		) + array(
			'roots'          => $root_counts,
			'expanded_roots' => $expanded_roots,
		);

		return $result + self::omission_fields( (int) ( $expanded_graph['omitted'] ?? 0 ) );
	}

	/**
	 * Build the full eager global graph payload.
	 *
	 * @param array<int,string> $roots Normalized root slugs.
	 * @param int               $limit Per-root graph limit. Zero means all.
	 * @return array<string,mixed>
	 */
	private static function build_global_visual_graph( array $roots, int $limit ): array {
		$nodes           = array();
		$edges           = array();
		$identity_nodes  = array();
		$root_counts     = array();
		$total_entities  = 0;
		$total_relations = 0;
		$omitted         = 0;

		foreach ( $roots as $root ) {
			$graph = self::visual_graph( $root, $limit );
			if ( empty( $graph['success'] ) ) {
				continue;
			}
			$omitted += (int) ( $graph['omitted'] ?? 0 );

			$node_id_map = array();
			foreach ( $graph['nodes'] as $node ) {

				$local_id  = (string) ( $node['id'] ?? '' );
				$global_id = Intelligence_Wiki_Graph_Projector::global_node_id( $root, $local_id );
				if ( '' === $local_id || '' === $global_id ) {
					continue;
				}

				$node_id_map[ $local_id ] = $global_id;
				$identity_key             = Intelligence_Wiki_Graph_Projector::cross_brain_identity_key( $root, $local_id, (string) ( $node['type'] ?? '' ) );
				$nodes[ $global_id ]      = array_merge(
					$node,
					array(
						'id'           => $global_id,
						'local_id'     => $local_id,
						'root'         => $root,
						'identity_key' => $identity_key,
					)
				);

				if ( '' !== $identity_key ) {
					$identity_nodes[ $identity_key ][ $root ] = $global_id;
				}
			}

			foreach ( $graph['edges'] as $edge ) {
				$source = $node_id_map[ (string) ( $edge['source'] ?? '' ) ] ?? '';
				$target = $node_id_map[ (string) ( $edge['target'] ?? '' ) ] ?? '';
				if ( '' === $source || '' === $target ) {
					continue;
				}

				$edges[] = array_merge(
					$edge,
					array(
						'id'      => $root . '::' . (string) ( $edge['id'] ?? sha1( $source . '|' . $target ) ),
						'source'  => $source,
						'target'  => $target,
						'root'    => $root,
						'derived' => false,
					)
				);
			}

			$root_totals          = $graph['totals'] ?? null;
			$total_entities      += (int) ( $root_totals['entities'] ?? 0 );
			$total_relations     += (int) ( $root_totals['relations'] ?? 0 );
			$root_counts[ $root ] = array(
				'nodes' => count( $node_id_map ),
				'edges' => count( $graph['edges'] ),
			) + self::totals_field( $root_totals );
		}

		$stored_edge_count = count( $edges );
		foreach ( $identity_nodes as $identity_key => $matches ) {
			$matched_nodes = array_values( array_unique( $matches ) );
			$match_count   = count( $matched_nodes );
			if ( $match_count < 2 ) {
				continue;
			}

			for ( $i = 0; $i < $match_count - 1; $i++ ) {
				$edges[] = array(
					'id'           => 'cross-brain::' . sha1( $identity_key . '|' . $matched_nodes[ $i ] . '|' . $matched_nodes[ $i + 1 ] ),
					'source'       => $matched_nodes[ $i ],
					'target'       => $matched_nodes[ $i + 1 ],
					'label'        => 'same entity across brains',
					'predicate'    => 'same_entity_across_brains',
					'confidence'   => 1.0,
					'page_id'      => 0,
					'page_url'     => '',
					'root'         => 'all',
					'derived'      => true,
					'cross_brain'  => true,
					'identity_key' => $identity_key,
				);
			}
		}

		return array(
			'success' => true,
			'root'    => 'all',
			'nodes'   => array_values( $nodes ),
			'edges'   => $edges,
			'counts'  => array(
				'nodes'             => count( $nodes ),
				'edges'             => count( $edges ),
				'stored_edges'      => $stored_edge_count,
				'cross_brain_edges' => count( $edges ) - $stored_edge_count,
				'roots'             => count( $root_counts ),
			),
		) + self::totals_field(
			Intelligence_Wiki_Public_Read_Policy::can_see_graph_totals()
				? array(
					'entities'  => $total_entities,
					'relations' => $total_relations,
				)
				: null
		) + array(
			'roots' => $root_counts,
		) + self::omission_fields( $omitted );
	}

	/**
	 * Return root-scoped temporal analytics from stored graph relation rows.
	 *
	 * This is intentionally read-only and ontology-neutral: roots/bundles own
	 * semantic meaning, while this helper only summarizes storage metadata,
	 * confidence, provenance, and relation timestamps.
	 *
	 * @param string $root Root slug.
	 * @param array  $options Analytics options.
	 * @return array<string,mixed>
	 */
	public static function temporal_analytics( string $root, array $options = array() ): array {
		$root = self::normalize_root( $root );
		if ( '' === $root ) {
			return array(
				'success' => false,
				'root'    => '',
				'message' => 'Known wiki root is required.',
			);
		}

		self::ensure_schema();

		global $wpdb;
		$limit      = max( 1, min( 200, (int) ( $options['limit'] ?? 25 ) ) );
		$stale_days = max( 1, (int) ( $options['stale_days'] ?? 30 ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.PreparedSQL -- Table name from $wpdb->prefix, not user input.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::relations_table() . ' WHERE root_slug = %s ORDER BY updated_at DESC, id DESC LIMIT %d',
				$root,
				$limit * 8
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL

		$relations = Intelligence_Wiki_Public_Read_Policy::filter_graph_relations(
			$root,
			array_map( array( 'Intelligence_Wiki_Graph_Row_Formatter', 'relation' ), (array) $rows )
		);
		$warnings  = self::graph_quality_warnings( $root, $limit );

		return Intelligence_Wiki_Graph_Temporal_Analytics::build( $root, $relations['items'], $warnings, $limit, $stale_days ) + self::omission_fields( $relations['omitted'] );
	}

	/**
	 * Return ontology-neutral graph quality warnings for stored entities.
	 *
	 * @param string $root Root slug.
	 * @param int    $limit Maximum warnings.
	 * @return array<int,array<string,mixed>>
	 */
	private static function graph_quality_warnings( string $root, int $limit ): array {
		global $wpdb;

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.PreparedSQL -- Table name from $wpdb->prefix, not user input.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::entities_table() . ' WHERE root_slug = %s ORDER BY label ASC',
				$root
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL

		$entities = Intelligence_Wiki_Public_Read_Policy::filter_graph_entities(
			array_map( array( 'Intelligence_Wiki_Graph_Row_Formatter', 'entity' ), (array) $rows )
		)['items'];

		return Intelligence_Wiki_Graph_Quality::warnings( $root, $entities, $limit );
	}

	/**
	 * Find an entity by canonical ID, label, or alias within one root.
	 *
	 * Label and alias lookups only match values the current principal may read.
	 *
	 * @param string $root Root slug.
	 * @param string $identifier Entity identifier.
	 * @return array|null
	 */
	public static function find_entity( string $root, string $identifier ): ?array {
		$root = self::normalize_root( $root );
		if ( '' === $root ) {
			return null;
		}

		$canonical = self::normalize_id( $identifier );
		if ( '' !== $canonical ) {
			$entity = self::get_entity( $root, $canonical );
			if ( $entity ) {
				return $entity;
			}
		}

		$matches = self::search_entities( $root, $identifier, 100 );
		return $matches[0] ?? null;
	}

	/**
	 * Normalize root and require it to be a registered wiki root.
	 *
	 * @param string $root Root slug.
	 */
	public static function normalize_root( string $root ): string {
		return Intelligence_Wiki_Graph_Normalizer::root( $root );
	}

	/**
	 * Normalize an entity identifier.
	 *
	 * @param string $id Candidate ID.
	 */
	public static function normalize_id( string $id ): string {
		return Intelligence_Wiki_Graph_Normalizer::id( $id );
	}

	/**
	 * Normalize global graph roots, defaulting to configured wiki brains.
	 *
	 * @param array<int,string> $roots Candidate roots.
	 * @param bool              $default_to_brains Whether an empty input should include configured brains.
	 * @return array<int,string>
	 */
	private static function normalize_global_roots( array $roots, bool $default_to_brains = true ): array {
		if ( $default_to_brains && empty( $roots ) && class_exists( 'Intelligence_Wiki_Brains' ) ) {
			$roots = array_keys( Intelligence_Wiki_Brains::all() );
		}

		$normalized = array();
		foreach ( $roots as $root ) {
			$root = self::normalize_root( (string) $root );
			if ( '' !== $root ) {
				$normalized[ $root ] = true;
			}
		}

		return array_keys( $normalized );
	}

	/**
	 * Normalize global graph response mode.
	 *
	 * @param string $mode Candidate mode.
	 */
	private static function normalize_global_graph_mode( string $mode ): string {
		$mode = strtolower( trim( $mode ) );
		return in_array( $mode, array( 'full', 'summary' ), true ) ? $mode : 'summary';
	}

	/**
	 * Normalize a relation payload and reject invalid edges before writes.
	 *
	 * @param string $root Root slug.
	 * @param array  $relation Relation payload.
	 * @return array
	 */
	private static function normalize_relation( string $root, array $relation ): array {
		$subject_id = self::resolve_relation_endpoint_for_write( $root, (string) ( $relation['subject'] ?? $relation['subject_id'] ?? '' ) );
		$predicate  = self::normalize_predicate( (string) ( $relation['predicate'] ?? '' ) );

		if ( '' === $subject_id || '' === $predicate ) {
			return array(
				'success' => false,
				'message' => 'Relation subject and predicate are required.',
			);
		}

		if ( ! self::get_entity( $root, $subject_id ) ) {
			return array(
				'success' => false,
				'message' => "Relation subject '{$subject_id}' does not exist in root '{$root}'.",
			);
		}

		$object      = $relation['object'] ?? $relation['object_id'] ?? $relation['object_label'] ?? '';
		$object_kind = Intelligence_Wiki_Graph_Relation_Payload::object_kind( $relation );
		if ( ! in_array( $object_kind, array( 'entity', 'literal' ), true ) ) {
			return array(
				'success' => false,
				'message' => 'Relation object_kind must be entity or literal.',
			);
		}

		$object_id    = '';
		$object_label = '';
		if ( 'entity' === $object_kind ) {
			$object_id = self::resolve_relation_endpoint_for_write( $root, (string) $object );
			if ( '' === $object_id ) {
				return array(
					'success' => false,
					'message' => 'Entity relation object is required.',
				);
			}
			if ( ! self::get_entity( $root, $object_id ) ) {
				return array(
					'success' => false,
					'message' => "Relation object '{$object_id}' does not exist in root '{$root}'.",
				);
			}
		} else {
			$object_label = trim( (string) $object );
			if ( '' === $object_label ) {
				return array(
					'success' => false,
					'message' => 'Literal relation object is required.',
				);
			}
		}

		$confidence = Intelligence_Wiki_Graph_Relation_Payload::confidence( $relation );
		$page_id    = Intelligence_Wiki_Graph_Relation_Payload::page_id( $relation );
		$provenance = Intelligence_Wiki_Graph_Relation_Payload::provenance( $relation, $page_id );
		$metadata   = (array) ( $provenance['metadata'] ?? array() );
		$key        = Intelligence_Wiki_Graph_Relation_Payload::key( $root, $subject_id, $predicate, $object_kind, $object_id, $object_label, $page_id );

		return array(
			'success'  => true,
			'relation' => array(
				'relation_key' => $key,
				'subject_id'   => $subject_id,
				'predicate'    => $predicate,
				'object_kind'  => $object_kind,
				'object_id'    => $object_id,
				'object_label' => $object_label,
				'confidence'   => $confidence,
				'provenance'   => $provenance,
				'metadata'     => $metadata,
				'page_id'      => $page_id,
			),
		);
	}

	/**
	 * Get an entity by canonical ID.
	 *
	 * @param string $root Root slug.
	 * @param string $canonical_id Canonical ID.
	 */
	private static function get_entity( string $root, string $canonical_id ): ?array {
		return Intelligence_Wiki_Graph_Reader::entity( $root, $canonical_id );
	}

	/**
	 * Resolve a candidate entity ID to the preferred stored canonical ID.
	 *
	 * This is intentionally conservative: it folds obvious root/type prefixes,
	 * separator variants, configured brand synonyms, and exact same-label/type
	 * matches. Existing duplicate rows are not deleted here.
	 *
	 * @param string     $root Root slug.
	 * @param string     $type Entity type.
	 * @param string     $canonical_id Incoming canonical ID.
	 * @param string     $label Incoming label.
	 * @param array<int,string> $aliases Incoming aliases.
	 */
	private static function resolve_entity_canonical_id_for_write( string $root, string $type, string $canonical_id, string $label, array $aliases = array() ): string {
		$candidates = Intelligence_Wiki_Graph_Entity_Candidates::canonical_ids( $root, $type, $canonical_id, $label, $aliases );
		foreach ( $candidates as $candidate ) {
			$existing = self::get_entity( $root, $candidate );
			if ( $existing && self::normalize_type( (string) ( $existing['type'] ?? '' ) ) === $type ) {
				return (string) $existing['canonical_id'];
			}
		}

		$label_match = self::get_entity_by_type_label_or_alias( $root, $type, $label, $aliases, Intelligence_Wiki_Graph_Entity_Candidates::prefer_scoped_id( $candidates, $root, $type ) );
		if ( $label_match ) {
			return (string) $label_match['canonical_id'];
		}

		return $candidates[0] ?? $canonical_id;
	}

	/**
	 * Resolve a relation endpoint through stored canonical IDs, labels, and aliases.
	 *
	 * @param string $root Root slug.
	 * @param string $endpoint Incoming endpoint.
	 */
	private static function resolve_relation_endpoint_for_write( string $root, string $endpoint ): string {
		$endpoint = self::normalize_id( $endpoint );
		if ( '' === $endpoint ) {
			return '';
		}
		if ( ! function_exists( 'get_option' ) ) {
			return $endpoint;
		}

		$entity = self::get_entity( $root, $endpoint );
		if ( $entity ) {
			return (string) $entity['canonical_id'];
		}
		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return $endpoint;
		}

		$matches = self::search_entities( $root, $endpoint, 5, false );
		foreach ( $matches as $match ) {
			if ( Intelligence_Wiki_Graph_Entity_Candidates::entity_is_exact_identifier_match( $match, $endpoint ) ) {
				return (string) $match['canonical_id'];
			}
		}

		return $endpoint;
	}

	/**
	 * Find an existing entity with the same type and exact normalized label/alias.
	 *
	 * @param string     $root Root slug.
	 * @param string     $type Entity type.
	 * @param string     $label Incoming label.
	 * @param array<int,string> $aliases Incoming aliases.
	 */
	private static function get_entity_by_type_label_or_alias( string $root, string $type, string $label, array $aliases = array(), bool $prefer_scoped = false ): ?array {
		$needles = Intelligence_Wiki_Graph_Entity_Candidates::label_key_set( array_merge( array( $label ), $aliases ) );

		if ( empty( $needles ) ) {
			return null;
		}

		global $wpdb;
		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'get_results' ) || ! method_exists( $wpdb, 'prepare' ) ) {
			return null;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.PreparedSQL -- Table name from $wpdb->prefix, not user input.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::entities_table() . ' WHERE root_slug = %s ORDER BY id ASC',
				$root
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL

		foreach ( (array) $rows as $row ) {
			$entity = Intelligence_Wiki_Graph_Row_Formatter::entity( $row );
			if ( self::normalize_type( (string) ( $entity['type'] ?? '' ) ) !== $type ) {
				continue;
			}
			if ( $prefer_scoped && ! Intelligence_Wiki_Graph_Entity_Candidates::is_root_type_scoped_id( (string) ( $entity['canonical_id'] ?? '' ), $root, $type ) ) {
				continue;
			}

			$haystack = array_merge( array( (string) ( $entity['label'] ?? '' ) ), (array) ( $entity['aliases'] ?? array() ) );
			foreach ( $haystack as $value ) {
				if ( isset( $needles[ Intelligence_Wiki_Graph_Normalizer::label_key( (string) $value ) ] ) ) {
					return $entity;
				}
			}
		}

		return null;
	}

	/**
	 * Get a relation by deterministic key.
	 *
	 * @param string $root Root slug.
	 * @param string $key Relation key.
	 */
	private static function get_relation_by_key( string $root, string $key ): ?array {
		return Intelligence_Wiki_Graph_Reader::relation_by_key( $root, $key );
	}

	/**
	 * Count all stored graph rows for one root.
	 *
	 * @param string $root Root slug.
	 * @return array{entities:int,relations:int}
	 */
	private static function root_graph_totals( string $root ): array {
		return Intelligence_Wiki_Graph_Reader::root_totals( $root );
	}

	/**
	 * Merge aliases case-insensitively while preserving first spelling.
	 *
	 * @param array $existing Existing aliases.
	 * @param array $incoming Incoming aliases.
	 * @param array $labels Labels to include as aliases.
	 * @return array
	 */
	private static function merge_aliases( array $existing, array $incoming, array $labels ): array {
		return Intelligence_Wiki_Graph_Normalizer::merge_aliases( $existing, $incoming, $labels );
	}

	/**
	 * Normalize entity type.
	 *
	 * @param string $type Candidate type.
	 */
	private static function normalize_type( string $type ): string {
		return Intelligence_Wiki_Graph_Normalizer::type( $type );
	}

	/**
	 * Normalize relation predicate.
	 *
	 * @param string $predicate Candidate predicate.
	 */
	private static function normalize_predicate( string $predicate ): string {
		return Intelligence_Wiki_Graph_Normalizer::predicate( $predicate );
	}

	/**
	 * Current DB timestamp.
	 */
	private static function now(): string {
		return Intelligence_Wiki_Graph_Normalizer::now();
	}

	/**
	 * Entities table name.
	 */
	private static function entities_table(): string {
		return Intelligence_Wiki_Graph_Tables::entities_table();
	}

	/**
	 * Relations table name.
	 */
	private static function relations_table(): string {
		return Intelligence_Wiki_Graph_Tables::relations_table();
	}
}
