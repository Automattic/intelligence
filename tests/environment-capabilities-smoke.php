<?php
/**
 * Proves host capability hooks are fail-closed and provider-neutral.
 *
 * @package Intelligence\Tests
 */

define( 'ABSPATH', __DIR__ );

$GLOBALS['intelligence_capabilities'] = array();
function apply_filters( string $hook, $value ) {
	return $GLOBALS['intelligence_capabilities'][ $hook ] ?? $value;
}

require_once __DIR__ . '/../inc/class-intelligence-environment.php';

assert( false === Intelligence_Environment::has_shell() );
assert( false === Intelligence_Environment::has_writable_content_directory() );

$GLOBALS['intelligence_capabilities']['intelligence_host_has_shell'] = true;
$GLOBALS['intelligence_capabilities']['intelligence_host_has_writable_content_directory'] = true;

assert( true === Intelligence_Environment::has_shell() );
assert( true === Intelligence_Environment::has_writable_content_directory() );

echo "PASS: provider-neutral host capability hooks\n";
