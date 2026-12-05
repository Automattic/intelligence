<?php
/**
 * Wiki maintenance analyzer helpers.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Finds structural maintenance candidates for wiki maintenance runs.
 */
class Intelligence_Wiki_Maintenance_Analyzer {

	/**
	 * Find sibling leaf clusters that would be easier to browse as a section.
	 *
	 * This is a deterministic organizer preview that groups sibling leaves by
	 * shared topic: it proposes missing intermediate wiki section pages, but leaves mutations to
	 * PendingActions so humans approve the structure before anything moves.
	 *
	 * @param array<int,array{post_id:int,slug:string,title:string,parent_id:int}> $snapshot Snapshot rows.
	 * @param int                                                                  $scope_root_id Scoped root post ID.
	 * @param int[]                                                                $scope_ids Scoped IDs eligible for moves.
	 * @param int                                                                  $limit Maximum clusters to return.
	 * @return array<int,array>
	 */
	public static function find_taxonomy_groups( array $snapshot, int $scope_root_id, array $scope_ids, int $limit = 10 ): array {
		$scope_ids     = array_map( 'intval', $scope_ids );
		$children      = array();
		$existing_keys = array();
		$titles_by_id  = array();
		$post_ids      = array();

		foreach ( $snapshot as $article ) {
			$post_id   = (int) $article['post_id'];
			$parent_id = (int) $article['parent_id'];
			$title     = (string) $article['title'];
			if ( $post_id <= 0 || $post_id === $scope_root_id ) {
				continue;
			}
			if ( $scope_root_id > 0 && ! in_array( $post_id, $scope_ids, true ) ) {
				continue;
			}

			$post_ids[ $post_id ]     = true;
			$titles_by_id[ $post_id ] = $title;
			$children[ $parent_id ][] = $article;
			$section_key              = self::taxonomy_group_key( $title );
			if ( '' !== $section_key && self::post_has_children( $post_id ) ) {
				$existing_keys[ $parent_id ][ self::taxonomy_group_comparison_key( $section_key ) ] = true;
			}
		}

		$groups = array();
		foreach ( $children as $parent_id => $articles ) {
			$parent_title = (string) ( $titles_by_id[ (int) $parent_id ] ?? '' );
			if ( '' === $parent_title ) {
				$parent = get_post( (int) $parent_id );
				if ( $parent instanceof \WP_Post ) {
					$parent_title = (string) $parent->post_title;
				}
			}
			$parent_key = self::taxonomy_group_comparison_key( self::taxonomy_group_key( $parent_title ) );

			$buckets = array();
			foreach ( $articles as $article ) {
				$post_id = (int) $article['post_id'];
				if ( $post_id <= 0 || self::post_has_children( $post_id ) ) {
					continue;
				}

				$key = self::taxonomy_group_key( (string) $article['title'] );
				if ( '' === $key || ! self::taxonomy_group_key_is_specific( $key ) ) {
					continue;
				}

				if ( '' !== $parent_key && self::taxonomy_group_comparison_key( $key ) === $parent_key ) {
					continue;
				}

				$buckets[ $key ][] = $article;
			}

			foreach ( $buckets as $key => $members ) {
				if ( count( $members ) < 4 || ! empty( $existing_keys[ $parent_id ][ self::taxonomy_group_comparison_key( $key ) ] ) ) {
					continue;
				}

				$member_ids = array();
				foreach ( $members as $member ) {
					$member_id = (int) $member['post_id'];
					if ( $member_id > 0 ) {
						$member_ids[] = $member_id;
					}
				}
				if ( count( $member_ids ) < 4 ) {
					continue;
				}

				$groups[] = array(
					'kind'            => 'taxonomy_group',
					'parent_id'       => (int) $parent_id,
					'proposed_title'  => self::taxonomy_group_title( $key ),
					'proposed_slug'   => sanitize_title( self::taxonomy_group_title( $key ) ),
					'group_key'       => $key,
					'member_post_ids' => $member_ids,
					'member_count'    => count( $member_ids ),
					'member_articles' => $members,
					'reason'          => sprintf( 'Create a section for %d sibling articles that share the topic "%s".', count( $member_ids ), self::taxonomy_group_title( $key ) ),
				);
			}
		}

		usort(
			$groups,
			static function ( array $a, array $b ): int {
				$count_compare = (int) $b['member_count'] <=> (int) $a['member_count'];
				if ( 0 !== $count_compare ) {
					return $count_compare;
				}

				return strcmp( (string) $a['proposed_title'], (string) $b['proposed_title'] );
			}
		);

		return array_slice( $groups, 0, max( 0, $limit ) );
	}

