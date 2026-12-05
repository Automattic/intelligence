<?php
/**
 * Unified content envelope builder for the read lane.
 *
 * Every `intelligence/read` call returns a consistent envelope shape,
 * regardless of whether the content came from a local post type
 * (wiki/memory), an MCP provider (`get-page`, `get-issue`, etc.),
 * or a future caching layer. This class is the sibling of
 * `Intelligence_Search_Result` for the read lane and is the *only*
 * place the envelope shape is defined — callers never hand-roll it.
 *
 * Shape (single item):
 *
 * {
 *   success:     bool,
 *   ref:         string,           // the user-supplied ref
 *   resolved:    {
 *     source:        string,       // "github" | "wiki" | "memory" | ...
 *     source_label:  string,
 *     id:            string,       // slug/id/path actually used to hydrate
 *     url:           string,       // canonical URL when known
 *     tool:          string,       // MCP tool name, or local ability name
 *     via:           "url-match" | "source-id" | "explicit" | "local",
 *   },
 *   title:       string,
 *   body:        string,
 *   body_format: "markdown" | "html" | "text" | "json",
 *   evidence:    { schema: string, projection: string }, // optional semantic evidence descriptor
 *   timestamp:   string,            // ISO-8601 when known
 *   author:      string,
 *   access:      object,            // principal, source_visibility, provenance, diagnostics
 *   metadata:    object,            // raw provider metadata (passthrough)
 *   attachments: array[],           // optional
 *   children:    array[],           // optional
 *   error:       string,            // only when success=false
 * }
 *
 * @package Intelligence\Read
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Unified content envelope builder for the read lane.
 *
 * @since 1.0.0
 */
final class Intelligence_Read_Envelope {

	/**
	 * Valid `via` values — the provenance of how we resolved the ref.
	 */
	public const VIA_URL_MATCH = 'url-match';
	public const VIA_SOURCE_ID = 'source-id';
	public const VIA_EXPLICIT  = 'explicit';
	public const VIA_LOCAL     = 'local';

	/**
	 * Body format hints. Surface formats the CLI / ability consumers can
	 * key off without sniffing content.
	 */
	public const FORMAT_MARKDOWN = 'markdown';
	public const FORMAT_HTML     = 'html';
	public const FORMAT_TEXT     = 'text';
	public const FORMAT_JSON     = 'json';

	/**
	 * Build a success envelope for a single read hit.
	 *
	 * @since 1.0.0
	 *
	 * @param array $parts {
	 *     @type string $ref           Original user ref (URL / source:id / slug).
	 *     @type string $source        Source slug.
	 *     @type string $source_label  Human label.
	 *     @type string $id            Identifier used (post slug, issue number, etc.).
	 *     @type string $url           Canonical URL (optional).
	 *     @type string $tool          Tool/ability name (e.g. `get-page`, `intelligence/wiki`).
	 *     @type string $via           One of the VIA_* constants.
	 *     @type string $title         Item title.
	 *     @type string $body          Full body content.
	 *     @type string $body_format   One of the FORMAT_* constants. Default markdown.
	 *     @type array  $evidence      Optional provider-neutral semantic evidence descriptor.
	 *     @type string $timestamp     ISO-8601 when known.
	 *     @type string $author        Author name/handle.
	 *     @type array  $access        Provider-neutral principal, source visibility, provenance, and diagnostics metadata.
	 *     @type array  $metadata      Raw provider metadata.
	 *     @type array  $attachments   Optional attachment refs.
	 *     @type array  $children      Optional child refs.
	 * }
	 * @return array
	 */
	public static function build( array $parts ): array {
		$envelope   = array(
			'success'     => true,
			'ref'         => (string) ( $parts['ref'] ?? '' ),
			'resolved'    => array(
				'source'       => (string) ( $parts['source'] ?? '' ),
				'source_label' => (string) ( $parts['source_label'] ?? ucfirst( (string) ( $parts['source'] ?? '' ) ) ),
				'id'           => (string) ( $parts['id'] ?? '' ),
				'url'          => (string) ( $parts['url'] ?? '' ),
				'tool'         => (string) ( $parts['tool'] ?? '' ),
				'via'          => (string) ( $parts['via'] ?? '' ),
			),
			'title'       => (string) ( $parts['title'] ?? '' ),
			'body'        => (string) ( $parts['body'] ?? '' ),
			'body_format' => (string) ( $parts['body_format'] ?? self::FORMAT_MARKDOWN ),
			'timestamp'   => (string) ( $parts['timestamp'] ?? '' ),
			'author'      => (string) ( $parts['author'] ?? '' ),
			'access'      => class_exists( 'Intelligence_Access_Provenance' )
				? Intelligence_Access_Provenance::build_access( is_array( $parts['access'] ?? null ) ? $parts['access'] : array() )
				: array(),
			'metadata'    => is_array( $parts['metadata'] ?? null ) ? $parts['metadata'] : array(),
			'attachments' => is_array( $parts['attachments'] ?? null ) ? $parts['attachments'] : array(),
			'children'    => is_array( $parts['children'] ?? null ) ? $parts['children'] : array(),
		);
		$evidence   = is_array( $parts['evidence'] ?? null ) ? $parts['evidence'] : array();
		$schema     = is_scalar( $evidence['schema'] ?? null ) ? trim( (string) $evidence['schema'] ) : '';
		$projection = is_scalar( $evidence['projection'] ?? null ) ? trim( (string) $evidence['projection'] ) : '';
		if ( '' !== $schema || '' !== $projection ) {
			$envelope['evidence'] = array_filter(
				array(
					'schema'     => $schema,
					'projection' => $projection,
				)
			);
		}

		return class_exists( 'Intelligence_Provider_Diagnostics' )
			? Intelligence_Provider_Diagnostics::attach( $envelope, Intelligence_Provider_Diagnostics::from_read_envelope( $envelope ) )
			: $envelope;
	}

