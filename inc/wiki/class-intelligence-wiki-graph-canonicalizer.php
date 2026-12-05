<?php
/**
 * Root-scoped wiki graph entity canonicalization helpers.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalizes model-supplied graph IDs before strict schema validation.
 */
class Intelligence_Wiki_Graph_Canonicalizer {

	private const PENDING_ACTION_KIND = 'wiki_graph_entity_review';

	/**
	 * Canonicalize entity IDs and relation endpoints for one root.
	 *
	 * @param array  $payload Extraction payload.
	 * @param string $root Root slug.
	 * @param array  $graph_config Optional graph config.
	 * @return array<string,mixed>
	 */
	public static function canonicalize_extraction( array $payload, string $root, array $graph_config = array() ): array {
		$root   = Intelligence_Wiki_Graph_Store::normalize_root( $root );
		$review = array(
			'canonicalizations' => array(),
			'duplicates'        => array(),
			'conflicts'         => array(),
			'fuzzy_merges'      => array(),
			'pending_actions'   => array(),
		);

		if ( '' === $root || ! is_array( $payload['entities'] ?? null ) || ! is_array( $payload['relations'] ?? null ) ) {
			return array(
				'success' => true,
				'payload' => $payload,
				'review'  => self::compact_review( $review ),
			);
		}

		$entities      = array();
		$entity_ids    = array();
		$endpoint_map  = array();
		$label_matches = array();
		$type_aliases  = self::entity_type_aliases( $graph_config );

		foreach ( $payload['entities'] as $index => $entity ) {
			if ( ! is_array( $entity ) ) {
				continue;
			}

			$type  = self::canonical_entity_type( (string) ( $entity['type'] ?? '' ), $type_aliases );
			$label = trim( (string) ( $entity['label'] ?? '' ) );
			$raw   = (string) ( $entity['canonical_id'] ?? $entity['id'] ?? '' );
			if ( '' === $raw ) {
				$raw = $label;
			}

			$canonical = self::canonical_entity_id( $root, $type, $raw, $type_aliases, $graph_config );
			if ( ! $canonical['success'] ) {
				$review['conflicts'][] = array(
					'entity'  => $index,
					'id'      => $raw,
					'type'    => $type,
					'message' => (string) $canonical['message'],
				);
				continue;
			}

			$canonical_id = (string) $canonical['canonical_id'];
			$aliases      = self::merge_values(
				(array) ( $entity['aliases'] ?? array() ),
				array( $raw, $label )
			);

			foreach ( self::endpoint_aliases( $root, $type, $raw, $canonical_id, $aliases ) as $alias ) {
				$endpoint_map[ $alias ] = $canonical_id;
			}

			if ( isset( $entity_ids[ $canonical_id ] ) ) {
				$existing_index = $entity_ids[ $canonical_id ];
				$existing       = $entities[ $existing_index ];
				if ( self::canonical_entity_type( (string) $existing['type'], $type_aliases ) !== $type ) {
					$review['conflicts'][] = array(
						'entity'       => $index,
						'canonical_id' => $canonical_id,
						'message'      => 'Entity canonical ID is reused with conflicting types.',
					);
					continue;
				}

				$entities[ $existing_index ]['aliases']       = self::merge_values( (array) $existing['aliases'], $aliases );
				$entities[ $existing_index ]['source_labels'] = self::merge_values( (array) $existing['source_labels'], array( $label ) );
				$review['duplicates'][]                       = array(
					'entity'       => $index,
					'duplicate_of' => $existing_index,
					'canonical_id' => $canonical_id,
					'message'      => 'Exact canonical entity duplicate merged into the first occurrence.',
				);
				continue;
			}

			$entity['canonical_id']  = $canonical_id;
			$entity['type']          = $type;
			$entity['aliases']       = $aliases;
			$entity['source_labels'] = self::merge_values( (array) ( $entity['source_labels'] ?? array() ), array( $label ) );
			unset( $entity['id'] );

			$entity_ids[ $canonical_id ] = count( $entities );
			$entities[]                  = $entity;

			if ( Intelligence_Wiki_Graph_Store::normalize_id( $raw ) !== $canonical_id ) {
				$review['canonicalizations'][] = array(
					'entity'       => $index,
					'from'         => $raw,
					'to'           => $canonical_id,
					'canonical_id' => $canonical_id,
				);
				if ( ! empty( $canonical['message'] ) ) {
					$review['canonicalizations'][ count( $review['canonicalizations'] ) - 1 ]['message'] = (string) $canonical['message'];
				}
			}

			$label_key = self::fuzzy_key( $label );
			if ( '' !== $label_key ) {
				$fuzzy_bucket = $type . ':' . $label_key;
				if ( isset( $label_matches[ $fuzzy_bucket ] ) && $label_matches[ $fuzzy_bucket ] !== $canonical_id ) {
					$review['fuzzy_merges'][] = array(
						'entity'       => $index,
						'canonical_id' => $canonical_id,
						'candidate_id' => $label_matches[ $fuzzy_bucket ],
						'label'        => $label,
						'message'      => 'Entities share a normalized label but have different canonical IDs; review before merging.',
					);
				} else {
					$label_matches[ $fuzzy_bucket ] = $canonical_id;
				}
			}
		}

		$relations     = array();
		$relation_keys = array();
		$conflict_keys = array();
		foreach ( $payload['relations'] as $index => $relation ) {
			if ( ! is_array( $relation ) ) {
				$relations[] = $relation;
				continue;
			}

			$relation['subject'] = self::canonical_endpoint( (string) ( $relation['subject'] ?? $relation['subject_id'] ?? '' ), $endpoint_map );
			unset( $relation['subject_id'] );

			$object_kind = strtolower( (string) ( $relation['object_kind'] ?? 'entity' ) );
			if ( 'entity' === $object_kind ) {
				$relation['object'] = self::canonical_endpoint( (string) ( $relation['object'] ?? $relation['object_id'] ?? '' ), $endpoint_map );
				unset( $relation['object_id'] );
			}

			$predicate = self::normalize_predicate_key( (string) ( $relation['predicate'] ?? '' ) );
			$object    = 'entity' === $object_kind ? (string) ( $relation['object'] ?? '' ) : trim( (string) ( $relation['object'] ?? $relation['object_label'] ?? '' ) );
			$page_id   = max( 0, (int) ( $relation['page_id'] ?? 0 ) );
			$key       = implode( '|', array( (string) $relation['subject'], $predicate, $object_kind, $object, (string) $page_id ) );

			if ( isset( $relation_keys[ $key ] ) ) {
				$existing_index = $relation_keys[ $key ];
				if ( isset( $relations[ $existing_index ] ) && is_array( $relations[ $existing_index ] ) ) {
					$relations[ $existing_index ]['provenance'] = self::merge_provenance(
						(array) ( $relations[ $existing_index ]['provenance'] ?? array() ),
						(array) ( $relation['provenance'] ?? array() )
					);
				}
				$review['duplicates'][] = array(
					'relation'     => $index,
					'duplicate_of' => $existing_index,
					'message'      => 'Exact canonical relation duplicate ignored.',
				);
				continue;
			}

			$conflict_key = implode( '|', array( (string) $relation['subject'], $predicate, $object_kind, (string) $page_id ) );
			if ( isset( $conflict_keys[ $conflict_key ] ) && $conflict_keys[ $conflict_key ] !== $object ) {
				$review['conflicts'][] = array(
					'relation'       => $index,
					'conflicts_with' => $relation_keys[ implode( '|', array( (string) $relation['subject'], $predicate, $object_kind, $conflict_keys[ $conflict_key ], (string) $page_id ) ) ] ?? null,
					'subject'        => (string) $relation['subject'],
					'predicate'      => $predicate,
					'object'         => $object,
					'message'        => 'Same subject/predicate/source page points at different objects; review before writing.',
				);
			}

			$relation_keys[ $key ]          = count( $relations );
			$conflict_keys[ $conflict_key ] = $object;
			$relations[]                    = $relation;
		}

		$payload['entities']  = $entities;
		$payload['relations'] = $relations;

		if ( ! empty( $graph_config['stage_pending_actions'] ) ) {
			$review['pending_actions'] = self::stage_review_pending_actions( $root, $review );
		}

		return array(
			'success' => true,
			'payload' => $payload,
			'review'  => self::compact_review( $review ),
		);
	}

