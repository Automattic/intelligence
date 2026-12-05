<?php
/**
 * Wiki content-format integration.
 *
 * Wiki post_content stores **raw markdown**. Period. Every consumer
 * (abilities, the maintain task, the CLI command, anything calling
 * `$post->post_content` directly) reads markdown without conversion.
 * Intelligence only declares the wiki storage policy and calls Data
 * Machine's content-format boundary helpers. Data Machine owns the
 * generic conversion substrate, including its bundled BFB copy.
 *
 * Two write paths reach `wp_posts` for the wiki CPT:
 *
 *   1. Agents call `wp_update_post()` / `wp_insert_post()` with
 *      markdown in `post_content`. The wiki storage policy below
 *      declares markdown as the canonical stored format.
 *
 *   2. The block editor saves blocks. `convert_blocks_to_markdown_on_insert`
 *      runs at p20 and routes block-markup wiki writes through Data
 *      Machine's `ContentFormat::blocksToStored()` helper, so storage
 *      still lands as markdown without Intelligence depending on BFB.
 *
 * Render direction (the_content + REST):
 *   - On MDI-managed sites, MDI's `the_content` (p1) and REST prepare
 *     (p5) filters already convert markdown→HTML for any markdown
 *     post type (wiki included), so the wiki path is covered.
 *   - On vanilla WordPress (no MDI), Intelligence registers its own
 *     wiki-scoped versions of those filters at the same priorities —
 *     they share MDI's "looks like markdown" heuristics so they
 *     short-circuit if the content has already been converted (or
 *     was always HTML / blocks). Hooking them unconditionally keeps
 *     Intelligence portable without conditioning on MDI.
 *
 * @package Intelligence
 * @since   0.13.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Wiki content-format policy and render/save boundary hooks.
 *
 * @since 1.0.0
 */
class Intelligence_Wiki_Format {

	/**
	 * Wiki post type slug.
	 *
	 * @var string
	 */
	private const POST_TYPE = 'wiki';

	/**
	 * Register hooks.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_filter( 'datamachine_post_content_format', array( __CLASS__, 'post_content_format' ), 10, 2 );

		// Editor save path: route block-markup writes through
		// Data Machine's content-format substrate so post_content is
		// always markdown regardless of input shape.
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'convert_blocks_to_markdown_on_insert' ), 20, 2 );

		// Render edges: wiki-scoped markdown→HTML for vanilla WP. On
		// MDI-managed sites these are no-ops because MDI's identical
		// (post-type-agnostic) filters fire first and produce HTML;
		// our heuristic skips already-HTML content.
		add_filter( 'the_content', array( __CLASS__, 'render_wiki_markdown_as_html' ), 1 );
		add_filter( 'rest_prepare_' . self::POST_TYPE, array( __CLASS__, 'render_wiki_rest_response' ), 5, 3 );
	}

	/**
	 * Declare wiki post_content storage as markdown for Data Machine.
	 *
	 * @param string $format    Existing format slug.
	 * @param string $post_type Post type slug.
	 * @return string Format slug.
	 */
	public static function post_content_format( string $format, string $post_type ): string {
		return self::POST_TYPE === $post_type ? 'markdown' : $format;
	}

	/**
	 * Convert block-markup wiki inserts back to markdown before storage.
	 *
	 * The block editor saves serialized block markup. Without this
	 * hook, `wp_posts.post_content` for wiki articles would hold a
	 * mix of agent-written markdown and editor-written blocks; every
	 * ability that reads `post_content` would have to branch on shape.
	 * Forcing storage to a single shape (markdown) keeps the read
	 * side simple and stable.
	 *
	 * Skips when:
	 *   - The post type isn't `wiki`.
	 *   - Content is empty or doesn't contain block markup.
	 *   - Data Machine's content-format helper is not loaded.
	 *
	 * @param array $data    Sanitized post data destined for wp_posts.
	 * @param array $postarr Original wp_insert_post() array.
	 * @return array
	 */
	public static function convert_blocks_to_markdown_on_insert( array $data, array $postarr ): array {
		unset( $postarr );

		if ( ( $data['post_type'] ?? '' ) !== self::POST_TYPE ) {
			return $data;
		}
		$content = (string) ( $data['post_content'] ?? '' );
		if ( '' === $content || ! self::contains_serialized_blocks( $content ) ) {
			return $data;
		}
		if ( ! class_exists( '\DataMachine\Core\Content\ContentFormat' ) ) {
			return $data;
		}
		$blocks_to_stored = array( '\DataMachine\Core\Content\ContentFormat', 'blocksToStored' );
		// @phpstan-ignore function.alreadyNarrowedType (Older Data Machine versions may not expose this method.)
		if ( ! is_callable( $blocks_to_stored ) ) {
			return $data;
		}
		/** @var callable(string,string):mixed $blocks_to_stored */

		// post_content arrives slashed; ContentFormat expects raw text.
		$raw_blocks = wp_unslash( $content );
		$markdown   = call_user_func( $blocks_to_stored, $raw_blocks, self::POST_TYPE );

		if ( is_wp_error( $markdown ) ) {
			return $data;
		}

		if ( '' === $markdown ) {
			return $data;
		}

		$data['post_content'] = wp_slash( $markdown );
		return $data;
	}

