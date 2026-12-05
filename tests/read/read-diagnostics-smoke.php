<?php
/**
 * Smoke tests for read provider/server availability diagnostics.
 *
 * Run:
 *   php tests/read/read-diagnostics-smoke.php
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

	$GLOBALS['intelligence_read_diag_filters']         = array();
	$GLOBALS['intelligence_read_diag_providers']       = array( 'example' => array() );
	$GLOBALS['intelligence_read_diag_load_result']     = array();
	$GLOBALS['intelligence_read_diag_execute_result']  = '';
	$GLOBALS['intelligence_read_diag_servers']         = array( 'example' );
	$GLOBALS['intelligence_read_diag_connect_failure'] = '';

	if ( ! function_exists( 'add_filter' ) ) {
		function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
			$GLOBALS['intelligence_read_diag_filters'][ $hook ][ $priority ][] = array( $callback, $accepted_args );
		}
	}

	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( string $hook, $value, ...$args ) {
			if ( empty( $GLOBALS['intelligence_read_diag_filters'][ $hook ] ) ) {
				return $value;
			}

			ksort( $GLOBALS['intelligence_read_diag_filters'][ $hook ] );
			foreach ( $GLOBALS['intelligence_read_diag_filters'][ $hook ] as $callbacks ) {
				foreach ( $callbacks as $callback ) {
					$value = $callback[0]( ...array_slice( array_merge( array( $value ), $args ), 0, $callback[1] ) );
				}
			}

			return $value;
		}
	}

	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $data, $flags = 0 ) {
			return json_encode( $data, $flags );
		}
	}

	if ( ! class_exists( 'Intelligence_Context_Client' ) ) {
		class Intelligence_Context_Client {
			public static function connect_all( callable $callback, string $agent_slug = '', string $server_key = '' ): array {
				unset( $agent_slug, $server_key );

				$servers = (array) $GLOBALS['intelligence_read_diag_servers'];
				if ( empty( $servers ) ) {
					return array(
						'success' => false,
						'error'   => 'No context servers configured. Run setup to configure a context server.',
					);
				}

				$results = array();
				$status  = array();
				foreach ( $servers as $server ) {
					$providers          = $GLOBALS['intelligence_read_diag_providers'][ $server ] ?? array();
					$results[ $server ] = $callback( new \Automattic\PhpMcpClient\Client\McpClient(), (array) $providers, (string) $server );
					$status[ $server ]  = array(
						'success' => true,
						'error'   => '',
						'label'   => strtoupper( (string) $server ),
					);
				}

				return array(
					'success' => true,
					'servers' => $status,
					'results' => $results,
				);
			}

			public static function connect( callable $callback, string $agent_slug = '', string $server_key = '' ): array {
				unset( $agent_slug );

				if ( '' !== $GLOBALS['intelligence_read_diag_connect_failure'] ) {
					return array(
						'success' => false,
						'error'   => $GLOBALS['intelligence_read_diag_connect_failure'],
					);
				}

				$providers = $GLOBALS['intelligence_read_diag_providers'][ $server_key ] ?? array();
				return $callback( new \Automattic\PhpMcpClient\Client\McpClient(), (array) $providers, $server_key );
			}

			public static function context_provider( string $slug, string $agent_slug = '', string $server_key = '' ): string {
				unset( $agent_slug, $server_key );
				return $slug;
			}

			public static function load_provider( $client, string $provider, float $timeout = 45.0, int $retries = 2, string $agent_slug = '', string $server_key = '' ): array {
				unset( $client, $provider, $timeout, $retries, $agent_slug, $server_key );
				return $GLOBALS['intelligence_read_diag_load_result'];
			}

			public static function execute_tool( $client, string $provider, string $tool, array $params = array(), float $timeout = 30.0, string $agent_slug = '', string $server_key = '' ): string {
				unset( $client, $provider, $tool, $params, $timeout, $agent_slug, $server_key );
				return (string) $GLOBALS['intelligence_read_diag_execute_result'];
			}
		}
	}

	require_once __DIR__ . '/../../inc/read/class-intelligence-read-envelope.php';
	require_once __DIR__ . '/../../inc/class-intelligence-mcp-response.php';
	require_once __DIR__ . '/../../inc/read/class-intelligence-read-ref-parser.php';
	require_once __DIR__ . '/../../inc/read/class-intelligence-read-url-matchers.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-provider-tool-resolver.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-search-normalizer.php';
	require_once __DIR__ . '/../../inc/read/class-intelligence-read-hydration.php';
	require_once __DIR__ . '/../../inc/read/class-intelligence-read-remote.php';
	require_once __DIR__ . '/../../inc/read/class-intelligence-read.php';

	add_filter(
		'intelligence_read_resolvers',
		static function ( array $declarations ): array {
			$declarations[] = array(
				'provider'  => 'docs',
				'resolvers' => array(
					array(
						'pattern' => '~^https?://docs\.example\.test/(?<id>[^?#]+)(?:[?#].*)?$~i',
						'id'      => '$id',
					),
				),
			);
			return $declarations;
		}
	);

	$pass = 0;
	$fail = 0;

	$assert = function ( bool $condition, string $message, array $context = array() ) use ( &$pass, &$fail ): void {
		if ( $condition ) {
			++$pass;
			echo "  ok  {$message}\n";
			return;
		}

		++$fail;
		echo "  FAIL  {$message}" . ( empty( $context ) ? '' : ': ' . wp_json_encode( $context ) ) . "\n";
	};

	$code = static function ( array $envelope ): string {
		return (string) ( $envelope['diagnostics'][0]['code'] ?? '' );
	};

	echo "=== read-diagnostics-smoke ===\n";

	$unknown = Intelligence_Read::run( array( 'ref' => 'https://unknown.example.test/resource' ) );
	$assert( 'read_unknown_url_resolver' === $code( $unknown ), 'unknown URL includes resolver diagnostic', $unknown );

	$GLOBALS['intelligence_read_diag_providers']   = array( 'example' => array( 'github' ) );
	$GLOBALS['intelligence_read_diag_load_result'] = array();
	$unavailable = Intelligence_Read::run( array( 'ref' => 'docs:alpha' ) );
	$assert( 'read_provider_unavailable' === $code( $unavailable ), 'unavailable provider includes provider diagnostic', $unavailable );
	$assert( 'not-exposed' === ( $unavailable['providers'][0]['status'] ?? '' ), 'unavailable provider uses not-exposed status', $unavailable );

	$GLOBALS['intelligence_read_diag_providers']   = array( 'example' => array( 'docs' ) );
	$GLOBALS['intelligence_read_diag_load_result'] = array( 'error' => 'HTTP 503 provider unavailable' );
	$load_failed = Intelligence_Read::run( array( 'ref' => 'docs:alpha' ) );
	$assert( 'read_provider_load_failed' === $code( $load_failed ), 'provider load failure includes diagnostic', $load_failed );
	$assert( 'load-failed' === ( $load_failed['providers'][0]['status'] ?? '' ), 'provider load failure uses load-failed status', $load_failed );

	$GLOBALS['intelligence_read_diag_load_result'] = array(
		array(
			'name'        => 'post-message',
			'inputSchema' => array(
				'type'       => 'object',
				'properties' => array( 'body' => array( 'type' => 'string' ) ),
			),
		),
	);
	$no_read_tool = Intelligence_Read::run( array( 'ref' => 'docs:alpha' ) );
	$assert( 'read_no_fetch_tool' === $code( $no_read_tool ), 'provider with no read/search tool includes diagnostic', $no_read_tool );
	$assert( 'raw-only' === ( $no_read_tool['providers'][0]['status'] ?? '' ), 'provider with no read/search tool uses raw-only status', $no_read_tool );

	$GLOBALS['intelligence_read_diag_load_result']    = array(
		array(
			'name'        => 'search',
			'inputSchema' => array(
				'type'       => 'object',
				'properties' => array( 'query' => array( 'type' => 'string' ) ),
			),
		),
	);
	$GLOBALS['intelligence_read_diag_execute_result'] = wp_json_encode( array( 'items' => array() ) );
	$fallback_failed = Intelligence_Read::run( array( 'ref' => 'docs:alpha' ) );
	$assert( 'read_search_fallback_failed' === $code( $fallback_failed ), 'failed search fallback includes diagnostic', $fallback_failed );
	$assert( 'searchable' === ( $fallback_failed['providers'][0]['status'] ?? '' ), 'failed search fallback preserves searchable provider status', $fallback_failed );

	$GLOBALS['intelligence_read_diag_connect_failure'] = 'ContextExample connection failed: ECONNREFUSED';
	$server_failed = Intelligence_Read::run(
		array(
			'ref'        => 'docs:alpha',
			'server_key' => 'example',
		)
	);
	$assert( 'read_server_unreachable' === $code( $server_failed ), 'single-server connection failure includes diagnostic', $server_failed );

	$GLOBALS['intelligence_read_diag_connect_failure'] = '';
	$GLOBALS['intelligence_read_diag_servers']         = array();
	$no_servers = Intelligence_Read::run( array( 'ref' => 'docs:alpha' ) );
	$assert( 'read_no_context_servers' === $code( $no_servers ), 'missing context servers include diagnostic', $no_servers );

	$GLOBALS['intelligence_read_diag_servers']     = array( 'example' );
	$GLOBALS['intelligence_read_diag_providers']   = array( 'example' => array( 'github' ) );
	$GLOBALS['intelligence_read_diag_load_result'] = array();
	$bulk = Intelligence_Read::run(
		array(
			'refs' => array(
				'https://unknown.example.test/resource',
				'docs:alpha',
			),
		)
	);
	$assert( 1 === (int) ( $bulk['stats']['diagnostics']['read_unknown_url_resolver'] ?? 0 ), 'bulk stats count unknown URL diagnostics', $bulk );
	$assert( 1 === (int) ( $bulk['stats']['diagnostics']['read_provider_unavailable'] ?? 0 ), 'bulk stats count provider diagnostics', $bulk );

	echo "\nRead diagnostics smoke: {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
