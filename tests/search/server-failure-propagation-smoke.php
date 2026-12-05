<?php
/**
 * Smoke test: a restrict token whose owning server failed carries that
 * server's failure instead of the "no connected MCP server exposes provider"
 * unmatched stat, and is never classified as provider_unavailable/not_exposed.
 *
 * Run:
 *   php tests/search/server-failure-propagation-smoke.php
 *
 * @package Intelligence\Tests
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

	const INTELLIGENCE_SFP_BUSY = 'ContextExample connection failed: MCP bridge at concurrency limit (8 active clients)';

	$GLOBALS['intelligence_sfp_servers']   = array();
	$GLOBALS['intelligence_sfp_connected'] = array();
	$GLOBALS['intelligence_sfp_failed']    = array();

	class Intelligence_Context_Client {
		public static function all_server_configs( string $agent_slug = '' ): array {
			unset( $agent_slug );
			return (array) $GLOBALS['intelligence_sfp_servers'];
		}

		public static function serves_provider_search( array $sc ): bool {
			return '' !== (string) ( $sc['load_provider_tool'] ?? '' );
		}

		public static function connect( callable $callback, string $agent_slug = '', string $server_key = '', float $timeout = 0.0 ): array {
			unset( $callback, $agent_slug, $timeout );
			if ( isset( $GLOBALS['intelligence_sfp_failed'][ $server_key ] ) ) {
				return array(
					'success' => false,
					'error'   => $GLOBALS['intelligence_sfp_failed'][ $server_key ],
				);
			}
			return array(
				'results'             => array(),
				'stats'               => array(),
				'available_providers' => (array) ( $GLOBALS['intelligence_sfp_connected'][ $server_key ] ?? array() ),
			);
		}

		public static function connect_all( callable $callback, string $agent_slug = '', string $server_key = '', float $per_server_timeout = 0.0, float $total_timeout = 0.0, array $only = array() ): array {
			unset( $callback, $agent_slug, $server_key, $per_server_timeout, $total_timeout, $only );
			$servers = array();
			$results = array();
			foreach ( array_keys( (array) $GLOBALS['intelligence_sfp_servers'] ) as $server ) {
				if ( isset( $GLOBALS['intelligence_sfp_failed'][ $server ] ) ) {
					$servers[ $server ] = array(
						'success' => false,
						'error'   => $GLOBALS['intelligence_sfp_failed'][ $server ],
					);
					$results[ $server ] = array(
						'success' => false,
						'error'   => $GLOBALS['intelligence_sfp_failed'][ $server ],
					);
					continue;
				}
				$servers[ $server ] = array(
					'success' => true,
					'error'   => '',
				);
				// Connected server that ran nothing for the requested tokens.
				$results[ $server ] = array(
					'results'             => array(),
					'stats'               => array(),
					'available_providers' => (array) ( $GLOBALS['intelligence_sfp_connected'][ $server ] ?? array() ),
				);
			}
			return array(
				'success' => true,
				'servers' => $servers,
				'results' => $results,
			);
		}
	}

	class WP_CLI {
		public static function log( $message = '' ): void {
			unset( $message );
		}
	}

	class Intelligence_Sources {
		public static function configured( string $agent_slug = '' ): array {
			unset( $agent_slug );
			return array();
		}

		public static function configured_subscriptions( string $agent_slug = '' ): array {
			unset( $agent_slug );
			return array();
		}
	}

	require_once __DIR__ . '/../../inc/class-intelligence-source-inventory.php';
	require_once __DIR__ . '/../../inc/class-intelligence-provider-diagnostics.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-search-remote.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-search.php';
	require_once __DIR__ . '/../../inc/cli/class-intelligence-command.php';

	$pass = 0;
	$fail = 0;

	$assert = function ( bool $cond, string $msg ) use ( &$pass, &$fail ) {
		if ( $cond ) {
			$pass++;
			echo "  ok  {$msg}\n";
		} else {
			$fail++;
			echo "  FAIL  {$msg}\n";
		}
	};

	$category = new ReflectionMethod( Intelligence_Command::class, 'search_diagnostic_category' );

	// ---- (a) owning server busy: single-server path ---------------------
	$GLOBALS['intelligence_sfp_servers'] = array(
		'example' => array( 'load_provider_tool' => 'load-provider', 'provider_owners' => array( 'slack', 'docs' ) ),
	);
	$GLOBALS['intelligence_sfp_failed']  = array( 'example' => INTELLIGENCE_SFP_BUSY );

	$single = Intelligence_Search_Remote::search(
		'launch',
		array(
			'providers'  => array( 'slack', 'docs' ),
			'agent_slug' => 'test',
		)
	);
	foreach ( array( 'slack', 'docs' ) as $token ) {
		$stat = $single['stats'][ $token ] ?? array();
		$assert( 'unreachable: ' . INTELLIGENCE_SFP_BUSY === ( $stat['error'] ?? '' ), "single-server: {$token} carries the example failure" );
		$assert( empty( $stat['unmatched'] ), "single-server: {$token} is not flagged unmatched" );
		$assert( 'example' === ( $stat['server'] ?? '' ) && 0 === ( $stat['count'] ?? -1 ), "single-server: {$token} is attributed to example with count 0" );
	}

	// ---- (a) + (b) all-servers path -------------------------------------
	$GLOBALS['intelligence_sfp_servers']   = array(
		'example' => array( 'load_provider_tool' => 'load-provider', 'provider_owners' => array( 'slack', 'docs' ) ),
		'wporg'   => array( 'load_provider_tool' => 'load-provider', 'provider_owners' => array( 'trac' ) ),
	);
	$GLOBALS['intelligence_sfp_failed']    = array( 'example' => INTELLIGENCE_SFP_BUSY );
	$GLOBALS['intelligence_sfp_connected'] = array( 'wporg' => array( 'github' ) );

	$multi = Intelligence_Search_Remote::search(
		'launch',
		array(
			'providers'  => array( 'slack', 'docs', 'trac' ),
			'agent_slug' => 'test',
		)
	);
	foreach ( array( 'slack', 'docs' ) as $token ) {
		$stat = $multi['stats'][ $token ] ?? array();
		$assert( 'unreachable: ' . INTELLIGENCE_SFP_BUSY === ( $stat['error'] ?? '' ), "all-servers: {$token} carries the example failure" );
		$assert( empty( $stat['unmatched'] ), "all-servers: {$token} is not flagged unmatched" );
		$assert( 'example' === ( $stat['server'] ?? '' ), "all-servers: {$token} is attributed to its owner example" );
	}
	$trac = $multi['stats']['trac'] ?? array();
	$assert( true === ( $trac['unmatched'] ?? false ), 'all-servers: trac (owned by connected wporg) stays unmatched' );
	$assert( 'example' !== ( $trac['server'] ?? '' ) && ! str_contains( (string) ( $trac['error'] ?? '' ), 'concurrency limit' ), 'all-servers: trac is never attributed to the failed non-owner example' );

	// ---- ownership unknown and every consulted server connected ---------
	$GLOBALS['intelligence_sfp_servers']   = array( 'wporg' => array( 'load_provider_tool' => 'load-provider' ) );
	$GLOBALS['intelligence_sfp_failed']    = array();
	$GLOBALS['intelligence_sfp_connected'] = array( 'wporg' => array( 'github' ) );
	$unknown                               = Intelligence_Search_Remote::search( 'launch', array( 'providers' => array( 'youtube' ), 'agent_slug' => 'test' ) );
	$assert( true === ( $unknown['stats']['youtube']['unmatched'] ?? false ), 'unowned token with all servers connected keeps the unmatched stat' );

	// ---- (c) diagnostic + CLI classification ---------------------------
	$contract  = Intelligence_Provider_Diagnostics::from_search_stats( $multi['stats'] );
	$providers = array_column( $contract['providers'], null, 'provider' );
	$codes     = array();
	foreach ( $contract['diagnostics'] as $diagnostic ) {
		if ( '' !== ( $diagnostic['provider'] ?? '' ) ) {
			$codes[ $diagnostic['provider'] ] = $diagnostic;
		}
	}
	foreach ( array( 'slack', 'docs' ) as $token ) {
		$status = (string) ( $providers[ $token ]['status'] ?? '' );
		$code   = (string) ( $codes[ $token ]['code'] ?? '' );
		$assert( 'unreachable' === $status, "diagnostics: {$token} status is unreachable, not not_exposed (got {$status})" );
		$assert( 'provider_transport_unavailable' === $code, "diagnostics: {$token} code is a transport failure, not provider_unavailable (got {$code})" );
		$cli = (string) $category->invoke( null, $codes[ $token ] ?? array(), $contract['providers'] );
		$assert( 'transport' === $cli, "CLI: {$token} is categorized as transport (got {$cli})" );
	}
	$assert( 'not_exposed' === ( $providers['trac']['status'] ?? '' ), 'diagnostics: genuinely unmatched trac remains not_exposed' );
	$assert( 'unavailable' === $category->invoke( null, $codes['trac'] ?? array(), $contract['providers'] ), 'CLI: genuinely unmatched trac remains unavailable' );

	// Timeout and authentication server failures keep their own classes.
	$timeout = Intelligence_Provider_Diagnostics::from_search_stats( array(
		'slack' => array( 'count' => 0, 'error' => 'unreachable: request timed out', 'server' => 'example', 'timed_out' => true, 'failure_class' => 'timeout_budget' ),
	) );
	$assert( 'timed_out' === ( $timeout['providers'][0]['status'] ?? '' ) && 'server_timeout' === ( $timeout['diagnostics'][0]['code'] ?? '' ), 'timed-out owner failure classifies as timeout' );
	$auth = Intelligence_Provider_Diagnostics::from_search_stats( array(
		'slack' => array( 'count' => 0, 'error' => 'unreachable: HTTP 401 Unauthorized', 'server' => 'example' ),
	) );
	$assert( 'authentication_required' === ( $auth['providers'][0]['status'] ?? '' ) && 'provider_authentication_required' === ( $auth['diagnostics'][0]['code'] ?? '' ), 'authentication owner failure classifies as authentication' );

	echo "\n";
	echo "Server-failure propagation smoke: {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
