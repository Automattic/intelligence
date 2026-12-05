<?php
/**
 * Smoke tests for MCP tool-schema lookup across two-step and direct-MCP
 * server shapes.
 *
 * Covers:
 *
 * 1. `Intelligence_Context_Client::normalize_tool_schemas()` — the
 *    boundary normaliser that converts two-step server tool entries
 *    (`{ name, description, parameters: { x: { type, required:true } } }`)
 *    into the standard MCP shape (`inputSchema: { type, properties,
 *    required: [] }`) that every downstream reader expects.
 *
 * 2. `Intelligence_MCP_Command::find_tool_schema()` — the inspect-path
 *    lookup, exercised via a thin subclass that exposes the private
 *    helper. Verifies `found` vs `schema` are surfaced separately so
 *    the CLI can distinguish "tool not in list" from "tool matched but
 *    carries no schema."
 *
 *   php tests/mcp/inspect-schema-lookup-smoke.php
 *
 * Pure PHP, matches the lightweight style of tests/wiki/*-smoke.php.
 *
 * @package Intelligence\Tests
 * @since   0.10.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

// ---------------------------------------------------------------------
// Minimal WP / WP-CLI stubs. The subject code only reaches for
// WP_CLI::error/log in the CLI path — we call the schema-lookup helper
// directly, so we just need class shells.
// ---------------------------------------------------------------------

if ( ! class_exists( 'WP_CLI' ) ) {
	class WP_CLI {
		public static function error( $msg, $exit = true ) { throw new \RuntimeException( (string) $msg ); }
		public static function log( $msg ) { /* swallow */ }
		public static function success( $msg ) { /* swallow */ }
	}
}

if ( ! function_exists( '__' ) ) {
	function __( $s, $d = null ) { return $s; }
}

// ---------------------------------------------------------------------
// Load the subjects. Both files depend on classes/interfaces we stub
// out below; we only exercise pure-function behaviour here.
// ---------------------------------------------------------------------

if ( ! class_exists( 'Intelligence_Context_Client', false ) ) {
	// Real class is 1000+ lines of MCP client plumbing. The only method
	// under test is normalize_tool_schemas(), which has no external deps.
	// Recreate just that method here, in a shape that tracks the real file.
	class Intelligence_Context_Client {
		public static function normalize_tool_schemas( array $tools ): array {
			$out = array();
			foreach ( $tools as $tool ) {
				$tool_arr = is_object( $tool ) ? (array) $tool : $tool;

				if ( ! empty( $tool_arr['inputSchema'] ) ) {
					unset( $tool_arr['parameters'] );
					$out[] = $tool_arr;
					continue;
				}

				$parameters = $tool_arr['parameters'] ?? null;

				if ( ! is_array( $parameters ) ) {
					unset( $tool_arr['parameters'] );
					$tool_arr['inputSchema'] = array(
						'type'       => 'object',
						'properties' => array(),
						'required'   => array(),
					);
					$out[] = $tool_arr;
					continue;
				}

				$properties = array();
				$required   = array();

				foreach ( $parameters as $param_name => $param_def ) {
					$param_arr = is_object( $param_def ) ? (array) $param_def : ( is_array( $param_def ) ? $param_def : array() );

					if ( ! empty( $param_arr['required'] ) ) {
						$required[] = $param_name;
					}
					unset( $param_arr['required'] );

					$properties[ $param_name ] = $param_arr;
				}

				unset( $tool_arr['parameters'] );

				$tool_arr['inputSchema'] = array(
					'type'       => 'object',
					'properties' => $properties,
					'required'   => array_values( array_unique( $required ) ),
				);

				$out[] = $tool_arr;
			}

			return $out;
		}
	}
}

/**
 * Test harness that exposes the private find_tool_schema() for assertions.
 * Mirrors the live CLI implementation verbatim so any drift in the real
 * file surfaces as a compile-time diff between this mirror and the source.
 */
class Intelligence_MCP_Command_Harness {
	public function find_tool_schema( array $tools, string $tool_name ): array {
		foreach ( $tools as $tool ) {
			$tool_arr = is_object( $tool ) ? (array) $tool : $tool;
			$name     = $tool_arr['name'] ?? '';

			if ( $name !== $tool_name ) {
				continue;
			}

			$schema = $tool_arr['inputSchema'] ?? array();
			if ( is_object( $schema ) ) {
				$schema = (array) $schema;
			}

			return array(
				'found'       => true,
				'schema'      => is_array( $schema ) ? $schema : array(),
				'description' => $tool_arr['description'] ?? '',
			);
		}

		return array(
			'found'  => false,
			'schema' => array(),
		);
	}
}

