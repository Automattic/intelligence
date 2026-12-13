<?php
/**
 * Abilities source searcher — federates search across first-party abilities.
 *
 * This is the third search lane, alongside Local (wiki/memory) and
 * Remote MCP (context servers). It dispatches to Intelligence-owned
 * abilities that expose a `search` action in their input schema — e.g.
 * `intelligence/youtube` — and returns their results in the unified shape.
 *
 * Discovery is convention-driven but bounded: a registered ability whose
 * `input_schema.properties.action.enum` contains `'search'` qualifies only
 * when Intelligence explicitly registered an internal callback for it. No
 * generic provider callbacks are inferred from protected `WP_Ability` internals.
 * The bundled conversation source explicitly uses the Agents API ability's
 * public permission-checked entry point.
 *
 * @package Intelligence\Search
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../class-intelligence-conversation-source.php';

/**
 * First-party ability search dispatcher.
 *
 * @since 1.0.0
 */
class Intelligence_Search_Abilities {

	/**
	 * Ability IDs that should never be treated as searchable even if their
	 * schema happens to match the convention. The orchestrator ability is
	 * excluded to prevent recursion (it IS the search orchestrator).
	 *
	 * @var string[]
	 */
	private const EXCLUDED_ABILITY_IDS = array(
		'intelligence/search',
	);

	/**
	 * Short slugs whose abilities overlap with the local lane (wiki / memory).
	 * Those sources are already handled by Intelligence_Search_Local
	 * with WP_Query relevance + per-section memory dedup; re-dispatching
	 * through the ability layer would produce duplicate results and a less
	 * targeted snippet.
	 *
	 * @var string[]
	 */
	private const EXCLUDED_SHORT_SLUGS = array(
		'wiki',
		'memory',
	);

	/**
	 * Max time budget (seconds) allowed for a single ability dispatch.
	 *
	 * Enforced via a soft wall-clock check after each call; if the total
	 * elapsed time exceeds this value the remaining abilities are skipped
	 * with a `timeout-budget` stat. Keeps a slow ability from starving
	 * the rest of the search.
	 */
	private const TOTAL_TIME_BUDGET = 25.0;

	/**
	 * Search all configured first-party abilities for a query.
	 *
	 * Returns [ 'results' => array[], 'stats' => array ] where stats
	 * records per-ability outcomes keyed by the ability's slug (the
	 * segment after the `/`, e.g. `youtube`).
	 *
	 * @since 1.0.0
	 *
	 * @param string $query Search query.
	 * @param array  $opts  {
	 *     @type string[] $abilities   Restrict to these slugs (short or full). Empty = all discovered.
	 *     @type int      $per_source  Max results per ability. Default 10.
	 *     @type array    $window      Time window { after, before } (optional).
	 * }
	 * @return array { results: array[], stats: array<string, array> }
	 */
	public static function search( string $query, array $opts = array() ): array {
		$query = trim( $query );
		if ( '' === $query ) {
			return array(
				'results' => array(),
				'stats'   => array(),
			);
		}

		$restrict   = array_filter( (array) ( $opts['abilities'] ?? array() ) );
		$per_source = max( 1, (int) ( $opts['per_source'] ?? 10 ) );
		$window     = is_array( $opts['window'] ?? null ) ? $opts['window'] : array();

		$candidates = self::discover();
		if ( empty( $candidates ) ) {
			return array(
				'results' => array(),
				'stats'   => array(),
			);
		}

		// Pre-filter by restrict list (match against short slug OR full ID).
		if ( ! empty( $restrict ) ) {
			$candidates = array_filter(
				$candidates,
				static function ( array $c ) use ( $restrict ) {
					return in_array( $c['slug'], $restrict, true )
						|| in_array( $c['id'], $restrict, true );
				}
			);
		}

		$results = array();
		$stats   = array();
		$started = microtime( true );

		foreach ( $candidates as $candidate ) {
			$slug = (string) $candidate['slug'];

			// Enforce wall-clock budget across the whole lane.
			if ( ( microtime( true ) - $started ) > self::TOTAL_TIME_BUDGET ) {
				$stats[ $slug ] = array(
					'count' => 0,
					'error' => 'timeout-budget',
				);
				continue;
			}

			$outcome = self::search_ability( $candidate, $query, $per_source, $window );

			$stats[ $slug ] = array(
				'count' => count( $outcome['results'] ),
				'error' => $outcome['error'],
			);

			if ( ! empty( $outcome['results'] ) ) {
				$results = array_merge( $results, $outcome['results'] );
			}
		}

		return array(
			'results' => $results,
			'stats'   => $stats,
		);
	}

