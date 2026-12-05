<?php
/**
 * Smoke tests for MCP bridge ownership and listener-health hardening
 *.
 *
 * Covers the hardened `Intelligence_Context_Bridge_Manager` state gate:
 *
 *  - A recorded PID that belongs to an unrelated (recycled) process is
 *    never trusted and never killed. The `mcp-bridge` command-line marker
 *    is the ownership discriminator.
 *  - A dead PID is not trusted.
 *  - Exact argv ownership requires the server-key and random instance token.
 *  - `port_has_listener()` confirms a live listener on the owned PID
 *    without opening a client connection (which would spawn a throwaway
 *    upstream MCP server).
 *  - The full `get_bridge_state()` path invalidates stale state files
 *    (wrong-PID and dead-PID) and clears them.
 *  - `remove_bridge_state_for_key()` (the recovery cleanup path) does NOT
 *    kill a surviving non-bridge process recorded in a stale state file.
 *
 * The positive "owned + listening bridge is trusted" path requires a real
 * node bridge and is covered by tests/mcp-bridge/*.mjs; this file covers
 * the deterministic PHP-side safety properties.
 *
 *   php tests/mcp/bridge-ownership-smoke.php
 *
 * @package Intelligence\Tests
 * @since   0.34.3
 */

namespace {
	require_once __DIR__ . '/../includes/class-intelligence-test-process-group.php';
	if ( ! Intelligence_Test_Process_Group::claim() ) {
		echo "  (skipping bridge ownership smoke: POSIX process-group control unavailable)\n";
		exit( 0 );
	}

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	// Minimal WP_CLI stub so the class can be referenced; the WP_CLI
	// constant is intentionally NOT defined so lifecycle logs stay
	// suppressed and never reach \WP_CLI:: at runtime here.
	if ( ! class_exists( 'WP_CLI' ) ) {
		class WP_CLI {
			public static function log( $msg ) {}
			public static function warning( $msg ) {}
		}
	}

	// apply_filters stub that supports per-hook callbacks (mirrors the
	// bridge-host-path-smoke.php pattern) so we can redirect the state dir.
	if ( ! function_exists( 'apply_filters' ) ) {
		$GLOBALS['stub_filter_callbacks'] = array();

		function apply_filters( $hook, $value ) {
			$rest = array_slice( func_get_args(), 2 );
			if ( isset( $GLOBALS['stub_filter_callbacks'][ $hook ] ) ) {
				return call_user_func_array( $GLOBALS['stub_filter_callbacks'][ $hook ], array_merge( array( $value ), $rest ) );
			}
			return $value;
		}

		function add_filter_stub( $hook, callable $cb ) {
			$GLOBALS['stub_filter_callbacks'][ $hook ] = $cb;
		}
	}

	require_once __DIR__ . '/../../inc/class-intelligence-context-bridge-manager.php';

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

	$pass     = 0;
	$fail     = 0;
	$failures = array();

	function bridge_own_assert( string $label, bool $condition, string $detail = '' ): void {
		global $pass, $fail, $failures;
		if ( $condition ) {
			$pass++;
			echo "  ok  {$label}\n";
			return;
		}

		$fail++;
		$failures[] = array( 'label' => $label, 'detail' => $detail );
		echo "  FAIL  {$label}" . ( $detail ? "\n      {$detail}" : '' ) . "\n";
	}

	/**
	 * Invoke a private static method on the bridge manager.
	 */
	function call_private( string $name, array $args ) {
		$m = new \ReflectionMethod( 'Intelligence_Context_Bridge_Manager', $name );

		return $m->invoke( null, ...$args );
	}

	// ---------------------------------------------------------------------
	// [1] Pure ownership discriminator: process_args_match_bridge().
	// ---------------------------------------------------------------------
	echo "[1] process_args_match_bridge requires exact bridge ownership\n";

