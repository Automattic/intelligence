<?php
/**
 * Intelligence Context Bridge Manager
 *
 * Owns host-side MCP bridge process lifecycle for Intelligence context servers.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec -- Context MCP bridging intentionally reaches the host shell after an explicit host capability check.

if ( ! class_exists( 'Intelligence_Command_Server_Policy' ) ) {
	require_once __DIR__ . '/class-intelligence-command-server-policy.php';
}
require_once __DIR__ . '/class-intelligence-mcp-limits.php';

/**
 * Host-side MCP bridge lifecycle helpers.
 */
class Intelligence_Context_Bridge_Manager {

	/**
	 * Open startup-lock handles owned by this PHP process.
	 *
	 * `flock` releases these locks when a worker exits unexpectedly, unlike the
	 * old mkdir lock directories that could strand every later caller.
	 *
	 * @var array<string, resource>
	 */
	private static array $bridge_start_locks = array();

	/** Seconds a verified bridge state is trusted without re-probing the process. */
	private const VERIFIED_STATE_TTL = 5.0;

	/**
	 * Recently verified bridge states keyed by server key.
	 *
	 * @var array<string, array{state: array, at: float}>
	 */
	private static array $verified_states = array();

	/** Depth of active reuse_verification() scopes. */
	private static int $verification_scopes = 0;

	/**
	 * Whether bridge lifecycle messages should be emitted to WP-CLI.
	 *
	 * Search and other structured renderers can suppress context-client chatter
	 * while low-level MCP diagnostic commands keep the lifecycle messages.
	 *
	 * @return bool True when WP-CLI lifecycle output is allowed.
	 */
	private static function should_emit_cli_log(): bool {
		return defined( 'WP_CLI' )
			&& ( ! class_exists( 'Intelligence_Context_Client' ) || ! Intelligence_Context_Client::cli_logs_suppressed() );
	}

	/**
	 * Emit a WP-CLI bridge lifecycle log when not suppressed.
	 *
	 * @param string $message Message to log.
	 */
	private static function cli_log( string $message ): void {
		if ( self::should_emit_cli_log() ) {
			require_once __DIR__ . '/cli/class-intelligence-cli-output.php';
			Intelligence_CLI_Output::progress( $message );
		}
	}

	/**
	 * Emit a WP-CLI bridge lifecycle warning when not suppressed.
	 *
	 * @param string $message Message to warn.
	 */
	private static function cli_warning( string $message ): void {
		if ( self::should_emit_cli_log() ) {
			\WP_CLI::warning( $message );
		}
	}

