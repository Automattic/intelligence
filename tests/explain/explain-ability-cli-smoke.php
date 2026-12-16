<?php
/**
 * Ability lifecycle and CLI coverage for explain.
 *
 * php tests/explain/explain-ability-cli-smoke.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}
if ( ! defined( 'WP_CLI' ) ) {
	define( 'WP_CLI', true );
}

class WP_Ability {}

class WP_CLI {
	public static array $logs   = array();
	public static array $errors = array();

	public static function log( $value ): void {
		self::$logs[] = $value;
	}

	public static function error( $value ): void {
		self::$errors[] = $value;
	}
}

function __( $value ) {
	return $value;
}

function current_user_can() {
	return true;
}

function wp_register_ability( $name, $config ): void {
	$GLOBALS['intel_explain_registered'][ $name ] = $config;
}

function doing_action( $hook ) {
	return 'wp_abilities_api_init' === $hook && ! empty( $GLOBALS['intel_explain_in_init'] );
}

function did_action() {
	return 0;
}

function add_action( $hook, $callback ) {
	$GLOBALS['intel_explain_actions'][ $hook ][] = $callback;
}

function wp_json_encode( $value, $flags = 0 ) {
	return json_encode( $value, $flags );
}

class Intelligence_Capabilities {
	public static function can_read(): bool {
		return true;
	}
}

class Intelligence_Provider_Diagnostics {
	public static function output_schema_properties(): array {
		return array(
			'providers'   => array( 'type' => 'array' ),
			'diagnostics' => array( 'type' => 'array' ),
		);
	}
}

class Intelligence_Explain {
	public static array $input = array();

	public static function run( array $input ): array {
		self::$input = $input;
		return array( 'success' => true );
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-runtime-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-config.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/class-explain-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/cli/class-intelligence-command.php';

function intel_explain_cli_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "[FAIL] {$message}\n" );
		exit( 1 );
	}
	echo "[PASS] {$message}\n";
}

$GLOBALS['intel_explain_in_init'] = false;
new Intelligence_Explain_Ability();
intel_explain_cli_assert( empty( $GLOBALS['intel_explain_registered']['intelligence/explain'] ) && ! empty( $GLOBALS['intel_explain_actions']['wp_abilities_api_init'] ), 'ability registration defers before lifecycle init' );
$GLOBALS['intel_explain_in_init'] = true;
foreach ( $GLOBALS['intel_explain_actions']['wp_abilities_api_init'] as $callback ) {
	$callback();
}
$GLOBALS['intel_explain_in_init'] = false;
intel_explain_cli_assert( isset( $GLOBALS['intel_explain_registered']['intelligence/explain'] ), 'deferred ability registration completes at lifecycle init' );

$command = new Intelligence_Command();
$explain_doc = ( new ReflectionMethod( Intelligence_Command::class, 'explain' ) )->getDocComment();
intel_explain_cli_assert( false !== $explain_doc && str_contains( $explain_doc, '[--adapter-context=<json>]' ) && ! str_contains( $explain_doc, '[--context=<json>]' ), 'CLI help exposes a non-global adapter context option' );
$command->explain(
	array( 'records:8' ),
	array(
		'source'          => 'records',
		'agent'           => 'agent',
		'server'          => 'server',
		'adapter-context' => '{"mode":"full"}',
		'format'          => 'json',
	)
);
intel_explain_cli_assert( array( 'mode' => 'full' ) === Intelligence_Explain::$input['context'] && 'agent' === Intelligence_Explain::$input['agent_slug'], 'CLI forwards adapter context through the existing ability input key' );
intel_explain_cli_assert( array( 'success' => true ) === json_decode( WP_CLI::$logs[0], true ), 'CLI emits JSON output' );

$command->explain( array( 'records:8' ), array( 'context' => 'admin' ) );
intel_explain_cli_assert( array() === Intelligence_Explain::$input['context'], 'CLI leaves the WP-CLI global context argument to WP-CLI' );

$command->explain( array( 'records:8' ), array( 'format' => 'text' ) );
intel_explain_cli_assert( 'Only --format=json is supported.' === WP_CLI::$errors[0], 'CLI rejects non-json format' );

$command->explain( array( 'records:8' ), array( 'adapter-context' => '[]' ) );
intel_explain_cli_assert( '--adapter-context must be a JSON object.' === WP_CLI::$errors[1], 'CLI rejects non-object adapter context JSON' );

echo "All explain ability/CLI smoke tests passed.\n";
