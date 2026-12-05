<?php
/**
 * Smoke tests for the core-owned wiki render-block boundary.
 *
 * Runs via:
 *
 *   php tests/wiki/presentation-boundary-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

$GLOBALS['intel_actions'] = array();

function add_action( string $hook, callable $callback ): void {
	$GLOBALS['intel_actions'][] = array( $hook, $callback );
}

function intel_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-template.php';

echo "Wiki render-block boundary smoke\n";

Intelligence_Wiki_Template::register();

intel_assert( 1 === count( $GLOBALS['intel_actions'] ), 'wiki render-block class registers one hook' );
intel_assert( 'init' === $GLOBALS['intel_actions'][0][0], 'wiki dynamic blocks register on init' );
intel_assert( array( 'Intelligence_Wiki_Template', 'register_blocks' ) === $GLOBALS['intel_actions'][0][1], 'registered hook is the dynamic block registry only' );
intel_assert( ! method_exists( 'Intelligence_Wiki_Template', 'register_block_templates' ), 'core does not register wiki archive/single block templates' );
intel_assert( ! method_exists( 'Intelligence_Wiki_Template', 'enqueue_styles' ), 'core does not enqueue wiki frontend assets' );
intel_assert( ! method_exists( 'Intelligence_Wiki_Template', 'get_tree_script' ), 'core does not ship wiki frontend script' );
intel_assert( ! method_exists( 'Intelligence_Wiki_Template', 'get_styles' ), 'core does not ship wiki frontend styles' );
intel_assert( ! file_exists( dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-navigation.php' ), 'core does not ship wiki navigation mutation class' );

echo "Wiki render-block boundary smoke passed.\n";
