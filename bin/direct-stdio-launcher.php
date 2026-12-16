<?php
/**
 * Launch one direct stdio MCP server in an isolated POSIX process session.
 *
 * Only `Intelligence_Managed_Stdio_Transport` starts this script, as a CLI
 * child process. It never runs inside a web request.
 *
 * @package Intelligence
 */

// Refuse every non-CLI SAPI before reading any request-derived argv.
if ( 'cli' !== PHP_SAPI ) {
	exit( 126 );
}

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents,WordPress.WP.AlternativeFunctions.json_encode_json_encode -- This standalone pre-WordPress launcher writes one local ownership record.

$argv       = $_SERVER['argv'] ?? array();
$state_file = (string) ( $argv[1] ?? '' );
$command    = (string) ( $argv[2] ?? '' );
$args       = array_slice( $argv, 3 );

if ( '' === $state_file || '' === $command || ! function_exists( 'posix_setsid' ) || ! function_exists( 'pcntl_exec' ) ) {
	exit( 126 );
}

// The parent creates the ownership record with tempnam(); accept only that
// fresh, empty, regular file owned by this user.
clearstatcache();
if (
	0 !== strpos( basename( $state_file ), 'intelligence-stdio-' )
	|| is_link( $state_file )
	|| ! is_file( $state_file )
	|| 0 !== filesize( $state_file )
	|| ( function_exists( 'posix_geteuid' ) && fileowner( $state_file ) !== posix_geteuid() )
) {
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
