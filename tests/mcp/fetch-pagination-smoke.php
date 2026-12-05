<?php
/**
 * Smoke tests for MCP fetch native pagination + core fresh-candidate selection.
 *
 *   php tests/mcp/fetch-pagination-smoke.php
 *
 * The MCP fetch handler delegates processed/claimed/reprocess decisions to
 * Data Machine core's `FreshCandidateCollector` primitive (introduced in
 * Extra-Chill/data-machine#1808). This smoke harness replays the handler's
 * pagination loop and asserts that:
 *
 *   - Pagination plans only describe how to walk the source efficiently
 *     (page size + start page). They do not carry an Intelligence-owned
 *     old overfetch cap or precomputed `max_page` upper bound — the
 *     collector decides when to stop.
 *   - Selection-time dedupe is driven by the collector. Already-processed
 *     identifiers are skipped without inflating the returned item list.
 *   - The pagination loop keeps walking past `max_items` raw rows when the
 *     head-of-feed is already processed, so a flow does not complete with
 *     no items just because the top search result is stale.
 *   - The loop terminates naturally on `collector_full`, `short_page`, or
 *     `empty_response`, and falls back to `safety_budget_reached` only as
 *     a hard guard against pathological sources.
 *
 * @package Intelligence\Tests
 */

if ( ! function_exists( 'absint' ) ) {
	function absint( $maybeint ) {
		return abs( (int) $maybeint );
	}
}

/**
 * In-test stand-in for `DataMachine\Core\Steps\Fetch\FreshCandidateCollector`.
 *
 * Mirrors the public contract the MCP fetch handler depends on: `offer()`,
 * `isFull()`, `markExhausted()`, `getAccepted()`, `count()`, `getDiagnostics()`.
 * Identifiers in `$processed` are treated as already-processed and skipped;
 * identifiers in `$claimed` are treated as in-flight and skipped. This lets
 * the smoke harness exercise the handler's pagination loop end-to-end without
 * booting WordPress / Data Machine.
 */
final class MCP_Fetch_Test_Collector {
	/** @var array<int,mixed> */
	private array $accepted = array();

	/** @var array<string,true> */
	private array $seen = array();

	private int $raw_seen           = 0;
	private int $processed_skipped  = 0;
	private int $claimed_skipped    = 0;
	private int $duplicate_skipped  = 0;
	private bool $exhausted         = false;

	/**
	 * @param int                  $max_items Target fresh count (0 = unlimited).
	 * @param array<string,true>   $processed Identifier set treated as processed.
	 * @param array<string,true>   $claimed   Identifier set treated as in-flight.
	 */
	public function __construct(
		private int $max_items,
		private array $processed = array(),
		private array $claimed = array()
	) {}

	public function offer( string $identifier, mixed $payload = null ): bool {
		if ( '' === $identifier ) {
			return false;
		}

		++$this->raw_seen;

		if ( $this->isFull() ) {
			return false;
		}

		if ( isset( $this->seen[ $identifier ] ) ) {
			++$this->duplicate_skipped;
			return false;
		}

		if ( isset( $this->processed[ $identifier ] ) ) {
			++$this->processed_skipped;
			$this->seen[ $identifier ] = true;
			return false;
		}

		if ( isset( $this->claimed[ $identifier ] ) ) {
			++$this->claimed_skipped;
			$this->seen[ $identifier ] = true;
			return false;
		}

		$this->seen[ $identifier ]   = true;
		$this->accepted[]            = ( null === $payload ) ? $identifier : $payload;
		return true;
	}

	public function isFull(): bool {
		return $this->max_items > 0 && count( $this->accepted ) >= $this->max_items;
	}

	public function markExhausted(): void {
		$this->exhausted = true;
	}

	public function isExhausted(): bool {
		return $this->exhausted;
	}

	public function count(): int {
		return count( $this->accepted );
	}

	public function getMaxItems(): int {
		return $this->max_items;
	}