	/**
	 * Discover the bundled conversation source and registered abilities with
	 * an internal callback and a `search` action.
	 *
	 * @since 1.0.0
	 *
	 * @return array[] List of { id, slug, label, callback? } candidates.
	 */
	public static function discover(): array {
		if ( ! function_exists( 'wp_get_abilities' ) ) {
			return array();
		}

		$all = wp_get_abilities();
		if ( empty( $all ) ) {
			return array();
		}

		$candidates = array();

		foreach ( $all as $id => $ability ) {
			$id = (string) $id;

			if ( in_array( $id, self::EXCLUDED_ABILITY_IDS, true ) ) {
				continue;
			}

			// Conversation search has its own input contract and must use the
			// public, permission-checked ability rather than an internal callback.
			if ( Intelligence_Conversation_Source::SEARCH_ABILITY === $id ) {
				if ( ! Intelligence_Conversation_Source::is_searchable() ) {
					continue;
				}
				$candidates[] = array(
					'id'    => $id,
					'slug'  => Intelligence_Conversation_Source::SLUG,
					'label' => Intelligence_Conversation_Source::LABEL,
				);
				continue;
			}

			$short = self::short_slug( $id );
			if ( in_array( $short, self::EXCLUDED_SHORT_SLUGS, true ) ) {
				continue;
			}

			$callback = Intelligence_Ability_Invoker::get_internal_callback( $id );
			if ( null === $callback ) {
				continue;
			}

			$schema = $ability->get_input_schema();
			if ( ! self::schema_supports_search( $schema ) ) {
				continue;
			}

			$candidates[] = array(
				'id'       => $id,
				'slug'     => $short,
				'label'    => $ability->get_label() ? $ability->get_label() : ucfirst( $short ),
				'callback' => $callback,
			);
		}

		/**
		 * Filter the list of first-party abilities participating in
		 * federated search. Third-party code can add/remove candidates.
		 *
		 * @since 1.0.0
		 *
		 * @param array[] $candidates Discovered candidates.
		 */
		return apply_filters( 'intelligence_search_ability_candidates', $candidates );
	}

	/**
	 * Dispatch a single ability with the search action and normalize its
	 * response into the unified result shape.
	 *
	 * @param array  $candidate  { id, slug, label, callback }
	 * @param string $query      Search query.
	 * @param int    $per_source Max results to request.
	 * @param array  $window     Time window { after, before } (optional).
	 * @return array { results: array[], error: string }
	 */
	private static function search_ability( array $candidate, string $query, int $per_source, array $window = array() ): array {
		if ( Intelligence_Conversation_Source::SEARCH_ABILITY === $candidate['id'] ) {
			return self::search_conversations( $query, $per_source, $window );
		}

		$slug  = (string) $candidate['slug'];
		$label = (string) $candidate['label'];

		$input = array(
			'action'      => 'search',
			'query'       => $query,
			'max_results' => $per_source,
		);

		// Forward date window to the ability under both canonical names
		// (`after` / `before`) and provider-style synonyms the ability's
		// schema may accept (`published_after` / `published_before`).
		// Abilities that don't recognize an input simply ignore it; the
		// orchestrator's post-filter catches any slip-through.
		if ( ! empty( $window['after'] ) ) {
			$input['after']           = (string) $window['after'];
			$input['since']           = (string) $window['after'];
			$input['published_after'] = (string) $window['after'];
		}
		if ( ! empty( $window['before'] ) ) {
			$input['before']           = (string) $window['before'];
			$input['until']            = (string) $window['before'];
			$input['published_before'] = (string) $window['before'];
		}

		$callback = $candidate['callback'] ?? null;
		if ( null === $callback ) {
			return array(
				'results' => array(),
				'error'   => 'no-internal-callback',
			);
		}

		try {
			// Invoke the execute callback directly. We intentionally bypass
			// WP_Ability::execute()'s permission wrapper: the search
			// ability has already been permission-checked at the entry
			// point (REST / MCP / CLI), and this dispatcher is internal
			// federation — not an external caller re-invoking abilities.
			$response = call_user_func( $callback, $input );
		} catch ( \Throwable $e ) {
			return array(
				'results' => array(),
				'error'   => 'exception: ' . $e->getMessage(),
			);
		}

		if ( is_wp_error( $response ) ) {
			return array(
				'results' => array(),
				'error'   => $response->get_error_message(),
			);
		}

		if ( ! is_array( $response ) ) {
			return array(
				'results' => array(),
				'error'   => 'invalid-response',
			);
		}

		if ( isset( $response['success'] ) && false === $response['success'] ) {
			return array(
				'results' => array(),
				'error'   => (string) ( $response['message'] ?? $response['error'] ?? 'ability-error' ),
			);
		}

		$normalized = Intelligence_Search_Normalizer::normalize( $response, $slug, $label );

		// Default ability hits to a 0.75 base score — confident we're on-topic
		// (the ability was invoked with the user's query), but leave headroom
		// for local wiki/memory to outrank when freshness/curation applies.
		foreach ( $normalized as &$item ) {
			if ( ! isset( $item['score'] ) || 0.5 === (float) $item['score'] ) {
				$item['score'] = 0.75;
			}
		}
		unset( $item );

		return array(
			'results' => $normalized,
			'error'   => '',
		);
	}

