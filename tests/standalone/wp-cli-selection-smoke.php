<?php
/**
 * Smoke test for the standalone runner's WP-CLI selection.
 *
 * @package Intelligence\Tests
 */

// This standalone test controls the host environment, not a WordPress runtime.
// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions, WordPress.Security.EscapeOutput.OutputNotEscaped

require_once dirname( __DIR__ ) . '/run-standalone-smokes.php';

$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
};

$root = sys_get_temp_dir() . '/intelligence-wp-cli-selection-' . bin2hex( random_bytes( 8 ) );
$assert( mkdir( $root, 0700 ), 'Could not create WP-CLI fixture directory.' );
$host = $root . '/wp';
$phar = $root . '/pinned fixture.phar';
putenv( 'INTELLIGENCE_SMOKE_WP_CLI' );
putenv( 'PATH=' . $root );

try {
	file_put_contents( $host, "#!/bin/sh\nexit 1\n" );
	chmod( $host, 0755 );
	$assert( $host === exec( 'command -v wp' ), 'The broken host wp must initially be first on PATH.' );
	$assert( false === intelligence_smoke_runner_wp_cli_version( 'wp' ), 'The host fixture must fail --version.' );

	// Stub only phar provisioning, so the actual shim and PATH selection run offline.
	file_put_contents( $phar, '<?php echo "WP-CLI 2.12.0 fixture\n";' );
	$assert( intelligence_smoke_runner_ensure_wp_cli( static fn () => $phar ), 'The runner should select the pinned phar.' );
	$assert( $root . '/bin/wp' === exec( 'command -v wp' ), 'Smokes must resolve the pinned shim instead of the broken wp.' );
	$assert( 'WP-CLI 2.12.0 fixture' === exec( 'wp --version' ), 'The resolved shim must run the pinned phar.' );

	putenv( 'PATH=' . $root );
	$unavailable = static fn () => '';
	$assert( ! intelligence_smoke_runner_ensure_wp_cli( $unavailable ), 'A broken host wp is not a valid fallback.' );
	file_put_contents( $host, "#!/bin/sh\nprintf 'WP-CLI host fixture\\n'\n" );
	$assert( intelligence_smoke_runner_ensure_wp_cli( $unavailable ), 'A working host wp is a valid fallback.' );
	$assert( $host === exec( 'command -v wp' ), 'Smokes must resolve the working host wp when the phar is unavailable.' );

	$unexpected_fetch = static function () {
		throw new RuntimeException( 'An explicit override must bypass pinned provisioning.' );
	};
	foreach ( array( $phar => 'WP-CLI 2.12.0 fixture', $host => 'WP-CLI host fixture' ) as $target => $version ) {
		putenv( 'INTELLIGENCE_SMOKE_WP_CLI=' . $target );
		putenv( 'PATH=' . $root );
		$assert( intelligence_smoke_runner_ensure_wp_cli( $unexpected_fetch ), 'The runner should use the override.' );
		$assert( $host !== exec( 'command -v wp' ) && $version === exec( 'wp --version' ), 'Smokes must resolve a shim running the explicit override.' );
	}
} finally {
	foreach ( array( $root . '/bin/wp', $phar, $host ) as $fixture ) {
		if ( is_file( $fixture ) ) {
			unlink( $fixture );
		}
	}
	if ( is_dir( $root . '/bin' ) ) {
		rmdir( $root . '/bin' );
	}
	rmdir( $root );
}

fwrite( STDOUT, "Standalone WP-CLI selection smoke passed.\n" );
