<?php
/**
 * Deterministic contract tests for the bounded provider health primitive.
 *
 * Run: php tests/search/health-aware-routing-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

$GLOBALS['intelligence_health_options'] = array();
$GLOBALS['intelligence_health_now']     = 1000;
$GLOBALS['intelligence_health_config']  = array(
	'remote' => array(
		'transport'      => 'stdio',
		'auth_provider'  => 'generic-auth',
		'config_version' => 1,
	),
);

function get_option( string $key, $default = false ) {
	return $GLOBALS['intelligence_health_options'][ $key ] ?? $default;
}

function update_option( string $key, $value, bool $autoload = false ): bool {
	unset( $autoload );
	$GLOBALS['intelligence_health_options'][ $key ] = $value;
	return true;
}

function apply_filters( string $hook, $value, ...$args ) {
	unset( $args );
	return 'intelligence_provider_health_now' === $hook ? $GLOBALS['intelligence_health_now'] : $value;
}

class Intelligence_Context_Client {
	public static function all_server_configs( string $agent_slug = '' ): array {
		unset( $agent_slug );
		return $GLOBALS['intelligence_health_config'];
	}

	public static function auth_token_fingerprint( array $config ): string {
		return 'auth-' . (string) ( $config['config_version'] ?? 0 );
	}
}

require_once __DIR__ . '/../../inc/search/class-intelligence-provider-health.php';

$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		echo "[FAIL] {$message}\n";
		exit( 1 );
	}
	echo "[PASS] {$message}\n";
};

$states = array(
	'missing-credentials' => array(
		'authentication_ready' => false,
		'reason'               => 'provider_configuration_missing',
		'failure_class'        => 'configuration',
	),
	'zero-tools'          => array(
		'search_capable' => false,
		'reason'         => 'no_search_tool',
		'failure_class'  => 'missing_tool',
	),
	'authorization'       => array(
		'authentication_ready' => false,
		'reason'               => 'provider_authentication_required',
		'failure_class'        => 'auth_access',
	),
	'closed-transport'     => array(
		'transport_ready' => false,
		'reason'          => 'provider_transport_unavailable',
		'failure_class'   => 'transport_error',
	),
);

foreach ( $states as $provider => $state ) {
	Intelligence_Provider_Health::record( 'remote', $provider, $state, 'test' );
	$route = Intelligence_Provider_Health::route( 'remote', $provider, 'test' );
	$assert( false === $route['dispatch'], "{$provider} explicit state prevents ordinary dispatch" );
	$assert( $state['reason'] === $route['reason'], "{$provider} retains typed routing evidence" );
}

Intelligence_Provider_Health::record(
	'remote',
	'ready',
	array(
		'search_capable'       => true,
		'authentication_ready' => true,
		'transport_ready'      => true,
		'reason'               => 'provider_ready',
	),
	'test'
);
$assert( true === Intelligence_Provider_Health::route( 'remote', 'ready', 'test' )['dispatch'], 'ready provider dispatches normally' );

$exhaustive = Intelligence_Provider_Health::route( 'remote', 'authorization', 'test', true );
$assert( true === $exhaustive['dispatch'] && 'exhaustive_probe' === $exhaustive['decision'], 'exhaustive mode explicitly bypasses a fresh cooldown' );

$GLOBALS['intelligence_health_now'] = 1061;
$expired = Intelligence_Provider_Health::route( 'remote', 'closed-transport', 'test' );
$assert( true === $expired['dispatch'] && 'probe' === $expired['decision'], 'expired transport cooldown is retried automatically' );

$GLOBALS['intelligence_health_now'] = 1100;
Intelligence_Provider_Health::record( 'remote', 'configuration-change', $states['authorization'], 'test' );
$GLOBALS['intelligence_health_config']['remote']['config_version'] = 2;
$invalidated = Intelligence_Provider_Health::route( 'remote', 'configuration-change', 'test' );
$assert( true === $invalidated['dispatch'] && 'probe' === $invalidated['decision'], 'source/auth configuration fingerprint changes invalidate health' );

for ( $i = 0; $i < 110; ++$i ) {
	$GLOBALS['intelligence_health_now'] = 1200 + $i;
	Intelligence_Provider_Health::record( 'remote', 'bounded-' . $i, $states['zero-tools'], 'test' );
}
$stored = $GLOBALS['intelligence_health_options']['intelligence_provider_health_v1'] ?? array();
$assert( 100 === count( $stored ), 'persistent health snapshot is hard-bounded to 100 entries' );

echo "All health-aware routing contract tests passed.\n";
