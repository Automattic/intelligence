<?php
/**
 * Shared helper for wiki smoke tests.
 *
 * Locates and loads `\DataMachine\Core\WordPress\ResolvePostByPath` from
 * a sibling Data Machine checkout. Intelligence_Wiki_Helpers now delegates
 * its identity + path-resolution methods to that class,
 * so any pure-PHP smoke that touches the real helpers needs the DM class
 * loaded too.
 *
 * Search paths (first hit wins):
 *   - DATA_MACHINE_PATH env var (explicit override)
 *   - sibling worktree:    ../data-machine
 *   - parent-of-parent:    ../../data-machine
 *
 * If the file isn't found, the calling test prints SKIP and exits 0 so
 * a missing DM checkout doesn't fail unrelated CI.
 *
 * @package Intelligence\Tests
 */

if ( class_exists( '\DataMachine\Core\WordPress\ResolvePostByPath', false ) ) {
	return;
}

$intel_root = dirname( __DIR__, 2 );

$candidates = array_filter( array(
	getenv( 'DATA_MACHINE_PATH' ) ? getenv( 'DATA_MACHINE_PATH' ) . '/inc/Core/WordPress/ResolvePostByPath.php' : null,
	$intel_root . '/../data-machine/inc/Core/WordPress/ResolvePostByPath.php',
	dirname( $intel_root ) . '/data-machine/inc/Core/WordPress/ResolvePostByPath.php',
) );

foreach ( $candidates as $candidate ) {
	if ( file_exists( $candidate ) ) {
		// wp_parse_args is used inside resolve_or_create_stub. Stub it once
		// up front; harmless if WP is already loaded.
		if ( ! function_exists( 'wp_parse_args' ) ) {
			function wp_parse_args( $args, $defaults = array() ) {
				if ( is_object( $args ) ) {
					$args = get_object_vars( $args );
				}
				return array_merge( (array) $defaults, (array) $args );
			}
		}
		require_once $candidate;
		return;
	}
}

echo "[SKIP] Could not locate \\DataMachine\\Core\\WordPress\\ResolvePostByPath.\n";
echo "       Set DATA_MACHINE_PATH=/path/to/data-machine or check out DM as\n";
echo "       a sibling of the intelligence repo.\n";
exit( 0 );
