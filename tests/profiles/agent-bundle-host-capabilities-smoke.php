<?php
/**
 * Intelligence advertises its canonical retrieval abilities to Data Machine.
 *
 * Run with: php tests/profiles/agent-bundle-host-capabilities-smoke.php
 *
 * @package Intelligence\Tests
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

$GLOBALS['intelligence_bundle_filters'] = array();

function add_filter( string $hook, callable $callback ): void {
	$GLOBALS['intelligence_bundle_filters'][ $hook ][] = $callback;
}

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-agent-bundle-capabilities.php';

$callbacks = $GLOBALS['intelligence_bundle_filters']['datamachine_agent_bundle_host_capabilities'] ?? array();
if ( 1 !== count( $callbacks ) ) {
	throw new RuntimeException( 'Intelligence must register one bundle host-capability callback.' );
}

$capabilities = $callbacks[0]( array( 'datamachine', 'existing/capability' ) );
if (
	array(
		'datamachine',
		'existing/capability',
		'intelligence/search',
		'intelligence/read',
		'intelligence/chart',
	) !== $capabilities
) {
	throw new RuntimeException( 'Intelligence must preserve existing capabilities and append canonical search, read and chart names.' );
}

echo "Intelligence agent bundle host capabilities passed.\n";
