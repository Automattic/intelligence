<?php
/**
 * Intelligence — WP-CLI Command
 *
 * CLI surface for Intelligence agent abilities. Each subcommand delegates
 * to the corresponding wp_register_ability() execute callback.
 *
 * @package Intelligence\Cli
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-intelligence-cli-output.php';

if ( ! class_exists( 'Intelligence_Source_Inventory' ) ) {
	require_once __DIR__ . '/../class-intelligence-source-inventory.php';
}

if ( ! class_exists( 'Intelligence_Provider_Diagnostics' ) ) {
	require_once __DIR__ . '/../class-intelligence-provider-diagnostics.php';
}

/**
 * Intelligence — personal intelligence agent.
 *
 * ## EXAMPLES
 *
 *     # Federated search across wiki, memory, and remote sources
 *     wp intelligence search "code reviews" --in=github,wiki
 *
 *     # Enable Intelligence on your agent (created if you have none)
 *     wp intelligence setup --team="Platform" --role="Developer"
 *
 *     # View or update config
 *     wp intelligence config
 *     wp intelligence config set --team=Platform --role=Developer
 *
 *     # Manage data source subscriptions
 *     wp intelligence sources list
 *     wp intelligence sources add slack channel team-updates
 *     wp intelligence sources remove slack channel team-updates
 *     wp intelligence sources import --json='[{"provider":"slack","type":"channel","target":"team-updates"}]'
 *
 *     # Auto-discover config from context server
 *     wp intelligence discover
 */
class Intelligence_Command {
	// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing,Squiz.ControlStructures.ControlSignature.NewlineAfterOpenBrace

