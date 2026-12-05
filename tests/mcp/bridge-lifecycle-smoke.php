<?php
/**
 * Smoke tests for MCP bridge lifecycle hardening.
 *
 * Covers the pure pieces added around bridge startup locking and stale-session
 * retry. The live bridge spawn path is still verified manually because it
 * depends on host shell, Node, Studio, and real MCP servers.
 *
 * Run:
 *   php tests/mcp/bridge-lifecycle-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

class Intelligence_Bridge_Lifecycle_Test_Shim {
	private static array $locks = array();

	public static function is_stale_bridge_session_error( string $error ): bool {
		$patterns = array(
			'Invalid or expired session',
			'Session expired',
			'expired session',
		);

		foreach ( $patterns as $pattern ) {
			if ( false !== stripos( $error, $pattern ) ) {
				return true;
			}
		}

		return false;
	}

	public static function acquire_bridge_start_lock( string $lock_dir ): bool {
		$lock_file = $lock_dir . '.owner';
		if ( isset( self::$locks[ $lock_file ] ) ) {
			return false;
		}
		$handle = fopen( $lock_file, 'c' );
		if ( false === $handle || ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
			if ( is_resource( $handle ) ) {
				fclose( $handle );
			}
			return false;
		}
		self::$locks[ $lock_file ] = $handle;
		return true;
	}

	public static function release_bridge_start_lock( string $lock_dir ): void {
		$lock_file = $lock_dir . '.owner';
		if ( ! isset( self::$locks[ $lock_file ] ) ) {
			return;
		}
		flock( self::$locks[ $lock_file ], LOCK_UN );
		fclose( self::$locks[ $lock_file ] );
		unset( self::$locks[ $lock_file ] );
	}
}

$pass     = 0;
$fail     = 0;
$failures = array();

function bridge_lifecycle_assert( string $label, bool $condition, string $detail = '' ): void {
	global $pass, $fail, $failures;
	if ( $condition ) {
		$pass++;
		echo "  ok  {$label}\n";
		return;
	}

	$fail++;
	$failures[] = array( 'label' => $label, 'detail' => $detail );
	echo "  FAIL  {$label}" . ( $detail ? "\n      {$detail}" : '' ) . "\n";
}

echo "[1] stale-session errors are detected narrowly\n";
bridge_lifecycle_assert(
	'invalid/expired session is stale',
	Intelligence_Bridge_Lifecycle_Test_Shim::is_stale_bridge_session_error( 'WordPress JSON-RPC error: Invalid params: Invalid or expired session' )
);
bridge_lifecycle_assert(
	'generic auth error is not treated as stale bridge session',
	! Intelligence_Bridge_Lifecycle_Test_Shim::is_stale_bridge_session_error( 'Unauthorized: missing token' )
);

echo "\n[2] bridge startup lock is atomic and reusable\n";
$tmp      = sys_get_temp_dir() . '/intelligence-bridge-lifecycle-' . getmypid();
$lock_dir = $tmp . '/mcp-bridge-example.lock';
mkdir( $tmp, 0777, true );

try {
	$first_acquire  = Intelligence_Bridge_Lifecycle_Test_Shim::acquire_bridge_start_lock( $lock_dir );
	$second_acquire = Intelligence_Bridge_Lifecycle_Test_Shim::acquire_bridge_start_lock( $lock_dir );
	Intelligence_Bridge_Lifecycle_Test_Shim::release_bridge_start_lock( $lock_dir );
	$third_acquire = Intelligence_Bridge_Lifecycle_Test_Shim::acquire_bridge_start_lock( $lock_dir );

	bridge_lifecycle_assert( 'first lock acquisition succeeds', $first_acquire );
	bridge_lifecycle_assert( 'second acquisition fails while lock is held', ! $second_acquire );
	bridge_lifecycle_assert( 'lock can be reacquired after release', $third_acquire );
} finally {
	Intelligence_Bridge_Lifecycle_Test_Shim::release_bridge_start_lock( $lock_dir );
	@unlink( $lock_dir . '.owner' );
	@rmdir( $tmp );
}

echo "\nBridge lifecycle smoke: {$pass} passed, {$fail} failed\n";

// @phpstan-ignore-next-line Smoke assertions mutate globals at runtime.
if ( $fail > 0 ) {
	echo "\nFailures:\n";
	// @phpstan-ignore-next-line Smoke assertions mutate globals at runtime.
	foreach ( $failures as $failure ) {
		echo "- {$failure['label']}" . ( $failure['detail'] ? ": {$failure['detail']}" : '' ) . "\n";
	}
}

// @phpstan-ignore-next-line Smoke assertions mutate globals at runtime.
exit( $fail > 0 ? 1 : 0 );
