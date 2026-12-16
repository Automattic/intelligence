<?php
/**
 * MCP DataPacket prompt projection.
 *
 * Compacts MCP-origin DataPackets before Data Machine serializes them
 * into AI prompts. Canonical packet storage/retry/replay semantics are
 * untouched — the projector only mutates the prompt-facing copy that
 * Data Machine hands to the AI step.
 *
 * Intelligence registers itself as the MCP bridge via its
 * `MCPFetchHandler`, which marks every produced DataPacket with
 * `metadata.source_type === 'mcp'`. This projector keys off that
 * marker (not provider name) so any MCP server — bundled, third-party,
 * or future — gets the same compaction without code changes here.
 *
 * Design constraints:
 *
 * - Discovery/shape based: detect useful generic fields by name, not
 *   provider semantics. Wiki, docs, GitHub, Slack, Trac, custom MCPs
 *   all share the same projection contract.
 * - Decode `data.body` if it is JSON. Promote useful generic source
 *   fields (title, url, date, author, tags, snippet, matching_content,
 *   etc.) onto the projected `data`. Do NOT reinsert the original
 *   encoded JSON string as `body` once decoded.
 * - Drop duplicated raw payload fields from the prompt (notably
 *   `metadata.mcp_raw_item`, which mirrors the same content as `body`).
 * - Preserve provenance/source identity: server/provider/tool,
 *   `item_identifier`, `source_url`, `original_date_gmt`,
 *   `source_type`.
 * - Conservative fallbacks: anything unexpected returns the input
 *   projected packet unchanged.
 *
 * @package Intelligence\Handlers
 * @since 1.0.0
 */

namespace Intelligence\Handlers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../class-intelligence-mcp-limits.php';

/**
 * Projects MCP-origin DataPackets into compact prompt-facing copies.
 *
 * @since 1.0.0
 */
final class Intelligence_MCP_Packet_Projector {

	/**
	 * Generic source field names worth promoting onto projected data.
	 *
	 * Order is intentional: earlier entries win when multiple decoded
	 * keys could populate the same projected slot (the projector copies
	 * each only if the projected `data` does not already have it).
	 *
	 * @var string[]
	 */
	private const GENERIC_SOURCE_FIELDS = array(
		// Identity / provenance.
		'title',
		'name',
		'subject',
		'headline',
		'url',
		'link',
		'permalink',
		'html_url',
		'source_url',

		// Authorship.
		'author',
		'byline',
		'user',
		'creator',
		'reporter',
		'owner',

		// Time.
		'date',
		'created',
		'created_at',
		'updated_at',
		'modified',
		'timestamp',

		// Classification.
		'tags',
		'labels',
		'categories',
		'keywords',
		'component',
		'state',
		'status',

		// Content body candidates.
		'content',
		'body',
		'text',
		'message',
		'summary',
		'description',
		'excerpt',
		'snippet',
		'matching_content',
	);

	/**
	 * Register the projection filter.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter(
			'datamachine_ai_project_data_packet',
			array( __CLASS__, 'project' ),
			10,
			3
		);
	}

	/**
	 * Project an MCP-origin DataPacket for AI prompt serialization.
	 *
	 * @param mixed $projected_packet Default-projected packet from Data Machine.
	 * @param mixed $canonical_packet Untouched canonical packet.
	 * @param mixed $context          Source-agnostic projection context.
	 * @return array Projected packet (compacted for MCP packets, otherwise unchanged).
	 */
	public static function project( $projected_packet, $canonical_packet = array(), $context = array() ): array {
		unset( $context );

		if ( ! is_array( $projected_packet ) ) {
			return is_array( $canonical_packet ) ? $canonical_packet : array();
		}

		if ( ! is_array( $canonical_packet ) ) {
			return $projected_packet;
		}

		$source_type = $canonical_packet['metadata']['source_type']
			?? $projected_packet['metadata']['source_type']
			?? '';

		if ( 'mcp' !== $source_type ) {
			return $projected_packet;
		}

		$compacted_data     = self::compactData( $projected_packet['data'] ?? array() );
		$compacted_metadata = self::compactMetadata( $projected_packet['metadata'] ?? array() );

		$projected_packet['data']     = $compacted_data;
		$projected_packet['metadata'] = $compacted_metadata;

		return $projected_packet;
	}

