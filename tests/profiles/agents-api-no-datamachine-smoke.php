<?php
/**
 * Agents API seam profile without Data Machine.
 *
 * Run with: php tests/profiles/agents-api-no-datamachine-smoke.php
 *
 * @package Intelligence\Tests
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ ); }
define( 'AGENTS_API_LOADED', true );
$GLOBALS['intelligence_agents_api_filters'] = array();

function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['intelligence_agents_api_filters'][ $hook ][ $priority ][] = array( $callback, $accepted_args );
}
function has_filter( string $hook ) { return isset( $GLOBALS['intelligence_agents_api_filters'][ $hook ] ) ? 10 : false; }
function agents_profile_assert( bool $condition, string $message ): void { if ( ! $condition ) { throw new RuntimeException( $message ); } }

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-runtime-capabilities.php';

agents_profile_assert( true === Intelligence_Runtime_Capabilities::all()['agents_api'], 'Agents API capability is reported.' );
agents_profile_assert( false === Intelligence_Runtime_Capabilities::has_data_machine(), 'Data Machine remains unavailable.' );

echo "Agents API seam profile passed.\n";
