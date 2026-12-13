<?php
/**
 * Search orchestrator — runs local + remote + first-party ability searches.
 *
 * Entry point for all federated search in Intelligence. Called by the
 * ability (REST/MCP surface) and the CLI command. Knows nothing about
 * specific providers — dispatches to Local, Remote, and Abilities helpers
 * which in turn use the generic normalizer.
 *
 * Three lanes:
 *   - Local      — wiki, memory (this WordPress site, no network)
 *   - Remote MCP — any MCP server exposing a search tool
 *   - Abilities  — first-party Intelligence abilities declaring a search
 *                  action in their input schema (e.g. YouTube)
 *
 * @package Intelligence\Search
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Search orchestrator.
 *
 * @since 1.0.0
 */
class Intelligence_Search {

	/**
	 * Local source slugs this orchestrator knows about.
	 *
	 * Kept inline here since they're the local side of Intelligence itself;
	 * remote providers and first-party abilities stay fully discovery-driven.
	 */
	private const LOCAL_SOURCES = array( 'wiki', 'memory' );

	/**
	 * Run a federated search.
	 *
	 * @since 1.0.0
	 *
	 * @param string $query Search query.
	 * @param array  $opts  {
	 *     @type string[] $sources    Restrict to these source slugs (local + remote + ability
	 *                                short slugs mixed). Empty = all local + all configured
	 *                                remote providers + all discovered search abilities.
	 *     @type int      $limit      Max combined results after merge+rank. Default 20.
	 *     @type int      $per_source Max results per individual source before merge. Default 10.
	 *     @type string   $agent_slug
	 *     @type string   $server_key Named context server. Empty = all servers.
	 *     @type bool     $include_remote    Default true. Set false to skip remote MCP dispatch.
	 *     @type bool     $include_abilities Default true. Set false to skip first-party abilities.
	 *                                       Abilities typically hit external APIs, so callers
	 *                                       that want a strictly-local search should also pass
	 *                                       false here (the CLI `--local` flag does).
	 *     @type string   $after      Absolute ISO-8601 lower bound. Older results dropped.
	 *     @type string   $before     Absolute ISO-8601 upper bound. Newer results dropped.
	 *     @type string   $since      Relative duration (7d, 2w, 3m, 1y) or keyword.
	 *                                Used as lower bound when `after` is empty.
	 *     @type string   $until      Relative duration used as upper bound when `before` is empty.
	 *     @type string   $timeframe  Canned key (last_24h, last_week, last_month, last_quarter,
	 *                                last_year). Shortcut; only fills `after`.
	 * }
	 * @return array {
	 *     @type bool   $success
	 *     @type array[] $results   Ranked, capped list.
	 *     @type array  $stats     Per-source outcomes (count, error).
	 *     @type array[] $source_dispositions Bounded configured-subscription coverage records.
	 *     @type array  $window    Resolved time window { after, before, label } when active.
	 *     @type string $query
	 * }
	 */
	public static function run( string $query, array $opts = array() ): array {
		$query   = trim( $query );
		$has_ops = is_array( $opts['operators'] ?? null )
			&& ! empty( array_filter( (array) $opts['operators'] ) );
		if ( '' === $query && ! $has_ops ) {
			return array(
				'success' => false,
				'error'   => 'Query is required (or at least one search operator).',
				'results' => array(),
				'stats'   => array(),
				'query'   => '',
			);
		}

		$limit             = max( 1, (int) ( $opts['limit'] ?? 20 ) );
		$per_source        = max( 1, (int) ( $opts['per_source'] ?? 10 ) );
		$scope             = self::normalize_source_scopes( array_filter( (array) ( $opts['sources'] ?? array() ) ) );
		$restrict          = $scope['sources'];
		$agent_slug        = (string) ( $opts['agent_slug'] ?? '' );
		$server_key        = (string) ( $opts['server_key'] ?? '' );
		$include_remote    = ! isset( $opts['include_remote'] ) || (bool) $opts['include_remote'];
		$include_abilities = ! isset( $opts['include_abilities'] ) || (bool) $opts['include_abilities'];
		$debug_plan        = ! empty( $opts['debug_plan'] );
		$relevance         = self::normalize_relevance_controls( $opts );
		$operator_input    = is_array( $opts['operators'] ?? null ) ? $opts['operators'] : array();
		if ( ! empty( $scope['operators'] ) ) {
			$operator_input = self::merge_operator_inputs( $operator_input, $scope['operators'] );
		}

		// Normalize operators ONCE up front so every consumer sees the
		// same shape. Empty input collapses to empty output — operators
		// are an opt-in surface; the search core works exactly as
		// before when none are provided.
		$operators       = Intelligence_Search_Operator_Translator::normalize(
			$operator_input
		);
		$exact_reference = self::exact_url_reference(
			$query,
			$opts,
			$restrict,
			$operators,
			$agent_slug,
			$server_key,
			$include_remote
		);
		if ( ! empty( $exact_reference['result'] ) ) {
			return self::finalize(
				$query,
				$opts,
				array( $exact_reference['result'] ),
				$exact_reference['stats'],
				null,
				$exact_reference['diagnostic']
			);
		}

		// Resolve the time window once — passed to every lane for push-down
		// and applied again as a post-filter at the end in case push-down
		// wasn't supported.
		$time_opts = self::time_options( $opts );
		$window    = Intelligence_Search_Window::resolve( $time_opts );

		$ability_slugs = self::ability_slugs();
		$want_local    = self::intersect_or_all( $restrict, self::LOCAL_SOURCES );
		if ( class_exists( 'Intelligence_Corpus_Governance' ) ) {
			$want_local = Intelligence_Corpus_Governance::allowed_sources(
				$want_local,
				array(
					'query'      => $query,
					'agent_slug' => $agent_slug,
					'opts'       => $opts,
				)
			);
		}

		$want_abilities = array();
		if ( $include_abilities ) {
			$want_abilities = empty( $restrict )
				? array() // Empty = all discovered.
				: array_values( array_intersect( $ability_slugs, $restrict ) );

			// If restrict is non-empty but doesn't touch any known ability
			// slug, skip the lane entirely (user scoped elsewhere).
			if ( ! empty( $restrict ) && empty( $want_abilities ) ) {
				$include_abilities = false;
			}
		}

		$want_remote = array();
		if ( $include_remote ) {
			// Anything in restrict that isn't a local source OR a known
			// ability slug is assumed remote.
			$want_remote = empty( $restrict )
				? array() // Empty = all configured — discovered at dispatch time.
				: array_values(
					array_diff(
						$restrict,
						self::LOCAL_SOURCES,
						$ability_slugs
					)
				);

			// If restrict is non-empty but has no remote candidates, skip
			// the lane entirely (user scoped to local/abilities only).
			if ( ! empty( $restrict ) && empty( $want_remote ) ) {
				$include_remote = false;
			}
		}

		// Local and ability lanes block without waiting on remote I/O, so the
		// remote search runs them while its own lanes wait on their servers.
		$foreground = array();
		if ( in_array( 'wiki', $want_local, true ) ) {
			$foreground['wiki'] = static function () use ( $query, $per_source, $window ): array {
				$wiki = Intelligence_Search_Local::wiki( $query, $per_source, $window );
				return array(
					'results' => $wiki,
					'stats'   => array(
						'wiki' => array(
							'count' => count( $wiki ),
							'error' => '',
						),
					),
				);
			};
		}

		if ( in_array( 'memory', $want_local, true ) ) {
			// Memory has no per-line timestamps; push-down is a no-op and
			// post-filter can't apply either — keep all matches.
			$foreground['memory'] = static function () use ( $query, $per_source, $agent_slug ): array {
				$mem = Intelligence_Search_Local::memory( $query, $per_source, $agent_slug );
				return array(
					'results' => $mem,
					'stats'   => array(
						'memory' => array(
							'count' => count( $mem ),
							'error' => '',
						),
					),
				);
			};
		}

		// --- Abilities (first-party, external APIs with our own auth) ---
		if ( $include_abilities ) {
			$foreground['abilities'] = static fn(): array => Intelligence_Search_Abilities::search(
				$query,
				array(
					'abilities'  => $want_abilities,
					'per_source' => $per_source,
					'window'     => $window,
				)
			);
		}

		$all_results = array();
		$stats       = array();

		// --- Remote ---
		if ( $include_remote ) {
			// Persist the caller-facing controls in the replayable branch spec so a
			// later terminal operation applies the identical final response contract.
			$remote_opts = array(
				'providers'        => $want_remote,
				'per_source'       => $per_source,
				'agent_slug'       => $agent_slug,
				'server_key'       => $server_key,
				'window'           => $window,
				'operators'        => $operators,
				'debug_plan'       => $debug_plan,
				'exhaustive'       => ! empty( $opts['exhaustive'] ),
				'max_pages'        => max( 1, (int) ( $opts['max_pages'] ?? 10 ) ),
				'workflow_wait_ms' => (int) ( $opts['workflow_wait_ms'] ?? 5000 ),
				'remote_inline'    => ! empty( $opts['remote_inline'] ),
				'limit'            => $limit,
				'must'             => $relevance['must'],
				'exclude'          => $relevance['exclude'],
				'exclude_bots'     => $relevance['exclude_bots'],
				'demote_bots'      => $relevance['demote_bots'],
			) + $time_opts + array(
				'idempotency_key' => (string) ( $opts['idempotency_key'] ?? '' ),
			);
			$remote      = Intelligence_Search_Remote::search( $query, $remote_opts, $foreground );

			foreach ( (array) ( $remote['foreground'] ?? array() ) as $lane ) {
				$all_results = array_merge( $all_results, (array) ( $lane['results'] ?? array() ) );
				$stats       = array_merge( $stats, (array) ( $lane['stats'] ?? array() ) );
			}
			if ( ! empty( $remote['results'] ) ) {
				$all_results = array_merge( $all_results, $remote['results'] );
			}
			if ( ! empty( $remote['stats'] ) ) {
				$stats = array_merge( $stats, $remote['stats'] );
			}
			if ( ! empty( $remote['operation'] ) ) {
				$remote_operation = $remote['operation'];
			}
		} else {
			foreach ( $foreground as $task ) {
				$lane        = $task();
				$all_results = array_merge( $all_results, (array) ( $lane['results'] ?? array() ) );
				$stats       = array_merge( $stats, (array) ( $lane['stats'] ?? array() ) );
			}
		}

		return self::finalize( $query, $opts, $all_results, $stats, $remote_operation ?? null, $exact_reference['diagnostic'] );
	}

