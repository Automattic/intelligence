<?php
/**
 * Smoke tests for wiki_upsert delegation to DM core.
 *
 * After the refactor, `intelligence/wiki-upsert` no longer carries its
 * own identity-resolution + content-hash logic. It builds a payload for
 * `datamachine/upsert-post` and lets DM core's generic primitive own
 * the lookup + idempotency + write. Wiki-specific concerns that stay
 * on the Intelligence side:
 *
 *   1. Markdown → HTML conversion before delegation.
 *   2. Content hash computed over the markdown input.
 *   3. Raw markdown passed through as `raw_source`.
 *   4. Per-agent / filtered status resolution.
 *
 * This smoke harness stubs `wp_get_ability( 'datamachine/upsert-post' )`
 * to capture the payload the upsert ability hands to DM, then asserts
 * the contract is honored on the four code paths: created, updated,
 * no_change, and DM-missing (direct WordPress write).
 *
 *   php tests/wiki/upsert-delegation-smoke.php
 *
 * Pure PHP. No PHPUnit, no WP boot.
 *
 * @package Intelligence\Tests
 * @since   0.13.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

// ---------------------------------------------------------------------
// WP stubs.
// ---------------------------------------------------------------------

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $v ) { return $v instanceof WP_Error; }
}
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private string $code;
		private string $msg;
		public function __construct( string $code = '', string $msg = '' ) {
			$this->code = $code;
			$this->msg  = $msg;
		}
		public function get_error_message() { return $this->msg; }
		public function get_error_code() { return $this->code; }
	}
}
if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public int $ID = 0;
		public string $post_type = 'wiki';
		public string $post_title = '';
		public string $post_name = '';
		public string $post_status = 'publish';
		public int $post_parent = 0;
		public string $post_content = '';
		public string $post_modified = '2026-04-24 00:00:00';
	}
}

$GLOBALS['__posts']        = array();
$GLOBALS['__meta']         = array();
$GLOBALS['__next_id']      = 100;
$GLOBALS['__upsert_calls'] = array();
$GLOBALS['__ability_stub'] = null;
$GLOBALS['__meta_write_result'] = true;

if ( ! function_exists( 'get_post' ) ) {
	function get_post( $id ) { return $GLOBALS['__posts'][ (int) $id ] ?? null; }
}
if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( $raw ) {
		$raw = strtolower( trim( (string) $raw ) );
		$raw = preg_replace( '/[^a-z0-9\-_\s]/', '', $raw );
		$raw = preg_replace( '/\s+/', '-', $raw );
		return $raw;
	}
}
if ( ! function_exists( '__' ) ) {
	function __( $s, $d = null ) { return $s; }
}
if ( ! function_exists( 'str_contains' ) ) {
	function str_contains( $h, $n ) { return '' === $n || false !== strpos( $h, $n ); }
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $tag, $value ) { return $value; }
}
if ( ! function_exists( 'get_post_stati' ) ) {
	function get_post_stati( $args = array() ) {
		return array( 'publish', 'private', 'draft', 'pending' );
	}
}
if ( ! function_exists( 'get_posts' ) ) {
	function get_posts( $args ) { return array_values( $GLOBALS['__posts'] ); }
}
if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( int $post_id, string $key, bool $single = false ) {
		$value = $GLOBALS['__meta'][ $post_id ][ $key ] ?? ( $single ? '' : array() );
		return $single ? $value : array( $value );
	}
}
if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( int $post_id, string $key, $value ) {
		if ( false === $GLOBALS['__meta_write_result'] ) { return false; }
		$GLOBALS['__meta'][ $post_id ][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'wp_slash' ) ) {
	function wp_slash( $value ) { return $value; }
}
if ( ! function_exists( 'wp_insert_post' ) ) {
	function wp_insert_post( array $data, bool $wp_error = false ) {
		$GLOBALS['__direct_writes'][] = $data;
		$p              = new WP_Post();
		$p->ID          = 900 + count( $GLOBALS['__posts'] );
		$p->post_title  = (string) $data['post_title'];
		$p->post_name   = (string) ( $data['post_name'] ?? '' );
		$p->post_status = (string) $data['post_status'];
		$p->post_parent = (int) ( $data['post_parent'] ?? 0 );
		$p->post_content = (string) $data['post_content'];
		$GLOBALS['__posts'][ $p->ID ] = $p;
		foreach ( (array) ( $data['meta_input'] ?? array() ) as $key => $value ) {
			$GLOBALS['__meta'][ $p->ID ][ $key ] = $value;
		}
		return $p->ID;
	}
}
if ( ! function_exists( 'wp_update_post' ) ) {
	function wp_update_post( array $data, bool $wp_error = false ) {
		$GLOBALS['__direct_writes'][] = $data;
		return (int) $data['ID'];
	}
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( string $text ): string { return strip_tags( $text ); }
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( string $url ): string { return $url; }
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( string $url, int $component = -1 ) {
		$parts = parse_url( $url );
		if ( -1 === $component ) {
			return $parts;
		}
		$map = array(
			PHP_URL_SCHEME   => 'scheme',
			PHP_URL_HOST     => 'host',
			PHP_URL_PORT     => 'port',
			PHP_URL_USER     => 'user',
			PHP_URL_PASS     => 'pass',
			PHP_URL_PATH     => 'path',
			PHP_URL_QUERY    => 'query',
			PHP_URL_FRAGMENT => 'fragment',
		);
		$key = $map[ $component ] ?? null;
		if ( null === $key ) { return null; }
		return $parts[ $key ] ?? null;
	}
}

/**
 * Stub `wp_get_ability` to return a captured wrapper around
 * datamachine/upsert-post. Tests can pre-set `$GLOBALS['__ability_stub']`
 * to either a closure (returns the result array) or null (simulates DM
 * absent).
 */
