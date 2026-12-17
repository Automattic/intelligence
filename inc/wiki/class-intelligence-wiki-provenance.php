<?php
/**
 * Wiki provenance and freshness helpers.
 *
 * Stores source lineage and refresh state for generated wiki articles in
 * post meta. The helpers intentionally avoid migrations: existing pages get
 * metadata only when a generator or maintainer writes it.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-intelligence-wiki-semantic-dedupe-analyzer.php';

/**
 * Data model helper for wiki source provenance and freshness state.
 */
class Intelligence_Wiki_Provenance {

	public const META_PROVENANCE         = '_intelligence_wiki_provenance';
	public const META_FRESHNESS          = '_intelligence_wiki_freshness';
	public const META_GENERATED_IDENTITY = '_intelligence_wiki_generated_identity';

	public const DEFAULT_MIN_USEFUL_WORDS = 24;

	/**
	 * Hosts whose URLs identify a durable canonical topic deterministically.
	 *
	 * Generic on purpose: GitHub issue/PR URLs are the most common canonical
	 * topic identifier in generated wiki content (one PR == one topic), but
	 * this list is intentionally short and host-agnostic — additions belong
	 * here only when the URL family is durable (the URL never moves) and the
	 * "URL identifies the topic" assumption holds for any source lane.
	 */
	private const CANONICAL_URL_HOSTS = array( 'github.com' );

	/**
	 * Add or update a provenance record for a wiki page.
	 *
	 * Records are keyed by provider + source_id + section + url. Re-adding the
	 * same source updates the existing record instead of duplicating it.
	 *
	 * @param int   $post_id                    Wiki post ID.
	 * @param array $record                     Source record.
	 * @param bool  $keep_restricted_visibility When true, an existing restricted
	 *                                          source_visibility label is never lowered.
	 * @return array|WP_Error Normalized record or persistence failure.
	 */
	public static function upsert_source( int $post_id, array $record, bool $keep_restricted_visibility = false ) {
		$normalized = self::normalize_source_record( $record );
		$key        = self::source_key( $normalized );

		$records = self::get_sources( $post_id );
		$updated = false;

		foreach ( $records as $index => $existing ) {
			if ( self::source_key( $existing ) === $key ) {
				$merged = self::normalize_source_record( array_merge( $existing, $record ) );
				if ( $keep_restricted_visibility
					&& class_exists( 'Intelligence_Access_Provenance' )
					&& Intelligence_Access_Provenance::is_restricted_visibility( $existing['source_visibility'] ?? '' )
					&& ! Intelligence_Access_Provenance::is_restricted_visibility( $merged['source_visibility'] ) ) {
					$merged['source_visibility'] = $existing['source_visibility'];
					$normalized                  = $merged;
				}
				$records[ $index ] = $merged;
				$updated           = true;
				break;
			}
		}

		if ( ! $updated ) {
			$records[] = $normalized;
		}

		$error = self::write_metadata( $post_id, self::META_PROVENANCE, array_values( $records ) );
		if ( $error instanceof WP_Error ) {
			return $error;
		}

		return $normalized;
	}

	/**
	 * Return provenance records for a wiki page.
	 *
	 * @param int    $post_id Wiki post ID.
	 * @param string $section Optional section key/heading filter.
	 * @return array<int,array>
	 */
	public static function get_sources( int $post_id, string $section = '' ): array {
		$raw = get_post_meta( $post_id, self::META_PROVENANCE, true );
		if ( ! is_array( $raw ) ) {
			return array();
		}

		$section = trim( $section );
		$out     = array();
		foreach ( $raw as $record ) {
			if ( ! is_array( $record ) ) {
				continue;
			}

			$normalized = self::normalize_source_record( $record );
			if ( '' !== $section && $section !== $normalized['section'] ) {
				continue;
			}

			$out[] = $normalized;
		}

		return $out;
	}

	/**
	 * Find wiki articles that already cite a source record.
	 *
	 * @param array  $record    Source record to match.
	 * @param string $root_path Optional wiki root path used to prevent cross-brain matches.
	 * @return int[] Matching wiki post IDs.
	 */
	public static function find_posts_by_source( array $record, string $root_path = '' ): array {
		$needle = self::normalize_source_record( $record );
		$key    = self::source_key( $needle );

		if ( '' === trim( (string) ( $needle['source_id'] ?? '' ) ) && '' === trim( (string) ( $needle['url'] ?? '' ) ) ) {
			return array();
		}

		$root_path = trim( $root_path, '/' );
		$matches   = array();
		$posts     = get_posts( array(
			'post_type'      => 'wiki',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		) );

		foreach ( $posts as $post ) {
			if ( '' !== $root_path && class_exists( 'Intelligence_Wiki_Helpers' ) ) {
				$path = Intelligence_Wiki_Helpers::build_path( $post );
				if ( $path !== $root_path && 0 !== strpos( $path, $root_path . '/' ) ) {
					continue;
				}
			}

			foreach ( self::get_sources( (int) $post->ID ) as $existing ) {
				if ( self::source_key( $existing ) === $key ) {
					$matches[] = (int) $post->ID;
					break;
				}
			}
		}

		return $matches;
	}

