<?php
/** Run with: php tests/search/remote-workflow-degradation-smoke.php */

namespace AgentsAPI\AI\Workflows {
	interface WP_Agent_Workflow_Branch_Executor {}
	interface WP_Agent_Workflow_Run_Recorder {}
	class Test_Branch_Executor implements WP_Agent_Workflow_Branch_Executor {}
	class WP_Agent_Workflow_Spec {
		public static function from_array( array $spec ): self { return new self(); }
	}
	class WP_Agent_Workflow_Runner {}
	class WP_Agent_Workflow_Run_Awaiter {}
	function register_workflow_step_type( string $type, array $args ): bool { return true; }
	class WP_Agent_Workflow_Run_Result {}
	class WP_Agent_Workflow_Request_Controller {
		public string $failure = 'lock';
		public function start( string $operation_id, WP_Agent_Workflow_Spec $spec, array $inputs, array $options ): array {
			unset( $operation_id, $spec, $inputs, $options );
			if ( 'lock' === $this->failure ) {
				throw new \RuntimeException( 'Atomic run-control lock acquisition timed out. ' . str_repeat( 'bounded ', 80 ) );
			}
			throw new \UnexpectedValueException( "Workflow controller exploded.\nNo fatal should escape." );
		}
	}
}

namespace {
	define( 'ABSPATH', __DIR__ . '/' );
	$GLOBALS['workflow_controller'] = new \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Request_Controller();

	class WP_Error {}
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function wp_json_encode( $value ): string { return (string) json_encode( $value ); }
	function wp_generate_uuid4(): string { static $id = 0; return 'deterministic-' . ++$id; }
	function get_current_user_id(): int { return 7; }
	function wp_get_session_token(): string { return 'session'; }
	function as_enqueue_async_action(): void {}
	function apply_filters( string $hook, $value, ...$args ) {
		if ( 'wp_agent_workflow_step_executor' === $hook ) {
			return new \AgentsAPI\AI\Workflows\Test_Branch_Executor();
		}
		if ( 'intelligence_search_remote_workflow_controller' === $hook ) {
			return $GLOBALS['workflow_controller'];
		}
		return $value;
	}

	class Intelligence_Context_Client {
		public static function all_server_configs( string $agent = '' ): array { return array( 'generic' => array( 'providers' => array( 'any-provider' ), 'load_provider_tool' => 'load-provider' ) ); }
		public static function serves_provider_search( array $sc ): bool { return '' !== (string) ( $sc['load_provider_tool'] ?? '' ); }
	}
	class Intelligence_Search_Workflow_Recorder implements \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Run_Recorder {}
	class Intelligence_Search_Local {
		public static function wiki( string $query, int $limit, array $window ): array {
			unset( $query, $limit, $window );
			return array( array( 'source_type' => 'wiki', 'source_label' => 'Wiki', 'id' => 'local-1', 'title' => 'Valid local evidence', 'snippet' => 'Survives remote admission failure.', 'permalink' => 'https://example.test/wiki/local-1', 'score' => 1.0 ) );
		}
		public static function memory( string $query, int $limit, string $agent ): array { return array(); }
	}
	class Intelligence_Search_Abilities {
		public static function discover(): array { return array(); }
		public static function search( string $query, array $opts ): array { return array( 'results' => array(), 'stats' => array() ); }
	}
	class Intelligence_Search_Operator_Translator { public static function normalize( array $operators ): array { return array(); } }
	class Intelligence_Search_Window {
		public static function resolve( array $opts ): array { return array(); }
		public static function filter( array $results, array $window ): array { return $results; }
		public static function is_active( array $window ): bool { return false; }
	}

	require_once __DIR__ . '/../../inc/class-intelligence-provider-diagnostics.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-search-remote-workflow.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-search-remote.php';
	require_once __DIR__ . '/../../inc/search/class-intelligence-search.php';

	$failures = 0;
	$assert   = static function ( bool $ok, string $name ) use ( &$failures ): void {
		echo ( $ok ? '  PASS ' : '  FAIL ' ) . $name . "\n";
		$failures += $ok ? 0 : 1;
	};

	$partial = Intelligence_Search::run( 'lock degradation', array( 'include_abilities' => false ) );
	$lock    = $partial['stats']['_remote_workflow:status'] ?? array();
	$diag    = array_values( array_filter( (array) ( $partial['diagnostics'] ?? array() ), static fn( array $item ): bool => 'remote_workflow_run_control_timeout' === ( $item['code'] ?? '' ) ) );
	$assert( true === ( $partial['success'] ?? false ), 'local evidence makes lock-degraded federation successful' );
	$assert( 'local-1' === ( $partial['results'][0]['id'] ?? '' ), 'valid local result survives workflow lock timeout' );
	$assert( true === ( $lock['timed_out'] ?? false ) && 'timeout_budget' === ( $lock['failure_class'] ?? '' ), 'lock timeout has a typed bounded failure stat' );
	$assert( 1 === count( $diag ) && 500 >= strlen( (string) ( $diag[0]['message'] ?? '' ) ), 'lock timeout emits canonical bounded partial-coverage diagnostics' );
	$assert( str_ends_with( (string) ( $partial['remote_operation']['status_path'] ?? '' ), rawurlencode( (string) ( $partial['remote_operation']['id'] ?? '' ) ) ), 'degraded response exposes a status reference' );
	$assert( 1 === count( (array) ( $diag[0]['next_commands'] ?? array() ) ), 'degraded response exposes one bounded retry command' );

	$GLOBALS['workflow_controller']->failure = 'exception';
	$total = Intelligence_Search::run( 'remote only', array( 'sources' => array( 'any-provider' ), 'include_abilities' => false ) );
	$codes = array_column( (array) ( $total['diagnostics'] ?? array() ), 'code' );
	$assert( false === ( $total['success'] ?? true ) && empty( $total['results'] ), 'remote-only exception remains a typed total failure' );
	$assert( in_array( 'remote_workflow_exception', $codes, true ), 'non-lock workflow exception is canonical and does not escape' );
	$assert( ! str_contains( (string) ( $total['stats']['_remote_workflow:status']['error'] ?? '' ), "\n" ), 'exception details are normalized without a stack trace' );

	echo 'Remote workflow degradation: ' . ( 9 - $failures ) . " passed, {$failures} failed\n";
	exit( $failures ? 1 : 0 );
}
