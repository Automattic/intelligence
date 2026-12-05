<?php
/**
 * Smoke tests for concise Intelligence routing in generated AGENTS.md.
 *
 * @package Intelligence\Tests
 */

$assertions = 0;
$GLOBALS['intelligence_agents_section_command'] = 'wp';

function intelligence_agents_section_assert( bool $condition, string $message ): void {
	global $assertions;
	++$assertions;
	if ( ! $condition ) {
		fwrite( STDERR, "Assertion failed: {$message}\n" );
		exit( 1 );
	}
}

$plugin_dir = dirname( __DIR__, 2 ) . '/';

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', sys_get_temp_dir() . '/' );
}
if ( ! defined( 'INTELLIGENCE_PLUGIN_DIR' ) ) {
	define( 'INTELLIGENCE_PLUGIN_DIR', $plugin_dir );
}

function apply_filters( $tag, $value ) {
	if ( 'dm_db' === $tag ) {
		return array(
			'agents' => new class() {
				public function get_agent( int $agent_id ): array {
					return 7 === $agent_id ? array( 'agent_slug' => 'targeted-agent' ) : array();
				}
			},
		);
	}
	return $value;
}
function datamachine_agents_md_enabled(): bool {
	return true;
}
function intelligence_wp_cli_command_prefix(): string {
	return $GLOBALS['intelligence_agents_section_command'];
}
function intelligence_format_subscription( string $type, string $target ): string {
	return "{$target} ({$type})";
}

final class Intelligence_Sources {
	public static array $subscriptions = array(
		array( 'provider' => 'slack', 'type' => 'channel', 'target' => '#team-updates' ),
		array( 'provider' => 'slack', 'type' => 'channel', 'target' => '#example-channel' ),
	);
	public static string $last_agent_slug = '';

	public static function configured_subscriptions( string $agent_slug ): array {
		self::$last_agent_slug = $agent_slug;
		return self::$subscriptions;
	}

	public static function label_for( string $provider ): string {
		return 'slack' === $provider ? 'Slack' : $provider;
	}
}

if ( ! class_exists( '\DataMachine\Engine\AI\SectionRegistry' ) ) {
	eval(
		'namespace DataMachine\Engine\AI; class SectionRegistry {'
		. ' public static $section;'
		. ' public static function register( $file, $name, $priority, $callback, $meta ) {'
		. ' self::$section = compact("file", "name", "priority", "callback", "meta");'
		. ' }'
		. ' }'
	);
}

require_once $plugin_dir . 'inc/sections/register.php';

$section = \DataMachine\Engine\AI\SectionRegistry::$section;
intelligence_agents_section_assert( is_array( $section ), 'section was registered' );
intelligence_agents_section_assert( 5 === $section['priority'], 'section uses early priority 5' );
intelligence_agents_section_assert( 'intelligence' === $section['name'], 'section slug remains intelligence' );
intelligence_agents_section_assert( 'intelligence' === $section['meta']['owner'], 'section owner remains Intelligence' );

$rendered = (string) call_user_func( $section['callback'], array() );
intelligence_agents_section_assert( str_starts_with( $rendered, '## Intelligence' ), 'section has Intelligence heading' );
intelligence_agents_section_assert( str_contains( $rendered, '**Default routing**' ), 'default routing is present' );
intelligence_agents_section_assert( str_contains( $rendered, '`wp intelligence search <query>`' ), 'search route uses the environment-aware WP-CLI prefix' );
intelligence_agents_section_assert( str_contains( $rendered, '`wp intelligence read <ref>`' ), 'read route uses the environment-aware WP-CLI prefix' );
intelligence_agents_section_assert( str_contains( $rendered, '`wp intelligence sources doctor`' ), 'sources doctor route uses the environment-aware WP-CLI prefix' );
intelligence_agents_section_assert( str_contains( $rendered, '`wp intelligence wiki --help`' ), 'wiki route uses the environment-aware WP-CLI prefix' );
intelligence_agents_section_assert( str_contains( $rendered, '`wp intelligence mcp --help`' ), 'MCP route uses the environment-aware WP-CLI prefix' );
intelligence_agents_section_assert( str_contains( $rendered, '**Knowledge policy**' ), 'knowledge policy is present' );
intelligence_agents_section_assert( str_contains( $rendered, 'Use `search` and `read` before relying on assumptions' ), 'retrieval precedes assumption' );
intelligence_agents_section_assert( str_contains( $rendered, 'Keep structured or cross-session knowledge in the wiki' ), 'durable knowledge belongs in the wiki' );
intelligence_agents_section_assert( str_contains( $rendered, 'When a search looks empty, run `sources doctor`' ), 'empty search routes to source diagnosis' );
intelligence_agents_section_assert( str_contains( $rendered, '`mcp` is low-level plumbing' ), 'mcp is positioned as plumbing rather than a retrieval route' );
intelligence_agents_section_assert( str_contains( $rendered, '`wp intelligence --help`' ), 'live CLI discovery uses the environment-aware WP-CLI prefix' );
intelligence_agents_section_assert( str_contains( $rendered, '`/intelligence/v1/`' ), 'REST discovery is present' );

intelligence_agents_section_assert( str_contains( $rendered, '### Configured Source Subscriptions' ), 'configured subscriptions are present' );
intelligence_agents_section_assert( str_contains( $rendered, '- **Slack:** #team-updates (channel), #example-channel (channel)' ), 'subscriptions render compactly by provider' );
intelligence_agents_section_assert( ! str_contains( $rendered, '#### Slack' ), 'subscriptions do not add provider subheadings' );
intelligence_agents_section_assert( '' === Intelligence_Sources::$last_agent_slug, 'default composition uses automatic agent resolution' );

Intelligence_Sources::$subscriptions = array();
$without_subscriptions = (string) call_user_func( $section['callback'], array() );
intelligence_agents_section_assert( ! str_contains( $without_subscriptions, 'Configured Source Subscriptions' ), 'empty subscriptions omit the snapshot section' );

Intelligence_Sources::$subscriptions = array(
	array( 'provider' => 'slack', 'type' => 'channel', 'target' => '#targeted' ),
);
$targeted = (string) call_user_func( $section['callback'], array( 'agent_id' => 7 ) );
intelligence_agents_section_assert( 'targeted-agent' === Intelligence_Sources::$last_agent_slug, 'agent_id resolves the targeted agent slug' );
intelligence_agents_section_assert( str_contains( $targeted, '- **Slack:** #targeted (channel)' ), 'targeted agent subscriptions render' );

foreach ( array( 'wiki append', 'youtube channel' ) as $exhaustive_command ) {
	intelligence_agents_section_assert(
		! str_contains( $rendered, "`wp intelligence {$exhaustive_command}`" ),
		"exhaustive command `{$exhaustive_command}` is not injected"
	);
}

$GLOBALS['intelligence_agents_section_command'] = "wp --url='https://studio.example.com/'";
$routed = (string) call_user_func( $section['callback'], array() );
intelligence_agents_section_assert(
	7 === substr_count( $routed, "`wp --url='https://studio.example.com/' intelligence" ),
	'every emitted Intelligence command uses the owning subsite prefix'
);

echo "AGENTS.md Intelligence routing smoke passed ({$assertions} assertions).\n";
