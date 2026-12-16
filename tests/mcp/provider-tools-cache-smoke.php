<?php
/**
 * A provider's tool catalogue is loaded once and reused until an execution fails.
 *
 * Run: php tests/mcp/provider-tools-cache-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace Automattic\PhpMcpClient\Client {
	class McpClient {
		public array $calls        = array();
		public bool $failing       = false;
		public bool $load_failing  = false;
		public array $enum         = array( 'github', 'slack' );

		public function listTools( ?string $cursor = null, float $timeout = 30.0 ): array {
			unset( $cursor, $timeout );
			$this->calls[] = 'tools/list';
			return array(
				'tools' => array(
					array(
						'name'        => 'load-provider',
						'inputSchema' => array( 'properties' => array( 'provider' => array( 'enum' => $this->enum ) ) ),
					),
				),
			);
		}

		public function callTool( string $tool_name, array $args, float $timeout = 30.0 ): array {
			unset( $timeout );
			$this->calls[] = $tool_name . ':' . ( $args['provider'] ?? '' );
			if ( 'load-provider' === $tool_name && $this->load_failing ) {
				return array( 'isError' => true, 'content' => array( array( 'type' => 'text', 'text' => 'Unknown provider' ) ) );
			}
			if ( 'load-provider' === $tool_name ) {
				return array( 'content' => array( array( 'type' => 'text', 'text' => '{"tools":[{"name":"search","parameters":{"query":{"type":"string","required":true}}}]}' ) ) );
			}
			if ( $this->failing ) {
				return array( 'isError' => true, 'content' => array( array( 'type' => 'text', 'text' => 'Unknown tool search' ) ) );
			}
			return array( 'content' => array( array( 'type' => 'text', 'text' => '{"items":[]}' ) ) );
		}
	}

	class ClientCapabilities {}
}

namespace Automattic\PhpMcpClient\Transport {
	class StdioTransport {}
}

namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'INTELLIGENCE_VERSION', 'test' );

	$GLOBALS['cache_smoke_transients'] = array();
	function get_transient( string $key ) { return $GLOBALS['cache_smoke_transients'][ $key ] ?? false; }
	function set_transient( string $key, $value, int $ttl = 0 ): bool { unset( $ttl ); $GLOBALS['cache_smoke_transients'][ $key ] = $value; return true; }
	function delete_transient( string $key ): bool { unset( $GLOBALS['cache_smoke_transients'][ $key ] ); return true; }

	class Intelligence_Config {
		public static function allows_privileged_servers( string $agent_slug = '' ): bool {
			unset( $agent_slug );
			return true;
		}
		public static array $servers = array(
			'test' => array(
				'command'            => 'test',
				'load_provider_tool' => 'load-provider',
				'execute_tool_tool'  => 'execute-tool',
			),
		);

		public static function get( string $agent_slug = '' ): array {
			unset( $agent_slug );
			return array( 'context_servers' => self::$servers );
		}
	}

	require_once __DIR__ . '/../../inc/class-intelligence-context-client.php';

	$failures = 0;
	$assert   = static function ( bool $ok, string $name ) use ( &$failures ): void {
		echo ( $ok ? '  ok    ' : '  FAIL  ' ) . $name . "\n";
		$failures += $ok ? 0 : 1;
	};
	$loads = static fn( \Automattic\PhpMcpClient\Client\McpClient $c ): int => count( array_filter( $c->calls, static fn( string $call ): bool => str_starts_with( $call, 'load-provider:' ) ) );

	$client = new \Automattic\PhpMcpClient\Client\McpClient();
	$first  = Intelligence_Context_Client::load_provider( $client, 'github', 5.0, 0, 'agent', 'test' );
	$second = Intelligence_Context_Client::load_provider( $client, 'github', 5.0, 0, 'agent', 'test' );
	$assert( 1 === $loads( $client ) && $first === $second && 'search' === ( $second[0]['name'] ?? '' ), 'a second load reuses the catalogue without a round trip' );
	$assert( $first === Intelligence_Context_Client::cached_provider_tools( 'github', 'agent', 'test' ), 'the cached catalogue is readable for lane planning' );

	Intelligence_Context_Client::load_provider( $client, 'slack', 5.0, 0, 'agent', 'test' );
	$assert( 2 === $loads( $client ), 'each provider keeps its own catalogue' );

	Intelligence_Context_Client::execute_tool_result( $client, 'github', 'search', array( 'query' => 'x' ), 5.0, 'agent', 'test' );
	$assert( ! empty( Intelligence_Context_Client::cached_provider_tools( 'github', 'agent', 'test' ) ), 'a successful execution keeps the catalogue' );

	$client->failing = true;
	Intelligence_Context_Client::execute_tool_result( $client, 'github', 'search', array( 'query' => 'x' ), 5.0, 'agent', 'test' );
	$assert( array() === Intelligence_Context_Client::cached_provider_tools( 'github', 'agent', 'test' ), 'a failed execution drops the catalogue' );
	Intelligence_Context_Client::load_provider( $client, 'github', 5.0, 0, 'agent', 'test' );
	$assert( 3 === $loads( $client ), 'the next load fetches a fresh catalogue' );

	Intelligence_Config::$servers['test']['args'] = array( '--changed' );
	Intelligence_Context_Client::load_provider( $client, 'slack', 5.0, 0, 'agent', 'test' );
	$assert( 4 === $loads( $client ), 'a changed server configuration loads afresh' );

	// Provider discovery: the server's tools/list round trip.
	$discover = new ReflectionMethod( Intelligence_Context_Client::class, 'discover_providers_when_ready' );
	$lists    = static fn( \Automattic\PhpMcpClient\Client\McpClient $c ): int => count( array_filter( $c->calls, static fn( string $call ): bool => 'tools/list' === $call ) );
	$sc       = Intelligence_Context_Client::server_config( 'agent', 'test' );
	$key      = Intelligence_Context_Client::connection_cache_key( 'test', 'agent', $sc );
	$client   = new \Automattic\PhpMcpClient\Client\McpClient();

	$first  = $discover->invoke( null, $client, $sc, $key, 5.0 );
	$second = $discover->invoke( null, $client, $sc, $key, 5.0 );
	$assert( 1 === $lists( $client ) && array( 'github', 'slack' ) === $second['providers'] && $first['diagnostics'] === $second['diagnostics'], 'a second connection reuses the healthy provider discovery without listing tools' );

	$discover->invoke( null, $client, $sc, $key . '-other-token', 5.0 );
	$assert( 2 === $lists( $client ), 'another credential discovers its own providers' );

	$client->load_failing = true;
	Intelligence_Context_Client::load_provider( $client, 'gone', 5.0, 0, 'agent', 'test' );
	$client->load_failing = false;
	$client->enum         = array( 'github', 'slack', 'linear' );
	$fresh                = $discover->invoke( null, $client, $sc, $key, 5.0 );
	$assert( 3 === $lists( $client ) && in_array( 'linear', $fresh['providers'], true ), 'a failed provider load drops the discovery, and the next connection sees the current providers' );

	$direct = $discover->invoke( null, $client, array( 'load_provider_tool' => '' ) + $sc, $key, 5.0 );
	$assert( 3 === $lists( $client ) && array() === $direct['providers'] && 'not_applicable' === ( $direct['diagnostics']['status'] ?? '' ), 'a server without a load-provider tool connects without listing tools' );

	echo "\nProvider tools cache smoke: " . ( 0 === $failures ? 'all passed' : "{$failures} failed" ) . "\n";
	exit( $failures > 0 ? 1 : 0 );
}
