<?php
/**
 * End-to-end smoke for `wp intelligence setup` (intelligence/provision-agent).
 *
 * Covers the three setup cases against an in-memory Data Machine:
 *   1. A user with an existing agent keeps its slug, name and SOUL.md bytes,
 *      and gets the intelligence_kit flag and config.
 *   2. `agent` (`--agent=<slug>`) targets that agent.
 *   3. A user with no agent gets a new flagged agent with the Intelligence
 *      SOUL.md / USER.md scaffold from the datamachine_scaffold_content filters.
 *
 * php tests/agent/setup-existing-agent-smoke.php
 *
 * @package Intelligence\Tests
 */

declare(strict_types=1);

namespace DataMachine\Core\Database\Agents {
	/**
	 * In-memory Data Machine agents repository.
	 */
	class Agents {
		/** @var array<int,array> */
		public static array $rows = array();

		public function get_by_slug( string $slug ): ?array {
			foreach ( self::$rows as $row ) {
				if ( $row['agent_slug'] === $slug ) {
					return $row;
				}
			}
			return null;
		}
		public function get_by_owner_id( int $owner_id ): ?array {
			foreach ( self::$rows as $row ) {
				if ( (int) $row['owner_id'] === $owner_id ) {
					return $row;
				}
			}
			return null;
		}
		public function get_agent( int $id ): ?array { return self::$rows[ $id ] ?? null; }
		public function get_all(): array { return array_values( self::$rows ); }
		public function update_agent( int $id, array $data ): bool {
			if ( ! isset( self::$rows[ $id ] ) ) {
				return false;
			}
			self::$rows[ $id ] = array_merge( self::$rows[ $id ], $data );
			return true;
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
	}
	define( 'DATAMACHINE_VERSION', '0.1.0' );

	use DataMachine\Core\Database\Agents\Agents;

	$GLOBALS['intel_setup_filters'] = array();
	$GLOBALS['intel_setup_files']   = array(); // agent_slug => filename => content.
	$GLOBALS['intel_setup_user']    = 1;

	function add_filter( string $hook, callable $callback, int $priority = 10, int $_accepted_args = 1 ): void {
		$GLOBALS['intel_setup_filters'][ $hook ][ $priority ][] = $callback;
	}
	function apply_filters( string $hook, $value, ...$args ) {
		$callbacks = $GLOBALS['intel_setup_filters'][ $hook ] ?? array();
		ksort( $callbacks );
		foreach ( $callbacks as $group ) {
			foreach ( $group as $callback ) {
				$value = $callback( $value, ...$args );
			}
		}
		return $value;
	}
	function do_action( string $_hook, ...$_args ): void {}
	function sanitize_key( string $value ): string { return strtolower( $value ); }
	function sanitize_title( string $value ): string { return strtolower( trim( preg_replace( '/[^A-Za-z0-9_-]+/', '-', $value ), '-' ) ); }
	function get_current_user_id(): int { return (int) $GLOBALS['intel_setup_user']; }
	function wp_get_current_user(): object {
		$logins = array( 1 => 'admin', 2 => 'jdoe', 3 => 'newbie' );
		$login  = $logins[ get_current_user_id() ] ?? '';
		return (object) array( 'display_name' => ucfirst( $login ), 'user_login' => $login );
	}
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

	class WP_Error {
		public function __construct( private string $message = '' ) {}
		public function get_error_message(): string { return $this->message; }
	}

	class WP_Ability {
		/** @var callable */
		private $callback;
		public function __construct( callable $callback ) { $this->callback = $callback; }
		public function execute( $input = null ) { return ( $this->callback )( (array) $input ); }
	}