	/**
	 * Auto-start the MCP bridge and wait for it to be ready.
	 *
	 * Spawns mcp-bridge.mjs as a detached background process. The bridge starts
	 * the MCP server, listens on a TCP port, and writes a state file once ready.
	 *
	 * @param array  $sc         Server config.
	 * @param string $cache_key  Server key for the state file.
	 * @param array  $env        Env vars for the upstream servers (name => value).
	 * @param float  $timeout    Remaining request budget in seconds; zero is unbounded.
	 * @return array|null Bridge state (pid/port/authToken) on success, null on failure.
	 */
	public static function start_bridge( array $sc, string $cache_key, array $env = array(), float $timeout = 0.0, bool $lock_held = false ): ?array {
		$started_at = microtime( true );
		if ( ! self::has_process_runtime() ) {
			self::cli_log( '  Bridge unavailable on this host (no coding agent runtime or shell access).' );
			return null;
		}
		if ( ! self::has_lsof() ) {
			self::cli_warning( 'Bridge unavailable on this host (lsof is required to verify listener ownership).' );
			return null;
		}
		if ( ! self::has_signal_runtime() ) {
			self::cli_warning( 'Bridge unavailable on this host (proc_open and pkill are required for safe replacement).' );
			return null;
		}
		if ( ! self::server_key_is_supported( $cache_key ) ) {
			self::cli_warning( 'Bridge unavailable: this host cannot verify a server key containing whitespace without procfs argv support.' );
			return null;
		}

		$host_bridge = self::resolve_bridge_host_path();
		if ( empty( $host_bridge ) ) {
			self::cli_warning( 'Bridge script not found on host filesystem.' );
			return null;
		}

		$bridge_dir = self::bridge_state_dir();
		if ( null === $bridge_dir ) {
			return null;
		}
		$max_wait = (int) apply_filters(
			'intelligence_bridge_startup_max_wait_seconds',
			30,
			$cache_key,
			$sc
		);
		if ( $max_wait < 1 ) {
			$max_wait = 30;
		}
		$max_wait = self::clamp_wait( (float) $max_wait, $timeout, $started_at );

		$lock_dir = "{$bridge_dir}/mcp-bridge-{$cache_key}.lock";
		shell_exec( 'mkdir -p -m 700 ' . escapeshellarg( $bridge_dir ) );

		$owns_lock = false;
		$have_lock = $lock_held;
		if ( ! $have_lock ) {
			$have_lock = self::acquire_bridge_start_lock( $lock_dir );
			$owns_lock = $have_lock;
		}
		if ( ! $have_lock ) {
			self::cli_log( "  Bridge start already in progress; waiting up to {$max_wait}s..." );

			$waited_for_lock = 0.0;
			while ( $waited_for_lock < $max_wait ) {
				$pause = self::wait_for_budget( $max_wait - $waited_for_lock, $timeout, $started_at );
				if ( $pause <= 0.0 ) {
					break;
				}
				$waited_for_lock += $pause;

				$bridge = self::get_bridge_state( $cache_key );
				if ( $bridge ) {
					return $bridge;
				}

				$have_lock = self::acquire_bridge_start_lock( $lock_dir );
				if ( $have_lock ) {
					$owns_lock = true;
					break;
				}
			}

			if ( ! $have_lock ) {
				// The owner can announce readiness immediately before its lock is
				// released. Reuse that verified bridge instead of falling back.
				$bridge = self::get_bridge_state( $cache_key );
				if ( $bridge ) {
					return $bridge;
				}
				if ( self::is_exhausted( $timeout, $started_at ) ) {
					throw new \RuntimeException( 'Context-server request time budget exhausted waiting for bridge startup lock.' );
				}
				self::cli_warning( "Bridge start lock timed out after {$max_wait}s." );
				return null;
			}
		}

		try {
			$existing_bridge = self::get_bridge_state( $cache_key );
			if ( $existing_bridge ) {
				return $existing_bridge;
			}
			if ( file_exists( "{$bridge_dir}/mcp-bridge-{$cache_key}.json" ) ) {
				self::cli_warning( "Bridge state for '{$cache_key}' could not be safely replaced; preserving it and refusing a competing startup." );
				return null;
			}

			$poll_interval = 1.0;
			$waited        = 0.0;

			self::cli_log( "  No bridge running. Starting context server (timeout {$max_wait}s)..." );

			$args = array(
				escapeshellarg( $host_bridge ),
				'--command=' . escapeshellarg( $sc['command'] ),
				'--args=' . escapeshellarg( implode( ',', $sc['args'] ) ),
				'--server-key=' . escapeshellarg( $cache_key ),
				'--state-dir=' . escapeshellarg( $bridge_dir ),
				'--instance-token=' . escapeshellarg( bin2hex( random_bytes( 16 ) ) ),
				'--max-frame-bytes=' . (int) Intelligence_MCP_Limits::max_response_bytes(),
				'--child-env-stdin',
			);

			$startup_log = "{$bridge_dir}/mcp-bridge-{$cache_key}.startup.log";

			// Credentials and proxy URLs travel only in the stdin startup
			// payload, never in argv or the bridge's own environment. The
			// backgrounded bridge would otherwise get /dev/null as stdin, so
			// fd 3 carries the pipe across the `&`.
			// umask 077 keeps the startup log and bridge state owner-only.
			self::spawn_detached(
				'umask 077; exec 3<&0; nohup ' . self::without_inherited_descriptors( 'node ' . implode( ' ', $args ) )
				. ' > /dev/null 2> ' . escapeshellarg( $startup_log )
				. ' 0<&3 3<&- &',
				self::bridge_process_env(),
				self::bridge_startup_payload( $env, (array) ( $sc['proxy'] ?? array() ) )
			);

			while ( $waited < $max_wait ) {
				$pause = self::wait_for_budget( min( $poll_interval, $max_wait - $waited ), $timeout, $started_at );
				if ( $pause <= 0.0 ) {
					break;
				}
				$waited += $pause;

				$bridge = self::get_bridge_state( $cache_key );
				if ( $bridge ) {
					self::cli_log( "  Bridge ready on port {$bridge['port']} ({$waited}s)." );
					shell_exec( 'rm -f ' . escapeshellarg( $startup_log ) );
					return $bridge;
				}

				if ( $waited >= 5.0 && 0 === ( (int) $waited % 5 ) ) {
					self::cli_log( "  Still starting... ({$waited}s)" );
				}
			}

			$tail = self::tail_startup_log( $startup_log, 1024 );
			if ( self::is_exhausted( $timeout, $started_at ) ) {
				throw new \RuntimeException( 'Context-server request time budget exhausted during bridge startup.' );
			}
			$msg = "Bridge did not start within {$max_wait}s.";
			if ( '' !== $tail ) {
				$msg .= "\nLast bridge stderr:\n" . $tail;
			}
			$msg .= "\nFull log: {$startup_log}";
			$msg .= "\nManual re-run: node {$host_bridge} --server-key={$cache_key}";
			self::cli_warning( $msg );

			return null;
		} finally {
			if ( $owns_lock ) {
				self::release_bridge_start_lock( $lock_dir );
			}
		}
	}

