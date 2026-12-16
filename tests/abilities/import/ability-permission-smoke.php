<?php
/**
 * Smoke test: the `intelligence/wiki-import` ability requires manage_options.
 *
 * The registered permission callback is what the Abilities REST API and MCP
 * apply, so an Editor (edit_pages without manage_options) must be refused
 * while an administrator is allowed. Matches the REST import route gate.
 *
 *   php tests/abilities/import/ability-permission-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ . '/' );
}

// ---------- WP stubs ----------
function __( $text, $domain = '' ) {
	unset( $domain );
	return $text;
}
function apply_filters( $hook, $value ) {
	unset( $hook );
	return $value;
}
function add_filter( ...$args ) {
	unset( $args );
	return true;
}
function add_action( $hook, $callback ) {
	$GLOBALS['__actions'][ $hook ][] = $callback;
	return true;
}
function doing_action( $hook ) {
	return 'wp_abilities_api_init' === $hook && ! empty( $GLOBALS['__doing_abilities_init'] );
}
function did_action( $hook ) {
	unset( $hook );
	return 0;
}
function wp_register_ability( $name, $args ) {
	$GLOBALS['__registered_abilities'][ $name ] = $args;
	return true;
}
function current_user_can( $capability ) {
	return in_array( $capability, (array) ( $GLOBALS['__user_caps'] ?? array() ), true );
}

require_once dirname( __DIR__, 3 ) . '/inc/abilities/wiki/class-wiki-ability-base.php';
require_once dirname( __DIR__, 3 ) . '/inc/abilities/import/class-wiki-import-ability.php';

function perm_assert( bool $cond, string $message ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

echo "=== wiki-import ability-permission-smoke ===\n";

// Register inside the abilities init hook so the stub captures the args.
$GLOBALS['__doing_abilities_init'] = true;
Intelligence_Wiki_Import_Ability::register();
$GLOBALS['__doing_abilities_init'] = false;

$args = $GLOBALS['__registered_abilities']['intelligence/wiki-import'] ?? null;
perm_assert( is_array( $args ), 'wiki-import ability registered' );
perm_assert( is_callable( $args['permission_callback'] ?? null ), 'permission callback registered' );

$permission = $args['permission_callback'];

echo "\n[1] Editor (edit_pages, no manage_options) is refused\n";
$GLOBALS['__user_caps'] = array( 'read', 'edit_pages', 'delete_pages', 'edit_others_pages', 'publish_pages' );
perm_assert( false === (bool) $permission( array( 'source' => 'markdown-folder', 'path' => '/srv/docs' ) ), 'editor denied by wiki-import permission callback' );

echo "\n[2] Anonymous is refused\n";
$GLOBALS['__user_caps'] = array();
perm_assert( false === (bool) $permission( array() ), 'anonymous denied' );

echo "\n[3] Administrator (manage_options) is allowed\n";
$GLOBALS['__user_caps'] = array( 'read', 'edit_pages', 'manage_options' );
perm_assert( true === (bool) $permission( array() ), 'administrator allowed' );

echo "\n=== ability-permission-smoke: ALL PASS ===\n";
