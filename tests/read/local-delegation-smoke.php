<?php
/**
 * Smoke test for Intelligence_Read_Local wiki delegation.
 *
 * Verifies the envelope shape when the wiki ability returns a success
 * payload. Uses a minimal WP_Ability stub — we care about the reshape
 * path, not the real ability internals (those are covered by the wiki
 * ability's own CLI/REST tests).
 *
 *   php tests/read/local-delegation-smoke.php
 *
 * @package Intelligence\Tests
 * @since 0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

// WP stubs.
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $_hook, $value ) { return $value; }
}
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) { return parse_url( $url, $component ); }
}
if ( ! function_exists( 'home_url' ) ) {
	function home_url() { return 'http://example.test'; }
}
if ( ! function_exists( 'wp_http_validate_url' ) ) {
	function wp_http_validate_url( $url ) { return filter_var( $url, FILTER_VALIDATE_URL ); }
}
if ( ! function_exists( 'get_permalink' ) ) {
	function get_permalink( $id ) { return 'http://example.test/wiki/slug-' . (int) $id . '/'; }
}
if ( ! function_exists( 'url_to_postid' ) ) {
	function url_to_postid( $url ) { return $GLOBALS['__url_to_postid'][ $url ] ?? 0; }
}
if ( ! function_exists( 'get_post' ) ) {
	function get_post( $id ) { return $GLOBALS['__posts'][ $id ] ?? null; }
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $v ) { return $v instanceof WP_Error; }
}
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		/** @var string */
		private $message;
		public function __construct( $message = 'stub error' ) { $this->message = (string) $message; }
		public function get_error_message() { return $this->message; }
	}
}
if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public $post_type = '';
		public $post_name = '';
	}
}

// Stub WP_Ability — the invoker checks `instanceof WP_Ability`, so the
// test doubles must extend this base. Mirrors core's contract: a public
// `execute()` accepting a single payload argument.
if ( ! class_exists( 'WP_Ability' ) ) {
	class WP_Ability {
		/** @var callable|null */
		protected $execute_callback;
		public function execute( $input = null ) { return null; }
	}
}

// Ability-registry stub. A single global map of slug → WP_Ability.
$GLOBALS['__abilities'] = array();
$GLOBALS['__posts'] = array();
$GLOBALS['__url_to_postid'] = array();
$GLOBALS['__wiki_read_inputs'] = array();
if ( ! function_exists( 'wp_get_ability' ) ) {
	function wp_get_ability( string $slug ) {
		return $GLOBALS['__abilities'][ $slug ] ?? null;
	}
}

// Test stand-in for a WP_Ability instance.
class FakeAbility extends WP_Ability {
	public function __construct( callable $fn ) { $this->execute_callback = $fn; }
	public function execute( $input = null ) { return new WP_Error( 'permission denied' ); }
}

// Full Data Machine profile: these paths exercise Data Machine delegation.
if ( ! defined( 'DATAMACHINE_VERSION' ) ) {
	define( 'DATAMACHINE_VERSION', 'test' );
}
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-runtime-capabilities.php';
require_once dirname( __DIR__, 1 ) . '/../inc/ability/class-intelligence-ability-invoker.php';
require_once dirname( __DIR__, 1 ) . '/../inc/read/class-intelligence-read-envelope.php';
require_once dirname( __DIR__, 1 ) . '/../inc/read/class-intelligence-read-ref-parser.php';
require_once dirname( __DIR__, 1 ) . '/../inc/read/class-intelligence-read-local.php';

