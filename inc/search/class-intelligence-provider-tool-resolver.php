<?php
/**
 * Provider tool resolver — intent-aware tool-selection primitive for MCP providers.
 *
 * Scores a provider's tool list against a declared intent (search today;
 * fetch-by-id / fetch-by-url once the read lane lands) and returns every
 * tool tied at the max score so callers can fan out when a provider
 * exposes multiple equally-shaped tools (e.g. GitHub's four search-*
 * tools). Also builds the parameters map for a chosen tool + intent so
 * dispatch lanes never have to reach into a tool schema directly.
 *
 * Convention-driven and fully generic — no provider names appear in the
 * scoring, pattern, or identifier logic. Read-lane provider URL semantics
 * live in provider-declared resolver data.
 *
 * This class is the shared brain for the search lane
 * (`Intelligence_Search_Remote`) and the future read lane
 * (`Intelligence_Read_Remote`). Extracted first so the read verb PR
 * stays small and the search lane can be verified unchanged.
 *
 * @package Intelligence\Search
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Intent-aware tool-selection primitive shared by search and read lanes.
 *
 * @since 1.0.0
 */
final class Intelligence_Provider_Tool_Resolver {

	/**
	 * Intent: text query → list of matches.
	 */
	public const INTENT_SEARCH = 'search';

	/**
	 * Intent: id / slug → single resource.
	 *
	 * Reserved for the read lane. The scoring branch lives in
	 * this class but is not yet exercised by any consumer.
	 */
	public const INTENT_FETCH_BY_ID = 'fetch-by-id';

	/**
	 * Intent: URL → single resource.
	 *
	 * Reserved for the read lane.
	 */
	public const INTENT_FETCH_BY_URL = 'fetch-by-url';

	/**
	 * Tool-name patterns considered "search-shaped" when INTENT_SEARCH is active.
	 *
	 * A provider qualifies as searchable if it exposes any tool whose name
	 * contains one of these substrings. Start small; filterable via
	 * `intelligence_search_tool_patterns` so foreign MCP servers with
	 * different naming can participate.
	 *
	 * @var string[]
	 */
	private const SEARCH_TOOL_PATTERNS = array(
		'search',
		'query',
		'find',
		'logs', // datadog-style: describes "Search logs for..." in description.
		'list', // filterable list tools that accept a search param (e.g. records, sites).
	);

	/**
	 * Query-like parameter name patterns for INTENT_SEARCH. Matched as
	 * substrings against property keys (case-insensitive) in addition to
	 * the exact-name list. Catches APIs that name their search input
	 * "party_name", "event_filter", "activity_search", etc.
	 *
	 * @var string[]
	 */
	private const QUERY_PARAM_PATTERNS = array(
		'query',
		'search',
		'_name',  // party_name, entity_name, etc.
		'filter', // event_filter, activity_filter, etc.
	);

	/**
	 * Tool-name patterns considered "fetch-shaped" when INTENT_FETCH_BY_ID
	 * or INTENT_FETCH_BY_URL is active.
	 *
	 * A provider qualifies as readable if it exposes any tool whose name
	 * contains one of these substrings. Filterable via
	 * `intelligence_read_tool_patterns` so foreign MCP servers with
	 * different naming can participate.
	 *
	 * @var string[]
	 */
	private const FETCH_TOOL_PATTERNS = array(
		'get',
		'read',
		'fetch',
		'retrieve',
		'show',
		'view',
	);

	/**
	 * Canonical identifier param names. These names almost exclusively
	 * indicate a single-resource lookup input.
	 *
	 * @var string[]
	 */
	private const CANONICAL_ID_PARAMS = array(
		'id',
		'slug',
		'key',
		'number',
		'path',
		'name',
		'issue_number',
		'pull_number',
		'pr_number',
	);

	/**
	 * URL-shaped param names. Only relevant for INTENT_FETCH_BY_URL.
	 *
	 * @var string[]
	 */
	private const URL_PARAM_NAMES = array(
		'url',
		'link',
		'href',
		'permalink',
	);

	/**
	 * Name tokens that positively identify a read-only tool.
	 *
	 * @var string[]
	 */
	private const READ_VERBS = array(
		'get',
		'fetch',
		'read',
		'search',
		'list',
		'lookup',
		'find',
		'query',
		'retrieve',
		'show',
		'view',
		'describe',
	);

	/**
	 * Name tokens that mark a tool as state-changing anywhere in its name.
	 *
	 * @var string[]
	 */
	private const MUTATING_VERBS = array(
		'create',
		'update',
		'delete',
		'remove',
		'send',
		'write',
		'edit',
		'modify',
		'insert',
		'upsert',
		'publish',
		'unpublish',
		'destroy',
		'purge',
		'upload',
		'invite',
		'approve',
		'revoke',
		'grant',
		'execute',
		'deploy',
		'submit',
		'restart',
		'unarchive',
		'save',
		'replace',
		'import',
	);

	/**
	 * Tokens that are state-changing verbs when they lead a tool name but
	 * common nouns elsewhere (`post_message` vs `get-post`).
	 *
	 * @var string[]
	 */
	private const LEADING_MUTATING_VERBS = array(
		'post',
		'add',
		'set',
		'put',
		'patch',
		'close',
		'reopen',
		'merge',
		'move',
		'rename',
		'assign',
		'unassign',
		'archive',
		'cancel',
		'trigger',
		'run',
		'start',
		'stop',
		'mark',
		'transition',
		'comment',
		'reply',
		'react',
		'pin',
		'unpin',
		'star',
		'unstar',
		'tag',
		'label',
		'resolve',
		'enable',
		'disable',
		'kill',
		'reset',
		'link',
		'unlink',
		'subscribe',
		'unsubscribe',
		'follow',
		'unfollow',
		'note',
		'notify',
		'schedule',
		'book',
		'approve',
		'reject',
		'block',
		'unblock',
		'ban',
		'mute',
		'clear',
		'sync',
		'invoke',
		'call',
	);

