<?php
/**
 * Wiki content-format integration.
 *
 * Wiki post_content stores **raw markdown**. Period. Every consumer
 * (abilities, the maintain task, the CLI command, anything calling
 * `$post->post_content` directly) reads markdown without conversion.
 * Intelligence only declares the wiki storage policy and calls Data
 * Machine's content-format boundary helpers. Data Machine owns the
 * generic conversion substrate, including its bundled Blocks Engine.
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
 *      still lands as markdown without Intelligence depending on a converter.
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

		// Every wiki write (abilities, pipelines, imports, maintenance
		// tasks, the editor) passes through here after block conversion,
		// so stored markdown never carries tags or attributes outside the
		// post allowlist, whatever capability the writing user holds.
		add_filter( 'wp_insert_post_data', array( __CLASS__, 'sanitize_markdown_on_insert' ), 25, 2 );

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
	 * Enforce the post HTML allowlist on stored wiki markdown.
	 *
	 * Runs after {@see convert_blocks_to_markdown_on_insert()} so it sees
	 * the final markdown. Wiki writes from pipelines, agents, and
	 * importers run as privileged users, so core's unfiltered_html
	 * gate does not filter them; this applies the allowlist to every
	 * wiki write instead. See {@see sanitize_markdown()} for what is
	 * kept intact. Titles are reduced to plain text and excerpts to the
	 * post allowlist on the same pass.
	 *
	 * @param array $data    Sanitized post data destined for wp_posts.
	 * @param array $postarr Original wp_insert_post() array.
	 * @return array
	 */
	public static function sanitize_markdown_on_insert( array $data, array $postarr ): array {
		unset( $postarr );

		if ( ( $data['post_type'] ?? '' ) !== self::POST_TYPE ) {
			return $data;
		}

		// Titles and excerpts are rendered by themes and core blocks
		// without escaping, so they get the same treatment whatever
		// capability the writing user holds. All fields arrive slashed.
		foreach ( array( 'post_title', 'post_excerpt' ) as $field ) {
			$value = (string) ( $data[ $field ] ?? '' );
			if ( '' === $value || ! str_contains( $value, '<' ) ) {
				continue;
			}
			$raw   = wp_unslash( $value );
			$clean = 'post_title' === $field ? self::sanitize_title_text( $raw ) : self::sanitize_excerpt( $raw );
			if ( $clean !== $raw ) {
				$data[ $field ] = wp_slash( $clean );
			}
		}

		$content = (string) ( $data['post_content'] ?? '' );
		if ( '' === $content || ! str_contains( $content, '<' ) ) {
			return $data;
		}

		$raw   = wp_unslash( $content );
		$clean = self::sanitize_markdown( $raw );
		if ( $clean !== $raw ) {
			$data['post_content'] = wp_slash( $clean );
		}
		return $data;
	}

	/**
	 * Restrict a wiki title to plain text.
	 *
	 * @param string $title Raw (unslashed) title.
	 * @return string Title with every tag removed.
	 */
	public static function sanitize_title_text( string $title ): string {
		if ( ! str_contains( $title, '<' ) ) {
			return $title;
		}
		return wp_strip_all_tags( $title );
	}

	/**
	 * Restrict a wiki excerpt to the post HTML allowlist.
	 *
	 * @param string $excerpt Raw (unslashed) excerpt.
	 * @return string
	 */
	public static function sanitize_excerpt( string $excerpt ): string {
		if ( ! str_contains( $excerpt, '<' ) ) {
			return $excerpt;
		}
		return wp_kses_post( $excerpt );
	}

	/**
	 * Apply the post HTML allowlist to raw HTML embedded in markdown.
	 *
	 * Running wp_kses_post() over a whole markdown document is lossy: it
	 * entity-encodes blockquote markers, comparison operators, and code
	 * samples. Instead, only HTML tags in prose are passed through
	 * wp_kses_post() one at a time; everything else is left byte-for-byte:
	 *
	 *   - Fenced code blocks and inline code spans are kept verbatim
	 *     (markdown renders them as escaped text).
	 *   - Autolinks (`<https://…>`, `<name@example.com>`) are kept when
	 *     the scheme is an allowed protocol.
	 *   - A `<` that does not open a tag (`a < b`, `<-`, `<!--`) is kept.
	 *   - A tag opener with no closing `>` becomes `&lt;`.
	 *
	 * Passes repeat until the output is stable, so removing one tag can
	 * never assemble a new one from the surrounding bytes. Render-time
	 * kses in {@see render_wiki_markdown_as_html()} and
	 * {@see render_wiki_rest_response()} remains the authoritative check
	 * for what readers receive.
	 *
	 * @param string $markdown Raw markdown.
	 * @return string Markdown with embedded HTML restricted to the post allowlist.
	 */
	public static function sanitize_markdown( string $markdown ): string {
		if ( ! str_contains( $markdown, '<' ) ) {
			return $markdown;
		}

		$current = $markdown;
		for ( $pass = 0; $pass < 4; $pass++ ) {
			$next = self::sanitize_markdown_pass( $current, false );
			if ( $next === $current ) {
				return $current;
			}
			$current = $next;
		}

		// Still changing after several passes: neutralize every remaining
		// tag opener in prose instead of iterating further.
		return self::sanitize_markdown_pass( $current, true );
	}

	/**
	 * One sanitize pass: split off code regions, filter HTML in prose.
	 *
	 * @param string $markdown Raw markdown.
	 * @param bool   $escape   When true, escape every tag opener instead of filtering it.
	 * @return string
	 */
	private static function sanitize_markdown_pass( string $markdown, bool $escape ): string {
		$output = '';
		$prose  = '';
		$fence  = '';

		foreach ( explode( "\n", $markdown ) as $index => $line ) {
			$line_out = ( $index > 0 ? "\n" : '' ) . $line;

			if ( '' !== $fence ) {
				$output .= $line_out;
				if ( preg_match( '/^ {0,3}(`{3,}|~{3,})[ \t]*\r?$/', $line, $close ) && $close[1][0] === $fence[0] && strlen( $close[1] ) >= strlen( $fence ) ) {
					$fence = '';
				}
				continue;
			}

			if ( preg_match( '/^ {0,3}(`{3,}|~{3,})(.*)$/', $line, $open ) && ( '~' === $open[1][0] || ! str_contains( $open[2], '`' ) ) ) {
				$output .= self::sanitize_prose( $prose, $escape ) . $line_out;
				$prose   = '';
				$fence   = $open[1];
				continue;
			}

			$prose .= $line_out;
		}

		return $output . self::sanitize_prose( $prose, $escape );
	}

	/**
	 * Filter HTML in prose, keeping inline code spans verbatim.
	 *
	 * Code spans are matched per blank-line-separated block, using the
	 * markdown rule that a span closes at the next backtick run of the
	 * same length.
	 *
	 * @param string $prose  Prose markdown (no fenced code).
	 * @param bool   $escape See {@see sanitize_markdown_pass()}.
	 * @return string
	 */
	private static function sanitize_prose( string $prose, bool $escape ): string {
		if ( ! str_contains( $prose, '<' ) ) {
			return $prose;
		}

		$output = '';
		$blocks = preg_split( '/(\n[ \t]*\r?\n)/', $prose, -1, PREG_SPLIT_DELIM_CAPTURE );
		foreach ( (array) $blocks as $block ) {
			$block  = (string) $block;
			$cursor = 0;
			foreach ( self::code_spans( $block ) as $span ) {
				$output .= self::sanitize_html_tags( substr( $block, $cursor, $span[0] - $cursor ), $escape );
				$output .= substr( $block, $span[0], $span[1] - $span[0] );
				$cursor  = $span[1];
			}
			$output .= self::sanitize_html_tags( substr( $block, $cursor ), $escape );
		}

		return $output;
	}

	/**
	 * Locate inline code spans in a block.
	 *
	 * A backtick run opens a span that closes at the next run of exactly
	 * the same length; a run with no partner is literal text. Runs are
	 * indexed once and partners found through per-length queues, so the
	 * scan stays linear in the block length.
	 *
	 * @param string $block Markdown block.
	 * @return array<int,array{0:int,1:int}> Span [start, end) offsets in order.
	 */
	private static function code_spans( string $block ): array {
		if ( ! str_contains( $block, '`' ) ) {
			return array();
		}

		$runs   = array();
		$by_len = array();
		$length = strlen( $block );
		$pos    = strpos( $block, '`' );
		while ( false !== $pos ) {
			$run              = strspn( $block, '`', $pos );
			$by_len[ $run ][] = count( $runs );
			$runs[]           = array( $pos, $run );
			$pos              = $pos + $run < $length ? strpos( $block, '`', $pos + $run ) : false;
		}

		$spans   = array();
		$pointer = array();
		$count   = count( $runs );
		for ( $i = 0; $i < $count; $i++ ) {
			$run = $runs[ $i ][1];
			$ptr = $pointer[ $run ] ?? 0;
			while ( isset( $by_len[ $run ][ $ptr ] ) && $by_len[ $run ][ $ptr ] <= $i ) {
				++$ptr;
			}
			$pointer[ $run ] = $ptr;
			if ( ! isset( $by_len[ $run ][ $ptr ] ) ) {
				continue;
			}
			$close   = $by_len[ $run ][ $ptr ];
			$spans[] = array( $runs[ $i ][0], $runs[ $close ][0] + $run );
			$i       = $close;
		}

		return $spans;
	}

	/**
	 * Pass each HTML tag in a prose fragment through wp_kses_post().
	 *
	 * A tag is `<` followed by an ASCII letter (or `/` and a letter) up to
	 * the next `>`, matching how browsers tokenize start and end tags.
	 *
	 * @param string $text   Prose fragment without code spans.
	 * @param bool   $escape See {@see sanitize_markdown_pass()}.
	 * @return string
	 */
	private static function sanitize_html_tags( string $text, bool $escape ): string {
		if ( ! str_contains( $text, '<' ) ) {
			return $text;
		}

		$output = '';
		$length = strlen( $text );
		$pos    = 0;
		$gt     = -1;
		$lt     = strpos( $text, '<' );
		for ( ; false !== $lt; $lt = $pos < $length ? strpos( $text, '<', $pos ) : false ) {
			$output .= substr( $text, $pos, $lt - $pos );
			$pos     = $lt + 1;

			$name_at = '/' === ( $text[ $lt + 1 ] ?? '' ) ? $lt + 2 : $lt + 1;
			if ( ! ctype_alpha( $text[ $name_at ] ?? '' ) ) {
				$output .= '<';
				continue;
			}

			if ( false !== $gt && $gt < $name_at ) {
				$gt = $name_at < $length ? strpos( $text, '>', $name_at ) : false;
			}
			if ( false === $gt || $escape ) {
				$output .= '&lt;';
				continue;
			}

			$tag = substr( $text, $lt, $gt + 1 - $lt );
			$pos = $gt + 1;
			if ( self::is_allowed_autolink( $tag ) ) {
				$output .= $tag;
				continue;
			}
			$output .= wp_kses_post( $tag );
		}

		return $output . substr( $text, $pos );
	}

	/**
	 * Whether a `<…>` token is a markdown autolink with an allowed scheme.
	 *
	 * @param string $tag Token including the angle brackets.
	 * @return bool
	 */
	private static function is_allowed_autolink( string $tag ): bool {
		if ( preg_match( '/^<[A-Za-z0-9.!#$%&\'*+\/=?^_`{|}~-]+@[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?(?:\.[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?)*>$/', $tag ) ) {
			return true;
		}
		if ( ! preg_match( '/^<([A-Za-z][A-Za-z0-9+.-]{1,31}):[^\s<>"\'`]*>$/', $tag, $match ) ) {
			return false;
		}
		return in_array( strtolower( $match[1] ), wp_allowed_protocols(), true );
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

		// Every return path below runs through wp_kses_post(): stored wiki
		// content is written by pipelines, agents, and importers acting as
		// privileged users, so the post allowlist is enforced at display
		// time rather than trusting the writer's unfiltered_html.

		// Already-valid block markup — let do_blocks() handle it downstream.
		if ( self::contains_serialized_blocks( $content ) ) {
			return wp_kses_post( $content );
		}

		// Already HTML (no markdown indicators) — skip. Mirrors MDI's
		// heuristic: if there are <p> tags AND no markdown patterns,
		// it's HTML.
		if ( str_contains( $content, '<p>' ) && ! preg_match( '/^#{1,6}\s|\*\*|^\-\s|^\d+\.\s|\[.*\]\(.*\)/m', $content ) ) {
			return wp_kses_post( $content );
		}

		if ( ! class_exists( '\DataMachine\Core\Content\ContentFormat' ) ) {
			return wp_kses_post( $content );
		}

		// CommonMark emits <p> tags; disabling wpautop prevents the
		// double-wrap. Removed inside the filter so it only affects
		// posts that actually go through markdown→HTML conversion.
		remove_filter( 'the_content', 'wpautop' );

		$html = \DataMachine\Core\Content\ContentFormat::convert( $content, 'markdown', 'html' );

		return wp_kses_post( $html instanceof WP_Error ? $content : (string) $html );
	}

	/**
	 * REST render: markdown → HTML in the wiki REST response.
	 *
	 * The block editor pulls `content.raw` for the editing surface. We
	 * provide HTML at priority 5 so the Data Machine can materialize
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

		$data = $response->get_data();
		if ( empty( $data['content'] ) ) {
			return $response;
		}

		$can_convert = class_exists( '\DataMachine\Core\Content\ContentFormat' );
		$context     = $request->get_param( 'context' ) ?? 'view';

		if ( 'edit' === $context && ! empty( $data['content']['raw'] ) ) {
			$raw = (string) $data['content']['raw'];
			// Unconverted raw content still passes the stored-content
			// allowlist, so rows written before write-time sanitising are
			// not handed to the editor as-is.
			$data['content']['raw'] = self::sanitize_markdown( $raw );
			if ( $can_convert && ! self::contains_serialized_blocks( $raw ) ) {
				$converted = \DataMachine\Core\Content\ContentFormat::convert( $raw, 'markdown', 'html' );
				if ( ! $converted instanceof WP_Error ) {
					$data['content']['raw'] = wp_kses_post( (string) $converted );
				}
			}
		}

		if ( ! empty( $data['content']['rendered'] ) ) {
			$rendered = (string) $data['content']['rendered'];
			if ( $can_convert && ! str_contains( $rendered, '<p>' ) && preg_match( '/^#{1,6}\s|\*\*/m', $rendered ) ) {
				$converted = \DataMachine\Core\Content\ContentFormat::convert( $rendered, 'markdown', 'html' );
				if ( ! $converted instanceof WP_Error ) {
					$rendered = (string) $converted;
				}
			}
			$data['content']['rendered'] = wp_kses_post( $rendered );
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
