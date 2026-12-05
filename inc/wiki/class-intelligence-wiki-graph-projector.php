<?php
/**
 * Pure wiki graph projection helpers.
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
 * Shapes stored graph facts for visual graph and cross-brain responses.
 */
class Intelligence_Wiki_Graph_Projector {

	/**
	 * Count graph degree from stored entity-object relations.
	 *
	 * @param array<int,array<string,mixed>> $relations Formatted relations.
	 * @return array<string,int>
	 */
	public static function relation_degrees( array $relations ): array {
		$degrees = array();
		foreach ( $relations as $relation ) {
			$subject = (string) ( $relation['subject_id'] ?? '' );
			if ( '' !== $subject ) {
				$degrees[ $subject ] = (int) ( $degrees[ $subject ] ?? 0 ) + 1;
			}

			if ( 'entity' !== (string) ( $relation['object_kind'] ?? '' ) ) {
				continue;
			}

			$object = (string) ( $relation['object_id'] ?? '' );
			if ( '' !== $object ) {
				$degrees[ $object ] = (int) ( $degrees[ $object ] ?? 0 ) + 1;
			}
		}

		return $degrees;
	}

	/**
	 * Compute a small read-side importance score for visual graph ordering.
	 *
	 * @param int $degree Entity graph degree.
	 * @param int $page_id Linked wiki page ID.
	 */
	public static function node_importance( int $degree, int $page_id ): float {
		return (float) $degree + ( $page_id > 0 ? 0.25 : 0.0 );
	}

	/**
	 * Compute a relation importance score for consumers that need ranking.
	 *
	 * @param array<string,mixed> $relation Formatted relation.
	 * @param array<string,int>   $degrees Entity degrees.
	 */
	public static function edge_importance( array $relation, array $degrees ): float {
		$subject = (string) ( $relation['subject_id'] ?? '' );
		$object  = (string) ( $relation['object_id'] ?? '' );
		$degree  = (int) ( $degrees[ $subject ] ?? 0 ) + (int) ( $degrees[ $object ] ?? 0 );
		return round( (float) ( $relation['confidence'] ?? 0 ) + ( $degree * 0.1 ), 4 );
	}

	/**
	 * Pick the best short evidence text from relation provenance.
	 *
	 * @param array<string,mixed> $provenance Relation provenance.
	 */
	public static function relation_evidence_snippet( array $provenance ): string {
		foreach ( array( 'evidence_snippet', 'quote', 'summary' ) as $key ) {
			$value = trim( (string) ( $provenance[ $key ] ?? '' ) );
			if ( '' !== $value ) {
				return function_exists( 'wp_strip_all_tags' ) ? wp_strip_all_tags( $value ) : $value;
			}
		}

		return '';
	}

	/**
	 * Build a collision-proof node ID for global graph responses.
	 */
	public static function global_node_id( string $root, string $local_id ): string {
		$root     = Intelligence_Wiki_Graph_Normalizer::root( $root );
		$local_id = Intelligence_Wiki_Graph_Normalizer::id( $local_id );

		return '' !== $root && '' !== $local_id ? $root . '::' . $local_id : '';
	}

	/**
	 * Derive a conservative cross-brain identity key for entity nodes.
	 */
	public static function cross_brain_identity_key( string $root, string $local_id, string $type ): string {
		$root     = Intelligence_Wiki_Graph_Normalizer::root( $root );
		$local_id = Intelligence_Wiki_Graph_Normalizer::id( $local_id );
		$type     = Intelligence_Wiki_Graph_Normalizer::type( $type );
		if ( '' === $root || '' === $local_id || 'literal' === $type ) {
			return '';
		}

		$root_prefix = $root . ':';
		if ( str_starts_with( $local_id, $root_prefix ) ) {
			$local_id = substr( $local_id, strlen( $root_prefix ) );
		}

		$type_prefix = $type . ':';
		if ( str_starts_with( $local_id, $type_prefix ) ) {
			$local_id = substr( $local_id, strlen( $type_prefix ) );
		}

		if ( '' === $local_id ) {
			return '';
		}

		return $type . ':' . $local_id;
	}
}