	/** @return array<int,mixed> */
	public function getAccepted(): array {
		return $this->accepted;
	}

	public function getDiagnostics(): array {
		return array(
			'raw_seen'           => $this->raw_seen,
			'accepted'           => count( $this->accepted ),
			'processed_skipped'  => $this->processed_skipped,
			'claimed_skipped'    => $this->claimed_skipped,
			'duplicate_skipped'  => $this->duplicate_skipped,
			'reprocess_accepted' => 0,
			'max_items'          => $this->max_items,
			'source_exhausted'   => $this->exhausted,
		);
	}
}

/**
 * Mirror of `MCPFetchHandler::executeWithPagination` + `buildPaginationPlan`.
 *
 * Keeps the loop control flow byte-for-byte aligned with the production
 * handler so this harness asserts the real refactor and not a stale copy.
 */
final class MCP_Fetch_Pagination_Test_Shim {
	/**
	 * @param array               $params    Base tool params.
	 * @param array               $schema    Tool input schema.
	 * @param int                 $max_items Requested Data Machine max_items.
	 * @param array<int,array>    $pages     Page index => normalized item list.
	 * @param MCP_Fetch_Test_Collector $collector Shared collector instance.
	 */
	public function execute_pages( array $params, array $schema, int $max_items, array $pages, MCP_Fetch_Test_Collector $collector, array $pagination = array() ): array {
		$plan        = $this->build_plan( $params, $schema, $max_items, $pagination );
		$anonymous   = array();
		$pages_seen  = array();
		$raw_count   = 0;
		$stop_reason = 'single_call';

		$page_size    = max( 1, (int) $plan['page_size'] );
		$safety_pages = $plan['use_page'] || $plan['use_offset'] ? max( 50, (int) ceil( max( 1, $max_items ) * 5 / $page_size ) ) : 1;
		$last_page    = $plan['use_page'] || $plan['use_offset']
			? $plan['start_page'] + $safety_pages - 1
			: $plan['start_page'];

		for ( $page = $plan['start_page']; $page <= $last_page; ++$page ) {
			$page_params = $plan['params'];
			if ( $plan['use_page'] ) {
				$page_params['page'] = $page;
			}
			if ( $plan['use_offset'] ) {
				$page_params[ $plan['offset_param'] ] = $plan['start_offset'] + ( ( $page - $plan['start_page'] ) * $page_size );
				$page_params[ $plan['limit_param'] ]  = $page_size;
			}

			$pages_seen[] = $page_params;
			$items        = $pages[ $page ] ?? null;

			if ( null === $items ) {
				$stop_reason = 'empty_response';
				$collector->markExhausted();
				break;
			}

			$page_count = count( $items );
			$raw_count += $page_count;

			$broke_out = false;
			foreach ( $items as $item ) {
				$identifier = (string) ( $item['metadata']['item_identifier'] ?? '' );
				if ( '' === $identifier ) {
					$anonymous[] = $item;
					continue;
				}

				$collector->offer( $identifier, $item );
				if ( $collector->isFull() ) {
					$stop_reason = 'collector_full';
					$broke_out   = true;
					break;
				}
			}

			if ( $broke_out ) {
				break;
			}

			if ( ! $plan['use_page'] && ! $plan['use_offset'] ) {
				$stop_reason = 'no_native_page_param';
				$collector->markExhausted();
				break;
			}

			if ( $page_count < $plan['page_size'] ) {
				$stop_reason = 'short_page';
				$collector->markExhausted();
				break;
			}
		}

		if ( 'single_call' === $stop_reason && count( $pages_seen ) > 1 ) {
			$stop_reason = 'safety_budget_reached';
		}

		$items_out = array_merge( $collector->getAccepted(), $anonymous );

		return array(
			'items'      => $items_out,
			'pages_seen' => $pages_seen,
			'plan'       => $plan,
			'collector'  => $collector->getDiagnostics(),
			'diagnostics' => array(
				'pages_fetched'       => count( $pages_seen ),
				'raw_item_count'      => $raw_count,
				'filtered_count'      => $collector->count(),
				'scheduled_count'     => $max_items > 0 ? min( $collector->count(), $max_items ) : $collector->count(),
				'stop_reason'         => $stop_reason,
				'requested_max_items' => $max_items,
				'native_page_size'    => $plan['page_size'],
				'collector'           => $collector->getDiagnostics(),
				'used_offset_limit'   => $plan['use_offset'],
			),
		);
	}

