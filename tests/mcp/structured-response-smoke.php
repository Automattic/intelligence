<?php
/**
 * Smoke test for structured MCP tool results used by provider search.
 *
 * Run:
 *   php tests/mcp/structured-response-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace Automattic\PhpMcpClient\Client {
	if ( ! class_exists( __NAMESPACE__ . '\\McpClient' ) ) {
		class McpClient {
			public static array $response = array();

			public function callTool( string $tool, array $params, float $timeout ): array {
				unset( $tool, $params, $timeout );
				return self::$response;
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
	if ( ! function_exists( 'wp_strip_all_tags' ) ) {
		function wp_strip_all_tags( $text ) {
			return strip_tags( (string) $text );
		}
	}

	require_once __DIR__ . '/../../inc/class-intelligence-context-request-deadline.php';
	require_once __DIR__ . '/../../inc/class-intelligence-context-client.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-search-result.php';
	require_once __DIR__ . '/../../inc/class-intelligence-mcp-response.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-search-normalizer.php';

	$pass = 0;
	$fail = 0;
	$assert = static function ( bool $condition, string $message ) use ( &$pass, &$fail ): void {
		if ( $condition ) {
			++$pass;
			echo "  ok  {$message}\n";
			return;
		}
		++$fail;
		echo "  FAIL  {$message}\n";
	};

	\Automattic\PhpMcpClient\Client\McpClient::$response = array(
		'structuredContent' => array(
			'items' => array(
				array(
					'id'    => 'result-1',
					'title' => 'Provider result',
					'url'   => 'https://example.test/results/1',
				),
			),
		),
	);
	$result = Intelligence_Context_Client::safe_call_result( new \Automattic\PhpMcpClient\Client\McpClient(), 'execute-tool', array(), 1.0 );
	$items  = Intelligence_Search_Normalizer::normalize( $result['text'] ?? '', 'provider', 'Provider' );
	$assert( true === ( $result['success'] ?? false ), 'structured result is a successful MCP response' );
	$assert( 1 === count( $items ) && 'Provider result' === ( $items[0]['title'] ?? '' ), 'structured result is normalized for provider search' );

	\Automattic\PhpMcpClient\Client\McpClient::$response = array( 'structuredContent' => array( 'items' => array() ) );
	$empty = Intelligence_Context_Client::safe_call_result( new \Automattic\PhpMcpClient\Client\McpClient(), 'execute-tool', array(), 1.0 );
	$assert( true === ( $empty['success'] ?? false ), 'empty structured search remains a successful MCP response' );
	$assert( array() === Intelligence_Search_Normalizer::normalize( $empty['text'] ?? '', 'provider', 'Provider' ), 'empty structured search normalizes to zero results' );

	echo "\nStructured-response smoke: {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
