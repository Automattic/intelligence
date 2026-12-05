<?php
/**
 * Wiki graph quality diagnostics helpers.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Intelligence_Wiki_Graph_Normalizer' ) ) {
	require_once __DIR__ . '/class-intelligence-wiki-graph-normalizer.php';
}

/**
 * Builds ontology-neutral graph quality diagnostics from formatted rows.
 */
class Intelligence_Wiki_Graph_Quality {

	/**
	 * Return ontology-neutral graph quality warnings for stored entities.
	 *
	 * @param string           $root Root slug.
	 * @param array<int,array> $entities Formatted entity rows.
	 * @param int              $limit Maximum warnings.
	 * @return array<int,array<string,mixed>>
	 */
	public static function warnings( string $root, array $entities, int $limit ): array {
		$root         = Intelligence_Wiki_Graph_Normalizer::root( $root );
		$limit        = max( 0, $limit );
		$shape_groups = array();
		$warnings     = array();

		foreach ( $entities as $entity ) {
			$canonical_id = (string) ( $entity['canonical_id'] ?? '' );
			$type         = Intelligence_Wiki_Graph_Normalizer::type( (string) ( $entity['type'] ?? '' ) );
			$shape_id     = self::shape_id( $root, $type, $canonical_id );

			if ( '' !== $shape_id && $shape_id !== $canonical_id && count( $warnings ) < $limit ) {
				$warnings[] = array(
					'kind'         => 'suspicious_redundant_prefix',
					'canonical_id' => $canonical_id,
					'suggested_id' => $shape_id,
					'label'        => (string) ( $entity['label'] ?? '' ),
					'type'         => $type,
					'message'      => 'Entity ID appears to include a redundant type prefix in its slug.',
				);
			}

			if ( '' !== $shape_id ) {
				$shape_groups[ $shape_id ][] = array(
					'canonical_id' => $canonical_id,
					'label'        => (string) ( $entity['label'] ?? '' ),
					'type'         => $type,
				);
			}
		}

		foreach ( $shape_groups as $shape_id => $group_entities ) {
			$ids = array_values( array_unique( array_column( $group_entities, 'canonical_id' ) ) );
			if ( count( $ids ) < 2 || count( $warnings ) >= $limit ) {
				continue;
			}

			$warnings[] = array(
				'kind'         => 'duplicate_normalized_shape',
				'suggested_id' => $shape_id,
				'entity_ids'   => $ids,
				'entities'     => $group_entities,
				'message'      => 'Multiple entity IDs collapse to the same normalized shape; review before merging stored nodes.',
			);
		}

		return $warnings;
	}

	/**
	 * Return the conservative duplicate-shape ID used by quality warnings.
	 *
	 * @param string $root Root slug.
	 * @param string $type Entity type slug.
	 * @param string $canonical_id Stored canonical ID.
	 */
	public static function shape_id( string $root, string $type, string $canonical_id ): string {
		$root         = Intelligence_Wiki_Graph_Normalizer::root( $root );
		$type         = Intelligence_Wiki_Graph_Normalizer::type( $type );
		$canonical_id = Intelligence_Wiki_Graph_Normalizer::id( $canonical_id );
		$parts        = explode( ':', $canonical_id );
		if ( count( $parts ) < 3 || $parts[0] !== $root || $parts[1] !== $type ) {
			return $canonical_id;
		}

		$slug = implode( ':', array_slice( $parts, 2 ) );
		if ( '' !== $type && preg_match( '/^' . preg_quote( $type, '/' ) . '[:-]([0-9]+)$/', $slug, $matches ) ) {
			$slug = (string) $matches[1];
		}

		return $root . ':' . $type . ':' . $slug;
	}

	/**
	 * Whether provenance lacks any source identity fields.
	 *
	 * @param array<string,mixed> $provenance Relation provenance.
	 */
	public static function provenance_is_unverified( array $provenance ): bool {
		$provider  = trim( (string) ( $provenance['provider'] ?? '' ) );
		$source_id = trim( (string) ( $provenance['source_id'] ?? '' ) );
		$url       = trim( (string) ( $provenance['url'] ?? '' ) );

		return '' === $provider && '' === $source_id && '' === $url;
	}
}