	/**
	 * Recover from a stale upstream bridge session with cross-process locking.
	 *
	 * An explicit stale-session signal is authoritative: the lock owner replaces
	 * a recorded, owned bridge even when it is still listening. A concurrent
	 * caller waits for that replacement instead of starting another bridge.
	 *
	 * @param string $server_key Server key (e.g., "example").
	 * @param array  $sc         Server config.
	 * @param array  $env        Env vars for the upstream servers (name => value).
	 * @param float  $timeout    Remaining request budget in seconds; zero is unbounded.
	 * @return array{started: bool, error: string} Recovery outcome. `started`
	 *                                           is true when this or another
	 *                                           process produced a healthy bridge.
	 */
	public static function recover_stale_bridge_session( string $server_key, array $sc, array $env = array(), float $timeout = 0.0 ): array {
		$started_at = microtime( true );
		if ( ! self::has_process_runtime() ) {
			return self::recovery_failure( 'Bridge recovery unavailable on this host (no coding agent runtime or shell access).' );
		}
		if ( ! self::has_lsof() ) {
			return self::recovery_failure( 'Bridge recovery unavailable on this host (lsof is required to verify listener ownership).' );
		}
		if ( ! self::has_signal_runtime() ) {
			return self::recovery_failure( 'Bridge recovery unavailable on this host (proc_open and pkill are required for safe replacement).' );
		}
		if ( ! self::server_key_is_supported( $server_key ) ) {
			return self::recovery_failure( 'Bridge recovery unavailable: this host cannot verify a server key containing whitespace without procfs argv support.' );
		}

		$bridge_dir = self::bridge_state_dir();
		if ( null === $bridge_dir ) {
			return self::recovery_failure( 'Bridge recovery unavailable because its state directory could not be resolved.' );
		}

		$lock_dir = "{$bridge_dir}/mcp-bridge-{$server_key}.lock";
		shell_exec( 'mkdir -p -m 700 ' . escapeshellarg( $bridge_dir ) );

		$max_wait = (int) apply_filters(
			'intelligence_bridge_restart_max_wait_seconds',
			30,
			$server_key,
			$sc
		);
		if ( $max_wait < 1 ) {
			$max_wait = 30;
		}
		$max_wait = self::clamp_wait( (float) $max_wait, $timeout, $started_at );

		$have_lock = self::acquire_bridge_start_lock( $lock_dir );
		$owns_lock = $have_lock;
		if ( ! $have_lock ) {
			self::cli_log( "  Bridge restart already in progress; waiting up to {$max_wait}s..." );

			$waited = 0.0;
			while ( $waited < $max_wait ) {
				$pause = self::wait_for_budget( min( 1.0, $max_wait - $waited ), $timeout, $started_at );
				if ( $pause <= 0.0 ) {
					break;
				}
				$waited += $pause;

				$have_lock = self::acquire_bridge_start_lock( $lock_dir );
				if ( $have_lock ) {
					$owns_lock = true;
					break;
				}
			}

			if ( ! $have_lock ) {
				if ( self::is_exhausted( $timeout, $started_at ) ) {
					return self::recovery_failure( 'Context-server request time budget exhausted waiting for bridge restart lock.' );
				}
				return self::recovery_failure( "Bridge restart lock timed out after {$max_wait}s." );
			}

			$bridge = self::get_bridge_state( $server_key );
			if ( $owns_lock ) {
				self::release_bridge_start_lock( $lock_dir );
			}
			if ( $bridge ) {
				return array(
					'started' => true,
					'error'   => '',
				);
			}

			return self::recovery_failure( "Bridge restart for '{$server_key}' completed without a safely observable replacement." );
		}

		try {
			self::cli_log( "  Replacing bridge for stale session '{$server_key}'." );
			if ( ! self::remove_bridge_state_for_key( $server_key ) ) {
				return self::recovery_failure( "Bridge replacement for '{$server_key}' was not started because the stale bridge could not be safely terminated." );
			}
			if ( self::start_bridge( $sc, $server_key, $env, self::remaining_timeout( $timeout, $started_at ), true ) ) {
				return array(
					'started' => true,
					'error'   => '',
				);
			}

			return self::recovery_failure( "Bridge replacement for '{$server_key}' was not started." );
		} finally {
			if ( $owns_lock ) {
				self::release_bridge_start_lock( $lock_dir );
			}
		}
	}

	/**
	 * Clamp a configured bridge wait to the enclosing request budget.
	 *
	 * @param float $wait       Configured wait in seconds.
	 * @param float $timeout    Request budget; zero is unbounded.
	 * @param float $started_at Unix timestamp with microseconds.
	 * @return float
	 */
	private static function clamp_wait( float $wait, float $timeout, float $started_at ): float {
		return min( $wait, self::remaining_timeout( $timeout, $started_at ) );
	}

	/**
	 * Sleep for a bounded bridge poll interval and return the requested wait.
	 *
	 * @param float $wait       Maximum poll interval in seconds.
	 * @param float $timeout    Request budget; zero is unbounded.
	 * @param float $started_at Unix timestamp with microseconds.
	 * @return float Actual requested wait in seconds.
	 */
	private static function wait_for_budget( float $wait, float $timeout, float $started_at ): float {
		$wait = min( $wait, self::remaining_timeout( $timeout, $started_at ) );
		if ( $wait <= 0.0 ) {
			return 0.0;
		}

		usleep( (int) round( $wait * 1000000 ) );
		return $wait;
	}

	/**
	 * Return the remaining request budget, or infinity when unbounded.
	 *
	 * @param float $timeout    Request budget; zero is unbounded.
	 * @param float $started_at Unix timestamp with microseconds.
	 * @return float
	 */
	private static function remaining_timeout( float $timeout, float $started_at ): float {
		return $timeout > 0.0 ? max( 0.0, $timeout - ( microtime( true ) - $started_at ) ) : INF;
	}

	/**
	 * Whether a bounded request has exhausted its deadline.
	 *
	 * @param float $timeout    Request budget; zero is unbounded.
	 * @param float $started_at Unix timestamp with microseconds.
	 * @return bool
	 */
	private static function is_exhausted( float $timeout, float $started_at ): bool {
		return $timeout > 0.0 && self::remaining_timeout( $timeout, $started_at ) <= 0.0;
	}

	/**
	 * Report a failed recovery in a form callers can act on.
	 *
	 * @param string $error Actionable recovery error.
	 * @return array{started: bool, error: string} Recovery outcome.
	 */
	private static function recovery_failure( string $error ): array {
		return array(
			'started' => false,
			'error'   => $error,
		);
	}

	/**
	 * Read bridge state file and verify the process is alive and owned.
	 *
	 * A recorded state entry is only trusted when all of the following hold:
	 *
	 *  1. The PID is alive AND its command line is the mcp-bridge script
	 *     (ownership — defeats PID recycling, see is_bridge_process_alive()).
	 *  2. The recorded port has a live listener bound to that PID
	 *     (listener health — defeats reuse of a wedged-but-alive bridge).
	 *
	 * This is the gate that passive reuse (create_transport) and stale-session
	 * recovery (recover_stale_bridge_session) depend on. Explicit stale-session
	 * recovery intentionally replaces even a valid state.
	 *
	 * Inside reuse_verification(), a verified state is reused for
	 * VERIFIED_STATE_TTL seconds, so the concurrent lanes of one fan-out
	 * verify a bridge once instead of each forking the same ps/lsof probes.
	 *
	 * @param string $server_key Server key.
	 * @return array|null Bridge state with pid/port, or null if not running.
	 */
	public static function get_bridge_state( string $server_key ): ?array {
		if ( 0 === self::$verification_scopes ) {
			return self::verify_bridge_state( $server_key );
		}

		$verified = self::$verified_states[ $server_key ] ?? null;
		if ( null !== $verified && microtime( true ) - $verified['at'] < self::VERIFIED_STATE_TTL ) {
			return $verified['state'];
		}
		unset( self::$verified_states[ $server_key ] );

		$state = self::verify_bridge_state( $server_key );
		if ( null !== $state ) {
			self::$verified_states[ $server_key ] = array(
				'state' => $state,
				'at'    => microtime( true ),
			);
		}
		return $state;
	}