	/** Search the caller's conversation history through the Agents API ability. */
	private static function search_conversations( string $query, int $limit, array $window ): array {
		$outcome = array(
			'results' => array(),
			'error'   => '',
		);
		$ability = Intelligence_Conversation_Source::ability( Intelligence_Conversation_Source::SEARCH_ABILITY );
		if ( ! $ability ) {
			$outcome['error'] = 'Conversation search is not configured.';
			return $outcome;
		}

		$input = array(
			'query' => $query,
			'limit' => min( 100, $limit ),
		);
		foreach ( array(
			'after'  => 'since',
			'before' => 'until',
		) as $bound => $field ) {
			$timestamp = strtotime( (string) ( $window[ $bound ] ?? '' ) );
			if ( false !== $timestamp ) {
				$input[ $field ] = gmdate( 'Y-m-d H:i:s', $timestamp );
			}
		}

		try {
			$response = $ability->execute( $input );
		} catch ( \Throwable $e ) {
			$outcome['error'] = 'Conversation search failed.';
			return $outcome;
		}
		if ( is_wp_error( $response ) ) {
			$outcome['error'] = $response->get_error_message();
			return $outcome;
		}
		if ( ! is_array( $response ) || ! is_array( $response['hits'] ?? null ) ) {
			$outcome['error'] = 'invalid-response';
			return $outcome;
		}

		foreach ( array_slice( $response['hits'], 0, $input['limit'] ) as $hit ) {
			if ( ! is_array( $hit ) || ! is_string( $hit['session_id'] ?? null ) || ! is_int( $hit['sequence'] ?? null ) ) {
				continue;
			}
			$id = $hit['session_id'] . '#' . $hit['sequence'];
			if ( null === Intelligence_Conversation_Source::parse_id( $id ) ) {
				continue;
			}
			$outcome['results'][] = Intelligence_Search_Result::build(
				array(
					'source_type'  => Intelligence_Conversation_Source::SLUG,
					'source_label' => Intelligence_Conversation_Source::LABEL,
					'id'           => $id,
					'read_ref'     => 'conversation:' . $id,
					'title'        => (string) ( $hit['title'] ?? '' ),
					'snippet'      => (string) ( $hit['snippet'] ?? '' ),
					'timestamp'    => empty( $hit['created_gmt'] ) ? '' : $hit['created_gmt'] . ' UTC',
					'score'        => $hit['score'] ?? 0.5,
					'access'       => array( 'source_visibility' => 'source-restricted' ),
					'meta'         => array_intersect_key( $hit, array_flip( array( 'agent_slug', 'context', 'role', 'item_id' ) ) ),
				)
			);
		}
		return $outcome;
	}

	/**
	 * Does an input schema declare a `search` action?
	 *
	 * Looks for:
	 *   properties.action.enum contains 'search'
	 *
	 * This is the primary convention. Abilities that want to opt in
	 * simply include `search` among their action enum values.
	 *
	 * Handles both array-shape and stdClass-shape schemas — abilities
	 * registered from arrays stay arrays; schemas pulled through JSON
	 * decoding may be stdClass.
	 *
	 * @param mixed $schema Input schema (array, stdClass, or null).
	 * @return bool
	 */
	private static function schema_supports_search( $schema ): bool {
		$properties = self::pluck( $schema, 'properties' );
		if ( null === $properties ) {
			return false;
		}

		$action = self::pluck( $properties, 'action' );
		if ( null === $action ) {
			return false;
		}

		$enum = self::pluck( $action, 'enum' );
		if ( ! is_array( $enum ) ) {
			// stdClass enum (unlikely but tolerate).
			if ( is_object( $enum ) ) {
				$enum = (array) $enum;
			} else {
				return false;
			}
		}

		foreach ( $enum as $value ) {
			if ( is_string( $value ) && 'search' === strtolower( $value ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Read a key from either an array or an object.
	 *
	 * @param mixed  $container Array, stdClass, or anything else.
	 * @param string $key       Key to fetch.
	 * @return mixed Value or null when missing / container not subscriptable.
	 */
	private static function pluck( $container, string $key ) {
		if ( is_array( $container ) ) {
			return $container[ $key ] ?? null;
		}
		if ( is_object( $container ) ) {
			return $container->$key ?? null;
		}
		return null;
	}

	/**
	 * Extract the short slug from a qualified ability ID.
	 *
	 * `intelligence/youtube` -> `youtube`
	 * `youtube` -> `youtube`
	 *
	 * @param string $id Ability ID.
	 * @return string
	 */
	public static function short_slug( string $id ): string {
		$pos = strrpos( $id, '/' );
		if ( false === $pos ) {
			return $id;
		}
		return substr( $id, $pos + 1 );
	}
}
