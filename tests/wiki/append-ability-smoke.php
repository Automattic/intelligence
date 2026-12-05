<?php
/**
 * Smoke tests for Intelligence_Wiki_Append_Ability.
 *
 * Exercises the ability's input validation + merge logic without booting
 * WordPress. The WP side (wp_update_post, get_post, post_content ←→
 * markdown conversion) is stubbed with minimal fakes so we can assert:
 *   - blank-slug / missing-content / empty-content all return structured
 *     errors with the right messages
 *   - non-existent identifier returns the resolver's WP_Error message
 *   - append to empty article uses ltrim semantics (no leading separator)
 *   - append to non-empty article joins with the separator
 *   - custom separator is honored
 *   - extra trailing/leading newlines on either side do not stack
 *   - appended_chars reflects the raw input length, not the post-join
 *     length
 *
 *   php tests/wiki/append-ability-smoke.php
 *
 * Pure PHP, no PHPUnit. Matches the lightweight style of
 * tests/read/ref-parser-smoke.php.
 *
 * @package Intelligence\Tests
 * @since   0.11.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

// ---------------------------------------------------------------------
// WP stubs. Minimal fakes; the ability only reaches for a handful of
// WP functions + two helper classes from the plugin.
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
		public string $post_title = '';
		public string $post_name = '';
		public string $post_status = 'publish';
		public int $post_parent = 0;
		public string $post_content = '';
		public string $post_modified = '2026-04-24 00:00:00';
	}
}

// In-memory post table used by the stubs below.
$GLOBALS['__posts'] = array();

if ( ! function_exists( 'get_post' ) ) {
	function get_post( $id ) {
		return $GLOBALS['__posts'][ (int) $id ] ?? null;
	}
}
if ( ! function_exists( 'get_posts' ) ) {
	// Only used by Intelligence_Wiki_Helpers::resolve_article_id for
	// slug lookups; we don't exercise that path here (we pass numeric
	// IDs everywhere), so a no-op is safe.
	function get_posts( $args ) { return array(); }
}
if ( ! function_exists( 'wp_update_post' ) ) {
	function wp_update_post( $data, $wp_error = false ) {
		$id = (int) ( $data['ID'] ?? 0 );
		if ( ! isset( $GLOBALS['__posts'][ $id ] ) ) {
			return $wp_error ? new WP_Error( 'not_found', "No post {$id}" ) : 0;
		}
		if ( array_key_exists( 'post_content', $data ) ) {
			$GLOBALS['__posts'][ $id ]->post_content = (string) $data['post_content'];
		}
		return $id;
	}
}

// Stand-ins for the two plugin helpers the ability uses.
if ( ! class_exists( 'Intelligence_Wiki_Helpers' ) ) {
	class Intelligence_Wiki_Helpers {
		public static function resolve_article_id( string $identifier ) {
			if ( is_numeric( $identifier ) ) {
				$id = (int) $identifier;
				if ( isset( $GLOBALS['__posts'][ $id ] ) ) {
					return $id;
				}
				return new WP_Error( 'not_found', "No wiki article with ID {$identifier}." );
			}
			return new WP_Error( 'not_found', "Wiki article not found: {$identifier}" );
		}
		public static function format_article( $post ): array {
			return array(
				'id'       => $post->ID,
				'title'    => $post->post_title,
				'slug'     => $post->post_name,
				'path'     => $post->post_name,
				'modified' => $post->post_modified,
			);
		}
	}
}
// Minimal base stand-in: direct wiki writes need no orchestration adapter.
if ( ! class_exists( 'Intelligence_Wiki_Ability_Base' ) ) {
	abstract class Intelligence_Wiki_Ability_Base {
	}
}
require_once dirname( __DIR__, 1 ) . '/../inc/abilities/wiki/class-wiki-append-ability.php';

function intel_assert( bool $cond, string $message ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

/**
 * Seed a fake post and return its ID.
 */
function seed_post( int $id, string $content, string $title = 'Test Article' ): int {
	$p                = new WP_Post();
	$p->ID            = $id;
	$p->post_title    = $title;
	$p->post_name     = 'test-' . $id;
	$p->post_content  = $content;
	$p->post_modified = '2026-04-24 00:00:00';
	$GLOBALS['__posts'][ $id ] = $p;
	return $id;
}

