<?php
/**
 * Concurrent lanes on one server share one MCP session.
 *
 * Pool fibers connect to the same context server through the real bridge,
 * McpClient and TCP transport. The fake server answers each tools/call after
 * a delay and records which server process served it and how many calls
 * were in flight at once.
 *
 * Run:
 *   php tests/mcp/shared-session-lanes-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace {
	require_once __DIR__ . '/../includes/class-intelligence-test-process-group.php';

	if ( ! Intelligence_Test_Process_Group::claim() ) {
		echo "  (skipping shared session lanes smoke: POSIX process-group control unavailable)\n";
		exit( 0 );
	}
	if ( '' === trim( (string) shell_exec( 'command -v node 2>/dev/null' ) ) ) {
		echo "  (skipping shared session lanes smoke: node unavailable)\n";
		exit( 0 );
	}

	$state_dir = sys_get_temp_dir() . '/intelligence-shared-session-' . getmypid();
	@mkdir( $state_dir, 0777, true );
	Intelligence_Test_Process_Group::register_temporary_directory( $state_dir );
	$calls_log = $state_dir . '/calls.log';

	$server = $state_dir . '/fake-server.mjs';
	file_put_contents(
		$server,
		<<<'JS'
import { appendFileSync } from 'node:fs';
const log = process.argv[2];
let buffer = '';
let inflight = 0;
const reply = message => process.stdout.write(JSON.stringify(message) + '\n');
process.stdin.on('data', chunk => {
	buffer += chunk;
	let newline;
	while ((newline = buffer.indexOf('\n')) !== -1) {
		const line = buffer.slice(0, newline);
		buffer = buffer.slice(newline + 1);
		if (!line.trim()) continue;
		const msg = JSON.parse(line);
		if (msg.id === undefined) continue;
		if (msg.method === 'initialize') {
			reply({ jsonrpc: '2.0', id: msg.id, result: { protocolVersion: msg.params.protocolVersion, capabilities: { tools: {} }, serverInfo: { name: 'fake', version: '1' } } });
		} else if (msg.method === 'tools/list') {
			reply({ jsonrpc: '2.0', id: msg.id, result: { tools: [
				{ name: 'load-provider', inputSchema: { type: 'object', properties: { provider: { type: 'string', enum: ['lane'] } } } },
				{ name: 'echo', inputSchema: { type: 'object', properties: {} } },
			] } });
		} else if (msg.method === 'tools/call') {
			inflight++;
			appendFileSync(log, JSON.stringify({ pid: process.pid, inflight }) + '\n');
			setTimeout(() => {
				inflight--;
				reply({ jsonrpc: '2.0', id: msg.id, result: { content: [{ type: 'text', text: String(msg.params.arguments.lane) }] } });
			}, 400);
		} else {
			reply({ jsonrpc: '2.0', id: msg.id, result: {} });
		}
	}
});
JS
	);

	define( 'ABSPATH', __DIR__ );
	define( 'INTELLIGENCE_VERSION', 'test' );
	putenv( 'INTELLIGENCE_SHARED_SESSION_STATE_DIR=' . $state_dir );

	function apply_filters( $hook, $value ) {
		if ( 'intelligence_bridge_state_dir' === $hook ) {
			return getenv( 'INTELLIGENCE_SHARED_SESSION_STATE_DIR' );
		}
		return $value;
	}

	class Intelligence_Environment {
		public static function has_shell(): bool {
			return true;
		}

		public static function is_studio(): bool {
			return false;
		}
	}

	class Intelligence_Config {
		public static function allows_privileged_servers( string $agent_slug = '' ): bool {
			unset( $agent_slug );
			return true;
		}
		public static array $server = array();

		public static function get( string $agent_slug = '' ): array {
			unset( $agent_slug );
			return array( 'context_servers' => array( 'fake' => self::$server ) );
		}
	}

	Intelligence_Config::$server = array(
		'command'            => 'node',
		'args'               => array( $server, $calls_log ),
		'proxy'              => array(),
		'server_label'       => 'Fake MCP',
		'load_provider_tool' => 'load-provider',
	);

	require_once __DIR__ . '/../../vendor/autoload.php';
	require_once __DIR__ . '/../../inc/class-intelligence-context-client.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-search-remote-concurrency.php';

	$pass = 0;
	$fail = 0;
	function shared_session_assert( string $label, bool $condition, string $detail = '' ): void {
		global $pass, $fail;
		if ( $condition ) {
			++$pass;
			echo "  ok  {$label}\n";
			return;
		}
		++$fail;
		echo "  FAIL  {$label}" . ( '' === $detail ? '' : ": {$detail}" ) . "\n";
	}

	$lanes = 6;
	echo "[1] {$lanes} concurrent lanes on one server\n";
	$pool = Intelligence_Search_Remote_Concurrency::run(
		range( 1, $lanes ),
		static function ( int $lane ): array {
			return Intelligence_Context_Client::connect(
				static function ( $client ) use ( $lane ): array {
					$result = $client->callTool( 'echo', array( 'lane' => $lane ), 10.0 );
					return array(
						'success' => true,
						'lane'    => (string) ( $result['content'][0]['text'] ?? '' ),
					);
				},
				'test',
				'fake',
				30.0
			);
		},
		array( 'cap' => $lanes )
	);

	$answers = array();
	foreach ( $pool['completed'] as $done ) {
		$answers[ (int) $done['target'] ] = (string) ( $done['result']['lane'] ?? ( $done['result']['error'] ?? '' ) );
	}
	ksort( $answers );
	$expected = array();
	foreach ( range( 1, $lanes ) as $lane ) {
		$expected[ $lane ] = (string) $lane;
	}
	shared_session_assert( 'every lane receives its own response', $expected === $answers, json_encode( $answers ) );

	$calls = array_values( array_filter( array_map( static fn( $line ) => json_decode( $line, true ), (array) @file( $calls_log, FILE_IGNORE_NEW_LINES ) ) ) );
	$pids  = array_values( array_unique( array_column( $calls, 'pid' ) ) );
	shared_session_assert( 'every call reached the server', $lanes === count( $calls ), count( $calls ) . ' calls' );
	shared_session_assert( 'all lanes share one server session', 1 === count( $pids ), count( $pids ) . ' sessions' );
	shared_session_assert(
		'all calls are in flight on that session at once',
		$lanes === max( array_merge( array( 0 ), array_column( $calls, 'inflight' ) ) ),
		'max in flight ' . max( array_merge( array( 0 ), array_column( $calls, 'inflight' ) ) )
	);

	echo "\n{$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
