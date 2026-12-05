<?php
/**
 * Data Machine profile: agent-record config remains authoritative.
 *
 * Run with: php tests/profiles/datamachine-config-precedence-smoke.php
 *
 * @package Intelligence\Tests
 */

declare(strict_types=1);

namespace DataMachine\Core\Database\Agents {
	class Agents {
		public static array $agent = array(
			'agent_id'     => 42,
			'agent_slug'   => 'dm-agent',
			'agent_config' => array(
				'intelligence_kit' => true,
				'intelligence'     => array( 'subscriptions' => array( array( 'target' => 'dm' ) ) ),
			),
		);

		public function get_by_slug( string $slug ) { return 'dm-agent' === $slug ? self::$agent : null; }
		public function get_all(): array { return array( self::$agent ); }
		public function get_agent( int $id ) { return 42 === $id ? self::$agent : null; }
		public function update_agent( int $id, array $updates ): bool {
			if ( 42 !== $id ) { return false; }
			self::$agent = array_merge( self::$agent, $updates );
			return true;
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ ); }
	define( 'DATAMACHINE_VERSION', '0.1.0' );
	$GLOBALS['intelligence_dm_profile_option'] = array( 'subscriptions' => array( array( 'target' => 'option' ) ) );
	function get_option( string $_key, $default = false ) { return $GLOBALS['intelligence_dm_profile_option'] ?? $default; }
	function update_option( string $_key, $value, bool $_autoload = false ): bool { $GLOBALS['intelligence_dm_profile_option'] = $value; return true; }
	function apply_filters( string $_hook, $value ) { return $value; }
	function do_action( string $_hook, ...$_args ): void {}
	function sanitize_key( string $value ): string { return $value; }

	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-runtime-capabilities.php';
	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-config.php';

	function dm_config_assert( bool $condition, string $message ): void {
		if ( ! $condition ) { throw new \RuntimeException( $message ); }
	}

	dm_config_assert( true === Intelligence_Runtime_Capabilities::has_data_machine(), 'Data Machine profile is detected.' );
	dm_config_assert( 'dm' === Intelligence_Config::get()['subscriptions'][0]['target'], 'Data Machine agent config takes precedence over the option.' );
	dm_config_assert( Intelligence_Config::update( array( 'team' => 'Platform' ) ), 'Data Machine config update succeeds.' );
	dm_config_assert( 'Platform' === \DataMachine\Core\Database\Agents\Agents::$agent['agent_config']['intelligence']['team'], 'Update writes the Data Machine record, not the option.' );
	dm_config_assert( 'option' === $GLOBALS['intelligence_dm_profile_option']['subscriptions'][0]['target'], 'Option remains unchanged; no migration occurs.' );

	echo "Data Machine config precedence profile passed.\n";
}
