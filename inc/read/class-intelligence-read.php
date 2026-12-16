<?php
/**
 * Read orchestrator — hydrates one or more refs into unified envelopes.
 *
 * Sibling of `Intelligence_Search` for the read lane. Routes each ref
 * through the ref parser to a local or remote lane, aggregates the
 * resulting envelopes, and returns either a single-item envelope (when
 * exactly one ref was passed) or a bulk envelope.
 *
 * Dispatch priority (see Intelligence_Read_Ref_Parser::parse()):
 *
 *   KIND_LOCAL_REF   → Intelligence_Read_Local
 *   KIND_LOCAL_URL   → Intelligence_Read_Local (URL-to-post resolution)
 *   KIND_SOURCE_ID   → Intelligence_Read_Remote (INTENT_FETCH_BY_ID)
 *   KIND_REMOTE_URL  → Intelligence_Read_Remote (INTENT_FETCH_BY_URL)
 *   KIND_BARE        → error (needs --source= or a URL)
 *
 * @package Intelligence\Read
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../class-intelligence-conversation-source.php';
require_once __DIR__ . '/class-intelligence-read-conversation.php';
require_once __DIR__ . '/class-intelligence-read-host-allowlist.php';

/**
 * Read orchestrator.
 *
 * @since 1.0.0
 */
final class Intelligence_Read {

	/**
	 * Hydrate one or more refs.
	 *
	 * @since 1.0.0
	 *
	 * @param array $opts {
	 *     @type string   $ref         Single ref (mutually exclusive with refs).
	 *     @type string[] $refs        Bulk refs.
	 *     @type string   $source      Force dispatch to this source (applies to all refs).
	 *     @type string   $agent_slug  Agent slug for remote auth.
	 *     @type string   $server_key  Named context server. Empty = walk all configured.
	 *     @type array    $extra       Passthrough for tool-level hints (depth, section, ...).
	 *     @type bool     $remote_only Restrict dispatch to remote sources. Local refs,
	 *                                 same-site URLs, conversation refs, and URLs whose
	 *                                 host is not a valid external host are rejected.
	 *     @type string   $local_read_policy Optional local read policy. `publish` confines
	 *                                 local reads to published wiki articles and rejects
	 *                                 agent memory and conversation refs.
	 *     @type string[] $allowed_hosts Optional host allowlist (exact hosts or `*.domain`).
	 *                                 When set, only URL refs on a listed host are read,
	 *                                 and a read whose resolved URL moves to another host
	 *                                 must also land on a listed host. See
	 *                                 Intelligence_Read_Host_Allowlist.
	 * }
	 * @return array Single-item envelope or bulk envelope.
	 */
	public static function run( array $opts = array() ): array {
		$refs = self::collect_refs( $opts );

		if ( empty( $refs ) ) {
			return Intelligence_Read_Envelope::error(
				'',
				'Ref is required — pass `ref` or `refs`.'
			);
		}

		$source     = (string) ( $opts['source'] ?? '' );
		$agent_slug = (string) ( $opts['agent_slug'] ?? '' );
		$server_key = (string) ( $opts['server_key'] ?? '' );
		$extra      = is_array( $opts['extra'] ?? null ) ? $opts['extra'] : array();
		$read_opts  = array(
			'source'     => $source,
			'agent_slug' => $agent_slug,
			'server_key' => $server_key,
			'extra'      => $extra,
		);
		if ( ! empty( $opts['remote_only'] ) ) {
			$read_opts['remote_only'] = true;
		}
		if ( ! empty( $opts['local_read_policy'] ) && is_string( $opts['local_read_policy'] ) ) {
			$read_opts['local_read_policy'] = $opts['local_read_policy'];
		}
		if ( array_key_exists( 'allowed_hosts', $opts ) ) {
			$read_opts['allowed_hosts'] = Intelligence_Config_Values::hydration_host_list( $opts['allowed_hosts'] );
		}

		$items = array();
		foreach ( $refs as $ref ) {
			$items[] = self::read_one( $ref, $read_opts );
		}

		// Exactly one ref → flatten to a single-item envelope. Keeps
		// simple CLI invocations simple (no wrapper `items` key).
		if ( 1 === count( $items ) ) {
			return $items[0];
		}

		return Intelligence_Read_Envelope::bulk( $items );
	}