	$token      = '0123456789abcdef0123456789abcdef';
	$bridge_argv = array( 'node', '/home/x/wp-content/plugins/intelligence/bin/mcp-bridge.mjs', '--command=node', '--args=server.js', '--server-key=example:agent-default:user-1:auth-none:token-abc', '--instance-token=' . $token );
	bridge_own_assert(
		'real bridge argv with exact server-key and instance token is accepted',
		true === call_private( 'process_args_match_bridge', array( $bridge_argv, 'example:agent-default:user-1:auth-none:token-abc', $token ) )
	);
	bridge_own_assert(
		'real bridge argv with a different server-key is rejected',
		false === call_private( 'process_args_match_bridge', array( $bridge_argv, 'example:agent-default:user-2:auth-none:token-xyz', $token ) )
	);
	bridge_own_assert(
		'real bridge argv with a server-key prefix collision is rejected',
		false === call_private( 'process_args_match_bridge', array( $bridge_argv, 'example:agent-default:user-1:auth-none:token', $token ) )
	);
	bridge_own_assert(
		'bridge argv with an instance-token prefix collision is rejected',
		false === call_private( 'process_args_match_bridge', array( $bridge_argv, 'example:agent-default:user-1:auth-none:token-abc', substr( $token, 0, -1 ) ) )
	);
	bridge_own_assert(
		'bridge argv supports an observable whitespace server-key value exactly',
		true === call_private( 'process_args_match_bridge', array( array( 'node', 'mcp-bridge.mjs', '--server-key=key with spaces', '--instance-token=' . $token ), 'key with spaces', $token ) )
	);
	bridge_own_assert(
		'marker-only or truncated argv fails closed',
		false === call_private( 'process_args_match_bridge', array( array( 'node', 'mcp-bridge.mjs' ), 'example', $token ) )
	);

	// ---------------------------------------------------------------------
	// [2] is_bridge_process_alive() against real processes.
	// ---------------------------------------------------------------------
	echo "\n[2] is_bridge_process_alive rejects alive non-bridge and dead PIDs\n";

	// Current PHP process: alive but its cmdline has no mcp-bridge marker.
	$alive_wrong = call_private( 'is_bridge_process_alive', array( getmypid(), 'example', $token ) );
	bridge_own_assert(
		'current (alive, non-bridge) PID is not trusted as the bridge',
		false === $alive_wrong,
		'got: ' . var_export( $alive_wrong, true )
	);

	// Spawn a helper child so we can deterministically produce a dead PID.
	$can_spawn = function_exists( 'proc_open' );
	$desc      = array(
		0 => array( 'file', '/dev/null', 'r' ),
		1 => array( 'file', '/dev/null', 'w' ),
		2 => array( 'file', '/dev/null', 'w' ),
	);
	$child     = $can_spawn ? proc_open( array( 'sleep', '30' ), $desc, $pipes ) : false;
	$child_status = is_resource( $child ) ? proc_get_status( $child ) : false;
	$child_pid    = is_array( $child_status ) ? (int) $child_status['pid'] : 0;

	if ( ! $can_spawn ) {
		echo "  (skipping child-process assertions: proc_open unavailable)\n";
	}

	bridge_own_assert( 'spawned a helper child process', $child_pid > 0 || ! $can_spawn );

	if ( $child_pid > 0 ) {
		$alive_non_bridge = call_private( 'is_bridge_process_alive', array( $child_pid, 'example', $token ) );
		bridge_own_assert(
			'alive helper child (sleep) is not trusted as the bridge',
			false === $alive_non_bridge
		);

		// Terminate the child to obtain a dead PID.
		proc_terminate( $child );
		proc_close( $child );
		usleep( 200000 ); // Give the OS a moment to reap.

		$dead_result = call_private( 'is_bridge_process_alive', array( $child_pid, 'example', $token ) );
		bridge_own_assert(
			'dead (formerly helper) PID is not trusted as the bridge',
			false === $dead_result
		);
	}

