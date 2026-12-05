<?php
/**
 * Smoke tests for USER.md identity updates.
 *
 * php tests/agent/user-file-preservation-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

function add_filter( string $_hook, callable $_callback, int $_priority = 10, int $_accepted_args = 1 ): void {}
function apply_filters( string $_hook, $value ) { return $value; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

class WP_Error {
	public function __construct( private string $message = '' ) {}
	public function get_error_message(): string { return $this->message; }
}

class WP_Ability {
	public function __construct( private $callback ) {}
	public function execute( array $input = array() ) { return call_user_func( $this->callback, $input ); }
}

class Intelligence_Config {
	public static function resolve_slug( string $slug = '' ): string { return $slug ?: 'example-agent'; }
	public static function get( string $_agent_slug = '' ): array {
		return array(
			'organization' => 'Acme',
			'team'         => 'Platform',
			'role'         => 'Engineer',
		);
	}
}

function wp_get_current_user(): object {
	return (object) array( 'display_name' => 'Jane Doe', 'user_login' => 'jdoe' );
}

function wp_get_ability( string $slug ): ?WP_Ability {
	return $GLOBALS['intel_user_file_abilities'][ $slug ] ?? null;
}

function intel_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

function intel_set_user_file_abilities( callable $get, callable $write ): void {
	$GLOBALS['intel_user_file_calls']     = array();
	$GLOBALS['intel_user_file_abilities'] = array(
		'datamachine/get-agent-file'   => new WP_Ability( static function ( array $input ) use ( $get ) {
			$GLOBALS['intel_user_file_calls'][] = array( 'ability' => 'datamachine/get-agent-file', 'input' => $input );
			return $get( $input );
		} ),
		'datamachine/write-agent-file' => new WP_Ability( static function ( array $input ) use ( $write ) {
			$GLOBALS['intel_user_file_calls'][] = array( 'ability' => 'datamachine/write-agent-file', 'input' => $input );
			return $write( $input );
		} ),
	);
}

require_once dirname( __DIR__, 2 ) . '/inc/ability/class-intelligence-ability-invoker.php';
require_once dirname( __DIR__, 2 ) . '/inc/agent/identity.php';

echo "=== user-file-preservation-smoke ===\n";

echo "\n[1] Public get-agent-file envelope preserves user content\n";
$existing = "# User Profile\n\n## About\n- **Name:** Old Name\n\n## Preferences\n- Concise communication\n\n## Goals\n- Ship quality work\n\n## Custom\n- Keep this section\n";
intel_set_user_file_abilities(
	static fn( array $_input ): array => array( 'success' => true, 'file' => array( 'content' => $existing ) ),
	static fn( array $_input ): array => array( 'success' => true )
);
intel_assert( intelligence_write_user_file( 'example-agent' ), 'existing USER.md is updated' );
intel_assert( array( 'ability' => 'datamachine/get-agent-file', 'input' => array( 'filename' => 'USER.md' ) ) === $GLOBALS['intel_user_file_calls'][0], 'uses public get-agent-file without a caller-selected layer' );
intel_assert( 'datamachine/write-agent-file' === $GLOBALS['intel_user_file_calls'][1]['ability'], 'writes after a successful read' );
$written = $GLOBALS['intel_user_file_calls'][1]['input'];
intel_assert( ! isset( $written['layer'] ), 'Data Machine resolves the registered USER.md layer' );
intel_assert( str_contains( $written['content'], '- **Name:** Jane Doe' ), 'About section is refreshed' );
intel_assert( str_contains( $written['content'], "## Preferences\n- Concise communication" ), 'Preferences are preserved' );
intel_assert( str_contains( $written['content'], "## Goals\n- Ship quality work" ), 'Goals are preserved' );
intel_assert( str_contains( $written['content'], "## Custom\n- Keep this section" ), 'custom sections are preserved' );

echo "\n[2] Explicit not-found result creates USER.md\n";
intel_set_user_file_abilities(
	static fn( array $_input ): array => array( 'success' => false, 'error' => 'File USER.md not found in any layer' ),
	static fn( array $_input ): array => array( 'success' => true )
);
intel_assert( intelligence_write_user_file( 'example-agent' ), 'explicit not-found creates USER.md' );
intel_assert( 2 === count( $GLOBALS['intel_user_file_calls'] ), 'creation writes once after the not-found result' );
intel_assert( str_contains( $GLOBALS['intel_user_file_calls'][1]['input']['content'], '## Preferences' ), 'fresh content uses the USER.md template' );

echo "\n[3] Ambiguous read outcomes fail closed\n";
intel_set_user_file_abilities(
	static fn( array $_input ): array => array( 'success' => false, 'error' => 'Memory storage unavailable' ),
	static fn( array $_input ): array => array( 'success' => true )
);
intel_assert( ! intelligence_write_user_file( 'example-agent' ), 'non-not-found read failure returns false' );
intel_assert( 1 === count( $GLOBALS['intel_user_file_calls'] ), 'non-not-found read failure does not write' );

intel_set_user_file_abilities(
	static fn( array $_input ) => new WP_Error( 'Read permission denied' ),
	static fn( array $_input ): array => array( 'success' => true )
);
intel_assert( ! intelligence_write_user_file( 'example-agent' ), 'ability invocation failure returns false' );
intel_assert( 1 === count( $GLOBALS['intel_user_file_calls'] ), 'ability invocation failure does not write' );

echo "\nAll USER.md preservation assertions passed.\n";
