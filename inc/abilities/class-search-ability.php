<?php
/**
 * Search Ability
 *
 * Federated search across local Intelligence sources (wiki, memory),
 * configured remote MCP providers, and first-party Intelligence abilities
 * that expose a search action (e.g. YouTube). Delegates to Intelligence_Search
 * for orchestration, normalization, and ranking.
 *
 * @package Intelligence\Abilities
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Intelligence_SearchAbility
 *
 * @since 1.0.0
 */
class Intelligence_SearchAbility {

	/**
	 * Guard against double registration.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * Constructor.
	 */
	public function __construct() {
		if ( ! class_exists( 'WP_Ability' ) || self::$registered ) {
			return;
		}

		$this->register();
		self::$registered = true;
	}

	/**
	 * Register the ability with the Abilities API.
	 */
	private function register(): void {
		$register = function () {
			require_once __DIR__ . '/class-intelligence-ability-registration.php';
			Intelligence_Ability_Registration::ability(
				'intelligence/search',
				array(
					'label'               => __( 'Federated Search', 'intelligence' ),
					'description'         => __( 'Search across the local wiki, agent memory, configured MCP data sources, and first-party Intelligence abilities (e.g. YouTube). Returns a ranked, unified result list.', 'intelligence' ),
					'category'            => 'intelligence-search',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'query'             => array(
								'type'        => 'string',
								'description' => 'Search query string.',
								'minLength'   => 1,
							),
							'sources'           => array(
								'type'        => 'array',
								'description' => 'Restrict search to these source slugs (e.g. wiki, memory, remote provider slugs). Provider scopes may be named directly as provider:target without adding a persistent source subscription. Slack channels may also use #channel shorthand. Omit or empty = all configured.',
								'items'       => array( 'type' => 'string' ),
							),
							'limit'             => array(
								'type'        => 'integer',
								'description' => 'Max combined results after ranking. Default 20.',
								'minimum'     => 1,
								'maximum'     => 100,
								'default'     => 20,
							),
							'per_source'        => array(
								'type'        => 'integer',
								'description' => 'Max results per individual source before merging. Default 10.',
								'minimum'     => 1,
								'maximum'     => 100,
								'default'     => 10,
							),
							'include_remote'    => array(
								'type'        => 'boolean',
								'description' => 'Include remote MCP providers. Default true. Set false to skip remote context servers.',
								'default'     => true,
							),
							'include_abilities' => array(
								'type'        => 'boolean',
								'description' => 'Include first-party Intelligence abilities that expose a search action (e.g. YouTube). Default true. Set false along with include_remote for strictly-local search.',
								'default'     => true,
							),
							'agent_slug'        => array(
								'type'        => 'string',
								'description' => 'Agent slug. Auto-resolved if not specified.',
							),
							'server'            => array(
								'type'        => 'string',
								'description' => 'Named context server key (e.g., "example", "wporg"). Empty = all configured servers.',
							),
							'after'             => array(
								'type'        => 'string',
								'description' => 'Absolute lower bound. Accepts ISO-8601 (2026-01-01) or any strtotime()-parseable string. Results with timestamps older than this are dropped. Relative durations like "7d" are also accepted here.',
							),
							'before'            => array(
								'type'        => 'string',
								'description' => 'Absolute upper bound. Accepts ISO-8601 or parseable date. Results newer than this are dropped.',
							),
							'since'             => array(
								'type'        => 'string',
								'description' => 'Relative lower-bound duration (7d, 2w, 3m, 1y) or keyword (yesterday, last_24h). Used when `after` is empty.',
							),
							'until'             => array(
								'type'        => 'string',
								'description' => 'Relative upper-bound duration, paired with `since`.',
							),
							'timeframe'         => array(
								'type'        => 'string',
								'description' => 'Canned time range. Shortcut for `since`.',
								'enum'        => array(
									'last_hour',
									'last_24h',
									'last_day',
									'yesterday',
									'last_week',
									'last_month',
									'last_quarter',
									'last_year',
								),
							),
							'operators'         => array(
								'type'                 => 'object',
								'description'          => 'Provider-agnostic search operators. Each value is rewritten by the registered per-provider translator into that source\'s native query syntax. Operators a provider does not support surface in stats as `<provider>:operators.unmatched`. Recognized canonical names include `from`, `channel`, `thread`, `has`, `state`, `is`, `mentions`. Values may be strings or arrays.',
								'additionalProperties' => array(
									'oneOf' => array(
										array( 'type' => 'string' ),
										array(
											'type'  => 'array',
											'items' => array( 'type' => 'string' ),
										),
									),
								),
							),
							'must'              => array(
								'type'        => 'array',
								'description' => 'Terms or exact phrases every normalized result must contain after provider search returns.',
								'items'       => array( 'type' => 'string' ),
							),
							'exclude'           => array(
								'type'        => 'array',
								'description' => 'Terms that drop a normalized result when found in source, title, snippet, URL, or metadata.',
								'items'       => array( 'type' => 'string' ),
							),
							'exclude_bots'      => array(
								'type'        => 'boolean',
								'description' => 'Drop likely bot-authored messages and bot/noisy mirror channels after normalization.',
								'default'     => false,
							),
							'demote_bots'       => array(
								'type'        => 'boolean',
								'description' => 'Keep likely bot/noisy mirror results, but rank them below human context.',
								'default'     => false,
							),
							'debug_plan'        => array(
								'type'        => 'boolean',
								'description' => 'Include remote search execution and normalization drop diagnostics in stats.',
								'default'     => false,
							),
							'exhaustive'        => array(
								'type'        => 'boolean',
								'description' => 'Probe providers despite fresh unavailable health evidence and follow provider-declared continuation cursors where available. Default false.',
								'default'     => false,
							),
							'max_pages'         => array(
								'type'        => 'integer',
								'description' => 'Maximum pages per provider tool when exhaustive search is enabled.',
								'minimum'     => 1,
								'default'     => 10,
							),
							'idempotency_key'   => array(
								'type'        => 'string',
								'description' => 'Optional caller-supplied key to reconnect to the same remote workflow operation within the current principal session. Omit for a fresh search invocation.',
							),
							'continuation'      => array(
								'type'        => 'string',
								'description' => 'Opaque continuation returned by a prior authenticated remote search. Public/anonymous searches are not resumable.',
								'pattern'     => '^[A-Za-z0-9_-]{43}$',
								'minLength'   => 43,
								'maxLength'   => 43,
							),
							'wait'              => array(
								'type'        => 'integer',
								'description' => 'Total seconds to observe initial or resumed remote work. Defaults to five seconds; zero returns immediately and resumed zero-wait reads status without advancing provider work.',
								'minimum'     => 0,
								'maximum'     => 20,
								'default'     => 5,
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'          => array( 'type' => 'boolean' ),
							'query'            => array( 'type' => 'string' ),
							'results'          => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'source_type'  => array( 'type' => 'string' ),
										'source_label' => array( 'type' => 'string' ),
										'id'           => array( 'type' => 'string' ),
										'title'        => array( 'type' => 'string' ),
										'snippet'      => array( 'type' => 'string' ),
										'permalink'    => array( 'type' => 'string' ),
										'timestamp'    => array( 'type' => 'string' ),
										'score'        => array( 'type' => 'number' ),
										'access'       => array(
											'type'        => 'object',
											'description' => 'Provider-neutral principal, source_visibility, provenance, and diagnostics metadata for permission-safe citations.',
										),
										'meta'         => array( 'type' => 'object' ),
									),
								),
							),
							'stats'            => array(
								'type'        => 'object',
								'description' => 'Per-source outcomes: count, error, partial completion, and per-tool execution details when a remote provider has tied search tools.',
							),
							'providers'        => array(
								'type'        => 'array',
								'description' => 'Structured source/provider availability and capability diagnostics.',
							),
							'diagnostics'      => array(
								'type'        => 'array',
								'description' => 'Actionable source/provider diagnostics using canonical severity, code, provider, server, message, and next_commands fields.',
							),
							'window'           => array(
								'type'        => 'object',
								'description' => 'Resolved time window, present when any after/before/since/until/timeframe input was supplied.',
								'properties'  => array(
									'after'  => array( 'type' => 'string' ),
									'before' => array( 'type' => 'string' ),
									'label'  => array( 'type' => 'string' ),
								),
							),
							'error'            => array( 'type' => 'string' ),
							'remote_operation' => array(
								'type'        => 'object',
								'description' => 'Additive remote workflow operation identity for reconnect and cancellation when remote enrichment remains incomplete.',
							),
						),
					),
					'execute_callback'    => array( self::class, 'execute' ),
					'permission_callback' => array( Intelligence_Capabilities::class, 'can_read' ),
					'meta'                => array(
						'show_in_rest' => true,
						'mcp'          => array( 'public' => true ),
						'annotations'  => array(
							'readonly'    => true,
							'destructive' => false,
							'idempotent'  => true,
						),
					),
				)
			);
		};

		if ( doing_action( 'wp_abilities_api_init' ) ) {
			$register();
		} elseif ( ! did_action( 'wp_abilities_api_init' ) ) {
			add_action( 'wp_abilities_api_init', $register );
		} else {
			$register();
		}
	}

	/**
	 * Execute the search ability.
	 *
	 * @param array $input Ability input.
	 * @return array|WP_Error
	 */
	public static function execute( array $input ): array|WP_Error {
		$agent_error = Intelligence_Config::agent_slug_error( (string) ( $input['agent_slug'] ?? '' ) );
		if ( null !== $agent_error ) {
			return $agent_error;
		}

		$continuation = (string) ( $input['continuation'] ?? '' );
		if ( '' !== $continuation ) {
			$result = Intelligence_Search_Remote_Workflow::continue( $continuation, max( 0, min( 20, (int) ( $input['wait'] ?? 0 ) ) ) );
			return $result;
		}
		$query   = (string) ( $input['query'] ?? '' );
		$has_ops = is_array( $input['operators'] ?? null )
			&& ! empty( array_filter( (array) $input['operators'] ) );
		if ( '' === trim( $query ) && ! $has_ops ) {
			return array(
				'success' => false,
				'error'   => 'Query is required (or at least one search operator).',
				'results' => array(),
				'stats'   => array(),
				'query'   => '',
			);
		}

		$opts = array(
			'sources'           => (array) ( $input['sources'] ?? array() ),
			'limit'             => (int) ( $input['limit'] ?? 20 ),
			'per_source'        => (int) ( $input['per_source'] ?? 10 ),
			'agent_slug'        => (string) ( $input['agent_slug'] ?? '' ),
			'server_key'        => (string) ( $input['server'] ?? '' ),
			'include_remote'    => ! isset( $input['include_remote'] ) || (bool) $input['include_remote'],
			'include_abilities' => ! isset( $input['include_abilities'] ) || (bool) $input['include_abilities'],
			'after'             => (string) ( $input['after'] ?? '' ),
			'before'            => (string) ( $input['before'] ?? '' ),
			'since'             => (string) ( $input['since'] ?? '' ),
			'until'             => (string) ( $input['until'] ?? '' ),
			'timeframe'         => (string) ( $input['timeframe'] ?? '' ),
			'operators'         => is_array( $input['operators'] ?? null ) ? $input['operators'] : array(),
			'must'              => (array) ( $input['must'] ?? array() ),
			'exclude'           => (array) ( $input['exclude'] ?? array() ),
			'exclude_bots'      => ! empty( $input['exclude_bots'] ),
			'demote_bots'       => ! empty( $input['demote_bots'] ),
			'debug_plan'        => ! empty( $input['debug_plan'] ),
			'exhaustive'        => ! empty( $input['exhaustive'] ),
			'max_pages'         => max( 1, (int) ( $input['max_pages'] ?? 10 ) ),
			'idempotency_key'   => (string) ( $input['idempotency_key'] ?? '' ),
			// This is the first slice of the same bounded request budget used by
			// continuation reconnects. The workflow controller clamps it again.
			'workflow_wait_ms'  => max( 0, min( 20, (int) ( $input['wait'] ?? 5 ) ) ) * 1000,
			// In-process callers with no request deadline (the CLI) run remote
			// providers inline instead of through queued workflow branches.
			'remote_inline'     => ! empty( $input['remote_inline'] ),
		);

		return Intelligence_Search::run( $query, $opts );
	}
}
