<?php
/**
 * Smoke tests for MCP dependency/config diagnostics.
 *
 *   php tests/mcp/dependency-diagnostics-smoke.php
 *
 * @package Intelligence\Tests
 */

define( 'ABSPATH', __DIR__ );
define( 'INTELLIGENCE_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );
define( 'INTELLIGENCE_VERSION', 'test' );

class Intelligence_Config {
	public static function allows_privileged_servers( string $agent_slug = '' ): bool {
		unset( $agent_slug );
		return true;
	}
	public static array $config = array();

	public static function get( string $agent_slug = '' ): array {
		unset( $agent_slug );
		return self::$config;
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-context-client.php';

$pass     = 0;
$fail     = 0;
$failures = array();

function smoke_assert( string $label, bool $cond, string $detail = '' ): void {
	global $pass, $fail, $failures;
	if ( $cond ) {
		$pass++;
		echo "  ✓ {$label}\n";
		return;
	}

	$fail++;
	$failures[] = array( 'label' => $label, 'detail' => $detail );
	echo "  ✗ {$label}" . ( $detail ? "\n      {$detail}" : '' ) . "\n";
}

echo "[1] missing config is distinct from missing dependency\n";
Intelligence_Config::$config = array();
$result                      = Intelligence_Context_Client::connect( static fn() => array() );
smoke_assert(
	'connect reports missing context server before dependency checks',
	isset( $result['error'] ) && str_contains( $result['error'], 'No context server configured' ),
	'got: ' . json_encode( $result )
);

$result = Intelligence_Context_Client::connect_all( static fn() => array() );
smoke_assert(
	'connect_all reports missing context servers before dependency checks',
	isset( $result['error'] ) && str_contains( $result['error'], 'No context servers configured' ),
	'got: ' . json_encode( $result )
);

echo "\nSummary: {$pass} passed, {$fail} failed\n";
if ( $fail > 0 ) {
	echo "\nFailures:\n";
	foreach ( $failures as $failure ) {
		echo '- ' . $failure['label'] . ( $failure['detail'] ? ': ' . $failure['detail'] : '' ) . "\n";
	}
	exit( 1 );
}
