<?php
/**
 * TCP Transport for MCP Client
 *
 * Connects to an MCP server via TCP socket (e.g., the mcp-bridge).
 * Same JSON-RPC newline-delimited framing as StdioTransport, but
 * over a TCP connection instead of proc_open pipes.
 *
 * Reachability: this class is only ever instantiated by
 * `Intelligence_Context_Client::create_transport()` after an
 * mcp-bridge is confirmed running (a state file with pid+port
 * exists). Bridge spawn and discovery are themselves gated on
 * the fail-closed `intelligence_host_has_shell` extension hook. On
 * managed hosts (WP.com, VIP) no integration enables that capability,
 * no bridge can run, no state
 * file exists, and this transport is never reached. So no separate
 * `fsockopen` capability gate is needed here — failures become
 * `TransportException` from the existing `connect()` error path.
 *
 * @package Intelligence
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fsockopen,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.file_system_operations_fread,WordPress.Security.EscapeOutput.ExceptionNotEscaped -- This transport intentionally talks to a host TCP socket; WP_Filesystem is not applicable.

use Automattic\PhpMcpClient\Transport\AbstractTransport;
use Automattic\PhpMcpClient\Exception\TransportException;

require_once __DIR__ . '/class-intelligence-remote-io-reactor.php';
require_once __DIR__ . '/class-intelligence-mcp-limits.php';

class Intelligence_Tcp_Transport extends AbstractTransport {

	private string $host;
	private int $port;
	private float $connect_timeout;

	/** @var resource|null */
	private $socket = null;

	private string $read_buffer = '';

	/** Per-bridge client auth token presented in the first frame. */
	private string $auth_token;

	/** Maximum bytes buffered for one message. */
	private int $max_message_bytes;

	public function __construct( string $host, int $port, float $connect_timeout = 5.0, string $auth_token = '', int $max_message_bytes = 0 ) {
		$this->host              = $host;
		$this->port              = $port;
		$this->connect_timeout   = $connect_timeout;
		$this->auth_token        = $auth_token;
		$this->max_message_bytes = $max_message_bytes > 0 ? $max_message_bytes : Intelligence_MCP_Limits::max_response_bytes();
	}

	/**
	 * Refresh the bounded socket connection timeout before a delayed handshake.
	 *
	 * @param float $timeout Remaining request budget; zero retains the current timeout.
	 */
	public function set_connect_timeout( float $timeout ): void {
		if ( $timeout > 0.0 ) {
			$this->connect_timeout = $timeout;
		}
	}

	public function connect(): void {
		if ( $this->connected ) {
			return;
		}

		$socket = @fsockopen( $this->host, $this->port, $errno, $errstr, $this->connect_timeout );

		if ( false === $socket ) {
			throw new TransportException( "Failed to connect to MCP bridge at {$this->host}:{$this->port}: {$errstr}" );
		}

		// The bridge closes any client whose first frame lacks its token.
		if ( '' !== $this->auth_token ) {
			$frame = (string) json_encode( array( 'intelligence_bridge_auth' => $this->auth_token ) ) . "\n"; // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The standalone MCP client also runs without WordPress loaded.
			if ( strlen( $frame ) !== (int) fwrite( $socket, $frame ) ) {
				fclose( $socket );
				throw new TransportException( "Failed to authenticate to MCP bridge at {$this->host}:{$this->port}" );
			}
		}

		$this->socket    = $socket;
		$this->connected = true;

		stream_set_blocking( $this->socket, false );
	}

	public function disconnect(): void {
		if ( ! $this->connected || null === $this->socket ) {
			return;
		}

		fclose( $this->socket );
		$this->socket      = null;
		$this->read_buffer = '';
		$this->connected   = false;
	}

	public function send( string $message ): void {
		if ( ! $this->connected || null === $this->socket ) {
			throw new TransportException( 'Transport is not connected' );
		}

		$message = str_replace( array( "\r\n", "\r", "\n" ), '', $message );
		$written = fwrite( $this->socket, $message . "\n" );

		if ( false === $written ) {
			throw new TransportException( 'Failed to write to MCP bridge' );
		}

		fflush( $this->socket );
	}

	public function receive( ?float $timeout = null ): ?string {
		if ( ! $this->connected || null === $this->socket ) {
			throw new TransportException( 'Transport is not connected' );
		}

		$start = microtime( true );

		// Check buffer first.
		$newline_pos = strpos( $this->read_buffer, "\n" );
		if ( false !== $newline_pos ) {
			return $this->extract_message( $newline_pos );
		}

		while ( true ) {
			$remaining = null;
			if ( null !== $timeout ) {
				$elapsed   = microtime( true ) - $start;
				$remaining = $timeout - $elapsed;

				if ( $remaining <= 0 ) {
					return null;
				}
			}

			// Waiting for readability is the only blocking step in this loop,
			// and the only point where a concurrent search pool can overlap
			// this connection's wait with other in-flight targets. Outside of
			// a pool this is exactly the stream_select() this transport has
			// always done directly.
			$ready = Intelligence_Remote_Io_Reactor::wait_readable( $this->socket, $remaining );

			if ( ! $ready ) {
				return null;
			}

			$chunk = fread( $this->socket, 65536 );

			if ( false === $chunk || '' === $chunk ) {
				if ( feof( $this->socket ) ) {
					throw new TransportException( 'MCP bridge connection closed' );
				}
				usleep( 1000 );
				continue;
			}

			// Search only the new chunk: the buffer before it has no newline.
			$offset             = strlen( $this->read_buffer );
			$this->read_buffer .= $chunk;

			$newline_pos = strpos( $this->read_buffer, "\n", $offset );
			if ( false !== $newline_pos ) {
				return $this->extract_message( $newline_pos );
			}

			if ( strlen( $this->read_buffer ) > $this->max_message_bytes ) {
				$this->fail_oversized();
			}
		}
	}

	private function extract_message( int $newline_pos ): string {
		if ( $newline_pos > $this->max_message_bytes ) {
			$this->fail_oversized();
		}
		$message           = substr( $this->read_buffer, 0, $newline_pos );
		$this->read_buffer = substr( $this->read_buffer, $newline_pos + 1 );
		return $message;
	}

	/**
	 * Drop the connection after an oversized message; its framing cannot be recovered.
	 *
	 * @throws TransportException Always.
	 */
	private function fail_oversized(): void {
		$this->disconnect();
		throw new TransportException( Intelligence_MCP_Limits::oversized_message( $this->max_message_bytes ) );
	}
}