	/**
	 * Run a fan-out whose concurrent connections share bridge verification.
	 *
	 * @param callable $callback Fan-out.
	 * @return mixed Callback return value.
	 */
	public static function reuse_verification( callable $callback ) {
		++self::$verification_scopes;
		try {
			return $callback();
		} finally {
			--self::$verification_scopes;
			if ( 0 === self::$verification_scopes ) {
				self::$verified_states = array();
			}
		}
	}

	/**
	 * Read and verify a bridge state file without the verification cache.
	 *
	 * @param string $server_key Server key.
	 * @return array|null Bridge state with pid/port, or null if not running.
	 */
	private static function verify_bridge_state( string $server_key ): ?array {
		if ( ! self::has_process_runtime() ) {
			return null;
		}

		$bridge_dir = self::bridge_state_dir();
		if ( null === $bridge_dir ) {
			return null;
		}

		$state_file = "{$bridge_dir}/mcp-bridge-{$server_key}.json";
		$json       = trim( (string) shell_exec( 'cat ' . escapeshellarg( $state_file ) . ' 2>/dev/null' ) );

		if ( empty( $json ) ) {
			return null;
		}

		$state = json_decode( $json, true );
		if (
			! is_array( $state )
			|| empty( $state['pid'] )
			|| empty( $state['port'] )
			|| ( $state['serverKey'] ?? null ) !== $server_key
			|| ! is_string( $state['instanceToken'] ?? null )
			|| ! preg_match( '/^[a-f0-9]{32}$/', $state['instanceToken'] )
		) {
			self::remove_bridge_state( $state_file );
			return null;
		}

		// A bridge without a client auth token cannot be connected to.
		if ( ! is_string( $state['authToken'] ?? null ) || ! preg_match( '/^[a-f0-9]{64}$/', $state['authToken'] ) ) {
			self::cli_warning( "  Bridge state for '{$server_key}' has no client auth token; replacing the bridge." );
			$pid = (int) $state['pid'];
			if ( self::terminate_owned_bridge( $pid, $server_key, $state['instanceToken'] ) || ! self::is_bridge_process_alive( $pid, $server_key, $state['instanceToken'] ) ) {
				self::remove_bridge_state( $state_file );
			}
			return null;
		}

		$pid            = (int) $state['pid'];
		$instance_token = $state['instanceToken'];

		// Ownership: the recorded PID must belong to a live mcp-bridge
		// process, not to an unrelated process that inherited a recycled
		// PID. This defeats stale-PID reuse: an alive-but-wrong PID is never
		// trusted and (via terminate_owned_bridge) never killed.
		if ( ! self::is_bridge_process_alive( $pid, $server_key, $instance_token ) ) {
			self::cli_warning(
				"  Stale bridge state for '{$server_key}': PID {$pid} is not the mcp-bridge process (stopped or PID reused); clearing state."
			);
			self::remove_bridge_state( $state_file );
			return null;
		}

		// Listener health: the recorded port must actually be accepting
		// connections on the owned PID. A confirmed bridge process that is
		// no longer listening is wedged and must not be handed to callers.
		$port            = (int) $state['port'];
		$listener_status = self::port_has_listener( $pid, $port );
		if ( false === $listener_status ) {
			self::cli_warning(
				"  Stale bridge state for '{$server_key}': PID {$pid} is not listening on port {$port}; terminating the owned bridge."
			);
			if ( self::terminate_owned_bridge( $pid, $server_key, $instance_token ) ) {
				self::remove_bridge_state( $state_file );
			} else {
				self::cli_warning( "  Bridge PID {$pid} could not be safely terminated; preserving its state." );
			}
			return null;
		}
		if ( null === $listener_status ) {
			self::cli_warning(
				"  Bridge state for '{$server_key}' could not be verified because listener ownership is unobservable; preserving it and refusing a competing startup."
			);
			return null;
		}

		$max_age = (int) apply_filters(
			'intelligence_bridge_max_age_seconds',
			defined( 'INTELLIGENCE_BRIDGE_MAX_AGE_SECONDS' )
				? (int) INTELLIGENCE_BRIDGE_MAX_AGE_SECONDS
				: 3600
		);

		if ( 0 < $max_age && ! empty( $state['startedAt'] ) ) {
			$started = strtotime( (string) $state['startedAt'] );
			if ( $started && ( time() - $started ) > $max_age ) {
				self::cli_log( "  Bridge PID {$pid} exceeded max age ({$max_age}s); rotating." );
				if ( self::terminate_owned_bridge( $pid, $server_key, $instance_token ) ) {
					self::remove_bridge_state( $state_file );
				} else {
					self::cli_warning( "  Bridge PID {$pid} could not be safely terminated; preserving its state." );
				}
				return null;
			}
		}

		return $state;
	}

	/**
	 * Build command, args and environment for a direct stdio subprocess.
	 *
	 * Env vars are returned as a proc_open environment, never as command
	 * arguments, so credentials do not appear in process listings. Only the
	 * allowlisted proxy variables are taken from `$proxy`, and loader or
	 * interpreter variables are dropped from both maps.
	 *
	 * @param string $command  The MCP server command.
	 * @param array  $args     Command arguments.
	 * @param array  $proxy    Proxy env vars from config.
	 * @param array  $auth_env Auth env vars for the subprocess.
	 * @return array [ command, args, env|null ] tuple.
	 */
	public static function build_spawn_command( string $command, array $args, array $proxy, array $auth_env = array() ): array {
		$env_vars = Intelligence_Command_Server_Policy::child_env(
			array_merge( Intelligence_Command_Server_Policy::proxy_env( $proxy ), $auth_env )
		);

		if ( empty( $env_vars ) ) {
			return array( $command, $args, null );
		}

		// `/usr/bin/env` keeps PATH lookup for bare commands such as `npx`.
		return array(
			'/usr/bin/env',
			array_merge( array( $command ), $args ),
			array_merge( self::inherited_env(), $env_vars ),
		);
	}