	/**
	 * Data Machine abilities: create-agent scaffolds SOUL.md/USER.md through
	 * datamachine_scaffold_content; rename and write record what they touch.
	 */
	$GLOBALS['intel_setup_abilities'] = array(
		'datamachine/create-agent'     => new WP_Ability( static function ( array $input ): array {
			$id                = count( Agents::$rows ) + 1;
			Agents::$rows[ $id ] = array(
				'agent_id'     => $id,
				'agent_slug'   => $input['agent_slug'],
				'agent_name'   => $input['agent_name'],
				'owner_id'     => (int) $input['owner_id'],
				'agent_config' => $input['agent_config'] ?? array(),
			);
			foreach ( array( 'SOUL.md', 'USER.md' ) as $filename ) {
				$GLOBALS['intel_setup_files'][ $input['agent_slug'] ][ $filename ] = apply_filters(
					'datamachine_scaffold_content',
					"default {$filename}",
					$filename,
					array( 'agent_slug' => $input['agent_slug'] )
				);
			}
			return array( 'success' => true, 'agent_id' => $id );
		} ),
		'datamachine/rename-agent'     => new WP_Ability( static function ( array $input ): array {
			foreach ( Agents::$rows as $id => $row ) {
				if ( $row['agent_slug'] === $input['old_slug'] ) {
					Agents::$rows[ $id ]['agent_slug'] = $input['new_slug'];
					return array( 'success' => true );
				}
			}
			return array( 'success' => false );
		} ),
		'datamachine/write-agent-file' => new WP_Ability( static function ( array $input ): array {
			$slug = $input['agent_slug'] ?? Intelligence_Config::resolve_slug();
			$GLOBALS['intel_setup_files'][ $slug ][ $input['filename'] ] = $input['content'];
			return array( 'success' => true );
		} ),
		'datamachine/get-agent-file'   => new WP_Ability( static function ( array $input ): array {
			$slug    = $input['agent_slug'] ?? Intelligence_Config::resolve_slug();
			$content = $GLOBALS['intel_setup_files'][ $slug ][ $input['filename'] ] ?? null;
			return null === $content
				? array( 'success' => false, 'error' => "File {$input['filename']} not found in any layer" )
				: array( 'success' => true, 'file' => array( 'content' => $content ) );
		} ),
	);
	function wp_get_ability( string $slug ): ?WP_Ability {
		return $GLOBALS['intel_setup_abilities'][ $slug ] ?? null;
	}

	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-runtime-capabilities.php';
	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-config.php';
	require_once dirname( __DIR__, 2 ) . '/inc/ability/class-intelligence-ability-invoker.php';
	require_once dirname( __DIR__, 2 ) . '/inc/agent/identity.php';
	require_once dirname( __DIR__, 2 ) . '/inc/abilities/class-agent-provision-ability.php';

	function intel_assert( bool $condition, string $message ): void {
		if ( $condition ) {
			echo "  [PASS] {$message}\n";
			return;
		}
		echo "  [FAIL] {$message}\n";
		exit( 1 );
	}

	$custom_soul = "# My Soul\n\nHand-written personality.\n";
	$custom_user = "# User Profile\n\nHand-written profile.\n";

	Agents::$rows = array(
		1 => array(
			'agent_id'     => 1,
			'agent_slug'   => 'admin',
			'agent_name'   => 'Admin Bot',
			'owner_id'     => 1,
			'agent_config' => array( 'model' => 'keep-me' ),
		),
		2 => array(
			'agent_id'     => 2,
			'agent_slug'   => 'research-bot',
			'agent_name'   => 'Research Bot',
			'owner_id'     => 2,
			'agent_config' => array(),
		),
	);
	$GLOBALS['intel_setup_files'] = array(
		'admin'        => array( 'SOUL.md' => $custom_soul, 'USER.md' => $custom_user ),
		'research-bot' => array( 'SOUL.md' => $custom_soul, 'USER.md' => $custom_user ),
	);

	echo "=== setup-existing-agent-smoke ===\n";

