<?php
/**
 * Wiki semantic dedupe analyzer.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds surfaced-only semantic duplicate/overlap candidates for wiki maintenance.
 */
class Intelligence_Wiki_Semantic_Dedupe_Analyzer {

	/**
	 * Find root-scoped semantic duplicate/overlap candidates.
	 *
	 * This deliberately returns review clusters and suggested action classes, not
	 * executable maintenance issues.
	 *
	 * @param array<int,array{post_id:int,slug:string,title:string,parent_id:int}> $snapshot      Scoped snapshot rows.
	 * @param int                                                                $scope_root_id Scoped root post ID.
	 * @param float                                                              $threshold     Score floor.
	 * @return array<int,array>
	 */
	public static function find_candidates( array $snapshot, int $scope_root_id, float $threshold ): array {
		$articles = array_values( array_filter(
			$snapshot,
			static function ( array $row ) use ( $scope_root_id ): bool {
				$post_id = (int) $row['post_id'];
				return $post_id > 0 && $post_id !== $scope_root_id && ! self::post_has_children( $post_id );
			}
		) );

		$count = count( $articles );
		if ( $count < 2 ) {
			return array();
		}

		$summaries = array_map( array( __CLASS__, 'article_summary' ), $articles );

		$candidates = array();
		for ( $i = 0; $i < $count - 1; $i++ ) {
			for ( $j = $i + 1; $j < $count; $j++ ) {
				$a      = $summaries[ $i ];
				$b      = $summaries[ $j ];
				$scores = self::overlap_scores( $a, $b );

				if ( $scores['score'] < $threshold ) {
					continue;
				}

				$candidates[] = array(
					'cluster_id'   => 'semantic-' . min( $a['post_id'], $b['post_id'] ) . '-' . max( $a['post_id'], $b['post_id'] ),
					'action_class' => self::action_class( $a, $b, $scores ),
					'confidence'   => self::confidence( $scores['score'] ),
					'score'        => $scores['score'],
					'scores'       => $scores,
					'reason'       => self::candidate_reason( $a, $b, $scores ),
					'articles'     => array( self::strip_internal_fields( $a ), self::strip_internal_fields( $b ) ),
				);
			}
		}

		usort(
			$candidates,
			static function ( array $x, array $y ): int {
				$score_compare = $y['score'] <=> $x['score'];

				if ( 0 !== $score_compare ) {
					return $score_compare;
				}

				return strcmp( (string) $x['cluster_id'], (string) $y['cluster_id'] );
			}
		);

		return $candidates;
	}

	/**
	 * @param array $row Snapshot row.
	 * @return array
	 */
	private static function article_summary( array $row ): array {
		$post_id = (int) ( $row['post_id'] ?? 0 );
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		$path    = $post instanceof \WP_Post ? self::safe_build_path( $post ) : (string) ( $row['slug'] ?? '' );
		$content = $post instanceof \WP_Post ? (string) $post->post_content : '';

		$summary = array(
			'post_id'    => $post_id,
			'title'      => (string) ( $row['title'] ?? '' ),
			'slug'       => (string) ( $row['slug'] ?? '' ),
			'path'       => $path,
			'parent_id'  => (int) ( $row['parent_id'] ?? 0 ),
			'word_count' => Intelligence_Wiki_Health_Analyzer::word_count( $content ),
			'excerpt'    => mb_substr( trim( wp_strip_all_tags( strip_shortcodes( $content ) ) ), 0, 240 ),
			'provenance' => class_exists( 'Intelligence_Wiki_Provenance' ) ? Intelligence_Wiki_Provenance::get_sources( $post_id ) : array(),
			'freshness'  => class_exists( 'Intelligence_Wiki_Provenance' ) ? Intelligence_Wiki_Provenance::get_freshness( $post_id ) : array(),
		);

		$summary['_tokens'] = array(
			'title'   => self::tokens( $summary['title'] ),
			'path'    => self::tokens( str_replace( '/', ' ', $summary['path'] ) ),
			'content' => self::tokens( $summary['excerpt'] ),
		);

		return $summary;
	}

	/**
	 * @param array $a First article summary.
	 * @param array $b Second article summary.
	 * @return array<string,float>
	 */
	private static function overlap_scores( array $a, array $b ): array {
		$title   = self::jaccard_score( $a['_tokens']['title'] ?? array(), $b['_tokens']['title'] ?? array() );
		$path    = self::jaccard_score( $a['_tokens']['path'] ?? array(), $b['_tokens']['path'] ?? array() );
		$content = self::jaccard_score( $a['_tokens']['content'] ?? array(), $b['_tokens']['content'] ?? array() );
		$score   = max(
			( 0.55 * $title ) + ( 0.25 * $path ) + ( 0.20 * $content ),
			( 0.75 * $title ) + ( 0.20 * $path )
		);

		return array(
			'score'   => round( $score, 3 ),
			'title'   => round( $title, 3 ),
			'path'    => round( $path, 3 ),
			'content' => round( $content, 3 ),
		);
	}

