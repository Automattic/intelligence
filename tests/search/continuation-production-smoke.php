<?php
/** Run with: php tests/search/continuation-production-smoke.php */

namespace AgentsAPI\AI\Workflows {
	interface WP_Agent_Workflow_Run_Recorder {}
	class WP_Agent_Workflow_Request_Controller {
		public int $status_calls = 0;
		public int $reconnect_calls = 0;
		public array $reconnect_options = array();
		public int $cancel_calls = 0;
		public bool $cancelled = false;
		public $during_reconnect = null;
		public function get_status( string $operation_id ): array { ++$this->status_calls; return array( 'operation_id' => $operation_id, 'status' => $this->cancelled ? 'cancelled' : 'running', 'reconnectable' => ! $this->cancelled, 'terminal' => $this->cancelled ); }
		public function reconnect( string $operation_id, array $options ): array { $this->reconnect_options[] = $options; ++$this->reconnect_calls; if ( is_callable( $this->during_reconnect ) ) { ( $this->during_reconnect )(); } return array( 'operation_id' => $operation_id, 'run_id' => 'terminal-run', 'status' => 'succeeded', 'reconnectable' => false, 'terminal' => true ); }
		public function cancel( string $operation_id ): array { ++$this->cancel_calls; $this->cancelled = true; return array( 'operation_id' => $operation_id, 'status' => 'cancelled', 'reconnectable' => false, 'terminal' => true ); }
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	class WP_Error { public function __construct( private string $code, private string $message ) {} public function get_error_code(): string { return $this->code; } public function get_error_message(): string { return $this->message; } }
	function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
	function wp_json_encode( mixed $value ): string { return (string) json_encode( $value ); }
	function get_current_user_id(): int { return 7; }
	function wp_get_session_token(): string { return 'durable-session'; }
	function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed { unset( $args ); return 'intelligence_search_remote_workflow_controller' === $hook ? $GLOBALS['production_controller'] : $value; }

	class Production_WPDB {
		public string $prefix = 'wp_'; public string $last_error = ''; public static array $rows = array();
		public function prepare( string $query, mixed ...$args ): string { foreach ( $args as $arg ) { $query = preg_replace( '/%[sd]/', is_int( $arg ) ? (string) $arg : "'" . addslashes( (string) $arg ) . "'", $query, 1 ); } return $query; }
		public function insert( string $table, array $data ): int { unset( $table ); self::$rows[ $data['token_hash'] ] = (object) $data; return 1; }
		public function get_row( string $query ): ?object { preg_match_all( "/(?:token_hash|owner_hash) = '([^']+)'/", $query, $matches ); $row = self::$rows[ $matches[1][0] ?? '' ] ?? null; return $row && $row->owner_hash === ( $matches[1][1] ?? '' ) && $row->expires_at > time() ? clone $row : null; }
		public function query( string $query ): int {
			if ( str_starts_with( $query, 'CREATE TABLE' ) || str_starts_with( $query, 'DELETE FROM' ) ) { return 0; }
			preg_match( "/token_hash = '([^']+)'/", $query, $token ); $row = self::$rows[ $token[1] ?? '' ] ?? null;
			if ( ! $row ) { return 0; }
			if ( str_contains( $query, 'version = version + 1' ) ) { preg_match( '/version = ([0-9]+)/', $query, $version ); if ( $row->lease_until > time() || (int) ( $version[1] ?? -1 ) !== $row->version ) { return 0; } preg_match( "/lease_token = '([^']+)'/", $query, $lease ); $row->lease_token = $lease[1]; $row->lease_until = time() + 30; ++$row->version; return 1; }
			if ( str_contains( $query, 'replay_json = ' ) ) { preg_match( "/replay_json = '([^']*)'/", $query, $json ); preg_match( '/replay_expires_at = ([0-9]+)/', $query, $expires ); preg_match( "/lease_token = '([^']+)'/", $query, $lease ); preg_match( '/version = ([0-9]+)/', $query, $version ); if ( ( $lease[1] ?? '' ) !== $row->lease_token || (int) ( $version[1] ?? -1 ) !== $row->version ) { return 0; } $row->replay_json = stripslashes( $json[1] ?? '' ); $row->replay_expires_at = (int) ( $expires[1] ?? 0 ); return 1; }
			if ( str_contains( $query, "lease_token = ''" ) ) { preg_match( "/lease_token = '([^']+)' AND version = ([0-9]+)/", $query, $lease ); if ( ( $lease[1] ?? '' ) !== $row->lease_token || (int) ( $lease[2] ?? -1 ) !== $row->version ) { return 0; } $row->lease_token = ''; $row->lease_until = 0; return 1; }
			return 1;
		}
	}
	class Production_Run { public static array $output = array( 'results' => array( array( 'id' => 'remote' ) ), 'stats' => array( 'remote' => array( 'count' => 1 ) ) ); public function to_array(): array { return array( 'output' => self::$output ); } }
	class Intelligence_Search_Workflow_Recorder implements \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Run_Recorder { public function find( string $run_id ): ?Production_Run { return 'terminal-run' === $run_id ? new Production_Run() : null; } }
	class Intelligence_Search { public static function finalize( string $query, array $opts, array $results, array $stats, ?array $operation = null ): array { return array( 'success' => true, 'query' => $query, 'results' => $results, 'stats' => $stats, 'remote_operation' => $operation ); } }

