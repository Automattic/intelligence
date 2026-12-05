<?php
/**
 * Smoke tests for MCP bridge host path resolution.
 *
 * Run:
 *   php tests/mcp/bridge-host-path-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace Automattic\PhpMcpClient\Client {
	if ( ! class_exists( __NAMESPACE__ . '\\McpClient' ) ) {
		class McpClient {}
	}

	if ( ! class_exists( __NAMESPACE__ . '\\ClientCapabilities' ) ) {
		class ClientCapabilities {}
	}
}

namespace Automattic\PhpMcpClient\Transport {
	if ( ! class_exists( __NAMESPACE__ . '\\StdioTransport' ) ) {
		class StdioTransport {
			public function __construct( string $command = '', array $args = array() ) {
				unset( $command, $args );
			}
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	if ( ! defined( 'INTELLIGENCE_VERSION' ) ) {
		define( 'INTELLIGENCE_VERSION', 'test' );
	}

	$GLOBALS['intelligence_bridge_host_path_is_studio'] = false;
	$GLOBALS['intelligence_bridge_host_path_options']   = array();

	if ( ! function_exists( 'get_option' ) ) {
		function get_option( string $key, $default = false ) {
			return $GLOBALS['intelligence_bridge_host_path_options'][ $key ] ?? $default;
		}
	}

	if ( ! class_exists( 'Intelligence_Environment' ) ) {
		class Intelligence_Environment {
			public static function is_studio(): bool {
				return (bool) $GLOBALS['intelligence_bridge_host_path_is_studio'];
			}
		}
	}

	require_once __DIR__ . '/../../inc/class-intelligence-context-client.php';

	$pass     = 0;
	$fail     = 0;
	$failures = array();

	function bridge_host_path_assert( string $label, bool $condition, string $detail = '' ): void {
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

	function resolve_bridge_host_path_for_smoke(): ?string {
		$method = new \ReflectionMethod( 'Intelligence_Context_Bridge_Manager', 'resolve_bridge_host_path' );
		$result = $method->invoke( null );

		return is_string( $result ) ? $result : null;
	}

	echo "[1] non-Studio resolves the plugin-local bridge path\n";
	$GLOBALS['intelligence_bridge_host_path_is_studio'] = false;
	$direct                                             = resolve_bridge_host_path_for_smoke();
	$expected_direct                                    = dirname( __DIR__, 2 ) . '/bin/mcp-bridge.mjs';
	bridge_host_path_assert(
		'non-Studio uses dirname(__DIR__) host path',
		$expected_direct === $direct,
		'expected ' . $expected_direct . ', got ' . ( $direct ?? 'null' )
	);

	echo "\n[2] Studio resolves only the configured host site path\n";
	$GLOBALS['intelligence_bridge_host_path_is_studio'] = true;
	$GLOBALS['intelligence_bridge_host_path_options']   = array(
		'intelligence_host_site_path' => '/Users/example/Studio/current-site',
	);
	$configured                                         = resolve_bridge_host_path_for_smoke();
	bridge_host_path_assert(
		'Studio uses intelligence_host_site_path',
		'/Users/example/Studio/current-site/wp-content/plugins/intelligence/bin/mcp-bridge.mjs' === $configured,
		'got ' . ( $configured ?? 'null' )
	);

	echo "\n[3] Studio without configured host path does not search old install locations\n";
	$GLOBALS['intelligence_bridge_host_path_options'] = array();
	$missing_config                                   = resolve_bridge_host_path_for_smoke();
	bridge_host_path_assert(
		'Studio without intelligence_host_site_path returns null',
		null === $missing_config,
		'got ' . ( $missing_config ?? 'null' )
	);

	echo "\nBridge host path smoke: {$pass} passed, {$fail} failed\n";

	if ( $fail > 0 ) {
		echo "\nFailures:\n";
		foreach ( $failures as $failure ) {
			echo "- {$failure['label']}" . ( $failure['detail'] ? ": {$failure['detail']}" : '' ) . "\n";
		}
	}

	exit( $fail > 0 ? 1 : 0 );
}
