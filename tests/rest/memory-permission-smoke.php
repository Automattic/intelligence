<?php
/**
 * Smoke: REST MEMORY.md reads and writes follow Data Machine's memory permission.
 *
 * Refs BET-165.
 *
 * - An Intelligence reader without Data Machine memory access cannot read
 *   MEMORY.md through `GET /intelligence/v1/memory` (route permission and
 *   callback both deny).
 * - Writes run through the registered Data Machine ability, so its
 *   permission callback applies.
 * - Without Data Machine, the disk fallback is limited to administrators.
 * - Administrators keep read and write access.
 *
 *   php tests/rest/memory-permission-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Abilities {
	class AgentMemoryAbilities {
		public static bool $loaded = true;
		public static array $calls = array();

		public static function checkMemoryPermission( $input = null ): bool {
			unset( $input );
			// Data Machine: agent-layer files require can_manage().
			return \current_user_can( 'manage_options' );
		}

		public static function getMemory( array $input ): array {
			self::$calls[] = array( 'get', $input );
			return array(
				'success' => true,
				'content' => "## Notes\nmemory body marker-kestrel\n",
			);
		}

		public static function updateMemory( array $input ): array {
			self::$calls[] = array( 'update', $input );
			return array(
				'success' => true,
				'message' => 'Memory updated.',
			);
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
	}

	class WP_REST_Server {
		const READABLE  = 'GET';
		const EDITABLE  = 'POST, PUT, PATCH';
		const CREATABLE = 'POST';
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

	class WP_Error {
		public function __construct( private string $code = '', private string $message = '' ) {}
		public function get_error_code(): string {
			return $this->code;
		}
		public function get_error_message(): string {
			return $this->message;
		}
	}

	class WP_Ability {}

	/** Ability double: execute() enforces the permission callback like WP_Ability. */
	class Intel_Memory_Ability_Double extends WP_Ability {
		public function __construct( private string $method ) {}
		public function execute( array $input ) {
			if ( ! \DataMachine\Abilities\AgentMemoryAbilities::checkMemoryPermission( $input ) ) {
				return new WP_Error( 'ability_invalid_permissions', 'Ability permission denied.' );
			}
			return call_user_func( array( '\DataMachine\Abilities\AgentMemoryAbilities', $this->method ), $input );
		}
	}

	$GLOBALS['intel_mem_caps']      = array();
	$GLOBALS['intel_mem_abilities'] = true;

	function current_user_can( $cap ) {
		return in_array( $cap, $GLOBALS['intel_mem_caps'], true );
	}
	function is_wp_error( $thing ) {
		return $thing instanceof WP_Error;
	}
	function apply_filters( $hook, $value ) {
		unset( $hook );
		return $value;
	}
	function sanitize_key( $key ) {
		return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $key ) );
	}
	function get_option( $key, $default_value = false ) {
		unset( $key );
		return $default_value;
	}
	function wp_get_ability( string $slug ) {
		if ( ! $GLOBALS['intel_mem_abilities'] ) {
			return null;
		}
		$map = array(
			'datamachine/get-agent-memory'    => 'getMemory',
			'datamachine/update-agent-memory' => 'updateMemory',
		);
		return isset( $map[ $slug ] ) ? new Intel_Memory_Ability_Double( $map[ $slug ] ) : null;
	}

	$root = dirname( __DIR__, 2 );
	require_once $root . '/inc/class-intelligence-capabilities.php';
	require_once $root . '/inc/class-intelligence-runtime-capabilities.php';
	require_once $root . '/inc/class-intelligence-config.php';
	require_once $root . '/inc/api/class-intelligence-rest-memory-controller.php';

	$failures = 0;
	function intel_mem_assert( bool $condition, string $message ): void {
		global $failures;
		echo ( $condition ? '  [PASS] ' : '  [FAIL] ' ) . $message . "\n";
		if ( ! $condition ) {
			++$failures;
		}
	}

	echo "=== memory-permission-smoke ===\n";

	$editor = array( 'read', 'edit_pages', 'edit_others_pages', 'read_private_pages' );
	$admin  = array_merge( $editor, array( 'manage_options' ) );

	$read_route_permission = static function (): bool {
		$check = method_exists( 'Intelligence_Rest_Memory_Controller', 'can_read_memory' )
			? array( 'Intelligence_Rest_Memory_Controller', 'can_read_memory' )
			: array( 'Intelligence_Rest_Memory_Controller', 'can_read' );
		return (bool) call_user_func( $check, new WP_REST_Request() );
	};

	// Reader without Data Machine memory access.
	$GLOBALS['intel_mem_caps'] = $editor;
	\DataMachine\Abilities\AgentMemoryAbilities::$calls = array();

	intel_mem_assert( false === $read_route_permission(), 'reader without memory access fails the read route permission' );
	$response = Intelligence_Rest_Memory_Controller::get_memory( new WP_REST_Request() );
	intel_mem_assert( 403 === $response->status, 'reader without memory access gets 403 from the read callback' );
	intel_mem_assert( ! str_contains( (string) json_encode( $response->data ), 'marker-kestrel' ), 'memory content is not returned to that reader' );
	intel_mem_assert( array() === \DataMachine\Abilities\AgentMemoryAbilities::$calls, 'memory is not loaded for that reader' );

	$response = Intelligence_Rest_Memory_Controller::update_memory( new WP_REST_Request( array( 'content' => 'x' ) ) );
	intel_mem_assert( 403 === $response->status, 'write runs through the Data Machine ability permission' );
	intel_mem_assert( array() === \DataMachine\Abilities\AgentMemoryAbilities::$calls, 'memory is not written for that reader' );

	// Ability registry unavailable: the same permission is applied directly.
	$GLOBALS['intel_mem_abilities'] = false;
	$response                       = Intelligence_Rest_Memory_Controller::update_memory( new WP_REST_Request( array( 'content' => 'x' ) ) );
	intel_mem_assert( 403 === $response->status, 'write without a registered ability still checks memory permission' );
	$GLOBALS['intel_mem_abilities'] = true;

	// Administrator keeps access.
	$GLOBALS['intel_mem_caps'] = $admin;
	intel_mem_assert( true === $read_route_permission(), 'administrator passes the read route permission' );
	$response = Intelligence_Rest_Memory_Controller::get_memory( new WP_REST_Request( array( 'section' => 'Notes' ) ) );
	intel_mem_assert( 200 === $response->status && str_contains( (string) ( $response->data['content'] ?? '' ), 'marker-kestrel' ), 'administrator reads MEMORY.md' );
	$response = Intelligence_Rest_Memory_Controller::update_memory( new WP_REST_Request( array( 'content' => 'y' ) ) );
	intel_mem_assert( 200 === $response->status, 'administrator writes MEMORY.md' );

	if ( $failures > 0 ) {
		echo "FAILED: {$failures} check(s)\n";
		exit( 1 );
	}

	echo "memory-permission-smoke: all checks passed\n";
}
