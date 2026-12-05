<?php
/**
 * Intelligence Section Registration
 *
 * Registers the intelligence section in AGENTS.md via Data Machine's
 * SectionRegistry composable file API.
 *
 * @package Intelligence
 * @since   0.4.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! function_exists( 'datamachine_agents_md_enabled' ) || ! datamachine_agents_md_enabled() ) {
	return;
}

if ( ! class_exists( '\DataMachine\Engine\AI\SectionRegistry' ) ) {
	return;
}

\DataMachine\Engine\AI\SectionRegistry::register( 'AGENTS.md', 'intelligence', 5, function ( array $context = array() ) {
	$intelligence_cmd = intelligence_wp_cli_command_prefix() . ' intelligence';

	// Translate compose context agent_id → slug when present so the sources
	// snapshot matches the target agent. Empty falls through to
	// Intelligence_Config::resolve_slug() auto-resolution (first intelligence_kit agent).
	$agent_slug = '';
	if ( ! empty( $context['agent_id'] ) ) {
		$db          = apply_filters( 'dm_db', array() );
		$agents_repo = is_array( $db ) ? ( $db['agents'] ?? null ) : null;
		if ( is_object( $agents_repo ) && method_exists( $agents_repo, 'get_agent' ) ) {
			$agent = $agents_repo->get_agent( (int) $context['agent_id'] );
			if ( is_array( $agent ) && ! empty( $agent['agent_slug'] ) ) {
				$agent_slug = (string) $agent['agent_slug'];
			}
		}
	}

	$lines = array(
		'## Intelligence',
		'',
		'Intelligence owns work context, federated retrieval, and long-term knowledge on top of Data Machine.',
		'',
		'**Default routing**',
		"- Find relevant context across configured sources: `{$intelligence_cmd} search <query>`",
		"- Hydrate full content from returned refs: `{$intelligence_cmd} read <ref>`",
		"- Diagnose expected source coverage or availability: `{$intelligence_cmd} sources doctor`",
		"- Search or maintain durable structured knowledge: `{$intelligence_cmd} wiki --help`",
		"- Use low-level provider plumbing only when needed: `{$intelligence_cmd} mcp --help`",
		'',
		'**Knowledge policy**',
		'Use `search` and `read` before relying on assumptions. Keep structured or cross-session knowledge in the wiki. When a search looks empty, run `sources doctor` to distinguish absence from a provider problem. Prefer `search`, `read`, and `sources` for retrieval; `mcp` is low-level plumbing.',
		'',
		'**Discovery**',
		"Use `{$intelligence_cmd} --help` and `{$intelligence_cmd} <command> --help` for the live CLI contract. Intelligence verbs are also available as MCP tools and through REST (`/intelligence/v1/`).",
	);

	// Live configured-subscriptions snapshot so external runtimes (Claude Code,
	// OpenCode, Studio Code) see what DM-internal AI steps see via
	// SourcesDirective. Skipped silently when no subscriptions are configured.
	if ( class_exists( '\Intelligence_Sources' )
		&& function_exists( 'intelligence_format_subscription' )
	) {
		$subscriptions = \Intelligence_Sources::configured_subscriptions( $agent_slug );
		if ( ! empty( $subscriptions ) ) {
			$grouped = array();
			foreach ( $subscriptions as $sub ) {
				$grouped[ $sub['provider'] ][] = $sub;
			}

			$lines[] = '';
			$lines[] = '### Configured Source Subscriptions';
			$lines[] = '';
			$lines[] = 'These persisted subscriptions describe intended coverage, not current availability. Use `sources list` and `sources doctor` for live diagnostics.';
			foreach ( $grouped as $provider => $subs ) {
				$label     = \Intelligence_Sources::label_for( $provider );
				$formatted = array_map(
					static function ( array $sub ): string {
						return intelligence_format_subscription( $sub['type'], $sub['target'] );
					},
					$subs
				);
				$lines[]   = "- **{$label}:** " . implode( ', ', $formatted );
			}
		}
	}

	return implode( "\n", $lines );
}, array(
	'label'       => 'Intelligence',
	'description' => 'Personal intelligence layer.',
	'owner'       => 'intelligence',
	'freshness'   => 'snapshot',
	'conditions'  => 'Registered when Data Machine SectionRegistry is available; '
		. 'configured sources are included only when Intelligence source subscriptions exist for the composed agent.',
) );