	$GLOBALS['wpdb'] = new Production_WPDB();
	require_once __DIR__ . '/../../inc/search/class-intelligence-search-continuations.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-search-remote-workflow.php';
	$fails = 0; $assert = static function ( bool $ok, string $label ) use ( &$fails ): void { echo ( $ok ? ' PASS ' : ' FAIL ' ) . $label . "\n"; $fails += $ok ? 0 : 1; };
	$reset_controller = static function ( \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Request_Controller $controller ): void { $GLOBALS['production_controller'] = $controller; $property = new \ReflectionProperty( Intelligence_Search_Remote_Workflow::class, 'controller' ); $property->setValue( null, null ); };

	$token = Intelligence_Search_Continuations::create( 'private-operation', 'needle', array( 'agent_slug' => 'alpha' ), array( 'status' => 'running', 'reconnectable' => true ), array( array( 'id' => 'local' ) ), array( 'wiki' => array( 'count' => 1 ) ) );
	$first = new \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Request_Controller(); $reset_controller( $first );
	$completed = Intelligence_Search_Remote_Workflow::continue( $token, 1 );
	$assert( array( 'local', 'remote' ) === array_column( $completed['results'] ?? array(), 'id' ) && 1 === $first->reconnect_calls && 1 === ( $completed['stats']['wiki']['count'] ?? 0 ) && 1 === ( $completed['operation']['wait']['reconnects'] ?? 0 ), 'production continuation merges persisted local evidence with terminal remote output and exposes the bounded wait' );
	$reloaded = new \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Request_Controller(); $GLOBALS['wpdb'] = new Production_WPDB(); $reset_controller( $reloaded );
	$replay = Intelligence_Search_Remote_Workflow::continue( $token, 20 );
	$assert( array( 'local', 'remote' ) === array_column( $replay['results'] ?? array(), 'id' ) && 0 === $reloaded->status_calls && 0 === $reloaded->reconnect_calls, 'terminal result survives a persistence reload and replays without controller work' );

	$cancel_evidence = str_repeat( 'x', 20000 );
	$cancel_token = Intelligence_Search_Continuations::create( 'cancel-operation', 'needle', array(), array( 'status' => 'running', 'reconnectable' => true ), array( array( 'id' => 'local-cancel', 'snippet' => $cancel_evidence ) ) );
	$cancelling = new \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Request_Controller(); $reset_controller( $cancelling );
	$cancelled = Intelligence_Search_Remote_Workflow::cancel( $cancel_token );
	$after_cancel = new \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Request_Controller(); $reset_controller( $after_cancel );
	$cancel_replay = Intelligence_Search_Remote_Workflow::continue( $cancel_token, 20 );
	$assert( 'cancelled' === ( $cancelled['operation']['status'] ?? '' ) && 'cancelled' === ( $cancel_replay['operation']['status'] ?? '' ) && $cancel_evidence === ( $cancel_replay['results'][0]['snippet'] ?? '' ) && 0 === $after_cancel->status_calls && 0 === $after_cancel->reconnect_calls, 'production cancellation replays terminal local evidence above 16 KiB after reload without controller work' );

