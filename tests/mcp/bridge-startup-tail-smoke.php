<?php
/**
 * Smoke tests for the MCP bridge startup-log diagnostic helper
 *.
 *
 * Covers the pure pieces of `Intelligence_Context_Client::start_bridge()`
 * that are unit-testable without spawning a real bridge:
 *
 * 1. `tail_startup_log()` returns the trimmed tail of an existing
 *    file, capped at the byte limit.
 * 2. `tail_startup_log()` returns the empty string when the file is
 *    missing (no shell warnings leak).
 * 3. `tail_startup_log()` returns the empty string for an empty file.
 * 4. The `intelligence_bridge_startup_max_wait_seconds` filter receives
 *    the default value, the cache_key, and the server config, and can
 *    override the value used by start_bridge.
 *
 * The full spawn loop is covered by manual / live verification on
 * intelligence-jdoe — no PHP unit-testable surface for the
 * shell_exec-driven poll itself, and the JS-side bridge has its own
 * smoke suite under tests/mcp-bridge/.
 *
 *   php tests/mcp/bridge-startup-tail-smoke.php
 *
 * Pure PHP, matches the lightweight style of tests/mcp/inspect-schema-lookup-smoke.php.
 *
 * @package Intelligence\Tests
 * @since   0.13.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

// ---------------------------------------------------------------------
// Stubs. start_bridge() pulls in WP_CLI, apply_filters, and a couple of
// Intelligence helpers; we only exercise the pure pieces here.
// ---------------------------------------------------------------------

if ( ! class_exists( 'WP_CLI' ) ) {
	class WP_CLI {
		public static function error( $msg, $exit = true ) { throw new \RuntimeException( (string) $msg ); }
		public static function log( $msg ) { /* swallow */ }
		public static function warning( $msg ) { /* swallow */ }
		public static function success( $msg ) { /* swallow */ }
	}
}

if ( ! function_exists( '__' ) ) {
	function __( $s, $d = null ) { return $s; }
}

// Minimal apply_filters stub. Tracks the filter calls so the test can
// assert what the subject passed in.
if ( ! function_exists( 'apply_filters' ) ) {
	$GLOBALS['stub_filters'] = array();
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
}

// ---------------------------------------------------------------------
// Load the subject by extracting `tail_startup_log` into a shim class.
// We can't easily load the full class — it has heavy MCP-client deps —
// so we recreate just the helper. The shape tracks the real file
// verbatim. If the real helper changes, this smoke needs to follow.
// ---------------------------------------------------------------------

class Intelligence_Bridge_Startup_Test_Shim {
	public static function tail_startup_log( string $path, int $bytes ): string {
		$out = shell_exec(
			'tail -c ' . (int) $bytes . ' '
			. escapeshellarg( $path ) . ' 2>/dev/null'
		);

		return trim( $out ?? '' );
	}

	/**
	 * Mirrors the filter call shape inside start_bridge() so we can
	 * verify hook-time behavior without booting the rest of the method.
	 */
	public static function compute_max_wait( string $cache_key, array $sc ): int {
		$max_wait = (int) apply_filters(
			'intelligence_bridge_startup_max_wait_seconds',
			30,
			$cache_key,
			$sc
		);
		if ( $max_wait < 1 ) {
			$max_wait = 30;
		}
		return $max_wait;
	}
}

// ---------------------------------------------------------------------
// Test runner.
// ---------------------------------------------------------------------

$pass = 0;
$fail = 0;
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

$tmp = sys_get_temp_dir() . '/mcp-bridge-startup-smoke-' . getmypid();
mkdir( $tmp, 0777, true );

