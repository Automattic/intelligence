<?php
/**
 * MCP Fetch Handler Settings
 *
 * Defines settings fields for the MCP fetch handler. Settings power
 * both the pipeline builder UI and the configure_flow_steps AI tool.
 *
 * Fields adapt based on server type:
 * - Two-step servers: server + provider + tool + params
 * - Direct servers (standard MCP): server + tool + params
 *
 * @package Intelligence\Handlers
 * @since 1.0.0
 */

namespace Intelligence\Handlers;

use DataMachine\Core\Steps\Fetch\Handlers\FetchHandlerSettings;
use Intelligence_Context_Client;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class MCPFetchSettings extends FetchHandlerSettings {

	/**
	 * Get settings fields for MCP fetch handler.
	 *
	 * @return array Associative array defining the settings fields.
	 */
	public static function get_fields(): array {
		$fields = array(
			'server'   => array(
				'type'        => 'select',
				'label'       => __( 'MCP Server', 'intelligence' ),
				'description' => __( 'Which MCP server to fetch from. Configure servers in Intelligence settings.', 'intelligence' ),
				'required'    => true,
				'options'     => self::get_server_options(),
			),
			'provider' => array(
				'type'        => 'text',
				'label'       => __( 'Provider', 'intelligence' ),
				'description' => __( 'Provider namespace on the MCP server (e.g. slack, github, linear). Required for two-step servers. Leave empty for standard MCP servers.', 'intelligence' ),
				'required'    => false,
			),
			'tool'     => array(
				'type'        => 'text',
				'label'       => __( 'Tool', 'intelligence' ),
				'description' => __( 'Tool name to call (e.g. search, issues, commits, channel-history).', 'intelligence' ),
				'required'    => true,
			),
			'params'   => array(
				'type'        => 'textarea',
				'label'       => __( 'Parameters (JSON)', 'intelligence' ),
				'description' => __( 'JSON object of parameters to pass to the tool. Example: {"query": "from:@jdoe", "days": 7}', 'intelligence' ),
				'required'    => false,
			),
		);

		// Merge with common fetch handler fields (timeframe, keywords, max_items).
		return array_merge( $fields, parent::get_common_fields() );
	}

	/**
	 * Build server options from Intelligence's configured MCP servers.
	 *
	 * @return array Key-value pairs for select field.
	 */
	private static function get_server_options(): array {
		if ( ! class_exists( 'Intelligence_Context_Client' ) ) {
			return array();
		}

		$servers = Intelligence_Context_Client::all_server_configs();
		$options = array();

		foreach ( $servers as $key => $config ) {
			$label           = $config['server_label'] ?? $key;
			$options[ $key ] = $label;
		}

		return $options;
	}

	/**
	 * Sanitize handler settings.
	 *
	 * @param array $values Raw values from form or API.
	 * @return array Sanitized values.
	 */
	public static function sanitize( array $values ): array {
		$sanitized = array();

		$sanitized['server']   = sanitize_text_field( $values['server'] ?? '' );
		$sanitized['provider'] = sanitize_text_field( $values['provider'] ?? '' );
		$sanitized['tool']     = sanitize_text_field( $values['tool'] ?? '' );

		// Params: validate JSON if provided.
		$params = $values['params'] ?? '';
		if ( is_string( $params ) && ! empty( $params ) ) {
			$decoded             = json_decode( $params, true );
			$sanitized['params'] = ( null !== $decoded ) ? wp_json_encode( $decoded ) : '';
		} elseif ( is_array( $params ) ) {
			$sanitized['params'] = wp_json_encode( $params );
		} else {
			$sanitized['params'] = '';
		}

		// Common fetch handler fields.
		if ( isset( $values['timeframe_limit'] ) ) {
			$sanitized['timeframe_limit'] = sanitize_text_field( $values['timeframe_limit'] );
		}
		if ( isset( $values['search'] ) ) {
			$sanitized['search'] = sanitize_text_field( $values['search'] );
		}
		if ( isset( $values['exclude_keywords'] ) ) {
			$sanitized['exclude_keywords'] = sanitize_text_field( $values['exclude_keywords'] );
		}
		if ( isset( $values['max_items'] ) ) {
			$sanitized['max_items'] = absint( $values['max_items'] );
		}

		return $sanitized;
	}
}
