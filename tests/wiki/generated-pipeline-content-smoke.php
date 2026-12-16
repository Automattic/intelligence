<?php
/**
 * Generated wiki pipeline content path smoke test.
 *
 * Exercises the production-shaped wiki generator path without booting WP:
 * wiki_upsert handler mount → intelligence/wiki-upsert → DM upsert-post
 * store → intelligence/wiki-read → wiki markdown render edge.
 *
 *   php tests/wiki/generated-pipeline-content-smoke.php
 *
 * @package Intelligence\Tests\Wiki
 */

namespace DataMachine\Core\Steps {
if ( ! trait_exists( 'HandlerRegistrationTrait' ) ) {
	trait HandlerRegistrationTrait {
		protected static function registerHandler( ...$args ) {}
	}
}
}

namespace DataMachine\Core\Steps\Upsert\Handlers {
if ( ! class_exists( 'UpsertHandler' ) ) {
	abstract class UpsertHandler {
		public function __construct() {}

		protected function errorResponse( string $message, array $data = array() ): array {
			return array( 'success' => false, 'error' => $message ) + $data;
		}
	}
}
}

namespace DataMachine\Core\WordPress {
class ResolvePostByPath {
	public static function resolve( string $identifier, string $post_type ) {
		unset( $post_type );

		if ( ctype_digit( $identifier ) ) {
			return isset( $GLOBALS['__gwp_posts'][ (int) $identifier ] ) ? (int) $identifier : new \WP_Error( 'not_found', 'Post not found.' );
		}

		$parent = 0;
		foreach ( array_filter( explode( '/', trim( $identifier, '/' ) ) ) as $slug ) {
			$found = \gwp_find_child( $slug, $parent );
			if ( 0 === $found ) {
				return new \WP_Error( 'not_found', 'Post not found.' );
			}
			$parent = $found;
		}

		return $parent > 0 ? $parent : new \WP_Error( 'invalid_path', 'Path is empty.' );
	}

	public static function resolve_or_create_stub( string $slug, string $post_type, int $parent_id, string $meta_key, array $args = array() ) {
		unset( $post_type, $meta_key );

		$found = \gwp_find_child( $slug, $parent_id );
		if ( 0 !== $found ) {
			return $found;
		}

		$title = (string) ( $args['post_title'] ?? ucwords( str_replace( '-', ' ', $slug ) ) );
		return \gwp_insert_post( $title, $slug, $parent_id, '' );
	}
}
}

namespace DataMachine\Core\Content {
class ContentFormat {
	public static array $calls = array();

	public static function convert( string $content, string $from, string $to ) {
		self::$calls[] = compact( 'content', 'from', 'to' );

		if ( 'markdown' !== $from || 'html' !== $to ) {
			return $content;
		}

		$html      = '';
		$in_list   = false;
		$in_code   = false;
		$code_html = '';

		foreach ( preg_split( '/\R/', $content ) as $line ) {
			if ( str_starts_with( $line, '```' ) ) {
				if ( $in_code ) {
					$html     .= '<pre><code>' . $code_html . '</code></pre>';
					$code_html = '';
					$in_code   = false;
				} else {
					$in_code = true;
				}
				continue;
			}

			if ( $in_code ) {
				$code_html .= htmlspecialchars( $line, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) . "\n";
				continue;
			}

			if ( preg_match( '/^-\s+(.+)/', $line, $m ) ) {
				if ( ! $in_list ) {
					$html   .= '<ul>';
					$in_list = true;
				}
				$html .= '<li>' . self::inline( $m[1] ) . '</li>';
				continue;
			}

			if ( $in_list ) {
				$html   .= '</ul>';
				$in_list = false;
			}

			if ( preg_match( '/^(#{1,6})\s+(.+)/', $line, $m ) ) {
				$level = strlen( $m[1] );
				$html .= '<h' . $level . '>' . self::inline( $m[2] ) . '</h' . $level . '>';
			} elseif ( preg_match( '/^>\s?(.+)/', $line, $m ) ) {
				$html .= '<blockquote><p>' . self::inline( $m[1] ) . '</p></blockquote>';
			} elseif ( '' !== trim( $line ) ) {
				$html .= '<p>' . self::inline( trim( $line ) ) . '</p>';
			}
		}

		if ( $in_list ) {
			$html .= '</ul>';
		}

		return $html;
	}