	/**
	 * Resolve an unqualified exact URL through the read lane before federation.
	 *
	 * Search operators and result-filtering controls deliberately retain the
	 * ordinary search path. A single explicit source is passed through as the
	 * read override; multiple sources remain a federated search request.
	 *
	 * @param string              $query      Search query.
	 * @param array               $opts       Search options.
	 * @param string[]            $sources    Normalized source restriction.
	 * @param array<string,mixed> $operators  Normalized search operators.
	 * @param string              $agent_slug Agent scope.
	 * @param string              $server_key Context server restriction.
	 * @param bool                $include_remote Whether remote reads are allowed.
	 * @return array{result:array,stats:array,diagnostic:array}
	 */
	private static function exact_url_reference( string $query, array $opts, array $sources, array $operators, string $agent_slug, string $server_key, bool $include_remote ): array {
		$empty     = array(
			'result'     => array(),
			'stats'      => array(),
			'diagnostic' => array(),
		);
		$relevance = self::normalize_relevance_controls( $opts );
		if (
			empty( $query )
			|| ! empty( $operators )
			|| count( $sources ) > 1
			|| ! empty( $relevance['must'] )
			|| ! empty( $relevance['exclude'] )
			|| ! empty( $relevance['exclude_bots'] )
			|| ! empty( $relevance['demote_bots'] )
			|| ! empty( array_filter( self::time_options( $opts ) ) )
			|| ! class_exists( 'Intelligence_Read' )
			|| ! class_exists( 'Intelligence_Read_Ref_Parser' )
			|| ! Intelligence_Read_Ref_Parser::looks_like_url( $query )
			|| ( ! $include_remote && ! Intelligence_Read_Ref_Parser::is_local_url( $query ) )
			|| ( ! $include_remote && ! empty( $sources ) && 'wiki' !== (string) $sources[0] )
		) {
			return $empty;
		}
		$source = (string) ( $sources[0] ?? '' );
		if ( Intelligence_Read_Ref_Parser::is_local_url( $query ) && 'wiki' === $source ) {
			// Let the local URL parser derive the wiki ref instead of treating the URL as a forced slug.
			$source = '';
		}

		$envelope  = Intelligence_Read::run(
			array(
				'ref'        => $query,
				'source'     => $source,
				'agent_slug' => $agent_slug,
				'server_key' => $server_key,
			)
		);
		$hydration = is_array( $envelope['metadata']['_intelligence_read_hydration'] ?? null )
			? $envelope['metadata']['_intelligence_read_hydration']
			: array();
		if ( empty( $envelope['success'] ) || ! empty( $hydration['preview_only'] ) ) {
			return array(
				'result'     => array(),
				'stats'      => array(),
				'diagnostic' => self::exact_reference_diagnostic( 'fallback', $envelope ),
			);
		}

		$resolved       = is_array( $envelope['resolved'] ?? null ) ? $envelope['resolved'] : array();
		$source_type    = (string) ( $resolved['source'] ?? '' );
		$source_label   = (string) ( $resolved['source_label'] ?? $source_type );
		$logical_source = self::source_key( $source_label );
		$result         = Intelligence_Search_Result::build(
			array(
				'source_type'  => $source_type,
				'source_label' => $source_label,
				'id'           => (string) ( $resolved['id'] ?? '' ),
				'read_ref'     => (string) ( $envelope['ref'] ?? $query ),
				'title'        => (string) ( $envelope['title'] ?? '' ),
				'snippet'      => (string) ( $envelope['body'] ?? '' ),
				'permalink'    => ! empty( $resolved['url'] ) ? (string) $resolved['url'] : $query,
				'timestamp'    => (string) ( $envelope['timestamp'] ?? '' ),
				'score'        => 1.0,
				'access'       => is_array( $envelope['access'] ?? null ) ? $envelope['access'] : array(),
				'meta'         => array(
					'exact_reference' => true,
					'resolved_via'    => (string) ( $resolved['via'] ?? '' ),
				),
			)
		);
		$stat           = array(
			'count' => 1,
			'error' => '',
			'label' => $source_label,
		);
		if ( '' !== $source_type && $logical_source !== $source_type ) {
			$stat['capabilities'] = array(
				'backing_provider' => $source_type,
				'logical_source'   => $logical_source,
			);
		}

		return array(
			'result'     => $result,
			'stats'      => array( $logical_source => $stat ),
			'diagnostic' => self::exact_reference_diagnostic( 'resolved', $envelope ),
		);
	}

