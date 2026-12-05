<?php
/**
 * Intelligence Wiki CLI Input Resolver
 *
 * @package Intelligence\Cli
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves file paths and text inputs for wiki WP-CLI commands.
 */
class Intelligence_Wiki_Cli_Input_Resolver {

	/**
	 * Resolve a CLI file path, including Studio host-path mappings.
	 *
	 * Studio runs WP-CLI inside a virtual WordPress filesystem. Operators and
	 * agents often pass host absolute paths from the surrounding macOS process;
	 * when that path points inside the configured Studio site, translate it back
	 * to the runtime ABSPATH before checking existence.
	 *
	 * @param string $path Operator-supplied path.
	 * @return string Runtime-readable path when it can be resolved.
	 */
	public static function resolve_file_path( string $path ): string {
		$path = trim( $path );
		if ( '' === $path || file_exists( $path ) ) {
			return $path;
		}

		$host_site_path = self::host_site_path();
		if ( '' === $host_site_path || ! self::is_absolute_path( $path ) ) {
			return $path;
		}

		$normalized_path = self::normalize_path_separators( $path );
		if ( ! str_starts_with( $normalized_path . '/', $host_site_path . '/' ) ) {
			return $path;
		}

		$relative = ltrim( substr( $normalized_path, strlen( $host_site_path ) ), '/' );
		$mapped   = rtrim( ABSPATH, '/\\' ) . '/' . $relative;

		return file_exists( $mapped ) ? $mapped : $path;
	}

	/**
	 * Build a useful file-not-found message for CLI operators.
	 *
	 * @param string $requested Operator-supplied path.
	 * @param string $resolved  Runtime-resolved path.
	 * @return string
	 */
	public static function file_not_found_message( string $requested, string $resolved ): string {
		if ( $requested !== $resolved ) {
			return "File not found: {$requested} (resolved to {$resolved})";
		}

		return "File not found: {$requested}";
	}

	/**
	 * Read from STDIN if available (non-blocking).
	 *
	 * @return string Content from STDIN, or empty string.
	 */
	public static function read_stdin(): string {
		if ( function_exists( 'posix_isatty' ) && posix_isatty( STDIN ) ) {
			return '';
		}

		$content = '';
		while ( true ) {
			$line = fgets( STDIN );
			if ( false === $line ) {
				break;
			}
			$content .= $line;
		}

		return $content;
	}

	/**
	 * Return configured host site path, normalized for prefix comparison.
	 *
	 * @return string
	 */
	private static function host_site_path(): string {
		if ( ! function_exists( 'get_option' ) ) {
			return '';
		}

		$host_site_path = (string) get_option( 'intelligence_host_site_path', '' );
		return '' !== $host_site_path ? rtrim( self::normalize_path_separators( $host_site_path ), '/' ) : '';
	}

	/**
	 * Whether a path is absolute on Unix or Windows.
	 *
	 * @param string $path Path.
	 * @return bool
	 */
	private static function is_absolute_path( string $path ): bool {
		return str_starts_with( $path, '/' ) || (bool) preg_match( '/^[A-Za-z]:[\\\\\/]/', $path );
	}

	/**
	 * Normalize directory separators for host/runtime prefix checks.
	 *
	 * @param string $path Path.
	 * @return string
	 */
	private static function normalize_path_separators( string $path ): string {
		return str_replace( '\\', '/', $path );
	}
}
