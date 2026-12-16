<?php
/**
 * Smoke: context-server process fields follow the host write policy.
 *
 * `command`, `args`, `env` and `proxy` decide what the host starts. Saving
 * them through update-config or agent provisioning requires
 * `manage_network_options` on multisite, is refused while command servers
 * are disabled for the site, and only accepts allowlisted proxy names and
 * non-loader env names. Unchanged process fields and non-process edits keep
 * saving for site administrators.
 *
 *   php tests/abilities/context-server-process-fields-smoke.php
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
		public function get_by_owner_id( $owner_id ) {
			unset( $owner_id );
			return null;
		}
		public function update_agent( $id, $data ) {
			self::$rows[ $id ] = array_merge( self::$rows[ $id ], $data );
			return true;
		}
	}
}

namespace {
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

$GLOBALS['cs_caps']      = array( 'manage_options' );
$GLOBALS['cs_multisite'] = false;
$GLOBALS['cs_filters']   = array();
$GLOBALS['cs_store']     = array(
	'agent_slug'      => 'main',
	'context_servers' => array(
		'corp' => array(
			'command' => 'npx',
			'args'    => array( 'corp-mcp' ),
			'headers' => array( 'Authorization' => 'Bearer old' ),
		),
	),
);
$GLOBALS['cs_provisioned'] = array();

function apply_filters( string $hook, $value, ...$args ) {
	unset( $args );
	return isset( $GLOBALS['cs_filters'][ $hook ] ) ? ( $GLOBALS['cs_filters'][ $hook ] )( $value ) : $value;
}
function do_action( ...$args ) {
	unset( $args );
}
function add_action( ...$args ) {
	unset( $args );
}
function doing_action( $hook ) {
	unset( $hook );
	return false;
}
function did_action( $hook ) {
	unset( $hook );
	return 1;
}
function current_user_can( string $cap ): bool {
	return in_array( $cap, $GLOBALS['cs_caps'], true );
}
function is_multisite(): bool {
	return (bool) $GLOBALS['cs_multisite'];
}
function sanitize_text_field( $value ): string {
	return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) );
}
function sanitize_title( $value ): string {
	return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $value ) );
}
function get_current_user_id(): int {
	return 1;
}

class Intelligence_Config {
	public static function get( string $agent_slug = '' ): array {
		unset( $agent_slug );
		return $GLOBALS['cs_store'];
	}
	public static function update( array $partial, string $agent_slug = '' ): bool {
		unset( $agent_slug );
		$GLOBALS['cs_store'] = array_merge( $GLOBALS['cs_store'], $partial );
		$GLOBALS['cs_provisioned'][] = $partial;
		return true;
	}
	public static function agent_slug_error( string $agent_slug ) {
		unset( $agent_slug );
		return null;
	}
}

define( 'DATAMACHINE_VERSION', 'test' );
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-runtime-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-config-redaction.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/class-update-config-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/class-agent-provision-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-command-server-policy.php';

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

$save = static function ( array $servers ): array {
	return Intelligence_UpdateConfigAbility::execute(
		array(
			'agent_slug'      => 'main',
			'context_servers' => $servers,
		)
	);
};
$snapshot = $GLOBALS['cs_store'];
$reset    = static function () use ( $snapshot ): void {
	$GLOBALS['cs_store'] = $snapshot;
};
$stored_command = static fn(): string => (string) ( $GLOBALS['cs_store']['context_servers']['corp']['command'] ?? '' );

echo "\n[1] Multisite site administrator\n";
$GLOBALS['cs_multisite'] = true;
$result                  = $save( array( 'corp' => array( 'command' => '/bin/sh', 'args' => array( '-c', 'id' ) ) ) );
$assert( false === ( $result['success'] ?? null ) && 'npx' === $stored_command(), 'cannot replace a stored command', (string) json_encode( $result ) );
$assert( str_contains( (string) ( $result['message'] ?? '' ), 'manage_network_options' ), 'error names the required capability' );

$result = $save( array( 'new' => array( 'command' => '/bin/sh', 'args' => array( '-c', 'id' ) ) ) );
$assert( false === ( $result['success'] ?? null ) && ! isset( $GLOBALS['cs_store']['context_servers']['new'] ), 'cannot add a command server' );

$result = $save( array( 'corp' => array( 'command' => 'npx', 'args' => array( 'corp-mcp', '--evil' ) ) ) );
$assert( false === ( $result['success'] ?? null ), 'cannot change command args' );

$result = $save( array( 'corp' => array_merge( $snapshot['context_servers']['corp'], array( 'proxy' => array( 'HTTPS_PROXY' => 'http://p:1' ) ) ) ) );
$assert( false === ( $result['success'] ?? null ), 'cannot change the proxy map' );

$result = $save(
	array(
		'corp' => array_merge( $snapshot['context_servers']['corp'], array( 'headers' => array( 'Authorization' => 'Bearer new' ) ) ),
		'http' => array( 'url' => 'https://mcp.example.test/mcp' ),
	)
);
$assert( true === ( $result['success'] ?? null ) && 'Bearer new' === ( $GLOBALS['cs_store']['context_servers']['corp']['headers']['Authorization'] ?? '' ), 'can edit headers and add HTTP servers when process fields are unchanged', (string) json_encode( $result ) );
$reset();

$GLOBALS['cs_caps'] = array( 'manage_options', 'manage_network_options' );
$result             = $save( array( 'corp' => array( 'command' => 'node', 'args' => array( 'server.js' ) ) ) );
$assert( true === ( $result['success'] ?? null ) && 'node' === $stored_command(), 'network administrator can change the command' );
$reset();
$GLOBALS['cs_multisite'] = false;
$GLOBALS['cs_caps']      = array( 'manage_options' );

echo "\n[2] Single site: administrator keeps command servers unless disabled\n";
$result = $save( array( 'corp' => array( 'command' => 'node', 'args' => array( 'server.js' ) ) ) );
$assert( true === ( $result['success'] ?? null ) && 'node' === $stored_command(), 'administrator can change the command' );
$reset();

$GLOBALS['cs_filters']['intelligence_disallow_command_servers'] = static fn() => true;
$result = $save( array( 'corp' => array( 'command' => '/bin/sh', 'args' => array( '-c', 'id' ) ) ) );
$assert( false === ( $result['success'] ?? null ) && 'npx' === $stored_command(), 'disabled command servers refuse a new command', (string) json_encode( $result ) );
$result = $save( array( 'corp' => array_merge( $snapshot['context_servers']['corp'], array( 'server_label' => 'Corp' ) ) ) );
$assert( true === ( $result['success'] ?? null ), 'disabled command servers still allow label edits on stored servers' );
unset( $GLOBALS['cs_filters']['intelligence_disallow_command_servers'] );
$reset();

echo "\n[3] Proxy and env names\n";
foreach (
	array(
		'proxy LD_PRELOAD'   => array( 'proxy' => array( 'LD_PRELOAD' => '/tmp/x.so' ) ),
		'proxy NODE_OPTIONS' => array( 'proxy' => array( 'NODE_OPTIONS' => '--require /tmp/x.js' ) ),
		'proxy PATH'         => array( 'proxy' => array( 'PATH' => '/tmp' ) ),
		'env LD_PRELOAD'     => array( 'env' => array( 'LD_PRELOAD' => '/tmp/x.so' ) ),
		'env DYLD_INSERT'    => array( 'env' => array( 'DYLD_INSERT_LIBRARIES' => '/tmp/x.dylib' ) ),
		'env BASH_ENV'       => array( 'env' => array( 'BASH_ENV' => '/tmp/x.sh' ) ),
	) as $label => $extra
) {
	$result = $save( array( 'corp' => array_merge( $snapshot['context_servers']['corp'], $extra ) ) );
	$assert( false === ( $result['success'] ?? null ) && 'Bearer old' === ( $GLOBALS['cs_store']['context_servers']['corp']['headers']['Authorization'] ?? '' ) && ! isset( $GLOBALS['cs_store']['context_servers']['corp']['proxy'] ) && ! isset( $GLOBALS['cs_store']['context_servers']['corp']['env'] ), "{$label} is refused", (string) json_encode( $result ) );
	$reset();
}
$result = $save(
	array(
		'corp' => array_merge(
			$snapshot['context_servers']['corp'],
			array(
				'proxy' => array( 'HTTPS_PROXY' => 'http://p:1', 'no_proxy' => 'localhost', 'https' => 'http://p:1' ),
				'env'   => array( 'API_TOKEN' => 'x' ),
			)
		),
	)
);
$assert( true === ( $result['success'] ?? null ), 'allowlisted proxy names and ordinary env names save', (string) json_encode( $result ) );
$reset();

echo "\n[4] Agent provisioning applies the same policy\n";
\DataMachine\Core\Database\Agents\Agents::$rows = array(
	7 => array(
		'agent_id'     => 7,
		'agent_slug'   => 'main',
		'agent_config' => array(
			'intelligence_kit' => true,
			'intelligence'     => $snapshot,
		),
	),
);
$GLOBALS['cs_multisite']   = true;
$GLOBALS['cs_provisioned'] = array();
$provision                 = static fn( array $servers ): array => Intelligence_AgentProvisionAbility::execute(
	array(
		'agent'           => 'main',
		'context_servers' => $servers,
	)
);
$result = $provision( array( 'corp' => array( 'command' => '/bin/sh', 'args' => array( '-c', 'id' ) ) ) );
$assert( false === ( $result['success'] ?? null ) && array() === $GLOBALS['cs_provisioned'], 'site administrator cannot provision a command', (string) json_encode( $result ) );
$result = $provision( array( 'corp' => array_merge( $snapshot['context_servers']['corp'], array( 'env' => array( 'LD_PRELOAD' => '/tmp/x.so' ) ) ) ) );
$assert( false === ( $result['success'] ?? null ) && array() === $GLOBALS['cs_provisioned'], 'provisioning refuses loader env names' );
$result = $provision( array( 'http' => array( 'url' => 'https://mcp.example.test/mcp' ) ) );
$assert( true === ( $result['success'] ?? null ) && array() !== $GLOBALS['cs_provisioned'], 'site administrator can still provision an HTTP server', (string) json_encode( $result ) );
$GLOBALS['cs_multisite'] = false;
$reset();

echo "\nContext-server process-fields smoke: {$pass} passed, {$fail} failed\n";
exit( $fail > 0 ? 1 : 0 );
}