if ( ! function_exists( 'wp_get_ability' ) ) {
	function wp_get_ability( string $name ) {
		if ( 'datamachine/upsert-post' !== $name ) {
			return null;
		}
		if ( null === $GLOBALS['__ability_stub'] ) {
			return null;
		}
		return new class( $GLOBALS['__ability_stub'] ) {
			private $cb;
			public function __construct( $cb ) { $this->cb = $cb; }
			public function execute( array $input ) {
				$GLOBALS['__upsert_calls'][] = $input;
				return ( $this->cb )( $input );
			}
		};
	}
}

// ---------------------------------------------------------------------
// Real Intelligence + DM classes under test.
// ---------------------------------------------------------------------

$intel_root = dirname( __DIR__, 2 );

// Wiki helpers depend on a number of things; load only the static
// methods the upsert path actually exercises.
if ( ! class_exists( 'Intelligence_Wiki_Helpers' ) ) {
	class Intelligence_Wiki_Helpers {
		public static function is_withheld( int $post_id ): bool { return false; }
		public const META_AUTO_STUB = '_intelligence_wiki_auto_stub';

		public static function normalize_terms( $raw, bool $assign = false, bool $create = false ) { return array(); }
		public static function apply_terms( int $post_id, array $terms, string $mode ) { return true; }

		public static function resolve_create_status( array $input ): string {
			return isset( $input['status'] ) && in_array( $input['status'], array( 'publish', 'private', 'draft', 'pending' ), true )
				? $input['status']
				: 'publish';
		}

		public static function resolve_or_create_parent_path( string $path ) {
			$GLOBALS['__parent_resolve_calls'][] = $path;
			return $GLOBALS['__resolved_parent'] ?? new \WP_Error( 'not_found', 'Parent missing.' );
		}

		public static function resolve_article_id( string $ref ) {
			if ( is_numeric( $ref ) ) {
				// Numeric IDs only "exist" if the test pre-populated __posts.
				return isset( $GLOBALS['__posts'][ (int) $ref ] )
					? (int) $ref
					: new \WP_Error( 'not_found', 'Article missing.' );
			}
			return $GLOBALS['__resolved_article'] ?? new \WP_Error( 'not_found', 'Article missing.' );
		}

		// Mirrors the real helper: numeric IDs fail-fast, slugs (single
		// or path) auto-create. Tests assert the upsert ability routes
		// through this method, not the underlying primitives directly.
		public static function resolve_write_parent( string $ref ) {
			$GLOBALS['__parent_resolve_calls'][] = $ref;
			if ( ctype_digit( $ref ) ) {
				return self::resolve_article_id( $ref );
			}
			return $GLOBALS['__resolved_parent'] ?? new \WP_Error( 'not_found', 'Parent missing.' );
		}

		public static function format_article( WP_Post $post ): array {
			return array(
				'id'    => $post->ID,
				'title' => $post->post_title,
				'slug'  => $post->post_name,
			);
		}

		public static function build_path( WP_Post $post ): string {
			$parts   = array( $post->post_name );
			$current = $post;
			while ( $current->post_parent ) {
				$current = get_post( $current->post_parent );
				if ( ! $current ) {
					break;
				}
				array_unshift( $parts, $current->post_name );
			}

			return implode( '/', $parts );
		}
	}
}

// Real ability base is heavy; minimal abstract is enough for the upsert
// subclass to load.
if ( ! class_exists( 'Intelligence_Wiki_Ability_Base' ) ) {
	abstract class Intelligence_Wiki_Ability_Base {
		abstract protected static function config(): array;
		abstract public static function execute( array $input ): array;
		protected static function authorize_resolved_write( ?WP_Post $existing, string $final_status, int $parent_id = 0 ) { unset( $existing, $final_status, $parent_id ); return true; }
	}
}

// Full Data Machine profile: these paths exercise Data Machine delegation.
if ( ! defined( 'DATAMACHINE_VERSION' ) ) {
	define( 'DATAMACHINE_VERSION', 'test' );
}
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-runtime-capabilities.php';
require_once $intel_root . '/inc/abilities/wiki/class-wiki-upsert-ability.php';
require_once $intel_root . '/inc/wiki/class-intelligence-wiki-provenance.php';