	/**
	 * Split local section proposals from repeated cross-parent section candidates.
	 *
	 * Local sibling groups are safe to stage as PendingActions. When the same
	 * section title appears under multiple parents, the organizer should surface
	 * the taxonomy question for review instead of creating several duplicate
	 * sections that may want one canonical home.
	 *
	 * @param array<int,array> $groups Taxonomy groups from find_taxonomy_groups().
	 * @return array{actionable:array<int,array>,cross_parent:array<int,array>}
	 */
	public static function split_cross_parent_taxonomy_groups( array $groups ): array {
		$buckets = array();
		foreach ( $groups as $group ) {
			$key = (string) ( $group['group_key'] ?? $group['proposed_title'] ?? '' );
			if ( '' === $key ) {
				continue;
			}

			$buckets[ $key ][] = $group;
		}

		$actionable   = array();
		$cross_parent = array();
		foreach ( $buckets as $key => $bucket ) {
			$parent_ids = array_values( array_unique( array_map( static fn( array $group ): int => (int) ( $group['parent_id'] ?? 0 ), $bucket ) ) );
			$parent_ids = array_values( array_filter( $parent_ids ) );

			if ( count( $parent_ids ) < 2 ) {
				foreach ( $bucket as $group ) {
					$actionable[] = $group;
				}
				continue;
			}

			$proposed_title = (string) ( $bucket[0]['proposed_title'] ?? self::taxonomy_group_title( $key ) );
			$member_count   = 0;
			foreach ( $bucket as $group ) {
				$member_count += (int) ( $group['member_count'] ?? count( (array) ( $group['member_post_ids'] ?? array() ) ) );
			}

			$cross_parent[] = array(
				'kind'           => 'cross_parent_taxonomy_group',
				'proposed_title' => $proposed_title,
				'group_key'      => $key,
				'parent_ids'     => $parent_ids,
				'parent_count'   => count( $parent_ids ),
				'member_count'   => $member_count,
				'groups'         => $bucket,
				'reason'         => sprintf( 'Review whether "%s" should be one canonical section or local sections across %d parents.', $proposed_title, count( $parent_ids ) ),
			);
		}

		return array(
			'actionable'   => $actionable,
			'cross_parent' => $cross_parent,
		);
	}

	/**
	 * Find published pages that explicitly admit the fetched source was insufficient.
	 *
	 * @param array<int,array{post_id:int,slug:string,title:string,parent_id:int}> $snapshot Snapshot rows.
	 * @return array<int,array>
	 */
	public static function find_insufficient_source_pages( array $snapshot ): array {
		$issues = array();

		foreach ( $snapshot as $article ) {
			$post_id = (int) $article['post_id'];
			$post    = $post_id > 0 ? get_post( $post_id ) : null;
			if ( ! $post instanceof \WP_Post || 'publish' !== $post->post_status ) {
				continue;
			}

			$reason = self::insufficient_source_reason( (string) $post->post_content );
			if ( '' === $reason ) {
				continue;
			}

			$issues[] = array(
				'kind'    => 'insufficient_source',
				'article' => $article,
				'reason'  => $reason,
			);
		}

		return $issues;
	}

