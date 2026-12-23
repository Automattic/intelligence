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
 *  - a pinned, checksum-verified WP-CLI phar is cached and prepended to PATH.
 *    INTELLIGENCE_SMOKE_WP_CLI can select a different executable or phar.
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
 * Resolve the pinned WP-CLI phar, verifying cached and fresh copies alike.
 *
 * @return string Verified phar path, or empty on failure.
 */
function intelligence_smoke_runner_pinned_wp_cli() {
	$version = '2.12.0';
	$sha512  = 'be928f6b8ca1e8dfb9d2f4b75a13aa4aee0896f8a9a0a1c45cd5d2c98605e6172e6d014dda2e27f88c98befc16c040cbb2bd1bfa121510ea5cdf5f6a30fe8832';
	$dir     = intelligence_smoke_runner_cache_dir() . '/wp-cli-' . $version;
	$phar    = $dir . '/wp-cli.phar';

	if ( ! is_file( $phar ) || hash_file( 'sha512', $phar ) !== $sha512 ) {
		fwrite( STDERR, "Fetching WP-CLI {$version}...\n" );
		if ( ! is_dir( $dir ) ) {
			mkdir( $dir, 0777, true );
		}
		$url      = "https://github.com/wp-cli/wp-cli/releases/download/v{$version}/wp-cli-{$version}.phar";
		$download = $phar . '.tmp-' . getmypid();
		intelligence_smoke_runner_exec( 'curl -fsSL -o ' . escapeshellarg( $download ) . ' ' . escapeshellarg( $url ) );
		if ( ! is_file( $download ) || hash_file( 'sha512', $download ) !== $sha512 || ! rename( $download, $phar ) ) {
			@unlink( $download );
			return '';
		}
	}

	return $phar;
}

/**
 * Select WP-CLI and put its shim ahead of any host wp on PATH.
 *
 * @param callable $pinned_wp_cli Resolver for the verified phar.
 * @return bool Whether a usable WP-CLI was found.
 */
function intelligence_smoke_runner_ensure_wp_cli( $pinned_wp_cli = 'intelligence_smoke_runner_pinned_wp_cli' ) {
	$override = getenv( 'INTELLIGENCE_SMOKE_WP_CLI' );
	if ( false !== $override && '' !== $override ) {
		$target  = realpath( $override );
		$is_phar = str_ends_with( $override, '.phar' ) || ( false !== $target && str_ends_with( $target, '.phar' ) );
		if ( false === $target || ! is_file( $target ) || ( $is_phar ? ! is_readable( $target ) : ! is_executable( $target ) ) ) {
			fwrite( STDERR, "WARNING: INTELLIGENCE_SMOKE_WP_CLI must point to a WP-CLI executable or readable phar: {$override}\n" );
			return false;
		}

		// Keep override shims out of the shared pinned cache.
		$bin = sys_get_temp_dir() . '/intelligence-wp-cli-' . bin2hex( random_bytes( 8 ) );
		if ( ! mkdir( $bin, 0700 ) ) {
			fwrite( STDERR, "WARNING: could not create a WP-CLI override shim directory: {$bin}\n" );
			return false;
		}
		register_shutdown_function(
			static function () use ( $bin ) {
				@unlink( $bin . '/wp' );
				rmdir( $bin );
			}
		);
	} else {
		$target = $pinned_wp_cli();
		if ( '' === $target ) {
			$wp      = exec( 'command -v wp 2>/dev/null' );
			$version = '' === $wp ? false : intelligence_smoke_runner_wp_cli_version( 'wp' );
			if ( false === $version ) {
				fwrite( STDERR, "WARNING: could not provision verified WP-CLI and no host wp passed 'wp --version'. Set INTELLIGENCE_SMOKE_WP_CLI to a working path.\n" );
				return false;
			}
			fwrite( STDERR, "WP-CLI: {$wp} ({$version}; host fallback, verified phar unavailable)\n" );
			return true;
		}

		$is_phar = true;
		$bin     = dirname( $target ) . '/bin';
		if ( ! is_dir( $bin ) && ! mkdir( $bin, 0777, true ) && ! is_dir( $bin ) ) {
			fwrite( STDERR, "WARNING: could not create the pinned WP-CLI shim directory: {$bin}\n" );
			return false;
		}
	}

	// Keep PHP diagnostics out of WP-CLI's machine-readable stdout.
	$shim    = $bin . '/wp';
	$command = ( $is_phar ? escapeshellarg( PHP_BINARY ) . ' -d display_errors=stderr ' : '' ) . escapeshellarg( $target );
	if ( false === file_put_contents( $shim, "#!/bin/sh\nexec {$command} \"\$@\"\n" ) || ! chmod( $shim, 0755 ) ) {
		fwrite( STDERR, "WARNING: could not write the WP-CLI shim: {$shim}\n" );
		return false;
	}

	$version = intelligence_smoke_runner_wp_cli_version( escapeshellarg( $shim ) );
	if ( false === $version ) {
		fwrite( STDERR, "WARNING: WP-CLI at {$target} failed 'wp --version'.\n" );
		return false;
	}
	putenv( 'PATH=' . $bin . PATH_SEPARATOR . (string) getenv( 'PATH' ) );
	fwrite( STDERR, "WP-CLI: {$shim} ({$version}; target: {$target})\n" );
	return true;
}

/**
 * Probe a WP-CLI command without leaking output from a broken host shim.
 *
 * @param string $command Shell-escaped command.
 * @return string|false Reported version on success, false on failure.
 */
function intelligence_smoke_runner_wp_cli_version( $command ) {
	$output  = array();
	$version = exec( $command . ' --version 2>/dev/null', $output, $status );
	return 0 === $status ? ( '' === $version ? 'version not reported' : $version ) : false;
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

	if ( ! intelligence_smoke_runner_ensure_wp_cli() ) {
		return 1;
	}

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

if ( realpath( $_SERVER['SCRIPT_FILENAME'] ?? '' ) === __FILE__ ) {
	exit( intelligence_smoke_runner_main() );
}