	/** Convert a human source label into a stable, provider-neutral stats key. */
	private static function source_key( string $source ): string {
		$key = strtolower( preg_replace( '/[^a-z0-9]+/i', '-', trim( $source ) ) );
		return trim( $key, '-' );
	}

	/**
	 * Build an additive, provider-neutral record of an exact-reference attempt.
	 *
	 * @param string $outcome  resolved or fallback.
	 * @param array  $envelope Read envelope.
	 * @return array<string,string>
	 */
	private static function exact_reference_diagnostic( string $outcome, array $envelope ): array {
		$resolved = is_array( $envelope['resolved'] ?? null ) ? $envelope['resolved'] : array();
		$provider = (string) ( $resolved['source'] ?? '' );
		return array(
			'severity' => 'info',
			'code'     => 'exact_reference_' . $outcome,
			'provider' => $provider,
			'message'  => 'resolved' === $outcome
				? 'Exact URL resolved through the read lane before federated search.'
				: 'Exact URL could not be resolved through the read lane; federated search continued.',
		);
	}

	/** @return array{after:string,before:string,since:string,until:string,timeframe:string} */
	private static function time_options( array $opts ): array {
		return array(
			'after'     => (string) ( $opts['after'] ?? '' ),
			'before'    => (string) ( $opts['before'] ?? '' ),
			'since'     => (string) ( $opts['since'] ?? '' ),
			'until'     => (string) ( $opts['until'] ?? '' ),
			'timeframe' => (string) ( $opts['timeframe'] ?? '' ),
		);
	}

