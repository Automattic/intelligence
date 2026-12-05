<?php
/**
 * Smoke test for the bounded concurrent remote-search pool.
 *
 * Each target waits on a real child process that answers after a fixed
 * latency, through Intelligence_Remote_Io_Reactor::wait_readable(): the same
 * call Intelligence_Tcp_Transport makes while waiting on the MCP bridge.
 *
 * Run: php tests/search/remote-concurrency-smoke.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

require_once __DIR__ . '/../../inc/class-intelligence-context-request-deadline.php';
require_once __DIR__ . '/../../inc/search/class-intelligence-search-remote-concurrency.php';

$passed = 0;
$failed = 0;
$assert = static function ( bool $ok, string $label ) use ( &$passed, &$failed ): void {
	echo ( $ok ? '  ok  ' : '  FAIL ' ) . $label . "\n";
	$ok ? ++$passed : ++$failed;
};

/** Open a pipe that becomes readable after $latency seconds. */
$delayed = static function ( float $latency ): array {
	$process = proc_open(
		array( PHP_BINARY, '-r', 'usleep(' . (int) ( $latency * 1000000 ) . '); echo "x";' ),
		array( 1 => array( 'pipe', 'w' ) ),
		$pipes
	);
	return array( $process, $pipes[1] );
};

$inflight     = 0;
$max_inflight = 0;
$lane         = static function ( float $latency, array $extra = array() ) use ( $delayed, &$inflight, &$max_inflight ): callable {
	return static function ( $target ) use ( $latency, $extra, $delayed, &$inflight, &$max_inflight ): array {
		++$inflight;
		$max_inflight = max( $max_inflight, $inflight );
		list( $process, $stream ) = $delayed( $latency );
		$ready = Intelligence_Remote_Io_Reactor::wait_readable( $stream, 5.0 );
		if ( ! $ready ) {
			proc_terminate( $process );
		}
		fclose( $stream );
		proc_close( $process );
		--$inflight;
		return array_merge( array( 'target' => $target, 'ready' => $ready ), $extra );
	};
};

$latency = 0.4;
$targets = array( 'a', 'b', 'c', 'd', 'e', 'f' );

echo "[pool] concurrency\n";
$start      = microtime( true );
$sequential = Intelligence_Search_Remote_Concurrency::run( $targets, $lane( $latency ), array( 'cap' => 1 ) );
$seq_wall   = microtime( true ) - $start;

$max_inflight = 0;
$start        = microtime( true );
$pooled       = Intelligence_Search_Remote_Concurrency::run( $targets, $lane( $latency ), array( 'cap' => 3 ) );
$pool_wall    = microtime( true ) - $start;

$assert( $seq_wall >= count( $targets ) * $latency, sprintf( 'sequential path takes the sum of latencies (%.2fs)', $seq_wall ) );
$assert( $pool_wall < $seq_wall / 2, sprintf( 'cap 3 over 6 targets takes about two latencies (%.2fs vs %.2fs)', $pool_wall, $seq_wall ) );
$assert( $max_inflight <= 3 && $max_inflight >= 2, "in-flight never exceeds the cap (max {$max_inflight})" );
$assert( array_column( array_column( $pooled['completed'], 'result' ), 'target' ) === $targets, 'results keep submission order' );
$assert( array_column( $pooled['completed'], 'result' ) === array_column( $sequential['completed'], 'result' ), 'pooled results equal the sequential path' );
$assert( array() === $pooled['unfinished'], 'nothing unfinished without a deadline' );

echo "[pool] bridge back-pressure\n";
$attempts = array();
$refusing = static function ( $target ) use ( &$attempts ): array {
	$attempts[ $target ] = ( $attempts[ $target ] ?? 0 ) + 1;
	if ( 'busy' === $target && 1 === $attempts[ $target ] ) {
		return array( 'error' => 'MCP bridge at concurrency limit (8 active clients)' );
	}
	return array( 'target' => $target );
};
$retried = Intelligence_Search_Remote_Concurrency::run( array( 'busy', 'free' ), $refusing, array( 'cap' => 2 ) );
$assert( 2 === ( $attempts['busy'] ?? 0 ), 'a concurrency-limit refusal is retried' );
$assert( array( 'busy', 'free' ) === array_column( array_column( $retried['completed'], 'result' ), 'target' ), 'the retried target succeeds and keeps its slot' );

