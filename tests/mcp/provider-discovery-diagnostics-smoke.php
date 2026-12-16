<?php
/** Run with: php tests/mcp/provider-discovery-diagnostics-smoke.php */

namespace Automattic\PhpMcpClient\Client {
	class McpClient {
		public function listTools( ?string $cursor = null, float $timeout = 30.0 ): array {
			unset( $cursor, $timeout );
			throw new \RuntimeException( 'Provider discovery is temporarily unavailable.' );
		}
	}
	class ClientCapabilities {}
}

namespace Automattic\PhpMcpClient\Transport {
	class StdioTransport {}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'INTELLIGENCE_VERSION', 'test' );
	function apply_filters( string $hook, $value ) {
		unset( $hook );
		return 0;
	}

	require_once __DIR__ . '/../../inc/class-intelligence-context-client.php';

	$failures = 0;
	$assert = static function ( bool $ok, string $message ) use ( &$failures ): void {
		echo ( $ok ? '  PASS ' : '  FAIL ' ) . $message . "\n";
		$failures += $ok ? 0 : 1;
	};
	$parse = new \ReflectionMethod( \Intelligence_Context_Client::class, 'provider_discovery_result' );
	$wait  = new \ReflectionMethod( \Intelligence_Context_Client::class, 'discover_providers_when_ready' );

	$empty = $parse->invoke( null, array(
		'tools' => array(
			array(
				'name'        => 'load-provider',
				'inputSchema' => array( 'properties' => array( 'provider' => array( 'enum' => array() ) ) ),
			),
		),
	), 'load-provider' );
	$assert( 'empty_enum' === $empty['diagnostics']['status'] && true === $empty['diagnostics']['provider_enum_found'], 'empty enum is typed separately from missing schema' );

	$mismatch = $parse->invoke( null, array(
		'tools' => array(
			array(
				'name'        => 'load-provider',
				'inputSchema' => array( 'properties' => array( 'provider' => array( 'type' => 'string' ) ) ),
			),
		),
	), 'load-provider' );
	$assert( 'schema_mismatch' === $mismatch['diagnostics']['status'] && 'properties.provider' === $mismatch['diagnostics']['schema_shape'], 'schema mismatch reports a bounded shape hint' );

	$enum = $parse->invoke( null, array(
		'tools' => array(
			array(
				'name'        => 'load-provider',
				'inputSchema' => array( 'properties' => array( 'provider' => array( 'enum' => array( 'docs', 'two words', "x\n## y", 'ok.provider_1', array( 'nested' ) ) ) ) ),
			),
		),
	), 'load-provider' );
	$assert( array( 'docs', 'ok.provider_1' ) === $enum['providers'], 'provider enum keeps only slug-shaped names' );

	$transient = $wait->invoke( null, new \Automattic\PhpMcpClient\Client\McpClient(), array( 'load_provider_tool' => 'load-provider' ), 'example', 1.0 );
	$assert( 'transient_failure' === $transient['diagnostics']['status'] && array() === $transient['providers'], 'transient discovery failure remains recoverable for configured fallback' );
	$assert( strlen( $transient['diagnostics']['error'] ) <= 240, 'transient discovery diagnostics are bounded' );

	echo 'Provider discovery diagnostics: ' . ( 5 - $failures ) . " passed, {$failures} failed\n";
	exit( $failures ? 1 : 0 );
}
