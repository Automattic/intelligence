<?php
/**
 * Intelligence — WP-CLI MCP Command
 *
 * Low-level diagnostics for MCP server discoverability: list configured
 * servers, browse tool schemas, and inspect individual tool input definitions.
 * User-facing lookup should go through `wp intelligence search` and
 * `wp intelligence read`; this command is the provider plumbing escape hatch.
 *
 * @package Intelligence\Cli
 * @since   0.8.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-intelligence-cli-output.php';

class Intelligence_MCP_Command {

	/**
	 * List configured MCP servers.
	 *
	 * Reads from per-agent Intelligence config. Does not require a live
	 * connection — this is static inventory, not a health check.
	 *
	 * ## OPTIONS
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence mcp list
	 *     wp intelligence mcp list --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function list( $args, $assoc_args ) {
		$format = $assoc_args['format'] ?? 'table';

		$servers = Intelligence_Context_Client::all_server_configs();

		if ( empty( $servers ) ) {
			WP_CLI::warning( 'No MCP servers configured.' );
			return;
		}

		$rows = array();
		foreach ( $servers as $key => $config ) {
			$is_two_step = ! empty( $config['load_provider_tool'] );
			$rows[]      = array(
				'key'       => $key,
				'label'     => $config['server_label'] ?? $key,
				'mode'      => $is_two_step ? 'two-step' : 'direct',
				'transport' => $config['transport'] ?? 'stdio',
				'command'   => $config['command'] ?? '',
				'url'       => Intelligence_Config_Redaction::redact_url_credentials( (string) ( $config['url'] ?? '' ) ),
				'auth_url'  => Intelligence_Config_Redaction::redact_url_credentials( (string) ( $config['auth_url'] ?? '' ) ),
			);
		}

		if ( 'json' === $format ) {
			$this->log_json( $rows );
			return;
		}

		\WP_CLI\Utils\format_items( 'table', $rows, array( 'key', 'label', 'mode', 'transport', 'command', 'url', 'auth_url' ) );
	}

	/**
	 * Check live MCP server and provider-discovery health.
	 *
	 * Connects to configured MCP servers and reports whether the server is
	 * reachable plus the cheap provider enum exposed by two-step servers. This
	 * deliberately does not load provider tools; use `mcp tools` or
	 * `sources doctor --tools` for deeper capability checks.
	 *
	 * ## OPTIONS
	 *
	 * [--server=<key>]
	 * : Restrict status to one configured server key.
	 *
	 * [--agent=<slug>]
	 * : Agent slug. Auto-resolved if not specified.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence mcp status
	 *     wp intelligence mcp status --server=example
	 *     wp intelligence mcp status --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function status( $args, $assoc_args ) {
		unset( $args );

		$format     = (string) ( $assoc_args['format'] ?? 'table' );
		$server_key = (string) ( $assoc_args['server'] ?? '' );
		$agent_slug = (string) ( $assoc_args['agent'] ?? '' );
		$servers    = Intelligence_Context_Client::all_server_configs( $agent_slug );
		$payload    = array(
			'success'    => true,
			'agent_slug' => $agent_slug,
			'servers'    => array(),
		);

		if ( empty( $servers ) ) {
			$payload['success']       = false;
			$payload['diagnostics'][] = array(
				'code'    => 'mcp_servers_missing',
				'message' => 'No MCP servers configured.',
			);
			$this->print_status_payload( $payload, $format );
			return;
		}

		if ( '' !== $server_key && ! isset( $servers[ $server_key ] ) ) {
			$payload['success']       = false;
			$payload['diagnostics'][] = array(
				'code'           => 'mcp_server_unknown',
				'message'        => sprintf( 'Server "%s" not found.', $server_key ),
				'available_keys' => array_keys( $servers ),
			);
			$this->print_status_payload( $payload, $format );
			return;
		}

		$run = Intelligence_Context_Client::connect_all(
			function ( $client, array $providers, string $active_server ) {
				unset( $client, $active_server );

				return array(
					'success'   => true,
					'providers' => array_values( array_unique( array_map( 'strval', $providers ) ) ),
				);
			},
			$agent_slug,
			$server_key
		);

		if ( empty( $run['success'] ) && empty( $run['servers'] ) ) {
			$payload['success']       = false;
			$payload['diagnostics'][] = array(
				'code'    => 'mcp_status_failed',
				'message' => (string) ( $run['error'] ?? 'MCP status check failed.' ),
			);
			$this->print_status_payload( $payload, $format );
			return;
		}

		$server_status = is_array( $run['servers'] ?? null ) ? $run['servers'] : array();
		$outcomes      = is_array( $run['results'] ?? null ) ? $run['results'] : array();
		$scope         = '' !== $server_key ? array( $server_key => $servers[ $server_key ] ) : $servers;

		foreach ( $scope as $key => $config ) {
			$payload['servers'][] = $this->build_status_server_row(
				(string) $key,
				$config,
				is_array( $server_status[ $key ] ?? null ) ? $server_status[ $key ] : array(),
				is_array( $outcomes[ $key ] ?? null ) ? $outcomes[ $key ] : array()
			);
		}

		foreach ( $payload['servers'] as $row ) {
			if ( 'ok' !== ( $row['status'] ?? '' ) ) {
				$payload['success'] = false;
				break;
			}
		}

		$this->print_status_payload( $payload, $format );
	}

	/**
	 * List tools exposed by an MCP server.
	 *
	 * Connects to the server, resolves the provider (if two-step), and
	 * prints every tool name with its one-line description.
	 *
	 * ## OPTIONS
	 *
	 * <server>
	 * : Server key (as configured in context_servers).
	 *
	 * [--provider=<provider>]
	 * : Provider namespace. Required for two-step servers.
	 *
	 * [--agent=<slug>]
	 * : Agent slug. Auto-resolved if not specified.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: table
	 * options:
	 *   - table
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence mcp tools example --provider=github
	 *     wp intelligence mcp tools example --provider=slack --format=json
	 *     wp intelligence mcp tools my-direct-server
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function tools( $args, $assoc_args ) {
		$server_key = $args[0] ?? '';
		$provider   = $assoc_args['provider'] ?? '';
		$agent_slug = $assoc_args['agent'] ?? '';
		$format     = $assoc_args['format'] ?? 'table';

		if ( empty( $server_key ) ) {
			WP_CLI::error( 'Server key is required. Example: wp intelligence mcp tools <server>' );
		}

		$this->guard_server_exists( $server_key, $agent_slug );

		$server_config = Intelligence_Context_Client::all_server_configs( $agent_slug )[ $server_key ];
		$is_two_step   = ! empty( $server_config['load_provider_tool'] );

		if ( $is_two_step && empty( $provider ) ) {
			WP_CLI::error( sprintf(
				'Server "%s" uses the two-step meta-tool pattern. Use --provider=<provider>.',
				$server_key
			) );
		}

		$result = Intelligence_Context_Client::connect(
			function ( $client, $providers ) use ( $server_key, $provider, $is_two_step, $agent_slug ) {
				if ( $is_two_step ) {
					$resolved = Intelligence_Context_Client::context_provider( $provider, $agent_slug, $server_key );
					if ( ! $this->server_exposes_provider( $providers, $resolved ) ) {
						return $this->provider_unavailable_result( $server_key, $resolved, $providers );
					}

					$tools = Intelligence_Context_Client::load_provider( $client, $resolved, 45.0, 2, $agent_slug, $server_key );

					if ( isset( $tools['error'] ) ) {
						return array( 'error' => $tools['error'] );
					}

					return array( 'tools' => $tools );
				}

				try {
					$tools = $client->listTools();
				} catch ( \Throwable $e ) {
					return array( 'error' => $e->getMessage() );
				}

				$tool_list = $tools['tools'] ?? $tools;

				return array( 'tools' => $tool_list );
			},
			$agent_slug,
			$server_key
		);

		if ( isset( $result['error'] ) ) {
			WP_CLI::error( $result['error'] );
		}

		if ( empty( $result['tools'] ) || ! is_array( $result['tools'] ) ) {
			WP_CLI::error( 'No tools returned from server.' );
		}

		$rows = array();
		foreach ( $result['tools'] as $tool ) {
			$tool_arr = is_object( $tool ) ? (array) $tool : $tool;
			$rows[]   = array(
				'name'        => $tool_arr['name'] ?? '(unnamed)',
				'description' => $tool_arr['description'] ?? '',
			);
		}

		if ( 'json' === $format ) {
			$this->log_json( $rows );
			return;
		}

		\WP_CLI\Utils\format_items( 'table', $rows, array( 'name', 'description' ) );
	}

	/**
	 * Inspect a single MCP tool's input schema.
	 *
	 * Resolves the tool and dumps its full inputSchema so pipeline authors
	 * can hand-craft params blobs without reading source code.
	 *
	 * ## OPTIONS
	 *
	 * <server>
	 * : Server key (as configured in context_servers).
	 *
	 * <tool>
	 * : Tool name to inspect.
	 *
	 * [--provider=<provider>]
	 * : Provider namespace. Required for two-step servers.
	 *
	 * [--agent=<slug>]
	 * : Agent slug. Auto-resolved if not specified.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - text
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence mcp inspect example search_code --provider=github
	 *     wp intelligence mcp inspect my-direct-server my_tool
	 *     wp intelligence mcp inspect example channel-history --provider=slack --format=text
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function inspect( $args, $assoc_args ) {
		$server_key = $args[0] ?? '';
		$tool_name  = $args[1] ?? '';
		$provider   = $assoc_args['provider'] ?? '';
		$agent_slug = $assoc_args['agent'] ?? '';
		$format     = $assoc_args['format'] ?? 'json';

		if ( empty( $server_key ) || empty( $tool_name ) ) {
			WP_CLI::error( 'Usage: wp intelligence mcp inspect <server> <tool>' );
		}

		$this->guard_server_exists( $server_key, $agent_slug );

		$server_config = Intelligence_Context_Client::all_server_configs( $agent_slug )[ $server_key ];
		$is_two_step   = ! empty( $server_config['load_provider_tool'] );

		if ( $is_two_step && empty( $provider ) ) {
			WP_CLI::error( sprintf(
				'Server "%s" uses the two-step meta-tool pattern. Use --provider=<provider>.',
				$server_key
			) );
		}

		$result = Intelligence_Context_Client::connect(
			function ( $client, $providers ) use ( $server_key, $provider, $tool_name, $is_two_step, $agent_slug ) {
				if ( $is_two_step ) {
					$resolved = Intelligence_Context_Client::context_provider( $provider, $agent_slug, $server_key );
					if ( ! $this->server_exposes_provider( $providers, $resolved ) ) {
						return $this->provider_unavailable_result( $server_key, $resolved, $providers );
					}

					$tools = Intelligence_Context_Client::load_provider( $client, $resolved, 45.0, 2, $agent_slug, $server_key );

					if ( isset( $tools['error'] ) ) {
						return array( 'error' => $tools['error'] );
					}

					return $this->find_tool_schema( $tools, $tool_name );
				}

				try {
					$tools = $client->listTools();
				} catch ( \Throwable $e ) {
					return array( 'error' => $e->getMessage() );
				}

				$tool_list = $tools['tools'] ?? $tools;

				return $this->find_tool_schema( $tool_list, $tool_name );
			},
			$agent_slug,
			$server_key
		);

		if ( isset( $result['error'] ) ) {
			WP_CLI::error( $result['error'] );
		}

		if ( empty( $result['found'] ) ) {
			WP_CLI::error( sprintf( 'Tool "%s" not found on server.', $tool_name ) );
		}

		if ( empty( $result['schema'] ) ) {
			WP_CLI::error( sprintf( 'Tool "%s" has no input schema.', $tool_name ) );
		}

		if ( 'json' === $format ) {
			$this->log_json( $result['schema'] );
			return;
		}

		// Text format — human-readable summary.
		WP_CLI::log( '' );
		WP_CLI::log( "  Tool: {$tool_name}" );
		if ( ! empty( $result['description'] ) ) {
			WP_CLI::log( "  Description: {$result['description']}" );
		}
		WP_CLI::log( '' );

		$schema = $result['schema'];
		$props  = $schema['properties'] ?? array();
		$req    = $schema['required'] ?? array();

		if ( empty( $props ) ) {
			WP_CLI::log( '  No parameters.' );
		} else {
			WP_CLI::log( '  Parameters:' );
			foreach ( $props as $key => $prop ) {
				$prop_arr   = is_object( $prop ) ? (array) $prop : $prop;
				$required   = in_array( $key, $req, true ) ? 'required' : 'optional';
				$type       = $prop_arr['type'] ?? 'any';
				$desc       = $prop_arr['description'] ?? '';
				$enum       = $prop_arr['enum'] ?? array();
				$type_extra = '';
				if ( ! empty( $enum ) ) {
					$type_extra = ' [' . implode( ', ', $enum ) . ']';
				}
				WP_CLI::log( sprintf( '    %s (%s%s, %s) %s', $key, $type, $type_extra, $required, $desc ) );
			}
		}

		WP_CLI::log( '' );
	}

	/**
	 * Execute a tool through a configured MCP server.
	 *
	 * ## OPTIONS
	 *
	 * <server>
	 * : Server key (as configured in context_servers).
	 *
	 * <provider-or-tool>
	 * : Direct tool name, or provider namespace for a two-step server.
	 *
	 * [<tool>]
	 * : Provider tool name. Required only by two-step servers.
	 *
	 * [--params=<json>]
	 * : JSON object of tool parameters. Parameters pass through unchanged, so
	 * the tool's own defaults apply to anything omitted. Search tools that take a
	 * window parameter (for example `days`) apply their default window when it is
	 * omitted, and in-query date operators such as `after:` can usually only
	 * narrow that window. Pass the window explicitly for older history, e.g.
	 * `{"query":"…","days":180}`; inspect a tool's limits with `mcp inspect`.
	 * ---
	 * default: {}
	 * ---
	 *
	 * [--agent=<slug>]
	 * : Agent slug. Auto-resolved if not specified.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: json
	 * options:
	 *   - json
	 *   - text
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     # Direct MCP server: <server> <tool>.
	 *     wp intelligence mcp exec analytics search_records --params='{"query":"revenue"}' --format=json
	 *
	 *     # Two-step provider server: <server> <provider> <tool>.
	 *     wp intelligence mcp exec workspace chat messages/get --params='{"channel":"C123","ts":"123.456"}' --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function exec( $args, $assoc_args ) {
		$server_key = $args[0] ?? '';
		$params_raw = (string) ( $assoc_args['params'] ?? '{}' );
		$agent_slug = $assoc_args['agent'] ?? '';
		$format     = $assoc_args['format'] ?? 'json';

		if ( empty( $server_key ) ) {
			WP_CLI::error( 'Usage: wp intelligence mcp exec <server> <tool> --params=<json> (direct) or <server> <provider> <tool> --params=<json> (two-step)' );
		}

		$this->guard_server_exists( $server_key, $agent_slug );

		$params = json_decode( $params_raw );
		if ( ! is_object( $params ) || JSON_ERROR_NONE !== json_last_error() ) {
			WP_CLI::error( 'Invalid --params JSON. Provide a JSON object.' );
		}
		$params = (array) $params;

		$server_config = Intelligence_Context_Client::all_server_configs( $agent_slug )[ $server_key ];
		$is_two_step   = ! empty( $server_config['load_provider_tool'] );
		$provider      = $is_two_step ? ( $args[1] ?? '' ) : '';
		$tool_name     = $is_two_step ? ( $args[2] ?? '' ) : ( $args[1] ?? '' );
		if ( empty( $tool_name ) || ( $is_two_step && empty( $provider ) ) ) {
			WP_CLI::error( $is_two_step ? 'Usage: wp intelligence mcp exec <server> <provider> <tool> --params=<json>' : 'Usage: wp intelligence mcp exec <server> <tool> --params=<json>' );
		}
		if ( $is_two_step && empty( $server_config['execute_tool_tool'] ) ) {
			WP_CLI::error( sprintf( 'Server "%s" does not expose the two-step provider execution tool.', $server_key ) );
		}

		$result = Intelligence_Context_Client::connect(
			function ( $client, $providers ) use ( $server_key, $provider, $tool_name, $params, $agent_slug, $is_two_step ) {
				if ( $is_two_step ) {
					$resolved = Intelligence_Context_Client::context_provider( $provider, $agent_slug, $server_key );
					if ( ! $this->server_exposes_provider( $providers, $resolved ) ) {
						return $this->provider_unavailable_result( $server_key, $resolved, $providers );
					}
					$tools = Intelligence_Context_Client::load_provider( $client, $resolved, 45.0, 2, $agent_slug, $server_key );
					if ( isset( $tools['error'] ) ) {
						return array( 'error' => $tools['error'] );
					}
				} else {
					try {
						$tools = $client->listTools();
					} catch ( \Throwable $e ) {
						return array( 'error' => $e->getMessage() );
					}
					$tools = $tools['tools'] ?? $tools;
				}

				$tool = $this->find_tool_schema( $tools, $tool_name );
				if ( empty( $tool['found'] ) ) {
					return array( 'error' => sprintf( 'Tool "%s" not found on server.', $tool_name ) );
				}
				$validation_error = $this->validate_tool_params( $params, $tool['schema'] );
				if ( '' !== $validation_error ) {
					return array( 'error' => sprintf( 'Invalid --params for tool "%s": %s', $tool_name, $validation_error ) );
				}

				$execution = $is_two_step
					? Intelligence_Context_Client::execute_tool_result( $client, $resolved, $tool_name, $params, 60.0, $agent_slug, $server_key )
					: Intelligence_Context_Client::safe_call_result( $client, $tool_name, $params, 60.0 );
				if ( empty( $execution['success'] ) ) {
					return array( 'error' => $this->execution_failure_message( $execution ) );
				}

				return array( 'raw' => (string) ( $execution['text'] ?? '' ) );
			},
			$agent_slug,
			$server_key
		);

		if ( isset( $result['error'] ) ) {
			WP_CLI::error( $result['error'] );
		}

		$raw = (string) ( $result['raw'] ?? '' );
		if ( 'text' === $format ) {
			WP_CLI::log( $raw );
			return;
		}

		$decoded = json_decode( $raw, true );
		if ( JSON_ERROR_NONE === json_last_error() ) {
			$this->log_json( $decoded );
			return;
		}

		$this->log_json( array( 'raw' => $raw ) );
	}

	// ------------------------------------------------------------------
	// Helpers
	// ------------------------------------------------------------------

	/**
	 * Print a JSON value or fail when it cannot be encoded.
	 *
	 * @param mixed $value Value to encode.
	 */
	private function log_json( $value ): void {
		$encoded = Intelligence_CLI_Output::encode_json( $value );
		if ( false === $encoded ) {
			WP_CLI::error( 'Could not encode MCP output as JSON.' );
			return;
		}

		WP_CLI::log( $encoded );
	}

	/**
	 * Format a bounded, credential-safe MCP execution failure for the CLI.
	 *
	 * @param array $execution Tool execution result envelope.
	 * @return string
	 */
	private function execution_failure_message( array $execution ): string {
		$failure_class = trim( (string) preg_replace( '/[^a-z0-9_]+/i', '_', (string) ( $execution['failure_class'] ?? 'provider_error' ) ), '_' );
		$failure_class = '' !== $failure_class ? $failure_class : 'provider_error';
		$is_error      = ! empty( $execution['is_error'] );
		$message       = trim( (string) ( $execution['error'] ?? 'MCP tool execution failed.' ) );
		$excerpt       = trim( (string) ( $execution['raw_error_excerpt'] ?? '' ) );

		// Provider errors can echo request credentials; retain useful context without exposing them.
		foreach ( array( 'message', 'excerpt' ) as $field ) {
			${$field} = preg_replace( '/\b(Bearer\s+)[^\s,;"\'}]+/i', '$1[redacted]', ${$field} );
			${$field} = preg_replace( '/\b(authorization|api[_-]?key|access[_-]?token|refresh[_-]?token|token|password|secret)\b(\s*["\']?\s*[:=]\s*)(?:"[^"]*"|\'[^\']*\'|[^\s,;\'}&]+)/i', '$1$2[redacted]', ${$field} );
			${$field} = preg_replace( '/(https?:\/\/)[^\s\/@:]+:[^\s\/@]+@/i', '$1[redacted]@', ${$field} );
			${$field} = trim( (string) ${$field} );
		}
		if ( '' === $message ) {
			$message = 'MCP tool execution failed.';
		}
		if ( '' !== $excerpt && $excerpt !== $message ) {
			$message .= ' [upstream: ' . $excerpt . ']';
		}

		if ( function_exists( 'mb_strlen' ) && mb_strlen( $message ) > 500 ) {
			$message = mb_substr( $message, 0, 497 ) . '...';
		} elseif ( strlen( $message ) > 500 ) {
			$message = substr( $message, 0, 497 ) . '...';
		}

		return sprintf( 'MCP tool execution failed (%s%s): %s', $failure_class, $is_error ? ', is_error' : '', $message );
	}

	/**
	 * Build one MCP status row.
	 *
	 * @param string $key           Server key.
	 * @param array  $config        Server config.
	 * @param array  $server_status Connection status from connect_all().
	 * @param array  $outcome       Callback result from connect_all().
	 * @return array<string,mixed>
	 */
	private function build_status_server_row( string $key, array $config, array $server_status, array $outcome ): array {
		$is_two_step = ! empty( $config['load_provider_tool'] );
		$providers   = array_values( array_unique( array_map( 'strval', (array) ( $outcome['providers'] ?? array() ) ) ) );
		$diagnostics = array();

		if ( empty( $server_status['success'] ) ) {
			$diagnostics[] = array(
				'code'                        => (string) ( $server_status['diagnostic'] ?? 'mcp_server_connection_failed' ),
				'message'                     => (string) ( $server_status['error'] ?? $outcome['error'] ?? 'Connection failed.' ),
				'failure_class'               => (string) ( $server_status['failure_class'] ?? '' ),
				'error_code'                  => (string) ( $server_status['error_code'] ?? '' ),
				'initialization_instructions' => (string) ( $server_status['initialization_instructions'] ?? '' ),
				'next_commands'               => (array) ( $server_status['next_steps'] ?? array() ),
			);
		}

		$provider_status = 'not-applicable';
		if ( $is_two_step ) {
			$provider_status = empty( $providers ) ? 'empty' : 'ok';
			if ( empty( $providers ) && ! empty( $server_status['success'] ) ) {
				$diagnostics[] = array(
					'code'    => 'provider_discovery_empty',
					'message' => 'Server connected but exposed 0 provider(s).',
				);
			}
		}

		$status = empty( $server_status['success'] ) ? 'error' : ( ! empty( $diagnostics ) ? 'warning' : 'ok' );

		return array(
			'key'                => $key,
			'label'              => (string) ( $config['server_label'] ?? $server_status['label'] ?? $key ),
			'mode'               => $is_two_step ? 'two-step' : 'direct',
			'transport'          => (string) ( $config['transport'] ?? 'stdio' ),
			'status'             => $status,
			'provider_discovery' => array(
				'status'    => $provider_status,
				'count'     => count( $providers ),
				'providers' => $providers,
			),
			'diagnostics'        => $diagnostics,
		);
	}

	/**
	 * Print MCP status payload.
	 *
	 * @param array  $payload Status payload.
	 * @param string $format  Output format.
	 */
	private function print_status_payload( array $payload, string $format ): void {
		if ( 'json' === $format ) {
			$this->log_json( $payload );
			return;
		}

		if ( empty( $payload['servers'] ) ) {
			$diagnostics = is_array( $payload['diagnostics'] ?? null ) ? $payload['diagnostics'] : array();
			foreach ( $diagnostics as $diagnostic ) {
				WP_CLI::warning( (string) ( $diagnostic['message'] ?? 'MCP status check failed.' ) );
			}
			return;
		}

		$rows = array();
		foreach ( (array) $payload['servers'] as $server ) {
			$discovery   = is_array( $server['provider_discovery'] ?? null ) ? $server['provider_discovery'] : array();
			$providers   = (array) ( $discovery['providers'] ?? array() );
			$diagnostics = array();
			foreach ( (array) ( $server['diagnostics'] ?? array() ) as $diagnostic ) {
				$diagnostics[] = (string) ( $diagnostic['code'] ?? $diagnostic['message'] ?? '' );
			}

			$rows[] = array(
				'key'        => (string) ( $server['key'] ?? '' ),
				'label'      => (string) ( $server['label'] ?? '' ),
				'mode'       => (string) ( $server['mode'] ?? '' ),
				'transport'  => (string) ( $server['transport'] ?? '' ),
				'status'     => (string) ( $server['status'] ?? '' ),
				'providers'  => empty( $providers ) ? ( 'not-applicable' === ( $discovery['status'] ?? '' ) ? 'n/a' : 'none' ) : implode( ', ', $providers ),
				'diagnostic' => empty( $diagnostics ) ? '' : implode( ', ', array_filter( $diagnostics ) ),
			);
		}

		\WP_CLI\Utils\format_items( 'table', $rows, array( 'key', 'label', 'mode', 'transport', 'status', 'providers', 'diagnostic' ) );
	}

	/**
	 * Guard that a server key exists in config.
	 *
	 * @param string $server_key Server key to validate.
	 * @param string $agent_slug Agent slug.
	 */
	private function guard_server_exists( string $server_key, string $agent_slug ): void {
		$servers = Intelligence_Context_Client::all_server_configs( $agent_slug );

		if ( isset( $servers[ $server_key ] ) ) {
			return;
		}

		$available = implode( ', ', array_keys( $servers ) );
		WP_CLI::error( sprintf(
			'Server "%s" not found. Available: %s',
			$server_key,
			$available ? $available : '(none configured)'
		) );
	}

	/**
	 * Whether discovered server capabilities include a provider.
	 *
	 * Empty provider discovery means the server did not publish an enum, so the
	 * caller may still try the load-provider tool and let the server answer.
	 *
	 * @param string[] $providers Discovered provider names.
	 * @param string   $provider  Provider to check.
	 * @return bool
	 */
	private function server_exposes_provider( array $providers, string $provider ): bool {
		return empty( $providers ) || in_array( $provider, $providers, true );
	}

	/**
	 * Build a clean provider-unavailable error for two-step MCP servers.
	 *
	 * @param string   $server_key Server key.
	 * @param string   $provider   Requested provider.
	 * @param string[] $providers  Discovered provider names.
	 * @return array{error:string}
	 */
	private function provider_unavailable_result( string $server_key, string $provider, array $providers ): array {
		return array(
			'error' => sprintf(
				'Server "%s" does not expose provider "%s". Available providers: %s',
				$server_key,
				$provider,
				empty( $providers ) ? '(none discovered)' : implode( ', ', $providers )
			),
		);
	}

	/**
	 * Find a tool by name and return its schema + description.
	 *
	 * Two-step server tools are normalised at the `load_provider()` boundary
	 * (see Intelligence_Context_Client::normalize_tool_schemas()), so by
	 * the time we get here every entry has an `inputSchema` key. Direct-MCP
	 * servers may also pass through — those ship `inputSchema` natively —
	 * and we read `parameters` as a fallback to be defensive against any
	 * future server shape that skips the normaliser path.
	 *
	 * Returns `found` separately from `schema` so callers can distinguish
	 * "tool not in list" from "tool matched but carries no schema."
	 *
	 * @param array  $tools     Tool list.
	 * @param string $tool_name Tool name to find.
	 * @return array {
	 *     @type bool   $found       Whether a tool by this name exists in the list.
	 *     @type array  $schema      JSON-schema-shaped input schema, or empty array.
	 *     @type string $description Tool description.
	 * }
	 */
	private function find_tool_schema( array $tools, string $tool_name ): array {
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

	/**
	 * Validate the object arguments that the CLI will send against a tool schema.
	 *
	 * MCP tool schemas are JSON Schema objects. This applies the scalar and object
	 * constraints that determine whether a request is valid before sending it; the
	 * server remains authoritative for schema extensions it advertises.
	 *
	 * @param array $params Submitted tool arguments.
	 * @param array $schema Advertised input schema.
	 * @return string Empty when valid; otherwise a bounded human-readable reason.
	 */
	private function validate_tool_params( array $params, array $schema ): string {
		$required = is_array( $schema['required'] ?? null ) ? $schema['required'] : array();
		foreach ( $required as $name ) {
			if ( ! array_key_exists( $name, $params ) ) {
				return sprintf( 'missing required property "%s".', $name );
			}
		}

		$properties = is_array( $schema['properties'] ?? null ) ? $schema['properties'] : array();
		if ( false === ( $schema['additionalProperties'] ?? true ) ) {
			foreach ( $params as $name => $value ) {
				if ( ! array_key_exists( $name, $properties ) ) {
					return sprintf( 'property "%s" is not allowed.', $name );
				}
			}
		}

		foreach ( $params as $name => $value ) {
			if ( ! isset( $properties[ $name ] ) || ! is_array( $properties[ $name ] ) ) {
				continue;
			}
			$property = $properties[ $name ];
			$type     = $property['type'] ?? '';
			if ( ! $this->matches_schema_type( $value, $type ) ) {
				return sprintf( 'property "%s" must be %s.', $name, is_array( $type ) ? implode( ' or ', $type ) : $type );
			}
			if ( isset( $property['enum'] ) && is_array( $property['enum'] ) && ! in_array( $value, $property['enum'], true ) ) {
				return sprintf( 'property "%s" must be one of: %s.', $name, implode( ', ', array_map( 'strval', $property['enum'] ) ) );
			}
			if ( is_string( $value ) && isset( $property['minLength'] ) && strlen( $value ) < (int) $property['minLength'] ) {
				return sprintf( 'property "%s" is shorter than %d characters.', $name, (int) $property['minLength'] );
			}
			if ( is_string( $value ) && isset( $property['maxLength'] ) && strlen( $value ) > (int) $property['maxLength'] ) {
				return sprintf( 'property "%s" is longer than %d characters.', $name, (int) $property['maxLength'] );
			}
			if ( is_numeric( $value ) && isset( $property['minimum'] ) && $value < $property['minimum'] ) {
				return sprintf( 'property "%s" must be at least %s.', $name, $property['minimum'] );
			}
			if ( is_numeric( $value ) && isset( $property['maximum'] ) && $value > $property['maximum'] ) {
				return sprintf( 'property "%s" must be at most %s.', $name, $property['maximum'] );
			}
		}

		return '';
	}

	/**
	 * Check a JSON value against a JSON Schema primitive type declaration.
	 *
	 * @param mixed        $value Submitted value.
	 * @param string|array $type  Schema type declaration.
	 * @return bool
	 */
	private function matches_schema_type( $value, $type ): bool {
		$types = is_array( $type ) ? $type : array( $type );
		if ( empty( $type ) ) {
			return true;
		}
		foreach ( $types as $candidate ) {
			if ( ( 'string' === $candidate && is_string( $value ) ) || ( 'number' === $candidate && ( is_int( $value ) || is_float( $value ) ) ) || ( 'integer' === $candidate && is_int( $value ) ) || ( 'boolean' === $candidate && is_bool( $value ) ) || ( 'null' === $candidate && null === $value ) || ( 'array' === $candidate && is_array( $value ) && array_is_list( $value ) ) || ( 'object' === $candidate && ( is_object( $value ) || ( is_array( $value ) && ! array_is_list( $value ) ) ) ) ) {
				return true;
			}
		}

		return false;
	}
}
