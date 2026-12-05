<?php
/**
 * Smoke tests for the MCP bridge spawn env-prefix builder
 *.
 *
 * Covers `Intelligence_Context_Client::build_bridge_spawn_env_prefix()`:
 *
 * 1. Empty env → empty prefix (no leading whitespace, no trailing space).
 * 2. Single JWT token → properly escaped `JWT_TOKEN='...' ` prefix
 *    with a trailing space so callers can concatenate cleanly.
 * 3. Token containing shell-special characters is escaped (single quotes
 *    in the value, backticks, dollars, etc. — escapeshellarg handles all
 *    of these by wrapping in single quotes and escaping embedded ones).
 * 4. Filter callback can add additional env vars (e.g. basic-auth
 *    credentials) and they end up in the prefix in stable order.
 * 5. Filter callback can remove env vars by returning an empty array.
 * 6. Malformed env-var names (digits-leading, dashes, empty string,
 *    non-string keys) are silently dropped — they can't be set in a
 *    POSIX shell anyway and the spawn must not be corruptible by a
 *    misbehaving filter.
 * 7. The filter receives ($env, $cache_key, $sc) in that order so
 *    callbacks can branch on the server.
 *
 * The full bridge-spawn loop is covered by the bridge JS smoke suite
 * (tests/mcp-bridge/concurrency-smoke.mjs etc.) and by manual live
 * verification on intelligence-jdoe. This file covers only the
 * pure PHP shell-fragment builder.
 *
 *   php tests/mcp/bridge-spawn-env-smoke.php
 *
 * Pure PHP, matches the lightweight style of bridge-startup-tail-smoke.php.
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
	 * Mirrors `Intelligence_Context_Client::build_bridge_spawn_env_prefix()`.
	 * Real method calls `self::resolve_auth_credential()` — here we accept the
	 * resolved token as a constructor-style param so the test can drive
	 * "no token present" vs "token present" without a DM auth provider
	 * stub.
	 */
	public static function build_prefix( ?string $resolved_jwt, string $cache_key, array $sc ): string {
		$env = array();

		if ( $resolved_jwt ) {
			$env['JWT_TOKEN'] = $resolved_jwt;
		}

		$env = (array) apply_filters( 'intelligence_bridge_spawn_env', $env, $cache_key, $sc );

		if ( empty( $env ) ) {
			return '';
		}

		$parts = array();
		foreach ( $env as $key => $value ) {
			if ( ! is_string( $key ) || ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $key ) ) {
				continue;
			}
			$parts[] = $key . '=' . escapeshellarg( (string) $value );
		}

		if ( empty( $parts ) ) {
			return '';
		}

		return implode( ' ', $parts ) . ' ';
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

// --- Test 1: empty env → empty prefix.
echo "[1] no token, no filter additions → empty prefix\n";
reset_filter_stubs();
$prefix = Intelligence_Bridge_Spawn_Env_Test_Shim::build_prefix( null, 'example', array() );
smoke_assert(
	'empty env returns empty string',
	'' === $prefix,
	'got: ' . json_encode( $prefix )
);

// --- Test 2: JWT_TOKEN gets escaped + trailing space.
echo "\n[2] single JWT token → escaped prefix with trailing space\n";
reset_filter_stubs();
$prefix = Intelligence_Bridge_Spawn_Env_Test_Shim::build_prefix( 'plain-token-123', 'example', array() );
smoke_assert(
	"prefix starts with JWT_TOKEN='",
	0 === strpos( $prefix, "JWT_TOKEN='" ),
	'got: ' . json_encode( $prefix )
);
smoke_assert(
	'token bytes are present',
	false !== strpos( $prefix, 'plain-token-123' ),
	'got: ' . json_encode( $prefix )
);
smoke_assert(
	'prefix ends with single trailing space',
	"' " === substr( $prefix, -2 ),
	'got: ' . json_encode( substr( $prefix, -3 ) )
);

