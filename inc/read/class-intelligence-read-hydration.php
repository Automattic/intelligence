<?php
/**
 * Shared read-hydration normalization.
 *
 * @package Intelligence\Read
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds read envelopes from provider responses and bounded previews.
 */
final class Intelligence_Read_Hydration {

	/** Full provider fetch hydration. */
	public const MODE_FULL = 'full';

	/** Search result snippet/preview hydration. */
	public const MODE_SEARCH_PREVIEW = 'search-preview';

	/**
	 * Build a read envelope from a raw MCP provider response.
	 *
	 * @param array  $ctx  Read context.
	 * @param array  $tool Tool definition.
	 * @param string $raw  Raw MCP response.
	 * @param array  $opts Optional bounds, e.g. max_body_chars.
	 * @return array Read envelope.
	 */
	public static function from_mcp_response( array $ctx, array $tool, string $raw, array $opts = array() ): array {
		$data = Intelligence_MCP_Response::decode( $raw );

		$title = self::first_string( $data, array( 'title', 'name', 'subject', 'heading' ) );
		$body  = self::first_string( $data, array( 'body', 'content', 'markdown', 'html', 'text', 'result' ) );

		$format = Intelligence_Read_Envelope::FORMAT_MARKDOWN;
		if ( '' !== $body ) {
			$head = ltrim( $body );
			if ( '' !== $head && '<' === $head[0] ) {
				$format = Intelligence_Read_Envelope::FORMAT_HTML;
			}
		} elseif ( ! empty( $data ) ) {
			$encoded_body = wp_json_encode( $data, JSON_PRETTY_PRINT );
			$body         = false === $encoded_body ? '' : $encoded_body;
			$format       = Intelligence_Read_Envelope::FORMAT_JSON;
		} else {
			$body   = $raw;
			$format = Intelligence_Read_Envelope::FORMAT_TEXT;
		}

		$metadata = self::with_hydration_metadata(
			self::with_comment_fragment_metadata( $data, $body, is_array( $ctx['extra'] ?? null ) ? $ctx['extra'] : array() ),
			self::MODE_FULL
		);

		$url = self::first_string( $data, array( 'url', 'permalink', 'link', 'html_url' ) );
		if ( '' === $url ) {
			$url = (string) ( $ctx['url'] ?? '' );
		}

		$bounded = self::bound_body( $body, (int) ( $opts['max_body_chars'] ?? 0 ) );
		if ( $bounded['truncated'] ) {
			$body = $bounded['body'];
			$metadata['_intelligence_read_hydration']['bounded'] = array(
				'max_body_chars' => (int) $bounded['max_body_chars'],
				'original_chars' => (int) $bounded['original_chars'],
			);
		}

		return Intelligence_Read_Envelope::build(
			array(
				'ref'          => (string) ( $ctx['ref'] ?? '' ),
				'source'       => (string) ( $ctx['provider'] ?? '' ),
				'source_label' => ucfirst( (string) ( $ctx['provider'] ?? '' ) ),
				'id'           => (string) ( $ctx['id'] ?? '' ),
				'url'          => $url,
				'tool'         => (string) ( $tool['name'] ?? '' ),
				'via'          => (string) ( $ctx['via'] ?? '' ),
				'title'        => $title,
				'body'         => $body,
				'body_format'  => $format,
				'timestamp'    => self::first_string( $data, array( 'updated_at', 'timestamp', 'modified', 'published_at', 'created_at' ) ),
				'author'       => self::first_string( $data, array( 'author', 'user', 'login', 'handle' ) ),
				'access'       => self::access_from_provider_data( $data, $ctx ),
				'metadata'     => $metadata,
			)
		);
	}

	/**
	 * Build a preview-only read envelope from a normalized search result.
	 *
	 * @param array $ctx  Read context.
	 * @param array $tool Search tool definition.
	 * @param array $hit  Normalized search result.
	 * @return array Read envelope.
	 */
	public static function from_search_result_preview( array $ctx, array $tool, array $hit ): array {
		$metadata = is_array( $hit['meta'] ?? null ) ? $hit['meta'] : array();

		$metadata['_intelligence_read_hydration'] = array(
			'mode'         => self::MODE_SEARCH_PREVIEW,
			'content_kind' => 'snippet',
			'preview_only' => true,
			'warning'      => 'Provider exposes no fetch-shaped tool; body is a normalized search result snippet/preview, not full content.',
			'hit'          => $hit,
		);

		return Intelligence_Read_Envelope::build(
			array(
				'ref'          => (string) ( $ctx['ref'] ?? '' ),
				'source'       => (string) ( $ctx['provider'] ?? '' ),
				'source_label' => (string) ( $hit['source_label'] ?? ucfirst( (string) ( $ctx['provider'] ?? '' ) ) ),
				'id'           => '' !== (string) ( $ctx['id'] ?? '' ) ? (string) $ctx['id'] : (string) ( $hit['id'] ?? '' ),
				'url'          => (string) ( $hit['permalink'] ?? $ctx['url'] ?? '' ),
				'tool'         => (string) ( $tool['name'] ?? '' ),
				'via'          => (string) ( $ctx['via'] ?? '' ),
				'title'        => (string) ( $hit['title'] ?? '' ),
				'body'         => (string) ( $hit['snippet'] ?? '' ),
				'body_format'  => Intelligence_Read_Envelope::FORMAT_TEXT,
				'timestamp'    => (string) ( $hit['timestamp'] ?? '' ),
				'access'       => is_array( $hit['access'] ?? null ) ? $hit['access'] : array(),
				'metadata'     => $metadata,
			)
		);
	}