	public function build_plan( array $params, array $schema, int $max_items, array $pagination = array() ): array {
		$properties        = $schema['properties'] ?? array();
		$per_page_key      = isset( $properties['per_page'] ) ? 'per_page' : ( isset( $properties['perPage'] ) ? 'perPage' : '' );
		$has_per_page      = '' !== $per_page_key;
		$has_page          = isset( $properties['page'] );
		$explicit_per_page = $has_per_page && array_key_exists( $per_page_key, $params );
		$explicit_page     = array_key_exists( 'page', $params );
		$per_page_property = $has_per_page ? ( $properties[ $per_page_key ] ?? array() ) : array();
		$page_size         = $explicit_per_page ? max( 1, absint( $params[ $per_page_key ] ) ) : max( 1, $this->schema_default_int( $per_page_property, 10 ) );

		if ( $max_items > 0 && $has_per_page && ! $explicit_per_page ) {
			$schema_max         = $this->schema_maximum_int( $per_page_property );
			$max_page_size      = $schema_max > 0 ? min( $schema_max, max( $max_items, $page_size ) ) : max( $max_items, $page_size );
			$page_size          = max( $page_size, $max_page_size );
			$params[ $per_page_key ] = $page_size;
		}

		$start_page = $explicit_page ? max( 1, absint( $params['page'] ) ) : max( 1, $this->schema_default_int( $properties['page'] ?? array(), 1 ) );
		$use_page   = $max_items > 0 && $has_page && ! $explicit_page;

		$pagination_type = (string) ( $pagination['type'] ?? '' );
		$limit_param     = (string) ( $pagination['limit_param'] ?? 'limit' );
		$offset_param    = (string) ( $pagination['offset_param'] ?? 'offset' );
		$use_offset      = $max_items > 0 && 'offset_limit' === $pagination_type && '' !== $limit_param && '' !== $offset_param;
		$start_offset    = isset( $params[ $offset_param ] ) ? max( 0, absint( $params[ $offset_param ] ) ) : 0;

		if ( $use_offset ) {
			$page_size = isset( $params[ $limit_param ] ) ? max( 1, absint( $params[ $limit_param ] ) ) : $page_size;
		}

		if ( $max_items > 0 && $has_page && ! $explicit_page ) {
			$params['page'] = $start_page;
		}

		if ( $use_offset ) {
			$params[ $offset_param ] = $start_offset;
			$params[ $limit_param ]  = $page_size;
		}

		return array(
			'params'            => $params,
			'page_size'         => $page_size,
			'start_page'        => $start_page,
			'use_page'          => $use_page,
			'has_per_page'      => $has_per_page,
			'has_page'          => $has_page,
			'use_offset'        => $use_offset,
			'limit_param'       => $limit_param,
			'offset_param'      => $offset_param,
			'start_offset'      => $start_offset,
			'explicit_per_page' => $explicit_per_page,
			'explicit_page'     => $explicit_page,
		);
	}

	private function schema_default_int( array $property, int $fallback ): int {
		$value = isset( $property['default'] ) ? absint( $property['default'] ) : 0;
		return $value > 0 ? $value : $fallback;
	}

