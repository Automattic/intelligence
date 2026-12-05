<?php
/**
 * Multi-tool providers run one lane per search tool.
 *
 * Run: php tests/search/tool-lanes-smoke.php
 */

namespace Automattic\PhpMcpClient\Client {
	class McpClient {}
}

namespace {
	define( 'ABSPATH', __DIR__ );

	$GLOBALS['tool_lanes_catalogues'] = array();

	class Intelligence_Context_Client {
		public static array $calls = array();

		public static function connect( callable $callback, string $agent = '', string $server = '', float $timeout = 0.0 ): array {
			unset( $agent, $timeout );
			return $callback( new \Automattic\PhpMcpClient\Client\McpClient(), array( 'github' ), $server );
		}

		public static function load_provider( $client, $provider, $timeout, $retries, $agent, $server ): array {
			unset( $client, $timeout, $retries );
			$GLOBALS['tool_lanes_catalogues'][ "$agent|$server|$provider" ] = array(
				array( 'name' => 'search-code' ),
				array( 'name' => 'search-issues' ),
			);
			return $GLOBALS['tool_lanes_catalogues'][ "$agent|$server|$provider" ];
		}

		public static function cached_provider_tools( string $provider, string $agent = '', string $server = '' ): array {
			return $GLOBALS['tool_lanes_catalogues'][ "$agent|$server|$provider" ] ?? array();
		}

		public static function execute_tool_result( $client, $provider, $tool, $params ): array {
			unset( $client, $provider, $params );
			self::$calls[] = $tool;
			return array( 'success' => true, 'text' => wp_json_encode_stub( array( 'items' => array( array( 'id' => $tool . '-1' ) ) ) ) );
		}
	}

	function wp_json_encode_stub( array $value ): string { return (string) json_encode( $value ); }

	class Intelligence_Provider_Tool_Resolver {
		public const INTENT_SEARCH = 'search';
		public static function pick( array $tools, string $intent ): array { unset( $intent ); return $tools; }
		public static function build_params( array $tool, string $intent, array $input ): array { unset( $tool, $intent ); return array( 'query' => $input['query'] ); }
		public static function pagination_spec( array $tool ): array { unset( $tool ); return array(); }
	}

	class Intelligence_Search_Operator_Translator {
		public static function apply( $provider, $query, $operators, $context = array() ): array { unset( $provider, $operators, $context ); return array( 'query' => $query, 'consumed' => array(), 'extra' => array(), 'had_match' => false ); }
		public static function unmatched( $operators, $consumed ): array { unset( $operators, $consumed ); return array(); }
		public static function scope_exclusions( string $provider, string $server_key, string $tool_name ): array { unset( $provider, $server_key, $tool_name ); return array(); }
	}

	class Intelligence_Search_Normalizer {
		public static function normalize_with_diagnostics( $raw, $source, $label ): array {
			unset( $label );
			$results = array();
			foreach ( (array) ( json_decode( $raw, true )['items'] ?? array() ) as $item ) {
				$results[] = array( 'id' => (string) $item['id'], 'title' => (string) $item['id'], 'url' => 'https://example.test/' . $item['id'], 'source_type' => $source );
			}
			return array( 'results' => $results, 'diagnostics' => array() );
		}
	}

	require_once __DIR__ . '/../../inc/class-intelligence-provider-diagnostics.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-search-remote.php';

	$failures = 0;
	$assert   = static function ( bool $ok, string $name ) use ( &$failures ): void {
		echo ( $ok ? '  PASS ' : '  FAIL ' ) . $name . "\n";
		$failures += $ok ? 0 : 1;
	};
	$split = new ReflectionMethod( Intelligence_Search_Remote::class, 'split_tool_lanes' );
	$merge = new ReflectionMethod( Intelligence_Search_Remote::class, 'merge_tool_lanes' );

	$targets = array(
		array( 'server' => 'one', 'provider' => 'github' ),
		array( 'server' => 'one', 'provider' => 'slack' ),
		array( 'server' => 'two', 'provider' => '' ),
	);
	$assert( $targets === $split->invoke( null, $targets, '' ), 'a provider not yet loaded runs as a single lane' );

	Intelligence_Search_Remote::search( 'needle', array( 'providers' => array( 'github' ), 'server_key' => 'one' ) );
	$assert( array( 'search-code', 'search-issues' ) === Intelligence_Context_Client::$calls, 'a single lane runs every search tool' );

	$planned = array_map( static fn( array $t ): string => $t['server'] . '/' . $t['provider'] . '/' . ( $t['tool'] ?? '' ), $split->invoke( null, $targets, '' ) );
	$assert( array( 'one/github/search-code', 'one/github/search-issues', 'one/slack/', 'two//' ) === $planned, 'a loaded multi-tool provider splits into one lane per search tool' );

	Intelligence_Context_Client::$calls = array();
	$lane = Intelligence_Search_Remote::search( 'needle', array( 'providers' => array( 'github' ), 'server_key' => 'one', 'tools' => array( 'search-issues' ) ) );
	$assert( array( 'search-issues' ) === Intelligence_Context_Client::$calls && 1 === count( $lane['results'] ), 'a tool lane calls only its own tool' );

	$merged = $merge->invoke(
		null,
		'github',
		array(
			'search-code'   => array(
				'results' => array( array( 'id' => 'c1', 'url' => 'https://example.test/c1' ), array( 'id' => 'c2', 'url' => 'https://example.test/c2' ) ),
				'stats'   => array( 'github' => array( 'count' => 2, 'error' => '', 'server' => 'one', 'tools' => array( 'search-code' => array( 'count' => 2 ) ) ) ),
			),
			'search-issues' => array(
				'results' => array(),
				'stats'   => array( 'github' => array( 'count' => 0, 'error' => 'Request 4 timed out', 'server' => 'one', 'failure_class' => 'timeout_budget', 'timed_out' => true, 'tools' => array( 'search-issues' => array( 'count' => 0, 'timed_out' => true ) ) ) ),
			),
			'search-pull-requests' => array(
				'results' => array( array( 'id' => 'p1', 'url' => 'https://example.test/p1' ) ),
				'stats'   => array( 'github' => array( 'count' => 1, 'error' => '', 'server' => 'one', 'tools' => array( 'search-pull-requests' => array( 'count' => 1 ) ) ) ),
			),
		),
		2
	);
	$stat = $merged['stats']['github'];
	$assert( array( 'c1', 'p1' ) === array_column( $merged['results'], 'id' ), 'merged lanes interleave across tools within the per-source cap' );
	$assert( 2 === $stat['count'] && true === ( $stat['partial'] ?? false ) && true === ( $stat['timed_out'] ?? false ) && 'timeout_budget' === ( $stat['failure_class'] ?? '' ), 'one stat per provider carries the count and the failed tool' );
	$assert( array( 'search-code', 'search-issues', 'search-pull-requests' ) === array_keys( $stat['tools'] ), 'every tool outcome is reported' );

	echo "\nTool lanes smoke: " . ( 0 === $failures ? 'all passed' : "{$failures} failed" ) . "\n";
	exit( $failures > 0 ? 1 : 0 );
}
