<?php
/**
 * Wiki Brain Retrieval Ability.
 *
 * @package Intelligence\Abilities\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Wiki_Brain_Retrieve_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-brain-retrieve';
	public const TOOL_NAME = 'wiki_brain_retrieve';

	protected static function config(): array {
		return array(
			'label'               => __( 'Retrieve Wiki Brain Context', 'intelligence' ),
			'description'         => __( 'Search wiki articles and graph context inside one wiki brain root.', 'intelligence' ),
			'capability'          => Intelligence_Capabilities::read_capability(),
			'permission_callback' => array( 'Intelligence_Wiki_Public_Read_Policy', 'can_use_public_read_ability' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'root', 'query' ),
				'properties'           => array(
					'root'          => array(
						'type'        => 'string',
						'description' => 'Wiki root slug, e.g. woocommerce or acme.',
					),
					'query'         => array(
						'type'        => 'string',
						'description' => 'Article/entity search phrase.',
					),
					'entity'        => array(
						'type'        => 'string',
						'description' => 'Optional graph entity canonical ID, label, or alias for relation lookup.',
					),
					'limit'         => array(
						'type'        => 'integer',
						'description' => 'Max article/entity results (1-50, default 10).',
					),
					'status'        => array(
						'type'        => 'string',
						'description' => 'Post status filter for articles (default "publish").',
					),
					'include_graph' => array(
						'type'        => 'boolean',
						'description' => 'Whether to include graph entity and relation context (default true).',
					),
					'agent_id'      => array(
						'type'        => 'integer',
						'description' => 'Optional Data Machine agent ID used to scope the call to that agent\'s wiki brain root.',
					),
					'agent_slug'    => array(
						'type'        => 'string',
						'description' => 'Optional agent slug used to scope the call to that agent\'s wiki brain root.',
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'success'     => array( 'type' => 'boolean' ),
					'root'        => array( 'type' => 'string' ),
					'query'       => array( 'type' => 'string' ),
					'articles'    => array( 'type' => 'array' ),
					'graph'       => array( 'type' => 'object' ),
					'diagnostics' => array( 'type' => 'object' ),
					'count'       => array( 'type' => 'integer' ),
				),
			),
			'annotations'         => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			'tool'                => array(
				'description' => 'Retrieve article, provenance, freshness, and optional graph context inside one wiki brain root. Use this instead of broad wiki_search when answering questions about a domain brain. Read-only.',
				'parameters'  => array(
					'root'          => array(
						'type'        => 'string',
						'description' => 'Wiki root slug.',
					),
					'query'         => array(
						'type'        => 'string',
						'description' => 'Article/entity search phrase.',
					),
					'entity'        => array(
						'type'        => 'string',
						'description' => 'Optional graph entity for relation lookup.',
					),
					'limit'         => array(
						'type'        => 'integer',
						'description' => 'Max article/entity results.',
					),
					'status'        => array(
						'type'        => 'string',
						'description' => 'Optional post status filter.',
					),
					'include_graph' => array(
						'type'        => 'boolean',
						'description' => 'Include graph entity/relation context.',
					),
				),
				'required'    => array( 'root', 'query' ),
			),
		);
	}

	public static function execute( array $input ): array {
		$root        = self::normalize_root( (string) ( $input['root'] ?? '' ) );
		$scoped_root = self::scoped_wiki_brain_root( $input );
		if ( '' !== $scoped_root && '' !== $root && $root !== $scoped_root ) {
			return self::scoped_root_denied_response( $scoped_root );
		}
		if ( '' !== $scoped_root ) {
			$root = $scoped_root;
		}
		if ( '' === $root ) {
			return array(
				'success' => false,
				'message' => 'Known wiki root is required.',
			);
		}

		$query = trim( (string) ( $input['query'] ?? '' ) );
		if ( '' === $query ) {
			return array(
				'success' => false,
				'message' => 'Query is required for brain retrieval.',
				'root'    => $root,
			);
		}

		$limit         = max( 1, min( 50, (int) ( $input['limit'] ?? 10 ) ) );
		$include_graph = array_key_exists( 'include_graph', $input ) ? (bool) $input['include_graph'] : true;
		$diagnostics   = array(
			'article_queries' => array(),
			'fallback_used'   => false,
			'query_type'      => self::classify_query( $query ),
		);
		$articles      = self::search_root_articles( $root, $query, $limit, $input, $diagnostics );
		$graph         = array(
			'entities'  => array(),
			'relations' => array(),
			'entity'    => null,
		);

		if ( $include_graph ) {
			$entities = Intelligence_Wiki_Public_Read_Policy::filter_graph_entities( Intelligence_Wiki_Graph_Store::search_entities( $root, $query, $limit ) );
			$omitted  = $entities['omitted'];
			$entities = $entities['items'];

			$diagnostics['graph_entity_match_quality'] = self::graph_entity_match_quality( $entities, $query );

			$entity = trim( (string) ( $input['entity'] ?? '' ) );
			if (
				'' === $entity
				&& ! empty( $entities[0]['canonical_id'] )
				&& Intelligence_Wiki_Graph_Store::entity_is_strong_query_match( $entities[0], $query )
			) {
				$entity = (string) $entities[0]['canonical_id'];
			}

			$related         = '' !== $entity ? Intelligence_Wiki_Graph_Store::related_entities( $root, $entity, $limit ) : array(
				'entity'    => null,
				'relations' => array(),
			);
			$readable_entity = Intelligence_Wiki_Public_Read_Policy::readable_graph_entity( $related['entity'] );
			if ( null !== $related['entity'] && null === $readable_entity ) {
				++$omitted;
				$related = array(
					'entity'    => null,
					'relations' => array(),
				);
			}
			$relations = Intelligence_Wiki_Public_Read_Policy::filter_graph_relations( $root, $related['relations'] );
			$omitted  += $relations['omitted'];
			$graph     = array(
				'entities'  => $entities,
				'entity'    => $readable_entity,
				'relations' => $relations['items'],
			);

			$omitted = Intelligence_Wiki_Public_Read_Policy::reportable_omitted( $omitted );
			if ( $omitted > 0 ) {
				$diagnostics['restricted_omitted'] = (int) ( $diagnostics['restricted_omitted'] ?? 0 ) + $omitted;
			}
		}

		self::finalize_diagnostics( $diagnostics, $articles, $graph );
		$restricted_omitted = (int) ( $diagnostics['restricted_omitted'] ?? 0 );
		if ( $restricted_omitted > 0 ) {
			$diagnostics['access'] = Intelligence_Wiki_Public_Read_Policy::omission_diagnostics( $restricted_omitted );
		}

		return array(
			'success'     => true,
			'root'        => $root,
			'brain'       => class_exists( 'Intelligence_Wiki_Brains' ) ? Intelligence_Wiki_Brains::for_response( $root ) : null,
			'query'       => $query,
			'articles'    => $articles,
			'graph'       => $graph,
			'diagnostics' => $diagnostics,
			'count'       => count( $articles ),
		);
	}

	/**
	 * Search wiki articles, then enforce the requested root before returning.
	 *
	 * @param string $root  Root slug.
	 * @param string $query Search phrase.
	 * @param int    $limit Max results.
	 * @param array  $input Full ability input.
	 * @param array  $diagnostics Retrieval diagnostics populated by reference.
	 * @return array<int,array>
	 */
	private static function search_root_articles( string $root, string $query, int $limit, array $input, array &$diagnostics ): array {
		$queries        = self::build_article_queries( $query, (string) ( $input['entity'] ?? '' ) );
		$status         = Intelligence_Wiki_Helpers::resolve_query_status( $input );
		$results        = array();
		$seen           = array();
		$fallback_count = 0;
		$attempted      = 0;
		$unreadable     = array();

		foreach ( $queries as $index => $search_query ) {
			$is_fallback = $index > 0;
			++$attempted;

			$posts = get_posts( array(
				'post_type'      => 'wiki',
				'post_status'    => $status,
				's'              => $search_query,
				'posts_per_page' => min( 250, $limit * 10 ),
				'orderby'        => 'relevance',
			) );

			$matched = 0;
			foreach ( $posts as $post ) {
				$article = Intelligence_Wiki_Helpers::format_article( $post );
				if ( ! self::article_is_in_root( $article, $root ) ) {
					continue;
				}

				$post_id = (int) $post->ID;
				// Unreadable pages are dropped before any count or ranking so
				// diagnostics only reflect pages the principal may read.
				if ( ! Intelligence_Wiki_Public_Read_Policy::can_read_wiki_result( $post_id, (string) $post->post_status, $post ) ) {
					$unreadable[ $post_id ] = true;
					continue;
				}

				$plain         = Intelligence_Wiki_Helpers::to_plain_text( (string) $post->post_content );
				$article_score = self::score_article_relevance( $article, $plain, $query, (string) ( $input['entity'] ?? '' ), $search_query );

				if ( isset( $seen[ $post_id ] ) ) {
					$seen_index                                    = $seen[ $post_id ];
					$results[ $seen_index ]['retrieval_score']     = max( (int) $results[ $seen_index ]['retrieval_score'], $article_score );
					$results[ $seen_index ]['retrieval_queries'][] = $search_query;
					if ( $article_score > (int) ( $results[ $seen_index ]['_snippet_score'] ?? -1 ) ) {
						$results[ $seen_index ]['_snippet_plain'] = $plain;
						$results[ $seen_index ]['_snippet_query'] = $search_query;
						$results[ $seen_index ]['_snippet_score'] = $article_score;
					}
					++$matched;
					continue;
				}

				$seen[ $post_id ]              = count( $results );
				$article['retrieval_score']    = $article_score;
				$article['retrieval_queries']  = array( $search_query );
				$article['retrieval_fallback'] = $is_fallback;
				$article['_snippet_plain']     = $plain;
				$article['_snippet_query']     = $search_query;
				$article['_snippet_score']     = $article_score;
				$results[]                     = $article;
				++$matched;
			}

			$diagnostics['article_queries'][] = array(
				'query'       => $search_query,
				'fallback'    => $is_fallback,
				'match_count' => $matched,
			);
			if ( $is_fallback && $matched > 0 ) {
				$diagnostics['fallback_used'] = true;
				++$fallback_count;
			}

			if ( ! $is_fallback && self::primary_results_are_sufficient( $results, $limit, $query, (string) ( $input['entity'] ?? '' ) ) ) {
				break;
			}

			if ( $fallback_count >= 4 && self::has_strong_article_match( $results, $query, (string) ( $input['entity'] ?? '' ) ) ) {
				break;
			}
		}

		usort(
			$results,
			static function ( array $a, array $b ): int {
				$score_compare = (int) $b['retrieval_score'] <=> (int) $a['retrieval_score'];
				if ( 0 !== $score_compare ) {
					return $score_compare;
				}

				return strcmp( (string) ( $a['title'] ?? '' ), (string) ( $b['title'] ?? '' ) );
			}
		);

		$diagnostics['fallback_query_count'] = max( 0, $attempted - 1 );
		$diagnostics['result_quality']       = empty( $results ) ? 'empty' : ( self::has_strong_primary_article_match( $results ) ? 'strong' : 'weak' );

		$omitted  = 0;
		$hydrated = self::hydrate_returned_articles( array_slice( $results, 0, $limit ), $omitted );
		if ( $omitted > 0 ) {
			$diagnostics['result_quality'] = empty( $hydrated ) ? 'empty' : ( self::has_strong_primary_article_match( $hydrated ) ? 'strong' : 'weak' );
		}

		$omitted = Intelligence_Wiki_Public_Read_Policy::reportable_omitted( $omitted + count( $unreadable ) );
		if ( $omitted > 0 ) {
			$diagnostics['restricted_omitted'] = (int) ( $diagnostics['restricted_omitted'] ?? 0 ) + $omitted;
		}

		return $hydrated;
	}

	/**
	 * Determine whether primary root-scoped article results are enough to skip fallback searches.
	 *
	 * @param array  $articles Retrieved articles.
	 * @param int    $limit    Requested result limit.
	 * @param string $query    Original search phrase.
	 * @param string $entity   Optional explicit entity phrase.
	 */
	private static function primary_results_are_sufficient( array $articles, int $limit, string $query, string $entity ): bool {
		if ( self::has_strong_article_match( $articles, $query, $entity ) ) {
			return true;
		}

		$primary_count = 0;
		foreach ( $articles as $article ) {
			if ( empty( $article['retrieval_fallback'] ) ) {
				++$primary_count;
			}
		}

		return $primary_count >= $limit;
	}

	/**
	 * Add snippets, provenance, and freshness only for articles that will be returned.
	 *
	 * Articles citing sources the current principal may not read are dropped
	 * (including their snippets) and counted in `$omitted`.
	 *
	 * @param array<int,array> $articles Final article results.
	 * @param int              $omitted  Restricted articles dropped, by reference.
	 * @return array<int,array>
	 */
	private static function hydrate_returned_articles( array $articles, int &$omitted = 0 ): array {
		$post_ids = array_values( array_unique( array_map( 'intval', array_column( $articles, 'id' ) ) ) );
		if ( ! empty( $post_ids ) && function_exists( 'update_meta_cache' ) ) {
			update_meta_cache( 'post', $post_ids );
		}

		$out = array();
		foreach ( $articles as $article ) {
			$plain        = (string) ( $article['_snippet_plain'] ?? '' );
			$search_query = (string) ( $article['_snippet_query'] ?? '' );
			$post_id      = (int) ( $article['id'] ?? 0 );
			$sources      = class_exists( 'Intelligence_Wiki_Provenance' ) && $post_id > 0 ? Intelligence_Wiki_Provenance::get_sources( $post_id ) : array();

			if ( ! Intelligence_Wiki_Public_Read_Policy::can_read_sources( $sources, $post_id ) ) {
				++$omitted;
				continue;
			}

			$article['snippet']   = self::build_snippet( $plain, $search_query );
			$article['sources']   = $sources;
			$article['freshness'] = class_exists( 'Intelligence_Wiki_Provenance' ) && $post_id > 0 ? Intelligence_Wiki_Provenance::get_freshness( $post_id ) : array();

			unset( $article['_snippet_plain'], $article['_snippet_query'], $article['_snippet_score'] );
			$out[] = $article;
		}

		return $out;
	}

	/**
	 * Build article queries from exact input, explicit entities, phrases, and bounded tokens.
	 *
	 * @param string $query  Original search phrase.
	 * @param string $entity Optional entity phrase supplied by the caller.
	 * @return array<int,string>
	 */
	private static function build_article_queries( string $query, string $entity = '' ): array {
		$queries = array( trim( $query ) );

		foreach ( array_merge( array( $entity ), self::extract_capitalized_phrases( $query ), self::extract_meaningful_ngrams( $query ), self::extract_meaningful_tokens( $query ) ) as $candidate ) {
			$candidate = trim( (string) $candidate );
			if ( '' === $candidate ) {
				continue;
			}
			$queries[] = $candidate;
		}

		$unique = array();
		foreach ( $queries as $candidate ) {
			$key = strtolower( $candidate );
			if ( isset( $unique[ $key ] ) ) {
				continue;
			}
			$unique[ $key ] = $candidate;
			if ( count( $unique ) >= 12 ) {
				break;
			}
		}

		return array_values( $unique );
	}

	/**
	 * Extract capitalized multi-word phrases such as product names.
	 *
	 * @param string $query Original search phrase.
	 * @return array<int,string>
	 */
	private static function extract_capitalized_phrases( string $query ): array {
		preg_match_all( '/\b(?:[A-Z][\p{L}\p{N}]+|[A-Z]{2,})(?:\s+(?:[A-Z][\p{L}\p{N}]+|[A-Z]{2,})){1,4}\b/u', $query, $matches );
		return array_values( array_unique( array_map( 'trim', $matches[0] ) ) );
	}

	/**
	 * Extract meaningful adjacent phrases from the query.
	 *
	 * @param string $query Original search phrase.
	 * @return array<int,string>
	 */
	private static function extract_meaningful_ngrams( string $query ): array {
		$tokens = self::query_tokens( $query );
		if ( count( $tokens ) < 2 ) {
			return array();
		}

		$queries     = array();
		$token_count = count( $tokens );
		for ( $size = min( 3, $token_count ); $size >= 2; --$size ) {
			$max_index = $token_count - $size;
			for ( $index = 0; $index <= $max_index; ++$index ) {
				$queries[] = implode( ' ', array_slice( $tokens, $index, $size ) );
				if ( count( $queries ) >= 6 ) {
					return $queries;
				}
			}
		}

		return $queries;
	}

	/**
	 * Extract bounded significant tokens from a broad phrase.
	 *
	 * @param string $query Original search phrase.
	 * @return array<int,string>
	 */
	private static function extract_meaningful_tokens( string $query ): array {
		return array_slice( self::query_tokens( $query ), 0, 8 );
	}

	/**
	 * Tokenize a query and remove generic connective terms.
	 *
	 * @param string $query Original search phrase.
	 * @return array<int,string>
	 */
	private static function query_tokens( string $query ): array {
		$tokens = preg_split( '/[^\p{L}\p{N}]+/u', strtolower( $query ) );
		if ( ! is_array( $tokens ) ) {
			return array();
		}

		$stopwords = array_flip( array( 'about', 'after', 'again', 'from', 'have', 'into', 'last', 'over', 'state', 'that', 'their', 'there', 'these', 'this', 'with', 'what', 'when', 'where', 'which', 'while', 'work', 'worked', 'working' ) );
		$queries   = array();
		foreach ( $tokens as $token ) {
			if ( strlen( $token ) < 4 || isset( $stopwords[ $token ] ) ) {
				continue;
			}
			$queries[ $token ] = $token;
			if ( count( $queries ) >= 8 ) {
				break;
			}
		}

		return array_values( $queries );
	}

	/**
	 * Score an article against the original question and relaxed query.
	 *
	 * @param array  $article      Formatted article.
	 * @param string $plain        Plain article content.
	 * @param string $query        Original search phrase.
	 * @param string $entity       Optional explicit entity phrase.
	 * @param string $search_query Query variant that returned the article.
	 */
	private static function score_article_relevance( array $article, string $plain, string $query, string $entity, string $search_query ): int {
		$title_path = strtolower( (string) ( $article['title'] ?? '' ) . ' ' . ( $article['path'] ?? '' ) );
		$body       = strtolower( $plain );
		$score      = 0;

		foreach ( array_filter( array( $entity, $search_query ) ) as $phrase ) {
			$phrase = strtolower( trim( (string) $phrase ) );
			if ( '' === $phrase ) {
				continue;
			}
			if ( false !== strpos( $title_path, $phrase ) ) {
				$score += 12;
			} elseif ( false !== strpos( $body, $phrase ) ) {
				$score += 5;
			}
		}

		foreach ( self::query_tokens( trim( $entity . ' ' . $query ) ) as $token ) {
			if ( false !== strpos( $title_path, $token ) ) {
				$score += 3;
			} elseif ( false !== strpos( $body, $token ) ) {
				++$score;
			}
		}

		return $score;
	}

	/**
	 * Determine whether retrieved articles contain a strong enough match to stop retrying.
	 *
	 * @param array  $articles Retrieved articles.
	 * @param string $query    Original search phrase.
	 * @param string $entity   Optional explicit entity phrase.
	 */
	private static function has_strong_article_match( array $articles, string $query, string $entity ): bool {
		unset( $query, $entity );
		foreach ( $articles as $article ) {
			if ( (int) ( $article['retrieval_score'] ?? 0 ) >= 12 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Determine whether the original query produced a strong article match.
	 *
	 * @param array  $articles Retrieved articles.
	 */
	private static function has_strong_primary_article_match( array $articles ): bool {
		foreach ( $articles as $article ) {
			if ( ! empty( $article['retrieval_fallback'] ) ) {
				continue;
			}
			if ( (int) ( $article['retrieval_score'] ?? 0 ) >= 12 ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Classify the user's retrieval query so callers can react deterministically.
	 *
	 * @param string $query User query.
	 */
	private static function classify_query( string $query ): string {
		$trimmed = trim( $query );
		if ( '' === $trimmed ) {
			return 'topic';
		}

		if ( preg_match( '/^(?:who|whose)\s+(?:is|was|are|were)\s+/i', $trimmed ) ) {
			return 'person';
		}

		if ( preg_match( '/^(?:how\s+(?:can|do|does|to|would|should)\b|what\s+steps\b)/i', $trimmed ) ) {
			return 'how_to';
		}

		$tokens = preg_split( '/\s+/', $trimmed );
		$tokens = is_array( $tokens ) ? array_values( array_filter( $tokens, static fn( string $token ): bool => '' !== $token ) ) : array();
		if ( 1 === count( $tokens ) && preg_match( '/^[A-Z][A-Z0-9]{1,9}s?$/', $tokens[0] ) ) {
			return 'acronym';
		}

		if ( preg_match( '/\b[A-Z][\p{L}\'-]+\s+[A-Z][\p{L}\'-]+(?:\s+[A-Z][\p{L}\'-]+){0,2}\b/u', $trimmed ) ) {
			return 'entity';
		}

		return 'topic';
	}

	/**
	 * Summarize whether graph entity retrieval found a strong query match.
	 *
	 * @param array<int,array> $entities Graph entity search results.
	 * @param string           $query    Original query.
	 */
	private static function graph_entity_match_quality( array $entities, string $query ): string {
		if ( empty( $entities ) ) {
			return 'empty';
		}

		return Intelligence_Wiki_Graph_Store::entity_is_strong_query_match( $entities[0], $query ) ? 'strong' : 'weak';
	}

	/**
	 * Add final coverage diagnostics after both article and graph retrieval finish.
	 *
	 * @param array $diagnostics Diagnostics array to complete.
	 * @param array $articles    Retrieved articles.
	 * @param array $graph       Retrieved graph context.
	 */
	private static function finalize_diagnostics( array &$diagnostics, array $articles, array $graph ): void {
		$article_quality = (string) ( $diagnostics['result_quality'] ?? 'empty' );
		$graph_quality   = (string) ( $diagnostics['graph_entity_match_quality'] ?? 'not_requested' );
		$query_type      = (string) ( $diagnostics['query_type'] ?? 'topic' );

		$has_strong_graph = 'strong' === $graph_quality && ( ! empty( $graph['entity'] ) || ! empty( $graph['entities'] ) );
		$coverage_gap     = ! in_array( $article_quality, array( 'strong' ), true ) && ! $has_strong_graph;

		$diagnostics['coverage_gap']           = $coverage_gap;
		$diagnostics['suggested_next_actions'] = self::suggest_next_actions( $query_type, $article_quality, $graph_quality, $coverage_gap, $articles );
	}

	/**
	 * Suggest machine-readable next actions for weak retrievals.
	 *
	 * @param string $query_type      Query classification.
	 * @param string $article_quality Article retrieval quality.
	 * @param string $graph_quality   Graph retrieval quality.
	 * @param bool   $coverage_gap    Whether local coverage appears weak or empty.
	 * @param array  $articles        Retrieved articles.
	 * @return array<int,string>
	 */
	private static function suggest_next_actions( string $query_type, string $article_quality, string $graph_quality, bool $coverage_gap, array $articles ): array {
		$actions = array();

		if ( ! $coverage_gap ) {
			return $actions;
		}

		if ( 'person' === $query_type || 'entity' === $query_type ) {
			$actions[] = 'search_graph_entities';
			$actions[] = 'search_adjacent_brains';
		}

		if ( 'acronym' === $query_type ) {
			$actions[] = 'expand_acronym';
			$actions[] = 'search_adjacent_brains';
		}

		if ( 'empty' === $article_quality && 'empty' === $graph_quality ) {
			$actions[] = 'refresh_or_backfill_corpus';
		}

		if ( 'weak' === $article_quality || ! empty( $articles ) ) {
			$actions[] = 'disclose_weak_corpus_coverage';
		}

		if ( empty( $actions ) ) {
			$actions[] = 'broaden_query';
		}

		return array_values( array_unique( $actions ) );
	}

	/**
	 * Whether a formatted article belongs to the requested root.
	 *
	 * @param array  $article Formatted article.
	 * @param string $root    Root slug.
	 */
	private static function article_is_in_root( array $article, string $root ): bool {
		$meta = $article['root'] ?? null;
		if ( is_array( $meta ) && ( $meta['slug'] ?? '' ) === $root ) {
			return true;
		}

		$path = trim( (string) ( $article['path'] ?? '' ), '/' );
		return strtok( $path, '/' ) === $root;
	}

	/**
	 * Build a compact query-aware snippet.
	 *
	 * @param string $plain Plain article body.
	 * @param string $query Search phrase.
	 */
	private static function build_snippet( string $plain, string $query ): string {
		$plain       = trim( $plain );
		$plain_lower = strtolower( $plain );
		$query_lower = strtolower( $query );
		$pos         = strpos( $plain_lower, $query_lower );
		$start       = false === $pos ? 0 : max( 0, $pos - 100 );
		$snippet     = substr( $plain, $start, 300 );

		if ( $start > 0 ) {
			$snippet = '...' . $snippet;
		}
		if ( $start + 300 < strlen( $plain ) ) {
			$snippet .= '...';
		}

		return $snippet;
	}

	/**
	 * Normalize and validate a wiki root slug.
	 *
	 * @param string $root Candidate root slug.
	 */
	private static function normalize_root( string $root ): string {
		$root = sanitize_title( trim( $root, "/ \t\n\r\0\x0B" ) );
		if ( '' === $root ) {
			return '';
		}

		if ( class_exists( 'Intelligence_Wiki_Roots' ) && null === Intelligence_Wiki_Roots::get( $root ) ) {
			return '';
		}

		return $root;
	}
}
