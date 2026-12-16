<?php
/**
 * Request-owned stdio transport with bounded process-group cleanup.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_fclose,WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents,WordPress.WP.AlternativeFunctions.unlink_unlink -- Direct process pipes and the local ownership file are outside WP_Filesystem and HTTP APIs.

use Automattic\PhpMcpClient\Exception\TransportException;
use Automattic\PhpMcpClient\Transport\StdioTransport;

require_once __DIR__ . '/class-intelligence-mcp-limits.php';
if ( ! class_exists( 'Intelligence_Command_Server_Policy' ) ) {
	require_once __DIR__ . '/class-intelligence-command-server-policy.php';
}

/**
 * Prevent direct MCP fallback children from extending the caller deadline.
 */
class Intelligence_Managed_Stdio_Transport extends StdioTransport {

	private float $request_deadline    = 0.0;
	private string $group_state_file   = '';
	private array $cleanup_diagnostics = array();
	private string $frame_buffer       = '';
	private int $max_message_bytes     = 0;

	private const CLEANUP_DEADLOCK_TIMEOUT_SECONDS = 10.0;
	private const CLEANUP_GRACE_TIMEOUT_SECONDS    = 0.1;

	/**
	 * Wrap direct commands in a process-session launcher when POSIX control is available.
	 *
	 * @param string     $command Server command.
	 * @param array      $args    Server arguments.
	 * @param array|null $env     Complete child environment, or null to inherit.
	 *                            Credentials go here, never into `$args`.
	 */
	public function __construct( string $command, array $args = array(), ?array $env = null ) {
		if ( function_exists( 'posix_setsid' ) && function_exists( 'pcntl_exec' ) ) {
			$state_file = tempnam( sys_get_temp_dir(), 'intelligence-stdio-' );
			if ( is_string( $state_file ) ) {
				$this->group_state_file = $state_file;
				parent::__construct(
					PHP_BINARY,
					array_merge( array( dirname( __DIR__ ) . '/bin/direct-stdio-launcher', $state_file, $command ), $args ),
					$env
				);
				return;
			}
		}

		parent::__construct( $command, $args, $env );
	}

