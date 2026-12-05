<?php
/**
 * Proves scoped provider searches avoid unrelated server health checks.
 *
 * Run: php tests/search/scoped-provider-execution-plan-smoke.php
 */

namespace Automattic\PhpMcpClient\Client {
	class McpClient {}
}

namespace {
	define( 'ABSPATH', __DIR__ );

	class Intelligence_Context_Client {
		public static array $servers = array(
			'alpha-server'     => array( 'providers' => array( 'alpha' ), 'search_provider_aliases' => array( 'blog' => 'alpha' ) ),
			'beta-server'      => array( 'providers' => array( 'beta' ) ),
			'unrelated-server' => array( 'providers' => array( 'unrelated' ) ),
		);
		public static array $health_checks = array();
		public static array $executions = array();

		public static function all_server_configs( string $agent = '' ): array {
			unset( $agent );
			return array_map( static fn( array $config ): array => $config + array( 'load_provider_tool' => 'load-provider' ), self::$servers );
		}

		public static function serves_provider_search( array $sc ): bool { return '' !== (string) ( $sc['load_provider_tool'] ?? '' ); }

		public static function connect( callable $callback, string $agent = '', string $server = '', float $timeout = 0.0 ): array {
			unset( $agent, $timeout );
			self::$health_checks[] = $server;
			return $callback( new \Automattic\PhpMcpClient\Client\McpClient(), self::$servers[ $server ]['providers'], $server );
		}

		public static function connect_all( callable $callback, string $agent = '', string $server = '', float $per_server_timeout = 0.0, float $total_timeout = 0.0, array $server_keys = array() ): array {
			unset( $agent, $server, $per_server_timeout, $total_timeout );
			$results = array();
			$statuses = array();
			foreach ( $server_keys as $key ) {
				self::$health_checks[] = $key;
				if ( 'unrelated-server' === $key ) {
					$results[ $key ] = array( 'success' => false, 'error' => 'Unrelated server health check failed.' );
					$statuses[ $key ] = array( 'success' => false, 'error' => 'Unrelated server health check failed.' );
					continue;
				}
				$results[ $key ] = $callback( new \Automattic\PhpMcpClient\Client\McpClient(), self::$servers[ $key ]['providers'], $key );
				$statuses[ $key ] = array( 'success' => true );
			}
			return array( 'success' => true, 'servers' => $statuses, 'results' => $results );
		}

		public static function load_provider( $client, $provider, $timeout, $retries, $agent, $server ): array {
			unset( $client, $timeout, $retries, $agent, $server );
			return array( array( 'name' => 'search', 'inputSchema' => array( 'properties' => array( 'query' => array( 'type' => 'string' ) ) ) ) );
		}

		public static function execute_tool_result( $client, $provider, $tool, $params, $timeout, $agent, $server ): array {
			unset( $client, $tool, $params, $timeout, $agent );
			self::$executions[] = array( $server, $provider );
			return array( 'success' => true, 'text' => '{"items":[]}' );
		}
	}

	class Intelligence_Provider_Tool_Resolver {
		public const INTENT_SEARCH = 'search';
		public static function pick( array $tools, string $intent ): array { unset( $intent ); return $tools; }
		public static function build_params( array $tool, string $intent, array $input ): array { unset( $tool, $intent ); return array( 'query' => $input['query'] ); }
	}

	class Intelligence_Search_Operator_Translator {
		public static function apply( $provider, $query, $operators, $context = array() ): array { unset( $provider, $operators, $context ); return array( 'query' => $query, 'consumed' => array(), 'extra' => array(), 'had_match' => false ); }
		public static function unmatched( $operators, $consumed ): array { unset( $operators, $consumed ); return array(); }
		public static function scope_exclusions( string $provider, string $server_key, string $tool_name ): array { unset( $provider, $server_key, $tool_name ); return array(); }
	}

	class Intelligence_Search_Normalizer {
		public static function normalize_with_diagnostics( $raw, $source, $label ): array { unset( $raw, $source, $label ); return array( 'results' => array(), 'diagnostics' => array() ); }
	}

	require_once __DIR__ . '/../../inc/class-intelligence-source-inventory.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-search-remote.php';

	$failures = array();
	$assert = static function ( bool $condition, string $message ) use ( &$failures ): void {
		if ( ! $condition ) {
			$failures[] = $message;
		}
	};

	$result = Intelligence_Search_Remote::search( 'roadmap', array( 'providers' => array( 'alpha', 'beta' ) ) );
	$assert( array( 'alpha-server', 'beta-server' ) === Intelligence_Context_Client::$health_checks, 'explicit providers check only their configured servers before execution' );
	$assert( array( array( 'alpha-server', 'alpha' ), array( 'beta-server', 'beta' ) ) === Intelligence_Context_Client::$executions, 'explicit providers execute only on their configured servers' );
	$assert( ! isset( $result['stats']['unrelated-server:status'] ), 'failing unrelated server does not pollute scoped diagnostics' );
	$assert( ! in_array( 'unrelated-server', Intelligence_Context_Client::$health_checks, true ), 'failing unrelated server cannot consume the scoped search budget' );

	foreach ( array( 'alpha', 'beta' ) as $provider ) {
		Intelligence_Context_Client::$health_checks = array();
		Intelligence_Context_Client::$executions    = array();
		$single = Intelligence_Search_Remote::search( 'roadmap', array( 'providers' => array( $provider ) ) );
		$assert( array( $provider . '-server' ) === Intelligence_Context_Client::$health_checks, "--in={$provider} skips unrelated health checks" );
		$assert( ! isset( $single['stats']['unrelated-server:status'] ), "--in={$provider} omits unrelated diagnostics" );
	}

	Intelligence_Context_Client::$health_checks = array();
	Intelligence_Context_Client::$executions    = array();
	$aliased = Intelligence_Search_Remote::search( 'roadmap', array( 'providers' => array( 'blog' ), 'server_key' => 'alpha-server' ) );
	$assert( array( 'alpha-server' ) === Intelligence_Context_Client::$health_checks, 'explicit server resolves its configured search scope before dispatch' );
	$assert( array( array( 'alpha-server', 'alpha' ) ) === Intelligence_Context_Client::$executions, 'explicit server dispatches the native provider for an aliased scope' );
	$assert( ! isset( $aliased['stats']['blog'] ), 'native-provider availability does not produce a false unmatched scope diagnostic' );
	$assert( array( 'blog' ) === ( $aliased['stats']['alpha']['requested_scopes'] ?? array() ), 'search stats retain requested scope provenance beside the native provider' );

	if ( ! empty( $failures ) ) {
		fwrite( STDERR, "Scoped provider execution plan smoke failed:\n- " . implode( "\n- ", $failures ) . "\n" );
		exit( 1 );
	}

	echo "Scoped provider execution plan smoke passed.\n";
}
