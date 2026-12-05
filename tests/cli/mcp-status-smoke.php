<?php
/**
 * Smoke test for `wp intelligence mcp status` server/provider diagnostics.
 *
 * Run:
 *   php tests/cli/mcp-status-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace WP_CLI\Utils {
	function format_items( $format, $items, $fields ) {
		unset( $format );
		foreach ( $items as $item ) {
			$row = array();
			foreach ( $fields as $field ) {
				$row[] = (string) ( $item[ $field ] ?? '' );
			}
			\WP_CLI::log( implode( ' | ', $row ) );
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	if ( ! class_exists( 'WP_CLI' ) ) {
		class WP_CLI {
			public static $lines = array();

			public static function log( $message = '' ) {
				self::$lines[] = (string) $message;
			}

			public static function error( $message ) {
				throw new \RuntimeException( (string) $message );
			}

			public static function warning( $message ) {
				self::$lines[] = 'WARNING: ' . (string) $message;
			}
		}
	}

	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $data, $flags = 0 ) {
			return json_encode( $data, $flags );
		}
	}

	if ( ! class_exists( 'Intelligence_Context_Client' ) ) {
		class Intelligence_Context_Client {
			public static $configs       = array();
			public static $providers     = array();
			public static $connect_error = '';
			public static $loaded        = array();

			public static function all_server_configs( string $agent_slug = '' ): array {
				unset( $agent_slug );
				return self::$configs;
			}

			public static function connect_all( callable $callback, string $agent_slug = '', string $server_key = '' ): array {
				unset( $agent_slug );
				if ( '' !== self::$connect_error ) {
					return array(
						'success' => false,
						'error'   => self::$connect_error,
					);
				}

				$configs = self::$configs;
				if ( '' !== $server_key ) {
					$configs = isset( $configs[ $server_key ] ) ? array( $server_key => $configs[ $server_key ] ) : array();
				}

				$servers = array();
				$results = array();
				foreach ( $configs as $key => $config ) {
					if ( ! empty( $config['fail'] ) ) {
						$servers[ $key ] = array(
							'success' => false,
							'error'   => 'fixture connection failed',
							'label'   => $config['server_label'] ?? $key,
						);
						$results[ $key ] = array(
							'success' => false,
							'error'   => 'fixture connection failed',
						);
						continue;
					}

					$result          = $callback( (object) array(), self::$providers[ $key ] ?? array(), $key );
					$results[ $key ] = $result;
					$servers[ $key ] = array(
						'success' => ! empty( $result['success'] ),
						'error'   => $result['error'] ?? '',
						'label'   => $config['server_label'] ?? $key,
					);
				}

				return array(
					'success' => true,
					'servers' => $servers,
					'results' => $results,
				);
			}

			public static function load_provider( $client, string $provider, float $timeout = 30.0, int $retries = 1, string $agent_slug = '', string $server_key = '' ): array {
				unset( $client, $timeout, $retries, $agent_slug );
				self::$loaded[] = array( $server_key, $provider );
				return array();
			}
		}
	}

	require_once __DIR__ . '/../../inc/cli/class-intelligence-mcp-command.php';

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

	Intelligence_Context_Client::$configs   = array(
		'example' => array(
			'server_label'       => 'Example',
			'transport'          => 'stdio',
			'load_provider_tool' => 'load-provider',
		),
		'empty'   => array(
			'server_label'       => 'Empty',
			'transport'          => 'streamable-http',
			'load_provider_tool' => 'load-provider',
		),
		'wporg'   => array(
			'server_label' => 'WP.org',
			'transport'    => 'streamable-http',
		),
		'down'    => array(
			'server_label'       => 'Down',
			'transport'          => 'stdio',
			'load_provider_tool' => 'load-provider',
			'fail'               => true,
		),
	);
	Intelligence_Context_Client::$providers = array(
		'example' => array( 'slack', 'github' ),
		'empty'   => array(),
		'wporg'   => array(),
	);

	WP_CLI::$lines = array();
	( new Intelligence_MCP_Command() )->status( array(), array() );
	$output = implode( "\n", WP_CLI::$lines );

	$assert( false !== strpos( $output, 'example | Example | two-step | stdio | ok | slack, github |' ), 'status reports connected two-step provider discovery' );
	$assert( false !== strpos( $output, 'empty | Empty | two-step | streamable-http | warning | none | provider_discovery_empty' ), 'status warns when two-step provider discovery is empty' );
	$assert( false !== strpos( $output, 'wporg | WP.org | direct | streamable-http | ok | n/a |' ), 'status marks direct MCP provider discovery as not applicable' );
	$assert( false !== strpos( $output, 'down | Down | two-step | stdio | error | none | mcp_server_connection_failed' ), 'status reports unreachable server errors' );
	$assert( array() === Intelligence_Context_Client::$loaded, 'status does not load provider tools' );

	WP_CLI::$lines = array();
	( new Intelligence_MCP_Command() )->status( array(), array( 'server' => 'example', 'format' => 'json', 'agent' => 'agent-one' ) );
	$json = json_decode( implode( "\n", WP_CLI::$lines ), true );
	$assert( is_array( $json ), 'status --format=json emits JSON' );
	$assert( 'agent-one' === ( $json['agent_slug'] ?? '' ), 'json includes requested agent slug' );
	$assert( 1 === count( $json['servers'] ?? array() ), 'json honors server filter' );
	$assert( array( 'slack', 'github' ) === ( $json['servers'][0]['provider_discovery']['providers'] ?? array() ), 'json includes discovered provider names' );

	WP_CLI::$lines = array();
	( new Intelligence_MCP_Command() )->status( array(), array( 'server' => 'missing', 'format' => 'json' ) );
	$unknown = json_decode( implode( "\n", WP_CLI::$lines ), true );
	$assert( false === ( $unknown['success'] ?? true ), 'unknown server returns unsuccessful payload' );
	$assert( 'mcp_server_unknown' === ( $unknown['diagnostics'][0]['code'] ?? '' ), 'unknown server includes stable diagnostic code' );
	$assert( in_array( 'example', $unknown['diagnostics'][0]['available_keys'] ?? array(), true ), 'unknown server includes available-key guidance' );

	Intelligence_Context_Client::$configs = array();
	WP_CLI::$lines                        = array();
	( new Intelligence_MCP_Command() )->status( array(), array( 'format' => 'json' ) );
	$missing = json_decode( implode( "\n", WP_CLI::$lines ), true );
	$assert( false === ( $missing['success'] ?? true ), 'missing config returns unsuccessful payload' );
	$assert( 'mcp_servers_missing' === ( $missing['diagnostics'][0]['code'] ?? '' ), 'missing config includes stable diagnostic code' );

	Intelligence_Context_Client::$configs       = array( 'example' => array( 'server_label' => 'Example', 'load_provider_tool' => 'load-provider' ) );
	Intelligence_Context_Client::$connect_error = 'php-mcp-client runtime dependency is missing.';
	WP_CLI::$lines                              = array();
	( new Intelligence_MCP_Command() )->status( array(), array( 'format' => 'json' ) );
	$error = json_decode( implode( "\n", WP_CLI::$lines ), true );
	$assert( false === ( $error['success'] ?? true ), 'connect_all failure returns unsuccessful payload' );
	$assert( 'mcp_status_failed' === ( $error['diagnostics'][0]['code'] ?? '' ), 'connect_all failure includes stable diagnostic code' );

	echo "\n";
	echo "MCP status smoke: {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
