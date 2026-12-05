<?php
/**
 * Intelligence Environment Section
 *
 * Hooks into Data Machine's filterable WP-CLI command prefix to provide
 * the correct command for environment-specific runtimes (e.g. Studio).
 *
 * Studio detection lives in `Intelligence_Environment::is_studio()`;
 * generic host capabilities are supplied through fail-closed Intelligence
 * extension hooks. This file maps detected environments to filter decisions.
 *
 * @package Intelligence
 * @since   0.4.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolve the WP-CLI command prefix for generated guidance.
 *
 * @since 1.0.0
 *
 * @return string Filtered WP-CLI command prefix.
 */
function intelligence_wp_cli_command_prefix(): string {
	$wp_cmd_parts = array( 'wp' );
	if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
		$wp_cmd_parts[] = '--allow-root';
	}

	$abspath = rtrim( ABSPATH, '/' );
	if ( '/var/www/html' !== $abspath ) {
		$wp_cmd_parts[] = '--path=' . $abspath;
	}

	if ( is_multisite() && ! is_main_site() ) {
		$wp_cmd_parts[] = '--url=' . escapeshellarg( get_home_url( get_current_blog_id(), '/' ) );
	}

	$wp_cli_cmd = apply_filters( 'datamachine_wp_cli_cmd', implode( ' ', $wp_cmd_parts ) );

	/**
	 * Filters the WP-CLI command prefix used by Intelligence guidance.
	 *
	 * This runs after Data Machine's environment filter so integrations can
	 * override Intelligence routing without changing unrelated sections.
	 *
	 * @since 1.0.0
	 *
	 * @param string $wp_cli_cmd Filtered WP-CLI command prefix.
	 */
	return apply_filters( 'intelligence_wp_cli_cmd', $wp_cli_cmd );
}

/**
 * Override the WP-CLI command prefix for WordPress Studio environments.
 *
 * Studio sites run PHP via WASM and use the `studio wp` CLI wrapper
 * instead of a standalone `wp` binary.
 *
 * @since 1.0.0
 *
 * @param string $wp_cli_cmd Default WP-CLI command prefix.
 * @return string Filtered command prefix.
 */
add_filter( 'datamachine_wp_cli_cmd', function ( string $wp_cli_cmd ): string {
	if ( Intelligence_Environment::is_studio() ) {
		return 'studio wp';
	}

	return $wp_cli_cmd;
} );
