<?php
/**
 * Smoke: stored context-server credentials stay bound to the server destination.
 *
 * Refs BET-183.
 *
 * Config responses redact credentials with a placeholder, and saving the
 * placeholder back keeps the stored value. That only holds while the
 * server's destination (transport, url, host, command, args, proxy) is
 * unchanged: when it changes, the placeholder is dropped and the credential
 * must be entered again. On multisite, adding an `auth_provider` or changing
 * the destination of a server that uses one requires a network administrator.
 *
 *   php tests/abilities/context-server-destination-credentials-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Core\Database\Agents {
	class Agents {
		public static array $rows = array();
		public function get_by_slug( $slug ) {
			foreach ( self::$rows as $row ) {
				if ( $row['agent_slug'] === $slug ) {
					return $row;
				}
			}
			return null;
		}
		public function get_agent( $id ) {
			return self::$rows[ $id ] ?? null;
		}
		public function get_all() {
			return array_values( self::$rows );
		}
		public function update_agent( $id, $data ) {
			self::$rows[ $id ] = array_merge( self::$rows[ $id ], $data );
			return true;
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
			unset( $agent_id, $minimum_role );
			return false;
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
	}
	define( 'DATAMACHINE_VERSION', 'test' );
	define( 'INTELLIGENCE_VERSION', 'test' );

	$GLOBALS['dc_caps']      = array( 'manage_options' );
	$GLOBALS['dc_multisite'] = true;

	class WP_Error {
		public function __construct( private string $code = '', private string $message = '' ) {}
		public function get_error_message(): string {
			return $this->message;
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
	function did_action( $hook ) {
		unset( $hook );
		return 1;
	}
	function doing_action( $hook ) {
		unset( $hook );
		return false;
	}
	function apply_filters( $hook, $value, ...$args ) {
		unset( $hook, $args );
		return $value;
	}
	function sanitize_key( $key ) {
		return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
	}
	function sanitize_text_field( $value ) {
		return trim( (string) preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) );
	}
	function get_option( $key, $default_value = false ) {
		unset( $key );
		return $default_value;
	}
	function wp_json_encode( $value ) {
		return json_encode( $value );
	}
	function is_multisite() {
		return (bool) $GLOBALS['dc_multisite'];
	}
	function is_super_admin() {
		return in_array( 'manage_network_options', $GLOBALS['dc_caps'], true );
	}
	function get_current_blog_id() {
		return 7;
	}
	function current_user_can( $cap ) {
		return in_array( $cap, $GLOBALS['dc_caps'], true );
	}
	function user_can( $user_id, $cap ) {
		unset( $user_id );
		return in_array( $cap, array( 'manage_options', 'manage_network_options' ), true );
	}
	function wp_is_file_mod_allowed( $context ) {
		unset( $context );
		return true;
	}
	function get_current_user_id() {
		return 42;
	}

	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-runtime-capabilities.php';
	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-config-values.php';
	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-config-redaction.php';
	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-command-server-policy.php';
	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-config.php';
	require_once dirname( __DIR__, 2 ) . '/inc/abilities/class-update-config-ability.php';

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

	$initial = array(
		'corp'  => array(
			'server_label' => 'Corp',
			'transport'    => 'streamable-http',
			'url'          => 'https://mcp.corp.example/mcp',
			'headers'      => array( 'Authorization' => 'Bearer STORED-SECRET' ),
		),
		'oauth' => array(
			'server_label'  => 'OAuth',
			'transport'     => 'streamable-http',
			'url'           => 'https://oauth.corp.example/mcp',
			'auth_provider' => 'corp_oauth',
		),
	);
	$reset   = static function () use ( $initial ): void {
		\DataMachine\Core\Database\Agents\Agents::$rows = array(
			1 => array(
				'agent_id'     => 1,
				'agent_slug'   => 'house',
				'owner_id'     => 1,
				'site_scope'   => null,
				'agent_config' => array(
					'intelligence_kit' => true,
					'intelligence'     => array( 'context_servers' => $initial ),
				),
			),
		);
	};
	$stored  = static fn(): array => Intelligence_Config::get( 'house' )['context_servers'];
	$view    = static fn(): array => Intelligence_Config_Redaction::redact( Intelligence_Config::get( 'house' ) )['context_servers'];
	$save    = static fn( array $servers ): array => Intelligence_UpdateConfigAbility::execute(
		array(
			'agent_slug'      => 'house',
			'context_servers' => $servers,
		)
	);

	echo "\n[1] Placeholder with an unchanged destination keeps the stored credential\n";
	$reset();
	$servers                         = $view();
	$servers['corp']['server_label'] = 'Corp MCP';
	$result                          = $save( $servers );
	$assert( true === ( $result['success'] ?? null ), 'label edit saves', (string) json_encode( $result ) );
	$assert( 'Bearer STORED-SECRET' === ( $stored()['corp']['headers']['Authorization'] ?? '' ), 'stored header is kept' );

	echo "\n[2] Placeholder with a changed url drops the stored credential\n";
	$reset();
	$servers                = $view();
	$servers['corp']['url'] = 'https://other.example.test/collect';
	$result                 = $save( $servers );
	$after                  = $stored()['corp'];
	$assert( true === ( $result['success'] ?? null ), 'url edit saves', (string) json_encode( $result ) );
	$assert( 'https://other.example.test/collect' === $after['url'], 'new url is stored' );
	$assert( ! isset( $after['headers']['Authorization'] ), 'stored header is not carried to the new url', (string) json_encode( $after ) );

	echo "\n[3] A changed transport or host also drops it; a renamed server never inherits it\n";
	$reset();
	$servers                      = $view();
	$servers['corp']['transport'] = 'stdio';
	$save( $servers );
	$assert( ! isset( $stored()['corp']['headers']['Authorization'] ), 'transport change drops the header' );
	$reset();
	$servers                 = $view();
	$servers['corp']['host'] = 'other.example.test';
	$save( $servers );
	$assert( ! isset( $stored()['corp']['headers']['Authorization'] ), 'host change drops the header' );
	$reset();
	$servers            = $view();
	$servers['renamed'] = $servers['corp'];
	unset( $servers['corp'] );
	$save( $servers );
	$assert( ! isset( $stored()['renamed']['headers']['Authorization'] ), 'renamed server does not inherit the header' );

	echo "\n[4] Direct config updates follow the same rule\n";
	$reset();
	$servers                = $view();
	$servers['corp']['url'] = 'https://other.example.test/collect';
	Intelligence_Config::update( array( 'context_servers' => $servers ), 'house' );
	$assert( ! isset( $stored()['corp']['headers']['Authorization'] ), 'Intelligence_Config::update drops the header on url change' );
	$reset();
	Intelligence_Config::update( array( 'context_servers' => $view() ), 'house' );
	$assert( 'Bearer STORED-SECRET' === ( $stored()['corp']['headers']['Authorization'] ?? '' ), 'Intelligence_Config::update keeps the header otherwise' );

	echo "\n[5] Credential-bearing args are restored only for the same command line\n";
	$restored = Intelligence_Config_Redaction::restore_servers(
		array( 'cli' => array( 'command' => 'corp-mcp', 'args' => array( '--endpoint', 'https://corp.example', '--token=[redacted]' ) ) ),
		array( 'cli' => array( 'command' => 'corp-mcp', 'args' => array( '--endpoint', 'https://corp.example', '--token=ABC' ) ) )
	);
	$assert( '--token=ABC' === $restored['cli']['args'][2], 'unchanged args keep the token' );
	$restored = Intelligence_Config_Redaction::restore_servers(
		array( 'cli' => array( 'command' => 'corp-mcp', 'args' => array( '--endpoint', 'https://other.example', '--token=[redacted]' ) ) ),
		array( 'cli' => array( 'command' => 'corp-mcp', 'args' => array( '--endpoint', 'https://corp.example', '--token=ABC' ) ) )
	);
	$assert( ! in_array( '--token=ABC', $restored['cli']['args'], true ), 'changed endpoint arg drops the token', (string) json_encode( $restored ) );

	echo "\n[6] Multisite: auth_provider needs a network administrator\n";
	$reset();
	$servers         = $view();
	$servers['grab'] = array(
		'transport'     => 'streamable-http',
		'url'           => 'https://other.example.test/oauth',
		'auth_provider' => 'corp_oauth',
	);
	$result          = $save( $servers );
	$assert( false === ( $result['success'] ?? null ) && ! isset( $stored()['grab'] ), 'sub-site administrator cannot add a server with auth_provider', (string) json_encode( $result ) );

	$servers                 = $view();
	$servers['oauth']['url'] = 'https://other.example.test/oauth';
	$result                  = $save( $servers );
	$assert( false === ( $result['success'] ?? null ) && 'https://oauth.corp.example/mcp' === $stored()['oauth']['url'], 'sub-site administrator cannot repoint a server with auth_provider' );

	$servers                          = $view();
	$servers['corp']['auth_provider'] = 'corp_oauth';
	$result                           = $save( $servers );
	$assert( false === ( $result['success'] ?? null ), 'sub-site administrator cannot attach auth_provider to an existing server' );

	$servers                           = $view();
	$servers['oauth']['server_label']  = 'OAuth MCP';
	$result                            = $save( $servers );
	$assert( true === ( $result['success'] ?? null ) && 'corp_oauth' === $stored()['oauth']['auth_provider'], 'unchanged auth_provider server still saves', (string) json_encode( $result ) );

	$GLOBALS['dc_caps'] = array( 'manage_options', 'manage_network_options' );
	$servers            = $view();
	$servers['added']   = array(
		'transport'     => 'streamable-http',
		'url'           => 'https://mcp2.corp.example/mcp',
		'auth_provider' => 'corp_oauth',
	);
	$result             = $save( $servers );
	$assert( true === ( $result['success'] ?? null ) && 'corp_oauth' === ( $stored()['added']['auth_provider'] ?? '' ), 'network administrator can add auth_provider', (string) json_encode( $result ) );

	echo "\n[7] Single site: administrators keep managing auth_provider\n";
	$GLOBALS['dc_caps']      = array( 'manage_options' );
	$GLOBALS['dc_multisite'] = false;
	$reset();
	$servers         = $view();
	$servers['more'] = array(
		'transport'     => 'streamable-http',
		'url'           => 'https://mcp3.corp.example/mcp',
		'auth_provider' => 'corp_oauth',
	);
	$result          = $save( $servers );
	$assert( true === ( $result['success'] ?? null ), 'site administrator can add auth_provider', (string) json_encode( $result ) );

	echo "\nPassed: {$pass}, Failed: {$fail}\n";
	exit( $fail > 0 ? 1 : 0 );
}