// ---------------------------------------------------------------------
// Test helpers.
// ---------------------------------------------------------------------

function uds_assert( bool $cond, string $msg ): void {
	if ( $cond ) { echo "  [PASS] {$msg}\n"; return; }
	echo "  [FAIL] {$msg}\n";
	exit( 1 );
}

function uds_make_post( int $id, string $title = 'Sample', string $slug = 'sample' ): WP_Post {
	$p = new WP_Post();
	$p->ID = $id; $p->post_title = $title; $p->post_name = $slug;
	$GLOBALS['__posts'][ $id ] = $p;
	return $p;
}

function uds_reset(): void {
	$GLOBALS['__posts']        = array();
	$GLOBALS['__meta']         = array();
	$GLOBALS['__upsert_calls'] = array();
	$GLOBALS['__parent_resolve_calls'] = array();
	$GLOBALS['__ability_stub'] = null;
	$GLOBALS['__meta_write_result'] = true;
	unset( $GLOBALS['__resolved_parent'], $GLOBALS['__resolved_article'] );
}

// ---------------------------------------------------------------------
// [1] Created path: agent supplies new title + markdown content
// ---------------------------------------------------------------------

echo "=== wiki upsert-delegation-smoke ===\n";

echo "\n[1] Created path: payload contract honored\n";
uds_reset();
$post = uds_make_post( 555, 'New Article', 'new-article' );
$GLOBALS['__ability_stub'] = function ( array $input ) use ( $post ) {
	return array(
		'success' => true,
		'action'  => 'created',
		'post_id' => $post->ID,
	);
};

$r = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'             => 'New Article',
	'content'           => "# Heading\n\nBody.",
	'source_url'        => 'https://example.com/source-post/',
	'original_date_gmt' => '2020-09-24 06:12:53',
) );

uds_assert( true === $r['success'], 'success=true' );
uds_assert( 'created' === $r['action'], 'action=created' );
uds_assert( 1 === count( $GLOBALS['__upsert_calls'] ), 'datamachine/upsert-post called exactly once' );

$call = $GLOBALS['__upsert_calls'][0];
uds_assert( 'wiki' === $call['post_type'], 'post_type=wiki forwarded' );
uds_assert( 'New Article' === $call['title'], 'title forwarded' );
uds_assert( '# Heading' === substr( $call['content'], 0, 9 ), 'content forwarded as raw markdown' );
uds_assert( "# Heading\n\nBody." === $call['raw_source'], 'raw_source carries original markdown' );
uds_assert( 64 === strlen( $call['content_hash'] ) && ctype_xdigit( $call['content_hash'] ), 'content_hash is sha256 hex' );
uds_assert( hash( 'sha256', "# Heading\n\nBody." ) === $call['content_hash'], 'content_hash hashes the markdown, not the HTML' );
uds_assert( 'publish' === $call['post_status'], 'post_status default=publish' );
uds_assert( 'https://example.com/source-post/' === $call['source_url'], 'source_url forwarded' );
uds_assert( true === $call['add_source_attribution'], 'source attribution requested when source_url exists' );
uds_assert( '2020-09-24 06:12:53' === $call['original_date_gmt'], 'original_date_gmt forwarded' );
uds_assert( 'new-article' === $call['slug'], 'slug derived from title (no explicit slug)' );
uds_assert( ! isset( $call['post_id'] ), 'no post_id on bare-title path' );
uds_assert( ! isset( $call['parent_id'] ), 'no parent_id when parent omitted' );

// ---------------------------------------------------------------------
// [1b] Provenance identity: repeated source updates existing page
// ---------------------------------------------------------------------

echo "\n[1b] Provenance source match → post_id identity\n";
uds_reset();
$root              = uds_make_post( 51, 'Acme', 'acme' );
$editor            = uds_make_post( 55, 'Editor', 'editor' );
$editor->post_parent = $root->ID;
$post              = uds_make_post( 70, 'Acme Editor bug reporting to GitHub', 'acme-editor-bug-reporting-to-github' );
$post->post_parent = $editor->ID;
$GLOBALS['__resolved_parent'] = $editor->ID;
Intelligence_Wiki_Provenance::upsert_source( 70, array(
	'provider'  => 'docs',
	'source_id' => 'mcp_example_docs_search_https://example.com/docs/report-a-bug/',
	'url'       => 'https://example.com/docs/report-a-bug/',
	'title'     => 'Report a bug on the Acme Editor',
) );
$GLOBALS['__ability_stub'] = function ( array $input ) use ( $post ) {
	return array(
		'success' => true,
		'action'  => 'updated',
		'post_id' => $post->ID,
	);
};

