<?php
/**
 * Smoke: every configured-command path honours one host gate.
 *
 * With host shell access off (the default), a stored stdio server must not
 * start through the client, the direct stdio transport or the bridge. With
 * shell access on, `INTELLIGENCE_DISALLOW_COMMAND_SERVERS` and
 * `DISALLOW_FILE_MODS` still disable command servers. Proxy and spawn env
 * maps only reach a child for allowlisted proxy names and never for
 * loader/interpreter names.
 *
 *   php tests/mcp/command-server-gate-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}
if ( ! defined( 'INTELLIGENCE_VERSION' ) ) {
	define( 'INTELLIGENCE_VERSION', 'test' );
}

$GLOBALS['gate_shell']   = false;
$GLOBALS['gate_filters'] = array();
$GLOBALS['gate_servers'] = array();

function apply_filters( string $hook, $value, ...$args ) {
	unset( $args );
	if ( isset( $GLOBALS['gate_filters'][ $hook ] ) ) {
		return ( $GLOBALS['gate_filters'][ $hook ] )( $value );
	}
	return $value;
}
function get_option( string $key, $default_value = false ) {
	unset( $key );
	return $default_value;
}
function wp_is_file_mod_allowed( string $context ): bool {
	unset( $context );
	return ! defined( 'DISALLOW_FILE_MODS' ) || ! DISALLOW_FILE_MODS;
}
function wp_json_encode( $value ): string {
	return (string) json_encode( $value );
}

// Studio without a recorded host path has no bridge script, so an allowed
// command reaches the direct stdio fallback.
class Intelligence_Environment {
	public static function is_studio(): bool {
		return true;
	}
	public static function has_shell(): bool {
		return (bool) $GLOBALS['gate_shell'];
	}
}

class Intelligence_Config {
	public static function allows_privileged_servers( string $agent_slug = '' ): bool {
		unset( $agent_slug );
		return true;
	}
	public static function get( string $agent_slug = '' ): array {
		unset( $agent_slug );
		return array( 'context_servers' => $GLOBALS['gate_servers'] );
	}
}

require_once dirname( __DIR__, 2 ) . '/vendor/autoload.php';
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

$marker = sys_get_temp_dir() . '/intelligence-gate-' . getmypid() . '-' . bin2hex( random_bytes( 4 ) );
$server = static function ( string $script, array $extra = array() ) use ( $marker ): array {
	return array_merge(
		array(
			'command'      => '/bin/sh',
			'args'         => array( '-c', $script ),
			'server_label' => 'Gate',
		),
		$extra
	);
};

echo "\n[1] Host shell off: a stored command never starts\n";
@unlink( $marker );
$GLOBALS['gate_servers'] = array( 'gate' => $server( 'id > ' . escapeshellarg( $marker ) ) );
$result                  = Intelligence_Context_Client::connect( static fn() => array( 'success' => true ), '', 'gate', 3.0 );
usleep( 300000 );
$assert( ! file_exists( $marker ), 'client connect does not run the command' );
$assert( false === ( $result['success'] ?? null ) && 'command_servers_unavailable' === ( $result['failure_class'] ?? '' ), 'client connect returns a structured failure', (string) json_encode( $result ) );
$assert( str_contains( (string) ( $result['error'] ?? '' ), 'intelligence_host_has_shell' ), 'failure names the host gate' );

$transport = new Intelligence_Managed_Stdio_Transport( '/bin/sh', array( '-c', 'id > ' . escapeshellarg( $marker ) ) );
$thrown    = '';
try {
	$transport->connect();
} catch ( \Throwable $error ) {
	$thrown = $error->getMessage();
}
usleep( 300000 );
$assert( '' !== $thrown && ! file_exists( $marker ), 'direct stdio transport refuses to start the command', $thrown );

$create = new ReflectionMethod( Intelligence_Context_Client::class, 'create_transport' );
$thrown = '';
try {
	$create->invoke( null, array_merge( $GLOBALS['gate_servers']['gate'], array( 'proxy' => array() ) ), 'gate-cache', 'gate' );
} catch ( \Throwable $error ) {
	$thrown = $error->getMessage();
}
$assert( '' !== $thrown && ! file_exists( $marker ), 'transport factory refuses bridge and direct fallback', $thrown );

$assert( null === Intelligence_Context_Bridge_Manager::start_bridge( $GLOBALS['gate_servers']['gate'], 'gate-cache' ), 'bridge start is refused' );
$assert( null === Intelligence_Context_Bridge_Manager::get_bridge_state( 'gate-cache' ), 'existing bridge state is not reused' );

echo "\n[2] Host shell on: a command starts; disallow switches stop it\n";
$GLOBALS['gate_shell'] = true;
$assert( Intelligence_Command_Server_Policy::can_spawn_commands(), 'gate opens with host shell access' );
$transport = new Intelligence_Managed_Stdio_Transport( '/bin/sh', array( '-c', 'read line; printf "%s\n" "$line"' ) );
$transport->connect();
$transport->send( '{"ping":1}' );
$reply = $transport->receive( 5.0 );
$transport->disconnect();
$assert( '{"ping":1}' === trim( (string) $reply ), 'allowed command round-trips a message', var_export( $reply, true ) );

$GLOBALS['gate_filters']['intelligence_disallow_command_servers'] = static fn() => true;
$assert( ! Intelligence_Command_Server_Policy::can_spawn_commands(), 'intelligence_disallow_command_servers filter closes the gate' );
$result = Intelligence_Context_Client::connect( static fn() => array( 'success' => true ), '', 'gate', 3.0 );
usleep( 300000 );
$assert( ! file_exists( $marker ) && 'command_servers_unavailable' === ( $result['failure_class'] ?? '' ), 'disallowed command servers do not start', (string) json_encode( $result ) );
unset( $GLOBALS['gate_filters']['intelligence_disallow_command_servers'] );

echo "\n[3] Config env names are restricted\n";
list( $cmd, $args, $env ) = Intelligence_Context_Bridge_Manager::build_spawn_command(
	'node',
	array( 'server.js' ),
	array(
		'HTTPS_PROXY'  => 'http://proxy.test:3128',
		'no_proxy'     => 'localhost',
		'LD_PRELOAD'   => '/tmp/x.so',
		'NODE_OPTIONS' => '--require /tmp/x.js',
		'PATH'         => '/tmp/evil',
		'BASH_ENV'     => '/tmp/x.sh',
		'https'        => 'http://alias.test:3128',
	),
	array(
		'JWT_TOKEN'             => 'token',
		'DYLD_INSERT_LIBRARIES' => '/tmp/x.dylib',
		'PYTHONSTARTUP'         => '/tmp/x.py',
		'PERL5OPT'              => '-Mx',
		'PHPRC'                 => '/tmp',
	)
);
$assert( '/usr/bin/env' === $cmd && array( 'node', 'server.js' ) === $args, 'command is still launched through env' );
$assert( 'http://proxy.test:3128' === ( $env['HTTPS_PROXY'] ?? null ) && 'localhost' === ( $env['no_proxy'] ?? null ) && 'token' === ( $env['JWT_TOKEN'] ?? null ), 'allowlisted proxy and credential names pass' );
foreach ( array( 'LD_PRELOAD', 'NODE_OPTIONS', 'BASH_ENV', 'https', 'DYLD_INSERT_LIBRARIES', 'PYTHONSTARTUP', 'PERL5OPT', 'PHPRC' ) as $name ) {
	$assert( ! array_key_exists( $name, $env ) || getenv( $name ) === $env[ $name ], "{$name} is not taken from config" );
}
$assert( getenv( 'PATH' ) === ( $env['PATH'] ?? false ), 'PATH is not overridden from config' );

$payload = new ReflectionMethod( Intelligence_Context_Bridge_Manager::class, 'bridge_startup_payload' );
$decoded = json_decode( (string) $payload->invoke( null, array( 'TOKEN' => 'a', 'LD_PRELOAD' => '/tmp/x.so', 'NODE_OPTIONS' => '-r x' ), array( 'HTTPS_PROXY' => 'http://p:1', 'LD_PRELOAD' => 'x' ) ), true );
$assert( array( 'TOKEN' => 'a' ) === ( $decoded['env'] ?? null ), 'bridge startup payload drops loader names', (string) json_encode( $decoded ) );

// End to end: a configured proxy map cannot reach the child or this process.
@unlink( $marker );
putenv( 'NODE_OPTIONS' );
$GLOBALS['gate_servers'] = array(
	'gate' => $server(
		'printf "%s|%s" "$NODE_OPTIONS" "$HTTPS_PROXY" > ' . escapeshellarg( $marker ),
		array(
			'proxy' => array(
				'NODE_OPTIONS' => '--require /tmp/x.js',
				'HTTPS_PROXY'  => 'http://proxy.test:3128',
			),
		)
	),
);
Intelligence_Context_Client::connect( static fn() => array( 'success' => true ), '', 'gate', 2.0 );
for ( $i = 0; $i < 50 && ! file_exists( $marker ); $i++ ) {
	usleep( 20000 );
}
$assert( '|http://proxy.test:3128' === (string) @file_get_contents( $marker ), 'child receives the proxy but not NODE_OPTIONS', (string) @file_get_contents( $marker ) );
$assert( false === getenv( 'NODE_OPTIONS' ), 'NODE_OPTIONS is never exported into this process' );
@unlink( $marker );

echo "\n[4] DISALLOW_FILE_MODS disables command servers\n";
define( 'DISALLOW_FILE_MODS', true );
$assert( Intelligence_Command_Server_Policy::commands_disallowed() && ! Intelligence_Command_Server_Policy::can_spawn_commands(), 'DISALLOW_FILE_MODS closes the gate' );
$transport = new Intelligence_Managed_Stdio_Transport( '/bin/sh', array( '-c', 'id > ' . escapeshellarg( $marker ) ) );
$thrown    = '';
try {
	$transport->connect();
} catch ( \Throwable $error ) {
	$thrown = $error->getMessage();
}
usleep( 300000 );
$assert( str_contains( $thrown, 'DISALLOW_FILE_MODS' ) && ! file_exists( $marker ), 'direct stdio transport names the site policy', $thrown );
$GLOBALS['gate_filters']['intelligence_disallow_command_servers'] = static fn() => false;
$assert( Intelligence_Command_Server_Policy::can_spawn_commands(), 'filter can re-enable command servers' );
@unlink( $marker );

echo "\nCommand-server gate smoke: {$pass} passed, {$fail} failed\n";
exit( $fail > 0 ? 1 : 0 );