	/**
	 * Start the configured command only when the host command-server gate allows it.
	 *
	 * @throws TransportException When command servers are not allowed on this host.
	 */
	public function connect(): void {
		if ( ! Intelligence_Command_Server_Policy::can_spawn_commands() ) {
			throw new TransportException( Intelligence_Command_Server_Policy::spawn_denied_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not rendered output.
		}

		$this->max_message_bytes = Intelligence_MCP_Limits::max_response_bytes();
		$this->frame_buffer      = '';
		parent::connect();
	}

	/**
	 * Read one newline-delimited message, bounded by the configured maximum size.
	 *
	 * @param float|null $timeout Seconds to wait; null waits indefinitely.
	 * @return string|null Message, or null on timeout.
	 * @throws TransportException On process exit, read failure or an oversized message.
	 */
	public function receive( ?float $timeout = null ): ?string {
		$pipes = $this->transport_property_value( 'pipes' );
		if ( ! $this->connected || ! is_array( $pipes ) ) {
			throw new TransportException( 'Transport is not connected' );
		}

		$max         = $this->max_message_bytes > 0 ? $this->max_message_bytes : Intelligence_MCP_Limits::max_response_bytes();
		$newline_pos = strpos( $this->frame_buffer, "\n" );
		if ( false !== $newline_pos ) {
			return $this->extract_frame( $newline_pos, $max );
		}

		$stdout = $pipes[1];
		$stderr = $pipes[2];
		$start  = microtime( true );
		while ( true ) {
			$read   = array( $stdout, $stderr );
			$write  = null;
			$except = null;
			$sec    = null;
			$usec   = null;
			if ( null !== $timeout ) {
				$remaining = $timeout - ( microtime( true ) - $start );
				if ( $remaining <= 0 ) {
					return null;
				}
				$sec  = (int) floor( $remaining );
				$usec = (int) ( ( $remaining - $sec ) * 1000000 );
			}

			$ready = @stream_select( $read, $write, $except, $sec, $usec );
			if ( false === $ready ) {
				throw new TransportException( 'stream_select failed' );
			}
			if ( 0 === $ready ) {
				return null;
			}

			if ( in_array( $stderr, $read, true ) ) {
				$this->discard_stderr( $stderr );
			}

			$chunk = fread( $stdout, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Process pipe.
			if ( false === $chunk ) {
				throw new TransportException( 'Failed to read from MCP server stdout' );
			}
			if ( '' === $chunk ) {
				$process = $this->transport_property_value( 'process' );
				if ( is_resource( $process ) ) {
					$status = proc_get_status( $process );
					if ( ! $status['running'] ) {
						throw new TransportException( 'MCP server process terminated unexpectedly' );
					}
				}
				usleep( 1000 );
				continue;
			}

			// Search only the new chunk: the buffer before it has no newline.
			$offset              = strlen( $this->frame_buffer );
			$this->frame_buffer .= $chunk;
			$newline_pos         = strpos( $this->frame_buffer, "\n", $offset );
			if ( false !== $newline_pos ) {
				return $this->extract_frame( $newline_pos, $max );
			}
			if ( strlen( $this->frame_buffer ) > $max ) {
				$this->fail_oversized( $max );
			}
		}
	}

	/** Return the first buffered message. */
	private function extract_frame( int $newline_pos, int $max ): string {
		if ( $newline_pos > $max ) {
			$this->fail_oversized( $max );
		}
		$message            = substr( $this->frame_buffer, 0, $newline_pos );
		$this->frame_buffer = substr( $this->frame_buffer, $newline_pos + 1 );

		return rtrim( $message, "\r" );
	}

	/**
	 * Stop the child after an oversized message; its framing cannot be recovered.
	 *
	 * @throws TransportException Always.
	 */
	private function fail_oversized( int $max ): void {
		$this->frame_buffer = '';
		$this->disconnect();
		throw new TransportException( Intelligence_MCP_Limits::oversized_message( $max ) ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not rendered output.
	}

	/** Discard available stderr in bounded reads so a chatty child cannot block or grow memory. */
	private function discard_stderr( $stderr ): void {
		for ( $i = 0; $i < 64; $i++ ) {
			$chunk = fread( $stderr, 65536 ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fread -- Process pipe.
			if ( false === $chunk || '' === $chunk ) {
				return;
			}
		}
	}

	/** Set the absolute request deadline that caps the cleanup watchdog. */
	public function set_request_deadline( float $deadline ): void {
		$this->request_deadline = $deadline;
	}

	/** Stop the full owned process group before the vendor transport waits on its root. */
	public function disconnect(): void {
		$process = $this->transport_property_value( 'process' );
		$pipes   = $this->transport_property_value( 'pipes' );
		$group   = $this->isolated_group_pid();
		$root    = $this->root_process_pid( $process );

		// Do not infer completion from a grace period: inspect the process group,
		// root process, and inherited stdio streams before escalating.
		$this->signal_owned_process( $process, $group, 15 );
		$signals        = array( 'SIGTERM' );
		$terminal       = $this->cleanup_is_terminal( $process, $pipes, $group );
		$grace_deadline = microtime( true ) + self::CLEANUP_GRACE_TIMEOUT_SECONDS;
		if ( $this->request_deadline > 0.0 ) {
			$grace_deadline = min( $grace_deadline, $this->request_deadline );
		}
		while ( ! $terminal && microtime( true ) < $grace_deadline ) {
			usleep( 10000 );
			$terminal = $this->cleanup_is_terminal( $process, $pipes, $group );
		}
		if ( ! $terminal ) {
			$this->signal_owned_process( $process, $group, 9 );
			$signals[] = 'SIGKILL';
		}

		$deadline = microtime( true ) + self::CLEANUP_DEADLOCK_TIMEOUT_SECONDS;
		if ( $this->request_deadline > 0.0 ) {
			$deadline = min( $deadline, $this->request_deadline );
		}
		while ( ! $terminal && microtime( true ) < $deadline ) {
			usleep( 10000 );
			$terminal = $this->cleanup_is_terminal( $process, $pipes, $group );
		}
		$this->cleanup_diagnostics = $this->cleanup_state( $process, $pipes, $group, $root, $signals, $terminal );

		if ( is_array( $pipes ) ) {
			foreach ( $pipes as $pipe ) {
				if ( is_resource( $pipe ) ) {
					fclose( $pipe );
				}
			}
		}
		$this->set_transport_property( 'pipes', null );

		if ( is_resource( $process ) && $this->process_is_terminal( $process ) ) {
			proc_close( $process );
		}
		$this->set_transport_property( 'process', null );
		$this->set_transport_property( 'read_buffer', '' );
		$this->frame_buffer = '';
		$this->set_transport_property( 'connected', false );
		if ( '' !== $this->group_state_file ) {
			@unlink( $this->group_state_file );
			$this->group_state_file = '';
		}
	}

	/** Return credential-free cleanup state for a failed direct-stdio request. */
	public function diagnostics(): array {
		return array( 'cleanup' => $this->cleanup_diagnostics );
	}

	/**
	 * Return the isolated group leader recorded by the launcher.
	 *
	 * @return int Group leader PID, or zero when isolation is unavailable.
	 */
	private function isolated_group_pid(): int {
		if ( '' === $this->group_state_file || ! function_exists( 'posix_kill' ) ) {
			return 0;
		}
		$state = json_decode( (string) @file_get_contents( $this->group_state_file ), true );
		$pid   = is_array( $state ) && ! empty( $state['isolated'] ) ? (int) ( $state['pid'] ?? 0 ) : 0;
		return $pid > 0 ? $pid : 0;
	}

	/** Signal the isolated group when available, otherwise only the owned root. */
	private function signal_owned_process( $process, int $group, int $signal ): void {
		if ( $group > 0 ) {
			@posix_kill( -$group, $signal );
			return;
		}
		if ( is_resource( $process ) ) {
			proc_terminate( $process, $signal );
		}
	}

	/** Check every observable ownership boundary without using elapsed time as correctness. */
	private function cleanup_is_terminal( $process, $pipes, int $group ): bool {
		$status           = is_resource( $process ) ? proc_get_status( $process ) : null;
		$process_terminal = ! is_array( $status ) || ! $status['running'];
		$group_terminal   = ! $this->process_group_is_running( $group );
		$streams_terminal = true;
		foreach ( is_array( $pipes ) ? $pipes : array() as $index => $pipe ) {
			if ( 0 === $index ) {
				continue;
			}
			if ( is_resource( $pipe ) && ! $this->stream_is_terminal( $pipe ) ) {
				$streams_terminal = false;
			}
		}

		return $process_terminal && $group_terminal && $streams_terminal;
	}

	/** Drain a ready pipe before testing EOF so buffered child output cannot mask closure. */
	private function stream_is_terminal( $pipe ): bool {
		if ( feof( $pipe ) ) {
			return true;
		}
		$read   = array( $pipe );
		$write  = null;
		$except = null;
		if ( 0 < @stream_select( $read, $write, $except, 0, 0 ) ) {
			@stream_get_contents( $pipe );
		}
		return feof( $pipe );
	}

	/** Build bounded diagnostics when cleanup completes or reaches the deadlock watchdog. */
	private function cleanup_state( $process, $pipes, int $group, int $root, array $signals, bool $terminal ): array {
		$open_streams = 0;
		foreach ( is_array( $pipes ) ? $pipes : array() as $index => $pipe ) {
			if ( 0 === $index ) {
				continue;
			}
			if ( is_resource( $pipe ) && ! feof( $pipe ) ) {
				++$open_streams;
			}
		}

		$status = is_resource( $process ) ? proc_get_status( $process ) : null;
		return array(
			'outcome'               => $terminal ? 'terminal' : 'deadlock_timeout',
			'root_pid'              => $root,
			'process_group_pid'     => $group,
			'signals'               => $signals,
			'process_running'       => is_array( $status ) && $status['running'],
			'process_group_running' => $this->process_group_is_running( $group ),
			'open_streams'          => $open_streams,
		);
	}

	/** Distinguish executable group members from unreaped exit records. */
	private function process_group_is_running( int $group ): bool {
		if ( $group <= 0 || ! @posix_kill( -$group, 0 ) ) {
			return false;
		}
		if ( ! function_exists( 'shell_exec' ) ) {
			return true;
		}

		// kill(0) includes zombies, which cannot execute or hold pipes open.
		// Keep unknown observation conservative; only a complete ps snapshot proves exit.
		$output = shell_exec( 'LC_ALL=C ps -e -o pgid= -o stat= 2>/dev/null && printf "\\n__INTELLIGENCE_PS_OK"' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec -- Guarded above; OS process state is unavailable through WordPress APIs.
		if ( ! is_string( $output ) || ! str_ends_with( $output, "\n__INTELLIGENCE_PS_OK" ) ) {
			return true;
		}
		foreach ( explode( "\n", trim( substr( $output, 0, -strlen( "\n__INTELLIGENCE_PS_OK" ) ) ) ) as $line ) {
			if ( ! preg_match( '/^\s*(\d+)\s+([A-Za-z][A-Za-z<+NsLl]*)\s*$/', $line, $matches ) ) {
				return true;
			}
			if ( $group === (int) $matches[1] && 'Z' !== $matches[2][0] ) {
				return true;
			}
		}
		return false;
	}

	/** Return the direct root PID for diagnostics. */
	private function root_process_pid( $process ): int {
		$status = is_resource( $process ) ? proc_get_status( $process ) : array();
		return (int) ( $status['pid'] ?? 0 );
	}

	/** Reap the direct root once it has exited even if another boundary timed out. */
	private function process_is_terminal( $process ): bool {
		$status = is_resource( $process ) ? proc_get_status( $process ) : null;
		return ! is_array( $status ) || ! $status['running'];
	}

	/** Read a vendor transport property without making its internals public. */
	private function transport_property_value( string $name ): mixed {
		$property = $this->transport_property( $name );
		if ( null === $property ) {
			return null;
		}
		try {
			return $property->getValue( $this );
		} catch ( \Throwable $error ) {
			unset( $error );
			return null;
		}
	}

	/** Update vendor lifecycle state after bounded cleanup. */
	private function set_transport_property( string $name, mixed $value ): void {
		$property = $this->transport_property( $name );
		if ( null === $property ) {
			return;
		}
		try {
			$property->setValue( $this, $value );
		} catch ( \Throwable $error ) {
			unset( $error );
		}
	}

	/** Find private and protected lifecycle fields across the transport hierarchy. */
	private function transport_property( string $name ): ?\ReflectionProperty {
		$class = new \ReflectionObject( $this );
		do {
			if ( $class->hasProperty( $name ) ) {
				return $class->getProperty( $name );
			}
			$class = $class->getParentClass();
		} while ( false !== $class );

		return null;
	}
}