echo "[pool] deadline\n";
$start   = microtime( true );
$partial = Intelligence_Search_Remote_Concurrency::run(
	array( 'fast-1', 'slow-1', 'slow-2', 'queued' ),
	static function ( $target ) use ( $lane ): array {
		return $lane( str_starts_with( $target, 'fast' ) ? 0.1 : 3.0 )( $target );
	},
	array(
		'cap'      => 2,
		'deadline' => microtime( true ) + 0.8,
	)
);
$by_target = array_column( array_column( $partial['completed'], 'result' ), null, 'target' );
$assert( microtime( true ) - $start < 1.5, 'the pool stops at its deadline' );
$assert( true === ( $by_target['fast-1']['ready'] ?? null ), 'a target that finished keeps its result' );
$assert( false === ( $by_target['slow-1']['ready'] ?? null ) && false === ( $by_target['slow-2']['ready'] ?? null ), 'targets still waiting at the deadline return their own timeout result' );
$assert( array( 'queued' ) === $partial['unfinished'], 'a target that never started is reported unfinished' );

echo "[pool] per-group caps\n";
$group_load = array();
$group_max  = array();
$seen_a     = array();
$grouped    = static function ( string $target ) use ( $delayed, &$group_load, &$group_max, &$seen_a ): array {
	$group                = $target[0];
	$seen_a[ $target ]    = $group_load['a'] ?? 0;
	$group_load[ $group ] = ( $group_load[ $group ] ?? 0 ) + 1;
	$group_max[ $group ]  = max( $group_max[ $group ] ?? 0, $group_load[ $group ] );
	list( $process, $stream ) = $delayed( 0.2 );
	Intelligence_Remote_Io_Reactor::wait_readable( $stream, 5.0 );
	fclose( $stream );
	proc_close( $process );
	--$group_load[ $group ];
	return array( 'target' => $target );
};
$split = Intelligence_Search_Remote_Concurrency::run( array( 'a1', 'a2', 'a3', 'a4', 'b1', 'c1' ), $grouped, array( 'cap' => 2, 'group' => static fn( string $target ): string => $target[0] ) );
$assert( 2 === $group_max['a'] && 1 === $group_max['b'] && 1 === $group_max['c'], 'each group stays within its own cap' );
$assert( 2 === $seen_a['b1'] && 2 === $seen_a['c1'], 'other groups start while a full group waits' );
$assert( array( 'a1', 'a2', 'a3', 'a4', 'b1', 'c1' ) === array_column( array_column( $split['completed'], 'result' ), 'target' ), 'grouped results keep submission order' );

echo "[pool] idle tasks\n";
$inflight  = 0;
$seen      = array();
$idle_task = static function ( string $name ) use ( &$inflight, &$seen ): callable {
	return static function () use ( $name, &$inflight, &$seen ): string {
		$seen[ $name ] = $inflight;
		return $name . '-done';
	};
};
$overlap = Intelligence_Search_Remote_Concurrency::run(
	array( 'a', 'b' ),
	$lane( 0.4 ),
	array(
		'cap'  => 3,
		'idle' => array(
			'wiki'      => $idle_task( 'wiki' ),
			'abilities' => $idle_task( 'abilities' ),
		),
	)
);
$assert( array( 'wiki' => 2, 'abilities' => 2 ) === $seen, 'idle tasks run while every target waits on its I/O' );
$assert( array( 'wiki' => 'wiki-done', 'abilities' => 'abilities-done' ) === $overlap['idle'] && 2 === count( $overlap['completed'] ), 'idle task output returns under its key beside every target result' );

$seen  = array();
$alone = Intelligence_Search_Remote_Concurrency::run( array(), $lane( 0.0 ), array( 'idle' => array( 'wiki' => $idle_task( 'wiki' ) ) ) );
$single = Intelligence_Search_Remote_Concurrency::run( array( 'a' ), $lane( 0.0 ), array( 'idle' => array( 'memory' => $idle_task( 'memory' ) ) ) );
$assert( array( 'wiki' => 'wiki-done' ) === $alone['idle'] && array( 'memory' => 'memory-done' ) === $single['idle'], 'idle tasks still run without targets and on the sequential path' );

echo "\nRemote-concurrency smoke: {$passed} passed, {$failed} failed\n";
exit( $failed > 0 ? 1 : 0 );
