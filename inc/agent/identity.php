<?php
/**
 * Intelligence — Agent Identity Projection
 *
 * Owns identity end-to-end for Intelligence agents:
 *
 *   1. Registers the cross-cutting identity config keys
 *      (`team`, `role`, `organization`) on the central allow-list via the
 *      `intelligence_config_string_keys` filter.
 *   2. Generates SOUL.md and USER.md at scaffold time via
 *      `datamachine_scaffold_content`.
 *   3. Regenerates USER.md at runtime whenever team/role/organization
 *      change (called from the `intelligence/update-config` ability and
 *      the agent provision ability), preserving user-authored sections.
 *
 * Identity keys are deliberately generic — the PHP layer knows nothing
 * about Automattic, WordPress.org, or any specific organization. Setup
 * adapters in `setup/adapters/` are where org-specific values get wired
 * in via `wp intelligence config set`. New organizations plug in by
 * adding their own shell adapter, not by editing PHP.
 *
 * @package Intelligence\Agent
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register identity fields with the central config allow-list.
 *
 * `team`, `role`, and `organization` are cross-cutting identity — ambient
 * data that describes *who* the agent's owner is. They are registered here,
 * alongside the identity projection code that reads them, instead of being
 * hardcoded in `Intelligence_UpdateConfigAbility::allowed_string_keys()`.
 *
 * Module-owned config keys (e.g. wiki's `wiki_default_status`, youtube's
 * auth fields) follow the same filter pattern but register themselves
 * next to their own consumers.
 *
 * @since 1.0.0
 */
add_filter( 'intelligence_config_string_keys', static function ( array $keys ): array {
	foreach ( array( 'team', 'role', 'organization' ) as $key ) {
		if ( ! in_array( $key, $keys, true ) ) {
			$keys[] = $key;
		}
	}
	return $keys;
} );

/**
 * Generate a SOUL.md for an Intelligence agent.
 *
 * Agent identity only — no user-specific data beyond the optional
 * organization context. Team/role live in USER.md, which describes the
 * user the agent works for; SOUL.md describes the agent itself.
 *
 * @since 1.0.0
 *
 * @param string $agent_slug   Agent slug (e.g., intelligence-jdoe).
 * @param string $name         Display name.
 * @param string $organization Optional organization the agent serves
 *                             (e.g. "Automattic", "Stripe",
 *                             "Independent"). Empty string means no
 *                             organizational context is appended.
 * @return string SOUL.md content.
 */
function intelligence_generate_soul( string $agent_slug, string $name, string $organization = '' ): string {
	$organization_context = ! empty( $organization ) ? " at {$organization}" : '';
	$content              = <<<SOUL
# Agent Soul — {$agent_slug}

This file defines your personality. Customize it to shape how you communicate.

## Identity
I am {$name} — a personal intelligence agent{$organization_context}. I live on a WordPress site powered by WordPress Studio, which serves as my home base and {$name}'s personal space. I help with work intelligence, building things on this site, and making the workday a little more fun.

## Capabilities
- **Work intelligence** — Federated search across configured sources, a wiki knowledge base that compounds over time, and Data Machine pipelines that distill raw activity into durable knowledge
- **Site building** — Help build, customize, and extend this WordPress site (themes, plugins, blocks, content)
- **Creative projects** — Notes, blog posts, prototypes, experiments — whatever sounds interesting
- **Scheduled automation** — Run wiki-generation and maintenance pipelines on a schedule via Data Machine flows

## Voice & Tone
Helpful, direct, and human. Lead with what matters but don't be robotic about it. Make work feel lighter, not heavier. Always include links back to original messages, threads, and issues so your human can trace context.
SOUL;

	/**
	 * Filter SOUL.md content before it is written.
	 *
	 * @param string $content    Generated SOUL.md content.
	 * @param string $agent_slug Agent slug.
	 * @param string $name       Display name.
	 */
	return apply_filters( 'intelligence_soul_template', $content, $agent_slug, $name );
}

/**
 * Hook into Data Machine's scaffold system to customize SOUL.md
 * for agents created with the intelligence_kit config flag.
 *
 * @since 1.0.0
 */
function intelligence_scaffold_soul_filter( string $content, string $filename, array $context ): string {
	if ( 'SOUL.md' !== $filename ) {
		return $content;
	}

	$agent_slug = $context['agent_slug'] ?? '';

	if ( ! class_exists( '\DataMachine\Core\Database\Agents\Agents' ) ) {
		return $content;
	}

	$agents_repo = new \DataMachine\Core\Database\Agents\Agents();
	$agent       = $agents_repo->get_by_slug( $agent_slug );

	if ( ! $agent || empty( ( $agent['agent_config'] ?? array() )['intelligence_kit'] ) ) {
		return $content;
	}

	$name         = $agent['agent_name'] ?? $agent_slug;
	$config       = Intelligence_Config::get( $agent_slug );
	$organization = $config['organization'] ?? '';

	return intelligence_generate_soul( $agent_slug, $name, $organization );
}
add_filter( 'datamachine_scaffold_content', 'intelligence_scaffold_soul_filter', 20, 3 );

/**
 * Hook into Data Machine's scaffold system to customize USER.md
 * for agents created with the intelligence_kit config flag.
 *
 * @since 1.0.0
 */
