<?php
/**
 * Smoke: wiki content is restricted to the post HTML allowlist on write and
 * on render, while ordinary markdown stays intact.
 *
 * Covers:
 *   - `render_wiki_markdown_as_html()` on every return path (serialized
 *     blocks, already-HTML, converted markdown, converter unavailable);
 *   - `render_wiki_rest_response()` `content.rendered` (and converted
 *     `content.raw` in edit context);
 *   - `sanitize_markdown_on_insert()` / `sanitize_markdown()` on stored
 *     markdown, including code samples, autolinks, and wikilinks that must
 *     survive byte-for-byte;
 *   - wiki titles reduced to plain text and excerpts to the allowlist on
 *     the same write filter.
 *
 * `wp_kses_post()` is a small allowlist double here; the production code
 * calls the core function.
 *
 *   php tests/wiki/content-allowlist-smoke.php
 *
 * @package Intelligence\Tests\Wiki
 */

declare( strict_types=1 );

namespace DataMachine\Core\Content {
	if ( ! getenv( 'INTELLIGENCE_SMOKE_NO_CONVERTER' ) ) {
		/**
		 * Minimal markdown converter double: headings, links, fenced code,
		 * paragraphs; raw HTML passes through like CommonMark.
		 */
		class ContentFormat {
			public static function convert( string $content, string $from, string $to ) {
				if ( 'markdown' !== $from || 'html' !== $to ) {
					return $content;
				}
				$html = '';
				$code = null;
				foreach ( explode( "\n", $content ) as $line ) {
					if ( str_starts_with( $line, '```' ) ) {
						if ( null === $code ) {
							$code = '';
						} else {
							$html .= '<pre><code>' . htmlspecialchars( $code, ENT_QUOTES ) . '</code></pre>';
							$code  = null;
						}
						continue;
					}
					if ( null !== $code ) {
						$code .= $line . "\n";
						continue;
					}
					if ( '' === trim( $line ) ) {
						continue;
					}
					$line = preg_replace( '/`([^`]+)`/', '<code>$1</code>', $line );
					$line = preg_replace( '/\[([^\]]+)\]\(([^)]+)\)/', '<a href="$2">$1</a>', (string) $line );
					if ( preg_match( '/^(#{1,6})\s+(.*)$/', (string) $line, $m ) ) {
						$level = strlen( $m[1] );
						$html .= "<h{$level}>{$m[2]}</h{$level}>";
						continue;
					}
					$html .= '<p>' . $line . '</p>';
				}
				return $html;
			}
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', '/' );
	}

	$GLOBALS['__cas_failures'] = 0;

	/**
	 * @param string $label  Assertion label.
	 * @param bool   $ok     Assertion result.
	 * @param string $detail Failure detail.
	 */
	function cas_assert( string $label, bool $ok, string $detail = '' ): void {
		if ( $ok ) {
			echo "  [PASS] {$label}\n";
			return;
		}
		echo "  [FAIL] {$label}\n";
		if ( '' !== $detail ) {
			echo '         ' . $detail . "\n";
		}
		++$GLOBALS['__cas_failures'];
	}

	class WP_Error {}

	class WP_REST_Response {
		private array $data;
		public function __construct( array $data ) {
			$this->data = $data;
		}
		public function get_data(): array {
			return $this->data;
		}
		public function set_data( array $data ): void {
			$this->data = $data;
		}
	}

	class WP_REST_Request {
		private string $context;
		public function __construct( string $context ) {
			$this->context = $context;
		}
		public function get_param( string $key ) {
			return 'context' === $key ? $this->context : null;
		}
	}

	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}
	function wp_unslash( $value ) {
		return is_string( $value ) ? stripslashes( $value ) : $value;
	}
	function wp_slash( $value ) {
		return is_string( $value ) ? addslashes( $value ) : $value;
	}
	function get_post() {
		return $GLOBALS['__cas_post'] ?? null;
	}
	function remove_filter( ...$args ): bool {
		unset( $args );
		return true;
	}
	function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ): bool {
		$GLOBALS['__cas_filters'][] = array( $hook, $callback, $priority, $accepted_args );
		return true;
	}
	function wp_strip_all_tags( $text ): string {
		return trim( strip_tags( (string) $text ) );
	}
	function parse_blocks( string $content ): array {
		return str_contains( $content, '<!-- /wp:' )
			? array( array( 'blockName' => 'core/paragraph' ) )
			: array( array( 'blockName' => null ) );
	}
	function wp_allowed_protocols(): array {
		return array( 'http', 'https', 'mailto', 'ftp' );
	}

	/**
	 * Allowlist double for wp_kses_post(): drops elements and attributes
	 * outside a small post allowlist and strips `javascript:` URLs.
	 */
	function wp_kses_post( $data ): string {
		return (string) preg_replace_callback(
			'/<(\/?)([a-zA-Z][a-zA-Z0-9-]*)([^>]*)>/',
			static function ( array $m ): string {
				$allowed = array( 'p', 'a', 'img', 'h1', 'h2', 'h3', 'pre', 'code', 'ul', 'ol', 'li', 'blockquote', 'strong', 'em', 'details', 'summary', 'kbd', 'sup', 'span', 'br', 'hr', 'table', 'tr', 'td', 'th' );
				$name    = strtolower( $m[2] );
				if ( ! in_array( $name, $allowed, true ) ) {
					return '';
				}
				if ( '' !== $m[1] ) {
					return "</{$name}>";
				}
				preg_match_all( '/([a-zA-Z_:][-a-zA-Z0-9_:.]*)\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/', $m[3], $attrs, PREG_SET_ORDER );
				$out = '';
				foreach ( $attrs as $attr ) {
					$attr_name = strtolower( $attr[1] );
					if ( ! in_array( $attr_name, array( 'href', 'src', 'class', 'id', 'title', 'alt' ), true ) ) {
						continue;
					}
					$value = (string) preg_replace( '/^\s*javascript:/i', '', trim( $attr[2], '"\'' ) );
					$out  .= ' ' . $attr_name . '="' . $value . '"';
				}
				$slash = preg_match( '/\/\s*$/', $m[3] ) ? ' /' : '';
				return "<{$name}{$out}{$slash}>";
			},
			(string) $data
		);
	}

	/**
	 * Whether `$html` still carries active markup.
	 */
	function cas_is_active( string $html ): bool {
		return (bool) preg_match( '/<script|onerror|onload|onclick|javascript:/i', $html );
	}

	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-format.php';

	$GLOBALS['__cas_post'] = (object) array(
		'ID'        => 9,
		'post_type' => 'wiki',
	);

	$active_markdown = "Notes\n\n<img src=x onerror=alert(document.domain)>\n\n<script>alert(1)</script>\n\n[link](javascript:alert(1))";

	// -----------------------------------------------------------------
	// Child mode: Data Machine converter unavailable.
	// -----------------------------------------------------------------
	if ( getenv( 'INTELLIGENCE_SMOKE_NO_CONVERTER' ) ) {
		echo "\n[child] converter unavailable\n";
		$html = Intelligence_Wiki_Format::render_wiki_markdown_as_html( "<p>Hi</p>\n\n# H\n\n<img src=x onerror=alert(1)><script>alert(1)</script>" );
		cas_assert( 'frontend fallback path removes active markup', ! cas_is_active( $html ), $html );
		$response = Intelligence_Wiki_Format::render_wiki_rest_response(
			new WP_REST_Response( array( 'content' => array( 'rendered' => '<p>x</p><img src=x onerror=alert(1)>' ) ) ),
			(object) array(),
			new WP_REST_Request( 'view' )
		);
		$rendered = $response->get_data()['content']['rendered'];
		cas_assert( 'REST content.rendered is restricted without a converter', '<p>x</p><img src="x">' === $rendered, $rendered );
		exit( 0 === $GLOBALS['__cas_failures'] ? 0 : 1 );
	}

	echo "=== content-allowlist-smoke ===\n";

	// -----------------------------------------------------------------
	echo "\n[1] write hook is registered after block conversion\n";
	Intelligence_Wiki_Format::register();
	$GLOBALS['__cas_filters'] = $GLOBALS['__cas_filters'] ?? array();
	$hooked = array_filter(
		$GLOBALS['__cas_filters'],
		static fn( array $f ): bool => 'wp_insert_post_data' === $f[0] && array( 'Intelligence_Wiki_Format', 'sanitize_markdown_on_insert' ) === $f[1]
	);
	cas_assert( 'sanitize_markdown_on_insert hooked on wp_insert_post_data after p20', 1 === count( $hooked ) && reset( $hooked )[2] > 20 );

	// -----------------------------------------------------------------
	echo "\n[2] frontend render restricts every return path\n";
	$converted = Intelligence_Wiki_Format::render_wiki_markdown_as_html( $active_markdown );
	cas_assert( 'converted markdown: <img onerror>, <script>, javascript: removed', ! cas_is_active( $converted ), $converted );
	cas_assert( 'converted markdown keeps the image and link text', str_contains( $converted, '<img src="x">' ) && str_contains( $converted, '>link</a>' ), $converted );

	$html_path = Intelligence_Wiki_Format::render_wiki_markdown_as_html( '<p>Plain</p><img src=x onerror=alert(1)><a href="javascript:alert(1)">x</a><script>alert(1)</script>' );
	cas_assert( 'already-HTML path removes active markup', ! cas_is_active( $html_path ), $html_path );

	$blocks_path = Intelligence_Wiki_Format::render_wiki_markdown_as_html( '<!-- wp:paragraph --><p>B<img src=x onerror=alert(1)></p><!-- /wp:paragraph -->' );
	cas_assert( 'serialized-blocks path removes active markup', ! cas_is_active( $blocks_path ), $blocks_path );

	$child = proc_open(
		array( PHP_BINARY, __FILE__ ),
		array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
		$pipes,
		null,
		array_merge( getenv(), array( 'INTELLIGENCE_SMOKE_NO_CONVERTER' => '1' ) )
	);
	$child_out = stream_get_contents( $pipes[1] ) . stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$child_status = proc_close( $child );
	echo $child_out;
	cas_assert( 'converter-unavailable paths restrict output', 0 === $child_status );

	$normal = "# Heading\n\nSee [docs](https://example.com/docs) and [[wiki link|Label]].\n\n```php\n<?php echo '<b>';\n```\n\nUse `code` here.";
	$expect = \DataMachine\Core\Content\ContentFormat::convert( $normal, 'markdown', 'html' );
	$actual = Intelligence_Wiki_Format::render_wiki_markdown_as_html( $normal );
	cas_assert( 'normal markdown (headings, links, code, wikilinks) renders unchanged', $expect === $actual, $actual );

	$GLOBALS['__cas_post'] = (object) array( 'ID' => 3, 'post_type' => 'post' );
	cas_assert( 'non-wiki content passes through untouched', '<script>x</script>' === Intelligence_Wiki_Format::render_wiki_markdown_as_html( '<script>x</script>' ) );
	$GLOBALS['__cas_post'] = (object) array( 'ID' => 9, 'post_type' => 'wiki' );

	// -----------------------------------------------------------------
	echo "\n[3] REST content.rendered is restricted\n";
	$response = Intelligence_Wiki_Format::render_wiki_rest_response(
		new WP_REST_Response(
			array(
				'content' => array(
					'raw'      => $active_markdown,
					'rendered' => "**Bold**\n\n<img src=x onerror=alert(1)>\n\n[link](javascript:alert(1))",
				),
			)
		),
		(object) array(),
		new WP_REST_Request( 'edit' )
	);
	$data = $response->get_data();
	cas_assert( 'markdown content.rendered converted and restricted', ! cas_is_active( $data['content']['rendered'] ), $data['content']['rendered'] );
	cas_assert( 'converted content.raw (edit) restricted', ! cas_is_active( $data['content']['raw'] ), $data['content']['raw'] );

	$response = Intelligence_Wiki_Format::render_wiki_rest_response(
		new WP_REST_Response( array( 'content' => array( 'rendered' => '<p>Done</p><script>alert(1)</script><a href="javascript:alert(1)" onclick="x()">x</a>' ) ) ),
		(object) array(),
		new WP_REST_Request( 'view' )
	);
	$rendered = $response->get_data()['content']['rendered'];
	cas_assert( 'already-rendered HTML content.rendered restricted', '<p>Done</p>alert(1)<a href="alert(1)">x</a>' === $rendered, $rendered );

	$clean_html = '<h2 id="a">H</h2><p><a class="wiki-wikilink" href="https://example.test/wiki/x/">X</a></p><pre><code>&lt;b&gt;</code></pre>';
	$response   = Intelligence_Wiki_Format::render_wiki_rest_response(
		new WP_REST_Response( array( 'content' => array( 'rendered' => $clean_html ) ) ),
		(object) array(),
		new WP_REST_Request( 'view' )
	);
	cas_assert( 'allowed content.rendered unchanged', $clean_html === $response->get_data()['content']['rendered'] );

	// -----------------------------------------------------------------
	echo "\n[4] stored markdown is restricted on write\n";
	if ( ! method_exists( 'Intelligence_Wiki_Format', 'sanitize_markdown' ) ) {
		cas_assert( 'write-side markdown sanitizer exists', false );
		echo "\n=== content-allowlist-smoke: {$GLOBALS['__cas_failures']} failure(s) ===\n";
		exit( 1 );
	}
	$data_in = array(
		'post_type'    => 'wiki',
		'post_content' => wp_slash( $active_markdown ),
	);
	$data_out = Intelligence_Wiki_Format::sanitize_markdown_on_insert( $data_in, array() );
	$stored   = wp_unslash( $data_out['post_content'] );
	cas_assert( 'wiki write drops <img onerror> and <script>', ! preg_match( '/<script|onerror/i', $stored ), $stored );
	cas_assert( 'wiki write keeps prose and allowed tags', str_contains( $stored, "Notes\n\n<img src=\"x\">" ), $stored );

	$post_in = array(
		'post_type'    => 'post',
		'post_content' => '<script>x</script>',
	);
	cas_assert( 'non-wiki writes untouched', Intelligence_Wiki_Format::sanitize_markdown_on_insert( $post_in, array() ) === $post_in );

	$titled = Intelligence_Wiki_Format::sanitize_markdown_on_insert(
		array(
			'post_type'    => 'wiki',
			'post_title'   => wp_slash( 'Release notes <img src=x onerror=alert(1)>' ),
			'post_excerpt' => wp_slash( 'Summary <script>alert(1)</script><strong>bold</strong>' ),
			'post_content' => 'Body.',
		),
		array()
	);
	cas_assert( 'wiki write reduces title to plain text', 'Release notes' === wp_unslash( $titled['post_title'] ), (string) $titled['post_title'] );
	cas_assert( 'wiki write restricts excerpt to allowed markup', ! cas_is_active( wp_unslash( $titled['post_excerpt'] ) ) && str_contains( $titled['post_excerpt'], '<strong>bold</strong>' ), (string) $titled['post_excerpt'] );
	cas_assert( 'wiki write keeps content without tags as-is', 'Body.' === $titled['post_content'] );

	$plain_title = array(
		'post_type'    => 'wiki',
		'post_title'   => wp_slash( "O'Brien: a < b" ),
		'post_excerpt' => '',
		'post_content' => '',
	);
	cas_assert( 'plain wiki title untouched', Intelligence_Wiki_Format::sanitize_markdown_on_insert( $plain_title, array() ) === $plain_title );

	$other_title = array(
		'post_type'  => 'post',
		'post_title' => '<b>Other</b>',
	);
	cas_assert( 'non-wiki title untouched', Intelligence_Wiki_Format::sanitize_markdown_on_insert( $other_title, array() ) === $other_title );

	$legit = implode(
		"\n",
		array(
			'# Title',
			'',
			'> quote: a < b && c > d, x<-y, <!-- note -->',
			'',
			'```html',
			'<script>alert(1)</script>',
			'<img src=x onerror=alert(1)>',
			'```',
			'',
			'~~~',
			'<iframe src="x"></iframe>',
			'~~~',
			'',
			'Inline `<script>` and ``<b onclick="x">`` samples, <https://example.com/a?b=1> and <me@example.com>.',
			'',
			'| key | value |',
			'|-----|-------|',
			'| <kbd>Ctrl</kbd> | 2<sup>10</sup> |',
			'',
			'<details><summary>More</summary>Body <a href="https://example.com/">link</a></details>',
			'',
			'See [[projects/strategy|Strategy]] and [docs](https://example.com/docs).',
		)
	);
	cas_assert( 'legitimate markdown stored byte-for-byte', $legit === Intelligence_Wiki_Format::sanitize_markdown( $legit ), Intelligence_Wiki_Format::sanitize_markdown( $legit ) );

	$cases = array(
		'tag assembled from fragments' => array( '<<script>img src=x onerror=alert(1)>', '<img src="x">' ),
		'unterminated tag opener'      => array( 'text <img src=x onerror=alert(1)', 'text &lt;img src=x onerror=alert(1)' ),
		'disallowed autolink scheme'   => array( '<javascript:alert(1)>', '' ),
		'uppercase and unknown tags'   => array( '<SCRIPT>a</SCRIPT><x onmouseover=alert(1)>t</x>', 'at' ),
		'unclosed fence info backtick' => array( "```a`b\n<script>x</script>", "```a`b\nx" ),
	);
	foreach ( $cases as $label => $case ) {
		$out = Intelligence_Wiki_Format::sanitize_markdown( $case[0] );
		cas_assert( "write: {$label}", $case[1] === $out, 'got ' . var_export( $out, true ) );
		cas_assert( "write: {$label} is stable", Intelligence_Wiki_Format::sanitize_markdown( $out ) === $out );
	}

	// -----------------------------------------------------------------
	echo "\n[5] write sanitizer stays fast on large inputs\n";
	$runs = '';
	for ( $i = 1; strlen( $runs ) < 300000; $i++ ) {
		$runs .= str_repeat( '`', $i % 700 + 1 ) . 'x ';
	}
	$large = array(
		'tag openers without >'      => str_repeat( '<a b ', 100000 ),
		'many short tags'            => str_repeat( '<b>x</b>', 30000 ),
		'unmatched backtick runs'    => $runs . '<b>',
		'unterminated inline code'   => str_repeat( '`<x ', 100000 ),
		'unclosed fence'             => "```\n" . str_repeat( "<script>\n", 50000 ),
	);
	foreach ( $large as $label => $input ) {
		$start   = microtime( true );
		Intelligence_Wiki_Format::sanitize_markdown( $input );
		$elapsed = microtime( true ) - $start;
		cas_assert( sprintf( '%s in %.3fs', $label, $elapsed ), $elapsed < 2.0 );
	}

	if ( 0 === $GLOBALS['__cas_failures'] ) {
		echo "\n=== content-allowlist-smoke: ALL PASS ===\n";
		exit( 0 );
	}
	echo "\n=== content-allowlist-smoke: {$GLOBALS['__cas_failures']} failure(s) ===\n";
	exit( 1 );
}