$r = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'      => 'Acme Editor bug reporting via GitHub',
	'content'    => 'Updated from another search query.',
	'parent'     => 'acme/editor',
	'provenance' => array(
		array(
			'provider'  => 'docs',
			'source_id' => 'mcp_example_docs_search_https://example.com/docs/report-a-bug/',
			'url'       => 'https://example.com/docs/report-a-bug/',
		),
	),
) );

uds_assert( true === $r['success'], 'success=true for provenance match' );
$call = $GLOBALS['__upsert_calls'][0];
uds_assert( 70 === $call['post_id'], 'existing post_id selected from source provenance' );
uds_assert( 'https://example.com/docs/report-a-bug/' === $call['source_url'], 'source_url falls back to provenance URL' );
uds_assert( true === $call['add_source_attribution'], 'source attribution requested for provenance URL' );
uds_assert( ! isset( $call['slug'] ), 'derived slug suppressed when provenance selects post_id' );
uds_assert( 55 === $call['parent_id'], 'resolved parent still forwarded for update' );

// ---------------------------------------------------------------------
// [1c] Generated identity: same root + source ID/hash updates existing page
// ---------------------------------------------------------------------

echo "\n[1c] Generated identity match → post_id identity\n";
uds_reset();
$root                = uds_make_post( 51, 'Acme', 'acme' );
$editor              = uds_make_post( 55, 'Editor', 'editor' );
$editor->post_parent = $root->ID;
$post                = uds_make_post( 71, 'Canonical Generated Page', 'canonical-generated-page' );
$post->post_parent   = $editor->ID;
$GLOBALS['__resolved_parent'] = $editor->ID;
Intelligence_Wiki_Provenance::mark_generated_identity( 71, array(
	'root'                => 'acme',
	'canonical_source_id' => 'docs:thread-123',
	'source_hash'         => 'abc123',
	'target_path'         => 'acme/editor/canonical-generated-page',
) );
$GLOBALS['__ability_stub'] = function ( array $input ) use ( $post ) {
	return array( 'success' => true, 'action' => 'updated', 'post_id' => $post->ID );
};

$r = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'          => 'Canonical Generated Page',
	'content'        => 'This generated article has enough source-grounded detail to pass the useful content quality gate, explains the source relationship, records the update policy, and links to https://example.com/source for review.',
	'parent'         => 'acme/editor',
	'provenance'     => array(
		array(
			'provider'  => 'docs',
			'source_id' => 'thread-123',
			'url'       => 'https://example.com/source',
			'section'   => 'Source section',
		),
	),
	'freshness'      => array(
		'source_published_at'         => '2020-09-24T06:12:53+00:00',
		'last_checked_at'             => '2026-05-03T00:00:00Z',
		'last_updated_from_source_at' => '2026-05-03T00:00:00Z',
	),
	'generated_page' => array(
		'root'                => 'acme',
		'canonical_source_id' => 'docs:thread-123',
		'source_hash'         => 'abc123',
	),
	'quality_gates'  => true,
) );

uds_assert( true === $r['success'], 'success=true for generated identity match' );
$call = $GLOBALS['__upsert_calls'][0];
uds_assert( 71 === $call['post_id'], 'generated identity selected existing post_id' );
uds_assert( 'https://example.com/source' === $call['source_url'], 'generated source_url falls back to provenance URL' );
uds_assert( true === $call['add_source_attribution'], 'source attribution requested for generated provenance URL' );
uds_assert( '2020-09-24T06:12:53+00:00' === $call['original_date_gmt'], 'original_date_gmt prefers freshness source publication timestamp' );
uds_assert( 'abc123' === $r['article']['generated_identity']['source_hash'], 'generated identity metadata stored on result' );

// ---------------------------------------------------------------------
// [1d] Generated quality gate rejects weak unsupported pages before write
// ---------------------------------------------------------------------

echo "\n[1d] Generated quality gates reject weak pages\n";
uds_reset();
$root                = uds_make_post( 51, 'Acme', 'acme' );
$editor              = uds_make_post( 55, 'Editor', 'editor' );
$editor->post_parent = $root->ID;
$GLOBALS['__resolved_parent'] = $editor->ID;
$GLOBALS['__ability_stub'] = function ( array $input ) {
	return array( 'success' => true, 'action' => 'created', 'post_id' => 9999 );
};

$r = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'          => 'Weak Generated Page',
	'content'        => 'TODO citation needed.',
	'parent'         => 'acme/editor',
	'provenance'     => array( array( 'provider' => 'docs', 'source_id' => 'weak', 'section' => 'Source section' ) ),
	'freshness'      => array( 'last_checked_at' => '2026-05-03T00:00:00Z', 'last_updated_from_source_at' => '2026-05-03T00:00:00Z' ),
	'generated_page' => array( 'root' => 'acme', 'canonical_source_id' => 'docs:weak', 'source_hash' => 'weakhash' ),
	'quality_gates'  => true,
) );

