<?php
/**
 * Intelligence Environment Detection
 *
 * Platform checks and fail-closed extension hooks for host capabilities.
 *
 * @package Intelligence
 * @since   0.6.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Environment {

	/**
	 * Detect WordPress Studio environment.
	 *
	 * Studio sites run PHP via WASM and ship with the SQLite database
	 * drop-in plus a `database/.ht.sqlite` file. This pair is a reliable
	 * Studio indicator that does not depend on env vars (which may not
	 * propagate through the WASM boundary).
	 *
	 * Used by the WP-CLI command prefix filter — Studio's `studio wp`
	 * wrapper differs from a standalone `wp` binary.
	 *
	 * @since 1.0.0
	 *
	 * @return bool True if running inside Studio.
	 */
	public static function is_studio(): bool {
		return file_exists( ABSPATH . 'wp-content/db.php' )
			&& file_exists( ABSPATH . 'wp-content/database/.ht.sqlite' );
	}

	/**
	 * Whether an integration provides usable host shell execution.
	 */
	public static function has_shell(): bool {
		/**
		 * Filters host shell availability for Intelligence integrations.
		 *
		 * @param bool $available Whether shell execution is available.
		 */
		return (bool) apply_filters( 'intelligence_host_has_shell', false );
	}

	/**
	 * Whether an integration permits writes to the WordPress content directory.
	 */
	public static function has_writable_content_directory(): bool {
		/**
		 * Filters writable content-directory availability for Intelligence integrations.
		 *
		 * @param bool $available Whether the content directory is writable.
		 */
		return (bool) apply_filters( 'intelligence_host_has_writable_content_directory', false );
	}
}
