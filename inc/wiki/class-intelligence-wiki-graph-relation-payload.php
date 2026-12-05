<?php
/**
 * Pure wiki graph relation payload helpers.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Shapes normalized relation payload details after endpoint resolution.
 */
class Intelligence_Wiki_Graph_Relation_Payload {

	/**
	 * Normalize supported relation object kinds.
	 */
	public static function object_kind( array $relation ): string {
		return isset( $relation['object_kind'] ) ? strtolower( (string) $relation['object_kind'] ) : 'entity';
	}

	/**
	 * Normalize relation confidence into the stored range.
	 */
	public static function confidence( array $relation ): float {
		return max( 0, min( 1, (float) ( $relation['confidence'] ?? 1 ) ) );
	}

	/**
	 * Return the source page ID from supported relation fields.
	 */
	public static function page_id( array $relation ): int {
		return max( 0, (int) ( $relation['page_id'] ?? $relation['source_page_id'] ?? 0 ) );
	}

	/**
	 * Build the stable storage key for a normalized relation shape.
	 */
	public static function key( string $root, string $subject_id, string $predicate, string $object_kind, string $object_id, string $object_label, int $page_id ): string {
		return sha1( implode( '|', array( $root, $subject_id, $predicate, $object_kind, $object_id, $object_label, (string) $page_id ) ) );
	}

	/**
	 * Normalize relation provenance using the wiki source provenance model.
	 *
	 * @param array $relation Relation payload.
	 * @param int   $page_id Source page ID.
	 * @return array
	 */
	public static function provenance( array $relation, int $page_id ): array {
		$source = $relation['provenance'] ?? array();
		if ( ! is_array( $source ) ) {
			$source = array( 'source_id' => (string) $source );
		}

		if ( class_exists( 'Intelligence_Wiki_Provenance' ) ) {
			$out = Intelligence_Wiki_Provenance::normalize_source_record( $source );
		} else {
			$out = array_filter( array_map( 'trim', array_map( 'strval', $source ) ) );
		}

		$out['page_id'] = $page_id;

		$metadata = self::metadata( $relation );
		if ( ! empty( $metadata ) ) {
			$out['metadata'] = $metadata;
		}

		return array_filter( $out, static fn( $value ): bool => '' !== $value && 0 !== $value );
	}

	/**
	 * Normalize graph-view metadata that is not source provenance.
	 *
	 * This keeps decision/timeline facets with the relation without adding a new
	 * table column. Validation still owns the strict accepted shape.
	 *
	 * @param array $relation Relation payload.
	 */
	public static function metadata( array $relation ): array {
		$metadata = $relation['metadata'] ?? array();
		if ( ! is_array( $metadata ) ) {
			return array();
		}

		$out = array();
		foreach ( array( 'alignment', 'status', 'detail', 'occurred_at', 'resolved_at', 'domain', 'actor', 'role' ) as $key ) {
			$value = trim( (string) ( $metadata[ $key ] ?? '' ) );
			if ( '' !== $value ) {
				$out[ $key ] = function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $value ) : $value;
			}
		}

		if ( isset( $out['alignment'] ) && ! in_array( $out['alignment'], array( 'green', 'amber', 'red' ), true ) ) {
			unset( $out['alignment'] );
		}

		return $out;
	}
}