	/**
	 * Find similar titles inside an already-scoped snapshot.
	 *
	 * @param array<int,array{post_id:int,slug:string,title:string,parent_id:int}> $snapshot Snapshot rows.
	 * @param float                                                               $threshold Similarity floor.
	 * @return array<int,array>
	 */
	public static function find_similar_titles( array $snapshot, float $threshold ): array {
		if ( ! class_exists( '\DataMachine\Core\Similarity\SimilarityEngine' ) ) {
			return array();
		}

		$buckets = array();
		foreach ( $snapshot as $article ) {
			$key = self::title_bucket_key( (string) $article['title'] );
			if ( '' === $key ) {
				continue;
			}
			$buckets[ $key ][] = $article;
		}

		$pairs = array();
		foreach ( $buckets as $articles ) {
			$count = count( $articles );
			if ( $count < 2 ) {
				continue;
			}

			for ( $i = 0; $i < $count - 1; $i++ ) {
				for ( $j = $i + 1; $j < $count; $j++ ) {
					$a = $articles[ $i ];
					$b = $articles[ $j ];

					$result = \DataMachine\Core\Similarity\SimilarityEngine::titlesMatch(
						(string) $a['title'],
						(string) $b['title']
					);
					$result = (array) $result;

					if ( empty( $result['match'] ) ) {
						continue;
					}

					if ( ! self::strict_duplicate_title_match( (string) $a['title'], (string) $b['title'] ) ) {
						continue;
					}

					$score = (float) $result['score'];
					if ( $score < $threshold ) {
						continue;
					}

					$pairs[] = array(
						'a'          => $a,
						'b'          => $b,
						'similarity' => $score,
						'strategy'   => (string) $result['strategy'],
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
	 * Whether an exact-title pair is safe to fan out for possible trashing.
	 *
	 * @param array $pair Duplicate-title pair.
	 * @param int   $scope_root_id Scoped root post ID, or 0 for global runs.
	 * @return bool
	 */
	public static function is_safe_duplicate_pair( array $pair, int $scope_root_id ): bool {
		$a = (array) ( $pair['a'] ?? array() );
		$b = (array) ( $pair['b'] ?? array() );

		if ( (int) ( $a['parent_id'] ?? -1 ) !== (int) ( $b['parent_id'] ?? -2 ) ) {
			return false;
		}

		foreach ( array( $a, $b ) as $row ) {
			$post_id = (int) ( $row['post_id'] ?? 0 );
			if ( $post_id <= 0 || $post_id === $scope_root_id || self::post_has_children( $post_id ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a post can be trashed by wiki_maintain.
	 *
	 * @param int   $post_id Post ID.
	 * @param int   $scope_root_id Scoped root post ID, or 0 for global runs.
	 * @param int[] $scope_ids Eligible scoped IDs, or empty for global runs.
	 * @return bool
	 */
	public static function can_trash_post( int $post_id, int $scope_root_id, array $scope_ids ): bool {
		if ( $post_id <= 0 || $post_id === $scope_root_id || self::post_has_children( $post_id ) ) {
			return false;
		}

		if ( $scope_root_id > 0 && ! in_array( $post_id, array_map( 'intval', $scope_ids ), true ) ) {
			return false;
		}

		return true;
	}

	/**
	 * Whether a stub row represents wiki structure rather than a disposable leaf.
	 *
	 * @param array $stub Stub row from the analyzer.
	 * @param int   $scope_root_id Scoped root post ID, or 0 for global runs.
	 * @return bool
	 */
	public static function is_structural_stub( array $stub, int $scope_root_id ): bool {
		$post_id   = (int) ( $stub['post_id'] ?? 0 );
		$parent_id = (int) ( $stub['parent_id'] ?? 0 );

		if ( $post_id <= 0 ) {
			return false;
		}

		if ( $post_id === $scope_root_id || self::post_has_children( $post_id ) ) {
			return true;
		}

		return $scope_root_id > 0 && $parent_id === $scope_root_id;
	}

	/**
	 * @param array $stub Stub row from the analyzer.
	 * @param int   $scope_root_id Scoped root post ID, or 0 for global runs.
	 * @return string
	 */
	public static function structural_stub_reason( array $stub, int $scope_root_id ): string {
		$post_id   = (int) ( $stub['post_id'] ?? 0 );
		$parent_id = (int) ( $stub['parent_id'] ?? 0 );

		if ( $post_id === $scope_root_id ) {
			return 'Scoped root is structural and cannot be trashed.';
		}

		if ( $post_id > 0 && self::post_has_children( $post_id ) ) {
			return 'Stub has child articles and is a structural parent.';
		}

		if ( $scope_root_id > 0 && $parent_id === $scope_root_id ) {
			return 'Direct child of scoped root is a structural section stub.';
		}

		return 'Structural stub requires manual review.';
	}

	/**
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	public static function post_has_children( int $post_id ): bool {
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
	 * Return a reason when generated content says its own source packet was weak.
	 *
	 * @param string $content Article content.
	 */
	private static function insufficient_source_reason( string $content ): string {
		$text = strtolower( wp_strip_all_tags( $content ) );
		$text = trim( (string) preg_replace( '/\s+/', ' ', $text ) );

		$patterns = array(
			'fetched excerpt is thin'              => 'Article says the fetched excerpt is too thin to support the summary.',
			'does not provide the full transcript' => 'Article says the full transcript was not available.',
			'supporting material is not included'  => 'Article says supporting source material is missing.',
		);

		foreach ( $patterns as $needle => $reason ) {
			if ( str_contains( $text, $needle ) ) {
				return $reason;
			}
		}

		if ( str_contains( $text, 'broader context' ) && str_contains( $text, 'missing' ) ) {
			return 'Article says broader source context is missing.';
		}

		return '';
	}

	/**
	 * Build a topic key by stripping dated suffixes from generated page titles.
	 *
	 * @param string $title Article title.
	 * @return string
	 */
	private static function taxonomy_group_key( string $title ): string {
		$title = html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$title = str_replace( array( "\u{2010}", "\u{2011}", "\u{2012}", "\u{2013}", "\u{2014}", "\u{2015}", "\u{FE58}", "\u{FE63}", "\u{FF0D}" ), '-', $title );
		$title = strtolower( $title );
		$title = preg_replace( '/\([^)]*\b(?:19|20)\d{2}\b[^)]*\)/', ' ', (string) $title );
		$title = preg_replace( '/\b(?:january|february|march|april|may|june|july|august|september|october|november|december|jan|feb|mar|apr|jun|jul|aug|sep|sept|oct|nov|dec)\b/i', ' ', (string) $title );
		$title = preg_replace( '/\b(?:19|20)\d{2}\b/', ' ', (string) $title );
		$title = preg_replace( '/\b\d{1,2}(?:st|nd|rd|th)?\b/i', ' ', (string) $title );
		$title = preg_replace( '/[^a-z0-9]+/i', ' ', (string) $title );

		return trim( (string) preg_replace( '/\s+/', ' ', (string) $title ) );
	}

	/**
	 * Build a loose singular-ish key for comparing section topics.
	 *
	 * @param string $key Normalized group key.
	 */
	private static function taxonomy_group_comparison_key( string $key ): string {
		$words = preg_split( '/\s+/', trim( $key ) );
		if ( false === $words ) {
			return '';
		}

		$normalized = array();
		foreach ( $words as $word ) {
			if ( preg_match( '/[^aeiou]ies$/i', $word ) ) {
				$word = substr( $word, 0, -3 ) . 'y';
			} elseif ( strlen( $word ) > 3 && str_ends_with( $word, 's' ) && ! str_ends_with( $word, 'ss' ) ) {
				$word = substr( $word, 0, -1 );
			}

			$normalized[] = $word;
		}

		return trim( implode( ' ', $normalized ) );
	}

	/**
	 * @param string $key Normalized group key.
	 */
	private static function taxonomy_group_key_is_specific( string $key ): bool {
		$words = preg_split( '/\s+/', trim( $key ) );
		if ( false === $words ) {
			return false;
		}

		$words = array_values( array_filter( (array) $words, static fn( string $word ): bool => strlen( $word ) > 2 ) );

		return count( $words ) >= 2 && strlen( $key ) >= 10;
	}

	/**
	 * @param string $key Normalized group key.
	 */
	private static function taxonomy_group_title( string $key ): string {
		$title = ucwords( $key );
		if ( preg_match( '/[^aeiou]y$/i', $title ) ) {
			$title = substr( $title, 0, -1 ) . 'ies';
		} elseif ( ! str_ends_with( strtolower( $title ), 's' ) ) {
			$title .= 's';
		}

		return $title;
	}

	/**
	 * Maintenance duplicate-title actions require a strict full-title match.
	 *
	 * The shared SimilarityEngine strips delimiter suffixes for broad content
	 * dedupe. Wiki maintenance cannot use that as an actionable trash signal
	 * because dated/versioned series can share a prefix while representing
	 * distinct pages.
	 *
	 * @param string $title_a First title.
	 * @param string $title_b Second title.
	 */
	private static function strict_duplicate_title_match( string $title_a, string $title_b ): bool {
		$key_a = self::strict_duplicate_title_key( $title_a );
		$key_b = self::strict_duplicate_title_key( $title_b );

		return '' !== $key_a && $key_a === $key_b;
	}

	/**
	 * Build a full-title key that preserves date/version distinctions.
	 *
	 * @param string $title Article title.
	 */
	private static function strict_duplicate_title_key( string $title ): string {
		$title = html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$title = str_replace(
			array( "\u{2010}", "\u{2011}", "\u{2012}", "\u{2013}", "\u{2014}", "\u{2015}", "\u{FE58}", "\u{FE63}", "\u{FF0D}" ),
			'-',
			$title
		);
		$title = strtolower( $title );
		$title = preg_replace( '/\b(the|a|an)\b/i', '', $title );
		$title = preg_replace( '/[^a-z0-9]+/i', ' ', (string) $title );

		return trim( (string) preg_replace( '/\s+/', ' ', (string) $title ) );
	}

	/**
	 * @param string $title Article title.
	 * @return string
	 */
	private static function title_bucket_key( string $title ): string {
		$normalized = \DataMachine\Core\Similarity\SimilarityEngine::normalizeBasic( $title );
		preg_match_all( '/[a-z0-9]+/', strtolower( $normalized ), $matches );
		$stop_words = array( 'the', 'a', 'an', 'and', 'or', 'of', 'for', 'to', 'in', 'on' );

		foreach ( $matches[0] as $word ) {
			if ( strlen( $word ) >= 2 && ! in_array( $word, $stop_words, true ) ) {
				return $word;
			}
		}

		return '';
	}
}