function intel_assert( bool $cond, string $message ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

echo "=== local-delegation-smoke ===\n";

echo "\n[1] wiki: delegation returns envelope\n";
$wiki_read_success = function ( array $input ) {
	$GLOBALS['__wiki_read_inputs'][] = $input;
	// Per-verb ability no longer takes an `action` param; `slug` is required.
	if ( empty( $input['slug'] ) ) {
		return array( 'success' => false, 'message' => 'slug required' );
	}
	return array(
		'success' => true,
		'article' => array(
			'id'           => 123,
			'slug'         => (string) $input['slug'],
			'title'        => 'Some Article',
			'content'      => '# Heading\n\nBody content.',
			'modified'     => '2026-04-22 12:00:00',
			'path'         => 'parent/' . (string) $input['slug'],
			'parent_id'    => 11,
			'parent_title' => 'Parent',
			'status'       => 'publish',
			'children'     => array(
				array( 'id' => 124, 'title' => 'Child', 'slug' => 'child' ),
			),
		),
	);
};
$GLOBALS['__abilities']['intelligence/wiki-read'] = new FakeAbility( $wiki_read_success );
Intelligence_Ability_Invoker::register_internal_callback( 'intelligence/wiki-read', $wiki_read_success );

$parsed = Intelligence_Read_Ref_Parser::parse( 'wiki:my-article' );
$env    = Intelligence_Read_Local::read( $parsed );

intel_assert( true === $env['success'], 'success=true' );
intel_assert( 'wiki' === $env['resolved']['source'], 'source=wiki' );
intel_assert( 'my-article' === $env['resolved']['id'], 'id=my-article' );
intel_assert( 'local' === $env['resolved']['via'], 'via=local' );
intel_assert( 'intelligence/wiki-read' === $env['resolved']['tool'], 'tool=intelligence/wiki-read' );
intel_assert( 'Some Article' === $env['title'], 'title carried' );
intel_assert( str_starts_with( $env['body'], '# Heading' ), 'body carried' );
intel_assert( 'markdown' === $env['body_format'], 'body_format=markdown' );
intel_assert( 1 === count( $env['children'] ), 'children carried' );
intel_assert( 'parent/my-article' === $env['metadata']['path'], 'path in metadata' );

echo "\n[2] search-emitted nested wiki URL preserves ID-resolved hierarchy\n";
$search_result = array( 'permalink' => 'http://example.test/wiki/acme/wp-build/?view=full#overview' );
$post = new WP_Post();
$post->post_type = 'wiki';
$post->post_name = 'wp-build';
$GLOBALS['__posts'][ 987 ] = $post;
$GLOBALS['__url_to_postid'][ $search_result['permalink'] ] = 987;
$parsed = Intelligence_Read_Ref_Parser::parse( $search_result['permalink'] );
$env    = Intelligence_Read_Local::read( $parsed );
intel_assert( true === $env['success'], 'ID-resolved hierarchical local URL succeeds' );
intel_assert( 'acme/wp-build' === $env['resolved']['id'], 'ID-resolved URL retains its wiki-relative path instead of its terminal post_name' );
$last_wiki_read_input = end( $GLOBALS['__wiki_read_inputs'] );
intel_assert( 'acme/wp-build' === $last_wiki_read_input['slug'], 'ID-resolved URL passes the full path to wiki-read' );

echo "\n[3] unresolved nested wiki URL retains its fallback hierarchy\n";
$parsed = Intelligence_Read_Ref_Parser::parse( 'http://example.test/wiki/acme/wp-build/' );
$env    = Intelligence_Read_Local::read( $parsed );
intel_assert( true === $env['success'], 'fallback hierarchical local URL succeeds' );
intel_assert( 'acme/wp-build' === $env['resolved']['id'], 'fallback URL retains its wiki-relative path' );
$last_wiki_read_input = end( $GLOBALS['__wiki_read_inputs'] );
intel_assert( 'acme/wp-build' === $last_wiki_read_input['slug'], 'fallback URL passes the full path to wiki-read' );

echo "\n[4] flat local wiki URL retains its slug identity\n";
$parsed = Intelligence_Read_Ref_Parser::parse( 'http://example.test/wiki/architecture/' );
$env    = Intelligence_Read_Local::read( $parsed );
intel_assert( true === $env['success'], 'flat local URL succeeds' );
intel_assert( 'architecture' === $env['resolved']['id'], 'flat local URL retains its slug' );

echo "\n[5] traversal paths and resolved non-wiki posts remain isolated\n";
$before_inputs = count( $GLOBALS['__wiki_read_inputs'] );
$parsed = Intelligence_Read_Ref_Parser::parse( 'http://example.test/wiki/acme/%2e%2e/private/' );
$env    = Intelligence_Read_Local::read( $parsed );
intel_assert( false === $env['success'], 'traversal-shaped wiki URL is not dispatched' );
intel_assert( $before_inputs === count( $GLOBALS['__wiki_read_inputs'] ), 'traversal-shaped wiki URL does not call wiki-read' );
$post = new WP_Post();
$post->post_type = 'page';
$post->post_name = 'wp-build';
$GLOBALS['__posts'][ 988 ] = $post;
$GLOBALS['__url_to_postid']['http://example.test/wiki/acme/wp-build/'] = 988;
$parsed = Intelligence_Read_Ref_Parser::parse( 'http://example.test/wiki/acme/wp-build/' );
$env    = Intelligence_Read_Local::read( $parsed );
intel_assert( false === $env['success'], 'non-wiki post resolution is not reinterpreted as wiki' );
intel_assert( $before_inputs === count( $GLOBALS['__wiki_read_inputs'] ), 'non-wiki post resolution does not call wiki-read' );

echo "\n[6] non-wiki local URL remains unmatched\n";
$parsed = Intelligence_Read_Ref_Parser::parse( 'http://example.test/about/' );
$env    = Intelligence_Read_Local::read( $parsed );
intel_assert( false === $env['success'], 'non-wiki local URL is not dispatched as wiki' );
intel_assert( 'No local post matched this URL.' === $env['error'], 'non-wiki local URL retains the no-match error' );

echo "\n[7] wiki: ability-not-found → per-ref error envelope\n";
$wiki_read_missing = function ( array $_in ) {
	return array( 'success' => false, 'message' => 'Article not found.' );
};
$GLOBALS['__abilities']['intelligence/wiki-read'] = new FakeAbility( $wiki_read_missing );
Intelligence_Ability_Invoker::register_internal_callback( 'intelligence/wiki-read', $wiki_read_missing );

$parsed = Intelligence_Read_Ref_Parser::parse( 'wiki:missing' );
$env    = Intelligence_Read_Local::read( $parsed );

intel_assert( false === $env['success'], 'success=false' );
intel_assert( 'Article not found.' === $env['error'], 'error message passed through' );
intel_assert( 'wiki' === $env['resolved']['source'], 'source still reported' );
intel_assert( 'local' === $env['resolved']['via'], 'via=local' );

echo "\n[8] wiki: WP_Error from ability surfaces as envelope error\n";
$wiki_read_error = function ( array $_in ) {
	return new WP_Error();
};
$GLOBALS['__abilities']['intelligence/wiki-read'] = new FakeAbility( $wiki_read_error );
Intelligence_Ability_Invoker::register_internal_callback( 'intelligence/wiki-read', $wiki_read_error );

$parsed = Intelligence_Read_Ref_Parser::parse( 'wiki:forbidden' );
$env    = Intelligence_Read_Local::read( $parsed );
intel_assert( false === $env['success'], 'WP_Error → success=false' );
intel_assert( 'stub error' === $env['error'], 'WP_Error message surfaced' );

echo "\n[9] unknown local source\n";
$parsed = array(
	'kind'   => Intelligence_Read_Ref_Parser::KIND_LOCAL_REF,
	'ref'    => 'foo:bar',
	'source' => 'foo',
	'id'     => 'bar',
	'url'    => '',
	'error'  => '',
);
$env = Intelligence_Read_Local::read( $parsed );
intel_assert( false === $env['success'], 'unknown local source rejected' );
intel_assert( str_contains( $env['error'], 'foo' ), 'error names the unknown source' );

echo "\n[10] memory: unavailable (no DM) returns graceful error\n";
unset( $GLOBALS['__abilities']['datamachine/get-agent-memory'] );
$parsed = Intelligence_Read_Ref_Parser::parse( 'memory:MEMORY.md' );
$env    = Intelligence_Read_Local::read( $parsed );
intel_assert( false === $env['success'], 'memory unavailable → error' );
intel_assert( str_contains( $env['error'], 'Ability `datamachine/get-agent-memory` is not registered.' ), 'ability-not-registered message is surfaced' );

echo "\nAll local-delegation smoke tests passed.\n";
