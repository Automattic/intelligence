<?php
/**
 * Proves read dispatch uses unique configured provider ownership.
 *
 * Run: php tests/read/unique-owner-routing-smoke.php
 */

namespace Automattic\PhpMcpClient\Client {
	class McpClient {}
}

namespace {
	define( 'ABSPATH', __DIR__ );
	$GLOBALS['intelligence_read_owner_filters'] = array();

	function add_filter( string $hook, callable $callback ): void {
		$GLOBALS['intelligence_read_owner_filters'][ $hook ][] = $callback;
	}

	function apply_filters( string $hook, $value ) {
		foreach ( $GLOBALS['intelligence_read_owner_filters'][ $hook ] ?? array() as $callback ) {
			$value = $callback( $value );
		}
		return $value;
	}

	function wp_json_encode( $value ): string {
		return json_encode( $value );
	}

	class Intelligence_Context_Client {
		public static array $servers = array(
			'example'    => array( 'provider_owners' => array( 'jenkins' ) ),
			'analytics' => array( 'provider_owners' => array( 'analytics' ) ),
		);
		public static array $calls   = array();

		public static function all_server_configs( string $agent_slug = '' ): array {
			unset( $agent_slug );
			return self::$servers;
		}

		public static function context_provider( string $provider, string $agent_slug = '', string $server_key = '' ): string {
			unset( $agent_slug, $server_key );
			return $provider;
		}

		public static function connect( callable $callback, string $agent_slug = '', string $server_key = '' ): array {
			unset( $agent_slug );
			self::$calls[] = array( 'connect', $server_key );
			return $callback( new \Automattic\PhpMcpClient\Client\McpClient(), array( 'jenkins' ), $server_key );
		}

		public static function connect_all( callable $callback, string $agent_slug = '' ): array {
			unset( $callback, $agent_slug );
			self::$calls[] = array( 'connect_all' );
			return array( 'success' => false, 'error' => 'Unrelated provider HTTP 401.' );
		}

		public static function load_provider( $client, string $provider, float $timeout = 0.0, int $retries = 0, string $agent_slug = '', string $server_key = '' ): array {
			unset( $client, $provider, $timeout, $retries, $agent_slug, $server_key );
			return array(
				array(
					'name'        => 'build',
					'annotations' => array( 'readOnlyHint' => true ),
					'inputSchema' => array( 'properties' => array( 'build_id' => array( 'type' => 'integer' ) ) ),
				),
			);
		}

		public static function execute_tool( $client, string $provider, string $tool, array $params, float $timeout = 0.0, string $agent_slug = '', string $server_key = '' ): string {
			unset( $client, $timeout, $agent_slug );
			self::$calls[] = array( 'execute', $server_key, $provider, $tool, $params );
			return wp_json_encode( array( 'title' => 'Jenkins build', 'text' => 'Build summary' ) );
		}
	}

	require_once __DIR__ . '/../../inc/class-intelligence-source-inventory.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-provider-tool-resolver.php';
	require_once __DIR__ . '/../../inc/class-intelligence-mcp-response.php';
	require_once __DIR__ . '/../../inc/read/class-intelligence-read-envelope.php';
	require_once __DIR__ . '/../../inc/read/class-intelligence-read-hydration.php';
	require_once __DIR__ . '/../../inc/read/class-intelligence-read-ref-parser.php';
	require_once __DIR__ . '/../../inc/read/class-intelligence-read-url-matchers.php';
	require_once __DIR__ . '/../../inc/read/class-intelligence-read-remote.php';
	require_once __DIR__ . '/../../inc/read/class-intelligence-read.php';

	add_filter(
		'intelligence_read_resolvers',
		static function ( array $declarations ): array {
			$declarations[] = array(
				'provider'  => 'jenkins',
				'resolvers' => array(
					array(
						'pattern' => '~^https?://jenkins\.example\.test/viewLog\.html\?(?:[^#&]*&)*buildId=(?<build_id>\d+)(?:&[^#]*)?$~i',
						'intent'  => Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_ID,
						'tool'    => 'build',
						'id'      => '$build_id',
						'params'  => array( 'build_id' => '$build_id' ),
					),
				),
			);
			return $declarations;
		}
	);

	function intelligence_read_owner_assert( bool $condition, string $message ): void {
		if ( ! $condition ) {
			fwrite( STDERR, "FAIL: {$message}\n" );
			exit( 1 );
		}
		echo "PASS: {$message}\n";
	}

	$source_id = Intelligence_Read::run( array( 'ref' => 'jenkins:12345' ) );
	intelligence_read_owner_assert( ! empty( $source_id['success'] ), 'source-qualified Jenkins ref succeeds' );
	intelligence_read_owner_assert( array( array( 'connect', 'example' ), array( 'execute', 'example', 'jenkins', 'build', array( 'build_id' => '12345' ) ) ) === Intelligence_Context_Client::$calls, 'unique owner routes only to example and never probes other servers' );

	Intelligence_Context_Client::$calls = array();
	$url                                = Intelligence_Read::run( array( 'ref' => 'https://jenkins.example.test/viewLog.html?accessToken=ignored&buildId=12345&tab=buildLog' ) );
	intelligence_read_owner_assert( ! empty( $url['success'] ), 'Jenkins viewLog URL succeeds' );
	intelligence_read_owner_assert( array( 'execute', 'example', 'jenkins', 'build', array( 'build_id' => '12345' ) ) === ( Intelligence_Context_Client::$calls[1] ?? array() ), 'Jenkins URL retains its target provider and build id' );

	echo "Unique-owner read routing smoke passed.\n";
}