	private function schema_maximum_int( array $property ): int {
		if ( isset( $property['maximum'] ) ) {
			return absint( $property['maximum'] );
		}

		$description = (string) ( $property['description'] ?? '' );
		if ( preg_match( '/\bmax(?:imum)?\s*:?\s*(\d+)\b/i', $description, $matches ) ) {
			return absint( $matches[1] );
		}

		return 0;
	}
}

/**
 * Build a normalized item the same way `MCPFetchHandler::normalizeResult()`
 * does: each row carries `metadata.item_identifier`, which is what the
 * collector keys off of.
 */
function pagination_smoke_item( int $i ): array {
	return array(
		'title'    => 'Item ' . $i,
		'content'  => 'body ' . $i,
		'metadata' => array(
			'item_identifier' => 'mcp_test_provider_tool_' . $i,
			'source_type'     => 'mcp',
		),
	);
}

/** @return array<int,array> */
function pagination_smoke_page( int $start, int $count ): array {
	$items = array();
	for ( $i = 0; $i < $count; ++$i ) {
		$items[] = pagination_smoke_item( $start + $i );
	}
	return $items;
}

/** @return array<string,true> */
function pagination_smoke_processed_set( array $ids ): array {
	$set = array();
	foreach ( $ids as $i ) {
		$set[ 'mcp_test_provider_tool_' . $i ] = true;
	}
	return $set;
}

$pass     = 0;
$fail     = 0;
/** @var array<int, array{label: string, detail: string}> $failures */
$failures = array();

function pagination_smoke_assert( string $label, bool $cond, string $detail = '' ): void {
	global $pass, $fail, $failures;
	if ( $cond ) {
		++$pass;
		echo "  ✓ {$label}\n";
		return;
	}

	++$fail;
	$failures[] = array( 'label' => $label, 'detail' => $detail );
	echo "  ✗ {$label}" . ( $detail ? "\n      {$detail}" : '' ) . "\n";
}

$schema = array(
	'properties' => array(
		'query'    => array( 'type' => 'string' ),
		'page'     => array(
			'type'    => 'integer',
			'default' => 1,
		),
		'per_page' => array(
			'type'        => 'integer',
			'default'     => 10,
			'description' => 'Results per page. Default: 10, max: 50.',
		),
	),
);

$shim = new MCP_Fetch_Pagination_Test_Shim();

echo "[1] plan describes a walk, not an Intelligence-owned candidate window\n";
$plan = $shim->build_plan( array( 'query' => 'migration' ), $schema, 200 );
pagination_smoke_assert( 'per_page is capped by schema max', 50 === ( $plan['params']['per_page'] ?? null ), (string) json_encode( $plan ) );
pagination_smoke_assert( 'page starts at schema default', 1 === ( $plan['params']['page'] ?? null ), (string) json_encode( $plan ) );
pagination_smoke_assert( 'native page iteration enabled', true === ( $plan['use_page'] ?? null ), (string) json_encode( $plan ) );
pagination_smoke_assert( 'plan has no candidate cap shim', ! array_key_exists( 'candidate_limit', $plan ), (string) json_encode( $plan ) );
pagination_smoke_assert( 'plan has no precomputed max_page upper bound', ! array_key_exists( 'max_page', $plan ), (string) json_encode( $plan ) );

echo "\n[2] explicit params are preserved verbatim\n";
$plan = $shim->build_plan( array( 'query' => 'migration', 'per_page' => 25, 'page' => 3 ), $schema, 200 );
pagination_smoke_assert( 'explicit per_page preserved', 25 === ( $plan['params']['per_page'] ?? null ), (string) json_encode( $plan ) );
pagination_smoke_assert( 'explicit page preserved', 3 === ( $plan['params']['page'] ?? null ), (string) json_encode( $plan ) );
pagination_smoke_assert( 'explicit page disables iteration', false === ( $plan['use_page'] ?? null ), (string) json_encode( $plan ) );

