<?php
/**
 * Wiki format-integration smoke test.
 *
 * Pure-PHP smoke that exercises Intelligence's Data Machine content-format
 * boundary without defining a local `bfb_convert()` fake.
 *
 * Run via:
 *   php tests/wiki/format-integration-smoke.php
 *
 * @package Intelligence\Tests\Wiki
 */

declare( strict_types=1 );

namespace DataMachine\Core\Content {
	class ContentFormat {
		/** @var list<array{method:string,content:string,from?:string,to?:string,post_type?:string}> */
		public static array $calls = array();

		public static function convert( string $content, string $from, string $to ) {
			self::$calls[] = array(
				'method'  => 'convert',
				'content' => $content,
				'from'    => $from,
				'to'      => $to,
			);

			if ( 'markdown' === $from && 'html' === $to ) {
				return '<p>' . trim( ltrim( $content, "# \t\n\r\0\x0B" ) ) . '</p>';
			}

			return $content;
		}

		public static function blocksToStored( string $content, string $post_type ) {
			self::$calls[] = array(
				'method'    => 'blocksToStored',
				'content'   => $content,
				'post_type' => $post_type,
			);

			return 'Converted markdown from blocks';
		}
	}
}

namespace {
// phpcs:disable WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Host smoke reads composer metadata outside a WP runtime.
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', '/' );
	}

	$failed = 0;

	/**
	 * @param string $label  Assertion label.
	 * @param bool   $ok     Assertion result.
	 * @param string $detail Failure detail.
	 */
	function fis_assert( string $label, bool $ok, string $detail = '' ): void {
		global $failed;
		if ( $ok ) {
			echo "  [PASS] $label\n";
			return;
		}
		echo "  [FAIL] $label\n";
		if ( '' !== $detail ) {
			echo "         $detail\n";
		}
		$failed++;
	}

	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( $value ): bool {
			return $value instanceof WP_Error;
		}
	}
	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error {}
	}
	if ( ! function_exists( 'wp_unslash' ) ) {
		function wp_unslash( $value ) {
			return is_string( $value ) ? str_replace( "\\'", "'", $value ) : $value;
		}
	}
	if ( ! function_exists( 'wp_slash' ) ) {
		function wp_slash( $value ) {
			return $value;
		}
	}
	if ( ! function_exists( 'wp_kses_post' ) ) {
		function wp_kses_post( $data ) {
			return $data;
		}
	}
	if ( ! function_exists( 'get_post' ) ) {
		function get_post() {
			return $GLOBALS['__current_post'] ?? null;
		}
	}
	if ( ! function_exists( 'remove_filter' ) ) {
		function remove_filter( $hook, $callback ) {
			$GLOBALS['__removed_filters'][] = array( $hook, $callback );
			return true;
		}
	}
	if ( ! function_exists( 'parse_blocks' ) ) {
		function parse_blocks( string $content ): array {
			return str_contains( $content, '<!-- /wp:' )
				? array( array( 'blockName' => 'core/paragraph' ) )
				: array( array( 'blockName' => null ) );
		}
	}
	if ( ! function_exists( 'add_filter' ) ) {
		function add_filter( $hook, $callback, $priority = 10, $accepted_args = 1 ) {
			$GLOBALS['__filters'][] = array( $hook, $callback, $priority, $accepted_args );
			return true;
		}
	}
	if ( ! class_exists( 'WP_REST_Response' ) ) {
		class WP_REST_Response {
			private array $data;
			public function __construct( array $data ) { $this->data = $data; }
			public function get_data(): array { return $this->data; }
			public function set_data( array $data ): void { $this->data = $data; }
		}
	}
	if ( ! class_exists( 'WP_REST_Request' ) ) {
		class WP_REST_Request {
			private string $context;
			public function __construct( string $context ) { $this->context = $context; }
			public function get_param( string $key ) { return 'context' === $key ? $this->context : null; }
		}
	}

	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-format.php';

	echo "=== Intelligence_Wiki_Format smoke test ===\n";

	// ---------------------------------------------------------------------
	echo "\n[1] Data Machine storage policy\n";
	fis_assert(
		'wiki post type declares markdown storage',
		'markdown' === Intelligence_Wiki_Format::post_content_format( 'blocks', 'wiki' )
	);
	fis_assert(
		'non-wiki post types preserve existing format',
		'blocks' === Intelligence_Wiki_Format::post_content_format( 'blocks', 'post' )
	);

	// ---------------------------------------------------------------------
	echo "\n[2] convert_blocks_to_markdown_on_insert\n";
	$data_post = array( 'post_type' => 'post', 'post_content' => '<!-- wp:paragraph --><p>Hi</p><!-- /wp:paragraph -->' );
	$out       = Intelligence_Wiki_Format::convert_blocks_to_markdown_on_insert( $data_post, array() );
	fis_assert( 'non-wiki post_type passes through unchanged', $out === $data_post );

	$data_md = array( 'post_type' => 'wiki', 'post_content' => "# Heading\n\nBody." );
	$out     = Intelligence_Wiki_Format::convert_blocks_to_markdown_on_insert( $data_md, array() );
	fis_assert( 'wiki markdown post_content passes through unchanged', $out === $data_md );

	$data_blocks = array(
		'post_type'    => 'wiki',
		'post_content' => '<!-- wp:paragraph --><p>Body</p><!-- /wp:paragraph -->',
	);
	$out = Intelligence_Wiki_Format::convert_blocks_to_markdown_on_insert( $data_blocks, array() );
	fis_assert( 'block editor save uses Data Machine blocksToStored', 'Converted markdown from blocks' === $out['post_content'] );
	fis_assert(
		'blocksToStored receives wiki post type',
		// @phpstan-ignore-next-line Smoke stub shadows the production class in this file.
		'wiki' === \DataMachine\Core\Content\ContentFormat::$calls[0]['post_type']
	);

	$data_malformed = array(
		'post_type'    => 'wiki',
		'post_content' => "# Literal block sample\n\n```html\n<!-- wp:paragraph --><p>Missing close marker.\n```",
	);
	$out = Intelligence_Wiki_Format::convert_blocks_to_markdown_on_insert( $data_malformed, array() );
	fis_assert( 'malformed block-looking markdown passes through unchanged', $out === $data_malformed );
	fis_assert( 'no local bfb_convert fake exists', ! function_exists( 'bfb_convert' ) );

	// ---------------------------------------------------------------------
	echo "\n[3] render edges use Data Machine conversion\n";
	$GLOBALS['__current_post'] = (object) array(
		'ID'        => 7,
		'post_type' => 'wiki',
	);
	$html = Intelligence_Wiki_Format::render_wiki_markdown_as_html( "# Rendered\n" );
	fis_assert( 'frontend markdown renders to HTML', '<p>Rendered</p>' === $html, 'got: ' . $html );

	$response = new WP_REST_Response( array(
		'content' => array(
			'raw'      => "# Editor\n",
			'rendered' => "**Rendered**\n",
		),
	) );
	$request = new WP_REST_Request( 'edit' );
	$response = Intelligence_Wiki_Format::render_wiki_rest_response( $response, (object) array(), $request );
	$data = $response->get_data();
	fis_assert( 'REST edit raw content is converted for editor consumption', '<p>Editor</p>' === $data['content']['raw'] );
	fis_assert( 'REST rendered markdown is converted to HTML', '<p>**Rendered**</p>' === $data['content']['rendered'] );

	// ---------------------------------------------------------------------
	echo "\n[4] composer dependency boundary\n";
	$composer = json_decode( (string) file_get_contents( dirname( __DIR__, 2 ) . '/composer.json' ), true );
	fis_assert( 'composer.json decoded', is_array( $composer ) );
	$requires = $composer['require'] ?? array();
	fis_assert( 'Intelligence no longer requires block-format-bridge', ! array_key_exists( 'chubes4/block-format-bridge', $requires ) );
	$repositories = $composer['repositories'] ?? array();
	$repo_urls = array_map(
		static fn( array $repo ): string => (string) ( $repo['url'] ?? '' ),
		array_filter( $repositories, 'is_array' )
	);
	fis_assert( 'BFB VCS repository removed', ! in_array( 'https://github.com/chubes4/block-format-bridge.git', $repo_urls, true ) );
	fis_assert( 'h2bc VCS repository removed', ! in_array( 'https://github.com/chubes4/html-to-blocks-converter.git', $repo_urls, true ) );

	if ( 0 === $failed ) {
		echo "\n=== format-integration-smoke: ALL PASS ===\n";
		exit( 0 );
	}
	echo "\n=== format-integration-smoke: $failed failure(s) ===\n";
	exit( 1 );
}
