<?php
/** Function shims for the isolated WP-CLI command-dispatch fixture. */

function add_action( string $hook, $callback, int $priority = 10 ): void {
	unset( $hook, $callback, $priority );
}

// WP-CLI registers a filesystem_method filter right after loading the
// WordPress bootstrap, so the isolated runtime must provide add_filter().
function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
	unset( $hook, $callback, $priority, $accepted_args );
	return true;
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function wp_json_encode( $value, int $flags = 0 ): string {
	return (string) json_encode( $value, $flags ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- This fixture defines wp_json_encode() itself for an isolated runtime.
}

function intelligence_wp_cli_command_prefix(): string {
	return (string) getenv( 'INTELLIGENCE_WP_CLI_PREFIX' );
}
