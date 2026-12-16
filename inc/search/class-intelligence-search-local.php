<?php
/**
 * Local source searchers: wiki and memory.
 *
 * These sources live inside WordPress / on disk and don't go through MCP.
 * Each returns results in the same unified shape the remote dispatcher
 * produces, so the orchestrator doesn't need to know the difference.
 *
 * @package Intelligence\Search
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Local search providers.
 *
 * @since 1.0.0
 */
class Intelligence_Search_Local {

	/**
	 * Max snippet length for local matches.
	 */
	private const SNIPPET_CHARS = 280;

	/**
	 * Search the wiki post type.
	 *
	 * Uses WP_Query with WordPress's built-in keyword search. Relevance
	 * is provided by WP — we stamp 0.7 as a baseline since local hits are
	 * generally higher-signal than noisy remote results.
	 *
	 * @since 1.0.0
	 *
	 * @param string $query  Search query.
	 * @param int    $limit  Max results.
	 * @param array  $window Resolved time window { after, before } (optional).
	 *                       When active, adds a date_query on post_modified.
	 * @return array[] Normalized results.
	 */
	public static function wiki( string $query, int $limit = 20, array $window = array() ): array {
		if ( class_exists( 'Intelligence_Wiki_Public_Read_Policy' ) && ! Intelligence_Wiki_Public_Read_Policy::can_read_public_wiki_data() ) {
			return array();
		}

		// Privileged principals search across their own private articles too;
		// public callers stay clamped to published content.
		$post_status = class_exists( 'Intelligence_Wiki_Public_Read_Policy' )
			&& Intelligence_Wiki_Public_Read_Policy::can_read_non_public_statuses()
			? 'any'
			: 'publish';

		return self::search_post_type( 'wiki', 'Wiki', $query, $limit, $window, array( 'post_status' => $post_status ) );
	}

