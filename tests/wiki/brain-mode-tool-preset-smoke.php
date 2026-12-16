<?php
/**
 * Smoke tests for the generic wiki-brain mode/tool preset.
 *
 * Run with: php tests/wiki/brain-mode-tool-preset-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

function __( $text, $_domain = 'default' ) { return $text; }
function sanitize_key( string $key ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $key ) ?? '' ); }
function add_action( string $hook, callable $callback, int $_priority = 10, int $_accepted_args = 1 ): void { $GLOBALS['intel_actions'][ $hook ][] = $callback; }
function add_filter( string $hook, callable $callback, int $priority = 10, int $_accepted_args = 1 ): void { $GLOBALS['intel_filters'][ $hook ][ $priority ][] = $callback; }
function apply_filters( string $hook, $value, ...$args ) {
	$filters = $GLOBALS['intel_filters'][ $hook ] ?? array();
	ksort( $filters );
	foreach ( $filters as $callbacks ) {
		foreach ( $callbacks as $callback ) {
			$value = $callback( $value, ...$args );
		}
	}
	return $value;
}

require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-brain-mode.php';

function intel_brain_mode_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

echo "=== brain-mode-tool-preset-smoke ===\n";

$GLOBALS['intel_actions'] = array();
$GLOBALS['intel_filters'] = array();

Intelligence_Wiki_Brain_Mode::register();

intel_brain_mode_assert( isset( $GLOBALS['intel_actions']['datamachine_agent_modes'] ), 'wiki-brain mode action registered' );
intel_brain_mode_assert( isset( $GLOBALS['intel_filters']['datamachine_agent_mode_intelligence'][5] ), 'generic mode prompt registered before implementation prompts' );
intel_brain_mode_assert( isset( $GLOBALS['intel_filters']['datamachine_tools'][100] ), 'tool mode filter registered' );

$tools = apply_filters(
	'datamachine_tools',
	array(
		'wiki_tree'              => array( 'modes' => array( 'chat' ) ),
		'wiki_read'              => array( 'modes' => array( 'pipeline', 'chat' ) ),
		'wiki_search'            => array( 'modes' => array( 'chat' ) ),
		'wiki_chronology'        => array( 'modes' => array( 'chat' ) ),
		'wiki_timeline'          => array( 'modes' => array( 'chat' ) ),
		'wiki_brain_retrieve'    => array( 'modes' => array( 'chat' ) ),
		'wiki_graph_search_entities' => array( 'modes' => array( 'chat' ) ),
		'wiki_create'            => array( 'modes' => array( 'chat' ) ),
		'wiki_observe'           => array( 'modes' => array( 'pipeline', 'chat' ) ),
	)
);

foreach ( array( 'wiki_tree', 'wiki_read', 'wiki_search', 'wiki_chronology', 'wiki_timeline', 'wiki_brain_retrieve', 'wiki_graph_search_entities' ) as $tool_name ) {
	intel_brain_mode_assert( in_array( Intelligence_Wiki_Brain_Mode::MODE, $tools[ $tool_name ]['modes'] ?? array(), true ), "{$tool_name} is available in wiki-brain mode" );
}

intel_brain_mode_assert( ! in_array( Intelligence_Wiki_Brain_Mode::MODE, $tools['wiki_create']['modes'] ?? array(), true ), 'write tools are not included in the read-only preset' );
intel_brain_mode_assert( ! in_array( Intelligence_Wiki_Brain_Mode::MODE, $tools['wiki_observe']['modes'] ?? array(), true ), 'wiki_observe is not included in the read-only preset' );
intel_brain_mode_assert( ! in_array( 'wiki_observe', Intelligence_Wiki_Brain_Mode::tool_names(), true ), 'default preset lists no observation writer' );

add_filter(
	'intelligence_wiki_brain_mode_tools',
	static function ( array $tool_names ): array {
		$tool_names[] = 'custom_private_lookup';
		return $tool_names;
	}
);

$extended_tools = apply_filters( 'datamachine_tools', array( 'custom_private_lookup' => array( 'modes' => array( 'chat' ) ) ) );
intel_brain_mode_assert( in_array( Intelligence_Wiki_Brain_Mode::MODE, $extended_tools['custom_private_lookup']['modes'] ?? array(), true ), 'private integrations can extend the core preset through a filter' );

$prompt = apply_filters( 'datamachine_agent_mode_intelligence', '', array() );
intel_brain_mode_assert( false !== strpos( $prompt, 'wiki-brain mode' ), 'generic wiki-brain prompt guidance is available' );
intel_brain_mode_assert( false !== strpos( $prompt, 'chronology/timeline' ), 'generic prompt covers chronology and timeline retrieval' );

echo "Generic wiki-brain mode/tool preset smoke passed.\n";
