<?php
/**
 * Intelligence — WP-CLI Registration
 *
 * Registers the `wp intelligence` command namespace. Each subcommand
 * delegates to the corresponding ability, keeping CLI as a thin surface.
 *
 * @package Intelligence\Cli
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) ) {
	return;
}

require_once __DIR__ . '/class-intelligence-cli-user-context.php';
require_once __DIR__ . '/class-intelligence-command.php';
require_once __DIR__ . '/class-intelligence-wiki-command.php';
require_once __DIR__ . '/class-intelligence-wiki-brain-command.php';
require_once __DIR__ . '/class-intelligence-wiki-graph-command.php';
require_once __DIR__ . '/class-intelligence-youtube-command.php';
require_once __DIR__ . '/class-intelligence-mcp-command.php';

$intelligence_cli_command_options = array(
	'before_invoke' => array( 'Intelligence_CLI_User_Context', 'establish' ),
);
WP_CLI::add_command( 'intelligence', 'Intelligence_Command', $intelligence_cli_command_options );
WP_CLI::add_command( 'intelligence wiki', 'Intelligence_Wiki_Command', $intelligence_cli_command_options );
WP_CLI::add_command( 'intelligence wiki brain', 'Intelligence_Wiki_Brain_Command', $intelligence_cli_command_options );
WP_CLI::add_command( 'intelligence wiki graph', 'Intelligence_Wiki_Graph_Command', $intelligence_cli_command_options );
WP_CLI::add_command( 'intelligence youtube', 'Intelligence_YouTube_Command', $intelligence_cli_command_options );
WP_CLI::add_command( 'intelligence mcp', 'Intelligence_MCP_Command', $intelligence_cli_command_options );

/**
 * Re-register `intelligence config` with a dynamic synopsis.
 *
 * The class-method docblock for `Intelligence_Command::config()` can only
 * enumerate a static list of flags, which loses any filter-registered
 * config key (e.g. `wiki_default_status` added via
 * `intelligence_config_string_keys`). WP-CLI's argument parser rejects
 * unknown flags *before* the subcommand runs, so the existing runtime
 * loop over `allowed_string_keys()` never gets a chance to see them.
 *
 * Registering `intelligence config` as a dedicated leaf command with a
 * `synopsis` override lets us build the flag list from the live
 * allow-list. The registration runs on `plugins_loaded` at priority 25 —
 * after `intelligence_bootstrap` (priority 20) has loaded all ability
 * classes and their filter registrations — so the allow-list is stable
 * before the synopsis is rendered. This re-registration replaces the
 * docblock-derived subcommand registered via `Intelligence_Command`
 * above.
 */
add_action( 'plugins_loaded', 'intelligence_cli_register_config_command', 25 );

function intelligence_cli_register_config_command(): void {
	// Skip if the ability isn't loaded for some reason — safer to fall
	// back to the (partial) docblock synopsis than fatal the CLI.
	if ( ! class_exists( 'Intelligence_UpdateConfigAbility' ) ) {
		return;
	}

	WP_CLI::add_command(
		'intelligence config',
		function ( $args, $assoc_args ) {
			( new Intelligence_Command() )->config( $args, $assoc_args );
		},
		array(
			'synopsis'      => intelligence_cli_config_synopsis(),
			'before_invoke' => array( 'Intelligence_CLI_User_Context', 'establish' ),
		)
	);
}

/**
 * Build the synopsis for `wp intelligence config` from the live
 * UpdateConfigAbility allow-list.
 *
 * Iterates `allowed_string_keys()` / `allowed_object_keys()` /
 * `allowed_array_keys()` at registration time so every filter-registered
 * key becomes a real `--key=<value>` flag in the synopsis — reachable
 * from `wp help` and accepted by the argument parser.
 *
 * @return array WP-CLI synopsis array.
 */
function intelligence_cli_config_synopsis(): array {
	$synopsis = array(
		array(
			'name'        => 'action',
			'type'        => 'positional',
			'description' => 'Action to perform: get (default) or set.',
			'optional'    => true,
			'default'     => 'get',
			'options'     => array( 'get', 'set' ),
		),
	);

	foreach ( Intelligence_UpdateConfigAbility::allowed_string_keys() as $key ) {
		$synopsis[] = array(
			'name'        => $key,
			'type'        => 'assoc',
			'description' => "Set the `{$key}` config value (set only).",
			'optional'    => true,
		);
	}

	foreach ( Intelligence_UpdateConfigAbility::allowed_object_keys() as $key ) {
		$synopsis[] = array(
			'name'        => $key,
			'type'        => 'assoc',
			'description' => "Object config value for `{$key}`, as a JSON string (set only). Recursively sanitized.",
			'optional'    => true,
		);
	}

	// `--context-server` / `--context-server-key` add or replace one named
	// server inside the existing `context_servers` object, leaving the other
	// servers untouched. See Intelligence_Command::config().
	$synopsis[] = array(
		'name'        => 'context-server',
		'type'        => 'assoc',
		'description' => 'Context server config as JSON object (set only). Merged into context_servers under --context-server-key.',
		'optional'    => true,
	);
	$synopsis[] = array(
		'name'        => 'context-server-key',
		'type'        => 'assoc',
		'description' => 'Named key for the context server (e.g. "example"). Defaults to "default". Used with --context-server.',
		'optional'    => true,
	);

	$synopsis[] = array(
		'name'        => 'agent',
		'type'        => 'assoc',
		'description' => 'Agent slug. Auto-resolved if not specified.',
		'optional'    => true,
	);
	$synopsis[] = array(
		'name'        => 'format',
		'type'        => 'assoc',
		'description' => 'Output format.',
		'optional'    => true,
		'default'     => 'table',
		'options'     => array( 'table', 'json' ),
	);
	$synopsis[] = array(
		'name'        => 'reveal',
		'type'        => 'flag',
		'description' => 'Print stored credentials (headers, env, proxy and URL credentials) instead of redacting them.',
		'optional'    => true,
	);

	return $synopsis;
}