	/**
	 * Build the stable root:type:slug ID for one entity.
	 *
	 * @param string $root Root slug.
	 * @param string $type Entity type slug.
	 * @param string $raw Raw ID.
	 * @return array<string,mixed>
	 */
	private static function canonical_entity_id( string $root, string $type, string $raw, array $type_aliases = array(), array $graph_config = array() ): array {
		$raw_id = Intelligence_Wiki_Graph_Store::normalize_id( $raw );
		if ( '' === $raw_id || '' === $type ) {
			return array(
				'success' => false,
				'message' => 'Entity canonical ID and type are required.',
			);
		}

		$parts = explode( ':', $raw_id );
		$slug  = $raw_id;
		if ( count( $parts ) >= 3 ) {
			$raw_root = array_shift( $parts );
			$raw_type = self::canonical_entity_type( (string) array_shift( $parts ), $type_aliases );
			if ( $raw_root !== $root ) {
				return array(
					'success' => false,
					'message' => 'Entity ID uses a different graph root.',
				);
			}
			if ( $raw_type !== $type ) {
				return array(
					'success' => false,
					'message' => 'Entity ID type prefix conflicts with entity type.',
				);
			}
			$slug = implode( ':', $parts );
		} elseif ( 2 === count( $parts ) ) {
			if ( $parts[0] === $root ) {
				$slug = $parts[1];
			} elseif ( self::canonical_entity_type( (string) $parts[0], $type_aliases ) !== $type ) {
				return array(
					'success' => false,
					'message' => 'Entity ID type prefix conflicts with entity type.',
				);
			} else {
				$slug = $parts[1];
			}
		}

		$slug = trim( Intelligence_Wiki_Graph_Store::normalize_id( $slug ), ':' );
		if ( '' === $slug ) {
			return array(
				'success' => false,
				'message' => 'Entity ID slug is required.',
			);
		}

		$normalized_slug = self::normalize_redundant_slug_prefix( $slug, $type, $graph_config );
		$message         = '';
		if ( $normalized_slug !== $slug ) {
			$message = 'Entity ID slug had a redundant type prefix removed.';
			$slug    = $normalized_slug;
		}

		$result = array(
			'success'      => true,
			'canonical_id' => $root . ':' . $type . ':' . $slug,
		);
		if ( '' !== $message ) {
			$result['message'] = $message;
		}

		return $result;
	}

