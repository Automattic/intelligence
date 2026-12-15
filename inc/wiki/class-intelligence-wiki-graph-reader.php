<?php
/**
 * Focused wiki graph read helpers.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Intelligence_Wiki_Graph_Tables' ) ) {
	require_once __DIR__ . '/class-intelligence-wiki-graph-tables.php';
}

if ( ! class_exists( 'Intelligence_Wiki_Graph_Row_Formatter' ) ) {
	require_once __DIR__ . '/class-intelligence-wiki-graph-row-formatter.php';
}

/**
 * Reads simple graph rows and counts from storage.
 */
class Intelligence_Wiki_Graph_Reader {

	/**
	 * Get an entity by canonical ID.
	 *
	 * @param string $root Root slug.
	 * @param string $canonical_id Canonical ID.
	 */
	public static function entity( string $root, string $canonical_id ): ?array {
		Intelligence_Wiki_Graph_Tables::ensure_schema();

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.PreparedSQL -- Table name from $wpdb->prefix, not user input.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . Intelligence_Wiki_Graph_Tables::entities_table() . ' WHERE root_slug = %s AND canonical_id = %s LIMIT 1',
				$root,
				$canonical_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL

		return $row ? Intelligence_Wiki_Graph_Row_Formatter::entity( $row ) : null;
	}

	/**
	 * Get a relation by deterministic key.
	 *
	 * @param string $root Root slug.
	 * @param string $key Relation key.
	 */
	public static function relation_by_key( string $root, string $key ): ?array {
		Intelligence_Wiki_Graph_Tables::ensure_schema();

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.PreparedSQL -- Table name from $wpdb->prefix, not user input.
		$row = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT * FROM ' . Intelligence_Wiki_Graph_Tables::relations_table() . ' WHERE root_slug = %s AND relation_key = %s LIMIT 1',
				$root,
				$key
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL

		return $row ? Intelligence_Wiki_Graph_Row_Formatter::relation( $row ) : null;
	}

	/**
	 * Return the distinct source page IDs of relations touching an entity.
	 *
	 * @param string $root Root slug.
	 * @param string $canonical_id Entity canonical ID.
	 * @return array<int,int>
	 */
	public static function relation_page_ids_for_entity( string $root, string $canonical_id ): array {
		Intelligence_Wiki_Graph_Tables::ensure_schema();

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.PreparedSQL -- Table name from $wpdb->prefix, not user input.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT page_id FROM ' . Intelligence_Wiki_Graph_Tables::relations_table() . ' WHERE root_slug = %s AND (subject_id = %s OR object_id = %s)',
				$root,
				$canonical_id,
				$canonical_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL

		return array_values( array_unique( array_map( static fn( $row ): int => (int) ( $row['page_id'] ?? 0 ), (array) $rows ) ) );
	}

	/**
	 * Whether a relation key is already stored for a root.
	 */
	public static function relation_exists( string $root, string $key ): bool {
		global $wpdb;
		if ( ! is_object( $wpdb ) ) {
			return false;
		}

		return null !== self::relation_by_key( $root, $key );
	}

	/**
	 * Count all stored graph rows for one root.
	 *
	 * @param string $root Root slug.
	 * @return array{entities:int,relations:int}
	 */
	public static function root_totals( string $root ): array {
		Intelligence_Wiki_Graph_Tables::ensure_schema();

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.PreparedSQL -- Table names from $wpdb->prefix, not user input.
		$entities  = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ' . Intelligence_Wiki_Graph_Tables::entities_table() . ' WHERE root_slug = %s',
				$root
			)
		);
		$relations = (int) $wpdb->get_var(
			$wpdb->prepare(
				'SELECT COUNT(*) FROM ' . Intelligence_Wiki_Graph_Tables::relations_table() . ' WHERE root_slug = %s',
				$root
			)
		);
		// phpcs:enable WordPress.DB.PreparedSQL

		return array(
			'entities'  => $entities,
			'relations' => $relations,
		);
	}
}
