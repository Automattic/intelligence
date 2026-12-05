<?php
/**
 * Launch one direct stdio MCP server in an isolated POSIX process session.
 *
 * @package Intelligence
 */

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.WP.AlternativeFunctions.json_encode_json_encode -- This standalone pre-WordPress launcher writes one local ownership record.

$argv       = $_SERVER['argv'] ?? array();
$state_file = (string) ( $argv[1] ?? '' );
$command    = (string) ( $argv[2] ?? '' );
$args       = array_slice( $argv, 3 );

if ( '' === $state_file || '' === $command || ! function_exists( 'posix_setsid' ) || ! function_exists( 'pcntl_exec' ) ) {
	exit( 126 );
}

$session = posix_setsid();
$state   = array(
	'pid'      => getmypid(),
	'isolated' => $session >= 0,
);
file_put_contents( $state_file, (string) json_encode( $state ) );

if ( empty( $state['isolated'] ) ) {
	exit( 126 );
}

pcntl_exec( $command, $args );
exit( 127 );
