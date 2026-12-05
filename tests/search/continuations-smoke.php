<?php
/** Run with: php tests/search/continuations-smoke.php */
define( 'ABSPATH', __DIR__ . '/' );
class WP_Error { public function __construct( private string $code, private string $message ) {} public function get_error_code(): string { return $this->code; } public function get_error_message(): string { return $this->message; } }
function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function wp_json_encode( mixed $value ): string { return (string) json_encode( $value ); }
function get_current_user_id(): int { return $GLOBALS['continuation_user']; }
function wp_get_session_token(): string { return 'session-' . $GLOBALS['continuation_user']; }
class Continuation_WPDB {
	public string $prefix = 'wp_'; public string $last_error = ''; public array $rows = array(); public bool $fail_insert = false;
	public function prepare( string $query, mixed ...$args ): string { foreach ( $args as $arg ) { $query = preg_replace( '/%[sd]/', is_int( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'", $query, 1 ); } return $query; }
	public function insert( string $table, array $data ): int { if ( $this->fail_insert ) { $this->last_error = 'insert failed'; return 0; } $this->rows[ $data['token_hash'] ] = (object) $data; return 1; }
	public function get_row( string $query ): ?object { preg_match_all( "/(?:token_hash|owner_hash) = '([^']+)'/", $query, $m ); $row = $this->rows[ $m[1][0] ?? '' ] ?? null; return $row && $row->owner_hash === ( $m[1][1] ?? '' ) && $row->expires_at > time() ? $row : null; }
	public function query( string $query ): int {
		if ( str_starts_with( $query, 'CREATE TABLE' ) || str_starts_with( $query, 'DELETE FROM' ) ) { return 0; }
		preg_match( "/token_hash = '([^']+)'/", $query, $token ); $row = $this->rows[ $token[1] ?? '' ] ?? null;
		if ( ! $row ) { return 0; }
		if ( str_contains( $query, 'version = version + 1' ) ) { if ( $row->lease_until > time() ) { return 0; } preg_match( "/lease_token = '([^']+)'/", $query, $lease ); $row->lease_token = $lease[1]; $row->lease_until = time() + 30; ++$row->version; return 1; }
		if ( str_contains( $query, "lease_token = ''" ) ) { $row->lease_token = ''; $row->lease_until = 0; return 1; }
		return 1;
	}
}
$GLOBALS['wpdb'] = new Continuation_WPDB(); $GLOBALS['continuation_user'] = 7;
require_once __DIR__ . '/../../inc/search/class-intelligence-search-continuations.php';
class Continuation_Controller { public int $status = 0; public int $reconnect = 0; public int $cancel = 0; public bool $terminal = true; public function get_status( string $id ): array { ++$this->status; return array( 'operation_id' => $id, 'status' => 'running', 'reconnectable' => true, 'terminal' => false ); } public function reconnect( string $id, array $opts ): array { ++$this->reconnect; return array( 'operation_id' => $id, 'status' => $this->terminal ? 'succeeded' : 'running', 'run_id' => 'run', 'reconnectable' => ! $this->terminal, 'terminal' => $this->terminal ); } public function cancel( string $id ): array { ++$this->cancel; return array( 'operation_id' => $id, 'status' => 'cancelled', 'terminal' => true ); } }
$fails = 0; $assert = static function( bool $ok, string $label ) use ( &$fails ): void { echo ( $ok ? ' PASS ' : ' FAIL ' ) . $label . "\n"; $fails += $ok ? 0 : 1; };
$token = Intelligence_Search_Continuations::create( 'internal-operation', 'needle', array( 'agent_slug' => 'alpha' ), array( 'status' => 'running', 'reconnectable' => true ), array( array( 'id' => 'local' ) ), array( 'wiki' => array( 'count' => 1 ) ) );
$controller = new Continuation_Controller(); $zero = Intelligence_Search_Continuations::resume( $token, 0, $controller );
$assert( 43 === strlen( $token ) && 1 === $controller->status && 0 === $controller->reconnect && 'local' === ( $zero['results'][0]['id'] ?? '' ), 'opaque token preserves local evidence and wait=0 does not advance work' );
$GLOBALS['continuation_user'] = 8; $denied = Intelligence_Search_Continuations::resume( $token, 1, $controller );
$assert( is_wp_error( $denied ) && 'intelligence_search_continuation_forbidden' === $denied->get_error_code(), 'principal ownership is enforced before controller access' );
$GLOBALS['continuation_user'] = 7; $advanced = Intelligence_Search_Continuations::resume( $token, 1, $controller );
$assert( ! is_wp_error( $advanced ) && 1 === $controller->reconnect && 'alpha' === ( $advanced['operation']['agent_slug'] ?? '' ), 'authorized continuation recovers stored agent routing and advances once' );
$controller->terminal = false; Intelligence_Search_Continuations::resume( $token, 20, $controller );
$assert( 5 === $controller->reconnect, 'bounded continuation wait exhausts reconnect attempts' );
$cancelled = Intelligence_Search_Continuations::cancel( $token, $controller );
$assert( ! is_wp_error( $cancelled ) && 1 === $controller->cancel && 'cancelled' === ( $cancelled['operation']['status'] ?? '' ) && ! isset( $cancelled['_controller_response'] ), 'opaque token resolves and cancels its private operation without leaking controller state' );
$GLOBALS['wpdb']->fail_insert = true; $failed = Intelligence_Search_Continuations::create( 'failed-operation', 'needle', array(), array() );
$assert( '' === $failed, 'continuation creation fails when durable insert fails' ); $GLOBALS['wpdb']->fail_insert = false; $GLOBALS['wpdb']->last_error = '';
$GLOBALS['continuation_user'] = 0; $assert( null === Intelligence_Search_Continuations::principal(), 'anonymous callers have no resumable principal' );
$GLOBALS['continuation_user'] = 7;
$settled_token = Intelligence_Search_Continuations::create( 'settled-operation', 'needle', array(), array( 'status' => 'running', 'reconnectable' => true ), array(), array() );
$settled_controller = new Continuation_Controller();
$unsettled = Intelligence_Search_Continuations::resume( $settled_token, 0, $settled_controller, null, static fn( array $response ): bool => false );
$assert( 0 === $settled_controller->reconnect && 'running' === ( $unsettled['operation']['status'] ?? '' ), 'wait=0 stays a pure status read while the run is still working' );
$settled = Intelligence_Search_Continuations::resume( $settled_token, 0, $settled_controller, null, static fn( array $response ): bool => true );
$assert( 1 === $settled_controller->reconnect && 'succeeded' === ( $settled['operation']['status'] ?? '' ), 'wait=0 records a run that background workers already finished instead of reporting it running' );
exit( $fails ? 1 : 0 );