	/**
	 * Read a single ref.
	 *
	 * @param string $ref  User-supplied ref.
	 * @param array  $opts Per-ref options (source, agent_slug, etc.).
	 * @return array Envelope.
	 */
	private static function read_one( string $ref, array $opts ): array {
		$source = (string) ( $opts['source'] ?? '' );
		$parsed = Intelligence_Read_Ref_Parser::parse( $ref, $source );
		$opts   = self::add_url_fragment_hints( $parsed, $opts );

		$kind = (string) ( $parsed['kind'] ?? '' );

		if ( 'invalid' === $kind ) {
			return Intelligence_Read_Envelope::error(
				$ref,
				(string) ( $parsed['error'] ?? 'Invalid ref.' )
			);
		}

		if ( Intelligence_Read_Ref_Parser::KIND_BARE === $kind ) {
			return Intelligence_Read_Envelope::error(
				$ref,
				(string) ( $parsed['error'] ?? 'Bare slug is ambiguous — pass --source= or a full ref.' )
			);
		}

		$restricted = self::restricted_dispatch_error( $ref, $parsed, $opts );
		if ( null !== $restricted ) {
			return $restricted;
		}

		if ( ! isset( $opts['allowed_hosts'] ) ) {
			return self::dispatch( $ref, $parsed, $opts );
		}

		// Host-restricted reads: WordPress HTTP requests made while resolving
		// the ref do not follow redirects, and a resolved URL on another host
		// must also be on the allowlist.
		$no_redirects = static function ( $args ) {
			if ( is_array( $args ) ) {
				$args['redirection'] = 0;
			}
			return $args;
		};
		if ( function_exists( 'add_filter' ) ) {
			add_filter( 'http_request_args', $no_redirects, PHP_INT_MAX );
		}
		try {
			$envelope = self::dispatch( $ref, $parsed, $opts );
		} finally {
			if ( function_exists( 'remove_filter' ) ) {
				remove_filter( 'http_request_args', $no_redirects, PHP_INT_MAX );
			}
		}

		return self::resolved_host_error( $ref, $parsed, $envelope, $opts['allowed_hosts'] ) ?? $envelope;
	}

	/**
	 * Dispatch a parsed, permitted ref to its lane.
	 *
	 * @param string $ref    User-supplied ref.
	 * @param array  $parsed Parsed ref.
	 * @param array  $opts   Per-ref options.
	 * @return array Envelope.
	 */
	private static function dispatch( string $ref, array $parsed, array $opts ): array {
		$source = (string) ( $opts['source'] ?? '' );
		$kind   = (string) ( $parsed['kind'] ?? '' );

		/**
		 * Allow integrations to hydrate a parsed ref before built-in lane dispatch.
		 *
		 * Return a read envelope array to short-circuit, or null to continue through
		 * the local/remote readers. Core remains provider-agnostic; integrations own
		 * any source-specific transport and credential policy.
		 *
		 * @param array|null $envelope Pre-built read envelope, or null to continue.
		 * @param string     $ref      User-supplied ref.
		 * @param array      $parsed   Parsed ref from Intelligence_Read_Ref_Parser.
		 * @param array      $opts     Per-ref read options.
		 */
		$pre_read = apply_filters( 'intelligence_pre_read_ref', null, $ref, $parsed, $opts );
		if ( is_array( $pre_read ) ) {
			return $pre_read;
		}

		if ( Intelligence_Read_Ref_Parser::KIND_SOURCE_ID === $kind && in_array( $parsed['source'], array( 'conversation', Intelligence_Conversation_Source::SLUG ), true ) ) {
			return Intelligence_Read_Conversation::read( $parsed );
		}

		// Local lane — wiki/memory scheme or home-host URL.
		if ( Intelligence_Read_Ref_Parser::KIND_LOCAL_REF === $kind || Intelligence_Read_Ref_Parser::KIND_LOCAL_URL === $kind ) {
			return Intelligence_Read_Local::read( $parsed, $opts );
		}

		// Remote lane — source-qualified id or URL resolved via matcher.
		// When --source= was explicit, flag via=explicit so the envelope
		// is transparent about the override.
		$remote_opts = $opts;
		if ( '' !== $source ) {
			$remote_opts['via_override'] = Intelligence_Read_Envelope::VIA_EXPLICIT;
		}

		return Intelligence_Read_Remote::read( $parsed, $remote_opts );
	}

