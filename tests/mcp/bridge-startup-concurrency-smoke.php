<?php
/**
 * Regression smoke for concurrent MCP bridge startup.
 *
 * Run:
 *   php tests/mcp/bridge-startup-concurrency-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace {
	if ( isset( $argv[1] ) && '--stubborn-descendant' === $argv[1] ) {
		pcntl_async_signals( true );
		pcntl_signal( SIGTERM, SIG_IGN );
		file_put_contents( (string) $argv[2], (string) getmypid() );
		sleep( 30 );
		exit( 0 );
	}

	require_once __DIR__ . '/../includes/class-intelligence-test-process-group.php';

	$is_worker = isset( $argv[1] ) && '--worker' === $argv[1];
	if ( ! $is_worker && ! Intelligence_Test_Process_Group::claim() ) {
		echo "  (skipping bridge startup concurrency smoke: POSIX process-group control unavailable)\n";
		exit( 0 );
	}

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}
	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( $hook, $value ) {
			if ( 'intelligence_bridge_state_dir' === $hook && false !== getenv( 'INTELLIGENCE_BRIDGE_TEST_STATE_DIR' ) ) {
				return getenv( 'INTELLIGENCE_BRIDGE_TEST_STATE_DIR' );
			}
			if ( 'intelligence_bridge_startup_max_wait_seconds' === $hook ) {
				return false !== getenv( 'INTELLIGENCE_BRIDGE_TEST_FORCE_STARTUP_FAILURE' ) ? 1 : 5;
			}
			return $value;
		}
	}
	if ( ! class_exists( 'Intelligence_Environment' ) ) {
		class Intelligence_Environment {
			public static function has_shell(): bool {
				return true;
			}

			public static function is_studio(): bool {
				return false;
			}
		}
	}

	require_once __DIR__ . '/../../inc/class-intelligence-context-bridge-manager.php';

	if ( $is_worker ) {
		$server_args = false !== getenv( 'INTELLIGENCE_BRIDGE_TEST_HOLD_FILE' )
			? array( '-e', 'process.stdin.resume()' )
			: array( '-e', '' );
		$state = Intelligence_Context_Bridge_Manager::start_bridge(
			array( 'command' => 'node', 'args' => $server_args, 'proxy' => array() ),
			(string) getenv( 'INTELLIGENCE_BRIDGE_TEST_SERVER_KEY' )
		);
		echo json_encode( $state ) . "\n";
		exit( is_array( $state ) ? 0 : 1 );
	}

	$pass = 0;
	$fail = 0;
	function bridge_startup_concurrency_assert( string $label, bool $condition, string $detail = '' ): void {
		global $pass, $fail;
		if ( $condition ) {
			$pass++;
			echo "  ok  {$label}\n";
			return;
		}
		$fail++;
		echo "  FAIL  {$label}" . ( '' === $detail ? '' : ": {$detail}" ) . "\n";
	}

	echo "[1] parallel callers share one ready bridge\n";
	$configured_state_dir = getenv( 'INTELLIGENCE_BRIDGE_TEST_STATE_DIR' );
	$state_dir = is_string( $configured_state_dir ) && '' !== $configured_state_dir
		? $configured_state_dir
		: sys_get_temp_dir() . '/intelligence-bridge-startup-concurrency-' . getmypid();
	$server_key = 'startup-concurrency-' . getmypid();
	$state_file = "{$state_dir}/mcp-bridge-{$server_key}.json";
	@mkdir( $state_dir, 0777, true );
	Intelligence_Test_Process_Group::register_temporary_directory( $state_dir );
	$env = array_merge(
		getenv(),
		array(
			'INTELLIGENCE_BRIDGE_TEST_STATE_DIR' => $state_dir,
			'INTELLIGENCE_BRIDGE_TEST_SERVER_KEY' => $server_key,
		)
	);
	$desc = array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) );
	$started_at = microtime( true );
	$first = function_exists( 'proc_open' ) ? proc_open( array( PHP_BINARY, __FILE__, '--worker' ), $desc, $first_pipes, null, $env ) : false;
	$second = function_exists( 'proc_open' ) ? proc_open( array( PHP_BINARY, __FILE__, '--worker' ), $desc, $second_pipes, null, $env ) : false;

	try {
		if ( ! is_resource( $first ) || ! is_resource( $second ) ) {
			echo "  (skipping concurrency assertion: proc_open unavailable)\n";
		} else {
			fclose( $first_pipes[0] );
			fclose( $second_pipes[0] );
			$first_output = stream_get_contents( $first_pipes[1] );
			$second_output = stream_get_contents( $second_pipes[1] );
			$first_error = stream_get_contents( $first_pipes[2] );
			$second_error = stream_get_contents( $second_pipes[2] );
			fclose( $first_pipes[1] );
			fclose( $first_pipes[2] );
			fclose( $second_pipes[1] );
			fclose( $second_pipes[2] );
			$first_status = proc_close( $first );
			$second_status = proc_close( $second );
			$elapsed = microtime( true ) - $started_at;
			$first_state = json_decode( trim( $first_output ), true );
			$second_state = json_decode( trim( $second_output ), true );

			bridge_startup_concurrency_assert(
				'both parallel callers receive a bridge',
				0 === $first_status && 0 === $second_status && is_array( $first_state ) && is_array( $second_state ),
				$first_error . $second_error . ' output: ' . $first_output . $second_output
			);
			bridge_startup_concurrency_assert(
				'parallel callers receive the same owned bridge PID and port',
				is_array( $first_state ) && is_array( $second_state ) && $first_state['pid'] === $second_state['pid'] && $first_state['port'] === $second_state['port']
			);
			bridge_startup_concurrency_assert(
				'parallel startup completes without the 30-second fallback wait',
				$elapsed < 8.0,
				"elapsed {$elapsed}s"
			);

			$hold_file = getenv( 'INTELLIGENCE_BRIDGE_TEST_HOLD_FILE' );
			if ( is_string( $hold_file ) && '' !== $hold_file && is_array( $first_state ) ) {
				$stubborn_pid_file = $hold_file . '.stubborn';
				$stubborn_process = proc_open(
					array( PHP_BINARY, __FILE__, '--stubborn-descendant', $stubborn_pid_file ),
					array(
						0 => array( 'file', '/dev/null', 'r' ),
						1 => array( 'file', '/dev/null', 'w' ),
						2 => array( 'file', '/dev/null', 'w' ),
					),
					$stubborn_pipes
				);
				if ( ! is_resource( $stubborn_process ) ) {
					throw new RuntimeException( 'Could not start the SIGTERM-resistant cleanup fixture.' );
				}
				for ( $wait = 0; $wait < 50 && ! file_exists( $stubborn_pid_file ); $wait++ ) {
					usleep( 20000 );
				}
				file_put_contents(
					$hold_file,
					(string) json_encode(
						array(
							'bridge_pid' => (int) $first_state['pid'],
							'port' => (int) $first_state['port'],
							'stubborn_pid' => (int) @file_get_contents( $stubborn_pid_file ),
							'state_dir' => $state_dir,
							'state_file' => $state_file,
							'lock_owner_file' => "{$state_dir}/mcp-bridge-{$server_key}.lock.owner",
						)
					)
				);
				while ( true ) {
					sleep( 1 );
				}
			}
		}
	} finally {
		$state = Intelligence_Context_Bridge_Manager::get_bridge_state( $server_key );
		if ( is_array( $state ) ) {
			$method = new \ReflectionMethod( 'Intelligence_Context_Bridge_Manager', 'terminate_owned_bridge' );
			$method->setAccessible( true );
			$method->invoke( null, (int) $state['pid'], $server_key, (string) $state['instanceToken'] );
		}
		@unlink( $state_file );
		@unlink( "{$state_dir}/mcp-bridge-{$server_key}.lock.owner" );
		@rmdir( $state_dir );
	}

	echo "\nBridge startup concurrency smoke: {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
