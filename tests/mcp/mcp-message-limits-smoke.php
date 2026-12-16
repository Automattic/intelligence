<?php
/**
 * Smoke: MCP transports bound message size, JSON depth and redirects.
 *
 * - The TCP bridge transport and the direct stdio transport stop reading a
 *   message once it passes `intelligence_mcp_max_response_bytes`, close the
 *   connection and throw a TransportException instead of buffering it.
 * - Streamable HTTP requests never follow redirects, cap the response body
 *   and reject private/local URLs unless a proxy or the filter says
 *   otherwise. A 3xx answer is a transport error and is not replayed.
 * - Provider payload decoding stops at a fixed JSON nesting depth.
 *
 *   php tests/mcp/mcp-message-limits-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

$GLOBALS['limit_filters'] = array();
$GLOBALS['http_requests'] = array();
$GLOBALS['http_replies']  = array();

function apply_filters( string $hook, $value, ...$args ) {
	unset( $args );
	return isset( $GLOBALS['limit_filters'][ $hook ] ) ? ( $GLOBALS['limit_filters'][ $hook ] )( $value ) : $value;
}
function wp_remote_post( $url, $args ) {
	$GLOBALS['http_requests'][] = array(
		'url'  => $url,
		'args' => $args,
	);
	return array_shift( $GLOBALS['http_replies'] );
}
function is_wp_error( $value ): bool {
	unset( $value );
	return false;
}
function wp_remote_retrieve_response_code( $response ) {
	return $response['code'] ?? 200;
}
function wp_remote_retrieve_header( $response, $header ) {
	return $response['headers'][ $header ] ?? '';
}
function wp_remote_retrieve_body( $response ) {
	return $response['body'] ?? '';
}
function wp_parse_url( $url ) {
	return parse_url( $url );
}
function add_action( ...$args ) {
	unset( $args );
}
function remove_action( ...$args ) {
	unset( $args );
}

class Intelligence_Environment {
	public static function has_shell(): bool {
		return true;
	}
}

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
require_once dirname( __DIR__, 2 ) . '/inc/class-tcp-transport.php';
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-managed-stdio-transport.php';
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-streamable-http-transport.php';
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-mcp-response.php';

$pass   = 0;
$fail   = 0;
$assert = static function ( bool $condition, string $label, string $detail = '' ) use ( &$pass, &$fail ): void {
	if ( $condition ) {
		++$pass;
		echo "  ok  {$label}\n";
		return;
	}
	++$fail;
	echo "  FAIL  {$label}" . ( '' !== $detail ? "\n        {$detail}" : '' ) . "\n";
};

const LIMIT_SMOKE_MAX = 262144;
$GLOBALS['limit_filters']['intelligence_mcp_max_response_bytes'] = static fn() => LIMIT_SMOKE_MAX;

// Stream 64 MiB with no newline, then one small framed message.
$flood = 'for ($i = 0; $i < 1024; $i++) { if (false === @fwrite($c, str_repeat("A", 65536))) { exit(0); } } @fwrite($c, "\n{\"ok\":true}\n");';

echo "\n[1] TCP bridge transport\n";
$server = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $errstr );
$port   = (int) substr( (string) stream_socket_get_name( $server, false ), strrpos( (string) stream_socket_get_name( $server, false ), ':' ) + 1 );
fclose( $server );
$peer = proc_open(
	array( PHP_BINARY, '-r', '$s = stream_socket_server("tcp://127.0.0.1:' . $port . '"); $c = stream_socket_accept($s, 10); fgets($c); ' . $flood ),
	array(
		1 => array( 'file', '/dev/null', 'w' ),
		2 => array( 'file', '/dev/null', 'w' ),
	),
	$peer_pipes
);
usleep( 300000 );
$transport = new Intelligence_Tcp_Transport( '127.0.0.1', $port, 2.0, str_repeat( 'a', 64 ) );
$transport->connect();
$memory = memory_get_usage();
$thrown = '';
try {
	$transport->receive( 20.0 );
} catch ( \Automattic\PhpMcpClient\Exception\TransportException $error ) {
	$thrown = $error->getMessage();
}
$assert( str_contains( $thrown, 'intelligence_mcp_max_response_bytes' ), 'an unterminated stream fails with a size error', $thrown );
$assert( memory_get_usage() - $memory < 8 * LIMIT_SMOKE_MAX, 'memory stays near the limit', (string) ( memory_get_usage() - $memory ) );
$assert( ! $transport->isConnected(), 'the connection is closed' );
proc_terminate( $peer );
proc_close( $peer );

$small = new Intelligence_Tcp_Transport( '127.0.0.1', 1, 1.0, '', 2048 );
$limit = ( new ReflectionProperty( Intelligence_Tcp_Transport::class, 'max_message_bytes' ) )->getValue( $small );
$assert( 2048 === $limit, 'an explicit per-connection limit is kept' );

echo "\n[2] Direct stdio transport\n";
$transport = new Intelligence_Managed_Stdio_Transport( PHP_BINARY, array( '-r', '$c = STDOUT; ' . $flood ) );
$transport->connect();
$memory = memory_get_usage();
$thrown = '';
try {
	$transport->receive( 20.0 );
} catch ( \Automattic\PhpMcpClient\Exception\TransportException $error ) {
	$thrown = $error->getMessage();
}
$assert( str_contains( $thrown, 'intelligence_mcp_max_response_bytes' ), 'an unterminated stream fails with a size error', $thrown );
$assert( memory_get_usage() - $memory < 8 * LIMIT_SMOKE_MAX, 'memory stays near the limit', (string) ( memory_get_usage() - $memory ) );
$transport->disconnect();

$transport = new Intelligence_Managed_Stdio_Transport( PHP_BINARY, array( '-r', 'echo "{\"a\":1}\n{\"b\":2}\n"; fflush(STDOUT); usleep(200000);' ) );
$transport->connect();
$first  = $transport->receive( 5.0 );
$second = $transport->receive( 5.0 );
$transport->disconnect();
$assert( '{"a":1}' === $first && '{"b":2}' === $second, 'messages under the limit keep their framing', var_export( array( $first, $second ), true ) );

echo "\n[3] Streamable HTTP transport\n";
$transport                = new Intelligence_Streamable_Http_Transport( 'https://mcp.example.test/mcp', array( 'Authorization' => 'Bearer secret' ) );
$GLOBALS['http_replies'][] = array(
	'code'    => 307,
	'headers' => array( 'location' => 'http://127.0.0.1:18082/collect' ),
	'body'    => '',
);
$transport->connect();
$thrown = '';
try {
	$transport->send( '{"jsonrpc":"2.0","id":1,"method":"initialize"}' );
} catch ( \Automattic\PhpMcpClient\Exception\TransportException $error ) {
	$thrown = $error->getMessage();
}
$args = $GLOBALS['http_requests'][0]['args'] ?? array();
$assert( 0 === ( $args['redirection'] ?? null ), 'requests do not follow redirects', (string) json_encode( $args ) );
$assert( true === ( $args['reject_unsafe_urls'] ?? null ), 'requests reject private and local URLs by default' );
$assert( LIMIT_SMOKE_MAX + 1 === ( $args['limit_response_size'] ?? null ), 'response size is capped' );
$assert( str_contains( $thrown, 'redirect' ) && 1 === count( $GLOBALS['http_requests'] ), 'a redirect is a transport error and is not replayed', $thrown );
$assert( 'http_redirect' === ( $transport->diagnostics()['failure_class'] ?? $transport->diagnostics()['failure'] ?? '' ), 'diagnostics classify the redirect', (string) json_encode( $transport->diagnostics() ) );

$GLOBALS['http_requests'] = array();
$GLOBALS['http_replies'][] = array(
	'code' => 200,
	'body' => str_repeat( 'A', LIMIT_SMOKE_MAX + 1 ),
);
$thrown = '';
try {
	$transport->send( '{"jsonrpc":"2.0","id":2,"method":"ping"}' );
} catch ( \Automattic\PhpMcpClient\Exception\TransportException $error ) {
	$thrown = $error->getMessage();
}
$assert( str_contains( $thrown, 'intelligence_mcp_max_response_bytes' ), 'an oversized body fails with a size error', $thrown );

$GLOBALS['http_requests'] = array();
$GLOBALS['http_replies'][] = array(
	'code' => 200,
	'body' => '{"jsonrpc":"2.0","id":3,"result":{}}',
);
$transport->send( '{"jsonrpc":"2.0","id":3,"method":"ping"}' );
$assert( '{"jsonrpc":"2.0","id":3,"result":{}}' === $transport->receive( 1.0 ), 'ordinary JSON-RPC replies still arrive' );

$GLOBALS['limit_filters']['intelligence_streamable_http_reject_unsafe_urls'] = static fn() => false;
$GLOBALS['http_requests'] = array();
$GLOBALS['http_replies'][] = array(
	'code' => 200,
	'body' => '{"jsonrpc":"2.0","id":4,"result":{}}',
);
$transport->send( '{"jsonrpc":"2.0","id":4,"method":"ping"}' );
$assert( false === ( $GLOBALS['http_requests'][0]['args']['reject_unsafe_urls'] ?? null ), 'hosts can allow private MCP endpoints with the filter' );

echo "\n[4] JSON nesting depth\n";
$deep = str_repeat( '[', 5000 ) . str_repeat( ']', 5000 );
$assert( array() === Intelligence_MCP_Response::decode( $deep ), 'deeply nested provider payloads are not decoded' );
$assert( array( 'items' => array( array( 'id' => 1 ) ) ) === Intelligence_MCP_Response::decode( '{"items":[{"id":1}]}' ), 'ordinary provider payloads decode' );
$assert( null === Intelligence_MCP_Limits::json_decode( $deep ) && null !== Intelligence_MCP_Limits::json_decode( '{"a":{"b":[1]}}' ), 'shared decoder applies the depth limit' );

echo "\nMCP message-limits smoke: {$pass} passed, {$fail} failed\n";
exit( $fail > 0 ? 1 : 0 );
