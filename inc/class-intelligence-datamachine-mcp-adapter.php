<?php
/**
 * Data Machine MCP contract adapter.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\PhpMcpClient\Client\McpClient;

/**
 * Registers Intelligence as the concrete provider for Data Machine's MCP seam.
 */
class Intelligence_DataMachine_MCP_Adapter {

	/**
	 * Register filters when Data Machine's MCP contract is present.
	 */
	public static function register(): void {
		if ( ! function_exists( 'add_filter' ) ) {
			return;
		}

		add_filter( 'datamachine_mcp_servers', array( self::class, 'register_servers' ) );
		add_filter( 'datamachine_mcp_connector', array( self::class, 'connector' ), 10, 3 );
	}

	/**
	 * Register the default agent's configured context servers with Data Machine.
	 *
	 * Agent-specific fetches also call register_server() request-locally before
	 * connecting so the existing Intelligence principal/auth scoping is preserved.
	 *
	 * @param array $servers Existing Data Machine MCP server configs.
	 * @return array
	 */
	public static function register_servers( array $servers ): array {
		foreach ( Intelligence_Context_Client::all_server_configs() as $server_key => $server_config ) {
			$servers[ $server_key ] = self::to_datamachine_config( (string) $server_key, $server_config );
		}

		return $servers;
	}

	/**
	 * Ensure an Intelligence context server is registered for the current request.
	 *
	 * @param string $server_key Server key.
	 * @param string $agent_slug Agent slug.
	 * @return bool
	 */
	public static function register_server( string $server_key, string $agent_slug = '' ): bool {
		if ( ! function_exists( 'datamachine_mcp_register_server' ) ) {
			return false;
		}

		$servers = Intelligence_Context_Client::all_server_configs( $agent_slug );
		if ( ! isset( $servers[ $server_key ] ) ) {
			return false;
		}

		return datamachine_mcp_register_server(
			self::connection_server_id( $server_key, $agent_slug, $servers[ $server_key ] ),
			self::to_datamachine_config( $server_key, $servers[ $server_key ], $agent_slug )
		);
	}

	/**
	 * Connect through Data Machine's MCP contract.
	 *
	 * @param string $server_key Server key.
	 * @param string $agent_slug Agent slug.
	 * @return mixed|WP_Error
	 */
	public static function connect( string $server_key, string $agent_slug = '' ) {
		if ( ! function_exists( 'datamachine_mcp_connect' ) ) {
			return new WP_Error( 'intelligence_datamachine_mcp_unavailable', 'Data Machine MCP connector is unavailable.' );
		}

		$servers = Intelligence_Context_Client::all_server_configs( $agent_slug );
		if ( ! isset( $servers[ $server_key ] ) ) {
			return new WP_Error( 'intelligence_datamachine_mcp_server_missing', sprintf( 'Intelligence MCP server "%s" is not configured.', $server_key ) );
		}

		self::register_server( $server_key, $agent_slug );
		$server_id = self::connection_server_id( $server_key, $agent_slug, $servers[ $server_key ] );

		return datamachine_mcp_connect(
			$server_id,
			array_filter(
				array(
					'agent_slug' => $agent_slug,
					'server_key' => $server_key,
					'provider'   => 'intelligence',
				)
			)
		);
	}

	/**
	 * Data Machine MCP connector filter callback.
	 *
	 * @param mixed $connector Existing connector.
	 * @param array $config    Registered server config.
	 * @param array $context   Caller context.
	 * @return mixed
	 */
	public static function connector( $connector, array $config, array $context ) {
		if ( null !== $connector ) {
			return $connector;
		}

		if ( 'intelligence' !== (string) ( $config['runtime_provider'] ?? '' ) && true !== ( $config['intelligence_runtime'] ?? false ) ) {
			return null;
		}

		$server_key = (string) ( $context['server_key'] ?? $config['server_id'] ?? '' );
		$agent_slug = (string) ( $context['agent_slug'] ?? $config['agent_slug'] ?? '' );
		$servers    = Intelligence_Context_Client::all_server_configs( $agent_slug );

		if ( '' === $server_key || ! isset( $servers[ $server_key ] ) ) {
			return null;
		}

		return static function () use ( $server_key, $agent_slug ) {
			$result = Intelligence_Context_Client::connect(
				static fn( McpClient $client, array $providers ) => array(
					'success'   => true,
					'client'    => $client,
					'providers' => $providers,
				),
				$agent_slug,
				$server_key
			);

			if ( isset( $result['success'] ) && false === $result['success'] ) {
				return new WP_Error(
					'intelligence_datamachine_mcp_connection_failed',
					(string) ( $result['error'] ?? 'Intelligence MCP connection failed.' ),
					$result
				);
			}

			return $result;
		};
	}

	/**
	 * Normalize an Intelligence context-server config for Data Machine's registry.
	 *
	 * @param string $server_key    Server key.
	 * @param array  $server_config Intelligence server config.
	 * @param string $agent_slug    Agent slug.
	 * @return array
	 */
	private static function to_datamachine_config( string $server_key, array $server_config, string $agent_slug = '' ): array {
		$config = $server_config;

		$config['server_id']            = self::connection_server_id( $server_key, $agent_slug, $server_config );
		$config['server_key']           = $server_key;
		$config['agent_slug']           = $agent_slug;
		$config['runtime_provider']     = 'intelligence';
		$config['intelligence_runtime'] = true;
		$config['transport']            = (string) ( $config['transport'] ?? 'stdio' );
		$config['headers']              = is_array( $config['headers'] ?? null ) ? $config['headers'] : array();
		$config['env']                  = is_array( $config['env'] ?? null ) ? $config['env'] : array();
		$config['args']                 = is_array( $config['args'] ?? null ) ? array_values( $config['args'] ) : array();

		return $config;
	}

	/**
	 * Build a Data Machine MCP server id that preserves Intelligence scoping.
	 *
	 * Data Machine caches connection handles by server id. Intelligence's existing
	 * runtime is principal-scoped, so fetches connect through a scoped id while the
	 * original configured server key stays in context for Intelligence lookups.
	 *
	 * @param string $server_key    Original configured server key.
	 * @param string $agent_slug    Agent slug.
	 * @param array  $server_config Server config.
	 * @return string
	 */
	private static function connection_server_id( string $server_key, string $agent_slug, array $server_config ): string {
		$user_id       = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$auth_provider = (string) ( $server_config['auth_provider'] ?? '' );

		return implode(
			'.',
			array(
				self::server_id_part( $server_key ),
				'intelligence',
				'agent-' . self::server_id_part( '' !== $agent_slug ? $agent_slug : 'default' ),
				'user-' . $user_id,
				'auth-' . self::server_id_part( '' !== $auth_provider ? $auth_provider : 'none' ),
				'token-' . Intelligence_Context_Client::auth_token_fingerprint( $server_config ),
			)
		);
	}

	/**
	 * Normalize a value for Data Machine's MCP server-id vocabulary.
	 *
	 * @param string $value Raw server id segment.
	 * @return string
	 */
	private static function server_id_part( string $value ): string {
		$part = strtolower( preg_replace( '/[^a-zA-Z0-9._-]+/', '-', $value ) ?? '' );
		$part = trim( $part, '.-_' );

		return '' !== $part ? $part : 'default';
	}
}
