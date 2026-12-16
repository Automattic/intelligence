<?php
/**
 * Wiki Brain Recent Signals Ability.
 *
 * @package Intelligence\Abilities\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Wiki_Brain_Recent_Signals_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-brain-recent-signals';
	public const TOOL_NAME = 'wiki_brain_recent_signals';

	protected static function config(): array {
		return array(
			'label'               => __( 'Retrieve Recent Wiki Brain Signals', 'intelligence' ),
			'description'         => __( 'Summarize recent article, chronology, and optional graph signals inside one wiki brain root.', 'intelligence' ),
			'capability'          => Intelligence_Capabilities::read_capability(),
			'permission_callback' => array( 'Intelligence_Wiki_Public_Read_Policy', 'can_use_public_read_ability' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'root'          => array(
						'type'        => 'string',
						'description' => 'Wiki root slug. Optional only when runtime context scopes the caller to a wiki brain root.',
					),
					'topics'        => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => 'Optional topic hints to filter article and graph signals.',
					),
					'since'         => array(
						'type'        => 'string',
						'description' => 'Range start — YYYY-MM-DD or relative (7d, 2w, 3m, 1y). Default 14d.',
					),
					'until'         => array(
						'type'        => 'string',
						'description' => 'Range end — YYYY-MM-DD. Default today UTC.',
					),
					'limit'         => array(
						'type'        => 'integer',
						'description' => 'Max articles and chronology events per section (1-50, default 10).',
					),
					'status'        => array(
						'type'        => 'string',
						'description' => 'Post status filter for articles (default "publish").',
					),
					'include_graph' => array(
						'type'        => 'boolean',
						'description' => 'Whether to include graph temporal signals when graph storage is available (default true).',
					),
					'agent_id'      => array(
						'type'        => 'integer',
						'description' => 'Optional Data Machine agent ID used to scope the call to that agent\'s wiki brain root.',
					),
					'agent_slug'    => array(
						'type'        => 'string',
						'description' => 'Optional agent slug used to scope the call to that agent\'s wiki brain root.',
					),
					'topic'         => array(
						'type'        => 'string',
						'description' => 'Single-topic alias for topics.',
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'success'     => array( 'type' => 'boolean' ),
					'root'        => array( 'type' => 'string' ),
					'range'       => array( 'type' => 'object' ),
					'topics'      => array( 'type' => 'array' ),
					'articles'    => array( 'type' => 'array' ),
					'chronology'  => array( 'type' => 'object' ),
					'graph'       => array( 'type' => 'object' ),
					'diagnostics' => array( 'type' => 'object' ),
				),
			),
			'annotations'         => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			'tool'                => array(
				'description' => 'Summarize recent page updates, chronology, freshness diagnostics, and optional graph relation signals inside one wiki brain root. Returns explicit diagnostics when evidence is missing or fallback retrieval was used. Read-only.',
				'parameters'  => array(
					'root'          => array(
						'type'        => 'string',
						'description' => 'Wiki root slug.',
					),
					'topics'        => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => 'Optional topic hints.',
					),
					'since'         => array( 'type' => 'string' ),
					'until'         => array( 'type' => 'string' ),
					'limit'         => array( 'type' => 'integer' ),
					'status'        => array( 'type' => 'string' ),
					'include_graph' => array( 'type' => 'boolean' ),
				),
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

		$until = self::resolve_date( (string) ( $input['until'] ?? '' ), 'until' );
		if ( is_wp_error( $until ) ) {
			return array(
				'success' => false,
				'root'    => $root,
				'message' => $until->get_error_message(),
			);
		}

		$since = self::resolve_date( (string) ( $input['since'] ?? '14d' ), 'since', $until );
		if ( is_wp_error( $since ) ) {
			return array(
				'success' => false,
				'root'    => $root,
				'message' => $since->get_error_message(),
			);
		}

		$limit         = max( 1, min( 50, (int) ( $input['limit'] ?? 10 ) ) );
		$topics        = self::normalize_topics( $input );
		$include_graph = array_key_exists( 'include_graph', $input ) ? (bool) $input['include_graph'] : true;

		$articles   = self::recent_articles( $root, $topics, $since, $until, $limit, $input );
		$chronology = self::chronology_signals( $root, $topics, $since, $until, $limit, $input );
		$graph      = $include_graph ? self::graph_signals( $root, $topics, $limit ) : array(
			'available' => false,
			'reason'    => 'disabled_by_input',
			'count'     => 0,
			'signals'   => array(),
		);

		$counts = array(
			'articles'   => count( $articles ),
			'chronology' => (int) ( $chronology['total'] ?? 0 ),
			'graph'      => (int) ( $graph['count'] ?? 0 ),
		);

		return array(
			'success'     => true,
			'root'        => $root,
			'brain'       => class_exists( 'Intelligence_Wiki_Brains' ) ? Intelligence_Wiki_Brains::for_response( $root ) : null,
			'range'       => array(
				'since' => $since,
				'until' => $until,
			),
			'topics'      => $topics,
			'articles'    => $articles,
			'chronology'  => $chronology,
			'graph'       => $graph,
			'diagnostics' => array(
				'counts'              => $counts,
				'evidence_status'     => array_sum( $counts ) > 0 ? 'partial' : 'none_found',
				'article_fallback'    => empty( $chronology['total'] ) && ! empty( $articles ),
				'chronology_fallback' => (string) ( $chronology['fallback'] ?? '' ),
				'graph_status'        => ! empty( $graph['available'] ) ? 'available' : (string) ( $graph['reason'] ?? 'unavailable' ),
				'absence_is_evidence' => false,
				'notes'               => self::diagnostic_notes( $counts, $chronology, $graph ),
			),
		);
	}

	private static function resolve_date( string $raw, string $field, ?string $anchor = null ) {
		$raw = trim( $raw );
		if ( '' === $raw && 'until' === $field ) {
			return gmdate( 'Y-m-d' );
		}

		return Intelligence_Wiki_Helpers::parse_chronology_date( $raw, $field, $anchor );
	}

	private static function normalize_topics( array $input ): array {
		$raw = $input['topics'] ?? ( $input['topic'] ?? array() );
		if ( is_string( $raw ) ) {
			$raw = array( $raw );
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$topics = array();
		foreach ( $raw as $topic ) {
			$topic = trim( (string) $topic );
			if ( '' !== $topic ) {
				$topics[ strtolower( $topic ) ] = $topic;
			}
		}

		return array_values( $topics );
	}

	private static function recent_articles( string $root, array $topics, string $since, string $until, int $limit, array $input ): array {
		$posts = get_posts( array(
			'post_type'      => 'wiki',
			'post_status'    => Intelligence_Wiki_Helpers::resolve_query_status( $input ),
			'posts_per_page' => min( 400, $limit * 12 ),
			'orderby'        => 'modified',
			'order'          => 'DESC',
			'date_query'     => array(
				array(
					'column'    => 'post_modified_gmt',
					'after'     => $since . ' 00:00:00',
					'before'    => $until . ' 23:59:59',
					'inclusive' => true,
				),
			),
		) );

		$articles = array();
		foreach ( Intelligence_Wiki_Public_Read_Policy::filter_wiki_results( $posts )['items'] as $post ) {
			$article = Intelligence_Wiki_Helpers::format_article( $post );
			if ( ! self::article_is_in_scoped_root( $article, $root ) ) {
				continue;
			}
			if ( ! self::matches_topics( $post, $article, $topics ) ) {
				continue;
			}

			$plain                = Intelligence_Wiki_Helpers::to_plain_text( (string) $post->post_content );
			$article['snippet']   = self::snippet( $plain, $topics );
			$article['sources']   = class_exists( 'Intelligence_Wiki_Provenance' ) ? Intelligence_Wiki_Provenance::get_sources( (int) $post->ID ) : array();
			$article['freshness'] = class_exists( 'Intelligence_Wiki_Provenance' ) ? Intelligence_Wiki_Provenance::get_freshness( (int) $post->ID ) : array();
			$articles[]           = $article;

			if ( count( $articles ) >= $limit ) {
				break;
			}
		}

		return $articles;
	}

	private static function chronology_signals( string $root, array $topics, string $since, string $until, int $limit, array $input ): array {
		if ( ! class_exists( 'Intelligence_Wiki_Chronology_Ability' ) ) {
			return array(
				'available' => false,
				'reason'    => 'chronology_ability_unavailable',
				'total'     => 0,
				'buckets'   => array(),
			);
		}

		$base = array(
			'parent' => $root,
			'since'  => $since,
			'until'  => $until,
			'group'  => 'day',
			'limit'  => $limit,
			'status' => $input['status'] ?? null,
		);
		$base = array_filter( $base, static fn( $value ): bool => null !== $value );

		$observed = self::filter_chronology_topics( Intelligence_Wiki_Chronology_Ability::execute( array_merge( $base, array( 'mode' => 'observed' ) ) ), $topics );
		if ( ! empty( $observed['success'] ) && ! empty( $observed['total'] ) ) {
			$observed['available'] = true;
			$observed['mode_used'] = 'observed';
			$observed['fallback']  = '';
			return $observed;
		}

		$updated = self::filter_chronology_topics( Intelligence_Wiki_Chronology_Ability::execute( array_merge( $base, array( 'mode' => 'updated' ) ) ), $topics );
		if ( ! empty( $updated['success'] ) ) {
			$updated['available']           = true;
			$updated['mode_used']           = 'updated';
			$updated['fallback']            = 'updated_after_observed_empty_or_unavailable';
			$updated['observed_diagnostic'] = ! empty( $observed['success'] ) ? 'observed_empty' : (string) ( $observed['message'] ?? 'observed_unavailable' );
			return $updated;
		}

		return array(
			'available'           => false,
			'reason'              => (string) ( $updated['message'] ?? $observed['message'] ?? 'chronology_unavailable' ),
			'total'               => 0,
			'buckets'             => array(),
			'fallback'            => 'article_recent_modified',
			'observed_diagnostic' => ! empty( $observed['success'] ) ? 'observed_empty' : (string) ( $observed['message'] ?? 'observed_unavailable' ),
		);
	}

	private static function graph_signals( string $root, array $topics, int $limit ): array {
		if ( ! class_exists( 'Intelligence_Wiki_Graph_Store' ) ) {
			return array(
				'available' => false,
				'reason'    => 'graph_store_unavailable',
				'count'     => 0,
				'signals'   => array(),
			);
		}

		try {
			$analytics = Intelligence_Wiki_Graph_Store::temporal_analytics( $root, array( 'limit' => $limit ) );
		} catch ( \Throwable $e ) {
			return array(
				'available' => false,
				'reason'    => 'graph_store_error: ' . $e->getMessage(),
				'count'     => 0,
				'signals'   => array(),
			);
		}

		if ( empty( $analytics['success'] ) ) {
			return array(
				'available' => false,
				'reason'    => (string) ( $analytics['message'] ?? 'graph_analytics_unavailable' ),
				'count'     => 0,
				'signals'   => array(),
			);
		}

		$signals = array();
		foreach ( (array) ( $analytics['recent_relations'] ?? array() ) as $relation ) {
			if ( ! self::relation_matches_topics( (array) $relation, $topics ) ) {
				continue;
			}
			$signals[] = $relation;
			if ( count( $signals ) >= $limit ) {
				break;
			}
		}

		return array(
			'available' => true,
			'count'     => count( $signals ),
			'signals'   => $signals,
			'counts'    => $analytics['counts'] ?? array(),
			'providers' => $analytics['providers'] ?? array(),
		);
	}

	private static function filter_chronology_topics( array $chronology, array $topics ): array {
		if ( empty( $topics ) || empty( $chronology['success'] ) || empty( $chronology['buckets'] ) ) {
			return $chronology;
		}

		$buckets = array();
		foreach ( (array) $chronology['buckets'] as $bucket ) {
			$articles = array();
			foreach ( (array) ( $bucket['articles'] ?? array() ) as $event ) {
				$haystack = strtolower( implode( ' ', array( (string) ( $event['title'] ?? '' ), (string) ( $event['path'] ?? '' ), (string) ( $event['claim_kind'] ?? '' ), (string) ( $event['pipeline_slug'] ?? '' ) ) ) );
				foreach ( $topics as $topic ) {
					if ( str_contains( $haystack, strtolower( $topic ) ) ) {
						$articles[] = $event;
						break;
					}
				}
			}

			if ( empty( $articles ) ) {
				continue;
			}

			$bucket['articles'] = $articles;
			$bucket['count']    = count( $articles );
			$buckets[]          = $bucket;
		}

		$chronology['buckets'] = $buckets;
		$chronology['total']   = array_sum( array_column( $buckets, 'count' ) );

		return $chronology;
	}

	private static function matches_topics( \WP_Post $post, array $article, array $topics ): bool {
		if ( empty( $topics ) ) {
			return true;
		}

		$haystack = strtolower( implode( ' ', array( (string) $post->post_title, (string) $post->post_content, (string) ( $article['path'] ?? '' ) ) ) );
		foreach ( $topics as $topic ) {
			if ( str_contains( $haystack, strtolower( $topic ) ) ) {
				return true;
			}
		}

		return false;
	}

	private static function relation_matches_topics( array $relation, array $topics ): bool {
		if ( empty( $topics ) ) {
			return true;
		}

		$haystack = strtolower( implode( ' ', array(
			(string) ( $relation['subject_id'] ?? '' ),
			(string) ( $relation['predicate'] ?? '' ),
			(string) ( $relation['object_id'] ?? '' ),
			(string) ( $relation['object_label'] ?? '' ),
			(string) ( $relation['source_title'] ?? '' ),
			(string) ( $relation['evidence_snippet'] ?? '' ),
		) ) );
		foreach ( $topics as $topic ) {
			if ( str_contains( $haystack, strtolower( $topic ) ) ) {
				return true;
			}
		}

		return false;
	}

	private static function snippet( string $plain, array $topics ): string {
		$plain = trim( $plain );
		if ( '' === $plain ) {
			return '';
		}

		$plain_lower = strtolower( $plain );
		$pos         = false;
		foreach ( $topics as $topic ) {
			$pos = strpos( $plain_lower, strtolower( $topic ) );
			if ( false !== $pos ) {
				break;
			}
		}

		$start   = false === $pos ? 0 : max( 0, $pos - 100 );
		$snippet = substr( $plain, $start, 300 );
		if ( $start > 0 ) {
			$snippet = '...' . $snippet;
		}
		if ( $start + 300 < strlen( $plain ) ) {
			$snippet .= '...';
		}

		return $snippet;
	}

	private static function diagnostic_notes( array $counts, array $chronology, array $graph ): array {
		$notes = array();
		if ( 0 === (int) $counts['chronology'] ) {
			$notes[] = 'No chronology events were found for the requested window; recent article updates are returned separately as a fallback signal.';
		}
		if ( 0 === (int) $counts['articles'] ) {
			$notes[] = 'No recent root-scoped article updates matched the requested window and topic hints.';
		}
		if ( empty( $graph['available'] ) ) {
			$notes[] = 'Graph signals are unavailable or disabled; this does not prove no graph evidence exists.';
		}
		if ( ! empty( $chronology['fallback'] ) ) {
			$notes[] = 'Chronology used fallback mode: ' . (string) $chronology['fallback'] . '.';
		}

		return $notes;
	}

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