echo "\n[3] no max_items does not inject native pagination\n";
$plan = $shim->build_plan( array( 'query' => 'migration' ), $schema, 0 );
pagination_smoke_assert( 'per_page not injected without max_items', ! isset( $plan['params']['per_page'] ), (string) json_encode( $plan ) );
pagination_smoke_assert( 'page not injected without max_items', ! isset( $plan['params']['page'] ), (string) json_encode( $plan ) );

echo "\n[3b] GitHub camelCase perPage schemas are supported\n";
$github_schema = array(
	'properties' => array(
		'query'   => array( 'type' => 'string' ),
		'page'    => array(
			'type'    => 'number',
			'minimum' => 1,
		),
		'perPage' => array(
			'type'    => 'number',
			'minimum' => 1,
			'maximum' => 100,
		),
	),
);
$plan = $shim->build_plan( array( 'query' => 'repo:Automattic/wp-calypso WordPress.com' ), $github_schema, 25 );
pagination_smoke_assert( 'camelCase perPage is injected', 25 === ( $plan['params']['perPage'] ?? null ), (string) json_encode( $plan ) );
pagination_smoke_assert( 'snake_case per_page is not injected for camelCase schema', ! isset( $plan['params']['per_page'] ), (string) json_encode( $plan ) );
pagination_smoke_assert( 'GitHub schema still enables page iteration', true === ( $plan['use_page'] ?? null ), (string) json_encode( $plan ) );

echo "\n[4] collector terminates loop when full\n";
$collector = new MCP_Fetch_Test_Collector( 60 );
$result    = $shim->execute_pages(
	array( 'query' => 'migration' ),
	$schema,
	60,
	array(
		1 => pagination_smoke_page( 1, 50 ),
		2 => pagination_smoke_page( 51, 50 ),
	),
	$collector
);
pagination_smoke_assert( 'two pages requested', 2 === ( $result['diagnostics']['pages_fetched'] ?? null ), (string) json_encode( $result['diagnostics'] ?? array() ) );
pagination_smoke_assert( 'result has exactly max_items fresh rows', 60 === count( $result['items'] ?? array() ), (string) json_encode( $result['diagnostics'] ?? array() ) );
pagination_smoke_assert( 'stop reason reflects collector full', 'collector_full' === ( $result['diagnostics']['stop_reason'] ?? null ), (string) json_encode( $result['diagnostics'] ?? array() ) );
pagination_smoke_assert( 'no cap-reached fallback remains', 'candidate_limit_reached' !== ( $result['diagnostics']['stop_reason'] ?? null ), (string) json_encode( $result['diagnostics'] ?? array() ) );

echo "\n[5] pagination starvation regression — head-of-feed already processed\n";
// max_items=1, but the top result on page 1 is already processed. The
// pre-collector behavior (an earlier tactical fix) overfetched
// via a local cap; the post-collector behavior keeps offering candidates
// until a fresh one is accepted. Either way the flow must not return zero
// items — that was the original starvation bug.
$collector = new MCP_Fetch_Test_Collector(
	1,
	pagination_smoke_processed_set( array( 1 ) )
);
$result = $shim->execute_pages(
	array( 'query' => 'migration' ),
	$schema,
	1,
	array(
		1 => pagination_smoke_page( 1, 10 ),
	),
	$collector
);
pagination_smoke_assert( 'one fresh candidate scheduled', 1 === ( $result['diagnostics']['scheduled_count'] ?? null ), (string) json_encode( $result['diagnostics'] ?? array() ) );
pagination_smoke_assert( 'collector skipped the processed head', 1 === ( $result['collector']['processed_skipped'] ?? null ), (string) json_encode( $result['collector'] ?? array() ) );
pagination_smoke_assert( 'fresh row accepted is not the processed one', 'mcp_test_provider_tool_2' === ( ( $result['items'][0]['metadata']['item_identifier'] ?? '' ) ), (string) json_encode( $result['items'][0] ?? array() ) );

