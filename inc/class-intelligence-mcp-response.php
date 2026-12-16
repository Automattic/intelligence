<?php
/**
 * Shared MCP response decoding helpers.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-intelligence-mcp-limits.php';

/**
 * Decode provider payloads from common MCP response wrapper shapes.
 */
final class Intelligence_MCP_Response {

	/**
	 * Decode a raw MCP response into provider data.
	 *
	 * Supports already-decoded arrays, JSON objects, MCP `content[0].text`
	 * wrappers, and `data` wrappers. It deliberately stays provider-neutral.
	 *
	 * @param mixed $raw Raw response string/array.
	 * @return array Decoded provider data, or empty array when not structured.
	 */
	public static function decode( $raw ): array {
		if ( is_array( $raw ) ) {
			$data = $raw;
		} elseif ( is_string( $raw ) && '' !== trim( $raw ) ) {
			$data = json_decode( $raw, true, Intelligence_MCP_Limits::JSON_DEPTH );
			if ( ! is_array( $data ) ) {
				return array();
			}
		} else {
			return array();
		}

		if ( isset( $data['content'] ) && is_array( $data['content'] ) && isset( $data['content'][0]['text'] ) ) {
			$inner = json_decode( (string) $data['content'][0]['text'], true, Intelligence_MCP_Limits::JSON_DEPTH );
			if ( is_array( $inner ) ) {
				$data = $inner;
			}
		}

		if ( isset( $data['data'] ) && is_array( $data['data'] ) ) {
			$data = $data['data'];
		}

		return $data;
	}
}
