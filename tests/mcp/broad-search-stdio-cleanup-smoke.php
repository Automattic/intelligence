<?php
/**
 * Concurrent direct-stdio broad-search liveness regression.
 *
 * Run:
 *   php tests/mcp/broad-search-stdio-cleanup-smoke.php
 */

namespace Automattic\PhpMcpClient\Transport {
	class StdioTransport {
		private string $command;
		private array $args;
		private $process = null;
		private array $pipes = array();
		private bool $connected = false;
		private string $test_group_state_file = '';

		public function __construct( string $command, array $args = array() ) {
			if ( isset( $args[0], $args[1], $args[2] ) && str_ends_with( (string) $args[0], '/bin/direct-stdio-launcher' ) ) {
				$this->test_group_state_file = (string) $args[1];
				$this->command               = (string) $args[2];
				$this->args                  = array_slice( $args, 3 );
				return;
			}
			$this->command = $command;
			$this->args    = $args;
		}

		public function connect(): void {
			$descriptors   = array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) );
			$this->process = proc_open( array_merge( array( $this->command ), $this->args ), $descriptors, $this->pipes );
			if ( ! is_resource( $this->process ) || ! is_array( $this->pipes ) ) {
				throw new \RuntimeException( 'test server failed to start' );
			}
			$this->connected = true;
			if ( "READY\n" !== fgets( $this->pipes[1] ) ) {
				throw new \RuntimeException( 'test server did not report descendant readiness' );
			}
			$pid_path = (string) ( $this->args[2] ?? '' );
			$pid      = (int) trim( (string) @file_get_contents( $pid_path . '.descendant' ) );
			if ( $pid > 0 && function_exists( 'posix_kill' ) && posix_kill( $pid, 0 ) ) {
				$GLOBALS['intelligence_observed_descendants'] = (int) ( $GLOBALS['intelligence_observed_descendants'] ?? 0 ) + 1;
			}
			if ( '' !== $this->test_group_state_file ) {
				$root = (int) ( proc_get_status( $this->process )['pid'] ?? 0 );
				file_put_contents( $this->test_group_state_file, (string) json_encode( array( 'pid' => $root, 'isolated' => $root > 0 ) ) );
			}
		}

		public function disconnect(): void {
			throw new \RuntimeException( 'managed stdio transport must own cleanup' );
		}
	}
}

namespace Automattic\PhpMcpClient\Client {
	class ClientCapabilities {}
	class McpClient {
		private object $test_transport;
		public function __construct( $transport, $capabilities = null, string $client_name = '', string $client_version = '' ) {
			unset( $capabilities, $client_name, $client_version );
			$this->test_transport = $transport;
		}
		public function connect( float $timeout = 30.0 ): void {
			unset( $timeout );
			$this->test_transport->connect();
			if ( 'initialization-failure' === ( $GLOBALS['intelligence_liveness_mode'] ?? '' ) ) {
				throw new \RuntimeException( 'initialization failed' );
			}
		}
		public function listTools( ?string $cursor = null, float $timeout = 30.0 ): array {
			unset( $cursor, $timeout );
			if ( 'discovery-failure' === ( $GLOBALS['intelligence_liveness_mode'] ?? '' ) ) {
				throw new \RuntimeException( 'provider discovery failed' );
			}
			return array(
				'tools' => array(
					array(
						'name'        => 'load-provider',
						'inputSchema' => array( 'properties' => array( 'provider' => array( 'enum' => array( 'fixture' ) ) ) ),
					),
				),
			);
		}
	}
}