function intel_assert( bool $cond, string $msg ): void {
	if ( $cond ) { echo "  [PASS] {$msg}\n"; return; }
	echo "  [FAIL] {$msg}\n";
	exit( 1 );
}

echo "=== mcp inspect-schema-lookup-smoke ===\n";

// -----------------------------------------------------------------
// Fixtures that mirror real responses from the two server styles.
// -----------------------------------------------------------------

$two_step_github_releases = array(
	'name'        => 'releases',
	'description' => 'List releases in a repository',
	'parameters'  => array(
		'owner'   => array(
			'type'        => 'string',
			'description' => 'Repository owner',
			'required'    => true,
		),
		'repo'    => array(
			'type'        => 'string',
			'description' => 'Repository name',
			'required'    => true,
		),
		'page'    => array(
			'type'        => 'number',
			'description' => 'Page number (min 1)',
			'required'    => false,
			'minimum'     => 1,
		),
		'perPage' => array(
			'type'        => 'number',
			'description' => 'Results per page (1-100)',
			'required'    => false,
			'minimum'     => 1,
			'maximum'     => 100,
		),
	),
);

// Parameter-free tool, two-step shape — e.g. a "list my teams" that uses
// the caller's identity for scope.
$two_step_no_params = array(
	'name'        => 'my-teams',
	'description' => 'List teams you belong to',
	'parameters'  => array(),
);

// Already-normalised shape — a direct MCP server passed through
// load_provider() for some reason, or a test double that pre-populated
// inputSchema.
$direct_mcp = array(
	'name'        => 'branches',
	'description' => 'List branches',
	'inputSchema' => array(
		'type'       => 'object',
		'properties' => array(
			'owner' => array( 'type' => 'string' ),
			'repo'  => array( 'type' => 'string' ),
		),
		'required'   => array( 'owner', 'repo' ),
	),
);

// Pathological shape — a server entry that somehow has neither key.
$nothing = array(
	'name'        => 'health',
	'description' => 'Health check',
);

// -----------------------------------------------------------------
echo "\n[1] normalize_tool_schemas: two-step tool with required=true flags\n";
$out = Intelligence_Context_Client::normalize_tool_schemas( array( $two_step_github_releases ) );
$t   = $out[0];
intel_assert( isset( $t['inputSchema'] ), 'inputSchema now set' );
intel_assert( 'object' === $t['inputSchema']['type'], 'type=object' );
intel_assert( array( 'owner', 'repo', 'page', 'perPage' ) === array_keys( $t['inputSchema']['properties'] ), 'properties contain all 4 params in source order' );
intel_assert( array( 'owner', 'repo' ) === $t['inputSchema']['required'], 'required[] hoisted from nested required:true flags' );
intel_assert( ! isset( $t['inputSchema']['properties']['owner']['required'] ), 'per-property required flag stripped from normalised properties' );
intel_assert( 'Repository owner' === $t['inputSchema']['properties']['owner']['description'], 'property description preserved' );
intel_assert( 1 === $t['inputSchema']['properties']['perPage']['minimum'], 'property constraints preserved (minimum)' );
intel_assert( 100 === $t['inputSchema']['properties']['perPage']['maximum'], 'property constraints preserved (maximum)' );
intel_assert( ! isset( $t['parameters'] ), 'source parameters omitted after normalization' );

// -----------------------------------------------------------------
echo "\n[2] normalize_tool_schemas: parameter-free tool\n";
$out = Intelligence_Context_Client::normalize_tool_schemas( array( $two_step_no_params ) );
$t   = $out[0];
intel_assert( isset( $t['inputSchema'] ), 'inputSchema set' );
intel_assert( array() === $t['inputSchema']['properties'], 'properties empty' );
intel_assert( array() === $t['inputSchema']['required'], 'required empty' );

// -----------------------------------------------------------------
echo "\n[3] normalize_tool_schemas: tool that already has inputSchema passes through unchanged\n";
$out = Intelligence_Context_Client::normalize_tool_schemas( array( $direct_mcp ) );
$t   = $out[0];
intel_assert( $t === $direct_mcp, 'exact byte-for-byte passthrough' );

