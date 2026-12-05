<?php
/**
 * Wiki Upsert Handler Settings
 *
 * Minimal settings surface for the wiki_upsert handler. Wiki articles
 * are always published, never authenticated, never taxonomized — so
 * the only knob that's interesting is an optional fixed parent path
 * that acts as a **mount point** for the pipeline. Every article this
 * flow writes lives under this mount; the AI cannot escape it. AI-
 * supplied `parent_path` is treated as a sub-path RELATIVE to the
 * mount and is joined under it before write.
 *
 * Fields power both the pipeline builder UI and the
 * `configure_flow_steps` AI tool.
 *
 * @package Intelligence\Handlers
 * @since 1.0.0
 */

namespace Intelligence\Handlers;

use DataMachine\Core\Steps\Settings\SettingsHandler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class WikiUpsertSettings extends SettingsHandler {

	/**
	 * Get settings fields for the wiki_upsert handler.
	 *
	 * @return array Associative array of field definitions.
	 */
	public static function get_fields(): array {
		return array(
			'fixed_parent_path' => array(
				'type'        => 'text',
				'label'       => __( 'Fixed parent path (mount)', 'intelligence' ),
				'description' => __( 'Optional slug-path (e.g. "briefings" or "projects/intelligence") that acts as a mount point for this flow — every article it writes lives under here. AI-supplied parent_path is treated as a sub-path RELATIVE to this mount (joined, not replaced). Leave empty to let the AI place articles anywhere in the wiki (free-range mode).', 'intelligence' ),
				'required'    => false,
			),
		);
	}

	/**
	 * Sanitize wiki_upsert handler settings.
	 *
	 * @param array $raw_settings Raw values from form or API.
	 * @return array Sanitized values.
	 */
	public static function sanitize( array $raw_settings ): array {
		$parent_path = isset( $raw_settings['fixed_parent_path'] )
			? (string) $raw_settings['fixed_parent_path']
			: '';

		// Normalize: trim, strip leading/trailing slashes, sanitize.
		$parent_path = trim( $parent_path );
		$parent_path = trim( $parent_path, '/' );
		$parent_path = sanitize_text_field( $parent_path );

		return array(
			'fixed_parent_path' => $parent_path,
		);
	}

	/**
	 * Wiki upsert operates on the local wiki CPT — no auth needed.
	 *
	 * @param array $current_config Current handler config (unused).
	 * @return bool
	 */
	public static function requires_authentication( array $current_config = array() ): bool {
		return false;
	}
}