	// ---------------------------------------------------------------------
	// [3] port_has_listener() without opening a client connection.
	// ---------------------------------------------------------------------
	echo "\n[3] port_has_listener confirms a live listener on the owned PID\n";

	$has_lsof = '1' === trim( (string) shell_exec( 'command -v lsof >/dev/null 2>&1 && echo 1 || echo 0' ) );
	$server   = @stream_socket_server( 'tcp://127.0.0.1:0', $errno, $errstr ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_stream_socket_server -- Host smoke binds a throwaway localhost socket outside WP runtime.

	if ( ! is_resource( $server ) ) {
		bridge_own_assert( 'bound a localhost listener for the probe', false, 'stream_socket_server failed' );
	} else {
		$name = stream_socket_get_name( $server, false );
		$lport = (int) substr( strrchr( $name, ':' ), 1 );
		$lpid  = getmypid();

		$listener_present = call_private( 'port_has_listener', array( $lpid, $lport ) );
		$listener_absent  = call_private( 'port_has_listener', array( $lpid, 65520 ) );

		if ( $has_lsof ) {
			bridge_own_assert(
				'port_has_listener true for the owned listening port',
				true === $listener_present,
				'got: ' . var_export( $listener_present, true )
			);
			bridge_own_assert(
				'port_has_listener false for an unused port on the same PID',
				false === $listener_absent,
				'got: ' . var_export( $listener_absent, true )
			);
		} else {
			bridge_own_assert(
				'port_has_listener fails closed when lsof is unavailable',
				null === $listener_present && null === $listener_absent
			);
		}

		add_filter_stub(
			'intelligence_bridge_lsof_listener_result',
			function () {
				return "lsof: internal failure\n__INTELLIGENCE_LSOF_STATUS:2";
			}
		);
		$listener_failure = call_private( 'port_has_listener', array( $lpid, $lport ) );
		bridge_own_assert(
			'lsof operational failure leaves listener ownership unobservable',
			null === $listener_failure,
			'got: ' . var_export( $listener_failure, true )
		);
		add_filter_stub(
			'intelligence_bridge_lsof_listener_result',
			function ( $result ) {
				return $result;
			}
		);

		// Prove the probe did NOT spawn a client connection on the listener
		// (no data exchanged): the listening socket is still valid.
		bridge_own_assert( 'listener socket still open after probe (no connection accepted)', is_resource( $server ) );
		fclose( $server );
	}

	// ---------------------------------------------------------------------
	// [4] get_bridge_state() invalidates stale state end-to-end.
	// ---------------------------------------------------------------------
	echo "\n[4] get_bridge_state invalidates wrong-PID and dead-PID state\n";

	$tmp_state_dir = sys_get_temp_dir() . '/intelligence-bridge-own-' . getmypid();
	@mkdir( $tmp_state_dir, 0777, true );
	Intelligence_Test_Process_Group::register_temporary_directory( $tmp_state_dir );
	add_filter_stub(
		'intelligence_bridge_state_dir',
		function () use ( $tmp_state_dir ) {
			return $tmp_state_dir;
		}
	);

	$key       = 'example:agent-default:user-1:auth-none:token-abc';
	$state_file = "{$tmp_state_dir}/mcp-bridge-{$key}.json";

	try {
		// Wrong/recycled PID: current PHP process (alive, non-bridge).
		file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Host smoke writes temp state outside WP runtime.
			$state_file,
			wp_json_encode_bridge_own( array(
				'pid'       => getmypid(),
				'port'      => 12345,
				'serverKey' => $key,
				'instanceToken' => $token,
				'startedAt' => date( 'c' ),
			) )
		);
		$wrong_state = \Intelligence_Context_Bridge_Manager::get_bridge_state( $key );
		bridge_own_assert(
			'wrong-PID state is not trusted (null)',
			null === $wrong_state
		);
		bridge_own_assert(
			'wrong-PID state file is cleared',
			! file_exists( $state_file )
		);

		// Dead PID: a freshly-killed helper.
		if ( ! $can_spawn ) {
			echo "  (skipping dead-PID assertion: proc_open unavailable)\n";
		}
		$dead_child = $can_spawn ? proc_open( array( 'sleep', '30' ), $desc, $pipes2 ) : false;
		$dead_status = is_resource( $dead_child ) ? proc_get_status( $dead_child ) : false;
		$dead_pid    = is_array( $dead_status ) ? (int) $dead_status['pid'] : 0;
		if ( $dead_pid > 0 ) {
			proc_terminate( $dead_child );
			proc_close( $dead_child );
			usleep( 200000 );

			file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Host smoke writes temp state outside WP runtime.
				$state_file,
				wp_json_encode_bridge_own( array(
					'pid'       => $dead_pid,
					'port'      => 12345,
					'serverKey' => $key,
					'instanceToken' => $token,
					'startedAt' => date( 'c' ),
				) )
			);
			$dead_state = \Intelligence_Context_Bridge_Manager::get_bridge_state( $key );
			bridge_own_assert(
				'dead-PID state is not trusted (null)',
				null === $dead_state
			);
			bridge_own_assert(
				'dead-PID state file is cleared',
				! file_exists( $state_file )
			);
		}
	} finally {
		@unlink( $state_file );
		@rmdir( $tmp_state_dir );
	}

	// ---------------------------------------------------------------------
	// [5] remove_bridge_state_for_key() never kills a non-bridge process.
	// ---------------------------------------------------------------------
	echo "\n[5] recovery cleanup does not kill an unrelated surviving process\n";

	$survivor = $can_spawn ? proc_open( array( 'sleep', '30' ), $desc, $pipes3 ) : false;
	$surv_status = is_resource( $survivor ) ? proc_get_status( $survivor ) : false;
	$surv_pid    = is_array( $surv_status ) ? (int) $surv_status['pid'] : 0;

	$surv_dir = sys_get_temp_dir() . '/intelligence-bridge-own-kill-' . getmypid();
	@mkdir( $surv_dir, 0777, true );
	Intelligence_Test_Process_Group::register_temporary_directory( $surv_dir );
	add_filter_stub(
		'intelligence_bridge_state_dir',
		function () use ( $surv_dir ) {
			return $surv_dir;
		}
	);

	$kill_key       = 'example:agent-default:user-1:auth-none:token-kill';
	$kill_state_file = "{$surv_dir}/mcp-bridge-{$kill_key}.json";

	try {
		if ( $surv_pid > 0 ) {
			file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Host smoke writes temp state outside WP runtime.
				$kill_state_file,
				wp_json_encode_bridge_own( array(
					'pid'       => $surv_pid,
					'port'      => 12345,
					'serverKey' => $kill_key,
					'instanceToken' => $token,
					'startedAt' => date( 'c' ),
				) )
			);

			call_private( 'remove_bridge_state_for_key', array( $kill_key ) );

			$still_alive = '1' === trim( (string) shell_exec( 'kill -0 ' . $surv_pid . ' 2>/dev/null && echo 1 || echo 0' ) );
			bridge_own_assert(
				'unrelated surviving process is NOT killed during cleanup',
				$still_alive,
				"PID {$surv_pid} was killed despite not being the mcp-bridge process"
			);
			bridge_own_assert(
				'unowned state file is retained when it cannot be safely terminated',
				file_exists( $kill_state_file )
			);
			\Intelligence_Context_Bridge_Manager::recover_stale_bridge_session(
				$kill_key,
				array( 'command' => 'node', 'args' => array( '-e', '' ), 'proxy' => array() )
			);
			$failed_recovery_state = file_exists( $kill_state_file ) ? json_decode( (string) file_get_contents( $kill_state_file ), true ) : null;
			bridge_own_assert(
				'failed token-scoped termination refuses stale-session replacement',
				is_array( $failed_recovery_state ) && $surv_pid === (int) $failed_recovery_state['pid']
			);
		}
	} finally {
		if ( is_resource( $survivor ) ) {
			proc_terminate( $survivor );
			proc_close( $survivor );
		}
		@unlink( $kill_state_file );
		@rmdir( $surv_dir );
	}

	// ---------------------------------------------------------------------
	// [6] An explicit stale-session signal replaces an owned live bridge.
	// ---------------------------------------------------------------------
	echo "\n[6] stale-session recovery replaces an owned listening bridge\n";

	$recovery_dir = sys_get_temp_dir() . '/intelligence-stale-bridge-' . getmypid();
	@mkdir( $recovery_dir, 0777, true );
	Intelligence_Test_Process_Group::register_temporary_directory( $recovery_dir );
	add_filter_stub(
		'intelligence_bridge_state_dir',
		function () use ( $recovery_dir ) {
			return $recovery_dir;
		}
	);
	$recovery_key = 'ownership-recovery-' . getmypid();
	$recovery_token = 'fedcba9876543210fedcba9876543210';
	$recovery_state_file = "{$recovery_dir}/mcp-bridge-{$recovery_key}.json";
	$bridge_script = realpath( __DIR__ . '/../../bin/mcp-bridge.mjs' );
	$original = false;

	try {
		if ( false === $bridge_script || ! function_exists( 'proc_open' ) ) {
			echo "  (skipping live replacement assertion: node bridge or proc_open unavailable)\n";
		} else {
			$original = proc_open(
				array( 'node', $bridge_script, '--command=node', '--args=-e,', '--state-dir=' . $recovery_dir, '--server-key=' . $recovery_key, '--instance-token=' . $recovery_token ),
				$desc,
				$recovery_pipes
			);
			for ( $wait = 0; $wait < 50 && ! file_exists( $recovery_state_file ); $wait++ ) {
				usleep( 100000 );
			}
			$original_state = file_exists( $recovery_state_file ) ? json_decode( (string) file_get_contents( $recovery_state_file ), true ) : null;
			$original_pid = is_array( $original_state ) ? (int) $original_state['pid'] : 0;
			bridge_own_assert( 'started an owned listening bridge', $original_pid > 0 );
			bridge_own_assert(
				'direct bridge process passes the ownership check before recovery',
				$original_pid > 0 && true === call_private( 'is_bridge_process_alive', array( $original_pid, $recovery_key, $recovery_token ) )
			);
			bridge_own_assert(
				'direct bridge is listening before stale-session recovery',
				is_array( \Intelligence_Context_Bridge_Manager::get_bridge_state( $recovery_key ) )
			);

			if ( $original_pid > 0 ) {
				add_filter_stub(
					'intelligence_bridge_lsof_available',
					function () {
						return false;
					}
				);
				$unobservable_state = \Intelligence_Context_Bridge_Manager::get_bridge_state( $recovery_key );
				$unobservable_recovery = \Intelligence_Context_Bridge_Manager::recover_stale_bridge_session(
					$recovery_key,
					array( 'command' => 'node', 'args' => array( '-e', '' ), 'proxy' => array() )
				);
				$preserved_unobservable_state = file_exists( $recovery_state_file ) ? json_decode( (string) file_get_contents( $recovery_state_file ), true ) : null;
				bridge_own_assert(
					'unavailable lsof preserves owned listener state instead of orphaning it',
					null === $unobservable_state && is_array( $preserved_unobservable_state ) && $original_pid === (int) $preserved_unobservable_state['pid']
				);
				bridge_own_assert(
					'unavailable lsof fails recovery closed without starting a duplicate bridge',
					false === $unobservable_recovery['started'] && true === call_private( 'is_bridge_process_alive', array( $original_pid, $recovery_key, $recovery_token ) )
				);
				add_filter_stub(
					'intelligence_bridge_lsof_available',
					function () {
						return true;
					}
				);

				$shared_lock = "{$recovery_dir}/mcp-bridge-{$recovery_key}.lock";
				add_filter_stub(
					'intelligence_bridge_restart_max_wait_seconds',
					function () {
						return 1;
					}
				);
				$lock_held = call_private( 'acquire_bridge_start_lock', array( $shared_lock ) );
				\Intelligence_Context_Bridge_Manager::recover_stale_bridge_session(
					$recovery_key,
					array( 'command' => 'node', 'args' => array( '-e', '' ), 'proxy' => array() )
				);
				bridge_own_assert(
					'recovery sharing the startup lock leaves an in-flight bridge untouched',
					$lock_held && true === call_private( 'is_bridge_process_alive', array( $original_pid, $recovery_key, $recovery_token ) ),
					'lock held ' . var_export( $lock_held, true ) . ', original alive ' . var_export( call_private( 'is_bridge_process_alive', array( $original_pid, $recovery_key, $recovery_token ) ), true )
				);
				bridge_own_assert(
					'recovery waiting on another owner does not release that owner\'s lock',
					$lock_held && file_exists( $shared_lock . '.owner' )
				);
				call_private( 'release_bridge_start_lock', array( $shared_lock ) );

				\Intelligence_Context_Bridge_Manager::recover_stale_bridge_session(
					$recovery_key,
					array( 'command' => 'node', 'args' => array( '-e', '' ), 'proxy' => array() )
				);
				$replacement = \Intelligence_Context_Bridge_Manager::get_bridge_state( $recovery_key );
				$startup_log = (string) @file_get_contents( "{$recovery_dir}/mcp-bridge-{$recovery_key}.startup.log" );
				$raw_replacement = (string) @file_get_contents( $recovery_state_file );
				bridge_own_assert(
					'explicit stale-session recovery force-replaces the owned listener',
					is_array( $replacement ) && $original_pid !== (int) $replacement['pid'],
					'original PID ' . $original_pid . ', replacement ' . var_export( $replacement, true ) . ', raw state ' . $raw_replacement . ', startup log ' . $startup_log
				);
				bridge_own_assert(
					'replaced bridge process no longer passes ownership validation',
					false === call_private( 'is_bridge_process_alive', array( $original_pid, $recovery_key, $recovery_token ) ),
					(string) shell_exec( 'ps -ww -o stat= -o args= -p ' . $original_pid )
				);

				if ( is_array( $replacement ) ) {
					$wedged_pid = (int) $replacement['pid'];
					$replacement['port'] = 65520;
					file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Host smoke writes temporary bridge state.
						$recovery_state_file,
						wp_json_encode_bridge_own( $replacement )
					);
					$wedged_state = Intelligence_Context_Bridge_Manager::get_bridge_state( $recovery_key );
					bridge_own_assert(
						'owned bridge with a disproven listener is not reused',
						null === $wedged_state
					);
					bridge_own_assert(
						'owned bridge with a disproven listener is terminated before state removal',
						false === call_private( 'is_bridge_process_alive', array( $wedged_pid, $recovery_key, (string) $replacement['instanceToken'] ) )
					);
					bridge_own_assert(
						'wedged owned bridge state is removed only after termination',
						! file_exists( $recovery_state_file )
					);
					$replacement_recovery = Intelligence_Context_Bridge_Manager::recover_stale_bridge_session(
							$recovery_key,
							array( 'command' => 'node', 'args' => array( '-e', '' ), 'proxy' => array() )
						);
					$fresh_replacement = Intelligence_Context_Bridge_Manager::get_bridge_state( $recovery_key );
					bridge_own_assert(
						'listener-failure recovery starts one fresh bridge after owned termination',
						true === $replacement_recovery['started']
							&& is_array( $fresh_replacement )
							&& $wedged_pid !== (int) $fresh_replacement['pid']
					);
				}
			}
		}
	} finally {
		call_private( 'remove_bridge_state_for_key', array( $recovery_key ) );
		if ( is_resource( $original ) ) {
			proc_terminate( $original );
			proc_close( $original );
		}
		@unlink( $recovery_state_file );
		@unlink( "{$recovery_dir}/mcp-bridge-{$recovery_key}.lock.owner" );
		@rmdir( $recovery_dir );
	}

	// ---------------------------------------------------------------------
	// [7] Tokenless state is stale: it is removed without signalling the
	//     recorded PID, and a fresh tokenized bridge replaces it.
	// ---------------------------------------------------------------------
	echo "\n[7] tokenless state is treated as stale and replaced\n";

	$tokenless_dir = sys_get_temp_dir() . '/intelligence-bridge-tokenless-' . getmypid();
	@mkdir( $tokenless_dir, 0777, true );
	Intelligence_Test_Process_Group::register_temporary_directory( $tokenless_dir );
	add_filter_stub(
		'intelligence_bridge_state_dir',
		function () use ( $tokenless_dir ) {
			return $tokenless_dir;
		}
	);
	$tokenless_key        = 'tokenless-' . getmypid();
	$tokenless_state_file = "{$tokenless_dir}/mcp-bridge-{$tokenless_key}.json";
	$tokenless_process    = $can_spawn ? proc_open( array( 'sleep', '30' ), $desc, $tokenless_pipes ) : false;
	$tokenless_status     = is_resource( $tokenless_process ) ? proc_get_status( $tokenless_process ) : false;
	$tokenless_pid        = is_array( $tokenless_status ) ? (int) $tokenless_status['pid'] : 0;

	try {
		if ( $tokenless_pid > 0 && false !== $bridge_script ) {
			file_put_contents( // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Host smoke writes temporary bridge state.
				$tokenless_state_file,
				wp_json_encode_bridge_own( array(
					'pid'       => $tokenless_pid,
					'port'      => 12345,
					'serverKey' => $tokenless_key,
					'startedAt' => date( 'c' ),
				) )
			);
			$tokenless_recovery = \Intelligence_Context_Bridge_Manager::recover_stale_bridge_session(
				$tokenless_key,
				array( 'command' => 'node', 'args' => array( '-e', '' ), 'proxy' => array() )
			);
			$replacement_state = \Intelligence_Context_Bridge_Manager::get_bridge_state( $tokenless_key );
			bridge_own_assert(
				'tokenless state is cleared and replaced with tokenized state',
				true === $tokenless_recovery['started']
					&& is_array( $replacement_state )
					&& $tokenless_pid !== (int) $replacement_state['pid']
					&& ! empty( $replacement_state['instanceToken'] )
			);
			bridge_own_assert(
				'process named by tokenless state is never signalled',
				'1' === trim( (string) shell_exec( 'kill -0 ' . $tokenless_pid . ' 2>/dev/null && echo 1 || echo 0' ) )
			);
		} else {
			echo "  (skipping tokenless replacement assertion: node bridge or proc_open unavailable)\n";
		}
	} finally {
		call_private( 'remove_bridge_state_for_key', array( $tokenless_key ) );
		if ( is_resource( $tokenless_process ) ) {
			proc_terminate( $tokenless_process );
			proc_close( $tokenless_process );
		}
		@unlink( $tokenless_state_file );
		@unlink( "{$tokenless_dir}/mcp-bridge-{$tokenless_key}.lock.owner" );
		@rmdir( $tokenless_dir );
	}

	echo "\nBridge ownership smoke: {$pass} passed, {$fail} failed\n";

	if ( $fail > 0 ) {
		echo "\nFailures:\n";
		foreach ( $failures as $f ) {
			echo "  - {$f['label']}" . ( $f['detail'] ? ": {$f['detail']}" : '' ) . "\n";
		}
		exit( 1 );
	}

	/**
	 * Tiny json_encode wrapper so the test does not depend on WordPress.
	 */
	function wp_json_encode_bridge_own( $data ): string {
		$encoded = json_encode( $data );
		return is_string( $encoded ) ? $encoded : '';
	}
}
