<?php
/**
 * Regression coverage for bounded research pagination evidence.
 *
 * Run: php tests/search/research-pagination-smoke.php
 */

namespace Automattic\PhpMcpClient\Client {
	class McpClient {}
}

namespace {
	define( 'ABSPATH', __DIR__ );

	class Intelligence_Context_Client {
		public static array $pages = array();
		public static array $calls = array();

		public static function connect( callable $callback, string $agent = '', string $server = '', float $timeout = 0.0 ): array {
			return $callback( new \Automattic\PhpMcpClient\Client\McpClient(), array( 'source' ) );
		}

		public static function load_provider( $client, $provider, $timeout, $retries, $agent, $server ): array {
			unset( $client, $provider, $timeout, $retries, $agent, $server );
			return $GLOBALS['research_pagination_tools'] ?? array( $GLOBALS['research_pagination_tool'] );
		}

		public static function execute_tool_result( $client, $provider, $tool, $params ): array {
			unset( $client, $provider, $tool );
			self::$calls[] = $params;
			$page = array_shift( self::$pages ) ?? '';
			return is_array( $page ) ? $page : array( 'success' => true, 'text' => $page );
		}
	}

	class Intelligence_Provider_Tool_Resolver {
		public const INTENT_SEARCH = 'search';

		public static function pick( array $tools, string $intent ): array {
			unset( $intent );
			return $tools;
		}

		public static function build_params( array $tool, string $intent, array $input ): array {
			unset( $intent );
			$limit = min( (int) $input['per_source'], (int) ( $tool['inputSchema']['properties']['limit']['maximum'] ?? PHP_INT_MAX ) );
			return array( 'query' => $input['query'], 'limit' => $limit );
		}

		public static function pagination_spec( array $tool ): array {
			return isset( $tool['inputSchema']['properties']['cursor'] ) ? array( 'param' => 'cursor', 'kind' => 'cursor' ) : array();
		}
	}

	class Intelligence_Search_Operator_Translator {
		public static function apply( $provider, $query, $operators, $context = array() ): array {
			unset( $provider, $operators, $context );
			return array( 'query' => $query, 'consumed' => array(), 'extra' => array(), 'had_match' => false );
		}

		public static function unmatched( $operators, $consumed ): array {
			unset( $operators, $consumed );
			return array();
		}

		public static function scope_exclusions( string $provider, string $server_key, string $tool_name ): array {
			unset( $provider, $server_key, $tool_name );
			return array();
		}
	}

	class Intelligence_Search_Normalizer {
		public static function normalize_with_diagnostics( $raw, $source, $label ): array {
			unset( $label );
			$data = json_decode( $raw, true );
			if ( is_array( $data['content'] ?? null ) ) {
				$data = json_decode( $data['content'][0]['text'] ?? '', true );
			}
			$results = array();
			foreach ( (array) ( $data['items'] ?? array() ) as $item ) {
				$results[] = array( 'id' => (string) $item['id'], 'title' => (string) $item['id'], 'source_type' => $source );
			}
			return array( 'results' => $results, 'diagnostics' => array( 'items_seen' => count( $results ), 'normalized_count' => count( $results ) ) );
		}
	}

	require_once __DIR__ . '/../../inc/class-intelligence-provider-diagnostics.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-search-remote.php';

	function research_pagination_tool( bool $cursor = true ): array {
		$properties = array( 'query' => array( 'type' => 'string' ), 'limit' => array( 'type' => 'integer', 'maximum' => 100 ) );
		if ( $cursor ) { $properties['cursor'] = array( 'type' => 'string' ); }
		return array( 'name' => 'search', 'inputSchema' => array( 'properties' => $properties ) );
	}

	function research_pagination_run( array $pages, bool $cursor = true, int $cap = 10, int $max_pages = 5 ): array {
		$GLOBALS['research_pagination_tool'] = research_pagination_tool( $cursor );
		unset( $GLOBALS['research_pagination_tools'] );
		Intelligence_Context_Client::$pages = $pages;
		Intelligence_Context_Client::$calls = array();
		$result = Intelligence_Search_Remote::search( 'needle', array( 'providers' => array( 'source' ), 'server_key' => 'one', 'exhaustive' => true, 'per_source' => $cap, 'max_pages' => $max_pages ) );
		return array( 'page' => $result['stats']['source']['pagination']['search'], 'calls' => Intelligence_Context_Client::$calls );
	}

	$failures = array();
	$assert = static function ( bool $condition, string $message ) use ( &$failures ): void { if ( ! $condition ) { $failures[] = $message; } };

	$single = research_pagination_run( array( '{"items":[{"id":"1"}]}' ), false, 10 );
	$assert( 'single-page-short' === $single['page']['termination'], 'non-cursor schema reports a short single page without overclaiming completeness' );
	$assert( 10 === $single['calls'][0]['limit'], 'schema-bounded single page receives the requested cap' );

