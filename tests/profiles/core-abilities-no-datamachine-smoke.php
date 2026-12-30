<?php
/**
 * Core Abilities API profile: no Data Machine classes or autoloading.
 *
 * Run with: php tests/profiles/core-abilities-no-datamachine-smoke.php
 *
 * @package Intelligence\Tests
 */

declare(strict_types=1);

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

class WP_Ability {}
class Agent {}
class WP_Error {
	public function __construct( public string $code = '', public string $message = '' ) {}
}
class WP_Post {
	public int $ID = 0;
	public string $post_type = 'wiki';
	public string $post_name = '';
	public string $post_title = '';
	public int $post_parent = 0;
	public string $post_status = 'private';
	public string $post_content = '';
	public string $post_date = '2026-01-01 00:00:00';
	public string $post_modified = '2026-01-01 00:00:00';
	public string $post_excerpt = '';
}

$GLOBALS['intelligence_profile_options'] = array(
	'intelligence_config' => array(
		'agent_slug'    => 'local-agent',
		'subscriptions' => array( array( 'provider' => 'slack', 'type' => 'channel', 'target' => 'core-only' ) ),
	),
);
$GLOBALS['intelligence_profile_posts']   = array();
$GLOBALS['intelligence_profile_autoload'] = array();
$GLOBALS['intelligence_profile_actions']  = array();
$GLOBALS['intelligence_profile_post_type'] = array();

spl_autoload_register(
	static function ( string $class ): void {
		if ( str_starts_with( $class, 'DataMachine\\' ) ) {
			$GLOBALS['intelligence_profile_autoload'][] = $class;
		}
	}
);

function is_multisite(): bool { return false; }
function get_option( string $key, $default = false ) { return $GLOBALS['intelligence_profile_options'][ $key ] ?? $default; }
function update_option( string $key, $value, bool $_autoload = false ): bool { $GLOBALS['intelligence_profile_options'][ $key ] = $value; return true; }
function apply_filters( string $_hook, $value ) { return $value; }
function do_action( string $_hook, ...$_args ): void {}
function sanitize_key( string $value ): string { return strtolower( preg_replace( '/[^a-z0-9_-]/i', '', $value ) ?? '' ); }
function get_post( int $id ) { return $GLOBALS['intelligence_profile_posts'][ $id ] ?? null; }
function get_posts( array $args ): array {
	$matches = array_filter( $GLOBALS['intelligence_profile_posts'], static function ( WP_Post $post ) use ( $args ): bool {
		return $post->post_type === ( $args['post_type'] ?? '' ) && $post->post_name === ( $args['name'] ?? '' ) && $post->post_parent === (int) ( $args['post_parent'] ?? 0 );
	} );
	return 'ids' === ( $args['fields'] ?? '' ) ? array_values( array_map( static fn( WP_Post $post ): int => $post->ID, $matches ) ) : array_values( $matches );
}
function wp_insert_post( array $postarr, bool $_wp_error = false ) {
	if ( empty( $GLOBALS['intelligence_profile_writes_allowed'] ) ) {
		throw new RuntimeException( 'Core profile must not create stubs during read resolution.' );
	}
	$post              = new WP_Post();
	$post->ID          = 100 + count( $GLOBALS['intelligence_profile_posts'] );
	$post->post_name   = (string) ( $postarr['post_name'] ?? '' );
	$post->post_title  = (string) ( $postarr['post_title'] ?? '' );
	$post->post_parent = (int) ( $postarr['post_parent'] ?? 0 );
	$post->post_status = (string) ( $postarr['post_status'] ?? 'publish' );
	$GLOBALS['intelligence_profile_posts'][ $post->ID ] = $post;
	return $post->ID;
}
function wp_slash( $value ) { return $value; }
function sanitize_title( string $value ): string { return strtolower( trim( preg_replace( '/[^a-z0-9]+/i', '-', $value ) ?? '', '-' ) ); }
function esc_url_raw( string $url ): string { return $url; }
function get_post_stati( array $_args = array() ): array { return array( 'publish' => 'publish', 'private' => 'private', 'draft' => 'draft', 'pending' => 'pending' ); }
function get_post_meta( int $_post_id, string $_key, bool $_single = false ) { return ''; }
function update_post_meta( int $_post_id, string $_key, string $_value ): void {}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function wp_strip_all_tags( string $text ): string { return strip_tags( $text ); }
function add_action( string $hook, callable $callback, int $priority = 10 ): void { $GLOBALS['intelligence_profile_actions'][ $hook ][ $priority ][] = $callback; }
function add_filter( string $hook, callable $callback, int $priority = 10 ): void { $GLOBALS['intelligence_profile_actions'][ $hook ][ $priority ][] = $callback; }
function register_post_type( string $post_type, array $args ): void { $GLOBALS['intelligence_profile_post_type'][ $post_type ] = $args; }
function plugin_dir_path( string $file ): string { return dirname( $file ) . '/'; }
function register_deactivation_hook( string $file, callable $callback ): void { $GLOBALS['intelligence_profile_deactivation'][ $file ] = $callback; }

