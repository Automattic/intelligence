<?php
/**
 * Search time window — canonicalizes timeframe/since/until/after/before
 * inputs into a single { after, before } ISO-8601 range.
 *
 * One parser, used by every lane. Handles relative durations (`7d`,
 * `2w`, `3m`, `1y`), keyword shortcuts (`yesterday`, `last-week`),
 * canned ranges (`last_24h`, `last_week`, `last_month`, `last_quarter`,
 * `last_year`), and absolute ISO-8601 dates.
 *
 * Fully generic — no provider-specific logic.
 *
 * @package Intelligence\Search
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Canonical time-range resolver.
 *
 * @since 1.0.0
 */
class Intelligence_Search_Window {

	/**
	 * Canned timeframe keys, mapped to seconds before "now". One
	 * vocabulary across every search lane.
	 *
	 * @var array<string, int>
	 */
	private const CANNED = array(
		'last_hour'    => 3600,
		'last_24h'     => 86400,
		'last_day'     => 86400,
		'yesterday'    => 86400,
		'last_week'    => 604800,
		'last-week'    => 604800,
		'last_7d'      => 604800,
		'last_month'   => 2592000,       // 30 days.
		'last_30d'     => 2592000,
		'last_quarter' => 7776000,       // 90 days.
		'last_90d'     => 7776000,
		'last_year'    => 31536000,      // 365 days.
		'last_365d'    => 31536000,
	);

	/**
	 * Relative duration unit suffixes → seconds.
	 *
	 * @var array<string, int>
	 */
	private const DURATION_UNITS = array(
		's' => 1,
		'm' => 60,
		'h' => 3600,
		'd' => 86400,
		'w' => 604800,
	);

	/**
	 * Resolve user inputs into a canonical { after, before } window.
	 *
	 * Inputs are consumed in priority order:
	 *   1. after/before (absolute) — passed through (ISO-8601 normalized).
	 *   2. since/until (relative) — parsed as durations or keywords.
	 *   3. timeframe (canned) — expands to a single lower bound, no upper.
	 *
	 * Missing sides are left empty. Empty window = no filtering.
	 *
	 * @since 1.0.0
	 *
	 * @param array $opts {
	 *     @type string $after     ISO-8601 / parseable date.
	 *     @type string $before    ISO-8601 / parseable date.
	 *     @type string $since     Relative duration (7d, 2w, 3m) or keyword.
	 *     @type string $until     Relative duration or keyword. Paired with since.
	 *     @type string $timeframe Canned key (last_24h, last_week, ...).
	 * }
	 * @return array { after: string, before: string, label: string }
	 *               Empty strings = unbounded on that side.
	 */
	public static function resolve( array $opts ): array {
		$now = time();

		$after  = self::parse_absolute( (string) ( $opts['after'] ?? '' ), $now );
		$before = self::parse_absolute( (string) ( $opts['before'] ?? '' ), $now );

		if ( '' === $after ) {
			$since = (string) ( $opts['since'] ?? '' );
			if ( '' !== $since ) {
				$ts = self::parse_relative( $since, $now );
				if ( null !== $ts ) {
					$after = gmdate( 'c', $ts );
				}
			}
		}

		if ( '' === $before ) {
			$until = (string) ( $opts['until'] ?? '' );
			if ( '' !== $until ) {
				$ts = self::parse_relative( $until, $now );
				if ( null !== $ts ) {
					$before = gmdate( 'c', $ts );
				}
			}
		}

		// Canned timeframe fills in the lower bound if still empty.
		if ( '' === $after ) {
			$timeframe = strtolower( (string) ( $opts['timeframe'] ?? '' ) );
			if ( '' !== $timeframe && isset( self::CANNED[ $timeframe ] ) ) {
				$after = gmdate( 'c', $now - self::CANNED[ $timeframe ] );
			}
		}

		return array(
			'after'  => $after,
			'before' => $before,
			'label'  => self::label_for( $after, $before ),
		);
	}

	/**
	 * True if the window has any bound at all (i.e. filtering applies).
	 *
	 * @param array $window Resolved window.
	 * @return bool
	 */
	public static function is_active( array $window ): bool {
		return '' !== ( $window['after'] ?? '' ) || '' !== ( $window['before'] ?? '' );
	}