	/**
	 * Build the bridge process environment.
	 *
	 * The bridge inherits this process's environment without any
	 * upstream-only values; those travel in the stdin startup payload.
	 *
	 * @return array<string,string> Complete proc_open environment.
	 */
	private static function bridge_process_env(): array {
		$process_env = self::inherited_env();
		unset( $process_env['INTELLIGENCE_BRIDGE_CHILD_ENV_B64_JSON'] );

		return $process_env;
	}

	/**
	 * Build the one-line JSON startup payload the bridge reads from stdin.
	 *
	 * `env` holds upstream-only values (credentials) that the bridge sets
	 * only in each upstream MCP server's spawn environment. `proxy` holds
	 * the configured proxy URLs, which may embed credentials too.
	 *
	 * @param array $env   Env vars for the upstream servers.
	 * @param array $proxy Proxy env vars from config.
	 * @return string JSON line terminated by a newline.
	 */
	private static function bridge_startup_payload( array $env, array $proxy ): string {
		// A filter may already supply an encoded child env; merge it rather
		// than nesting one encoding inside another.
		$encoded = (string) ( $env['INTELLIGENCE_BRIDGE_CHILD_ENV_B64_JSON'] ?? '' );
		unset( $env['INTELLIGENCE_BRIDGE_CHILD_ENV_B64_JSON'] );
		$decoded = '' !== $encoded ? json_decode( (string) base64_decode( $encoded, true ), true ) : null; // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- Decodes a filter-supplied legacy child-env value.
		if ( is_array( $decoded ) ) {
			$env = array_merge( $env, $decoded );
		}

		$upstream_env = Intelligence_Command_Server_Policy::child_env( $env );

		$proxy_env = array();
		foreach ( array( 'HTTPS_PROXY', 'HTTP_PROXY' ) as $key ) {
			if ( ! empty( $proxy[ $key ] ) && is_scalar( $proxy[ $key ] ) ) {
				$proxy_env[ $key ] = (string) $proxy[ $key ];
			}
		}

		return (string) json_encode( // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- This class also runs before WordPress loads.
			array(
				'env'   => (object) $upstream_env,
				'proxy' => (object) $proxy_env,
			),
			JSON_UNESCAPED_SLASHES
		) . "\n";
	}

	/**
	 * Return this process's environment as a proc_open env map.
	 *
	 * @return array<string,string>
	 */
	private static function inherited_env(): array {
		return getenv();
	}

