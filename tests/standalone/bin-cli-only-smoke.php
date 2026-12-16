<?php
/**
 * Smoke: shipped command-line PHP entrypoints never run over HTTP.
 *
 * 1. bin/ carries an Apache deny rule and no `*.php` files, so web servers
 *    that hand only `.php` to PHP (nginx, Apache, Caddy, the built-in
 *    server) never execute the entrypoints.
 * 2. Through the PHP built-in web server with `register_argc_argv` enabled
 *    (so a query string becomes `$_SERVER['argv']`), requests to the
 *    entrypoints start no program and write no file, both at their shipped
 *    names and when copied under a `.php` name (the CLI SAPI guard).
 * 3. Every PHP file that ships in `git archive` (not export-ignored) is the
 *    plugin bootstrap or an `inc/` file that exits without ABSPATH or only
 *    declares a class.
 * 4. The CLI launcher path used by the managed stdio transport keeps
 *    working, and only accepts the transport's fresh ownership record.
 *
 *   php tests/standalone/bin-cli-only-smoke.php
 *
 * @package Intelligence\Tests
 */

$root       = dirname( __DIR__, 2 );
$launcher   = $root . '/bin/direct-stdio-launcher';
$entries    = array( 'bin/direct-stdio-launcher', 'bin/retrieval-availability' );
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

echo "[1] bin/ ships no PHP-extension entrypoints\n";
$htaccess = (string) @file_get_contents( $root . '/bin/.htaccess' );
bin_cli_only_assert( str_contains( $htaccess, 'Require all denied' ) && str_contains( $htaccess, 'Deny from all' ), 'bin/.htaccess denies HTTP access on Apache 2.2 and 2.4' );
$php_named = glob( $root . '/bin/*.php*' );
bin_cli_only_assert( array() === $php_named, 'bin/ contains no *.php files', implode( ', ', (array) $php_named ) );
foreach ( $entries as $entry ) {
	$source = (string) @file_get_contents( $root . '/' . $entry );
	bin_cli_only_assert( str_contains( $source, '<?php' ), "{$entry} exists as a PHP CLI script" );
	bin_cli_only_assert( 1 === preg_match( "/<\\?php.*?if \\( 'cli' !== PHP_SAPI \\) \\{\\s*exit\\(/s", $source ), "{$entry} keeps the CLI SAPI guard before any other statement" );
}

echo "\n[2] web requests to the entrypoints do nothing\n";
$docroot = sys_get_temp_dir() . '/intelligence-bin-web-' . bin2hex( random_bytes( 6 ) );
mkdir( $docroot . '/bin', 0700, true );
foreach ( $entries as $entry ) {
	copy( $root . '/' . $entry, $docroot . '/' . $entry );
	// A copy under a `.php` name exercises the SAPI guard on its own.
	copy( $root . '/' . $entry, $docroot . '/' . $entry . '.php' );
}
symlink( $root . '/inc', $docroot . '/inc' );

$probe = stream_socket_server( 'tcp://127.0.0.1:0', $errno, $errstr );
$port  = is_resource( $probe ) ? (int) substr( (string) stream_socket_get_name( $probe, false ), strrpos( (string) stream_socket_get_name( $probe, false ), ':' ) + 1 ) : 0;
if ( is_resource( $probe ) ) {
	fclose( $probe );
}