// --- Test 3: shell-special characters in the token are escaped.
echo "\n[3] token with shell-special chars is escaped\n";
reset_filter_stubs();
// escapeshellarg wraps in single quotes and escapes embedded singles
// as '\''. The point of this assertion isn't to lock down the exact
// escapeshellarg output (that's a PHP contract) — it's to verify that
// when this prefix is concatenated into a shell command line, the
// shell can't be confused into running anything unintended.
$nasty   = "abc'\$(whoami)`echo pwned`";
$prefix  = Intelligence_Bridge_Spawn_Env_Test_Shim::build_prefix( $nasty, 'example', array() );
// Run a literal-printing payload through `sh -c`. If escaping leaks,
// `whoami` or `echo pwned` would execute and contaminate stdout. We
// also verify the env var actually reaches the child verbatim.
$payload = "{$prefix}/bin/sh -c 'printf %s \"hello:\$JWT_TOKEN\"'";
$out     = (string) shell_exec( '/bin/sh -c ' . escapeshellarg( $payload ) . ' 2>&1' );
smoke_assert(
	'shell-special token does not break out (output starts with "hello:")',
	0 === strpos( $out, 'hello:' ),
	'got: ' . json_encode( $out )
);
smoke_assert(
	'token reaches child process verbatim despite escaping',
	"hello:{$nasty}" === $out,
	'got: ' . json_encode( $out )
);
// If `$(whoami)` or `` `echo pwned` `` had executed, the substitution
// output would replace the source text. Equality with the original
// $nasty bytes (above) already proves no substitution ran. This is
// just an additional check that the resulting command line does NOT
// contain unescaped command-substitution syntax sitting in shell
// position — the escaping must have neutralized it.
$payload_for_inspection = $payload; // contains the prefix verbatim
smoke_assert(
	'token bytes appear inside single-quote escaping (substitution disabled)',
	false !== strpos( $payload_for_inspection, "JWT_TOKEN='abc'\\''" ),
	'got: ' . json_encode( $payload_for_inspection )
);

// --- Test 4: filter callback can add additional env vars.
echo "\n[4] filter callback can add additional env vars\n";
reset_filter_stubs();
add_filter_stub(
	'intelligence_bridge_spawn_env',
	function ( $env, $cache_key, $sc ) {
		$env['CUSTOM_HEADERS'] = 'x-foo: bar';
		$env['EXTRA_DEBUG']    = '1';
		return $env;
	}
);
$prefix = Intelligence_Bridge_Spawn_Env_Test_Shim::build_prefix( 'tok', 'example', array() );
smoke_assert(
	'JWT_TOKEN still present',
	false !== strpos( $prefix, "JWT_TOKEN='tok'" ),
	'got: ' . json_encode( $prefix )
);
smoke_assert(
	'CUSTOM_HEADERS injected by filter',
	false !== strpos( $prefix, "CUSTOM_HEADERS='x-foo: bar'" ),
	'got: ' . json_encode( $prefix )
);
smoke_assert(
	'EXTRA_DEBUG injected by filter',
	false !== strpos( $prefix, "EXTRA_DEBUG='1'" ),
	'got: ' . json_encode( $prefix )
);

// --- Test 5: filter callback can remove all env vars.
echo "\n[5] filter callback returning empty array → empty prefix\n";
reset_filter_stubs();
add_filter_stub(
	'intelligence_bridge_spawn_env',
	function ( $env, $cache_key, $sc ) {
		return array();
	}
);
$prefix = Intelligence_Bridge_Spawn_Env_Test_Shim::build_prefix( 'tok', 'example', array() );
smoke_assert(
	'filter wiping env produces empty prefix',
	'' === $prefix,
	'got: ' . json_encode( $prefix )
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
		$env[''] = 'dropped';                // empty name.
		$env[0]  = 'dropped';                // numeric key (non-string).
		return $env;
	}
);
$prefix = Intelligence_Bridge_Spawn_Env_Test_Shim::build_prefix( null, 'example', array() );
smoke_assert(
	'valid name kept',
	false !== strpos( $prefix, "VALID_NAME='kept'" ),
	'got: ' . json_encode( $prefix )
);
smoke_assert(
	'leading-digit name dropped',
	false === strpos( $prefix, '1_LEADING_NUM' ),
	'got: ' . json_encode( $prefix )
);
smoke_assert(
	'dash-containing name dropped',
	false === strpos( $prefix, 'HAS-DASH' ),
	'got: ' . json_encode( $prefix )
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
Intelligence_Bridge_Spawn_Env_Test_Shim::build_prefix(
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
$prefix = Intelligence_Bridge_Spawn_Env_Test_Shim::build_prefix( 'tok', 'example', array() );
smoke_assert(
	'null-returning filter does not crash, prefix becomes empty',
	'' === $prefix,
	'got: ' . json_encode( $prefix )
);

echo "\n{$pass} passed, {$fail} failed\n";

if ( $fail > 0 ) {
	echo "\nFailures:\n";
	foreach ( $failures as $f ) {
		echo "  - {$f['label']}" . ( $f['detail'] ? ": {$f['detail']}" : '' ) . "\n";
	}
	exit( 1 );
}
