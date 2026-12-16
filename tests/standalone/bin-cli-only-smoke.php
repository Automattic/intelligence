<?php
/**
 * Smoke: bin/ PHP entrypoints run only under the CLI SAPI.
 *
 * Serves the plugin root through the PHP built-in web server with
 * `register_argc_argv` enabled (so a query string becomes `$_SERVER['argv']`)
 * and requests each `bin/*.php` entrypoint. Neither may write a file or start
 * a program. The CLI launcher path used by the managed stdio transport must
 * keep working, and only accepts the transport's fresh ownership record.
 *
 *   php tests/standalone/bin-cli-only-smoke.php
 *
 * @package Intelligence\Tests
 */

$root       = dirname( __DIR__, 2 );
$launcher   = $root . '/bin/direct-stdio-launcher.php';
$assertions = 0;
$failures   = 0;

function bin_cli_only_assert( bool $condition, string $label, string $detail = '' ): void {
	global $assertions, $failures;
	++$assertions;
	if ( $condition ) {
		echo "  ok  {$label}\n";
		return;
	}
	++$failures;
	echo "  FAIL  {$label}" . ( '' === $detail ? '' : ": {$detail}" ) . "\n";
}

function bin_cli_only_run( array $command ): array {
	$pipes   = array();
	$process = proc_open( $command, array( 0 => array( 'file', '/dev/null', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
	if ( ! is_resource( $process ) ) {
		return array( -1, '', '' );
	}
	$stdout = stream_get_contents( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	return array( proc_close( $process ), (string) $stdout, (string) $stderr );
}

if ( ! function_exists( 'proc_open' ) ) {
	echo "  (skipping bin CLI-only smoke: proc_open unavailable)\n";
	exit( 0 );
}

echo "[1] bin/ ships an HTTP deny rule\n";
$htaccess = (string) @file_get_contents( $root . '/bin/.htaccess' );
bin_cli_only_assert( str_contains( $htaccess, 'Require all denied' ) && str_contains( $htaccess, 'Deny from all' ), 'bin/.htaccess denies HTTP access on Apache 2.2 and 2.4' );

echo "\n[2] web requests to bin/*.php do nothing\n";
$probe = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $errstr );
$port  = is_resource( $probe ) ? (int) substr( (string) stream_socket_get_name( $probe, false ), strrpos( (string) stream_socket_get_name( $probe, false ), ':' ) + 1 ) : 0;
if ( is_resource( $probe ) ) {
	fclose( $probe );
}

$server_pipes = array();
$server       = $port > 0
	? proc_open(
		array( PHP_BINARY, '-d', 'register_argc_argv=1', '-d', 'error_reporting=0', '-S', "127.0.0.1:{$port}", '-t', $root ),
		array( 0 => array( 'file', '/dev/null', 'r' ), 1 => array( 'file', '/dev/null', 'w' ), 2 => array( 'file', '/dev/null', 'w' ) ),
		$server_pipes
	)
	: false;

$state  = sys_get_temp_dir() . '/intelligence-stdio-web-' . bin2hex( random_bytes( 6 ) );
$marker = sys_get_temp_dir() . '/intelligence-bin-web-marker-' . bin2hex( random_bytes( 6 ) );
touch( $state );

try {
	$ready = false;
	for ( $i = 0; $i < 100 && is_resource( $server ) && ! $ready; $i++ ) {
		$socket = @stream_socket_client( "tcp://127.0.0.1:{$port}", $errno, $errstr, 0.1 );
		if ( is_resource( $socket ) ) {
			fclose( $socket );
			$ready = true;
			break;
		}
		usleep( 50000 );
	}
	bin_cli_only_assert( $ready, 'built-in web server serves the plugin root' );

	if ( $ready ) {
		$context = stream_context_create( array( 'http' => array( 'timeout' => 5, 'ignore_errors' => true ) ) );

		// Temp paths are query-safe, and the web SAPI does not URL-decode argv.
		$query = 'x+' . $state . '+/usr/bin/touch+' . $marker;
		$body  = @file_get_contents( "http://127.0.0.1:{$port}/bin/direct-stdio-launcher.php?{$query}", false, $context );
		usleep( 200000 );
		bin_cli_only_assert( ! file_exists( $marker ), 'launcher web request starts no program' );
		bin_cli_only_assert( is_file( $state ) && 0 === filesize( $state ), 'launcher web request writes no ownership record' );
		bin_cli_only_assert( is_string( $body ) && '' === trim( $body ), 'launcher web request returns an empty body', var_export( $body, true ) );

		$query = '--wordpress-path=' . $root . '+--format=json';
		$body  = @file_get_contents( "http://127.0.0.1:{$port}/bin/retrieval-availability.php?{$query}", false, $context );
		// The web SAPI echoes the shebang line; nothing else may follow it.
		$body = is_string( $body ) ? preg_replace( '/^#![^\n]*\n/', '', $body ) : $body;
		bin_cli_only_assert(
			is_string( $body ) && '' === trim( $body ),
			'retrieval availability web request emits nothing',
			var_export( is_string( $body ) ? substr( $body, 0, 200 ) : $body, true )
		);
	}
} finally {
	if ( is_resource( $server ) ) {
		proc_terminate( $server, 9 );
		proc_close( $server );
	}
	@unlink( $state );
	@unlink( $marker );
}

echo "\n[3] CLI launcher still starts the managed stdio server\n";
if ( ! function_exists( 'posix_setsid' ) || ! function_exists( 'pcntl_exec' ) ) {
	echo "  (skipping CLI launch assertions: POSIX process control unavailable for this CLI)\n";
} else {
	$state = (string) tempnam( sys_get_temp_dir(), 'intelligence-stdio-' );
	list( $code, $stdout ) = bin_cli_only_run( array( PHP_BINARY, $launcher, $state, '/bin/sh', '-c', 'printf launched' ) );
	$record = json_decode( (string) file_get_contents( $state ), true );
	bin_cli_only_assert( 0 === $code && 'launched' === $stdout, 'CLI launcher execs the configured server command', "exit={$code} stdout={$stdout}" );
	bin_cli_only_assert( is_array( $record ) && ! empty( $record['isolated'] ) && (int) ( $record['pid'] ?? 0 ) > 0, 'CLI launcher records its isolated process group' );
	@unlink( $state );

	$other  = sys_get_temp_dir() . '/intelligence-bin-other-' . bin2hex( random_bytes( 6 ) );
	$marker = $other . '.marker';
	file_put_contents( $other, 'keep' );
	list( $code ) = bin_cli_only_run( array( PHP_BINARY, $launcher, $other, '/usr/bin/touch', $marker ) );
	bin_cli_only_assert( 126 === $code && ! file_exists( $marker ) && 'keep' === file_get_contents( $other ), 'CLI launcher refuses a record that is not the transport\'s fresh temp file' );
	@unlink( $other );
	@unlink( $marker );

	$state = (string) tempnam( sys_get_temp_dir(), 'intelligence-stdio-' );
	file_put_contents( $state, '{"pid":1}' );
	list( $code ) = bin_cli_only_run( array( PHP_BINARY, $launcher, $state, '/usr/bin/touch', $state . '.marker' ) );
	bin_cli_only_assert( 126 === $code && ! file_exists( $state . '.marker' ), 'CLI launcher refuses a non-empty ownership record' );
	@unlink( $state );
	@unlink( $state . '.marker' );
}

if ( $failures > 0 ) {
	echo "\n{$failures} of {$assertions} assertion(s) failed.\n";
	exit( 1 );
}
echo "\nbin CLI-only smoke passed ({$assertions} assertions).\n";