	$capacity = research_pagination_run( array( '{"items":[{"id":"1"},{"id":"2"}]}' ), false, 2 );
	$assert( 'single-page-capacity' === $capacity['page']['termination'], 'non-cursor schema reports capacity when requested cap is filled' );
	$assert( 2 === $capacity['page']['result_count'], 'single-page capacity preserves result count' );

	$total = research_pagination_run( array( '{"items":[{"id":"1"}],"total":1}' ), false, 10 );
	$assert( 'provider-total-reached' === $total['page']['termination'] && 1 === $total['page']['provider_total_hits'], 'declared provider total is preserved and can establish completion' );
	$assert( ! array_key_exists( 'provider_total_hits', $single['page'] ), 'undeclared provider total is omitted rather than synthesized as null' );

	$cursor = research_pagination_run( array( '{"items":[{"id":"1"}],"next_cursor":"next"}', '{"items":[{"id":"2"}]}' ), true, 10 );
	$assert( 'next' === $cursor['calls'][1]['cursor'], 'cursor continuation is sent on the second request' );
	$assert( 'no-cursor' === $cursor['page']['termination'], 'cursor schema stops deterministically when a continuation is absent' );

	$repeated = research_pagination_run( array( '{"items":[{"id":"1"}],"next_cursor":"a"}', '{"items":[{"id":"2"}],"next_cursor":"a"}' ) );
	$assert( 'repeated-cursor' === $repeated['page']['termination'], 'repeated cursor terminates pagination' );

	$no_new = research_pagination_run( array( '{"items":[{"id":"1"}],"next_cursor":"a"}', '{"items":[{"id":"1"}],"next_cursor":"b"}' ) );
	$assert( 'no-new-results' === $no_new['page']['termination'], 'duplicate-only page terminates pagination' );

	$max_pages = research_pagination_run( array( '{"items":[{"id":"1"}],"next_cursor":"a"}', '{"items":[{"id":"2"}],"next_cursor":"b"}' ), true, 10, 2 );
	$assert( 'max-pages' === $max_pages['page']['termination'], 'page bound terminates pagination' );

	$max_results = research_pagination_run( array( '{"items":[{"id":"1"}],"next_cursor":"a"}', '{"items":[{"id":"2"}],"next_cursor":"b"}' ), true, 2 );
	$assert( 'max-results' === $max_results['page']['termination'], 'result bound terminates pagination' );

	$error = research_pagination_run( array() );
	$assert( 'provider-error' === $error['page']['termination'], 'empty provider execution is recorded as provider error' );

	$GLOBALS['research_pagination_tools'] = array(
		array_merge( research_pagination_tool(), array( 'name' => 'search-primary' ) ),
		array_merge( research_pagination_tool(), array( 'name' => 'search-fallback' ) ),
	);
	Intelligence_Context_Client::$pages = array(
		'{"items":[{"id":"1"}]}',
		array(
			'success'       => false,
			'error'         => 'Context-server request time budget exhausted.',
			'failure_class' => 'timeout_budget',
		),
	);
	Intelligence_Context_Client::$calls = array();
	$partial = Intelligence_Search_Remote::search( 'needle', array( 'providers' => array( 'source' ), 'server_key' => 'one' ) );
	$partial_stat = $partial['stats']['source'] ?? array();
	$partial_provider = Intelligence_Provider_Diagnostics::from_search_stats( $partial['stats'] )['providers'][0] ?? array();
	$assert( 1 === count( $partial['results'] ?? array() ), 'tied tools preserve evidence returned before a sibling timeout' );
	$assert( true === ( $partial_stat['partial'] ?? false ) && true === ( $partial_stat['timed_out'] ?? false ), 'tied-tool timeout is explicitly partial instead of an all-provider failure' );
	$assert( 1 === ( $partial_stat['tools']['search-primary']['count'] ?? 0 ) && 'timeout_budget' === ( $partial_stat['tools']['search-fallback']['failure_class'] ?? '' ), 'provider stats retain per-tool evidence and timeout classification for callers' );
	$assert( 'available' === ( $partial_provider['status'] ?? '' ) && 'partial' === ( $partial_provider['outcome'] ?? '' ), 'canonical provider diagnostics distinguish usable partial evidence from a timed-out provider' );

	$wrapped = research_pagination_run( array( '{"content":[{"type":"text","text":"{\\"items\\":[{\\"id\\":\\"1\\"}],\\"pagination\\":{\\"next_cursor\\":\\"wrapped\\"},\\"meta\\":{\\"total_hits\\":3}}"}]}' ) );
	$assert( 'wrapped' === $wrapped['page']['continuation'] && 3 === $wrapped['page']['provider_total_hits'], 'MCP content text wrappers expose nested continuation and totals' );

	if ( ! empty( $failures ) ) { fwrite( STDERR, "Research pagination smoke failed:\n- " . implode( "\n- ", $failures ) . "\n" ); exit( 1 ); }
	echo "Research pagination smoke passed.\n";
}
