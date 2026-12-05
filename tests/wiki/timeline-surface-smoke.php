<?php
/**
 * Smoke checks for the wiki timeline event surface wiring.
 *
 * Runs via:
 *
 *   php tests/wiki/timeline-surface-smoke.php
 *
 * @package Intelligence\Tests
 */

$root = dirname( __DIR__, 2 );

function intel_timeline_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}

	fwrite( STDOUT, "ok: {$message}\n" );
}

$ability_register = file_get_contents( $root . '/inc/abilities/wiki/register.php' );
$rest_controller  = file_get_contents( $root . '/inc/api/class-intelligence-rest-wiki-controller.php' );
$cli_commands     = file_get_contents( $root . '/inc/cli/class-intelligence-wiki-cli-extended-commands.php' );
$store            = file_get_contents( $root . '/inc/wiki/class-intelligence-wiki-timeline-store.php' );
$ability          = file_get_contents( $root . '/inc/abilities/wiki/class-wiki-timeline-ability.php' );

intel_timeline_assert( false !== $ability_register && str_contains( $ability_register, 'class-wiki-timeline-ability.php' ), 'timeline ability is loaded' );
intel_timeline_assert( false !== $ability_register && str_contains( $ability_register, 'Intelligence_Wiki_Timeline_Ability::register_tool' ), 'timeline tool is registered' );
intel_timeline_assert( false !== $rest_controller && str_contains( $rest_controller, '/wiki/timeline' ), 'timeline REST route is registered' );
intel_timeline_assert( false !== $rest_controller && str_contains( $rest_controller, 'get_timeline' ), 'timeline REST callback exists' );
intel_timeline_assert( false !== $cli_commands && str_contains( $cli_commands, 'public function timeline' ), 'timeline CLI command exists' );
intel_timeline_assert( false !== $store && str_contains( $store, 'intelligence_wiki_timeline_events' ), 'timeline custom table is defined' );
intel_timeline_assert( false !== $store && str_contains( $store, 'materialize_from_wiki' ), 'timeline materializer exists' );
intel_timeline_assert( false !== $ability && str_contains( $ability, "public const TOOL_NAME = 'wiki_timeline'" ), 'timeline ability exposes wiki_timeline tool' );

fwrite( STDOUT, "Timeline surface smoke checks passed.\n" );
