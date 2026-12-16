<?php
/**
 * Wiki graph table names and schema installation.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Owns graph table metadata and dbDelta schema setup.
 */
class Intelligence_Wiki_Graph_Tables {

	private const SCHEMA_VERSION = '2';
	private const OPTION_KEY     = 'intelligence_wiki_graph_schema_version';
	private const ENTITY_TABLE   = 'intelligence_wiki_graph_entities';
	private const REL_TABLE      = 'intelligence_wiki_graph_relations';

	/**
	 * Ensure both graph tables exist.
	 */
	public static function ensure_schema(): void {
		$installed = (string) get_option( self::OPTION_KEY, '' );
		if ( self::SCHEMA_VERSION === $installed ) {
			return;
		}

		global $wpdb;

		$charset_collate = is_object( $wpdb ) && method_exists( $wpdb, 'get_charset_collate' ) ? $wpdb->get_charset_collate() : '';
		$entities        = self::entities_table();
		$relations       = self::relations_table();

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		dbDelta(
			"CREATE TABLE {$entities} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				root_slug varchar(191) NOT NULL,
				canonical_id varchar(191) NOT NULL,
				label text NOT NULL,
				type varchar(100) NOT NULL DEFAULT 'concept',
				aliases longtext NULL,
				contributions longtext NULL,
				page_id bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY root_entity (root_slug, canonical_id),
				KEY root_type (root_slug, type),
				KEY page_id (page_id)
			) {$charset_collate};"
		);

		dbDelta(
			"CREATE TABLE {$relations} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				root_slug varchar(191) NOT NULL,
				relation_key char(40) NOT NULL,
				subject_id varchar(191) NOT NULL,
				predicate varchar(191) NOT NULL,
				object_kind varchar(20) NOT NULL DEFAULT 'entity',
				object_id varchar(191) NOT NULL DEFAULT '',
				object_label text NULL,
				confidence decimal(5,4) NOT NULL DEFAULT 1.0000,
				provenance longtext NULL,
				page_id bigint(20) unsigned NOT NULL DEFAULT 0,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY root_relation (root_slug, relation_key),
				KEY root_subject (root_slug, subject_id),
				KEY root_object (root_slug, object_id),
				KEY page_id (page_id)
			) {$charset_collate};"
		);

		update_option( self::OPTION_KEY, self::SCHEMA_VERSION, true );
	}

	/**
	 * Whether the current graph schema version is installed.
	 */
	public static function schema_is_installed(): bool {
		return self::SCHEMA_VERSION === (string) get_option( self::OPTION_KEY, '' );
	}

	/**
	 * Entities table name.
	 */
	public static function entities_table(): string {
		global $wpdb;
		return $wpdb->prefix . self::ENTITY_TABLE;
	}

	/**
	 * Relations table name.
	 */
	public static function relations_table(): string {
		global $wpdb;
		return $wpdb->prefix . self::REL_TABLE;
	}
}
