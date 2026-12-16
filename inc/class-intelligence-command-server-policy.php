<?php
/**
 * Command context-server policy.
 *
 * One fail-closed gate for every path that starts a configured
 * context-server `command` (bridge, direct stdio fallback, launcher), the
 * environment names configuration may set for those processes, and the
 * capability required to store or change process-launch fields.
 *
 * @package Intelligence
 * @since   1.1.5
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Command_Server_Policy {

	/**
	 * Server fields that decide which process runs and with what environment.
	 */
	public const PROCESS_FIELDS = array( 'command', 'args', 'env', 'proxy', 'proxy_url' );

	/**
	 * Server fields honoured at runtime only when the agent config author is
	 * allowed to manage process fields: they start processes, route traffic or
	 * attach site-level Data Machine credentials.
	 */
	public const PRIVILEGED_RUNTIME_FIELDS = array( 'command', 'args', 'env', 'proxy', 'proxy_url', 'auth_provider' );

	/**
	 * Server fields that decide where a server's requests (and credentials) go.
	 */
	public const DESTINATION_FIELDS = array( 'transport', 'url', 'host', 'command', 'args', 'proxy', 'proxy_url' );

	/**
	 * Proxy map keys config may set. Only the `*_PROXY` names reach a child
	 * environment; `http`/`https` are URL aliases for the HTTP transport.
	 */
	private const PROXY_KEYS = array( 'HTTP_PROXY', 'HTTPS_PROXY', 'NO_PROXY', 'ALL_PROXY', 'HTTP', 'HTTPS' );

	/**
	 * Proxy keys exported as child-process environment variables.
	 */
	private const PROXY_ENV_KEYS = array( 'HTTP_PROXY', 'HTTPS_PROXY', 'NO_PROXY', 'ALL_PROXY' );

	/**
	 * Exact environment names that change how a loader, shell or interpreter starts.
	 */
	private const DENIED_ENV_NAMES = array(
		'PATH',
		'ENV',
		'BASH_ENV',
		'IFS',
		'CDPATH',
		'SHELL',
		'SHELLOPTS',
		'BASHOPTS',
		'PS4',
		'PROMPT_COMMAND',
		'ZDOTDIR',
		'HOME',
		'NODE_OPTIONS',
		'NODE_PATH',
		'PHPRC',
		'PHP_INI_SCAN_DIR',
		'RUBYOPT',
		'RUBYLIB',
		'PERLLIB',
		'JAVA_TOOL_OPTIONS',
		'_JAVA_OPTIONS',
		'JDK_JAVA_OPTIONS',
		'GCONV_PATH',
		'LOCPATH',
		'HOSTALIASES',
		'RESOLV_HOST_CONF',
		'GIT_SSH',
		'GIT_SSH_COMMAND',
		'GIT_EXEC_PATH',
		'GIT_CONFIG_GLOBAL',
		'OPENSSL_CONF',
	);

	/**
	 * Environment name prefixes that change how a loader or interpreter starts.
	 */
	private const DENIED_ENV_PREFIXES = array(
		'LD_',
		'DYLD_',
		'PYTHON',
		'PERL5',
		'NPM_CONFIG_',
		'MALLOC_',
		'GLIBC_',
		'BUN_',
		'DENO_',
		'GIT_CONFIG_',
	);

	/**
	 * Whether stdio command servers are disabled for this site.
	 *
	 * Honours the `INTELLIGENCE_DISALLOW_COMMAND_SERVERS` constant and
	 * `DISALLOW_FILE_MODS` (through `wp_is_file_mod_allowed()`); the filter
	 * can override either.
	 */
	public static function commands_disallowed(): bool {
		$disallowed = ( defined( 'INTELLIGENCE_DISALLOW_COMMAND_SERVERS' ) && INTELLIGENCE_DISALLOW_COMMAND_SERVERS )
			|| ( function_exists( 'wp_is_file_mod_allowed' ) && ! wp_is_file_mod_allowed( 'intelligence_command_servers' ) );

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters whether configured stdio command servers are disabled.
			 *
			 * Defaults to true when `INTELLIGENCE_DISALLOW_COMMAND_SERVERS` or
			 * `DISALLOW_FILE_MODS` is true.
			 *
			 * @since 1.1.5
			 *
			 * @param bool $disallowed Whether command servers are disabled.
			 */
			$disallowed = (bool) apply_filters( 'intelligence_disallow_command_servers', $disallowed );
		}

		return $disallowed;
	}

	/**
	 * Whether this host may start configured context-server commands.
	 *
	 * Every spawn path checks this gate and fails closed when it is false.
	 */
	public static function can_spawn_commands(): bool {
		if ( ! class_exists( 'Intelligence_Environment' ) ) {
			require_once __DIR__ . '/class-intelligence-environment.php';
		}

		return ! self::commands_disallowed() && Intelligence_Environment::has_shell();
	}

	/**
	 * Explain why a configured command was not started.
	 */
	public static function spawn_denied_message(): string {
		if ( self::commands_disallowed() ) {
			return 'Command context servers are disabled on this site (INTELLIGENCE_DISALLOW_COMMAND_SERVERS or DISALLOW_FILE_MODS). Use a streamable-http server instead.';
		}

		return 'Command context servers need host shell access, which is not enabled on this host (intelligence_host_has_shell). Use a streamable-http server instead.';
	}

	/**
	 * Whether a proxy map key is one config may set.
	 *
	 * @param mixed $key Proxy map key.
	 */
	public static function is_allowed_proxy_key( $key ): bool {
		return is_string( $key ) && in_array( strtoupper( $key ), self::PROXY_KEYS, true );
	}

	/**
	 * Whether an environment name is rejected for configured child processes.
	 *
	 * @param mixed $key Environment variable name.
	 */
	public static function is_denied_env_key( $key ): bool {
		if ( ! is_string( $key ) || ! preg_match( '/^[A-Za-z_][A-Za-z0-9_]*$/', $key ) ) {
			return true;
		}

		$upper = strtoupper( $key );
		if ( in_array( $upper, self::DENIED_ENV_NAMES, true ) ) {
			return true;
		}
		foreach ( self::DENIED_ENV_PREFIXES as $prefix ) {
			if ( str_starts_with( $upper, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Return the proxy variables config may export to a child environment.
	 *
	 * @param mixed $proxy Configured proxy map.
	 * @return array<string,string>
	 */
	public static function proxy_env( $proxy ): array {
		$env = array();
		foreach ( is_array( $proxy ) ? $proxy : array() as $key => $value ) {
			if ( is_string( $key ) && in_array( strtoupper( $key ), self::PROXY_ENV_KEYS, true ) && is_scalar( $value ) ) {
				$env[ $key ] = (string) $value;
			}
		}

		return $env;
	}

	/**
	 * Drop malformed and loader/interpreter environment names.
	 *
	 * @param array $env Candidate environment map.
	 * @return array<string,string>
	 */
	public static function child_env( array $env ): array {
		$allowed = array();
		foreach ( $env as $key => $value ) {
			if ( ! self::is_denied_env_key( $key ) && is_scalar( $value ) ) {
				$allowed[ (string) $key ] = (string) $value;
			}
		}

		return $allowed;
	}

	/**
	 * Whether the current principal may store or change process-launch fields.
	 *
	 * Multisite requires `manage_network_options` (super admin); single site
	 * keeps `manage_options`. WP-CLI already runs with host shell access.
	 */
	public static function can_manage_process_fields(): bool {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}
		if ( ! function_exists( 'current_user_can' ) ) {
			return false;
		}
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			return current_user_can( 'manage_network_options' );
		}

		return current_user_can( 'manage_options' );
	}

	/**
	 * Whether a user may author privileged context-server fields.
	 *
	 * Mirrors can_manage_process_fields() for a stored principal: multisite
	 * requires `manage_network_options`, single site `manage_options`.
	 *
	 * @param int $user_id User ID.
	 */
	public static function user_can_manage_process_fields( int $user_id ): bool {
		if ( $user_id <= 0 || ! function_exists( 'user_can' ) ) {
			return false;
		}
		if ( function_exists( 'is_multisite' ) && is_multisite() ) {
			return user_can( $user_id, 'manage_network_options' );
		}

		return user_can( $user_id, 'manage_options' );
	}

	/**
	 * Drop privileged fields from servers whose config author is not trusted.
	 *
	 * Applied where config is consumed, so config written outside
	 * Intelligence's validated save path (for example an agent created
	 * through another plugin) cannot start processes, set proxies or
	 * forward Data Machine auth-provider credentials. Each restricted server
	 * lists the dropped fields under `restricted_fields`.
	 *
	 * @param array $servers Context-server map.
	 * @return array
	 */
	public static function restrict_untrusted_servers( array $servers ): array {
		foreach ( $servers as $key => $server ) {
			if ( ! is_array( $server ) ) {
				unset( $servers[ $key ] );
				continue;
			}
			$dropped = array();
			foreach ( self::PRIVILEGED_RUNTIME_FIELDS as $field ) {
				if ( '' !== self::field_signature( $server, $field ) ) {
					$dropped[] = $field;
				}
				unset( $server[ $field ] );
			}
			if ( ! empty( $dropped ) ) {
				$server['restricted_fields'] = $dropped;
			}
			$servers[ $key ] = $server;
		}

		return $servers;
	}

	/**
	 * Explain why a restricted server cannot connect.
	 */
	public static function restricted_server_message(): string {
		return 'This agent\'s context server command, proxy and auth_provider settings are ignored because the agent owner cannot manage them (manage_options, or manage_network_options on multisite). Save the server through Intelligence settings as an administrator.';
	}

	/**
	 * Whether a server's destination differs from its stored version.
	 *
	 * Empty values match absent ones; an empty transport matches `stdio`.
	 *
	 * @param mixed $before Stored server.
	 * @param mixed $after  Candidate server.
	 */
	public static function destination_changed( $before, $after ): bool {
		$before = is_array( $before ) ? $before : array();
		$after  = is_array( $after ) ? $after : array();
		foreach ( self::DESTINATION_FIELDS as $field ) {
			if ( self::destination_signature( $before, $field ) !== self::destination_signature( $after, $field ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Comparison value for a destination field.
	 *
	 * @param array  $server Server config.
	 * @param string $field  Field name.
	 */
	private static function destination_signature( array $server, string $field ): string {
		if ( 'transport' === $field ) {
			$transport = is_scalar( $server['transport'] ?? null ) ? strtolower( trim( (string) $server['transport'] ) ) : '';
			return '' === $transport ? 'stdio' : $transport;
		}

		return self::field_signature( $server, $field );
	}

	/**
	 * Validate a context_servers write against the stored servers.
	 *
	 * @param mixed $existing Stored context_servers map.
	 * @param mixed $incoming Candidate context_servers map.
	 * @return string|null Error message, or null when the write is allowed.
	 */
	public static function context_servers_write_error( $existing, $incoming ): ?string {
		$existing = is_array( $existing ) ? $existing : array();
		$incoming = is_array( $incoming ) ? $incoming : array();

		foreach ( $incoming as $server ) {
			if ( ! is_array( $server ) ) {
				continue;
			}
			foreach ( is_array( $server['proxy'] ?? null ) ? $server['proxy'] : array() as $key => $value ) {
				unset( $value );
				if ( ! self::is_allowed_proxy_key( $key ) ) {
					return sprintf( 'Context server proxy key "%s" is not allowed. Use HTTP_PROXY, HTTPS_PROXY, NO_PROXY or ALL_PROXY.', is_string( $key ) ? $key : (string) $key );
				}
			}
			foreach ( is_array( $server['env'] ?? null ) ? $server['env'] : array() as $key => $value ) {
				unset( $value );
				if ( self::is_denied_env_key( $key ) ) {
					return sprintf( 'Context server env key "%s" is not allowed.', is_string( $key ) ? $key : (string) $key );
				}
			}
		}

		if ( ! self::can_manage_process_fields() ) {
			foreach ( $incoming as $key => $server ) {
				if ( ! is_array( $server ) || '' === self::field_signature( $server, 'auth_provider' ) ) {
					continue;
				}
				$before = is_array( $existing[ $key ] ?? null ) ? $existing[ $key ] : null;
				if ( null === $before
					|| self::field_signature( $before, 'auth_provider' ) !== self::field_signature( $server, 'auth_provider' )
					|| self::destination_changed( $before, $server )
				) {
					return 'Adding a context server auth_provider, or changing the destination of a server that uses one, requires network administrator access on multisite (manage_network_options).';
				}
			}
		}

		$changed = self::changed_process_servers( $existing, $incoming );
		if ( empty( $changed ) ) {
			return null;
		}

		if ( ! self::can_manage_process_fields() ) {
			return 'Changing context server command, args, env or proxy requires network administrator access on multisite (manage_network_options).';
		}

		foreach ( $changed as $key ) {
			if ( '' !== self::field_signature( $incoming[ $key ] ?? array(), 'command' ) && self::commands_disallowed() ) {
				return self::spawn_denied_message();
			}
		}

		return null;
	}

	/**
	 * Return incoming server keys whose process-launch fields differ from storage.
	 *
	 * @param array $existing Stored servers.
	 * @param array $incoming Candidate servers.
	 * @return string[]
	 */
	private static function changed_process_servers( array $existing, array $incoming ): array {
		$changed = array();
		foreach ( $incoming as $key => $server ) {
			$before = is_array( $existing[ $key ] ?? null ) ? $existing[ $key ] : array();
			$after  = is_array( $server ) ? $server : array();
			foreach ( self::PROCESS_FIELDS as $field ) {
				if ( self::field_signature( $before, $field ) !== self::field_signature( $after, $field ) ) {
					$changed[] = (string) $key;
					break;
				}
			}
		}

		return $changed;
	}

	/**
	 * Canonical comparison value for one server field; empty values match absent ones.
	 *
	 * @param array  $server Server config.
	 * @param string $field  Field name.
	 */
	private static function field_signature( array $server, string $field ): string {
		$value = $server[ $field ] ?? null;
		if ( null === $value || '' === $value || array() === $value ) {
			return '';
		}

		return (string) json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Comparison key only; also loaded before WordPress in standalone clients.
	}
}