echo "=== wiki append-ability-smoke ===\n";

// -----------------------------------------------------------------
echo "\n[1] missing slug\n";
$r = Intelligence_Wiki_Append_Ability::execute( array( 'content' => 'x' ) );
intel_assert( false === $r['success'], 'success=false' );
intel_assert( str_contains( $r['message'], 'Slug' ), 'message mentions slug' );

// -----------------------------------------------------------------
echo "\n[2] missing content key\n";
$r = Intelligence_Wiki_Append_Ability::execute( array( 'slug' => '1' ) );
intel_assert( false === $r['success'], 'success=false' );
intel_assert( str_contains( $r['message'], 'required' ), 'message mentions required' );

// -----------------------------------------------------------------
echo "\n[3] empty content string\n";
$r = Intelligence_Wiki_Append_Ability::execute( array( 'slug' => '1', 'content' => '' ) );
intel_assert( false === $r['success'], 'success=false' );
intel_assert( str_contains( $r['message'], 'empty' ), 'message mentions empty' );

// -----------------------------------------------------------------
echo "\n[4] unresolvable slug propagates resolver error\n";
$r = Intelligence_Wiki_Append_Ability::execute( array( 'slug' => 'no-such-slug', 'content' => 'x' ) );
intel_assert( false === $r['success'], 'success=false' );
intel_assert( str_contains( $r['message'], 'not found' ), 'resolver error propagated' );

// -----------------------------------------------------------------
echo "\n[5] append to empty article — no leading separator\n";
$id = seed_post( 101, '' );
$r  = Intelligence_Wiki_Append_Ability::execute( array( 'slug' => (string) $id, 'content' => "new body" ) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( 'new body' === $GLOBALS['__posts'][ $id ]->post_content, 'empty+append = addition verbatim' );
intel_assert( 8 === $r['appended_chars'], 'appended_chars = strlen(content)' );

// -----------------------------------------------------------------
echo "\n[6] append to non-empty article uses default separator (blank line)\n";
$id = seed_post( 102, 'existing body' );
$r  = Intelligence_Wiki_Append_Ability::execute( array( 'slug' => (string) $id, 'content' => 'added' ) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( "existing body\n\nadded" === $GLOBALS['__posts'][ $id ]->post_content, 'joined with "\\n\\n"' );

// -----------------------------------------------------------------
echo "\n[7] custom separator honored\n";
$id = seed_post( 103, 'a' );
$r  = Intelligence_Wiki_Append_Ability::execute( array(
	'slug'      => (string) $id,
	'content'   => 'b',
	'separator' => ' | ',
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( 'a | b' === $GLOBALS['__posts'][ $id ]->post_content, 'custom separator used' );

// -----------------------------------------------------------------
echo "\n[8] trailing/leading newlines do not stack\n";
$id = seed_post( 104, "body\n\n\n" );
$r  = Intelligence_Wiki_Append_Ability::execute( array(
	'slug'    => (string) $id,
	'content' => "\n\nnew",
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( "body\n\nnew" === $GLOBALS['__posts'][ $id ]->post_content, 'trimmed join — no newline pileup' );

// -----------------------------------------------------------------
echo "\n[9] appended_chars uses raw input length, not post-join length\n";
$id      = seed_post( 105, 'x' );
$payload = "\n\nthis has extra newlines\n\n";
$r       = Intelligence_Wiki_Append_Ability::execute( array(
	'slug'    => (string) $id,
	'content' => $payload,
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( strlen( $payload ) === $r['appended_chars'], 'appended_chars counts raw bytes of input' );

// -----------------------------------------------------------------
echo "\n[10] article shape returned on success\n";
$id = seed_post( 106, '', 'My Article' );
$r  = Intelligence_Wiki_Append_Ability::execute( array( 'slug' => (string) $id, 'content' => 'hi' ) );
intel_assert( isset( $r['article']['id'] ) && $id === $r['article']['id'], 'article.id matches' );
intel_assert( 'My Article' === $r['article']['title'], 'article.title matches' );

echo "\n=== append-ability-smoke: ALL PASS ===\n";