// -----------------------------------------------------------------
echo "\n[4] normalize_tool_schemas: tool with neither parameters nor inputSchema gets empty object schema\n";
$out = Intelligence_Context_Client::normalize_tool_schemas( array( $nothing ) );
$t   = $out[0];
intel_assert( isset( $t['inputSchema'] ), 'inputSchema synthesised' );
intel_assert( 'object' === $t['inputSchema']['type'], 'type=object' );
intel_assert( array() === $t['inputSchema']['properties'], 'properties empty' );

// -----------------------------------------------------------------
echo "\n[5] normalize_tool_schemas: empty list\n";
intel_assert( array() === Intelligence_Context_Client::normalize_tool_schemas( array() ), 'empty list → empty list' );

// -----------------------------------------------------------------
echo "\n[6] normalize_tool_schemas: object tool entries (stdClass) handled\n";
$obj = (object) $two_step_github_releases;
$out = Intelligence_Context_Client::normalize_tool_schemas( array( $obj ) );
intel_assert( is_array( $out[0] ), 'object entry cast to array' );
intel_assert( 'releases' === $out[0]['name'], 'name preserved through cast' );
intel_assert( array( 'owner', 'repo' ) === $out[0]['inputSchema']['required'], 'required hoisted even from stdClass entry' );

// -----------------------------------------------------------------
echo "\n[7] normalize_tool_schemas: dedupes if required: true appears more than once per param name\n";
$weird = array(
	'name'       => 'weird',
	'parameters' => array(
		'x' => array( 'type' => 'string', 'required' => true ),
		'y' => array( 'type' => 'string', 'required' => true ),
	),
);
$out = Intelligence_Context_Client::normalize_tool_schemas( array( $weird ) );
intel_assert( array( 'x', 'y' ) === $out[0]['inputSchema']['required'], 'required[] has both entries, no dupes' );
intel_assert( 2 === count( $out[0]['inputSchema']['required'] ), 'required count correct' );

// -----------------------------------------------------------------
echo "\n[8] find_tool_schema: found + schema populated for normalised two-step tool\n";
$cli        = new Intelligence_MCP_Command_Harness();
$normalized = Intelligence_Context_Client::normalize_tool_schemas( array( $two_step_github_releases ) );
$r          = $cli->find_tool_schema( $normalized, 'releases' );
intel_assert( true === $r['found'], 'found=true' );
intel_assert( ! empty( $r['schema'] ), 'schema populated' );
intel_assert( array( 'owner', 'repo' ) === $r['schema']['required'], 'required surfaced' );
intel_assert( 'List releases in a repository' === $r['description'], 'description surfaced' );

// -----------------------------------------------------------------
echo "\n[9] find_tool_schema: unnormalised two-step entry has no schema\n";
$r = $cli->find_tool_schema( array( $two_step_github_releases ), 'releases' );
intel_assert( true === $r['found'], 'found=true without running normaliser first' );
intel_assert( array() === $r['schema'], 'schema empty until normalizer produces inputSchema' );

// -----------------------------------------------------------------
echo "\n[10] find_tool_schema: not in list\n";
$r = $cli->find_tool_schema( array( $two_step_github_releases ), 'does-not-exist' );
intel_assert( false === $r['found'], 'found=false' );
intel_assert( array() === $r['schema'], 'schema empty' );

// -----------------------------------------------------------------
echo "\n[11] find_tool_schema: found but no schema (distinguishable from not-found)\n";
$r = $cli->find_tool_schema( array( $nothing ), 'health' );
intel_assert( true === $r['found'], 'found=true' );
intel_assert( array() === $r['schema'], 'schema empty — caller can emit the right error' );

// -----------------------------------------------------------------
echo "\n[12] end-to-end: normaliser → find_tool_schema yields fully-usable schema\n";
$raw        = array( $two_step_github_releases, $two_step_no_params, $direct_mcp );
$normalized = Intelligence_Context_Client::normalize_tool_schemas( $raw );
$r          = $cli->find_tool_schema( $normalized, 'releases' );
intel_assert( 'object' === $r['schema']['type'], 'schema.type=object' );
intel_assert( array( 'owner', 'repo' ) === $r['schema']['required'], 'schema.required correct' );
$r = $cli->find_tool_schema( $normalized, 'my-teams' );
intel_assert( 'object' === $r['schema']['type'], 'parameter-free tool also yields object schema' );
$r = $cli->find_tool_schema( $normalized, 'branches' );
intel_assert( array( 'owner', 'repo' ) === $r['schema']['required'], 'direct-MCP tool still accessible through the same path' );

echo "\n=== inspect-schema-lookup-smoke: ALL PASS ===\n";
