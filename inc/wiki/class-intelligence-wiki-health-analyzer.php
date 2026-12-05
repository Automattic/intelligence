<?php
/**
 * Wiki Health Analyzer
 *
 * Pure-function predicates over the wiki tree. Surfaces structural
 * problems the wiki-maintain task can fan out to AI for resolution.
 *
 * Three predicate families ship in v1:
 *
 *   1. find_stub_leaves()    — short articles with zero inbound wikilinks.
 *                               Likely abandoned drafts or notes that should
 *                               be merged into a parent or deleted.
 *
 *   2. find_similar_titles() — pairs of articles whose titles match closely
 *                               under SimilarityEngine. The classic
 *                               "Tech vs Technology" duplicate signal,
 *                               applied to wiki article titles.
 *
 *   3. find_overbroad_parents() — parents with more direct children than a
 *                                  threshold. Split-candidate signal; v1
 *                                  surfaces them for inspection but the
 *                                  maintain task does not auto-split.
 *
 * Design notes:
 *
 * - All methods static, no instance state — callable from a system task's
 *   executeTask() without DI plumbing.
 *
 * - Reuses DM core primitives:
 *     - `datamachine/get-orphaned-posts` for the inbound-link signal.
 *     - `\DataMachine\Core\Similarity\SimilarityEngine` for fuzzy title
 *       comparison (Jaccard + Levenshtein, same engine that backs
 *       publish-side duplicate detection).
 *
 * - Observation articles and calendar scaffolding are EXCLUDED from every
 *   query. They are operational scaffolding, not user-curated content,
 *   and have their own retention rules.
 *
 * @package Intelligence\Wiki
 * @since   0.13.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Wiki_Health_Analyzer {

	/**
	 * Default word-count floor for "stub leaf".
	 *
	 * Below this the article is considered too short to stand alone.
	 *
	 * @var int
	 */
	public const DEFAULT_STUB_WORD_COUNT = 80;

	/**
	 * Default child-count ceiling for "over-broad parent".
	 *
	 * Above this the parent should probably be split into intermediate
	 * topic groups. Surfaces only — no auto-action in v1.
	 *
	 * @var int
	 */
	public const DEFAULT_OVERBROAD_CHILD_COUNT = 12;

	/**
	 * Default Jaccard similarity threshold for the duplicate-titles pass.
	 *
	 * Slightly stricter than SimilarityEngine's library default (0.65)
	 * because wiki article titles are short and a low threshold produces
	 * too many false positives.
	 *
	 * @var float
	 */
	public const DEFAULT_TITLE_SIMILARITY_THRESHOLD = 0.78;

	/**
	 * Find published wiki articles that are short AND have zero inbound
	 * wikilinks.
	 *
	 * The inbound-link signal comes from DM's cached link graph via the
	 * `datamachine/get-orphaned-posts` ability — running it for
	 * post_type=wiki returns only articles with NO incoming wikilinks
	 * across the wiki. Word count is computed from the rendered post
	 * content with HTML stripped.
	 *
	 * @param int $min_words Word-count floor. Articles with fewer than
	 *                      this many words AND zero inbound links are
	 *                      flagged. Defaults to DEFAULT_STUB_WORD_COUNT.
	 * @return array<int, array{
	 *     post_id: int, slug: string, title: string,
	 *     word_count: int, parent_id: int, parent_title: string
	 * }>
	 */
	public static function find_stub_leaves( int $min_words = self::DEFAULT_STUB_WORD_COUNT ): array {
		$orphan_response = self::call_orphaned_posts_ability();
		if ( empty( $orphan_response['success'] ) ) {
			return array();
		}

		$orphan_ids = array();
		foreach ( (array) ( $orphan_response['orphaned_posts'] ?? array() ) as $entry ) {
			$pid = (int) ( $entry['post_id'] ?? $entry['id'] ?? 0 );
			if ( $pid > 0 ) {
				$orphan_ids[] = $pid;
			}
		}

		if ( empty( $orphan_ids ) ) {
			return array();
		}

		$stubs = array();

		foreach ( $orphan_ids as $post_id ) {
			$post = get_post( $post_id );
			if ( ! $post || 'wiki' !== $post->post_type || 'publish' !== $post->post_status ) {
				continue;
			}
			if ( self::is_observation_or_scaffold( $post_id ) ) {
				continue;
			}

			$word_count = self::word_count( $post->post_content );
			if ( $word_count >= $min_words ) {
				continue;
			}

			$parent_id    = (int) $post->post_parent;
			$parent_title = '';
			if ( $parent_id > 0 ) {
				$parent_post  = get_post( $parent_id );
				$parent_title = $parent_post ? (string) $parent_post->post_title : '';
			}

			$stubs[] = array(
				'post_id'      => $post_id,
				'slug'         => (string) $post->post_name,
				'title'        => (string) $post->post_title,
				'word_count'   => $word_count,
				'parent_id'    => $parent_id,
				'parent_title' => $parent_title,
			);
		}

		return $stubs;
	}

	/**
	 * Find pairs of wiki articles with confusingly-similar titles.
	 *
	 * Buckets articles by first significant title word before running
	 * `SimilarityEngine::titlesMatch()` — the same engine that backs
	 * publish-side duplicate detection (normalize → exact / prefix /
	 * Levenshtein). The maintainer uses this as a duplicate-title signal,
	 * so comparing titles that share a leading significant word preserves the
	 * practical exact/prefix cases while keeping the expensive pairwise scan
	 * bounded as the wiki grows.
	 *
	 * @param float $threshold Similarity floor (0..1). Defaults to
	 *                         DEFAULT_TITLE_SIMILARITY_THRESHOLD.
	 * @return array<int, array{
	 *     a: array{post_id:int, slug:string, title:string, parent_id:int},
	 *     b: array{post_id:int, slug:string, title:string, parent_id:int},
	 *     similarity: float,
	 *     strategy: string
	 * }>
	 */
	public static function find_similar_titles( float $threshold = self::DEFAULT_TITLE_SIMILARITY_THRESHOLD ): array {
		if ( ! class_exists( '\\DataMachine\\Core\\Similarity\\SimilarityEngine' ) ) {
			return array();
		}

		$articles = self::list_user_articles();
		$count    = count( $articles );
		if ( $count < 2 ) {
			return array();
		}

		$pairs   = array();
		$buckets = self::bucket_articles_by_title_head( $articles );

		foreach ( $buckets as $bucket ) {
			$bucket_count = count( $bucket );
			if ( $bucket_count < 2 ) {
				continue;
			}

			for ( $i = 0; $i < $bucket_count - 1; $i++ ) {
				$a = $bucket[ $i ];
				for ( $j = $i + 1; $j < $bucket_count; $j++ ) {
					$b = $bucket[ $j ];

					/** @var \DataMachine\Core\Similarity\SimilarityResult $result */
					$result = \DataMachine\Core\Similarity\SimilarityEngine::titlesMatch(
						$a['title'],
						$b['title']
					);

					if ( ! $result->match ) {
						continue;
					}

					$score = (float) $result->score;
					if ( $score < $threshold ) {
						continue;
					}

					$pairs[] = array(
						'a'          => $a,
						'b'          => $b,
						'similarity' => $score,
						'strategy'   => (string) $result->strategy,
					);
				}
			}
		}

		usort(
			$pairs,
			static fn( array $x, array $y ): int => $y['similarity'] <=> $x['similarity']
		);

		return $pairs;
	}

	/**
	 * Bucket articles by first significant title word.
	 *
	 * The maintainer is looking for duplicate concepts, not arbitrary fuzzy
	 * word edits. Leading-word buckets preserve the high-signal exact/prefix
	 * title matches while avoiding cross-topic comparisons that dominate large
	 * wiki scans.
	 *
	 * @param array<int, array{post_id:int, slug:string, title:string, parent_id:int}> $articles Articles.
	 * @return array<string, array<int, array{post_id:int, slug:string, title:string, parent_id:int}>>
	 */
	private static function bucket_articles_by_title_head( array $articles ): array {
		$buckets = array();

		foreach ( $articles as $article ) {
			$key = self::title_head_bucket_key( $article['title'] );
			if ( '' === $key ) {
				continue;
			}
			$buckets[ $key ][] = $article;
		}

		return $buckets;
	}

	/**
	 * Return the first significant normalized word in a title.
	 *
	 * @param string $title Article title.
	 * @return string Bucket key, or empty string when the title has no useful words.
	 */
	private static function title_head_bucket_key( string $title ): string {
		$normalized = \DataMachine\Core\Similarity\SimilarityEngine::normalizeBasic( $title );
		$tokens     = preg_split( '/\s+/', trim( $normalized ) );
		if ( false === $tokens ) {
			return '';
		}

		return (string) ( $tokens[0] ?? '' );
	}

	/**
	 * Find parent articles with more direct children than a ceiling.
	 *
	 * v1 surfaces these for inspection only — the maintain task records
	 * them in scan output but does not auto-split. Splitting requires
	 * generating intermediate topic groups, which is a richer AI prompt
	 * than the merge/delete operations supported in v1.
	 *
	 * @param int $max_children Child-count ceiling. Parents with more
	 *                          children than this are flagged. Defaults
	 *                          to DEFAULT_OVERBROAD_CHILD_COUNT.
	 * @return array<int, array{
	 *     post_id:int, slug:string, title:string, child_count:int
	 * }>
	 */
	public static function find_overbroad_parents( int $max_children = self::DEFAULT_OVERBROAD_CHILD_COUNT ): array {
		$articles  = self::list_user_articles();
		$by_parent = array();

		foreach ( $articles as $article ) {
			$pid               = (int) $article['parent_id'];
			$by_parent[ $pid ] = ( $by_parent[ $pid ] ?? 0 ) + 1;
		}

		$flagged = array();

		foreach ( $by_parent as $parent_id => $child_count ) {
			if ( $child_count <= $max_children ) {
				continue;
			}
			if ( $parent_id <= 0 ) {
				// Top-level isn't a real parent — too noisy to flag.
				continue;
			}

			$parent_post = get_post( $parent_id );
			if ( ! $parent_post || 'wiki' !== $parent_post->post_type ) {
				continue;
			}

			$flagged[] = array(
				'post_id'     => $parent_id,
				'slug'        => (string) $parent_post->post_name,
				'title'       => (string) $parent_post->post_title,
				'child_count' => $child_count,
			);
		}

		usort(
			$flagged,
			static fn( array $a, array $b ): int => $b['child_count'] <=> $a['child_count']
		);

		return $flagged;
	}

	/**
	 * List published, user-curated wiki articles (no observations, no
	 * calendar scaffolding) with the minimal fields the analyzer needs.
	 *
	 * @return array<int, array{post_id:int, slug:string, title:string, parent_id:int}>
	 */
	public static function list_user_articles(): array {
		$query = new \WP_Query( array(
			'post_type'      => 'wiki',
			'post_status'    => 'publish',
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
			'fields'         => 'ids',
			'no_found_rows'  => true,
			'meta_query'     => array(
				'relation' => 'AND',
				array(
					'key'     => Intelligence_Wiki_Helpers::META_OBSERVATION_FLAG,
					'compare' => 'NOT EXISTS',
				),
				array(
					'key'     => Intelligence_Wiki_Helpers::META_CALENDAR_PARENT,
					'compare' => 'NOT EXISTS',
				),
			),
		) );

		$out = array();
		foreach ( (array) $query->posts as $pid ) {
			$post = $pid instanceof \WP_Post ? $pid : get_post( (int) $pid );
			if ( ! $post ) {
				continue;
			}
			$out[] = array(
				'post_id'   => (int) $post->ID,
				'slug'      => (string) $post->post_name,
				'title'     => (string) $post->post_title,
				'parent_id' => (int) $post->post_parent,
			);
		}

		return $out;
	}

	/**
	 * Compute a word count for a chunk of post content (HTML or markdown).
	 *
	 * Strips tags + shortcodes, collapses whitespace, splits on whitespace.
	 *
	 * @param string $content Post content.
	 * @return int Word count.
	 */
	public static function word_count( string $content ): int {
		$plain = wp_strip_all_tags( strip_shortcodes( $content ) );
		$plain = preg_replace( '/\s+/u', ' ', trim( $plain ) );
		if ( '' === $plain ) {
			return 0;
		}
		return (int) str_word_count( $plain );
	}

	/**
	 * Whether the given post is observation-shape or calendar scaffolding.
	 *
	 * Observation articles have their own lifecycle (machine-written,
	 * ranked, retention-pruned) and must not be touched by maintenance
	 * passes that target user-curated articles.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function is_observation_or_scaffold( int $post_id ): bool {
		if ( get_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_FLAG, true ) ) {
			return true;
		}
		if ( get_post_meta( $post_id, Intelligence_Wiki_Helpers::META_CALENDAR_PARENT, true ) ) {
			return true;
		}
		return false;
	}

	/**
	 * Call DM's `datamachine/get-orphaned-posts` ability for post_type=wiki.
	 *
	 * Returns the raw envelope; callers extract `orphaned_posts[]`.
	 * Returns an empty failure envelope when the ability isn't registered
	 * (DM not loaded, or feature not built into this DM version).
	 *
	 * @return array
	 */
	private static function call_orphaned_posts_ability(): array {
		if ( ! Intelligence_Runtime_Capabilities::has_data_machine() ) {
			return array(
				'success' => false,
				'error'   => Intelligence_Runtime_Capabilities::data_machine_required_message( 'Inbound-link analysis' ),
			);
		}
		$ability = wp_get_ability( 'datamachine/get-orphaned-posts' );
		if ( ! is_object( $ability ) ) {
			return array(
				'success' => false,
				'error'   => 'datamachine/get-orphaned-posts not registered.',
			);
		}

		$result = $ability->execute( array(
			'post_type' => 'wiki',
			// Generous limit so we see every orphan; the caller filters
			// by word count anyway.
			'limit'     => 500,
		) );

		if ( is_wp_error( $result ) ) {
			return array(
				'success' => false,
				'error'   => $result->get_error_message(),
			);
		}

		return is_array( $result ) ? $result : array( 'success' => false );
	}
}
