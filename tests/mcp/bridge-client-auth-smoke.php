<?php
/**
 * Smoke: the MCP bridge keeps context-server credentials owner-only.
 *
 * Starts a real bridge through Intelligence_Context_Bridge_Manager with a
 * credential in its env and verifies:
 *
 *  1. No process argv carries the credential or the proxy URL, the bridge's
 *     own environment does not carry the credential (`ps eww` and, on
 *     Linux, /proc/<pid>/environ), and the direct stdio fallback command
 *     carries it only in its environment.
 *  2. The state directory is 0700 and the state file is 0600.
 *  3. A loopback client that does not present the per-launch auth token is
 *     disconnected before any upstream server is spawned.
 *  4. Intelligence_Tcp_Transport presents the token and reaches an upstream
 *     that received the credential through its environment.
 *
 *   php tests/mcp/bridge-client-auth-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace {
	require_once __DIR__ . '/../includes/class-intelligence-test-process-group.php';

	$node = trim( (string) shell_exec( 'command -v node 2>/dev/null' ) );
	$lsof = trim( (string) shell_exec( 'command -v lsof 2>/dev/null' ) );
	if ( '' === $node || '' === $lsof || ! function_exists( 'proc_open' ) || ! Intelligence_Test_Process_Group::claim() ) {
		echo "  (skipping bridge client auth smoke: node, lsof, proc_open, or process-group control unavailable)\n";
		exit( 0 );
	}

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	$state_dir = sys_get_temp_dir() . '/intelligence-bridge-auth-' . getmypid() . '/state';
	@mkdir( dirname( $state_dir ), 0755, true );
	@mkdir( $state_dir, 0755 );
	chmod( $state_dir, 0755 );
	Intelligence_Test_Process_Group::register_temporary_directory( dirname( $state_dir ) );

	$GLOBALS['bridge_auth_state_dir'] = $state_dir;
	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( $hook, $value ) {
			if ( 'intelligence_bridge_state_dir' === $hook ) {
				return $GLOBALS['bridge_auth_state_dir'];
			}
			if ( 'intelligence_bridge_startup_max_wait_seconds' === $hook ) {
				return 10;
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

	require_once __DIR__ . '/../../vendor/autoload.php';
	require_once __DIR__ . '/../../inc/class-intelligence-context-bridge-manager.php';
	require_once __DIR__ . '/../../inc/class-tcp-transport.php';

	$pass = 0;
	$fail = 0;
	function bridge_auth_assert( string $label, bool $condition, string $detail = '' ): void {
		global $pass, $fail;
		if ( $condition ) {
			++$pass;
			echo "  ok  {$label}\n";
			return;
		}
		++$fail;
		echo "  FAIL  {$label}" . ( '' === $detail ? '' : ": {$detail}" ) . "\n";
	}

	$secret       = 'ctx-secret-' . bin2hex( random_bytes( 12 ) );
	$proxy_secret = 'proxy-secret-' . bin2hex( random_bytes( 8 ) );
	$server_key = 'bridge-auth-' . getmypid();
	$state_file = "{$state_dir}/mcp-bridge-{$server_key}.json";
	$marker     = dirname( $state_dir ) . '/upstream-spawned';
	$upstream   = dirname( $state_dir ) . '/upstream.mjs';
	file_put_contents(
		$upstream,
		"import { appendFileSync } from 'fs';\n"
		. 'appendFileSync(' . json_encode( $marker ) . ", String(process.pid) + '\\n');\n"
		. "let buffer = '';\n"
		. "process.stdin.on('data', chunk => {\n"
		. "\tbuffer += chunk.toString('utf8');\n"
		. "\tlet newline;\n"
		. "\twhile ((newline = buffer.indexOf('\\n')) !== -1) {\n"
		. "\t\tconst frame = JSON.parse(buffer.slice(0, newline));\n"
		. "\t\tbuffer = buffer.slice(newline + 1);\n"
		. "\t\tprocess.stdout.write(JSON.stringify({ jsonrpc: '2.0', id: frame.id, result: { credential: process.env.JWT_TOKEN === " . json_encode( $secret ) . ", proxy: (process.env.HTTPS_PROXY || '').includes(" . json_encode( $proxy_secret ) . ") } }) + '\\n');\n"
		. "\t}\n"
		. "});\n"
	);

	$sc = array(
		'command' => $node,
		'args'    => array( $upstream ),
		'proxy'   => array( 'HTTPS_PROXY' => "http://user:{$proxy_secret}@127.0.0.1:9" ),
	);

	try {
		echo "[1] credentials never reach a command line\n";
		list( $direct_cmd, $direct_args, $direct_env ) = Intelligence_Context_Bridge_Manager::build_spawn_command( $sc['command'], $sc['args'], array( 'HTTPS_PROXY' => 'http://proxy.test:3128' ), array( 'JWT_TOKEN' => $secret ) );
		bridge_auth_assert(
			'direct stdio fallback keeps the credential out of argv',
			! str_contains( $direct_cmd . ' ' . implode( ' ', $direct_args ), $secret ) && ! str_contains( implode( ' ', $direct_args ), 'HTTPS_PROXY=' )
		);
		bridge_auth_assert(
			'direct stdio fallback passes the credential in its environment',
			is_array( $direct_env ) && $secret === ( $direct_env['JWT_TOKEN'] ?? '' ) && 'http://proxy.test:3128' === ( $direct_env['HTTPS_PROXY'] ?? '' ) && isset( $direct_env['PATH'] )
		);

		$state = Intelligence_Context_Bridge_Manager::start_bridge( $sc, $server_key, array( 'JWT_TOKEN' => $secret ) );
		bridge_auth_assert( 'bridge starts', is_array( $state ), (string) @file_get_contents( "{$state_dir}/mcp-bridge-{$server_key}.startup.log" ) );
		if ( ! is_array( $state ) ) {
			throw new RuntimeException( 'bridge did not start' );
		}
		$bridge_pid = (int) $state['pid'];
		$port       = (int) $state['port'];

		$all_args = (string) shell_exec( 'ps -axww -o args= 2>/dev/null' );
		bridge_auth_assert( 'process listing is observable', str_contains( $all_args, '--server-key=' . $server_key ) );
		bridge_auth_assert( 'no process argv contains the credential', ! str_contains( $all_args, $secret ) );
		bridge_auth_assert( 'no process argv contains the client auth token', ! str_contains( $all_args, (string) ( $state['authToken'] ?? 'missing' ) ) );
		bridge_auth_assert( 'no process argv contains the proxy URL', ! str_contains( $all_args, $proxy_secret ) );

		// `ps eww` appends the initial environment to the command for
		// processes the caller owns (macOS and Linux procps).
		$bridge_ps = (string) shell_exec( 'ps eww -o command= -p ' . $bridge_pid . ' 2>/dev/null' );
		bridge_auth_assert( 'bridge process is observable through ps eww', str_contains( $bridge_ps, '--server-key=' . $server_key ), $bridge_ps );
		if ( PHP_OS_FAMILY === 'Darwin' || str_contains( $bridge_ps, 'PATH=' ) ) {
			bridge_auth_assert( 'ps eww shows the bridge environment', str_contains( $bridge_ps, 'PATH=' ), $bridge_ps );
		}
		// Decode any base64 runs so an encoded copy of the credential counts too.
		$decoded_ps = $bridge_ps;
		if ( preg_match_all( '/[A-Za-z0-9+\/]{16,}={0,2}/', $bridge_ps, $runs ) ) {
			foreach ( $runs[0] as $run ) {
				$decoded_ps .= "\n" . (string) base64_decode( $run );
			}
		}
		bridge_auth_assert( 'bridge environment (ps eww) does not contain the credential, plain or encoded', ! str_contains( $decoded_ps, $secret ) );
		bridge_auth_assert( 'bridge environment (ps eww) does not contain the encoded child env', ! str_contains( $bridge_ps, 'INTELLIGENCE_BRIDGE_CHILD_ENV_B64_JSON' ) );
		$environ = @file_get_contents( "/proc/{$bridge_pid}/environ" );
		if ( is_string( $environ ) ) {
			bridge_auth_assert( '/proc environ is readable', str_contains( $environ, 'PATH=' ) );
			bridge_auth_assert( 'bridge /proc environ does not contain the credential', ! str_contains( $environ, $secret ) && ! str_contains( $environ, 'INTELLIGENCE_BRIDGE_CHILD_ENV_B64_JSON' ) );
		}

		echo "\n[2] owner-only state\n";
		clearstatcache();
		bridge_auth_assert( 'state directory is 0700', 0700 === ( fileperms( $state_dir ) & 0777 ), sprintf( '%o', fileperms( $state_dir ) & 0777 ) );
		bridge_auth_assert( 'state file is 0600', 0600 === ( fileperms( $state_file ) & 0777 ), sprintf( '%o', fileperms( $state_file ) & 0777 ) );
		bridge_auth_assert( 'state records a 256-bit client auth token', 1 === preg_match( '/^[a-f0-9]{64}$/', (string) ( $state['authToken'] ?? '' ) ) );
		bridge_auth_assert( 'state file does not contain the credential', ! str_contains( (string) file_get_contents( $state_file ), $secret ) );
		bridge_auth_assert( 'state file does not contain the proxy URL', ! str_contains( (string) file_get_contents( $state_file ), $proxy_secret ) );

		echo "\n[3] unauthenticated loopback clients are disconnected\n";
		$frames = array(
			'raw JSON-RPC request'  => '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' . "\n",
			'wrong auth token'      => json_encode( array( 'intelligence_bridge_auth' => str_repeat( 'a', 64 ) ) ) . "\n" . '{"jsonrpc":"2.0","id":1,"method":"tools/list"}' . "\n",
			'instance token as key' => json_encode( array( 'intelligence_bridge_auth' => (string) $state['instanceToken'] ) ) . "\n",
		);
		foreach ( $frames as $label => $frame ) {
			$socket = @stream_socket_client( "tcp://127.0.0.1:{$port}", $errno, $errstr, 1.0 );
			if ( ! is_resource( $socket ) ) {
				bridge_auth_assert( "{$label}: connects", false, $errstr );
				continue;
			}
			fwrite( $socket, $frame );
			stream_set_timeout( $socket, 3 );
			$reply = (string) stream_get_contents( $socket );
			$meta  = stream_get_meta_data( $socket );
			fclose( $socket );
			bridge_auth_assert( "{$label}: closed with no reply", '' === $reply && ! $meta['timed_out'], json_encode( array( $reply, $meta['timed_out'] ) ) );
		}
		$silent = @stream_socket_client( "tcp://127.0.0.1:{$port}", $errno, $errstr, 1.0 );
		if ( is_resource( $silent ) ) {
			stream_set_timeout( $silent, 8 );
			$started = microtime( true );
			$reply   = (string) stream_get_contents( $silent );
			fclose( $silent );
			bridge_auth_assert( 'silent client is closed after the auth window', '' === $reply && microtime( true ) - $started < 7.5 );
		}
		usleep( 300000 );
		bridge_auth_assert( 'no upstream server was spawned for unauthenticated clients', ! file_exists( $marker ) );
		bridge_auth_assert( 'bridge remains live after rejecting clients', null !== Intelligence_Context_Bridge_Manager::get_bridge_state( $server_key ) );

		echo "\n[4] the authenticated transport reaches the upstream\n";
		$transport = new Intelligence_Tcp_Transport( '127.0.0.1', $port, 2.0, (string) $state['authToken'] );
		$transport->connect();
		$transport->send( '{"jsonrpc":"2.0","id":7,"method":"tools/list"}' );
		$response = json_decode( (string) $transport->receive( 10.0 ), true );
		$transport->disconnect();
		bridge_auth_assert( 'authenticated client receives the upstream reply', 7 === ( $response['id'] ?? null ), json_encode( $response ) );
		bridge_auth_assert( 'upstream received the credential through its environment', true === ( $response['result']['credential'] ?? null ), json_encode( $response ) );
		bridge_auth_assert( 'upstream received the configured proxy', true === ( $response['result']['proxy'] ?? null ), json_encode( $response ) );
		bridge_auth_assert( 'startup log does not echo the credential', ! str_contains( (string) @file_get_contents( "{$state_dir}/mcp-bridge-{$server_key}.startup.log" ), $secret ) );
	} catch ( \Throwable $error ) {
		bridge_auth_assert( 'smoke completes', false, $error->getMessage() );
	} finally {
		$current = Intelligence_Context_Bridge_Manager::get_bridge_state( $server_key );
		if ( is_array( $current ) ) {
			$method = new \ReflectionMethod( 'Intelligence_Context_Bridge_Manager', 'terminate_owned_bridge' );
			$method->invoke( null, (int) $current['pid'], $server_key, (string) $current['instanceToken'] );
		}
	}

	echo "\nBridge client auth smoke: {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