$server_pipes = array();
$server       = $port > 0
	? proc_open(
		array( PHP_BINARY, '-d', 'register_argc_argv=1', '-d', 'error_reporting=0', '-S', "127.0.0.1:{$port}", '-t', $docroot ),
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
	bin_cli_only_assert( $ready, 'built-in web server serves a copy of the entrypoints' );

	if ( $ready ) {
		$context = stream_context_create( array( 'http' => array( 'timeout' => 5, 'ignore_errors' => true ) ) );

		foreach ( array( '', '.php' ) as $suffix ) {
			// Temp paths are query-safe, and the web SAPI does not URL-decode argv.
			$query = 'x+' . $state . '+/usr/bin/touch+' . $marker;
			$body  = @file_get_contents( "http://127.0.0.1:{$port}/bin/direct-stdio-launcher{$suffix}?{$query}", false, $context );
			usleep( 200000 );
			$name = 'bin/direct-stdio-launcher' . $suffix;
			bin_cli_only_assert( ! file_exists( $marker ), "{$name} web request starts no program" );
			bin_cli_only_assert( is_file( $state ) && 0 === filesize( $state ), "{$name} web request writes no ownership record" );
			if ( '' === $suffix ) {
				bin_cli_only_assert( is_string( $body ) && str_contains( $body, "pcntl_exec( \$command" ), "{$name} is served as an inert static file, not executed", var_export( is_string( $body ) ? substr( $body, 0, 120 ) : $body, true ) );
			} else {
				bin_cli_only_assert( is_string( $body ) && '' === trim( $body ), "{$name} web request returns an empty body", var_export( $body, true ) );
			}

			$query = '--wordpress-path=' . $root . '+--format=json';
			$body  = @file_get_contents( "http://127.0.0.1:{$port}/bin/retrieval-availability{$suffix}?{$query}", false, $context );
			$name  = 'bin/retrieval-availability' . $suffix;
			if ( '' === $suffix ) {
				bin_cli_only_assert( is_string( $body ) && str_contains( $body, 'Intelligence_Retrieval_Availability::inspect(' ) && ! str_contains( $body, '"schema"' ), "{$name} is served as an inert static file, not executed" );
			} else {
				// The web SAPI echoes the shebang line; nothing else may follow it.
				$body = is_string( $body ) ? preg_replace( '/^#![^\n]*\n/', '', $body ) : $body;
				bin_cli_only_assert(
					is_string( $body ) && '' === trim( $body ),
					"{$name} web request emits nothing",
					var_export( is_string( $body ) ? substr( $body, 0, 200 ) : $body, true )
				);
			}
		}
	}
} finally {
	if ( is_resource( $server ) ) {
		proc_terminate( $server, 9 );
		proc_close( $server );
	}
	@unlink( $state );
	@unlink( $marker );
	@unlink( $docroot . '/inc' );
	foreach ( $entries as $entry ) {
		@unlink( $docroot . '/' . $entry );
		@unlink( $docroot . '/' . $entry . '.php' );
	}
	@rmdir( $docroot . '/bin' );
	@rmdir( $docroot );
}

echo "\n[3] every shipped PHP file is guarded\n";
/**
 * Whether a PHP file only declares classes or interfaces at top level.
 */
function bin_cli_only_declaration_only( string $source ): bool {
	$allowed = array( T_OPEN_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT, T_FINAL, T_ABSTRACT, T_CLASS, T_INTERFACE, T_TRAIT, T_STRING, T_EXTENDS, T_IMPLEMENTS, T_NS_SEPARATOR );
	if ( defined( 'T_NAME_QUALIFIED' ) ) {
		$allowed[] = T_NAME_QUALIFIED;
	}
	if ( defined( 'T_READONLY' ) ) {
		$allowed[] = T_READONLY;
	}
	$depth = 0;
	foreach ( token_get_all( $source ) as $token ) {
		$text = is_array( $token ) ? $token[1] : $token;
		if ( '{' === $text || ( is_array( $token ) && in_array( $token[0], array( T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES ), true ) ) ) {
			++$depth;
			continue;
		}
		if ( '}' === $text ) {
			--$depth;
			continue;
		}
		if ( 0 === $depth && ! ( is_array( $token ) ? in_array( $token[0], $allowed, true ) : ',' === $token ) ) {
			return false;
		}
	}
	return true;
}

