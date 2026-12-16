<?php
/**
 * Smoke: release packages ship runtime files only.
 *
 * Both packaging paths drop development files:
 *   - `scripts/build-plugin-zip.sh` uses `git archive`, governed by
 *     `.gitattributes` export-ignore;
 *   - Homeboy release builds rsync with the WordPress extension's default
 *     excludes plus `extensions.wordpress.settings.package_excludes`.
 * Runtime paths (bin/, vendor/, inc/, the plugin main file) must ship.
 *
 *   php tests/ci/release-package-contents-smoke.php
 *
 * @package Intelligence\Tests
 */

$root = dirname( __DIR__, 2 );

function intel_pkg_assert( bool $cond, string $message ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

echo "=== release-package-contents-smoke ===\n";

// Paths that must not ship, relative to the plugin root.
$dev_only = array(
	'.github',
	'.gitignore',
	'CHANGELOG.md',
	'README.md',
	'composer.json',
	'composer.lock',
	'docs',
	'homeboy.json',
	'phpstan.neon.dist',
	'scripts',
	'tests',
);

// Paths the plugin loads at runtime.
$runtime = array(
	'intelligence.php',
	'uninstall.php',
	'inc',
	'bin',
	'bin/direct-stdio-launcher',
	'bin/mcp-bridge.mjs',
	'bin/retrieval-availability',
	'vendor',
	'LICENSE',
);

/**
 * Parse root-anchored export-ignore entries from .gitattributes.
 *
 * @return string[] Paths without the leading slash.
 */
function intel_pkg_export_ignored( string $root ): array {
	$out = array();
	foreach ( file( $root . '/.gitattributes', FILE_IGNORE_NEW_LINES ) ?: array() as $line ) {
		$line = trim( $line );
		if ( '' === $line || '#' === $line[0] ) {
			continue;
		}
		$parts = preg_split( '/\s+/', $line );
		if ( in_array( 'export-ignore', array_slice( $parts, 1 ), true ) ) {
			$out[] = trim( $parts[0], '/' );
		}
	}
	return $out;
}

/**
 * Whether a root-relative path is matched by one of the export-ignore roots.
 */
function intel_pkg_matches( string $path, array $roots ): bool {
	foreach ( $roots as $ignored ) {
		if ( $path === $ignored || str_starts_with( $path, $ignored . '/' ) ) {
			return true;
		}
	}
	return false;
}

echo "\n[1] git archive (.gitattributes export-ignore)\n";
$ignored = intel_pkg_export_ignored( $root );
foreach ( $dev_only as $path ) {
	intel_pkg_assert( intel_pkg_matches( $path, $ignored ), "{$path} is export-ignored" );
}
foreach ( $runtime as $path ) {
	intel_pkg_assert( ! intel_pkg_matches( $path, $ignored ), "{$path} ships" );
}

echo "\n[2] Homeboy release build (default excludes + package_excludes)\n";
$config   = json_decode( (string) file_get_contents( $root . '/homeboy.json' ), true );
$excludes = $config['extensions']['wordpress']['settings']['package_excludes'] ?? null;
intel_pkg_assert( is_array( $excludes ), 'homeboy.json declares package_excludes' );
intel_pkg_assert( ! file_exists( $root . '/.buildignore' ), 'no .buildignore replaces the extension default excludes' );

// The extension's built-in defaults (used when no .buildignore exists) already
// cover these; package_excludes adds the rest.
$default_excluded = array( '.github', '.gitignore', 'README.md', 'composer.lock', 'tests' );
$package_roots    = array_map(
	static fn( string $pattern ): string => trim( $pattern, '/' ),
	array_filter( (array) $excludes, 'is_string' )
);
foreach ( $dev_only as $path ) {
	$covered = in_array( $path, $default_excluded, true ) || intel_pkg_matches( $path, $package_roots );
	intel_pkg_assert( $covered, "{$path} is excluded from the release build" );
}
foreach ( (array) $excludes as $pattern ) {
	intel_pkg_assert( is_string( $pattern ) && str_starts_with( $pattern, '/' ), "package exclude {$pattern} is root-anchored" );
}
foreach ( $runtime as $path ) {
	intel_pkg_assert( ! intel_pkg_matches( $path, $package_roots ), "{$path} ships" );
}

echo "\n[3] runtime paths exist in the source tree\n";
foreach ( array( 'intelligence.php', 'uninstall.php', 'inc', 'bin/direct-stdio-launcher', 'bin/mcp-bridge.mjs' ) as $path ) {
	intel_pkg_assert( file_exists( $root . '/' . $path ), "{$path} present" );
}

echo "\n=== release-package-contents-smoke: ALL PASS ===\n";