	echo "\n[1] Existing agent is enabled in place\n";
	$GLOBALS['intel_setup_user'] = 1;
	$result = Intelligence_AgentProvisionAbility::execute(
		array(
			'username'        => 'admin',
			'team'            => 'Platform',
			'role'            => 'Engineer',
			'organization'    => 'Acme',
			'context_servers' => array( 'default' => array( 'url' => 'https://example.test/mcp' ) ),
			'subscriptions'   => array( array( 'provider' => 'slack', 'type' => 'channel', 'target' => 'team' ) ),
		)
	);
	$agent  = Agents::$rows[1];
	intel_assert( true === ( $result['success'] ?? false ), 'setup succeeds' );
	intel_assert( 'admin' === $result['agent_slug'] && 1 === $result['agent_id'], 'result reports the existing agent' );
	intel_assert( 'admin' === $agent['agent_slug'], 'slug is unchanged' );
	intel_assert( 'Admin Bot' === $agent['agent_name'], 'name is unchanged' );
	intel_assert( 2 === count( Agents::$rows ), 'no agent is created' );
	intel_assert( $custom_soul === $GLOBALS['intel_setup_files']['admin']['SOUL.md'], 'SOUL.md bytes are unchanged' );
	intel_assert( $custom_user === $GLOBALS['intel_setup_files']['admin']['USER.md'], 'USER.md bytes are unchanged' );
	intel_assert( true === ( $agent['agent_config']['intelligence_kit'] ?? null ), 'intelligence_kit flag is set' );
	intel_assert( 'keep-me' === ( $agent['agent_config']['model'] ?? null ), 'other agent config is preserved' );
	$config = $agent['agent_config']['intelligence'] ?? array();
	intel_assert( 'Platform' === ( $config['team'] ?? null ) && 'Engineer' === ( $config['role'] ?? null ) && 'Acme' === ( $config['organization'] ?? null ), 'team, role and organization are saved' );
	intel_assert( 'https://example.test/mcp' === ( $config['context_servers']['default']['url'] ?? null ), 'context servers are saved' );
	intel_assert( 'team' === ( $config['subscriptions'][0]['target'] ?? null ), 'subscriptions are saved' );

	echo "\n[2] --agent targets the named agent\n";
	$result = Intelligence_AgentProvisionAbility::execute(
		array(
			'agent' => 'research-bot',
			'team'  => 'Research',
		)
	);
	$agent  = Agents::$rows[2];
	intel_assert( true === ( $result['success'] ?? false ), 'setup succeeds' );
	intel_assert( 'research-bot' === $result['agent_slug'] && 2 === $result['agent_id'], 'result reports the named agent' );
	intel_assert( 'research-bot' === $agent['agent_slug'] && 'Research Bot' === $agent['agent_name'], 'slug and name are unchanged' );
	intel_assert( true === ( $agent['agent_config']['intelligence_kit'] ?? null ), 'named agent is flagged' );
	intel_assert( 'Research' === ( $agent['agent_config']['intelligence']['team'] ?? null ), 'named agent receives the config' );
	intel_assert( 'Platform' === Agents::$rows[1]['agent_config']['intelligence']['team'], "current user's agent is untouched" );
	intel_assert( $custom_soul === $GLOBALS['intel_setup_files']['research-bot']['SOUL.md'], 'named agent SOUL.md bytes are unchanged' );
	$missing = Intelligence_AgentProvisionAbility::execute( array( 'agent' => 'nope' ) );
	intel_assert( false === ( $missing['success'] ?? true ) && 2 === count( Agents::$rows ), 'unknown --agent fails without creating an agent' );

	echo "\n[3] A user with no agent gets a new flagged agent with the Intelligence scaffold\n";
	$GLOBALS['intel_setup_user'] = 3;
	$result = Intelligence_AgentProvisionAbility::execute(
		array(
			'team'         => 'Design',
			'role'         => 'Designer',
			'organization' => 'Acme',
		)
	);
	intel_assert( true === ( $result['success'] ?? false ), 'setup succeeds' );
	intel_assert( 3 === count( Agents::$rows ), 'one agent is created' );
	$agent = Agents::$rows[3];
	intel_assert( 'intelligence-newbie' === $agent['agent_slug'] && 'intelligence-newbie' === $result['agent_slug'], 'new agent is named from the current login' );
	intel_assert( 3 === $agent['owner_id'], 'new agent is owned by the current user' );
	intel_assert( true === ( $agent['agent_config']['intelligence_kit'] ?? null ), 'new agent is flagged' );
	intel_assert( 'Design' === ( $agent['agent_config']['intelligence']['team'] ?? null ), 'new agent receives the config' );
	$files = $GLOBALS['intel_setup_files']['intelligence-newbie'] ?? array();
	intel_assert( intelligence_generate_soul( 'intelligence-newbie', 'newbie', 'Acme' ) === ( $files['SOUL.md'] ?? null ), 'SOUL.md is the Intelligence scaffold' );
	intel_assert( str_contains( $files['USER.md'] ?? '', '- **Team:** "Design"' ) && str_contains( $files['USER.md'] ?? '', '- **Username:** newbie' ), 'USER.md is the Intelligence scaffold with the config' );

	echo "\nAll setup assertions passed.\n";
}
