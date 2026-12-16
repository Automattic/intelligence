<?php
/**
 * Intelligence Context Client
 *
 * Shared MCP client utility for connecting to a configured context server.
 * Provides a callback-based connection pattern that guarantees
 * connect/disconnect lifecycle. All abilities that need context data use
 * this class.
 *
 * The context server uses a two-step meta-tool API:
 *   1. load-provider tool  — activates a provider, returns its tools
 *   2. execute-tool tool   — runs a tool within a loaded provider
 *
 * All server-specific values (command, args, proxy, tool names, auth URL,
 * etc.) are read from per-agent Intelligence_Config. Nothing is
 * hardcoded to a specific server implementation.
 *
 * @package Intelligence
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// phpcs:disable WordPress.PHP.DiscouragedPHPFunctions.system_calls_shell_exec,WordPress.PHP.DiscouragedPHPFunctions.runtime_configuration_putenv -- Context MCP bridging intentionally reaches the host shell after an explicit host capability check.

use Automattic\PhpMcpClient\Client\McpClient;
use Automattic\PhpMcpClient\Client\ClientCapabilities;
use Automattic\PhpMcpClient\Transport\StdioTransport;

require_once __DIR__ . '/class-intelligence-stale-bridge-session-exception.php';
if ( ! class_exists( 'Intelligence_Environment' ) ) {
	require_once __DIR__ . '/class-intelligence-environment.php';
}
if ( ! class_exists( 'Intelligence_Command_Server_Policy' ) ) {
	require_once __DIR__ . '/class-intelligence-command-server-policy.php';
}
require_once __DIR__ . '/class-intelligence-mcp-limits.php';
require_once __DIR__ . '/class-intelligence-context-bridge-manager.php';
require_once __DIR__ . '/class-intelligence-context-request-deadline.php';
require_once __DIR__ . '/class-intelligence-remote-io-reactor.php';
if ( class_exists( StdioTransport::class ) ) {
	require_once __DIR__ . '/class-intelligence-managed-stdio-transport.php';
}

class Intelligence_Context_Client {

	/**
	 * Handshake bound for a stdio server whose declared auth provider has no
	 * token. Such a server can still answer from its own credential cache,
	 * which is immediate; otherwise it waits on an interactive login that a
	 * headless request can never complete.
	 */
	private const UNAUTHENTICATED_HANDSHAKE_SECONDS = 20.0;

	/** Seconds a provider's tool catalogue is reused before it is loaded again. */
	private const PROVIDER_TOOLS_TTL = 3600;

	/**
	 * Cached MCP client connections keyed by server key.
	 * Persists across multiple connect() calls within a single PHP process.
	 *
	 * @var array<string, array{client: McpClient, providers: string[], provider_discovery?: array, transport?: object}>
	 */
	private static array $connections = array();

	/**
	 * Keys a caller is connecting, keyed like $connections.
	 *
	 * Concurrent callers (pool fibers) for the same key wait for that one
	 * caller and then share its cached connection. A direct stdio child is
	 * never shared, so its key stays claimed until its caller finishes: the
	 * fallback runs one child per server at a time.
	 *
	 * @var array<string, true>
	 */
	private static array $connecting = array();

	/**
	 * Scoped suppression depth for CLI connection chatter.
	 *
	 * @var int
	 */
	private static int $cli_log_suppression = 0;

	/**
	 * Run a callback without emitting context-client CLI progress logs.
	 *
	 * Higher-level commands that render structured output can use this while
	 * low-level MCP diagnostics keep the normal connection chatter.
	 *
	 * @param callable $callback Callback to run.
	 * @return mixed Callback return value.
	 */
	public static function without_cli_logs( callable $callback ) {
		++self::$cli_log_suppression;
		try {
			return $callback();
		} finally {
			--self::$cli_log_suppression;
		}
	}

	/**
	 * Whether scoped context-client CLI progress logs are currently suppressed.
	 *
	 * @return bool True when lifecycle/progress chatter should stay out of output.
	 */
	public static function cli_logs_suppressed(): bool {
		return self::$cli_log_suppression > 0;
	}

	/**
	 * Emit a WP-CLI progress log unless scoped suppression is active.
	 *
	 * @param string $message Message to log.
	 */
	private static function cli_log( string $message ): void {
		if ( defined( 'WP_CLI' ) && ! self::cli_logs_suppressed() ) {
			require_once __DIR__ . '/cli/class-intelligence-cli-output.php';
			Intelligence_CLI_Output::progress( $message );
		}
	}

	/**
	 * Default config structure for a context server entry.
	 */
	private static function defaults(): array {
		return array(
			'transport'               => 'stdio',
			'command'                 => '',
			'args'                    => array(),
			'proxy'                   => array(),
			'proxy_url'               => '',
			'url'                     => '',
			'auth_provider'           => '',
			'headers'                 => array(),
			'load_provider_tool'      => '',
			'execute_tool_tool'       => '',
			'provider_aliases'        => array(),
			'search_provider_aliases' => array(),
			'auth_url'                => '',
			'provider_dashboard_url'  => '',
			'server_label'            => 'Context Server',
		);
	}

	/**
	 * Get all named context servers for an agent.
	 *
	 * Reads from `context_servers` (named map) in per-agent config.
	 *
	 * @param string $agent_slug Agent slug. Auto-resolved if empty.
	 * @return array<string, array> Map of server_key => server config.
	 */
	public static function all_server_configs( string $agent_slug = '' ): array {
		$config  = Intelligence_Config::get( $agent_slug );
		$servers = is_array( $config['context_servers'] ?? null ) ? $config['context_servers'] : array();
		$servers = array_filter( $servers, 'is_array' );

		// Stored agent config may not have passed the save-path policy: only
		// honour process, proxy and auth_provider fields from a trusted author.
		if ( ! empty( $servers ) && ! Intelligence_Config::allows_privileged_servers( $agent_slug ) ) {
			$servers = Intelligence_Command_Server_Policy::restrict_untrusted_servers( $servers );
		}

		$result = array();
		foreach ( $servers as $key => $server ) {
			$result[ $key ] = array_merge( self::defaults(), $server );
		}

		/**
		 * Filters normalized context-server configurations.
		 *
		 * Companion integrations can attach routing metadata such as
		 * `provider_owners` without persisting organization-specific details in core.
		 *
		 * @param array<string,array> $result     Normalized server configurations.
		 * @param string              $agent_slug Agent slug requested by the caller.
		 */
		return function_exists( 'apply_filters' )
			? (array) apply_filters( 'intelligence_context_server_configs', $result, $agent_slug )
			: $result;
	}

	/**
	 * Read context server config from per-agent Intelligence_Config, merged with
	 * empty defaults. Single source of truth for all methods.
	 *
	 * @param string $agent_slug  Agent slug. Auto-resolved if empty.
	 * @param string $server_key  Named server key. Empty returns the first (or only) server.
	 * @return array Context server configuration.
	 */
	public static function server_config( string $agent_slug = '', string $server_key = '' ): array {
		$all = self::all_server_configs( $agent_slug );

		if ( empty( $all ) ) {
			return self::defaults();
		}

		if ( ! empty( $server_key ) && isset( $all[ $server_key ] ) ) {
			return $all[ $server_key ];
		}

		// Return first server when no key specified.
		return reset( $all );
	}

	/**
	 * Resolve a server's declared Data Machine auth provider credential.
	 *
	 * The single credential resolver for spawn env, HTTP headers, connection
	 * fingerprints, and the connect-time auth check. `error` is non-empty only
	 * when the provider is registered but cannot produce a token, and carries
	 * the provider's own reason (e.g. an expired token). An unregistered
	 * provider yields neither: such servers may authenticate themselves.
	 *
	 * @param string $provider_slug Data Machine auth provider slug.
	 * @return array{token:string,error:string}
	 */
	private static function resolve_auth_credential( string $provider_slug ): array {
		$none = array(
			'token' => '',
			'error' => '',
		);
		if ( '' === $provider_slug || ! function_exists( 'apply_filters' ) ) {
			return $none;
		}

		$providers = apply_filters( 'datamachine_auth_providers', array() );
		$provider  = is_array( $providers ) ? ( $providers[ $provider_slug ] ?? null ) : null;
		if ( ! is_object( $provider ) || ! method_exists( $provider, 'get_valid_access_token' ) ) {
			return $none;
		}

		$token = $provider->get_valid_access_token();
		if ( is_string( $token ) && '' !== $token && ( ! method_exists( $provider, 'is_authenticated' ) || $provider->is_authenticated() ) ) {
			return array(
				'token' => $token,
				'error' => '',
			);
		}

		$reason = 'not authenticated';
		if ( is_object( $token ) && method_exists( $token, 'get_error_message' ) ) {
			$code    = method_exists( $token, 'get_error_code' ) ? (string) $token->get_error_code() : '';
			$message = trim( (string) $token->get_error_message() );
			$reason  = '' !== $message ? $message : $reason;
			if ( '' !== $code ) {
				$reason .= " ({$code})";
			}
		}

		return array(
			'token' => '',
			'error' => sprintf( '%1$s auth provider is unavailable: %2$s. Reconnect: wp datamachine auth connect %1$s', $provider_slug, $reason ),
		);
	}

	/**
	 * Return the token fingerprint used by context-server connection scoping.
	 *
	 * @param array $sc Server config.
	 * @return string Token fingerprint or no-token marker.
	 */
	public static function auth_token_fingerprint( array $sc ): string {
		$token = self::resolve_auth_credential( (string) ( $sc['auth_provider'] ?? '' ) )['token'];

		return '' !== $token ? substr( hash( 'sha256', $token ), 0, 16 ) : 'no-token';
	}

	/**
	 * Build auth env shared by bridge spawn and direct Stdio fallback.
	 *
	 * @param string $cache_key Server cache key (e.g. "example", "wporg").
	 * @param array  $sc        Server config.
	 * @return array<string,string> Env var map.
	 */
	private static function build_context_server_env( string $cache_key, array $sc ): array {
		$env = array();

		$jwt = self::resolve_auth_credential( (string) ( $sc['auth_provider'] ?? '' ) )['token'];
		if ( '' === $jwt ) {
			$jwt = getenv( 'JWT_TOKEN' );
		}
		if ( $jwt ) {
			$env['JWT_TOKEN'] = $jwt;
		}

		/**
		 * Filters the environment variables handed to upstream MCP servers
		 * through the bridge and the direct stdio fallback. The bridge
		 * receives them on its stdin and sets them only in each upstream's
		 * spawn environment; the direct fallback sets them only in its
		 * child's environment. They never appear in a command line.
		 *
		 * Callers should add ONLY values the upstream MCP servers need,
		 * e.g. auth tokens, basic-auth credentials, custom headers. Proxy
		 * configuration is already plumbed separately from `proxy`.
		 *
		 * @since 1.0.0
		 *
		 * @param array  $env       Map of env var name => value (raw).
		 * @param string $cache_key Server cache key.
		 * @param array  $sc        Server config.
		 */
		return (array) apply_filters( 'intelligence_bridge_spawn_env', $env, $cache_key, $sc );
	}

	/**
	 * Build the validated env map for upstream MCP servers.
	 *
	 * The bridge receives these values on its stdin, not in its argv or
	 * environment, and sets them only in each upstream server's spawn
	 * environment. They are never rendered into a command line.
	 *
	 * @since 1.1.3
	 *
	 * @param string $cache_key Server cache key (e.g. "example", "wporg").
	 * @param array  $sc        Server config.
	 * @return array<string,string> Env var map with POSIX-safe names only.
	 */
	public static function build_bridge_spawn_env( string $cache_key, array $sc ): array {
		$env = array();
		foreach ( self::build_context_server_env( $cache_key, $sc ) as $key => $value ) {
			// Drop malformed keys defensively so a misbehaving filter
			// callback can't corrupt the spawn.
			if ( preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', (string) $key ) ) {
				$env[ (string) $key ] = (string) $value;
			}
		}

		return $env;
	}

	/**
	 * Create the best available transport for connecting to the MCP server.
	 *
	 * Checks for a running mcp-bridge first (TCP, sub-second). If no bridge
	 * is running, auto-starts one via proc_open and waits for it to be ready.
	 * Falls back to direct StdioTransport only if the bridge fails to start.
	 *
	 * @param array  $sc        Server config.
	 * @param string $cache_key Server cache key.
	 * @return object
	 */
	private static function create_transport( array $sc, string $cache_key, string $server_key, float $timeout = 0.0, float $deadline = 0.0 ) {
		if ( 'streamable-http' === (string) ( $sc['transport'] ?? '' ) ) {
			require_once __DIR__ . '/class-intelligence-streamable-http-transport.php';

			return new \Intelligence_Streamable_Http_Transport(
				(string) $sc['url'],
				self::build_streamable_http_headers( $sc, $server_key ),
				$timeout,
				$deadline,
				self::streamable_http_proxy_url( $sc )
			);
		}

		// Every command path (bridge reuse, bridge start, direct fallback)
		// shares one fail-closed host gate.
		if ( ! Intelligence_Command_Server_Policy::can_spawn_commands() ) {
			throw new \RuntimeException( Intelligence_Command_Server_Policy::spawn_denied_message() ); // phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message, not rendered output.
		}

		// Try an existing bridge first.
		$bridge = Intelligence_Context_Bridge_Manager::get_bridge_state( $cache_key );
		if ( $bridge ) {
			require_once __DIR__ . '/class-tcp-transport.php';

			self::cli_log( "  Bridge running on port {$bridge['port']}." );

			return new \Intelligence_Tcp_Transport( '127.0.0.1', (int) $bridge['port'], self::transport_timeout( $timeout ), (string) $bridge['authToken'] );
		}

		// No bridge running — try to auto-start one.
		$bridge = Intelligence_Context_Bridge_Manager::start_bridge( $sc, $cache_key, self::build_bridge_spawn_env( $server_key, $sc ), $timeout );
		if ( $bridge ) {
			require_once __DIR__ . '/class-tcp-transport.php';
			return new \Intelligence_Tcp_Transport( '127.0.0.1', (int) $bridge['port'], self::transport_timeout( $timeout ), (string) $bridge['authToken'] );
		}

		// Bridge failed to start — fall back to direct spawn.
		self::cli_log( '  Bridge unavailable, falling back to direct connection (slower)...' );

		list( $cmd, $cmd_args, $cmd_env ) = Intelligence_Context_Bridge_Manager::build_spawn_command( $sc['command'], $sc['args'], $sc['proxy'], self::build_bridge_spawn_env( $server_key, $sc ) );
		$transport                        = new Intelligence_Managed_Stdio_Transport( $cmd, $cmd_args, $cmd_env );
		$transport->set_request_deadline( $deadline );
		return $transport;
	}

	/**
	 * Resolve the explicit proxy route for a direct HTTP transport.
	 *
	 * Stdio servers inherit the existing proxy environment map. Direct HTTP
	 * transports need the same route as a URL because the WordPress HTTP API
	 * does not consume per-request proxy environment variables.
	 *
	 * @param array $sc Server configuration.
	 * @return string Proxy URL or an empty string when no explicit route exists.
	 */
	private static function streamable_http_proxy_url( array $sc ): string {
		if ( is_scalar( $sc['proxy_url'] ?? null ) && '' !== trim( (string) $sc['proxy_url'] ) ) {
			return trim( (string) $sc['proxy_url'] );
		}

		$proxy = $sc['proxy'] ?? array();
		if ( is_string( $proxy ) ) {
			return trim( $proxy );
		}
		if ( ! is_array( $proxy ) ) {
			return '';
		}

		$is_https = 'https' === strtolower( (string) parse_url( (string) ( $sc['url'] ?? '' ), PHP_URL_SCHEME ) ); // phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- The standalone MCP client also runs without WordPress bootstrap.
		$keys     = $is_https
			? array( 'HTTPS_PROXY', 'https_proxy', 'https', 'HTTP_PROXY', 'http_proxy', 'http' )
			: array( 'HTTP_PROXY', 'http_proxy', 'http', 'HTTPS_PROXY', 'https_proxy', 'https' );

		foreach ( $keys as $key ) {
			if ( is_scalar( $proxy[ $key ] ?? null ) && '' !== trim( (string) $proxy[ $key ] ) ) {
				return trim( (string) $proxy[ $key ] );
			}
		}

		return '';
	}

	/**
	 * Bound transport connection time while retaining its default when unbounded.
	 *
	 * @param float $timeout Remaining request budget; zero is unbounded.
	 * @return float
	 */
	private static function transport_timeout( float $timeout ): float {
		return $timeout > 0.0 ? $timeout : 5.0;
	}

	/**
	 * Wait while another caller in this request is connecting the same key.
	 *
	 * Returns once that caller releases the key (its connection is then
	 * cached, or this caller connects itself) or this caller's budget runs
	 * out. Only pool fibers can overlap a connection, and they yield while
	 * waiting.
	 *
	 * @param string $cache_key  Connection cache key.
	 * @param float  $timeout    Caller's total budget in seconds; zero is unbounded.
	 * @param float  $started_at When the caller started.
	 */
	private static function await_connecting( string $cache_key, float $timeout, float $started_at ): void {
		while ( isset( self::$connecting[ $cache_key ] ) && Intelligence_Remote_Io_Reactor::cooperative() ) {
			if ( $timeout > 0.0 && microtime( true ) - $started_at >= $timeout ) {
				return;
			}
			Intelligence_Remote_Io_Reactor::sleep( 0.02 );
		}
	}

	/**
	 * Build a cache key for context-server clients and bridge processes.
	 *
	 * Context server access is principal-scoped: the same named server can expose
	 * different providers depending on the agent config and OAuth token used when
	 * the bridge was spawned. Reusing a bridge by server key alone lets a no-user
	 * or different-agent connection poison later authenticated fetches in a long
	 * drain.
	 *
	 * @param string $server_key Named server key.
	 * @param string $agent_slug Agent slug.
	 * @param array  $sc Server config.
	 * @return string Cache key safe for bridge-state storage.
	 */
	public static function connection_cache_key( string $server_key, string $agent_slug, array $sc ): string {
		$auth_provider = (string) ( $sc['auth_provider'] ?? '' );
		$user_id       = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$fingerprint   = self::auth_token_fingerprint( $sc );

		return implode(
			':',
			array(
				$server_key,
				'agent-' . ( '' !== $agent_slug ? self::cache_key_part( $agent_slug ) : 'default' ),
				'user-' . $user_id,
				'auth-' . ( '' !== $auth_provider ? self::cache_key_part( $auth_provider ) : 'none' ),
				'token-' . $fingerprint,
			)
		);
	}

	/**
	 * Normalize one cache-key segment without requiring WordPress bootstrap.
	 *
	 * @param string $value Raw segment value.
	 * @return string Normalized segment.
	 */
	private static function cache_key_part( string $value ): string {
		$part = strtolower( preg_replace( '/[^a-zA-Z0-9_-]+/', '-', $value ) ?? '' );
		$part = trim( $part, '-' );

		return '' !== $part ? $part : 'default';
	}

	/**
	 * Build headers for Streamable HTTP MCP requests.
	 *
	 * @param array  $sc        Server config.
	 * @param string $cache_key Server cache key.
	 * @return array<string,string>
	 */
	private static function build_streamable_http_headers( array $sc, string $cache_key ): array {
		$headers = array();
		foreach ( (array) ( $sc['headers'] ?? array() ) as $key => $value ) {
			if ( is_string( $key ) && '' !== $key && is_scalar( $value ) ) {
				$headers[ $key ] = (string) $value;
			}
		}

		$auth_provider = (string) ( $sc['auth_provider'] ?? '' );
		if ( '' !== $auth_provider && self::is_empty_authorization_header( $headers['Authorization'] ?? null ) ) {
			$token = self::resolve_auth_credential( $auth_provider )['token'];
			if ( '' !== $token ) {
				$headers['Authorization'] = 'Bearer ' . $token;
			}
		}

		/**
		 * Filters Streamable HTTP MCP headers before each transport is created.
		 *
		 * @since 1.0.0
		 *
		 * @param array  $headers   HTTP headers.
		 * @param array  $sc        Server config.
		 * @param string $cache_key Server key.
		 */
		return (array) apply_filters( 'intelligence_streamable_http_headers', $headers, $sc, $cache_key );
	}

	/**
	 * Whether an Authorization header should be treated as unset.
	 *
	 * Bundle/runtime configs may carry a placeholder value like "Bearer" or
	 * "Bearer " to indicate auth is provider-backed. That placeholder must not
	 * block injecting the current auth_provider token.
	 *
	 * @param mixed $value Header value.
	 * @return bool
	 */
	private static function is_empty_authorization_header( mixed $value ): bool {
		if ( null === $value || '' === $value ) {
			return true;
		}

		if ( ! is_scalar( $value ) ) {
			return false;
		}

		return 1 === preg_match( '/^Bearer\s*$/i', trim( (string) $value ) );
	}

	/**
	 * Whether an MCP error means the long-lived bridge session expired.
	 *
	 * @param string $error Error message.
	 * @return bool
	 */
	private static function is_stale_bridge_session_error( string $error ): bool {
		$trimmed = trim( $error );
		if ( '' === $trimmed ) {
			return false;
		}

		// A server that could not start is a configuration failure the bridge
		// reports explicitly. Restarting the bridge cannot fix it, so it
		// is never a stale session, even when the transport also saw a close.
		if ( self::is_server_startup_failure( $trimmed ) ) {
			return false;
		}

		if ( str_starts_with( $trimmed, '{' ) || str_starts_with( $trimmed, '[' ) ) {
			$decoded = json_decode( $trimmed, true );
			if ( is_array( $decoded ) && ! array_key_exists( 'error', $decoded ) ) {
				return false;
			}

			if ( is_array( $decoded['error'] ?? null ) ) {
				$error = (string) ( $decoded['error']['message'] ?? wp_json_encode( $decoded['error'] ) );
			} elseif ( isset( $decoded['error'] ) ) {
				$error = (string) $decoded['error'];
			}
		}

		$patterns = array(
			'Session not found',
			'Invalid or expired session',
			'Missing or expired MCP session',
			'Session expired',
			'expired session',
			'Send initialize first',
			'MCP bridge connection closed',
		);

		foreach ( $patterns as $pattern ) {
			if ( false !== stripos( $error, $pattern ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether an error is the bridge's report that the MCP server died at startup.
	 *
	 * @param string $error Error message.
	 * @return bool
	 */
	private static function is_server_startup_failure( string $error ): bool {
		return false !== stripos( $error, 'MCP server exited during startup' )
			|| false !== stripos( $error, 'MCP server failed to start' );
	}

	/**
	 * Build a stale bridge exception without treating the message as output.
	 *
	 * @param string          $message  Raw upstream error message.
	 * @param \Throwable|null $previous Previous exception, if any.
	 * @return Intelligence_Stale_Bridge_Session_Exception
	 */
	private static function stale_bridge_session_exception( string $message, ?\Throwable $previous = null ): Intelligence_Stale_Bridge_Session_Exception {
		// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception messages are control-flow signals here, not rendered output.
		return new Intelligence_Stale_Bridge_Session_Exception( $message, 0, $previous );
	}

	/**
	 * Ensure proxy environment variables are set in the current process.
	 *
	 * The MCP server inherits its parent's environment, but macOS proxy
	 * settings don't propagate to child processes. Setting these via
	 * putenv ensures the spawned context server can reach internal
	 * services through the configured proxy.
	 *
	 * @param array $proxy_vars Key/value pairs of proxy environment variables.
	 */
	private static function ensure_proxy_env( array $proxy_vars ): void {
		foreach ( $proxy_vars as $key => $value ) {
			if ( ! getenv( $key ) ) {
				putenv( "{$key}={$value}" );
			}
		}
	}

	/**
	 * Snapshot configured proxy environment variables before temporary mutation.
	 *
	 * @param array $proxy_vars Key/value pairs of proxy environment variables.
	 * @return array<string,string|false> Previous env values keyed by variable name.
	 */
	private static function snapshot_proxy_env( array $proxy_vars ): array {
		$snapshot = array();

		foreach ( $proxy_vars as $key => $_value ) {
			$snapshot[ $key ] = getenv( $key );
		}

		return $snapshot;
	}

	/**
	 * Restore proxy environment variables after a scoped MCP operation.
	 *
	 * @param array<string,string|false> $snapshot Previous env values keyed by variable name.
	 */
	private static function restore_proxy_env( array $snapshot ): void {
		foreach ( $snapshot as $key => $value ) {
			if ( false === $value ) {
				putenv( $key );
				continue;
			}

			putenv( "{$key}={$value}" );
		}
	}

	/**
	 * Connect to a context server, execute a callback, and disconnect.
	 *
	 * Discovers available providers from the MCP server and passes
	 * them to the callback alongside the client.
	 *
	 * @param callable $callback   Receives ( McpClient $client, string[] $providers ). Must return an array.
	 * @param string   $agent_slug Agent slug. Auto-resolved if empty.
	 * @param string   $server_key Named server key. Empty uses the first (or only) server.
	 * @param float    $timeout    Optional total request budget in seconds; zero is unbounded.
	 * @return array The callback's return value, or an error array on failure.
	 */
	public static function connect( callable $callback, string $agent_slug = '', string $server_key = '', float $timeout = 0.0, ): array {
		if ( $timeout > 0.0 && ! is_finite( Intelligence_Context_Request_Deadline::remaining() ) ) {
			return Intelligence_Context_Request_Deadline::run(
				$timeout,
				static fn(): array => self::connect( $callback, $agent_slug, $server_key, 0.0 )
			);
		}

		$all = self::all_server_configs( $agent_slug );
		if ( empty( $all ) ) {
			return array(
				'success' => false,
				'error'   => 'No context server configured. Run setup to configure a context server.',
			);
		}

		if ( ! class_exists( McpClient::class ) ) {
			return array(
				'success' => false,
				'error'   => sprintf(
					'php-mcp-client runtime dependency is missing. Build or deploy Intelligence with Composer dependencies installed: composer install --no-dev --prefer-dist --classmap-authoritative in %s.',
					defined( 'INTELLIGENCE_PLUGIN_DIR' ) ? INTELLIGENCE_PLUGIN_DIR : 'the intelligence plugin directory'
				),
			);
		}

		$effective_key = self::effective_server_key( $all, $server_key );

		$sc = $all[ $effective_key ];

		if ( 'streamable-http' === (string) ( $sc['transport'] ?? '' ) ) {
			if ( empty( $sc['url'] ) ) {
				return array(
					'success' => false,
					'error'   => 'No context server URL configured. Set url for Streamable HTTP MCP transport.',
				);
			}
		} elseif ( empty( $sc['command'] ) && in_array( 'command', (array) ( $sc['restricted_fields'] ?? array() ), true ) ) {
			return array(
				'success'       => false,
				'error'         => "{$sc['server_label']} connection failed: " . Intelligence_Command_Server_Policy::restricted_server_message(),
				'failure_class' => 'command_servers_unavailable',
			);
		} elseif ( empty( $sc['command'] ) ) {
			return array(
				'success' => false,
				'error'   => 'No context server configured. Run setup to configure a context server.',
			);
		} elseif ( ! Intelligence_Command_Server_Policy::can_spawn_commands() ) {
			return array(
				'success'       => false,
				'error'         => "{$sc['server_label']} connection failed: " . Intelligence_Command_Server_Policy::spawn_denied_message(),
				'failure_class' => 'command_servers_unavailable',
			);
		}

		$label      = $sc['server_label'];
		$auth_error = self::resolve_auth_credential( (string) ( $sc['auth_provider'] ?? '' ) )['error'];

		// A Streamable HTTP server has no credential source besides its declared
		// provider, so a request without that token can only be rejected.
		if ( '' !== $auth_error && 'streamable-http' === (string) ( $sc['transport'] ?? '' ) ) {
			return self::authentication_failure_result( $label, $auth_error, $sc, $effective_key );
		}

		$proxy_vars         = Intelligence_Command_Server_Policy::proxy_env( $sc['proxy'] );
		$proxy_env_snapshot = self::snapshot_proxy_env( $proxy_vars );

		$client              = null;
		$auth_window_granted = false;
		$cache_key           = self::connection_cache_key( $effective_key, $agent_slug, $sc );
		$started_at          = microtime( true );
		$timeout             = is_finite( Intelligence_Context_Request_Deadline::remaining() ) ? Intelligence_Context_Request_Deadline::clamp( $timeout > 0.0 ? $timeout : INF ) : $timeout;
		if ( $timeout <= 0.0 && is_finite( Intelligence_Context_Request_Deadline::remaining() ) ) {
			return self::connection_failure_result( $label, 'Context-server request time budget exhausted.', PHP_FLOAT_MIN, $started_at );
		}
		$result = array(
			'success' => false,
			'error'   => "{$label} connection failed.",
		);

		self::await_connecting( $cache_key, $timeout, $started_at );

		// Reuse existing connection within this PHP process.
		if ( isset( self::$connections[ $cache_key ] ) ) {
			try {
				$cached = self::$connections[ $cache_key ];
				try {
					if ( isset( $cached['transport'] ) && method_exists( $cached['transport'], 'set_request_deadline' ) ) {
						$cached['transport']->set_request_deadline( $timeout > 0.0 ? microtime( true ) + $timeout : 0.0, $timeout );
					}
					return Intelligence_Context_Request_Deadline::run(
						$timeout,
						static fn() => $callback( $cached['client'], $cached['providers'], $effective_key, $cached['provider_discovery'] ?? array() )
					);
				} finally {
					self::restore_proxy_env( $proxy_env_snapshot );
				}
			} catch ( \Throwable $e ) {
				// Connection went stale — reconnect below.
				unset( self::$connections[ $cache_key ] );
				if ( self::is_stale_bridge_session_error( $e->getMessage() ) ) {
					$recovery_failure = self::recover_stale_bridge_session( $cache_key, $sc, $effective_key, $timeout, $started_at, $label );
					if ( null !== $recovery_failure ) {
						return $recovery_failure;
					}
				}
			}
		}

		// @phpstan-ignore-next-line WP-CLI output calls are intentionally side-effect-only.
		self::cli_log( "Connecting to {$label}..." );

		try {
			for ( $attempt = 0; $attempt < 3; $attempt++ ) {
				$transport = null;
				try {
					$remaining_timeout = $timeout > 0.0 ? $timeout - ( microtime( true ) - $started_at ) : 0.0;
					if ( $timeout > 0.0 && $remaining_timeout <= 0.0 ) {
						throw new \RuntimeException( 'Context-server request time budget exhausted.' );
					}
					self::ensure_proxy_env( $proxy_vars );
					self::$connecting[ $cache_key ] = true;

					$transport         = self::create_transport( $sc, $cache_key, $effective_key, $remaining_timeout, $timeout > 0.0 ? $started_at + $timeout : 0.0 );
					$handshake_timeout = self::remaining_connect_timeout( $timeout, $started_at );
					if ( $timeout > 0.0 && $handshake_timeout <= 0.0 ) {
						throw new \RuntimeException( 'Context-server request time budget exhausted before MCP handshake.' );
					}
					if ( $timeout > 0.0 && method_exists( $transport, 'set_request_deadline' ) ) {
						$transport->set_request_deadline( $started_at + $timeout, $handshake_timeout );
					}
					if ( $timeout > 0.0 && method_exists( $transport, 'set_connect_timeout' ) ) {
						$transport->set_connect_timeout( $handshake_timeout );
					}
					$capabilities = new ClientCapabilities();
					// @phpstan-ignore-next-line php-mcp-client exposes this constructor at runtime; scoped smoke doubles can shadow it in CI analysis.
					$client = new McpClient( $transport, $capabilities, 'intelligence', INTELLIGENCE_VERSION );
					// @phpstan-ignore-next-line php-mcp-client exposes connect() at runtime; scoped smoke doubles can shadow it in CI analysis.
					$handshake_limit = '' !== $auth_error ? self::UNAUTHENTICATED_HANDSHAKE_SECONDS : 60.0;
					// Only a handshake given the full window says the server cannot authenticate;
					// one cut short by the caller's budget says nothing about credentials.
					$auth_window_granted = $timeout <= 0.0 || $handshake_timeout >= $handshake_limit;
					$client->connect( $timeout > 0.0 ? min( $handshake_limit, $handshake_timeout ) : $handshake_limit );
					$initialization_failure = self::initialization_failure( $client, $sc, $effective_key );
					if ( null !== $initialization_failure ) {
						$initialization_error = $initialization_failure['error'];
						unset( $initialization_failure['error'] );
						$result = array_merge(
							self::connection_failure_result( $label, $initialization_error, $timeout, $started_at ),
							$initialization_failure
						);
						break;
					}

					$discovery = self::discover_providers_when_ready(
						$client,
						$sc,
						$cache_key,
						$timeout > 0.0 ? max( 0.0, $timeout - ( microtime( true ) - $started_at ) ) : 0.0
					);
					$providers = $discovery['providers'];

					$callback_timeout = $timeout > 0.0 ? $timeout - ( microtime( true ) - $started_at ) : 0.0;
					if ( $timeout > 0.0 && $callback_timeout <= 0.0 ) {
						throw new \RuntimeException( 'Context-server request time budget exhausted.' );
					}
					// Direct stdio fallback owns a child process. It is request-scoped so its
					// cleanup cannot be deferred until PHP shutdown after CLI output.
					if ( $transport instanceof StdioTransport ) {
						$result = Intelligence_Context_Request_Deadline::run(
							$callback_timeout,
							static fn() => $callback( $client, $providers, $effective_key, $discovery['diagnostics'] )
						);
					} else {
						// Cache non-child transports for every caller in this request,
						// including concurrent ones: the client serves requests in parallel.
						self::$connections[ $cache_key ] = array(
							'client'             => $client,
							'providers'          => $providers,
							'provider_discovery' => $discovery['diagnostics'],
							'transport'          => $transport,
						);
						unset( self::$connecting[ $cache_key ] );
						$result = Intelligence_Context_Request_Deadline::run(
							$callback_timeout,
							static fn() => $callback( $client, $providers, $effective_key, $discovery['diagnostics'] )
						);
					}
					break;
				} catch ( Intelligence_Stale_Bridge_Session_Exception $e ) {
					// Don't cache failed connections.
					unset( self::$connections[ $cache_key ] );

					if ( $attempt < 2 ) {
						// @phpstan-ignore-next-line WP-CLI output calls are intentionally side-effect-only.
						self::cli_log( '  Bridge session expired during provider execution; restarting bridge and retrying...' );
						$recovery_failure = self::recover_stale_bridge_session( $cache_key, $sc, $effective_key, $timeout, $started_at, $label );
						if ( null !== $recovery_failure ) {
							$result = $recovery_failure;
							break;
						}
						continue;
					}

					$result = self::connection_failure_result( $label, $e->getMessage(), $timeout, $started_at, $transport );
					break;
				} catch ( \Throwable $e ) {
					// Don't cache failed connections.
					unset( self::$connections[ $cache_key ] );

					if ( $attempt < 2 && self::is_stale_bridge_session_error( $e->getMessage() ) ) {
						// @phpstan-ignore-next-line WP-CLI output calls are intentionally side-effect-only.
						self::cli_log( '  Bridge session expired; restarting bridge and retrying...' );
						$recovery_failure = self::recover_stale_bridge_session( $cache_key, $sc, $effective_key, $timeout, $started_at, $label );
						if ( null !== $recovery_failure ) {
							$result = $recovery_failure;
							break;
						}
						continue;
					}

					$result = self::connection_failure_result( $label, $e->getMessage(), $timeout, $started_at, $transport );
					break;
				} finally {
					unset( self::$connecting[ $cache_key ] );
					// One ownership boundary for every transport this attempt opened:
					// only the cached live connection outlives it. A failed handshake,
					// discovery, or callback closes its socket so the bridge frees the
					// slot instead of counting a dead client against its limit.
					$cached = ( self::$connections[ $cache_key ]['transport'] ?? null ) === $transport;
					if ( null !== $transport && ! $cached && method_exists( $transport, 'disconnect' ) ) {
						try {
							$transport->disconnect();
							if ( $transport instanceof StdioTransport && method_exists( $transport, 'diagnostics' ) ) {
								$result['transport_diagnostics'] = $transport->diagnostics();
							}
						} catch ( \Throwable $cleanup_error ) {
							self::cli_log( '  Transport cleanup failed: ' . $cleanup_error->getMessage() );
						}
					}
				}
			}
		} finally {
			self::restore_proxy_env( $proxy_env_snapshot );
		}

		if ( empty( $result['success'] ) ) {
			$result = self::classify_authentication_failure( $result, $label, $auth_error, $auth_window_granted, $sc, $effective_key );
		}

		// Cached bridge and HTTP connections remain available for reuse in this request.
		return $result;
	}

	/**
	 * Resolve the configured server a key addresses.
	 *
	 * An explicit match wins, otherwise the first configured server, the same
	 * server server_config() resolves, so cache and bridge-state keys agree.
	 *
	 * @param array  $all        Server configs keyed by server key.
	 * @param string $server_key Requested server key.
	 */
	private static function effective_server_key( array $all, string $server_key ): string {
		return ( '' !== $server_key && isset( $all[ $server_key ] ) ) ? $server_key : (string) array_key_first( $all );
	}

	/**
	 * Name authentication as the cause of a failed connection when it is one.
	 *
	 * An HTTP 401/403 is an authentication rejection. A stdio server whose
	 * declared provider has no token can still authenticate from its own
	 * credential cache, so its failure is attributed to authentication only on
	 * evidence: the server reported a failed upstream connection that is not a
	 * network error (ENOTFOUND, ECONNREFUSED, ...), or it was
	 * given the full handshake window and never answered — the interactive
	 * login it falls back to. A handshake cut short by the caller's budget
	 * keeps its original class.
	 *
	 * @param array  $result              Failed connection result.
	 * @param string $label               Server label.
	 * @param string $auth_error          Provider credential error, or empty.
	 * @param bool   $auth_window_granted Whether the handshake had its full window.
	 * @param array  $sc                  Server config.
	 * @param string $server_key          Configured server key.
	 * @return array
	 */
	private static function classify_authentication_failure( array $result, string $label, string $auth_error, bool $auth_window_granted, array $sc, string $server_key ): array {
		$error      = (string) ( $result['error'] ?? '' );
		$rejected   = 1 === preg_match( '/\bHTTP 40[13]\b/', $error );
		$upstream   = 'initialization_connection_failed' === ( $result['failure_class'] ?? '' )
			&& 1 !== preg_match( '/^E[A-Z_]+$/', (string) ( $result['error_code'] ?? '' ) );
		$unanswered = '' !== $auth_error && ( $upstream || $auth_window_granted );
		if ( ! $rejected && ! $unanswered ) {
			return $result;
		}

		$reason = '' !== $auth_error ? $auth_error : 'the server rejected its credentials.';
		$prefix = "{$label} connection failed: ";
		$detail = str_starts_with( $error, $prefix ) ? substr( $error, strlen( $prefix ) ) : $error;

		$classified = array_merge(
			$result,
			self::authentication_failure_result( $label, '' !== $detail ? "{$reason} ({$detail})" : $reason, $sc, $server_key )
		);
		unset( $classified['timed_out'], $classified['error_code'], $classified['initialization_instructions'] );

		return $classified;
	}

	/**
	 * Build the authentication failure shape search health and doctor consume.
	 *
	 * @param string $label      Server label.
	 * @param string $reason     Actionable authentication reason.
	 * @param array  $sc         Server config.
	 * @param string $server_key Configured server key.
	 * @return array
	 */
	private static function authentication_failure_result( string $label, string $reason, array $sc, string $server_key ): array {
		$next_steps    = array();
		$auth_provider = (string) ( $sc['auth_provider'] ?? '' );
		if ( '' !== $auth_provider ) {
			$next_steps[] = "wp datamachine auth status {$auth_provider}";
			$next_steps[] = "wp datamachine auth connect {$auth_provider}";
		}
		$next_steps[] = "wp intelligence mcp status --server={$server_key} --format=json";

		return array(
			'success'       => false,
			'error'         => "{$label} connection failed: {$reason}",
			'failure_class' => 'authentication',
			'diagnostic'    => 'provider_authentication_required',
			'next_steps'    => $next_steps,
		);
	}

	/**
	 * Connect to all named context servers sequentially and merge results.
	 *
	 * Calls the callback for each configured server. The callback receives
	 * an additional $server_key argument. Results are merged into a single
	 * array with per-server status tracking.
	 *
	 * @param callable $callback   Receives ( McpClient $client, string[] $providers, string $server_key, array $provider_discovery ). Must return an array.
	 * @param string   $agent_slug Agent slug. Auto-resolved if empty.
	 * @param string   $server_key If non-empty, only connect to this specific server.
	 * @param float    $per_server_timeout Optional budget per server in seconds; zero is unbounded.
	 * @param float    $total_timeout      Optional aggregate budget in seconds; zero is unbounded.
	 * @param string[] $server_keys        Optional explicit execution plan.
	 * @return array Merged results with 'servers' key tracking per-server outcomes.
	 */
	public static function connect_all( callable $callback, string $agent_slug = '', string $server_key = '', float $per_server_timeout = 0.0, float $total_timeout = 0.0, array $server_keys = array() ): array {
		$all = self::all_server_configs( $agent_slug );

		if ( empty( $all ) ) {
			return array(
				'success' => false,
				'error'   => 'No context servers configured. Run setup to configure a context server.',
			);
		}

		if ( ! class_exists( McpClient::class ) ) {
			return array(
				'success' => false,
				'error'   => sprintf(
					'php-mcp-client runtime dependency is missing. Build or deploy Intelligence with Composer dependencies installed: composer install --no-dev --prefer-dist --classmap-authoritative in %s.',
					defined( 'INTELLIGENCE_PLUGIN_DIR' ) ? INTELLIGENCE_PLUGIN_DIR : 'the intelligence plugin directory'
				),
			);
		}

		// If a specific server is requested, only connect to that one.
		if ( ! empty( $server_key ) ) {
			if ( ! isset( $all[ $server_key ] ) ) {
				return array(
					'success' => false,
					'error'   => "Context server '{$server_key}' not found. Available: " . implode( ', ', array_keys( $all ) ),
				);
			}
			$all = array( $server_key => $all[ $server_key ] );
		} elseif ( ! empty( $server_keys ) ) {
			$all = array_intersect_key( $all, array_flip( $server_keys ) );
		}

		$merged  = array(
			'success' => true,
			'servers' => array(),
		);
		$results = array();

		$started_at = microtime( true );

		$server_keys = array_keys( $all );
		foreach ( $server_keys as $index => $key ) {
			$remaining_total = $total_timeout > 0.0 ? $total_timeout - ( microtime( true ) - $started_at ) : 0.0;
			if ( $total_timeout > 0.0 && $remaining_total <= 0.0 ) {
				$merged['servers'][ $key ] = array(
					'success'       => false,
					'error'         => 'Federated search time budget exhausted before connecting.',
					'label'         => $all[ $key ]['server_label'],
					'failure_class' => 'timeout_budget',
					'timed_out'     => true,
				);
				continue;
			}

			$server_timeout = $per_server_timeout;
			if ( $remaining_total > 0.0 ) {
				// Sequential dispatch cannot overlap lanes, so reserve an equal share
				// of the remaining aggregate time for every unattempted server.
				$fair_share = $remaining_total / ( count( $server_keys ) - $index );
				if ( $server_timeout <= 0.0 || $fair_share < $server_timeout ) {
					$server_timeout = $fair_share;
				}
			}
			$server_started_at = microtime( true );
			$result            = self::connect(
				function ( McpClient $client, array $providers, string $active_server = '', array $provider_discovery = array() ) use ( $callback, $key ) {
					unset( $active_server );
					return $callback( $client, $providers, $key, $provider_discovery );
				},
				$agent_slug,
				$key,
				$server_timeout
			);
			// An authentication failure names its cause even when it consumed the budget.
			$timed_out = 'authentication' !== ( $result['failure_class'] ?? '' )
				&& ( ! empty( $result['timed_out'] ) || ( $server_timeout > 0.0 && microtime( true ) - $server_started_at >= $server_timeout ) );

			$merged['servers'][ $key ] = array(
				'success' => ! empty( $result['success'] ),
				'error'   => $result['error'] ?? '',
				'label'   => $all[ $key ]['server_label'],
			);
			foreach ( array( 'failure_class', 'error_code', 'diagnostic', 'initialization_instructions', 'next_steps' ) as $field ) {
				if ( isset( $result[ $field ] ) ) {
					$merged['servers'][ $key ][ $field ] = $result[ $field ];
				}
			}
			if ( $timed_out ) {
				$merged['servers'][ $key ]['failure_class'] = 'timeout_budget';
				$merged['servers'][ $key ]['timed_out']     = true;
			}

			$results[ $key ] = $result;
		}

		return array_merge( $merged, array( 'results' => $results ) );
	}

	/**
	 * Build a connection failure envelope without losing a bounded timeout.
	 *
	 * @param string $label      Server label.
	 * @param string $error      Original error.
	 * @param float  $timeout    Configured request budget.
	 * @param float  $started_at Request start timestamp.
	 * @return array
	 */
	private static function connection_failure_result( string $label, string $error, float $timeout, float $started_at, ?object $transport = null ): array {
		$result = array(
			'success' => false,
			'error'   => "{$label} connection failed: {$error}",
		);

		if ( $timeout > 0.0 && ( microtime( true ) - $started_at >= $timeout || self::is_timeout_error( $error ) ) ) {
			$result['failure_class'] = 'timeout_budget';
			$result['timed_out']     = true;
		}

		if ( null !== $transport && method_exists( $transport, 'diagnostics' ) ) {
			$result['transport_diagnostics'] = $transport->diagnostics();
		}

		return $result;
	}

	/**
	 * Detect a degraded initialize response before any capability-gated request.
	 *
	 * An MCP gateway may complete initialization with
	 * experimental.connectionFailed when its upstream connection failed. Calling
	 * tools/list first replaces that useful metadata with the SDK's generic
	 * missing-tools-capability exception.
	 *
	 * @param McpClient $client     Initialized MCP client.
	 * @param array     $sc         Server config.
	 * @param string    $server_key Configured server key.
	 * @return array|null Structured failure, or null when tools are available.
	 */
	private static function initialization_failure( McpClient $client, array $sc, string $server_key ): ?array {
		// The method_exists()/is_object() guards below are always true against
		// php-mcp-client, but smoke-test doubles omit these methods.
		// @phpstan-ignore-next-line function.alreadyNarrowedType
		if ( ! method_exists( $client, 'getServerInfo' ) ) {
			return null;
		}

		$server_info = $client->getServerInfo();
		// @phpstan-ignore-next-line function.alreadyNarrowedType
		if ( ! is_object( $server_info ) || ! method_exists( $server_info, 'getCapabilities' ) ) {
			return null;
		}

		$capabilities = $server_info->getCapabilities();
		$experimental = array();
		// @phpstan-ignore-next-line function.alreadyNarrowedType
		if ( is_object( $capabilities ) && method_exists( $capabilities, 'getExperimental' ) ) {
			$experimental = $capabilities->getExperimental();
		}
		// @phpstan-ignore-next-line function.alreadyNarrowedType
		$connection_failed = is_array( $experimental ) ? ( $experimental['connectionFailed'] ?? null ) : null;

		if ( null !== $connection_failed ) {
			$metadata     = is_object( $connection_failed ) ? (array) $connection_failed : ( is_array( $connection_failed ) ? $connection_failed : array() );
			$error_code   = is_scalar( $metadata['code'] ?? null ) ? (string) $metadata['code'] : '';
			$instructions = '';
			// @phpstan-ignore-next-line function.alreadyNarrowedType
			if ( method_exists( $server_info, 'getInstructions' ) ) {
				$instructions = trim( (string) $server_info->getInstructions() );
			}
			$message = 'MCP server connection failed during initialization';
			if ( '' !== $error_code ) {
				$message .= " ({$error_code})";
			}
			if ( '' !== $instructions ) {
				$message .= ': ' . $instructions;
			}

			$result = array(
				'error'                       => $message,
				'failure_class'               => 'initialization_connection_failed',
				'diagnostic'                  => 'mcp_initialization_connection_failed',
				'initialization_instructions' => $instructions,
				'next_steps'                  => self::initialization_failure_next_steps( $server_key ),
			);
			if ( '' !== $error_code ) {
				$result['error_code'] = $error_code;
			}

			return $result;
		}

		// @phpstan-ignore-next-line function.alreadyNarrowedType
		$has_tools = ! method_exists( $capabilities, 'hasTools' ) || $capabilities->hasTools();
		if ( $has_tools ) {
			return null;
		}

		return array(
			'error'         => 'MCP server initialized without tools capability.',
			'failure_class' => 'tools_unsupported',
			'diagnostic'    => 'mcp_tools_unsupported',
			'next_steps'    => self::initialization_failure_next_steps( $server_key ),
		);
	}

	/**
	 * Return safe, copyable diagnostics commands for an initialization failure.
	 *
	 * @param string $server_key Configured server key.
	 * @return string[]
	 */
	private static function initialization_failure_next_steps( string $server_key ): array {
		return array(
			"wp intelligence mcp status --server={$server_key} --format=json",
			'wp intelligence sources doctor --tools',
		);
	}

	/**
	 * Whether a connection or discovery error is a deadline timeout.
	 *
	 * @param string $error Error message.
	 * @return bool
	 */
	private static function is_timeout_error( string $error ): bool {
		$error = strtolower( $error );
		return str_contains( $error, 'time budget' )
			|| str_contains( $error, 'timeout' )
			|| str_contains( $error, 'timed out' )
			|| str_contains( $error, 'etimedout' );
	}

	/**
	 * Keep only provider enum values that are bounded slugs.
	 *
	 * Provider names are rendered into agent context, so values with spaces,
	 * punctuation, markup, or excessive length are dropped.
	 *
	 * @param array $values Raw provider enum values.
	 * @return string[]
	 */
	private static function valid_provider_names( array $values ): array {
		$providers = array();
		foreach ( $values as $value ) {
			if ( ! is_scalar( $value ) ) {
				continue;
			}
			$value = trim( (string) $value );
			if ( '' !== $value && strlen( $value ) <= 64 && 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $value ) ) {
				$providers[] = $value;
			}
		}

		return array_values( array_unique( $providers ) );
	}

	/**
	 * Parse provider discovery and retain bounded schema diagnostics.
	 *
	 * @return array{providers:string[],diagnostics:array}
	 */
	private static function provider_discovery_result( array $tools, string $load_tool_name ): array {
		if ( empty( $load_tool_name ) ) {
			return array(
				'providers'   => array(),
				'diagnostics' => array(
					'status'                     => 'not_applicable',
					'load_provider_tool_present' => false,
					'provider_enum_found'        => false,
					'provider_enum_count'        => 0,
					'schema_shape'               => 'none',
				),
			);
		}

		$tool_list = $tools['tools'] ?? $tools;

		foreach ( $tool_list as $tool ) {
			$name = $tool['name'] ?? $tool->name ?? '';

			if ( $name !== $load_tool_name ) {
				continue;
			}

			$schema = $tool['inputSchema'] ?? $tool->inputSchema ?? array();

			if ( is_object( $schema ) ) {
				$schema = (array) $schema;
			}

			$props = $schema['properties'] ?? array();
			if ( is_object( $props ) ) {
				$props = (array) $props;
			}
			$provider_schema = $props['provider'] ?? array();

			if ( is_object( $provider_schema ) ) {
				$provider_schema = (array) $provider_schema;
			}

			$enum       = $provider_schema['enum'] ?? null;
			$enum_found = is_array( $enum );
			$providers  = $enum_found ? self::valid_provider_names( $enum ) : array();
			$shape      = $enum_found
				? 'properties.provider.enum'
				: ( array_key_exists( 'provider', $props ) ? 'properties.provider' : ( array_key_exists( 'properties', $schema ) ? 'properties' : 'root' ) );

			return array(
				'providers'   => $providers,
				'diagnostics' => array(
					'status'                     => $enum_found ? ( empty( $providers ) ? 'empty_enum' : 'healthy' ) : 'schema_mismatch',
					'load_provider_tool_present' => true,
					'provider_enum_found'        => $enum_found,
					'provider_enum_count'        => count( $providers ),
					'schema_shape'               => $shape,
				),
			);
		}

		return array(
			'providers'   => array(),
			'diagnostics' => array(
				'status'                     => 'tool_missing',
				'load_provider_tool_present' => false,
				'provider_enum_found'        => false,
				'provider_enum_count'        => 0,
				'schema_shape'               => 'none',
			),
		);
	}

	/**
	 * Discover a server's provider enum.
	 *
	 * A server without a load-provider tool has no provider enum to discover.
	 * A healthy discovery is reused across requests like a provider's tool
	 * catalogue: its connection key carries the credential fingerprint, so a
	 * different user or token addresses a fresh entry, and a failed provider
	 * load drops it.
	 *
	 * @param McpClient $client     Connected MCP client.
	 * @param array     $sc         Server config.
	 * @param string    $server_key Connection cache key.
	 * @param float     $timeout    Remaining request budget in seconds; zero is unbounded.
	 * @return array{tools: array, providers: string[], diagnostics: array}
	 */
	private static function discover_providers_when_ready( McpClient $client, array $sc, string $server_key, float $timeout = 0.0 ): array {
		$load_tool_name = (string) ( $sc['load_provider_tool'] ?? '' );
		if ( '' === $load_tool_name ) {
			return array( 'tools' => array() ) + self::provider_discovery_result( array(), '' );
		}

		$cache_key = self::provider_discovery_key( $server_key, $sc );
		$cached    = function_exists( 'get_transient' ) ? get_transient( $cache_key ) : false;
		if ( is_array( $cached ) && ! empty( $cached['providers'] ) ) {
			return array(
				'tools'       => array(),
				'providers'   => array_values( array_map( 'strval', (array) $cached['providers'] ) ),
				'diagnostics' => (array) ( $cached['diagnostics'] ?? array() ),
			);
		}

		$discovery = self::discover_providers( $client, $sc, $server_key, $timeout );
		if ( 'healthy' === ( $discovery['diagnostics']['status'] ?? '' ) && function_exists( 'set_transient' ) ) {
			set_transient(
				$cache_key,
				array(
					'tools'       => array(),
					'providers'   => $discovery['providers'],
					'diagnostics' => $discovery['diagnostics'],
				),
				self::PROVIDER_TOOLS_TTL
			);
		}

		return $discovery;
	}

	/**
	 * Cache key for a server's provider discovery under one configuration.
	 *
	 * @param string $connection_key Connection cache key, which carries the credential fingerprint.
	 * @param array  $sc             Server config.
	 */
	private static function provider_discovery_key( string $connection_key, array $sc ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Hash input only, never unserialized.
		return 'intelligence_provider_discovery_' . md5( $connection_key . '|' . serialize( $sc ) );
	}

	/**
	 * List the server's tools and read its provider enum, waiting briefly for freshly-started bridges.
	 *
	 * The TCP bridge can accept JSON-RPC connections before a two-step upstream
	 * server has finished populating the load-provider enum. Without a short
	 * readiness wait, parallel callers can cache `providers=[]` and incorrectly
	 * report that no server exposes the requested provider.
	 *
	 * @param McpClient $client     Connected MCP client.
	 * @param array     $sc         Server config.
	 * @param string    $server_key Connection cache key.
	 * @param float     $timeout    Remaining request budget in seconds; zero is unbounded.
	 * @return array{tools: array, providers: string[], diagnostics: array}
	 */
	private static function discover_providers( McpClient $client, array $sc, string $server_key, float $timeout = 0.0 ): array {
		$load_tool_name = (string) ( $sc['load_provider_tool'] ?? '' );
		$started_at     = microtime( true );
		if ( $timeout > 0.0 && self::remaining_timeout_for( $timeout, $started_at ) <= 0.0 ) {
			throw new \RuntimeException( 'Context-server request time budget exhausted during provider discovery.' );
		}

		try {
			// @phpstan-ignore-next-line php-mcp-client exposes listTools() at runtime; scoped smoke doubles can shadow it in CI analysis.
			$tools     = $client->listTools( null, self::remaining_timeout_for( $timeout, $started_at ) );
			$discovery = self::provider_discovery_result( $tools, $load_tool_name );
		} catch ( \Throwable $e ) {
			if ( '' === $load_tool_name || ! self::is_transient_discovery_error( $e->getMessage() ) ) {
				throw $e;
			}
			return self::transient_provider_discovery_result( $load_tool_name, $e->getMessage() );
		}
		$providers = $discovery['providers'];

		if ( ! empty( $providers ) || '' === $load_tool_name ) {
			return array(
				'tools'       => $tools,
				'providers'   => $providers,
				'diagnostics' => $discovery['diagnostics'],
			);
		}

		$max_wait = (int) apply_filters(
			'intelligence_provider_discovery_max_wait_seconds',
			5,
			$server_key,
			$sc
		);
		if ( $max_wait < 1 ) {
			$max_wait = 0;
		}

		if ( $max_wait > 0 ) {
			// @phpstan-ignore-next-line WP-CLI output calls are intentionally side-effect-only.
			self::cli_log( "  Provider discovery returned no providers; waiting up to {$max_wait}s..." );
		}

		$waited = 0;
		while ( $waited < $max_wait ) {
			$remaining = self::remaining_timeout_for( $timeout, $started_at );
			if ( $timeout > 0.0 && $remaining <= 0.0 ) {
				throw new \RuntimeException( 'Context-server request time budget exhausted during provider discovery.' );
			}
			$pause = $timeout > 0.0 ? min( 1.0, $remaining ) : 1.0;
			usleep( (int) round( $pause * 1000000 ) );
			++$waited;

			try {
				// @phpstan-ignore-next-line php-mcp-client exposes listTools() at runtime; scoped smoke doubles can shadow it in CI analysis.
				$tools     = $client->listTools( null, self::remaining_timeout_for( $timeout, $started_at ) );
				$discovery = self::provider_discovery_result( $tools, $load_tool_name );
			} catch ( \Throwable $e ) {
				if ( ! self::is_transient_discovery_error( $e->getMessage() ) ) {
					throw $e;
				}
				return self::transient_provider_discovery_result( $load_tool_name, $e->getMessage() );
			}
			$providers = $discovery['providers'];
			if ( ! empty( $providers ) ) {
				return array(
					'tools'       => $tools,
					'providers'   => $providers,
					'diagnostics' => $discovery['diagnostics'],
				);
			}
		}

		return array(
			'tools'       => $tools,
			'providers'   => $providers,
			'diagnostics' => $discovery['diagnostics'],
		);
	}

	/** Whether a tool-list failure is safe to defer to direct provider loading. */
	private static function is_transient_discovery_error( string $error ): bool {
		$error = strtolower( $error );
		foreach ( array( 'temporar', 'unavailable', 'connection closed', 'connection reset', 'connection refused' ) as $signal ) {
			if ( str_contains( $error, $signal ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Build bounded diagnostics for a transient tool-list failure.
	 *
	 * @return array{tools: array, providers: string[], diagnostics: array}
	 */
	private static function transient_provider_discovery_result( string $load_tool_name, string $error ): array {
		return array(
			'tools'       => array(),
			'providers'   => array(),
			'diagnostics' => array(
				'status'                     => 'transient_failure',
				'load_provider_tool_present' => '' !== $load_tool_name,
				'provider_enum_found'        => false,
				'provider_enum_count'        => 0,
				'schema_shape'               => 'unavailable',
				'error'                      => substr( trim( $error ), 0, 240 ),
			),
		);
	}

	/**
	 * Return the remaining setup budget, capped to one MCP request.
	 *
	 * @param float $timeout    Total setup budget; zero is unbounded.
	 * @param float $started_at Unix timestamp with microseconds.
	 * @return float Seconds.
	 */
	private static function remaining_timeout_for( float $timeout, float $started_at ): float {
		if ( $timeout <= 0.0 ) {
			return 30.0;
		}

		return max( 0.0, min( 30.0, $timeout - ( microtime( true ) - $started_at ) ) );
	}

	/**
	 * Preserve an unbounded request while propagating remaining setup budget.
	 *
	 * @param float $timeout    Request budget; zero is unbounded.
	 * @param float $started_at Unix timestamp with microseconds.
	 * @return float
	 */
	private static function remaining_connect_timeout( float $timeout, float $started_at ): float {
		return $timeout > 0.0 ? max( 0.0, $timeout - ( microtime( true ) - $started_at ) ) : 0.0;
	}

	/**
	 * Recover a stale bridge without letting a bounded recovery escape connect().
	 *
	 * @param string $cache_key  Connection cache key.
	 * @param array  $sc         Server config.
	 * @param string $server_key Named server key.
	 * @param float  $timeout    Request budget; zero is unbounded.
	 * @param float  $started_at Request start timestamp.
	 * @param string $label      Server label.
	 * @return array|null Structured failure, or null when recovery completed.
	 */
	private static function recover_stale_bridge_session( string $cache_key, array $sc, string $server_key, float $timeout, float $started_at, string $label ): ?array {
		try {
			$recovery = Intelligence_Context_Bridge_Manager::recover_stale_bridge_session(
				$cache_key,
				$sc,
				self::build_bridge_spawn_env( $server_key, $sc ),
				self::remaining_connect_timeout( $timeout, $started_at )
			);
			if ( ! $recovery['started'] ) {
				return self::connection_failure_result( $label, $recovery['error'], $timeout, $started_at );
			}
		} catch ( \Throwable $error ) {
			return self::connection_failure_result( $label, $error->getMessage(), $timeout, $started_at );
		}

		return null;
	}

	/**
	 * Resolve an Intelligence provider slug to a context server provider name.
	 *
	 * @param string $slug Intelligence provider slug or native provider name.
	 * @return string Context server provider name.
	 */
	public static function context_provider( string $slug, string $agent_slug = '', string $server_key = '' ): string {
		$sc      = self::server_config( $agent_slug, $server_key );
		$aliases = $sc['provider_aliases'];

		return $aliases[ $slug ] ?? $slug;
	}

	/**
	 * Whether a server can answer provider search.
	 *
	 * Search loads each provider through the server's load-provider tool, so a
	 * server without one has no provider to search.
	 *
	 * @param array $sc Server config.
	 */
	public static function serves_provider_search( array $sc ): bool {
		return '' !== (string) ( $sc['load_provider_tool'] ?? '' );
	}

	/**
	 * Load a provider and return its tools.
	 *
	 * @param McpClient $client   Connected MCP client.
	 * @param string    $provider Provider name.
	 * @param float     $timeout  Timeout in seconds.
	 * @param int       $retries  Number of retries on transient errors.
	 * @return array Tool definitions from the provider. Empty on failure.
	 */
	public static function load_provider( McpClient $client, string $provider, float $timeout = 45.0, int $retries = 2, string $agent_slug = '', string $server_key = '' ): array {
		$requested_timeout = $timeout;
		if ( Intelligence_Context_Request_Deadline::clamp( $requested_timeout ) <= 0.0 ) {
			return array( 'error' => 'Context-server request time budget exhausted.' );
		}
		$sc        = self::server_config( $agent_slug, $server_key );
		$tool_name = $sc['load_provider_tool'];

		if ( empty( $tool_name ) ) {
			return array( 'error' => 'No load-provider tool configured.' );
		}

		$cached = self::cached_provider_tools( $provider, $agent_slug, $server_key );
		if ( ! empty( $cached ) ) {
			return $cached;
		}

		$tools = self::load_provider_tools( $client, $tool_name, $provider, $requested_timeout, $retries, $agent_slug, $server_key );
		if ( isset( $tools['error'] ) && function_exists( 'delete_transient' ) ) {
			// A provider the server no longer loads may be missing from its discovery too.
			$connection_key = self::connection_cache_key( self::effective_server_key( self::all_server_configs( $agent_slug ), $server_key ), $agent_slug, $sc );
			delete_transient( self::provider_discovery_key( $connection_key, $sc ) );
		}

		return $tools;
	}

	/**
	 * Call the load-provider tool, retrying transient failures.
	 *
	 * @return array Normalized tool definitions, or an `error` entry.
	 */
	private static function load_provider_tools( McpClient $client, string $tool_name, string $provider, float $requested_timeout, int $retries, string $agent_slug, string $server_key ): array {
		$last_error = '';

		for ( $attempt = 0; $attempt <= $retries; $attempt++ ) {
			$timeout = Intelligence_Context_Request_Deadline::clamp( $requested_timeout );
			if ( $timeout <= 0.0 ) {
				return array( 'error' => 'Context-server request time budget exhausted.' );
			}
			try {
				$response = self::safe_call_result( $client, $tool_name, array( 'provider' => $provider ), $timeout );
			} catch ( \Throwable $e ) {
				$last_error = $e->getMessage();

				if ( self::is_stale_bridge_session_error( $last_error ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not rendered output.
					throw self::stale_bridge_session_exception( $last_error, $e );
				}

				// Retry on transient network errors.
				if ( self::is_retryable( $last_error ) && $attempt < $retries && self::wait_for_retry( 0.5 * ( $attempt + 1 ) ) ) {
					continue;
				}

				return array( 'error' => $last_error );
			}

			$is_error = empty( $response['success'] );
			$text     = (string) ( $response['text'] ?? $response['error'] ?? '' );

			if ( $is_error || empty( $text ) ) {
				$last_error = $text ? $text : 'Empty response from provider';

				if ( self::is_stale_bridge_session_error( $last_error ) ) {
					// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not rendered output.
					throw self::stale_bridge_session_exception( $last_error );
				}

				if ( self::is_retryable( $last_error ) && $attempt < $retries && self::wait_for_retry( 0.5 * ( $attempt + 1 ) ) ) {
					continue;
				}

				return array(
					'error'         => $last_error,
					'failure_class' => (string) ( $response['failure_class'] ?? '' ),
				);
			}

			$decoded = Intelligence_MCP_Limits::json_decode( $text );

			if ( is_array( $decoded ) && ! empty( $decoded['tools'] ) ) {
				$tools = self::normalize_tool_schemas( $decoded['tools'] );
				if ( function_exists( 'set_transient' ) ) {
					set_transient( self::provider_tools_key( $provider, $agent_slug, $server_key ), $tools, self::PROVIDER_TOOLS_TTL );
				}
				return $tools;
			}

			return array( 'error' => 'No tools returned' );
		}

		return array( 'error' => $last_error ? $last_error : 'Max retries exceeded' );
	}

	/**
	 * Normalise tool entries returned by a two-step load-provider tool
	 * into the standard MCP tool shape.
	 *
	 * Two-step meta-tool servers emit each tool as
	 * `{ name, description, parameters: { <param>: { type, description,
	 * required, ... } } }` — parameters are a flat dict with `required`
	 * embedded inside each entry. Standard MCP tools (and the rest of this
	 * codebase) expect `inputSchema: { type: object, properties: {...},
	 * required: [...] }` at the top level.
	 *
	 * Normalising here means downstream readers (inspect CLI, discovery
	 * ability, provider-tool-resolver) only have to handle one shape.
	 *
	 * Tools that already ship `inputSchema` pass through unchanged, so
	 * direct MCP servers are not disturbed.
	 *
	 * @param array $tools Tool entries as returned by the load-provider tool.
	 * @return array Tool entries with `inputSchema` present on every entry.
	 */
	private static function normalize_tool_schemas( array $tools ): array {
		$out = array();

		foreach ( $tools as $tool ) {
			$tool_arr = is_object( $tool ) ? (array) $tool : $tool;

			// Already standard-shape: pass through.
			if ( ! empty( $tool_arr['inputSchema'] ) ) {
				unset( $tool_arr['parameters'] );
				$out[] = $tool_arr;
				continue;
			}

			$parameters = $tool_arr['parameters'] ?? null;

			// No parameters at all — synthesise an empty object schema so
			// downstream readers can safely access .properties / .required.
			if ( ! is_array( $parameters ) ) {
				unset( $tool_arr['parameters'] );
				$tool_arr['inputSchema'] = array(
					'type'       => 'object',
					'properties' => array(),
					'required'   => array(),
				);
				$out[]                   = $tool_arr;
				continue;
			}

			$properties = array();
			$required   = array();

			foreach ( $parameters as $param_name => $param_def ) {
				$param_arr = is_object( $param_def ) ? (array) $param_def : ( is_array( $param_def ) ? $param_def : array() );

				// Hoist the per-parameter `required: true` flag into the
				// schema-level required[] array, then strip it from the
				// property so the per-property dict is pure JSON Schema.
				if ( ! empty( $param_arr['required'] ) ) {
					$required[] = $param_name;
				}
				unset( $param_arr['required'] );

				$properties[ $param_name ] = $param_arr;
			}

			unset( $tool_arr['parameters'] );

			$tool_arr['inputSchema'] = array(
				'type'       => 'object',
				'properties' => $properties,
				'required'   => array_values( array_unique( $required ) ),
			);

			$out[] = $tool_arr;
		}

		return $out;
	}

	/**
	 * Whether an error is transient and worth retrying.
	 *
	 * @param string $error Error message.
	 * @return bool
	 */
	private static function is_retryable( string $error ): bool {
		$transient_patterns = array(
			'Premature close',
			'ECONNRESET',
			'ECONNREFUSED',
			'ETIMEDOUT',
			'socket hang up',
		);

		foreach ( $transient_patterns as $pattern ) {
			if ( stripos( $error, $pattern ) !== false ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Wait for a retry without exceeding the enclosing request deadline.
	 *
	 * @param float $delay Requested backoff in seconds.
	 * @return bool Whether another retry can begin.
	 */
	private static function wait_for_retry( float $delay ): bool {
		$delay = min( $delay, Intelligence_Context_Request_Deadline::remaining() );
		if ( $delay <= 0.0 ) {
			return false;
		}

		Intelligence_Remote_Io_Reactor::sleep( $delay );
		return Intelligence_Context_Request_Deadline::remaining() > 0.0;
	}

	/**
	 * Execute a tool within a loaded provider.
	 *
	 * @param McpClient $client   Connected MCP client.
	 * @param string    $provider Provider name.
	 * @param string    $tool     Tool name within the provider.
	 * @param array     $params   Tool parameters.
	 * @param float     $timeout  Timeout in seconds.
	 * @return string Extracted text, or empty string on failure.
	 */
	public static function execute_tool( McpClient $client, string $provider, string $tool, array $params = array(), float $timeout = 30.0, string $agent_slug = '', string $server_key = '' ): string {
		$result = self::execute_tool_result( $client, $provider, $tool, $params, $timeout, $agent_slug, $server_key );
		return ! empty( $result['success'] ) ? (string) ( $result['text'] ?? '' ) : '';
	}

	/**
	 * Execute a tool within a loaded provider and preserve bounded failure diagnostics.
	 *
	 * @param McpClient $client   Connected MCP client.
	 * @param string    $provider Provider name.
	 * @param string    $tool     Tool name within the provider.
	 * @param array     $params   Tool parameters.
	 * @param float     $timeout  Timeout in seconds.
	 * @return array{success:bool,text?:string,error?:string,failure_class?:string,raw_error_excerpt?:string,window_truncated?:bool,is_error?:bool}
	 */
	public static function execute_tool_result( McpClient $client, string $provider, string $tool, array $params = array(), float $timeout = 30.0, string $agent_slug = '', string $server_key = '' ): array {
		$sc        = self::server_config( $agent_slug, $server_key );
		$tool_name = $sc['execute_tool_tool'];

		if ( empty( $tool_name ) ) {
			return array(
				'success'       => false,
				'error'         => 'No execute-tool tool configured.',
				'failure_class' => 'missing_tool',
			);
		}

		$response = self::safe_call_result(
			$client,
			$tool_name,
			array(
				'provider' => $provider,
				'tool'     => $tool,
				'params'   => ! empty( $params ) ? $params : new \stdClass(),
			),
			$timeout
		);

		if ( empty( $response['success'] ) && function_exists( 'delete_transient' ) ) {
			delete_transient( self::provider_tools_key( $provider, $agent_slug, $server_key ) );
		}

		$response_text = (string) ( $response['text'] ?? $response['error'] ?? '' );
		if ( self::is_stale_bridge_session_error( $response_text ) ) {
			// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not rendered output.
			throw self::stale_bridge_session_exception( $response_text );
		}

		return $response;
	}

	/**
	 * Tool catalogue a provider returned on its last successful load.
	 *
	 * Two-step servers resolve the provider on every execute call, so a
	 * catalogue stays valid across sessions: reusing it spares each search,
	 * read, and discovery a load round trip. A failed execution drops it, and
	 * any change to the server configuration addresses a fresh entry.
	 *
	 * @param string $provider   Provider slug.
	 * @param string $agent_slug Agent slug.
	 * @param string $server_key Context server key.
	 * @return array Normalized tool definitions, or an empty array when none is cached.
	 */
	public static function cached_provider_tools( string $provider, string $agent_slug = '', string $server_key = '' ): array {
		if ( ! function_exists( 'get_transient' ) ) {
			return array();
		}
		$tools = get_transient( self::provider_tools_key( $provider, $agent_slug, $server_key ) );

		return is_array( $tools ) ? $tools : array();
	}

	/** Cache key for a provider's tool catalogue under one server configuration. */
	private static function provider_tools_key( string $provider, string $agent_slug, string $server_key ): string {
		// phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.serialize_serialize -- Hash input only, never unserialized.
		$config = serialize( self::server_config( $agent_slug, $server_key ) );

		return 'intelligence_provider_tools_' . md5( $agent_slug . '|' . $server_key . '|' . $provider . '|' . $config );
	}

	/**
	 * Find tools matching any of the given patterns.
	 *
	 * @param array    $tools    Tool definitions from load_provider().
	 * @param string[] $patterns Substrings to match against tool names.
	 * @return array Matching tool definitions.
	 */
	public static function find_tools( array $tools, array $patterns ): array {
		$matches = array();
		foreach ( $tools as $tool ) {
			$name = $tool['name'] ?? '';
			if ( empty( $name ) ) {
				continue;
			}
			$name_lower = strtolower( $name );
			foreach ( $patterns as $pattern ) {
				if ( str_contains( $name_lower, strtolower( $pattern ) ) ) {
					$matches[] = $tool;
					break;
				}
			}
		}
		return $matches;
	}

	/**
	 * Extract text content from an MCP tool response.
	 *
	 * @param array $response MCP callTool response.
	 * @return string Concatenated text content.
	 */
	public static function extract_text( array $response ): string {
		$parts = array();

		$content = $response['content'] ?? $response;

		if ( ! is_array( $content ) ) {
			return (string) $content;
		}

		foreach ( $content as $item ) {
			if ( is_array( $item ) && ( $item['type'] ?? '' ) === 'text' ) {
				$parts[] = $item['text'] ?? '';
			} elseif ( is_string( $item ) ) {
				$parts[] = $item;
			}
		}

		$text = implode( "\n", $parts );
		if ( '' !== $text || ! array_key_exists( 'structuredContent', $response ) ) {
			return $text;
		}

		// MCP tools may put a successful machine-readable result exclusively in
		// structuredContent. Preserve it as JSON for callers that normalize data.
		$structured = $response['structuredContent'];
		if ( ! is_array( $structured ) && ! is_object( $structured ) ) {
			return $text;
		}

		$encoded = json_encode( $structured ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- The standalone MCP client also runs without WordPress bootstrap.
		return false === $encoded ? $text : $encoded;
	}

	/**
	 * Call an MCP tool with error handling.
	 *
	 * @param McpClient $client    Connected MCP client.
	 * @param string    $tool_name Tool to call.
	 * @param array     $args      Tool arguments.
	 * @param float     $timeout   Timeout in seconds.
	 * @return string Extracted text, or empty string on failure.
	 */
	public static function safe_call( McpClient $client, string $tool_name, array $args, float $timeout = 30.0 ): string {
		$result = self::safe_call_result( $client, $tool_name, $args, $timeout );
		return ! empty( $result['success'] ) ? (string) ( $result['text'] ?? '' ) : '';
	}

	/**
	 * Call an MCP tool with bounded, provider-agnostic failure diagnostics.
	 *
	 * @param McpClient $client    Connected MCP client.
	 * @param string    $tool_name Tool to call.
	 * @param array     $args      Tool arguments.
	 * @param float     $timeout   Timeout in seconds.
	 * @return array{success:bool,text?:string,error?:string,failure_class?:string,raw_error_excerpt?:string,window_truncated?:bool,is_error?:bool}
	 */
	public static function safe_call_result( McpClient $client, string $tool_name, array $args, float $timeout = 30.0 ): array {
		$requested = $timeout;
		$timeout   = Intelligence_Context_Request_Deadline::clamp( $timeout );
		// A request cut short by the caller's deadline did not get the window
		// it asked for, so its timeout says nothing about the provider.
		$truncated = $timeout < $requested;
		if ( $timeout <= 0.0 ) {
			return array(
				'success'          => false,
				'error'            => 'Context-server request time budget exhausted.',
				'failure_class'    => 'timeout_budget',
				'window_truncated' => true,
				'is_error'         => true,
			);
		}
		try {
			// @phpstan-ignore-next-line php-mcp-client exposes callTool() at runtime; scoped smoke doubles can shadow it in CI analysis.
			$response = $client->callTool( $tool_name, $args, $timeout );
			$text     = self::extract_text( $response );
			$is_error = ! empty( $response['isError'] );

			if ( $is_error ) {
				$error = '' !== trim( $text ) ? $text : 'MCP tool returned an error response.';
				return array(
					'success'           => false,
					'error'             => $error,
					'failure_class'     => self::classify_mcp_error( $error ),
					'raw_error_excerpt' => self::bounded_diagnostic_excerpt( $response ),
					'is_error'          => true,
				);
			}

			return array(
				'success'  => true,
				'text'     => $text,
				'is_error' => false,
			);
		} catch ( \Throwable $e ) {
			if ( self::is_stale_bridge_session_error( $e->getMessage() ) ) {
				// phpcs:ignore WordPress.Security.EscapeOutput.ExceptionNotEscaped -- Exception message is not rendered output.
				throw self::stale_bridge_session_exception( $e->getMessage(), $e );
			}

			return array(
				'success'           => false,
				'error'             => $e->getMessage(),
				'failure_class'     => self::classify_mcp_error( $e->getMessage(), 'transport_error' ),
				'raw_error_excerpt' => self::bounded_diagnostic_excerpt( get_class( $e ) . ': ' . $e->getMessage() ),
				'window_truncated'  => $truncated,
				'is_error'          => true,
			);
		}
	}

	/**
	 * Classify common MCP failure messages without provider-specific knowledge.
	 */
	private static function classify_mcp_error( string $error, string $fallback = 'provider_exception' ): string {
		$normalized = strtolower( $error );
		if ( str_contains( $normalized, 'access forbidden' ) || str_contains( $normalized, 'forbidden' ) || str_contains( $normalized, 'unauthorized' ) || str_contains( $normalized, 'permission denied' ) || str_contains( $normalized, 'authentication' ) ) {
			return 'auth_access';
		}
		if ( str_contains( $normalized, 'tool not found' ) || str_contains( $normalized, 'unknown tool' ) || str_contains( $normalized, 'no execute-tool tool configured' ) ) {
			return 'missing_tool';
		}
		if ( str_contains( $normalized, 'invalid params' ) || str_contains( $normalized, 'invalid arguments' ) || str_contains( $normalized, 'bad params' ) || str_contains( $normalized, 'missing required' ) ) {
			return 'bad_params';
		}
		if ( str_contains( $normalized, 'timeout' ) || str_contains( $normalized, 'timed out' ) || str_contains( $normalized, 'etimedout' ) || str_contains( $normalized, 'econnreset' ) || str_contains( $normalized, 'econnrefused' ) || str_contains( $normalized, 'socket hang up' ) || str_contains( $normalized, 'premature close' ) ) {
			return 'timeout_transport';
		}
		if ( str_contains( $normalized, 'empty response' ) || str_contains( $normalized, 'no data returned' ) || str_contains( $normalized, 'no tools returned' ) ) {
			return 'empty_response';
		}

		return $fallback;
	}

	/**
	 * Return a bounded, single-field diagnostic excerpt for logs/artifacts.
	 *
	 * @param mixed $value Raw diagnostic value.
	 */
	private static function bounded_diagnostic_excerpt( $value ): string {
		if ( is_array( $value ) || is_object( $value ) ) {
			// @phpstan-ignore-next-line WordPress supports the flags parameter; the local stub is incomplete.
			$value = wp_json_encode( $value, JSON_UNESCAPED_SLASHES );
		}

		$text = trim( (string) $value );
		return mb_strlen( $text ) > 2000 ? mb_substr( $text, 0, 1997 ) . '...' : $text;
	}
}
