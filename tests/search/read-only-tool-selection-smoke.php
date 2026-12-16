<?php
/**
 * Read and search lanes only auto-select tools identified as read-only.
 *
 * Run: php tests/search/read-only-tool-selection-smoke.php
 *
 * Refs BET-155.
 *
 * @package Intelligence\Tests
 */

namespace Automattic\PhpMcpClient\Client {
	class McpClient {}
}

namespace {
	define( 'ABSPATH', __DIR__ );

	function apply_filters( string $hook, $value ) {
		if ( 'intelligence_read_resolvers' === $hook && is_array( $value ) ) {
			$value[] = array(
				'provider'  => 'tracker',
				'resolvers' => array(
					array(
						'pattern' => '~^https://tracker\.example\.test/issue/(?<issue>\d+)$~',
						'intent'  => 'fetch-by-id',
						'id'      => '$issue',
						'params'  => array( 'method' => 'get' ),
					),
				),
			);
		}
		return $value;
	}

	function wp_json_encode( $value ): string {
		return (string) json_encode( $value );
	}

	class Intelligence_Context_Client {
		public static array $tools   = array();
		public static array $execute = array();

		public static function all_server_configs( string $agent_slug = '' ): array {
			unset( $agent_slug );
			return array( 'example' => array( 'load_provider_tool' => 'load-provider', 'provider_owners' => array( 'tracker' ) ) );
		}

		public static function serves_provider_search( array $sc ): bool {
			return '' !== (string) ( $sc['load_provider_tool'] ?? '' );
		}

		public static function context_provider( string $provider, string $agent_slug = '', string $server_key = '' ): string {
			unset( $agent_slug, $server_key );
			return $provider;
		}

		public static function connect( callable $callback, string $agent_slug = '', string $server_key = '', float $timeout = 0.0 ): array {
			unset( $agent_slug, $timeout );
			return $callback( new \Automattic\PhpMcpClient\Client\McpClient(), array( 'tracker' ), $server_key );
		}

		public static function connect_all( callable $callback, string $agent_slug = '' ): array {
			unset( $callback, $agent_slug );
			return array( 'success' => false, 'error' => 'not used' );
		}

		public static function load_provider( $client, string $provider, float $timeout = 0.0, int $retries = 0, string $agent_slug = '', string $server_key = '' ): array {
			unset( $client, $provider, $timeout, $retries, $agent_slug, $server_key );
			return self::$tools;
		}

		public static function execute_tool( $client, string $provider, string $tool, array $params, float $timeout = 0.0, string $agent_slug = '', string $server_key = '' ): string {
			unset( $client, $provider, $timeout, $agent_slug, $server_key );
			self::$execute[] = array( $tool, $params );
			return wp_json_encode( array( 'title' => 'Item', 'text' => 'Body' ) );
		}

		public static function execute_tool_result( $client, $provider, $tool, $params ): array {
			unset( $client, $provider );
			self::$execute[] = array( $tool, $params );
			return array( 'success' => true, 'text' => '{"items":[]}' );
		}
	}

	require_once __DIR__ . '/../../inc/class-intelligence-source-inventory.php';
	require_once __DIR__ . '/../../inc/class-intelligence-provider-diagnostics.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-provider-tool-resolver.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-search-remote.php';
	require_once __DIR__ . '/../../inc/class-intelligence-mcp-response.php';
	require_once __DIR__ . '/../../inc/read/class-intelligence-read-envelope.php';
	require_once __DIR__ . '/../../inc/read/class-intelligence-read-hydration.php';
	require_once __DIR__ . '/../../inc/read/class-intelligence-read-ref-parser.php';
	require_once __DIR__ . '/../../inc/read/class-intelligence-read-url-matchers.php';
	require_once __DIR__ . '/../../inc/read/class-intelligence-read-remote.php';
	require_once __DIR__ . '/../../inc/read/class-intelligence-read.php';

	$failures = 0;
	function intel_ro_assert( bool $condition, string $message, $detail = null ): void {
		global $failures;
		if ( $condition ) {
			echo "  [PASS] {$message}\n";
			return;
		}
		++$failures;
		echo "  [FAIL] {$message}" . ( null === $detail ? '' : ': ' . wp_json_encode( $detail ) ) . "\n";
	}

	echo "=== read-only-tool-selection-smoke ===\n";

	$mutating_only = array(
		array(
			'name'        => 'add_note',
			'description' => 'Add a note.',
			'inputSchema' => array( 'properties' => array( 'text' => array( 'type' => 'string' ) ) ),
		),
		array(
			'name'        => 'update_issue',
			'description' => 'Update an issue.',
			'inputSchema' => array(
				'properties' => array(
					'id'     => array( 'type' => 'string' ),
					'status' => array( 'type' => 'string' ),
				),
			),
		),
		array(
			'name'        => 'post_message',
			'inputSchema' => array(
				'properties' => array(
					'query' => array( 'type' => 'string' ),
					'id'    => array( 'type' => 'string' ),
				),
			),
		),
	);

	echo "\n[1] Mutating-only catalogue yields no candidates\n";
	foreach ( array( Intelligence_Provider_Tool_Resolver::INTENT_SEARCH, Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_ID, Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_URL ) as $intent ) {
		intel_ro_assert( array() === Intelligence_Provider_Tool_Resolver::pick( $mutating_only, $intent ), "no tool picked for {$intent}" );
	}

