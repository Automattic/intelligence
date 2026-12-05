<?php
/**
 * Smoke test for structurally unsatisfiable provider search scopes.
 *
 * Run:
 *   php tests/search/scope-exclusions-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace Automattic\PhpMcpClient\Client {
	if ( ! class_exists( __NAMESPACE__ . '\\McpClient' ) ) {
		class McpClient {}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	$GLOBALS['intelligence_scope_filters'] = array();
	$GLOBALS['intelligence_scope_requests'] = array();

	function add_filter( $hook, $callback ) {
		$GLOBALS['intelligence_scope_filters'][ $hook ][] = $callback;
	}

	function apply_filters( $hook, $value ) {
		$args = func_get_args();
		array_shift( $args );
		foreach ( $GLOBALS['intelligence_scope_filters'][ $hook ] ?? array() as $callback ) {
			$args[0] = call_user_func_array( $callback, $args );
		}
		return $args[0];
	}

	function wp_json_encode( $value, $flags = 0 ) {
		return json_encode( $value, $flags );
	}

	class WP_CLI {
		public static $lines = array();
		public static function log( $message = '' ): void { self::$lines[] = (string) $message; }
		public static function error( $message ): void { throw new \RuntimeException( (string) $message ); }
	}

	class Intelligence_Context_Client {
		public static function connect( callable $callback, string $agent_slug = '', string $server_key = '', float $timeout = 0.0 ): array {
			unset( $agent_slug, $timeout );
			return $callback( new \Automattic\PhpMcpClient\Client\McpClient(), array( 'slack' ), $server_key );
		}
		public static function load_provider( $client, $provider, $timeout, $retries, $agent_slug, $server_key ): array {
			unset( $client, $provider, $timeout, $retries, $agent_slug, $server_key );
			return array( array( 'name' => 'search', 'inputSchema' => array() ) );
		}
		public static function execute_tool_result( $client, $provider, $tool, $params, $timeout, $agent_slug, $server_key ): array {
			unset( $client, $provider, $tool, $timeout, $agent_slug, $server_key );
			$GLOBALS['intelligence_scope_requests'][] = $params;
			return array( 'success' => true, 'text' => '{"items":[]}' );
		}
	}

	class Intelligence_Provider_Tool_Resolver {
		const INTENT_SEARCH = 'search';
		public static function pick( $tools, $intent ): array { unset( $intent ); return $tools; }
		public static function build_params( $tool, $intent, $opts ): array { unset( $tool, $intent ); return array( 'query' => $opts['query'] ); }
	}

	class Intelligence_Search_Normalizer {
		public static function normalize_with_diagnostics( $raw, $provider, $label ): array {
			unset( $raw, $provider, $label );
			return array( 'results' => array(), 'diagnostics' => array() );
		}
	}

	require_once __DIR__ . '/../../inc/search/class-intelligence-search-operator-translator.php';
	require_once __DIR__ . '/../../inc/search/translators/class-intelligence-slack-search-translator.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-search-remote.php';
	require_once __DIR__ . '/../../inc/cli/class-intelligence-command.php';
	Intelligence_Slack_Search_Translator::register();

	$pass = 0;
	$fail = 0;
	$assert = function ( bool $condition, string $message ) use ( &$pass, &$fail ): void {
		if ( $condition ) {
			++$pass;
			echo "  ok  {$message}\n";
			return;
		}
		++$fail;
		echo "  FAIL  {$message}\n";
	};

	$operators   = array( 'channel' => '@jdoe' );
	$translation = Intelligence_Search_Operator_Translator::apply( 'slack', 'static site importer', $operators );
	$assert( array( 'dm' ) === $translation['scope_classes'], '@person channel scopes classify as dm' );

	$unexcluded = Intelligence_Search_Remote::search(
		'static site importer',
		array( 'providers' => array( 'slack' ), 'server_key' => 'example', 'operators' => $operators )
	);
	$assert( 1 === count( $GLOBALS['intelligence_scope_requests'] ) && 'in:@jdoe static site importer' === ( $GLOBALS['intelligence_scope_requests'][0]['query'] ?? '' ), 'without a declaration, the translated query is executed unchanged' );
	$assert( empty( $unexcluded['stats']['slack']['scope_refusals'] ), 'without a declaration, no scope refusal is recorded' );

	add_filter(
		'intelligence_provider_scope_exclusions',
		static function ( array $exclusions, string $provider, string $server_key, string $tool ): array {
			if ( 'slack' === $provider && 'example' === $server_key && 'search' === $tool ) {
				$exclusions['dm'] = array(
					'reason'      => 'provider search never returns DMs',
					'suggest_ref' => 'slack:dm:<person>',
				);
			}
			return $exclusions;
		}
	);

	$GLOBALS['intelligence_scope_requests'] = array();
	$refused = Intelligence_Search_Remote::search(
		'static site importer',
		array( 'providers' => array( 'slack' ), 'server_key' => 'example', 'operators' => $operators, 'debug_plan' => true )
	);
	$refusal = $refused['stats']['slack']['scope_refusals'][0] ?? array();
	$debug   = $refused['stats']['slack']['debug'][0] ?? array();
	$assert( array() === $GLOBALS['intelligence_scope_requests'] && 'dm' === ( $refusal['scope_class'] ?? '' ), 'declared dm exclusion skips the provider tool' );
	$assert( 'scope-refused' === ( $debug['skipped'] ?? '' ) && 0 === ( $debug['requests_sent'] ?? null ) && 'provider search never returns DMs' === ( $debug['scope_exclusions']['dm']['reason'] ?? '' ), 'debug plan records the scope class, declaration, and zero requests' );
	$refused_contract = Intelligence_Provider_Diagnostics::from_search_stats( $refused['stats'] );
	$assert( 'scope-refused' === ( $refused['stats']['slack']['skipped'] ?? '' ) && 'not_searched' === ( $refused_contract['providers'][0]['outcome'] ?? '' ), 'fully scope-refused provider is canonically not searched' );

	WP_CLI::$lines = array();
	$footer            = new \ReflectionMethod( 'Intelligence_Command', 'print_search_footer' );
	$footer->invoke( null, $refused_contract['providers'], $refused_contract['diagnostics'], $refused['stats'], array(), true );
	$output = implode( "\n", WP_CLI::$lines );
	$assert( false !== strpos( $output, '! scope refused — example/slack search: DM-scoped query cannot match (provider search never returns DMs). Try: wp intelligence read slack:dm:<person>' ), 'standard output renders the refusal and suggested ref' );
	$assert( false !== strpos( $output, 'skipped=scope-refused requests=0 scope=dm') && false !== strpos( $output, '"suggest_ref":"slack:dm:<person>"' ), 'debug output renders the skipped tool and declaring filter result' );

	WP_CLI::$lines = array();
	$timeout_stats = array(
		'slow/slack' => array(
			'count'      => 0,
			'error'      => 'Context-server request time budget exhausted.',
			'timed_out'  => true,
			'next_steps' => array( 'wp intelligence search "<query>" --in=slack --server=slow', 'wp intelligence search "<query>" --local' ),
		),
	);
	$timeout_contract = Intelligence_Provider_Diagnostics::from_search_stats( $timeout_stats );
	$footer->invoke(
		null,
		$timeout_contract['providers'],
		$timeout_contract['diagnostics'],
		$timeout_stats,
		array(),
		false
	);
	$timeout_output = implode( "\n", WP_CLI::$lines );
	$assert( false !== strpos( $timeout_output, 'try: wp intelligence search "<query>" --in=slack --server=slow' ) && false !== strpos( $timeout_output, 'try: wp intelligence search "<query>" --local' ), 'standard output renders timeout narrowing commands alongside partial-result diagnostics' );

	echo "\nScope exclusions smoke: {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