	/**
	 * Whether a provider tool is positively identified as read-only.
	 *
	 * Read and search lanes only auto-select read-only tools. A tool qualifies
	 * when its MCP annotations declare `readOnlyHint: true`, or when its name
	 * carries a read verb and no state-changing verb. An explicit
	 * `readOnlyHint: false` or `destructiveHint: true` always disqualifies it.
	 * Operators can allowlist or deny specific tools through the
	 * `intelligence_provider_tool_is_read_only` filter.
	 *
	 * @since 1.1.3
	 *
	 * @param array $tool Tool definition.
	 * @return bool
	 */
	public static function is_read_only_tool( array $tool ): bool {
		$name        = (string) ( $tool['name'] ?? '' );
		$annotations = is_array( $tool['annotations'] ?? null ) ? $tool['annotations'] : array();
		foreach ( array( 'readOnlyHint', 'destructiveHint' ) as $hint ) {
			if ( ! array_key_exists( $hint, $annotations ) && array_key_exists( $hint, $tool ) ) {
				$annotations[ $hint ] = $tool[ $hint ];
			}
		}

		$read_only_hint   = array_key_exists( 'readOnlyHint', $annotations ) ? self::bool_hint( $annotations['readOnlyHint'] ) : null;
		$destructive_hint = array_key_exists( 'destructiveHint', $annotations ) ? self::bool_hint( $annotations['destructiveHint'] ) : null;

		if ( false === $read_only_hint || ( true === $destructive_hint && true !== $read_only_hint ) ) {
			$read_only = false;
		} elseif ( true === $read_only_hint ) {
			$read_only = true;
		} else {
			$read_only = self::name_is_read_only( $name, (string) ( $tool['description'] ?? '' ) );
		}

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filter whether a provider tool may be auto-selected by read/search lanes.
			 *
			 * @since 1.1.3
			 *
			 * @param bool  $read_only Whether the tool is treated as read-only.
			 * @param array $tool      Tool definition.
			 */
			$read_only = (bool) apply_filters( 'intelligence_provider_tool_is_read_only', $read_only, $tool );
		}