/**
 * Whether the first statement after namespace/use/declare lines is an
 * `if ( ! defined( 'ABSPATH' ) ... ) { exit|return; }` or
 * `defined( 'ABSPATH' ) || exit;` guard. `WP_UNINSTALL_PLUGIN` is accepted in place of `ABSPATH`
 * for uninstall.php, which core only loads with that constant defined.
 */
function bin_cli_only_abspath_guarded( string $source ): bool {
	$tokens = array_values(
		array_filter(
			token_get_all( $source ),
			static fn( $token ) => ! is_array( $token ) || ! in_array( $token[0], array( T_OPEN_TAG, T_WHITESPACE, T_COMMENT, T_DOC_COMMENT ), true )
		)
	);
	$i = 0;
	while ( isset( $tokens[ $i ] ) && is_array( $tokens[ $i ] ) && in_array( $tokens[ $i ][0], array( T_NAMESPACE, T_USE, T_DECLARE ), true ) ) {
		while ( isset( $tokens[ $i ] ) && ';' !== $tokens[ $i ] ) {
			++$i;
		}
		++$i;
	}
	// `defined( 'ABSPATH' ) || exit;`
	$flat = '';
	for ( $j = $i; isset( $tokens[ $j ] ) && $j < $i + 8; $j++ ) {
		$flat .= is_array( $tokens[ $j ] ) ? $tokens[ $j ][1] : $tokens[ $j ];
	}
	if ( 1 === preg_match( "/^defined\\('(ABSPATH|WP_UNINSTALL_PLUGIN)'\\)(\\|\\||or)(exit|die)/i", str_replace( ' ', '', $flat ) ) ) {
		return true;
	}
	if ( ! isset( $tokens[ $i ] ) || ! is_array( $tokens[ $i ] ) || T_IF !== $tokens[ $i ][0] ) {
		return false;
	}
	$head = '';
	for ( ; isset( $tokens[ $i ] ) && '{' !== $tokens[ $i ]; $i++ ) {
		$head .= is_array( $tokens[ $i ] ) ? $tokens[ $i ][1] : $tokens[ $i ];
	}
	$next = $tokens[ $i + 1 ] ?? null;
	return 1 === preg_match( "/^if\\(!defined\\('(ABSPATH|WP_UNINSTALL_PLUGIN)'\\)/", str_replace( ' ', '', $head ) )
		&& is_array( $next ) && in_array( $next[0], array( T_EXIT, T_RETURN ), true );
}

$git     = trim( (string) shell_exec( 'command -v git 2>/dev/null' ) );
$tracked = '' !== $git && ( is_dir( $root . '/.git' ) || is_file( $root . '/.git' ) )
	? array_filter( explode( "\n", (string) shell_exec( 'git -C ' . escapeshellarg( $root ) . ' ls-files 2>/dev/null' ) ) )
	: array();
