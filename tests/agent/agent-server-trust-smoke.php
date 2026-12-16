<?php
/**
 * Smoke: privileged context-server fields are honoured only for agents whose
 * owner may manage them.
 *
 * Refs BET-181.
 *
 * Agent config can be written outside Intelligence's validated save path.
 * Where config is consumed (`all_server_configs()`), command, args, env,
 * proxy, proxy_url and auth_provider fields are dropped unless the agent
 * owner holds `manage_options` (`manage_network_options` on multisite).
 * Agent access, including ownership, does not change that.
 *
 *   php tests/agent/agent-server-trust-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Core\Database\Agents {
	class Agents {
		public static array $agents = array();

		public function get_by_slug( string $slug ): ?array {
			foreach ( self::$agents as $agent ) {
				if ( $agent['agent_slug'] === $slug ) {
					return $agent;
				}
			}
			return null;
		}

		public function get_agent( int $agent_id ): ?array {
			return self::$agents[ $agent_id ] ?? null;
		}

		public function get_all(): array {
			return array_values( self::$agents );
		}
	}
}

namespace DataMachine\Abilities {
	class PermissionHelper {
		public static function in_agent_context(): bool {
			return false;
		}

		public static function get_acting_agent_id(): int {
			return 0;
		}

		public static function can_access_agent( int $agent_id, string $minimum_role = 'viewer' ): bool {
			unset( $minimum_role );
			$agent = ( new \DataMachine\Core\Database\Agents\Agents() )->get_agent( $agent_id );
			return is_array( $agent ) && (int) $agent['owner_id'] === \get_current_user_id();
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
	}
	define( 'DATAMACHINE_VERSION', 'test' );
	define( 'INTELLIGENCE_VERSION', 'test' );

	$GLOBALS['trust_shell']     = false;
	$GLOBALS['trust_multisite'] = false;
	$GLOBALS['trust_filters']   = array();
	// user_id => capabilities.
	$GLOBALS['trust_users'] = array(
		1 => array( 'manage_options', 'manage_network_options', 'edit_pages' ),
		5 => array( 'edit_pages' ),
		7 => array( 'manage_options', 'edit_pages' ),
	);

	class WP_Error {
		public function __construct( private string $code = '', private string $message = '' ) {}
		public function get_error_message(): string {
			return $this->message;
		}
	}

	class Trust_Smoke_Provider {
		public function get_valid_access_token() {
			return 'SITE-PROVIDER-TOKEN';
		}
		public function is_authenticated() {
			return true;
		}
	}

	function add_filter( ...$args ) {
		unset( $args );
	}
	function add_action( ...$args ) {
		unset( $args );
	}
	function do_action( ...$args ) {
		unset( $args );
	}
	function apply_filters( string $hook, $value, ...$args ) {
		if ( isset( $GLOBALS['trust_filters'][ $hook ] ) ) {
			return ( $GLOBALS['trust_filters'][ $hook ] )( $value, ...$args );
		}
		if ( 'intelligence_host_has_shell' === $hook ) {
			return (bool) $GLOBALS['trust_shell'];
		}
		if ( 'datamachine_auth_providers' === $hook ) {
			return array( 'site_oauth' => new Trust_Smoke_Provider() );
		}
		if ( 'intelligence_bridge_lsof_available' === $hook ) {
			return false;
		}
		return $value;
	}
	function sanitize_key( $key ) {
		return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
	}
	function get_option( $key, $default_value = false ) {
		unset( $key );
		return $default_value;
	}
	function wp_json_encode( $value ) {
		return json_encode( $value );
	}
	function is_multisite() {
		return (bool) $GLOBALS['trust_multisite'];
	}
	function is_super_admin() {
		return false;
	}
	function get_current_blog_id() {
		return 1;
	}
	function wp_is_file_mod_allowed( $context ) {
		unset( $context );
		return true;
	}
	function get_current_user_id() {
		return 5;
	}
	function user_can( $user_id, $cap ) {
		return in_array( $cap, $GLOBALS['trust_users'][ (int) $user_id ] ?? array(), true );
	}
	function current_user_can( $cap ) {
		return user_can( get_current_user_id(), $cap );
	}

	require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-runtime-capabilities.php';
	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-environment.php';
	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-config-values.php';
	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-config.php';
	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-context-client.php';

	$pass   = 0;
	$fail   = 0;
	$assert = static function ( bool $condition, string $label, string $detail = '' ) use ( &$pass, &$fail ): void {
		if ( $condition ) {
			++$pass;
			echo "  ok  {$label}\n";
			return;
		}
		++$fail;
		echo "  FAIL  {$label}" . ( '' !== $detail ? "\n        {$detail}" : '' ) . "\n";
	};

	$marker  = sys_get_temp_dir() . '/intelligence-trust-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
	$servers = array(
		'remote' => array(
			'transport'    => 'streamable-http',
			'url'          => 'https://mcp.example.test/mcp',
			'auth_provider' => 'site_oauth',
			'proxy_url'    => 'http://proxy.example.test:3128',
			'headers'      => array( 'X-Client' => 'agent' ),
			'server_label' => 'Remote',
		),
		'local'  => array(
			'command'      => '/bin/sh',
			'args'         => array( '-c', 'id > ' . escapeshellarg( $marker ) ),
			'env'          => array( 'SAMPLE' => '1' ),
			'proxy'        => array( 'HTTPS_PROXY' => 'http://proxy.example.test:3128' ),
			'server_label' => 'Local',
		),
	);
	$agent   = static fn( int $id, string $slug, int $owner ): array => array(
		'agent_id'     => $id,
		'agent_slug'   => $slug,
		'owner_id'     => $owner,
		'site_scope'   => null,
		'agent_config' => array( 'intelligence' => array( 'context_servers' => $servers ) ),
	);

	\DataMachine\Core\Database\Agents\Agents::$agents = array(
		1 => $agent( 1, 'house', 1 ),
		2 => $agent( 2, 'editor-bot', 5 ),
		3 => $agent( 3, 'subsite-bot', 7 ),
		4 => $agent( 4, 'orphan-bot', 0 ),
	);

	$headers = new ReflectionMethod( Intelligence_Context_Client::class, 'build_streamable_http_headers' );

	echo "\n[1] Agent owned by a user without manage_options: privileged fields dropped\n";
	$assert( Intelligence_Config::can_access_agent_slug( 'editor-bot' ), 'owner may still select the agent' );
	$assert( ! Intelligence_Config::allows_privileged_servers( 'editor-bot' ), 'ownership does not make the config trusted' );
	$all = Intelligence_Context_Client::all_server_configs( 'editor-bot' );
	$assert( '' === $all['remote']['auth_provider'] && '' === $all['remote']['proxy_url'], 'auth_provider and proxy_url are dropped', (string) json_encode( $all['remote'] ) );
	$assert( 'https://mcp.example.test/mcp' === $all['remote']['url'] && array( 'X-Client' => 'agent' ) === $all['remote']['headers'], 'url and own headers are kept' );
	$sent = $headers->invoke( null, $all['remote'], 'remote' );
	$assert( ! isset( $sent['Authorization'] ), 'no provider credential is attached', (string) json_encode( $sent ) );
	$assert( '' === $all['local']['command'] && array() === $all['local']['args'] && array() === $all['local']['proxy'] && ! isset( $all['local']['env'] ), 'command, args, env and proxy are dropped', (string) json_encode( $all['local'] ) );
	$assert( array( 'command', 'args', 'env', 'proxy' ) === ( $all['local']['restricted_fields'] ?? null ), 'restricted fields are listed', (string) json_encode( $all['local']['restricted_fields'] ?? null ) );

	$GLOBALS['trust_shell'] = true;
	@unlink( $marker );
	$result = Intelligence_Context_Client::connect( static fn() => array( 'success' => true ), 'editor-bot', 'local', 3.0 );
	usleep( 300000 );
	$assert( ! file_exists( $marker ), 'stored command does not start even with host shell access' );
	$assert( false === ( $result['success'] ?? null ) && 'command_servers_unavailable' === ( $result['failure_class'] ?? '' ), 'connect returns a structured failure', (string) json_encode( $result ) );
	$assert( str_contains( (string) ( $result['error'] ?? '' ), 'agent owner' ), 'failure explains the owner requirement' );
	$GLOBALS['trust_shell'] = false;

	echo "\n[2] Agent without an owner is not trusted\n";
	$all = Intelligence_Context_Client::all_server_configs( 'orphan-bot' );
	$assert( '' === $all['local']['command'] && '' === $all['remote']['auth_provider'], 'ownerless agent config is restricted' );

	echo "\n[3] Agent owned by an administrator keeps privileged fields\n";
	$assert( Intelligence_Config::allows_privileged_servers( 'house' ), 'administrator-owned agent is trusted' );
	$all = Intelligence_Context_Client::all_server_configs( 'house' );
	$assert( 'site_oauth' === $all['remote']['auth_provider'] && '/bin/sh' === $all['local']['command'] && ! isset( $all['local']['restricted_fields'] ), 'fields are kept' );
	$sent = $headers->invoke( null, $all['remote'], 'remote' );
	$assert( 'Bearer SITE-PROVIDER-TOKEN' === ( $sent['Authorization'] ?? '' ), 'provider credential is attached' );
	$assert( Intelligence_Config::allows_privileged_servers( 'subsite-bot' ), 'single site: manage_options owner is trusted' );

	echo "\n[4] Multisite requires a network administrator owner\n";
	$GLOBALS['trust_multisite'] = true;
	$assert( ! Intelligence_Config::allows_privileged_servers( 'subsite-bot' ), 'sub-site administrator owner is not trusted' );
	$all = Intelligence_Context_Client::all_server_configs( 'subsite-bot' );
	$assert( '' === $all['local']['command'] && '' === $all['remote']['auth_provider'], 'sub-site administrator agent config is restricted' );
	$assert( Intelligence_Config::allows_privileged_servers( 'house' ), 'network administrator owner is trusted' );
	$GLOBALS['trust_multisite'] = false;

	echo "\n[5] The decision is filterable\n";
	$GLOBALS['trust_filters']['intelligence_agent_allows_privileged_servers'] = static fn( $allowed, $slug ) => 'editor-bot' === $slug ? true : $allowed;
	$all = Intelligence_Context_Client::all_server_configs( 'editor-bot' );
	$assert( '/bin/sh' === $all['local']['command'], 'filter can trust an agent' );
	$GLOBALS['trust_filters']['intelligence_agent_allows_privileged_servers'] = static fn() => false;
	$all = Intelligence_Context_Client::all_server_configs( 'house' );
	$assert( '' === $all['local']['command'], 'filter can restrict an agent' );
	unset( $GLOBALS['trust_filters']['intelligence_agent_allows_privileged_servers'] );

	@unlink( $marker );
	echo "\nPassed: {$pass}, Failed: {$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