	/** Apply the canonical post-lane response contract to synchronous and resumed remote results. */
	public static function finalize( string $query, array $opts, array $results, array $stats, ?array $remote_operation = null, array $diagnostic = array() ): array {
		$limit      = max( 1, (int) ( $opts['limit'] ?? 20 ) );
		$agent_slug = (string) ( $opts['agent_slug'] ?? '' );
		$debug_plan = ! empty( $opts['debug_plan'] );
		$relevance  = self::normalize_relevance_controls( $opts );
		$window     = Intelligence_Search_Window::resolve(
			array_intersect_key( $opts, array_flip( array( 'after', 'before', 'since', 'until', 'timeframe' ) ) )
		);

		// Final post-filter safety net — catches results any lane returned
		// despite push-down (or providers that ignored our date params).
		$results = Intelligence_Search_Window::filter( $results, $window );

		$filtered = self::apply_relevance_controls( $results, $relevance, $debug_plan );
		if ( ! empty( $filtered['stats'] ) ) {
			$stats['_relevance'] = $filtered['stats'];
		}

		$ranked = self::rank( $filtered['results'], $query, $relevance, $debug_plan );
		if ( count( $ranked ) > $limit ) {
			$ranked = array_slice( $ranked, 0, $limit );
		}

		/**
		 * Filter the final search result payload.
		 *
		 * @since 1.0.0
		 *
		 * @param array  $payload Full response payload.
		 * @param string $query   Original query.
		 * @param array  $opts    Options.
		 */
		$payload             = array(
			'success' => self::has_successful_search_or_no_failure( $stats, ! empty( $ranked ) ),
			'query'   => $query,
			'results' => $ranked,
			'stats'   => $stats,
		);
		$source_dispositions = self::source_dispositions( $opts, $results, $stats );
		if ( ! empty( $source_dispositions ) ) {
			$payload['source_dispositions'] = $source_dispositions;
		}
		if ( null !== $remote_operation ) {
			$payload['remote_operation'] = $remote_operation;
		}
		if ( ! empty( $diagnostic ) ) {
			$payload['diagnostics'] = array( $diagnostic );
		}

		if ( class_exists( 'Intelligence_Provider_Diagnostics' ) ) {
			$payload = Intelligence_Provider_Diagnostics::attach(
				$payload,
				Intelligence_Provider_Diagnostics::from_search_response( $payload )
			);
		}

		if ( Intelligence_Search_Window::is_active( $window ) ) {
			$payload['window'] = $window;
		}

		if ( class_exists( 'Intelligence_Corpus_Governance' ) ) {
			Intelligence_Corpus_Governance::record_event(
				'retrieval_query',
				array(
					'query'      => $query,
					'agent_slug' => $agent_slug,
					'counts'     => array(
						'results' => count( $ranked ),
					),
					// Conversation titles and refs are owner-only, not site-wide audit data.
					'documents'  => array_filter( $ranked, static fn( array $result ): bool => 'conversations' !== ( $result['source_type'] ?? '' ) ),
				)
			);
		}

		// @phpstan-ignore-next-line CI fallback stubs omit WordPress' variadic apply_filters signature.
		$payload = apply_filters(
			'intelligence_search_result',
			$payload,
			$query,
			$opts
		);

		return self::reconcile_exact_reference_projections( $payload );
	}

	/**
	 * Project persisted subscription intent separately from opportunistic providers.
	 *
	 * Provider execution is intentionally aggregated by server/provider, not
	 * subscription. A subscription is therefore only marked matched when a
	 * normalized result directly identifies its configured target. When no result
	 * does, the generic retrieval outcome remains visible without claiming that a
	 * provider-wide hit came from a particular subscription.
	 *
	 * @return array<int,array<string,string>>
	 */
	private static function source_dispositions( array $opts, array $results, array $stats = array() ): array {
		if ( isset( $opts['include_remote'] ) && ! $opts['include_remote'] ) {
			return array();
		}
		if ( ! class_exists( 'Intelligence_Sources' ) ) {
			return array();
		}

		$subscriptions = Intelligence_Sources::configured_subscriptions( (string) ( $opts['agent_slug'] ?? '' ) );
		$sources       = array_filter( (array) ( $opts['sources'] ?? array() ) );
		$scope         = self::normalize_source_scopes( $sources );
		$providers     = array_flip( (array) $scope['sources'] );
		$out           = array();
		foreach ( $subscriptions as $subscription ) {
			$provider = (string) $subscription['provider'];
			$type     = (string) $subscription['type'];
			$target   = (string) $subscription['target'];
			if ( '' === $provider || '' === $type || '' === $target || ( ! empty( $providers ) && ! isset( $providers[ $provider ] ) ) || ! self::subscription_in_scope( $provider, $target, $sources ) ) {
				continue;
			}
			$disposition = self::subscription_matched( $provider, $type, $target, $results )
				? array( 'disposition' => 'matched' )
				: self::subscription_retrieval_disposition( $provider, $results, $stats );
			$out[]       = array(
				'provider' => $provider,
				'type'     => $type,
				'target'   => $target,
				'coverage' => 'subscription',
			) + $disposition;
			if ( 25 === count( $out ) ) {
				break;
			}
		}
		return $out;
	}

