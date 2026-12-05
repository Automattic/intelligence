<?php
/**
 * Smoke tests for generated guidance WP-CLI command prefix resolution.
 *
 * @package Intelligence\Tests
 */

$runtime_root = sys_get_temp_dir() . '/intelligence-wp-cli-prefix-' . uniqid();
mkdir( $runtime_root . '/wp-content/database', 0777, true );

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $runtime_root . '/' );
}
if ( ! defined( 'INTELLIGENCE_PLUGIN_DIR' ) ) {
	define( 'INTELLIGENCE_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );
}

$GLOBALS['intelligence_prefix_filters'] = array();
$GLOBALS['intelligence_prefix_multisite'] = false;
$GLOBALS['intelligence_prefix_main_site'] = true;
$GLOBALS['intelligence_prefix_blog_id']   = 1;
$GLOBALS['intelligence_prefix_home_url']  = 'https://example.com/';

function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['intelligence_prefix_filters'][ $hook ][] = $callback;
}

function apply_filters( string $hook, $value, ...$args ) {
	foreach ( $GLOBALS['intelligence_prefix_filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value, ...$args );
	}

	return $value;
}

function is_multisite(): bool {
	return $GLOBALS['intelligence_prefix_multisite'];
}

function is_main_site(): bool {
	return $GLOBALS['intelligence_prefix_main_site'];
}

function get_current_blog_id(): int {
	return $GLOBALS['intelligence_prefix_blog_id'];
}

function get_home_url( int $blog_id, string $path = '' ): string {
	$url = $GLOBALS['intelligence_prefix_home_url'];
	if ( $path ) {
		$url = rtrim( $url, '/' ) . '/' . ltrim( $path, '/' );
	}

	return apply_filters( 'home_url', $url, $path, null, $blog_id );
}

function intelligence_prefix_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Assertion failed: {$message}\n" );
		exit( 1 );
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-environment.php';
require_once dirname( __DIR__, 2 ) . '/inc/sections/environment.php';

$expected_base = 'wp';
if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
	$expected_base .= ' --allow-root';
}
$expected_base .= ' --path=' . rtrim( ABSPATH, '/' );

intelligence_prefix_assert( $expected_base === intelligence_wp_cli_command_prefix(), 'single-site prefix remains unchanged' );

$GLOBALS['intelligence_prefix_multisite'] = true;
intelligence_prefix_assert( $expected_base === intelligence_wp_cli_command_prefix(), 'multisite main-site prefix remains unchanged' );

$GLOBALS['intelligence_prefix_main_site'] = false;
$GLOBALS['intelligence_prefix_blog_id']   = 2;
$GLOBALS['intelligence_prefix_home_url']  = 'https://studio.example.com';
intelligence_prefix_assert(
	$expected_base . " --url='https://studio.example.com/'" === intelligence_wp_cli_command_prefix(),
	'non-main subdomain site uses its canonical home URL'
);

$GLOBALS['intelligence_prefix_blog_id']  = 3;
$GLOBALS['intelligence_prefix_home_url'] = 'https://example.com/team';
intelligence_prefix_assert(
	$expected_base . " --url='https://example.com/team/'" === intelligence_wp_cli_command_prefix(),
	'subdirectory site preserves its path in the target URL'
);

add_filter(
	'home_url',
	static function ( string $url ): string {
		return str_replace( 'example.com/team', 'mapped.example.net/knowledge', $url );
	}
);
intelligence_prefix_assert(
	$expected_base . " --url='https://mapped.example.net/knowledge/'" === intelligence_wp_cli_command_prefix(),
	'WordPress home URL filters can override the canonical site target'
);

file_put_contents( $runtime_root . '/wp-content/db.php', '<?php // db drop-in stub' );
file_put_contents( $runtime_root . '/wp-content/database/.ht.sqlite', '' );
intelligence_prefix_assert( 'studio wp' === intelligence_wp_cli_command_prefix(), 'Studio runtime does not receive unsupported host flags' );
unlink( $runtime_root . '/wp-content/db.php' );
unlink( $runtime_root . '/wp-content/database/.ht.sqlite' );

$GLOBALS['intelligence_prefix_main_site'] = true;
intelligence_prefix_assert(
	! function_exists( 'posix_geteuid' ) || 0 !== posix_geteuid() || str_contains( intelligence_wp_cli_command_prefix(), '--allow-root' ),
	'root execution retains the allow-root flag'
);

$GLOBALS['intelligence_prefix_main_site'] = false;
$datamachine_input = '';
add_filter(
	'datamachine_wp_cli_cmd',
	static function ( string $wp_cli_cmd ) use ( &$datamachine_input ): string {
		$datamachine_input = $wp_cli_cmd;
		return 'host wp';
	}
);
intelligence_prefix_assert( 'host wp' === intelligence_wp_cli_command_prefix(), 'Data Machine host prefix overrides remain supported' );
intelligence_prefix_assert(
	$expected_base . " --url='https://mapped.example.net/knowledge/'" === $datamachine_input,
	'Data Machine host filters receive the site-targeted default command'
);

add_filter(
	'intelligence_wp_cli_cmd',
	static function ( string $wp_cli_cmd ): string {
		return $wp_cli_cmd . ' --intelligence-host';
	}
);
intelligence_prefix_assert( 'host wp --intelligence-host' === intelligence_wp_cli_command_prefix(), 'Intelligence-specific host overrides run last' );

$context_source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/inc/context/register.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Host smoke reads source text outside a WP runtime.
$search_source  = (string) file_get_contents( dirname( __DIR__, 2 ) . '/inc/search/class-intelligence-search-remote.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Host smoke reads source text outside a WP runtime.

intelligence_prefix_assert( str_contains( $context_source, "intelligence_wp_cli_command_prefix() . ' intelligence'" ), 'source-subscription context uses the shared WP-CLI command prefix' );
intelligence_prefix_assert( str_contains( $search_source, "intelligence_wp_cli_command_prefix() . ' intelligence'" ), 'provider diagnostics use the shared WP-CLI command prefix' );
intelligence_prefix_assert( ! str_contains( $context_source, 'Use `wp intelligence sources list`' ), 'source-subscription context no longer hardcodes bare wp' );
intelligence_prefix_assert( ! str_contains( $search_source, "'wp intelligence sources doctor --tools'" ), 'provider diagnostic next steps no longer hardcode bare wp' );

echo "WP-CLI command prefix smoke passed.\n";
