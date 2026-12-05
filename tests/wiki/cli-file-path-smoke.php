<?php
/**
 * Smoke tests for wiki CLI file path resolution.
 *
 * Runs via:
 *
 *   php tests/wiki/cli-file-path-smoke.php
 *
 * @package Intelligence\Tests
 */

$runtime_root = sys_get_temp_dir() . '/intelligence-cli-file-runtime-' . uniqid();
mkdir( $runtime_root . '/tmp', 0777, true );
file_put_contents( $runtime_root . '/tmp/input.md', "Hello\n" );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $runtime_root . '/' );
}

$GLOBALS['__intelligence_test_host_site_path'] = '/Users/example/Studio/intelligence-test';

if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $key, $default = false ) {
		return 'intelligence_host_site_path' === $key ? $GLOBALS['__intelligence_test_host_site_path'] : $default;
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/cli/class-intelligence-wiki-command.php';

function intel_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

echo "=== wiki-cli-file-path-smoke ===\n";

$host_path = '/Users/example/Studio/intelligence-test/tmp/input.md';
$resolved  = Intelligence_Wiki_Command::resolve_cli_file_path( $host_path );
intel_assert( ABSPATH . 'tmp/input.md' === $resolved, 'Studio host absolute path maps to runtime ABSPATH path' );

$relative = Intelligence_Wiki_Command::resolve_cli_file_path( 'tmp/input.md' );
intel_assert( 'tmp/input.md' === $relative, 'relative paths are preserved for WP-CLI cwd handling' );

$outside = Intelligence_Wiki_Command::resolve_cli_file_path( '/Users/example/Other/input.md' );
intel_assert( '/Users/example/Other/input.md' === $outside, 'outside absolute paths are left unchanged' );

echo "\nAll wiki CLI file path smoke tests passed.\n";
