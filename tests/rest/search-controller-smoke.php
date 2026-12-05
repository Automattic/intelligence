<?php
/** Run with: php tests/rest/search-controller-smoke.php */
define( 'ABSPATH', __DIR__ . '/' );
class WP_Error { public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {} public function get_error_code(): string { return $this->code; } public function get_error_message(): string { return $this->message; } public function get_error_data(): mixed { return $this->data; } }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function current_user_can(): bool { return true; }
function add_action(): void {}
function register_rest_route( string $namespace, string $route, array $args ): void { $GLOBALS['routes'][ $route ] = $args; }
class WP_REST_Server { const READABLE = 'GET'; const CREATABLE = 'POST'; const EDITABLE = 'PUT'; const DELETABLE = 'DELETE'; }
class WP_REST_Response { public function __construct( public array $data, public int $status = 200 ) {} }
class WP_REST_Request implements ArrayAccess {
	public function __construct( private array $params, private string $method = 'GET' ) {}
	public function get_method(): string { return $this->method; }
	public function get_param( string $key ) { return $this->params[ $key ] ?? null; }
	public function get_json_params(): array { return $this->params; }
	public function offsetGet( mixed $key ): mixed { return $this->params[ $key ] ?? null; }
	public function offsetExists( mixed $key ): bool { return isset( $this->params[ $key ] ); }
	public function offsetSet( mixed $key, mixed $value ): void { $this->params[ $key ] = $value; }
	public function offsetUnset( mixed $key ): void { unset( $this->params[ $key ] ); }
}
class Intelligence_Capabilities { public static function can_read(): bool { return true; } }
class Intelligence_Frontend_Contracts { public static function can_view_private_surface(): bool { return true; } public static function contract(): array { return array(); } }
class Intelligence_Rest_Wiki_Controller { public static function register_routes(): void {} }
class Intelligence_Rest_Corpus_Controller { public static function register_routes(): void {} }
class Intelligence_Rest_Sources_Controller { public static function register_routes(): void {} }
class Intelligence_Rest_Memory_Controller { public static function register_routes(): void {} }
class Intelligence_Rest_YouTube_Controller { public static function register_routes(): void {} }
class Intelligence_SearchAbility { public static mixed $result = null; public static function execute( array $input ): array|WP_Error { $GLOBALS['search_input'] = $input; return self::$result ?? array( 'success' => true ); } }
class Intelligence_UpdateConfigAbility { public static function allowed_string_keys(): array { return array(); } public static function allowed_object_keys(): array { return array(); } public static function allowed_array_keys(): array { return array(); } }
class Intelligence_Search_Remote_Workflow { public static string $cancelled = ''; public static array $status = array(); public static mixed $status_result = null; public static function status( string $id, int $wait = 0 ): array|WP_Error { self::$status = array( $id, $wait ); return self::$status_result ?? array(); } public static function cancel( string $id ): array { self::$cancelled = $id; return array( 'operation' => array( 'id' => $id, 'status' => 'cancelled' ) ); } }
require_once __DIR__ . '/../../inc/api/class-intelligence-rest-controller.php';
$fails = 0;
$assert = static function ( bool $ok, string $name ) use ( &$fails ): void { echo ( $ok ? '  PASS ' : '  FAIL ' ) . $name . "\n"; $fails += $ok ? 0 : 1; };
Intelligence_Rest_Controller::register_routes();
$route = $GLOBALS['routes']['/search'][0];
$assert( 'string' === ( $route['args']['idempotency_key']['type'] ?? '' ), 'GET search route declares idempotency_key schema' );

$assert( 43 === ( $route['args']['continuation']['minLength'] ?? 0 ) && 20 === ( $route['args']['wait']['maximum'] ?? 0 ), 'GET search route constrains opaque continuation and wait budget' );
$operation_route = $GLOBALS['routes']['/search/operations/(?P<operation_id>[^/]+)'][0];
$assert( 20 === ( $operation_route['args']['wait']['maximum'] ?? 0 ), 'operation status route declares its bounded wait budget' );
Intelligence_Rest_Controller::handle_search( new WP_REST_Request( array( 'q' => 'needle', 'idempotency_key' => ' reconnect-key ' ) ) );
$assert( ' reconnect-key ' === ( $GLOBALS['search_input']['idempotency_key'] ?? null ), 'GET search forwards idempotency_key for ability normalization' );
Intelligence_Rest_Controller::handle_search( new WP_REST_Request( array( 'continuation' => str_repeat( 'a', 43 ), 'wait' => 0 ), 'POST' ) );
$assert( str_repeat( 'a', 43 ) === ( $GLOBALS['search_input']['continuation'] ?? '' ) && 0 === ( $GLOBALS['search_input']['wait'] ?? null ), 'POST search forwards continuation and zero wait unchanged' );
$status = Intelligence_Rest_Controller::handle_search_operation_status( new WP_REST_Request( array( 'operation_id' => str_repeat( 'a', 43 ), 'wait' => 99 ) ) );
$assert( 20 === ( Intelligence_Search_Remote_Workflow::$status[1] ?? 0 ) && 200 === $status->status, 'REST operation status forwards a clamped wait budget' );
$cancel = Intelligence_Rest_Controller::handle_search_operation_cancel( new WP_REST_Request( array( 'operation_id' => str_repeat( 'a', 43 ) ), 'DELETE' ) );
$assert( str_repeat( 'a', 43 ) === Intelligence_Search_Remote_Workflow::$cancelled && 'cancelled' === ( $cancel->data['operation']['status'] ?? '' ), 'REST cancellation forwards opaque continuation handles' );
foreach ( array( array( 'intelligence_search_continuation_invalid', 'GET', 400 ), array( 'intelligence_search_continuation_forbidden', 'GET', 403 ), array( 'intelligence_search_continuation_unavailable', 'POST', 503 ), array( 'intelligence_search_continuation_expired', 'POST', 410 ) ) as $case ) {
	list( $code, $method, $status_code ) = $case;
	Intelligence_SearchAbility::$result = new WP_Error( $code, 'continuation failure' );
	$response = Intelligence_Rest_Controller::handle_search( new WP_REST_Request( array( 'continuation' => 'intelligence_search_continuation_invalid' === $code ? 'invalid' : str_repeat( 'a', 43 ) ), $method ) );
	$assert( $status_code === $response->status && $code === ( $response->data['code'] ?? '' ), "primary {$method} search preserves {$code} identity and status" );
}
Intelligence_SearchAbility::$result = new WP_Error( 'workflow_transport_timed_out', 'transport failure', array( 'status' => 504 ) );
$transport = Intelligence_Rest_Controller::handle_search( new WP_REST_Request( array( 'continuation' => str_repeat( 'a', 43 ) ), 'POST' ) );
$assert( 504 === $transport->status && 'workflow_transport_timed_out' === ( $transport->data['code'] ?? '' ), 'REST preserves typed controller transport errors and their supplied status' );
Intelligence_Search_Remote_Workflow::$status_result = new WP_Error( 'workflow_terminal_conflict', 'terminal conflict', array( 'status' => 409 ) );
$terminal = Intelligence_Rest_Controller::handle_search_operation_status( new WP_REST_Request( array( 'operation_id' => 'raw-operation' ) ) );
$assert( 409 === $terminal->status && 'workflow_terminal_conflict' === ( $terminal->data['code'] ?? '' ), 'REST preserves typed controller terminal errors through the shared operation mapping' );
echo 'Search REST controller: ' . ( 13 - $fails ) . " passed, {$fails} failed\n";
exit( $fails ? 1 : 0 );