	/**
	 * @param array $a      First article summary.
	 * @param array $b      Second article summary.
	 * @param array $scores Semantic score breakdown.
	 */
	private static function action_class( array $a, array $b, array $scores ): string {
		if ( (int) ( $a['word_count'] ?? 0 ) < 40 || (int) ( $b['word_count'] ?? 0 ) < 40 ) {
			return 'too_thin_or_redundant';
		}

		if ( self::timeline_sibling( $a, $b ) ) {
			return 'keep_separate_crosslink';
		}

		if ( (float) ( $scores['score'] ?? 0.0 ) >= 0.82 && (int) ( $a['parent_id'] ?? 0 ) === (int) ( $b['parent_id'] ?? -1 ) ) {
			return 'merge_candidate';
		}

		if ( (float) ( $scores['title'] ?? 0.0 ) >= 0.58 && (int) ( $a['parent_id'] ?? 0 ) !== (int) ( $b['parent_id'] ?? 0 ) ) {
			return 'keep_separate_crosslink';
		}

		if ( (float) ( $scores['path'] ?? 0.0 ) >= 0.65 && (float) ( $scores['title'] ?? 0.0 ) < 0.58 ) {
			return 'rename_or_move_candidate';
		}

		return 'needs_human_review';
	}

	/**
	 * Detect distinct dated entries in the same generated series.
	 *
	 * @param array $a First article summary.
	 * @param array $b Second article summary.
	 */
	private static function timeline_sibling( array $a, array $b ): bool {
		if ( (int) ( $a['parent_id'] ?? 0 ) !== (int) ( $b['parent_id'] ?? -1 ) ) {
			return false;
		}

		$a_dates = self::date_keys( implode( ' ', array( (string) ( $a['title'] ?? '' ), (string) ( $a['slug'] ?? '' ), (string) ( $a['path'] ?? '' ) ) ) );
		$b_dates = self::date_keys( implode( ' ', array( (string) ( $b['title'] ?? '' ), (string) ( $b['slug'] ?? '' ), (string) ( $b['path'] ?? '' ) ) ) );

		if ( empty( $a_dates ) || empty( $b_dates ) ) {
			return false;
		}

		return empty( array_intersect( $a_dates, $b_dates ) );
	}

	/**
	 * Extract normalized full-date keys from a title, slug, or path.
	 *
	 * @return string[]
	 */
	private static function date_keys( string $text ): array {
		preg_match_all( '/\b(\d{4})[-\/.](\d{1,2})[-\.\/](\d{1,2})\b/', $text, $matches, PREG_SET_ORDER );
		$dates = array();
		foreach ( $matches as $match ) {
			$dates[] = sprintf( '%04d-%02d-%02d', (int) $match[1], (int) $match[2], (int) $match[3] );
		}

		return array_values( array_unique( $dates ) );
	}

	/**
	 * @param float $score Overall semantic score.
	 */
	private static function confidence( float $score ): string {
		if ( $score >= 0.82 ) {
			return 'high';
		}
		return $score >= 0.70 ? 'medium' : 'low';
	}

	/**
	 * @param array $a      First article summary.
	 * @param array $b      Second article summary.
	 * @param array $scores Semantic score breakdown.
	 */
	private static function candidate_reason( array $a, array $b, array $scores ): string {
		return sprintf(
			'Title/path/content overlap suggests the pages may cover the same generated topic (%s vs %s; title %.2f, path %.2f, content %.2f).',
			(string) ( $a['path'] ?? '' ),
			(string) ( $b['path'] ?? '' ),
			(float) ( $scores['title'] ?? 0.0 ),
			(float) ( $scores['path'] ?? 0.0 ),
			(float) ( $scores['content'] ?? 0.0 )
		);
	}

	/**
	 * @param array $article Article summary.
	 * @return array
	 */
	private static function strip_internal_fields( array $article ): array {
		unset( $article['_tokens'] );
		return $article;
	}

	/**
	 * @return string[]
	 */
	private static function tokens( string $text ): array {
		$text = strtolower( html_entity_decode( wp_strip_all_tags( strip_shortcodes( $text ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		preg_match_all( '/[a-z0-9]+/', $text, $matches );
		$stop_words = array( 'the', 'a', 'an', 'and', 'or', 'of', 'for', 'to', 'in', 'on', 'with', 'from', 'by', 'at', 'as', 'is', 'are', 'was', 'were', 'com', 'wordpress' );
		$tokens     = array();

		foreach ( $matches[0] as $token ) {
			if ( strlen( $token ) < 3 || in_array( $token, $stop_words, true ) ) {
				continue;
			}
			$tokens[] = $token;
		}

		return array_values( array_unique( $tokens ) );
	}

	/**
	 * @param string[] $a First token list.
	 * @param string[] $b Second token list.
	 */
	public static function jaccard_score( array $a, array $b ): float {
		$a = array_values( array_unique( array_filter( $a ) ) );
		$b = array_values( array_unique( array_filter( $b ) ) );
		if ( empty( $a ) || empty( $b ) ) {
			return 0.0;
		}

		$intersection = count( array_intersect( $a, $b ) );
		$union        = count( array_unique( array_merge( $a, $b ) ) );

		return $intersection / $union;
	}

	/**
	 * @param int $post_id Post ID.
	 */
	private static function post_has_children( int $post_id ): bool {
		$children = get_posts( array(
			'post_type'      => 'wiki',
			'post_status'    => 'any',
			'post_parent'    => $post_id,
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		) );

		return ! empty( $children );
	}

	/**
	 * Build a path without assuming helper availability in pure-PHP smokes.
	 */
	private static function safe_build_path( \WP_Post $post ): string {
		return Intelligence_Wiki_Helpers::build_path( $post );
	}
}
