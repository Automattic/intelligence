<?php
/**
 * Run every standalone PHP smoke discovered by convention.
 *
 * Mirrors the Homeboy WordPress extension default for
 * `standalone_php_test_paths` (`tests/**\/*-smoke.php`): every matching file is
 * run with PHP_BINARY, sorted, minus the `wordpress_test_paths` setting (those
 * need a booted WordPress) and the `test_path_excludes` globs (helpers and
 * fixtures that are not tests), both read from the WordPress extension
 * settings in homeboy.json.
 *
 * Like the extension's standalone backend, the runner also provides the
 * tooling a standalone smoke may shell out to:
 *  - every `validation_dependencies` entry pinned to a GitHub `revision` is
 *    exported as `<SLUG>_PATH` plus `HOMEBOY_WORDPRESS_DEPENDENCY_ROOTS_JSON`.
 *    An existing env value or `.homeboy-dependencies/<slug>` checkout wins;
 *    otherwise the pinned revision is fetched into a cache directory.
 *  - when a working WP-CLI is not on PATH, a pinned, checksum-verified phar
 *    is cached and put on PATH (the extension bundles WP-CLI the same way).
 *
 * Usage: php tests/run-standalone-smokes.php
 *
 * @package Intelligence
 */

// This is a host CLI test runner that executes before (and outside) any
// WordPress runtime, so WP_Filesystem, wp_json_encode() and output escaping
// do not apply: it reads homeboy.json, provisions tooling on disk, writes
// progress to STDERR and shells out to PHP_BINARY for each smoke.
// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.PHP.DiscouragedPHPFunctions, WordPress.PHP.NoSilencedErrors.Discouraged, WordPress.Security.EscapeOutput.OutputNotEscaped

/**
 * Normalize a repo-relative path.
 *
 * @param string $path Path.
 * @return string
 */
function intelligence_smoke_runner_normalize( $path ) {
	$path = str_replace( '\\', '/', (string) $path );
	return preg_replace( '#^\./#', '', $path );
}

/**
 * Convert a glob (supporting `**`) to a regex.
 *
 * @param string $glob Glob.
 * @return string
 */
function intelligence_smoke_runner_glob_regex( $glob ) {
	$regex = '';
	$len   = strlen( $glob );
	for ( $i = 0; $i < $len; $i++ ) {
		$char = $glob[ $i ];
		if ( '*' === $char ) {
			if ( $i + 1 < $len && '*' === $glob[ $i + 1 ] ) {
				++$i;
				if ( $i + 1 < $len && '/' === $glob[ $i + 1 ] ) {
					++$i;
					$regex .= '(?:.*/)?';
				} else {
					$regex .= '.*';
				}
			} else {
				$regex .= '[^/]*';
			}
		} elseif ( '?' === $char ) {
			$regex .= '[^/]';
		} else {
			$regex .= preg_quote( $char, '#' );
		}
	}
	return '#^' . $regex . '$#';
}

/**
 * Cache directory shared with Homeboy's dependency resolver.
 *
 * @return string
 */
function intelligence_smoke_runner_cache_dir() {
	$base = getenv( 'HOMEBOY_CACHE_DIR' );
	if ( ! is_string( $base ) || '' === $base ) {
		$base = sys_get_temp_dir();
	}
	$dir = rtrim( $base, '/' ) . '/homeboy-deps';
	if ( ! is_dir( $dir ) ) {
		mkdir( $dir, 0777, true );
	}
	return $dir;
}

/**
 * Run a shell command quietly; return its exit status.
 *
 * @param string $command Command.
 * @return int
 */
function intelligence_smoke_runner_exec( $command ) {
	$output = array();
	exec( $command . ' 2>&1', $output, $status );
	if ( 0 !== $status ) {
		fwrite( STDERR, '  ' . implode( "\n  ", array_slice( $output, -5 ) ) . "\n" );
	}
	return $status;
}

/**
 * Resolve a pinned GitHub validation dependency to a local checkout.
 *
 * @param string $root     Repository root.
 * @param string $slug     Plugin slug.
 * @param string $repo     owner/name.
 * @param string $revision Pinned commit.
 * @return string Checkout path, or empty on failure.
 */
