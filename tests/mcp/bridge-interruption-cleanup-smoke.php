<?php
/**
 * Interrupt a live bridge fixture and verify complete test-owned cleanup.
 *
 * Run:
 *   php tests/mcp/bridge-interruption-cleanup-smoke.php
 *
 * @package Intelligence\Tests
 */

$required_functions = array( 'proc_open', 'posix_getpgid', 'posix_kill', 'stream_socket_client' );
foreach ( $required_functions as $function ) {
	if ( ! function_exists( $function ) ) {
		echo "  (skipping bridge interruption cleanup smoke: process control unavailable)\n";
		exit( 0 );
	}
}

$pass = 0;
$fail = 0;
$assert = static function ( bool $condition, string $label, string $detail = '' ) use ( &$pass, &$fail ): void {
	if ( $condition ) {
		++$pass;
		echo "  ok  {$label}\n";
		return;
	}
	++$fail;
	echo "  FAIL  {$label}" . ( '' === $detail ? '' : ": {$detail}" ) . "\n";
};

$process_is_running = static function ( int $pid ): bool {
	if ( $pid < 1 || ! @posix_kill( $pid, 0 ) ) {
		return false;
	}
	$status = trim( (string) shell_exec( 'ps -o stat= -p ' . $pid . ' 2>/dev/null' ) );
	return '' !== $status && 'Z' !== $status[0];
};

$group_members = static function ( int $group_id ): array {
	$output  = (string) shell_exec( 'ps -axo pid=,pgid=,stat=' );
	$members = array();
	foreach ( preg_split( '/\R/', trim( $output ) ) as $line ) {
		if ( preg_match( '/^\s*([0-9]+)\s+' . $group_id . '\s+([^Z]\S*)/', $line, $matches ) ) {
			$members[] = (int) $matches[1];
		}
	}
	return $members;
};

$hold_file = sys_get_temp_dir() . '/intelligence-bridge-interruption-' . getmypid() . '.json';
$fixture   = __DIR__ . '/bridge-startup-concurrency-smoke.php';
$env       = array_merge( getenv(), array( 'INTELLIGENCE_BRIDGE_TEST_HOLD_FILE' => $hold_file ) );
$desc      = array(
	0 => array( 'file', '/dev/null', 'r' ),
	1 => array( 'pipe', 'w' ),
	2 => array( 'pipe', 'w' ),
);
$process   = proc_open( array( PHP_BINARY, $fixture ), $desc, $pipes, null, $env );

$fixture_pid  = 0;
$bridge_pid   = 0;
$stubborn_pid = 0;
$upstream_pid = 0;
$port         = 0;
$state_dir    = '';
$state_file   = '';
$lock_file    = '';
$socket       = false;

