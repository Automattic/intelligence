<?php
/**
 * Wiki Wikilink Renderer — turns `[[slug]]` into `<a>` at display time.
 *
 * Display-time only: `post_content` stays clean, so markdown round-trips
 * (Intelligence wiki ability read path, MDI file mirroring, etc.) stay
 * lossless. The cost is rerunning the replacement on every render; it's
 * a cheap regex pass over already-rendered HTML.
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
	 * Regex matching either a protected HTML region OR a wikilink.
	 *
	 * Group 1 captures the protected region (`<a>` / `<code>` / `<pre>` with
	 * any nested HTML). Group 3 captures the full wikilink literal. Groups
	 * 4/5 capture the slug + optional display text when group 3 matched.
	 *
	 * Using a unified alternation in one pass guarantees we never replace
	 * a wikilink inside a protected region — the protected match consumes
	 * the bracket sequence before the wikilink alternative gets a chance
	 * to fire.
	 */
	const COMBINED_REGEX = '#(<(a|code|pre)\b[^>]*>[\s\S]*?</\2>)|(\[\[([^\]\|]+?)(?:\|([^\]]+?))?\]\])#';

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

		$replaced = preg_replace_callback(
			self::COMBINED_REGEX,
			array( __CLASS__, 'replace_match' ),
			$content
		);

		return null === $replaced ? $content : $replaced;
	}

	/**
	 * `preg_replace_callback` handler for the combined regex.
	 *
	 * Returns the protected region unchanged, or the rendered wikilink
	 * anchor (resolved) / span (unresolved) / original literal (empty slug).
	 *
	 * @param string[] $match_value Regex match groups from {@see COMBINED_REGEX}.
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
