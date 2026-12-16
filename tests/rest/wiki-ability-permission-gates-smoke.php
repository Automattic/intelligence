<?php
/**
 * Smoke test: wiki REST routes enforce the backing ability's own permission.
 *
 * Covers:
 *   - DELETE /intelligence/v1/wiki/<id> is gated on delete_pages, so a role
 *     with edit_pages but not delete_pages is refused.
 *   - Handlers that call an ability's execute() directly still apply that
 *     ability's registered permission callback, and return 403 without
 *     executing when it denies.
 *
 *   php tests/rest/wiki-ability-permission-gates-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

// ---------- WP stubs ----------
function current_user_can( $capability ) {
	return in_array( $capability, (array) ( $GLOBALS['__user_caps'] ?? array() ), true );
}
class WP_Error {
	private string $message;
	public function __construct( string $code = '', string $message = '' ) {
		unset( $code );
		$this->message = $message;
	}
	public function get_error_message(): string {
		return $this->message;
	}
}
function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}
function get_option( $name, $fallback = false ) {
	unset( $name );
	return $fallback;
}
function apply_filters( $hook, $value ) {
	unset( $hook );
	return $value;
}
class WP_REST_Server {
	const READABLE  = 'GET';
	const CREATABLE = 'POST';
	const EDITABLE  = 'PUT';
	const DELETABLE = 'DELETE';
}
function register_rest_route( $route_namespace, $route, $args ) {
	$GLOBALS['__registered_routes'][ $route_namespace . $route ] = $args;
	return true;
}
class WP_REST_Request {
	private array $params;
	public function __construct( array $params ) {
		$this->params = $params;
	}
	public function get_param( string $key ) {
		return $this->params[ $key ] ?? null;
	}
}
class WP_REST_Response {
	public $data;
	public int $status;
	public function __construct( $data = null, int $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}
	public function header( string $key, $value ): void {
		unset( $key, $value );
	}
}

/**
 * Minimal registered-ability double: check_permissions() applies the
 * capability configured for the ability, like a real WP_Ability.
 */
class Gate_Smoke_Ability {
	private string $capability;
	public function __construct( string $capability ) {
		$this->capability = $capability;
	}
	public function check_permissions( $input = null ) {
		unset( $input );
		return current_user_can( $this->capability );
	}
}
function wp_has_ability( string $name ): bool {
	return isset( $GLOBALS['__ability_caps'][ $name ] );
}
function wp_get_ability( string $name ) {
	$cap = $GLOBALS['__ability_caps'][ $name ] ?? null;
	return null === $cap ? null : new Gate_Smoke_Ability( $cap );
}

// Spy ability classes the controller dispatches to.
foreach ( array( 'Delete', 'Update', 'Move', 'Append', 'Patch', 'Replace_Section', 'Create' ) as $verb ) {
	eval(
		'class Intelligence_Wiki_' . $verb . '_Ability {
			public static function execute( array $input ): array {
				$GLOBALS["__executed"][] = array( __CLASS__, $input );
				return array( "success" => true, "message" => "ok", "article" => array( "id" => 1 ), "replaced" => 1, "section_start_line" => 1, "section_end_line" => 1, "replaced_lines" => 1 );
			}
		}'
	);
}

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/api/class-intelligence-rest-wiki-controller.php';

function gate_assert( bool $cond, string $message ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

echo "=== wiki-ability-permission-gates-smoke ===\n";

$GLOBALS['__ability_caps'] = array(
	'intelligence/wiki-delete' => 'delete_pages',
	'intelligence/wiki-update' => 'edit_pages',
);

// A custom role that can edit pages but not delete them.
$editor_without_delete = array( 'read', 'edit_pages' );

echo "\n[1] DELETE route permission callback requires delete_pages\n";
$GLOBALS['__registered_routes'] = array();
Intelligence_Rest_Wiki_Controller::register_routes();
$article_route = $GLOBALS['__registered_routes']['intelligence/v1/wiki/(?P<id>[\d]+)'] ?? array();
$delete_args   = null;
foreach ( $article_route as $endpoint ) {
	if ( is_array( $endpoint ) && 'DELETE' === ( $endpoint['methods'] ?? '' ) ) {
		$delete_args = $endpoint;
	}
}
gate_assert( is_array( $delete_args ), 'DELETE endpoint registered' );
$GLOBALS['__user_caps'] = $editor_without_delete;
gate_assert( false === (bool) call_user_func( $delete_args['permission_callback'] ), 'edit_pages without delete_pages is refused on DELETE' );
$GLOBALS['__user_caps'] = array( 'read', 'edit_pages', 'delete_pages' );
gate_assert( true === (bool) call_user_func( $delete_args['permission_callback'] ), 'delete_pages is allowed on DELETE' );

echo "\n[2] delete handler applies the wiki-delete ability permission\n";
$GLOBALS['__executed']  = array();
$GLOBALS['__user_caps'] = $editor_without_delete;
$response               = Intelligence_Rest_Wiki_Controller::delete_article( new WP_REST_Request( array( 'id' => 7 ) ) );
gate_assert( 403 === $response->status, 'handler returns 403 when the ability denies' );
gate_assert( array() === $GLOBALS['__executed'], 'delete ability did not execute' );

$GLOBALS['__user_caps'] = array( 'read', 'edit_pages', 'delete_pages' );
$response               = Intelligence_Rest_Wiki_Controller::delete_article( new WP_REST_Request( array( 'id' => 7 ) ) );
gate_assert( 200 === $response->status, 'handler succeeds with delete_pages' );
gate_assert( 'Intelligence_Wiki_Delete_Ability' === ( $GLOBALS['__executed'][0][0] ?? '' ), 'delete ability executed once permitted' );

echo "\n[3] other handlers honor a stricter ability capability\n";
$GLOBALS['__ability_caps']['intelligence/wiki-update'] = 'manage_options';
$GLOBALS['__executed']                                 = array();
$GLOBALS['__user_caps']                                = array( 'read', 'edit_pages' );
$response = Intelligence_Rest_Wiki_Controller::update_article( new WP_REST_Request( array( 'id' => 3, 'title' => 'x' ) ) );
gate_assert( 403 === $response->status, 'update handler returns 403 when its ability capability is raised' );
gate_assert( array() === $GLOBALS['__executed'], 'update ability did not execute' );

echo "\n[4] unregistered abilities fall back to the route gate\n";
$GLOBALS['__executed'] = array();
$response              = Intelligence_Rest_Wiki_Controller::move_article( new WP_REST_Request( array( 'id' => 3, 'parent' => 'docs' ) ) );
gate_assert( 200 === $response->status, 'move handler runs when its ability is not registered' );

echo "\nAll wiki-ability-permission-gates smoke tests passed.\n";
