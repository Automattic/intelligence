<?php
/**
 * Smoke: internal invocation initialises the lazy Abilities registry.
 *
 * WordPress fires `wp_abilities_api_init` only the first time
 * `WP_Abilities_Registry::get_instance()` runs. Wiki abilities register their
 * internal callbacks from that action, so on a plain WordPress site (no Data
 * Machine touching the registry first) `wp intelligence read wiki:<slug>`
 * used to fail with "Ability `intelligence/wiki-read` is not registered for
 * internal invocation". `invoke_internal()` must initialise the registry
 * before giving up.
 *
 *   php tests/ability/invoker-lazy-registry-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

$GLOBALS['__actions']    = array();
$GLOBALS['__did_action'] = array( 'init' => 1 );
$GLOBALS['__registered'] = array();

function add_action( string $hook, callable $callback ): void { $GLOBALS['__actions'][ $hook ][] = $callback; }
function did_action( string $hook ): int { return (int) ( $GLOBALS['__did_action'][ $hook ] ?? 0 ); }
function doing_action( string $hook ): bool { return ( $GLOBALS['__doing_action'] ?? '' ) === $hook; }
function do_action( string $hook, ...$args ): void {
	$GLOBALS['__did_action'][ $hook ] = did_action( $hook ) + 1;
	$GLOBALS['__doing_action'] = $hook;
	foreach ( $GLOBALS['__actions'][ $hook ] ?? array() as $callback ) {
		$callback( ...$args );
	}
	unset( $GLOBALS['__doing_action'] );
}
function wp_register_ability( string $name, array $_args ): void { $GLOBALS['__registered'][] = $name; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function current_user_can( string $_cap ): bool { return true; }
function __( string $text, string $_domain = '' ): string { return $text; }

class WP_Error {}

/**
 * Core-shaped registry: the init action fires on first instantiation only.
 */
final class WP_Abilities_Registry {
	private static ?self $instance = null;
	public static int $instantiations = 0;
	public static function get_instance(): ?self {
		if ( ! did_action( 'init' ) ) {
			return null;
		}
		if ( null === self::$instance ) {
			self::$instance = new self();
			++self::$instantiations;
			do_action( 'wp_abilities_api_init', self::$instance );
		}
		return self::$instance;
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/ability/class-intelligence-ability-invoker.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-ability-base.php';

final class Intelligence_Lazy_Registry_Smoke_Ability extends Intelligence_Wiki_Ability_Base {
	public const NAME      = 'intelligence/wiki-lazy-smoke';
	public const TOOL_NAME = 'wiki_lazy_smoke';

	protected static function config(): array {
		return array(
			'label'         => 'Lazy smoke',
			'description'   => 'Lazy smoke',
			'input_schema'  => array( 'type' => 'object', 'properties' => array( 'slug' => array( 'type' => 'string' ) ) ),
			'output_schema' => array( 'type' => 'object' ),
			'annotations'   => array( 'readonly' => true ),
		);
	}

	public static function execute( array $input ): array {
		return array(
			'success' => true,
			'slug'    => (string) ( $input['slug'] ?? '' ),
		);
	}
}

function lazy_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		echo "  [FAIL] {$message}\n";
		exit( 1 );
	}
	echo "  [PASS] {$message}\n";
}

echo "=== invoker-lazy-registry-smoke ===\n";

// Plugin bootstrap: the registry has not been touched, so registration defers.
Intelligence_Lazy_Registry_Smoke_Ability::register();
lazy_assert( array() === $GLOBALS['__registered'], 'registration is deferred until the registry initialises' );

$call = Intelligence_Ability_Invoker::invoke_internal( 'intelligence/wiki-lazy-smoke', array( 'slug' => 'getting-started' ) );
lazy_assert( true === $call['ok'], 'invoke_internal() finds the deferred ability: ' . $call['error'] );
lazy_assert( 'getting-started' === ( $call['result']['slug'] ?? '' ), 'internal callback receives the input' );
lazy_assert( 1 === WP_Abilities_Registry::$instantiations, 'registry initialised exactly once' );

$missing = Intelligence_Ability_Invoker::invoke_internal( 'intelligence/not-registered' );
lazy_assert( Intelligence_Ability_Invoker::REASON_NOT_REGISTERED === $missing['reason'], 'unknown abilities still report not_registered' );
lazy_assert( 1 === WP_Abilities_Registry::$instantiations, 'an initialised registry is not re-initialised' );

echo "=== invoker-lazy-registry-smoke: ALL PASS ===\n";
