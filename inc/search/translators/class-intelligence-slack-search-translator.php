<?php
/**
 * Slack search operator translator.
 *
 * Rewrites the canonical Intelligence operator vocabulary into Slack's
 * native search syntax. The Slack `search` MCP tool accepts a `query`
 * string with operators documented in its schema description:
 *   from:@user, in:#channel, has:link, before:YYYY-MM-DD, after:YYYY-MM-DD,
 *   to:@user, with:@user, etc.
 *
 * This translator owns ALL Slack-specific knowledge in the search
 * subsystem. The CLI, search core, and remote dispatcher are
 * provider-agnostic; they hand a normalized operators map down through
 * the pipeline and let translators rewrite per provider.
 *
 * Registered via the `intelligence_search_operator_translators` filter.
 *
 * @package Intelligence
 * @since   0.14.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Slack_Search_Translator {

	/**
	 * Provider slug claimed by this translator.
	 */
	public const PROVIDER = 'slack';

	/**
	 * Register the translator on the operator-translator filter.
	 */
	public static function register(): void {
		add_filter(
			'intelligence_search_operator_translators',
			array( self::class, 'register_self' )
		);
	}

	/**
	 * Filter callback — append the translator entry.
	 *
	 * @param array $translators Existing translators.
	 * @return array
	 */
	public static function register_self( array $translators ): array {
		$translators[] = array(
			'providers' => array( self::PROVIDER ),
			'translate' => array( self::class, 'translate' ),
		);
		return $translators;
	}

	/**
	 * Map of canonical operator → Slack operator prefix. Values may be
	 * a string (single prefix) or an array of fallback prefixes — the
	 * first non-empty one wins. Operators not in this map are not
	 * consumed and bubble up as unmatched in stats.
	 *
	 * @var array<string,string|string[]>
	 */
	private const OPERATOR_MAP = array(
		'from'     => 'from:',
		'channel'  => 'in:',
		'mentions' => 'with:',
		'has'      => 'has:',
	);

	/**
	 * Translate canonical operators to Slack's `query` syntax.
	 *
	 * Strategy:
	 *   1. For each known canonical operator with a value, prepend a
	 *      Slack-syntax token to the query string. Multi-valued
	 *      operators (e.g. `from=alice,bob`) emit one token per value.
	 *   2. Operator values are normalized: leading `@` and `#` are kept
	 *      because Slack accepts both `from:@user` and `from:user`,
	 *      both `in:#channel` and `in:channel`. The normalization
	 *      strips wrapping quotes and whitespace only.
	 *   3. The original query body is kept verbatim — translators
	 *      compose, they don't rewrite the user's intent.
	 *   4. Operators that don't fit Slack's vocabulary (e.g. `state`)
	 *      are left unconsumed; the orchestrator records them as
	 *      unmatched-for-this-provider.
	 *
	 * Special-case: `thread` is a URL (a single message permalink).
	 * Slack's free-text `query` can't filter to a thread directly —
	 * to fetch a thread you call the `thread` tool by URL, not the
	 * `search` tool. We do not consume `thread` here; the caller
	 * keeps it for a possible separate read step.
	 *
	 * @param string $query     Original query.
	 * @param array  $operators Normalized operators map.
	 * @param array  $context   Translator context (provider, server, tool).
	 * @return array{query:string,consumed:string[],scope_classes:string[]}
	 */
	public static function translate( string $query, array $operators, array $context = array() ): array {
		unset( $context );

		$tokens        = array();
		$consumed      = array();
		$scope_classes = array();

		foreach ( self::OPERATOR_MAP as $canonical => $prefix ) {
			if ( ! isset( $operators[ $canonical ] ) ) {
				continue;
			}

			$raw    = (string) $operators[ $canonical ];
			$values = self::split_values( $raw );
			if ( empty( $values ) ) {
				continue;
			}

			foreach ( $values as $value ) {
				$value = self::normalize_value( $value );
				if ( '' === $value ) {
					continue;
				}
				$tokens[] = (string) $prefix . $value;
				if ( 'channel' === $canonical && self::is_dm_scope( $value ) ) {
					$scope_classes['dm'] = true;
				}
			}
			$consumed[] = $canonical;
		}

		$rewritten = trim( implode( ' ', $tokens ) . ' ' . $query );

		return array(
			'query'         => $rewritten,
			'consumed'      => $consumed,
			'scope_classes' => array_keys( $scope_classes ),
		);
	}

	/** Whether a channel-shaped Slack scope addresses a person. */
	private static function is_dm_scope( string $value ): bool {
		return str_starts_with( $value, '@' ) && ! str_starts_with( $value, '#' );
	}

	/**
	 * Split a comma-separated operator value into individual tokens.
	 *
	 * @param string $raw Raw value (may be comma-separated).
	 * @return string[]
	 */
	private static function split_values( string $raw ): array {
		$parts = array_map( 'trim', explode( ',', $raw ) );
		return array_values( array_filter( $parts, fn( $p ) => '' !== $p ) );
	}

	/**
	 * Strip surrounding quotes/whitespace from a single operator value.
	 *
	 * Leading `@` and `#` are preserved — Slack accepts both
	 * sigil-prefixed and bare names. The CLI lets users type whichever
	 * feels natural.
	 *
	 * @param string $value
	 * @return string
	 */
	private static function normalize_value( string $value ): string {
		$value = trim( $value );
		// Strip wrapping single or double quotes if both ends match.
		$len = strlen( $value );
		if ( $len >= 2 ) {
			$first = $value[0];
			$last  = $value[ $len - 1 ];
			if ( ( '"' === $first && '"' === $last ) || ( "'" === $first && "'" === $last ) ) {
				$value = substr( $value, 1, -1 );
				$value = trim( $value );
			}
		}
		return $value;
	}
}
