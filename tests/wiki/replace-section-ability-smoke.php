<?php
/**
 * Smoke tests for Intelligence_Wiki_Replace_Section_Ability.
 *
 * Exercises the line-scanning boundary logic, uniqueness contract,
 * and heading-match strictness without booting WordPress. The WP
 * side (wp_update_post, get_post, post_content ←→ markdown conversion)
 * is stubbed with minimal fakes so we can assert:
 *   - missing slug / missing heading / missing # markers / missing content
 *     return structured errors with the right messages
 *   - unresolvable slug propagates the resolver error
 *   - zero-match heading returns { success:false, occurrences:0 }
 *   - multi-match heading returns { success:false, occurrences:N }
 *   - section terminator at EOF (no following heading)
 *   - section terminator at next same-level heading
 *   - section terminator at next higher-level heading
 *   - lower-level headings inside the section are preserved (not
 *     treated as terminators)
 *   - empty content leaves just the heading line
 *   - section_start_line / section_end_line / replaced_lines math
 *   - CRLF tolerance — fixture with \r\n still matches a heading
 *     passed without \r
 *   - idempotency — same replace-section twice succeeds both times
 *     (content replaced with itself)
 *
 *   php tests/wiki/replace-section-ability-smoke.php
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
// WP stubs — same shape as patch-ability-smoke.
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
// Load the base class first — the verb now extends it.
require_once dirname( __DIR__, 1 ) . '/../inc/abilities/wiki/class-wiki-ability-base.php';
require_once dirname( __DIR__, 1 ) . '/../inc/abilities/wiki/class-wiki-replace-section-ability.php';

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

echo "=== wiki replace-section-ability-smoke ===\n";

// -----------------------------------------------------------------
echo "\n[1] missing slug\n";
$r = Intelligence_Wiki_Replace_Section_Ability::execute( array( 'heading' => '## X', 'content' => '' ) );
intel_assert( false === $r['success'], 'success=false' );
intel_assert( str_contains( $r['message'], 'Slug' ), 'message mentions slug' );

// -----------------------------------------------------------------
echo "\n[2] missing heading key\n";
$r = Intelligence_Wiki_Replace_Section_Ability::execute( array( 'slug' => '1', 'content' => '' ) );
intel_assert( false === $r['success'], 'success=false' );
intel_assert( str_contains( $r['message'], '`heading`' ), 'message mentions heading' );

// -----------------------------------------------------------------
echo "\n[3] heading missing # markers is rejected\n";
$r = Intelligence_Wiki_Replace_Section_Ability::execute( array( 'slug' => '1', 'heading' => 'People', 'content' => '' ) );
intel_assert( false === $r['success'], 'success=false' );
intel_assert( str_contains( $r['message'], '`#` level markers' ), 'message mentions level markers' );

// -----------------------------------------------------------------
echo "\n[4] missing content key\n";
$r = Intelligence_Wiki_Replace_Section_Ability::execute( array( 'slug' => '1', 'heading' => '## X' ) );
intel_assert( false === $r['success'], 'success=false' );
intel_assert( str_contains( $r['message'], '`content`' ), 'message mentions content' );

// -----------------------------------------------------------------
echo "\n[5] unresolvable slug propagates resolver error\n";
$r = Intelligence_Wiki_Replace_Section_Ability::execute( array( 'slug' => 'no-such-slug', 'heading' => '## X', 'content' => '' ) );
intel_assert( false === $r['success'], 'success=false' );
intel_assert( str_contains( $r['message'], 'not found' ), 'resolver error propagated' );

// -----------------------------------------------------------------
echo "\n[6] zero-match heading\n";
$id = seed_post( 301, "# Doc\n\n## A\nalpha\n\n## B\nbeta" );
$r  = Intelligence_Wiki_Replace_Section_Ability::execute( array( 'slug' => (string) $id, 'heading' => '## Missing', 'content' => 'new' ) );
intel_assert( false === $r['success'], 'success=false' );
intel_assert( 0 === $r['occurrences'], 'occurrences=0' );
intel_assert( str_contains( $r['message'], 'not found' ), 'message mentions not found' );

// -----------------------------------------------------------------
echo "\n[7] multi-match heading\n";
$id = seed_post( 302, "## Same\none\n## Same\ntwo\n## Same\nthree" );
$r  = Intelligence_Wiki_Replace_Section_Ability::execute( array( 'slug' => (string) $id, 'heading' => '## Same', 'content' => 'x' ) );
intel_assert( false === $r['success'], 'success=false' );
intel_assert( 3 === $r['occurrences'], 'occurrences=3' );
intel_assert( str_contains( $r['message'], '3 times' ), 'message includes count' );

// -----------------------------------------------------------------
echo "\n[8] boundary at EOF\n";
// Section is the last one — replacement must reach end of file.
$id = seed_post( 303, "# Doc\n\n## A\nalpha\n\n## B\nbeta body\nmore beta" );
$r  = Intelligence_Wiki_Replace_Section_Ability::execute( array(
	'slug'    => (string) $id,
	'heading' => '## B',
	'content' => "NEW BETA",
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( "# Doc\n\n## A\nalpha\n\n## B\nNEW BETA" === $GLOBALS['__posts'][ $id ]->post_content, 'EOF terminator replaced through end of file' );

// -----------------------------------------------------------------
echo "\n[9] boundary at next same-level heading\n";
$id = seed_post( 304, "## A\nalpha body\nmore alpha\n\n## B\nbeta body\n\n## C\ngamma body" );
$r  = Intelligence_Wiki_Replace_Section_Ability::execute( array(
	'slug'    => (string) $id,
	'heading' => '## B',
	'content' => 'BETA NEW',
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( "## A\nalpha body\nmore alpha\n\n## B\nBETA NEW\n## C\ngamma body" === $GLOBALS['__posts'][ $id ]->post_content, 'stopped at next ## heading' );

// -----------------------------------------------------------------
echo "\n[10] boundary at next higher-level heading\n";
// ### section stops at a following ## (higher level = fewer #).
$id = seed_post( 305, "## Top\n\n### Sub A\nalpha body\nmore alpha\n\n## Another Top\nrest" );
$r  = Intelligence_Wiki_Replace_Section_Ability::execute( array(
	'slug'    => (string) $id,
	'heading' => '### Sub A',
	'content' => 'A NEW',
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( "## Top\n\n### Sub A\nA NEW\n## Another Top\nrest" === $GLOBALS['__posts'][ $id ]->post_content, 'stopped at higher-level ## heading' );

// -----------------------------------------------------------------
echo "\n[11] lower-level sub-headings are preserved (not terminators)\n";
// ## X contains ### Sub — the ### should NOT terminate.
$id = seed_post( 306, "## X\nintro\n### Sub One\nsub body\n### Sub Two\nmore sub\n## Y\ny body" );
$r  = Intelligence_Wiki_Replace_Section_Ability::execute( array(
	'slug'    => (string) $id,
	'heading' => '## X',
	'content' => 'REPLACED ENTIRELY',
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( "## X\nREPLACED ENTIRELY\n## Y\ny body" === $GLOBALS['__posts'][ $id ]->post_content, 'sub-headings swallowed into replaced section (not terminators)' );

// -----------------------------------------------------------------
echo "\n[12] empty content leaves just the heading\n";
$id = seed_post( 307, "## A\nalpha body\nmore\n\n## B\nbeta" );
$r  = Intelligence_Wiki_Replace_Section_Ability::execute( array(
	'slug'    => (string) $id,
	'heading' => '## A',
	'content' => '',
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( "## A\n## B\nbeta" === $GLOBALS['__posts'][ $id ]->post_content, 'empty content left only heading' );

// -----------------------------------------------------------------
echo "\n[13] section_start_line / section_end_line / replaced_lines\n";
// Fixture lines (1-indexed):
//   1: # Doc
//   2: (blank)
//   3: ## A
//   4: alpha one
//   5: alpha two
//   6: (blank)
//   7: ## B
//   8: beta
// Replacing ## A:
//   start_line=3, end_line=7 (## B), replaced_lines=7-3-1=3 (lines 4..6)
$id = seed_post( 308, "# Doc\n\n## A\nalpha one\nalpha two\n\n## B\nbeta" );
$r  = Intelligence_Wiki_Replace_Section_Ability::execute( array(
	'slug'    => (string) $id,
	'heading' => '## A',
	'content' => 'x',
) );
intel_assert( true === $r['success'], 'success=true' );
intel_assert( 3 === $r['section_start_line'], 'section_start_line=3' );
intel_assert( 7 === $r['section_end_line'], 'section_end_line=7' );
intel_assert( 3 === $r['replaced_lines'], 'replaced_lines=3 (lines 4, 5, 6)' );

// -----------------------------------------------------------------
echo "\n[14] CRLF tolerance — disk has \\r\\n, caller passes plain heading\n";
$id = seed_post( 309, "## A\r\nalpha\r\n## B\r\nbeta" );
$r  = Intelligence_Wiki_Replace_Section_Ability::execute( array(
	'slug'    => (string) $id,
	'heading' => '## A',
	'content' => 'NEW',
) );
intel_assert( true === $r['success'], 'CRLF line matched against LF heading' );
// Note: exploding on "\n" leaves the \r on the heading line; we rtrim
// for match but preserve the original bytes in $head. That's fine —
// downstream markdown→HTML conversion normalizes line endings anyway.
intel_assert( str_contains( $GLOBALS['__posts'][ $id ]->post_content, 'NEW' ), 'replacement applied' );
intel_assert( str_contains( $GLOBALS['__posts'][ $id ]->post_content, '## B' ), 'following section preserved' );

// -----------------------------------------------------------------
echo "\n[15] idempotency — running the same replace twice succeeds both times\n";
$id = seed_post( 310, "## A\nold body\n## B\nbeta" );
$r1 = Intelligence_Wiki_Replace_Section_Ability::execute( array( 'slug' => (string) $id, 'heading' => '## A', 'content' => 'STABLE' ) );
intel_assert( true === $r1['success'], 'first replace succeeds' );
intel_assert( "## A\nSTABLE\n## B\nbeta" === $GLOBALS['__posts'][ $id ]->post_content, 'first replace applied' );
$r2 = Intelligence_Wiki_Replace_Section_Ability::execute( array( 'slug' => (string) $id, 'heading' => '## A', 'content' => 'STABLE' ) );
intel_assert( true === $r2['success'], 'second replace still succeeds (heading still unique)' );
intel_assert( "## A\nSTABLE\n## B\nbeta" === $GLOBALS['__posts'][ $id ]->post_content, 'second replace is a no-op by content (same-content overwrite)' );

echo "\n=== replace-section-ability-smoke: ALL PASS ===\n";