	/**
	 * Enforce the `remote_only` and `local_read_policy` dispatch restrictions.
	 *
	 * @param string $ref    User-supplied ref.
	 * @param array  $parsed Parsed ref.
	 * @param array  $opts   Per-ref options.
	 * @return array|null Error envelope when the ref is not allowed, null otherwise.
	 */
	private static function restricted_dispatch_error( string $ref, array $parsed, array $opts ): ?array {
		$kind     = (string) ( $parsed['kind'] ?? '' );
		$source   = strtolower( (string) ( $parsed['source'] ?? '' ) );
		$is_local = Intelligence_Read_Ref_Parser::KIND_LOCAL_REF === $kind || Intelligence_Read_Ref_Parser::KIND_LOCAL_URL === $kind;
		$is_conv  = Intelligence_Read_Ref_Parser::KIND_SOURCE_ID === $kind && in_array( $source, array( 'conversation', 'conversations' ), true );

		if ( ! empty( $opts['remote_only'] ) ) {
			if ( $is_local || $is_conv ) {
				return Intelligence_Read_Envelope::error(
					$ref,
					'Local refs are not read in remote-only mode.',
					array( 'via' => Intelligence_Read_Envelope::VIA_LOCAL )
				);
			}

			$url = (string) ( $parsed['url'] ?? '' );
			if ( '' !== $url && ! self::is_valid_remote_url( $url ) ) {
				return Intelligence_Read_Envelope::error(
					$ref,
					'URL host is not a valid external host for remote reads.',
					array( 'via' => Intelligence_Read_Envelope::VIA_URL_MATCH )
				);
			}
		}

		if ( isset( $opts['allowed_hosts'] ) && is_array( $opts['allowed_hosts'] ) ) {
			$url = (string) ( $parsed['url'] ?? '' );
			if ( '' === $url || ! self::is_valid_remote_url( $url ) || ! Intelligence_Read_Host_Allowlist::url_allowed( $url, $opts['allowed_hosts'] ) ) {
				return Intelligence_Read_Envelope::error(
					$ref,
					'URL host is not on the hydration host list for this provider.',
					array( 'via' => Intelligence_Read_Envelope::VIA_URL_MATCH )
				);
			}
		}

		if ( 'publish' === ( $opts['local_read_policy'] ?? '' ) ) {
			if ( $is_conv || ( $is_local && 'memory' === $source ) ) {
				return Intelligence_Read_Envelope::error(
					$ref,
					'This local source is not readable under the published-only read policy.',
					array( 'via' => Intelligence_Read_Envelope::VIA_LOCAL )
				);
			}
		}

		return null;
	}

	/**
	 * Re-check the URL a host-restricted read resolved to.
	 *
	 * Providers report the canonical URL they read. When it is on a host
	 * other than the requested one (a redirect or canonical hop), it must be
	 * a valid external host on the allowlist too.
	 *
	 * @param string   $ref           User-supplied ref.
	 * @param array    $parsed        Parsed ref.
	 * @param array    $envelope      Read envelope.
	 * @param string[] $allowed_hosts Host patterns.
	 * @return array|null Error envelope when the resolved host is not allowed, null otherwise.
	 */
	private static function resolved_host_error( string $ref, array $parsed, array $envelope, array $allowed_hosts ): ?array {
		if ( empty( $envelope['success'] ) ) {
			return null;
		}

		$resolved = is_array( $envelope['resolved'] ?? null ) ? (string) ( $envelope['resolved']['url'] ?? '' ) : '';
		if ( '' === $resolved ) {
			$resolved = is_string( $envelope['url'] ?? null ) ? $envelope['url'] : '';
		}
		// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Host smoke fallback when WordPress is not loaded.
		$resolved_parts = function_exists( 'wp_parse_url' ) ? wp_parse_url( $resolved ) : parse_url( $resolved );
		if ( '' === $resolved || ( is_array( $resolved_parts ) && empty( $resolved_parts['host'] ) && empty( $resolved_parts['scheme'] ) ) ) {
			// No URL, or a relative path on the requested host.
			return null;
		}

		$requested_host = Intelligence_Read_Host_Allowlist::url_host( (string) ( $parsed['url'] ?? '' ) );
		$resolved_host  = Intelligence_Read_Host_Allowlist::url_host( $resolved );
		if ( '' !== $resolved_host && $resolved_host === $requested_host ) {
			return null;
		}

		if ( '' !== $resolved_host && self::is_valid_remote_url( $resolved ) && Intelligence_Read_Host_Allowlist::host_allowed( $resolved_host, $allowed_hosts ) ) {
			return null;
		}

		return Intelligence_Read_Envelope::error(
			$ref,
			'Resolved URL host is not on the hydration host list for this provider.',
			array( 'via' => Intelligence_Read_Envelope::VIA_URL_MATCH )
		);
	}