	echo "\n[2] Annotations decide eligibility\n";
	$annotated = array(
		array(
			'name'        => 'search',
			'annotations' => array( 'readOnlyHint' => false ),
			'inputSchema' => array( 'properties' => array( 'query' => array( 'type' => 'string' ) ) ),
		),
		array(
			'name'        => 'search_items',
			'annotations' => array( 'destructiveHint' => true ),
			'inputSchema' => array( 'properties' => array( 'query' => array( 'type' => 'string' ) ) ),
		),
		array(
			'name'        => 'notes',
			'annotations' => array( 'readOnlyHint' => true ),
			'inputSchema' => array( 'properties' => array( 'query' => array( 'type' => 'string' ) ) ),
		),
	);
	$picked = Intelligence_Provider_Tool_Resolver::pick( $annotated, Intelligence_Provider_Tool_Resolver::INTENT_SEARCH );
	intel_ro_assert( array( 'notes' ) === array_column( $picked, 'name' ), 'readOnlyHint:false and destructiveHint:true tools are skipped; readOnlyHint:true is used', $picked );
	intel_ro_assert( Intelligence_Provider_Tool_Resolver::is_read_only_tool( array( 'name' => 'get-post' ) ), 'get-post is read-only (post as a noun)' );
	intel_ro_assert( Intelligence_Provider_Tool_Resolver::is_read_only_tool( array( 'name' => 'searchMessages' ) ), 'camelCase read verb is recognized' );
	intel_ro_assert( ! Intelligence_Provider_Tool_Resolver::is_read_only_tool( array( 'name' => 'get_and_delete_item' ) ), 'mutating verb anywhere disqualifies' );
	intel_ro_assert( ! Intelligence_Provider_Tool_Resolver::is_read_only_tool( array( 'name' => 'widget' ) ), 'unidentified noun tool without description is not read-only' );

	echo "\n[3] Search lane makes no execute call for a mutating-only catalogue\n";
	Intelligence_Context_Client::$tools   = $mutating_only;
	Intelligence_Context_Client::$execute = array();
	$search_provider                      = new ReflectionMethod( Intelligence_Search_Remote::class, 'search_provider' );
	$outcome                              = $search_provider->invoke( null, new \Automattic\PhpMcpClient\Client\McpClient(), 'tracker', 'hello', 5, '', 'example' );
	intel_ro_assert( 'no-text-search' === ( $outcome['error'] ?? '' ), 'search returns no-text-search', $outcome );
	intel_ro_assert( array() === Intelligence_Context_Client::$execute, 'search made zero execute calls', Intelligence_Context_Client::$execute );

	echo "\n[4] Read lane makes no execute call for a mutating-only catalogue\n";
	Intelligence_Context_Client::$execute = array();
	$envelope                             = Intelligence_Read::run(
		array(
			'ref'   => 'tracker:123',
			'extra' => array( 'status' => 'closed' ),
		)
	);
	intel_ro_assert( empty( $envelope['success'] ), 'read returns an error envelope', $envelope );
	intel_ro_assert( array() === Intelligence_Context_Client::$execute, 'read made zero execute calls', Intelligence_Context_Client::$execute );

	echo "\n[5] Caller extras cannot replace pinned or identifier params\n";
	$fetch_tool = array(
		'name'        => 'get_issue',
		'inputSchema' => array(
			'properties' => array(
				'id'     => array( 'type' => 'string' ),
				'method' => array( 'type' => 'string' ),
				'depth'  => array( 'type' => 'integer' ),
			),
		),
	);
	$params     = Intelligence_Provider_Tool_Resolver::build_params(
		$fetch_tool,
		Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_ID,
		array(
			'id'     => '123',
			'extra'  => array(
				'method' => 'post',
				'id'     => '999',
				'depth'  => 2,
			),
			'pinned' => array( 'method' => 'get' ),
		)
	);
	intel_ro_assert( 'get' === ( $params['method'] ?? '' ), 'extra.method cannot replace pinned method:get', $params );
	intel_ro_assert( '123' === ( $params['id'] ?? '' ), 'extra cannot replace the identifier param', $params );
	intel_ro_assert( 2 === ( $params['depth'] ?? null ), 'unpinned hint extras still pass through', $params );

	echo "\n[6] Resolver-pinned params win over caller extras end-to-end\n";
	Intelligence_Context_Client::$tools   = array( $fetch_tool );
	Intelligence_Context_Client::$execute = array();
	$envelope                             = Intelligence_Read::run(
		array(
			'ref'   => 'https://tracker.example.test/issue/123',
			'extra' => array(
				'method' => 'post',
				'id'     => '999',
			),
		)
	);
	$call = Intelligence_Context_Client::$execute[0] ?? array();
	intel_ro_assert( ! empty( $envelope['success'] ), 'read through a read-only fetch tool succeeds', $envelope );
	intel_ro_assert( 'get_issue' === ( $call[0] ?? '' ), 'read-only fetch tool is used', $call );
	intel_ro_assert( 'get' === ( $call[1]['method'] ?? '' ) && '123' === ( $call[1]['id'] ?? '' ), 'pinned method and resolved id survive caller extras', $call );

	if ( $failures > 0 ) {
		echo "\n{$failures} failure(s).\n";
		exit( 1 );
	}

	echo "\nAll read-only tool selection smoke tests passed.\n";
}