		return $read_only;
	}

	/**
	 * Name-based read-only check: requires a read verb, rejects mutating verbs.
	 *
	 * A noun-only name (no read or mutating verb, e.g. `blog-sites`) qualifies
	 * only when the description opens with a read verb and its opening clause
	 * carries no mutating verb.
	 *
	 * @param string $name        Tool name.
	 * @param string $description Tool description.
	 * @return bool
	 */
	private static function name_is_read_only( string $name, string $description = '' ): bool {
		$tokens = self::name_tokens( $name );
		if ( empty( $tokens ) ) {
			return false;
		}

		if ( in_array( $tokens[0], self::LEADING_MUTATING_VERBS, true ) || array_intersect( $tokens, self::MUTATING_VERBS ) ) {
			return false;
		}

		if ( array_intersect( $tokens, self::READ_VERBS ) ) {
			return true;
		}

		$desc_tokens = self::name_tokens( substr( $description, 0, 80 ) );
		if ( empty( $desc_tokens ) ) {
			return false;
		}
		if ( array_intersect( $desc_tokens, self::MUTATING_VERBS ) ) {
			return false;
		}

		return in_array( $desc_tokens[0], array_merge( self::READ_VERBS, array( 'filter', 'look', 'return', 'returns', 'gets', 'fetches', 'reads', 'searches', 'lists', 'retrieves', 'shows', 'finds' ) ), true );
	}

	/**
	 * Split a tool name into lowercase word tokens (snake, kebab, camel, dotted).
	 *
	 * @param string $name Tool name.
	 * @return string[]
	 */
	private static function name_tokens( string $name ): array {
		$name  = (string) preg_replace( '/([a-z0-9])([A-Z])/', '$1 $2', $name );
		$parts = preg_split( '/[^A-Za-z0-9]+/', strtolower( $name ) );
		return array_values( array_filter( is_array( $parts ) ? $parts : array(), static fn( $part ) => '' !== $part ) );
	}

	/**
	 * Normalize an annotation hint value.
	 *
	 * @param mixed $value Hint value.
	 * @return bool|null
	 */
	private static function bool_hint( $value ): ?bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			$lc = strtolower( trim( $value ) );
			if ( in_array( $lc, array( 'true', '1', 'yes' ), true ) ) {
				return true;
			}
			if ( in_array( $lc, array( 'false', '0', 'no' ), true ) ) {
				return false;
			}
		}
		if ( is_int( $value ) ) {
			return 1 === $value;
		}
		return null;
	}

	/**
	 * Score + pick the best tool(s) in a loaded provider's tool list for
	 * the given intent.
	 *
	 * Returns every tool tied at the max score so multi-tool providers
	 * (GitHub-style: search-issues, search-code, search-pull-requests,
	 * search-repositories) fan out; single-tool providers stay efficient
	 * with one call.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $tools   Tool list as returned by
	 *                        Intelligence_Context_Client::load_provider().
	 * @param string $intent  One of the INTENT_* constants.
	 * @param array  $context Optional context for future intents (unused
	 *                        today by INTENT_SEARCH).
	 * @return array[] Zero or more tool definitions, all tied at max score.
	 */
	public static function pick( array $tools, string $intent, array $context = array() ): array {
		unset( $context ); // Reserved for fetch intents.

		// Filter out the 'error' key if present (load_provider returns errors that way).
		// Only tools positively identified as read-only are eligible: these
		// lanes run on behalf of read-capable callers with stored credentials.
		$candidates = array();
		foreach ( $tools as $tool ) {
			if ( is_array( $tool ) && ! empty( $tool['name'] ) && self::is_read_only_tool( $tool ) ) {
				$candidates[] = $tool;
			}
		}

		$scored = array();
		foreach ( $candidates as $tool ) {
			$score = self::score_tool( $tool, $intent );
			if ( $score > 0 ) {
				$scored[] = array(
					'tool'  => $tool,
					'score' => $score,
				);
			}
		}

		if ( empty( $scored ) ) {
			return array();
		}

		$max = 0;
		foreach ( $scored as $s ) {
			if ( $s['score'] > $max ) {
				$max = $s['score'];
			}
		}

		// Preserve the provider's declared tool order among ties
		// (PHP array iteration is insertion-ordered) so small schema
		// changes don't shuffle the call order.
		$top = array();
		foreach ( $scored as $s ) {
			if ( $s['score'] === $max ) {
				$top[] = $s['tool'];
			}
		}

		return $top;
	}

	/**
	 * Build parameters for a chosen tool + intent + input.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $tool   Tool definition as returned by load_provider().
	 * @param string $intent One of the INTENT_* constants.
	 * @param array  $input  Intent-specific input. For INTENT_SEARCH:
	 *                       { query, per_source, window }.
	 * @return array
	 */
	public static function build_params( array $tool, string $intent, array $input ): array {
		if ( self::INTENT_SEARCH === $intent ) {
			return self::build_search_params(
				$tool,
				(string) ( $input['query'] ?? '' ),
				(int) ( $input['per_source'] ?? 10 ),
				is_array( $input['window'] ?? null ) ? $input['window'] : array(),
				is_array( $input['extra'] ?? null ) ? $input['extra'] : array()
			);
		}

		if ( self::INTENT_FETCH_BY_ID === $intent || self::INTENT_FETCH_BY_URL === $intent ) {
			return self::build_fetch_params( $tool, $intent, $input );
		}

		return array();
	}

	/**
	 * Return schema-declared continuation input details, or an empty array.
	 *
	 * @param array $tool Provider tool definition.
	 * @return array{param:string,kind:string}|array{}
	 */
	public static function pagination_spec( array $tool ): array {
		$schema = is_array( $tool['inputSchema'] ?? null ) ? $tool['inputSchema'] : array();
		$props  = is_array( $schema['properties'] ?? null ) ? $schema['properties'] : array();

		foreach ( array( 'cursor', 'page_token', 'next_cursor', 'continuation_token' ) as $name ) {
			foreach ( $props as $key => $def ) {
				if ( strtolower( (string) $key ) !== $name ) {
					continue;
				}
				if ( self::is_string_like_param( $def ) || self::is_integer_param( $def ) ) {
					return array(
						'param' => (string) $key,
						'kind'  => 'cursor',
					);
				}
			}
		}

		return array();
	}

	/**
	 * Score how well a tool matches an intent. 0 = not a match.
	 *
	 * @param array  $tool   Tool definition.
	 * @param string $intent One of the INTENT_* constants.
	 * @return int
	 */
	private static function score_tool( array $tool, string $intent ): int {
		if ( self::INTENT_SEARCH === $intent ) {
			/**
			 * Filter the search tool-name patterns.
			 *
			 * Lets foreign MCP servers with non-standard naming participate
			 * without modifying core. Default list is deliberately small.
			 *
			 * @since 1.0.0
			 *
			 * @param string[] $patterns Substrings to match against tool names.
			 */
			$patterns = (array) apply_filters( 'intelligence_search_tool_patterns', self::SEARCH_TOOL_PATTERNS );
			return self::score_search_tool( $tool, $patterns );
		}

		if ( self::INTENT_FETCH_BY_ID === $intent || self::INTENT_FETCH_BY_URL === $intent ) {
			/**
			 * Filter the fetch tool-name patterns.
			 *
			 * Lets foreign MCP servers with non-standard naming participate
			 * in the read lane. Default list covers the common verbs.
			 *
			 * @since 1.0.0
			 *
			 * @param string[] $patterns Substrings to match against tool names.
			 */
			$patterns = (array) apply_filters( 'intelligence_read_tool_patterns', self::FETCH_TOOL_PATTERNS );
			return self::score_fetch_tool( $tool, $patterns, $intent );
		}

		return 0;
	}

	/**
	 * Score how search-shaped a tool is. Higher = more likely a text
	 * search. 0 = not search-shaped at all.
	 *
	 * Components:
	 *  +100 tool name is literally `search`
	 *   +50 has canonical query param (`query`/`q`/`search`/`keyword`/`term`)
	 *   +25 description opens with a search verb
	 *   +10 tool name substring matches a search pattern (`search`, `logs`, etc.)
	 *   +15 has any query-like param at all
	 *   −40 has a required resource identifier (e.g. `site_id`,
	 *       `team_slug`, `record_id`) — scoped tools are less general
	 *   −20 has an identifier-shaped param at all (even optional) — many
	 *       MCP servers describe the param as optional in JSON-Schema but
	 *       reject calls without it at runtime
	 *   +10 accepts a limit-like param (list-returning shape)
	 *
	 * @param array    $tool     Tool definition.
	 * @param string[] $patterns Tool-name substring patterns.
	 * @return int Score, or 0 if not search-shaped.
	 */
	private static function score_search_tool( array $tool, array $patterns ): int {
		$score   = 0;
		$name_lc = strtolower( (string) ( $tool['name'] ?? '' ) );

		$has_query_like  = self::has_query_param( $tool );
		$has_canonical_q = self::has_canonical_query_param( $tool );

		if ( ! $has_query_like ) {
			return 0;
		}

		if ( 'search' === $name_lc ) {
			$score += 100;
		}

		if ( $has_canonical_q ) {
			$score += 50;
		}

		if ( self::description_declares_search( $tool ) ) {
			$score += 25;
		}

		foreach ( $patterns as $pattern ) {
			if ( str_contains( $name_lc, strtolower( (string) $pattern ) ) ) {
				$score += 10;
				break;
			}
		}

		$score += 15;

		if ( self::requires_resource_identifier( $tool ) ) {
			$score -= 40;
		}

		// Penalize tools that declare an identifier-shaped param at all,
		// even when the schema doesn't mark it required. A tool without
		// any identifier param is more general and more likely the right
		// pick for ad-hoc text search.
		if ( self::declares_resource_identifier( $tool ) ) {
			$score -= 20;
		}

		if ( self::has_limit_param( $tool ) ) {
			$score += 10;
		}

		return $score;
	}

	/**
	 * Score how fetch-shaped a tool is for a single-resource lookup. 0 =
	 * not fetch-shaped at all.
	 *
	 * Components (INTENT_FETCH_BY_ID):
	 *   +100 tool name is exactly `get` / `get-page` / `read` / `fetch`
	 *    +50 has a canonical identifier param (`id`/`slug`/`key`/`number`/`path`)
	 *    +25 description opens with a fetch verb
	 *    +15 accepts any identifier-shaped param
	 *    +10 tool name substring matches a fetch pattern (`get`, `read`, ...)
	 *   −40 required params include a query-shaped param (search tools get
	 *        penalized in the fetch lane, mirroring the generality penalty)
	 *   −20 has a limit-like param (list-returning shape)
	 *    +5 response schema advertises an object/body/content shape
	 *
	 * INTENT_FETCH_BY_URL adds:
	 *    +30 if a URL-shaped param (`url`/`link`/`href`) exists
	 *
	 * @param array    $tool     Tool definition.
	 * @param string[] $patterns Tool-name substring patterns (filtered).
	 * @param string   $intent   INTENT_FETCH_BY_ID or INTENT_FETCH_BY_URL.
	 * @return int Score, or 0 if not fetch-shaped.
	 */
	private static function score_fetch_tool( array $tool, array $patterns, string $intent ): int {
		$name_lc = strtolower( (string) ( $tool['name'] ?? '' ) );

		$has_canonical_id = self::has_canonical_id_param( $tool );
		$declares_id      = self::declares_id_param( $tool );
		$has_url          = self::has_url_param( $tool );

		// A tool that exposes no identifier-shaped *or* URL-shaped input
		// cannot be a fetch-by-one target, even if its name starts with
		// `get`. Fail fast.
		if ( ! $has_canonical_id && ! $declares_id && ! $has_url ) {
			return 0;
		}

		$score = 0;

		// Exact match on canonical fetch names. `get-page`, `get_page`,
		// and `getPage` should all tie at +100 — normalize punctuation
		// before comparing.
		$name_norm = str_replace( array( '-', '_' ), '', $name_lc );
		foreach ( array( 'get', 'getpage', 'read', 'fetch' ) as $canonical ) {
			if ( $name_norm === $canonical ) {
				$score += 100;
				break;
			}
		}

		if ( $has_canonical_id ) {
			$score += 50;
		} elseif ( $declares_id ) {
			$score += 15;
		}

		if ( self::description_declares_fetch( $tool ) ) {
			$score += 25;
		}

		foreach ( $patterns as $pattern ) {
			if ( str_contains( $name_lc, strtolower( (string) $pattern ) ) ) {
				$score += 10;
				break;
			}
		}

		if ( self::required_has_query_shape( $tool ) ) {
			$score -= 40;
		}

		if ( self::has_limit_param( $tool ) ) {
			$score -= 20;
		}

		if ( self::response_hints_single_item( $tool ) ) {
			$score += 5;
		}

		if ( self::INTENT_FETCH_BY_URL === $intent && $has_url ) {
			$score += 30;
		}

		return $score;
	}

	/**
	 * Build parameters for a fetch tool + ref input.
	 *
	 * Priority order:
	 *  1. For FETCH_BY_URL, if the tool has a URL-shaped param, set it
	 *     to the full URL — providers that accept URLs directly
	 *     (some tools take a slug/path; others take full URLs)
	 *     get the cleanest call.
	 *  2. Otherwise, set an identifier-shaped param using the
	 *     `source-id` / slug / URL-derived id the caller supplies.
	 *  3. Additional params declared by the caller (`extra`) are mapped
	 *     through when they match a declared prop name. Lets consumers
	 *     pass `depth`, `comments`, etc. without the resolver knowing
	 *     about them.
	 *
	 * @param array  $tool   Tool definition.
	 * @param string $intent INTENT_FETCH_BY_ID or INTENT_FETCH_BY_URL.
	 * @param array  $input  { id?: string, url?: string, extra?: array }
	 * @return array
	 */
	private static function build_fetch_params( array $tool, string $intent, array $input ): array {
		$schema = $tool['inputSchema'] ?? array();
		$props  = is_array( $schema ) ? ( $schema['properties'] ?? $schema ) : array();
		if ( ! is_array( $props ) ) {
			$props = array();
		}

		$id     = (string) ( $input['id'] ?? '' );
		$url    = (string) ( $input['url'] ?? '' );
		$extra  = is_array( $input['extra'] ?? null ) ? $input['extra'] : array();
		$pinned = is_array( $input['pinned'] ?? null ) ? $input['pinned'] : array();

		$params = array();

		// URL-first: if the tool has a URL-shaped param and we have a URL,
		// that's the cleanest call.
		if ( self::INTENT_FETCH_BY_URL === $intent && '' !== $url ) {
			foreach ( $props as $prop_key => $def ) {
				if ( ! is_string( $prop_key ) || ! self::is_string_param( $def ) ) {
					continue;
				}
				if ( in_array( strtolower( $prop_key ), self::URL_PARAM_NAMES, true ) ) {
					$params[ $prop_key ] = $url;
					break;
				}
			}
		}

		if ( empty( $params ) ) {
			// Identifier-shaped param: canonical names win, then substring.
			$value = '' !== $id ? $id : $url; // Fall back to URL if nothing else.

			$matched = false;
			foreach ( self::CANONICAL_ID_PARAMS as $canonical ) {
				foreach ( $props as $prop_key => $def ) {
					if ( ! is_string( $prop_key ) ) {
						continue;
					}
					if ( strtolower( $prop_key ) === $canonical && self::is_string_like_param( $def ) ) {
						$params[ $prop_key ] = $value;
						$matched             = true;
						break 2;
					}
				}
			}

			// Substring fallback — any string/integer prop whose name
			// contains one of the identifier patterns.
			if ( ! $matched ) {
				$identifier_patterns = array( '_id', '_slug', 'number', 'identifier' );
				foreach ( $props as $prop_key => $def ) {
					if ( ! is_string( $prop_key ) || ! self::is_string_like_param( $def ) ) {
						continue;
					}
					$lc = strtolower( $prop_key );
					foreach ( $identifier_patterns as $pat ) {
						if ( str_contains( $lc, $pat ) ) {
							$params[ $prop_key ] = $value;
							$matched             = true;
							break 2;
						}
					}
				}
			}
		}

		// Resolver-pinned params (declared by URL resolvers) apply next and
		// may set any declared prop, including the identifier.
		$protected = array();
		foreach ( array_keys( $params ) as $param_key ) {
			$protected[ strtolower( (string) $param_key ) ] = true;
		}
		foreach ( $pinned as $pinned_key => $pinned_val ) {
			if ( ! is_string( $pinned_key ) || null === $pinned_val ) {
				continue;
			}
			$pinned_lc = strtolower( $pinned_key );
			foreach ( $props as $prop_key => $_def ) {
				if ( is_string( $prop_key ) && strtolower( $prop_key ) === $pinned_lc ) {
					$params[ $prop_key ] = $pinned_val;
					break;
				}
			}
			$protected[ $pinned_lc ] = true;
		}

		// Passthrough caller extras when the tool declares a matching prop.
		// Lets callers pass hints like `depth`, `comments`, `thread` without
		// the resolver knowing about them. Extras never replace the
		// identifier/URL param or a resolver-pinned param.
		if ( ! empty( $extra ) ) {
			foreach ( $extra as $extra_key => $extra_val ) {
				if ( ! is_string( $extra_key ) || null === $extra_val ) {
					continue;
				}
				$extra_lc = strtolower( $extra_key );
				if ( isset( $protected[ $extra_lc ] ) ) {
					continue;
				}
				foreach ( $props as $prop_key => $_def ) {
					if ( is_string( $prop_key ) && strtolower( $prop_key ) === $extra_lc ) {
						$params[ $prop_key ] = $extra_val;
						break;
					}
				}
			}
		}

		return $params;
	}

	/**
	 * True if the tool exposes a canonical single-resource identifier
	 * param (`id`, `slug`, `key`, `number`, `path`, `name`, etc.).
	 *
	 * @param array $tool Tool definition.
	 * @return bool
	 */
	private static function has_canonical_id_param( array $tool ): bool {
		$schema = $tool['inputSchema'] ?? array();
		$props  = is_array( $schema ) ? ( $schema['properties'] ?? $schema ) : array();
		if ( ! is_array( $props ) ) {
			return false;
		}
		foreach ( $props as $key => $def ) {
			if ( ! is_string( $key ) ) {
				continue;
			}
			if ( in_array( strtolower( $key ), self::CANONICAL_ID_PARAMS, true ) && self::is_string_like_param( $def ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * True if the tool declares any identifier-shaped param (required
	 * or not, canonical or substring-matched). Weaker signal than
	 * has_canonical_id_param() — catches `issue_number`, `record_id`,
	 * `item_identifier`, etc.
	 *
	 * @param array $tool Tool definition.
	 * @return bool
	 */
	private static function declares_id_param( array $tool ): bool {
		$schema = $tool['inputSchema'] ?? array();
		$props  = is_array( $schema ) ? ( $schema['properties'] ?? $schema ) : array();
		if ( ! is_array( $props ) ) {
			return false;
		}
		$patterns = array( '_id', '_slug', 'number', 'identifier', '_key', '_name' );
		foreach ( $props as $key => $def ) {
			if ( ! is_string( $key ) ) {
				continue;
			}
			if ( ! self::is_string_like_param( $def ) ) {
				continue;
			}
			$lc = strtolower( $key );
			foreach ( $patterns as $pat ) {
				if ( str_contains( $lc, $pat ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * True if the tool exposes a URL-shaped input param.
	 *
	 * @param array $tool Tool definition.
	 * @return bool
	 */
	private static function has_url_param( array $tool ): bool {
		$schema = $tool['inputSchema'] ?? array();
		$props  = is_array( $schema ) ? ( $schema['properties'] ?? $schema ) : array();
		if ( ! is_array( $props ) ) {
			return false;
		}
		foreach ( $props as $key => $def ) {
			if ( ! is_string( $key ) ) {
				continue;
			}
			if ( in_array( strtolower( $key ), self::URL_PARAM_NAMES, true ) && self::is_string_param( $def ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * True if the tool's description opens with fetch-intent language.
	 *
	 * @param array $tool Tool definition.
	 * @return bool
	 */
	private static function description_declares_fetch( array $tool ): bool {
		$desc = strtolower( trim( (string) ( $tool['description'] ?? '' ) ) );
		if ( '' === $desc ) {
			return false;
		}
		$head = substr( $desc, 0, 80 );
		foreach ( array( 'get ', 'fetch ', 'read ', 'retrieve ', 'show ', 'view ', 'return the ', 'return a ' ) as $prefix ) {
			if ( str_starts_with( $head, $prefix ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * True if the tool's required-params list contains a query-shaped
	 * param (the fetch lane's mirror of the search lane's resource-id
	 * penalty). A tool that *requires* a query is almost always a
	 * list/search tool, not a fetch-by-one tool.
	 *
	 * @param array $tool Tool definition.
	 * @return bool
	 */
	private static function required_has_query_shape( array $tool ): bool {
		$schema   = $tool['inputSchema'] ?? array();
		$required = array();
		if ( is_array( $schema ) && isset( $schema['required'] ) && is_array( $schema['required'] ) ) {
			$required = $schema['required'];
		} else {
			$props = is_array( $schema ) ? ( $schema['properties'] ?? $schema ) : array();
			if ( is_array( $props ) ) {
				foreach ( $props as $key => $def ) {
					if ( is_array( $def ) && ! empty( $def['required'] ) && is_string( $key ) ) {
						$required[] = $key;
					}
				}
			}
		}
		$canonical_q = array( 'query', 'q', 'search', 'keyword', 'term' );
		foreach ( $required as $param ) {
			if ( ! is_string( $param ) ) {
				continue;
			}
			if ( in_array( strtolower( $param ), $canonical_q, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * True if the tool's output schema advertises a single-item shape —
	 * i.e. it returns an object with body/content/page-like fields rather
	 * than a list. Best-effort: missing schemas are treated as unknown,
	 * not negative.
	 *
	 * @param array $tool Tool definition.
	 * @return bool
	 */
	private static function response_hints_single_item( array $tool ): bool {
		$out = $tool['outputSchema'] ?? $tool['output_schema'] ?? null;
		if ( ! is_array( $out ) ) {
			return false;
		}
		$type = $out['type'] ?? '';
		if ( is_array( $type ) ) {
			$type = reset( $type );
		}
		if ( 'array' === strtolower( (string) $type ) ) {
			return false;
		}
		$props = is_array( $out['properties'] ?? null ) ? $out['properties'] : array();
		foreach ( array( 'body', 'content', 'html', 'markdown', 'page' ) as $field ) {
			if ( isset( $props[ $field ] ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * True if a JSON-Schema property definition describes a string- or
	 * integer-typed param (identifier params can be either, e.g.
	 * `issue_number: integer`, `slug: string`).
	 *
	 * @param mixed $def Property definition.
	 * @return bool
	 */
	private static function is_string_like_param( $def ): bool {
		if ( ! is_array( $def ) ) {
			return false;
		}
		$type    = $def['type'] ?? null;
		$allowed = array( 'string', 'integer', 'number' );
		if ( is_string( $type ) ) {
			return in_array( strtolower( $type ), $allowed, true );
		}
		if ( is_array( $type ) ) {
			foreach ( $type as $t ) {
				if ( is_string( $t ) && in_array( strtolower( $t ), $allowed, true ) ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * True if the schema declares an integer-typed param.
	 *
	 * @param mixed $def Property schema fragment.
	 * @return bool
	 */
	private static function is_integer_param( $def ): bool {
		if ( ! is_array( $def ) ) {
			return false;
		}
		$type = $def['type'] ?? null;
		if ( is_string( $type ) ) {
			$lc = strtolower( $type );
			return 'integer' === $lc || 'number' === $lc;
		}
		if ( is_array( $type ) ) {
			foreach ( $type as $t ) {
				if ( ! is_string( $t ) ) {
					continue;
				}
				$lc = strtolower( $t );
				if ( 'integer' === $lc || 'number' === $lc ) {
					return true;
				}
			}
		}
		return false;
	}

	/**
	 * Compute the lookback in whole days from a window's `after` value.
	 *
	 * Returns null when the timestamp is unparseable. Future-dated `after`
	 * collapses to 1 day. The minimum is clamped to 1 — a "0-day" search
	 * is meaningless.
	 *
	 * @param string $after_iso ISO-8601 lower-bound timestamp.
	 * @return int|null
	 */
	private static function compute_lookback_days( string $after_iso ): ?int {
		$after = strtotime( $after_iso );
		if ( false === $after ) {
			return null;
		}
		$now = time();
		if ( $after >= $now ) {
			return 1;
		}
		$days = (int) ceil( ( $now - $after ) / DAY_IN_SECONDS );
		return max( 1, $days );
	}

	/**
	 * Clamp a value to the integer schema's declared min/max bounds.
	 *
	 * @param array $def   Schema fragment for the integer param.
	 * @param int   $value Candidate value.
	 * @return int
	 */
	private static function clamp_to_schema_int( array $def, int $value ): int {
		if ( isset( $def['minimum'] ) && is_numeric( $def['minimum'] ) ) {
			$min   = (int) $def['minimum'];
			$value = max( $min, $value );
		}
		if ( isset( $def['maximum'] ) && is_numeric( $def['maximum'] ) ) {
			$max   = (int) $def['maximum'];
			$value = min( $max, $value );
		}
		return $value;
	}

	/**
	 * Build parameters for a provider's search tool.
	 *
	 * Sets the query under whichever query-like key the tool accepts, a
	 * limit if the tool declares one, and date-range params when the
	 * tool schema advertises conventional after/before names and the
	 * caller supplied a window.
	 *
	 * @param array  $tool       Tool definition.
	 * @param string $query      Search query.
	 * @param int    $per_source Requested max results.
	 * @param array  $window     Time window { after, before } (optional).
	 * @return array
	 */
	private static function build_search_params( array $tool, string $query, int $per_source, array $window = array(), array $extra = array() ): array {
		$schema = $tool['inputSchema'] ?? array();
		$props  = is_array( $schema ) ? ( $schema['properties'] ?? $schema ) : array();
		if ( ! is_array( $props ) ) {
			$props = array();
		}

		$params = array();

		// Exact-name query keys win first (strictest signal).
		$exact_names = array( 'query', 'q', 'search', 'text', 'keyword', 'term' );
		foreach ( $exact_names as $k ) {
			foreach ( $props as $prop_key => $_def ) {
				if ( is_string( $prop_key ) && strtolower( $prop_key ) === $k ) {
					$params[ $prop_key ] = $query;
					break 2;
				}
			}
		}

		// Fall back to substring match on string-typed params. Mirrors
		// has_query_param() so any tool we accepted as searchable has a
		// key to put the query under.
		if ( empty( $params ) ) {
			foreach ( $props as $prop_key => $def ) {
				if ( ! is_string( $prop_key ) || ! self::is_string_param( $def ) ) {
					continue;
				}
				$lc = strtolower( $prop_key );
				foreach ( self::QUERY_PARAM_PATTERNS as $pattern ) {
					if ( str_contains( $lc, strtolower( (string) $pattern ) ) ) {
						$params[ $prop_key ] = $query;
						break 2;
					}
				}
			}
		}

		// Limit/count if declared.
		$limit_like = array( 'limit', 'count', 'per_page', 'size', 'max_results', 'max' );
		foreach ( $limit_like as $k ) {
			foreach ( $props as $prop_key => $_def ) {
				if ( is_string( $prop_key ) && strtolower( $prop_key ) === $k ) {
					$params[ $prop_key ] = self::is_integer_param( $_def )
						? self::clamp_to_schema_int( $_def, $per_source )
						: $per_source;
					break 2;
				}
			}
		}

		// Lookback-window-as-days push-down. Some tools (Slack's `search`
		// is the canonical case) expose only an integer `days` parameter
		// instead of absolute after/before dates. Convert the resolved
		// window's `after` to a positive integer day-delta and set it on
		// the first matching integer param. The substring match keeps
		// this provider-agnostic — any future tool exposing
		// `lookback_days`, `period_days`, etc., gets it for free.
		if ( ! empty( $window['after'] ) ) {
			$lookback_days = self::compute_lookback_days( (string) $window['after'] );
			if ( null !== $lookback_days ) {
				$days_candidates = array( 'days', 'lookback', 'period', 'window_days' );
				foreach ( $days_candidates as $needle ) {
					$matched = false;
					foreach ( $props as $prop_key => $def ) {
						if ( ! is_string( $prop_key ) ) {
							continue;
						}
						if ( ! self::is_integer_param( $def ) ) {
							continue;
						}
						if ( ! str_contains( strtolower( $prop_key ), $needle ) ) {
							continue;
						}
						// Already set by an earlier pattern? Don't overwrite —
						// a tool with both `period_days` and `days` only needs
						// one to be filled.
						if ( isset( $params[ $prop_key ] ) ) {
							$matched = true;
							break;
						}
						$params[ $prop_key ] = self::clamp_to_schema_int( $def, $lookback_days );
						$matched             = true;
						break;
					}
					if ( $matched ) {
						break;
					}
				}
			}
		}

		// Date-range push-down. For each side (after / before) we pick the
		// first prop whose name matches any canonical candidate (substring,
		// case-insensitive) and set it to the ISO-8601 string. Fully
		// generic — same convention-driven approach as query-param
		// discovery. Providers that don't expose date params are unaffected;
		// the post-filter catches any slip-through in the orchestrator.
		if ( ! empty( $window['after'] ) || ! empty( $window['before'] ) ) {
			$candidates = class_exists( 'Intelligence_Search_Window' )
				? Intelligence_Search_Window::date_param_candidates()
				: array();

			foreach ( array( 'after', 'before' ) as $side ) {
				if ( empty( $window[ $side ] ) || empty( $candidates[ $side ] ) ) {
					continue;
				}
				foreach ( $candidates[ $side ] as $needle ) {
					$needle_lc = strtolower( (string) $needle );
					$matched   = false;
					foreach ( $props as $prop_key => $def ) {
						if ( ! is_string( $prop_key ) || ! self::is_string_param( $def ) ) {
							continue;
						}
						if ( str_contains( strtolower( $prop_key ), $needle_lc ) ) {
							$params[ $prop_key ] = (string) $window[ $side ];
							$matched             = true;
							break;
						}
					}
					if ( $matched ) {
						break;
					}
				}
			}
		}

		// Read's search-backed hydration fallback can pass provider-neutral
		// hints (for example type=path when the ref itself is path-shaped).
		// Only copy hints that the tool actually declares; normal search calls
		// pass no extras, so the existing search lane stays unchanged.
		if ( ! empty( $extra ) ) {
			foreach ( $extra as $extra_key => $extra_val ) {
				if ( ! is_string( $extra_key ) || null === $extra_val ) {
					continue;
				}
				$extra_lc = strtolower( $extra_key );
				foreach ( $props as $prop_key => $_def ) {
					if ( is_string( $prop_key ) && strtolower( $prop_key ) === $extra_lc && ! isset( $params[ $prop_key ] ) ) {
						$params[ $prop_key ] = $extra_val;
						break;
					}
				}
			}
		}

		return $params;
	}

	/**
	 * True if the tool declares any identifier-shaped param, required or not.
	 *
	 * @param array $tool Tool definition.
	 * @return bool
	 */
	private static function declares_resource_identifier( array $tool ): bool {
		$schema = $tool['inputSchema'] ?? array();
		$props  = is_array( $schema ) ? ( $schema['properties'] ?? $schema ) : array();
		if ( ! is_array( $props ) ) {
			return false;
		}

		$identifier_patterns = array(
			'_id',
			'_slug',
			'_login',
			'site',
			'record_id',
			'identifier',
			'domain',
		);

		foreach ( $props as $key => $_def ) {
			if ( ! is_string( $key ) ) {
				continue;
			}
			$lc = strtolower( $key );
			if ( in_array( $lc, array( 'query', 'q', 'search', 'keyword', 'term' ), true ) ) {
				continue;
			}
			foreach ( $identifier_patterns as $pat ) {
				if ( str_contains( $lc, $pat ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * True if the tool requires a resource identifier param to function
	 * (e.g. `site_id`, `team_slug`, `record_id`, `user_login`). These
	 * tools operate on a single named resource and usually aren't
	 * well-suited to ad-hoc text search, even when they accept a search
	 * sub-filter.
	 *
	 * @param array $tool Tool definition.
	 * @return bool
	 */
	private static function requires_resource_identifier( array $tool ): bool {
		$schema   = $tool['inputSchema'] ?? array();
		$required = array();
		if ( is_array( $schema ) && isset( $schema['required'] ) && is_array( $schema['required'] ) ) {
			$required = $schema['required'];
		} else {
			// Fall back to inspecting per-prop `required: true` (older MCP
			// servers emit that shape).
			$props = is_array( $schema ) ? ( $schema['properties'] ?? $schema ) : array();
			if ( is_array( $props ) ) {
				foreach ( $props as $key => $def ) {
					if ( is_array( $def ) && ! empty( $def['required'] ) && is_string( $key ) ) {
						$required[] = $key;
					}
				}
			}
		}

		$identifier_patterns = array(
			'_id',
			'_slug',
			'_login',
			'site',      // site_id, source_site_id
			'record_id',
			'identifier',
			'domain',
		);

		foreach ( $required as $param ) {
			if ( ! is_string( $param ) ) {
				continue;
			}
			$lc = strtolower( $param );

			// Query params themselves are never identifiers.
			if ( in_array( $lc, array( 'query', 'q', 'search', 'keyword', 'term' ), true ) ) {
				continue;
			}
			foreach ( $identifier_patterns as $pat ) {
				if ( str_contains( $lc, $pat ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * True if the tool declares any limit-like param.
	 *
	 * @param array $tool Tool definition.
	 * @return bool
	 */
	private static function has_limit_param( array $tool ): bool {
		$schema = $tool['inputSchema'] ?? array();
		$props  = is_array( $schema ) ? ( $schema['properties'] ?? $schema ) : array();
		if ( ! is_array( $props ) ) {
			return false;
		}
		$limit_like = array( 'limit', 'count', 'per_page', 'size', 'max_results', 'max', 'number', 'items_per_page' );
		foreach ( $props as $key => $_def ) {
			if ( is_string( $key ) && in_array( strtolower( $key ), $limit_like, true ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * True if the tool has a parameter with one of the canonical query
	 * names (query, q, search, keyword, term). These names are only
	 * used to declare a text-search input — their presence is a stronger
	 * signal than tool name or description.
	 *
	 * @param array $tool Tool definition.
	 * @return bool
	 */
	private static function has_canonical_query_param( array $tool ): bool {
		$schema = $tool['inputSchema'] ?? array();
		$props  = is_array( $schema ) ? ( $schema['properties'] ?? $schema ) : array();

		if ( ! is_array( $props ) ) {
			return false;
		}

		$canonical = array( 'query', 'q', 'search', 'keyword', 'term' );

		foreach ( $props as $key => $def ) {
			if ( ! is_string( $key ) ) {
				continue;
			}
			if ( in_array( strtolower( $key ), $canonical, true ) && self::is_string_param( $def ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * True if the tool's description starts with language that signals search intent.
	 *
	 * Conservative match: looks for a short opening phrase, not anywhere in
	 * the description, so tools that merely *mention* search as an aside
	 * don't get picked.
	 *
	 * @param array $tool Tool definition.
	 * @return bool
	 */
	private static function description_declares_search( array $tool ): bool {
		$desc = strtolower( trim( (string) ( $tool['description'] ?? '' ) ) );
		if ( '' === $desc ) {
			return false;
		}

		// Look at just the first sentence/clause — "Search Datadog logs...",
		// "Query the analytics events...", "Find messages in...".
		$head = substr( $desc, 0, 80 );
		foreach ( array( 'search ', 'query ', 'find ', 'look up ' ) as $prefix ) {
			if ( str_starts_with( $head, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a tool definition advertises a string "query"-shaped param.
	 *
	 * Accepts exact names (query, q, search, text, keyword, term) and
	 * substring patterns (any param containing "query", "search", "_name",
	 * "filter"). Catches APIs that name their search input "party_name",
	 * "event_filter", etc.
	 *
	 * @param array $tool Tool definition.
	 * @return bool
	 */
	private static function has_query_param( array $tool ): bool {
		$schema = $tool['inputSchema'] ?? array();
		$props  = is_array( $schema ) ? ( $schema['properties'] ?? $schema ) : array();

		if ( ! is_array( $props ) ) {
			return false;
		}

		$exact_names = array( 'query', 'q', 'search', 'text', 'keyword', 'term' );

		foreach ( $props as $key => $def ) {
			if ( ! is_string( $key ) ) {
				continue;
			}
			$lc = strtolower( $key );

			if ( in_array( $lc, $exact_names, true ) ) {
				return true;
			}

			// Substring patterns only count when the param is a string type —
			// prevents matching boolean flags like `include_stats` from
			// non-search tools.
			if ( ! self::is_string_param( $def ) ) {
				continue;
			}
			foreach ( self::QUERY_PARAM_PATTERNS as $pattern ) {
				if ( str_contains( $lc, strtolower( (string) $pattern ) ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * True if a JSON-Schema property definition describes a string-typed param.
	 *
	 * @param mixed $def Property definition.
	 * @return bool
	 */
	private static function is_string_param( $def ): bool {
		if ( ! is_array( $def ) ) {
			return false;
		}
		$type = $def['type'] ?? null;
		if ( is_string( $type ) ) {
			return 'string' === strtolower( $type );
		}
		if ( is_array( $type ) ) {
			foreach ( $type as $t ) {
				if ( is_string( $t ) && 'string' === strtolower( $t ) ) {
					return true;
				}
			}
		}
		return false;
	}
}
