<?php
/**
 * Smoke tests for Intelligence's local WP-CLI user context.
 *
 * Run: php tests/cli/user-context-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}
if ( ! defined( 'WP_CLI' ) ) {
	define( 'WP_CLI', true );
}

class WP_CLI {
	public static array $config = array();
	public static array $warnings = array();
	public static function get_config(): array { return self::$config; }
	public static function warning( string $message ): void { self::$warnings[] = $message; }
}

$GLOBALS['intel_cli_user_id'] = 0;
$GLOBALS['intel_cli_environment'] = 'local';
$GLOBALS['intel_cli_users'] = array();
$GLOBALS['intel_cli_admins'] = array();
$GLOBALS['intel_cli_set_users'] = array();
function get_current_user_id(): int { return (int) $GLOBALS['intel_cli_user_id']; }
function wp_set_current_user( int $user_id ): void { $GLOBALS['intel_cli_user_id'] = $user_id; $GLOBALS['intel_cli_set_users'][] = $user_id; }
function wp_get_environment_type(): string { return $GLOBALS['intel_cli_environment']; }
function is_email( string $value ): bool { return false !== filter_var( $value, FILTER_VALIDATE_EMAIL ); }
function get_user_by( string $field, string $value ) { unset( $field ); return $GLOBALS['intel_cli_users'][ $value ] ?? false; }
function get_users( array $args ): array { unset( $args ); return $GLOBALS['intel_cli_admins']; }
function user_can( int $user_id, string $capability ): bool { return 'manage_options' === $capability && in_array( $user_id, $GLOBALS['intel_cli_eligible'] ?? array(), true ); }

require_once dirname( __DIR__, 2 ) . '/inc/cli/class-intelligence-cli-user-context.php';

$pass = 0;
$fail = 0;
$assert = static function ( bool $condition, string $message ) use ( &$pass, &$fail ): void {
	if ( $condition ) {
		++$pass;
		echo "  ok  {$message}\n";
		return;
	}
	++$fail;
	echo "  FAIL  {$message}\n";
};
$reset = static function (): void {
	$GLOBALS['intel_cli_user_id'] = 0;
	$GLOBALS['intel_cli_environment'] = 'local';
	$GLOBALS['intel_cli_users'] = array();
	$GLOBALS['intel_cli_admins'] = array();
	$GLOBALS['intel_cli_eligible'] = array();
	$GLOBALS['intel_cli_set_users'] = array();
	WP_CLI::$config = array();
	WP_CLI::$warnings = array();
};

$reset();
$GLOBALS['intel_cli_user_id'] = 17;
Intelligence_CLI_User_Context::establish();
$assert( 17 === $GLOBALS['intel_cli_user_id'] && array() === $GLOBALS['intel_cli_set_users'], 'preserves an explicit current user' );

$reset();
$GLOBALS['intel_cli_users']['owner@example.test'] = (object) array( 'ID' => 23 );
WP_CLI::$config = array( 'user' => 'owner@example.test' );
Intelligence_CLI_User_Context::establish();
$assert( 23 === $GLOBALS['intel_cli_user_id'], 'uses the explicitly configured global --user owner locally' );

$reset();
$GLOBALS['intel_cli_admins'] = array( (object) array( 'ID' => 31 ) );
$GLOBALS['intel_cli_eligible'] = array( 31 );
Intelligence_CLI_User_Context::establish();
$assert( 31 === $GLOBALS['intel_cli_user_id'] && array( 31 ) === $GLOBALS['intel_cli_set_users'], 'uses exactly one eligible local administrator before principal-scoped work' );

$reset();
$GLOBALS['intel_cli_admins'] = array( (object) array( 'ID' => 41 ), (object) array( 'ID' => 42 ) );
$GLOBALS['intel_cli_eligible'] = array( 41, 42 );
Intelligence_CLI_User_Context::establish();
$assert( 0 === $GLOBALS['intel_cli_user_id'] && 1 === count( WP_CLI::$warnings ) && str_contains( WP_CLI::$warnings[0], '--user=<id|login|email>' ), 'ambiguous local administrators fail closed with --user guidance' );

$reset();
$GLOBALS['intel_cli_environment'] = 'production';
$GLOBALS['intel_cli_admins'] = array( (object) array( 'ID' => 51 ) );
$GLOBALS['intel_cli_eligible'] = array( 51 );
Intelligence_CLI_User_Context::establish();
$assert( 0 === $GLOBALS['intel_cli_user_id'] && 1 === count( WP_CLI::$warnings ), 'remote environments never select an administrator' );

echo "\nCLI user context smoke: {$pass} passed, {$fail} failed\n";
exit( $fail > 0 ? 1 : 0 );
