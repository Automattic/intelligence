<?php
/**
 * Smoke tests for Intelligence_Read_Ref_Parser.
 *
 * Runs via:
 *
 *   php tests/read/ref-parser-smoke.php
 *
 * Pure PHP, no PHPUnit required. Same lightweight style as
 * tests/resolver/resolver-smoke.php. Stubs the WP functions the parser
 * reaches for (home_url / wp_parse_url / wp_http_validate_url / etc.).
 *
 * Coverage:
 *   - URL on home host → KIND_LOCAL_URL
 *   - Remote URL       → KIND_REMOTE_URL
 *   - wiki:<slug>      → KIND_LOCAL_REF (source=wiki)
 *   - memory:<file>    → KIND_LOCAL_REF (source=memory)
 *   - source:<id>      → KIND_SOURCE_ID (arbitrary source slug)
 *   - bare slug        → KIND_BARE with error message
 *   - empty            → invalid
 *   - --source override forces KIND_LOCAL_REF when source is local, else KIND_SOURCE_ID
 *
 * @package Intelligence\Tests
 * @since 0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

// Minimal WP stubs. The parser uses wp_parse_url, home_url,
// wp_http_validate_url — all easy to fake faithfully.
if ( ! function_exists( 'wp_parse_url' ) ) {
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}
}
if ( ! function_exists( 'home_url' ) ) {
	function home_url() {
		return 'http://localhost:8881';
	}
}
if ( ! function_exists( 'wp_http_validate_url' ) ) {
	function wp_http_validate_url( $url ) {
		return filter_var( $url, FILTER_VALIDATE_URL );
	}
}

require_once dirname( __DIR__, 1 ) . '/../inc/read/class-intelligence-read-ref-parser.php';

function intel_assert( bool $cond, string $message ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

echo "=== ref-parser-smoke ===\n";

echo "\n[1] local URL (home host)\n";
$p = Intelligence_Read_Ref_Parser::parse( 'http://localhost:8881/wiki/architecture/' );
intel_assert( Intelligence_Read_Ref_Parser::KIND_LOCAL_URL === $p['kind'], 'kind=local_url' );
intel_assert( 'http://localhost:8881/wiki/architecture/' === $p['url'], 'url carried' );

echo "\n[2] remote URL\n";
$p = Intelligence_Read_Ref_Parser::parse( 'https://example.com/docs/code-reviews/' );
intel_assert( Intelligence_Read_Ref_Parser::KIND_REMOTE_URL === $p['kind'], 'kind=remote_url' );

echo "\n[3] wiki:<slug>\n";
$p = Intelligence_Read_Ref_Parser::parse( 'wiki:architecture/shared-wikis' );
intel_assert( Intelligence_Read_Ref_Parser::KIND_LOCAL_REF === $p['kind'], 'kind=local_ref' );
intel_assert( 'wiki' === $p['source'], 'source=wiki' );
intel_assert( 'architecture/shared-wikis' === $p['id'], 'id carried' );

echo "\n[4] memory:<file>\n";
$p = Intelligence_Read_Ref_Parser::parse( 'memory:MEMORY.md' );
intel_assert( Intelligence_Read_Ref_Parser::KIND_LOCAL_REF === $p['kind'], 'kind=local_ref' );
intel_assert( 'memory' === $p['source'], 'source=memory' );
intel_assert( 'MEMORY.md' === $p['id'], 'id=MEMORY.md' );

echo "\n[5] source:<id> (arbitrary)\n";
$p = Intelligence_Read_Ref_Parser::parse( 'linear:ENG-42' );
intel_assert( Intelligence_Read_Ref_Parser::KIND_SOURCE_ID === $p['kind'], 'kind=source_id' );
intel_assert( 'linear' === $p['source'], 'source=linear' );
intel_assert( 'ENG-42' === $p['id'], 'id=ENG-42' );

echo "\n[6] bare slug → KIND_BARE with error\n";
$p = Intelligence_Read_Ref_Parser::parse( 'code-reviews' );
intel_assert( Intelligence_Read_Ref_Parser::KIND_BARE === $p['kind'], 'kind=bare' );
intel_assert( '' !== $p['error'], 'error message present' );

echo "\n[7] empty ref\n";
$p = Intelligence_Read_Ref_Parser::parse( '' );
intel_assert( 'invalid' === $p['kind'], 'kind=invalid' );
intel_assert( '' !== $p['error'], 'error message present' );

echo "\n[8] malformed (only colon)\n";
$p = Intelligence_Read_Ref_Parser::parse( ':' );
intel_assert( 'invalid' === $p['kind'], 'kind=invalid' );

echo "\n[9] --source override: local\n";
$p = Intelligence_Read_Ref_Parser::parse( 'architecture/shared-wikis', 'wiki' );
intel_assert( Intelligence_Read_Ref_Parser::KIND_LOCAL_REF === $p['kind'], 'force-source=wiki → kind=local_ref' );
intel_assert( 'architecture/shared-wikis' === $p['id'], 'id carried' );

echo "\n[10] --source override: remote with same-source prefix stripped\n";
$p = Intelligence_Read_Ref_Parser::parse( 'linear:ENG-42', 'linear' );
intel_assert( Intelligence_Read_Ref_Parser::KIND_SOURCE_ID === $p['kind'], 'force-source=linear → kind=source_id' );
intel_assert( 'ENG-42' === $p['id'], 'prefix stripped from id' );

echo "\n[11] --source override: arbitrary URL as-is\n";
$p = Intelligence_Read_Ref_Parser::parse( 'https://example.com/post/1', 'acme' );
intel_assert( Intelligence_Read_Ref_Parser::KIND_SOURCE_ID === $p['kind'], 'force-source=acme with URL → kind=source_id' );
intel_assert( 'acme' === $p['source'], 'source=acme' );
intel_assert( 'https://example.com/post/1' === $p['url'], 'url carried' );

echo "\n[12] helpers: is_local_scheme\n";
intel_assert( Intelligence_Read_Ref_Parser::is_local_scheme( 'wiki:foo' ), 'wiki: recognised' );
intel_assert( Intelligence_Read_Ref_Parser::is_local_scheme( 'memory:MEMORY.md' ), 'memory: recognised' );
intel_assert( ! Intelligence_Read_Ref_Parser::is_local_scheme( 'linear:ENG-42' ), 'linear: not local' );
intel_assert( ! Intelligence_Read_Ref_Parser::is_local_scheme( 'not-local:foo' ), 'unknown scheme not local' );
intel_assert( ! Intelligence_Read_Ref_Parser::is_local_scheme( 'noprefix' ), 'bare → not local' );

echo "\nAll ref-parser smoke tests passed.\n";