echo "\n[6] pagination keeps walking past max_items when whole pages are processed\n";
// max_items=2, page 1 is entirely processed. The collector must drive the
// loop into page 2 to find fresh work, not stop at the first page.
$collector = new MCP_Fetch_Test_Collector(
	2,
	pagination_smoke_processed_set( range( 1, 10 ) )
);
$result = $shim->execute_pages(
	array( 'query' => 'migration' ),
	$schema,
	2,
	array(
		1 => pagination_smoke_page( 1, 10 ),
		2 => pagination_smoke_page( 11, 10 ),
	),
	$collector
);
pagination_smoke_assert( 'walked past first processed page', 2 === ( $result['diagnostics']['pages_fetched'] ?? null ), (string) json_encode( $result['diagnostics'] ?? array() ) );
pagination_smoke_assert( 'collected exactly max_items fresh', 2 === count( $result['items'] ?? array() ), (string) json_encode( $result['diagnostics'] ?? array() ) );
pagination_smoke_assert( 'all 10 head-of-feed rows skipped as processed', 10 === ( $result['collector']['processed_skipped'] ?? null ), (string) json_encode( $result['collector'] ?? array() ) );
pagination_smoke_assert( 'first fresh row is from page two', 'mcp_test_provider_tool_11' === ( $result['items'][0]['metadata']['item_identifier'] ?? '' ), (string) json_encode( $result['items'][0] ?? array() ) );

echo "\n[7] claimed candidates are skipped without inflating output\n";
$collector = new MCP_Fetch_Test_Collector(
	3,
	array(),
	pagination_smoke_processed_set( array( 1, 2 ) ) // reused as the claimed set
);
$result = $shim->execute_pages(
	array( 'query' => 'migration' ),
	$schema,
	3,
	array(
		1 => pagination_smoke_page( 1, 10 ),
	),
	$collector
);
pagination_smoke_assert( 'claimed_skipped accounted', 2 === ( $result['collector']['claimed_skipped'] ?? null ), (string) json_encode( $result['collector'] ?? array() ) );
pagination_smoke_assert( 'returned items count equals max_items, not raw page count', 3 === count( $result['items'] ?? array() ), (string) json_encode( $result['diagnostics'] ?? array() ) );
pagination_smoke_assert( 'first returned row is the first non-claimed candidate', 'mcp_test_provider_tool_3' === ( $result['items'][0]['metadata']['item_identifier'] ?? '' ), (string) json_encode( $result['items'][0] ?? array() ) );

echo "\n[8] short page terminates loop and marks source exhausted\n";
$collector = new MCP_Fetch_Test_Collector( 200 );
$result    = $shim->execute_pages(
	array( 'query' => 'migration' ),
	$schema,
	200,
	array(
		1 => pagination_smoke_page( 1, 50 ),
		2 => pagination_smoke_page( 51, 25 ),
	),
	$collector
);
pagination_smoke_assert( 'short page stops after second page', 2 === ( $result['diagnostics']['pages_fetched'] ?? null ), (string) json_encode( $result['diagnostics'] ?? array() ) );
pagination_smoke_assert( 'short page keeps returned items', 75 === count( $result['items'] ?? array() ), (string) json_encode( $result['diagnostics'] ?? array() ) );
pagination_smoke_assert( 'diagnostics report short page', 'short_page' === ( $result['diagnostics']['stop_reason'] ?? null ), (string) json_encode( $result['diagnostics'] ?? array() ) );
pagination_smoke_assert( 'collector marked source exhausted', true === ( $result['collector']['source_exhausted'] ?? null ), (string) json_encode( $result['collector'] ?? array() ) );

echo "\n[9] schema must prove native fields exist\n";
$plan = $shim->build_plan( array( 'query' => 'migration' ), array( 'properties' => array( 'query' => array( 'type' => 'string' ) ) ), 200 );
pagination_smoke_assert( 'per_page absent when schema lacks field', ! isset( $plan['params']['per_page'] ), (string) json_encode( $plan ) );
pagination_smoke_assert( 'page absent when schema lacks field', ! isset( $plan['params']['page'] ), (string) json_encode( $plan ) );

