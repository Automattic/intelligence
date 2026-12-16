<?php
/**
 * Smoke tests for the MCP bridge spawn env builder.
 *
 * Covers `Intelligence_Context_Client::build_bridge_spawn_env()`:
 *
 * 1. Empty env → empty map.
 * 2. Single JWT token → `JWT_TOKEN` entry with the raw value.
 * 3. A token containing shell-special characters reaches a child process
 *    verbatim through the proc_open environment, never through argv.
 * 4. Filter callback can add additional env vars (e.g. basic-auth
 *    credentials).
 * 5. Filter callback can remove env vars by returning an empty array.
 * 6. Malformed env-var names (digits-leading, dashes, empty string,
 *    non-string keys) are silently dropped — the spawn must not be
 *    corruptible by a misbehaving filter.
 * 7. The filter receives ($env, $cache_key, $sc) in that order so
 *    callbacks can branch on the server.
 *
 * The full bridge spawn is covered by tests/mcp/bridge-client-auth-smoke.php
 * and the bridge JS smoke suite (tests/mcp-bridge/*.mjs). This file covers
 * only the pure PHP env builder.
 *
 *   php tests/mcp/bridge-spawn-env-smoke.php
 *
 * @package Intelligence\Tests
 * @since   0.13.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

// ---------------------------------------------------------------------
// Stubs.
// ---------------------------------------------------------------------

if ( ! function_exists( '__' ) ) {
	function __( $s, $d = null ) { return $s; }
}

// Minimal apply_filters stub. Tracks the filter calls so the test can
// assert what the subject passed in.
if ( ! function_exists( 'apply_filters' ) ) {
	$GLOBALS['stub_filters']          = array();
	$GLOBALS['stub_filter_callbacks'] = array();

	function apply_filters( $hook, $value, ...$args ) {
		$GLOBALS['stub_filters'][] = array(
			'hook'  => $hook,
			'value' => $value,
			'args'  => $args,
		);
		if ( isset( $GLOBALS['stub_filter_callbacks'][ $hook ] ) ) {
			$cb = $GLOBALS['stub_filter_callbacks'][ $hook ];
			return $cb( $value, ...$args );
		}
		return $value;
	}

	function add_filter_stub( $hook, callable $cb ) {
		$GLOBALS['stub_filter_callbacks'][ $hook ] = $cb;
	}

	function reset_filter_stubs() {
		$GLOBALS['stub_filters']          = array();
		$GLOBALS['stub_filter_callbacks'] = array();
	}
}

// ---------------------------------------------------------------------
// Subject. We can't load the full Intelligence_Context_Client (heavy
// MCP-client deps); recreate the helper as a shim. Shape MUST track the
// real method verbatim — when the real method changes, this shim
// follows.
// ---------------------------------------------------------------------

class Intelligence_Bridge_Spawn_Env_Test_Shim {
	/**
	 * Mirrors `Intelligence_Context_Client::build_bridge_spawn_env()`.
	 * Real method calls `self::resolve_auth_credential()` — here we accept the
	 * resolved token as a constructor-style param so the test can drive
	 * "no token present" vs "token present" without a DM auth provider
	 * stub.
	 */
	public static function build_env( ?string $resolved_jwt, string $cache_key, array $sc ): array {
		$env = array();

		if ( $resolved_jwt ) {
			$env['JWT_TOKEN'] = $resolved_jwt;
		}

		$out = array();
		foreach ( (array) apply_filters( 'intelligence_bridge_spawn_env', $env, $cache_key, $sc ) as $key => $value ) {
			if ( is_string( $key ) && preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $key ) ) {
				$out[ $key ] = (string) $value;
			}
		}

		return $out;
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

// --- Test 1: empty env → empty map.
echo "[1] no token, no filter additions → empty env\n";
reset_filter_stubs();
$env = Intelligence_Bridge_Spawn_Env_Test_Shim::build_env( null, 'example', array() );
smoke_assert(
	'empty env returns empty array',
	array() === $env,
	'got: ' . json_encode( $env )
);

// --- Test 2: JWT_TOKEN is carried raw.
echo "\n[2] single JWT token → raw env entry\n";
reset_filter_stubs();
$env = Intelligence_Bridge_Spawn_Env_Test_Shim::build_env( 'plain-token-123', 'example', array() );
smoke_assert(
	'JWT_TOKEN carries the raw token',
	array( 'JWT_TOKEN' => 'plain-token-123' ) === $env,
	'got: ' . json_encode( $env )
);

// --- Test 3: shell-special token reaches the child through its env only.
echo "\n[3] token with shell-special chars reaches the child verbatim via env\n";
reset_filter_stubs();
$nasty   = "abc'\$(whoami)`echo pwned`";
$env     = Intelligence_Bridge_Spawn_Env_Test_Shim::build_env( $nasty, 'example', array() );
$command = array( '/bin/sh', '-c', 'printf %s "hello:$JWT_TOKEN"' );
$process = proc_open( $command, array( 1 => array( 'pipe', 'w' ) ), $pipes, null, array_merge( getenv(), $env ) );
$out     = is_resource( $process ) ? (string) stream_get_contents( $pipes[1] ) : '';
if ( is_resource( $process ) ) {
	fclose( $pipes[1] );
	proc_close( $process );
}
smoke_assert(
	'token reaches child process verbatim',
	"hello:{$nasty}" === $out,
	'got: ' . json_encode( $out )
);
smoke_assert(
	'token is not part of the child argv',
	false === strpos( implode( ' ', $command ), 'abc' ),
	'got: ' . json_encode( $command )
);