	/**
	 * Whether a URL points at a valid external host for remote reads.
	 *
	 * Requires http(s), no embedded credentials, a host other than this
	 * site's own host, and no loopback, private, link-local, or reserved
	 * address literal. When WordPress is loaded, `wp_http_validate_url()`
	 * must also accept the URL (operators can allow specific internal hosts
	 * through its `http_request_host_is_external` filter).
	 *
	 * @param string $url Candidate URL.
	 * @return bool
	 */
	public static function is_valid_remote_url( string $url ): bool {
		$parts = function_exists( 'wp_parse_url' )
			? wp_parse_url( $url )
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Host smoke fallback when WordPress is not loaded.
			: parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return false;
		}

		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return false;
		}
		if ( isset( $parts['user'] ) || isset( $parts['pass'] ) ) {
			return false;
		}

		$host = strtolower( trim( (string) $parts['host'], '[].' ) );
		if ( '' === $host || 'localhost' === $host || str_ends_with( $host, '.localhost' ) ) {
			return false;
		}

		if ( Intelligence_Read_Ref_Parser::is_local_url( $url ) ) {
			return false;
		}

		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) ) {
			if ( false === filter_var( $host, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE ) ) {
				return false;
			}
		}

		if ( function_exists( 'wp_http_validate_url' ) && false === wp_http_validate_url( $url ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Convert supported URL fragments into tool-level read hints.
	 *
	 * @param array $parsed Parsed ref.
	 * @param array $opts   Per-ref options.
	 * @return array Updated options.
	 */
	private static function add_url_fragment_hints( array $parsed, array $opts ): array {
		$url = (string) ( $parsed['url'] ?? '' );
		if ( '' === $url ) {
			return $opts;
		}

		$fragment = function_exists( 'wp_parse_url' )
			? (string) wp_parse_url( $url, PHP_URL_FRAGMENT )
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Host smoke fallback when WordPress is not loaded.
			: (string) parse_url( $url, PHP_URL_FRAGMENT );
		if ( ! preg_match( '/^comment-(\d+)$/', $fragment, $matches ) ) {
			return $opts;
		}

		$extra = is_array( $opts['extra'] ?? null ) ? $opts['extra'] : array();
		if ( ! array_key_exists( 'comments', $extra ) ) {
			$extra['comments'] = true;
		}
		if ( ! array_key_exists( 'comment_id', $extra ) ) {
			$extra['comment_id'] = (string) $matches[1];
		}
		$opts['extra'] = $extra;

		return $opts;
	}

	/**
	 * Gather refs from either `ref` or `refs`. Deduped, trimmed, order
	 * preserved.
	 *
	 * @param array $opts Orchestrator options.
	 * @return string[]
	 */
	private static function collect_refs( array $opts ): array {
		$refs = array();

		if ( ! empty( $opts['ref'] ) ) {
			$refs[] = (string) $opts['ref'];
		}

		if ( isset( $opts['refs'] ) && is_array( $opts['refs'] ) ) {
			foreach ( $opts['refs'] as $r ) {
				if ( is_string( $r ) && '' !== trim( $r ) ) {
					$refs[] = trim( $r );
				}
			}
		}

		$seen = array();
		$out  = array();
		foreach ( $refs as $ref ) {
			$ref = trim( $ref );
			if ( '' === $ref || isset( $seen[ $ref ] ) ) {
				continue;
			}
			$seen[ $ref ] = true;
			$out[]        = $ref;
		}

		return $out;
	}
}