	/**
	 * Run a backgrounding shell command with an explicit environment.
	 *
	 * The shell exits once the bridge is backgrounded. The startup payload is
	 * written to the bridge's stdin pipe and the pipe closed, so it never
	 * appears in any process's argv or environment.
	 *
	 * @param string $shell_command Shell command ending in `&`.
	 * @param array  $env           Complete proc_open environment.
	 * @param string $stdin         Startup payload for the bridge's stdin.
	 */
	private static function spawn_detached( string $shell_command, array $env, string $stdin ): void {
		$descriptors = array(
			0 => array( 'pipe', 'r' ),
			1 => array( 'file', '/dev/null', 'w' ),
			2 => array( 'file', '/dev/null', 'w' ),
		);
		$process     = proc_open( $shell_command, $descriptors, $pipes, null, $env ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Delivers credentials on stdin instead of argv or environment.
		if ( ! is_resource( $process ) ) {
			return;
		}
		// The payload fits in a pipe buffer; a bridge that dies before
		// reading it closes the pipe and the write fails instead of blocking.
		@fwrite( $pipes[0], $stdin ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- Process pipe, not a filesystem write.
		fclose( $pipes[0] ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Process pipe; EOF ends the bridge's payload read.
		proc_close( $process ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_close -- Reaps the short-lived backgrounding shell.
	}

	/**
	 * Resolve the host filesystem path to `bin/mcp-bridge.mjs`.
	 */
	private static function resolve_bridge_host_path(): ?string {
		if ( ! Intelligence_Environment::is_studio() ) {
			$direct = dirname( __DIR__ ) . '/bin/mcp-bridge.mjs';
			return file_exists( $direct ) ? $direct : null;
		}

		$host_site_path = get_option( 'intelligence_host_site_path', '' );
		if ( ! empty( $host_site_path ) ) {
			return rtrim( $host_site_path, '/' )
				. '/wp-content/plugins/intelligence/bin/mcp-bridge.mjs';
		}

		return null;
	}

	/**
	 * Remove bridge state for a server key and terminate the recorded process.
	 *
	 * The recorded PID is only signalled after re-confirming ownership via
	 * terminate_owned_bridge(), so a recycled PID can never cause an
	 * unrelated process to be killed during recovery.
	 */
	private static function remove_bridge_state_for_key( string $server_key ): bool {
		if ( ! self::has_process_runtime() ) {
			return false;
		}

		$bridge_dir = self::bridge_state_dir();
		if ( null === $bridge_dir ) {
			return false;
		}

		$state_file = "{$bridge_dir}/mcp-bridge-{$server_key}.json";
		$json       = trim( (string) shell_exec( 'cat ' . escapeshellarg( $state_file ) . ' 2>/dev/null' ) );
		$state      = json_decode( $json, true );
		if (
			is_array( $state )
			&& ! empty( $state['pid'] )
			&& ( $state['serverKey'] ?? null ) === $server_key
			&& is_string( $state['instanceToken'] ?? null )
			&& preg_match( '/^[a-f0-9]{32}$/', $state['instanceToken'] )
		) {
			if ( ! self::has_signal_runtime() || ! self::terminate_owned_bridge( (int) $state['pid'], $server_key, $state['instanceToken'] ) ) {
				self::cli_warning( "Bridge state for '{$server_key}' could not be safely terminated; preserving it." );
				return false;
			}
		}

		self::remove_bridge_state( $state_file );
		return true;
	}

	/**
	 * Stop every bridge spawned from this plugin install and remove its state.
	 *
	 * Used on deactivation and uninstall. The state directory can be shared by
	 * several WordPress installs on one host, so a bridge is only stopped when
	 * its argv carries this install's bridge script path plus the recorded
	 * server key and instance token. Other installs' bridges and state files
	 * are left untouched.
	 *
	 * @return int Number of bridges stopped.
	 */
	public static function stop_owned_bridges(): int {
		if ( ! self::has_process_runtime() || ! self::has_signal_runtime() ) {
			return 0;
		}

		$bridge_dir  = self::bridge_state_dir();
		$host_bridge = self::resolve_bridge_host_path();
		if ( null === $bridge_dir || null === $host_bridge || ! is_dir( $bridge_dir ) ) {
			return 0;
		}

		$stopped = 0;
		foreach ( (array) glob( $bridge_dir . '/mcp-bridge-*.json' ) as $state_file ) {
			$state = json_decode( (string) file_get_contents( (string) $state_file ), true ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Host bridge state file.
			if ( ! is_array( $state ) || empty( $state['pid'] ) || ! is_string( $state['serverKey'] ?? null ) || ! is_string( $state['instanceToken'] ?? null ) ) {
				continue;
			}

			$pid        = (int) $state['pid'];
			$server_key = $state['serverKey'];
			$token      = $state['instanceToken'];
			$args       = self::read_process_args( $pid );
			if ( ! is_array( $args ) || ! in_array( $host_bridge, $args, true ) || ! self::process_args_match_bridge( $args, $server_key, $token ) ) {
				continue;
			}

			if ( ! self::terminate_owned_bridge( $pid, $server_key, $token ) ) {
				continue;
			}

			++$stopped;
			self::remove_bridge_state( (string) $state_file );
			foreach ( array( '.lock', '.startup.log' ) as $suffix ) {
				$sibling = "{$bridge_dir}/mcp-bridge-{$server_key}{$suffix}";
				if ( is_file( $sibling ) ) {
					shell_exec( 'rm -f ' . escapeshellarg( $sibling ) );
				}
			}
		}

		return $stopped;
	}

	/**
	 * Remove a bridge state file from the host filesystem.
	 */
	private static function remove_bridge_state( string $state_file ): void {
		self::$verified_states = array();
		shell_exec( 'rm -f ' . escapeshellarg( $state_file ) );
	}

	/**
	 * Wrap a long-lived spawn so it closes every descriptor it inherits above
	 * stderr before exec.
	 *
	 * PHP stream sockets are not close-on-exec. A bridge started while this
	 * request holds connections to other bridges would otherwise keep those
	 * sockets open for its whole life, and the bridges on the far side would
	 * keep counting the departed clients against their limits. Bash closes
	 * multi-digit descriptors portably; without it the command runs as is.
	 *
	 * @param string $cmd Shell-escaped command.
	 * @return string Shell command.
	 */
	private static function without_inherited_descriptors( string $cmd ): string {
		if ( ! is_executable( '/bin/bash' ) ) {
			return $cmd;
		}

		$close = 'for fd in $(ls /dev/fd); do [ "$fd" -gt 2 ] && eval "exec $fd>&-"; done 2>/dev/null; exec "$@"';
		return '/bin/bash -c ' . escapeshellarg( $close ) . ' intelligence-bridge ' . $cmd;
	}

	/**
	 * Read the last N bytes of a startup log via shell.
	 */
	private static function tail_startup_log( string $path, int $bytes ): string {
		$out = shell_exec(
			'tail -c ' . (int) $bytes . ' '
			. escapeshellarg( $path ) . ' 2>/dev/null'
		);

		return trim( (string) $out );
	}

	/**
	 * Acquire the per-server bridge startup lock atomically.
	 *
	 * The lock is held by an open file descriptor rather than a directory. The
	 * operating system releases it if its PHP worker dies, so a crashed starter
	 * cannot force later callers to wait for the configured startup timeout.
	 */
	private static function acquire_bridge_start_lock( string $lock_dir ): bool {
		$lock_file = $lock_dir . '.owner';
		if ( isset( self::$bridge_start_locks[ $lock_file ] ) ) {
			return false;
		}

		$handle = @fopen( $lock_file, 'c' ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.WP.AlternativeFunctions.file_system_operations_fopen -- Host lifecycle lock needs kernel-owned release semantics and handles failure below.
		if ( false === $handle ) {
			return false;
		}
		if ( ! flock( $handle, LOCK_EX | LOCK_NB ) ) {
			fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with the kernel lifecycle lock above.
			return false;
		}

		self::$bridge_start_locks[ $lock_file ] = $handle;
		return true;
	}

	/**
	 * Release the per-server bridge startup lock.
	 */
	private static function release_bridge_start_lock( string $lock_dir ): void {
		$lock_file = $lock_dir . '.owner';
		if ( ! isset( self::$bridge_start_locks[ $lock_file ] ) ) {
			return;
		}

		$handle = self::$bridge_start_locks[ $lock_file ];
		unset( self::$bridge_start_locks[ $lock_file ] );
		flock( $handle, LOCK_UN );
		fclose( $handle ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fclose -- Paired with the kernel lifecycle lock above.
	}

	/**
	 * Whether this host can manage long-lived MCP bridge processes.
	 */
	private static function has_process_runtime(): bool {
		return Intelligence_Command_Server_Policy::can_spawn_commands();
	}

	/**
	 * Whether safe token-scoped process replacement is available.
	 *
	 * Managed lifecycle requires proc_open/proc_close and pkill. Without all
	 * three, state is retained and callers fail closed rather than risk a
	 * duplicate bridge.
	 */
	private static function has_signal_runtime(): bool {
		return function_exists( 'proc_open' )
			&& function_exists( 'proc_close' )
			&& '1' === trim( (string) shell_exec( 'command -v pkill >/dev/null 2>&1 && echo 1 || echo 0' ) );
	}

	/**
	 * Whether a server key can be recovered as an exact argv value on this host.
	 */
	private static function server_key_is_supported( string $server_key ): bool {
		return ! preg_match( '/\s/', $server_key ) || file_exists( '/proc/self/cmdline' );
	}

	/**
	 * Resolve the host-side bridge state directory.
	 *
	 * The default is `~/.intelligence`, matching where `bin/mcp-bridge.mjs`
	 * writes its state file. The `intelligence_bridge_state_dir` filter lets
	 * hosts and tests relocate the directory without touching `$HOME`; the
	 * filter is responsible for returning an absolute, writable path.
	 */
	private static function bridge_state_dir(): ?string {
		$default = null;
		$home    = trim( (string) shell_exec( 'echo $HOME' ) );
		if ( '' !== $home ) {
			$default = "{$home}/.intelligence";
		}

		/**
		 * Filters the host-side bridge state directory.
		 *
		 * @since 1.0.0
		 *
		 * @param string|null $default Default directory (`~/.intelligence` or null when `$HOME` is unset).
		 */
		$filtered = apply_filters( 'intelligence_bridge_state_dir', $default );

		if ( is_string( $filtered ) && '' !== trim( $filtered ) ) {
			return $filtered;
		}

		return $default;
	}

	/**
	 * Whether a recorded PID still belongs to a live mcp-bridge process.
	 *
	 * Combines two independent signals so that a recycled PID can never be
	 * mistaken for the bridge:
	 *
	 *  1. `kill -0` confirms *some* process is running under the PID.
	 *  2. Its complete argv contains the mcp-bridge script marker, exact
	 *     server key, and unique manager-issued instance token.
	 *
	 * A PID that was reused by the OS for an unrelated process (a shell, a
	 * web server, PID 1) fails the marker check and is treated as stale.
	 * This is the ownership gate that prevents both passive reuse and
	 * recovery from trusting or killing the wrong process.
	 *
	 * @param int    $pid        Recorded bridge PID.
	 * @param string $server_key Server key the bridge was spawned with.
	 * @return bool True only when the PID is alive AND is the mcp-bridge process.
	 */
	private static function is_bridge_process_alive( int $pid, string $server_key, string $instance_token ): bool {
		if ( $pid < 1 ) {
			return false;
		}

		$alive = trim( (string) shell_exec( 'kill -0 ' . $pid . ' 2>/dev/null && echo 1 || echo 0' ) );
		if ( '1' !== $alive ) {
			return false;
		}

		$status = trim( (string) shell_exec( 'ps -o stat= -p ' . (int) $pid . ' 2>/dev/null' ) );
		if ( '' === $status || 'Z' === strtoupper( $status[0] ) ) {
			return false;
		}

		return self::process_args_match_bridge( self::read_process_args( $pid ), $server_key, $instance_token );
	}

	/**
	 * Read process arguments without losing argv boundaries where supported.
	 *
	 * @param int $pid Process ID.
	 * @return array|null Arguments, or null when exact ownership is not
	 *                    observable. Linux exposes NUL-delimited argv through
	 *                    procfs. Other hosts fall back only for space-free
	 *                    values that can be read unambiguously from `ps`.
	 */
	private static function read_process_args( int $pid ): ?array {
		$proc_path    = "/proc/{$pid}/cmdline";
		$proc_cmdline = is_readable( $proc_path ) ? file_get_contents( $proc_path ) : false; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- procfs provides NUL-delimited argv unavailable through PHP process APIs.
		if ( is_string( $proc_cmdline ) && '' !== $proc_cmdline ) {
			return array_values(
				array_filter(
					explode( "\0", rtrim( $proc_cmdline, "\0" ) ),
					static function ( string $arg ): bool {
						return '' !== $arg;
					}
				)
			);
		}

		$cmdline = self::read_process_cmdline( $pid );
		if ( '' === $cmdline || false !== strpos( $cmdline, "'" ) || false !== strpos( $cmdline, '"' ) ) {
			return null;
		}

		$args = preg_split( '/\s+/', $cmdline );

		return is_array( $args ) ? $args : null;
	}

	/**
	 * Read the display command line for hosts without procfs.
	 */
	private static function read_process_cmdline( int $pid ): string {
		$out = shell_exec( 'ps -ww -o args= -p ' . (int) $pid . ' 2>/dev/null' );

		return is_string( $out ) ? trim( $out ) : '';
	}

	/**
	 * Decide whether a command line belongs to an mcp-bridge process.
	 *
	 * An exact marker, server-key argument, and random instance-token are all
	 * mandatory. Missing, truncated, or ambiguously rendered arguments fail
	 * closed rather than allowing PID-only or marker-only ownership.
	 *
	 * @param array|null $args   Process argv, or null when unavailable.
	 * @param string $server_key Recorded server key.
	 * @param string $instance_token Recorded unique instance token.
	 * @return bool
	 */
	private static function process_args_match_bridge( ?array $args, string $server_key, string $instance_token ): bool {
		if ( ! is_array( $args ) || ! preg_match( '/^[a-f0-9]{32}$/', $instance_token ) ) {
			return false;
		}

		return in_array( '--server-key=' . $server_key, $args, true )
			&& in_array( '--instance-token=' . $instance_token, $args, true )
			&& (bool) array_filter(
				$args,
				static function ( string $arg ): bool {
					return false !== strpos( $arg, 'mcp-bridge' );
				}
			);
	}

	/**
	 * Confirm a recorded port has a live listener owned by the recorded PID.
	 *
	 * Uses `lsof` to tie the PID to the specific TCP port in LISTEN state.
	 * Unlike opening a TCP connection, this never triggers the bridge's
	 * per-client attach path, so it cannot spawn a throwaway upstream MCP
	 * server or consume a concurrency slot just to probe reachability.
	 *
	 * @param int $pid  Recorded bridge PID.
	 * @param int $port Recorded bridge port.
	 * @return bool|null True when listening, false when disproven, or null when
	 *                   listener ownership cannot be observed safely.
	 */
	private static function port_has_listener( int $pid, int $port ): ?bool {
		if ( $pid < 1 || $port < 1 || $port > 65535 ) {
			return false;
		}

		if ( ! self::has_lsof() ) {
			return null;
		}

		$out = shell_exec(
			'lsof -w -P -n -a -p ' . (int) $pid . ' -iTCP:' . (int) $port . ' -sTCP:LISTEN 2>&1; printf "\\n__INTELLIGENCE_LSOF_STATUS:%s" "$?"'
		);
		$out = apply_filters( 'intelligence_bridge_lsof_listener_result', $out, $pid, $port );
		if ( ! is_string( $out ) || ! preg_match( '/^(.*)\\n__INTELLIGENCE_LSOF_STATUS:([0-9]+)$/s', $out, $matches ) ) {
			return null;
		}

		if ( 0 === (int) $matches[2] ) {
			return '' !== trim( $matches[1] );
		}

		return 1 === (int) $matches[2] && '' === trim( $matches[1] ) ? false : null;
	}

	/**
	 * Whether this host can positively verify a PID's TCP listener.
	 *
	 * `lsof` is intentionally required: opening a TCP probe would attach a
	 * client and can spawn an upstream MCP server, so it is not a safe health
	 * check for this bridge architecture.
	 *
	 * Hosts and smoke tests can explicitly report unavailable listener tooling
	 * through the `intelligence_bridge_lsof_available` filter.
	 */
	private static function has_lsof(): bool {
		$available = '1' === trim( (string) shell_exec( 'command -v lsof >/dev/null 2>&1 && echo 1 || echo 0' ) );

		return (bool) apply_filters( 'intelligence_bridge_lsof_available', $available );
	}

	/**
	 * Terminate a bridge PID only after re-confirming ownership.
	 *
	 * Every destructive operation routes through here so that an unrelated
	 * process occupying a recycled PID can never be killed. Ownership is
	 * re-checked immediately before signalling, independent of any earlier
	 * validation, so a TOCTOU race between the read and the kill cannot
	 * reach the wrong process. Wait for the owner to exit before returning:
	 * its shutdown handler removes the shared state file, which must finish
	 * before a replacement bridge writes new state.
	 *
	 * @param int    $pid        Recorded bridge PID.
	 * @param string $server_key Server key the bridge was spawned with.
	 * @param string $instance_token Unique token from the recorded state.
	 * @return bool Whether an owned bridge was terminated and exited.
	 */
	private static function terminate_owned_bridge( int $pid, string $server_key, string $instance_token ): bool {
		unset( self::$verified_states[ $server_key ] );
		if ( $pid < 1 ) {
			return false;
		}
		if ( ! self::has_signal_runtime() ) {
			return false;
		}

		if ( ! self::is_bridge_process_alive( $pid, $server_key, $instance_token ) ) {
			return false;
		}

		// Prefix with `.*` because BSD pkill has no `--` option terminator and
		// otherwise treats a pattern beginning with `--instance-token` as a flag.
		$token_pattern = '.*--instance-token=' . $instance_token . '([[:space:]]|$)';
		self::signal_bridge_instance( 'TERM', $token_pattern );
		if ( self::wait_for_bridge_exit( $pid, $server_key, $instance_token ) ) {
			return true;
		}

		// An owned bridge that did not honor SIGTERM cannot be allowed to
		// race a replacement over its state file. Recheck ownership before
		// escalating so an unrelated/recycled PID remains protected.
		if ( ! self::is_bridge_process_alive( $pid, $server_key, $instance_token ) ) {
			return true;
		}

		self::signal_bridge_instance( 'KILL', $token_pattern );

		return self::wait_for_bridge_exit( $pid, $server_key, $instance_token );
	}

	/**
	 * Wait briefly for an owned bridge process to exit after a signal.
	 */
	private static function wait_for_bridge_exit( int $pid, string $server_key, string $instance_token ): bool {
		for ( $attempt = 0; $attempt < 10; $attempt++ ) {
			usleep( 100000 );
			if ( ! self::is_bridge_process_alive( $pid, $server_key, $instance_token ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Signal the process that currently carries a unique bridge instance token.
	 *
	 * `proc_open()` receives an argv array, avoiding a shell process whose own
	 * command line would otherwise contain the token and match `pkill -f`.
	 * The token is random per bridge, so this is safe against PID recycling.
	 *
	 * @param string $signal Signal name without the leading dash.
	 * @param string $token_pattern Exact-token `pkill -f` pattern.
	 */
	private static function signal_bridge_instance( string $signal, string $token_pattern ): void {
		$descriptors = array(
			0 => array( 'file', '/dev/null', 'r' ),
			1 => array( 'file', '/dev/null', 'w' ),
			2 => array( 'file', '/dev/null', 'w' ),
		);
		$process     = proc_open( // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_open -- Direct argv invocation prevents a shell command from matching the bridge token.
			array( 'pkill', '-' . $signal, '-f', $token_pattern ),
			$descriptors,
			$pipes
		);

		if ( is_resource( $process ) ) {
			proc_close( $process ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.system_calls_proc_close -- Closes the short-lived local signal helper.
		}
	}
}
