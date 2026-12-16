<?php
/**
 * Corpus Retrieval Ability.
 *
 * @package Intelligence\Abilities
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Generic citation-ready corpus retrieval surface.
 */
class Intelligence_Corpus_Retrieve_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/corpus-retrieve';
	public const TOOL_NAME = 'corpus_retrieve';

	protected static function config(): array {
		return array(
			'label'               => __( 'Retrieve Corpus Context', 'intelligence' ),
			'description'         => __( 'Retrieve citation-ready context from available corpus primitives, falling back to local lexical wiki retrieval.', 'intelligence' ),
			'category'            => 'intelligence-corpus',
			'capability'          => Intelligence_Capabilities::read_capability(),
			'permission_callback' => array( 'Intelligence_Wiki_Public_Read_Policy', 'can_use_public_read_ability' ),
			'input_schema'        => array(
				'type'       => 'object',
				'required'   => array( 'query' ),
				'properties' => array(
					'query'   => array(
						'type'        => 'string',
						'description' => 'Retrieval query.',
					),
					'corpus'  => array(
						'type'        => 'string',
						'description' => 'Optional corpus slug. The local fallback supports the built-in wiki corpus.',
					),
					'corpora' => array(
						'type'        => 'array',
						'description' => 'Optional corpus slugs. The local fallback supports the built-in wiki corpus.',
						'items'       => array( 'type' => 'string' ),
					),
					'limit'   => array(
						'type'        => 'integer',
						'description' => 'Max results (1-50, default 10).',
					),
					'status'  => array(
						'type'        => 'string',
						'description' => 'Local wiki fallback post status filter (default publish).',
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'success'     => array( 'type' => 'boolean' ),
					'query'       => array( 'type' => 'string' ),
					'corpus'      => array( 'type' => 'string' ),
					'results'     => array( 'type' => 'array' ),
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
				'description' => 'Retrieve citation-ready corpus context with stable result metadata and diagnostics. Read-only.',
				'parameters'  => array(
					'query'   => array(
						'type'        => 'string',
						'description' => 'Retrieval query.',
					),
					'corpus'  => array(
						'type'        => 'string',
						'description' => 'Optional corpus slug.',
					),
					'corpora' => array(
						'type'        => 'array',
						'description' => 'Optional corpus slugs.',
					),
					'limit'   => array(
						'type'        => 'integer',
						'description' => 'Max results.',
					),
					'status'  => array(
						'type'        => 'string',
						'description' => 'Optional local wiki post status filter.',
					),
				),
				'required'    => array( 'query' ),
			),
		);
	}

	public static function execute( array $input ): array {
		$query = trim( (string) ( $input['query'] ?? '' ) );
		if ( '' === $query ) {
			return array(
				'success' => false,
				'message' => 'Query is required for corpus retrieval.',
			);
		}

		if ( class_exists( 'Intelligence_Config' ) && ! Intelligence_Config::can_access_agent_slug( (string) ( $input['agent_slug'] ?? '' ) ) ) {
			return array(
				'success' => false,
				'message' => 'You are not allowed to use this agent.',
			);
		}

		$limit     = max( 1, min( 50, (int) ( $input['limit'] ?? 10 ) ) );
		$corpora   = self::resolve_corpora( $input );
		$wiki_root = self::scoped_wiki_brain_root( $input );

		$diagnostics = array(
			'retrieval_strategy' => 'extension',
			'fallback_used'      => false,
			'corpora'            => $corpora,
			'wiki_root'          => $wiki_root,
			'exclusions'         => array(),
		);

		$filtered = self::retrieve_from_extension( $input, $query, $limit, $corpora, $diagnostics );
		if ( is_array( $filtered ) ) {
			return $filtered;
		}

		$diagnostics['retrieval_strategy'] = 'lexical_wiki';
		$diagnostics['fallback_used']      = true;
		$results                           = self::lexical_wiki_retrieve( $query, $limit, $input, $corpora, $wiki_root, $diagnostics );

		return array(
			'success'     => true,
			'query'       => $query,
			'corpus'      => implode( ',', $corpora ),
			'results'     => $results,
			'diagnostics' => $diagnostics,
			'count'       => count( $results ),
		);
	}

	private static function retrieve_from_extension( array $input, string $query, int $limit, array $corpora, array &$diagnostics ): ?array {
		if ( ! function_exists( 'apply_filters' ) ) {
			return null;
		}

		/**
		 * Allows corpus/chunk providers to satisfy the generic retrieval surface.
		 *
		 * Return null to let Intelligence use its local lexical wiki fallback.
		 * Return an array in the same envelope shape as this ability to short-circuit.
		 *
		 * @param array|null $result      Retrieval envelope or null.
		 * @param array      $input       Ability input.
		 * @param string     $query       Normalized query.
		 * @param int        $limit       Max results.
		 * @param string[]   $corpora     Normalized corpus slugs.
		 * @param array      $diagnostics Diagnostics accumulated so far.
		 */
		$result = apply_filters( 'intelligence_corpus_retrieve_results', null, $input, $query, $limit, $corpora, $diagnostics );
		if ( ! is_array( $result ) ) {
			return null;
		}

		$omitted               = 0;
		$result['success']     = array_key_exists( 'success', $result ) ? (bool) $result['success'] : true;
		$result['query']       = (string) ( $result['query'] ?? $query );
		$result['results']     = self::filter_extension_results( array_values( (array) ( $result['results'] ?? array() ) ), $omitted );
		$result['count']       = $omitted > 0 ? count( $result['results'] ) : (int) ( $result['count'] ?? count( $result['results'] ) );
		$result['diagnostics'] = array_merge(
			$diagnostics,
			array( 'retrieval_strategy' => 'extension' ),
			(array) ( $result['diagnostics'] ?? array() )
		);

		$omitted = Intelligence_Wiki_Public_Read_Policy::reportable_omitted( $omitted );
		if ( $omitted > 0 ) {
			$result['diagnostics']['exclusions']                    = (array) ( $result['diagnostics']['exclusions'] ?? array() );
			$result['diagnostics']['exclusions']['read_restricted'] = $omitted;
		}

		return $result;
	}

	/**
	 * Apply the shared wiki result policy to extension-provided results.
	 *
	 * Results that reference a wiki post the current principal may not read,
	 * or carry restricted source records, are dropped.
	 *
	 * @param array $results Extension results.
	 * @param int   $omitted Incremented for each dropped result.
	 */
	private static function filter_extension_results( array $results, int &$omitted ): array {
		$out = array();
		foreach ( $results as $item ) {
			if ( is_array( $item ) && ! self::extension_result_is_readable( $item ) ) {
				++$omitted;
				continue;
			}
			$out[] = $item;
		}

		return $out;
	}

	private static function extension_result_is_readable( array $item ): bool {
		$documents = array( $item );
		$sources   = isset( $item['metadata']['sources'] ) && is_array( $item['metadata']['sources'] ) ? $item['metadata']['sources'] : array();
		foreach ( (array) ( $item['citations'] ?? array() ) as $citation ) {
			if ( ! is_array( $citation ) ) {
				continue;
			}
			if ( isset( $citation['document'] ) && is_array( $citation['document'] ) ) {
				$documents[] = array( 'document' => $citation['document'] );
			}
			if ( isset( $citation['source'] ) && is_array( $citation['source'] ) ) {
				$sources[] = $citation['source'];
			}
		}

		foreach ( $documents as $document ) {
			$post_id = self::extension_wiki_post_id( $document );
			if ( null !== $post_id && ! Intelligence_Wiki_Public_Read_Policy::can_read_wiki_result( $post_id ) ) {
				return false;
			}
		}

		return empty( $sources ) || Intelligence_Wiki_Public_Read_Policy::can_read_sources( $sources );
	}

	/**
	 * Resolve the wiki post ID an extension result or citation points at.
	 *
	 * @param array $item Result (or `document` wrapper) in the envelope shape.
	 * @return int|null Wiki post ID, or null when the item is not a wiki document.
	 */
	private static function extension_wiki_post_id( array $item ): ?int {
		$document = isset( $item['document'] ) && is_array( $item['document'] ) ? $item['document'] : array();
		$id       = (string) ( $item['id'] ?? '' );
		if ( preg_match( '/^wiki:(\d+)$/', $id, $matches ) ) {
			return (int) $matches[1];
		}

		if ( 'wiki' === ( $item['corpus'] ?? '' ) || 'wiki' === ( $document['type'] ?? '' ) ) {
			return (int) ( $document['id'] ?? 0 );
		}

		return null;
	}

	private static function lexical_wiki_retrieve( string $query, int $limit, array $input, array $corpora, string $wiki_root, array &$diagnostics ): array {
		if ( ! empty( $corpora ) && ! in_array( 'wiki', $corpora, true ) ) {
			$diagnostics['filters']        = array(
				'corpora'    => $corpora,
				'wiki_root'  => $wiki_root,
				'post_type'  => 'wiki',
				'local_only' => true,
			);
			$diagnostics['exclusions']     = array( 'unsupported_local_corpora' => count( $corpora ) );
			$diagnostics['result_quality'] = 'empty';
			$diagnostics['coverage_gap']   = true;
			$diagnostics['no_answer']      = true;
			$diagnostics['low_confidence'] = true;
			return array();
		}

		if ( class_exists( 'Intelligence_Corpus_Governance' ) && ! Intelligence_Corpus_Governance::can_query( 'wiki', $input ) ) {
			$diagnostics['filters']        = array(
				'corpora'    => empty( $corpora ) ? array( 'wiki' ) : $corpora,
				'wiki_root'  => $wiki_root,
				'post_type'  => 'wiki',
				'local_only' => true,
			);
			$diagnostics['exclusions']     = array( 'permission_denied' => 1 );
			$diagnostics['result_quality'] = 'empty';
			$diagnostics['coverage_gap']   = true;
			$diagnostics['no_answer']      = true;
			$diagnostics['low_confidence'] = true;
			return array();
		}

		$status = Intelligence_Wiki_Helpers::resolve_query_status( $input );
		$posts  = get_posts( array(
			'post_type'      => 'wiki',
			'post_status'    => $status,
			's'              => $query,
			'posts_per_page' => min( 250, $limit * 10 ),
			'orderby'        => 'relevance',
		) );

		$readable = Intelligence_Wiki_Public_Read_Policy::filter_wiki_results( $posts );

		$results             = array();
		$seen                = array();
		$excluded_by_scope   = 0;
		$excluded_duplicates = 0;
		foreach ( $readable['items'] as $post ) {
			$article = Intelligence_Wiki_Helpers::format_article( $post );
			if ( ! self::article_matches_wiki_root( $article, $wiki_root ) ) {
				++$excluded_by_scope;
				continue;
			}

			$post_id = (int) $post->ID;
			if ( isset( $seen[ $post_id ] ) ) {
				++$excluded_duplicates;
				continue;
			}

			$seen[ $post_id ] = true;
			$plain            = Intelligence_Wiki_Helpers::to_plain_text( (string) $post->post_content );
			$results[]        = self::format_result( $post, $article, $plain, $query, count( $results ) + 1 );

			if ( count( $results ) >= $limit ) {
				break;
			}
		}

		$diagnostics['filters']                 = array(
			'post_type'   => 'wiki',
			'post_status' => $status,
			'corpora'     => empty( $corpora ) ? array( 'wiki' ) : $corpora,
			'wiki_root'   => $wiki_root,
		);
		$read_restricted                        = Intelligence_Wiki_Public_Read_Policy::reportable_omitted( $readable['omitted'] );
		$diagnostics['lexical_candidate_count'] = count( $readable['items'] ) + $read_restricted;
		$diagnostics['exclusions']              = array(
			'excluded_by_scope' => $excluded_by_scope,
			'duplicates'        => $excluded_duplicates,
			'read_restricted'   => $read_restricted,
		);
		$diagnostics['result_quality']          = empty( $results ) ? 'empty' : 'lexical';
		$diagnostics['coverage_gap']            = empty( $results );
		$diagnostics['no_answer']               = empty( $results );
		$diagnostics['low_confidence']          = empty( $results );

		if ( class_exists( 'Intelligence_Corpus_Governance' ) ) {
			Intelligence_Corpus_Governance::record_event(
				'retrieval_query',
				array(
					'corpus'    => 'wiki',
					'query'     => $query,
					'counts'    => array( 'results' => count( $results ) ),
					'documents' => $results,
				)
			);
		}

		return $results;
	}

	private static function format_result( WP_Post $post, array $article, string $plain, string $query, int $rank ): array {
		$post_id = (int) $post->ID;
		$sources = class_exists( 'Intelligence_Wiki_Provenance' ) ? Intelligence_Wiki_Provenance::get_sources( $post_id ) : array();
		$score   = self::lexical_score( $article, $plain, $query );

		return array(
			'id'        => 'wiki:' . $post_id,
			'corpus'    => 'wiki',
			'rank'      => $rank,
			'score'     => $score,
			'document'  => array(
				'id'         => (string) $post_id,
				'type'       => 'wiki',
				'title'      => (string) ( $article['title'] ?? $post->post_title ),
				'path'       => (string) ( $article['path'] ?? $post->post_name ),
				'url'        => function_exists( 'get_permalink' ) ? (string) get_permalink( $post_id ) : '',
				'updated_at' => (string) ( $article['modified'] ?? $post->post_modified ),
			),
			'snippet'   => self::snippet( $plain, $query ),
			'citations' => self::format_citations( $post_id, $article, $sources ),
			'metadata'  => array(
				'wiki_root'          => self::article_wiki_root( $article ),
				'sources'            => $sources,
				'freshness'          => class_exists( 'Intelligence_Wiki_Provenance' ) ? Intelligence_Wiki_Provenance::get_freshness( $post_id ) : array(),
				'permission'         => array(
					'visibility' => 'publish' === (string) ( $article['status'] ?? $post->post_status ) ? 'public' : 'restricted',
					'status'     => (string) ( $article['status'] ?? $post->post_status ),
				),
				'retrieval_strategy' => 'lexical_wiki',
			),
		);
	}

	private static function lexical_score( array $article, string $plain, string $query ): float {
		$query = strtolower( trim( $query ) );
		if ( '' === $query ) {
			return 0.0;
		}

		$title = strtolower( (string) ( $article['title'] ?? '' ) );
		$body  = strtolower( $plain );
		$score = 0.0;
		if ( str_contains( $title, $query ) ) {
			$score += 0.6;
		}
		if ( str_contains( $body, $query ) ) {
			$score += 0.4;
		}

		return min( 1.0, $score > 0 ? $score : 0.1 );
	}

	private static function format_citations( int $post_id, array $article, array $sources ): array {
		$document = array(
			'type'  => 'wiki',
			'id'    => (string) $post_id,
			'title' => (string) ( $article['title'] ?? '' ),
			'url'   => function_exists( 'get_permalink' ) ? (string) get_permalink( $post_id ) : '',
			'path'  => (string) ( $article['path'] ?? '' ),
		);

		$citations = array();
		foreach ( $sources as $source ) {
			$citations[] = array(
				'document' => $document,
				'source'   => $source,
			);
		}

		if ( empty( $citations ) ) {
			$citations[] = array( 'document' => $document );
		}

		return $citations;
	}

	private static function resolve_corpora( array $input ): array {
		$raw = array();
		if ( isset( $input['corpora'] ) && is_array( $input['corpora'] ) ) {
			$raw = array_merge( $raw, $input['corpora'] );
		}
		foreach ( array( 'corpus' ) as $key ) {
			if ( isset( $input[ $key ] ) && is_string( $input[ $key ] ) ) {
				$raw[] = $input[ $key ];
			}
		}

		$corpora = array();
		foreach ( $raw as $value ) {
			$slug = sanitize_key( (string) $value );
			if ( '' !== $slug && ! in_array( $slug, $corpora, true ) ) {
				$corpora[] = $slug;
			}
		}

		return $corpora;
	}

	private static function article_matches_wiki_root( array $article, string $wiki_root ): bool {
		if ( '' === $wiki_root ) {
			return true;
		}

		return self::article_is_in_scoped_root( $article, $wiki_root );
	}

	private static function article_wiki_root( array $article ): string {
		$root = $article['root'] ?? null;
		if ( is_array( $root ) && ! empty( $root['slug'] ) ) {
			return (string) $root['slug'];
		}

		$path = trim( (string) ( $article['path'] ?? '' ), '/' );
		if ( '' === $path ) {
			return '';
		}

		$parts = explode( '/', $path );
		return sanitize_title( (string) $parts[0] );
	}

	private static function snippet( string $plain, string $query ): string {
		$plain = trim( preg_replace( '/\s+/', ' ', $plain ) ?? $plain );
		if ( '' === $plain ) {
			return '';
		}

		$position = stripos( $plain, $query );
		if ( false === $position ) {
			$position = 0;
		}

		$start   = max( 0, (int) $position - 120 );
		$snippet = substr( $plain, $start, 320 );
		if ( $start > 0 ) {
			$snippet = '...' . ltrim( $snippet );
		}
		if ( strlen( $plain ) > $start + strlen( $snippet ) ) {
			$snippet = rtrim( $snippet ) . '...';
		}

		return $snippet;
	}
}
