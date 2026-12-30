<?php
/**
 * Data Machine agent bundle capability integration.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Advertise Intelligence's canonical retrieval abilities to bundle validators.
 *
 * This is a soft integration: the callback uses only the filter's array
 * contract and does not resolve Data Machine classes.
 *
 * @param array<int,string> $capabilities Existing host capabilities.
 * @return array<int,string>
 */
function intelligence_agent_bundle_host_capabilities( array $capabilities ): array {
	$capabilities[] = 'intelligence/search';
	$capabilities[] = 'intelligence/read';
	$capabilities[] = 'intelligence/chart';

	return $capabilities;
}

add_filter( 'datamachine_agent_bundle_host_capabilities', 'intelligence_agent_bundle_host_capabilities' );