try {
	if ( ! is_resource( $process ) ) {
		$assert( false, 'starts the interruptible bridge fixture' );
	} else {
		$status      = proc_get_status( $process );
		$fixture_pid = (int) $status['pid'];
		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );

		$deadline = microtime( true ) + 10.0;
		while ( ! file_exists( $hold_file ) && microtime( true ) < $deadline && $process_is_running( $fixture_pid ) ) {
			usleep( 20000 );
		}
		$payload = file_exists( $hold_file ) ? json_decode( (string) file_get_contents( $hold_file ), true ) : null;
		if ( is_array( $payload ) ) {
			$bridge_pid   = (int) $payload['bridge_pid'];
			$stubborn_pid = (int) $payload['stubborn_pid'];
			$port         = (int) $payload['port'];
			$state_dir    = (string) $payload['state_dir'];
			$state_file   = (string) $payload['state_file'];
			$lock_file    = (string) $payload['lock_owner_file'];
		}

		$output = stream_get_contents( $pipes[1] );
		$error  = stream_get_contents( $pipes[2] );
		$assert( is_array( $payload ), 'fixture reaches a live, interruptible bridge state', $error . $output );
		$assert( $fixture_pid === posix_getpgid( $fixture_pid ), 'fixture owns an isolated process group' );
		$assert( $process_is_running( $bridge_pid ), 'bridge descendant is live before interruption' );
		$assert( $process_is_running( $stubborn_pid ), 'SIGTERM-resistant descendant is live before interruption' );
		$assert( $fixture_pid === posix_getpgid( $stubborn_pid ), 'stubborn descendant belongs to the fixture process group' );
		$assert( is_dir( $state_dir ) && file_exists( $state_file ) && file_exists( $lock_file ), 'state directory, state file, and lock owner exist before interruption' );

		$socket = @stream_socket_client( "tcp://127.0.0.1:{$port}", $errno, $errstr, 1.0 );
		$assert( is_resource( $socket ), 'bridge socket accepts a client before interruption', $errstr );
		if ( is_resource( $socket ) ) {
			$bridge_state = json_decode( (string) @file_get_contents( $state_file ), true );
			fwrite( $socket, json_encode( array( 'intelligence_bridge_auth' => (string) ( $bridge_state['authToken'] ?? '' ) ) ) . "\n" );
		}
		for ( $wait = 0; $wait < 50 && $upstream_pid < 1; $wait++ ) {
			$children = trim( (string) shell_exec( 'pgrep -P ' . $bridge_pid . ' 2>/dev/null' ) );
			$upstream_pid = (int) strtok( $children, "\n" );
			if ( $upstream_pid < 1 ) {
				usleep( 20000 );
			}
		}
		$assert( $process_is_running( $upstream_pid ), 'bridge creates a live upstream descendant for the client' );

		posix_kill( $fixture_pid, SIGTERM );
		$deadline = microtime( true ) + 6.0;
		while ( $process_is_running( $fixture_pid ) && microtime( true ) < $deadline ) {
			usleep( 20000 );
		}
		if ( is_resource( $socket ) ) {
			fclose( $socket );
			$socket = false;
		}
		fclose( $pipes[1] );
		fclose( $pipes[2] );
		proc_close( $process );
		$process = false;

		$deadline = microtime( true ) + 3.0;
		do {
			$remaining = array_filter(
				array( $bridge_pid, $stubborn_pid, $upstream_pid ),
				static function ( int $pid ) use ( $process_is_running ): bool {
					return $process_is_running( $pid );
				}
			);
			if ( ! empty( $remaining ) ) {
				usleep( 20000 );
			}
		} while ( ! empty( $remaining ) && microtime( true ) < $deadline );

		$assert( empty( $remaining ), 'interruption leaves no bridge, upstream, or stubborn descendant', implode( ', ', $remaining ) );
		$assert( empty( $group_members( $fixture_pid ) ), 'interruption leaves no fixture process-group member' );
		$probe = @stream_socket_client( "tcp://127.0.0.1:{$port}", $probe_errno, $probe_error, 0.2 );
		$assert( false === $probe, 'interruption leaves no listener on the bridge socket' );
		if ( is_resource( $probe ) ) {
			fclose( $probe );
		}
		$assert( ! file_exists( $lock_file ), 'interruption removes the startup-lock owner file' );
		$assert( ! file_exists( $state_file ), 'interruption removes bridge state' );
		$assert( ! is_dir( $state_dir ), 'interruption removes the complete fixture temp directory' );
	}
} finally {
	if ( is_resource( $socket ) ) {
		fclose( $socket );
	}
	if ( is_resource( $process ) ) {
		$status = proc_get_status( $process );
		if ( $status['running'] ) {
			posix_kill( $fixture_pid, SIGTERM );
			usleep( 1200000 );
			if ( $process_is_running( $fixture_pid ) ) {
				posix_kill( -$fixture_pid, SIGKILL );
			}
		}
		foreach ( $pipes as $pipe ) {
			if ( is_resource( $pipe ) ) {
				fclose( $pipe );
			}
		}
		proc_close( $process );
	}
	foreach ( array( $hold_file, $hold_file . '.stubborn' ) as $path ) {
		@unlink( $path );
	}
	foreach ( array( $bridge_pid, $stubborn_pid, $upstream_pid ) as $pid ) {
		if ( $process_is_running( $pid ) ) {
			posix_kill( $pid, SIGKILL );
		}
	}
}

echo "\n[2] failed startup cleans temporary state on shutdown\n";
$failure_root = sys_get_temp_dir() . '/intelligence-bridge-startup-failure-' . getmypid();
$failure_bin  = $failure_root . '-bin';
$failure_node = $failure_bin . '/node';
@mkdir( $failure_bin, 0777, true );
file_put_contents( $failure_node, "#!/bin/sh\nexit 1\n" );
chmod( $failure_node, 0700 );
$failure_env = array_merge(
	getenv(),
	array(
		'INTELLIGENCE_BRIDGE_TEST_FORCE_STARTUP_FAILURE' => '1',
		'INTELLIGENCE_BRIDGE_TEST_STATE_DIR' => $failure_root,
		'PATH' => $failure_bin . PATH_SEPARATOR . (string) getenv( 'PATH' ),
	)
);
$failure_process = proc_open( array( PHP_BINARY, $fixture ), $desc, $failure_pipes, null, $failure_env );
$failure_status  = -1;
$failure_output  = '';
if ( is_resource( $failure_process ) ) {
	$failure_output = stream_get_contents( $failure_pipes[1] ) . stream_get_contents( $failure_pipes[2] );
	fclose( $failure_pipes[1] );
	fclose( $failure_pipes[2] );
	$failure_status = proc_close( $failure_process );
}
$assert( 0 !== $failure_status, 'forced bridge startup failure exits non-zero', $failure_output );
$assert( ! is_dir( $failure_root ), 'shutdown cleanup removes failed-start state, lock, log, and temp directory' );
@unlink( $failure_node );
@rmdir( $failure_bin );

echo "\nBridge interruption cleanup smoke: {$pass} passed, {$fail} failed\n";
exit( $fail > 0 ? 1 : 0 );
