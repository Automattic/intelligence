<?php
/**
 * Deterministic coverage for provider-neutral structured search operators.
 *
 * Run:
 *   php tests/search/structured-operators-smoke.php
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
	if ( ! defined( 'WP_CLI' ) ) {
		define( 'WP_CLI', true );
	}

	$GLOBALS['intelligence_structured_operator_filters'] = array();
	$GLOBALS['intelligence_structured_operator_input']   = array();
	$GLOBALS['intelligence_structured_operator_context'] = array();
	$GLOBALS['intelligence_structured_operator_params']  = array();

	function add_filter( $hook, $callback ) {
		$GLOBALS['intelligence_structured_operator_filters'][ $hook ][] = $callback;
	}

	function apply_filters( $hook, $value ) {
		$args = func_get_args();
		array_shift( $args );
		foreach ( $GLOBALS['intelligence_structured_operator_filters'][ $hook ] ?? array() as $callback ) {
			$args[0] = call_user_func_array( $callback, $args );
		}
		return $args[0];
	}

	function wp_json_encode( $value, $flags = 0 ) {
		return json_encode( $value, $flags );
	}

	class WP_CLI {
		public static function log( string $message ): void {}
		public static function error( string $message ): void { throw new \RuntimeException( $message ); }
	}

	class Intelligence_SearchAbility {
		public static function execute( array $input ): array {
			$GLOBALS['intelligence_structured_operator_input'] = $input;
			return array( 'results' => array(), 'stats' => array() );
		}
	}

	class Intelligence_Context_Client {
		public static function without_cli_logs( callable $callback ) {
			return $callback();
		}
		public static function connect( callable $callback, string $agent_slug = '', string $server_key = '' ) {
			unset( $agent_slug );
			return $callback( new \Automattic\PhpMcpClient\Client\McpClient(), array( 'unsupported' ), $server_key );
		}
		public static function load_provider( $client, $provider, $timeout, $retries, $agent_slug, $server_key ) {
			unset( $client, $provider, $timeout, $retries, $agent_slug, $server_key );
			return array( array( 'name' => 'search', 'inputSchema' => array() ) );
		}
		public static function execute_tool_result( $client, $provider, $tool_name, $params, $timeout, $agent_slug, $server_key ): array {
			unset( $client, $provider, $tool_name, $timeout, $agent_slug, $server_key );
			$GLOBALS['intelligence_structured_operator_params'][] = $params;
			return array( 'success' => true, 'text' => '{"items":[]}' );
		}
	}

	class Intelligence_Provider_Tool_Resolver {
		const INTENT_SEARCH = 'search';
		public static function pick( $tools, $intent ) { unset( $intent ); return $tools; }
		public static function build_params( $tool, $intent, $opts ) { unset( $tool, $intent ); return array( 'query' => $opts['query'], 'extra' => $opts['extra'] ); }
	}

	class Intelligence_Search_Normalizer {
		public static function normalize_with_diagnostics( $raw, $provider, $label ): array {
			unset( $raw, $provider, $label );
			return array( 'results' => array(), 'diagnostics' => array() );
		}
	}

	require_once __DIR__ . '/../../inc/search/class-intelligence-search-operator-translator.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-search-remote.php';
	require_once __DIR__ . '/../../inc/cli/class-intelligence-command.php';

	$pass = 0;
	$fail = 0;
	$assert = function ( bool $condition, string $message ) use ( &$pass, &$fail ) {
		if ( $condition ) {
			++$pass;
			echo "  ok  {$message}\n";
			return;
		}
		++$fail;
		echo "  FAIL  {$message}\n";
	};

	$command = new Intelligence_Command();
	$command->search( array( 'ownership' ), array( 'assignee' => '@jdoe', 'team' => 'team-updates', 'limit' => 50 ) );
	$parsed = $GLOBALS['intelligence_structured_operator_input']['operators'] ?? array();
	$assert( array( 'assignee' => '@jdoe', 'team' => 'team-updates' ) === $parsed, 'CLI parses assignee and team as distinct canonical operators' );
	$assert( 25 === ( $GLOBALS['intelligence_structured_operator_input']['per_source'] ?? 0 ), 'ordinary CLI search preserves balanced per-source pool behavior' );
	$command->search( array( 'ownership' ), array( 'in' => 'zendesk', 'limit' => 50, 'exhaustive' => true ) );
	$assert( 50 === ( $GLOBALS['intelligence_structured_operator_input']['per_source'] ?? 0 ), 'single explicit exhaustive source receives the full requested limit' );

	add_filter(
		'intelligence_search_operator_translators',
		static function ( array $translators ): array {
			$translators[] = array(
				'providers' => array( 'tracked' ),
				'translate' => static function ( string $query, array $operators, array $context ): array {
					$GLOBALS['intelligence_structured_operator_context'] = $context;
					return array( 'query' => $query, 'consumed' => array( 'assignee', 'team' ) );
				},
			);
			return $translators;
		}
	);

	$operators = Intelligence_Search_Operator_Translator::normalize( array( 'ASSIGNEE' => ' @jdoe ', 'team' => array( 'team-updates' ) ) );
	$translation = Intelligence_Search_Operator_Translator::apply( 'tracked', 'ownership', $operators, array( 'server_key' => 'test' ) );
	$assert( array( 'assignee' => '@jdoe', 'team' => 'team-updates' ) === $operators && 'tracked' === ( $GLOBALS['intelligence_structured_operator_context']['provider'] ?? '' ), 'normalized assignee and team reach the provider translator' );
	$assert( array( 'assignee', 'team' ) === $translation['consumed'] && array() === Intelligence_Search_Operator_Translator::unmatched( $operators, $translation['consumed'] ), 'provider consumption removes assignee and team from unmatched operators' );

	$unsupported = Intelligence_Search_Remote::search(
		'ownership',
		array(
			'providers'  => array( 'unsupported' ),
			'server_key' => 'test',
			'operators'  => $operators,
			'debug_plan' => true,
		)
	);
	$operator_stat = $unsupported['stats']['unsupported:operators'] ?? array();
	$debug_entry   = $unsupported['stats']['unsupported']['debug'][0] ?? array();
	$assert( array( 'assignee', 'team' ) === ( $operator_stat['unmatched'] ?? null ) && false === ( $operator_stat['had_match'] ?? true ), 'unsupported providers report assignee and team as unmatched' );
	$assert( $operators === ( $debug_entry['operators'] ?? null ) && array() === ( $debug_entry['consumed'] ?? null ) && array( 'assignee', 'team' ) === ( $debug_entry['unmatched'] ?? null ), 'debug plan records normalized, consumed, and unmatched operator state' );

	add_filter(
		'intelligence_search_window_translation',
		static function ( array $translation, string $provider, array $window, array $context ): array {
			$GLOBALS['intelligence_structured_window_context'] = compact( 'provider', 'window', 'context' );
			return array( 'query' => $translation['query'] . ' translated-window', 'extra' => array( 'window_mode' => 'provider-neutral' ) );
		}
	);
	Intelligence_Search_Remote::search(
		'ownership',
		array( 'providers' => array( 'tracked' ), 'server_key' => 'test', 'operators' => $operators, 'window' => array( 'after' => '2026-07-01T00:00:00+00:00', 'before' => '', 'label' => 'after 2026-07-01' ) )
	);
	$window_params = end( $GLOBALS['intelligence_structured_operator_params'] ) ?: array();
	$window_context = $GLOBALS['intelligence_structured_window_context'] ?? array();
	$assert( 'ownership translated-window' === ( $window_params['query'] ?? '' ) && array( 'window_mode' => 'provider-neutral' ) === ( $window_params['extra'] ?? null ) && 'tracked' === ( $window_context['provider'] ?? '' ) && 'test' === ( $window_context['context']['server_key'] ?? '' ) && 'search' === ( $window_context['context']['tools'][0]['name'] ?? '' ), 'window translation receives normalized context and supplies the exact per-tool query and extra params' );

	$GLOBALS['intelligence_structured_operator_filters']['intelligence_search_window_translation'] = array(
		static fn() => array( 'query' => array(), 'extra' => 'invalid' ),
	);
	Intelligence_Search_Remote::search( 'ownership', array( 'providers' => array( 'tracked' ), 'server_key' => 'test', 'operators' => $operators ) );
	$malformed_params = end( $GLOBALS['intelligence_structured_operator_params'] ) ?: array();
	$assert( 'ownership' === ( $malformed_params['query'] ?? '' ) && array() === ( $malformed_params['extra'] ?? null ), 'malformed window translations preserve the operator-translated query and extra params' );

	echo "\nStructured operators smoke: {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
