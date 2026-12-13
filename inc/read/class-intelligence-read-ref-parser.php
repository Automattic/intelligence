<?php
/**
 * Ref parser for the read lane.
 *
 * Resolves a user-supplied ref into a structured descriptor the
 * orchestrator can dispatch on. Four shapes are understood, in this
 * priority order:
 *
 *   1. URL matching `home_url()`           → kind=local_url (local post lookup).
 *   2. Generic URL                         → kind=remote_url (matcher-driven).
 *   3. Source-qualified id `<source>:<id>` → kind=source_id (direct provider call).
 *   4. Bare slug                           → kind=bare (rejected unless --source=
 *                                           override supplies provenance).
 *
 * Well-known local scheme prefixes (`wiki:`, `memory:`) are
 * treated as kind=local_ref before the generic source-qualified branch
 * runs, so the orchestrator can skip the MCP path entirely.
 *
 * Ambiguity is resolved deterministically — no "probable" or "guessed"
 * dispatch. Bare slugs without a `--source=` override are rejected with
 * a structured error; agents are expected to pass a URL or a
 * source-qualified id.
 *
 * @package Intelligence\Read
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Ref parser for the read lane.
 *
 * @since 1.0.0
 */
final class Intelligence_Read_Ref_Parser {

	/**
	 * Ref kinds.
	 */
	public const KIND_LOCAL_REF  = 'local_ref';  // References like wiki:foo, memory:baz.
	public const KIND_LOCAL_URL  = 'local_url';  // URL on this site
	public const KIND_REMOTE_URL = 'remote_url'; // External URL
	public const KIND_SOURCE_ID  = 'source_id';  // source:<id>
	public const KIND_BARE       = 'bare';       // just a slug, no provenance

	/**
	 * Local-source scheme prefixes recognised as first-class. The
	 * orchestrator's Local lane knows how to hydrate these without
	 * any MCP roundtrip.
	 *
	 * @var string[]
	 */
	private const LOCAL_SCHEMES = array( 'wiki', 'memory' );