uds_assert( false === $r['success'], 'weak generated page rejected' );
uds_assert( 'rejected' === $r['action'], 'action=rejected' );
uds_assert( 0 === count( $GLOBALS['__upsert_calls'] ), 'quality rejection happens before DM upsert' );
uds_assert( 0 === count( $GLOBALS['__parent_resolve_calls'] ), 'quality rejection happens before parent stubs are created' );

// ---------------------------------------------------------------------
// [1d.1] Exact generated title/path candidate updates existing page
// ---------------------------------------------------------------------

echo "\n[1d.1] Exact generated title/path candidate → post_id identity\n";
uds_reset();
$root                  = uds_make_post( 51, 'Acme', 'acme' );
$editor                = uds_make_post( 55, 'Editor', 'editor' );
$editor->post_parent   = $root->ID;
$existing              = uds_make_post( 72, 'Editor Bug Reporting', 'editor-bug-reporting' );
$existing->post_parent = $editor->ID;
$existing->post_content = 'Existing source-grounded article about editor bug reporting through GitHub and support channels.';
$GLOBALS['__resolved_parent'] = $editor->ID;
$GLOBALS['__ability_stub']    = function ( array $input ) use ( $existing ) {
	return array( 'success' => true, 'action' => 'updated', 'post_id' => $existing->ID );
};

$r = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'          => 'Editor Bug Reporting',
	'content'        => 'This generated article explains editor bug reporting through GitHub and support channels with enough useful detail, records the source provenance, describes the generated page target, and links to https://example.com/bugs.',
	'parent'         => 'acme/editor',
	'provenance'     => array( array( 'provider' => 'docs', 'source_id' => 'different', 'url' => 'https://example.com/bugs', 'section' => 'Source section' ) ),
	'freshness'      => array( 'last_checked_at' => '2026-05-03T00:00:00Z', 'last_updated_from_source_at' => '2026-05-03T00:00:00Z' ),
	'generated_page' => array( 'root' => 'acme', 'canonical_source_id' => 'docs:different', 'source_hash' => 'differenthash' ),
	'quality_gates'  => true,
) );

uds_assert( true === $r['success'], 'exact generated candidate succeeds without PendingAction seam' );
uds_assert( 'updated' === $r['action'], 'exact generated candidate updates existing page' );
uds_assert( 1 === count( $GLOBALS['__upsert_calls'] ), 'exact candidate reaches DM upsert' );
$call = $GLOBALS['__upsert_calls'][0];
uds_assert( 72 === $call['post_id'], 'exact title/path candidate selected existing post_id' );
uds_assert( ! isset( $call['slug'] ), 'derived slug suppressed when exact candidate selects post_id' );

// ---------------------------------------------------------------------
// [1d.2] Generated target_path prevents broad root slug overwrite
// ---------------------------------------------------------------------

echo "\n[1d.2] Generated target_path overrides broad root slug\n";
uds_reset();
$root                   = uds_make_post( 51, 'Acme', 'acme' );
$hosting                = uds_make_post( 56, 'Hosting', 'hosting' );
$hosting->post_parent   = $root->ID;
$GLOBALS['__resolved_parent'] = $hosting->ID;
$GLOBALS['__ability_stub']    = function ( array $input ) use ( $hosting ) {
	$created              = uds_make_post( 74, 'Acme overview for customers', 'acme-overview-customers' );
	$created->post_parent = $hosting->ID;
	return array( 'success' => true, 'action' => 'created', 'post_id' => $created->ID );
};

$r = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'          => 'Acme overview for customers',
	'content'        => 'This generated article explains Acme hosting for customers with source-grounded detail, records the durable source relationship, describes the generated target path, and links to https://example.com/partner-managers.',
	'slug'           => 'acme',
	'provenance'     => array( array( 'provider' => 'docs', 'source_id' => 'partner-managers', 'url' => 'https://example.com/partner-managers', 'section' => 'Source section' ) ),
	'freshness'      => array( 'last_checked_at' => '2026-05-15T00:00:00Z', 'last_updated_from_source_at' => '2026-05-15T00:00:00Z' ),
	'generated_page' => array(
		'root'                => 'acme',
		'canonical_source_id' => 'docs:partner-managers',
		'source_hash'         => 'partnerhash',
		'target_path'         => 'acme/hosting/acme-overview-customers',
	),
	'quality_gates'  => true,
) );

uds_assert( true === $r['success'], 'generated target_path write succeeds' );
$call = $GLOBALS['__upsert_calls'][0];
uds_assert( 51 !== (int) ( $call['post_id'] ?? 0 ), 'broad root slug does not select root post_id' );
uds_assert( 'acme-overview-customers' === $call['slug'], 'slug rewritten from generated target_path basename' );
uds_assert( 56 === $call['parent_id'], 'parent rewritten from generated target_path parent' );

// ---------------------------------------------------------------------
// [1e] Similar generated page rejects create when PendingAction is absent
// ---------------------------------------------------------------------

