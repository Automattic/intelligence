<?php
/**
 * Smoke tests for generic wiki-brain frontend routing.
 *
 * Runs via:
 *
 *   php tests/wiki/brain-frontend-routing-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

$GLOBALS['intel_filters']        = array();
$GLOBALS['intel_test_posts']     = array();
$GLOBALS['intel_test_ancestors'] = array();
$GLOBALS['intel_queried_object'] = null;

function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['intel_filters'][ $hook ][ $priority ][] = array( $callback, $accepted_args );
}

function apply_filters( string $hook, $value, ...$args ) {
	if ( empty( $GLOBALS['intel_filters'][ $hook ] ) ) {
		return $value;
	}

	ksort( $GLOBALS['intel_filters'][ $hook ] );
	foreach ( $GLOBALS['intel_filters'][ $hook ] as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			$callback      = $entry[0];
			$accepted_args = $entry[1];
			$value         = $callback( ...array_slice( array_merge( array( $value ), $args ), 0, $accepted_args ) );
		}
	}

	return $value;
}

function sanitize_title( string $value ): string {
	$value = strtolower( trim( $value ) );
	$value = preg_replace( '/[^a-z0-9_-]+/', '-', $value );
	return trim( (string) $value, '-' );
}

function is_singular( string $post_type ): bool {
	$post = $GLOBALS['intel_queried_object'];
	return is_object( $post ) && $post_type === (string) ( $post->post_type ?? '' );
}

function get_queried_object() {
	return $GLOBALS['intel_queried_object'];
}

function get_post_ancestors( int $post_id ): array {
	return $GLOBALS['intel_test_ancestors'][ $post_id ] ?? array();
}

function get_post( int $post_id ) {
	return $GLOBALS['intel_test_posts'][ $post_id ] ?? null;
}

function intel_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

class Intelligence_Wiki_Brain_Mode {
	public const MODE = 'intelligence';
}

class Intelligence_Wiki_Brains {
	public static function all(): array {
		return array(
			'woocommerce' => array(
				'root'  => 'woocommerce',
				'agent' => 'woocommerce-wiki',
			),
			'jetpack'     => array(
				'root'  => 'jetpack',
				'agent' => 'jetpack-wiki',
			),
		);
	}

	public static function get( string $root ): ?array {
		$brains = self::all();
		return $brains[ $root ] ?? null;
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-brain-frontend-routing.php';

echo "Wiki brain frontend routing smoke\n";

Intelligence_Wiki_Brain_Frontend_Routing::register();

intel_assert(
	array( 'agents_frontend_chat_rest_input' ) === array_keys( $GLOBALS['intel_filters'] ),
	'registers exactly one hook, and it is the generic agents-api REST seam — no chat-client-owned hooks'
);

// agents-api's REST adapter carries the agent slug on $input['agent'], not
// as a separate filter argument — two args, not four.
$chat_input = apply_filters( 'agents_frontend_chat_rest_input', array( 'agent' => 'jetpack-wiki' ), (object) array() );
intel_assert( array( 'intelligence' ) === ( $chat_input['modes'] ?? array() ), 'wiki-brain agent routes through wiki-brain mode' );
intel_assert( true === ( $chat_input['client_context']['wiki_brain'] ?? false ), 'wiki-brain context marker is set' );

$plain_chat_input = apply_filters( 'agents_frontend_chat_rest_input', array( 'agent' => 'plain-agent' ), (object) array() );
intel_assert( array( 'agent' => 'plain-agent' ) === $plain_chat_input, 'non-wiki agents are untouched' );

// default_agent_slug() is a public resolver for wiki-context renderers to
// call directly — it is not hooked into any filter.
$GLOBALS['intel_test_posts'] = array(
	111 => (object) array(
		'ID'        => 111,
		'post_type' => 'wiki',
		'post_name' => 'woocommerce',
	),
);
$GLOBALS['intel_test_ancestors'] = array(
	222 => array( 111 ),
);
$GLOBALS['intel_queried_object'] = (object) array(
	'ID'        => 222,
	'post_type' => 'wiki',
	'post_name' => 'analytics',
);

intel_assert(
	'woocommerce-wiki' === Intelligence_Wiki_Brain_Frontend_Routing::default_agent_slug( 'default-agent' ),
	'current wiki page resolves the owning brain agent'
);

$GLOBALS['intel_queried_object'] = null;
intel_assert(
	'default-agent' === Intelligence_Wiki_Brain_Frontend_Routing::default_agent_slug( 'default-agent' ),
	'off-wiki pages preserve the fallback agent slug'
);

echo "Wiki brain frontend routing smoke passed.\n";
