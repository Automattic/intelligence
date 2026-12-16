<?php
/**
 * Smoke test for fair aggregate deadline allocation across context servers.
 *
 * Run:
 *   php tests/mcp/federated-deadline-fairness-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace Automattic\PhpMcpClient\Client {
	if ( ! class_exists( __NAMESPACE__ . '\\McpClient' ) ) {
		class McpClient {
			public static array $connect_timeouts = array();
			private static int $connect_count = 0;

			public function __construct( $transport = null, $capabilities = null, string $client_name = '', string $client_version = '' ) {
				unset( $transport, $capabilities, $client_name, $client_version );
			}

			public function connect( float $timeout = 30.0 ): void {
				self::$connect_timeouts[] = $timeout;
				++self::$connect_count;
				if ( self::$connect_count <= 3 ) {
					// Leave a deterministic margin for dispatch bookkeeping.
					usleep( (int) round( $timeout * 750000 ) );
					throw new \RuntimeException( 'Connection timed out.' );
				}
			}

			public function listTools( ?string $cursor = null, float $timeout = 30.0 ): array {
				unset( $cursor, $timeout );
				return array(
					'tools' => array(
						array(
							'name'        => 'load-provider',
							'inputSchema' => array(
								'properties' => array(
									'provider' => array( 'enum' => array( 'healthy' ) ),
								),
							),
						),
					),
				);
			}
		}

		class ClientCapabilities {}
	}
}

namespace Automattic\PhpMcpClient\Transport {
	if ( ! class_exists( __NAMESPACE__ . '\\AbstractTransport' ) ) {
		abstract class AbstractTransport {
			protected bool $connected = false;
		}
	}
}

namespace Automattic\PhpMcpClient\Exception {
	if ( ! class_exists( __NAMESPACE__ . '\\TransportException' ) ) {
		class TransportException extends \RuntimeException {}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}
	if ( ! defined( 'INTELLIGENCE_VERSION' ) ) {
		define( 'INTELLIGENCE_VERSION', 'test' );
	}
	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( string $hook, $value ) {
			unset( $hook );
			return $value;
		}
	}
	if ( ! class_exists( 'Intelligence_Config' ) ) {
		class Intelligence_Config {
			public static function allows_privileged_servers( string $agent_slug = '' ): bool {
				unset( $agent_slug );
				return true;
			}
			public static function get( string $agent_slug = '' ): array {
				unset( $agent_slug );
				$servers = array();
				foreach ( array( 'delayed-one', 'delayed-two', 'delayed-three', 'healthy' ) as $key ) {
					$servers[ $key ] = array(
						'transport'          => 'streamable-http',
						'url'                => 'https://example.test/' . $key,
						'proxy'              => array(),
						'server_label'       => $key,
						'load_provider_tool' => 'load-provider',
					);
				}
				return array( 'context_servers' => $servers );
			}
		}
	}

	require_once __DIR__ . '/../../inc/class-intelligence-context-client.php';

	$pass = 0;
	$fail = 0;
	$assert = static function ( bool $condition, string $message ) use ( &$pass, &$fail ): void {
		if ( $condition ) {
			++$pass;
			echo "  ok  {$message}\n";
			return;
		}
		++$fail;
		echo "  FAIL  {$message}\n";
	};

	$started_at = microtime( true );
	$result = Intelligence_Context_Client::connect_all(
		static fn( $client, array $providers, string $server_key ): array => array(
			'success'   => true,
			'providers' => $providers,
			'server'    => $server_key,
		),
		'test',
		'',
		1.25,
		1.2
	);
	$elapsed = microtime( true ) - $started_at;
	$timeouts = \Automattic\PhpMcpClient\Client\McpClient::$connect_timeouts;

	$assert( 'healthy' === ( $result['results']['healthy']['server'] ?? '' ), 'healthy fourth server callback runs after three unavailable lanes' );
	$assert( array( 'healthy' ) === ( $result['results']['healthy']['providers'] ?? array() ), 'healthy fourth server result survives aggregation' );
	$assert( 4 === count( $timeouts ), 'all four servers are attempted within the aggregate deadline' );
	$assert( isset( $timeouts[2] ) && $timeouts[0] <= 0.40 && $timeouts[1] <= 0.40 && $timeouts[2] <= 0.40, 'each unavailable lane receives only its fair aggregate share' );
	$assert( $elapsed <= 1.40, 'aggregate elapsed time remains bounded while reserving time for the healthy lane' );

	echo "\nFederated-deadline fairness smoke: {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
