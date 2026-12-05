<?php
/**
 * Pure wiki graph entity canonical candidate helpers.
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
 * Builds and compares entity identifiers for write-time canonicalization.
 */
class Intelligence_Wiki_Graph_Entity_Candidates {

	/**
	 * Build canonical ID candidates ordered from most preferred to least.
	 *
	 * @param string            $root Root slug.
	 * @param string            $type Entity type.
	 * @param string            $canonical_id Incoming canonical ID.
	 * @param string            $label Incoming label.
	 * @param array<int,string> $aliases Incoming aliases.
	 * @return array<int,string>
	 */
	public static function canonical_ids( string $root, string $type, string $canonical_id, string $label, array $aliases = array() ): array {
		$root = Intelligence_Wiki_Graph_Normalizer::root( $root );
		$type = Intelligence_Wiki_Graph_Normalizer::type( $type );
		$ids  = array( $canonical_id );
		foreach ( array_merge( array( $label ), $aliases ) as $value ) {
			$value = Intelligence_Wiki_Graph_Normalizer::id( (string) $value );
			if ( '' !== $value ) {
				$ids[] = $value;
			}
		}

		$out = array();
		foreach ( $ids as $id ) {
			foreach ( self::slugs_for_id( $root, $type, (string) $id ) as $slug ) {
				$slug = Intelligence_Wiki_Graph_Normalizer::canonicalize_entity_slug( $slug );
				if ( '' === $slug ) {
					continue;
				}

				$out[] = self::is_root_type_scoped_id( (string) $id, $root, $type ) ? $root . ':' . $type . ':' . $slug : $slug;
				$out[] = $root . ':' . $type . ':' . $slug;
			}
		}

		return array_values( array_unique( array_filter( $out ) ) );
	}

	/**
	 * Return possible slug segments after stripping redundant root/type prefixes.
	 *
	 * @param string $root Root slug.
	 * @param string $type Entity type.
	 * @param string $id Normalized ID.
	 * @return array<int,string>
	 */
	public static function slugs_for_id( string $root, string $type, string $id ): array {
		$root  = Intelligence_Wiki_Graph_Normalizer::root( $root );
		$type  = Intelligence_Wiki_Graph_Normalizer::type( $type );
		$id    = Intelligence_Wiki_Graph_Normalizer::id( $id );
		$parts = explode( ':', $id );
		$slugs = array();

		if ( count( $parts ) >= 3 && $parts[0] === $root && Intelligence_Wiki_Graph_Normalizer::type( (string) $parts[1] ) === $type ) {
			$slugs[] = implode( ':', array_slice( $parts, 2 ) );
		} elseif ( 2 === count( $parts ) ) {
			if ( $parts[0] === $root || Intelligence_Wiki_Graph_Normalizer::type( (string) $parts[0] ) === $type ) {
				$slugs[] = (string) $parts[1];
			}
		}
		if ( empty( $slugs ) ) {
			$slugs[] = $id;
		}

		$expanded = array();
		foreach ( $slugs as $slug ) {
			$expanded[] = $slug;
			if ( str_starts_with( $slug, $type . '-' ) ) {
				$expanded[] = substr( $slug, strlen( $type ) + 1 );
			}
		}

		return $expanded;
	}

	/**
	 * Whether an ID is already root:type scoped.
	 */
	public static function is_root_type_scoped_id( string $id, string $root, string $type ): bool {
		$root  = Intelligence_Wiki_Graph_Normalizer::root( $root );
		$type  = Intelligence_Wiki_Graph_Normalizer::type( $type );
		$parts = explode( ':', Intelligence_Wiki_Graph_Normalizer::id( $id ) );
		return count( $parts ) >= 3 && $parts[0] === $root && Intelligence_Wiki_Graph_Normalizer::type( (string) $parts[1] ) === $type;
	}

	/**
	 * Whether candidate IDs are primarily root:type scoped.
	 *
	 * @param array<int,string> $candidates Candidate canonical IDs.
	 */
	public static function prefer_scoped_id( array $candidates, string $root, string $type ): bool {
		foreach ( $candidates as $candidate ) {
			if ( self::is_root_type_scoped_id( (string) $candidate, $root, $type ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Build normalized label/alias keys for exact write-time merge checks.
	 *
	 * @param array<int,string> $values Label or alias values.
	 * @return array<string,bool>
	 */
	public static function label_key_set( array $values ): array {
		$keys = array();
		foreach ( $values as $value ) {
			$key = Intelligence_Wiki_Graph_Normalizer::label_key( (string) $value );
			if ( '' !== $key ) {
				$keys[ $key ] = true;
			}
		}

		return $keys;
	}

	/**
	 * Whether an entity exactly matches an endpoint by ID, label, or alias.
	 */
	public static function entity_is_exact_identifier_match( array $entity, string $identifier ): bool {
		$needle = Intelligence_Wiki_Graph_Normalizer::label_key( $identifier );
		foreach ( array_merge( array( (string) ( $entity['canonical_id'] ?? '' ), (string) ( $entity['label'] ?? '' ) ), (array) ( $entity['aliases'] ?? array() ) ) as $value ) {
			if ( Intelligence_Wiki_Graph_Normalizer::label_key( (string) $value ) === $needle ) {
				return true;
			}
		}

		return false;
	}
}