echo "\n[1e] Similar generated page → reject/stage seam before create\n";
uds_reset();
$root                = uds_make_post( 51, 'Acme', 'acme' );
$editor              = uds_make_post( 55, 'Editor', 'editor' );
$editor->post_parent = $root->ID;
$existing            = uds_make_post( 72, 'Editor Bug Reporting', 'editor-bug-reporting-guidelines' );
$existing->post_parent  = $editor->ID;
$existing->post_content = 'Existing source-grounded article about editor bug reporting through GitHub and support channels.';
$related                = uds_make_post( 73, 'Editor Bug Reporting', 'reporting-editor-bugs' );
$related->post_parent   = $editor->ID;
$related->post_content  = 'Existing source-grounded article about editor bug reporting through GitHub and support channels.';
$GLOBALS['__resolved_parent'] = $editor->ID;
$GLOBALS['__ability_stub']    = function ( array $input ) {
	return array( 'success' => true, 'action' => 'created', 'post_id' => 1000 );
};

$r = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'          => 'Editor Bug Reporting',
	'content'        => 'This generated article explains editor bug reporting through GitHub and support channels with enough useful detail, records the source provenance, describes the generated page target, and links to https://example.com/bugs.',
	'parent'         => 'acme/editor',
	'provenance'     => array( array( 'provider' => 'docs', 'source_id' => 'different', 'url' => 'https://example.com/bugs', 'section' => 'Source section' ) ),
	'freshness'      => array( 'last_checked_at' => '2026-05-03T00:00:00Z', 'last_updated_from_source_at' => '2026-05-03T00:00:00Z' ),
	'generated_page' => array( 'root' => 'acme', 'canonical_source_id' => 'docs:different', 'source_hash' => 'differenthash' ),
	'quality_gates'  => true,
) );

uds_assert( false === $r['success'], 'similar generated page rejected when PendingAction seam unavailable' );
uds_assert( ! empty( $r['candidates'] ), 'similar page candidates returned' );
uds_assert( count( $r['candidates'] ) >= 2, 'ambiguous generated decision reports multiple candidates' );
uds_assert( 0 === count( $GLOBALS['__upsert_calls'] ), 'ambiguous create does not reach DM upsert' );
uds_assert( 0 === count( $GLOBALS['__parent_resolve_calls'] ), 'ambiguous create does not create parent stubs' );

// ---------------------------------------------------------------------
// [2] Updated path: explicit numeric slug routes through post_id
// ---------------------------------------------------------------------

echo "\n[2] Explicit numeric slug → post_id identity\n";
uds_reset();
$post = uds_make_post( 777, 'Tracked', 'tracked' );
$GLOBALS['__ability_stub'] = function ( array $input ) use ( $post ) {
	return array(
		'success' => true,
		'action'  => 'updated',
		'post_id' => $post->ID,
	);
};

$r = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'   => 'Tracked',
	'content' => 'Updated body.',
	'slug'    => '777',
) );

uds_assert( true === $r['success'], 'success=true' );
uds_assert( 'updated' === $r['action'], 'action=updated' );
$call = $GLOBALS['__upsert_calls'][0];
uds_assert( 777 === $call['post_id'], 'post_id=777 set from numeric slug' );
uds_assert( ! isset( $call['slug'] ), 'slug not included once post_id resolves' );

// ---------------------------------------------------------------------
// [3] no_change path: hash match → DM returns no_change → caller sees it
// ---------------------------------------------------------------------

echo "\n[3] No_change path: action propagated\n";
uds_reset();
$post = uds_make_post( 888, 'Stable', 'stable' );
$GLOBALS['__ability_stub'] = function ( array $input ) use ( $post ) {
	return array(
		'success' => true,
		'action'  => 'no_change',
		'post_id' => $post->ID,
	);
};

$r = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'   => 'Stable',
	'content' => 'Same body.',
) );

uds_assert( true === $r['success'], 'success=true' );
uds_assert( 'no_change' === $r['action'], 'action=no_change' );
uds_assert( str_contains( $r['message'], 'No change' ), 'message says "No change"' );

// ---------------------------------------------------------------------
// [4] Parent path resolution is forwarded as parent_id
// ---------------------------------------------------------------------

echo "\n[4] Multi-segment parent path → parent_id\n";
uds_reset();
$post = uds_make_post( 999, 'Nested', 'nested' );
$GLOBALS['__resolved_parent'] = 42;
$GLOBALS['__ability_stub']    = function ( array $input ) use ( $post ) {
	return array( 'success' => true, 'action' => 'created', 'post_id' => $post->ID );
};

$r = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'   => 'Nested',
	'content' => 'x',
	'parent'  => 'foo/bar/baz',
) );

uds_assert( true === $r['success'], 'success=true' );
$call = $GLOBALS['__upsert_calls'][0];
uds_assert( 42 === $call['parent_id'], 'parent_id resolved from slash path' );

// ---------------------------------------------------------------------
// [4a] Missing explicit slug path preserves requested hierarchy on create
// ---------------------------------------------------------------------

