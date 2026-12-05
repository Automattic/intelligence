<?php
/**
 * Proves explicit provider routing uses a unique configured owner only.
 *
 * Run: php tests/search/unique-owner-routing-smoke.php
 */

namespace Automattic\PhpMcpClient\Client {
	class McpClient {}
}

namespace {
	define( 'ABSPATH', __DIR__ );

	class Intelligence_Context_Client {
		public static array $servers = array();
		public static int $connect_calls = 0;
		public static int $connect_all_calls = 0;

		public static function all_server_configs( string $agent = '' ): array {
			unset( $agent );
			return array_map( static fn( array $config ): array => $config + array( 'load_provider_tool' => 'load-provider' ), self::$servers );
		}

		public static function serves_provider_search( array $sc ): bool { return '' !== (string) ( $sc['load_provider_tool'] ?? '' ); }

		public static function connect( callable $callback, string $agent = '', string $server = '', float $timeout = 0.0 ): array {
			unset( $agent, $timeout );
			++self::$connect_calls;
			return $callback( new \Automattic\PhpMcpClient\Client\McpClient(), array( 'zendesk' ) );
		}

		public static function connect_all( callable $callback, string $agent = '', string $server = '', float $per_server_timeout = 0.0, float $total_timeout = 0.0 ): array {
			unset( $agent, $server, $per_server_timeout, $total_timeout );
			++self::$connect_all_calls;
			$outcome = $callback( new \Automattic\PhpMcpClient\Client\McpClient(), array( 'zendesk' ), 'fallback' );
			return array( 'success' => true, 'servers' => array( 'fallback' => array( 'success' => true ) ), 'results' => array( 'fallback' => $outcome ) );
		}

		public static function load_provider( $client, $provider, $timeout, $retries, $agent, $server ): array {
			unset( $client, $provider, $timeout, $retries, $agent, $server );
			return array( array( 'name' => 'search', 'inputSchema' => array( 'properties' => array( 'query' => array( 'type' => 'string' ) ) ) ) );
		}

		public static function execute_tool_result( $client, $provider, $tool, $params ): array {
			unset( $client, $provider, $tool, $params );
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

	function assert_routing( array $servers, int $expected_connect, int $expected_connect_all, string $message, array &$failures ): void {
		Intelligence_Context_Client::$servers = $servers;
		Intelligence_Context_Client::$connect_calls = 0;
		Intelligence_Context_Client::$connect_all_calls = 0;
		Intelligence_Search_Remote::search( 'needle', array( 'providers' => array( 'zendesk' ) ) );
		if ( $expected_connect !== Intelligence_Context_Client::$connect_calls || $expected_connect_all !== Intelligence_Context_Client::$connect_all_calls ) {
			$failures[] = $message;
		}
	}

	$failures = array();
	assert_routing( array( 'owner' => array( 'providers' => array( 'zendesk' ) ), 'other' => array( 'providers' => array( 'github' ) ) ), 1, 0, 'unique configured owner must use connect()', $failures );
	assert_routing( array( 'one' => array( 'providers' => array( 'github' ) ), 'two' => array( 'providers' => array( 'slack' ) ) ), 0, 1, 'unknown ownership must use connect_all()', $failures );
	assert_routing( array( 'one' => array( 'providers' => array( 'zendesk' ) ), 'two' => array( 'providers' => array( 'zendesk' ) ) ), 0, 1, 'ambiguous ownership must use connect_all()', $failures );

	if ( ! empty( $failures ) ) { fwrite( STDERR, "Unique-owner routing smoke failed:\n- " . implode( "\n- ", $failures ) . "\n" ); exit( 1 ); }
	echo "Unique-owner routing smoke passed.\n";
}
