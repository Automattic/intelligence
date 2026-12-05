<?php
/**
 * Search Result — unified shape for results from any source.
 *
 * Every source (local wiki, memory, remote MCP providers) emits
 * results in this shape so the orchestrator can merge, rank, and render
 * without knowing where the result came from.
 *
 * @package Intelligence\Search
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Unified search result value object.
 *
 * Intentionally plain — no magic, just a typed array builder. Results are
 * exchanged as associative arrays internally so they serialize cleanly
 * to REST/JSON without effort.
 *
 * @since 1.0.0
 */
class Intelligence_Search_Result {

	/**
	 * Build a normalized result array.
	 *
	 * @since 1.0.0
	 *
	 * @param array $fields {
	 *     Result fields. All optional but at minimum title OR snippet should be present.
	 *
	 *     @type string $source_type  Machine slug of the source (wiki, memory, or a remote
	 *                                provider slug like 'zendesk', 'slack', 'github'). No enum;
	 *                                any non-empty string is allowed so unknown MCP servers work.
	 *     @type string $source_label Human label for display ("Wiki", "Zendesk").
	 *     @type string $id           Stable ID within this result set. Used for dedupe.
	 *     @type string $read_ref     Ref to pass to `wp intelligence read`, when known.
	 *     @type string $title        Short title.
	 *     @type string $snippet      Text snippet (truncated to a few hundred chars).
	 *     @type string $permalink    URL back to the source item, if any.
	 *     @type string $timestamp    ISO-8601 timestamp, used for recency ranking.
	 *     @type float  $score        0-1 relevance score. 0.5 is the neutral default.
	 *     @type array  $access       Provider-neutral principal, source visibility, provenance, and diagnostics metadata.
	 *     @type array  $meta         Source-specific extras. Opaque to the orchestrator.
	 * }
	 * @return array Normalized result ready to merge.
	 */
	public static function build( array $fields ): array {
		$supplied_id = (string) ( $fields['id'] ?? '' );
		$read_ref    = (string) ( $fields['read_ref'] ?? '' );

		$result = array(
			'source_type'  => (string) ( $fields['source_type'] ?? '' ),
			'source_label' => (string) ( $fields['source_label'] ?? '' ),
			'id'           => $supplied_id,
			'read_ref'     => $read_ref,
			'title'        => self::clean_text( $fields['title'] ?? '' ),
			'snippet'      => self::clean_text( $fields['snippet'] ?? '', 280 ),
			'permalink'    => (string) ( $fields['permalink'] ?? '' ),
			'timestamp'    => self::normalize_timestamp( $fields['timestamp'] ?? '' ),
			'score'        => self::clamp_score( $fields['score'] ?? 0.5 ),
			'access'       => class_exists( 'Intelligence_Access_Provenance' )
				? Intelligence_Access_Provenance::build_access( is_array( $fields['access'] ?? null ) ? $fields['access'] : array() )
				: array(),
			'meta'         => is_array( $fields['meta'] ?? null ) ? $fields['meta'] : array(),
		);

		if ( '' === $result['read_ref'] && '' !== $result['permalink'] ) {
			$result['read_ref'] = $result['permalink'];
		} elseif ( '' === $result['read_ref'] && '' !== $supplied_id && '' !== $result['source_type'] ) {
			$result['read_ref'] = $result['source_type'] . ':' . $supplied_id;
		}

		// Fallback ID from title+permalink if none supplied.
		if ( '' === $result['id'] ) {
			$result['id'] = substr( md5( $result['source_type'] . '|' . $result['title'] . '|' . $result['permalink'] ), 0, 12 );
		}

		// Default source_label to source_type if missing.
		if ( '' === $result['source_label'] && '' !== $result['source_type'] ) {
			$result['source_label'] = ucfirst( $result['source_type'] );
		}

		return $result;
	}

	/**
	 * Collapse whitespace and truncate.
	 *
	 * @param string $text Raw text.
	 * @param int    $max  Max chars. 0 = no limit.
	 * @return string
	 */
	private static function clean_text( string $text, int $max = 0 ): string {
		// Strip HTML, collapse whitespace.
		$text = wp_strip_all_tags( $text );
		$text = preg_replace( '/\s+/u', ' ', $text );
		$text = trim( (string) $text );

		if ( $max > 0 && mb_strlen( $text ) > $max ) {
			$text = mb_substr( $text, 0, $max - 1 ) . '…';
		}

		return $text;
	}

	/**
	 * Best-effort normalization of a timestamp to ISO-8601 UTC.
	 *
	 * Accepts ISO strings, Unix ints, MySQL datetime strings. Returns empty
	 * string if unparseable — callers treat empty as "unknown age" (no recency
	 * boost or penalty).
	 *
	 * @param mixed $value Raw timestamp value.
	 * @return string
	 */
	private static function normalize_timestamp( $value ): string {
		if ( empty( $value ) ) {
			return '';
		}

		if ( is_numeric( $value ) ) {
			return gmdate( 'c', (int) $value );
		}

		$ts = strtotime( (string) $value );
		if ( false === $ts ) {
			return '';
		}

		return gmdate( 'c', $ts );
	}

	/**
	 * Clamp score to [0, 1].
	 *
	 * @param mixed $score Raw score.
	 * @return float
	 */
	private static function clamp_score( $score ): float {
		$score = is_numeric( $score ) ? (float) $score : 0.5;
		return max( 0.0, min( 1.0, $score ) );
	}
}
