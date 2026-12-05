<?php
/**
 * Search operator translator registry.
 *
 * Generic vocabulary, provider-specific syntax. The Intelligence CLI
 * exposes a small set of operator flags (`--from`, `--assignee`,
 * `--team`, `--in-channel`, `--thread`, …) that providers translate into their own native query
 * dialect. Slack rewrites them as `from:`/`in:`/`from:thread`. GitHub
 * could rewrite `--from` as `author:`. Linear could ignore `--from`
 * entirely and consume `--state` instead.
 *
 * The CLI does not — and must not — know which providers exist. It
 * passes a normalized operator map down through the search pipeline.
 * Translators are registered via the `intelligence_search_operator_translators`
 * filter and asked, per-search-call, to either (a) rewrite the query
 * for a known provider or (b) decline so the orchestrator can record
 * an unmatched-operator stat (mirroring the unmatched-filter pattern
 *).
 *
 * Translators are pure functions — given a query + operators + a
 * minimal context, return a rewritten query string, a set of operators
 * they consumed, and any generic scope classes they recognized. The
 * orchestrator computes the unmatched residue from the diff.
 *
 * @package Intelligence
 * @since   0.14.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Search_Operator_Translator {

	/**
	 * Default canonical operator names. Translators MAY accept additional
	 * names; this set is the vocabulary the CLI exposes today.
	 *
	 * @var string[]
	 */
	public const CANONICAL_OPERATORS = array(
		'from',        // author / sender
		'assignee',    // assigned owner, distinct from author / sender
		'team',        // owning team, distinct from channel / project scope
		'channel',     // channel / room / repo / project scope
		'thread',      // single conversation / discussion thread
		'has',         // facet (e.g. has:link, has:image)
		'state',       // open / closed / merged / etc.
		'is',          // boolean facet (e.g. is:starred)
		'mentions',    // mentions a user
	);

	/**
	 * Normalize a raw operators map: keys lowercased, values trimmed,
	 * empties dropped. Repeatable values (passed as arrays) are flattened
	 * to a single comma-separated string per operator (each translator
	 * is then free to split however its provider expects).
	 *
	 * Unknown keys are kept — translators may consume custom operators
	 * a host has filtered into `intelligence_search_operators` and the
	 * CLI is none the wiser. The orchestrator's unmatched-residue check
	 * uses translator self-reporting, not a fixed vocabulary.
	 *
	 * @param array $raw Map of operator => string|string[].
	 * @return array<string,string>
	 */
	public static function normalize( array $raw ): array {
		$out = array();
		foreach ( $raw as $key => $value ) {
			if ( ! is_string( $key ) ) {
				continue;
			}
			$key_lc = strtolower( trim( $key ) );
			if ( '' === $key_lc ) {
				continue;
			}

			if ( is_array( $value ) ) {
				$parts = array();
				foreach ( $value as $v ) {
					$v = trim( (string) $v );
					if ( '' !== $v ) {
						$parts[] = $v;
					}
				}
				if ( empty( $parts ) ) {
					continue;
				}
				$out[ $key_lc ] = implode( ',', $parts );
				continue;
			}

			$value = trim( (string) $value );
			if ( '' === $value ) {
				continue;
			}
			$out[ $key_lc ] = $value;
		}
		return $out;
	}

	/**
	 * Apply registered translators for a given provider.
	 *
	 * Returns shape:
	 *   - `query`     — the rewritten query string (or original if none claimed)
	 *   - `consumed`  — operator keys at least one translator marked as consumed
	 *   - `extra`     — provider-native params to pass through when the selected
	 *                   search tool declares matching inputs
	 *   - `scope_classes` — generic scope classes recognized by the translator
	 *   - `had_match`     — true if any translator declared support for this
	 *                   provider (regardless of whether it consumed any
	 *                   operators in this particular call). Lets the
	 *                   orchestrator distinguish "no translator exists for
	 *                   provider X" from "translator exists but the user
	 *                   didn't pass operators it cares about".
	 *
	 * @param string $provider  Provider slug (e.g. 'slack').
	 * @param string $query     Raw user query.
	 * @param array  $operators Normalized operators map.
	 * @param array  $context   Optional context: server_key, agent_slug, tool name.
	 * @return array{query:string,consumed:string[],scope_classes:string[],had_match:bool,extra:array<string,mixed>}
	 */
	public static function apply( string $provider, string $query, array $operators, array $context = array() ): array {
		$translators = self::registered();

		$rewritten     = $query;
		$consumed      = array();
		$extra         = array();
		$scope_classes = array();
		$had_match     = false;

		foreach ( $translators as $entry ) {
			$claims = (array) ( $entry['providers'] ?? array() );
			if ( ! in_array( $provider, $claims, true ) ) {
				continue;
			}

			$had_match = true;

			$callback = $entry['translate'] ?? null;
			if ( ! is_callable( $callback ) ) {
				continue;
			}

			$result = $callback(
				$rewritten,
				$operators,
				array_merge( $context, array( 'provider' => $provider ) )
			);

			if ( ! is_array( $result ) ) {
				continue;
			}

			if ( isset( $result['query'] ) && is_string( $result['query'] ) ) {
				$rewritten = $result['query'];
			}

			if ( isset( $result['consumed'] ) && is_array( $result['consumed'] ) ) {
				foreach ( $result['consumed'] as $op ) {
					if ( is_string( $op ) && '' !== $op ) {
						$consumed[ strtolower( $op ) ] = true;
					}
				}
			}

			if ( isset( $result['extra'] ) && is_array( $result['extra'] ) ) {
				foreach ( $result['extra'] as $key => $value ) {
					if ( is_string( $key ) && '' !== $key && null !== $value ) {
						$extra[ $key ] = $value;
					}
				}
			}

			if ( isset( $result['scope_classes'] ) && is_array( $result['scope_classes'] ) ) {
				foreach ( $result['scope_classes'] as $scope_class ) {
					$scope_class = strtolower( trim( (string) $scope_class ) );
					if ( '' !== $scope_class ) {
						$scope_classes[ $scope_class ] = true;
					}
				}
			}
		}

		return array(
			'query'         => $rewritten,
			'consumed'      => array_keys( $consumed ),
			'scope_classes' => array_keys( $scope_classes ),
			'had_match'     => $had_match,
			'extra'         => $extra,
		);
	}

	/**
	 * Declare scope classes a provider tool can never satisfy.
	 *
	 * @param string $provider   Provider slug (e.g. 'slack').
	 * @param string $server_key Context server key (e.g. 'example').
	 * @param string $tool       Tool name (e.g. 'search').
	 * @return array<string,array{reason:string,suggest_ref?:string}>
	 */
	public static function scope_exclusions( string $provider, string $server_key, string $tool ): array {
		$exclusions = apply_filters( 'intelligence_provider_scope_exclusions', array(), $provider, $server_key, $tool );
		$valid      = array();
		foreach ( (array) $exclusions as $scope_class => $declaration ) {
			$scope_class = strtolower( trim( (string) $scope_class ) );
			$reason      = is_array( $declaration ) ? trim( (string) ( $declaration['reason'] ?? '' ) ) : '';
			if ( ! in_array( $scope_class, array( 'dm', 'private_channel' ), true ) || '' === $reason ) {
				continue;
			}
			$valid[ $scope_class ] = array( 'reason' => $reason );
			if ( ! empty( $declaration['suggest_ref'] ) && is_scalar( $declaration['suggest_ref'] ) ) {
				$valid[ $scope_class ]['suggest_ref'] = trim( (string) $declaration['suggest_ref'] );
			}
		}
		return $valid;
	}

	/**
	 * Compute unmatched operators relative to a per-provider apply() result.
	 *
	 * @param array    $operators Normalized operators map.
	 * @param string[] $consumed  Operator keys the translator chain consumed.
	 * @return string[] Unmatched operator keys.
	 */
	public static function unmatched( array $operators, array $consumed ): array {
		$want      = array_keys( $operators );
		$consumed  = array_map( 'strtolower', $consumed );
		$unmatched = array_values( array_diff( $want, $consumed ) );
		return $unmatched;
	}

	/**
	 * Get the registered translator list, filtered.
	 *
	 * Each entry is an array with:
	 *   - `providers` — string[] of provider slugs the translator handles
	 *   - `translate` — callable( string $query, array $operators, array $context ): array
	 *
	 * Hosts can register custom translators via the
	 * `intelligence_search_operator_translators` filter. Default registrations
	 * are added inside the filter callback so every consumer sees the same
	 * list and can override / extend / remove freely.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function registered(): array {
		/**
		 * Filter the registered search operator translators.
		 *
		 * Each entry is `[ 'providers' => ['slug', …], 'translate' => callable ]`.
		 * The translate callback returns
		 * `[ 'query' => string, 'consumed' => string[] ]`.
		 *
		 * @since 1.0.0
		 *
		 * @param array $translators Default-empty list. Built-in translators
		 *                           are registered by the plugin bootstrap
		 *                           via `add_filter` against this hook.
		 */
		$translators = (array) apply_filters( 'intelligence_search_operator_translators', array() );
		return array_values( array_filter( $translators, 'is_array' ) );
	}
}