echo "\n[4a] Missing explicit slug path → create at requested parent path\n";
uds_reset();
$post = uds_make_post( 1001, 'Nested Slug Path', 'nested-slug-path' );
$GLOBALS['__resolved_parent'] = 43;
$GLOBALS['__ability_stub']    = function ( array $input ) use ( $post ) {
	$post->post_parent = (int) ( $input['parent_id'] ?? 0 );
	return array( 'success' => true, 'action' => 'created', 'post_id' => $post->ID );
};

$r = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'   => 'Nested Slug Path',
	'content' => 'x',
	'slug'    => 'personal/projects/example/nested-slug-path',
) );

uds_assert( true === $r['success'], 'success=true' );
$call = $GLOBALS['__upsert_calls'][0];
uds_assert( 'nested-slug-path' === $call['slug'], 'leaf slug forwarded from explicit path' );
uds_assert( 43 === $call['parent_id'], 'parent_id resolved from explicit path parent' );
uds_assert( array( 'personal/projects/example' ) === $GLOBALS['__parent_resolve_calls'], 'explicit path parent is resolved for create' );

// ---------------------------------------------------------------------
// [4b] Single-segment slug parent → auto-create stub
// Slug parents share auto-create semantics with slash-paths; the
// fail-fast guard only applies to numeric IDs.
// ---------------------------------------------------------------------

echo "\n[4b] Single-segment slug parent → auto-create stub\n";
uds_reset();
$post = uds_make_post( 777, 'WC Topic', 'wc-topic' );
$GLOBALS['__resolved_parent'] = 88; // Stub auto-created → returns its ID.
$GLOBALS['__ability_stub']    = function ( array $input ) use ( $post ) {
	return array( 'success' => true, 'action' => 'created', 'post_id' => $post->ID );
};

$r = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'   => 'WC Topic',
	'content' => 'x',
	'parent'  => 'woocommerce',
) );

uds_assert( true === $r['success'], 'success=true' );
$call = $GLOBALS['__upsert_calls'][0];
uds_assert( 88 === $call['parent_id'], 'single-segment slug routed through resolve_or_create_parent_path' );

// ---------------------------------------------------------------------
// [4c] Numeric ID parent that does not exist → fail-fast
// ---------------------------------------------------------------------

echo "\n[4c] Numeric ID parent that does not exist → fail-fast\n";
uds_reset();
$post = uds_make_post( 778, 'WC Topic', 'wc-topic' );
$GLOBALS['__resolved_parent'] = 88; // Would auto-create if reached — but numeric IDs skip this path.
$GLOBALS['__ability_stub']    = function ( array $input ) use ( $post ) {
	return array( 'success' => true, 'action' => 'created', 'post_id' => $post->ID );
};

$r = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'   => 'WC Topic',
	'content' => 'x',
	'parent'  => '99999', // Not in __posts — must error.
) );

uds_assert( false === $r['success'], 'success=false on missing numeric parent' );
uds_assert( str_contains( $r['message'], 'Parent not found' ), 'fail-fast message surfaced' );
uds_assert( 0 === count( $GLOBALS['__upsert_calls'] ), 'never reached underlying upsert' );

// ---------------------------------------------------------------------
// [5] Empty content: rejected before creating a public blank leaf page
// ---------------------------------------------------------------------

echo "\n[5] Empty content: rejected before creating a public blank leaf page\n";
uds_reset();
$post = uds_make_post( 1010, 'Stub', 'stub' );
$GLOBALS['__ability_stub'] = function ( array $input ) use ( $post ) {
	return array( 'success' => true, 'action' => 'created', 'post_id' => $post->ID );
};

$r = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'   => 'Stub',
	'content' => '',
) );
uds_assert( false === $r['success'], 'success=false' );
uds_assert( 'rejected' === $r['action'], 'action=rejected' );
uds_assert( str_contains( $r['message'], 'must not be blank' ), 'blank content reason surfaced' );
uds_assert( 0 === count( $GLOBALS['__upsert_calls'] ), 'blank content never reaches underlying upsert' );
uds_assert( 0 === count( $GLOBALS['__parent_resolve_calls'] ), 'blank content never creates parent stubs' );

// ---------------------------------------------------------------------
// [6] Status override forwarded
// ---------------------------------------------------------------------

echo "\n[6] Explicit status override forwarded as post_status\n";
uds_reset();
$post = uds_make_post( 1111, 'Draft', 'draft' );
$GLOBALS['__ability_stub'] = function ( array $input ) use ( $post ) {
	return array( 'success' => true, 'action' => 'created', 'post_id' => $post->ID );
};

$r = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'   => 'Draft',
	'content' => 'x',
	'status'  => 'draft',
) );
uds_assert( true === $r['success'], 'success=true' );
$call = $GLOBALS['__upsert_calls'][0];
uds_assert( 'draft' === $call['post_status'], 'post_status=draft forwarded' );

// ---------------------------------------------------------------------
// [7] DM unavailable: structured error, not a fatal
// ---------------------------------------------------------------------