	/**
	 * Parse a ref into a structured descriptor.
	 *
	 * @since 1.0.0
	 *
	 * @param string $ref       User-supplied ref.
	 * @param string $force_src Force dispatch to this source (from --source=).
	 *                          When non-empty, overrides auto-detection.
	 * @return array {
	 *     @type string $kind   One of the KIND_* constants, or 'invalid'.
	 *     @type string $ref    Original ref (trimmed).
	 *     @type string $source Source slug when known (empty for KIND_BARE w/o override).
	 *     @type string $id     Identifier when known (slug, number, path, URL).
	 *     @type string $url    Full URL when the ref is a URL.
	 *     @type string $error  Human-readable error when kind=invalid.
	 * }
	 */
	public static function parse( string $ref, string $force_src = '' ): array {
		$ref = trim( $ref );

		$empty = array(
			'kind'   => 'invalid',
			'ref'    => $ref,
			'source' => '',
			'id'     => '',
			'url'    => '',
			'error'  => '',
		);

		if ( '' === $ref ) {
			$empty['error'] = 'Ref is required.';
			return $empty;
		}

		// Explicit --source override short-circuits everything.
		if ( '' !== $force_src ) {
			// Strip an optional matching prefix so users can still write
			// `--source=wiki wiki:foo` without doubling up.
			$id = $ref;
			if ( str_starts_with( $ref, $force_src . ':' ) ) {
				$id = substr( $ref, strlen( $force_src ) + 1 );
			} elseif ( 'conversations' === strtolower( $force_src ) && str_starts_with( $ref, 'conversation:' ) ) {
				$id = substr( $ref, strlen( 'conversation:' ) );
			}
			$kind = in_array( strtolower( $force_src ), self::LOCAL_SCHEMES, true )
				? self::KIND_LOCAL_REF
				: self::KIND_SOURCE_ID;

			return array(
				'kind'   => $kind,
				'ref'    => $ref,
				'source' => strtolower( $force_src ),
				'id'     => $id,
				'url'    => self::looks_like_url( $ref ) ? $ref : '',
				'error'  => '',
			);
		}

		// URL shapes first — most unambiguous.
		if ( self::looks_like_url( $ref ) ) {
			if ( self::is_local_url( $ref ) ) {
				return array(
					'kind'   => self::KIND_LOCAL_URL,
					'ref'    => $ref,
					'source' => '',
					'id'     => '',
					'url'    => $ref,
					'error'  => '',
				);
			}
			return array(
				'kind'   => self::KIND_REMOTE_URL,
				'ref'    => $ref,
				'source' => '',
				'id'     => '',
				'url'    => $ref,
				'error'  => '',
			);
		}

		// `source:id` shape. Prefix match against well-known local schemes
		// first, then treat anything else with a single colon + non-empty
		// payload as a generic source-qualified ref.
		if ( str_contains( $ref, ':' ) ) {
			list( $maybe_source, $maybe_id ) = explode( ':', $ref, 2 );
			$maybe_source                    = strtolower( trim( $maybe_source ) );
			$maybe_id                        = trim( $maybe_id );

			if ( '' === $maybe_source || '' === $maybe_id ) {
				$empty['error'] = 'Malformed ref — expected <source>:<id>, a URL, or wiki:/memory: scheme.';
				return $empty;
			}

			if ( in_array( $maybe_source, self::LOCAL_SCHEMES, true ) ) {
				return array(
					'kind'   => self::KIND_LOCAL_REF,
					'ref'    => $ref,
					'source' => $maybe_source,
					'id'     => $maybe_id,
					'url'    => '',
					'error'  => '',
				);
			}

			return array(
				'kind'   => self::KIND_SOURCE_ID,
				'ref'    => $ref,
				'source' => $maybe_source,
				'id'     => $maybe_id,
				'url'    => '',
				'error'  => '',
			);
		}

		// Bare slug. Ambiguous without provenance — reject with guidance.
		return array(
			'kind'   => self::KIND_BARE,
			'ref'    => $ref,
			'source' => '',
			'id'     => $ref,
			'url'    => '',
			'error'  => 'Bare slug is ambiguous — pass a URL, a <source>:<id> ref, or use --source= to force dispatch.',
		);
	}

	/**
	 * Heuristic URL sniff. `wp_http_validate_url` is strict enough for
	 * our purposes and correctly rejects `slack://` etc. without us
	 * having to reimplement it.
	 *
	 * @param string $ref Candidate ref.
	 * @return bool
	 */
	public static function looks_like_url( string $ref ): bool {
		if ( ! str_contains( $ref, '://' ) ) {
			return false;
		}
		if ( function_exists( 'wp_http_validate_url' ) ) {
			return false !== wp_http_validate_url( $ref );
		}
		return false !== filter_var( $ref, FILTER_VALIDATE_URL );
	}

	/**
	 * True when the URL targets this WordPress install.
	 *
	 * Compares hosts only — query strings, paths, and protocols are
	 * irrelevant. Used to route local `/wiki/slug/` URLs straight to
	 * the wiki ability without asking a URL matcher.
	 *
	 * @param string $url URL to test.
	 * @return bool
	 */
	public static function is_local_url( string $url ): bool {
		if ( ! function_exists( 'home_url' ) ) {
			return false;
		}
		$home_host = wp_parse_url( home_url(), PHP_URL_HOST );
		$ref_host  = wp_parse_url( $url, PHP_URL_HOST );
		if ( ! $home_host || ! $ref_host ) {
			return false;
		}
		return strtolower( $home_host ) === strtolower( $ref_host );
	}

	/**
	 * True if a string looks like a local-scheme prefix (`wiki:`, etc.).
	 * Helper for external callers that need to classify without a full
	 * parse.
	 *
	 * @param string $ref Candidate ref.
	 * @return bool
	 */
	public static function is_local_scheme( string $ref ): bool {
		if ( ! str_contains( $ref, ':' ) ) {
			return false;
		}
		$scheme = strtolower( explode( ':', $ref, 2 )[0] );
		return in_array( $scheme, self::LOCAL_SCHEMES, true );
	}
}