	/**
	 * Return first non-empty scalar field.
	 *
	 * @param array    $data Data.
	 * @param string[] $keys Keys.
	 * @return string
	 */
	private static function first_string( array $data, array $keys ): string {
		foreach ( $keys as $key ) {
			if ( isset( $data[ $key ] ) && is_scalar( $data[ $key ] ) ) {
				$val = (string) $data[ $key ];
				if ( '' !== trim( $val ) ) {
					return $val;
				}
			}
		}
		return '';
	}

	/**
	 * Extract provider-neutral access metadata.
	 *
	 * @param array $data Provider data.
	 * @param array $ctx  Read context.
	 * @return array
	 */
	private static function access_from_provider_data( array $data, array $ctx ): array {
		$access = is_array( $data['access'] ?? null ) ? $data['access'] : array();

		if ( ! isset( $access['source_visibility'] ) ) {
			$access['source_visibility'] = $data['source_visibility'] ?? $data['visibility'] ?? '';
		}

		if ( ! isset( $access['principal'] ) ) {
			$access['principal'] = $data['principal'] ?? $data['fetched_by'] ?? ( class_exists( 'Intelligence_Access_Provenance' ) ? Intelligence_Access_Provenance::current_principal() : array() );
		}

		if ( ! isset( $access['provenance'] ) ) {
			$access['provenance'] = $data['provenance'] ?? $data['sources'] ?? array(
				array(
					'provider'          => (string) ( $ctx['provider'] ?? '' ),
					'source_id'         => (string) ( $ctx['id'] ?? '' ),
					'url'               => (string) ( $ctx['url'] ?? '' ),
					'source_visibility' => $access['source_visibility'],
					'principal'         => $access['principal'],
				),
			);
		}

		return $access;
	}

	/**
	 * Attach comment-anchor diagnostics when requested.
	 *
	 * @param array  $metadata Existing metadata.
	 * @param string $body     Hydrated body.
	 * @param array  $extra    Resolver/read extras.
	 * @return array
	 */
	private static function with_comment_fragment_metadata( array $metadata, string $body, array $extra ): array {
		$comment_id = (string) ( $extra['comment_id'] ?? '' );
		if ( '' === $comment_id ) {
			return $metadata;
		}

		$resolved                     = false !== strpos( $body, $comment_id );
		$metadata['comment_fragment'] = array(
			'id'       => $comment_id,
			'resolved' => $resolved,
		);
		if ( ! $resolved ) {
			$metadata['comment_fragment']['warning'] = sprintf( 'Comment fragment comment-%s was requested, but the hydrated response did not include that comment id.', $comment_id );
		}

		return $metadata;
	}

	/**
	 * Add generic hydration metadata.
	 *
	 * @param array  $metadata Metadata.
	 * @param string $mode     Hydration mode.
	 * @return array
	 */
	private static function with_hydration_metadata( array $metadata, string $mode ): array {
		$metadata['_intelligence_read_hydration'] = array(
			'mode'         => $mode,
			'content_kind' => 'body',
			'preview_only' => false,
		);

		return $metadata;
	}

	/**
	 * Bound body text when a caller requests a capped hydration.
	 *
	 * @param string $body Body text.
	 * @param int    $max  Max chars. Zero means unbounded.
	 * @return array{body:string,truncated:bool,max_body_chars:int,original_chars:int}
	 */
	private static function bound_body( string $body, int $max ): array {
		$original = function_exists( 'mb_strlen' ) ? mb_strlen( $body ) : strlen( $body );
		if ( $max < 1 || $original <= $max ) {
			return array(
				'body'           => $body,
				'truncated'      => false,
				'max_body_chars' => $max,
				'original_chars' => $original,
			);
		}

		$slice = function_exists( 'mb_substr' ) ? mb_substr( $body, 0, max( 0, $max - 1 ) ) : substr( $body, 0, max( 0, $max - 1 ) );
		return array(
			'body'           => $slice . '...',
			'truncated'      => true,
			'max_body_chars' => $max,
			'original_chars' => $original,
		);
	}
}
