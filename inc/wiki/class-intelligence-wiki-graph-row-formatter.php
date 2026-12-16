<?php
/**
 * Wiki graph DB row formatting helpers.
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
 * Formats raw graph table rows for ability/API output.
 */
class Intelligence_Wiki_Graph_Row_Formatter {

	/**
	 * Format entity DB row for ability output.
	 *
	 * @param array $row DB row.
	 */
	public static function entity( array $row ): array {
		$aliases = json_decode( (string) ( $row['aliases'] ?? '[]' ), true );
		if ( ! is_array( $aliases ) ) {
			$aliases = array();
		}

		$entity = array(
			'id'           => (int) ( $row['id'] ?? 0 ),
			'root'         => (string) ( $row['root_slug'] ?? '' ),
			'canonical_id' => (string) ( $row['canonical_id'] ?? '' ),
			'label'        => (string) ( $row['label'] ?? '' ),
			'type'         => (string) ( $row['type'] ?? '' ),
			'aliases'      => array_values( $aliases ),
			'page_id'      => (int) ( $row['page_id'] ?? 0 ),
		);

		$contributions = isset( $row['contributions'] ) ? json_decode( (string) $row['contributions'], true ) : null;
		// Per-page label/alias provenance; read policy strips it from projections.
		$entity['contributions'] = is_array( $contributions )
			? Intelligence_Wiki_Graph_Normalizer::contributions( $contributions )
			: Intelligence_Wiki_Graph_Normalizer::legacy_contributions( $entity['page_id'], $entity['label'], $entity['aliases'] );

		if ( $entity['page_id'] > 0 && function_exists( 'get_permalink' ) ) {
			$entity['page_url'] = get_permalink( $entity['page_id'] );
		}

		return $entity;
	}

	/**
	 * Format relation DB row for ability output.
	 *
	 * @param array $row DB row.
	 */
	public static function relation( array $row ): array {
		$provenance = json_decode( (string) ( $row['provenance'] ?? '{}' ), true );
		if ( ! is_array( $provenance ) ) {
			$provenance = array();
		}
		$metadata = (array) ( $provenance['metadata'] ?? array() );
		unset( $provenance['metadata'] );

		$relation = array(
			'id'           => (int) ( $row['id'] ?? 0 ),
			'root'         => (string) ( $row['root_slug'] ?? '' ),
			'relation_key' => (string) ( $row['relation_key'] ?? '' ),
			'subject_id'   => (string) ( $row['subject_id'] ?? '' ),
			'predicate'    => (string) ( $row['predicate'] ?? '' ),
			'object_kind'  => (string) ( $row['object_kind'] ?? '' ),
			'object_id'    => (string) ( $row['object_id'] ?? '' ),
			'object_label' => (string) ( $row['object_label'] ?? '' ),
			'confidence'   => (float) ( $row['confidence'] ?? 0 ),
			'provenance'   => $provenance,
			'metadata'     => $metadata,
			'page_id'      => (int) ( $row['page_id'] ?? 0 ),
			'created_at'   => (string) ( $row['created_at'] ?? '' ),
			'updated_at'   => (string) ( $row['updated_at'] ?? '' ),
		);

		if ( $relation['page_id'] > 0 && function_exists( 'get_permalink' ) ) {
			$relation['page_url'] = get_permalink( $relation['page_id'] );
		}

		return $relation;
	}
}