if ( array() === $tracked ) {
	echo "  (skipping shipped-file assertions: not a git checkout)\n";
} else {
	$candidates = array();
	foreach ( $tracked as $path ) {
		$candidates[ $path ] = true;
		for ( $dir = dirname( $path ); '.' !== $dir; $dir = dirname( $dir ) ) {
			$candidates[ $dir ] = true;
		}
	}
	$descriptors = array( 0 => array( 'pipe', 'r' ), 1 => array( 'pipe', 'w' ), 2 => array( 'file', '/dev/null', 'w' ) );
	$check       = proc_open( array( $git, '-C', $root, 'check-attr', '--stdin', 'export-ignore' ), $descriptors, $check_pipes );
	fwrite( $check_pipes[0], implode( "\n", array_keys( $candidates ) ) . "\n" );
	fclose( $check_pipes[0] );
	$ignored = array();
	foreach ( explode( "\n", (string) stream_get_contents( $check_pipes[1] ) ) as $line ) {
		if ( str_ends_with( $line, ': export-ignore: set' ) ) {
			$ignored[ substr( $line, 0, -strlen( ': export-ignore: set' ) ) ] = true;
		}
	}
	fclose( $check_pipes[1] );
	proc_close( $check );

	bin_cli_only_assert( isset( $ignored['tests'], $ignored['scripts'] ), 'tests/ and scripts/ are export-ignored' );

	$shipped   = array();
	$unguarded = array();
	foreach ( $tracked as $path ) {
		$skip = isset( $ignored[ $path ] );
		for ( $dir = dirname( $path ); ! $skip && '.' !== $dir; $dir = dirname( $dir ) ) {
			$skip = isset( $ignored[ $dir ] );
		}
		if ( $skip ) {
			continue;
		}
		$source = (string) @file_get_contents( $root . '/' . $path );
		if ( ! str_ends_with( $path, '.php' ) && ! str_starts_with( ltrim( preg_replace( '/^#![^\n]*\n/', '', $source ) ), '<?php' ) ) {
			continue;
		}
		$shipped[] = $path;
		if ( str_starts_with( $path, 'bin/' ) && ! str_ends_with( $path, '.php' ) ) {
			continue; // Covered by [1] and [2].
		}
		$guarded = bin_cli_only_abspath_guarded( $source );
		if ( ! $guarded && ! bin_cli_only_declaration_only( $source ) ) {
			$unguarded[] = $path;
		}
	}
	bin_cli_only_assert( in_array( 'intelligence.php', $shipped, true ) && count( $shipped ) > 10, 'shipped PHP files are discovered', (string) count( $shipped ) );
	bin_cli_only_assert( array() === array_filter( $shipped, static fn( $path ) => str_starts_with( $path, 'tests/' ) || str_starts_with( $path, 'scripts/' ) ), 'no test or script PHP file ships' );
	bin_cli_only_assert( array() === $unguarded, 'every shipped PHP file exits without ABSPATH or only declares a class', implode( ', ', $unguarded ) );
}

echo "\n[4] CLI launcher still starts the managed stdio server\n";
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

	if ( is_file( $root . '/vendor/autoload.php' ) ) {
		if ( ! defined( 'ABSPATH' ) ) {
			define( 'ABSPATH', $root . '/' );
		}
		if ( ! function_exists( 'apply_filters' ) ) {
			// This host grants shell access, so command servers may start.
			function apply_filters( string $hook, $value ) {
				return 'intelligence_host_has_shell' === $hook ? true : $value;
			}
		}
		require_once $root . '/vendor/autoload.php';
		require_once $root . '/inc/class-intelligence-managed-stdio-transport.php';
		$secret    = 'launcher-env-' . bin2hex( random_bytes( 6 ) );
		$transport = new Intelligence_Managed_Stdio_Transport(
			'/bin/sh',
			array( '-c', 'read line; printf "%s|%s\n" "$INTELLIGENCE_SMOKE_SECRET" "$line"' ),
			array_merge( getenv(), array( 'INTELLIGENCE_SMOKE_SECRET' => $secret ) )
		);
		$command   = ( new ReflectionProperty( 'Automattic\\PhpMcpClient\\Transport\\StdioTransport', 'args' ) )->getValue( $transport );
		bin_cli_only_assert( $launcher === ( $command[0] ?? '' ), 'managed stdio transport starts servers through bin/direct-stdio-launcher', (string) ( $command[0] ?? '' ) );
		bin_cli_only_assert( ! str_contains( implode( ' ', $command ), $secret ), 'managed stdio transport keeps the server environment out of argv' );
		$transport->connect();
		$transport->send( '{"ping":1}' );
		$reply = $transport->receive( 5.0 );
		$transport->disconnect();
		bin_cli_only_assert( $secret . '|{"ping":1}' === trim( (string) $reply ), 'managed stdio server runs through the launcher with its environment', var_export( $reply, true ) );
	}
}

if ( $failures > 0 ) {
	echo "\n{$failures} of {$assertions} assertion(s) failed.\n";
	exit( 1 );
}
echo "\nbin CLI-only smoke passed ({$assertions} assertions).\n";
