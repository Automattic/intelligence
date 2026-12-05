<?php
/**
 * Smoke tests for Intelligence_Provider_Tool_Resolver.
 *
 * Focused, self-contained. Runs via:
 *
 *   php tests/resolver/resolver-smoke.php
 *
 * No PHPUnit required — keeps with the lightweight style of the other standalone smokes.
 * Fatals on any failed assertion so CI /
 * local runs notice immediately.
 *
 * Coverage:
 *   - docs-shaped tool list (single `search` tool) → picks `search`.
 *   - github-shaped multi-tool list (four `search-*` tools) → picks all
 *     four tied at max.
 *   - acme-style tool requiring `site_id` scores lower than a tool
 *     without the required identifier.
 *
 * @package Intelligence\Tests
 * @since 0.9.0
 */

// Minimal WP stubs so the class file can load outside WordPress.
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $_hook, $value ) {
		return $value;
	}
}

require_once dirname( __DIR__, 1 ) . '/../inc/search/class-intelligence-provider-tool-resolver.php';

/**
 * Simple assertion helper — prints pass/fail, fatals on failure.
 *
 * @param bool   $cond    Assertion condition.
 * @param string $message Human-readable assertion description.
 */
function intel_assert( bool $cond, string $message ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

echo "=== resolver-smoke ===\n";

/*
 * Case 1: docs-shaped provider — one `search` tool with canonical
 * `query` param, no identifier. Should be picked (max score).
 */
echo "\n[1] docs shape (single search tool)\n";

$docs_tools = array(
	array(
		'name'        => 'search',
		'description' => 'Search documentation articles.',
		'inputSchema' => array(
			'type'       => 'object',
			'properties' => array(
				'query' => array( 'type' => 'string' ),
				'limit' => array( 'type' => 'integer' ),
			),
			'required'   => array( 'query' ),
		),
	),
	array(
		'name'        => 'get-page',
		'description' => 'Get a single documentation page.',
		'inputSchema' => array(
			'type'       => 'object',
			'properties' => array(
				'slug' => array( 'type' => 'string' ),
			),
			'required'   => array( 'slug' ),
		),
	),
);

$picked = Intelligence_Provider_Tool_Resolver::pick(
	$docs_tools,
	Intelligence_Provider_Tool_Resolver::INTENT_SEARCH
);

intel_assert( 1 === count( $picked ), 'exactly one tool picked' );
intel_assert( 'search' === ( $picked[0]['name'] ?? '' ), 'picked tool is `search`' );

$params = Intelligence_Provider_Tool_Resolver::build_params(
	$picked[0],
	Intelligence_Provider_Tool_Resolver::INTENT_SEARCH,
	array(
		'query'      => 'code reviews',
		'per_source' => 5,
		'window'     => array(),
	)
);
intel_assert( ( $params['query'] ?? '' ) === 'code reviews', 'query mapped to `query` prop' );
intel_assert( ( $params['limit'] ?? 0 ) === 5, 'per_source mapped to `limit` prop' );

/*
 * Case 2: github-shaped provider — four search-* tools, all canonical
 * `query` param. All four should come back tied at max.
 */
echo "\n[2] github shape (four search-* tools tied)\n";

$github_tool = function ( string $name ): array {
	return array(
		'name'        => $name,
		'description' => 'Search GitHub.',
		'inputSchema' => array(
			'type'       => 'object',
			'properties' => array(
				'query'    => array( 'type' => 'string' ),
				'per_page' => array( 'type' => 'integer' ),
			),
			'required'   => array( 'query' ),
		),
	);
};

$github_tools = array(
	$github_tool( 'search-issues' ),
	$github_tool( 'search-code' ),
	$github_tool( 'search-pull-requests' ),
	$github_tool( 'search-repositories' ),
	array(
		'name'        => 'get-issue',
		'description' => 'Get an issue by number.',
		'inputSchema' => array(
			'type'       => 'object',
			'properties' => array(
				'issue_number' => array( 'type' => 'integer' ),
				'owner'        => array( 'type' => 'string' ),
				'repo'         => array( 'type' => 'string' ),
			),
			'required'   => array( 'issue_number', 'owner', 'repo' ),
		),
	),
);

$picked = Intelligence_Provider_Tool_Resolver::pick(
	$github_tools,
	Intelligence_Provider_Tool_Resolver::INTENT_SEARCH
);
$names  = array_map( static fn( array $t ) => $t['name'], $picked );
sort( $names );

intel_assert( 4 === count( $picked ), 'four tools picked' );
intel_assert(
	$names === array( 'search-code', 'search-issues', 'search-pull-requests', 'search-repositories' ),
	'all four search-* tools returned'
);

/*
 * Case 3: generality penalty — a tool requiring `site_id` must score
 * strictly lower than a sibling tool without the required identifier.
 * Picking between them returns only the general tool.
 */
echo "\n[3] generality penalty (required identifier scored lower)\n";

$acme_tools = array(
	array(
		'name'        => 'blog-sites',
		'description' => 'Search blog sites.',
		'inputSchema' => array(
			'type'       => 'object',
			'properties' => array(
				'search' => array( 'type' => 'string' ),
				'limit'  => array( 'type' => 'integer' ),
			),
			'required'   => array( 'search' ),
		),
	),
	array(
		'name'        => 'site-activity-log',
		'description' => 'Filter activity for a single site.',
		'inputSchema' => array(
			'type'       => 'object',
			'properties' => array(
				'search'  => array( 'type' => 'string' ),
				'site_id' => array( 'type' => 'string' ),
			),
			'required'   => array( 'site_id' ),
		),
	),
);

$picked = Intelligence_Provider_Tool_Resolver::pick(
	$acme_tools,
	Intelligence_Provider_Tool_Resolver::INTENT_SEARCH
);

intel_assert( 1 === count( $picked ), 'only the general tool picked' );
intel_assert( 'blog-sites' === ( $picked[0]['name'] ?? '' ), 'picked the non-site-scoped tool' );

/*
 * Case 4: fetch-by-id — docs-shaped get-page (slug + path params).
 */
echo "\n[4] fetch-by-id — docs get-page\n";

$docs_read = array(
	array(
		'name'        => 'search',
		'description' => 'Search documentation articles.',
		'inputSchema' => array(
			'type'       => 'object',
			'properties' => array(
				'query' => array( 'type' => 'string' ),
			),
			'required'   => array( 'query' ),
		),
	),
	array(
		'name'        => 'get-page',
		'description' => 'Get a single documentation page by slug.',
		'inputSchema' => array(
			'type'       => 'object',
			'properties' => array(
				'slug'  => array( 'type' => 'string' ),
				'depth' => array( 'type' => 'integer' ),
			),
			'required'   => array( 'slug' ),
		),
	),
);

$picked = Intelligence_Provider_Tool_Resolver::pick(
	$docs_read,
	Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_ID
);
intel_assert( 1 === count( $picked ), 'exactly one tool picked' );
intel_assert( 'get-page' === ( $picked[0]['name'] ?? '' ), 'picked get-page (not search)' );

$params = Intelligence_Provider_Tool_Resolver::build_params(
	$picked[0],
	Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_ID,
	array(
		'id'    => 'code-reviews',
		'extra' => array( 'depth' => 2 ),
	)
);
intel_assert( ( $params['slug'] ?? '' ) === 'code-reviews', 'id mapped to slug' );
intel_assert( ( $params['depth'] ?? 0 ) === 2, 'depth extra passed through' );

/*
 * Case 5: fetch-by-url where the tool has a URL param — URL is set
 * directly; URL variant gets the +30 URL bonus.
 */
echo "\n[5] fetch-by-url — tool with URL param\n";

$url_tool = array(
	array(
		'name'        => 'get-page',
		'description' => 'Fetch a page by URL.',
		'inputSchema' => array(
			'type'       => 'object',
			'properties' => array(
				'url' => array( 'type' => 'string' ),
			),
			'required'   => array( 'url' ),
		),
	),
);

$picked = Intelligence_Provider_Tool_Resolver::pick(
	$url_tool,
	Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_URL
);
intel_assert( 1 === count( $picked ), 'URL tool picked' );

$params = Intelligence_Provider_Tool_Resolver::build_params(
	$picked[0],
	Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_URL,
	array(
		'url' => 'https://example.com/docs/code-reviews/',
	)
);
intel_assert(
	( $params['url'] ?? '' ) === 'https://example.com/docs/code-reviews/',
	'URL mapped to url param'
);

/*
 * Case 6: fetch-by-id — github `get-issue` with integer issue_number.
 */
echo "\n[6] fetch-by-id — github get-issue (integer id)\n";

$github_read = array(
	array(
		'name'        => 'get-issue',
		'description' => 'Get an issue by number.',
		'inputSchema' => array(
			'type'       => 'object',
			'properties' => array(
				'issue_number' => array( 'type' => 'integer' ),
				'owner'        => array( 'type' => 'string' ),
				'repo'         => array( 'type' => 'string' ),
			),
			'required'   => array( 'issue_number', 'owner', 'repo' ),
		),
	),
	array(
		'name'        => 'search-issues',
		'description' => 'Search issues.',
		'inputSchema' => array(
			'type'       => 'object',
			'properties' => array(
				'query' => array( 'type' => 'string' ),
			),
			'required'   => array( 'query' ),
		),
	),
);

$picked = Intelligence_Provider_Tool_Resolver::pick(
	$github_read,
	Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_ID
);
intel_assert( 1 === count( $picked ), 'single fetch tool picked' );
intel_assert( 'get-issue' === ( $picked[0]['name'] ?? '' ), 'picked get-issue (not search-issues)' );

$params = Intelligence_Provider_Tool_Resolver::build_params(
	$picked[0],
	Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_ID,
	array(
		'id'    => '42',
		'extra' => array( 'owner' => 'example-org', 'repo' => 'example-repo' ),
	)
);
intel_assert( '42' === (string) ( $params['issue_number'] ?? '' ), 'id mapped to issue_number' );
intel_assert( 'example-org' === ( $params['owner'] ?? '' ), 'owner extra passed through' );
intel_assert( 'example-repo' === ( $params['repo'] ?? '' ), 'repo extra passed through' );

/*
 * Case 7: fetch lane rejects tools that require a query-shaped param
 * (they're search tools disguised as list helpers).
 */
echo "\n[7] fetch lane skips query-required tools\n";

$no_fetch = array(
	array(
		'name'        => 'list-posts',
		'description' => 'List posts matching a query.',
		'inputSchema' => array(
			'type'       => 'object',
			'properties' => array(
				'query' => array( 'type' => 'string' ),
				'limit' => array( 'type' => 'integer' ),
			),
			'required'   => array( 'query' ),
		),
	),
);

$picked = Intelligence_Provider_Tool_Resolver::pick(
	$no_fetch,
	Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_ID
);
intel_assert( 0 === count( $picked ), 'no tools picked (query-required + no id param)' );

/*
 * Case 8: fetch-by-url — GitHub file tool with matcher-provided params.
 */
echo "\n[8] fetch-by-url — GitHub file params\n";

$file_tools = array(
	array(
		'name'        => 'file',
		'description' => 'Get a repository file.',
		'inputSchema' => array(
			'type'       => 'object',
			'properties' => array(
				'owner' => array( 'type' => 'string' ),
				'repo'  => array( 'type' => 'string' ),
				'path'  => array( 'type' => 'string' ),
				'ref'   => array( 'type' => 'string' ),
			),
			'required'   => array( 'owner', 'repo', 'path' ),
		),
	),
);

$picked = Intelligence_Provider_Tool_Resolver::pick(
	$file_tools,
	Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_URL
);
intel_assert( 1 === count( $picked ), 'file tool picked' );

$params = Intelligence_Provider_Tool_Resolver::build_params(
	$picked[0],
	Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_URL,
	array(
		'id'    => 'lib/example/class.example-store.php',
		'url'   => 'https://github.example.com/ExampleOrg/example-monorepo/blob/trunk/lib/example/class.example-store.php',
		'extra' => array(
			'owner' => 'ExampleOrg',
			'repo'  => 'example-monorepo',
			'path'  => 'lib/example/class.example-store.php',
			'ref'   => 'trunk',
		),
	)
);
intel_assert( 'ExampleOrg' === ( $params['owner'] ?? '' ), 'file owner extra passed through' );
intel_assert( 'example-monorepo' === ( $params['repo'] ?? '' ), 'file repo extra passed through' );
intel_assert( 'lib/example/class.example-store.php' === ( $params['path'] ?? '' ), 'file path passed through' );
intel_assert( 'trunk' === ( $params['ref'] ?? '' ), 'file ref extra passed through' );

/*
 * Case 9: search param extras — read's search-backed fallback can pass
 * provider-neutral hints, but only when the search tool declares them.
 */
echo "\n[9] search extras passthrough\n";

$path_search_tool = array(
	'name'        => 'search',
	'description' => 'Search code.',
	'inputSchema' => array(
		'type'       => 'object',
		'properties' => array(
			'query'    => array( 'type' => 'string' ),
			'type'     => array( 'type' => 'string', 'enum' => array( 'text', 'path' ) ),
			'projects' => array( 'type' => 'array' ),
		),
		'required'   => array( 'query' ),
	),
);

$params = Intelligence_Provider_Tool_Resolver::build_params(
	$path_search_tool,
	Intelligence_Provider_Tool_Resolver::INTENT_SEARCH,
	array(
		'query' => 'lib/example/class.example-store.php',
		'extra' => array(
			'type'       => 'path',
			'not_a_prop' => 'ignored',
		),
	)
);
intel_assert( 'path' === ( $params['type'] ?? '' ), 'declared search hint passed through' );
intel_assert( ! isset( $params['not_a_prop'] ), 'undeclared search hint dropped' );

echo "\nAll resolver smoke tests passed.\n";