function profile_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

$root              = new WP_Post();
$root->ID          = 11;
$root->post_name   = 'private-root';
$leaf              = new WP_Post();
$leaf->ID          = 12;
$leaf->post_name   = 'private-leaf';
$leaf->post_parent = 11;
$GLOBALS['intelligence_profile_posts'] = array( 11 => $root, 12 => $leaf );

$plugin_file = dirname( __DIR__, 2 ) . '/intelligence.php';
require_once $plugin_file;
profile_assert( function_exists( 'intelligence_bootstrap' ), 'The plugin entry point loads without Data Machine.' );
profile_assert( isset( $GLOBALS['intelligence_profile_actions']['plugins_loaded'][20] ), 'The plugin registers its real bootstrap callback.' );
profile_assert( array() === $GLOBALS['intelligence_profile_autoload'], 'Plugin entry-point registration does not autoload Data Machine symbols.' );
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-runtime-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-config.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-post-type.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-ability-base.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-helpers.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-upsert-ability.php';

$capabilities = Intelligence_Runtime_Capabilities::all();
profile_assert( true === $capabilities['core'], 'Abilities API core capability is available.' );
profile_assert( false === $capabilities['agents_api'], 'A stray Agent class alone does not imply Agents API availability.' );
profile_assert( false === $capabilities['data_machine'], 'Data Machine capability is unavailable.' );
profile_assert( array() === $GLOBALS['intelligence_profile_autoload'], 'Core capability probing does not autoload Data Machine symbols.' );
Intelligence_Wiki_Post_Type::register();
profile_assert( isset( $GLOBALS['intelligence_profile_actions']['init'][10] ), 'Core bootstrap registration slice wires the wiki post type without Data Machine.' );
profile_assert( 'local-agent' === Intelligence_Config::get()['agent_slug'], 'Core-only config uses the existing WordPress option.' );
profile_assert( 12 === Intelligence_Wiki_Helpers::resolve_article_id( 'private-root/private-leaf' ), 'Private wiki paths resolve without Data Machine.' );

$GLOBALS['intelligence_profile_writes_allowed'] = true;
$mutation = Intelligence_Wiki_Upsert_Ability::execute( array( 'title' => 'Getting Started', 'content' => 'Plain WordPress wiki write.' ) );
profile_assert( true === ( $mutation['success'] ?? null ) && 'created' === ( $mutation['action'] ?? '' ), 'Wiki upsert writes directly through WordPress without Data Machine.' );
profile_assert( 'getting-started' === ( $mutation['article']['slug'] ?? '' ), 'Direct wiki write returns the created article.' );
profile_assert( array() === $GLOBALS['intelligence_profile_autoload'], 'Direct wiki writes do not autoload Data Machine symbols.' );

echo "Core Abilities API profile passed.\n";
