<?php
/**
 * Execute a search command emitted by generated AGENTS.md guidance.
 *
 * @package Intelligence\Tests
 */

if ( ! function_exists( 'proc_open' ) ) {
	fwrite( STDERR, "AGENTS.md command execution smoke requires proc_open.\n" );
	exit( 1 );
}

$root         = dirname( __DIR__, 2 );
$runtime_root = sys_get_temp_dir() . '/intelligence-agents-command-' . uniqid();
$wrapper      = $runtime_root . '/wp';
mkdir( $runtime_root . '/wp-content', 0777, true );

define( 'ABSPATH', $runtime_root . '/' );
define( 'INTELLIGENCE_PLUGIN_DIR', $root . '/' );

$GLOBALS['intelligence_agents_command_filters'] = array();

function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['intelligence_agents_command_filters'][ $hook ][] = $callback;
}

function apply_filters( string $hook, $value, ...$args ) {
	foreach ( $GLOBALS['intelligence_agents_command_filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}

	return $value;
}

function is_multisite(): bool {
	return false;
}

function is_main_site(): bool {
	return true;
}

function datamachine_agents_md_enabled(): bool {
	return true;
}

if ( ! class_exists( '\DataMachine\Engine\AI\SectionRegistry' ) ) {
	eval(
		'namespace DataMachine\Engine\AI; class SectionRegistry {'
		. ' public static $section;'
		. ' public static function register( $file, $name, $priority, $callback, $meta ) {'
		. ' self::$section = compact("file", "name", "priority", "callback", "meta");'
		. ' }'
		. ' }'
	);
}

require_once $root . '/inc/class-intelligence-environment.php';
require_once $root . '/inc/sections/environment.php';
require_once $root . '/inc/sections/register.php';

$rendered = (string) call_user_func( \DataMachine\Engine\AI\SectionRegistry::$section['callback'], array() );
if ( ! preg_match( '/`([^`]+ search <query>)`/', $rendered, $matches ) ) {
	fwrite( STDERR, "Generated AGENTS.md did not contain a search command.\n" );
	exit( 1 );
}

$command = str_replace( '<query>', escapeshellarg( 'needle' ), $matches[1] );
$fixture = $root . '/tests/fixtures/cli/wp-cli-command-fixture.php';
file_put_contents( $wrapper, '#!/bin/sh' . "\n" . 'exec ' . escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $fixture ) . ' "$@"' . "\n" ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The isolated executable verifies the generated shell command boundary.
chmod( $wrapper, 0700 );

$environment                               = getenv();
$environment['PATH']                       = $runtime_root . ':' . ( $environment['PATH'] ?? '' );
$environment['INTELLIGENCE_EXPECTED_ARGS'] = json_encode(
	array(
		'--path=' . rtrim( ABSPATH, '/' ),
		'intelligence',
		'search',
		'needle',
	)
);
$process = proc_open(
	array( '/bin/sh', '-c', $command ),
	array(
		1 => array( 'pipe', 'w' ),
		2 => array( 'pipe', 'w' ),
	),
	$pipes,
	null,
	$environment
);

if ( ! is_resource( $process ) ) {
	fwrite( STDERR, "Could not execute the generated AGENTS.md command.\n" );
	exit( 1 );
}

$stdout = stream_get_contents( $pipes[1] );
$stderr = stream_get_contents( $pipes[2] );
fclose( $pipes[1] );
fclose( $pipes[2] );
$status = proc_close( $process );
unlink( $wrapper );
rmdir( $runtime_root . '/wp-content' );
rmdir( $runtime_root );

if ( 0 !== $status || ! str_contains( $stdout, 'No results for "needle".' ) ) {
	fwrite( STDERR, "Generated AGENTS.md command failed (status {$status}):\n{$stdout}{$stderr}" );
	exit( 1 );
}

echo "AGENTS.md command execution smoke passed.\n";
