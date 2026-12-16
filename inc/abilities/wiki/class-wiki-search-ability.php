<?php
/**
 * Wiki Search Ability — intelligence/wiki-search
 *
 * Full-text search across wiki articles with query-aware snippets.
 * Delegates ranking to WP_Query's built-in `s`/`relevance`; returns
 * Intelligence_Wiki_Helpers::format_article() shape plus a `snippet`.
 *
 * @package Intelligence\Abilities\Wiki
 * @since   0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Wiki_Search_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-search';
	public const TOOL_NAME = 'wiki_search';

	protected static function config(): array {
		return array(
			'label'               => __( 'Search Wiki', 'intelligence' ),
			'description'         => __( 'Full-text search across wiki articles with ranked results and query-aware snippets.', 'intelligence' ),
			'capability'          => Intelligence_Capabilities::read_capability(),
			'permission_callback' => array( 'Intelligence_Wiki_Public_Read_Policy', 'can_use_public_read_ability' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'query' ),
				'properties'           => array(
					'query'      => array(
						'type'        => 'string',
						'description' => 'Search phrase. Matches title and body.',
					),
					'limit'      => array(
						'type'        => 'integer',
						'description' => 'Max results (1-100, default 20).',
					),
					'status'     => array(
						'type'        => 'string',
						'description' => 'Post status filter (default "publish").',
					),
					'agent_id'   => array(
						'type'        => 'integer',
						'description' => 'Optional Data Machine agent ID used to scope the call to that agent\'s wiki brain root.',
					),
					'agent_slug' => array(
						'type'        => 'string',
						'description' => 'Optional agent slug used to scope the call to that agent\'s wiki brain root.',
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'success' => array( 'type' => 'boolean' ),
					'query'   => array( 'type' => 'string' ),
					'results' => array( 'type' => 'array' ),
					'count'   => array( 'type' => 'integer' ),
				),
			),
			'annotations'         => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			'tool'                => array(
				'description' => 'Full-text search across wiki articles. Returns ranked results with query-aware snippets. Use before wiki-upsert to dedupe, or before wiki-move to find related articles. Read-only.',
				'parameters'  => array(
					'query'  => array(
						'type'        => 'string',
						'description' => 'Search phrase.',
					),
					'limit'  => array(
						'type'        => 'integer',
						'description' => 'Max results (1-100).',
					),
					'status' => array(
						'type'        => 'string',
						'description' => 'Optional status filter.',
					),
				),
				'required'    => array( 'query' ),
			),
		);
	}

	public static function execute( array $input ): array {
		$terms = Intelligence_Wiki_Helpers::normalize_terms( $input['terms'] ?? array() );
		if ( is_wp_error( $terms ) ) {
			return Intelligence_Wiki_Helpers::terms_error( $terms );
		}
		$query = trim( $input['query'] ?? '' );
		if ( '' === $query ) {
			return array(
				'success' => false,
				'message' => 'Query is required for search.',
			);
		}

		$limit       = min( (int) ( $input['limit'] ?? 20 ), 100 );
		$limit       = max( 1, $limit );
		$scoped_root = self::scoped_wiki_brain_root( $input );
		if ( class_exists( 'Intelligence_Corpus_Governance' ) && ! Intelligence_Corpus_Governance::can_query( 'wiki', $input ) ) {
			return array(
				'success' => false,
				'message' => 'Current user cannot query the wiki corpus.',
				'results' => array(),
				'count'   => 0,
			);
		}

		$posts = get_posts( array(
			'post_type'      => 'wiki',
			'post_status'    => Intelligence_Wiki_Helpers::resolve_query_status( $input ),
			's'              => $query,
			'tax_query'      => Intelligence_Wiki_Helpers::terms_query( $terms ),
			'posts_per_page' => '' !== $scoped_root ? min( 250, $limit * 10 ) : $limit,
			'orderby'        => 'relevance',
		) );

		$results = array();
		$omitted = 0;
		foreach ( $posts as $post ) {
			$article = Intelligence_Wiki_Helpers::format_article( $post );
			if ( '' !== $scoped_root && ! self::article_is_in_scoped_root( $article, $scoped_root ) ) {
				continue;
			}
			if ( ! Intelligence_Wiki_Public_Read_Policy::can_read_wiki_result( (int) $post->ID, (string) $post->post_status, $post ) ) {
				++$omitted;
				continue;
			}

			$plain        = Intelligence_Wiki_Helpers::to_plain_text( $post->post_content );
			$plain_length = strlen( $plain );
			$plain_lower  = strtolower( $plain );
			$query_lower  = strtolower( $query );
			$pos          = strpos( $plain_lower, $query_lower );

			if ( false !== $pos ) {
				$start   = max( 0, $pos - 100 );
				$snippet = substr( $plain, $start, 300 );
				if ( $start > 0 ) {
					$snippet = '...' . $snippet;
				}
				if ( $start + 300 < $plain_length ) {
					$snippet .= '...';
				}
				$article['snippet'] = $snippet;
			} else {
				$article['snippet'] = substr( $plain, 0, 200 );
				if ( $plain_length > 200 ) {
					$article['snippet'] .= '...';
				}
			}

			$results[] = $article;
			if ( '' !== $scoped_root && count( $results ) >= $limit ) {
				break;
			}
		}

		$result = array(
			'success' => true,
			'root'    => $scoped_root,
			'query'   => $query,
			'results' => $results,
			'count'   => count( $results ),
		);

		$omitted = Intelligence_Wiki_Public_Read_Policy::reportable_omitted( $omitted );
		if ( $omitted > 0 ) {
			$result['omitted']     = $omitted;
			$result['diagnostics'] = Intelligence_Wiki_Public_Read_Policy::omission_diagnostics( $omitted );
		}

		if ( class_exists( 'Intelligence_Corpus_Governance' ) ) {
			Intelligence_Corpus_Governance::record_event(
				'retrieval_query',
				array(
					'corpus'     => 'wiki',
					'query'      => $query,
					'agent_slug' => (string) ( $input['agent_slug'] ?? '' ),
					'counts'     => array( 'results' => count( $results ) ),
					'documents'  => $results,
				)
			);
		}

		return $result;
	}
}
