<?php
/**
 * Smoke: deactivation stops this install's bridges; uninstall removes plugin data.
 *
 * Refs BET-178.
 *
 * - intelligence.php registers a deactivation hook.
 * - Deactivation stops bridge processes spawned from this plugin's bridge
 *   script, removes their state, and leaves other installs' bridges alone.
 * - Deactivation and uninstall clear Intelligence cron and recurring work.
 * - uninstall.php removes Intelligence options, transients, tables, and the
 *   Intelligence config on Data Machine agent records, and keeps wiki posts.
 *
 *   php tests/agent/uninstall-cleanup-smoke.php
 *
 * @package Intelligence\Tests
 */

// Host CLI smoke: spawns and inspects local helper processes.
// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

$root      = dirname( __DIR__, 2 );
$state_dir = sys_get_temp_dir() . '/intelligence-uninstall-smoke-' . getmypid();
@mkdir( $state_dir, 0700, true ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

$GLOBALS['intel_un_deleted_options'] = array();
$GLOBALS['intel_un_cleared_hooks']   = array();
$GLOBALS['intel_un_as_hooks']        = array();
$GLOBALS['intel_un_queries']         = array();

function apply_filters( $hook, $value ) {
	if ( 'intelligence_host_has_shell' === $hook ) {
		return true;
	}
	if ( 'intelligence_bridge_state_dir' === $hook ) {
		return $GLOBALS['state_dir'];
	}
	return $value;
}
function delete_option( $name ) {
	$GLOBALS['intel_un_deleted_options'][] = $name;
	return true;
}
function wp_clear_scheduled_hook( $hook ) {
	$GLOBALS['intel_un_cleared_hooks'][] = $hook;
	return 0;
}
function as_unschedule_all_actions( $hook, $args = array(), $group = '' ) {
	unset( $args, $group );
	$GLOBALS['intel_un_as_hooks'][] = $hook;
}
function is_multisite() {
	return false;
}
function esc_sql( $value ) {
	return $value;
}
function wp_json_encode( $value ) {
	return json_encode( $value );
}

/** Minimal wpdb double. */
class Intel_Uninstall_Wpdb {
	public string $prefix      = 'wp_';
	public string $base_prefix = 'wp_';
	public string $options     = 'wp_options';
	public array $option_names = array(
		'intelligence_config',
		'intelligence_search_result_sets_house',
		'_transient_intelligence_context_providers_house',
		'_transient_timeout_intelligence_context_providers_house',
		'blogname',
	);
	public array $agents       = array(
		array(
			'agent_id'     => 1,
			'agent_config' => '{"intelligence_kit":true,"intelligence":{"context_servers":{"corp":{"url":"https://mcp.example.test"}}},"other":1}',
		),
	);
	public array $updates      = array();

	public function esc_like( $text ) {
		return addcslashes( (string) $text, '_%\\' );
	}
	public function prepare( $query, ...$args ) {
		return array( $query, $args );
	}
	public function get_col( $prepared ) {
		$pattern = (string) $prepared[1][0];
		$regex   = '';
		for ( $i = 0, $len = strlen( $pattern ); $i < $len; $i++ ) {
			$char = $pattern[ $i ];
			if ( '\\' === $char && $i + 1 < $len ) {
				$regex .= preg_quote( $pattern[ ++$i ], '/' );
			} elseif ( '%' === $char ) {
				$regex .= '.*';
			} elseif ( '_' === $char ) {
				$regex .= '.';
			} else {
				$regex .= preg_quote( $char, '/' );
			}
		}
		return array_values( array_filter( $this->option_names, static fn( $name ) => 1 === preg_match( '/^' . $regex . '$/', $name ) ) );
	}
	public function get_var( $prepared ) {
		unset( $prepared );
		return 'wp_datamachine_agents';
	}
	public function get_results( $prepared, $output = null ) {
		unset( $prepared, $output );
		return $this->agents;
	}
	public function query( $sql ) {
		$GLOBALS['intel_un_queries'][] = $sql;
		return true;
	}
	public function update( $table, $data, $where ) {
		$this->updates[] = array( $table, $data, $where );
		return 1;
	}
}
$GLOBALS['wpdb'] = new Intel_Uninstall_Wpdb();

$failures = 0;
function intel_un_assert( bool $condition, string $message ): void {
	global $failures;
	echo ( $condition ? '  [PASS] ' : '  [FAIL] ' ) . $message . "\n";
	if ( ! $condition ) {
		++$failures;
	}
}

echo "=== uninstall-cleanup-smoke ===\n";

intel_un_assert( 1 === preg_match( '/register_deactivation_hook\(\s*__FILE__/', (string) file_get_contents( $root . '/intelligence.php' ) ), 'intelligence.php registers a deactivation hook' );
intel_un_assert( file_exists( $root . '/uninstall.php' ), 'uninstall.php exists' );

// ---------------------------------------------------------------------
// Deactivation: bridges.
// ---------------------------------------------------------------------

/** Start a long-running stand-in whose argv looks like a bridge process. */
function intel_un_spawn( string $script, string $server_key, string $token ) {
	$process = proc_open(
		array( PHP_BINARY, '-r', 'sleep(60);', '--', $script, '--server-key=' . $server_key, '--instance-token=' . $token ),
		array(
			0 => array( 'file', '/dev/null', 'r' ),
			1 => array( 'file', '/dev/null', 'w' ),
			2 => array( 'file', '/dev/null', 'w' ),
		),
		$pipes
	);
	$status = proc_get_status( $process );
	file_put_contents(
		$GLOBALS['state_dir'] . '/mcp-bridge-' . $server_key . '.json',
		json_encode(
			array(
				'pid'           => $status['pid'],
				'port'          => 1,
				'serverKey'     => $server_key,
				'instanceToken' => $token,
			)
		)
	);
	return $process;
}

function intel_un_alive( $process ): bool {
	return (bool) proc_get_status( $process )['running'];
}

$can_signal = function_exists( 'proc_open' ) && '1' === trim( (string) shell_exec( 'command -v pkill >/dev/null 2>&1 && echo 1 || echo 0' ) );

require_once $root . '/inc/class-intelligence-environment.php';
require_once $root . '/inc/class-intelligence-context-bridge-manager.php';

if ( ! file_exists( $root . '/inc/class-intelligence-uninstaller.php' ) ) {
	intel_un_assert( false, 'uninstaller class exists' );
	echo "FAILED: {$failures} check(s)\n";
	exit( 1 );
}
require_once $root . '/inc/class-intelligence-uninstaller.php';

if ( $can_signal ) {
	$own_token     = bin2hex( random_bytes( 16 ) );
	$foreign_token = bin2hex( random_bytes( 16 ) );
	$own           = intel_un_spawn( $root . '/bin/mcp-bridge.mjs', 'own-key', $own_token );
	$foreign       = intel_un_spawn( '/elsewhere/wp-content/plugins/intelligence/bin/mcp-bridge.mjs', 'foreign-key', $foreign_token );
	usleep( 300000 );

	Intelligence_Uninstaller::deactivate();

	intel_un_assert( ! intel_un_alive( $own ), 'deactivation stops this install\'s bridge process' );
	intel_un_assert( ! file_exists( $state_dir . '/mcp-bridge-own-key.json' ), 'deactivation removes this install\'s bridge state' );
	intel_un_assert( intel_un_alive( $foreign ), 'another install\'s bridge keeps running' );
	intel_un_assert( file_exists( $state_dir . '/mcp-bridge-foreign-key.json' ), 'another install\'s bridge state is kept' );

	proc_terminate( $foreign, 9 );
	proc_close( $own );
	proc_close( $foreign );
} else {
	echo "  [SKIP] bridge process checks (proc_open or pkill unavailable)\n";
	Intelligence_Uninstaller::deactivate();
}

intel_un_assert( in_array( 'intelligence_wiki_content_backfill_batch', $GLOBALS['intel_un_cleared_hooks'], true ) && in_array( 'intelligence_wiki_terms_migration', $GLOBALS['intel_un_cleared_hooks'], true ), 'deactivation clears Intelligence cron hooks' );
intel_un_assert( in_array( 'datamachine_recurring_wiki_brain_refill', $GLOBALS['intel_un_as_hooks'], true ), 'deactivation clears Intelligence recurring work' );

// ---------------------------------------------------------------------
// Uninstall.
// ---------------------------------------------------------------------

define( 'WP_UNINSTALL_PLUGIN', 'intelligence/intelligence.php' );
$GLOBALS['intel_un_deleted_options'] = array();
require $root . '/uninstall.php';

$deleted = $GLOBALS['intel_un_deleted_options'];
intel_un_assert( in_array( 'intelligence_config', $deleted, true ), 'uninstall deletes intelligence_config' );
intel_un_assert( in_array( 'intelligence_search_result_sets_house', $deleted, true ), 'uninstall deletes prefixed result-set options' );
intel_un_assert( in_array( '_transient_intelligence_context_providers_house', $deleted, true ) && in_array( '_transient_timeout_intelligence_context_providers_house', $deleted, true ), 'uninstall deletes Intelligence transients' );
intel_un_assert( ! in_array( 'blogname', $deleted, true ), 'uninstall leaves unrelated options' );

$dropped = implode( "\n", $GLOBALS['intel_un_queries'] );
foreach ( array( 'wp_intelligence_wiki_graph_entities', 'wp_intelligence_wiki_graph_relations', 'wp_intelligence_wiki_timeline_events', 'wp_intelligence_search_continuations' ) as $table ) {
	intel_un_assert( str_contains( $dropped, 'DROP TABLE IF EXISTS ' . $table ), "uninstall drops {$table}" );
}
intel_un_assert( ! preg_match( '/DELETE FROM\s+\S*posts/i', $dropped ), 'uninstall keeps wiki posts' );

$update = $GLOBALS['wpdb']->updates[0] ?? null;
$config = is_array( $update ) ? json_decode( (string) $update[1]['agent_config'], true ) : null;
intel_un_assert( is_array( $config ) && ! isset( $config['intelligence'] ) && 1 === ( $config['other'] ?? null ), 'uninstall removes Intelligence config from agent records and keeps the rest' );

array_map( 'unlink', glob( $state_dir . '/*' ) ?: array() );
@rmdir( $state_dir ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged

if ( $failures > 0 ) {
	echo "FAILED: {$failures} check(s)\n";
	exit( 1 );
}

echo "uninstall-cleanup-smoke: all checks passed\n";
