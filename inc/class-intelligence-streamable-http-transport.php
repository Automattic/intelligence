<?php
/**
 * Streamable HTTP Transport for MCP Client.
 *
 * Implements MCP Streamable HTTP request/response delivery behind the
 * php-mcp-client TransportInterface shape. Each send() performs one HTTP
 * POST and queues any JSON-RPC response messages for receive().
 *
 * @package Intelligence
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\PhpMcpClient\Transport\AbstractTransport;
use Automattic\PhpMcpClient\Exception\TransportException;

require_once __DIR__ . '/class-intelligence-mcp-limits.php';

class Intelligence_Streamable_Http_Transport extends AbstractTransport {

	private string $url;

	/** @var array<string,string> */
	private array $headers;

	/** @var array{host:string,port:int,type:int,auth:string,scheme:string,hostname_resolution:string}|null */
	private ?array $proxy;

	/** @var array<string,mixed> */
	private array $diagnostics;

	/** @var string[] */
	private array $messages = array();

	private string $session_id = '';

	private float $request_timeout;

	private float $deadline;

	/**
	 * @param string               $url     MCP endpoint URL.
	 * @param array<string,string> $headers Extra HTTP headers.
	 * @param float                $timeout   Remaining request budget; zero keeps the transport default.
	 * @param float                $deadline  Absolute request deadline; zero is unbounded.
	 * @param string               $proxy_url Explicit per-server proxy URL.
	 */
	public function __construct( string $url, array $headers = array(), float $timeout = 0.0, float $deadline = 0.0, string $proxy_url = '' ) {
		$this->url             = $url;
		$this->headers         = $headers;
		$this->proxy           = $this->normalize_proxy( $proxy_url );
		$this->diagnostics     = $this->base_diagnostics();
		$this->request_timeout = $timeout > 0.0 ? $timeout : 120.0;
		$this->deadline        = $deadline;
	}

	/**
	 * Apply a fresh request deadline when a cached MCP client is reused.
	 *
	 * @param float $deadline Absolute request deadline; zero is unbounded.
	 * @param float $timeout  Request budget; zero restores the transport default.
	 */
	public function set_request_deadline( float $deadline = 0.0, float $timeout = 0.0 ): void {
		$this->deadline        = $deadline;
		$this->request_timeout = $timeout > 0.0 ? $timeout : 120.0;
	}

	public function connect(): void {
		if ( $this->connected ) {
			return;
		}

		if ( empty( $this->url ) ) {
			throw new TransportException( 'Streamable HTTP MCP URL is required.' );
		}

		if ( ! function_exists( 'wp_remote_post' ) ) {
			throw new TransportException( 'WordPress HTTP API is required for Streamable HTTP MCP transport.' );
		}

		$this->connected = true;
	}

	public function disconnect(): void {
		$this->messages   = array();
		$this->session_id = '';
		$this->connected  = false;
	}

	public function send( string $message ): void {
		if ( ! $this->connected ) {
			throw new TransportException( 'Transport is not connected' );
		}

		$headers = array_merge(
			array(
				'Accept'       => 'application/json, text/event-stream',
				'Content-Type' => 'application/json',
			),
			$this->headers
		);

		if ( '' !== $this->session_id ) {
			$headers['Mcp-Session-Id'] = $this->session_id;
		}

		$timeout = $this->remaining_timeout();
		if ( $timeout <= 0.0 ) {
			throw new TransportException( 'Context-server request time budget exhausted before HTTP request.' );
		}

		$response = $this->post( $headers, $message, $timeout );

		if ( is_wp_error( $response ) ) {
			$this->fail( $this->classify_request_error( $response->get_error_message() ), 'Streamable HTTP MCP request failed.' );
		}

		$status = (int) wp_remote_retrieve_response_code( $response );
		if ( $status >= 300 && $status < 400 ) {
			// MCP endpoints answer in place; a redirect is never followed, so
			// request headers (including Authorization) stay with this origin.
			$this->diagnostics['http_status'] = $status;
			$this->fail( 'http_redirect', sprintf( 'Streamable HTTP MCP endpoint answered with a redirect (HTTP %d); redirects are not followed. Configure the final endpoint URL.', $status ) );
		}
		if ( $status < 200 || $status >= 300 ) {
			$this->diagnostics['http_status'] = $status;
			$this->fail( in_array( $status, array( 401, 403 ), true ) ? 'http_auth_failure' : 'http_failure', sprintf( 'Streamable HTTP MCP request failed with HTTP %d.', abs( $status ) ) );
		}

		$session_id = wp_remote_retrieve_header( $response, 'mcp-session-id' );
		$session_id = is_string( $session_id ) ? $session_id : '';
		if ( '' !== $session_id ) {
			$this->session_id = $session_id;
		}

		$body = (string) wp_remote_retrieve_body( $response );
		$max  = Intelligence_MCP_Limits::max_response_bytes();
		if ( strlen( $body ) > $max ) {
			$this->fail( 'response_too_large', Intelligence_MCP_Limits::oversized_message( $max ) );
		}
		$body = trim( $body );
		if ( '' === $body ) {
			return;
		}

		$messages = $this->extract_messages( $body );
		if ( empty( $messages ) ) {
			$this->fail( 'mcp_protocol_failure', 'Streamable HTTP MCP response did not contain a JSON-RPC message.' );
		}

		foreach ( $messages as $json ) {
			if ( null === json_decode( $json, true, Intelligence_MCP_Limits::JSON_DEPTH ) && JSON_ERROR_NONE !== json_last_error() ) {
				$this->fail( 'mcp_protocol_failure', 'Streamable HTTP MCP response was not valid JSON-RPC.' );
			}
			$this->messages[] = $json;
		}
	}

	/**
	 * Return structured, credential-free details from the most recent request.
	 *
	 * @return array<string,mixed>
	 */
	public function diagnostics(): array {
		return $this->diagnostics;
	}

	/**
	 * Send the request, adding a temporary cURL hook only for explicit proxies.
	 *
	 * @param array<string,string> $headers HTTP headers.
	 * @return array|\WP_Error
	 */
	private function post( array $headers, string $message, float $timeout ) {
		$args = array(
			'headers'             => $headers,
			'body'                => $message,
			'timeout'             => $timeout,
			// Never follow redirects: core would replay every header,
			// including Authorization, to the redirect target.
			'redirection'         => 0,
			// One byte past the limit lets send() tell a full body from an oversized one.
			'limit_response_size' => Intelligence_MCP_Limits::max_response_bytes() + 1,
			'reject_unsafe_urls'  => $this->reject_unsafe_urls(),
		);

		if ( null === $this->proxy ) {
			return wp_remote_post( $this->url, $args );
		}

		if ( ! function_exists( 'add_action' ) || ! function_exists( 'remove_action' ) || ! function_exists( 'curl_setopt' ) ) {
			$this->fail( 'proxy_failure', 'Streamable HTTP MCP proxy requires the WordPress cURL HTTP transport.' );
		}

		$proxy       = $this->proxy;
		$request_url = $this->url;
		$handler     = static function ( $handle, $parsed_args, $url ) use ( $proxy, $request_url ): void {
			if ( $url !== $request_url ) {
				return;
			}
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- The WordPress cURL transport exposes this hook for per-request proxy configuration.
			curl_setopt( $handle, CURLOPT_PROXY, $proxy['host'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- The WordPress cURL transport exposes this hook for per-request proxy configuration.
			curl_setopt( $handle, CURLOPT_PROXYPORT, $proxy['port'] );
			// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- The WordPress cURL transport exposes this hook for per-request proxy configuration.
			curl_setopt( $handle, CURLOPT_PROXYTYPE, $proxy['type'] );
			if ( '' !== $proxy['auth'] ) {
				// phpcs:ignore WordPress.WP.AlternativeFunctions.curl_curl_setopt -- The WordPress cURL transport exposes this hook for per-request proxy configuration.
				curl_setopt( $handle, CURLOPT_PROXYUSERPWD, $proxy['auth'] );
			}
		};

		add_action( 'http_api_curl', $handler, 10, 3 );
		try {
			return wp_remote_post( $this->url, $args );
		} finally {
			remove_action( 'http_api_curl', $handler, 10 );
		}
	}

	/**
	 * Whether the endpoint must be a public, safe URL.
	 *
	 * Defaults to true. With an explicit proxy the proxy resolves the host, so
	 * local validation is skipped by default. Hosts that serve MCP from a
	 * private address can opt out with the filter.
	 */
	private function reject_unsafe_urls(): bool {
		$reject = null === $this->proxy;
		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters whether Streamable HTTP MCP requests reject unsafe (private or local) URLs.
			 *
			 * @since 1.1.5
			 *
			 * @param bool   $reject Whether to pass `reject_unsafe_urls` to the HTTP API.
			 * @param string $url    MCP endpoint URL.
			 */
			$reject = (bool) apply_filters( 'intelligence_streamable_http_reject_unsafe_urls', $reject, $this->url );
		}

		return $reject;
	}

	/**
	 * Normalize a proxy URL without retaining credentials in diagnostics.
	 *
	 * @return array{host:string,port:int,type:int,auth:string,scheme:string,hostname_resolution:string}|null
	 */
	private function normalize_proxy( string $proxy_url ): ?array {
		if ( '' === trim( $proxy_url ) ) {
			return null;
		}

		$parts  = wp_parse_url( $proxy_url );
		$scheme = is_array( $parts ) ? strtolower( (string) ( $parts['scheme'] ?? '' ) ) : '';
		$host   = is_array( $parts ) ? (string) ( $parts['host'] ?? '' ) : '';
		$port   = is_array( $parts ) ? (int) ( $parts['port'] ?? 0 ) : 0;
		if ( '' === $host || $port <= 0 || ! in_array( $scheme, array( 'http', 'https', 'socks5', 'socks5h' ), true ) ) {
			throw new \InvalidArgumentException( 'Streamable HTTP MCP proxy URL must use http, https, socks5, or socks5h with a host and port.' );
		}

		$types = array(
			'http'    => CURLPROXY_HTTP,
			'https'   => defined( 'CURLPROXY_HTTPS' ) ? CURLPROXY_HTTPS : CURLPROXY_HTTP,
			'socks5'  => CURLPROXY_SOCKS5,
			'socks5h' => CURLPROXY_SOCKS5_HOSTNAME,
		);
		$user  = isset( $parts['user'] ) ? rawurldecode( (string) $parts['user'] ) : '';
		$pass  = isset( $parts['pass'] ) ? rawurldecode( (string) $parts['pass'] ) : '';

		return array(
			'host'                => $host,
			'port'                => $port,
			'type'                => $types[ $scheme ],
			'auth'                => '' !== $user || '' !== $pass ? $user . ':' . $pass : '',
			'scheme'              => $scheme,
			'hostname_resolution' => 'socks5h' === $scheme ? 'proxy' : 'local',
		);
	}

	/**
	 * @return array<string,mixed>
	 */
	private function base_diagnostics(): array {
		return array(
			'transport' => 'streamable_http',
			'proxy'     => null === $this->proxy ? array( 'configured' => false ) : array(
				'configured'          => true,
				'scheme'              => $this->proxy['scheme'],
				'hostname_resolution' => $this->proxy['hostname_resolution'],
			),
		);
	}

	private function classify_request_error( string $error ): string {
		$error = strtolower( $error );
		if ( str_contains( $error, 'proxy' ) || str_contains( $error, 'socks' ) ) {
			return 'proxy_failure';
		}
		if ( str_contains( $error, 'ssl' ) || str_contains( $error, 'tls' ) || str_contains( $error, 'certificate' ) ) {
			return 'tls_failure';
		}
		if ( str_contains( $error, 'timed out' ) || str_contains( $error, 'timeout' ) || str_contains( $error, 'error 28' ) ) {
			return 'connect_timeout';
		}
		return 'connect_failure';
	}

	private function fail( string $failure, string $message ): void {
		$this->diagnostics['failure'] = $failure;
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This is an exception message, not rendered output.
		throw new TransportException( $message );
	}

	/**
	 * Return the remaining shared deadline, capped to this transport's budget.
	 *
	 * @return float Seconds.
	 */
	private function remaining_timeout(): float {
		if ( $this->deadline <= 0.0 ) {
			return $this->request_timeout;
		}

		return min( $this->request_timeout, max( 0.0, $this->deadline - microtime( true ) ) );
	}

	public function receive( ?float $timeout = null ): ?string {
		if ( ! $this->connected ) {
			throw new TransportException( 'Transport is not connected' );
		}

		if ( ! empty( $this->messages ) ) {
			return array_shift( $this->messages );
		}

		if ( null === $timeout || $timeout <= 0 ) {
			return null;
		}

		$deadline = microtime( true ) + $timeout;
		while ( microtime( true ) < $deadline ) {
			usleep( 10000 );
			if ( ! empty( $this->messages ) ) {
				return array_shift( $this->messages );
			}
		}

		return null;
	}

	/**
	 * @return string[] JSON-RPC response messages.
	 */
	private function extract_messages( string $body ): array {
		if ( str_starts_with( ltrim( $body ), '{' ) || str_starts_with( ltrim( $body ), '[' ) ) {
			return array( $body );
		}

		$messages = array();
		$event    = '';
		$lines    = preg_split( "/\r\n|\n|\r/", $body );
		if ( false === $lines ) {
			return array();
		}

		foreach ( $lines as $line ) {
			if ( '' === $line ) {
				if ( '' !== $event ) {
					$messages[] = $event;
					$event      = '';
				}
				continue;
			}

			if ( str_starts_with( $line, 'data:' ) ) {
				$data  = ltrim( substr( $line, 5 ) );
				$event = '' === $event ? $data : $event . "\n" . $data;
			}
		}

		if ( '' !== $event ) {
			$messages[] = $event;
		}

		return $messages;
	}
}