	/**
	 * Discover knowledge across wiki, memory, and configured MCP data sources.
	 *
	 * One query searches every place the agent knows things. Results come back
	 * ranked into a single list tagged by source. To retrieve a known local wiki
	 * article without source discovery, use `wp intelligence wiki search <query>`
	 * or `wp intelligence wiki read <slug>`.
	 *
	 * ## OPTIONS
	 *
	 * <query>
	 * : Search query.
	 *
	 * [--in=<sources>]
	 * : Scope to specific sources (comma-separated). Local: wiki, memory.
	 *   Remote: any configured provider (zendesk, slack, linear, github, ...).
	 *   Abilities: any first-party search ability short slug (youtube, ...).
	 *   Provider scopes may be named directly with `provider:target`.
	 *   Slack channels may also use `#channel` shorthand.
	 *   Omit for all sources.
	 *
	 * [--local]
	 * : Skip external sources; search the broader local wiki/memory scope only.
	 *   Disables remote MCP providers AND first-party abilities (which hit
	 *   external APIs). Use `wp intelligence wiki search <query>` when the
	 *   intended target is a known wiki article.
	 *
	 * [--limit=<n>]
	 * : Max results.
	 * ---
	 * default: 10
	 * ---
	 *
	 * [--exhaustive]
	 * : Probe every selected provider even when fresh health evidence marks it unavailable,
	 *   and follow provider-declared continuation cursors where supported.
	 *
	 * [--max-pages=<n>]
	 * : Maximum pages per provider tool during --exhaustive search.
	 * ---
	 * default: 10
	 * ---
	 *
	 * [--save=<name>]
	 * : Save normalized research results as a durable result set scoped to this agent and user.
	 *
	 * [--since=<duration>]
	 * : Lower time bound (lookback window). Accepts relative durations (7d,
	 *   2w, 3m, 1y, 30s, 12h), keyword shortcuts (yesterday, today), or
	 *   canned keys (last_24h, last_week, last_month, last_quarter, last_year).
	 *
	 * [--until=<duration>]
	 * : Upper time bound, paired with --since. Same input shapes as --since.
	 *
	 * [--after=<date>]
	 * : Absolute lower bound. Accepts ISO-8601 (2026-01-01) or any
	 *   parseable date. Takes precedence over --since.
	 *
	 * [--before=<date>]
	 * : Absolute upper bound. Takes precedence over --until.
	 *
	 * [--timeframe=<key>]
	 * : Canned time range. Shortcut for --since=<same-key>.
	 * ---
	 * options:
	 *   - last_hour
	 *   - last_24h
	 *   - last_day
	 *   - yesterday
	 *   - last_week
	 *   - last_month
	 *   - last_quarter
	 *   - last_year
	 * ---
	 *
	 * [--from=<author>]
	 * : Filter by author / sender. Comma-separated for multiple. Each
	 *   provider's translator decides how to apply this — Slack rewrites
	 *   it as `from:<value>`; other providers may map it to `author:` or
	 *   ignore it. Operators that no translator claims for a given
	 *   provider surface in stats as `<provider>:operators.unmatched`.
	 *
	 * [--assignee=<assignee>]
	 * : Filter by assigned owner. This is distinct from `--from`, which
	 *   identifies an author or sender. Translator-defined.
	 *
	 * [--team=<team>]
	 * : Filter by owning team. This is distinct from `--in-channel`, which
	 *   scopes a channel, room, repository, or project. Translator-defined.
	 *
	 * [--in-channel=<channel>]
	 * : Filter by channel / room / repo / project. Comma-separated for
	 *   multiple. The Intelligence CLI never knows which providers exist;
	 *   `--in-channel` is rewritten to `in:<value>` for Slack and could
	 *   be rewritten to `repo:<value>` for a future GitHub translator.
	 *
	 * [--channel=<channel>]
	 * : Alias for `--in-channel`.
	 *
	 * [--thread=<url>]
	 * : Scope to a single conversation thread. Translators that don't
	 *   support thread scoping leave this unconsumed.
	 *
	 * [--has=<facet>]
	 * : Content facet (e.g. `link`, `image`, `file`). Translator-defined.
	 *
	 * [--state=<state>]
	 * : Issue/PR state filter (e.g. `open`, `closed`). Translator-defined.
	 *
	 * [--is=<facet>]
	 * : Boolean facet (e.g. `starred`, `archived`). Translator-defined.
	 *
	 * [--mentions=<user>]
	 * : Filter to messages mentioning a user. Translator-defined.
	 *
	 * [--agent=<slug>]
	 * : Agent slug. Auto-resolved if not specified.
	 *
	 * [--server=<key>]
	 * : Named context server (e.g. "example"). Omit for all.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * [--debug-plan]
	 * : Include remote search execution and normalization drop diagnostics.
	 *   Default output stays quiet unless this flag is present.
	 *
	 * [--must=<terms>]
	 * : Require every comma-separated term or exact phrase to appear in the normalized
	 *   result text. Example: --must="wc/v3/products/batch,variations attributes".
	 *
	 * [--exclude=<terms>]
	 * : Drop results whose source, title, snippet, URL, or metadata contains any
	 *   comma-separated term. Useful for omitting noisy channels like #alerts.
	 *
	 * [--exclude-bots]
	 * : Drop likely bot-authored messages and bot/noisy mirror channels.
	 *
	 * [--demote-bots]
	 * : Keep likely bot-authored/noisy mirror results, but rank them below human context.
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence search "jetpack map block"
	 *     wp intelligence search "data machine" --local
	 *     wp intelligence search "coordinates bug" --in=wiki,memory,zendesk
	 *     wp intelligence search "state of the word" --in=youtube
	 *     wp intelligence search "performance improvements" --format=json
	 *     wp intelligence search "llm wiki" --since=7d
	 *     wp intelligence search "checkout launch" --timeframe=last_month
	 *     wp intelligence search "release notes" --after=2026-01-01 --before=2026-02-01
	 *     wp intelligence search "old docs"     --after=2024-01-01 --until=1y
	 *     wp intelligence search "blocks slow" --in=slack --from=@jdoe --in-channel=#team-updates --since=14d
	 *     wp intelligence search "onboarding" --in=#general --since=14d
	 *     wp intelligence search "bug" --in=github:example-org/example-repo --since=14d
	 *     wp intelligence search "" --in=slack --in-channel=#team-updates --since=7d
	 *     wp intelligence search "WooCommerce REST API" --must="wc/v3/products/batch" --exclude-bots
	 *     wp intelligence search "variations attributes performance" --exclude="#alerts,logs" --demote-bots
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function search( $args, $assoc_args ) {
		$query = isset( $args[0] ) ? trim( (string) $args[0] ) : '';

		$sources = array();
		if ( ! empty( $assoc_args['in'] ) ) {
			$sources = array_filter( array_map( 'trim', explode( ',', (string) $assoc_args['in'] ) ) );
		}

		// --local disables all external lanes: remote MCP providers AND
		// first-party abilities (which hit external APIs — YouTube, etc.).
		$local_only        = isset( $assoc_args['local'] );
		$include_remote    = ! $local_only;
		$include_abilities = ! $local_only;
		$limit             = isset( $assoc_args['limit'] ) ? max( 1, (int) $assoc_args['limit'] ) : 10;
		$format            = $assoc_args['format'] ?? 'text';

		// Collect canonical operators. The CLI exposes a fixed surface
		// of generic operator flags; the actual translation to per-provider
		// query syntax happens deep in the search pipeline. Mapping below
		// is the only place the flag NAME → canonical OPERATOR NAME
		// conversion lives, and the only flag rename (`--in-channel` →
		// `channel`, because `--in` is already the source-restrict flag).
		$operator_flag_map = array(
			'from'       => 'from',
			'assignee'   => 'assignee',
			'team'       => 'team',
			'in-channel' => 'channel',
			'channel'    => 'channel',
			'thread'     => 'thread',
			'has'        => 'has',
			'state'      => 'state',
			'is'         => 'is',
			'mentions'   => 'mentions',
		);

		$operators = array();
		foreach ( $operator_flag_map as $flag => $canonical ) {
			if ( ! isset( $assoc_args[ $flag ] ) ) {
				continue;
			}
			$value = trim( (string) $assoc_args[ $flag ] );
			if ( '' === $value ) {
				continue;
			}
			$operators[ $canonical ] = $value;
		}

		// A bare `wp intelligence search` is meaningless. Either the
		// positional <query> or at least one operator flag must be set.
		// Empty-query + operators is the legit "show me everything from
		// Jane in #team-updates last week" shape.
		if ( '' === $query && empty( $operators ) ) {
			WP_CLI::error( 'Query or at least one operator (--from, --assignee, --team, --in-channel, --thread, ...) is required.' );
			return;
		}

		$research_single_source = isset( $assoc_args['exhaustive'] ) && 1 === count( $sources );
		$search_input           = array(
			'query'             => $query,
			'sources'           => $sources,
			'limit'             => $limit,
			// Ordinary federation keeps a balanced pool. A bounded research call
			// to one explicit source may use its full requested result capacity.
			'per_source'        => $research_single_source ? $limit : max( 5, (int) ceil( $limit / 2 ) ),
			'include_remote'    => $include_remote,
			'include_abilities' => $include_abilities,
			'agent_slug'        => $assoc_args['agent'] ?? '',
			'server'            => $assoc_args['server'] ?? '',
			'after'             => (string) ( $assoc_args['after'] ?? '' ),
			'before'            => (string) ( $assoc_args['before'] ?? '' ),
			'since'             => (string) ( $assoc_args['since'] ?? '' ),
			'until'             => (string) ( $assoc_args['until'] ?? '' ),
			'timeframe'         => (string) ( $assoc_args['timeframe'] ?? '' ),
			'operators'         => $operators,
			'must'              => self::csv_arg( $assoc_args['must'] ?? '' ),
			'exclude'           => self::csv_arg( $assoc_args['exclude'] ?? '' ),
			'exclude_bots'      => isset( $assoc_args['exclude-bots'] ),
			'demote_bots'       => isset( $assoc_args['demote-bots'] ),
			'debug_plan'        => isset( $assoc_args['debug-plan'] ),
			'exhaustive'        => isset( $assoc_args['exhaustive'] ),
			'max_pages'         => isset( $assoc_args['max-pages'] ) ? max( 1, (int) $assoc_args['max-pages'] ) : 10,
			'remote_inline'     => true,
		);

		if ( $include_remote && empty( $sources ) && empty( $assoc_args['server'] ) && 'json' !== $format ) {
			WP_CLI::log( 'Searching local and remote sources; providers that miss the deadline are reported as partial coverage.' );
		}

		if ( class_exists( 'Intelligence_Context_Client' ) ) {
			$result = Intelligence_Context_Client::without_cli_logs(
				static function () use ( $search_input ) {
					return Intelligence_SearchAbility::execute( $search_input );
				}
			);
		} else {
			$result = Intelligence_SearchAbility::execute( $search_input );
		}
		if ( ! empty( $assoc_args['save'] ) && ! empty( $result['success'] ) && class_exists( 'Intelligence_Search_Result_Sets' ) ) {
			$saved = Intelligence_Search_Result_Sets::save(
				(string) $assoc_args['save'],
				array(
					'query'      => $query,
					'options'    => $search_input,
					'results'    => (array) ( $result['results'] ?? array() ),
					'stats'      => (array) ( $result['stats'] ?? array() ),
					'provenance' => array( 'command' => 'intelligence search' ),
				),
				(string) ( $assoc_args['agent'] ?? '' )
			);
			if ( empty( $saved['success'] ) ) {
				WP_CLI::error( (string) $saved['error'] );
				return;
			}
			$result['saved_set'] = $saved['set']['name'];
		}

		if ( class_exists( 'Intelligence_Provider_Diagnostics' ) ) {
			$result = Intelligence_Provider_Diagnostics::attach(
				$result,
				Intelligence_Provider_Diagnostics::from_search_response( $result )
			);
		}
		self::attach_remote_operation_command( $result );
		self::render_search_response( $result, $format, isset( $assoc_args['debug-plan'] ), $query );
	}

	/**
	 * Reconnect to a remote search operation without dispatching a new search.
	 *
	 * @subcommand search-status
	 *
	 * ## OPTIONS
	 *
	 * <operation-id>
	 * : Remote operation ID returned by `wp intelligence search`.
	 *
	 * [--wait=<seconds>]
	 * : Poll for up to this many seconds. The maximum is 60; omit to read once.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--interval=<seconds>]
	 * : Seconds between reads while waiting.
	 * ---
	 * default: 1
	 * ---
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence search-status intelligence-search-...
	 *     wp intelligence search-status intelligence-search-... --wait=60
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function search_status( $args, $assoc_args ) {
		$operation_id = isset( $args[0] ) ? trim( (string) $args[0] ) : '';
		if ( '' === $operation_id ) {
			WP_CLI::error( 'An operation ID is required. Example: wp intelligence search-status <operation-id>' );
			return;
		}

		$wait_seconds = min( 60, max( 0, (int) ( $assoc_args['wait'] ?? 0 ) ) );
		$interval     = max( 1, (int) ( $assoc_args['interval'] ?? 1 ) );
		$deadline     = microtime( true ) + $wait_seconds;

		do {
			// Every read drains the remote operation for the remaining budget
			// (capped at the remote 20-second await window), so a pending result
			// costs no extra local sleep before the next read.
			$remaining = $deadline - microtime( true );
			$wait      = min( 20, (int) ceil( $remaining ) );
			$started   = microtime( true );
			$result    = Intelligence_Search_Remote_Workflow::status( $operation_id, $wait );
			if ( is_wp_error( $result ) ) {
				WP_CLI::error( $result->get_error_message() );
				return;
			}
			if ( ! self::has_pending_remote_operation( $result ) || microtime( true ) >= $deadline ) {
				break;
			}

			// A drain that consumed its wait budget paced the loop itself; only
			// a pending read that returned early owes the --interval pause.
			if ( microtime( true ) - $started < $wait ) {
				$remaining = $deadline - microtime( true );
				if ( 0 >= $remaining ) {
					break;
				}
				usleep( (int) ( min( $interval, $remaining ) * 1000000 ) );
			}
		} while ( true );

		self::attach_remote_operation_command( $result );
		self::render_search_response( $result, (string) ( $assoc_args['format'] ?? 'text' ), false, (string) ( $result['query'] ?? '' ) );
	}

	/** Render the shared normalized search response contract for search and status reads. */
	private static function render_search_response( array $result, string $format, bool $debug_plan, string $query ): void {

		if ( 'json' === $format ) {
			// @phpstan-ignore-next-line CI fallback stubs omit WordPress' optional JSON flags parameter.
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( ! empty( $result['error'] ) ) {
			WP_CLI::error( $result['error'] );
			return;
		}

		$results = $result['results'] ?? array();
		$stats   = $result['stats'] ?? array();
		$window  = is_array( $result['window'] ?? null ) ? $result['window'] : array();

		if ( empty( $results ) ) {
			$dispositions = (array) ( $result['source_dispositions'] ?? array() );
			if ( self::has_pending_remote_operation( $result ) ) {
				self::print_remote_operation( $result );
			} else {
				WP_CLI::log( self::search_empty_message( $query, $stats, $dispositions ) );
			}
			self::print_search_footer( (array) ( $result['providers'] ?? array() ), (array) ( $result['diagnostics'] ?? array() ), $stats, $window, $debug_plan, $query, $dispositions );
			if ( ! empty( $result['saved_set'] ) ) {
				WP_CLI::log( '— saved result set: ' . $result['saved_set'] );
			}
			return;
		}

		foreach ( $results as $i => $r ) {
			$label     = (string) ( $r['source_label'] ?? $r['source_type'] ?? '' );
			$title     = (string) ( $r['title'] ?? '(no title)' );
			$snippet   = (string) ( $r['snippet'] ?? '' );
			$permalink = (string) ( $r['permalink'] ?? '' );
			$read_ref  = (string) ( $r['read_ref'] ?? '' );
			$date      = '';
			if ( ! empty( $r['timestamp'] ) ) {
				$ts = strtotime( (string) $r['timestamp'] );
				if ( $ts ) {
					$date = gmdate( 'M j, Y', $ts );
				}
			}

			$header = sprintf( '%d. [%s] %s', $i + 1, $label, $title );
			if ( '' !== $date ) {
				$header .= '  (' . $date . ')';
			}

			WP_CLI::log( $header );

			if ( '' !== $snippet ) {
				WP_CLI::log( '   ' . $snippet );
			}
			if ( '' !== $permalink ) {
				WP_CLI::log( '   ' . $permalink );
			}
			if ( '' !== $read_ref && $read_ref !== $permalink ) {
				WP_CLI::log( '   read: ' . $read_ref );
			}
		}

		self::print_search_footer( (array) ( $result['providers'] ?? array() ), (array) ( $result['diagnostics'] ?? array() ), $stats, $window, $debug_plan, $query, (array) ( $result['source_dispositions'] ?? array() ) );
		if ( self::has_pending_remote_operation( $result ) ) {
			self::print_remote_operation( $result );
		}
		if ( ! empty( $result['saved_set'] ) ) {
			WP_CLI::log( '— saved result set: ' . $result['saved_set'] );
		}
	}

	/** Add an executable reconnect command to pending machine-readable CLI output. */
	private static function attach_remote_operation_command( array &$result ): void {
		$key       = isset( $result['remote_operation'] ) ? 'remote_operation' : 'operation';
		$operation = is_array( $result[ $key ] ?? null ) ? $result[ $key ] : array();
		$id        = self::remote_operation_poll_id( $operation );
		if ( '' === $id || empty( $operation['reconnectable'] ) ) {
			return;
		}

		$operation['follow_up_command'] = self::search_status_command( $id );
		$result[ $key ]                 = $operation;
	}

	/**
	 * Return the identity a caller can poll again.
	 *
	 * A resumed response carries two identities: `id` names the internal
	 * workflow run, while `continuation` is the opaque token the status
	 * subcommand can actually resume. Emitting `id` sends the caller back
	 * with an identity that no longer selects the continuation branch, so the
	 * next poll reports the run instead of advancing it and the loop never
	 * converges. The continuation wins whenever a response carries one.
	 *
	 * @param array<string,mixed> $operation Normalized operation shape.
	 */
	private static function remote_operation_poll_id( array $operation ): string {
		$continuation = trim( (string) ( $operation['continuation'] ?? '' ) );

		return '' !== $continuation ? $continuation : trim( (string) ( $operation['id'] ?? '' ) );
	}

	/** Build the registered status command in the active WP-CLI runtime context. */
	private static function search_status_command( string $operation_id ): string {
		$prefix = function_exists( 'intelligence_wp_cli_command_prefix' ) ? intelligence_wp_cli_command_prefix() : 'wp';
		return $prefix . ' intelligence search-status ' . escapeshellarg( $operation_id ) . ' --wait=60';
	}

	/** Whether this response exposes remote work that can be read again. */
	private static function has_pending_remote_operation( array $result ): bool {
		$operation = is_array( $result['remote_operation'] ?? null )
			? $result['remote_operation']
			: ( is_array( $result['operation'] ?? null ) ? $result['operation'] : array() );
		return ! empty( $operation['reconnectable'] );
	}

	/** Print the durable identity and exact next command instead of a terminal-looking empty result. */
	private static function print_remote_operation( array $result ): void {
		$operation  = is_array( $result['remote_operation'] ?? null )
			? $result['remote_operation']
			: (array) ( $result['operation'] ?? array() );
		$id         = self::remote_operation_poll_id( $operation );
		$status     = (string) ( $operation['status'] ?? 'running' );
		$command    = (string) ( $operation['follow_up_command'] ?? self::search_status_command( $id ) );
		$diagnostic = is_array( $operation['diagnostic'] ?? null ) ? $operation['diagnostic'] : null;
		if ( ! empty( $operation['stalled'] ) && null !== $diagnostic ) {
			// Queued work cannot run; waiting will not change the outcome until the
			// cause is repaired, so say so instead of implying progress.
			WP_CLI::warning( sprintf( 'Remote operation %s is stalled: %s (%s)', $id, (string) ( $diagnostic['message'] ?? '' ), (string) ( $diagnostic['code'] ?? '' ) ) );
			WP_CLI::log( '  remote results will not arrive until the cause above is repaired; recheck: ' . $command );
			return;
		}
		WP_CLI::log( sprintf( 'Remote operation %s is %s; remote results are still pending.', $id, $status ) );
		WP_CLI::log( '  check: ' . $command );
	}

	/**
	 * Manage durable, local research result sets.
	 *
	 * ## OPTIONS
	 *
	 * <action>
	 * : list, show, union, facets, or delete.
	 *
	 * [<name>]
	 * : Set name for show, facets, and delete; comma-separated set names for union.
	 *
	 * [--save=<name>]
	 * : Save a union as a reusable result set.
	 *
	 * [--meta=<keys>]
	 * : Comma-separated scalar metadata fields for facets.
	 *
	 * [--dedupe-meta=<keys>]
	 * : Explicit metadata identities used before URL and provider IDs during union dedupe.
	 *
	 * [--agent=<slug>]
	 * : Agent scope. Auto-resolved if omitted.
	 *
	 * [--format=<format>]
	 * : text or json.
	 */
	public function search_set( $args, $assoc_args ) {
		$action = (string) ( $args[0] ?? 'list' );
		$agent  = (string) ( $assoc_args['agent'] ?? '' );
		$format = (string) ( $assoc_args['format'] ?? 'text' );
		if ( ! class_exists( 'Intelligence_Search_Result_Sets' ) ) {
			WP_CLI::error( 'Result-set storage is unavailable.' );
			return;
		}
		if ( 'list' === $action ) {
			$out = Intelligence_Search_Result_Sets::all( $agent );
		} elseif ( 'show' === $action ) {
			$out = Intelligence_Search_Result_Sets::get( (string) ( $args[1] ?? '' ), $agent );
		} elseif ( 'delete' === $action ) {
			$out = array(
				'success' => Intelligence_Search_Result_Sets::delete( (string) ( $args[1] ?? '' ), $agent ),
			);
		} elseif ( 'union' === $action ) {
			$out                 = Intelligence_Search_Result_Sets::union( self::csv_arg( $args[1] ?? '' ), $agent, self::csv_arg( $assoc_args['dedupe-meta'] ?? '' ) );
			$out['result_count'] = count( $out['results'] );
			if ( ! empty( $assoc_args['save'] ) && ! empty( $out['success'] ) ) {
				$saved = Intelligence_Search_Result_Sets::save( (string) $assoc_args['save'], array( 'query' => 'union:' . implode( ',', $out['sets'] ), 'results' => $out['results'], 'provenance' => array( 'command' => 'intelligence search-set union', 'sets' => $out['sets'] ) ), $agent );
				if ( empty( $saved['success'] ) ) {
					WP_CLI::error( (string) $saved['error'] );
					return;
				}
				$out['saved_set'] = $saved['set']['name'];
			}
		} elseif ( 'facets' === $action ) {
			$set = Intelligence_Search_Result_Sets::get( (string) ( $args[1] ?? '' ), $agent );
			$out = ! empty( $set['success'] )
				? array(
					'success' => true,
					'facets'  => Intelligence_Search_Result_Sets::facets(
						(array) ( $set['set']['results'] ?? array() ),
						self::csv_arg( $assoc_args['meta'] ?? '' )
					),
				)
				: $set;
		} else {
			WP_CLI::error( 'Use: list, show, union, facets, or delete.' );
			return;
		}
		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $out, JSON_PRETTY_PRINT ) );
			return;
		}
		if ( false === ( $out['success'] ?? true ) ) {
			WP_CLI::error( ! empty( $out['missing'] ) ? 'Missing result sets: ' . implode( ', ', $out['missing'] ) : (string) ( $out['error'] ?? 'Result set operation failed.' ) );
			return;
		}
		if ( 'list' === $action ) {
			foreach ( $out as $row ) {
				WP_CLI::log( sprintf( '%s  %d  %s', $row['name'], $row['result_count'], $row['saved_at'] ) );
			}
			return;
		}
		WP_CLI::log( (string) wp_json_encode( $out, JSON_PRETTY_PRINT ) );
	}

	/**
	 * Read (hydrate) one or more refs into full body content.
	 *
	 * Pair with `wp intelligence search` — search finds the ref, read
	 * fetches the body. A ref can be a URL, a `<source>:<id>` pair, or
	 * a local scheme prefix (`wiki:<slug>`, `memory:<file>`).
	 *
	 * ## OPTIONS
	 *
	 * <ref>...
	 * : One or more refs. Bulk calls return a per-ref envelope list.
	 *
	 * [--source=<slug>]
	 * : Force dispatch to this source slug. Provider-declared read
	 *   resolver rules still run for URL param-building. Register custom
	 *   rules via `intelligence_read_resolvers`.
	 *
	 * [--section=<name>]
	 * : For `memory:<file>` refs, read a specific section (without ##).
	 *
	 * [--depth=<n>]
	 * : Passthrough hint — mapped to whatever depth-like param the
	 *   chosen fetch tool exposes (e.g. page fetcher depth).
	 *
	 * [--comments]
	 * : Passthrough hint — requests inline comments where the tool
	 *   supports it (zendesk, slack threads, etc.).
	 *
	 * [--thread]
	 * : Passthrough hint — requests full thread content for message
	 *   refs.
	 *
	 * [--after=<YYYY-MM-DD>]
	 * : Inclusive temporal-window start. Must be supplied with --before.
	 *
	 * [--before=<YYYY-MM-DD>]
	 * : Inclusive temporal-window end. Must be supplied with --after.
	 *
	 * [--time-column=<name>]
	 * : Provider-owned temporal-column hint for a supplied date window.
	 *
	 * [--agent=<slug>]
	 * : Agent slug. Auto-resolved if not specified.
	 *
	 * [--server=<key>]
	 * : Named context server (e.g. "example"). Omit to try all configured
	 *   servers and return the first success.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 *   - markdown
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence read https://github.com/example-org/example-repo/issues/42
	 *     wp intelligence read wiki:architecture/shared-wikis
	 *     wp intelligence read memory:MEMORY.md --section="Current Work"
	 *     wp intelligence read github:1234 --source=github
	 *     wp intelligence read https://linear.app/acme/issue/ENG-42 --format=json
	 *     wp intelligence read https://example.com/post --source=web
	 *     wp intelligence read wiki:foo wiki:bar --format=markdown
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function read( $args, $assoc_args ) {
		$refs = array_values( array_filter( array_map( 'strval', (array) $args ) ) );
		if ( empty( $refs ) ) {
			WP_CLI::error( 'At least one ref is required. Example: wp intelligence read https://github.com/example-org/example-repo/issues/42' );
			return;
		}

		// Assemble tool-level passthrough hints. Keys are mapped by the
		// resolver to whatever matching prop the chosen tool declares;
		// unknown keys are dropped.
		$extra = array();
		if ( ! empty( $assoc_args['section'] ) ) {
			$extra['section'] = (string) $assoc_args['section'];
		}
		if ( isset( $assoc_args['depth'] ) ) {
			$extra['depth'] = (int) $assoc_args['depth'];
		}
		if ( isset( $assoc_args['comments'] ) ) {
			$extra['comments'] = true;
		}
		if ( isset( $assoc_args['thread'] ) ) {
			$extra['thread'] = true;
		}

		$has_after       = array_key_exists( 'after', $assoc_args );
		$has_before      = array_key_exists( 'before', $assoc_args );
		$has_time_column = array_key_exists( 'time-column', $assoc_args );
		if ( $has_after !== $has_before ) {
			WP_CLI::error( 'Temporal windows require both --after=<YYYY-MM-DD> and --before=<YYYY-MM-DD>.' );
			return;
		}
		if ( $has_time_column && ! $has_after ) {
			WP_CLI::error( '--time-column requires --after and --before.' );
			return;
		}
		if ( $has_after ) {
			$after      = trim( (string) $assoc_args['after'] );
			$before     = trim( (string) $assoc_args['before'] );
			$valid_date = static function ( string $date ): bool {
				if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $parts ) ) {
					return false;
				}

				return checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
			};
			if ( ! $valid_date( $after ) || ! $valid_date( $before ) ) {
				WP_CLI::error( '--after and --before must use valid YYYY-MM-DD dates.' );
				return;
			}
			if ( $after > $before ) {
				WP_CLI::error( '--after must be on or before --before.' );
				return;
			}
			$extra['after']  = $after;
			$extra['before'] = $before;
		}
		if ( $has_time_column ) {
			$extra['time_column'] = trim( (string) $assoc_args['time-column'] );
		}

		$input = array(
			'refs'       => $refs,
			'source'     => (string) ( $assoc_args['source'] ?? '' ),
			'agent_slug' => (string) ( $assoc_args['agent'] ?? '' ),
			'server'     => (string) ( $assoc_args['server'] ?? '' ),
			'extra'      => $extra,
		);

		$result = Intelligence_ReadAbility::execute( $input );

		$format = $assoc_args['format'] ?? 'text';
		if ( 'json' === $format ) {
			// @phpstan-ignore-next-line CI fallback stubs omit WordPress' optional JSON flags parameter.
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		// Normalize result into an item list so the printer is identical
		// for single vs bulk calls.
		$items = isset( $result['items'] ) && is_array( $result['items'] )
			? $result['items']
			: array( $result );

		foreach ( $items as $i => $item ) {
			if ( count( $items ) > 1 ) {
				WP_CLI::log( '' );
				WP_CLI::log( sprintf( '=== %d/%d: %s ===', $i + 1, count( $items ), (string) ( $item['ref'] ?? '' ) ) );
			}
			self::print_read_envelope( $item );
		}

		if ( count( $items ) > 1 && ! empty( $result['stats'] ) ) {
			$stats = $result['stats'];
			WP_CLI::log( '' );
			WP_CLI::log(
				sprintf(
					'— %d/%d hydrated%s',
					(int) ( $stats['ok'] ?? 0 ),
					(int) ( $stats['total'] ?? count( $items ) ),
					! empty( $stats['errors'] ) ? sprintf( ', %d error(s)', (int) $stats['errors'] ) : ''
				)
			);
		}
	}

	/**
	 * Render tabular data refs as a PNG and print its local path.
	 *
	 * ## OPTIONS
	 *
	 * <ref>...
	 * : One or more readable data refs.
	 *
	 * [--x=<column>]
	 * : Label column. Defaults to the first text or date column.
	 *
	 * [--y=<columns>]
	 * : Comma-separated numeric columns. Use one column when merging refs.
	 *
	 * [--labels=<names>]
	 * : Comma-separated display names for the series.
	 *
	 * [--type=<type>]
	 * : bar (default) or line.
	 *
	 * [--stacked]
	 * : Stack bar series instead of grouping them.
	 *
	 * [--title=<text>]
	 * : Chart title.
	 *
	 * [--subtitle=<text>]
	 * : Chart subtitle.
	 *
	 * [--value-format=<style>]
	 * : number (default), currency, percent, or compact.
	 *
	 * [--table]
	 * : Add a data table beneath the chart.
	 *
	 * [--theme=<theme>]
	 * : dark (default) or light.
	 *
	 * [--width=<pixels>]
	 * : Width in pixels (default 1080).
	 *
	 * [--source=<slug>]
	 * : Force dispatch to this read source.
	 *
	 * [--agent=<slug>]
	 * : Agent slug. Auto-resolved if not specified.
	 *
	 * [--server=<key>]
	 * : Named read context server.
	 *
	 * [--format=<format>]
	 * : path (default) or json.
	 * ---
	 * options:
	 *   - path
	 *   - json
	 * ---
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function chart( $args, $assoc_args ): void {
		$input = array( 'refs' => $args );
		foreach ( array( 'x', 'type', 'title', 'subtitle', 'theme', 'width', 'source', 'server', 'stacked', 'table', 'y', 'labels', 'value-format', 'agent' ) as $key ) {
			if ( isset( $assoc_args[ $key ] ) ) {
				$field           = array( 'value-format' => 'value_format', 'agent' => 'agent_slug' )[ $key ] ?? $key;
				$input[ $field ] = in_array( $key, array( 'y', 'labels' ), true )
					? array_map( 'trim', explode( ',', $assoc_args[ $key ] ) )
					: $assoc_args[ $key ];
			}
		}

		$ability = wp_get_ability( 'intelligence/chart' );
		if ( ! $ability ) {
			WP_CLI::error( 'The Intelligence chart ability is unavailable.' );
			return;
		}
		// Like read, operator WP-CLI needs no acting user. With --user, enforce their permissions.
		$result = Intelligence_Context_Client::without_cli_logs(
			static function () use ( $ability, $input ) {
				if ( get_current_user_id() ) {
					return $ability->execute( $input );
				}
				$valid = $ability->validate_input( $input );
				return is_wp_error( $valid ) ? $valid : Intelligence_Chart_Ability::execute( $input );
			}
		);
		if ( is_wp_error( $result ) || empty( $result['success'] ) ) {
			WP_CLI::error( is_wp_error( $result ) ? $result->get_error_message() : $result['error'] );
			return;
		}
		if ( 'json' === ( $assoc_args['format'] ?? 'path' ) ) {
			WP_CLI::log( (string) wp_json_encode( $result ) );
			return;
		}
		foreach ( $result['warnings'] as $warning ) {
			WP_CLI::warning( $warning );
		}
		WP_CLI::line( $result['path'] );
	}

	/**
	 * Explain a provider-backed reference.
	 *
	 * ## OPTIONS
	 *
	 * <ref>
	 * : URL, <source>:<id>, or bare id with --source.
	 *
	 * [--source=<slug>]
	 * : Explicit source slug.
	 *
	 * [--agent=<slug>]
	 * : Agent slug.
	 *
	 * [--server=<key>]
	 * : Named server key.
	 *
	 * [--adapter-context=<json>]
	 * : Explicit adapter context as a JSON object.
	 *
	 * [--format=<format>]
	 * : Output format. JSON is required.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence explain github:123 --source=github --adapter-context='{"include":"timeline"}'
	 *
	 * @param array $args Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function explain( $args, $assoc_args ): void {
		$ref = isset( $args[0] ) ? trim( (string) $args[0] ) : '';
		if ( '' === $ref ) {
			WP_CLI::error( 'A ref is required.' );
			return;
		}

		$format = (string) ( $assoc_args['format'] ?? 'json' );
		if ( 'json' !== $format ) {
			WP_CLI::error( 'Only --format=json is supported.' );
			return;
		}

		$context = array();
		if ( isset( $assoc_args['adapter-context'] ) ) {
			$adapter_context = (string) $assoc_args['adapter-context'];
			$context         = json_decode( $adapter_context, true );
			if ( JSON_ERROR_NONE !== json_last_error() || ! is_object( json_decode( $adapter_context ) ) ) {
				WP_CLI::error( '--adapter-context must be a JSON object.' );
				return;
			}
		}

		$result = Intelligence_Explain_Ability::execute(
			array(
				'ref'        => $ref,
				'source'     => (string) ( $assoc_args['source'] ?? '' ),
				'agent_slug' => (string) ( $assoc_args['agent'] ?? '' ),
				'server'     => (string) ( $assoc_args['server'] ?? '' ),
				'context'    => $context,
			)
		);
		// @phpstan-ignore-next-line CI fallback stubs omit WordPress' optional JSON flags parameter.
		WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
	}

	/**
	 * Find repeated actionable patterns in a bounded source corpus.
	 *
	 * Search collects normalized refs and patterns hydrates each through the
	 * existing provider-declared read contract before deterministic clustering.
	 * This command is read-only and does not contain provider-specific logic.
	 *
	 * ## OPTIONS
	 *
	 * <query>
	 * : Search query used to collect evidence.
	 *
	 * [--in=<sources>]
	 * : Restrict the corpus to comma-separated source/provider scopes.
	 *
	 * [--limit=<n>]
	 * : Maximum search results and hydration attempts (2-100).
	 * ---
	 * default: 50
	 * ---
	 *
	 * [--since=<duration>]
	 * : Relative lower time bound (for example 7d or last_month).
	 *
	 * [--after=<date>]
	 * : Absolute lower time bound.
	 *
	 * [--before=<date>]
	 * : Absolute upper time bound.
	 *
	 * [--timeframe=<key>]
	 * : Canned time range, such as last_week or last_month.
	 *
	 * [--from=<author>]
	 * : Provider-translated author filter.
	 *
	 * [--assignee=<assignee>]
	 * : Provider-translated ownership filter.
	 *
	 * [--team=<team>]
	 * : Provider-translated team filter.
	 *
	 * [--in-channel=<channel>]
	 * : Provider-translated channel, room, repository, or project filter.
	 *
	 * [--include-singletons]
	 * : Include one-document clusters. By default, patterns require repeated evidence.
	 *
	 * [--evidence-projection=<identity>]
	 * : Only count hydrated bodies declaring this evidence schema or projection identity.
	 *
	 * [--include-bots]
	 * : Retain likely bot or mirror results in the corpus.
	 *
	 * [--agent=<slug>]
	 * : Agent slug. Auto-resolved if omitted.
	 *
	 * [--server=<key>]
	 * : Named context server. Omit to use all configured servers.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence patterns "checkout failures" --in=slack --since=30d
	 *     wp intelligence patterns "release blockers" --in=github:example-org/example-repo --timeframe=last_quarter --format=json
	 *
	 * @param array $args Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function patterns( $args, $assoc_args ) {
		$query = trim( (string) ( $args[0] ?? '' ) );
		if ( '' === $query ) {
			WP_CLI::error( 'Query is required. Example: wp intelligence patterns "checkout failures" --in=slack --since=30d' );
			return;
		}

		$operators = array();
		foreach ( array( 'from' => 'from', 'assignee' => 'assignee', 'team' => 'team', 'in-channel' => 'channel', 'channel' => 'channel', 'thread' => 'thread', 'state' => 'state' ) as $flag => $canonical ) {
			if ( isset( $assoc_args[ $flag ] ) && '' !== trim( (string) $assoc_args[ $flag ] ) ) {
				$operators[ $canonical ] = trim( (string) $assoc_args[ $flag ] );
			}
		}

		$result = Intelligence_Patterns_Ability::execute(
			array(
				'query'                        => $query,
				'sources'                      => self::csv_arg( $assoc_args['in'] ?? '' ),
				'limit'                        => isset( $assoc_args['limit'] ) ? max( 2, min( 100, (int) $assoc_args['limit'] ) ) : 50,
				'after'                        => (string) ( $assoc_args['after'] ?? '' ),
				'before'                       => (string) ( $assoc_args['before'] ?? '' ),
				'since'                        => (string) ( $assoc_args['since'] ?? '' ),
				'until'                        => (string) ( $assoc_args['until'] ?? '' ),
				'timeframe'                    => (string) ( $assoc_args['timeframe'] ?? '' ),
				'operators'                    => $operators,
				'must'                         => self::csv_arg( $assoc_args['must'] ?? '' ),
				'exclude'                      => self::csv_arg( $assoc_args['exclude'] ?? '' ),
				'exclude_bots'                 => ! isset( $assoc_args['include-bots'] ),
				'include_singletons'           => isset( $assoc_args['include-singletons'] ),
				'required_evidence_projection' => (string) ( $assoc_args['evidence-projection'] ?? '' ),
				'agent_slug'                   => (string) ( $assoc_args['agent'] ?? '' ),
				'server'                       => (string) ( $assoc_args['server'] ?? '' ),
			)
		);

		if ( 'json' === ( $assoc_args['format'] ?? 'text' ) ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}
		if ( empty( $result['success'] ) ) {
			WP_CLI::error( (string) ( $result['error'] ?? 'Pattern analysis failed.' ) );
			return;
		}

		$patterns = (array) ( $result['patterns'] ?? array() );
		if ( empty( $patterns ) ) {
			WP_CLI::log( 'No repeated patterns found in the hydrated corpus.' );
		} else {
			foreach ( $patterns as $index => $pattern ) {
				WP_CLI::log( sprintf( '%d. %s (%d evidence, signal %.4f)', $index + 1, (string) ( $pattern['label'] ?? 'Repeated evidence' ), (int) ( $pattern['count'] ?? 0 ), (float) ( $pattern['signal_score'] ?? 0 ) ) );
				$representative = (array) ( $pattern['representative'] ?? array() );
				if ( ! empty( $representative['title'] ) ) { WP_CLI::log( '   ' . $representative['title'] ); }
				if ( ! empty( $representative['url'] ) ) { WP_CLI::log( '   ' . $representative['url'] ); }
				if ( ! empty( $representative['ref'] ) ) { WP_CLI::log( '   read: ' . $representative['ref'] ); }
			}
		}
		$corpus = (array) ( $result['corpus'] ?? array() );
		WP_CLI::log( sprintf( '— corpus: %d bounded, %d hydrated, %d patterns', (int) ( $corpus['bounded_results'] ?? 0 ), (int) ( $corpus['hydrated'] ?? 0 ), count( $patterns ) ) );
		foreach ( (array) ( $result['diagnostics'] ?? array() ) as $diagnostic ) {
			if ( 'corpus-similarity' !== ( $diagnostic['code'] ?? '' ) || 0 === (int) ( $diagnostic['pair_count'] ?? 0 ) ) {
				continue;
			}
			WP_CLI::log( sprintf( '— similarity: %d/%d pairs >= %.4f; strongest %.4f', (int) ( $diagnostic['pairs_at_or_above_threshold'] ?? 0 ), (int) $diagnostic['pair_count'], (float) ( $diagnostic['threshold'] ?? 0 ), (float) ( $diagnostic['max_similarity'] ?? 0 ) ) );
			break;
		}
	}

	/**
	 * Print one read envelope to stdout.
	 *
	 * @param array $envelope Envelope.
	 */
	private static function print_read_envelope( array $envelope ): void {
		if ( empty( $envelope['success'] ) ) {
			WP_CLI::warning(
				sprintf(
					'%s: %s',
					(string) ( $envelope['ref'] ?? '(no ref)' ),
					(string) ( $envelope['error'] ?? 'Unknown error.' )
				)
			);
			return;
		}

		$resolved = is_array( $envelope['resolved'] ?? null ) ? $envelope['resolved'] : array();
		$source   = (string) ( $resolved['source_label'] ?? $resolved['source'] ?? '' );
		$via      = (string) ( $resolved['via'] ?? '' );
		$title    = (string) ( $envelope['title'] ?? '' );
		$url      = (string) ( $resolved['url'] ?? '' );
		$body     = (string) ( $envelope['body'] ?? '' );

		$header = sprintf( '[%s] %s', $source, '' !== $title ? $title : (string) ( $envelope['ref'] ?? '' ) );
		if ( '' !== $via ) {
			$header .= sprintf( '  (via %s)', $via );
		}
		WP_CLI::log( $header );
		if ( '' !== $url ) {
			WP_CLI::log( $url );
		}

		WP_CLI::log( '' );
		WP_CLI::log( $body );
	}

	/**
	 * Print a bounded, canonical summary of federated search coverage.
	 *
	 * @param array  $providers Canonical provider outcomes.
	 * @param array  $diagnostics Canonical provider diagnostics.
	 * @param array  $stats  Per-source outcomes.
	 * @param array  $window Resolved time window (optional).
	 * @param bool   $debug_plan Whether to print remote search diagnostics.
	 * @param string $query Search query for local recovery guidance.
	 * @param array  $source_dispositions Bounded configured-subscription coverage records.
	 */
	private static function print_search_footer( array $providers, array $diagnostics, array $stats, array $window = array(), bool $debug_plan = false, string $query = '', array $source_dispositions = array() ): void {
		if ( empty( $providers ) && empty( $diagnostics ) && empty( $window ) && empty( $source_dispositions ) ) {
			return;
		}

		$outcomes         = array();
		$coverage         = array();
		$remediation      = array();
		$pagination_lines = array();
		$scope_refusals   = array();
		$wiki_searched    = false;

		foreach ( $providers as $provider ) {
			if ( ! is_array( $provider ) ) {
				continue;
			}
			$outcome = (string) ( $provider['outcome'] ?? '' );
			if ( 'wiki' === (string) ( $provider['provider'] ?? '' ) && 'searched' === $outcome ) {
				$wiki_searched = true;
			}
			if ( '' !== $outcome ) {
				$outcomes[ $outcome ] = ( $outcomes[ $outcome ] ?? 0 ) + 1;
			}
		}

		foreach ( $diagnostics as $diagnostic ) {
			if ( ! is_array( $diagnostic ) ) {
				continue;
			}
			$category = self::search_diagnostic_category( $diagnostic, $providers );
			$source   = self::search_diagnostic_source( $diagnostic );
			if ( '' !== $source && ! in_array( $source, $coverage[ $category ] ?? array(), true ) ) {
				$coverage[ $category ][] = $source;
			}
			foreach ( (array) ( $diagnostic['next_commands'] ?? array() ) as $command ) {
				if ( is_string( $command ) && '' !== $command ) {
					$remediation[] = $command;
				}
			}
		}

		foreach ( $stats as $source => $info ) {
			if ( ! is_array( $info ) ) {
				continue;
			}
			foreach ( (array) ( $info['scope_refusals'] ?? array() ) as $refusal ) {
				if ( is_array( $refusal ) ) {
					$scope_refusals[] = $refusal;
				}
			}
			foreach ( (array) ( $info['pagination'] ?? array() ) as $tool => $page ) {
				$pagination_lines[] = sprintf( '%s/%s: %d page(s), %s', $source, $tool, (int) ( $page['pages'] ?? 0 ), (string) ( $page['termination'] ?? '' ) );
			}
		}

		WP_CLI::log( '' );
		$searched = (int) ( $outcomes['searched'] ?? 0 ) + (int) ( $outcomes['partial'] ?? 0 );
		$summary  = array();
		if ( 0 < $searched ) {
			$summary[] = sprintf( '%d searched', $searched );
		}
		if ( ! empty( $outcomes['searched_zero'] ) ) {
			$summary[] = sprintf( '%d searched-zero', (int) $outcomes['searched_zero'] );
		}
		if ( ! empty( $outcomes['not_searched'] ) ) {
			$summary[] = sprintf( '%d not-searched', (int) $outcomes['not_searched'] );
		}
		foreach ( array( 'unavailable', 'authentication/configuration', 'transport', 'timeout' ) as $category ) {
			if ( ! empty( $coverage[ $category ] ) ) {
				$summary[] = sprintf( '%d %s', count( $coverage[ $category ] ), $category );
			}
		}
		if ( ! empty( $coverage ) || ! empty( $outcomes['not_searched'] ) ) {
			$completed = 0 < $searched || ! empty( $outcomes['searched_zero'] );
			$status    = $completed ? 'partial: evidence returned; remote coverage incomplete' : ( ! empty( $coverage ) ? 'failed: no selected source completed' : 'incomplete: no selected source completed' );
			WP_CLI::log( '— ' . $status . ( empty( $summary ) ? '' : ' (' . implode( ' · ', $summary ) . ')' ) );
		} elseif ( ! empty( $summary ) ) {
			WP_CLI::log( '— complete: ' . implode( ' · ', $summary ) );
		}
		if ( ! empty( $window ) && ! empty( $window['label'] ) ) {
			WP_CLI::log( '— window: ' . (string) $window['label'] );
		}
		if ( ! empty( $source_dispositions ) ) {
			WP_CLI::log( '— intended subscriptions: ' . self::bounded_source_dispositions( $source_dispositions ) );
		}
		foreach ( array( 'unavailable', 'authentication/configuration', 'transport', 'timeout' ) as $category ) {
			if ( ! empty( $coverage[ $category ] ) ) {
				WP_CLI::log( sprintf( '! %s: %s', $category, self::bounded_search_sources( $coverage[ $category ] ) ) );
			}
		}
		$remediation = array_values( array_unique( $remediation ) );
		usort(
			$remediation,
			static function ( string $a, string $b ): int {
				$doctor_order = (int) str_contains( $a, 'sources doctor' ) - (int) str_contains( $b, 'sources doctor' );
				return 0 !== $doctor_order ? $doctor_order : strlen( $b ) <=> strlen( $a );
			}
		);
		$remediation_limit = 3;
		if ( $wiki_searched && ! empty( $coverage ) && '' !== $query ) {
			$quoted_query = escapeshellarg( $query );
			WP_CLI::log( '  try: wp intelligence wiki search ' . $quoted_query );
			WP_CLI::log( '  broader local scope: wp intelligence search ' . $quoted_query . ' --local' );
			$remediation       = array_values(
				array_filter(
					$remediation,
					static function ( string $command ): bool {
						return ! in_array( $command, array( 'wp intelligence sources doctor --tools', 'wp intelligence mcp tools' ), true )
						&& ! str_ends_with( $command, ' --local' );
					}
				)
			);
			$remediation_limit = 1;
		}
		foreach ( array_slice( $remediation, 0, $remediation_limit ) as $command ) {
			WP_CLI::log( '  try: ' . $command );
		}
		foreach ( $scope_refusals as $refusal ) {
			$exclusion = is_array( $refusal['exclusion'] ?? null ) ? $refusal['exclusion'] : array();
			$scope     = 'dm' === ( $refusal['scope_class'] ?? '' ) ? 'DM' : (string) ( $refusal['scope_class'] ?? 'scope' );
			$line      = sprintf(
				'! scope refused — %s/%s %s: %s-scoped query cannot match (%s).',
				(string) ( $refusal['server'] ?? '' ),
				(string) ( $refusal['provider'] ?? '' ),
				(string) ( $refusal['tool'] ?? '' ),
				$scope,
				(string) ( $exclusion['reason'] ?? '' )
			);
			if ( ! empty( $exclusion['suggest_ref'] ) ) {
				$line .= ' Try: wp intelligence read ' . (string) $exclusion['suggest_ref'];
			}
			WP_CLI::log( $line );
		}
		if ( ! empty( $pagination_lines ) ) {
			WP_CLI::log( '— pagination: ' . implode( '; ', $pagination_lines ) );
		}
		if ( $debug_plan ) {
			self::print_search_debug_plan( $stats );
		}
	}

	/**
	 * Classify canonical diagnostics without exposing raw provider error text.
	 */
	private static function search_diagnostic_category( array $diagnostic, array $providers ): string {
		$code     = (string) ( $diagnostic['code'] ?? '' );
		$provider = (string) ( $diagnostic['provider'] ?? '' );
		$status   = '';
		foreach ( $providers as $row ) {
			if ( is_array( $row ) && in_array( $provider, array( (string) ( $row['provider'] ?? '' ) ), true ) ) {
				$status = (string) ( $row['status'] ?? '' );
				break;
			}
		}
		if ( in_array( $code, array( 'server_timeout', 'remote_workflow_run_control_timeout' ), true ) || 'timed_out' === $status ) {
			return 'timeout';
		}
		if ( in_array( $code, array( 'provider_authentication_required', 'provider_configuration_required' ), true ) || in_array( $status, array( 'authentication_required', 'not_configured', 'configured_only' ), true ) ) {
			return 'authentication/configuration';
		}
		if ( in_array( $code, array( 'server_unreachable', 'provider_transport_unavailable', 'provider_load_failed' ), true ) || in_array( $status, array( 'unreachable', 'load_failed' ), true ) ) {
			return 'transport';
		}
		if ( in_array( $code, array( 'not_exposed', 'provider_unavailable' ), true ) || 'not_exposed' === $status ) {
			return 'unavailable';
		}
		return '' !== $code ? $code : 'unknown';
	}

	/**
	 * Prefer a provider identifier, falling back to server-only diagnostics.
	 */
	private static function search_diagnostic_source( array $diagnostic ): string {
		$provider = trim( (string) ( $diagnostic['provider'] ?? '' ) );
		return '' !== $provider ? $provider : trim( (string) ( $diagnostic['server'] ?? '' ) );
	}

	/**
	 * Render at most three source names for a diagnostic category.
	 */
	private static function bounded_search_sources( array $sources ): string {
		$sources = array_values( array_unique( array_filter( array_map( 'strval', $sources ) ) ) );
		$shown   = array_slice( $sources, 0, 3 );
		return implode( ', ', $shown ) . ( count( $shown ) !== count( $sources ) ? sprintf( ' +%d more', count( $sources ) - count( $shown ) ) : '' );
	}

	/** Render at most eight configured source dispositions without hiding intent. */
	private static function bounded_source_dispositions( array $dispositions ): string {
		$lines = array();
		foreach ( array_slice( $dispositions, 0, 8 ) as $source ) {
			if ( ! is_array( $source ) ) {
				continue;
			}
			$name = trim( (string) ( $source['provider'] ?? '' ) . ':' . (string) ( $source['target'] ?? '' ), ':' );
			if ( '' !== $name ) {
				$lines[] = $name . ' ' . (string) ( $source['disposition'] ?? 'not-observed' );
			}
		}
		return implode( '; ', $lines ) . ( count( $dispositions ) > count( $lines ) ? sprintf( ' +%d more', count( $dispositions ) - count( $lines ) ) : '' );
	}

	/**
	 * Build the empty-result message without masking remote failures as zeroes.
	 *
	 * @param string $query Search query.
	 * @param array  $stats Per-source outcomes.
	 * @return string
	 */
	private static function search_empty_message( string $query, array $stats, array $source_dispositions = array() ): string {
		if ( ! empty( $source_dispositions ) ) {
			foreach ( $source_dispositions as $source ) {
				$disposition = is_array( $source ) ? (string) ( $source['disposition'] ?? '' ) : '';
				if ( ! in_array( $disposition, array( 'matched', 'searched-zero' ), true ) ) {
					return sprintf( 'No normalized results for "%s"; intended subscription coverage is incomplete.', $query );
				}
			}
			return sprintf( 'No results for "%s".', $query );
		}
		foreach ( $stats as $info ) {
			if ( ! is_array( $info ) ) {
				continue;
			}

			$error     = (string) ( $info['error'] ?? '' );
			$unmatched = ! empty( $info['unmatched'] );
			$silent    = ! empty( $info['silent'] );

			if ( $unmatched || ( '' !== $error && ! $silent && 'no-text-search' !== $error ) ) {
				return sprintf( 'No normalized results for "%s"; see diagnostics below.', $query );
			}
		}

		return sprintf( 'No results for "%s".', $query );
	}

	/**
	 * Print remote search execution diagnostics.
	 *
	 * @param array $stats Per-source outcomes.
	 */
	private static function print_search_debug_plan( array $stats ): void {
		$printed_header = false;

		foreach ( $stats as $source => $info ) {
			if ( empty( $info['debug'] ) || ! is_array( $info['debug'] ) ) {
				continue;
			}

			if ( ! $printed_header ) {
				WP_CLI::log( '— debug plan:' );
				$printed_header = true;
			}

			foreach ( $info['debug'] as $entry ) {
				if ( ! is_array( $entry ) ) {
					continue;
				}
				if ( 'scope-refused' === ( $entry['skipped'] ?? '' ) ) {
					$exclusions = (string) wp_json_encode( $entry['scope_exclusions'] ?? array() );
					WP_CLI::log(
						sprintf(
							'    · %s server=%s provider=%s tool=%s skipped=scope-refused requests=%d scope=%s exclusions=%s',
							$source,
							(string) ( $entry['server'] ?? '' ),
							(string) ( $entry['provider'] ?? '' ),
							(string) ( $entry['tool'] ?? '' ),
							(int) ( $entry['requests_sent'] ?? 0 ),
							(string) ( $entry['scope_class'] ?? '' ),
							'' !== $exclusions ? $exclusions : '{}'
						)
					);
					continue;
				}

				$params    = (string) wp_json_encode( $entry['params'] ?? array() );
				$operators = (string) wp_json_encode( $entry['operators'] ?? array() );
				WP_CLI::log(
					sprintf(
						'    · %s server=%s provider=%s tool=%s params=%s operators=%s consumed=%s unmatched=%s items=%d normalized=%d dropped=%d wrapper=%s',
						$source,
						(string) ( $entry['server'] ?? '' ),
						(string) ( $entry['provider'] ?? '' ),
						(string) ( $entry['tool'] ?? '' ),
						'' !== $params ? $params : '{}',
						'' !== $operators ? $operators : '{}',
						implode( ',', (array) ( $entry['consumed'] ?? array() ) ),
						implode( ',', (array) ( $entry['unmatched'] ?? array() ) ),
						(int) ( $entry['items_seen'] ?? 0 ),
						(int) ( $entry['normalized_count'] ?? 0 ),
						(int) ( $entry['dropped_count'] ?? 0 ),
						(string) ( $entry['wrapper_key'] ?? '' )
					)
				);

				$drop_reasons = is_array( $entry['drop_reasons'] ?? null ) ? $entry['drop_reasons'] : array();
				if ( ! empty( $drop_reasons ) ) {
					$bits = array();
					foreach ( $drop_reasons as $reason => $count ) {
						$bits[] = sprintf( '%s=%d', (string) $reason, (int) $count );
					}
					WP_CLI::log( '      drop reasons: ' . implode( ', ', $bits ) );
				}
			}
		}
	}

	/**
	 * Enable Intelligence on an agent.
	 *
	 * Targets --agent, else the current user's existing agent. Existing agents
	 * keep their slug, name, SOUL.md and USER.md; setup sets the
	 * intelligence_kit flag and saves the given config. When the user has no
	 * agent, a new one is created with the Intelligence SOUL.md/USER.md scaffold.
	 *
	 * ## OPTIONS
	 *
	 * [--agent=<slug>]
	 * : Existing agent to enable Intelligence on. Defaults to the current user's agent.
	 *
	 * [--username=<username>]
	 * : Names a new agent (intelligence-<username>). Defaults to the current user's login. Ignored for existing agents.
	 *
	 * [--name=<name>]
	 * : Display name for a new agent. Defaults to username. Ignored for existing agents.
	 *
	 * [--team=<team>]
	 * : Team name (e.g., "Platform").
	 *
	 * [--role=<role>]
	 * : Job role (e.g., "Developer").
	 *
	 * [--organization=<organization>]
	 * : Organization affiliation (e.g., "Acme", "Independent").
	 *
	 * [--context-server=<json>]
	 * : Context server config as JSON object.
	 *
	 * [--context-server-key=<key>]
	 * : Named key for the context server (e.g., "example"). Defaults to "default".
	 *
	 * ## EXAMPLES
	 *
	 *     # Enable Intelligence on your existing agent (or create one)
	 *     wp intelligence setup --team="Platform" --role="Developer"
	 *
	 *     # Enable Intelligence on a specific agent
	 *     wp intelligence setup --agent=my-agent --organization="Acme"
	 *
	 *     # Name the agent created when you have none
	 *     wp intelligence setup --username=jdoe --name="Jane"
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function setup( $args, $assoc_args ) {
		$input = array(
			'agent'        => $assoc_args['agent'] ?? '',
			'username'     => $assoc_args['username'] ?? '',
			'name'         => $assoc_args['name'] ?? '',
			'team'         => $assoc_args['team'] ?? '',
			'role'         => $assoc_args['role'] ?? '',
			'organization' => $assoc_args['organization'] ?? '',
		);

		if ( ! empty( $assoc_args['context-server'] ) ) {
			$server_config = json_decode( $assoc_args['context-server'], true );

			if ( ! is_array( $server_config ) ) {
				WP_CLI::error( 'Invalid JSON for --context-server.' );
			}

			$server_key               = $assoc_args['context-server-key'] ?? 'default';
			$input['context_servers'] = array( $server_key => $server_config );
		}

		$result = Intelligence_AgentProvisionAbility::execute( $input );

		if ( ! empty( $result['success'] ) ) {
			WP_CLI::success( $result['message'] );
			WP_CLI::log( "  Agent slug: {$result['agent_slug']}" );
			WP_CLI::log( "  Agent ID:   {$result['agent_id']}" );
		} else {
			WP_CLI::error( $result['error'] ?? 'Unknown error.' );
		}
	}

	/**
	 * Auto-discover config from the context server via MCP.
	 *
	 * Connects to the configured context server, discovers available tools,
	 * and extracts team, role, and subscriptions. Applies to config automatically.
	 *
	 * ## OPTIONS
	 *
	 * [--username=<username>]
	 * : Username. Defaults to the agent owner's login.
	 *
	 * [--no-merge]
	 * : Replace existing subscriptions instead of merging.
	 *
	 * [--dry-run]
	 * : Show what would be discovered without applying.
	 *
	 * [--agent=<slug>]
	 * : Agent slug. Auto-resolved if not specified.
	 *
	 * [--server=<key>]
	 * : Named context server key (e.g., "example", "wporg"). Discovers from all servers if not specified.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence discover
	 *     wp intelligence discover --username=jdoe
	 *     wp intelligence discover --server=wporg
	 *     wp intelligence discover --dry-run
	 *     wp intelligence discover --no-merge
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function discover( $args, $assoc_args ) {
		$agent_slug = $assoc_args['agent'] ?? '';
		$username   = $assoc_args['username'] ?? '';
		$server_key = $assoc_args['server'] ?? '';
		$merge      = ! isset( $assoc_args['no-merge'] );
		$dry_run    = isset( $assoc_args['dry-run'] );
		$format     = $assoc_args['format'] ?? 'text';

		$input = array(
			'agent_slug' => $agent_slug,
			'merge'      => $merge,
			'apply'      => ! $dry_run,
		);

		if ( ! empty( $username ) ) {
			$input['username'] = $username;
		}

		if ( ! empty( $server_key ) ) {
			$input['server'] = $server_key;
		}

		$sc            = Intelligence_Context_Client::server_config( $agent_slug, $server_key );
		$label         = $sc['server_label'];
		$dashboard_url = $sc['provider_dashboard_url'];

		Intelligence_CLI_Output::progress( "Connecting to {$label}..." );

		$result = Intelligence_DiscoverAbility::execute( $input );

		if ( 'json' === $format ) {
			WP_CLI::log( (string) Intelligence_CLI_Output::encode_json( $result ) );
			return;
		}

		if ( empty( $result['success'] ) ) {
			WP_CLI::error( $result['error'] ?? 'Discovery failed.' );
		}

		$discovered = $result['discovered'] ?? array();
		$status     = $result['providers_status'] ?? array();

		$providers = $result['providers'] ?? array();
		WP_CLI::log( '' );
		WP_CLI::log( "  {$label} providers: " . ( ! empty( $providers ) ? implode( ', ', $providers ) : 'none' ) );
		WP_CLI::log( '' );

		$has_denied = false;

		foreach ( $status as $provider => $provider_status ) {
			if ( 'found' === $provider_status ) {
				$icon = '+';
			} elseif ( in_array( $provider_status, array( 'no_tools', 'unavailable' ), true ) ) {
				$icon = '-';
			} elseif ( stripos( $provider_status, 'Permission denied' ) !== false || stripos( $provider_status, 'Access forbidden' ) !== false ) {
				$icon            = '!';
				$has_denied      = true;
				$provider_status = ! empty( $dashboard_url ) ? "access denied — authorize at {$dashboard_url}" : 'access denied';
			} elseif ( stripos( $provider_status, 'Premature close' ) !== false ) {
				$icon            = '?';
				$provider_status = ! empty( $sc['proxy'] ) ? 'network error — check proxy' : 'network error';
			} else {
				$icon = '?';
			}

			WP_CLI::log( "  [{$icon}] {$provider}: {$provider_status}" );
		}

		WP_CLI::log( '' );

		if ( $has_denied && ! empty( $dashboard_url ) ) {
			WP_CLI::log( '  Some providers need authorization. Connect them at:' );
			WP_CLI::log( "  {$dashboard_url}" );
			WP_CLI::log( '' );
			WP_CLI::log( '  Then re-run: wp intelligence discover' );
			WP_CLI::log( '' );
		} elseif ( $has_denied ) {
			WP_CLI::log( '  Some providers need authorization.' );
			WP_CLI::log( '  Then re-run: wp intelligence discover' );
			WP_CLI::log( '' );
		}

		if ( ! empty( $discovered['team'] ) ) {
			WP_CLI::log( "  Team: {$discovered['team']}" );
		}
		if ( ! empty( $discovered['role'] ) ) {
			WP_CLI::log( "  Role: {$discovered['role']}" );
		}

		$subs = $discovered['subscriptions'] ?? array();
		if ( ! empty( $subs ) ) {
			WP_CLI::log( '' );
			WP_CLI\Utils\format_items( 'table', $subs, array( 'provider', 'type', 'target' ) );
		}

		WP_CLI::log( '' );

		if ( $dry_run ) {
			WP_CLI::warning( 'Dry run — nothing applied. Remove --dry-run to apply.' );
		} else {
			WP_CLI::success( $result['message'] );
		}
	}

	/**
	 * View or update Intelligence operational config.
	 *
	 * Synopsis is built dynamically in `inc/cli/register.php` from the live
	 * `Intelligence_UpdateConfigAbility::allowed_*_keys()` allow-lists so
	 * that filter-registered config keys (e.g. `wiki_default_status` added
	 * by the wiki module via `intelligence_config_string_keys`) become
	 * real `--key=<value>` flags without requiring a docblock update.
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence config
	 *     wp intelligence config get --format=json
	 *     wp intelligence config get --format=json --reveal
	 *     wp intelligence config set --team=Platform --role=Developer
	 *     wp intelligence config set --wiki_default_status=private
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function config( $args, $assoc_args ) {
		$action     = $args[0] ?? 'get';
		$agent_slug = $assoc_args['agent'] ?? '';
		$format     = $assoc_args['format'] ?? 'table';

		if ( 'set' === $action ) {
			$input = array( 'agent_slug' => $agent_slug );

			// Iterate the live allow-list so any filter-registered key flows through
			// automatically, instead of drifting from a hardcoded copy. Catches the
			// historical class of bugs where a flag was advertised in the docblock
			// but silently dropped because it was missing from the allow-list.
			$string_keys = Intelligence_UpdateConfigAbility::allowed_string_keys();
			foreach ( $string_keys as $key ) {
				if ( isset( $assoc_args[ $key ] ) ) {
					$input[ $key ] = $assoc_args[ $key ];
				}
			}

			if ( ! empty( $assoc_args['context-server'] ) ) {
				$server_config = json_decode( $assoc_args['context-server'], true );

				if ( ! is_array( $server_config ) ) {
					WP_CLI::error( 'Invalid JSON for --context-server.' );
				}

				$server_key = $assoc_args['context-server-key'] ?? 'default';

				// Merge named server into existing context_servers.
				$existing_config                 = Intelligence_Config::get( $agent_slug );
				$existing_servers                = $existing_config['context_servers'] ?? array();
				$existing_servers[ $server_key ] = $server_config;
				$input['context_servers']        = $existing_servers;
			}

			if ( count( $input ) < 2 ) {
				$flag_hint = '--' . implode( ', --', $string_keys );
				WP_CLI::error( "No config values provided. Use {$flag_hint}, or --context-server. For subscriptions, use \"wp intelligence sources\"." );
			}

			$result = Intelligence_UpdateConfigAbility::execute( $input );

			if ( ! empty( $result['success'] ) ) {
				WP_CLI::success( $result['message'] );
			} else {
				WP_CLI::error( $result['message'] );
			}
		}

		$config = Intelligence_Config::get( $agent_slug );

		if ( empty( $config ) ) {
			WP_CLI::warning( 'No intelligence config found. Run "wp intelligence setup" first.' );
			return;
		}

		// Context-server credentials (headers, env, proxy and URL credentials) are
		// redacted in every format unless --reveal is passed explicitly.
		if ( empty( $assoc_args['reveal'] ) ) {
			$config = Intelligence_Config_Redaction::redact( $config );
		}

		// Mask values for any key that looks sensitive (api keys, tokens, secrets, passwords).
		// Defense-in-depth — credentials should be in DM auth, but if anyone hooks
		// `intelligence_config_string_keys` to add a credential here, at least it won't
		// print in the human table view.
		$is_sensitive = static function ( string $key ): bool {
			return (bool) preg_match( '/(_api_key|_token|_secret|_password)$/i', $key );
		};
		$mask         = static function ( $value ) {
			if ( ! is_string( $value ) || '' === $value ) {
				return $value;
			}
			$len = strlen( $value );
			if ( $len <= 8 ) {
				return str_repeat( '*', $len );
			}
			return substr( $value, 0, 4 ) . str_repeat( '*', max( 4, $len - 8 ) ) . substr( $value, -4 );
		};

		if ( 'json' === $format ) {
			// @phpstan-ignore-next-line CI fallback stubs omit WordPress' optional JSON flags parameter.
			WP_CLI::log( (string) wp_json_encode( $config, JSON_PRETTY_PRINT ) );
			return;
		}

		$rows = array();
		foreach ( $config as $key => $value ) {
			if ( 'subscriptions' === $key ) {
				$rows[] = array(
					'key'   => $key,
					'value' => count( $value ) . ' subscription(s) — use "wp intelligence sources list" for details',
				);
			} elseif ( 'context_servers' === $key && is_array( $value ) ) {
				$labels = array();
				foreach ( $value as $sk => $sv ) {
					$labels[] = $sk . ': ' . ( $sv['server_label'] ?? 'configured' );
				}
				$rows[] = array(
					'key'   => $key,
					'value' => implode( ', ', $labels ),
				);
			} elseif ( is_array( $value ) ) {
				$flat   = array_filter( $value, 'is_string' );
				$rows[] = array(
					'key'   => $key,
					'value' => count( $flat ) === count( $value ) ? implode( ', ', $value ) : wp_json_encode( $value ),
				);
			} else {
				$rows[] = array(
					'key'   => $key,
					'value' => $is_sensitive( $key ) ? $mask( $value ) : $value,
				);
			}
		}

		WP_CLI\Utils\format_items( 'table', $rows, array( 'key', 'value' ) );
	}

	/**
	 * Manage and inspect Intelligence search/read sources.
	 *
	 * ## OPTIONS
	 *
	 * [<action>]
	 * : Action to perform: list, inventory, subscriptions, status, doctor, add, remove, or import.
	 * ---
	 * options:
	 *   - list
	 *   - inventory
	 *   - subscriptions
	 *   - status
	 *   - doctor
	 *   - add
	 *   - remove
	 *   - import
	 * ---
	 *
	 * [<provider>]
	 * : Provider slug (e.g., slack, github, linear). Required for add/remove.
	 *
	 * [<type>]
	 * : Subscription type (e.g., channel, user, keyword, blog, repo). Required for add/remove.
	 *
	 * [<target>]
	 * : Target identifier (e.g., team-updates, jdoe). Required for add/remove.
	 *
	 * [--json=<json>]
	 * : JSON array of subscriptions for import. Each object: {provider, type, target}.
	 *
	 * [--agent=<slug>]
	 * : Agent slug. Auto-resolved if not specified.
	 *
	 * [--server=<key>]
	 * : For list/inventory/doctor, restrict remote provider discovery to one context server.
	 *
	 * [--provider=<slug>]
	 * : For list/inventory/doctor, restrict checks to one provider slug.
	 *
	 * [--tools]
	 * : Accepted for compatibility. Doctor loads matching providers and reports
	 *   search/read-shaped tool coverage by default.
	 *
	 * [--kind=<kind>]
	 * : For list/inventory, restrict to one or more row kinds (comma-separated): local, subscription, mcp-provider, ability.
	 *
	 * [--inventory]
	 * : For doctor, load and report every provider discovered from reachable servers,
	 *   in addition to configured source coverage.
	 *
	 * [--verbose]
	 * : For doctor, include discovered provider names in server summaries.
	 *
	 * [--no-tools]
	 * : For list/inventory/doctor, skip loading provider tools. Faster, but reports only MCP provider availability, not search/read tool coverage.
	 *
	 * [--format=<format>]
	 * : Output format for list/inventory/subscriptions/doctor.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence sources list
	 *     wp intelligence sources subscriptions
	 *     wp intelligence sources inventory --kind=mcp-provider --server=default
	 *     wp intelligence sources status --format=json
	 *     wp intelligence sources doctor --provider=slack
	 *     wp intelligence sources doctor --inventory --verbose
	 *     wp intelligence sources add slack channel team-updates
	 *     wp intelligence sources add slack user jdoe
	 *     wp intelligence sources add slack keyword "WordPress Studio"
	 *     wp intelligence sources add github repo example-org/example-repo
	 *     wp intelligence sources remove slack channel team-updates
	 *     wp intelligence sources import --json='[{"provider":"slack","type":"channel","target":"team-updates"}]'
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function sources( $args, $assoc_args ) {
		$action     = $args[0] ?? '';
		$agent_slug = $assoc_args['agent'] ?? '';
		if ( 'list' === $action || 'inventory' === $action || '' === $action ) {
			self::print_sources_inventory( $assoc_args, $agent_slug );
			return;
		}

		if ( 'subscriptions' === $action ) {
			self::print_source_subscriptions( $assoc_args, $agent_slug );
			return;
		}

		if ( 'status' === $action ) {
			unset( $assoc_args['tools'] );
			self::doctor_sources( $assoc_args, $agent_slug );
			return;
		}

		if ( 'doctor' === $action ) {
			self::doctor_sources( $assoc_args, $agent_slug );
			return;
		}

		if ( 'add' === $action || 'remove' === $action ) {
			$provider = $args[1] ?? '';
			$type     = $args[2] ?? '';
			$target   = $args[3] ?? '';

			if ( empty( $provider ) || empty( $type ) || empty( $target ) ) {
				WP_CLI::error( "Usage: wp intelligence sources {$action} <provider> <type> <target>" );
			}

			if ( 'add' === $action ) {
				if ( null === Intelligence_Config_Values::subscription( compact( 'provider', 'type', 'target' ) ) ) {
					WP_CLI::error( 'Invalid subscription: provider and type must be slugs (letters, digits, . _ -), target a plain identifier.' );
				}

				$added = Intelligence_Sources::add_subscription( $provider, $type, $target, $agent_slug );

				if ( $added ) {
					WP_CLI::success( "Added {$provider} {$type}: {$target}" );
				} else {
					WP_CLI::warning( "Subscription already exists: {$provider} {$type} {$target}" );
				}
			} else {
				$removed = Intelligence_Sources::remove_subscription( $provider, $type, $target, $agent_slug );

				if ( $removed ) {
					WP_CLI::success( "Removed {$provider} {$type}: {$target}" );
				} else {
					WP_CLI::warning( "Subscription not found: {$provider} {$type} {$target}" );
				}
			}

			return;
		}

		if ( 'import' === $action ) {
			$json = self::assoc_arg_value( $assoc_args, 'json' );

			if ( empty( $json ) ) {
				WP_CLI::error( 'Usage: wp intelligence sources import --json=\'[{"provider":"slack","type":"channel","target":"name"}]\'' );
			}

			$subscriptions = json_decode( $json, true );

			if ( ! is_array( $subscriptions ) ) {
				WP_CLI::error( 'Invalid JSON. Provide a JSON array of {provider, type, target} objects.' );
			}

			$result = Intelligence_UpdateConfigAbility::execute(
				array(
					'agent_slug'    => $agent_slug,
					'subscriptions' => $subscriptions,
				)
			);

			if ( ! empty( $result['success'] ) ) {
				$count = count( $result['config']['subscriptions'] ?? array() );
				WP_CLI::success( "Imported {$count} subscription(s)." );
			} else {
				WP_CLI::error( $result['message'] ?? 'Import failed.' );
			}

			return;
		}

		WP_CLI::error( 'Unknown action. Use: list, inventory, subscriptions, status, doctor, add, remove, or import.' );
	}

	/**
	 * Print the unified source inventory.
	 *
	 * @param array  $assoc_args CLI assoc args.
	 * @param string $agent_slug Agent slug.
	 */
	private static function print_sources_inventory( array $assoc_args, string $agent_slug ): void {
		$format = (string) ( $assoc_args['format'] ?? 'table' );
		$result = Intelligence_Source_Inventory::get(
			$agent_slug,
			array(
				'server'      => (string) ( $assoc_args['server'] ?? '' ),
				'provider'    => (string) ( $assoc_args['provider'] ?? '' ),
				'kind'        => (string) ( $assoc_args['kind'] ?? '' ),
				'check_tools' => ! isset( $assoc_args['no-tools'] ),
			)
		);

		if ( 'json' === $format ) {
			// @phpstan-ignore-next-line CI fallback stubs omit WordPress' optional JSON flags parameter.
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		$rows = array();
		foreach ( $result['rows'] as $row ) {
			$rows[] = array(
				'kind'   => (string) ( $row['kind'] ?? '' ),
				'name'   => (string) ( $row['name'] ?? '' ),
				'status' => (string) ( $row['status'] ?? '' ),
				'search' => ! empty( $row['search'] ) ? 'yes' : 'no',
				'read'   => ! empty( $row['read'] ) ? 'yes' : 'no',
				'server' => (string) ( $row['server'] ?? '' ),
			);
		}

		if ( empty( $rows ) ) {
			WP_CLI::warning( 'No Intelligence sources matched.' );
		} else {
			WP_CLI\Utils\format_items( 'table', $rows, array( 'kind', 'name', 'status', 'search', 'read', 'server' ) );
		}

		if ( ! empty( $result['errors'] ) ) {
			foreach ( (array) $result['errors'] as $error ) {
				WP_CLI::warning( (string) $error );
			}
		}
	}

	/**
	 * Print persisted source subscriptions.
	 *
	 * @param array  $assoc_args CLI assoc args.
	 * @param string $agent_slug Agent slug.
	 */
	private static function print_source_subscriptions( array $assoc_args, string $agent_slug ): void {
		$format        = $assoc_args['format'] ?? 'table';
		$subscriptions = Intelligence_Sources::configured_subscriptions( $agent_slug );

		if ( empty( $subscriptions ) ) {
			WP_CLI::log( 'No subscriptions configured. Use "wp intelligence sources add <provider> <type> <target>".' );
			return;
		}

		if ( 'json' === $format ) {
			// @phpstan-ignore-next-line CI fallback stubs omit WordPress' optional JSON flags parameter.
			WP_CLI::log( (string) wp_json_encode( $subscriptions, JSON_PRETTY_PRINT ) );
			return;
		}

		WP_CLI\Utils\format_items( 'table', $subscriptions, array( 'provider', 'type', 'target' ) );
	}

	/**
	 * Read a WP-CLI assoc arg, falling back to raw argv for nested command parser gaps.
	 *
	 * @param array  $assoc_args Parsed WP-CLI assoc args.
	 * @param string $name       Assoc arg name without leading dashes.
	 * @return string
	 */
	private static function assoc_arg_value( array $assoc_args, string $name ): string {
		$value = $assoc_args[ $name ] ?? '';
		if ( is_string( $value ) && '' !== $value ) {
			return $value;
		}

		$needle = '--' . $name . '=';
		foreach ( (array) ( $GLOBALS['argv'] ?? array() ) as $arg ) {
			$arg = (string) $arg;
			if ( 0 === strpos( $arg, $needle ) ) {
				return substr( $arg, strlen( $needle ) );
			}
		}

		return '';
	}

	/**
	 * Parse a comma-separated CLI argument into trimmed tokens.
	 *
	 * @param mixed $value Raw assoc arg value.
	 * @return string[]
	 */
	private static function csv_arg( $value ): array {
		if ( is_array( $value ) ) {
			$parts = array();
			foreach ( $value as $item ) {
				$parts = array_merge( $parts, self::csv_arg( $item ) );
			}
			return array_values( array_unique( $parts ) );
		}

		$value = trim( (string) $value );
		if ( '' === $value ) {
			return array();
		}

		return array_values( array_unique( array_filter( array_map( 'trim', explode( ',', $value ) ) ) ) );
	}

	/**
	 * Diagnose whether configured sources have matching remote providers.
	 *
	 * @param array  $assoc_args CLI assoc args.
	 * @param string $agent_slug Agent slug.
	 */
	private static function doctor_sources( array $assoc_args, string $agent_slug ): void {
		$format        = (string) ( $assoc_args['format'] ?? 'table' );
		$server_key    = (string) ( $assoc_args['server'] ?? '' );
		$provider_only = (string) ( $assoc_args['provider'] ?? '' );
		// A healthy source must be searchable, not just listed in provider discovery.
		$check_tools = ! isset( $assoc_args['no-tools'] );
		$inventory   = ! empty( $assoc_args['inventory'] );
		$verbose     = ! empty( $assoc_args['verbose'] );

		$subscriptions = Intelligence_Sources::configured_subscriptions( $agent_slug );
		$providers     = self::subscription_provider_counts( $subscriptions, $provider_only );
		$rows          = array();

		$rows[] = array(
			'kind'    => 'subscriptions',
			'name'    => 'configured',
			'status'  => empty( $subscriptions ) ? 'empty' : 'ok',
			'details' => empty( $subscriptions ) ? 'No configured source subscriptions.' : sprintf( '%d subscription(s), %d provider(s)', count( $subscriptions ), count( $providers ) ),
		);

		if ( '' === $provider_only || Intelligence_Conversation_Source::SLUG === $provider_only ) {
			$rows[] = Intelligence_Source_Inventory::conversation_row();
		}

		if ( '' !== $provider_only && Intelligence_Conversation_Source::SLUG !== $provider_only && ! isset( $providers[ $provider_only ] ) ) {
			$rows[] = array(
				'kind'    => 'provider',
				'name'    => $provider_only,
				'status'  => 'not-configured',
				'details' => 'No configured subscription uses this provider slug.',
			);
		}

		$servers = Intelligence_Context_Client::all_server_configs( $agent_slug );
		if ( empty( $servers ) ) {
			$rows[] = array(
				'kind'    => 'server',
				'name'    => '(none)',
				'status'  => 'missing',
				'details' => 'No context servers configured.',
			);
			self::print_sources_doctor_rows( $rows, $format, $inventory );
			return;
		}

		$run = Intelligence_Context_Client::connect_all(
			function ( $client, array $available_providers, string $active_server, array $provider_discovery = array() ) use ( $providers, $check_tools, $agent_slug, $inventory, $provider_only, $servers ) {
				$native_available = array_values( array_unique( array_map( 'strval', $available_providers ) ) );
				$check_providers  = array_keys( $providers );
				if ( $check_tools && $inventory && '' === $provider_only ) {
					$check_providers = array_values( array_unique( array_merge( $check_providers, $native_available ) ) );
				}
				$server_config    = is_array( $servers[ $active_server ] ?? null ) ? $servers[ $active_server ] : array();
				$is_two_step      = ! empty( $server_config['load_provider_tool'] );
				$discovery_status = (string) ( $provider_discovery['status'] ?? '' );
				if ( '' === $discovery_status ) {
					$discovery_status = $is_two_step
						? ( empty( $native_available ) ? 'transient_failure' : 'healthy' )
						: 'not_applicable';
				}
				$discovery_error = trim( (string) ( $provider_discovery['error'] ?? '' ) );
				$out             = array(
					'success'             => true,
					'available_providers' => $native_available,
					'checks'              => array(),
				);

				foreach ( $check_providers as $provider_slug ) {
					$native = Intelligence_Context_Client::context_provider( $provider_slug, $agent_slug, $active_server );
					if ( in_array( $discovery_status, array( 'healthy', 'empty_enum' ), true ) ) {
						if ( ! in_array( $native, $native_available, true ) ) {
							$out['checks'][ $provider_slug ] = array(
								'native' => $native,
								'status' => 'not-exposed',
							);
							continue;
						}
					} elseif ( 'not_applicable' !== $discovery_status ) {
						$out['checks'][ $provider_slug ] = array(
							'native' => $native,
							'status' => 'discovery-failed',
							'error'  => '' !== $discovery_error ? $discovery_error : sprintf( 'Provider list is unknown (%s).', $discovery_status ),
						);
						continue;
					}

					$check = array(
						'native' => $native,
						'status' => 'exposed',
					);

					if ( $check_tools ) {
						$tools = 'not_applicable' === $discovery_status
							? self::direct_server_tools( $client )
							: Intelligence_Context_Client::load_provider( $client, $native, 30.0, 1, $agent_slug, $active_server );
						if ( isset( $tools['error'] ) ) {
							$check['status'] = 'load-failed';
							$check['error']  = (string) $tools['error'];
						} else {
							$search_tools    = Intelligence_Provider_Tool_Resolver::pick( $tools, Intelligence_Provider_Tool_Resolver::INTENT_SEARCH );
							$read_tools      = self::unique_tools_by_name(
								array_merge(
									Intelligence_Provider_Tool_Resolver::pick( $tools, Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_ID ),
									Intelligence_Provider_Tool_Resolver::pick( $tools, Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_URL )
								)
							);
							$coverage        = self::provider_tool_coverage( $provider_slug, $tools, $search_tools, $read_tools );
							$check           = array_merge( $check, $coverage );
							$check['status'] = count( $search_tools ) > 0 ? 'searchable' : ( count( $read_tools ) > 0 ? 'readable' : 'raw-only' );
						}
					}

					$out['checks'][ $provider_slug ] = $check;
				}

				return $out;
			},
			$agent_slug,
			$server_key
		);

		$server_status = is_array( $run['servers'] ?? null ) ? $run['servers'] : array();
		$outcomes      = is_array( $run['results'] ?? null ) ? $run['results'] : array();

		if ( empty( $server_status ) && ! empty( $run['error'] ) ) {
			$rows[] = array(
				'kind'    => 'server',
				'name'    => '' !== $server_key ? $server_key : '(all)',
				'status'  => 'error',
				'details' => (string) $run['error'],
			);
			self::print_sources_doctor_rows( $rows, $format, $inventory );
			return;
		}

		foreach ( $server_status as $key => $info ) {
			$available = is_array( $outcomes[ $key ]['available_providers'] ?? null ) ? $outcomes[ $key ]['available_providers'] : array();
			$rows[]    = array(
				'kind'    => 'server',
				'name'    => (string) $key,
				'status'  => ! empty( $info['success'] ) ? 'ok' : ( 'authentication' === ( $info['failure_class'] ?? '' ) ? 'auth' : 'error' ),
				'details' => ! empty( $info['success'] )
					? sprintf( 'exposes %d provider(s)%s', count( $available ), $verbose && ! empty( $available ) ? ': ' . implode( ', ', $available ) : '' )
					: (string) ( $info['error'] ?? 'connection failed' ),
			);
		}

		$reported = array();
		foreach ( $providers as $provider => $count ) {
			$hits             = array();
			$searchable       = false;
			$provider_checked = false;
			$load_failed      = false;
			$discovery_failed = false;
			foreach ( $outcomes as $server => $outcome ) {
				$check = is_array( $outcome['checks'][ $provider ] ?? null ) ? $outcome['checks'][ $provider ] : array();
				if ( empty( $check ) || 'not-exposed' === ( $check['status'] ?? '' ) ) {
					continue;
				}
				$provider_checked = $provider_checked || $check_tools;
				$searchable       = $searchable || 'searchable' === ( $check['status'] ?? '' );
				$load_failed      = $load_failed || 'load-failed' === ( $check['status'] ?? '' );
				$discovery_failed = $discovery_failed || 'discovery-failed' === ( $check['status'] ?? '' );

				$detail = sprintf( '%s/%s: %s', (string) $server, (string) ( $check['native'] ?? $provider ), (string) ( $check['status'] ?? 'unknown' ) );
				if ( isset( $check['search'] ) || isset( $check['read'] ) ) {
					$detail .= self::format_provider_coverage_detail( $check );
				}
				if ( ! empty( $check['error'] ) ) {
					$detail .= ' - ' . (string) $check['error'];
				}
				$hits[] = $detail;
			}

			$rows[]                = array(
				'kind'    => 'provider',
				'name'    => (string) $provider,
				'status'  => empty( $hits ) ? 'unavailable' : ( $searchable ? 'ok' : ( $load_failed ? 'load-failed' : ( $discovery_failed ? 'discovery-failed' : ( ! $provider_checked ? 'ok' : 'no-search-tool' ) ) ) ),
				'details' => sprintf( '%d subscription(s); %s', (int) $count, empty( $hits ) ? 'not exposed by connected servers' : implode( '; ', $hits ) ),
			);
			$reported[ $provider ] = true;
		}

		if ( $check_tools && $inventory ) {
			$discovered = array();
			foreach ( $outcomes as $server => $outcome ) {
				$checks = is_array( $outcome['checks'] ?? null ) ? $outcome['checks'] : array();
				foreach ( $checks as $provider => $check ) {
					if ( isset( $reported[ $provider ] ) || ! is_array( $check ) || 'not-exposed' === ( $check['status'] ?? '' ) ) {
						continue;
					}
					$detail = sprintf( '%s/%s: %s', (string) $server, (string) ( $check['native'] ?? $provider ), (string) ( $check['status'] ?? 'unknown' ) );
					if ( isset( $check['search'] ) || isset( $check['read'] ) ) {
						$detail .= self::format_provider_coverage_detail( $check );
					}
					if ( ! empty( $check['error'] ) ) {
						$detail .= ' - ' . (string) $check['error'];
					}
					$discovered[ $provider ][] = $detail;
				}
			}

			foreach ( $discovered as $provider => $hits ) {
				$rows[] = array(
					'kind'    => 'mcp-provider',
					'name'    => (string) $provider,
					'status'  => 'discovered',
					'details' => implode( '; ', $hits ),
				);
			}
		}

		self::print_sources_doctor_rows( $rows, $format, $inventory );
	}

	/**
	 * Resolve the tool list for a direct-mode context server.
	 *
	 * @param object $client Connected MCP client.
	 * @return array Tool definitions, or an error envelope.
	 */
	private static function direct_server_tools( $client ): array {
		try {
			// @phpstan-ignore-next-line php-mcp-client exposes listTools() at runtime; scoped smoke doubles can shadow it in CI analysis.
			$listed = $client->listTools();
		} catch ( \Throwable $e ) {
			return array( 'error' => $e->getMessage() );
		}

		$tools = is_array( $listed ) ? ( $listed['tools'] ?? $listed ) : array();
		return is_array( $tools ) ? $tools : array( 'error' => 'Direct server returned no tool list.' );
	}

	/**
	 * Summarize provider tool coverage using generic capability classes.
	 *
	 * @param string $provider_slug Provider slug.
	 * @param array  $tools         Loaded provider tools.
	 * @param array  $search_tools  Search-shaped tools.
	 * @param array  $read_tools    Read/fetch-shaped tools.
	 * @return array<string,mixed>
	 */
	private static function provider_tool_coverage( string $provider_slug, array $tools, array $search_tools, array $read_tools ): array {
		$action_tools = self::action_shaped_tools( $tools );
		$covered      = self::unique_tools_by_name( array_merge( $search_tools, $read_tools ) );

		return array(
			'search'              => count( $search_tools ),
			'read'                => count( $read_tools ),
			'raw'                 => max( 0, count( self::named_tools( $tools ) ) - count( $covered ) ),
			'action'              => count( $action_tools ),
			'operator_translator' => self::has_operator_translator( $provider_slug ),
			'read_resolver'       => self::has_read_resolver( $provider_slug ),
		);
	}

	/**
	 * Format capability coverage for a provider detail line.
	 *
	 * @param array $check Provider check data.
	 * @return string
	 */
	private static function format_provider_coverage_detail( array $check ): string {
		return sprintf(
			' (search tools: %d, read tools: %d; operator translator: %s; read resolver: %s; raw/action-ish tools: %d/%d)',
			(int) ( $check['search'] ?? 0 ),
			(int) ( $check['read'] ?? 0 ),
			! empty( $check['operator_translator'] ) ? 'yes' : 'no',
			! empty( $check['read_resolver'] ) ? 'yes' : 'no',
			(int) ( $check['raw'] ?? 0 ),
			(int) ( $check['action'] ?? 0 )
		);
	}

	/**
	 * Detect whether any registered operator translator claims a provider.
	 *
	 * @param string $provider_slug Provider slug.
	 * @return bool
	 */
	private static function has_operator_translator( string $provider_slug ): bool {
		if ( ! class_exists( 'Intelligence_Search_Operator_Translator' ) ) {
			return false;
		}

		$result = Intelligence_Search_Operator_Translator::apply( $provider_slug, '', array() );
		return ! empty( $result['had_match'] );
	}

	/**
	 * Detect whether any read resolver declaration claims a provider.
	 *
	 * @param string $provider_slug Provider slug.
	 * @return bool
	 */
	private static function has_read_resolver( string $provider_slug ): bool {
		if ( ! class_exists( 'Intelligence_Read_Url_Matchers' ) ) {
			return false;
		}

		foreach ( Intelligence_Read_Url_Matchers::all_resolvers() as $resolver ) {
			if ( strtolower( (string) ( $resolver['provider'] ?? '' ) ) === $provider_slug ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Return tools that look like mutations or other action calls.
	 *
	 * @param array $tools Tool definitions.
	 * @return array
	 */
	private static function action_shaped_tools( array $tools ): array {
		$patterns = array( 'add', 'approve', 'assign', 'close', 'comment', 'create', 'delete', 'execute', 'merge', 'open', 'post', 'reply', 'resolve', 'run', 'send', 'set', 'start', 'stop', 'submit', 'transition', 'update', 'write' );
		$matches  = array();

		foreach ( self::named_tools( $tools ) as $tool ) {
			$name = strtolower( (string) ( $tool['name'] ?? '' ) );
			$desc = strtolower( (string) ( $tool['description'] ?? '' ) );
			$text = $name . ' ' . $desc;
			foreach ( $patterns as $pattern ) {
				if ( str_contains( $text, $pattern ) ) {
					$matches[] = $tool;
					break;
				}
			}
		}

		return self::unique_tools_by_name( $matches );
	}

	/**
	 * Return only named tool definitions.
	 *
	 * @param array $tools Tool definitions.
	 * @return array
	 */
	private static function named_tools( array $tools ): array {
		return array_values(
			array_filter(
				$tools,
				static function ( $tool ) {
					return is_array( $tool ) && '' !== (string) ( $tool['name'] ?? '' );
				}
			)
		);
	}

	/**
	 * Count subscription providers.
	 *
	 * @param array  $subscriptions Configured subscriptions.
	 * @param string $provider_only Optional provider filter.
	 * @return array<string,int>
	 */
	private static function subscription_provider_counts( array $subscriptions, string $provider_only = '' ): array {
		$providers = array();
		foreach ( $subscriptions as $subscription ) {
			$provider = (string) ( $subscription['provider'] ?? '' );
			if ( '' === $provider || ( '' !== $provider_only && $provider !== $provider_only ) ) {
				continue;
			}
			$providers[ $provider ] = ( $providers[ $provider ] ?? 0 ) + 1;
		}

		return $providers;
	}

	/**
	 * Deduplicate tool lists by declared name.
	 *
	 * @param array $tools Tool definitions.
	 * @return array
	 */
	private static function unique_tools_by_name( array $tools ): array {
		$seen   = array();
		$unique = array();
		foreach ( $tools as $tool ) {
			$name = is_array( $tool ) ? (string) ( $tool['name'] ?? '' ) : '';
			if ( '' === $name || isset( $seen[ $name ] ) ) {
				continue;
			}
			$seen[ $name ] = true;
			$unique[]      = $tool;
		}

		return $unique;
	}

	/**
	 * Print sources doctor rows.
	 *
	 * @param array  $rows Rows.
	 * @param string $format Output format.
	 */
	private static function print_sources_doctor_rows( array $rows, string $format, bool $inventory = false ): void {
		if ( 'json' === $format ) {
			$payload = array(
				'rows'      => $rows,
				'scope'     => $inventory ? 'configured-and-discovered' : 'configured',
				'inventory' => $inventory,
			);
			if ( class_exists( 'Intelligence_Provider_Diagnostics' ) ) {
				$payload = Intelligence_Provider_Diagnostics::attach(
					$payload,
					Intelligence_Provider_Diagnostics::from_source_rows( $rows )
				);
			}
			// @phpstan-ignore-next-line CI fallback stubs omit WordPress' optional JSON flags parameter.
			WP_CLI::log( (string) wp_json_encode( $payload, JSON_PRETTY_PRINT ) );
			return;
		}

		WP_CLI\Utils\format_items( 'table', $rows, array( 'kind', 'name', 'status', 'details' ) );
	}
}
