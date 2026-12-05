<?php
/**
 * Scoped request deadline helpers for context-server operations.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Context_Request_Deadline {

	/**
	 * Deadline stacks keyed by execution context.
	 *
	 * Concurrent remote-search targets each run inside their own PHP Fiber
	 * (see Intelligence_Search_Remote_Concurrency). Fibers interleave a single
	 * call stack cooperatively, so a single shared stack here would let one
	 * fiber's push/pop corrupt another's in-flight deadline. Keying by the
	 * current fiber's object id (0 for the non-fiber "main" context) gives
	 * every concurrently-running target its own isolated stack while leaving
	 * every existing non-fiber call path byte-for-byte unchanged.
	 *
	 * @var array<int, float[]> Unix timestamps with microsecond precision.
	 */
	private static array $deadlines = array();

	/**
	 * Resolve the deadline-stack key for the currently running execution context.
	 *
	 * @return int 0 outside of any fiber; otherwise the running fiber's object id.
	 */
	private static function context_key(): int {
		if ( ! class_exists( \Fiber::class ) ) {
			return 0;
		}

		$fiber = \Fiber::getCurrent();
		return null !== $fiber ? spl_object_id( $fiber ) : 0;
	}

	/**
	 * Run a callback with a deadline that nested MCP calls must honor.
	 *
	 * @param float    $timeout Seconds; zero leaves the callback unbounded.
	 * @param callable $callback Callback to execute.
	 * @return mixed Callback return value.
	 */
	public static function run( float $timeout, callable $callback ) {
		if ( $timeout <= 0.0 ) {
			return $callback();
		}

		$key                       = self::context_key();
		self::$deadlines[ $key ][] = microtime( true ) + $timeout;
		try {
			return $callback();
		} finally {
			array_pop( self::$deadlines[ $key ] );
			if ( empty( self::$deadlines[ $key ] ) ) {
				unset( self::$deadlines[ $key ] );
			}
		}
	}

	/**
	 * Return the remaining scoped request time, or infinity when unbounded.
	 *
	 * @return float Seconds remaining.
	 */
	public static function remaining(): float {
		$stack = self::$deadlines[ self::context_key() ] ?? array();
		if ( empty( $stack ) ) {
			return INF;
		}

		$deadline = end( $stack );
		return max( 0.0, $deadline - microtime( true ) );
	}

	/**
	 * Keep a nested MCP operation inside its enclosing request budget.
	 *
	 * @param float $timeout Requested operation timeout in seconds.
	 * @return float Effective timeout in seconds.
	 */
	public static function clamp( float $timeout ): float {
		return min( $timeout, self::remaining() );
	}
}