namespace {

if ( isset( $argv[1] ) && '--descendant' === $argv[1] ) {
	$stuck = 'stuck' === ( $argv[3] ?? '' );
	if ( function_exists( 'pcntl_async_signals' ) ) {
		pcntl_async_signals( true );
		if ( $stuck ) {
			pcntl_signal( SIGTERM, SIG_IGN );
		}
	}
	file_put_contents( (string) $argv[2] . '.descendant', (string) getmypid() );
	$ready = fopen( 'php://fd/3', 'w' );
	fwrite( $ready, 'r' );
	fclose( $ready );
	sleep( 30 );
	exit( 0 );
}

if ( isset( $argv[1] ) && '--server' === $argv[1] ) {
	$pid_path = (string) $argv[2];
	if ( function_exists( 'posix_setsid' ) ) {
		posix_setsid();
	}
	$stuck    = 'stuck' === ( $argv[3] ?? '' );
	if ( function_exists( 'pcntl_async_signals' ) ) {
		pcntl_async_signals( true );
		if ( $stuck ) {
			pcntl_signal( SIGTERM, SIG_IGN );
		}
	}
	file_put_contents( $pid_path, (string) getmypid() );
	$descriptors = array( 0 => array( 'file', '/dev/null', 'r' ), 1 => array( 'file', '/dev/null', 'w' ), 2 => array( 'file', '/dev/null', 'w' ), 3 => array( 'pipe', 'w' ) );
	$child       = proc_open( array( PHP_BINARY, __FILE__, '--descendant', $pid_path, $stuck ? 'stuck' : 'graceful' ), $descriptors, $pipes );
	if ( is_resource( $child ) && isset( $pipes[3] ) && 'r' === fread( $pipes[3], 1 ) ) {
		echo "READY\n";
		flush();
	}
	if ( isset( $pipes[3] ) && is_resource( $pipes[3] ) ) {
		fclose( $pipes[3] );
	}
	unset( $child, $pipes );
	sleep( 30 );
	exit( 0 );
}

if ( isset( $argv[1] ) && '--worker' === $argv[1] ) {
	define( 'ABSPATH', __DIR__ . '/' );
	define( 'INTELLIGENCE_VERSION', 'test' );
	$GLOBALS['intelligence_liveness_mode'] = (string) ( $argv[2] ?? 'success' );
	$GLOBALS['intelligence_pid_path']      = (string) ( $argv[3] ?? '' );

	class Intelligence_Config {
		public static function allows_privileged_servers( string $agent_slug = '' ): bool {
			unset( $agent_slug );
			return true;
		}
		public static function get( string $agent_slug = '' ): array {
			unset( $agent_slug );
			$path     = $GLOBALS['intelligence_pid_path'];
			$behavior = 'stuck-callback-failure' === $GLOBALS['intelligence_liveness_mode'] ? 'stuck' : 'graceful';
			return array(
				'context_servers' => array(
					'one' => array( 'command' => PHP_BINARY, 'args' => array( __FILE__, '--server', $path . '.one', $behavior ), 'server_label' => 'One', 'load_provider_tool' => 'load-provider' ),
					'two' => array( 'command' => PHP_BINARY, 'args' => array( __FILE__, '--server', $path . '.two', $behavior ), 'server_label' => 'Two', 'load_provider_tool' => 'load-provider' ),
				),
			);
		}
	}

	// Shell access is granted, so command servers may start. Studio without a
	// recorded host path has no bridge script, so the client takes the
	// direct stdio fallback this smoke exercises.
	class Intelligence_Environment {
		public static function is_studio(): bool { return true; }
		public static function has_shell(): bool { return true; }
	}

	function apply_filters( string $hook, $value ) { unset( $hook ); return $value; }
	function get_option( string $key, $default_value = false ) { unset( $key ); return $default_value; }
	function wp_json_encode( $value ): string { return (string) json_encode( $value ); }

	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-context-client.php';

	$query      = 'service placement runner resource policy worktree provider database control plane issue';
	$result = Intelligence_Context_Client::connect_all(
		static function () use ( $query ): array {
			if ( 'stuck-callback-failure' === ( $GLOBALS['intelligence_liveness_mode'] ?? '' ) ) {
				throw new \RuntimeException( 'callback failed' );
			}
			return array( 'success' => true, 'query' => $query, 'results' => array( array( 'id' => 'partial-evidence' ) ), 'stats' => array() );
		},
		'',
		'',
		5.0,
		10.0
	);
	echo json_encode(
		array(
			'structured' => 2 === count( $result['servers'] ?? array() ) && 2 === count( $result['results'] ?? array() ),
			'mode'       => $GLOBALS['intelligence_liveness_mode'],
			'query'      => $query,
			'observed_descendants' => (int) ( $GLOBALS['intelligence_observed_descendants'] ?? 0 ),
			'servers'    => $result['servers'] ?? array(),
			'cleanup'    => array_map(
				static fn( array $server ): array => $server['transport_diagnostics']['cleanup'] ?? array(),
				$result['results'] ?? array()
			),
		)
	) . "\n";
	exit( 0 );
}

$pass   = 0;
$fail   = 0;
$assert = static function ( bool $condition, string $message, string $detail = '' ) use ( &$pass, &$fail ): void {
	if ( $condition ) {
		++$pass;
		echo "  ok  {$message}\n";
		return;
	}
	++$fail;
	echo "  FAIL  {$message}" . ( '' === $detail ? '' : ": {$detail}" ) . "\n";
};

$process_is_running = static function ( int $pid ): bool {
	if ( $pid <= 0 || ! function_exists( 'posix_kill' ) || ! posix_kill( $pid, 0 ) ) {
		return false;
	}
	$status = trim( (string) shell_exec( 'ps -o stat= -p ' . $pid . ' 2>/dev/null' ) );
	return '' !== $status && 'Z' !== $status[0];
};

if ( ! function_exists( 'proc_open' ) || ! function_exists( 'posix_kill' ) || ! function_exists( 'posix_setsid' ) || ! function_exists( 'pcntl_signal' ) || ! function_exists( 'pcntl_exec' ) || ! function_exists( 'shell_exec' ) ) {
	echo "  (skipping concurrent child-process assertions: process control unavailable)\n";
	exit( 0 );
}

$descriptors = array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) );
$workers     = array();
foreach ( array( 'success', 'stuck-callback-failure' ) as $index => $mode ) {
	$pid_path = sys_get_temp_dir() . '/intelligence-broad-search-liveness-' . getmypid() . '-' . $index;
	$process  = proc_open( array( PHP_BINARY, __FILE__, '--worker', $mode, $pid_path ), $descriptors, $pipes );
	if ( is_resource( $process ) ) {
		fclose( $pipes[0] );
		stream_set_blocking( $pipes[1], false );
		stream_set_blocking( $pipes[2], false );
		$workers[] = array( 'process' => $process, 'stdout' => $pipes[1], 'stderr' => $pipes[2], 'output' => '', 'pid_path' => $pid_path, 'mode' => $mode );
	}
}