	/**
	 * True if an ISO-8601 timestamp string is inside the window. Results
	 * with an empty timestamp are kept (no signal to filter on) — the
	 * caller decides whether to drop timestamp-less results.
	 *
	 * @param string $timestamp ISO-8601 string.
	 * @param array  $window    Resolved window.
	 * @return bool
	 */
	public static function contains( string $timestamp, array $window ): bool {
		if ( '' === $timestamp ) {
			return true;
		}

		$ts = strtotime( $timestamp );
		if ( false === $ts ) {
			return true;
		}

		if ( '' !== ( $window['after'] ?? '' ) ) {
			$after_ts = strtotime( (string) $window['after'] );
			if ( false !== $after_ts && $ts < $after_ts ) {
				return false;
			}
		}

		if ( '' !== ( $window['before'] ?? '' ) ) {
			$before_ts = strtotime( (string) $window['before'] );
			if ( false !== $before_ts && $ts > $before_ts ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Drop results whose timestamp falls outside the window. Results with
	 * empty timestamps are kept (unknown age is not a filter mismatch).
	 *
	 * @param array[] $results Normalized results.
	 * @param array   $window  Resolved window.
	 * @return array[] Filtered results.
	 */
	public static function filter( array $results, array $window ): array {
		if ( ! self::is_active( $window ) ) {
			return $results;
		}

		$kept = array();
		foreach ( $results as $r ) {
			$ts = (string) ( $r['timestamp'] ?? '' );
			if ( self::contains( $ts, $window ) ) {
				$kept[] = $r;
			}
		}
		return $kept;
	}

	/**
	 * Parse an absolute date string into an ISO-8601 UTC string, or return
	 * empty on failure. Accepts anything strtotime() understands.
	 *
	 * @param string $value Raw input.
	 * @param int    $now   Reference "now" for relative-to-now parses.
	 * @return string ISO-8601 UTC or empty.
	 */
	private static function parse_absolute( string $value, int $now ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}

		// Accept canned keyword / relative durations here too so callers
		// can pass them via --after if they prefer.
		$relative = self::parse_relative( $value, $now );
		if ( null !== $relative ) {
			return gmdate( 'c', $relative );
		}

		$ts = strtotime( $value );
		if ( false === $ts ) {
			return '';
		}

		return gmdate( 'c', $ts );
	}

	/**
	 * Parse a relative duration or keyword into a unix timestamp relative
	 * to $now. Returns null when the input isn't recognized.
	 *
	 * Supported shapes:
	 *   `7d`, `2w`, `12h`, `30m`, `90s` — duration before now
	 *   `3mo`                           — 3 months before now (strtotime-backed)
	 *   `1y`, `2y`                       — years before now
	 *   `yesterday`, `last-week`, ...    — keyword shortcut
	 *   `last_24h`, `last_month`, ...    — canned key (same as `timeframe`)
	 *
	 * @param string $value Raw input.
	 * @param int    $now   Reference time.
	 * @return int|null Unix timestamp, or null if unparseable.
	 */
	private static function parse_relative( string $value, int $now ): ?int {
		$value = strtolower( trim( $value ) );
		if ( '' === $value ) {
			return null;
		}

		// Canned key path.
		if ( isset( self::CANNED[ $value ] ) ) {
			return $now - self::CANNED[ $value ];
		}

		// Keyword shortcuts that strtotime handles natively.
		if ( in_array( $value, array( 'yesterday', 'today', 'now' ), true ) ) {
			return strtotime( $value, $now );
		}

		// Nmo — months before now (check before single-letter units so we
		// don't accidentally match the `m` in `3mo` as minutes).
		if ( preg_match( '/^(\d+)mo$/', $value, $m ) ) {
			$n  = (int) $m[1];
			$ts = strtotime( "-{$n} months", $now );
			return false === $ts ? null : $ts;
		}

		// Ny — years before now.
		if ( preg_match( '/^(\d+)y$/', $value, $m ) ) {
			$n  = (int) $m[1];
			$ts = strtotime( "-{$n} years", $now );
			return false === $ts ? null : $ts;
		}

		// N<unit> with unit in {s, m, h, d, w}.
		if ( preg_match( '/^(\d+)([smhdw])$/', $value, $m ) ) {
			$n    = (int) $m[1];
			$unit = $m[2];
			return $now - ( $n * self::DURATION_UNITS[ $unit ] );
		}

		return null;
	}

	/**
	 * Build a short human label for the window, e.g.
	 *   "2026-04-10 → now"
	 *   "2026-04-01 → 2026-04-10"
	 *   "" when unbounded.
	 *
	 * @param string $after  ISO string.
	 * @param string $before ISO string.
	 * @return string
	 */
	private static function label_for( string $after, string $before ): string {
		if ( '' === $after && '' === $before ) {
			return '';
		}

		$fmt = function ( string $iso ): string {
			if ( '' === $iso ) {
				return 'now';
			}
			$ts = strtotime( $iso );
			return false === $ts ? $iso : gmdate( 'Y-m-d H:i\Z', $ts );
		};

		$left  = '' === $after ? '(any)' : $fmt( $after );
		$right = '' === $before ? 'now' : $fmt( $before );

		return sprintf( '%s → %s', $left, $right );
	}

	/**
	 * List of conventional date-param names to probe on remote tool
	 * schemas and pass through to dispatched abilities. Substring match,
	 * same style as query-param discovery.
	 *
	 * Grouped by direction so callers can use whichever side applies.
	 *
	 * @var array<string, string[]>
	 */
	private const DATE_PARAM_CANDIDATES = array(
		'after'  => array(
			'after',
			'since',
			'from',
			'start',
			'published_after',
			'created_after',
			'updated_after',
			'start_date',
			'date_from',
			'min_date',
			'earliest',
		),
		'before' => array(
			'before',
			'until',
			'to',
			'end',
			'published_before',
			'created_before',
			'updated_before',
			'end_date',
			'date_to',
			'max_date',
			'latest',
		),
	);

	/**
	 * Return the canonical date-param name candidates, filterable.
	 *
	 * @since 1.0.0
	 *
	 * @return array<string, string[]>
	 */
	public static function date_param_candidates(): array {
		/**
		 * Filter the list of date-param name candidates used for
		 * convention-driven push-down across remote tool schemas and
		 * first-party abilities. Matched as substrings.
		 *
		 * @since 1.0.0
		 *
		 * @param array<string, string[]> $candidates Grouped by 'after'/'before'.
		 */
		return (array) apply_filters(
			'intelligence_search_date_param_candidates',
			self::DATE_PARAM_CANDIDATES
		);
	}
}