	/** Whether an explicit provider target scope selects this subscription. */
	private static function subscription_in_scope( string $provider, string $target, array $sources ): bool {
		$targets          = array();
		$canonical_target = 'slack' === $provider ? ltrim( $target, '#' ) : $target;
		foreach ( $sources as $source ) {
			$source = trim( (string) $source );
			if ( '' === $source ) {
				continue;
			}
			if ( strtolower( $source ) === strtolower( $provider ) ) {
				return true;
			}
			if ( '#' === $source[0] && 'slack' === $provider ) {
				$targets[] = ltrim( $source, '#' );
			}
			if ( preg_match( '/^' . preg_quote( $provider, '/' ) . '[:\\/](.+)$/i', $source, $matches ) ) {
				$scope     = trim( (string) $matches[1] );
				$targets[] = 'slack' === $provider ? ltrim( $scope, '#' ) : $scope;
			}
		}

		return empty( $targets ) || in_array( $canonical_target, $targets, true );
	}

	/** Map provider-neutral retrieval evidence onto unobserved subscription intent. */
	private static function subscription_retrieval_disposition( string $provider, array $results, array $stats ): array {
		foreach ( $results as $result ) {
			if ( is_array( $result ) && (string) ( $result['source_type'] ?? '' ) === $provider ) {
				return array( 'disposition' => 'not-observed' );
			}
		}

		$provider_stats = array();
		foreach ( $stats as $key => $stat ) {
			if ( ! is_array( $stat ) ) {
				continue;
			}
			$stat_provider = str_contains( (string) $key, '/' ) ? substr( (string) $key, strrpos( (string) $key, '/' ) + 1 ) : (string) $key;
			if ( $provider === $stat_provider ) {
				$provider_stats[] = $stat;
			}
		}

		if ( empty( $provider_stats ) ) {
			return array( 'disposition' => 'not-observed' );
		}

		$executed_stats = array_filter(
			$provider_stats,
			static fn( array $stat ): bool => empty( $stat['skipped'] )
				&& empty( $stat['skip_reason'] )
				&& empty( $stat['unmatched'] )
				&& empty( $stat['pending'] )
				&& empty( $stat['timed_out'] )
				&& 'timeout_budget' !== (string) ( $stat['failure_class'] ?? '' )
		);
		foreach ( $executed_stats as $stat ) {
			if ( '' === (string) ( $stat['error'] ?? '' ) && 0 === (int) ( $stat['count'] ?? 0 ) ) {
				return array( 'disposition' => 'searched-zero' );
			}
			if ( '' === (string) ( $stat['error'] ?? '' ) && 0 < (int) ( $stat['count'] ?? 0 ) ) {
				return array( 'disposition' => 'not-observed' );
			}
		}
		foreach ( $provider_stats as $stat ) {
			if ( in_array( (string) ( $stat['failure_class'] ?? '' ), array( 'auth_access', 'authentication', 'authorization' ), true ) ) {
				return array( 'disposition' => 'authentication-required' );
			}
			if ( ! empty( $stat['timed_out'] ) || 'timeout_budget' === (string) ( $stat['failure_class'] ?? '' ) ) {
				return array( 'disposition' => 'timed-out' );
			}
			if ( ! empty( $stat['unmatched'] ) || 'no-text-search' === (string) ( $stat['error'] ?? '' ) ) {
				return array( 'disposition' => 'provider-unavailable' );
			}
		}
		foreach ( $executed_stats as $stat ) {
			if ( '' !== (string) ( $stat['error'] ?? '' ) ) {
				return array( 'disposition' => 'transport-failed' );
			}
		}
		foreach ( $provider_stats as $stat ) {
			if ( ! empty( $stat['pending'] ) ) {
				return array( 'disposition' => 'pending' );
			}
		}
		foreach ( $provider_stats as $stat ) {
			if ( ! empty( $stat['skipped'] ) || ! empty( $stat['skip_reason'] ) ) {
				return array(
					'disposition' => 'skipped',
					'reason'      => (string) ( $stat['skip_reason'] ?? $stat['reason'] ?? 'routing_skip' ),
				);
			}
		}

		return array( 'disposition' => 'transport-failed' );
	}