	/**
	 * Build a per-ref error envelope. The top-level orchestrator still
	 * returns success when *any* ref succeeds — per-ref errors ride along
	 * in the `items` list so callers can see what failed.
	 *
	 * @since 1.0.0
	 *
	 * @param string $ref     Original user ref.
	 * @param string $message Human-readable error.
	 * @param array  $context Optional { source?, tool?, via? }.
	 * @return array
	 */
	public static function error( string $ref, string $message, array $context = array() ): array {
		$envelope = array(
			'success'  => false,
			'ref'      => $ref,
			'resolved' => array(
				'source' => (string) ( $context['source'] ?? '' ),
				'tool'   => (string) ( $context['tool'] ?? '' ),
				'via'    => (string) ( $context['via'] ?? '' ),
			),
			'error'    => $message,
		);

		if ( ! empty( $context['diagnostics'] ) && is_array( $context['diagnostics'] ) ) {
			$envelope['diagnostics'] = array_values( $context['diagnostics'] );
		}

		if ( ! empty( $context['providers'] ) && is_array( $context['providers'] ) ) {
			$envelope['providers'] = array_values( $context['providers'] );
		}

		if ( ! class_exists( 'Intelligence_Provider_Diagnostics' ) ) {
			return $envelope;
		}

		$contract = Intelligence_Provider_Diagnostics::from_read_envelope( $envelope );
		$contract = Intelligence_Provider_Diagnostics::merge(
			$contract,
			array(
				'providers'   => (array) ( $envelope['providers'] ?? array() ),
				'diagnostics' => (array) ( $envelope['diagnostics'] ?? array() ),
			)
		);

		return Intelligence_Provider_Diagnostics::attach( $envelope, $contract );
	}

	/**
	 * Build a bulk envelope for multiple refs.
	 *
	 * @since 1.0.0
	 *
	 * @param array[] $items Per-ref envelopes built via build()/error().
	 * @return array { success, items, stats: { total, ok, errors } }
	 */
	public static function bulk( array $items ): array {
		$ok          = 0;
		$errors      = 0;
		$diagnostics = array();
		foreach ( $items as $item ) {
			if ( ! empty( $item['success'] ) ) {
				++$ok;
			} else {
				++$errors;
			}

			foreach ( (array) ( $item['diagnostics'] ?? array() ) as $diagnostic ) {
				$code = is_array( $diagnostic ) ? (string) ( $diagnostic['code'] ?? '' ) : '';
				if ( '' !== $code ) {
					$diagnostics[ $code ] = (int) ( $diagnostics[ $code ] ?? 0 ) + 1;
				}
			}
		}

		$stats = array(
			'total'  => count( $items ),
			'ok'     => $ok,
			'errors' => $errors,
		);
		if ( ! empty( $diagnostics ) ) {
			$stats['diagnostics'] = $diagnostics;
		}

		$envelope = array(
			'success' => $ok > 0,
			'items'   => array_values( $items ),
			'stats'   => $stats,
		);

		return class_exists( 'Intelligence_Provider_Diagnostics' )
			? Intelligence_Provider_Diagnostics::attach( $envelope, Intelligence_Provider_Diagnostics::from_read_envelope( $envelope ) )
			: $envelope;
	}
}