	/**
	 * Remove configured or safely inferred redundant type prefixes from slugs.
	 *
	 * Bundles may declare broader `redundant_id_prefixes` per entity type. Core
	 * only infers the conservative numeric case, e.g. ticket-31591 -> 31591.
	 *
	 * @param string $slug Entity slug segment.
	 * @param string $type Entity type slug.
	 * @param array  $graph_config Graph configuration.
	 */
	private static function normalize_redundant_slug_prefix( string $slug, string $type, array $graph_config ): string {
		$prefixes = self::redundant_slug_prefixes( $type, $graph_config );
		foreach ( $prefixes as $prefix => $configured ) {
			$quoted = preg_quote( $prefix, '/' );
			if ( preg_match( '/^' . $quoted . '[:-]([0-9]+)$/', $slug, $matches ) ) {
				return (string) $matches[1];
			}

			if ( $configured && preg_match( '/^' . $quoted . '[:-](.+)$/', $slug, $matches ) ) {
				return trim( (string) $matches[1], ':-' );
			}
		}

		return $slug;
	}

	/**
	 * Return redundant slug prefixes for an entity type.
	 *
	 * @param string $type Entity type slug.
	 * @param array  $graph_config Graph configuration.
	 * @return array<string,bool> Prefix => explicitly configured.
	 */
	private static function redundant_slug_prefixes( string $type, array $graph_config ): array {
		$prefixes = array();
		if ( '' !== $type ) {
			$prefixes[ $type ] = false;
		}

		$definition = (array) ( $graph_config['entity_types'][ $type ] ?? array() );
		foreach ( (array) ( $definition['redundant_id_prefixes'] ?? array() ) as $prefix ) {
			$prefix = Intelligence_Wiki_Graph_Store::normalize_id( (string) $prefix );
			if ( '' !== $prefix ) {
				$prefixes[ $prefix ] = true;
			}
		}

		return $prefixes;
	}

