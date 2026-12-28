<?php
/**
 * Smoke test when the recurring wiki schedules are on by default.
 *
 * @package Intelligence\Tests
 */

define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
define( 'INTELLIGENCE_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );

$filters = array();
function add_filter( $hook, $callback ) {
	$GLOBALS['filters'][ $hook ][] = $callback;
	return true;
}
function apply_filters( $hook, $value ) {
	foreach ( $GLOBALS['filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value );
	}
	return $value;
}
function sanitize_title( $title ) {
	return strtolower( trim( preg_replace( '/[^a-z0-9]+/i', '-', (string) $title ) ?? '', '-' ) );
}
function sanitize_key( $key ) {
	return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
}

$wpdb = new class() {
	public string $posts = 'wp_posts';
	public ?string $article = null;
	public function prepare( $sql, ...$args ) {
		return vsprintf( str_replace( '%s', "'%s'", $sql ), $args );
	}
	public function get_var( $sql ) {
		return str_contains( $sql, "post_type = 'wiki'" ) ? $this->article : null;
	}
};

require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/register-bundled-brains.php';
require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/register-system-tasks.php';

$failures = 0;
$assert   = static function ( bool $condition, string $message ) use ( &$failures ): void {
	echo '  [' . ( $condition ? 'PASS' : 'FAIL' ) . "] {$message}\n";
	$failures += $condition ? 0 : 1;
};
$defaults = static fn(): array => array_unique( array_column( apply_filters( 'datamachine_recurring_schedules', array() ), 'default_enabled' ) );
$agents   = array();
add_filter(
	'intelligence_installed_wiki_brain_agents',
	static function () use ( &$agents ) {
		return $agents;
	}
);

echo "Recurring wiki schedules smoke\n";

$assert( 4 === count( apply_filters( 'datamachine_recurring_schedules', array() ) ), 'all four schedules stay registered, so their settings still apply' );
$assert( array( false ) === $defaults(), 'schedules are off with no articles and no brains' );

$wpdb->article = '7';
$assert( array( true ) === $defaults(), 'schedules are on once an article exists' );

// Also proves the check leaves no stale brain cache behind.
$wpdb->article = null;
$agents        = array(
	array(
		'agent_slug'   => 'acme-brain',
		'agent_config' => array(
			'intelligence_wiki_brain' => array(
				'bundle_type' => 'wiki_brain',
				'root'        => 'acme',
			),
		),
	),
);
$assert( array( true ) === $defaults(), 'schedules are on for a brain with an empty wiki' );

if ( $failures > 0 ) {
	exit( 1 );
}

echo "Recurring wiki schedules smoke passed.\n";