function intelligence_smoke_runner_dependency( $root, $slug, $repo, $revision ) {
	$ci_checkout = $root . '/.homeboy-dependencies/' . $slug;
	if ( is_dir( $ci_checkout ) ) {
		return $ci_checkout;
	}

	$target = intelligence_smoke_runner_cache_dir() . '/' . $slug . '-' . $revision;
	if ( is_dir( $target . '/.git' ) ) {
		return $target;
	}

	fwrite( STDERR, "Fetching validation dependency {$repo}@{$revision}...\n" );
	$staging = $target . '.tmp-' . getmypid();
	$git     = 'git -C ' . escapeshellarg( $staging );
	$ok      = 0 === intelligence_smoke_runner_exec( 'git init -q ' . escapeshellarg( $staging ) )
		&& 0 === intelligence_smoke_runner_exec( $git . ' fetch -q --depth 1 ' . escapeshellarg( 'https://github.com/' . $repo . '.git' ) . ' ' . escapeshellarg( $revision ) )
		&& 0 === intelligence_smoke_runner_exec( $git . ' -c advice.detachedHead=false checkout -q FETCH_HEAD' )
		&& rename( $staging, $target );
	if ( ! $ok ) {
		intelligence_smoke_runner_exec( 'rm -rf ' . escapeshellarg( $staging ) );
		fwrite( STDERR, "WARNING: could not fetch validation dependency {$repo}@{$revision}.\n" );
		return '';
	}
	return $target;
}

/**
 * Ensure a `wp` executable is on PATH for smokes that drive real WP-CLI.
 *
 * @return void
 */
function intelligence_smoke_runner_ensure_wp_cli() {
	// A `wp` command can be a site-specific wrapper (e.g. WordPress Studio).
	exec( 'wp cli version 2>/dev/null', $output, $status );
	if ( 0 === $status && preg_match( '/^WP-CLI [0-9]/m', implode( "\n", $output ) ) ) {
		return;
	}

	$version = '2.12.0';
	$sha512  = 'be928f6b8ca1e8dfb9d2f4b75a13aa4aee0896f8a9a0a1c45cd5d2c98605e6172e6d014dda2e27f88c98befc16c040cbb2bd1bfa121510ea5cdf5f6a30fe8832';
	$dir     = intelligence_smoke_runner_cache_dir() . '/wp-cli-' . $version;
	$phar    = $dir . '/wp-cli.phar';
	$shim    = $dir . '/bin/wp';

	if ( ! is_file( $phar ) || hash_file( 'sha512', $phar ) !== $sha512 ) {
		fwrite( STDERR, "Fetching WP-CLI {$version}...\n" );
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0777, true );
		}
		$url      = "https://github.com/wp-cli/wp-cli/releases/download/v{$version}/wp-cli-{$version}.phar";
		$download = $phar . '.tmp-' . getmypid();
		intelligence_smoke_runner_exec( 'curl -fsSL -o ' . escapeshellarg( $download ) . ' ' . escapeshellarg( $url ) );
		if ( ! is_file( $download ) || hash_file( 'sha512', $download ) !== $sha512 ) {
			@unlink( $download );
			fwrite( STDERR, "WARNING: could not fetch a verified WP-CLI {$version}; smokes that drive WP-CLI will fail.\n" );
			return;
		}
		rename( $download, $phar );
	}

	if ( ! is_dir( dirname( $shim ) ) ) {
		mkdir( dirname( $shim ), 0777, true );
	}
	file_put_contents( $shim, "#!/bin/sh\nexec " . escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $phar ) . " \"\$@\"\n" );
	chmod( $shim, 0755 );
	putenv( 'PATH=' . dirname( $shim ) . PATH_SEPARATOR . (string) getenv( 'PATH' ) );
}

/**
 * Discover, provision for, and run every standalone smoke.
 *
 * @return int Process exit status.
 */
