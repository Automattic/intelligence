<?php
/**
 * Smoke checks for portable frontend contracts.
 *
 * Usage:
 *   php tests/wiki/frontend-contracts-smoke.php
 */

define( 'ABSPATH', __DIR__ . '/../../' );

function __( string $text, string $domain = '' ): string {
	unset( $domain );
	return $text;
}

function sanitize_title( string $title ): string {
	$title = strtolower( trim( $title ) );
	$title = preg_replace( '/[^a-z0-9]+/', '-', $title );
	return trim( (string) $title, '-' );
}

function current_user_can( string $capability ): bool {
	return Intelligence_Capabilities::READ === $capability;
}

function get_option( string $option, $default = false ) {
	$options = array(
		'intelligence_frontend_mode'           => 'embedded',
		'intelligence_frontend_section_prefix' => 'knowledge',
		'intelligence_wiki_visibility'         => 'private',
	);
	return $options[ $option ] ?? $default;
}

function apply_filters( string $hook, $value ) {
	unset( $hook );
	return $value;
}

function home_url( string $path ): string {
	return 'https://example.test' . $path;
}

function rest_url( string $route ): string {
	return 'https://example.test/wp-json/' . ltrim( $route, '/' );
}

function add_action( string $hook, callable $callback ): void {
	$GLOBALS['intel_frontend_actions'][] = array( $hook, $callback );
}

function register_rest_route( string $namespace, string $route, array $args ): void {
	$GLOBALS['intel_frontend_routes'][] = array( $namespace, $route, $args );
}

class WP_REST_Server {
	public const READABLE  = 'GET';
	public const CREATABLE = 'POST';
	public const EDITABLE  = 'PUT, PATCH';
	public const DELETABLE = 'DELETE';
}

class WP_REST_Request {}
class WP_REST_Response {}

function intel_frontend_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "Assertion failed: {$message}\n" );
		exit( 1 );
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-public-read-policy.php';
require_once dirname( __DIR__, 2 ) . '/inc/frontend/class-intelligence-frontend-contracts.php';

$contract = Intelligence_Frontend_Contracts::contract();

intel_frontend_assert( 'embedded' === $contract['mode'], 'embedded mode is resolved from option' );
intel_frontend_assert( 'knowledge' === $contract['section_prefix'], 'section prefix is resolved and normalized' );
intel_frontend_assert( '/knowledge/' === $contract['base_path'], 'embedded base path includes section prefix' );
intel_frontend_assert( '/knowledge/wiki/' === $contract['surfaces']['wiki']['path'], 'wiki surface embeds under prefix' );
intel_frontend_assert( '/knowledge/knowledge-graph/' === $contract['surfaces']['knowledge_graph']['path'], 'knowledge graph surface embeds under prefix' );
intel_frontend_assert( '/knowledge/search/' === $contract['surfaces']['search']['path'], 'search surface embeds under prefix' );
intel_frontend_assert( true === $contract['permissions']['can_view_private_surface'], 'Intelligence read capability can view private surface' );
intel_frontend_assert( Intelligence_Capabilities::READ === $contract['permissions']['view_capability'], 'contract exposes canonical read capability' );
intel_frontend_assert( true === $contract['privacy_model']['users_roles_caps'], 'contract advertises WordPress-native role/cap privacy' );
intel_frontend_assert( 'host-managed' === $contract['privacy_model']['runtime_proxy_controls'], 'contract treats proxy controls as runtime-managed' );
intel_frontend_assert( 'private' === $contract['visibility'], 'wiki visibility is included' );
intel_frontend_assert( '/intelligence/v1/search' === $contract['surfaces']['search']['rest_routes'][0]['route'], 'search REST route is exposed' );
intel_frontend_assert( in_array( 'intelligence/' . 'wiki-tree', $contract['surfaces']['wiki']['blocks'], true ), 'wiki block primitive is advertised' );

$rest_controller = file_get_contents( dirname( __DIR__, 2 ) . '/inc/api/class-intelligence-rest-controller.php' );
$bootstrap       = file_get_contents( dirname( __DIR__, 2 ) . '/intelligence.php' );
$docs            = file_get_contents( dirname( __DIR__, 2 ) . '/docs/frontend-contracts.md' );

intel_frontend_assert( str_contains( $rest_controller, "'/frontend'" ), 'frontend REST route is registered' );
intel_frontend_assert( str_contains( $rest_controller, "'/search'" ), 'top-level search REST route is registered' );
intel_frontend_assert( str_contains( $rest_controller, 'Intelligence_Frontend_Contracts::can_view_private_surface' ), 'REST route uses frontend permission helper' );
intel_frontend_assert( str_contains( $bootstrap, 'inc/frontend/class-intelligence-frontend-contracts.php' ), 'frontend contract helper is loaded during bootstrap' );
intel_frontend_assert( str_contains( $docs, 'Dedicated mode' ), 'docs describe dedicated mode' );
intel_frontend_assert( str_contains( $docs, 'Embedded section mode' ), 'docs describe embedded mode' );
intel_frontend_assert( str_contains( $docs, 'WordPress-native privacy and runtime controls' ), 'docs describe native privacy model' );
intel_frontend_assert( str_contains( $docs, 'Provider details and site-specific presentation stay outside Intelligence core.' ), 'docs preserve core/theme/provider boundary' );

echo "Frontend contracts smoke passed.\n";
