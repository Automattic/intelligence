<?php
/**
 * Smoke test for Streamable HTTP request deadline propagation.
 *
 * Run:
 *   php tests/mcp/request-deadline-transport-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

require_once __DIR__ . '/../../vendor/autoload.php';

$GLOBALS['intelligence_deadline_http_requests'] = array();
function wp_remote_post( string $url, array $args ): array {
	$GLOBALS['intelligence_deadline_http_requests'][] = array( $url, $args );
	return array( 'response' => array( 'code' => 200 ), 'body' => '{"jsonrpc":"2.0","id":1,"result":{}}', 'headers' => array() );
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
class WP_Error {}
function wp_remote_retrieve_response_code( array $response ): int { return (int) $response['response']['code']; }
function wp_remote_retrieve_body( array $response ): string { return (string) $response['body']; }
function wp_remote_retrieve_header( array $response, string $name ): string { unset( $response, $name ); return ''; }
function esc_html( string $value ): string { return $value; }
function absint( $value ): int { return abs( (int) $value ); }

require_once __DIR__ . '/../../inc/class-intelligence-streamable-http-transport.php';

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

$transport = new Intelligence_Streamable_Http_Transport( 'https://example.test/mcp', array(), 0.25, microtime( true ) + 0.25 );
$transport->connect();
$transport->send( '{"jsonrpc":"2.0","id":1,"method":"initialize"}' );
$request = $GLOBALS['intelligence_deadline_http_requests'][0][1] ?? array();
$assert( ( $request['timeout'] ?? 1.0 ) > 0.0 && ( $request['timeout'] ?? 1.0 ) <= 0.25, 'HTTP request receives the shared remaining deadline instead of the 120-second default' );

$expired = new Intelligence_Streamable_Http_Transport( 'https://example.test/mcp', array(), 0.25, microtime( true ) - 1.0 );
$expired->connect();
try {
	$expired->send( '{"jsonrpc":"2.0","id":2,"method":"tools/list"}' );
	$expired_error = '';
} catch ( \Throwable $error ) {
	$expired_error = $error->getMessage();
}
$assert( str_contains( $expired_error, 'time budget exhausted' ), 'expired deadline fails before issuing an HTTP request' );
$assert( 1 === count( $GLOBALS['intelligence_deadline_http_requests'] ), 'expired HTTP deadline does not issue a second request' );

$expired->set_request_deadline( microtime( true ) + 0.25, 0.25 );
$expired->send( '{"jsonrpc":"2.0","id":3,"method":"tools/list"}' );
$reused_request = $GLOBALS['intelligence_deadline_http_requests'][1][1] ?? array();
$assert( ( $reused_request['timeout'] ?? 1.0 ) > 0.0 && ( $reused_request['timeout'] ?? 1.0 ) <= 0.25, 'cached HTTP transport accepts a fresh bounded deadline for a subsequent request' );

$expired->set_request_deadline();
$expired->send( '{"jsonrpc":"2.0","id":4,"method":"tools/list"}' );
$unbounded_request = $GLOBALS['intelligence_deadline_http_requests'][2][1] ?? array();
$assert( 120.0 === ( $unbounded_request['timeout'] ?? null ), 'bounded cached HTTP transport clears its old deadline for an unbounded reuse' );

echo "\nRequest-deadline transport smoke: {$pass} passed, {$fail} failed\n";
exit( $fail > 0 ? 1 : 0 );
