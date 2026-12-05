<?php
/**
 * Fiber-driven, stream_select-based I/O multiplexer for concurrent remote calls.
 *
 * Any blocking transport wait (a socket read) can cooperate with a bound
 * concurrency pool by calling Intelligence_Remote_Io_Reactor::wait_readable()
 * instead of calling stream_select() itself. When the caller is not running
 * inside a fiber bound to an active reactor -- the overwhelmingly common
 * case, and every call path that exists today -- this performs the exact
 * same direct, blocking stream_select the caller would have done itself, so
 * behavior is unchanged unless Intelligence_Search_Remote_Concurrency has
 * explicitly opted a fiber in.
 *
 * This class knows nothing about MCP, JSON-RPC, or any provider. It is a
 * generic single-socket-wait primitive that a transport calls once per read
 * attempt; the transport still owns framing, buffering, and retries.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fsockopen -- This reactor multiplexes existing host sockets; WP_Filesystem is not applicable.

class Intelligence_Remote_Io_Reactor {

	/**
	 * Reactor instance bound to each currently-pooled fiber.
	 *
	 * @var \WeakMap<\Fiber,self>|null
	 */
	private static ?\WeakMap $owners = null;

	/**
	 * Bind a fiber to this reactor instance so its transport waits cooperate
	 * with the pool driver instead of blocking the whole process.
	 *
	 * @param \Fiber $fiber Fiber about to be started by the pool.
	 */
	public function bind( \Fiber $fiber ): void {
		if ( null === self::$owners ) {
			self::$owners = new \WeakMap();
		}
		self::$owners[ $fiber ] = $this;
	}

	/**
	 * Release a fiber once it has terminated or is being abandoned.
	 *
	 * @param \Fiber $fiber Fiber to release.
	 */
	public static function unbind( \Fiber $fiber ): void {
		if ( null !== self::$owners && isset( self::$owners[ $fiber ] ) ) {
			unset( self::$owners[ $fiber ] );
		}
	}

	/**
	 * Resolve the reactor bound to the currently running fiber, if any.
	 *
	 * @return self|null
	 */
	private static function owner_for_current_fiber(): ?self {
		if ( ! class_exists( \Fiber::class ) || null === self::$owners ) {
			return null;
		}

		$fiber = \Fiber::getCurrent();
		if ( null === $fiber ) {
			return null;
		}

		return self::$owners[ $fiber ] ?? null;
	}

	/**
	 * Whether the current caller runs in a pool fiber that yields while waiting.
	 *
	 * @return bool
	 */
	public static function cooperative(): bool {
		return null !== self::owner_for_current_fiber();
	}

	/**
	 * Pause the current caller for a number of seconds.
	 *
	 * Inside a pool fiber this yields to the other in-flight targets for the
	 * duration; otherwise it sleeps.
	 *
	 * @param float $seconds Seconds to pause.
	 */
	public static function sleep( float $seconds ): void {
		if ( $seconds <= 0.0 ) {
			return;
		}

		if ( self::cooperative() ) {
			\Fiber::suspend(
				array(
					'stream' => null,
					'until'  => microtime( true ) + $seconds,
				)
			);
			return;
		}

		usleep( (int) round( $seconds * 1000000 ) );
	}

	/**
	 * Wait for a stream to become readable.
	 *
	 * Cooperates with a bound pool reactor when one is active for the
	 * currently running fiber; otherwise performs a direct, blocking
	 * stream_select exactly as an unpooled caller always has.
	 *
	 * @param resource   $stream  Stream resource to watch for readability.
	 * @param float|null $timeout Seconds to wait; null waits indefinitely.
	 * @return bool True once the stream is (likely) readable, false on timeout.
	 */
	public static function wait_readable( $stream, ?float $timeout ): bool {
		$reactor = self::owner_for_current_fiber();
		if ( null !== $reactor ) {
			return $reactor->suspend_until_readable( $stream, $timeout );
		}

		return self::blocking_wait_readable( $stream, $timeout );
	}

	/**
	 * Suspend the current fiber until the pool driver reports readiness.
	 *
	 * The pool driver resumes the fiber with a bool: true when its stream
	 * was selected as readable, false when its own wait window elapsed or
	 * the pool's overall deadline was reached first.
	 *
	 * @param resource   $stream  Stream resource to watch for readability.
	 * @param float|null $timeout Seconds to wait; null waits indefinitely.
	 * @return bool
	 */
	private function suspend_until_readable( $stream, ?float $timeout ): bool {
		$until = null === $timeout ? null : microtime( true ) + $timeout;

		return (bool) \Fiber::suspend(
			array(
				'stream' => $stream,
				'until'  => $until,
			)
		);
	}

	/**
	 * Perform the same direct stream_select wait used before pooling existed.
	 *
	 * @param resource   $stream  Stream resource to watch for readability.
	 * @param float|null $timeout Seconds to wait; null waits indefinitely.
	 * @return bool
	 */
	public static function blocking_wait_readable( $stream, ?float $timeout ): bool {
		if ( null !== $timeout && $timeout <= 0.0 ) {
			return false;
		}

		$read   = array( $stream );
		$write  = null;
		$except = null;

		if ( null !== $timeout ) {
			$tv_sec  = (int) floor( $timeout );
			$tv_usec = (int) round( ( $timeout - $tv_sec ) * 1000000 );
		} else {
			$tv_sec  = null;
			$tv_usec = null;
		}

		// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- stream_select emits E_WARNING on EINTR; the return value is what matters.
		$ready = @stream_select( $read, $write, $except, $tv_sec, $tv_usec );

		return false !== $ready && $ready > 0;
	}
}
