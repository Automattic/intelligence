<?php
/**
 * Intelligence-owned Data Machine agent config projection policy.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Keep runtime Intelligence connections out of bundle drift while retaining
 * them in restorable backups and preserving local values during merges.
 *
 * @param array<string,array<string,mixed>> $policies Existing policies.
 * @return array<string,array<string,mixed>>
 */
function intelligence_agent_config_artifact_projection_policies( array $policies ): array {
	$policy = array(
		'tracking' => 'exclude',
		'merge'    => 'preserve_local',
		'reason'   => 'preserve_plugin_owned_agent_config',
	);

	$policies['intelligence.context_servers'] = $policy;
	$policies['intelligence.auth_refs']       = $policy;

	return $policies;
}

add_filter( 'datamachine_agent_config_artifact_projection_policies', 'intelligence_agent_config_artifact_projection_policies' );
