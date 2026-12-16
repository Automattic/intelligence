<?php
/**
 * Wiki Wikilink Renderer — turns `[[slug]]` into `<a>` at display time.
 *
 * Display-time only: `post_content` stays clean, so markdown round-trips
 * (Intelligence wiki ability read path, MDI file mirroring, etc.) stay
 * lossless. The cost is rerunning the replacement on every render; it's
 * a cheap single-pass scan over already-rendered HTML.
 *
 * Scope is deliberately narrow: **rendering** wikilinks to clickable
 * anchors for frontend readers. Graph/backlinks/adjacency queries live
 * in Data Machine's `InternalLinkingAbilities`; Intelligence registers a
 * `wikilink` edge type there via {@see Intelligence_Wiki_Linkgraph}, so
 * render and graph share a single slug → post ID code path.
 *
 * Skips the following regions so we don't mangle existing markup or
 * create nested anchors:
 *   - `<a>…</a>` (already a link; don't wrap again)
 *   - `<code>…</code>` (literal syntax sample)
 *   - `<pre>…</pre>` (preformatted, e.g. rendered fenced code blocks)
 *
 * Unresolved wikilinks render as a broken-link span so authors can see
 * where references point to missing articles. Rendering as plain text
 * `[[slug]]` on the frontend would hide authoring errors.
 *
 * Filter priority 20 runs after `do_blocks` (priority 9) and `wpautop`
 * (priority 10) so we operate on the final HTML.
 *
 * @package Intelligence\Wiki
 * @since next
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Wiki_Wikilink_Render {

	/**
	 * Regex describing the protected-region / wikilink grammar.
	 *
	 * Group 1 captures the protected region (`<a>` / `<code>` / `<pre>` with
	 * any nested HTML). Group 3 captures the full wikilink literal. Groups
	 * 4/5 capture the slug + optional display text when group 3 matched.
	 *
	 * Kept as the reference definition of the grammar for backwards
	 * compatibility. Matching is done by {@see match_all()}, a single-pass
	 * scanner that produces the same groups in linear time; the lazy scans
	 * in this pattern restart from every candidate offset when a terminator
	 * is missing.
	 *
	 * @deprecated next Use {@see match_all()} instead.
	 */
	const COMBINED_REGEX = '#(<(a|code|pre)\b[^>]*>[\s\S]*?</\2>)|(\[\[([^\]\|]+?)(?:\|([^\]]+?))?\]\])#';

	/**
	 * Tag names whose regions are copied through without wikilink parsing,
	 * keyed by their first byte for a constant-time pre-check.
	 */
	private const PROTECTED_TAGS = array(
		'a' => 'a',
		'c' => 'code',
		'p' => 'pre',
	);

	/**
	 * Bytes PCRE treats as `\w` without the `u` modifier.
	 */
	private const WORD_CHARS = 'abcdefghijklmnopqrstuvwxyzABCDEFGHIJKLMNOPQRSTUVWXYZ0123456789_';

	/**
	 * Register hooks.
	 *
	 * @since next
	 */
	public static function register(): void {
		add_filter( 'the_content', array( __CLASS__, 'render' ), 20 );
	}

	/**
	 * Replace `[[slug]]` in the current wiki post's rendered content.
	 *
	 * Gated by post_type === 'wiki' so we don't accidentally mutate
	 * non-wiki content that happens to contain bracket pairs (e.g.
	 * citations in a blog post).
	 *
	 * @param string $content Rendered post content HTML.
	 * @return string Content with wikilinks linkified.
	 * @since next
	 */
	public static function render( string $content ): string {
		if ( '' === $content ) {
			return $content;
		}

		$post = get_post();
		if ( ! $post instanceof WP_Post || 'wiki' !== $post->post_type ) {
			return $content;
		}

		// Fast exit: nothing to do if no wikilink syntax appears.
		if ( false === strpos( $content, '[[' ) ) {
			return $content;
		}

		$output = '';
		$cursor = 0;
		foreach ( self::scan( $content ) as $token ) {
			$output .= substr( $content, $cursor, $token['offset'] - $cursor );
			$output .= self::replace_match( $token['groups'] );
			$cursor  = $token['offset'] + strlen( $token['groups'][0] );
		}

		return $output . substr( $content, $cursor );
	}

	/**
	 * Find every protected region and wikilink in `$content`.
	 *
	 * Returns match groups shaped like `preg_match_all( COMBINED_REGEX,
	 * $content, $m, PREG_SET_ORDER )`: protected regions populate groups
	 * 0-2, wikilinks populate groups 0 and 3-5 (group 5 only when display
	 * text is present).
	 *
	 * @param string $content Content to scan.
	 * @return array<int,array<int,string>> Match groups in document order.
	 */
	public static function match_all( string $content ): array {
		return array_column( self::scan( $content ), 'groups' );
	}

	/**
	 * Single forward pass over `$content` matching the
	 * {@see COMBINED_REGEX} grammar.
	 *
	 * Every terminator lookup (`>`, `</tag>`, `]`, `|`) is cached and only
	 * recomputed once the cursor moves past the cached position, so each
	 * byte is searched a bounded number of times. Once no terminator
	 * exists past the cursor, the remaining candidates of that kind are
	 * skipped outright.
	 *
	 * @param string $content Content to scan.
	 * @return array<int,array{offset:int,groups:array<int,string>}> Tokens in document order.
	 */
	private static function scan( string $content ): array {
		$tokens = array();
		$length = strlen( $content );
		$pos    = 0;

		// Cached "next occurrence at or after" positions; false = none left.
		$next_lt      = -1;
		$next_link    = -1;
		$next_gt      = -1;
		$next_bracket = -1;
		$next_pipe    = -1;
		$next_close   = array();

		while ( $pos < $length ) {
			$lt   = self::next_pos( $content, '<', $pos, $next_lt );
			$link = self::next_pos( $content, '[[', $pos, $next_link );
			if ( false === $lt && false === $link ) {
				break;
			}

			if ( false !== $lt && ( false === $link || $lt < $link ) ) {
				$candidate = $lt;
				$region    = isset( self::PROTECTED_TAGS[ $content[ $candidate + 1 ] ?? '' ] )
					? self::match_protected_region( $content, $candidate, $next_gt, $next_close )
					: null;
				if ( null !== $region ) {
					$tokens[] = array(
						'offset' => $candidate,
						'groups' => $region,
					);
					$pos      = $candidate + strlen( $region[0] );
				} else {
					$pos = $candidate + 1;
				}
				continue;
			}

			$candidate = (int) $link;
			$slug_from = $candidate + 2;
			$bracket   = self::next_pos( $content, ']', $slug_from, $next_bracket );
			if ( false === $bracket ) {
				// No `]` remains, so no later `[[` can close either.
				$next_link = false;
				$pos       = $candidate + 1;
				continue;
			}
			$pipe     = self::next_pos( $content, '|', $slug_from, $next_pipe );
			$slug_end = ( false !== $pipe && $pipe < $bracket ) ? $pipe : $bracket;
			$wikilink = null;

			if ( $slug_end > $slug_from ) {
				$slug = substr( $content, $slug_from, $slug_end - $slug_from );
				if ( $slug_end === $pipe ) {
					// Display text runs to the next `]`, which must open `]]`.
					if ( $bracket > $pipe + 1 && ']' === ( $content[ $bracket + 1 ] ?? '' ) ) {
						$full     = substr( $content, $candidate, $bracket + 2 - $candidate );
						$wikilink = array( $full, '', '', $full, $slug, substr( $content, $pipe + 1, $bracket - $pipe - 1 ) );
					}
				} elseif ( ']' === ( $content[ $bracket + 1 ] ?? '' ) ) {
					$full     = substr( $content, $candidate, $bracket + 2 - $candidate );
					$wikilink = array( $full, '', '', $full, $slug );
				}
			}

			if ( null !== $wikilink ) {
				$tokens[] = array(
					'offset' => $candidate,
					'groups' => $wikilink,
				);
				$pos      = $candidate + strlen( $wikilink[0] );
			} else {
				$pos = $candidate + 1;
			}
		}

		return $tokens;
	}

	/**
	 * Match a protected `<a>` / `<code>` / `<pre>` region starting at `$at`.
	 *
	 * Mirrors `<(a|code|pre)\b[^>]*>[\s\S]*?</\2>`: case-sensitive tag
	 * name followed by a word boundary, the opening tag up to its first
	 * `>`, then everything up to the first matching closing tag.
	 *
	 * @param string    $content    Content being scanned.
	 * @param int       $at         Offset of the `<`.
	 * @param int|false $next_gt    Cache for the next `>`.
	 * @param array     $next_close Per-tag caches for the next closing tag.
	 * @return array<int,string>|null Match groups, or null when no region starts here.
	 */
	private static function match_protected_region( string $content, int $at, &$next_gt, array &$next_close ): ?array {
		$tag      = self::PROTECTED_TAGS[ $content[ $at + 1 ] ];
		$name_len = strlen( $tag );
		if ( substr( $content, $at + 1, $name_len ) !== $tag ) {
			return null;
		}

		// `\b` after the name: the next byte must not be a word character.
		$after = $content[ $at + 1 + $name_len ] ?? '';
		if ( '' !== $after && 1 === strspn( $after, self::WORD_CHARS ) ) {
			return null;
		}

		$gt = self::next_pos( $content, '>', $at + 1 + $name_len, $next_gt );
		if ( false === $gt ) {
			return null;
		}

		if ( ! isset( $next_close[ $tag ] ) ) {
			$next_close[ $tag ] = -1;
		}
		$closing_tag = '</' . $tag . '>';
		$close       = self::next_pos( $content, $closing_tag, $gt + 1, $next_close[ $tag ] );
		if ( false === $close ) {
			return null;
		}

		$region = substr( $content, $at, $close + strlen( $closing_tag ) - $at );
		return array( $region, $region, $tag );
	}

	/**
	 * Cached forward `strpos()`.
	 *
	 * Callers always search with a non-decreasing `$from` per needle, so a
	 * cached position at or past `$from` is still the next occurrence, and
	 * a cached `false` means none remain. Each needle therefore walks the
	 * content at most once per scan.
	 *
	 * @param string    $content Haystack.
	 * @param string    $needle  Needle.
	 * @param int       $from    Search start offset.
	 * @param int|false $cache   Cached position (-1 = unset, false = none left).
	 * @return int|false Offset of the next occurrence, or false.
	 */
	private static function next_pos( string $content, string $needle, int $from, &$cache ) {
		if ( false === $cache || $cache >= $from ) {
			return $cache;
		}
		$cache = $from > strlen( $content ) ? false : strpos( $content, $needle, $from );
		return $cache;
	}

	/**
	 * Replacement handler for tokens produced by {@see scan()}.
	 *
	 * Returns the protected region unchanged, or the rendered wikilink
	 * anchor (resolved) / span (unresolved) / original literal (empty slug).
	 *
	 * @param string[] $match_value Match groups from {@see match_all()}.
	 * @return string Replacement HTML.
	 */
	private static function replace_match( array $match_value ): string {
		// Protected region? Return untouched.
		if ( isset( $match_value[1] ) && '' !== $match_value[1] ) {
			return $match_value[1];
		}

		$slug_raw = $match_value[4] ?? '';
		$display  = isset( $match_value[5] ) ? trim( $match_value[5] ) : '';

		if ( '' === trim( $slug_raw ) ) {
			return $match_value[0];
		}

		$slug      = self::normalize_slug( $slug_raw );
		$target_id = self::resolve_slug( $slug );

		// Targets the reader may not read render exactly like missing ones.
		if ( null === $target_id || ! Intelligence_Wiki_Public_Read_Policy::can_read_wiki_result( $target_id ) ) {
			$label = '' !== $display ? $display : $slug_raw;
			/* translators: %s: unresolved wikilink slug */
			$title_attr = sprintf( __( 'No wiki article for [[%s]]', 'intelligence' ), $slug_raw );
			return sprintf(
				'<span class="wiki-wikilink wiki-wikilink--broken" title="%s">%s</span>',
				esc_attr( $title_attr ),
				esc_html( $label )
			);
		}

		$target_post = get_post( $target_id );
		if ( ! $target_post instanceof WP_Post ) {
			return $match_value[0];
		}

		$label = '' !== $display ? $display : $target_post->post_title;
		return sprintf(
			'<a class="wiki-wikilink" href="%s">%s</a>',
			esc_url( (string) get_permalink( $target_post ) ),
			esc_html( $label )
		);
	}

	// ------------------------------------------------------------------
	// Slug normalization + resolution
	// ------------------------------------------------------------------
	//
	// These helpers are public statics because
	// {@see Intelligence_Wiki_Linkgraph::resolve_edge()} reuses them as
	// the wikilink resolver registered with DM's link graph. Keeping the
	// resolution logic in one place means the backlinks panel, the audit
	// tool, and the rendered anchor all resolve a slug the same way.

	/**
	 * Normalize a raw wikilink target into a canonical slug / path.
	 *
	 * - Trims whitespace and leading / trailing slashes.
	 * - Lowercases (WP path lookups are case-insensitive anyway).
	 * - Collapses internal whitespace runs to single dashes so prose-style
	 *   targets like `[[Jane Doe]]` resolve to `jane-doe`.
	 *
	 * @param string $raw Raw link target from `[[…]]`.
	 * @return string Normalized slug or path.
	 */
	public static function normalize_slug( string $raw ): string {
		$slug = trim( $raw );
		$slug = trim( $slug, '/' );
		$slug = preg_replace( '/\s+/', '-', $slug );
		return strtolower( (string) $slug );
	}

	/**
	 * Resolve a wikilink slug to a wiki post ID.
	 *
	 * Two-layer lookup:
	 *   1. Hierarchical path (`get_page_by_path`) — handles
	 *      `projects/intelligence/strategy`.
	 *   2. Bare slug via `WP_Query` `name=` — handles leaf slugs and falls
	 *      back to the leaf when a path lookup misses.
	 *
	 * Prose-style resolution (e.g. `[[Jane Doe]]`) is handled up in
	 * {@see normalize_slug()} which turns whitespace into dashes — so the
	 * bare-slug pass resolves `jane-doe` naturally.
	 *
	 * @param string $slug Normalized slug or path (see {@see normalize_slug()}).
	 * @return int|null Post ID, or null if unresolved.
	 */
	public static function resolve_slug( string $slug ): ?int {
		if ( '' === $slug ) {
			return null;
		}

		// 1. Hierarchical path.
		if ( str_contains( $slug, '/' ) ) {
			$post = get_page_by_path( $slug, OBJECT, 'wiki' );
			if ( $post instanceof WP_Post ) {
				return (int) $post->ID;
			}
		}

		// 2. Bare slug match — even for paths, try the leaf as a fallback.
		$leaf = str_contains( $slug, '/' )
			? substr( $slug, strrpos( $slug, '/' ) + 1 )
			: $slug;

		$posts = get_posts(
			array(
				'post_type'      => 'wiki',
				'name'           => $leaf,
				'post_status'    => array( 'publish', 'private' ),
				'posts_per_page' => 1,
				'no_found_rows'  => true,
			)
		);

		return empty( $posts ) ? null : (int) $posts[0]->ID;
	}
}
