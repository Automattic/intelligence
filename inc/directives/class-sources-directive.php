<?php
/**
 * Sources Directive — Priority 22
 *
 * Injects intelligence data source subscriptions into AI context at runtime.
 * Reads directly from Intelligence_Config (DB) instead of a static SOURCES.md
 * file, eliminating the file-sync failure mode.
 *
 * This file is loaded lazily from the `datamachine_directives` filter
 * callback in `intelligence.php`, not at `plugins_loaded`. The `implements
 * DirectiveInterface` clause triggers Composer autoloading of a Data Machine
 * class at parse time; deferring the require to the filter callback ensures
 * that resolution only happens when DM is actively assembling an AI request,
 * well past any plugins_loaded race window and with DM's autoloader in a
 * stable state.
 *
 * @package Intelligence\Directives
 * @since   0.4.0
 */

namespace Intelligence\Directives;

use DataMachine\Engine\AI\Directives\DirectiveInterface;

defined( 'ABSPATH' ) || exit;

class SourcesDirective implements DirectiveInterface {

	/**
	 * Get directive outputs — formatted sources from DB config.
	 *
	 * @param string      $provider_name AI provider name.
	 * @param array       $tools         Available tools.
	 * @param string|null $step_id       Step/session identifier.
	 * @param array       $payload       Execution payload.
	 * @return array Directive outputs.
	 */
	public static function get_outputs( string $provider_name, array $tools, ?string $step_id = null, array $payload = array() ): array {
		if ( ! function_exists( 'intelligence_generate_sources_content' ) ) {
			return array();
		}

		$agent_slug = $payload['agent_slug'] ?? '';
		$content    = intelligence_generate_sources_content( $agent_slug );

		if ( empty( trim( $content ) ) ) {
			return array();
		}

		return array(
			array(
				'type'    => 'system_text',
				'content' => $content,
			),
		);
	}
}
