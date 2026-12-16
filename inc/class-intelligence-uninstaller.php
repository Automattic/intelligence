<?php
/**
 * Intelligence deactivation and uninstall cleanup.
 *
 * Deactivation stops host processes and scheduled work started by this
 * install. Uninstall removes plugin-owned options, transients, tables, and the
 * Intelligence config stored on Data Machine agent records.
 *
 * Wiki posts (`wiki` post type) and their taxonomy terms are intentionally
 * kept: they are user-authored knowledge, survive a reinstall, and are
 * removed with the normal WordPress post tools when no longer wanted.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Plugin lifecycle cleanup.
 */
class Intelligence_Uninstaller {

	/** Single-event cron hooks scheduled by Intelligence. */
	public const CRON_HOOKS = array(
		'intelligence_wiki_content_backfill_batch',
		'intelligence_wiki_terms_migration',
	);

	/** Data Machine recurring schedule ids registered by Intelligence. */
	public const RECURRING_SCHEDULES = array(
		'wiki_brain_refill',
		'wiki_graph_maintain',
		'wiki_generated_page_decision',
		'wiki_timeline_materialize',
	);

	/** Options owned by Intelligence. */
	public const OPTIONS = array(
		'intelligence_config',
		'intelligence_corpus_audit_events',
		'intelligence_frontend_mode',
		'intelligence_frontend_section_prefix',
		'intelligence_host_site_path',
		'intelligence_provider_health_v1',
		'intelligence_remote_search_workflow_run_index',
		'intelligence_wiki_content_backfill_cursor',
		'intelligence_wiki_content_sanitized_version',
		'intelligence_wiki_graph_extraction_offsets',
		'intelligence_wiki_graph_schema_version',
		'intelligence_wiki_terms_migration_lock',
		'intelligence_wiki_terms_migration_version',
		'intelligence_wiki_timeline_schema_version',
		'intelligence_wiki_visibility',
	);

	/** Option name prefixes owned by Intelligence. */
	public const OPTION_PREFIXES = array(
		'intelligence_search_result_sets_',
	);

	/** Transient prefixes owned by Intelligence. */
	public const TRANSIENT_PREFIXES = array(
		'intelligence_context_providers_',
	);

	/** Tables (without prefix) owned by Intelligence. */
	public const TABLES = array(
		'intelligence_wiki_graph_entities',
		'intelligence_wiki_graph_relations',
		'intelligence_wiki_timeline_events',
		'intelligence_search_continuations',
	);

	/**
	 * Deactivation: stop bridge processes and scheduled work.
	 */
	public static function deactivate(): void {
		if ( class_exists( 'Intelligence_Context_Bridge_Manager' ) ) {
			Intelligence_Context_Bridge_Manager::stop_owned_bridges();
		}

		self::clear_scheduled_events();
	}

	/**
	 * Uninstall: remove plugin-owned data on every site.
	 */
	public static function uninstall(): void {
		self::clear_scheduled_events();

		if ( function_exists( 'is_multisite' ) && is_multisite() && function_exists( 'get_sites' ) ) {
			$site_ids = get_sites(
				array(
					'fields' => 'ids',
					'number' => 0,
				)
			);
			foreach ( $site_ids as $site_id ) {
				switch_to_blog( (int) $site_id );
				self::clear_scheduled_events();
				self::remove_site_data();
				restore_current_blog();
			}
		} else {
			self::remove_site_data();
		}

		self::remove_agent_config();
	}

	/**
	 * Unschedule cron and Action Scheduler work owned by Intelligence.
	 */
	public static function clear_scheduled_events(): void {
		foreach ( self::CRON_HOOKS as $hook ) {
			wp_clear_scheduled_hook( $hook );
		}

		if ( function_exists( 'as_unschedule_all_actions' ) ) {
			foreach ( self::RECURRING_SCHEDULES as $schedule_id ) {
				as_unschedule_all_actions( 'datamachine_recurring_' . $schedule_id );
			}
		}
	}

	/**
	 * Remove options, transients, and tables for the current site.
	 */
	private static function remove_site_data(): void {
		global $wpdb;

		foreach ( self::OPTIONS as $option ) {
			delete_option( $option );
		}

		foreach ( self::OPTION_PREFIXES as $prefix ) {
			self::delete_options_like( $wpdb->esc_like( $prefix ) . '%' );
		}

		foreach ( self::TRANSIENT_PREFIXES as $prefix ) {
			self::delete_options_like( $wpdb->esc_like( '_transient_' . $prefix ) . '%' );
			self::delete_options_like( $wpdb->esc_like( '_transient_timeout_' . $prefix ) . '%' );
		}

		foreach ( self::TABLES as $table ) {
			$wpdb->query( 'DROP TABLE IF EXISTS ' . esc_sql( $wpdb->prefix . $table ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange -- Fixed plugin-owned table names.
		}
	}

	/**
	 * Delete options whose name matches a LIKE pattern.
	 *
	 * @param string $pattern Escaped LIKE pattern.
	 */
	private static function delete_options_like( string $pattern ): void {
		global $wpdb;

		$names = $wpdb->get_col( $wpdb->prepare( "SELECT option_name FROM {$wpdb->options} WHERE option_name LIKE %s", $pattern ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup.
		foreach ( (array) $names as $name ) {
			delete_option( (string) $name );
		}
	}

	/**
	 * Remove `agent_config.intelligence` (context-server config) from Data
	 * Machine agent records. The agent records themselves belong to Data
	 * Machine and are kept.
	 */
	private static function remove_agent_config(): void {
		global $wpdb;

		$table = $wpdb->base_prefix . 'datamachine_agents';
		if ( $table !== $wpdb->get_var( $wpdb->prepare( 'SHOW TABLES LIKE %s', $wpdb->esc_like( $table ) ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup.
			return;
		}

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT agent_id, agent_config FROM %i WHERE agent_config LIKE %s', $table, '%' . $wpdb->esc_like( '"intelligence"' ) . '%' ), ARRAY_A ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup.
		foreach ( (array) $rows as $row ) {
			$config = json_decode( (string) ( $row['agent_config'] ?? '' ), true );
			if ( ! is_array( $config ) || ! array_key_exists( 'intelligence', $config ) ) {
				continue;
			}

			unset( $config['intelligence'] );
			$wpdb->update( $table, array( 'agent_config' => wp_json_encode( $config ) ), array( 'agent_id' => (int) $row['agent_id'] ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Uninstall cleanup.
		}
	}
}