echo "\n[7] DM upsert-post missing: direct WordPress write\n";
uds_reset();
$GLOBALS['__ability_stub']  = null;  // Simulates wp_get_ability() returning null.
$GLOBALS['__direct_writes'] = array();

$r = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'   => 'Lonely',
	'content' => 'No DM.',
) );
uds_assert( true === $r['success'], 'success=true without the DM upsert-post ability' );
uds_assert( 'created' === ( $r['action'] ?? '' ), 'direct write reports created' );
uds_assert( 1 === count( $GLOBALS['__direct_writes'] ), 'exactly one direct wp_insert_post write' );
uds_assert( 'wiki' === $GLOBALS['__direct_writes'][0]['post_type'] && 'No DM.' === $GLOBALS['__direct_writes'][0]['post_content'], 'markdown stored verbatim on the wiki CPT' );
uds_assert( hash( 'sha256', 'No DM.' ) === ( $GLOBALS['__direct_writes'][0]['meta_input']['_datamachine_content_hash'] ?? '' ), 'content hash meta kept for dedupe' );
uds_assert( array() === $GLOBALS['__upsert_calls'], 'no delegation attempted' );

// ---------------------------------------------------------------------
// [8] DM error: surfaced cleanly
// ---------------------------------------------------------------------

echo "\n[8] DM upsert-post returns success=false: surfaced\n";
uds_reset();
$GLOBALS['__ability_stub'] = function ( array $input ) {
	return array( 'success' => false, 'error' => 'invalid post_type' );
};

$r = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'   => 'Bad',
	'content' => 'x',
) );
uds_assert( false === $r['success'], 'success=false propagated' );
uds_assert( 'invalid post_type' === $r['message'], 'error message propagated verbatim' );

// ---------------------------------------------------------------------
// [8b] Malformed delegated results are unknown and unsafe to replay
// ---------------------------------------------------------------------

echo "\n[8b] DM upsert-post returns no usable result: unknown outcome\n";
foreach ( array( null, false, 'not-an-array' ) as $malformed_result ) {
	uds_reset();
	$GLOBALS['__ability_stub'] = static function ( array $input ) use ( $malformed_result ) {
		return $malformed_result;
	};

	$r = Intelligence_Wiki_Upsert_Ability::execute( array(
		'title'   => 'Unknown result',
		'content' => 'x',
	) );
	uds_assert( false === $r['success'] && 'unknown' === $r['outcome'] && false === $r['retry_safe'], 'malformed delegated result is unknown and not retry-safe' );
	uds_assert( 'intelligence_wiki_mutation_unknown' === $r['error_code'], 'malformed delegated result gets the unknown mutation code' );
}

// ---------------------------------------------------------------------
// [9] A metadata write after primary persistence has an unknown outcome
// ---------------------------------------------------------------------

echo "\n[9] Provenance post-effect uncertainty is surfaced\n";
uds_reset();
$post = uds_make_post( 1200, 'Metadata target', 'metadata-target' );
$GLOBALS['__ability_stub'] = function ( array $input ) use ( $post ) {
	return array( 'success' => true, 'action' => 'created', 'post_id' => $post->ID );
};
$GLOBALS['__meta_write_result'] = false;
$r = Intelligence_Wiki_Upsert_Ability::execute( array(
	'title'      => 'Metadata target',
	'content'    => 'Persisted article body.',
	'provenance' => array( array( 'provider' => 'docs', 'source_id' => 'metadata-failure' ) ),
) );
uds_assert( false === $r['success'] && 'unknown' === $r['outcome'] && false === $r['retry_safe'], 'post-effect failure makes the upsert outcome unknown' );
uds_assert( 'provenance' === $r['operation'] && true === $r['recovery_required'], 'post-effect failure names the recovery operation' );
uds_assert( 'intelligence_wiki_metadata_write_unknown' === $r['error_code'], 'post-effect failure preserves metadata uncertainty code' );

// ---------------------------------------------------------------------
// [10] Missing title / content rejected upfront (no DM call)
// ---------------------------------------------------------------------

echo "\n[10] Missing required input → reject before delegation\n";
uds_reset();
$GLOBALS['__ability_stub'] = function ( array $input ) {
	return array( 'success' => true, 'action' => 'created', 'post_id' => 1 );
};

$r = Intelligence_Wiki_Upsert_Ability::execute( array( 'content' => 'no title' ) );
uds_assert( false === $r['success'], 'no title → success=false' );
uds_assert( 0 === count( $GLOBALS['__upsert_calls'] ), 'no DM call made' );

$r = Intelligence_Wiki_Upsert_Ability::execute( array( 'title' => 'no content' ) );
uds_assert( false === $r['success'], 'no content → success=false' );
uds_assert( 0 === count( $GLOBALS['__upsert_calls'] ), 'still no DM call made' );

echo "\n=== upsert-delegation-smoke: ALL PASS ===\n";
