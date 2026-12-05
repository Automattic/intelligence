<?php
/**
 * Smoke test for Intelligence_Search_Remote unmatched-filter detection.
 *
 * Validates the helper that closes the long-standing federated-search
 * false-negative where `--in=<unknown-provider>` silently returned
 * "No results" instead of explaining the filter never matched anything.
 *
 * Full integration (real MCP servers + provider discovery) is covered
 * by live `studio wp intelligence search` runs documented in the PR
 * description. This smoke pins the structural contract of the stats
 * entries the orchestrator emits so the CLI footer can render them.
 *
 * Run:
 *   php tests/search/unmatched-filter-smoke.php
 *
 * @package Intelligence\Tests
 * @since   0.7.0
 */

namespace Automattic\PhpMcpClient\Client {
	if ( ! class_exists( __NAMESPACE__ . '\\McpClient' ) ) {
		// phpcs:ignore Squiz.Classes.ClassDeclaration.OpenBraceNewLine
		class McpClient {}
	}
}

namespace {

	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	// Stub the upstream class the dispatcher leans on; the helper-shape
	// tests don't reach it but the require below still wants the symbol.
	if ( ! class_exists( 'Intelligence_Context_Client' ) ) {
		class Intelligence_Context_Client {
			public static function connect( callable $callback, string $agent_slug = '', string $server_key = '' ) {
				return array( 'results' => array(), 'stats' => array() );
			}
			public static function connect_all( callable $callback, string $agent_slug = '', string $server_key = '' ) {
				return array( 'success' => true, 'servers' => array(), 'results' => array() );
			}
			public static function load_provider( $client, $provider, $timeout, $retries, $agent_slug, $server_key ) {
				return array();
			}
			public static function execute_tool_result( $client, $provider, $tool_name, $params, $timeout, $agent_slug, $server_key ): array {
				return array( 'success' => true, 'text' => '' );
			}
		}
	}

	if ( ! class_exists( 'Intelligence_Provider_Tool_Resolver' ) ) {
		class Intelligence_Provider_Tool_Resolver {
			const INTENT_SEARCH = 'search';
			public static function pick( $tools, $intent ) { return array(); }
			public static function build_params( $tool, $intent, $opts ) { return array(); }
		}
	}

	if ( ! class_exists( 'Intelligence_Search_Window' ) ) {
		class Intelligence_Search_Window {
			public static function filter( array $results, array $window ): array { return $results; }
		}
	}

	require_once __DIR__ . '/../../inc/search/class-intelligence-search-remote.php';

	$pass = 0;
	$fail = 0;

	$assert = function ( bool $cond, string $msg ) use ( &$pass, &$fail ) {
		if ( $cond ) {
			$pass++;
			echo "  ok  $msg\n";
		} else {
			$fail++;
			echo "  FAIL  $msg\n";
		}
	};

	// ---- unmatched_filter_stat shape ------------------------------------
	//
	// This helper is the public-facing contract: it builds the stats entry
	// that the CLI footer matches on (`unmatched: true`) to surface the
	// "you asked for X and X doesn't exist" failure mode prominently. The
	// shape needs to stay stable.

	$reflection = new \ReflectionClass( 'Intelligence_Search_Remote' );
	$method     = $reflection->getMethod( 'unmatched_filter_stat' );
	// PHP 8.1+: private-method reflection no longer requires setAccessible.

	$stat = $method->invoke( null, 'slack', array( 'example', 'wporg' ) );

	$assert( 0 === ( $stat['count'] ?? -1 ), 'unmatched stat: count is 0' );
	$assert( true === ( $stat['unmatched'] ?? false ), 'unmatched stat: unmatched flag is true' );
	$assert(
		false !== strpos( (string) ( $stat['error'] ?? '' ), 'no connected MCP server exposes provider "slack"' ),
		'unmatched stat: error names the unmatched token in quotes'
	);
	$assert(
		false !== strpos( (string) ( $stat['error'] ?? '' ), 'example, wporg' ),
		'unmatched stat: error lists consulted servers'
	);

	$stat_empty = $method->invoke( null, 'docs', array() );
	$assert(
		false !== strpos( (string) ( $stat_empty['error'] ?? '' ), 'no MCP servers' ),
		'unmatched stat: error explains when no servers were consulted'
	);

	// ---- search() returns shape includes unmatched on no-server path ----
	//
	// connect_all returns an empty envelope (no servers configured). The
	// orchestrator should still emit unmatched stats for every restrict
	// token, so the user sees what was filtered for, not just silence.

	$result = \Intelligence_Search_Remote::search(
		'q',
		array(
			'providers'  => array( 'slack', 'youtube' ),
			'agent_slug' => 'test',
		)
	);

	$assert( is_array( $result['stats'] ?? null ), 'search() returns stats array' );
	$assert(
		isset( $result['stats']['slack'] ) && true === ( $result['stats']['slack']['unmatched'] ?? false ),
		'search() emits unmatched stat for slack when no servers connected'
	);
	$assert(
		isset( $result['stats']['youtube'] ) && true === ( $result['stats']['youtube']['unmatched'] ?? false ),
		'search() emits unmatched stat for youtube when no servers connected'
	);
	$assert( array() === $result['results'], 'search() returns empty results array on no-server path' );

	// ---- Empty restrict produces no unmatched entries -------------------

	$result_no_restrict = \Intelligence_Search_Remote::search(
		'q',
		array(
			'providers'  => array(),
			'agent_slug' => 'test',
		)
	);

	$assert(
		empty( $result_no_restrict['stats'] ),
		'search() with no restrict and no servers produces empty stats (no unmatched noise)'
	);

	// ---- Summary --------------------------------------------------------

	echo "\n";
	echo "Unmatched-filter smoke: {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