try {
	// --- Test 1: tail of an existing file is returned, trimmed and capped.
	echo "[1] tail_startup_log returns trimmed tail capped at byte limit\n";
	$log_with_content = "{$tmp}/has-content.log";
	file_put_contents( $log_with_content, "first line\nsecond line\nlast informative line\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Host smoke writes temp logs outside a WP runtime.
	$tail = Intelligence_Bridge_Startup_Test_Shim::tail_startup_log( $log_with_content, 1024 );
	smoke_assert(
		'tail returns the file content',
		false !== strpos( $tail, 'last informative line' ),
		"got: " . substr( $tail, 0, 80 )
	);
	smoke_assert(
		'tail strips the trailing newline (trim)',
		'' === $tail || "\n" !== substr( $tail, -1 ),
		"got: " . json_encode( substr( $tail, -5 ) )
	);

	// Cap test: write 5KB, ask for 100 bytes, expect <= 100 bytes back.
	$big_log = "{$tmp}/big.log";
	file_put_contents( $big_log, str_repeat( 'X', 5000 ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Host smoke writes temp logs outside a WP runtime.
	$capped = Intelligence_Bridge_Startup_Test_Shim::tail_startup_log( $big_log, 100 );
	smoke_assert(
		'tail caps at the requested byte count',
		strlen( $capped ) <= 100,
		"got " . strlen( $capped ) . " bytes"
	);

	// --- Test 2: missing file returns empty string (no shell warnings leak).
	echo "\n[2] tail_startup_log returns empty string for a missing file\n";
	$missing = "{$tmp}/does-not-exist.log";
	$result  = Intelligence_Bridge_Startup_Test_Shim::tail_startup_log( $missing, 1024 );
	smoke_assert(
		'missing file → empty string',
		'' === $result,
		"got: " . json_encode( $result )
	);

	// --- Test 3: empty file returns empty string.
	echo "\n[3] tail_startup_log returns empty string for an empty file\n";
	$empty = "{$tmp}/empty.log";
	touch( $empty );
	$result = Intelligence_Bridge_Startup_Test_Shim::tail_startup_log( $empty, 1024 );
	smoke_assert(
		'empty file → empty string',
		'' === $result,
		"got: " . json_encode( $result )
	);

	// --- Test 4: filter receives correct args and can override the value.
	echo "\n[4] startup max-wait filter receives args, can override default\n";
	$GLOBALS['stub_filters'] = array();
	$GLOBALS['stub_filter_callbacks'] = array();

	$default = Intelligence_Bridge_Startup_Test_Shim::compute_max_wait( 'example-test', array( 'command' => 'npx' ) );
	smoke_assert(
		'default max_wait is 30 seconds',
		30 === $default,
		"got {$default}"
	);

	$call = end( $GLOBALS['stub_filters'] );
	smoke_assert(
		'filter received hook name "intelligence_bridge_startup_max_wait_seconds"',
		'intelligence_bridge_startup_max_wait_seconds' === $call['hook']
	);
	smoke_assert(
		'filter received default value 30',
		30 === $call['value']
	);
	smoke_assert(
		'filter received cache_key as 2nd arg',
		'example-test' === ( $call['args'][0] ?? null )
	);
	smoke_assert(
		'filter received server config as 3rd arg',
		'npx' === ( $call['args'][1]['command'] ?? null )
	);

	// Override via filter callback.
	add_filter_stub(
		'intelligence_bridge_startup_max_wait_seconds',
		function ( $value, $cache_key, $sc ) {
			return 'custom' === $cache_key ? 90 : $value;
		}
	);

	$overridden = Intelligence_Bridge_Startup_Test_Shim::compute_max_wait( 'custom', array() );
	smoke_assert(
		'filter override applied (custom -> 90)',
		90 === $overridden,
		"got {$overridden}"
	);

	$untouched = Intelligence_Bridge_Startup_Test_Shim::compute_max_wait( 'other', array() );
	smoke_assert(
		'filter override is conditional (other -> default 30)',
		30 === $untouched,
		"got {$untouched}"
	);

	// Negative or zero override falls back to the default.
	add_filter_stub(
		'intelligence_bridge_startup_max_wait_seconds',
		function ( $value, $cache_key, $sc ) {
			return -5;
		}
	);
	$negatively_overridden = Intelligence_Bridge_Startup_Test_Shim::compute_max_wait( 'example', array() );
	smoke_assert(
		'negative filter override falls back to default',
		30 === $negatively_overridden,
		"got {$negatively_overridden}"
	);
} finally {
	// Cleanup tmp dir.
	if ( is_dir( $tmp ) ) {
		foreach ( glob( "{$tmp}/*" ) as $f ) {
			@unlink( $f ); // phpcs:ignore WordPress.WP.AlternativeFunctions.unlink_unlink -- Host smoke cleans up its own temp files outside WP runtime.
		}
		@rmdir( $tmp );
	}
}

echo "\n{$pass} passed, {$fail} failed\n";

if ( $fail > 0 ) {
	echo "\nFailures:\n";
	foreach ( $failures as $f ) {
		echo "  - {$f['label']}" . ( $f['detail'] ? ": {$f['detail']}" : '' ) . "\n";
	}
	exit( 1 );
}
