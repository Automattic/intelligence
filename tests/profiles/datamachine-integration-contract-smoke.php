<?php
/**
 * Cross-repository contract coverage for Intelligence's Data Machine edges.
 *
 * Run with: php tests/profiles/datamachine-integration-contract-smoke.php
 *
 * @package Intelligence\Tests
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

$intelligence_root = dirname( __DIR__, 2 );
$data_machine_root = getenv( 'DATA_MACHINE_PATH' );

if ( ! is_string( $data_machine_root ) || '' === $data_machine_root ) {
	echo "[SKIP] DATA_MACHINE_PATH is not configured; integration contract skipped.\n";
	exit( 0 );
}

$data_machine_root = rtrim( $data_machine_root, DIRECTORY_SEPARATOR );
$projector          = $data_machine_root . '/inc/Engine/Bundle/AgentConfigArtifactProjector.php';

if ( ! is_file( $projector ) ) {
	fwrite( STDERR, "DATA_MACHINE_PATH must point to a valid Data Machine source root.\n" );
	exit( 1 );
}

$GLOBALS['intelligence_contract_filters'] = array();

function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['intelligence_contract_filters'][ $hook ][ $priority ][] = compact( 'callback', 'accepted_args' );
}

function apply_filters( string $hook, $value, ...$args ) {
	if ( empty( $GLOBALS['intelligence_contract_filters'][ $hook ] ) ) {
		return $value;
	}

	ksort( $GLOBALS['intelligence_contract_filters'][ $hook ], SORT_NUMERIC );
	foreach ( $GLOBALS['intelligence_contract_filters'][ $hook ] as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			$value = $entry['callback']( ...array_slice( array_merge( array( $value ), $args ), 0, $entry['accepted_args'] ) );
		}
	}

	return $value;
}

function intelligence_contract_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
	echo "  [PASS] {$message}\n";
}

require_once $intelligence_root . '/inc/class-intelligence-agent-config-projection-policy.php';
require_once $projector;

use DataMachine\Engine\Bundle\AgentConfigArtifactProjector;

echo "Intelligence Data Machine integration contract\n";

$policy_callbacks = $GLOBALS['intelligence_contract_filters']['datamachine_agent_config_artifact_projection_policies'][10] ?? array();
intelligence_contract_assert( 1 === count( $policy_callbacks ), 'Intelligence registers one agent config projection policy callback' );
$owned_policies = $policy_callbacks[0]['callback']( array() );
intelligence_contract_assert(
	array(
		'tracking' => 'exclude',
		'merge'    => 'preserve_local',
		'reason'   => 'preserve_plugin_owned_agent_config',
	) === $owned_policies['intelligence.context_servers'],
	'Intelligence owns the exact context-server projection policy'
);
intelligence_contract_assert( $owned_policies['intelligence.context_servers'] === $owned_policies['intelligence.auth_refs'], 'Intelligence owns the matching auth-ref projection policy' );

$config = array(
	'intelligence' => array(
		'context_servers' => array( 'work' => array( 'url' => 'https://local.example.test/mcp' ) ),
		'auth_refs'       => array( 'work' => 'runtime:work' ),
		'subscriptions'   => array( 'github' ),
	),
);

$tracked = AgentConfigArtifactProjector::tracked_payload( $config );
intelligence_contract_assert( ! isset( $tracked['intelligence']['context_servers'] ), 'bundle tracking excludes Intelligence context servers' );
intelligence_contract_assert( ! isset( $tracked['intelligence']['auth_refs'] ), 'bundle tracking excludes Intelligence auth refs' );
intelligence_contract_assert( array( 'github' ) === $tracked['intelligence']['subscriptions'], 'bundle tracking retains bundle-owned Intelligence config' );

$backup = AgentConfigArtifactProjector::backup_payload( $config );
intelligence_contract_assert( 'https://local.example.test/mcp' === $backup['intelligence']['context_servers']['work']['url'], 'restorable backup retains context servers' );
intelligence_contract_assert( 'runtime:work' === $backup['intelligence']['auth_refs']['work'], 'restorable backup retains auth refs' );

$incoming = array(
	'intelligence' => array(
		'context_servers' => array( 'work' => array( 'url' => 'https://bundle.example.test/mcp' ) ),
		'auth_refs'       => array( 'work' => 'bundle:work' ),
	),
);
$merged   = AgentConfigArtifactProjector::preserve_local_paths( $incoming, $config );
intelligence_contract_assert( 'https://local.example.test/mcp' === $merged['intelligence']['context_servers']['work']['url'], 'bundle merge preserves local context servers' );
intelligence_contract_assert( 'runtime:work' === $merged['intelligence']['auth_refs']['work'], 'bundle merge preserves local auth refs' );

$brain_cli        = file_get_contents( $intelligence_root . '/inc/cli/class-intelligence-wiki-brain-command.php' );
$brains           = file_get_contents( $intelligence_root . '/inc/wiki/class-intelligence-wiki-brains.php' );
$review_items     = file_get_contents( $intelligence_root . '/inc/wiki/class-intelligence-wiki-review-items.php' );

intelligence_contract_assert( str_contains( $brain_cli, "'datamachine flows run '" ) && ! str_contains( $brain_cli, "'datamachine flow run '" ), 'brain flow dispatch uses the canonical flows root' );
intelligence_contract_assert( str_contains( $brains, "'wp datamachine agents install '" ) && ! str_contains( $brains, "'wp datamachine agent install '" ), 'bundle installation guidance uses the canonical agents root' );
intelligence_contract_assert( str_contains( $review_items, "'agents/resolve-pending-action'" ) && ! str_contains( $review_items, "'datamachine/resolve-pending-action'" ), 'review decisions use the canonical pending-action ability' );

echo "All Intelligence Data Machine integration contracts passed.\n";
