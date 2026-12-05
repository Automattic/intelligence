<?php
/**
 * Bounded concurrent executor for independent remote search targets.
 *
 * Runs each target's blocking work inside a PHP Fiber and multiplexes their
 * transport waits through Intelligence_Remote_Io_Reactor + stream_select(),
 * so wall time approaches the slowest target instead of their sum. This is
 * generic: it knows nothing about MCP, providers, or any specific server —
 * only that $execute($target) does blocking I/O and returns an array.
 *
 * Falls back to plain sequential execution (byte-identical to calling
 * $execute() in a foreach loop) whenever PHP Fibers are unavailable, the
 * effective cap is 1, or there is at most one target — so every existing
 * single-target call path is completely unaffected by this class existing.
 *
 * @package Intelligence\Search
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../class-intelligence-remote-io-reactor.php';

class Intelligence_Search_Remote_Concurrency {

	/**
	 * Run $targets through $execute with a bounded number in flight at once.
	 *
	 * @param array<int,mixed> $targets Opaque target descriptors, in submission order.
	 * @param callable         $execute function( mixed $target ): array Runs one
	 *                                  target's full blocking work and returns its
	 *                                  normalized outcome. Must not assume any
	 *                                  particular execution order relative to
	 *                                  other targets.
	 * @param array             $opts {
	 *     @type int      $cap             Max in-flight targets. Default: the
	 *                                     `intelligence_remote_search_concurrency` filter, 24.
	 *     @type float    $deadline        Absolute microtime(true) deadline; 0 or
	 *                                     absent resolves from the ambient
	 *                                     Intelligence_Context_Request_Deadline, else unbounded.
	 *     @type int      $max_retries     Back-pressure retries per target. Default 2.
	 *     @type callable $group           function( mixed $target ): string. Targets
	 *                                     sharing a group share one cap; distinct
	 *                                     groups run side by side. Default puts
	 *                                     every target in one group.
	 *     @type callable $is_backpressure function( array $result ): bool. A true
	 *                                     result is treated as transient capacity
	 *                                     refusal, not a target failure, and is
	 *                                     retried within the pool while the
	 *                                     deadline allows. Default matches the
	 *                                     bridge's "concurrency limit" refusal.
	 *     @type array<string,callable> $idle Blocking tasks with no I/O to wait on.
	 *                                     Each runs once, while every in-flight
	 *                                     target is waiting and none is ready, so
	 *                                     its time overlaps the targets' I/O. Tasks
	 *                                     left when the targets finish run then.
	 * }
	 * @return array{completed: array<int,array{target:mixed,result:array}>, unfinished: array<int,mixed>, idle: array<string,mixed>}
	 *               `completed` preserves submission order. `unfinished` lists
	 *               targets that never got a result before the deadline. `idle`
	 *               holds each idle task's return value under its key.
	 */
	public static function run( array $targets, callable $execute, array $opts = array() ): array {
		$targets = array_values( $targets );
		$idle    = array_filter( (array) ( $opts['idle'] ?? array() ), 'is_callable' );
		if ( empty( $targets ) ) {
			return array(
				'completed'  => array(),
				'unfinished' => array(),
				'idle'       => self::run_idle( $idle ),
			);
		}

		$cap             = max( 1, (int) ( $opts['cap'] ?? self::default_cap() ) );
		$deadline        = self::resolve_deadline( isset( $opts['deadline'] ) ? (float) $opts['deadline'] : 0.0 );
		$max_retries     = max( 0, (int) ( $opts['max_retries'] ?? 2 ) );
		$is_backpressure = is_callable( $opts['is_backpressure'] ?? null )
			? $opts['is_backpressure']
			: array( __CLASS__, 'default_is_backpressure' );
		$group           = is_callable( $opts['group'] ?? null )
			? $opts['group']
			: static fn(): string => '';

		if ( $cap <= 1 || count( $targets ) <= 1 || ! class_exists( \Fiber::class ) ) {
			$idle_done = self::run_idle( $idle );
			return self::run_sequential( $targets, $execute, $deadline, $idle_done );
		}

		return self::run_pooled( $targets, $execute, $cap, $deadline, $max_retries, $is_backpressure, $group, $idle );
	}

	/**
	 * Run idle tasks, keeping each return value under its key.
	 *
	 * @param array<string,callable> $tasks Idle tasks.
	 * @return array<string,mixed>
	 */
	private static function run_idle( array $tasks ): array {
		$done = array();
		foreach ( $tasks as $key => $task ) {
			$done[ $key ] = $task();
		}
		return $done;
	}

	/**
	 * Resolve the filterable default in-flight cap.
	 *
	 * Lanes of one server share its connection, so the cap bounds concurrent
	 * calls to one upstream rather than bridge clients. It admits every lane
	 * of a broad search (one per provider search tool) at once.
	 *
	 * @return int
	 */
	public static function default_cap(): int {
		$cap = function_exists( 'apply_filters' )
			? (int) apply_filters( 'intelligence_remote_search_concurrency', 24 )
			: 24;

		return max( 1, $cap );
	}

	/**
	 * Whether a target's result signals the bridge's concurrency-limit refusal.
	 *
	 * That refusal is back-pressure, not a provider failure: the target is
	 * retried within the pool rather than recorded as a final outcome.
	 *
	 * @param array $result Target result as returned by $execute().
	 * @return bool
	 */
	public static function default_is_backpressure( array $result ): bool {
		$error = '';
		if ( is_string( $result['error'] ?? null ) ) {
			$error = $result['error'];
		}

		return '' !== $error && false !== stripos( $error, 'concurrency limit' );
	}

	/**
	 * Resolve the pool's absolute deadline.
	 *
	 * @param float $explicit Caller-supplied absolute microtime(true) deadline; 0 defers to the ambient budget.
	 * @return float Absolute microtime(true) deadline, or 0.0 when unbounded.
	 */
	private static function resolve_deadline( float $explicit ): float {
		if ( $explicit > 0.0 ) {
			return $explicit;
		}

		if ( class_exists( 'Intelligence_Context_Request_Deadline' ) ) {
			$remaining = Intelligence_Context_Request_Deadline::remaining();
			if ( is_finite( $remaining ) ) {
				return microtime( true ) + $remaining;
			}
		}

		return 0.0;
	}

	/**
	 * Run every target in submission order, one at a time.
	 *
	 * Identical in shape and behavior to what callers did before pooling
	 * existed: this is the exact fallback path, not a re-implementation.
	 *
	 * @param array<string,mixed> $idle_done Idle task results, already run.
	 * @return array{completed: array<int,array{target:mixed,result:array}>, unfinished: array<int,mixed>, idle: array<string,mixed>}
	 */
	private static function run_sequential( array $targets, callable $execute, float $deadline, array $idle_done ): array {
		$completed  = array();
		$unfinished = array();

		foreach ( $targets as $target ) {
			if ( $deadline > 0.0 && microtime( true ) >= $deadline ) {
				$unfinished[] = $target;
				continue;
			}

			$completed[] = array(
				'target' => $target,
				'result' => self::normalize_result( $execute( $target ) ),
			);
		}

		return array(
			'completed'  => $completed,
			'unfinished' => $unfinished,
			'idle'       => $idle_done,
		);
	}

	/**
	 * Run every target through a bounded pool of cooperative fibers.
	 *
	 * @param array<string,callable> $idle Idle tasks, run while every in-flight target waits.
	 * @return array{completed: array<int,array{target:mixed,result:array}>, unfinished: array<int,mixed>, idle: array<string,mixed>}
	 */
	private static function run_pooled( array $targets, callable $execute, int $cap, float $deadline, int $max_retries, callable $is_backpressure, callable $group, array $idle ): array {
		$queue = array();
		foreach ( $targets as $index => $target ) {
			$queue[] = array(
				'index'   => $index,
				'target'  => $target,
				'retries' => 0,
				'drain'   => 0,
			);
		}

		$completed  = array(); // index => array{target,result}
		$unfinished = array(); // list of targets
		$inflight   = array(); // Keyed by fiber object id: fiber, job, and wait.
		$idle_done  = array(); // Idle task key => return value.

		// Bounded number of forced "resume(false)" passes used to unwind a
		// fiber still running after the pool's own deadline has passed. Real
		// per-target work shares the same deadline budget (see
		// Intelligence_Context_Request_Deadline) and terminates on its next
		// budget check; this only guards against a target that ignores it.
		$max_drain_attempts = 3;

		while ( ! empty( $queue ) || ! empty( $inflight ) ) {
			$now          = microtime( true );
			$deadline_hit = $deadline > 0.0 && $now >= $deadline;

			if ( $deadline_hit ) {
				foreach ( $queue as $job ) {
					$unfinished[] = $job['target'];
				}
				$queue = array();
			} else {
				// Refill every free slot of every group, in queue order. A job that
				// finishes immediately frees its slot again, and a back-pressure
				// retry re-enters the queue.
				do {
					$position = self::next_startable( $queue, $inflight, $cap, $group );
					if ( null !== $position ) {
						$job = array_splice( $queue, $position, 1 )[0];
						self::start_job( $job, $execute, $deadline, $max_retries, $is_backpressure, $inflight, $completed, $queue );
					}
				} while ( null !== $position );
			}

			if ( empty( $inflight ) ) {
				break;
			}

			self::service_inflight( $inflight, $completed, $queue, $unfinished, $deadline, $deadline_hit, $max_retries, $is_backpressure, $max_drain_attempts, $idle, $idle_done );
		}

		ksort( $completed );

		return array(
			'completed'  => array_values( $completed ),
			'unfinished' => $unfinished,
			'idle'       => $idle_done + self::run_idle( $idle ),
		);
	}

	/**
	 * Position of the first queued job whose group has a free slot.
	 *
	 * @param array<int,array> $queue    Queued jobs.
	 * @param array<int,array> $inflight In-flight entries.
	 * @param int              $cap      Per-group in-flight cap.
	 * @param callable         $group    Target grouping.
	 * @return int|null Queue position, or null when every group is full or the queue is empty.
	 */
	private static function next_startable( array $queue, array $inflight, int $cap, callable $group ): ?int {
		$load = array();
		foreach ( $inflight as $entry ) {
			$key          = (string) $group( $entry['job']['target'] );
			$load[ $key ] = ( $load[ $key ] ?? 0 ) + 1;
		}
		foreach ( $queue as $position => $job ) {
			if ( ( $load[ (string) $group( $job['target'] ) ] ?? 0 ) < $cap ) {
				return $position;
			}
		}

		return null;
	}

	/**
	 * Start one queued job as a fresh fiber and record its progress.
	 */
	private static function start_job( array $job, callable $execute, float $deadline, int $max_retries, callable $is_backpressure, array &$inflight, array &$completed, array &$queue ): void {
		$fiber   = new \Fiber( $execute );
		$reactor = new Intelligence_Remote_Io_Reactor();
		$reactor->bind( $fiber );

		try {
			$wait = $fiber->start( $job['target'] );
		} catch ( \Throwable $e ) {
			Intelligence_Remote_Io_Reactor::unbind( $fiber );
			$completed[ $job['index'] ] = array(
				'target' => $job['target'],
				'result' => self::exception_result( $e ),
			);
			return;
		}

		self::handle_progress( $fiber, $job, $wait, $inflight, $completed, $queue, $deadline, $max_retries, $is_backpressure );
	}

	/**
	 * Resume one suspended job and record its progress.
	 */
	private static function resume_job( array $entry, bool $ready, float $deadline, int $max_retries, callable $is_backpressure, array &$inflight, array &$completed, array &$queue ): void {
		$fiber = $entry['fiber'];

		try {
			$wait = $fiber->resume( $ready );
		} catch ( \Throwable $e ) {
			Intelligence_Remote_Io_Reactor::unbind( $fiber );
			$completed[ $entry['job']['index'] ] = array(
				'target' => $entry['job']['target'],
				'result' => self::exception_result( $e ),
			);
			return;
		}

		self::handle_progress( $fiber, $entry['job'], $wait, $inflight, $completed, $queue, $deadline, $max_retries, $is_backpressure );
	}

	/**
	 * Common outcome handling shared by starting and resuming a job's fiber.
	 *
	 * @param mixed $wait Value the fiber suspended with, or its return shape when terminated.
	 */
	private static function handle_progress( \Fiber $fiber, array $job, $wait, array &$inflight, array &$completed, array &$queue, float $deadline, int $max_retries, callable $is_backpressure ): void {
		if ( $fiber->isTerminated() ) {
			Intelligence_Remote_Io_Reactor::unbind( $fiber );
			$result = self::normalize_result( $fiber->getReturn() );
			$now    = microtime( true );

			$can_retry = $job['retries'] < $max_retries
				&& ( 0.0 >= $deadline || $now < $deadline )
				&& $is_backpressure( $result );

			if ( $can_retry ) {
				$job['retries'] = $job['retries'] + 1;
				$queue[]        = $job;
				return;
			}

			$completed[ $job['index'] ] = array(
				'target' => $job['target'],
				'result' => $result,
			);
			return;
		}

		$fid              = spl_object_id( $fiber );
		$inflight[ $fid ] = array(
			'fiber' => $fiber,
			'job'   => $job,
			'wait'  => is_array( $wait ) ? $wait : array(
				'stream' => null,
				'until'  => microtime( true ),
			),
		);
	}

	/**
	 * Wait for at least one in-flight job to make progress, then advance it.
	 *
	 * Builds one shared stream_select() covering every in-flight target's
	 * socket, bounded by the earliest of any target's own wait window or the
	 * pool's overall deadline — the core of turning N sequential blocking
	 * waits into one wait for whichever target is ready first.
	 *
	 * While idle tasks remain, the wait is a poll: when no target is ready,
	 * one idle task runs in place of the wait.
	 */
	private static function service_inflight( array &$inflight, array &$completed, array &$queue, array &$unfinished, float $deadline, bool $deadline_hit, int $max_retries, callable $is_backpressure, int $max_drain_attempts, array &$idle, array &$idle_done ): void {
		$read      = array();
		$min_until = null;

		foreach ( $inflight as $fid => $entry ) {
			$stream = $entry['wait']['stream'] ?? null;
			$until  = $entry['wait']['until'] ?? null;

			if ( ! $deadline_hit && is_resource( $stream ) ) {
				$read[ $fid ] = $stream;
			}
			if ( null !== $until && ( null === $min_until || $until < $min_until ) ) {
				$min_until = $until;
			}
		}

		if ( $deadline > 0.0 && ( null === $min_until || $deadline < $min_until ) ) {
			$min_until = $deadline;
		}
		$has_idle = ! $deadline_hit && ! empty( $idle );
		if ( $has_idle ) {
			// Poll rather than wait, so an idle task can run when no target is ready.
			$min_until = null === $min_until ? microtime( true ) : min( $min_until, microtime( true ) );
		}

		if ( $deadline_hit ) {
			$read = array();
		} elseif ( ! empty( $read ) ) {
			$timeout = null === $min_until ? null : max( 0.0, $min_until - microtime( true ) );
			$write   = null;
			$except  = null;

			if ( null !== $timeout ) {
				$tv_sec  = (int) floor( $timeout );
				$tv_usec = (int) round( ( $timeout - $tv_sec ) * 1000000 );
			} else {
				$tv_sec  = null;
				$tv_usec = null;
			}

			// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- transient EINTR is handled by re-looping.
			$ready = @stream_select( $read, $write, $except, $tv_sec, $tv_usec );
			if ( false === $ready ) {
				$read = array();
				usleep( 1000 );
			}
		} elseif ( null !== $min_until ) {
			$sleep = max( 0.0, $min_until - microtime( true ) );
			if ( $sleep > 0.0 ) {
				usleep( (int) min( 50000, round( $sleep * 1000000 ) ) );
			}
		}

		$settle_now = microtime( true );
		if ( $has_idle && empty( $read ) && ( null === $min_until || $min_until <= $settle_now ) && ! self::any_wait_expired( $inflight, $settle_now ) ) {
			$key  = (string) array_key_first( $idle );
			$task = $idle[ $key ];
			unset( $idle[ $key ] );
			$idle_done[ $key ] = $task();
			return;
		}

		foreach ( $inflight as $fid => $entry ) {
			$is_ready  = ! $deadline_hit && isset( $read[ $fid ] );
			$until     = $entry['wait']['until'] ?? null;
			$timed_out = $deadline_hit || ( null !== $until && $until <= $settle_now );

			if ( ! $is_ready && ! $timed_out ) {
				continue;
			}

			unset( $inflight[ $fid ] );

			if ( $deadline_hit ) {
				$attempts = $entry['job']['drain'] + 1;
				if ( $attempts > $max_drain_attempts ) {
					// The target ignored its shared deadline budget after
					// repeated abandonment signals; stop resuming it rather
					// than spin, and report it as unfinished coverage.
					$unfinished[] = $entry['job']['target'];
					continue;
				}
				$entry['job']['drain'] = $attempts;
			}

			self::resume_job( $entry, $is_ready, $deadline, $max_retries, $is_backpressure, $inflight, $completed, $queue );
		}
	}

	/**
	 * Whether any in-flight target's own wait window has closed.
	 *
	 * @param array<int,array> $inflight In-flight entries.
	 * @param float            $now      Current time.
	 */
	private static function any_wait_expired( array $inflight, float $now ): bool {
		foreach ( $inflight as $entry ) {
			$until = $entry['wait']['until'] ?? null;
			if ( null !== $until && $until <= $now ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Normalize a target's return value to an array so downstream shape checks are safe.
	 *
	 * @param mixed $value Raw fiber return value.
	 * @return array
	 */
	private static function normalize_result( $value ): array {
		return is_array( $value ) ? $value : array( 'value' => $value );
	}

	/**
	 * Build the result shape used when a target's execution throws.
	 *
	 * @return array
	 */
	private static function exception_result( \Throwable $e ): array {
		return array(
			'error'     => $e->getMessage(),
			'exception' => get_class( $e ),
		);
	}
}