	/**
	 * Build endpoint aliases that can safely point to one canonical ID.
	 *
	 * @param string $root Root slug.
	 * @param string $type Type slug.
	 * @param string $raw Raw ID.
	 * @param string $canonical_id Canonical ID.
	 * @param array  $aliases Entity aliases.
	 * @return array<int,string>
	 */
	private static function endpoint_aliases( string $root, string $type, string $raw, string $canonical_id, array $aliases ): array {
		$out  = array( $canonical_id, $raw );
		$slug = substr( $canonical_id, strlen( $root . ':' . $type . ':' ) );
		$out  = array_merge( $out, array( $slug, $type . ':' . $slug, $root . ':' . $type . ':' . $slug ), $aliases );

		$mapped = array();
		foreach ( $out as $alias ) {
			$alias = Intelligence_Wiki_Graph_Store::normalize_id( (string) $alias );
			if ( '' !== $alias ) {
				$mapped[ $alias ] = $alias;
			}
		}

		return array_keys( $mapped );
	}

	/**
	 * Resolve a relation endpoint through the canonical entity alias map.
	 *
	 * @param string $endpoint Raw endpoint.
	 * @param array  $endpoint_map Alias to canonical ID map.
	 */
	private static function canonical_endpoint( string $endpoint, array $endpoint_map ): string {
		$normalized = Intelligence_Wiki_Graph_Store::normalize_id( $endpoint );
		return (string) ( $endpoint_map[ $normalized ] ?? $normalized );
	}

	/**
	 * Merge duplicate relation provenance without losing source URL fields.
	 *
	 * @param array $existing Existing provenance.
	 * @param array $incoming Incoming provenance.
	 */
	private static function merge_provenance( array $existing, array $incoming ): array {
		foreach ( $incoming as $key => $value ) {
			if ( '' === trim( (string) $value ) ) {
				continue;
			}
			if ( empty( $existing[ $key ] ) ) {
				$existing[ $key ] = $value;
			}
		}

		foreach (
			array(
				'url'          => 'source_url',
				'source_url'   => 'url',
				'title'        => 'source_title',
				'source_title' => 'title',
			) as $from => $to
		) {
			if ( empty( $existing[ $to ] ) && ! empty( $incoming[ $from ] ) ) {
				$existing[ $to ] = $incoming[ $from ];
			}
		}

		return $existing;
	}

	/**
	 * Stage review-only graph signals through Data Machine PendingActions when available.
	 *
	 * @param string $root Root slug.
	 * @param array  $review Review buckets.
	 * @return array<int,array>
	 */
	private static function stage_review_pending_actions( string $root, array $review ): array {
		$signals = array_merge( (array) ( $review['conflicts'] ?? array() ), (array) ( $review['fuzzy_merges'] ?? array() ) );
		if ( empty( $signals ) ) {
			return array();
		}

		if ( ! class_exists( '\DataMachine\Engine\AI\Actions\PendingActionHelper' ) || ! class_exists( '\DataMachine\Engine\AI\Actions\PendingActionStore' ) ) {
			return array(
				array(
					'success' => false,
					'message' => Intelligence_Runtime_Capabilities::data_machine_required_message( 'Wiki graph review staging' ),
				),
			);
		}

		$staged = array();
		foreach ( $signals as $signal ) {
			$summary   = 'Review wiki graph entity canonicalization signal for root ' . $root;
			$action_id = \DataMachine\Engine\AI\Actions\PendingActionStore::generate_id();
			$envelope  = \DataMachine\Engine\AI\Actions\PendingActionHelper::stage(
				array(
					'action_id'   => $action_id,
					'kind'        => self::PENDING_ACTION_KIND,
					'summary'     => $summary,
					'apply_input' => array(
						'root'   => $root,
						'signal' => $signal,
					),
					'context'     => array(
						'root' => $root,
					),
				)
			);

			$staged[] = array_merge( (array) $envelope, array( 'success' => ! empty( $envelope['staged'] ) ) );
		}

		return $staged;
	}