	/**
	 * Frontend render: markdown → HTML for wiki posts.
	 *
	 * Wiki-scoped. Mirrors MDI's post-type-agnostic `the_content`
	 * filter but only fires for wiki content, so on MDI-managed
	 * sites this is a redundant no-op (MDI ran first and produced
	 * HTML; the heuristic below skips already-HTML content). On
	 * vanilla WP installs without MDI, this is the only filter
	 * that converts wiki markdown to HTML for the frontend.
	 *
	 * @param string $content Post content.
	 * @return string
	 */
	public static function render_wiki_markdown_as_html( string $content ): string {
		if ( '' === trim( $content ) ) {
			return $content;
		}

		// Only operate on wiki posts. `in_the_loop()` is unreliable for
		// REST + AJAX rendering, so probe the queried post type via
		// get_post() against the current post ID.
		$post = get_post();
		if ( ! is_object( $post ) || self::POST_TYPE !== (string) $post->post_type ) {
			return $content;
		}

		// Already-valid block markup — let do_blocks() handle it downstream.
		if ( self::contains_serialized_blocks( $content ) ) {
			return $content;
		}

		// Already HTML (no markdown indicators) — skip. Mirrors MDI's
		// heuristic: if there are <p> tags AND no markdown patterns,
		// it's HTML.
		if ( str_contains( $content, '<p>' ) && ! preg_match( '/^#{1,6}\s|\*\*|^\-\s|^\d+\.\s|\[.*\]\(.*\)/m', $content ) ) {
			return $content;
		}

		if ( ! class_exists( '\DataMachine\Core\Content\ContentFormat' ) ) {
			return $content;
		}

		// CommonMark emits <p> tags; disabling wpautop prevents the
		// double-wrap. Removed inside the filter so it only affects
		// posts that actually go through markdown→HTML conversion.
		remove_filter( 'the_content', 'wpautop' );

		$html = \DataMachine\Core\Content\ContentFormat::convert( $content, 'markdown', 'html' );

		return $html instanceof WP_Error ? $content : (string) $html;
	}

	/**
	 * REST render: markdown → HTML in the wiki REST response.
	 *
	 * The block editor pulls `content.raw` for the editing surface. We
	 * provide HTML at priority 5 so the DM/BFB substrate can materialize
	 * blocks for the editor. On MDI-managed sites MDI's
	 * post-type-agnostic version of this filter has already run and
	 * the markdown indicators below won't match — this becomes a
	 * no-op.
	 *
	 * @param WP_REST_Response $response REST response.
	 * @param WP_Post          $post     Post being prepared.
	 * @param WP_REST_Request  $request  Original request.
	 * @return WP_REST_Response
	 */
	public static function render_wiki_rest_response( $response, $post, $request ) {
		unset( $post );

		if ( ! class_exists( '\DataMachine\Core\Content\ContentFormat' ) ) {
			return $response;
		}
		$data = $response->get_data();
		if ( empty( $data['content'] ) ) {
			return $response;
		}

		$context = $request->get_param( 'context' ) ?? 'view';

		if ( 'edit' === $context && ! empty( $data['content']['raw'] ) ) {
			$raw = (string) $data['content']['raw'];
			if ( ! self::contains_serialized_blocks( $raw ) ) {
				$converted = \DataMachine\Core\Content\ContentFormat::convert( $raw, 'markdown', 'html' );
				if ( ! $converted instanceof WP_Error ) {
					$data['content']['raw'] = (string) $converted;
				}
			}
		}

		if ( ! empty( $data['content']['rendered'] ) ) {
			$rendered = (string) $data['content']['rendered'];
			if ( ! str_contains( $rendered, '<p>' ) && preg_match( '/^#{1,6}\s|\*\*/m', $rendered ) ) {
				$converted = \DataMachine\Core\Content\ContentFormat::convert( $rendered, 'markdown', 'html' );
				if ( ! $converted instanceof WP_Error ) {
					$data['content']['rendered'] = (string) $converted;
				}
			}
		}

		$response->set_data( $data );
		return $response;
	}

	/**
	 * Determine whether content contains parseable serialized block markup.
	 *
	 * AI-authored markdown can mention or fence malformed `<!-- wp:` text.
	 * Those samples must stay literal markdown instead of short-circuiting
	 * the render/storage boundary as if they were real Gutenberg blocks.
	 *
	 * @param string $content Candidate post content.
	 * @return bool True when at least one parsed block has a blockName.
	 */
	private static function contains_serialized_blocks( string $content ): bool {
		if ( ! str_contains( $content, '<!-- wp:' ) ) {
			return false;
		}

		foreach ( parse_blocks( $content ) as $block ) {
			if ( ! empty( $block['blockName'] ) ) {
				return true;
			}
		}

		return false;
	}
}
