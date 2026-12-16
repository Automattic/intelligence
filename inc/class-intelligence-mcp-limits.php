<?php
/**
 * Size and depth limits for upstream MCP payloads.
 *
 * @package Intelligence
 * @since   1.1.5
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_MCP_Limits {

	/** Default maximum bytes buffered for one upstream MCP message or HTTP body. */
	public const DEFAULT_MAX_RESPONSE_BYTES = 16777216;

	/** Smallest accepted configured maximum. */
	private const MIN_MAX_RESPONSE_BYTES = 1024;

	/** Maximum nesting depth accepted when decoding upstream JSON. */
	public const JSON_DEPTH = 64;

	/**
	 * Maximum bytes buffered for one upstream MCP message.
	 */
	public static function max_response_bytes(): int {
		$max = self::DEFAULT_MAX_RESPONSE_BYTES;
		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the maximum size of one buffered upstream MCP message.
			 *
			 * Applies to the TCP bridge transport, the direct stdio transport,
			 * Streamable HTTP response bodies and the bridge's child output.
			 *
			 * @since 1.1.5
			 *
			 * @param int $max Maximum bytes. Default 16 MiB.
			 */
			$max = (int) apply_filters( 'intelligence_mcp_max_response_bytes', $max );
		}

		return max( self::MIN_MAX_RESPONSE_BYTES, $max );
	}

	/**
	 * Message reported when an upstream message exceeds the limit.
	 *
	 * @param int $max Maximum bytes.
	 */
	public static function oversized_message( int $max ): string {
		return sprintf( 'MCP response exceeded the maximum size of %d bytes (intelligence_mcp_max_response_bytes).', $max );
	}

	/**
	 * Decode upstream JSON with the bounded nesting depth.
	 *
	 * @param string $json  JSON text.
	 * @param bool   $assoc Decode objects as arrays.
	 * @return mixed Decoded value, or null on failure.
	 */
	public static function json_decode( string $json, bool $assoc = true ) {
		return json_decode( $json, $assoc, self::JSON_DEPTH );
	}
}