	/**
	 * Store deterministic generated-page identity metadata.
	 *
	 * @param int   $post_id  Wiki post ID.
	 * @param array $identity Raw generated-page identity fields.
	 * @return array|WP_Error Normalized identity or persistence failure.
	 */
	public static function mark_generated_identity( int $post_id, array $identity ) {
		$normalized = self::normalize_generated_identity( $identity );
		$error      = self::write_metadata( $post_id, self::META_GENERATED_IDENTITY, $normalized );
		if ( $error instanceof WP_Error ) {
			return $error;
		}

		return $normalized;
	}

	/**
	 * Return deterministic generated-page identity metadata for a wiki page.
	 *
	 * @param int $post_id Wiki post ID.
	 * @return array Generated identity metadata.
	 */
	public static function get_generated_identity( int $post_id ): array {
		$raw = get_post_meta( $post_id, self::META_GENERATED_IDENTITY, true );
		if ( ! is_array( $raw ) ) {
			return array();
		}

		return self::normalize_generated_identity( $raw );
	}

	/**
	 * Find root-scoped wiki articles with the same generated-page identity.
	 *
	 * @param array $identity Generated-page identity.
	 * @return int[] Matching wiki post IDs.
	 */
	public static function find_posts_by_generated_identity( array $identity ): array {
		$needle = self::normalize_generated_identity( $identity );
		if ( '' === $needle['root'] || '' === $needle['canonical_source_id'] ) {
			return array();
		}

		$matches = array();
		$posts   = get_posts( array(
			'post_type'      => 'wiki',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		) );

		foreach ( $posts as $post ) {
			$existing = self::get_generated_identity( (int) $post->ID );
			if ( empty( $existing ) ) {
				continue;
			}

			if ( $existing['root'] !== $needle['root'] || $existing['canonical_source_id'] !== $needle['canonical_source_id'] ) {
				continue;
			}

			$matches[] = (int) $post->ID;
		}

		return $matches;
	}

	/**
	 * Find similar root-scoped pages before creating a generated article.
	 *
	 * This is a deterministic policy seam: callers decide whether candidates are
	 * safe to merge/update or should be staged for operator review.
	 *
	 * Two independent signals can flag a candidate:
	 *   1. Text-shape similarity (title / path / content) — fuzzy heuristic.
	 *   2. Shared canonical URL (e.g. the same GitHub PR URL appears in both
	 *      the incoming article body/provenance and an existing article's
	 *      body/provenance). Deterministic, high-confidence, and survives
	 *      titles that drift between source records.
	 *
	 * @param array $args Candidate inputs: title, target_path, content, root,
	 *                    canonical_urls (optional), provenance (optional),
	 *                    exclude_ids (optional).
	 * @return array<int,array>
	 */
	public static function find_similar_generated_pages( array $args ): array {
		$title       = self::normalize_compare_text( (string) ( $args['title'] ?? '' ) );
		$target_path = trim( (string) ( $args['target_path'] ?? '' ), '/' );
		$content_raw = (string) ( $args['content'] ?? '' );
		$content     = self::normalize_compare_text( $content_raw );
		$root        = trim( sanitize_title( (string) ( $args['root'] ?? '' ) ), '/' );
		$exclude_ids = array_map( 'intval', (array) ( $args['exclude_ids'] ?? array() ) );

		// Build the incoming canonical-URL set from explicit caller input,
		// from the article body, and from any supplied provenance records.
		// Caller-supplied URLs are normalized through the same helper so a
		// raw `https://github.com/foo/bar/pull/1/files#diff` and a clean
		// `github.com/foo/bar/pull/1` collapse to the same key.
		$canonical_urls = self::normalize_canonical_url_list( (array) ( $args['canonical_urls'] ?? array() ) );
		$canonical_urls = array_merge( $canonical_urls, self::extract_canonical_urls_from_text( $content_raw ) );
		$canonical_urls = array_merge( $canonical_urls, self::extract_canonical_urls_from_provenance( (array) ( $args['provenance'] ?? array() ) ) );
		$canonical_urls = array_values( array_unique( array_filter( $canonical_urls ) ) );

		if ( '' === $root || ( '' === $title && '' === $target_path && empty( $canonical_urls ) ) ) {
			return array();
		}

		$candidates = array();
		$posts      = get_posts( array(
			'post_type'      => 'wiki',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		) );

		foreach ( $posts as $post ) {
			if ( in_array( (int) $post->ID, $exclude_ids, true ) ) {
				continue;
			}

			$path = class_exists( 'Intelligence_Wiki_Helpers' ) ? Intelligence_Wiki_Helpers::build_path( $post ) : (string) $post->post_name;
			if ( $path !== $root && 0 !== strpos( $path, $root . '/' ) ) {
				continue;
			}

			$title_score   = self::similarity_score( $title, self::normalize_compare_text( (string) $post->post_title ) );
			$path_score    = self::similarity_score( self::normalize_compare_text( $target_path ), self::normalize_compare_text( $path ) );
			$content_score = self::similarity_score( $content, self::normalize_compare_text( (string) $post->post_content ) );

			$existing_urls = self::canonical_urls_for_post( $post );
			$shared_urls   = ! empty( $canonical_urls )
				? array_values( array_intersect( $canonical_urls, $existing_urls ) )
				: array();

			$has_text_signal = ( $title_score >= 0.9 || $path_score >= 0.88 || $content_score >= 0.72 );
			$has_url_signal  = ! empty( $shared_urls );

			if ( ! $has_text_signal && ! $has_url_signal ) {
				continue;
			}

			// URL overlap is a deterministic, high-confidence match — score it
			// as 1.0 so it sorts above purely fuzzy text matches in the
			// candidate list returned to the staging caller.
			$score = $has_url_signal
				? 1.0
				: max( $title_score, $path_score, $content_score );

			$candidates[] = array(
				'post_id'       => (int) $post->ID,
				'title'         => (string) $post->post_title,
				'path'          => $path,
				'similarity'    => $score,
				'title_score'   => $title_score,
				'path_score'    => $path_score,
				'content_score' => $content_score,
				'shared_urls'   => $shared_urls,
				'match_signal'  => $has_url_signal ? 'canonical_url' : 'text_similarity',
			);
		}

		usort( $candidates, static fn( array $a, array $b ): int => $b['similarity'] <=> $a['similarity'] );

		return array_slice( $candidates, 0, 5 );
	}