// --- Test 4: filter callback can add additional env vars.
echo "\n[4] filter callback can add additional env vars\n";
reset_filter_stubs();
add_filter_stub(
	'intelligence_bridge_spawn_env',
	function ( $env, $cache_key, $sc ) {
		$env['CUSTOM_HEADERS'] = 'x-foo: bar';
		$env['EXTRA_DEBUG']    = 1;
		return $env;
	}
);
$env = Intelligence_Bridge_Spawn_Env_Test_Shim::build_env( 'tok', 'example', array() );
smoke_assert(
	'JWT_TOKEN still present',
	'tok' === ( $env['JWT_TOKEN'] ?? null ),
	'got: ' . json_encode( $env )
);
smoke_assert(
	'CUSTOM_HEADERS injected by filter',
	'x-foo: bar' === ( $env['CUSTOM_HEADERS'] ?? null ),
	'got: ' . json_encode( $env )
);
smoke_assert(
	'EXTRA_DEBUG injected by filter and stringified',
	'1' === ( $env['EXTRA_DEBUG'] ?? null ),
	'got: ' . json_encode( $env )
);

// --- Test 5: filter callback can remove all env vars.
echo "\n[5] filter callback returning empty array → empty env\n";
reset_filter_stubs();
add_filter_stub(
	'intelligence_bridge_spawn_env',
	function ( $env, $cache_key, $sc ) {
		return array();
	}
);
$env = Intelligence_Bridge_Spawn_Env_Test_Shim::build_env( 'tok', 'example', array() );
smoke_assert(
	'filter wiping env produces empty env',
	array() === $env,
	'got: ' . json_encode( $env )
);

// --- Test 6: malformed env-var names are silently dropped.
echo "\n[6] malformed env-var names are silently dropped\n";
reset_filter_stubs();
add_filter_stub(
	'intelligence_bridge_spawn_env',
	function ( $env, $cache_key, $sc ) {
		$env['VALID_NAME']    = 'kept';
		$env['1_LEADING_NUM'] = 'dropped'; // POSIX names cannot lead with a digit.
		$env['HAS-DASH']      = 'dropped'; // POSIX names cannot contain dashes.
		$env['']              = 'dropped'; // empty name.
		$env[0]               = 'dropped'; // numeric key (non-string).
		return $env;
	}
);
$env = Intelligence_Bridge_Spawn_Env_Test_Shim::build_env( null, 'example', array() );
smoke_assert(
	'only the valid name is kept',
	array( 'VALID_NAME' => 'kept' ) === $env,
	'got: ' . json_encode( $env )
);

// --- Test 7: filter receives (env, cache_key, sc) in correct order.
echo "\n[7] filter receives args in documented order\n";
reset_filter_stubs();
$captured = null;
add_filter_stub(
	'intelligence_bridge_spawn_env',
	function ( $env, $cache_key, $sc ) use ( &$captured ) {
		$captured = array(
			'env'       => $env,
			'cache_key' => $cache_key,
			'sc'        => $sc,
		);
		return $env;
	}
);
Intelligence_Bridge_Spawn_Env_Test_Shim::build_env(
	'mytoken',
	'wporg',
	array( 'command' => 'node', 'args' => array( 'index.js' ) )
);
smoke_assert(
	'filter received env with JWT_TOKEN',
	is_array( $captured['env'] ?? null ) && 'mytoken' === ( $captured['env']['JWT_TOKEN'] ?? null ),
	'got env: ' . json_encode( $captured['env'] ?? null )
);
smoke_assert(
	'filter received cache_key as 2nd arg',
	'wporg' === ( $captured['cache_key'] ?? null ),
	'got: ' . json_encode( $captured['cache_key'] ?? null )
);
smoke_assert(
	'filter received server config as 3rd arg',
	is_array( $captured['sc'] ?? null ) && 'node' === ( $captured['sc']['command'] ?? null ),
	'got: ' . json_encode( $captured['sc'] ?? null )
);

// --- Test 8: filter return that's not an array is coerced safely.
echo "\n[8] filter returning non-array is coerced via (array) cast\n";
reset_filter_stubs();
add_filter_stub(
	'intelligence_bridge_spawn_env',
	function ( $env, $cache_key, $sc ) {
		return null; // (array) null === array()
	}
);
$env = Intelligence_Bridge_Spawn_Env_Test_Shim::build_env( 'tok', 'example', array() );
smoke_assert(
	'null-returning filter does not crash, env becomes empty',
	array() === $env,
	'got: ' . json_encode( $env )
);

echo "\n{$pass} passed, {$fail} failed\n";

if ( $fail > 0 ) {
	echo "\nFailures:\n";
	foreach ( $failures as $f ) {
		echo "  - {$f['label']}" . ( $f['detail'] ? ": {$f['detail']}" : '' ) . "\n";
	}
	exit( 1 );
}
