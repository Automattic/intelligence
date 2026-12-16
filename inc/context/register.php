<?php
/**
 * Intelligence — Source Subscriptions Context
 *
 * Content generation and formatting for intelligence source subscriptions.
 * Consumed at runtime by SourcesDirective (priority 22) which injects
 * directly from DB config — no intermediate file needed.
 *
 * @package Intelligence\Context
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Generate source-subscription content from typed subscriptions.
 *
 * Groups subscriptions by provider and formats each entry
 * based on its type: #channel, @user, "keyword", target (type).
 *
 * @since 1.0.0
 *
 * @return string Markdown content.
 */
function intelligence_generate_sources_content( string $agent_slug = '' ): string {
	$subscriptions = Intelligence_Sources::configured_subscriptions( $agent_slug );

	$lines            = array();
	$lines[]          = '# Source Subscriptions';
	$lines[]          = '';
	$intelligence_cmd = intelligence_wp_cli_command_prefix() . ' intelligence';
	$lines[]          = "These are persisted scoped subscriptions, not the full set of available search/read sources. Use `{$intelligence_cmd} sources list` for the full source inventory, including local lanes, abilities, and MCP-backed providers.";

	if ( empty( $subscriptions ) ) {
		$lines[] = '';
		$lines[] = 'No source subscriptions configured.';
		return implode( "\n", $lines );
	}

	$grouped = array();
	foreach ( $subscriptions as $sub ) {
		$provider = $sub['provider'];
		if ( ! isset( $grouped[ $provider ] ) ) {
			$grouped[ $provider ] = array();
		}
		$grouped[ $provider ][] = $sub;
	}

	foreach ( $grouped as $provider => $subs ) {
		$label   = Intelligence_Sources::label_for( $provider );
		$lines[] = '';
		$lines[] = "## {$label}";

		foreach ( $subs as $sub ) {
			$lines[] = '- ' . intelligence_format_subscription( $sub['type'], $sub['target'] );
		}
	}

	return implode( "\n", $lines );
}

/**
 * Format a single subscription entry for display.
 *
 * @since 1.0.0
 *
 * @param string $type   Subscription type (channel, user, keyword, blog, repo).
 * @param string $target Target identifier.
 * @return string Formatted entry.
 */
function intelligence_format_subscription( string $type, string $target ): string {
	if ( class_exists( 'Intelligence_Config_Values' ) ) {
		$type   = Intelligence_Config_Values::slug( $type );
		$target = Intelligence_Config_Values::target( $target );
		if ( '' === $type || '' === $target ) {
			return '(invalid subscription)';
		}
	}

	$formatters = apply_filters( 'intelligence_subscription_formatters', array(
		'channel' => fn( string $t ) => "#{$t} (channel)",
		'user'    => fn( string $t ) => "@{$t} (user)",
		'keyword' => fn( string $t ) => "\"{$t}\" (keyword)",
		'blog'    => fn( string $t ) => "{$t} (blog)",
		'repo'    => fn( string $t ) => "{$t} (repo)",
	) );

	if ( isset( $formatters[ $type ] ) && is_callable( $formatters[ $type ] ) ) {
		return call_user_func( $formatters[ $type ], $target );
	}

	return "{$target} ({$type})";
}