	/**
	 * Search agent memory files.
	 *
	 * Delegates to Data Machine's `datamachine/search-agent-memory` ability
	 * which already knows how to locate the agent's memory files and perform
	 * case-insensitive substring matching with section context. Results are
	 * mapped into the unified shape.
	 *
	 * If Data Machine is not available (ability not registered), returns an
	 * empty array — memory search is an optional source.
	 *
	 * @since 1.0.0
	 *
	 * @param string $query      Search query.
	 * @param int    $limit      Max results.
	 * @param string $agent_slug Agent slug. Unused directly; passed for future filter overrides.
	 * @return array[] Normalized results.
	 */
	public static function memory( string $query, int $limit = 20, string $agent_slug = '' ): array {
		$query = trim( $query );
		if ( '' === $query ) {
			return array();
		}

		// Memory search is an optional source — silently degrade when DM's
		// search-agent-memory ability isn't registered (e.g. DM absent, or
		// a stripped-down managed host without the memory subsystem).
		if ( ! Intelligence_Runtime_Capabilities::has_data_machine()
			|| ! Intelligence_Ability_Invoker::is_available( 'datamachine/search-agent-memory' ) ) {
			return array();
		}

		// Search MEMORY.md by default; this is the primary high-churn file.
		// Future: expand to iterate across all *.md files once the DM ability
		// supports a 'file=*' or file-list mode.
		$files_to_search = apply_filters( 'intelligence_search_memory_files', array( 'MEMORY.md' ), $agent_slug );

		// Group matches by (file, section). The underlying ability emits
		// one match per matching *line*, so a section with N hits would
		// previously surface N near-identical results. Collapse to one
		// result per section; if a file has no sections, fall back to
		// per-line results so line-level hits are still distinguishable.
		$sections = array();

		foreach ( (array) $files_to_search as $file ) {
			$call = Intelligence_Ability_Invoker::invoke(
				'datamachine/search-agent-memory',
				array(
					'query' => $query,
					'file'  => (string) $file,
				)
			);

			if ( ! $call['ok'] || empty( $call['result']['matches'] ) ) {
				continue;
			}

			$out = $call['result'];

			foreach ( $out['matches'] as $match ) {
				if ( ! is_array( $match ) ) {
					continue;
				}

				$section = (string) ( $match['section'] ?? '' );
				$line    = (int) ( $match['line'] ?? 0 );
				$content = (string) ( $match['content'] ?? '' );
				$context = (string) ( $match['context'] ?? '' );

				// Unique key: file + section if we have a section, else
				// file + line so line-level hits stay separate.
				$group_key = '' !== $section
					? sprintf( '%s|%s', $file, $section )
					: sprintf( '%s|L%d', $file, $line );

				if ( ! isset( $sections[ $group_key ] ) ) {
					$sections[ $group_key ] = array(
						'file'        => $file,
						'section'     => $section,
						'first_line'  => $line,
						'match_count' => 0,
						'snippet'     => '' !== $context ? $context : $content,
						'content'     => $content,
					);
				}

				++$sections[ $group_key ]['match_count'];

				// Prefer the first non-empty context as the snippet; content
				// lines are shorter and often just the heading text itself.
				if ( '' === $sections[ $group_key ]['snippet'] && '' !== $context ) {
					$sections[ $group_key ]['snippet'] = $context;
				}
			}
		}

		$results = array();
		foreach ( $sections as $group_key => $group ) {
			$file    = (string) $group['file'];
			$section = (string) $group['section'];
			$line    = (int) $group['first_line'];
			$count   = (int) $group['match_count'];

			$title = '' !== $section
				? sprintf( '%s — %s', $file, $section )
				: sprintf( '%s:%d', $file, $line );

			if ( $count > 1 ) {
				$title .= sprintf( ' (%d matches)', $count );
			}

			$results[] = Intelligence_Search_Result::build(
				array(
					'source_type'  => 'memory',
					'source_label' => 'Memory',
					'id'           => 'memory-' . md5( $group_key ),
					'title'        => $title,
					'snippet'      => (string) $group['snippet'],
					'permalink'    => '', // Memory files have no URL permalink.
					'timestamp'    => '', // No reliable per-line timestamp from the ability.
					'score'        => 0.8, // Memory hits are high-signal.
					'meta'         => array(
						'file'        => $file,
						'section'     => $section,
						'line'        => $line,
						'match_count' => $count,
						'content'     => (string) $group['content'],
					),
				)
			);

			if ( count( $results ) >= $limit ) {
				break;
			}
		}

		return $results;
	}