function intelligence_smoke_runner_main() {
	$root = dirname( __DIR__ );
	chdir( $root );

	$config   = json_decode( (string) file_get_contents( $root . '/homeboy.json' ), true, 512, JSON_THROW_ON_ERROR );
	$settings = $config['extensions']['wordpress']['settings'] ?? array();

	$wordpress_paths = array_map( 'intelligence_smoke_runner_normalize', (array) ( $settings['wordpress_test_paths'] ?? array() ) );
	$excludes        = array_map( 'intelligence_smoke_runner_normalize', (array) ( $settings['test_path_excludes'] ?? array() ) );

	// Validation dependencies, mirroring the extension's standalone dependency env.
	$roots_json = getenv( 'HOMEBOY_WORDPRESS_DEPENDENCY_ROOTS_JSON' );
	$roots      = is_string( $roots_json ) && '' !== $roots_json ? (array) json_decode( $roots_json, true ) : array();
	foreach ( (array) ( $settings['validation_dependencies'] ?? array() ) as $dependency ) {
		$slug     = (string) ( $dependency['plugin_slug'] ?? '' );
		$repo     = (string) ( $dependency['repo'] ?? '' );
		$revision = (string) ( $dependency['revision'] ?? '' );
		if ( 'github' !== ( $dependency['type'] ?? '' ) || ! preg_match( '/^[A-Za-z0-9._-]+$/', $slug ) || '' === $repo || '' === $revision ) {
			// Only pinned revisions are provisioned; an unpinned dependency stays
			// opt-in through its env variable so runs remain deterministic.
			continue;
		}
		$env_name = strtoupper( preg_replace( '/[^A-Za-z0-9_]/', '_', $slug ) ) . '_PATH';
		$path     = getenv( $env_name );
		if ( ! is_string( $path ) || '' === $path ) {
			$path = (string) ( $roots[ $slug ] ?? '' );
		}
		if ( '' === $path ) {
			$path = intelligence_smoke_runner_dependency( $root, $slug, $repo, $revision );
		}
		if ( '' === $path ) {
			continue;
		}
		// Monorepo checkouts keep the plugin under plugins/<slug>, the same
		// layout the Homeboy WordPress extension resolves.
		if ( is_file( $path . '/plugins/' . $slug . '/' . $slug . '.php' ) ) {
			$path .= '/plugins/' . $slug;
		}
		$roots[ $slug ] = $path;
		putenv( $env_name . '=' . $path );
		fwrite( STDERR, "Dependency: {$env_name}={$path}\n" );
	}
	putenv( 'HOMEBOY_WORDPRESS_DEPENDENCY_ROOTS_JSON=' . json_encode( (object) $roots, JSON_UNESCAPED_SLASHES ) );

	intelligence_smoke_runner_ensure_wp_cli();

	$tests    = array();
	$iterator = new RecursiveIteratorIterator( new RecursiveDirectoryIterator( $root . '/tests', FilesystemIterator::SKIP_DOTS ) );
	foreach ( $iterator as $file ) {
		if ( ! $file->isFile() ) {
			continue;
		}
		$relative = intelligence_smoke_runner_normalize( substr( $file->getPathname(), strlen( $root ) + 1 ) );
		if ( ! preg_match( '#-smoke\.php$#', $relative ) ) {
			continue;
		}
		if ( in_array( $relative, $wordpress_paths, true ) ) {
			continue;
		}
		foreach ( $excludes as $exclude ) {
			if ( $relative === $exclude || preg_match( intelligence_smoke_runner_glob_regex( $exclude ), $relative ) ) {
				continue 2;
			}
		}
		$tests[] = $relative;
	}

	sort( $tests, SORT_STRING );

	$total = count( $tests );
	if ( 0 === $total ) {
		fwrite( STDERR, "No standalone PHP smokes found under tests/**/*-smoke.php.\n" );
		return 1;
	}

	foreach ( $tests as $index => $test ) {
		fwrite( STDERR, sprintf( "[%d/%d] %s\n", $index + 1, $total, $test ) );
		passthru( escapeshellarg( PHP_BINARY ) . ' ' . escapeshellarg( $test ), $status );
		if ( 0 !== $status ) {
			fwrite( STDERR, sprintf( "FAILED: %s (exit %d)\n", $test, $status ) );
			return (int) $status;
		}
	}

	fwrite( STDERR, sprintf( "Passed %d standalone PHP smokes.\n", $total ) );
	return 0;
}

exit( intelligence_smoke_runner_main() );
