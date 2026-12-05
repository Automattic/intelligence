<?php
/**
 * Strict wiki graph extraction schema and validator.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Validates graph extraction payloads before storage writes.
 */
class Intelligence_Wiki_Graph_Schema {

	/**
	 * JSON-schema-like contract used in graph extraction prompts.
	 *
	 * Relation provenance follows Intelligence_Wiki_Provenance source records.
	 *
	 * @return array
	 */
	public static function schema(): array {
		return array(
			'type'                 => 'object',
			'required'             => array( 'root', 'entities', 'relations' ),
			'additionalProperties' => false,
			'properties'           => array(
				'root'      => array( 'type' => 'string' ),
				'entities'  => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'required'             => array( 'canonical_id', 'label', 'type' ),
						'additionalProperties' => false,
						'properties'           => array(
							'canonical_id'  => array( 'type' => 'string' ),
							'label'         => array( 'type' => 'string' ),
							'type'          => array( 'type' => 'string' ),
							'aliases'       => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
							'source_labels' => array(
								'type'  => 'array',
								'items' => array( 'type' => 'string' ),
							),
							'page_id'       => array( 'type' => 'integer' ),
						),
					),
				),
				'relations' => array(
					'type'  => 'array',
					'items' => array(
						'type'                 => 'object',
						'required'             => array( 'subject', 'predicate', 'object', 'object_kind', 'confidence', 'provenance' ),
						'additionalProperties' => false,
						'properties'           => array(
							'subject'     => array( 'type' => 'string' ),
							'predicate'   => array( 'type' => 'string' ),
							'object'      => array( 'type' => 'string' ),
							'object_kind' => array(
								'type' => 'string',
								'enum' => array( 'entity', 'literal' ),
							),
							'confidence'  => array(
								'type'    => 'number',
								'minimum' => 0,
								'maximum' => 1,
							),
							'page_id'     => array( 'type' => 'integer' ),
							'metadata'    => array(
								'type'                 => 'object',
								'additionalProperties' => false,
								'properties'           => array(
									'alignment'   => array(
										'type' => 'string',
										'enum' => array( 'green', 'amber', 'red' ),
									),
									'status'      => array( 'type' => 'string' ),
									'detail'      => array( 'type' => 'string' ),
									'occurred_at' => array( 'type' => 'string' ),
									'resolved_at' => array( 'type' => 'string' ),
									'domain'      => array( 'type' => 'string' ),
									'actor'       => array( 'type' => 'string' ),
									'role'        => array( 'type' => 'string' ),
								),
							),
							'provenance'  => array(
								'type'                 => 'object',
								'additionalProperties' => false,
								'properties'           => array(
									'provider'         => array( 'type' => 'string' ),
									'source_provider'  => array( 'type' => 'string' ),
									'source_id'        => array( 'type' => 'string' ),
									'id'               => array( 'type' => 'string' ),
									'url'              => array( 'type' => 'string' ),
									'source_url'       => array( 'type' => 'string' ),
									'title'            => array( 'type' => 'string' ),
									'source_title'     => array( 'type' => 'string' ),
									'summary'          => array( 'type' => 'string' ),
									'quote'            => array( 'type' => 'string' ),
									'evidence'         => array( 'type' => 'string' ),
									'evidence_snippet' => array( 'type' => 'string' ),
									'section'          => array( 'type' => 'string' ),
									'fetched_at'       => array( 'type' => 'string' ),
									'last_verified_at' => array( 'type' => 'string' ),
									'confidence'       => array( 'type' => 'number' ),
									'status'           => array( 'type' => 'string' ),
								),
							),
						),
					),
				),
			),
		);
	}

	/**
	 * Validate and normalize an extraction payload.
	 *
	 * @param array  $payload Extraction payload.
	 * @param string $root Expected root slug.
	 * @param array  $graph_config Optional normalized brain graph config.
	 * @return array
	 */
	public static function validate_extraction( array $payload, string $root, array $graph_config = array() ): array {
		if ( ! class_exists( 'Intelligence_Wiki_Graph_Canonicalizer' ) ) {
			require_once __DIR__ . '/class-intelligence-wiki-graph-canonicalizer.php';
		}

		$root = Intelligence_Wiki_Graph_Store::normalize_root( $root );
		if ( '' === $root ) {
			return array(
				'success' => false,
				'message' => 'Known wiki root is required.',
			);
		}

		$payload_root = Intelligence_Wiki_Graph_Store::normalize_root( (string) ( $payload['root'] ?? '' ) );
		if ( $payload_root !== $root ) {
			return array(
				'success' => false,
				'message' => 'Extraction root must match the write root.',
			);
		}

		$unknown = array_diff( array_keys( $payload ), array( 'root', 'entities', 'relations' ) );
		if ( ! empty( $unknown ) ) {
			return array(
				'success' => false,
				'message' => 'Extraction payload contains unknown top-level fields: ' . implode( ', ', $unknown ),
			);
		}

		if ( ! is_array( $payload['entities'] ?? null ) || ! is_array( $payload['relations'] ?? null ) ) {
			return array(
				'success' => false,
				'message' => 'Extraction payload requires entities and relations arrays.',
			);
		}

		$canonicalized = Intelligence_Wiki_Graph_Canonicalizer::canonicalize_extraction( $payload, $root, $graph_config );
		if ( empty( $canonicalized['success'] ) ) {
			return $canonicalized;
		}
		$payload = (array) ( $canonicalized['payload'] ?? $payload );

		$entities             = array();
		$ids                  = array();
		$entity_types_by_id   = array();
		$review               = array_merge(
			array(
				'warnings'          => array(),
				'rejections'        => array(),
				'ontology_gaps'     => array(),
				'evidence_snippets' => array(),
			),
			(array) ( $canonicalized['review'] ?? array() )
		);
		$allowed_entity_types = array_keys( (array) ( $graph_config['entity_types'] ?? array() ) );
		foreach ( $payload['entities'] as $index => $entity ) {
			if ( ! is_array( $entity ) ) {
				return array(
					'success' => false,
					'message' => "Entity {$index} must be an object.",
				);
			}

			$unknown = array_diff( array_keys( $entity ), array( 'canonical_id', 'id', 'label', 'type', 'aliases', 'source_labels', 'page_id' ) );
			if ( ! empty( $unknown ) ) {
				return array(
					'success' => false,
					'message' => "Entity {$index} contains unknown fields: " . implode( ', ', $unknown ),
				);
			}

			$canonical_id = Intelligence_Wiki_Graph_Store::normalize_id( (string) ( $entity['canonical_id'] ?? $entity['id'] ?? '' ) );
			$label        = trim( (string) ( $entity['label'] ?? '' ) );
			$type         = trim( (string) ( $entity['type'] ?? '' ) );
			if ( '' === $canonical_id || '' === $label || '' === $type ) {
				return array(
					'success' => false,
					'message' => "Entity {$index} requires canonical_id, label, and type.",
				);
			}

			if ( ! empty( $allowed_entity_types ) && ! in_array( sanitize_title( $type ), $allowed_entity_types, true ) ) {
				$review['ontology_gaps'][] = array(
					'entity'  => $index,
					'type'    => $type,
					'message' => 'Entity type is not configured for this brain root.',
				);
				return array(
					'success' => false,
					'message' => "Entity {$index} type is not allowed by graph config: " . $type,
					'review'  => Intelligence_Wiki_Graph_Canonicalizer::compact_review( $review ),
				);
			}

			$aliases = $entity['aliases'] ?? array();
			if ( ! is_array( $aliases ) ) {
				return array(
					'success' => false,
					'message' => "Entity {$index} aliases must be an array.",
				);
			}

			$entities[] = array(
				'canonical_id'  => $canonical_id,
				'label'         => $label,
				'type'          => $type,
				'aliases'       => array_values( array_map( 'strval', $aliases ) ),
				'source_labels' => array_values( array_map( 'strval', (array) ( $entity['source_labels'] ?? array() ) ) ),
				'page_id'       => max( 0, (int) ( $entity['page_id'] ?? 0 ) ),
			);

			$ids[ $canonical_id ]                = true;
			$entity_types_by_id[ $canonical_id ] = sanitize_title( $type );
		}

		$relations          = array();
		$allowed_predicates = array_keys( (array) ( $graph_config['relation_predicates'] ?? array() ) );
		$confidence_floor   = is_numeric( $graph_config['confidence_floor'] ?? null ) ? (float) $graph_config['confidence_floor'] : null;
		$write_policy       = (array) ( $graph_config['write_policy'] ?? array() );
		$requires_source    = array_key_exists( 'requires_provenance', $write_policy ) ? (bool) $write_policy['requires_provenance'] : false;
		$allowed_providers  = array_values( array_filter( array_map( 'strval', (array) ( $write_policy['allowed_providers'] ?? array() ) ) ) );
		foreach ( $payload['relations'] as $index => $relation ) {
			$validated = self::validate_relation_candidate( $relation, $index, $ids );
			if ( ! $validated['success'] ) {
				return $validated;
			}

			$predicate_slug = sanitize_title( str_replace( '_', '-', (string) $validated['relation']['predicate'] ) );
			if ( ! empty( $allowed_predicates ) && ! in_array( $predicate_slug, $allowed_predicates, true ) ) {
				$review['ontology_gaps'][] = array(
					'relation'  => $index,
					'predicate' => $validated['relation']['predicate'],
					'message'   => 'Relation predicate is not configured for this brain root.',
				);
				return array(
					'success' => false,
					'message' => "Relation {$index} predicate is not allowed by graph config: " . $validated['relation']['predicate'],
					'review'  => Intelligence_Wiki_Graph_Canonicalizer::compact_review( $review ),
				);
			}

			if ( null !== $confidence_floor && (float) $validated['relation']['confidence'] < $confidence_floor ) {
				return array(
					'success' => false,
					'message' => "Relation {$index} confidence is below graph config floor.",
				);
			}

			$provenance = (array) ( $validated['relation']['provenance'] ?? array() );
			if ( $requires_source && empty( $provenance ) ) {
				return array(
					'success' => false,
					'message' => "Relation {$index} provenance is required by graph config.",
				);
			}

			$provider = sanitize_title( (string) ( $provenance['provider'] ?? $provenance['source_provider'] ?? '' ) );
			if ( ! empty( $allowed_providers ) && ( '' === $provider || ! in_array( $provider, $allowed_providers, true ) ) ) {
				return array(
					'success' => false,
					'message' => "Relation {$index} provenance provider is not allowed by graph config.",
				);
			}

			$relation_review = self::review_relation_candidate( $validated['relation'], $index, $graph_config, $entity_types_by_id );
			foreach ( array( 'warnings', 'rejections', 'evidence_snippets' ) as $key ) {
				foreach ( (array) ( $relation_review[ $key ] ?? array() ) as $item ) {
					$review[ $key ][] = $item;
				}
			}

			$relations[] = $validated['relation'];
		}

		if ( ! empty( $review['rejections'] ) || ! empty( $review['conflicts'] ) ) {
			return array(
				'success'   => false,
				'root'      => $root,
				'entities'  => $entities,
				'relations' => $relations,
				'message'   => ! empty( $review['conflicts'] ) ? 'One or more graph entities or relations conflict and require review before they can be accepted.' : 'One or more relations require review before they can be accepted.',
				'review'    => Intelligence_Wiki_Graph_Canonicalizer::compact_review( $review ),
			);
		}

		return array(
			'success'   => true,
			'root'      => $root,
			'entities'  => $entities,
			'relations' => $relations,
			'review'    => Intelligence_Wiki_Graph_Canonicalizer::compact_review( $review ),
		);
	}

	/**
	 * Validate one relation candidate.
	 *
	 * @param mixed $relation Candidate relation.
	 * @param int   $index Candidate index.
	 * @param array $entity_ids Entity IDs present in the same payload.
	 * @return array
	 */
	private static function validate_relation_candidate( $relation, int $index, array $entity_ids ): array {
		if ( ! is_array( $relation ) ) {
			return array(
				'success' => false,
				'message' => "Relation {$index} must be an object.",
			);
		}

		$allowed = array( 'subject', 'subject_id', 'predicate', 'object', 'object_id', 'object_label', 'object_kind', 'confidence', 'provenance', 'metadata', 'page_id' );
		$unknown = array_diff( array_keys( $relation ), $allowed );
		if ( ! empty( $unknown ) ) {
			return array(
				'success' => false,
				'message' => "Relation {$index} contains unknown fields: " . implode( ', ', $unknown ),
			);
		}

		$subject = Intelligence_Wiki_Graph_Store::normalize_id( (string) ( $relation['subject'] ?? $relation['subject_id'] ?? '' ) );
		if ( '' === $subject || ! isset( $entity_ids[ $subject ] ) ) {
			return array(
				'success' => false,
				'message' => "Relation {$index} subject must reference an entity in the payload.",
			);
		}

		$predicate = trim( (string) ( $relation['predicate'] ?? '' ) );
		if ( '' === $predicate ) {
			return array(
				'success' => false,
				'message' => "Relation {$index} predicate is required.",
			);
		}

		$object_kind = strtolower( (string) ( $relation['object_kind'] ?? 'entity' ) );
		if ( ! in_array( $object_kind, array( 'entity', 'literal' ), true ) ) {
			return array(
				'success' => false,
				'message' => "Relation {$index} object_kind must be entity or literal.",
			);
		}

		$object = $relation['object'] ?? $relation['object_id'] ?? $relation['object_label'] ?? '';
		if ( 'entity' === $object_kind ) {
			$object_id = Intelligence_Wiki_Graph_Store::normalize_id( (string) $object );
			if ( '' === $object_id || ! isset( $entity_ids[ $object_id ] ) ) {
				return array(
					'success' => false,
					'message' => "Relation {$index} entity object must reference an entity in the payload.",
				);
			}
		} elseif ( '' === trim( (string) $object ) ) {
			return array(
				'success' => false,
				'message' => "Relation {$index} literal object is required.",
			);
		}

		$confidence = $relation['confidence'] ?? 1;
		if ( ! is_numeric( $confidence ) || $confidence < 0 || $confidence > 1 ) {
			return array(
				'success' => false,
				'message' => "Relation {$index} confidence must be between 0 and 1.",
			);
		}

		$provenance = $relation['provenance'] ?? array();
		if ( ! is_array( $provenance ) ) {
			return array(
				'success' => false,
				'message' => "Relation {$index} provenance must be an object.",
			);
		}

		$unknown_provenance = array_diff( array_keys( $provenance ), array( 'provider', 'source_provider', 'source_id', 'id', 'url', 'source_url', 'title', 'source_title', 'summary', 'quote', 'evidence', 'evidence_snippet', 'section', 'fetched_at', 'last_verified_at', 'confidence', 'status' ) );
		if ( ! empty( $unknown_provenance ) ) {
			return array(
				'success' => false,
				'message' => "Relation {$index} provenance contains unknown fields: " . implode( ', ', $unknown_provenance ),
			);
		}

		$metadata = self::normalize_relation_metadata( $relation['metadata'] ?? array(), $index );
		if ( ! $metadata['success'] ) {
			return $metadata;
		}

		if ( 'entity' === $object_kind ) {
			$object = $object_id;
		}

		return array(
			'success'  => true,
			'relation' => array(
				'subject'     => $subject,
				'predicate'   => $predicate,
				'object'      => (string) $object,
				'object_kind' => $object_kind,
				'confidence'  => (float) $confidence,
				'provenance'  => $provenance,
				'metadata'    => $metadata['metadata'],
				'page_id'     => max( 0, (int) ( $relation['page_id'] ?? 0 ) ),
			),
		);
	}

	/**
	 * Normalize optional relation metadata used by decision/timeline graph views.
	 *
	 * @param mixed $metadata Candidate metadata.
	 * @param int   $index Relation index.
	 * @return array{success:true,metadata:array}|array{success:false,message:string}
	 */
	private static function normalize_relation_metadata( $metadata, int $index ): array {
		if ( empty( $metadata ) ) {
			return array(
				'success'  => true,
				'metadata' => array(),
			);
		}

		if ( ! is_array( $metadata ) ) {
			return array(
				'success' => false,
				'message' => "Relation {$index} metadata must be an object.",
			);
		}

		$allowed = array( 'alignment', 'status', 'detail', 'occurred_at', 'resolved_at', 'domain', 'actor', 'role' );
		$unknown = array_diff( array_keys( $metadata ), $allowed );
		if ( ! empty( $unknown ) ) {
			return array(
				'success' => false,
				'message' => "Relation {$index} metadata contains unknown fields: " . implode( ', ', $unknown ),
			);
		}

		$out = array();
		foreach ( $allowed as $key ) {
			$value = trim( (string) ( $metadata[ $key ] ?? '' ) );
			if ( '' !== $value ) {
				$out[ $key ] = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $value ) : $value;
			}
		}

		if ( isset( $out['alignment'] ) && ! in_array( $out['alignment'], array( 'green', 'amber', 'red' ), true ) ) {
			return array(
				'success' => false,
				'message' => "Relation {$index} metadata alignment must be green, amber, or red.",
			);
		}

		return array(
			'success'  => true,
			'metadata' => $out,
		);
	}

	/**
	 * Build review signals for one relation candidate.
	 *
	 * @param array $relation Normalized relation.
	 * @param int   $index Candidate index.
	 * @param array $graph_config Normalized graph config.
	 * @param array $entity_types_by_id Entity types keyed by normalized entity ID.
	 * @return array<string,array>
	 */
	private static function review_relation_candidate( array $relation, int $index, array $graph_config, array $entity_types_by_id ): array {
		$review = array(
			'warnings'          => array(),
			'rejections'        => array(),
			'evidence_snippets' => array(),
		);

		$provenance = (array) ( $relation['provenance'] ?? array() );
		$snippet    = self::evidence_snippet( $provenance );
		if ( '' !== $snippet ) {
			$review['evidence_snippets'][] = array(
				'relation' => $index,
				'snippet'  => $snippet,
			);
		} else {
			$review['warnings'][] = array(
				'relation' => $index,
				'message'  => 'Relation is missing a concise evidence quote or snippet in provenance.',
			);
		}

		$predicate        = sanitize_title( str_replace( '_', '-', (string) ( $relation['predicate'] ?? '' ) ) );
		$predicate_config = (array) ( $graph_config['relation_predicates'][ $predicate ] ?? array() );
		$subject_type     = (string) ( $entity_types_by_id[ (string) ( $relation['subject'] ?? '' ) ] ?? '' );
		$object_type      = 'entity' === (string) ( $relation['object_kind'] ?? '' ) ? (string) ( $entity_types_by_id[ (string) ( $relation['object'] ?? '' ) ] ?? '' ) : '';

		$allowed_subject_types = array_values( array_filter( array_map( 'strval', (array) ( $predicate_config['allowed_subject_types'] ?? array() ) ) ) );
		if ( ! empty( $allowed_subject_types ) && ! in_array( $subject_type, $allowed_subject_types, true ) ) {
			$review['rejections'][] = array(
				'relation'  => $index,
				'predicate' => $predicate,
				'message'   => 'Predicate subject type is not allowed by this brain root predicate policy.',
			);
		}

		$allowed_object_types = array_values( array_filter( array_map( 'strval', (array) ( $predicate_config['allowed_object_types'] ?? array() ) ) ) );
		if ( 'entity' === (string) ( $relation['object_kind'] ?? '' ) && ! empty( $allowed_object_types ) && ! in_array( $object_type, $allowed_object_types, true ) ) {
			$review['rejections'][] = array(
				'relation'  => $index,
				'predicate' => $predicate,
				'message'   => 'Predicate object type is not allowed by this brain root predicate policy.',
			);
		}

		$evidence = strtolower( trim( implode( ' ', array_filter( array( $snippet, (string) ( $provenance['status'] ?? '' ) ) ) ) ) );
		foreach ( (array) ( $predicate_config['evidence_rules'] ?? array() ) as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}

			$match_any        = (array) ( $rule['match_any'] ?? array() );
			$unless_match_any = (array) ( $rule['unless_match_any'] ?? array() );
			$matches          = empty( $match_any ) || self::evidence_matches_any( $evidence, $match_any );
			$exempt           = ! empty( $unless_match_any ) && self::evidence_matches_any( $evidence, $unless_match_any );
			if ( ! $matches || $exempt ) {
				continue;
			}

			$bucket              = 'reject' === (string) ( $rule['effect'] ?? 'warn' ) ? 'rejections' : 'warnings';
			$review[ $bucket ][] = array(
				'relation'  => $index,
				'predicate' => $predicate,
				'message'   => trim( (string) ( $rule['message'] ?? 'Predicate evidence requires review.' ) ),
			);
		}

		return $review;
	}

	/**
	 * Check whether evidence text matches any bundle-declared regular expression.
	 *
	 * @param string $evidence Evidence text.
	 * @param array  $patterns Regular expression patterns without delimiters.
	 * @return bool
	 */
	private static function evidence_matches_any( string $evidence, array $patterns ): bool {
		foreach ( $patterns as $pattern ) {
			$pattern = (string) $pattern;
			if ( '' !== $pattern && preg_match( '/' . str_replace( '/', '\\/', $pattern ) . '/i', $evidence ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Extract a concise provenance quote/snippet for reviewer output.
	 *
	 * @param array $provenance Relation provenance.
	 * @return string
	 */
	private static function evidence_snippet( array $provenance ): string {
		foreach ( array( 'quote', 'evidence_snippet', 'evidence', 'summary', 'section', 'title' ) as $field ) {
			$value = trim( wp_strip_all_tags( (string) ( $provenance[ $field ] ?? '' ) ) );
			if ( '' !== $value ) {
				$normalized = preg_replace( '/\s+/', ' ', $value );
				return mb_substr( is_string( $normalized ) ? $normalized : $value, 0, 280 );
			}
		}

		return '';
	}
}