	/**
	 * Run a WP_Query against a post type and normalize hits.
	 *
	 * @param string $post_type    Post type slug.
	 * @param string $source_label Display label.
	 * @param string $query        Search query.
	 * @param int    $limit        Max results.
	 * @param array  $window       Time window for date_query push-down.
	 * @param array  $opts         Optional overrides: `source_type` (defaults
	 *                             to $post_type), `tax_query` (merged into
	 *                             WP_Query args). Lets callers share one CPT
	 *                             across multiple semantic sources.
	 * @return array[] Normalized results.
	 */
	private static function search_post_type( string $post_type, string $source_label, string $query, int $limit, array $window = array(), array $opts = array() ): array {
		$query = trim( $query );
		if ( '' === $query ) {
			return array();
		}

		if ( ! post_type_exists( $post_type ) ) {
			return array();
		}

		$source_type = isset( $opts['source_type'] ) && '' !== (string) $opts['source_type']
			? (string) $opts['source_type']
			: $post_type;

		// Default to published only so no source leaks private content. Callers
		// that have already resolved a privilege-aware status (e.g. wiki search
		// for an authenticated principal) may override via $opts['post_status'].
		$post_status = isset( $opts['post_status'] ) && '' !== (string) $opts['post_status']
			? $opts['post_status']
			: 'publish';

		$args = array(
			'post_type'      => $post_type,
			's'              => $query,
			'posts_per_page' => max( 1, $limit ),
			'post_status'    => $post_status,
			'no_found_rows'  => true,
			'orderby'        => 'relevance',
			'order'          => 'DESC',
		);

		if ( ! empty( $opts['tax_query'] ) && is_array( $opts['tax_query'] ) ) {
			$args['tax_query'] = $opts['tax_query'];
		}

		$date_query = self::build_date_query( $window );
		if ( ! empty( $date_query ) ) {
			$args['date_query'] = $date_query;
		}

		$q = new WP_Query( $args );

		if ( empty( $q->posts ) ) {
			return array();
		}

		$results = array();

		foreach ( $q->posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			if ( 'wiki' === $post_type && class_exists( 'Intelligence_Wiki_Public_Read_Policy' ) && ! Intelligence_Wiki_Public_Read_Policy::can_read_wiki_result( (int) $post->ID, (string) $post->post_status, $post ) ) {
				continue;
			}

			$content = (string) $post->post_content;
			$snippet = self::snippet_from_content( $content, $query );
			$sources = 'wiki' === $post_type && class_exists( 'Intelligence_Wiki_Provenance' )
				? Intelligence_Wiki_Provenance::get_sources( (int) $post->ID )
				: array();

			$results[] = Intelligence_Search_Result::build(
				array(
					'source_type'  => $source_type,
					'source_label' => $source_label,
					'id'           => $source_type . '-' . $post->ID,
					'title'        => (string) $post->post_title,
					'snippet'      => $snippet,
					'permalink'    => (string) get_permalink( $post->ID ),
					'timestamp'    => (string) $post->post_modified_gmt,
					'score'        => 0.7,
					'access'       => array(
						'principal'  => class_exists( 'Intelligence_Access_Provenance' ) ? Intelligence_Access_Provenance::current_principal() : array(),
						'provenance' => $sources,
					),
					'meta'         => array(
						'slug'    => (string) $post->post_name,
						'post_id' => (int) $post->ID,
						'author'  => (int) $post->post_author,
					),
				)
			);
		}

		return $results;
	}

	/**
	 * Build a WP_Query date_query clause from a resolved window.
	 *
	 * Filters by `post_modified_gmt` (matches the `timestamp` field we emit),
	 * inclusive on both ends. Returns [] when window is inactive.
	 *
	 * @param array $window Resolved window.
	 * @return array date_query clause or [].
	 */
	private static function build_date_query( array $window ): array {
		if ( empty( $window['after'] ) && empty( $window['before'] ) ) {
			return array();
		}

		$clause = array(
			'column'    => 'post_modified_gmt',
			'inclusive' => true,
		);

		if ( ! empty( $window['after'] ) ) {
			$clause['after'] = $window['after'];
		}
		if ( ! empty( $window['before'] ) ) {
			$clause['before'] = $window['before'];
		}

		return array( $clause );
	}

	/**
	 * Extract a snippet from content, centered on the first query match if possible.
	 *
	 * @param string $content Full content (HTML or plain).
	 * @param string $query   Search query.
	 * @return string
	 */
	private static function snippet_from_content( string $content, string $query ): string {
		$plain = wp_strip_all_tags( $content );
		$plain = preg_replace( '/\s+/u', ' ', $plain );
		$plain = trim( (string) $plain );

		if ( '' === $plain ) {
			return '';
		}

		$needle = mb_strtolower( trim( $query ) );
		$hay    = mb_strtolower( $plain );
		$pos    = $needle ? mb_strpos( $hay, $needle ) : false;

		if ( false === $pos ) {
			return mb_substr( $plain, 0, self::SNIPPET_CHARS );
		}

		$context_before = 60;
		$start          = max( 0, $pos - $context_before );
		$snippet        = mb_substr( $plain, $start, self::SNIPPET_CHARS );

		if ( $start > 0 ) {
			$snippet = '…' . $snippet;
		}

		return $snippet;
	}
}
