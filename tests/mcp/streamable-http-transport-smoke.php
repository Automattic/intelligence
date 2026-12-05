<?php
/**
 * Smoke tests for Streamable HTTP MCP transport behavior.
 *
 *   php tests/mcp/streamable-http-transport-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace Automattic\PhpMcpClient\Transport {
	abstract class AbstractTransport {
		protected bool $connected = false;

		public function isConnected(): bool {
			return $this->connected;
		}
	}
}

namespace Automattic\PhpMcpClient\Exception {
	class TransportException extends \Exception {}
}

namespace {
	define( 'ABSPATH', __DIR__ );

	$pass     = 0;
	$fail     = 0;
	$failures = array();
	$requests = array();
	$responses = array();
	$actions = array();
	$curl_hook_requests = 0;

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

	function wp_remote_post( $url, $args ) {
		global $requests, $responses, $actions, $curl_hook_requests;
		$requests[] = array( 'url' => $url, 'args' => $args );
		if ( ! empty( $actions['http_api_curl'] ?? array() ) ) {
			$curl_hook_requests++;
		}
		return array_shift( $responses );
	}

	function add_action( $hook, $callback, $priority, $args ) {
		global $actions;
		$actions[ $hook ][] = $callback;
	}

	function remove_action( $hook, $callback, $priority ) {
		global $actions;
		$actions[ $hook ] = array_values( array_filter( $actions[ $hook ] ?? array(), static fn( $candidate ) => $candidate !== $callback ) );
	}

	class WP_Error {
		private string $message;

		public function __construct( string $message ) {
			$this->message = $message;
		}

		public function get_error_message(): string {
			return $this->message;
		}
	}

	function is_wp_error( $value ) {
		return $value instanceof WP_Error;
	}

	function wp_remote_retrieve_response_code( $response ) {
		return $response['code'] ?? 200;
	}

	function wp_remote_retrieve_header( $response, $header ) {
		$headers = $response['headers'] ?? array();
		foreach ( $headers as $key => $value ) {
			if ( strtolower( $key ) === strtolower( $header ) ) {
				return $value;
			}
		}
		return '';
	}

	function wp_remote_retrieve_body( $response ) {
		return $response['body'] ?? '';
	}

	function wp_parse_url( $url ) {
		return parse_url( $url );
	}

	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-streamable-http-transport.php';

	echo "[1] JSON response is queued for receive()\n";
	$responses[] = array(
		'code'    => 200,
		'headers' => array( 'mcp-session-id' => 'session-1' ),
		'body'    => '{"jsonrpc":"2.0","id":1,"result":{"ok":true}}',
	);
	$transport = new \Intelligence_Streamable_Http_Transport( 'https://example.test/mcp', array( 'Authorization' => 'Bearer test-token' ) );
	$transport->connect();
	$transport->send( '{"jsonrpc":"2.0","id":1,"method":"initialize"}' );
	$first_response = $transport->receive( 0 );

	smoke_assert(
		'first receive returns JSON response body',
		'{"jsonrpc":"2.0","id":1,"result":{"ok":true}}' === $first_response,
		'got: ' . json_encode( $first_response )
	);
	smoke_assert(
		'authorization header is sent',
		'Bearer test-token' === ( $requests[0]['args']['headers']['Authorization'] ?? '' )
	);

	echo "\n[2] direct and proxied routes expose safe diagnostics\n";
	$responses[] = array(
		'code' => 200,
		'body' => '{"jsonrpc":"2.0","id":3,"result":{"ok":true}}',
	);
	$proxied = new \Intelligence_Streamable_Http_Transport( 'https://example.test/mcp', array( 'Authorization' => 'Bearer test-token' ), 0.0, 0.0, 'socks5h://proxy-user:proxy-pass@proxy.test:8080' );
	$proxied->connect();
	$proxied->send( '{"jsonrpc":"2.0","id":3,"method":"tools/list"}' );
	$diagnostics = $proxied->diagnostics();
	smoke_assert(
		'socks5h delegates hostname resolution to the proxy',
		array( 'configured' => true, 'scheme' => 'socks5h', 'hostname_resolution' => 'proxy' ) === ( $diagnostics['proxy'] ?? null ),
		'got: ' . json_encode( $diagnostics )
	);
	smoke_assert(
		'proxied request removes its scoped cURL hook',
		empty( $actions['http_api_curl'] ?? array() ),
		'got: ' . json_encode( $actions )
	);
	smoke_assert( 'proxied request uses the scoped cURL hook', 1 === $curl_hook_requests, 'got: ' . $curl_hook_requests );
	smoke_assert(
		'proxy credentials and authorization headers are absent from diagnostics',
		false === str_contains( json_encode( $diagnostics ), 'proxy-pass' ) && false === str_contains( json_encode( $diagnostics ), 'test-token' ),
		'got: ' . json_encode( $diagnostics )
	);

	echo "\n[3] failures have redacted structured diagnostics\n";
	$responses[] = array( 'code' => 401, 'body' => 'Bearer test-token must not appear in diagnostics' );
	$unauthorized = new \Intelligence_Streamable_Http_Transport( 'https://example.test/mcp' );
	$unauthorized->connect();
	try {
		$unauthorized->send( '{"jsonrpc":"2.0","id":4,"method":"tools/list"}' );
	} catch ( \Throwable $error ) {
		$unauthorized_error = $error->getMessage();
	}
	smoke_assert( 'HTTP authentication failures are classified', 'http_auth_failure' === ( $unauthorized->diagnostics()['failure'] ?? '' ), 'got: ' . json_encode( $unauthorized->diagnostics() ) );
	smoke_assert( 'HTTP error body is not exposed', false === str_contains( $unauthorized_error ?? '', 'test-token' ), 'got: ' . ( $unauthorized_error ?? '' ) );

	foreach ( array(
		'connect timeout' => array( 'cURL error 28: Connection timed out', 'connect_timeout' ),
		'proxy failure'   => array( 'cURL error 5: Could not resolve proxy', 'proxy_failure' ),
		'TLS failure'     => array( 'cURL error 60: SSL certificate problem', 'tls_failure' ),
	) as $label => $case ) {
		list( $message, $failure ) = $case;
		$responses[] = new WP_Error( $message );
		$failed_transport = new \Intelligence_Streamable_Http_Transport( 'https://example.test/mcp' );
		$failed_transport->connect();
		try {
			$failed_transport->send( '{"jsonrpc":"2.0","id":5,"method":"tools/list"}' );
		} catch ( \Throwable $error ) {
			unset( $error );
		}
		smoke_assert( $label . ' is classified', $failure === ( $failed_transport->diagnostics()['failure'] ?? '' ), 'got: ' . json_encode( $failed_transport->diagnostics() ) );
	}

	$responses[] = array( 'code' => 200, 'body' => 'not-json' );
	$invalid_protocol = new \Intelligence_Streamable_Http_Transport( 'https://example.test/mcp' );
	$invalid_protocol->connect();
	try {
		$invalid_protocol->send( '{"jsonrpc":"2.0","id":6,"method":"tools/list"}' );
	} catch ( \Throwable $error ) {
		$invalid_protocol_error = $error->getMessage();
	}
	smoke_assert( 'invalid MCP payloads are classified', 'mcp_protocol_failure' === ( $invalid_protocol->diagnostics()['failure'] ?? '' ), 'got: ' . json_encode( $invalid_protocol->diagnostics() ) );
	smoke_assert( 'unproxied server retains direct request behavior', false === ( $invalid_protocol->diagnostics()['proxy']['configured'] ?? true ), 'got: ' . json_encode( $invalid_protocol->diagnostics() ) );

	echo "\n[4] session header and SSE data are handled\n";
	$responses[] = array(
		'code'    => 200,
		'headers' => array(),
		'body'    => "event: message\ndata: {\"jsonrpc\":\"2.0\",\"id\":2,\"result\":{\"ok\":true}}\n\n",
	);
	$transport->send( '{"jsonrpc":"2.0","id":2,"method":"tools/list"}' );
	$latest_request = end( $requests );
	smoke_assert(
		'session id from initialize is sent on later requests',
		'session-1' === ( $latest_request['args']['headers']['Mcp-Session-Id'] ?? '' ),
		'got: ' . json_encode( $latest_request['args']['headers'] ?? array() )
	);
	$second_response = $transport->receive( 0 );
	smoke_assert(
		'SSE data frame is queued as JSON response',
		'{"jsonrpc":"2.0","id":2,"result":{"ok":true}}' === $second_response,
		'got: ' . json_encode( $second_response )
	);

	echo "\nSummary: {$pass} passed, {$fail} failed\n";
	if ( $fail > 0 ) {
		echo "\nFailures:\n";
		foreach ( $failures as $failure ) {
			echo '- ' . $failure['label'] . ( $failure['detail'] ? ': ' . $failure['detail'] : '' ) . "\n";
		}
		exit( 1 );
	}
}