$deadline = microtime( true ) + 30.0;
do {
	$complete = true;
	foreach ( $workers as $index => $worker ) {
		$workers[ $index ]['output'] .= stream_get_contents( $worker['stdout'] );
		$complete = $complete && ! ( proc_get_status( $worker['process'] )['running'] ?? false );
	}
	if ( ! $complete ) {
		usleep( 10000 );
	}
} while ( ! $complete && microtime( true ) < $deadline );

$assert( 2 === count( $workers ), 'broad-search successful and stuck-cleanup workers start concurrently' );
$observed_descendants = 0;
foreach ( $workers as $worker ) {
	$status           = proc_get_status( $worker['process'] );
	$worker['output'] .= stream_get_contents( $worker['stdout'] );
	$payload          = json_decode( trim( $worker['output'] ), true );
	$observed_descendants += (int) ( $payload['observed_descendants'] ?? 0 );
	$detail = trim( (string) stream_get_contents( $worker['stderr'] ) );
	$assert( ! $status['running'], "{$worker['mode']} worker reaches its terminal stream state", $detail );
	$assert( true === ( $payload['structured'] ?? false ), "{$worker['mode']} worker emits a terminal structured result" );
	$assert( $worker['mode'] === ( $payload['mode'] ?? '' ), "{$worker['mode']} worker preserves its terminal execution mode" );
	$assert( str_contains( (string) ( $payload['query'] ?? '' ), 'control plane issue' ), "{$worker['mode']} worker covers a broad control-plane query shape" );
	foreach ( (array) ( $payload['servers'] ?? array() ) as $server => $server_result ) {
		if ( 'stuck-callback-failure' === $worker['mode'] ) {
			$assert( false === ( $server_result['success'] ?? null ) && str_contains( (string) ( $server_result['error'] ?? '' ), 'callback failed' ), "{$worker['mode']} {$server} preserves callback failure through cleanup", json_encode( $server_result ) );
		} else {
			$assert( true === ( $server_result['success'] ?? null ), "{$worker['mode']} {$server} preserves successful work through cleanup", json_encode( $server_result ) );
		}
	}
	foreach ( (array) ( $payload['cleanup'] ?? array() ) as $server => $cleanup ) {
		$assert( 'terminal' === ( $cleanup['outcome'] ?? '' ), "{$worker['mode']} {$server} reports terminal cleanup diagnostics", json_encode( $cleanup ) );
		if ( 'stuck-callback-failure' === $worker['mode'] ) {
			$assert( in_array( 'SIGKILL', (array) ( $cleanup['signals'] ?? array() ), true ), "{$worker['mode']} {$server} reports hard-kill escalation", json_encode( $cleanup ) );
		} else {
			$assert( array( 'SIGTERM' ) === ( $cleanup['signals'] ?? array() ), "{$worker['mode']} {$server} completes graceful cleanup without escalation", json_encode( $cleanup ) );
		}
	}

	foreach ( array( '.one', '.two' ) as $server ) {
		foreach ( array( '', '.descendant' ) as $suffix ) {
			$path = $worker['pid_path'] . $server . $suffix;
			$pid  = (int) trim( (string) @file_get_contents( $path ) );
			$alive = $process_is_running( $pid );
			$assert( $pid > 0 && ! $alive, "{$worker['mode']} direct stdio {$server}{$suffix} process is terminal with its worker", "pid={$pid}; servers=" . json_encode( $payload['servers'] ?? array() ) );
			if ( $alive ) {
				posix_kill( $pid, 9 );
			}
			@unlink( $path );
		}
	}
	if ( $status['running'] ) {
		proc_terminate( $worker['process'], 9 );
	}
	fclose( $worker['stdout'] );
	fclose( $worker['stderr'] );
	proc_close( $worker['process'] );
}
$assert( 4 === $observed_descendants, 'concurrent fixture observes every direct-stdio descendant before cleanup' );

echo "\nBroad-search stdio liveness smoke: {$pass} passed, {$fail} failed\n";
exit( $fail > 0 ? 1 : 0 );
}