	/**
	 * Merge string values case-insensitively while preserving first spelling.
	 *
	 * @param array ...$groups Value groups.
	 * @return array<int,string>
	 */
	private static function merge_values( array ...$groups ): array {
		$out = array();
		foreach ( $groups as $group ) {
			foreach ( $group as $value ) {
				$value = trim( (string) $value );
				if ( '' === $value ) {
					continue;
				}
				$key = strtolower( $value );
				if ( ! isset( $out[ $key ] ) ) {
					$out[ $key ] = $value;
				}
			}
		}
		return array_values( $out );
	}

	/**
	 * Normalize entity type labels to graph ID segments.
	 *
	 * @param string $type Entity type.
	 */
	private static function normalize_type( string $type ): string {
		return Intelligence_Wiki_Graph_Store::normalize_id( $type );
	}

	/**
	 * Build configured entity type aliases keyed by normalized alias.
	 *
	 * @param array $graph_config Graph configuration.
	 * @return array<string,string>
	 */
	private static function entity_type_aliases( array $graph_config ): array {
		$out = array();
		foreach ( (array) ( $graph_config['entity_types'] ?? array() ) as $key => $definition ) {
			$type = is_string( $key ) ? self::normalize_type( $key ) : '';
			if ( '' === $type && is_string( $definition ) ) {
				$type = self::normalize_type( $definition );
			} elseif ( '' === $type && is_array( $definition ) ) {
				$type = self::normalize_type( (string) ( $definition['slug'] ?? $definition['id'] ?? '' ) );
			}

			if ( '' === $type ) {
				continue;
			}

			$out[ $type ] = $type;
			foreach ( (array) ( is_array( $definition ) ? ( $definition['aliases'] ?? array() ) : array() ) as $alias ) {
				$alias = self::normalize_type( (string) $alias );
				if ( '' !== $alias ) {
					$out[ $alias ] = $type;
				}
			}
		}

		return $out;
	}

	/**
	 * Normalize an entity type and apply configured aliases.
	 *
	 * @param string $type Entity type.
	 * @param array  $type_aliases Alias map.
	 */
	private static function canonical_entity_type( string $type, array $type_aliases ): string {
		$type = self::normalize_type( $type );
		return (string) ( $type_aliases[ $type ] ?? $type );
	}

	/**
	 * Normalize relation predicate for duplicate/conflict comparisons.
	 *
	 * @param string $predicate Predicate.
	 */
	private static function normalize_predicate_key( string $predicate ): string {
		$predicate = strtolower( trim( $predicate ) );
		$predicate = preg_replace( '/[^a-z0-9._:-]+/', '_', $predicate );
		return trim( (string) $predicate, '_' );
	}

	/**
	 * Build fuzzy comparison key.
	 *
	 * @param string $value Label or alias.
	 */
	private static function fuzzy_key( string $value ): string {
		return sanitize_title( trim( $value ) );
	}

	/**
	 * Drop empty review buckets.
	 *
	 * @param array $review Review buckets.
	 */
	public static function compact_review( array $review ): array {
		foreach ( $review as $key => $items ) {
			if ( empty( $items ) ) {
				unset( $review[ $key ] );
			}
		}

		return $review;
	}
}