	private static function inline( string $text ): string {
		$text = htmlspecialchars( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' );
		$text = preg_replace( '/\[([^\]]+)\]\(([^\)]+)\)/', '<a href="$2">$1</a>', $text );
		$text = preg_replace( '/\*\*([^\*]+)\*\*/', '<strong>$1</strong>', $text );
		return (string) $text;
	}
}
}

namespace {
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

$GLOBALS['__gwp_posts']      = array();
$GLOBALS['__gwp_meta']       = array();
$GLOBALS['__gwp_next_id']    = 1000;
$GLOBALS['__gwp_upserts']    = array();
$GLOBALS['__gwp_current_id'] = 0;
$GLOBALS['__gwp_failures']   = 0;
$GLOBALS['__gwp_options']    = array();

class WP_Error {
	private string $code;
	private string $message;
	public function __construct( string $code = '', string $message = '' ) { $this->code = $code; $this->message = $message; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_code(): string { return $this->code; }
}

class WP_Post {
	public int $ID = 0;
	public string $post_type = 'wiki';
	public string $post_title = '';
	public string $post_name = '';
	public string $post_status = 'publish';
	public int $post_parent = 0;
	public string $post_content = '';
	public string $post_modified = '2026-04-28 00:00:00';
}

class WP_Ability {
	private $callback;
	public function __construct( callable $callback ) { $this->callback = $callback; }
	public function execute( array $input ) { return ( $this->callback )( $input ); }
}

function gwp_assert( bool $ok, string $message, string $detail = '' ): void {
	if ( $ok ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	if ( '' !== $detail ) {
		echo "         {$detail}\n";
	}
	$GLOBALS['__gwp_failures']++;
}

function gwp_find_child( string $slug, int $parent_id ): int {
	foreach ( $GLOBALS['__gwp_posts'] as $post ) {
		if ( 'wiki' === $post->post_type && $slug === $post->post_name && $parent_id === $post->post_parent ) {
			return $post->ID;
		}
	}
	return 0;
}

function gwp_insert_post( string $title, string $slug, int $parent_id, string $content ): int {
	$post               = new WP_Post();
	$post->ID           = $GLOBALS['__gwp_next_id']++;
	$post->post_title   = $title;
	$post->post_name    = $slug;
	$post->post_parent  = $parent_id;
	$post->post_content = $content;

	$GLOBALS['__gwp_posts'][ $post->ID ] = $post;
	return $post->ID;
}

function gwp_upsert_post( array $input ): array {
	$GLOBALS['__gwp_upserts'][] = $input;
	$parent_id = (int) ( $input['parent_id'] ?? 0 );
	$slug      = (string) ( $input['slug'] ?? sanitize_title( (string) $input['title'] ) );
	$post_id   = (int) ( $input['post_id'] ?? 0 );

	if ( 0 === $post_id ) {
		$post_id = gwp_find_child( $slug, $parent_id );
	}

	$action = 'created';
	if ( 0 === $post_id ) {
		$post_id = gwp_insert_post( (string) $input['title'], $slug, $parent_id, (string) $input['content'] );
	} else {
		$action = 'updated';
		$GLOBALS['__gwp_posts'][ $post_id ]->post_content = (string) $input['content'];
		if ( isset( $input['slug'] ) ) {
			$GLOBALS['__gwp_posts'][ $post_id ]->post_name = (string) $input['slug'];
		}
		if ( isset( $input['parent_id'] ) ) {
			$GLOBALS['__gwp_posts'][ $post_id ]->post_parent = (int) $input['parent_id'];
		}
	}

	return array( 'success' => true, 'action' => $action, 'post_id' => $post_id );
}

function wp_get_ability( string $name ) {
	if ( 'intelligence/wiki-upsert' === $name ) {
		return new WP_Ability( array( 'Intelligence_Wiki_Upsert_Ability', 'execute' ) );
	}
	if ( 'datamachine/upsert-post' === $name ) {
		return new WP_Ability( 'gwp_upsert_post' );
	}
	return null;
}

function get_post( $id = null ) {
	if ( null === $id ) {
		$id = $GLOBALS['__gwp_current_id'];
	}
	return $GLOBALS['__gwp_posts'][ (int) $id ] ?? null;
}

function get_posts( $args ) {
	$has_parent_filter = array_key_exists( 'post_parent', $args );
	$parent            = (int) ( $args['post_parent'] ?? -1 );
	$out               = array();
	foreach ( $GLOBALS['__gwp_posts'] as $post ) {
		if ( 'wiki' === $post->post_type
			&& ( ! $has_parent_filter || $parent === $post->post_parent )
			&& ( ! isset( $args['name'] ) || (string) $args['name'] === $post->post_name ) ) {
			$out[] = $post;
		}
	}
	return 'ids' === ( $args['fields'] ?? '' ) ? array_map( static fn( WP_Post $post ): int => $post->ID, $out ) : $out;
}

function wp_insert_post( array $input, bool $_wp_error = false ) {
	return gwp_insert_post(
		(string) $input['post_title'],
		(string) $input['post_name'],
		(int) $input['post_parent'],
		(string) $input['post_content']
	);
}

function get_post_meta( int $post_id, string $key, bool $single = false ) {
	$value = $GLOBALS['__gwp_meta'][ $post_id ][ $key ] ?? ( $single ? '' : array() );
	return $single ? $value : array( $value );
}

function update_post_meta( int $post_id, string $key, $value ): void { $GLOBALS['__gwp_meta'][ $post_id ][ $key ] = $value; }
require_once dirname( __DIR__ ) . '/support/wordpress-option-lock-stubs.php';

function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function __( $s, $domain = null ) { return $s; }
function apply_filters( $tag, $value ) { return $value; }
function do_action( ...$args ) {}
function get_post_stati( $args = array() ) { return array( 'publish' => 'publish', 'private' => 'private', 'draft' => 'draft', 'pending' => 'pending' ); }
function sanitize_title( $raw ) { return trim( preg_replace( '/[^a-z0-9]+/', '-', strtolower( (string) $raw ) ), '-' ); }
function esc_url_raw( string $url ): string { return $url; }
function wp_parse_url( string $url, int $component = -1 ) {
	$parts = parse_url( $url );
	if ( -1 === $component ) {
		return $parts;
	}
	$map = array(
		PHP_URL_SCHEME => 'scheme',
		PHP_URL_HOST   => 'host',
		PHP_URL_PORT   => 'port',
		PHP_URL_USER   => 'user',
		PHP_URL_PASS   => 'pass',
		PHP_URL_PATH   => 'path',
		PHP_URL_QUERY  => 'query',
		PHP_URL_FRAGMENT => 'fragment',
	);
	$key = $map[ $component ] ?? null;
	if ( null === $key ) { return null; }
	return $parts[ $key ] ?? null;
}
function remove_filter( $hook, $callback ) { return true; }
function wp_strip_all_tags( string $text ): string { return strip_tags( $text ); }
function wp_kses_post( $data ) { return $data; }
function has_blocks( string $content ): bool { return str_contains( $content, '<!-- wp:' ); }
function do_blocks( string $content ): string { return $content; }
function parse_blocks( string $content ): array {
	return str_contains( $content, '<!-- /wp:' )
		? array( array( 'blockName' => 'core/paragraph' ) )
		: array( array( 'blockName' => null ) );
}

abstract class Intelligence_Wiki_Ability_Base {
	abstract protected static function config(): array;
	abstract public static function execute( array $input ): array;
	protected static function scoped_wiki_brain_root( array $input ): string { unset( $input ); return ''; }
	protected static function post_is_in_scoped_root( WP_Post $post, string $root ): bool { unset( $post, $root ); return true; }
	protected static function scoped_root_denied_response( string $root ): array { return array( 'success' => false, 'root' => $root ); }
	protected static function authorize_resolved_write( ?WP_Post $existing, string $final_status, int $parent_id = 0 ) { unset( $existing, $final_status, $parent_id ); return true; }
}

// Full Data Machine profile: these paths exercise Data Machine delegation.
if ( ! defined( 'DATAMACHINE_VERSION' ) ) {
	define( 'DATAMACHINE_VERSION', 'test' );
}
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-runtime-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/ability/class-intelligence-ability-invoker.php';
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-public-read-policy.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-helpers.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-upsert-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-read-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-format.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-provenance.php';
require_once dirname( __DIR__, 2 ) . '/inc/handlers/class-wiki-upsert-handler.php';

class Generated_Wiki_Upsert_Handler_For_Test extends \Intelligence\Handlers\WikiUpsertHandler {
	public function run( array $parameters, array $handler_config ): array {
		return $this->executeUpsert( $parameters, $handler_config );
	}
}

echo "=== generated-pipeline-content-smoke ===\n";

$markdown = <<<'MD'
# Example Feature Launch Notes

## Known Issues

- Sender domains
  - DNS ownership must be verified before launch.
  - SPF and DKIM failures should block rollout.
- Support routing
  - Escalate user reports to the support queue.

> Launch notes should stay attached to the Acme history root.

See [Example launch notes](https://example.com/example-launch) for source context.

Malformed block-looking text is literal markdown, not stored blocks:

```html
<!-- wp:paragraph --><p>This is an incomplete block-looking sample.
```
MD;

echo "\n[1] wiki_upsert handler writes under mounted root\n";
$handler = new Generated_Wiki_Upsert_Handler_For_Test();
$result  = $handler->run(
	array(
		'title'       => 'Example Feature Launch Notes',
		'content'     => $markdown,
		'parent_path' => 'launches/email',
	),
	array( 'fixed_parent_path' => 'acme' )
);

gwp_assert( true === $result['success'], 'handler result success=true', var_export( $result, true ) );
gwp_assert( 'acme/launches/email/example-feature-launch-notes' === $result['data']['path'], 'article path is mounted under acme' );

$post_id = (int) $result['data']['post_id'];
$post    = get_post( $post_id );
gwp_assert( $post instanceof WP_Post, 'created post can be loaded' );
gwp_assert( $markdown === $post->post_content, 'stored post_content remains raw markdown' );
gwp_assert( ! str_contains( $post->post_content, '<!-- wp:paragraph --><p>Body</p><!-- /wp:paragraph -->' ), 'test fixture is not accidentally using valid serialized blocks' );
gwp_assert( str_contains( $post->post_content, '<!-- wp:paragraph --><p>This is an incomplete block-looking sample.' ), 'malformed block-looking text stored literally' );

echo "\n[1b] mounted root title updates mounted root article\n";
$root_before = gwp_find_child( 'acme', 0 );
$result_root = $handler->run(
	array(
		'title'   => 'Acme',
		'content' => 'This root overview records canonical Acme wiki context and keeps the generated overview attached to the existing root article.',
	),
	array( 'fixed_parent_path' => 'acme' )
);
gwp_assert( true === $result_root['success'], 'mounted root title succeeds', var_export( $result_root, true ) );
gwp_assert( $root_before === (int) $result_root['data']['post_id'], 'mounted root title updates the existing root article' );
gwp_assert( 'acme' === $result_root['data']['path'], 'mounted root title reports the root path' );
gwp_assert( 0 === gwp_find_child( 'acme', $root_before ), 'mounted root title leaves no nested root child' );

echo "\n[1b.1] mounted non-root articles must choose a section\n";
$result_root_leaf = $handler->run(
	array(
		'title'   => 'Root Leaf Sprawl Example',
		'content' => 'This generated article has durable source-grounded content, but it should not be allowed to publish directly under the mounted brain root without a section path.',
	),
	array( 'fixed_parent_path' => 'acme' )
);
gwp_assert( false === $result_root_leaf['success'], 'mounted root leaf article is rejected', var_export( $result_root_leaf, true ) );
gwp_assert( str_contains( (string) ( $result_root_leaf['error'] ?? '' ), 'Choose a section parent_path' ), 'root leaf rejection explains section requirement' );
gwp_assert( 0 === gwp_find_child( 'root-leaf-sprawl-example', $root_before ), 'root leaf rejection creates no child under the brain root' );

echo "\n[1c] mounted wrapper parent paths collapse under the root\n";
$result_wrapper = $handler->run(
	array(
		'title'       => 'Payments Notes',
		'content'     => 'This generated article records payment-related wiki notes under the canonical Acme section tree with source-grounded context.',
		'parent_path' => 'acme/wiki/commerce',
	),
	array( 'fixed_parent_path' => 'acme' )
);
gwp_assert( true === $result_wrapper['success'], 'wrapper parent path succeeds', var_export( $result_wrapper, true ) );
gwp_assert( 'acme/commerce/payments-notes' === $result_wrapper['data']['path'], 'wrapper parent path writes under the canonical mounted section' );
gwp_assert( 0 === gwp_find_child( 'wiki', $root_before ), 'wrapper parent path leaves no wiki child under the root' );

echo "\n[2] upsert payload keeps markdown identity stable\n";
$upsert_call = $GLOBALS['__gwp_upserts'][0] ?? array();
gwp_assert( $markdown === ( $upsert_call['content'] ?? null ), 'DM upsert content is raw markdown' );
gwp_assert( $markdown === ( $upsert_call['raw_source'] ?? null ), 'DM upsert raw_source is raw markdown' );
gwp_assert( hash( 'sha256', $markdown ) === ( $upsert_call['content_hash'] ?? null ), 'content_hash hashes raw markdown fixture' );

echo "\n[2b] mounted generated target_path accepts root-relative input\n";
$generated_content = 'This generated article records source-grounded migration history with enough useful detail to pass quality gates, cites the source URL https://blog.example.com/example, explains the launch relationship, and keeps the generated page identity scoped to the Acme wiki root.';
$absolute_content  = 'This generated article captures a separate source-grounded chronology for absolute path handling, cites https://blog.example.com/example-absolute, describes archival context, names the root contract, and avoids overlapping the relative fixture beyond the required quality gate vocabulary.';
$outside_content   = 'This generated article describes an intentionally invalid outside-root identity for regression coverage, cites https://blog.example.com/example-outside, includes enough source-grounded details for quality gates, and should fail only because the generated target path escapes the root.';
$result_relative  = $handler->run(
	array(
		'title'          => 'Example Migration History',
		'content'        => $generated_content,
		'parent_path'    => 'launches',
		'provenance'     => array( array( 'provider' => 'docs', 'source_id' => 'relative-example', 'url' => 'https://blog.example.com/example', 'section' => 'Source article' ) ),
		'freshness'      => array( 'last_checked_at' => '2026-05-06T00:00:00Z', 'last_updated_from_source_at' => '2026-05-06T00:00:00Z' ),
		'generated_page' => array(
			'root'                => 'acme',
			'canonical_source_id' => 'docs:relative-example',
			'source_hash'         => 'relativehash',
			'target_path'         => 'launches/example-migration-history',
		),
		'quality_gates'  => true,
	),
	array( 'fixed_parent_path' => 'acme' )
);

gwp_assert( true === $result_relative['success'], 'root-relative generated target_path succeeds', var_export( $result_relative, true ) );
gwp_assert( 'acme/launches/example-migration-history' === $result_relative['data']['path'], 'article writes under mounted target path' );
$relative_identity = Intelligence_Wiki_Provenance::get_generated_identity( (int) $result_relative['data']['post_id'] );
gwp_assert( 'acme/launches/example-migration-history' === $relative_identity['target_path'], 'stored generated identity target_path is canonical mounted path' );

echo "\n[2c] mounted generated target_path accepts full root path\n";
$result_absolute = $handler->run(
	array(
		'title'          => 'Absolute Migration History',
		'content'        => $absolute_content,
		'parent_path'    => 'launches',
		'provenance'     => array( array( 'provider' => 'docs', 'source_id' => 'absolute-example', 'url' => 'https://blog.example.com/example-absolute', 'section' => 'Source article' ) ),
		'freshness'      => array( 'last_checked_at' => '2026-05-06T00:00:00Z', 'last_updated_from_source_at' => '2026-05-06T00:00:00Z' ),
		'generated_page' => array(
			'root'                => 'acme',
			'canonical_source_id' => 'docs:absolute-example',
			'source_hash'         => 'absolutehash',
			'target_path'         => 'acme/launches/absolute-migration-history',
		),
		'quality_gates'  => true,
	),
	array( 'fixed_parent_path' => 'acme' )
);

gwp_assert( true === $result_absolute['success'], 'full generated target_path under root succeeds', var_export( $result_absolute, true ) );
$absolute_identity = Intelligence_Wiki_Provenance::get_generated_identity( (int) $result_absolute['data']['post_id'] );
gwp_assert( 'acme/launches/absolute-migration-history' === $absolute_identity['target_path'], 'stored generated identity keeps full root path' );

echo "\n[2c.1] generated identity match repairs leaked top-level path\n";
$leaked_content = 'This generated Jetpack overview has enough useful source-grounded content to pass quality gates, cites https://docs.example.com/product-overview/what-is-it/, and intentionally starts at the top level so the generated identity can repair its target path.';
$leaked_id      = gwp_insert_post( 'What is Jetpack?', 'jetpack-overview', 0, $leaked_content );
Intelligence_Wiki_Provenance::mark_generated_identity( $leaked_id, array(
	'root'                => 'jetpack',
	'canonical_source_id' => 'docs:what-is-jetpack',
	'source_hash'         => 'jetpackhash',
	'target_path'         => 'jetpack/jetpack-overview/what-is-jetpack',
) );
$result_repair = $handler->run(
	array(
		'title'          => 'What is Jetpack?',
		'content'        => $leaked_content,
		'parent_path'    => 'jetpack-overview',
		'provenance'     => array( array( 'provider' => 'docs', 'source_id' => 'what-is-jetpack', 'url' => 'https://docs.example.com/product-overview/what-is-it/', 'section' => 'Source article' ) ),
		'freshness'      => array( 'last_checked_at' => '2026-05-18T00:00:00Z', 'last_updated_from_source_at' => '2020-01-01T00:00:00Z' ),
		'generated_page' => array(
			'root'                => 'jetpack',
			'canonical_source_id' => 'docs:what-is-jetpack',
			'source_hash'         => 'jetpackhash',
			'target_path'         => 'jetpack/jetpack-overview/what-is-jetpack',
		),
		'quality_gates'  => true,
	),
	array( 'fixed_parent_path' => 'jetpack' )
);
gwp_assert( true === $result_repair['success'], 'leaked generated page repair succeeds', var_export( $result_repair, true ) );
gwp_assert( $leaked_id === (int) $result_repair['data']['post_id'], 'repair preserves matched post ID' );
gwp_assert( 'jetpack/jetpack-overview/what-is-jetpack' === $result_repair['data']['path'], 'repair moves matched post to generated target path' );

echo "\n[2c.2] mounted generated identity root cannot escape the brain root\n";
$escaped_root_content = 'This generated Gutenberg issue summary has enough useful source-grounded content to pass quality gates, cites https://github.com/WordPress/gutenberg/issues/999999, describes the editor package context, and keeps an AI-supplied issues path scoped under the Gutenberg wiki brain.';
$result_escaped_root  = $handler->run(
	array(
		'title'          => '`@wordpress/editor` usable outside WordPress admin context',
		'content'        => $escaped_root_content,
		'parent_path'    => 'issues',
		'provenance'     => array( array( 'provider' => 'github', 'source_id' => 'WordPress/gutenberg#999999', 'url' => 'https://github.com/WordPress/gutenberg/issues/999999', 'section' => 'Issue body' ) ),
		'freshness'      => array( 'last_checked_at' => '2026-05-22T00:00:00Z', 'last_updated_from_source_at' => '2026-05-22T00:00:00Z' ),
		'generated_page' => array(
			'root'                => 'issues',
			'canonical_source_id' => 'github:WordPress/gutenberg#999999',
			'source_hash'         => 'escapedroothash',
			'target_path'         => 'issues/wordpress-editor-usable-outside-wordpress-admin-context',
		),
		'quality_gates'  => true,
	),
	array( 'fixed_parent_path' => 'gutenberg' )
);
gwp_assert( true === $result_escaped_root['success'], 'mis-scoped generated identity succeeds under mount', var_export( $result_escaped_root, true ) );
gwp_assert( 'gutenberg/issues/wordpress-editor-usable-outside-wordpress-admin-context' === $result_escaped_root['data']['path'], 'mis-scoped generated identity writes under mounted root' );
$escaped_root_identity = Intelligence_Wiki_Provenance::get_generated_identity( (int) $result_escaped_root['data']['post_id'] );
gwp_assert( 'gutenberg' === $escaped_root_identity['root'], 'stored generated identity root is the mounted root' );
gwp_assert( 'gutenberg/issues/wordpress-editor-usable-outside-wordpress-admin-context' === $escaped_root_identity['target_path'], 'stored generated target_path is mounted' );

echo "\n[2d] mounted generated target_path is canonicalized under root\n";
$result_outside = $handler->run(
	array(
		'title'          => 'Outside Root Migration History',
		'content'        => $outside_content,
		'parent_path'    => 'launches',
		'provenance'     => array( array( 'provider' => 'docs', 'source_id' => 'outside-example', 'url' => 'https://blog.example.com/example-outside', 'section' => 'Source article' ) ),
		'freshness'      => array( 'last_checked_at' => '2026-05-06T00:00:00Z', 'last_updated_from_source_at' => '2026-05-06T00:00:00Z' ),
		'generated_page' => array(
			'root'                => 'acme',
			'canonical_source_id' => 'docs:outside-example',
			'source_hash'         => 'outsidehash',
			'target_path'         => 'other-root/launches/outside-root-migration-history',
		),
		'quality_gates'  => true,
	),
	array( 'fixed_parent_path' => 'acme' )
);

gwp_assert( true === $result_outside['success'], 'root-relative generated target_path succeeds under mount' );
$outside_identity = Intelligence_Wiki_Provenance::get_generated_identity( (int) $result_outside['data']['post_id'] );
gwp_assert( 'acme/other-root/launches/outside-root-migration-history' === $outside_identity['target_path'], 'ambiguous generated target_path is mounted instead of escaping root' );

echo "\n[2d.1] generated pages with private identifiers do not auto-publish\n";
$private_identifier_content = 'This generated article records a recurring Acme support coordination pattern with enough useful source-grounded detail to pass the normal quality gates. Two customer accounts opened parallel tickets about the same site-down incident, but the generated page should not publish customer email addresses like customer@example.com, labeled username supportcustomer, account ID 123456789, or token: sk_test_privatevalue. Source: https://blog.example.com/private-identifier-example';
$upserts_before_private     = count( $GLOBALS['__gwp_upserts'] );
$result_private_identifier  = $handler->run(
	array(
		'title'          => 'Private Identifier Support Pattern',
		'content'        => $private_identifier_content,
		'parent_path'    => 'incidents',
		'provenance'     => array( array( 'provider' => 'slack', 'source_id' => 'private-identifier-example', 'url' => 'https://blog.example.com/private-identifier-example', 'section' => 'Source article' ) ),
		'freshness'      => array( 'last_checked_at' => '2026-05-06T00:00:00Z', 'last_updated_from_source_at' => '2026-05-06T00:00:00Z' ),
		'generated_page' => array(
			'root'                => 'acme',
			'canonical_source_id' => 'slack:private-identifier-example',
			'source_hash'         => 'privateidentifierhash',
			'target_path'         => 'acme/incidents/private-identifier-support-pattern',
		),
		'quality_gates'  => true,
	),
	array( 'fixed_parent_path' => 'acme' )
);

gwp_assert( false === $result_private_identifier['success'], 'private identifier generated page is rejected when staging is unavailable', var_export( $result_private_identifier, true ) );
gwp_assert( 'rejected' === ( $result_private_identifier['action'] ?? '' ), 'private identifier guard returns rejected action without auto-publish' );
gwp_assert( str_contains( ( $result_private_identifier['message'] ?? $result_private_identifier['error'] ?? '' ), 'private identifiers' ), 'private identifier guard explains the review requirement' );
gwp_assert( count( $GLOBALS['__gwp_upserts'] ) === $upserts_before_private, 'private identifier guard blocks DM upsert write' );
$finding_types = array_column( (array) ( $result_private_identifier['findings'] ?? array() ), 'type' );
gwp_assert( in_array( 'email_address', $finding_types, true ), 'private identifier guard detects email addresses' );
gwp_assert( in_array( 'account_identifier', $finding_types, true ), 'private identifier guard detects account identifiers' );
gwp_assert( in_array( 'credential_or_token', $finding_types, true ), 'private identifier guard detects credential-like values' );

$safe_private_identifier_prose = 'The implementation notes discuss login flows, account creation, customer account settings, and username handling without exposing any concrete user identifier.';
$safe_private_identifier_hits  = Intelligence_Wiki_Provenance::detect_private_identifiers( $safe_private_identifier_prose );
gwp_assert( array() === $safe_private_identifier_hits, 'private identifier guard ignores ordinary login/account prose', var_export( $safe_private_identifier_hits, true ) );

$labeled_username_hits = Intelligence_Wiki_Provenance::detect_private_identifiers( 'Customer username: supportcustomer and login = example-login should require review.' );
$labeled_finding_types = array_column( $labeled_username_hits, 'type' );
gwp_assert( in_array( 'labeled_username', $labeled_finding_types, true ), 'private identifier guard still detects delimited username/login labels' );

echo "\n[2e] canonical URL extraction + normalization\n";
gwp_assert(
	'github.com/automattic/jetpack/pull/48486' === Intelligence_Wiki_Provenance::normalize_canonical_url( 'https://github.com/Automattic/jetpack/pull/48486' ),
	'github PR URL collapses to canonical key'
);
gwp_assert(
	'github.com/automattic/jetpack/pull/48486' === Intelligence_Wiki_Provenance::normalize_canonical_url( 'https://github.com/Automattic/jetpack/pull/48486/files#diff-abc' ),
	'github PR /files + fragment collapses to same canonical key'
);
gwp_assert(
	'github.com/automattic/jetpack/pull/48486' === Intelligence_Wiki_Provenance::normalize_canonical_url( 'https://www.github.com/Automattic/jetpack/pull/48486/commits/deadbeef?w=1' ),
	'github PR /commits/<sha> + www + query collapses to same canonical key'
);
gwp_assert(
	'github.com/automattic/jetpack/issues/123' === Intelligence_Wiki_Provenance::normalize_canonical_url( 'https://github.com/Automattic/jetpack/issues/123/checks' ),
	'github issue URL with subpath collapses to canonical issue key'
);
gwp_assert(
	'' === Intelligence_Wiki_Provenance::normalize_canonical_url( 'https://example.com/post/abc' ),
	'non-canonical hosts return empty key (no false-positive dedupe across the open web)'
);

$body_with_pr = "Slack post 1 says the rollout starts tomorrow. Source: https://github.com/Automattic/jetpack/pull/48486 — see also https://example.com/random-blog.";
$urls         = Intelligence_Wiki_Provenance::extract_canonical_urls_from_text( $body_with_pr );
gwp_assert(
	in_array( 'github.com/automattic/jetpack/pull/48486', $urls, true ) && ! in_array( 'example.com/random-blog', $urls, true ),
	'extract_canonical_urls_from_text keeps github PR URL and ignores non-canonical hosts'
);

echo "\n[2f] duplicate generated pages with shared GitHub PR URL but different Slack provenance are flagged\n";

// Seed two generated pages mirroring the runtime bug: same Jetpack PR cited
// in both bodies, but each page's Slack provenance points at a different post
// so exact-provenance matching alone needs the canonical URL signal.
$shared_pr_url = 'https://github.com/Automattic/jetpack/pull/48486';

$first_body  = "# Example Capability Flag\n\n"
	. "Tracks the canUseExampleFeature capability flag rolled out via Jetpack PR {$shared_pr_url}. "
	. "Source coordination happened in the engineering channel; see the slack thread linked in provenance.";
$first_id = gwp_insert_post(
	'Example Capability Flag',
	'image-studio-video-clip-capability-flag',
	(int) $result['data']['post_id'] === 0 ? 0 : ( $GLOBALS['__gwp_posts'][ (int) $result['data']['post_id'] ]->post_parent ),
	$first_body
);
// Re-parent under acme/launches so root scoping matches.
$launches_parent = $GLOBALS['__gwp_posts'][ (int) $result_relative['data']['post_id'] ]->post_parent;
$GLOBALS['__gwp_posts'][ $first_id ]->post_parent = $launches_parent;

Intelligence_Wiki_Provenance::upsert_source( $first_id, array(
	'provider'  => 'slack',
	'source_id' => 'C01EXAMPLE01:p1700000000000001',
	'url'       => 'https://example.slack.com/archives/C01EXAMPLE01/p1700000000000001?thread_ts=1700000000.000001',
	'section'   => 'Source thread',
) );

$incoming_body = "# Expose Example Capability Flag To Client\n\n"
	. "Documents the canUseExampleFeature contract shipped in {$shared_pr_url}. "
	. "Coordination happened on a separate Slack post in a different channel.";

$incoming_provenance = array(
	array(
		'provider'  => 'slack',
		'source_id' => 'C02EXAMPLE02:p1700000000000002',
		'url'       => 'https://example.slack.com/archives/C02EXAMPLE02/p1700000000000002?thread_ts=1700000000.000002',
		'section'   => 'Source thread',
	),
);

$similar = Intelligence_Wiki_Provenance::find_similar_generated_pages( array(
	'root'        => 'acme',
	'title'       => 'Expose Example Capability Flag To Client',
	'target_path' => 'acme/launches/generate-feature-clip-expose-videopress-capability-flag-to-client',
	'content'     => $incoming_body,
	'provenance'  => $incoming_provenance,
) );

$matched_first = false;
foreach ( $similar as $candidate ) {
	if ( (int) ( $candidate['post_id'] ?? 0 ) === $first_id ) {
		$matched_first = true;
		gwp_assert( 'canonical_url' === ( $candidate['match_signal'] ?? '' ), 'duplicate flagged via canonical_url match_signal' );
		gwp_assert( in_array( 'github.com/automattic/jetpack/pull/48486', (array) ( $candidate['shared_urls'] ?? array() ), true ), 'shared github PR URL is reported back to caller for staging review' );
		gwp_assert( 1.0 === (float) ( $candidate['similarity'] ?? 0.0 ), 'canonical url match scores as deterministic 1.0' );
	}
}
gwp_assert( $matched_first, 'second generated page citing the same github PR URL flags the first as a duplicate candidate' );

// Provenance-only canonical URLs should also flag duplicates: an incoming
// page whose body never mentions the github PR but whose provenance does
// must still hit the existing page that cites it in its body.
$provenance_only_similar = Intelligence_Wiki_Provenance::find_similar_generated_pages( array(
	'root'        => 'acme',
	'title'       => 'A Completely Different Title',
	'target_path' => 'acme/launches/some-other-target',
	'content'     => 'This article body never mentions github at all and has very different prose from the existing page.',
	'provenance'  => array(
		array(
			'provider'  => 'github',
			'source_id' => 'jetpack#48486',
			'url'       => $shared_pr_url,
			'section'   => 'PR',
		),
	),
) );
$provenance_only_match = false;
foreach ( $provenance_only_similar as $candidate ) {
	if ( (int) ( $candidate['post_id'] ?? 0 ) === $first_id && 'canonical_url' === ( $candidate['match_signal'] ?? '' ) ) {
		$provenance_only_match = true;
	}
}
gwp_assert( $provenance_only_match, 'canonical URL signal works when only the incoming provenance (not the body) cites the durable URL' );

// Generic boundary check: shared-but-non-canonical URLs (e.g. random blog
// posts) must NOT trigger a duplicate, otherwise we'd dedupe across the
// open web on any shared link.
$noise_only_similar = Intelligence_Wiki_Provenance::find_similar_generated_pages( array(
	'root'        => 'acme',
	'title'       => 'Yet Another Distinct Topic',
	'target_path' => 'acme/launches/yet-another-distinct-topic',
	'content'     => 'Unrelated prose that happens to share https://example.com/random-blog with the seeded article.',
	'provenance'  => array(),
) );
$noise_match = false;
foreach ( $noise_only_similar as $candidate ) {
	if ( (int) ( $candidate['post_id'] ?? 0 ) === $first_id && 'canonical_url' === ( $candidate['match_signal'] ?? '' ) ) {
		$noise_match = true;
	}
}
gwp_assert( ! $noise_match, 'non-canonical hosts do not trigger canonical_url dedupe' );

echo "\n[3] read ability returns markdown without blocks-to-markdown round-trip\n";
$read = Intelligence_Wiki_Read_Ability::execute( array( 'slug' => 'acme/launches/email/example-feature-launch-notes' ) );
gwp_assert( true === $read['success'], 'read ability success=true', var_export( $read, true ) );
gwp_assert( $markdown === $read['article']['content'], 'read ability returns stored markdown byte-for-byte' );
gwp_assert( 'acme/launches/email/example-feature-launch-notes' === $read['article']['path'], 'read article reports full mounted path' );

echo "\n[4] render path materializes HTML from markdown\n";
$GLOBALS['__gwp_current_id'] = $post_id;
$html = Intelligence_Wiki_Format::render_wiki_markdown_as_html( $post->post_content );
gwp_assert( str_contains( $html, '<h1>Example Feature Launch Notes</h1>' ), 'rendered HTML contains H1' );
gwp_assert( str_contains( $html, '<li>Sender domains</li>' ), 'rendered HTML contains list items' );
gwp_assert( str_contains( $html, '<blockquote><p>Launch notes should stay attached to the Acme history root.</p></blockquote>' ), 'rendered HTML contains blockquote' );
gwp_assert( str_contains( $html, '<a href="https://example.com/example-launch">Example launch notes</a>' ), 'rendered HTML contains link' );
gwp_assert( str_contains( $html, '&lt;!-- wp:paragraph --&gt;&lt;p&gt;This is an incomplete block-looking sample.' ), 'malformed block-looking text renders escaped as literal code' );

if ( 0 === $GLOBALS['__gwp_failures'] ) {
	echo "\n=== generated-pipeline-content-smoke: ALL PASS ===\n";
	exit( 0 );
}

echo "\n=== generated-pipeline-content-smoke: {$GLOBALS['__gwp_failures']} failure(s) ===\n";
exit( 1 );
}