	Production_Run::$output = array( 'results' => array( array( 'id' => 'remote-large', 'snippet' => str_repeat( 's', 70000 ) ) ), 'stats' => array( 'remote' => array( 'count' => 1, 'completeness' => 'complete' ) ) );
	$large_token = Intelligence_Search_Continuations::create( 'large-operation', 'needle', array(), array( 'status' => 'running', 'reconnectable' => true ), array( array( 'id' => 'local-large' ) ), array( 'wiki' => array( 'count' => 1 ) ) );
	$large_controller = new \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Request_Controller(); $reset_controller( $large_controller );
	$large = Intelligence_Search_Remote_Workflow::continue( $large_token, 1 );
	$large_row = Production_WPDB::$rows[ hash( 'sha256', $large_token ) ];
	$large_reloaded = new \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Request_Controller(); $reset_controller( $large_reloaded );
	$large_replay = Intelligence_Search_Remote_Workflow::continue( $large_token, 20 );
	$assert( ! is_wp_error( $large ) && strlen( wp_json_encode( $large ) ) > 65536 && strlen( $large_row->replay_json ) <= 65536 && true === ( $large_replay['success'] ?? false ) && 'remote-large' === ( $large_replay['results'][1]['id'] ?? '' ) && 1 === ( $large_replay['stats']['remote']['count'] ?? 0 ) && 0 === $large_reloaded->reconnect_calls, 'successful terminal envelopes above 64 KiB persist a deterministic bounded replay with typed results and stats' );

	Production_Run::$output = array( 'results' => array( array( 'id' => 'remote-race' ) ), 'stats' => array( 'remote' => array( 'count' => 1 ) ) );
	$race_token = Intelligence_Search_Continuations::create( 'race-operation', 'needle', array(), array( 'status' => 'running', 'reconnectable' => true ) );
	$racing = new \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Request_Controller();
	$racing->during_reconnect = static function () use ( $race_token ): void { $GLOBALS['race_cancel'] = Intelligence_Search_Remote_Workflow::cancel( $race_token ); };
	$reset_controller( $racing );
	$raced = Intelligence_Search_Remote_Workflow::continue( $race_token, 1 );
	Production_WPDB::$rows[ hash( 'sha256', $race_token ) ]->replay_expires_at = time() - 1;
	$after_success = Intelligence_Search_Remote_Workflow::cancel( $race_token );
	$assert( 0 === $racing->cancel_calls && 'running' === ( $GLOBALS['race_cancel']['operation']['status'] ?? '' ) && 'succeeded' === ( $raced['operation']['status'] ?? '' ) && 'succeeded' === ( $after_success['operation']['status'] ?? '' ), 'contended cancellation cannot overwrite a fenced successful replay and cancel-after-success returns that replay even after its read TTL' );

	$raw_id = 'intelligence-search-' . hash( 'sha256', "7\0durable-session" ) . '-raw';
	$raw = new \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Request_Controller(); $reset_controller( $raw );
	Intelligence_Search_Remote_Workflow::status( $raw_id, 0 );
	Intelligence_Search_Remote_Workflow::status( $raw_id, 99 );
	$assert( 1 === $raw->status_calls && 1 === $raw->reconnect_calls && 20000 === ( $raw->reconnect_options[0]['await']['time_limit_ms'] ?? 0 ), 'raw operation IDs treat wait=0 as a status read and bound positive waits before reconnecting' );
	exit( $fails ? 1 : 0 );
}
