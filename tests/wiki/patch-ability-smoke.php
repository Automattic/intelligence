<?php
/**
 * Smoke tests for Intelligence_Wiki_Patch_Ability.
 *
 * Exercises the ability's uniqueness contract, str_replace semantics,
 * and idempotency-as-error guarantee without booting WordPress. The WP
 * side (wp_update_post, get_post, post_content ←→ markdown conversion)
 * is stubbed with minimal fakes so we can assert:
 *   - blank slug / missing find / empty find / missing replace return
 *     structured errors with the right messages
 *   - non-existent identifier returns the resolver's WP_Error message
 *   - zero-match returns { success:false, occurrences:0 }
 *   - multi-match returns { success:false, occurrences:N } with the
 *     count in the message
 *   - single-match single-replace writes the merged body back
 *   - empty replace deletes the match without erroring
 *   - running the same patch a second time becomes zero-match (proves
 *     there is no silent no-op path)
 *   - multi-line find matches literally across "\n" (proves str_replace
 *     is used, not preg_replace)
 *   - article shape is returned on success
 *
 *   php tests/wiki/patch-ability-smoke.php
 *
 * Pure PHP, no PHPUnit. Matches the lightweight style of
 * tests/wiki/append-ability-smoke.php.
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

$GLOBALS['__posts'] = array();

if ( ! function_exists( 'get_post' ) ) {
	function get_post( $id ) {
		return $GLOBALS['__posts'][ (int) $id ] ?? null;
	}
}
if ( ! function_exists( 'get_posts' ) ) {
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
require_once dirname( __DIR__, 1 ) . '/../inc/abilities/wiki/class-wiki-patch-ability.php';

function intel_assert( bool $cond, string $message ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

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

echo "=== wiki patch-ability-smoke ===\n";

// -----------------------------------------------------------------
echo "\n[1] missing slug\n";
$r = Intelligence_Wiki_Patch_Ability::execute( array( 'find' => 'x', 'replace' => 'y' ) );
intel_assert( false === $r['success'], 'success=false' );
intel_assert( str_contains( $r['message'], 'Slug' ), 'message mentions slug' );

// -----------------------------------------------------------------
echo "\n[2] missing find key\n";
$r = Intelligence_Wiki_Patch_Ability::execute( array( 'slug' => '1', 'replace' => 'y' ) );
intel_assert( false === $r['success'], 'success=false' );
intel_assert( str_contains( $r['message'], '`find`' ), 'message mentions find' );

// -----------------------------------------------------------------
echo "\n[3] empty find string\n";
$r = Intelligence_Wiki_Patch_Ability::execute( array( 'slug' => '1', 'find' => '', 'replace' => 'y' ) );
intel_assert( false === $r['success'], 'success=false' );
intel_assert( str_contains( $r['message'], 'empty' ), 'message mentions empty' );

// -----------------------------------------------------------------
echo "\n[4] missing replace key\n";
$r = Intelligence_Wiki_Patch_Ability::execute( array( 'slug' => '1', 'find' => 'x' ) );
intel_assert( false === $r['success'], 'success=false' );
intel_assert( str_contains( $r['message'], '`replace`' ), 'message mentions replace' );

// -----------------------------------------------------------------
echo "\n[5] unresolvable slug propagates resolver error\n";
$r = Intelligence_Wiki_Patch_Ability::execute( array( 'slug' => 'no-such-slug', 'find' => 'x', 'replace' => 'y' ) );
intel_assert( false === $r['success'], 'success=false' );
intel_assert( str_contains( $r['message'], 'not found' ), 'resolver error propagated' );

// -----------------------------------------------------------------
echo "\n[6] zero-match — occurrences=0\n";
$id = seed_post( 201, 'alpha beta gamma' );
$r  = Intelligence_Wiki_Patch_Ability::execute( array( 'slug' => (string) $id, 'find' => 'delta', 'replace' => 'omega' ) );
intel_assert( false === $r['success'], 'success=false' );
intel_assert( isset( $r['occurrences'] ) && 0 === $r['occurrences'], 'occurrences=0' );
intel_assert( str_contains( $r['message'], 'not found' ), 'message mentions not found' );
intel_assert( 'alpha beta gamma' === $GLOBALS['__posts'][ $id ]->post_content, 'content unchanged' );

// -----------------------------------------------------------------
echo "\n[7] multi-match — occurrences=N with count in message\n";
$id = seed_post( 202, "foo bar foo baz foo" );
$r  = Intelligence_Wiki_Patch_Ability::execute( array( 'slug' => (string) $id, 'find' => 'foo', 'replace' => 'qux' ) );
intel_assert( false === $r['success'], 'success=false' );
intel_assert( isset( $r['occurrences'] ) && 3 === $r['occurrences'], 'occurrences=3' );
intel_assert( str_contains( $r['message'], '3 times' ), 'message includes the count' );
intel_assert( "foo bar foo baz foo" === $GLOBALS['__posts'][ $id ]->post_content, 'content unchanged' );

// -----------------------------------------------------------------
echo "\n[8] successful single-match\n";
$id = seed_post( 203, "line one\nline two\nline three" );
$r  = Intelligence_Wiki_Patch_Ability::execute( array( 'slug' => (string) $id, 'find' => 'line two', 'replace' => 'LINE TWO!' ) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( 1 === $r['replaced'], 'replaced=1' );
intel_assert( "line one\nLINE TWO!\nline three" === $GLOBALS['__posts'][ $id ]->post_content, 'content updated' );

// -----------------------------------------------------------------
echo "\n[9] empty replace deletes matched text\n";
$id = seed_post( 204, "keep this <DELETE ME> keep that" );
$r  = Intelligence_Wiki_Patch_Ability::execute( array( 'slug' => (string) $id, 'find' => ' <DELETE ME>', 'replace' => '' ) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( 'keep this keep that' === $GLOBALS['__posts'][ $id ]->post_content, 'matched text removed' );

// -----------------------------------------------------------------
echo "\n[10] idempotency proof — second identical patch returns zero-match\n";
$id = seed_post( 205, 'unique marker here' );
$r1 = Intelligence_Wiki_Patch_Ability::execute( array( 'slug' => (string) $id, 'find' => 'unique marker', 'replace' => 'MARKER' ) );
intel_assert( true === $r1['success'], 'first patch succeeds' );
intel_assert( 'MARKER here' === $GLOBALS['__posts'][ $id ]->post_content, 'first patch applied' );
$r2 = Intelligence_Wiki_Patch_Ability::execute( array( 'slug' => (string) $id, 'find' => 'unique marker', 'replace' => 'MARKER' ) );
intel_assert( false === $r2['success'], 'second patch fails' );
intel_assert( 0 === $r2['occurrences'], 'second patch is zero-match — no silent no-op' );

// -----------------------------------------------------------------
echo "\n[11] multi-line find matches literally across \\n\n";
$id = seed_post( 206, "before\n## Heading\nbody line\nafter" );
$r  = Intelligence_Wiki_Patch_Ability::execute( array(
	'slug'    => (string) $id,
	'find'    => "## Heading\nbody line",
	'replace' => "## Heading\nNEW BODY",
) );
intel_assert( true === $r['success'], 'multi-line find matched' );
intel_assert( "before\n## Heading\nNEW BODY\nafter" === $GLOBALS['__posts'][ $id ]->post_content, 'multi-line replacement applied' );

// -----------------------------------------------------------------
echo "\n[12] article shape returned on success\n";
$id = seed_post( 207, 'abc', 'My Article' );
$r  = Intelligence_Wiki_Patch_Ability::execute( array( 'slug' => (string) $id, 'find' => 'abc', 'replace' => 'xyz' ) );
intel_assert( isset( $r['article']['id'] ) && $id === $r['article']['id'], 'article.id matches' );
intel_assert( 'My Article' === $r['article']['title'], 'article.title matches' );

echo "\n=== patch-ability-smoke: ALL PASS ===\n";
