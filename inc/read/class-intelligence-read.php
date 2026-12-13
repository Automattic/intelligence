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

		$items = array();
		foreach ( $refs as $ref ) {
			$items[] = self::read_one(
				$ref,
				array(
					'source'     => $source,
					'agent_slug' => $agent_slug,
					'server_key' => $server_key,
					'extra'      => $extra,
				)
			);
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