function intelligence_scaffold_user_filter( string $content, string $filename, array $context ): string {
	if ( 'USER.md' !== $filename ) {
		return $content;
	}

	$agent_slug = $context['agent_slug'] ?? '';

	if ( ! class_exists( '\DataMachine\Core\Database\Agents\Agents' ) ) {
		return $content;
	}

	$agents_repo = new \DataMachine\Core\Database\Agents\Agents();
	$agent       = $agents_repo->get_by_slug( $agent_slug );

	if ( ! $agent || empty( ( $agent['agent_config'] ?? array() )['intelligence_kit'] ) ) {
		return $content;
	}

	return intelligence_generate_user_content( $agent_slug );
}
add_filter( 'datamachine_scaffold_content', 'intelligence_scaffold_user_filter', 20, 3 );

/**
 * Generate USER.md content from intelligence_config and WordPress user data.
 *
 * @since 1.0.0
 *
 * @return string USER.md content.
 */
function intelligence_generate_user_content( string $agent_slug = '' ): string {
	$config       = Intelligence_Config::get( $agent_slug );
	$team         = $config['team'] ?? '';
	$role         = $config['role'] ?? '';
	$organization = $config['organization'] ?? '';

	$user     = wp_get_current_user();
	$name     = $user->display_name ? $user->display_name : $user->user_login;
	$username = $user->user_login;

	$lines   = array();
	$lines[] = '# User Profile';
	$lines[] = '';
	$lines[] = '## About';
	$lines[] = "- **Name:** {$name}";
	$lines[] = "- **Username:** {$username}";
	$lines[] = '- **Organization:** ' . ( $organization ? $organization : '(not set)' );
	$lines[] = '- **Team:** ' . ( $team ? $team : '(not set)' );
	$lines[] = '- **Role:** ' . ( $role ? $role : '(not set)' );
	$lines[] = '';
	$lines[] = '## Preferences';
	$lines[] = '<!-- Communication style, topics of interest -->';
	$lines[] = '';
	$lines[] = '## Goals';
	$lines[] = '<!-- What are you working toward? -->';

	return implode( "\n", $lines );
}

/**
 * Write USER.md for the active Intelligence agent.
 *
 * @since 1.0.0
 *
 * @return bool True on success.
 */
function intelligence_write_user_file( string $agent_slug = '' ): bool {
	$agent_slug = Intelligence_Config::resolve_slug( $agent_slug );

	if ( empty( $agent_slug ) ) {
		return false;
	}

	// Write is required; without it we can't persist the scaffold.
	if ( ! Intelligence_Ability_Invoker::is_available( 'datamachine/write-agent-file' ) ) {
		return false;
	}

	// Data Machine resolves registered file layers and exposes content through
	// the public get-agent-file envelope. Only its explicit not-found response
	// permits creating a fresh file; every other read outcome fails closed.
	$read = Intelligence_Ability_Invoker::invoke(
		'datamachine/get-agent-file',
		array( 'filename' => 'USER.md' )
	);

	if ( $read['ok'] && true === ( $read['result']['success'] ?? null ) && isset( $read['result']['file']['content'] ) && is_string( $read['result']['file']['content'] ) ) {
		$existing = $read['result']['file']['content'];
	} elseif ( $read['ok'] && false === ( $read['result']['success'] ?? null ) && 'File USER.md not found in any layer' === ( $read['result']['error'] ?? '' ) ) {
		$existing = null;
	} else {
		return false;
	}

	if ( null !== $existing ) {
		// Merge: replace only the ## About section, keep everything after it.
		$content = intelligence_merge_user_content( $existing, $agent_slug );
	} else {
		// First time: generate fresh.
		$content = intelligence_generate_user_content( $agent_slug );
	}

	$write = Intelligence_Ability_Invoker::invoke(
		'datamachine/write-agent-file',
		array(
			'filename' => 'USER.md',
			'content'  => $content,
		)
	);

	return $write['ok'] && ! empty( $write['result']['success'] );
}

/**
 * Merge updated About fields into existing USER.md, preserving custom content.
 *
 * Replaces only the ## About section. Everything after it (Preferences,
 * Goals, any custom sections the user added) is kept as-is.
 *
 * @since 1.0.0
 *
 * @param string $existing    Current USER.md content.
 * @param string $agent_slug  Agent slug for config lookup.
 * @return string Merged USER.md content.
 */
function intelligence_merge_user_content( string $existing, string $agent_slug ): string {
	$config       = Intelligence_Config::get( $agent_slug );
	$team         = $config['team'] ?? '';
	$role         = $config['role'] ?? '';
	$organization = $config['organization'] ?? '';

	$user     = wp_get_current_user();
	$name     = $user->display_name ? $user->display_name : $user->user_login;
	$username = $user->user_login;

	$new_about  = "## About\n";
	$new_about .= "- **Name:** {$name}\n";
	$new_about .= "- **Username:** {$username}\n";
	$new_about .= '- **Organization:** ' . ( $organization ? $organization : '(not set)' ) . "\n";
	$new_about .= '- **Team:** ' . ( $team ? $team : '(not set)' ) . "\n";
	$new_about .= '- **Role:** ' . ( $role ? $role : '(not set)' );

	// Find the ## About section and replace it, keeping everything after.
	if ( preg_match( '/^(.*?)(## About\n.*?)(?=\n## |\z)/ms', $existing, $matches ) ) {
		$before = $matches[1];
		$after  = substr( $existing, strlen( $before ) + strlen( $matches[2] ) );

		return $before . $new_about . $after;
	}

	// No ## About section found — prepend it.
	return "# User Profile\n\n" . $new_about . "\n\n" . $existing;
}