	/** Whether a normalized result directly identifies this subscription target. */
	private static function subscription_matched( string $provider, string $type, string $target, array $results ): bool {
		foreach ( $results as $result ) {
			if ( ! is_array( $result ) || (string) ( $result['source_type'] ?? '' ) !== $provider ) {
				continue;
			}
			$value = $result['meta'][ $type ] ?? null;
			if ( is_scalar( $value ) && $target === (string) $value ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Keep exact-reference source identity canonical after consumer filters run.
	 *
	 * A consumer can relabel a backing provider's result and synthesize a
	 * `provider:label` stat. Exact reads already project the logical source with
	 * explicit backing provenance, so retain that canonical entry rather than
	 * presenting both identities. Ordinary qualified provider scopes are left
	 * intact because this only applies when the matching exact projection exists.
	 */
	private static function reconcile_exact_reference_projections( array $payload ): array {
		$stats     = is_array( $payload['stats'] ?? null ) ? $payload['stats'] : array();
		$providers = is_array( $payload['providers'] ?? null ) ? $payload['providers'] : array();

		foreach ( (array) ( $payload['results'] ?? array() ) as $result ) {
			if ( ! is_array( $result ) || empty( $result['meta']['exact_reference'] ) ) {
				continue;
			}

			$backing_source = (string) ( $result['source_type'] ?? '' );
			$logical_source = self::source_key( (string) ( $result['source_label'] ?? '' ) );
			$pseudo_source  = $backing_source . ':' . $logical_source;
			$stat           = $stats[ $logical_source ] ?? array();
			if (
				'' === $backing_source
				|| '' === $logical_source
				|| ! is_array( $stat )
				|| (string) ( $stat['capabilities']['backing_provider'] ?? '' ) !== $backing_source
			) {
				continue;
			}

			unset( $stats[ $pseudo_source ] );
			$has_canonical_provider = ! empty(
				array_filter(
					$providers,
					static fn( $provider ): bool => is_array( $provider )
					&& (string) ( $provider['provider'] ?? '' ) === $logical_source
					&& (string) ( $provider['capabilities']['backing_provider'] ?? '' ) === $backing_source
				)
			);
			if ( $has_canonical_provider ) {
				$providers = array_values(
					array_filter(
						$providers,
						static fn( $provider ): bool => ! is_array( $provider ) || (string) ( $provider['provider'] ?? '' ) !== $pseudo_source
					)
				);
			}
		}

		$payload['stats']     = $stats;
		$payload['providers'] = $providers;
		return $payload;
	}

	/**
	 * A zero-result search is successful when a selected lane searched and found
	 * nothing. It is not successful when every selected lane failed before search.
	 *
	 * @param array $stats Search lane statistics.
	 * @param bool  $has_evidence Whether at least one ranked result survived final filtering.
	 * @return bool Whether remote federation completed when it failed, or another lane completed without failures.
	 */
	private static function has_successful_search_or_no_failure( array $stats, bool $has_evidence = false ): bool {
		$has_success        = false;
		$has_failure        = false;
		$has_remote_success = false;
		$has_remote_failure = false;
		$ability_slugs      = self::ability_slugs();

		foreach ( $stats as $key => $info ) {
			if ( ! is_array( $info ) || str_ends_with( (string) $key, ':operators' ) ) {
				continue;
			}

			$skipped   = ! empty( $info['skipped'] )
				|| ! empty( $info['skip_reason'] )
				|| ! empty( $info['pending'] );
			$error     = (string) ( $info['error'] ?? '' );
			$is_remote = self::is_remote_stat( (string) $key, $info, $ability_slugs );
			if ( ! $skipped && ( (int) ( $info['count'] ?? 0 ) > 0 || ! empty( $info['results'] ) ) && $is_remote ) {
				// A provider that returned evidence is partially successful even if
				// a sibling search tool exhausted its timeout budget.
				$has_remote_success = true;
			}

			if ( '' === $error ) {
				if ( ! $skipped ) {
					$has_success = true;
					if ( $is_remote ) {
						$has_remote_success = true;
					}
				}
				continue;
			}

			if ( empty( $info['silent'] ) ) {
				$has_failure = true;
				if ( $is_remote ) {
					$has_remote_failure = true;
				}
			}
		}

		// An unscoped search also completes local lanes. Local zero hits are not
		// evidence that the requested remote federation completed successfully.
		if ( $has_remote_failure ) {
			return $has_remote_success || $has_evidence;
		}

		return $has_success || ! $has_failure;
	}

	/**
	 * Whether a stats entry belongs to the remote MCP federation.
	 *
	 * @param string[] $ability_slugs Discovered first-party ability slugs.
	 */
	private static function is_remote_stat( string $key, array $info, array $ability_slugs ): bool {
		if ( str_contains( $key, '/' ) || str_ends_with( $key, ':status' ) || ! empty( $info['server'] ) ) {
			return true;
		}

		return ! in_array( $key, self::LOCAL_SOURCES, true )
			&& ! in_array( $key, $ability_slugs, true )
			&& ! str_starts_with( $key, '_' );
	}

	/**
	 * Normalize ad-hoc source scopes into provider filters and operators.
	 *
	 * Allows callers to name provider-native scopes directly without persisting
	 * them as Intelligence source subscriptions. Examples:
	 *   - `#general` => provider `slack`, channel operator `#general`
	 *   - `slack:#general` => provider `slack`, channel operator `#general`
	 *   - `github:example-org/example-repo` => provider `github`, channel operator `example-org/example-repo`
	 *   - `linear:ENG` => provider `linear`, channel operator `ENG`
	 *
	 * @param string[] $sources Raw source tokens.
	 * @return array{sources:string[],operators:array<string,string[]>}
	 */
	public static function normalize_source_scopes( array $sources ): array {
		$normalized = array();
		$operators  = array();

		foreach ( $sources as $source ) {
			$source = trim( (string) $source );
			if ( '' === $source ) {
				continue;
			}

			if ( str_starts_with( $source, '#' ) ) {
				$normalized[]           = 'slack';
				$operators['channel'][] = $source;
				continue;
			}

			if ( preg_match( '/^([A-Za-z][A-Za-z0-9_-]*)[:\/](.+)$/', $source, $matches ) ) {
				$provider = strtolower( (string) $matches[1] );
				$scope    = trim( (string) $matches[2] );
				if ( '' !== $scope ) {
					$normalized[]           = $provider;
					$operators['channel'][] = $scope;
					continue;
				}
			}

			$normalized[] = $source;
		}

		return array(
			'sources'   => array_values( array_unique( $normalized ) ),
			'operators' => array_map(
				static fn( array $values ): array => array_values( array_unique( array_filter( $values ) ) ),
				$operators
			),
		);
	}

	/**
	 * Merge operator values, preserving existing caller-provided filters.
	 *
	 * @param array<string,mixed>    $base Base operator map.
	 * @param array<string,string[]> $extra Extra operator values.
	 * @return array<string,mixed>
	 */
	private static function merge_operator_inputs( array $base, array $extra ): array {
		foreach ( $extra as $key => $values ) {
			if ( empty( $values ) ) {
				continue;
			}

			$existing = $base[ $key ] ?? array();
			if ( ! is_array( $existing ) ) {
				$existing = array( (string) $existing );
			}

			$base[ $key ] = array_values( array_unique( array_merge( $existing, $values ) ) );
		}

		return $base;
	}

	/**
	 * Short slugs of all discovered search abilities (e.g. ['youtube']).
	 *
	 * Used at dispatch time to split the user's `--in=` list into local /
	 * abilities / remote buckets without the abilities lane ever learning
	 * about specific providers.
	 *
	 * @return string[]
	 */
	private static function ability_slugs(): array {
		if ( ! class_exists( 'Intelligence_Search_Abilities' ) ) {
			return array();
		}

		$discovered = Intelligence_Search_Abilities::discover();
		// A conversation-only query must never fall through to an MCP provider
		// just because no local conversation store is configured.
		$slugs = array( 'conversations' );
		foreach ( $discovered as $candidate ) {
			if ( ! empty( $candidate['slug'] ) ) {
				$slugs[] = (string) $candidate['slug'];
			}
		}
		return array_values( array_unique( $slugs ) );
	}

	/**
	 * Rank merged results.
	 *
	 * Scoring for v1 — simple, transparent, no embeddings:
	 *   final = base_score * recency_weight * source_weight
	 *
	 * recency_weight: decays linearly over 180 days down to 0.5. Older = 0.5.
	 * source_weight: 1.0 for local (wiki/memory), 0.9 for everything
	 *                else (remote MCP + first-party abilities). Slightly
	 *                favors local since it's curated/high-signal.
	 *
	 * @param array[] $results Merged results.
	 * @param string  $query   Query (unused in v1, kept for future term-frequency boost).
	 * @return array[] Sorted by final score desc.
	 */
	private static function rank( array $results, string $query, array $relevance = array(), bool $debug = false ): array {
		unset( $query );

		$now = time();

		foreach ( $results as &$r ) {
			$base = isset( $r['score'] ) ? (float) $r['score'] : 0.5;

			$recency = 0.75; // Neutral.
			if ( ! empty( $r['timestamp'] ) ) {
				$ts = strtotime( (string) $r['timestamp'] );
				if ( $ts ) {
					$age_days = max( 0.0, ( $now - $ts ) / 86400.0 );
					$recency  = max( 0.5, 1.0 - ( $age_days / 180.0 ) * 0.5 );
				}
			}

			$source_weight = in_array( (string) ( $r['source_type'] ?? '' ), self::LOCAL_SOURCES, true ) ? 1.0 : 0.9;
			$bot_weight    = 1.0;
			$botish        = self::is_botish_result( $r );
			if ( ! empty( $relevance['demote_bots'] ) && $botish ) {
				$bot_weight = 0.35;
			}

			$r['score'] = round( max( 0.0, min( 1.0, $base * $recency * $source_weight * $bot_weight ) ), 4 );

			if ( $debug ) {
				$r['meta']['ranking_reasons'] = array(
					'base_score'     => $base,
					'recency_weight' => round( $recency, 4 ),
					'source_weight'  => $source_weight,
					'bot_weight'     => $bot_weight,
					'botish'         => $botish,
				);
			}
		}
		unset( $r );

		usort(
			$results,
			static function ( $a, $b ) {
				$sa = $a['score'] ?? 0.0;
				$sb = $b['score'] ?? 0.0;
				if ( $sa === $sb ) {
					return 0;
				}
				return ( $sa < $sb ) ? 1 : -1;
			}
		);

		return $results;
	}

	/**
	 * Normalize generic post-search relevance controls.
	 *
	 * @param array $opts Search options.
	 * @return array{must:string[],exclude:string[],exclude_bots:bool,demote_bots:bool}
	 */
	private static function normalize_relevance_controls( array $opts ): array {
		return array(
			'must'         => self::normalize_terms( $opts['must'] ?? array() ),
			'exclude'      => self::normalize_terms( $opts['exclude'] ?? array() ),
			'exclude_bots' => ! empty( $opts['exclude_bots'] ),
			'demote_bots'  => ! empty( $opts['demote_bots'] ),
		);
	}

	/**
	 * Apply required-term, exclusion, and bot exclusion controls after normalization.
	 *
	 * @param array[] $results   Normalized results.
	 * @param array   $relevance Normalized controls.
	 * @param bool    $debug     Whether to preserve drop diagnostics.
	 * @return array{results:array[],stats:array<string,mixed>}
	 */
	private static function apply_relevance_controls( array $results, array $relevance, bool $debug = false ): array {
		$stats = array(
			'input_count'         => count( $results ),
			'required_terms'      => $relevance['must'] ?? array(),
			'excluded_terms'      => $relevance['exclude'] ?? array(),
			'exclude_bots'        => ! empty( $relevance['exclude_bots'] ),
			'demote_bots'         => ! empty( $relevance['demote_bots'] ),
			'dropped_count'       => 0,
			'dropped_by_reason'   => array(),
			'dropped_diagnostics' => array(),
		);

		$filtered = array();
		foreach ( $results as $result ) {
			$text = self::result_search_text( $result );
			$drop = '';

			foreach ( (array) ( $relevance['must'] ?? array() ) as $term ) {
				if ( ! self::contains_term( $text, $term ) ) {
					$drop = 'missing_must';
					break;
				}
			}

			if ( '' === $drop ) {
				foreach ( (array) ( $relevance['exclude'] ?? array() ) as $term ) {
					if ( self::contains_term( $text, $term ) ) {
						$drop = 'excluded_term';
						break;
					}
				}
			}

			if ( '' === $drop && ! empty( $relevance['exclude_bots'] ) && self::is_botish_result( $result ) ) {
				$drop = 'botish';
			}

			if ( '' !== $drop ) {
				++$stats['dropped_count'];
				$stats['dropped_by_reason'][ $drop ] = (int) ( $stats['dropped_by_reason'][ $drop ] ?? 0 ) + 1;
				if ( $debug ) {
					$stats['dropped_diagnostics'][] = array(
						'id'     => (string) ( $result['id'] ?? '' ),
						'source' => (string) ( $result['source_type'] ?? '' ),
						'title'  => (string) ( $result['title'] ?? '' ),
						'reason' => $drop,
					);
				}
				continue;
			}

			$filtered[] = $result;
		}

		$stats['output_count'] = count( $filtered );
		if ( empty( $stats['required_terms'] ) && empty( $stats['excluded_terms'] ) && ! $stats['exclude_bots'] && ! $stats['demote_bots'] ) {
			return array(
				'results' => $filtered,
				'stats'   => array(),
			);
		}
		if ( ! $debug ) {
			unset( $stats['dropped_diagnostics'] );
		}

		return array(
			'results' => $filtered,
			'stats'   => $stats,
		);
	}

	/**
	 * Normalize a scalar/list of terms into unique lowercase-insensitive tokens.
	 *
	 * @param mixed $raw Raw terms.
	 * @return string[]
	 */
	private static function normalize_terms( $raw ): array {
		$terms = array();
		foreach ( (array) $raw as $value ) {
			foreach ( explode( ',', (string) $value ) as $term ) {
				$term = trim( $term, " \t\n\r\0\x0B\"'" );
				if ( '' !== $term ) {
					$terms[] = $term;
				}
			}
		}

		return array_values( array_unique( $terms ) );
	}

	/**
	 * Build searchable text from display fields and scalar metadata.
	 *
	 * @param array $result Normalized result.
	 * @return string
	 */
	private static function result_search_text( array $result ): string {
		$parts = array(
			(string) ( $result['source_type'] ?? '' ),
			(string) ( $result['source_label'] ?? '' ),
			(string) ( $result['title'] ?? '' ),
			(string) ( $result['snippet'] ?? '' ),
			(string) ( $result['permalink'] ?? '' ),
		);

		$append_scalars = static function ( $value ) use ( &$parts, &$append_scalars ): void {
			if ( is_scalar( $value ) ) {
				$parts[] = (string) $value;
				return;
			}
			if ( is_array( $value ) ) {
				foreach ( $value as $nested ) {
					$append_scalars( $nested );
				}
			}
		};

		$append_scalars( $result['meta'] ?? array() );
		$append_scalars( $result['access'] ?? array() );

		return implode( ' ', $parts );
	}

	/**
	 * Case-insensitive substring match for user-provided terms/exact phrases.
	 *
	 * @param string $text Searchable result text.
	 * @param string $term Term or exact phrase.
	 * @return bool
	 */
	private static function contains_term( string $text, string $term ): bool {
		return false !== stripos( $text, $term );
	}

	/**
	 * Heuristic bot/noisy mirror detection from generic fields and metadata.
	 *
	 * @param array $result Normalized result.
	 * @return bool
	 */
	private static function is_botish_result( array $result ): bool {
		$meta = is_array( $result['meta'] ?? null ) ? $result['meta'] : array();

		foreach ( array( 'is_bot', 'bot', 'bot_message' ) as $key ) {
			if ( ! empty( $meta[ $key ] ) ) {
				return true;
			}
		}

		foreach ( array( 'bot_id', 'app_id' ) as $key ) {
			if ( ! empty( $meta[ $key ] ) ) {
				return true;
			}
		}

		$container = implode(
			' ',
			array_filter(
				array(
					(string) ( $result['source_type'] ?? '' ),
					(string) ( $result['source_label'] ?? '' ),
					(string) ( $result['title'] ?? '' ),
					isset( $meta['channel'] ) && is_scalar( $meta['channel'] ) ? (string) $meta['channel'] : '',
					isset( $meta['room'] ) && is_scalar( $meta['room'] ) ? (string) $meta['room'] : '',
					isset( $meta['conversation'] ) && is_scalar( $meta['conversation'] ) ? (string) $meta['conversation'] : '',
					isset( $meta['list'] ) && is_scalar( $meta['list'] ) ? (string) $meta['list'] : '',
					isset( $meta['queue'] ) && is_scalar( $meta['queue'] ) ? (string) $meta['queue'] : '',
				)
			)
		);
		if ( preg_match( '/(^|[\s#@_\/-])(bots?|robot|mirror|logs?)([\s_\/-]|$)/i', $container ) ) {
			return true;
		}

		$actor = '';
		foreach ( array( 'username', 'user', 'author', 'from', 'sender', 'by' ) as $key ) {
			if ( isset( $meta[ $key ] ) && is_scalar( $meta[ $key ] ) ) {
				$actor .= ' ' . (string) $meta[ $key ];
			}
		}

		return (bool) preg_match( '/(^|[^a-z0-9])([a-z0-9._-]*bot|bot-[a-z0-9._-]*)([^a-z0-9]|$)/i', $actor );
	}

	/**
	 * Intersect restrict list with allowed, returning allowed if restrict is empty.
	 *
	 * @param string[] $restrict User-supplied slugs.
	 * @param string[] $allowed  Known slugs.
	 * @return string[]
	 */
	private static function intersect_or_all( array $restrict, array $allowed ): array {
		if ( empty( $restrict ) ) {
			return $allowed;
		}
		return array_values( array_intersect( $allowed, $restrict ) );
	}
}