echo "\n[9b] queued offset-limit pagination scans past processed report pages\n";
$offset_pagination = array(
	'type'         => 'offset_limit',
	'limit_param'  => 'limit',
	'offset_param' => 'offset',
);
$plan              = $shim->build_plan(
	array( 'id' => 43, 'limit' => 100, 'offset' => 0 ),
	array( 'properties' => array( 'id' => array( 'type' => 'integer' ) ) ),
	2,
	$offset_pagination
);
pagination_smoke_assert( 'offset pagination enabled without native page schema', true === ( $plan['use_offset'] ?? null ), (string) json_encode( $plan ) );
pagination_smoke_assert( 'offset limit preserved from queued params', 100 === ( $plan['params']['limit'] ?? null ), (string) json_encode( $plan ) );

$collector = new MCP_Fetch_Test_Collector(
	2,
	pagination_smoke_processed_set( range( 1, 100 ) )
);
$result    = $shim->execute_pages(
	array( 'id' => 43, 'limit' => 100, 'offset' => 0 ),
	array( 'properties' => array( 'id' => array( 'type' => 'integer' ) ) ),
	2,
	array(
		1 => pagination_smoke_page( 1, 100 ),
		2 => pagination_smoke_page( 101, 100 ),
	),
	$collector,
	$offset_pagination
);
pagination_smoke_assert( 'offset loop walked to the second report page', 2 === ( $result['diagnostics']['pages_fetched'] ?? null ), (string) json_encode( $result['diagnostics'] ?? array() ) );
pagination_smoke_assert( 'second report page uses offset 100', 100 === ( $result['pages_seen'][1]['offset'] ?? null ), (string) json_encode( $result['pages_seen'] ?? array() ) );
pagination_smoke_assert( 'fresh report rows collected after processed offset zero page', 2 === count( $result['items'] ?? array() ), (string) json_encode( $result['diagnostics'] ?? array() ) );
pagination_smoke_assert( 'offset pagination reported in diagnostics', true === ( $result['diagnostics']['used_offset_limit'] ?? null ), (string) json_encode( $result['diagnostics'] ?? array() ) );

echo "\n[10] empty page response terminates and marks exhausted\n";
$collector = new MCP_Fetch_Test_Collector( 50 );
$result    = $shim->execute_pages(
	array( 'query' => 'migration' ),
	$schema,
	50,
	array(
		1 => pagination_smoke_page( 1, 50 ),
		// page 2 omitted -> shim treats as empty_response
	),
	$collector
);
pagination_smoke_assert( 'collector full stops before empty page check', 'collector_full' === ( $result['diagnostics']['stop_reason'] ?? null ), (string) json_encode( $result['diagnostics'] ?? array() ) );

$collector = new MCP_Fetch_Test_Collector( 200 );
$result    = $shim->execute_pages(
	array( 'query' => 'migration' ),
	$schema,
	200,
	array(
		1 => pagination_smoke_page( 1, 50 ),
		// page 2 omitted -> empty response
	),
	$collector
);
pagination_smoke_assert( 'empty response marks exhausted', true === ( $result['collector']['source_exhausted'] ?? null ), (string) json_encode( $result['collector'] ?? array() ) );
pagination_smoke_assert( 'empty response stop reason set', 'empty_response' === ( $result['diagnostics']['stop_reason'] ?? null ), (string) json_encode( $result['diagnostics'] ?? array() ) );

echo "\n{$pass} passed, {$fail} failed\n";
if ( count( $failures ) > 0 ) {
	echo "\nFailures:\n";
	foreach ( $failures as $failure ) {
		echo "  - {$failure['label']}" . ( $failure['detail'] ? ": {$failure['detail']}" : '' ) . "\n";
	}
	exit( 1 );
}
