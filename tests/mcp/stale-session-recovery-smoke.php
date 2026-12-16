<?php
/**
 * Smoke test for successful and failed stale MCP bridge recovery.
 *
 * Run:
 *   php tests/mcp/stale-session-recovery-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace Automattic\PhpMcpClient\Client {
	if ( ! class_exists( __NAMESPACE__ . '\\McpClient' ) ) {
		class McpClient {
			public static int $instances = 0;
			public int $instance;

			public function __construct( $transport = null, $capabilities = null, string $client_name = '', string $client_version = '' ) {
				unset( $transport, $capabilities, $client_name, $client_version );
				$this->instance = ++self::$instances;
			}

			public function connect( float $timeout = 30.0 ): void {
				unset( $timeout );
			}

			public function listTools(): array {
				return array(
					'tools' => array(
						array(
							'name'        => 'load-provider',
							'inputSchema' => array(
								'type'       => 'object',
								'properties' => array(
									'provider' => array(
										'type' => 'string',
										'enum' => array( 'slack' ),
									),
								),
							),
						),
					),
				);
			}

			public function callTool( string $tool_name, array $args, float $timeout = 30.0 ): array {
				unset( $args, $timeout );

				if ( 1 === $this->instance ) {
					return array(
						'isError' => true,
						'content' => array(
							array(
								'type' => 'text',
								'text' => 'Session not found: Invalid or expired session',
							),
						),
					);
				}

				if ( 'load-provider' === $tool_name ) {
					return array(
						'content' => array(
							array(
								'type' => 'text',
								'text' => wp_json_encode(
									array(
										'tools' => array(
											array(
												'name'        => 'messages',
												'inputSchema' => array( 'type' => 'object' ),
											),
										),
									)
								),
							),
						),
					);
				}

				return array(
					'content' => array(
						array(
							'type' => 'text',
							'text' => '{"ok":true}',
						),
					),
				);
			}
		}
	}

	if ( ! class_exists( __NAMESPACE__ . '\\ClientCapabilities' ) ) {
		class ClientCapabilities {}
	}
}

namespace Automattic\PhpMcpClient\Transport {
	if ( ! class_exists( __NAMESPACE__ . '\\AbstractTransport' ) ) {
		abstract class AbstractTransport {
			protected bool $connected = false;
		}
	}

	if ( ! class_exists( __NAMESPACE__ . '\\StdioTransport' ) ) {
		class StdioTransport {
			public function __construct( string $command = '', array $args = array() ) {
				unset( $command, $args );
			}
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	if ( ! defined( 'INTELLIGENCE_VERSION' ) ) {
		define( 'INTELLIGENCE_VERSION', 'test' );
	}

	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $data ) {
			return json_encode( $data );
		}
	}

	$GLOBALS['stale_recovery_filters'] = array();
	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( string $hook_name, $value ) {
			$rest = array_slice( func_get_args(), 2 );
			if ( isset( $GLOBALS['stale_recovery_filters'][ $hook_name ] ) ) {
				return call_user_func_array( $GLOBALS['stale_recovery_filters'][ $hook_name ], array_merge( array( $value ), $rest ) );
			}
			return $value;
		}

		function stale_recovery_filter( string $hook_name, callable $callback ): void {
			$GLOBALS['stale_recovery_filters'][ $hook_name ] = $callback;
		}
	}

	if ( ! class_exists( 'Intelligence_Environment' ) ) {
		class Intelligence_Environment {
			public static function has_shell(): bool {
				return true;
			}

			public static function is_studio(): bool {
				return false;
			}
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
				return array(
					'context_servers' => array(
						'test' => array(
							'command'                => 'node',
							'args'                   => array( '-e', '' ),
							'proxy'                  => array(),
							'server_label'           => 'Test MCP',
							'load_provider_tool'     => 'load-provider',
							'execute_tool_tool'      => 'execute-tool',
							'provider_aliases'       => array(),
							'auth_url'               => '',
							'provider_dashboard_url' => '',
						),
					),
				);
			}
		}
	}

	require_once __DIR__ . '/../../inc/class-intelligence-context-client.php';

	$pass = 0;
	$fail = 0;
	$state_dir = sys_get_temp_dir() . '/intelligence-stale-recovery-' . getmypid();
	@mkdir( $state_dir, 0777, true );
	stale_recovery_filter(
		'intelligence_bridge_state_dir',
		function () use ( $state_dir ) {
			return $state_dir;
		}
	);

	$assert = function ( bool $cond, string $msg ) use ( &$pass, &$fail ) {
		if ( $cond ) {
			$pass++;
			echo "  ok  {$msg}\n";
		} else {
			$fail++;
			echo "  FAIL  {$msg}\n";
		}
	};

	$callback = function ( $client, array $providers, string $server_key ): array {
		$tools = Intelligence_Context_Client::load_provider( $client, 'slack', 1.0, 0, 'test', 'test' );
		$raw   = Intelligence_Context_Client::execute_tool( $client, 'slack', 'messages', array( 'limit' => 1 ), 1.0, 'test', 'test' );

		return array(
			'providers' => $providers,
			'server'    => $server_key,
			'tools'     => $tools,
			'raw'       => $raw,
		);
	};

	$result = Intelligence_Context_Client::connect(
		$callback,
		'test',
		'test'
	);

	$assert( 2 === \Automattic\PhpMcpClient\Client\McpClient::$instances, 'stale provider operation replaces the bridge and reconnects once' );
	$assert( array( 'slack' ) === ( $result['providers'] ?? array() ), 'providers are rediscovered after bridge replacement' );
	$assert( 'test' === ( $result['server'] ?? '' ), 'connect callback receives effective server key after recovery' );
	$assert( 'messages' === ( $result['tools'][0]['name'] ?? '' ), 'provider load succeeds after bridge replacement' );
	$assert( '{"ok":true}' === ( $result['raw'] ?? '' ), 'provider tool execute succeeds after bridge replacement' );

	$cache_key_method = new \ReflectionMethod( 'Intelligence_Context_Client', 'connection_cache_key' );
	$success_cache_key = $cache_key_method->invoke( null, 'test', 'test', Intelligence_Config::get( 'test' )['context_servers']['test'] );
	if ( function_exists( 'pcntl_fork' ) ) {
		$connections = new \ReflectionProperty( 'Intelligence_Context_Client', 'connections' );
		$connections->setValue( null, array() );
		\Automattic\PhpMcpClient\Client\McpClient::$instances = 0;
		$lock_dir = "{$state_dir}/mcp-bridge-{$success_cache_key}.lock";
		$acquire_lock = new \ReflectionMethod( 'Intelligence_Context_Bridge_Manager', 'acquire_bridge_start_lock' );
		$release_lock = new \ReflectionMethod( 'Intelligence_Context_Bridge_Manager', 'release_bridge_start_lock' );
		$remove_state = new \ReflectionMethod( 'Intelligence_Context_Bridge_Manager', 'remove_bridge_state_for_key' );
		$forked = false;
		$child_pid = 0;
		$concurrent_result = Intelligence_Context_Client::connect(
			function ( $client, array $providers, string $server_key ) use ( &$forked, &$child_pid, $acquire_lock, $release_lock, $remove_state, $lock_dir, $success_cache_key ): array {
				if ( ! $forked ) {
					$forked = true;
					$acquire_lock->invoke( null, $lock_dir );
					$child_pid = pcntl_fork();
					if ( 0 === $child_pid ) {
						usleep( 100000 );
						$remove_state->invoke( null, $success_cache_key );
						Intelligence_Context_Bridge_Manager::start_bridge(
							Intelligence_Config::get( 'test' )['context_servers']['test'],
							$success_cache_key,
							array(),
							0.0,
							true
						);
						$release_lock->invoke( null, $lock_dir );
						exit( 0 );
					}
				}

				return array(
					'tools' => Intelligence_Context_Client::load_provider( $client, 'slack', 1.0, 0, 'concurrent', 'test' ),
				);
			},
			'concurrent',
			'test',
			5.0
		);
		if ( $child_pid > 0 ) {
			pcntl_waitpid( $child_pid, $status );
		}
		$assert( 2 === \Automattic\PhpMcpClient\Client\McpClient::$instances, 'client retries after another recovery owner publishes a healthy bridge' );
		$assert( 'messages' === ( $concurrent_result['tools'][0]['name'] ?? '' ), 'client-level concurrent stale recovery completes successfully' );
	} else {
		echo "  (skipping concurrent recovery assertion: pcntl unavailable)\n";
	}

	$remove_state_method = new \ReflectionMethod( 'Intelligence_Context_Bridge_Manager', 'remove_bridge_state_for_key' );
	$remove_state_method->invoke( null, $success_cache_key );

	\Automattic\PhpMcpClient\Client\McpClient::$instances = 0;
	stale_recovery_filter(
		'intelligence_bridge_lsof_available',
		function () {
			return false;
		}
	);
	$failed_result = Intelligence_Context_Client::connect(
		function ( $client, array $providers, string $server_key ): array {
			return array(
				'tools' => Intelligence_Context_Client::load_provider( $client, 'slack', 1.0, 0, 'failure', 'test' ),
			);
		},
		'failure',
		'test'
	);

	$assert( 1 === \Automattic\PhpMcpClient\Client\McpClient::$instances, 'unavailable bridge recovery stops stale-session retries after the first failure' );
	$assert( false === ( $failed_result['success'] ?? true ), 'unavailable bridge recovery returns one final failure' );
	$assert(
		false !== strpos( (string) ( $failed_result['error'] ?? '' ), 'Bridge recovery unavailable on this host' ),
		'final failure explains why bridge replacement was not started'
	);
	$bridge_source = file_get_contents( __DIR__ . '/../../inc/class-intelligence-context-bridge-manager.php' );
	$assert(
		false !== strpos( $bridge_source, 'self::remaining_timeout( $timeout, $started_at ), true' ),
		'stale-session replacement receives the remaining request budget while retaining the startup lock'
	);
	@rmdir( $state_dir );

	echo "\n";
	echo "Stale-session recovery smoke: {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
