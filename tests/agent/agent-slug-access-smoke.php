<?php
/**
 * Smoke: a caller-supplied agent slug only selects agents the caller may use.
 *
 * Refs BET-166.
 *
 * Fixture: two Data Machine agents. `house` is the default Intelligence agent;
 * `ledger` belongs to another user and carries its own context servers.
 *
 * - Readers may use the default agent (explicitly or implicitly).
 * - Readers without Data Machine access to `ledger` are refused on search,
 *   read, corpus list/get, source inventory, and config reads.
 * - Data Machine access grants and administrators keep access.
 * - On multisite, an agent scoped to another site requires super admin.
 * - An unknown slug is refused.
 *
 *   php tests/agent/agent-slug-access-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Core\Database\Agents {
	class Agents {
		public static array $agents = array();

		public function get_by_slug( string $slug ): ?array {
			foreach ( self::$agents as $agent ) {
				if ( $agent['agent_slug'] === $slug ) {
					return $agent;
				}
			}
			return null;
		}

		public function get_agent( int $agent_id ): ?array {
			foreach ( self::$agents as $agent ) {
				if ( (int) $agent['agent_id'] === $agent_id ) {
					return $agent;
				}
			}
			return null;
		}

		public function get_all(): array {
			return array_values( self::$agents );
		}
	}
}

namespace DataMachine\Abilities {
	class PermissionHelper {
		public static array $grants = array();

		public static function in_agent_context(): bool {
			return false;
		}

		public static function get_acting_agent_id(): int {
			return 0;
		}

		public static function can_access_agent( int $agent_id, string $minimum_role = 'viewer' ): bool {
			unset( $minimum_role );
			return \current_user_can( 'manage_options' ) || in_array( $agent_id, self::$grants, true );
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
	}
	define( 'DATAMACHINE_VERSION', 'test' );

	class WP_Error {
		public function __construct( private string $code = '', private string $message = '', private $data = null ) {}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_message(): string {
			return $this->message;
		}
		public function get_error_data() {
			return $this->data;
		}
	}

	class WP_REST_Request {
		public function __construct( private array $params = array() ) {}
		public function get_param( $key ) {
			return $this->params[ $key ] ?? null;
		}
	}

	class WP_REST_Response {
		public function __construct( public $data = null, public int $status = 200 ) {}
		public function get_status(): int {
			return $this->status;
		}
	}

	/** Downstream doubles: record that the agent's configuration was reached. */
	class Intelligence_Corpus_Config {
		public static array $calls = array();
		public static function all( string $agent_slug = '' ): array {
			self::$calls[] = $agent_slug;
			return array( 'docs' => array( 'slug' => 'docs' ) );
		}
		public static function get( string $slug, string $agent_slug = '' ): ?array {
			self::$calls[] = $agent_slug;
			return array( 'slug' => $slug );
		}
	}

	class Intelligence_Source_Inventory {
		public static array $calls = array();
		public static function get( string $agent_slug, array $opts = array() ): array {
			unset( $opts );
			self::$calls[] = $agent_slug;
			return array( 'success' => true );
		}
	}

	$GLOBALS['intel_slug_caps']       = array();
	$GLOBALS['intel_slug_multisite']  = false;
	$GLOBALS['intel_slug_superadmin'] = false;

	function current_user_can( $cap ) {
		return in_array( $cap, $GLOBALS['intel_slug_caps'], true );
	}
	function is_multisite() {
		return $GLOBALS['intel_slug_multisite'];
	}
	function is_super_admin() {
		return $GLOBALS['intel_slug_superadmin'];
	}
	function get_current_blog_id() {
		return 1;
	}
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
	function apply_filters( $hook, $value ) {
		unset( $hook );
		return $value;
	}
	function get_option( $key, $default_value = false ) {
		unset( $key );
		return $default_value;
	}
	function sanitize_title( $value ) {
		return strtolower( trim( (string) $value ) );
	}

	$root = dirname( __DIR__, 2 );
	require_once $root . '/inc/class-intelligence-runtime-capabilities.php';
	require_once $root . '/inc/class-intelligence-config.php';
	require_once $root . '/inc/read/class-intelligence-read-envelope.php';
	require_once $root . '/inc/abilities/class-search-ability.php';
	require_once $root . '/inc/abilities/class-read-ability.php';
	require_once $root . '/inc/abilities/class-corpus-list-ability.php';
	require_once $root . '/inc/abilities/class-corpus-get-ability.php';
	require_once $root . '/inc/api/class-intelligence-rest-sources-controller.php';

	\DataMachine\Core\Database\Agents\Agents::$agents = array(
		array(
			'agent_id'     => 1,
			'agent_slug'   => 'house',
			'owner_id'     => 1,
			'site_scope'   => null,
			'agent_config' => array( 'intelligence_kit' => true ),
		),
		array(
			'agent_id'     => 2,
			'agent_slug'   => 'ledger',
			'owner_id'     => 7,
			'site_scope'   => null,
			'agent_config' => array( 'intelligence' => array( 'context_servers' => array( 'x' => array( 'url' => 'https://mcp.example.test' ) ) ) ),
		),
		array(
			'agent_id'     => 3,
			'agent_slug'   => 'other-site',
			'owner_id'     => 1,
			'site_scope'   => 2,
			'agent_config' => array(),
		),
	);

	$failures = 0;
	function intel_slug_assert( bool $condition, string $message ): void {
		global $failures;
		echo ( $condition ? '  [PASS] ' : '  [FAIL] ' ) . $message . "\n";
		if ( ! $condition ) {
			++$failures;
		}
	}

	/** Whether the current principal may use a slug, via the shared helper when present. */
	function intel_slug_allowed( string $slug ): bool {
		return method_exists( 'Intelligence_Config', 'can_access_agent_slug' ) && Intelligence_Config::can_access_agent_slug( $slug );
	}

	echo "=== agent-slug-access-smoke ===\n";

	$reader = array( 'read', 'edit_pages', 'intelligence_read' );
	$admin  = array_merge( $reader, array( 'manage_options' ) );

	// Reader with no grants.
	$GLOBALS['intel_slug_caps'] = $reader;

	intel_slug_assert( intel_slug_allowed( '' ), 'reader may use the implicit default agent' );
	intel_slug_assert( intel_slug_allowed( 'house' ), 'reader may name the default agent' );
	intel_slug_assert( ! intel_slug_allowed( 'ledger' ), 'reader may not name another user\'s agent' );
	intel_slug_assert( ! intel_slug_allowed( 'missing' ), 'unknown agent slug is refused' );

	$search = Intelligence_SearchAbility::execute(
		array(
			'query'      => 'roadmap',
			'agent_slug' => 'ledger',
		)
	);
	intel_slug_assert( $search instanceof WP_Error && 403 === ( $search->get_error_data()['status'] ?? 0 ), 'search with another agent slug is refused with 403' );

	$read = Intelligence_ReadAbility::execute(
		array(
			'ref'        => 'slack:C1/1',
			'agent_slug' => 'ledger',
		)
	);
	intel_slug_assert( is_array( $read ) && false === ( $read['success'] ?? null ), 'read with another agent slug is refused' );

	Intelligence_Corpus_Config::$calls = array();
	$list                              = Intelligence_Corpus_List_Ability::execute( array( 'agent_slug' => 'ledger' ) );
	$get                               = Intelligence_Corpus_Get_Ability::execute(
		array(
			'slug'       => 'docs',
			'agent_slug' => 'ledger',
		)
	);
	intel_slug_assert( false === ( $list['success'] ?? null ) && false === ( $get['success'] ?? null ), 'corpus list/get with another agent slug are refused' );
	intel_slug_assert( array() === Intelligence_Corpus_Config::$calls, 'another agent\'s corpus config is not loaded' );

	Intelligence_Source_Inventory::$calls = array();
	$inventory                            = Intelligence_Rest_Sources_Controller::source_inventory( new WP_REST_Request( array( 'agent' => 'ledger' ) ) );
	intel_slug_assert( 403 === $inventory->status && array() === Intelligence_Source_Inventory::$calls, 'source inventory for another agent is refused with 403' );

	// Reader with the default agent still works.
	$list = Intelligence_Corpus_List_Ability::execute( array( 'agent_slug' => 'house' ) );
	intel_slug_assert( true === ( $list['success'] ?? null ), 'corpus list for the default agent still works' );
	$inventory = Intelligence_Rest_Sources_Controller::source_inventory( new WP_REST_Request( array( 'agent' => '' ) ) );
	intel_slug_assert( 200 === $inventory->status, 'source inventory for the default agent still works' );

	// Data Machine access grant.
	\DataMachine\Abilities\PermissionHelper::$grants = array( 2 );
	intel_slug_assert( intel_slug_allowed( 'ledger' ), 'a Data Machine access grant allows the agent' );
	\DataMachine\Abilities\PermissionHelper::$grants = array();

	// Administrator.
	$GLOBALS['intel_slug_caps'] = $admin;
	intel_slug_assert( intel_slug_allowed( 'ledger' ), 'administrator may use any agent on the site' );
	$get = Intelligence_Corpus_Get_Ability::execute(
		array(
			'slug'       => 'docs',
			'agent_slug' => 'ledger',
		)
	);
	intel_slug_assert( true === ( $get['success'] ?? null ), 'administrator corpus get for another agent works' );

	// Multisite: another site's agent.
	$GLOBALS['intel_slug_multisite'] = true;
	intel_slug_assert( ! intel_slug_allowed( 'other-site' ), 'site administrator may not use an agent scoped to another site' );
	intel_slug_assert( intel_slug_allowed( 'ledger' ), 'network-wide agent stays available to the site administrator' );
	$GLOBALS['intel_slug_superadmin'] = true;
	intel_slug_assert( intel_slug_allowed( 'other-site' ), 'super admin may use an agent scoped to another site' );

	if ( $failures > 0 ) {
		echo "FAILED: {$failures} check(s)\n";
		exit( 1 );
	}

	echo "agent-slug-access-smoke: all checks passed\n";
}
