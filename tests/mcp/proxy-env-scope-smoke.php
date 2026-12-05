<?php
/**
 * Smoke tests for scoped MCP proxy environment mutation.
 *
 *   php tests/mcp/proxy-env-scope-smoke.php
 *
 * @package Intelligence\Tests
 */

// ---------------------------------------------------------------------
// Subject shim. Keep this aligned with Intelligence_Context_Client's
// proxy env snapshot/restore helpers without loading MCP dependencies.
// ---------------------------------------------------------------------

class Intelligence_Proxy_Env_Scope_Test_Shim {
	public static function ensure_proxy_env( array $proxy_vars ): void {
		foreach ( $proxy_vars as $key => $value ) {
			if ( ! getenv( $key ) ) {
				putenv( "{$key}={$value}" );
			}
		}
	}

	public static function snapshot_proxy_env( array $proxy_vars ): array {
		$snapshot = array();

		foreach ( $proxy_vars as $key => $_value ) {
			$snapshot[ $key ] = getenv( $key );
		}

		return $snapshot;
	}

	public static function restore_proxy_env( array $snapshot ): void {
		foreach ( $snapshot as $key => $value ) {
			if ( false === $value ) {
				putenv( $key );
				continue;
			}

			putenv( "{$key}={$value}" );
		}
	}
}

// ---------------------------------------------------------------------
// Test runner.
// ---------------------------------------------------------------------

$pass     = 0;
$fail     = 0;
$failures = array();

function smoke_assert( $label, $cond, $detail = '' ) {
	global $pass, $fail, $failures;
	if ( $cond ) {
		$pass++;
		echo "  ✓ {$label}\n";
	} else {
		$fail++;
		$failures[] = array( 'label' => $label, 'detail' => $detail );
		echo "  ✗ {$label}" . ( $detail ? "\n      {$detail}" : '' ) . "\n";
	}
}

$missing_key  = 'INTELLIGENCE_TEST_PROXY_MISSING';
$existing_key = 'INTELLIGENCE_TEST_PROXY_EXISTING';

putenv( $missing_key );
putenv( "{$existing_key}=http://existing-proxy.local:8080" );

$proxy_vars = array(
	$missing_key  => 'http://temporary-proxy.local:8080',
	$existing_key => 'http://replacement-proxy.local:8080',
);

echo "[1] scoped proxy env mutation restores previous process state\n";
$snapshot = Intelligence_Proxy_Env_Scope_Test_Shim::snapshot_proxy_env( $proxy_vars );
Intelligence_Proxy_Env_Scope_Test_Shim::ensure_proxy_env( $proxy_vars );

smoke_assert(
	'missing proxy key is set while scoped operation runs',
	'http://temporary-proxy.local:8080' === getenv( $missing_key ),
	'got: ' . json_encode( getenv( $missing_key ) )
);
smoke_assert(
	'existing proxy key is not overwritten while scoped operation runs',
	'http://existing-proxy.local:8080' === getenv( $existing_key ),
	'got: ' . json_encode( getenv( $existing_key ) )
);

Intelligence_Proxy_Env_Scope_Test_Shim::restore_proxy_env( $snapshot );

smoke_assert(
	'missing proxy key is unset after restore',
	false === getenv( $missing_key ),
	'got: ' . json_encode( getenv( $missing_key ) )
);
smoke_assert(
	'existing proxy key is restored after restore',
	'http://existing-proxy.local:8080' === getenv( $existing_key ),
	'got: ' . json_encode( getenv( $existing_key ) )
);

putenv( $missing_key );
putenv( $existing_key );

echo "\nSummary: {$pass} passed, {$fail} failed\n";
if ( $fail > 0 ) {
	echo "\nFailures:\n";
	foreach ( $failures as $failure ) {
		echo '- ' . $failure['label'] . ( $failure['detail'] ? ': ' . $failure['detail'] : '' ) . "\n";
	}
	exit( 1 );
}