	/**
	 * Compact the prompt-facing `data` payload.
	 *
	 * @param mixed $data Projected data array.
	 * @return array Compacted data array.
	 */
	private static function compactData( $data ): array {
		if ( ! is_array( $data ) ) {
			return array();
		}

		$body = $data['body'] ?? '';

		if ( ! is_string( $body ) || '' === $body ) {
			return $data;
		}

		$decoded = self::tryDecodeJson( $body );
		if ( null === $decoded ) {
			return $data;
		}

		// Successfully decoded — promote generic fields and drop raw body.
		$compact = $data;
		unset( $compact['body'] );

		// Decoded scalars and lists are unusual at the body level. Treat
		// list shapes as a snippet array; treat scalars as text.
		if ( is_array( $decoded ) && self::isSequentialArray( $decoded ) ) {
			$compact['matching_content'] = self::cleanSnippetArray( $decoded );
			return $compact;
		}

		if ( ! is_array( $decoded ) ) {
			$compact['text'] = is_scalar( $decoded ) ? (string) $decoded : '';
			return $compact;
		}

		foreach ( self::GENERIC_SOURCE_FIELDS as $field ) {
			if ( ! array_key_exists( $field, $decoded ) ) {
				continue;
			}

			if ( array_key_exists( $field, $compact ) && '' !== $compact[ $field ] && null !== $compact[ $field ] ) {
				continue;
			}

			$compact[ $field ] = self::normalizeFieldValue( $field, $decoded[ $field ] );
		}

		return $compact;
	}

	/**
	 * Compact the prompt-facing `metadata` payload.
	 *
	 * Drops `mcp_raw_item` (duplicates body) and any opaque internal
	 * payload mirrors. Keeps generic provenance + carried-through
	 * `mcp_*` provider fields (small and useful for the AI).
	 *
	 * @param mixed $metadata Projected metadata array.
	 * @return array Compacted metadata array.
	 */
	private static function compactMetadata( $metadata ): array {
		if ( ! is_array( $metadata ) ) {
			return array();
		}

		// Raw payload mirror: duplicates body content.
		unset( $metadata['mcp_raw_item'] );

		return $metadata;
	}

	/**
	 * Attempt to decode a JSON string. Returns null on failure or
	 * trivially small strings unlikely to be JSON.
	 *
	 * @param string $body Raw body string.
	 * @return mixed Decoded value or null on failure.
	 */
	private static function tryDecodeJson( string $body ) {
		$trimmed = ltrim( $body );
		if ( '' === $trimmed ) {
			return null;
		}

		$first = $trimmed[0];
		if ( '{' !== $first && '[' !== $first ) {
			return null;
		}

		$decoded = json_decode( $body, true, \Intelligence_MCP_Limits::JSON_DEPTH );
		if ( JSON_ERROR_NONE !== json_last_error() ) {
			return null;
		}

		return $decoded;
	}

	/**
	 * Detect a sequential (list-shaped) array.
	 *
	 * @param array $candidate Candidate array.
	 * @return bool
	 */
	private static function isSequentialArray( array $candidate ): bool {
		if ( array() === $candidate ) {
			return false;
		}

		return array_keys( $candidate ) === range( 0, count( $candidate ) - 1 );
	}

	/**
	 * Normalize a promoted source field value.
	 *
	 * Currently strips `<em>` highlight tags from search snippet arrays,
	 * which several MCP search providers emit verbatim.
	 *
	 * @param string $field Field name.
	 * @param mixed  $value Raw value from the decoded body.
	 * @return mixed Normalized value.
	 */
	private static function normalizeFieldValue( string $field, $value ) {
		if ( 'matching_content' !== $field && 'snippet' !== $field ) {
			return $value;
		}

		if ( is_array( $value ) ) {
			return self::cleanSnippetArray( $value );
		}

		if ( is_string( $value ) ) {
			return self::stripHighlightTags( $value );
		}

		return $value;
	}

	/**
	 * Clean a snippet array: stringify entries and strip `<em>` tags.
	 *
	 * @param array $snippets Snippet array.
	 * @return string[] Cleaned snippet strings.
	 */
	private static function cleanSnippetArray( array $snippets ): array {
		$cleaned = array();

		foreach ( $snippets as $snippet ) {
			if ( is_string( $snippet ) ) {
				$cleaned[] = self::stripHighlightTags( $snippet );
				continue;
			}

			if ( is_scalar( $snippet ) ) {
				$cleaned[] = (string) $snippet;
				continue;
			}
			// Skip non-scalar entries — projection stays conservative.
		}

		return $cleaned;
	}

	/**
	 * Strip `<em>` and `</em>` highlight tags from a snippet string.
	 *
	 * @param string $value Snippet string.
	 * @return string Cleaned string.
	 */
	private static function stripHighlightTags( string $value ): string {
		return str_ireplace( array( '<em>', '</em>' ), '', $value );
	}
}