	/**
	 * Extract durable canonical URLs from arbitrary article text.
	 *
	 * Scans for http(s) URLs and keeps only those whose host belongs to the
	 * known canonical-URL host list. Each surviving URL is normalized through
	 * `normalize_canonical_url()` so different lexical forms collapse.
	 *
	 * @param string $text Article body / freeform text.
	 * @return array<int,string> Normalized canonical URLs.
	 */
	public static function extract_canonical_urls_from_text( string $text ): array {
		if ( '' === trim( $text ) ) {
			return array();
		}

		if ( ! preg_match_all( '#https?://[^\s<>"\'\)\]]+#i', $text, $matches ) ) {
			return array();
		}

		$out = array();
		foreach ( $matches[0] as $url ) {
			$url        = rtrim( $url, '.,;:!?)' );
			$normalized = self::normalize_canonical_url( $url );
			if ( '' !== $normalized ) {
				$out[] = $normalized;
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Extract canonical URLs from a list of provenance records.
	 *
	 * @param array<int,array> $records Provenance records (raw or normalized).
	 * @return array<int,string>
	 */
	public static function extract_canonical_urls_from_provenance( array $records ): array {
		$out = array();
		foreach ( $records as $record ) {
			$url = (string) ( $record['url'] ?? $record['source_url'] ?? '' );
			if ( '' === $url ) {
				continue;
			}

			$normalized = self::normalize_canonical_url( $url );
			if ( '' !== $normalized ) {
				$out[] = $normalized;
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Normalize a URL into a canonical topic key.
	 *
	 * Returns an empty string when the URL is not recognized as a durable
	 * canonical topic identifier. Generic rules:
	 *
	 *   - Lowercase the host.
	 *   - Strip the URL fragment.
	 *   - Strip the query string. Query strings are presentational on durable
	 *     topic URLs (`?diff=split`, `?w=1`, etc.) and never identify the
	 *     topic; keeping them would defeat dedupe.
	 *   - Trim trailing slashes.
	 *   - For GitHub: collapse PR/issue subpaths (`/files`, `/commits/<sha>`,
	 *     `/checks`, `/conflicts`, etc.) to the canonical
	 *     `github.com/{owner}/{repo}/(pull|issues)/{number}` form.
	 *
	 * @param string $url Raw URL.
	 * @return string Canonical key, or empty string if not a tracked host.
	 */
	public static function normalize_canonical_url( string $url ): string {
		$url = trim( $url );
		if ( '' === $url ) {
			return '';
		}

		$parts = wp_parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}

		$host = strtolower( (string) $parts['host'] );
		if ( 0 === strpos( $host, 'www.' ) ) {
			$host = substr( $host, 4 );
		}

		if ( ! in_array( $host, self::CANONICAL_URL_HOSTS, true ) ) {
			return '';
		}

		$path = isset( $parts['path'] ) ? rtrim( (string) $parts['path'], '/' ) : '';
		$path = self::normalize_canonical_path_for_host( $host, $path );

		if ( '' === $path ) {
			$path = '/';
		}

		return $host . $path;
	}

	/**
	 * Normalize an already-supplied list of canonical URLs.
	 *
	 * @param array<int,string> $urls Raw URLs.
	 * @return array<int,string>
	 */
	public static function normalize_canonical_url_list( array $urls ): array {
		$out = array();
		foreach ( $urls as $url ) {
			$normalized = self::normalize_canonical_url( (string) $url );
			if ( '' !== $normalized ) {
				$out[] = $normalized;
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Apply per-host path canonicalization rules.
	 *
	 * Each tracked host gets its own normalization step here. New hosts added
	 * to {@see self::CANONICAL_URL_HOSTS} should add a matching branch when
	 * they have durable subpath conventions to collapse.
	 *
	 * @param string $host Lowercased URL host (matches CANONICAL_URL_HOSTS).
	 * @param string $path URL path with trailing slash already stripped.
	 * @return string Canonical path.
	 */
	private static function normalize_canonical_path_for_host( string $host, string $path ): string {
		if ( '' === $path ) {
			return $path;
		}

		switch ( $host ) {
			case 'github.com':
				// Match owner/repo/(pull|issues)/<number> and ignore everything
				// that follows (files, commits/<sha>, checks, conflicts, etc.).
				// GitHub treats owner/repo as case-insensitive; lowercase to
				// make the canonical key collapse "Automattic/jetpack" and
				// "automattic/jetpack".
				if ( preg_match( '#^/([^/]+)/([^/]+)/(pull|issues)/(\d+)\b#', $path, $m ) ) {
					return '/' . strtolower( $m[1] ) . '/' . strtolower( $m[2] ) . '/' . $m[3] . '/' . $m[4];
				}
				return $path;
			default:
				return $path;
		}
	}

	/**
	 * Collect canonical URLs already attached to an existing wiki post.
	 *
	 * Looks in stored post_content and in stored provenance records — both
	 * are agent-authored on generated pages, so either may legitimately carry
	 * the canonical topic URL even if the other does not.
	 *
	 * @param \WP_Post $post Wiki post object.
	 * @return array<int,string>
	 */
	public static function canonical_urls_for_post( \WP_Post $post ): array {
		$body_urls       = self::extract_canonical_urls_from_text( (string) $post->post_content );
		$provenance_urls = self::extract_canonical_urls_from_provenance( self::get_sources( (int) $post->ID ) );

		return array_values( array_unique( array_merge( $body_urls, $provenance_urls ) ) );
	}

	/**
	 * Find root-scoped wiki posts that already cite the given canonical URLs.
	 *
	 * Generic seam used by the upsert ability to detect duplicate generated
	 * topics that bypass exact provenance matching because the source records
	 * differ (different Slack posts, different fetcher rows) but the article
	 * bodies all reference the same durable canonical URL — typically a
	 * GitHub PR or issue link.
	 *
	 * @param array<int,string> $canonical_urls Already-normalized canonical URLs.
	 * @param string            $root_path      Root path scope (e.g. "acme").
	 * @param int[]             $exclude_ids    Post IDs to skip.
	 * @return array<int,array{post_id:int,shared_urls:array<int,string>}>
	 */
	public static function find_posts_by_canonical_url( array $canonical_urls, string $root_path = '', array $exclude_ids = array() ): array {
		$canonical_urls = self::normalize_canonical_url_list( $canonical_urls );
		if ( empty( $canonical_urls ) ) {
			return array();
		}

		$root_path   = trim( $root_path, '/' );
		$exclude_ids = array_map( 'intval', $exclude_ids );

		$matches = array();
		$posts   = get_posts( array(
			'post_type'      => 'wiki',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		) );

		foreach ( $posts as $post ) {
			if ( in_array( (int) $post->ID, $exclude_ids, true ) ) {
				continue;
			}

			if ( '' !== $root_path && class_exists( 'Intelligence_Wiki_Helpers' ) ) {
				$path = Intelligence_Wiki_Helpers::build_path( $post );
				if ( $path !== $root_path && 0 !== strpos( $path, $root_path . '/' ) ) {
					continue;
				}
			}

			$existing = self::canonical_urls_for_post( $post );
			$shared   = array_values( array_intersect( $canonical_urls, $existing ) );
			if ( ! empty( $shared ) ) {
				$matches[] = array(
					'post_id'     => (int) $post->ID,
					'shared_urls' => $shared,
				);
			}
		}

		return $matches;
	}

	/**
	 * Validate generated page identity, provenance, freshness, and content.
	 *
	 * @param array $args Generated page validation inputs.
	 * @return array{success:bool,errors:array,warnings:array,identity:array}
	 */
	public static function validate_generated_page( array $args ): array {
		$identity   = self::normalize_generated_identity( (array) ( $args['identity'] ?? array() ) );
		$provenance = array_values( array_filter( (array) ( $args['provenance'] ?? array() ), 'is_array' ) );
		$freshness  = self::normalize_freshness( (array) ( $args['freshness'] ?? array() ) );
		$title      = self::clean_string( $args['title'] ?? '' );
		$content    = (string) ( $args['content'] ?? '' );
		$errors     = array();
		$warnings   = array();

		if ( '' === $identity['root'] ) {
			$errors[] = 'generated_identity.root is required.';
		}

		if ( '' === $identity['canonical_source_id'] ) {
			$errors[] = 'generated_identity.canonical_source_id is required.';
		}

		if ( '' === $identity['source_hash'] ) {
			$errors[] = 'generated_identity.source_hash is required.';
		}

		if ( '' === $identity['target_path'] ) {
			$errors[] = 'generated_identity.target_path is required.';
		} elseif ( '' !== $identity['root'] && $identity['target_path'] !== $identity['root'] && 0 !== strpos( $identity['target_path'], $identity['root'] . '/' ) ) {
			$errors[] = 'generated_identity.target_path must stay inside generated_identity.root.';
		}

		if ( self::is_source_identifier_only_title( $title ) ) {
			$errors[] = 'Generated page title must describe the source topic, not only its issue, pull request, or ticket identifier.';
		}

		if ( empty( $provenance ) ) {
			$errors[] = 'At least one provenance record is required for generated pages.';
		}

		$has_section = false;
		foreach ( $provenance as $record ) {
			$normalized = self::normalize_source_record( $record );
			if ( '' !== $normalized['section'] ) {
				$has_section = true;
			}
		}
		if ( ! $has_section ) {
			$errors[] = 'Generated pages require at least one provenance record with non-empty provenance[].section.';
		}

		if ( '' === $freshness['last_checked_at'] || '' === $freshness['last_updated_from_source_at'] ) {
			$errors[] = 'Generated pages require freshness.last_checked_at and freshness.last_updated_from_source_at.';
		}

		$word_count = self::useful_word_count( $content );
		$minimum    = max( 1, (int) ( $args['minimum_useful_words'] ?? self::DEFAULT_MIN_USEFUL_WORDS ) );
		if ( $word_count < $minimum ) {
			$errors[] = "Generated content is too short to be useful ({$word_count}/{$minimum} words).";
		}

		if ( preg_match( '/\b(TODO|TBD|FIXME|citation needed|unsupported claim|source needed)\b/i', $content ) ) {
			$errors[] = 'Generated content contains unsupported-claim or placeholder markers.';
		}

		if ( false === strpos( $content, 'http://' ) && false === strpos( $content, 'https://' ) ) {
			$warnings[] = 'Generated content does not include a clickable source URL in the article body.';
		}

		return array(
			'success'  => empty( $errors ),
			'errors'   => $errors,
			'warnings' => $warnings,
			'identity' => $identity,
		);
	}

	/**
	 * Detect titles that are only source artifact identifiers.
	 *
	 * Descriptive titles may still include issue, PR, or ticket numbers. This
	 * guard only catches titles with no topic words beyond the source system and
	 * numeric identifier.
	 *
	 * @param string $title Generated article title.
	 * @return bool True when the title is only a source artifact identifier.
	 */
	public static function is_source_identifier_only_title( string $title ): bool {
		$title = trim( wp_strip_all_tags( $title ) );
		if ( '' === $title ) {
			return false;
		}

		$normalized = strtolower( html_entity_decode( $title, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
		$normalized = str_replace( array( '—', '–' ), '-', $normalized );
		$normalized = trim( (string) preg_replace( '/\s+/', ' ', $normalized ) );
		$normalized = trim( $normalized, " \t\n\r\0\x0B.-_:;()[]{}" );

		$patterns = array(
			'/^(?:github\s+)?(?:[a-z0-9_.-]+\/[a-z0-9_.-]+\s+)?(?:issue|pull\s+request|pr)\s*#?\d+$/i',
			'/^(?:trac\s+|core\s+trac\s+)?(?:ticket|issue)\s*#?\d+$/i',
		);

		foreach ( $patterns as $pattern ) {
			if ( preg_match( $pattern, $normalized ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Detect obvious private identifiers that should not auto-publish in generated wiki pages.
	 *
	 * This is a safety backstop for AI-generated internal knowledge. It intentionally
	 * reports categories and counts only, never the matched secret or identifier.
	 *
	 * @param string $content Generated article content.
	 * @return array<int,array{type:string,count:int,message:string}>
	 */
	public static function detect_private_identifiers( string $content ): array {
		$patterns = array(
			'email_address'       => array(
				'pattern' => '/\b[A-Z0-9._%+\-]+@[A-Z0-9.\-]+\.[A-Z]{2,}\b/i',
				'message' => 'Generated content includes email addresses.',
			),
			'credential_or_token' => array(
				'pattern' => '/\b(?:api[_ -]?key|access[_ -]?token|auth[_ -]?token|bearer|client[_ -]?secret|password|secret|token)\b\s*[:=]\s*[`"\']?[A-Za-z0-9_\.\-\/~+=]{8,}/i',
				'message' => 'Generated content includes credential-like values.',
			),
			'account_identifier'  => array(
				'pattern' => '/\b(?:account|customer|user|site)\s*(?:id|ID)\b\s*[:#]?\s*`?[A-Za-z0-9_\-]{4,}`?/i',
				'message' => 'Generated content includes account or customer identifiers.',
			),
			'labeled_username'    => array(
				'pattern' => '/\b(?:customer\s+)?(?:username|login|account)\b\s*[:=]\s*`?[A-Za-z][A-Za-z0-9_.\-]{4,}`?/i',
				'message' => 'Generated content includes labeled customer usernames or logins.',
			),
		);

		$findings = array();
		foreach ( $patterns as $type => $config ) {
			$count = preg_match_all( (string) $config['pattern'], $content );
			if ( false === $count || $count <= 0 ) {
				continue;
			}

			$findings[] = array(
				'type'    => $type,
				'count'   => (int) $count,
				'message' => (string) $config['message'],
			);
		}

		return $findings;
	}

	/**
	 * Normalize generated-page identity fields.
	 *
	 * @param array $identity Raw identity fields.
	 * @return array
	 */
	public static function normalize_generated_identity( array $identity ): array {
		$root        = trim( sanitize_title( (string) ( $identity['root'] ?? '' ) ), '/' );
		$source_id   = self::clean_string( $identity['canonical_source_id'] ?? $identity['source_id'] ?? '' );
		$source_hash = strtolower( self::clean_string( $identity['source_hash'] ?? '' ) );
		$target_slug = sanitize_title( (string) ( $identity['target_slug'] ?? '' ) );
		$target_path = trim( (string) ( $identity['target_path'] ?? '' ), '/' );

		$target_path = implode( '/', array_filter( array_map( 'sanitize_title', explode( '/', $target_path ) ) ) );
		if ( '' === $target_slug && '' !== $target_path ) {
			$parts       = explode( '/', $target_path );
			$target_slug = (string) end( $parts );
		}

		return array(
			'root'                => $root,
			'canonical_source_id' => $source_id,
			'source_hash'         => $source_hash,
			'target_slug'         => $target_slug,
			'target_path'         => $target_path,
			'provenance'          => array_values( array_filter( array_map(
				static fn( $record ) => is_array( $record ) ? self::normalize_source_record( $record ) : null,
				(array) ( $identity['provenance'] ?? array() )
			) ) ),
			'generated_at'        => self::clean_datetime( $identity['generated_at'] ?? gmdate( 'c' ) ),
		);
	}

	/**
	 * Mark freshness metadata for a wiki page.
	 *
	 * @param int   $post_id Wiki post ID.
	 * @param array $metadata Freshness fields.
	 * @return array|WP_Error Normalized freshness metadata or persistence failure.
	 */
	public static function mark_freshness( int $post_id, array $metadata ) {
		$current = self::get_freshness( $post_id );
		$next    = self::normalize_freshness( array_merge( $current, $metadata ) );

		$error = self::write_metadata( $post_id, self::META_FRESHNESS, $next );
		if ( $error instanceof WP_Error ) {
			return $error;
		}

		return $next;
	}

	/**
	 * Persist metadata while distinguishing no-op writes from unknown writes.
	 *
	 * WordPress returns false for both an unchanged value and a failed update.
	 * A read-after-write confirms the former; a mismatch leaves durable state
	 * unknown so callers can avoid replaying the primary upsert.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $key     Metadata key.
	 * @param array  $value   Intended metadata value.
	 * @return WP_Error|null Unknown write error, or null when confirmed.
	 */
	private static function write_metadata( int $post_id, string $key, array $value ) {
		$updated = update_post_meta( $post_id, $key, $value );
		if ( false !== $updated || get_post_meta( $post_id, $key, true ) === $value ) {
			return null;
		}

		return new WP_Error(
			'intelligence_wiki_metadata_write_unknown',
			__( 'Wiki metadata write could not be confirmed.', 'intelligence' ),
			array(
				'mutation_outcome' => array(
					'outcome'    => 'unknown',
					'retry_safe' => false,
					'error_code' => 'intelligence_wiki_metadata_write_unknown',
				),
			)
		);
	}

	/**
	 * Return freshness metadata for a wiki page.
	 *
	 * @param int $post_id Wiki post ID.
	 * @return array Freshness metadata.
	 */
	public static function get_freshness( int $post_id ): array {
		$raw = get_post_meta( $post_id, self::META_FRESHNESS, true );
		if ( ! is_array( $raw ) ) {
			$raw = array();
		}

		return self::normalize_freshness( $raw );
	}

	/**
	 * Return stale wiki page candidates, optionally scoped to a root.
	 *
	 * @param array $args Candidate filters.
	 * @return array<int,array>
	 */
	public static function stale_candidates( array $args = array() ): array {
		$root         = trim( (string) ( $args['root'] ?? '' ), '/' );
		$min_priority = (int) ( $args['min_priority'] ?? 0 );
		$limit        = max( 1, (int) ( $args['limit'] ?? 50 ) );

		$posts = get_posts( array(
			'post_type'      => 'wiki',
			'post_status'    => 'any',
			'posts_per_page' => -1,
			'orderby'        => 'modified',
			'order'          => 'ASC',
		) );

		$candidates = array();
		foreach ( $posts as $post ) {
			$path = class_exists( 'Intelligence_Wiki_Helpers' )
				? Intelligence_Wiki_Helpers::build_path( $post )
				: (string) $post->post_name;

			if ( '' !== $root && 0 !== strpos( $path, $root . '/' ) && $path !== $root ) {
				continue;
			}

			$freshness = self::get_freshness( (int) $post->ID );
			$priority  = (int) $freshness['refresh_priority'];
			$reason    = (string) $freshness['stale_reason'];

			if ( '' === $reason && empty( $freshness['new_source_since_update'] ) && $priority <= 0 ) {
				continue;
			}

			if ( $priority < $min_priority ) {
				continue;
			}

			$candidates[] = array(
				'id'        => (int) $post->ID,
				'title'     => (string) $post->post_title,
				'path'      => $path,
				'freshness' => $freshness,
				'sources'   => self::get_sources( (int) $post->ID ),
			);
		}

		usort( $candidates, static function ( array $a, array $b ): int {
			$ap = (int) ( $a['freshness']['refresh_priority'] ?? 0 );
			$bp = (int) ( $b['freshness']['refresh_priority'] ?? 0 );
			if ( $ap !== $bp ) {
				return $bp <=> $ap;
			}

			return strcmp( (string) ( $a['freshness']['last_checked_at'] ?? '' ), (string) ( $b['freshness']['last_checked_at'] ?? '' ) );
		} );

		return array_slice( $candidates, 0, $limit );
	}

	/**
	 * Normalize a provenance record into the stored shape.
	 *
	 * @param array $record Raw record.
	 * @return array Normalized record.
	 */
	public static function normalize_source_record( array $record ): array {
		$provider  = self::clean_string( $record['provider'] ?? $record['source_provider'] ?? '' );
		$source_id = self::clean_string( $record['source_id'] ?? $record['id'] ?? '' );
		$url       = self::clean_url( $record['url'] ?? $record['source_url'] ?? '' );

		$normalized = array(
			'provider'          => $provider,
			'source_id'         => $source_id,
			'url'               => $url,
			'source_visibility' => class_exists( 'Intelligence_Access_Provenance' )
				? Intelligence_Access_Provenance::normalize_visibility( $record['source_visibility'] ?? $record['visibility'] ?? '' )
				: 'unknown',
			'title'             => self::clean_string( $record['title'] ?? $record['source_title'] ?? '' ),
			'summary'           => self::clean_string( $record['summary'] ?? '' ),
			'quote'             => self::clean_string( $record['quote'] ?? '' ),
			'evidence'          => self::clean_string( $record['evidence'] ?? '' ),
			'evidence_snippet'  => self::clean_string( $record['evidence_snippet'] ?? '' ),
			'section'           => self::clean_string( $record['section'] ?? '' ),
			'fetched_at'        => self::clean_datetime( $record['fetched_at'] ?? '' ),
			'last_verified_at'  => self::clean_datetime( $record['last_verified_at'] ?? '' ),
			'principal'         => class_exists( 'Intelligence_Access_Provenance' )
				? Intelligence_Access_Provenance::normalize_principal( $record['principal'] ?? $record['fetched_by'] ?? array() )
				: array(),
			'confidence'        => self::normalize_confidence( $record['confidence'] ?? null ),
			'status'            => self::clean_string( $record['status'] ?? $record['source_state'] ?? 'active' ),
		);

		// Present only on records for a source file.
		foreach ( array( 'source_hash', 'extraction' ) as $field ) {
			$value = self::clean_string( $record[ $field ] ?? '' );
			if ( '' !== $value ) {
				$normalized[ $field ] = $value;
			}
		}

		return $normalized;
	}

	/**
	 * Normalize freshness metadata into the stored shape.
	 *
	 * @param array $metadata Raw metadata.
	 * @return array Normalized metadata.
	 */
	public static function normalize_freshness( array $metadata ): array {
		return array(
			'last_checked_at'             => self::clean_datetime( $metadata['last_checked_at'] ?? '' ),
			'last_updated_from_source_at' => self::clean_datetime( $metadata['last_updated_from_source_at'] ?? '' ),
			'source_queries'              => self::clean_string_list( $metadata['source_queries'] ?? $metadata['source_query_ids'] ?? array() ),
			'topic_ids'                   => self::clean_string_list( $metadata['topic_ids'] ?? array() ),
			'stale_reason'                => self::clean_string( $metadata['stale_reason'] ?? '' ),
			'refresh_priority'            => max( 0, min( 100, (int) ( $metadata['refresh_priority'] ?? 0 ) ) ),
			'new_source_since_update'     => (bool) ( $metadata['new_source_since_update'] ?? false ),
		);
	}

	/**
	 * Build a stable source key.
	 *
	 * @param array $record Normalized record.
	 */
	private static function source_key( array $record ): string {
		if ( '' !== (string) ( $record['source_id'] ?? '' ) ) {
			return strtolower( implode( '|', array(
				(string) ( $record['provider'] ?? '' ),
				(string) ( $record['source_id'] ?? '' ),
				(string) ( $record['section'] ?? '' ),
			) ) );
		}

		$parts = array(
			(string) ( $record['provider'] ?? '' ),
			(string) ( $record['section'] ?? '' ),
			(string) ( $record['url'] ?? '' ),
			(string) ( $record['title'] ?? '' ),
		);

		return strtolower( implode( '|', $parts ) );
	}

	/**
	 * Normalize freeform text for deterministic similarity checks.
	 *
	 * @param string $text Raw text.
	 */
	private static function normalize_compare_text( string $text ): string {
		$text = strtolower( wp_strip_all_tags( $text ) );
		$text = preg_replace( '/[^a-z0-9]+/', ' ', $text );
		return trim( (string) preg_replace( '/\s+/', ' ', (string) $text ) );
	}

	/**
	 * Calculate a deterministic word-set similarity score.
	 */
	private static function similarity_score( string $a, string $b ): float {
		if ( '' === $a || '' === $b ) {
			return 0.0;
		}

		if ( $a === $b ) {
			return 1.0;
		}

		return Intelligence_Wiki_Semantic_Dedupe_Analyzer::jaccard_score(
			explode( ' ', $a ),
			explode( ' ', $b )
		);
	}

	/**
	 * Count useful prose words after stripping markdown-ish punctuation.
	 */
	private static function useful_word_count( string $content ): int {
		$text = self::normalize_compare_text( $content );
		if ( '' === $text ) {
			return 0;
		}

		return count( array_filter( explode( ' ', $text ), static fn( string $word ): bool => strlen( $word ) > 2 ) );
	}

	/**
	 * Clean a scalar string.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function clean_string( $value ): string {
		return trim( wp_strip_all_tags( (string) $value ) );
	}

	/**
	 * Clean a URL without destroying clickability.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function clean_url( $value ): string {
		$url = trim( (string) $value );
		if ( '' === $url ) {
			return '';
		}

		return esc_url_raw( $url );
	}

	/**
	 * Clean an ISO-ish datetime string.
	 *
	 * @param mixed $value Raw value.
	 */
	private static function clean_datetime( $value ): string {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}

		$timestamp = strtotime( $value );
		if ( false === $timestamp ) {
			return $value;
		}

		return gmdate( 'c', $timestamp );
	}

	/**
	 * Normalize confidence into a 0..1 float.
	 *
	 * @param mixed $value Raw confidence.
	 */
	private static function normalize_confidence( $value ): float {
		if ( null === $value || '' === $value ) {
			return 0.0;
		}

		return max( 0.0, min( 1.0, (float) $value ) );
	}

	/**
	 * Normalize a scalar/list of strings.
	 *
	 * @param mixed $value Raw value.
	 * @return array<int,string>
	 */
	private static function clean_string_list( $value ): array {
		$items = is_array( $value ) ? $value : ( '' === (string) $value ? array() : array( $value ) );
		$out   = array();
		foreach ( $items as $item ) {
			$item = self::clean_string( $item );
			if ( '' !== $item ) {
				$out[] = $item;
			}
		}

		return array_values( array_unique( $out ) );
	}
}
