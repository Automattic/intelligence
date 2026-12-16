<?php
/**
 * Smoke test for generic read temporal CLI hints.
 *
 * Run with: php tests/read/temporal-hints-smoke.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}
if ( ! defined( 'WP_CLI' ) ) {
	define( 'WP_CLI', true );
}

class WP_Ability {}

class WP_CLI {
	public static array $errors = array();

	public static function error( string $message ): void {
		self::$errors[] = $message;
	}

	public static function log( string $message ): void {
		unset( $message );
	}
}

class Intelligence_Capabilities {
	public static function can_read(): bool {
		return true;
	}
}

class Intelligence_Read {
	public static array $calls = array();

	public static function run( array $input ): array {
		self::$calls[] = $input;
		return array(
			'success' => true,
			'ref'     => (string) ( $input['refs'][0] ?? '' ),
			'title'   => 'Read result',
			'body'    => 'Read body',
		);
	}
}

$GLOBALS['intel_registered_abilities'] = array();
function __( string $text, string $domain ): string {
	unset( $domain );
	return $text;
}
function wp_register_ability( string $slug, array $config ): void {
	$GLOBALS['intel_registered_abilities'][ $slug ] = $config;
}
function doing_action( string $hook ): bool {
	return 'wp_abilities_api_init' === $hook;
}
function did_action( string $hook ): bool {
	unset( $hook );
	return true;
}

require_once dirname( __DIR__, 2 ) . '/inc/read/class-intelligence-read-envelope.php';
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-config.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/class-read-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/cli/class-intelligence-command.php';

function temporal_hints_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "[FAIL] {$message}\n" );
		exit( 1 );
	}
	echo "[PASS] {$message}\n";
}

new Intelligence_ReadAbility();
$schema = $GLOBALS['intel_registered_abilities']['intelligence/read']['input_schema']['properties']['extra']['description'] ?? '';
temporal_hints_assert( false !== strpos( $schema, 'after/before YYYY-MM-DD ranges' ) && false !== strpos( $schema, 'time_column' ), 'ability documents generic temporal extra hints' );

$command = new Intelligence_Command();
$command->read(
	array( 'source:123' ),
	array(
		'after'       => '2026-01-01',
		'before'      => '2026-01-31',
		'time-column' => 'occurred_on',
	)
);
$extra = Intelligence_Read::$calls[0]['extra'] ?? array();
temporal_hints_assert( array( 'after' => '2026-01-01', 'before' => '2026-01-31', 'time_column' => 'occurred_on' ) === $extra, 'CLI forwards only explicit generic temporal values through extra' );
temporal_hints_assert( ! array_key_exists( 'time-column', $extra ) && ! array_key_exists( 'start_date', $extra ) && ! array_key_exists( 'end_date', $extra ), 'core does not add ambient or provider-specific temporal mappings' );

Intelligence_Read::$calls = array();
WP_CLI::$errors           = array();
$command->read( array( 'source:123' ), array( 'after' => '2026-01-01' ) );
temporal_hints_assert( array( 'Temporal windows require both --after=<YYYY-MM-DD> and --before=<YYYY-MM-DD>.' ) === WP_CLI::$errors && array() === Intelligence_Read::$calls, 'incomplete temporal window fails before dispatch' );

WP_CLI::$errors = array();
$command->read( array( 'source:123' ), array( 'after' => '2026-02-30', 'before' => '2026-03-01' ) );
temporal_hints_assert( array( '--after and --before must use valid YYYY-MM-DD dates.' ) === WP_CLI::$errors && array() === Intelligence_Read::$calls, 'invalid temporal date fails before dispatch' );

WP_CLI::$errors = array();
$command->read( array( 'source:123' ), array( 'after' => '2026-02-01', 'before' => '2026-01-31' ) );
temporal_hints_assert( array( '--after must be on or before --before.' ) === WP_CLI::$errors && array() === Intelligence_Read::$calls, 'reversed temporal window fails before dispatch' );

WP_CLI::$errors = array();
$command->read( array( 'source:123' ), array( 'time-column' => 'occurred_on' ) );
temporal_hints_assert( array( '--time-column requires --after and --before.' ) === WP_CLI::$errors && array() === Intelligence_Read::$calls, 'temporal column without a window fails before dispatch' );

WP_CLI::$errors           = array();
Intelligence_Read::$calls = array();
$command->read( array( 'source:123' ), array( 'depth' => '2', 'comments' => true ) );
temporal_hints_assert( array( 'depth' => 2, 'comments' => true ) === ( Intelligence_Read::$calls[0]['extra'] ?? array() ) && empty( WP_CLI::$errors ), 'existing read hints remain unchanged without temporal options' );

echo "=== temporal-hints-smoke: ALL PASS ===\n";
