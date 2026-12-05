<?php
/**
 * Cross-plugin workflow integration against the pinned Agents API.
 *
 * The checkout comes from the `agents-api` validation dependency declared in
 * homeboy.json, which the test runner exports as AGENTS_API_PATH. Run it with
 * `homeboy review test intelligence`, or directly by supplying that variable.
 */
defined( 'ABSPATH' ) || define( 'ABSPATH', __DIR__ . '/' );

$agents_api = getenv( 'AGENTS_API_PATH' );
if ( ! is_string( $agents_api ) || '' === $agents_api ) {
	$roots      = json_decode( (string) getenv( 'HOMEBOY_WORDPRESS_DEPENDENCY_ROOTS_JSON' ), true );
	$agents_api = is_array( $roots ) ? ( $roots['agents-api'] ?? '' ) : '';
}
if ( ! is_file( $agents_api . '/src/Workflows/class-wp-agent-workflow-request-controller.php' ) ) {
	throw new RuntimeException(
		'The declared `agents-api` validation dependency did not resolve to a checkout with workflow request control. '
		. 'Run this through the test runner, or set AGENTS_API_PATH to an Agents API checkout.'
	);
}

class WP_Error {
	public function __construct( private string $code = '', private string $message = '', private mixed $data = null ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data(): mixed { return $this->data; }
}
/** @phpstan-assert-if-true WP_Error $value */
function is_wp_error( mixed $value ): bool { return $value instanceof WP_Error; }
function sanitize_key( string $value ): string { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $value ) ); }
function wp_json_encode( mixed $value, int $flags = 0, int $depth = 512 ): string { $encoded = json_encode( $value, $flags, max( 1, $depth ) ); return false === $encoded ? '' : $encoded; }
function wp_generate_uuid4(): string { static $id = 0; return 'test-' . ++$id; }
function get_current_user_id(): int { return 7; }
function wp_get_session_token(): string { return 'session-a'; }

$GLOBALS['filters'] = $GLOBALS['options'] = $GLOBALS['actions'] = $GLOBALS['workflow_test_events'] = array();
$GLOBALS['workflow_test_servers'] = array( 'alpha' => array( 'provider_owners' => array( 'github' ) ), 'beta' => array( 'provider_owners' => array( 'github' ) ) );
function add_filter( string $hook, callable $callback, int $priority = 10, int $args = 1 ): void { $GLOBALS['filters'][ $hook ][ $priority ][] = $callback; }
function add_action( string $hook, callable $callback, int $priority = 10, int $args = 1 ): void { add_filter( $hook, $callback, $priority, $args ); }
function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed { foreach ( $GLOBALS['filters'][ $hook ] ?? array() as $callbacks ) { foreach ( $callbacks as $callback ) { $value = $callback( $value, ...$args ); } } return $value; }
function do_action( string $hook, mixed ...$args ): void { foreach ( $GLOBALS['filters'][ $hook ] ?? array() as $callbacks ) { foreach ( $callbacks as $callback ) { $callback( ...$args ); } } }
function get_option( string $key, mixed $default = false ): mixed { return $GLOBALS['options'][ $key ] ?? $default; }
function update_option( string $key, mixed $value, mixed $autoload = null ): bool { $GLOBALS['options'][ $key ] = $value; return true; }
function add_option( string $key, mixed $value, mixed $deprecated = '', mixed $autoload = null ): bool { if ( isset( $GLOBALS['options'][ $key ] ) ) { return false; } $GLOBALS['options'][ $key ] = $value; return true; }
function delete_option( string $key ): bool { unset( $GLOBALS['options'][ $key ] ); return true; }
function wp_has_ability( string $name ): bool { return false; }
function wp_register_ability( string $name, array $args ): void {}
function current_user_can( string $capability ): bool { return true; }
function as_unschedule_all_actions( string $hook, ?array $args = null, string $group = '' ): void {}

/** Minimal Action Scheduler adapter: production executor owns every workflow transition. */
function as_enqueue_async_action( string $hook, array $args = array(), string $group = '' ): int {
	$id = count( $GLOBALS['actions'] ) + 1;
	$GLOBALS['actions'][ $id ] = array( 'hook' => $hook, 'args' => $args, 'group' => $group, 'claimed' => false );
	return $id;
}
eval( <<<'PHP'
class Intelligence_Context_Client {
	public static function all_server_configs( string $agent = '' ): array { return array_map( static fn( array $config ): array => $config + array( 'load_provider_tool' => 'load-provider' ), $GLOBALS['workflow_test_servers'] ); }
	public static function serves_provider_search( array $sc ): bool { return '' !== (string) ( $sc['load_provider_tool'] ?? '' ); }
}
class Intelligence_Search_Remote {
	public static function search( string $query, array $options, array $foreground = array() ): array {
		if ( class_exists( 'Intelligence_Search_Remote_Workflow' ) && Intelligence_Search_Remote_Workflow::available( $options ) ) {
			return array( 'foreground' => array_map( static fn( callable $task ): array => $task(), $foreground ) ) + Intelligence_Search_Remote_Workflow::search( $query, $options, static fn(): array => array() );
		}
		$server = $options['server_key'];
		return array( 'foreground' => array_map( static fn( callable $task ): array => $task(), $foreground ), 'results' => array( array( 'id' => $server . '-keep', 'title' => $query . ' keep', 'read_ref' => 'ref:' . $server, 'timestamp' => '2026-01-01T00:00:00Z' ), array( 'id' => $server . '-excluded', 'title' => $query . ' exclude', 'timestamp' => '2026-01-01T00:00:00Z' ), array( 'id' => $server . '-old', 'title' => $query . ' old', 'timestamp' => '2020-01-01T00:00:00Z' ), array( 'id' => $server . '-bot', 'title' => $query . ' bot', 'timestamp' => '2026-01-01T00:00:00Z', 'meta' => array( 'author' => 'bot' ) ), array( 'id' => $server . '-missing', 'title' => 'unrelated', 'timestamp' => '2026-01-01T00:00:00Z' ) ), 'stats' => array( $server . '/github' => array( 'count' => 5, 'server' => $server ) ) );
	}
}
class Intelligence_Search_Window { public static function resolve( array $opts ): array { return array_filter( $opts ); } public static function filter( array $results, array $window ): array { return array_values( array_filter( $results, static fn( array $result ): bool => empty( $window['after'] ) || (string) ( $result['timestamp'] ?? '' ) >= $window['after'] ) ); } public static function is_active( array $window ): bool { return ! empty( $window ); } }
class Intelligence_Search_Operator_Translator { public static function normalize( array $input ): array { return $input; } }
class Intelligence_Search_Local { public static function wiki(): array { return array(); } public static function memory(): array { return array(); } }
class Intelligence_Search_Abilities { public static function discover(): array { return array(); } public static function search(): array { return array( 'results' => array(), 'stats' => array() ); } }
class Intelligence_Corpus_Governance { public static function allowed_sources( array $sources ): array { return $sources; } public static function record_event( string $type, array $event ): void { $GLOBALS['workflow_test_events'][] = array( $type, $event ); } }
PHP );

$files = array(
	'src/Runtime/interface-wp-agent-run-control-store.php',
	'src/Runtime/interface-wp-agent-atomic-run-control-store.php',
	'src/Runtime/class-wp-agent-option-run-control-store.php',
	'src/Runtime/class-wp-agent-run-control.php',
	'src/Runtime/class-wp-agent-run-result-envelope.php',
	'src/Workflows/class-wp-agent-workflow-bindings.php',
	'src/Workflows/class-wp-agent-workflow-step-type-registry.php',
	'src/Workflows/class-wp-agent-workflow-spec-validator.php',
	'src/Workflows/class-wp-agent-workflow-spec.php',
	'src/Workflows/class-wp-agent-workflow-run-result.php',
	'src/Workflows/class-wp-agent-workflow-run-recorder.php',
	'src/Workflows/class-wp-agent-workflow-run-context.php',
	'src/Workflows/interface-wp-agent-workflow-branch-executor.php',
	'src/Workflows/class-wp-agent-workflow-action-scheduler-bridge.php',
	'src/Workflows/class-wp-agent-workflow-branch-store.php',
	'src/Workflows/class-wp-agent-workflow-step-executor.php',
	'src/Workflows/class-wp-agent-workflow-runner.php',
	'src/Workflows/register-agents-workflow-abilities.php',
	'src/Workflows/class-wp-agent-workflow-reconcile-lock.php',
	'src/Workflows/class-wp-agent-workflow-action-scheduler-branch-executor.php',
	'src/Workflows/class-wp-agent-workflow-scoped-drain.php',
	'src/Workflows/class-wp-agent-workflow-run-awaiter.php',
	'src/Workflows/class-wp-agent-workflow-request-controller.php',
	'src/Workflows/register-reconcile-workflow-branch.php',
	'src/Workflows/register-workflow-branch-executor.php',
	'src/Workflows/register-workflow-step-types.php',
);
foreach ( $files as $file ) { require_once $agents_api . '/' . $file; }

final class Workflow_Test_Run_Control_Store implements \AgentsAPI\AI\WP_Agent_Atomic_Run_Control_Store {
	public array $states = array();
	public function get_state( string $key ): array { return $this->states[ $key ] ?? array( 'runs' => array(), 'queues' => array(), 'events' => array() ); }
	public function save_state( string $key, array $state ): void { $this->states[ $key ] = $state; }
	public function mutate_state( string $key, callable $mutation ): mixed { $out = $mutation( $this->get_state( $key ) ); $this->save_state( $key, $out['state'] ); return $out['result']; }
}
\AgentsAPI\AI\WP_Agent_Run_Control::set_store( new Workflow_Test_Run_Control_Store() );

require_once __DIR__ . '/../../inc/search/class-intelligence-search-workflow-recorder.php';
require_once __DIR__ . '/../../inc/search/class-intelligence-search.php';
require_once __DIR__ . '/../../inc/search/class-intelligence-search-remote-workflow.php';
Intelligence_Search_Remote_Workflow::register();

final class Workflow_Test {
	public static array $failures = array();

	public static function fire_actions( string $hook ): void {
		foreach ( $GLOBALS['actions'] as $id => $action ) {
			if ( $hook !== $action['hook'] || $action['claimed'] ) { continue; }
			$GLOBALS['actions'][ $id ]['claimed'] = true;
			do_action( $hook, ...$action['args'] );
		}
	}

	/**
	 * Run branch actions and then the durable aggregate continuation they
	 * schedule. Since Automattic/agents-api#532 the last reconciled branch
	 * enqueues a `wp_agent_workflow_run_aggregate` action; that action (not
	 * the branch) enqueues the deferred resume.
	 */
	public static function fire_branches(): void {
		self::fire_actions( 'wp_agent_workflow_branch_run' );
		self::fire_actions( 'wp_agent_workflow_run_aggregate' );
	}

	public static function response( array|WP_Error $response, string $name ): array { if ( is_wp_error( $response ) ) { throw new RuntimeException( $name . ': ' . $response->get_error_message() ); } return $response; }
	public static function run( ?\AgentsAPI\AI\Workflows\WP_Agent_Workflow_Run_Result $run, string $name ): \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Run_Result { if ( null === $run ) { throw new RuntimeException( $name . ' was not recorded.' ); } return $run; }
	public static function action_count( string $hook ): int { $count = 0; foreach ( $GLOBALS['actions'] as $action ) { if ( $hook === $action['hook'] ) { ++$count; } } return $count; }
}

function workflow_assert( bool $value, string $name ): void { echo ( $value ? '  PASS ' : '  FAIL ' ) . $name . "\n"; if ( ! $value ) { Workflow_Test::$failures[] = $name; } }

echo "remote-workflow-fanout-smoke\n";
workflow_assert( Intelligence_Search_Remote_Workflow::available(), 'async executor gate selects the real Action Scheduler executor' );
$first_opts = array( 'providers' => array( 'github' ), 'workflow_wait_ms' => 1, 'limit' => 1, 'must' => array( 'needle' ) );
$first = Workflow_Test::response( Intelligence_Search_Remote_Workflow::search( 'needle', $first_opts, static fn(): array => array() ), 'initial workflow search' );
workflow_assert( 'running' === $first['operation']['status'] && $first['operation']['reconnectable'], 'real request controller returns a reconnectable bounded operation' );
workflow_assert( 2 === Workflow_Test::action_count( 'wp_agent_workflow_branch_run' ), 'same provider on two servers dispatches two real AS branches' );
workflow_assert( isset( $first['stats']['alpha/github'], $first['stats']['beta/github'] ), 'pending stats are server-scoped for same-provider branches' );

Workflow_Test::fire_branches();
// The durable aggregate resumes the run exactly once: through a deferred
// resume action when Action Scheduler supports unique actions, otherwise
// inline under the per-run reconcile lock (agents-api
// agents_workflow_resume_reconcile_continuation()). Either path is correct;
// what must hold is at most one resume action and exactly one aggregate.
workflow_assert(
	1 === Workflow_Test::action_count( 'wp_agent_workflow_run_aggregate' )
		&& Workflow_Test::action_count( 'wp_agent_workflow_run_resume' ) <= 1,
	'all branches reconcile into exactly one durable aggregate and at most one resume'
);
Workflow_Test::fire_actions( 'wp_agent_workflow_run_resume' );
$terminal = Workflow_Test::response( Intelligence_Search_Remote_Workflow::status( $first['operation']['id'] ), 'terminal workflow status' );
workflow_assert( 'succeeded' === $terminal['operation']['status'] && ! $terminal['operation']['reconnectable'], 'terminal controller result is Intelligence-normalized' );
workflow_assert( 1 === count( $terminal['results'] ) && isset( $terminal['stats']['alpha/github'], $terminal['stats']['beta/github'], $terminal['stats']['_relevance'] ), 'terminal collection retains normalized stats and applies canonical limit/relevance controls' );
$expected = Intelligence_Search::finalize(
	'needle',
	$first_opts,
	array(
		array( 'id' => 'alpha-keep', 'title' => 'needle keep', 'read_ref' => 'ref:alpha', 'timestamp' => '2026-01-01T00:00:00Z' ),
		array( 'id' => 'alpha-excluded', 'title' => 'needle exclude', 'timestamp' => '2026-01-01T00:00:00Z' ),
		array( 'id' => 'alpha-old', 'title' => 'needle old', 'timestamp' => '2020-01-01T00:00:00Z' ),
		array( 'id' => 'alpha-bot', 'title' => 'needle bot', 'timestamp' => '2026-01-01T00:00:00Z', 'meta' => array( 'author' => 'bot' ) ),
		array( 'id' => 'alpha-missing', 'title' => 'unrelated', 'timestamp' => '2026-01-01T00:00:00Z' ),
		array( 'id' => 'beta-keep', 'title' => 'needle keep', 'read_ref' => 'ref:beta', 'timestamp' => '2026-01-01T00:00:00Z' ),
		array( 'id' => 'beta-excluded', 'title' => 'needle exclude', 'timestamp' => '2026-01-01T00:00:00Z' ),
		array( 'id' => 'beta-old', 'title' => 'needle old', 'timestamp' => '2020-01-01T00:00:00Z' ),
		array( 'id' => 'beta-bot', 'title' => 'needle bot', 'timestamp' => '2026-01-01T00:00:00Z', 'meta' => array( 'author' => 'bot' ) ),
		array( 'id' => 'beta-missing', 'title' => 'unrelated', 'timestamp' => '2026-01-01T00:00:00Z' ),
	),
	array( 'alpha/github' => array( 'count' => 5, 'server' => 'alpha' ), 'beta/github' => array( 'count' => 5, 'server' => 'beta' ) ),
	$terminal['remote_operation']
);
workflow_assert( $expected['results'] === $terminal['results'] && $expected['stats'] === $terminal['stats'], 'async terminal collection has canonical synchronous finalization parity' );
workflow_assert( $terminal === Intelligence_Search_Remote_Workflow::status( $first['operation']['id'] ), 'GET status is idempotent and does not advance work' );

$result = Workflow_Test::run( ( new Intelligence_Search_Workflow_Recorder() )->find( $first['operation']['run_id'] ), 'initial workflow run' );
$large = str_repeat( 'x', 70000 );
( new Intelligence_Search_Workflow_Recorder() )->update( $result->with( array( 'output' => array( 'steps' => array( 'remote-targets' => array( 'branch_outputs' => array( 'large' => array( 'results' => array( array( 'id' => 'large', 'title' => 'needle large', 'content' => $large ) ), 'stats' => array( 'large' => array( 'count' => 1 ) ) ) ) ) ) ) ) ) );
$large_terminal = Workflow_Test::response( Intelligence_Search_Remote_Workflow::status( $first['operation']['id'] ), 'large-output workflow status' );
workflow_assert( 'large' === ( $large_terminal['results'][0]['id'] ?? '' ) && ! isset( $large_terminal['outputs'], $large_terminal['replay'] ), 'authoritative recorder output survives truncated controller evidence without workflow internals' );

$orchestrated = Intelligence_Search::run( 'needle', array( 'sources' => array( 'github' ), 'limit' => 1, 'must' => array( 'needle' ), 'exclude' => array( 'exclude' ), 'exclude_bots' => true, 'after' => '2025-01-01T00:00:00Z', 'agent_slug' => 'scoped-agent', 'workflow_wait_ms' => 1 ) );
Workflow_Test::fire_branches();
Workflow_Test::fire_actions( 'wp_agent_workflow_run_resume' );
$orchestrated_terminal = Workflow_Test::response( Intelligence_Search_Remote_Workflow::status( $orchestrated['remote_operation']['id'] ), 'orchestrated workflow status' );
$last_event = end( $GLOBALS['workflow_test_events'] );
workflow_assert( 1 === count( $orchestrated_terminal['results'] ) && str_ends_with( $orchestrated_terminal['results'][0]['id'], '-keep' ) && 'scoped-agent' === ( $last_event[1]['agent_slug'] ?? '' ), 'run persists limit, must, exclude, bot, time, and agent controls for terminal finalization' );

$retry = Intelligence_Search_Remote_Workflow::search( 'needle', array( 'providers' => array( 'github' ), 'idempotency_key' => 'retry' ), static fn(): array => array() );
$retry_again = Intelligence_Search_Remote_Workflow::search( 'needle', array( 'providers' => array( 'github' ), 'idempotency_key' => 'retry' ), static fn(): array => array() );
$fresh = Intelligence_Search_Remote_Workflow::search( 'needle', array( 'providers' => array( 'github' ) ), static fn(): array => array() );
workflow_assert( $retry['operation']['id'] === $retry_again['operation']['id'] && $retry['operation']['id'] !== $fresh['operation']['id'], 'explicit idempotency reconnects while omitted keys create fresh principal-scoped operations' );
$cancelled = Workflow_Test::response( Intelligence_Search_Remote_Workflow::cancel( $fresh['operation']['id'] ), 'cancelled workflow status' );
workflow_assert( 'cancelled' === $cancelled['operation']['status'] && ! $cancelled['operation']['cancelable'], 'cancellation records a terminal normalized operation' );

$GLOBALS['workflow_test_servers'] = array( 'a--b' => array( 'provider_owners' => array( 'c', 'b--c' ) ), 'a' => array( 'provider_owners' => array( 'c', 'b--c' ) ) );
$collision = Intelligence_Search_Remote_Workflow::search( 'collision', array( 'providers' => array( 'c', 'b--c' ), 'workflow_wait_ms' => 1 ), static fn(): array => array() );
$collision_run = Workflow_Test::run( ( new Intelligence_Search_Workflow_Recorder() )->find( $collision['operation']['run_id'] ), 'collision workflow run' );
$branches = $collision_run->get_replay_metadata()['workflow_spec_snapshot']['steps'][0]['branches'] ?? array();
$roles = array_column( $branches, 'role' );
$steps = array_map( static fn( array $branch ): string => $branch['steps'][0]['id'], $branches );
$tuples = array_map(
	static function ( array $branch ): string {
		$providers = $branch['steps'][0]['providers'];
		sort( $providers );
		return $branch['steps'][0]['server'] . '/' . implode( '+', $providers );
	},
	$branches
);
sort( $tuples );
workflow_assert( 2 === count( array_unique( $roles ) ) && 2 === count( array_unique( $steps ) ) && array( 'a--b/b--c+c', 'a/b--c+c' ) === $tuples, 'one branch per server carries its providers under collision-resistant ids' );
Workflow_Test::fire_branches();
Workflow_Test::fire_actions( 'wp_agent_workflow_run_resume' );
$collision_output = Workflow_Test::run( ( new Intelligence_Search_Workflow_Recorder() )->find( $collision['operation']['run_id'] ), 'collision workflow output' )->get_output();
workflow_assert( 2 === count( $collision_output['steps']['remote-targets']['branch_outputs'] ?? array() ), 'collision-shaped servers retain independent branch outputs' );

$GLOBALS['workflow_test_servers'] = array( 'alpha' => array( 'provider_owners' => array( 'github' ) ), 'beta' => array( 'provider_owners' => array( 'github' ) ) );
$old = Intelligence_Search_Remote_Workflow::search( 'retained', array( 'providers' => array( 'github' ), 'idempotency_key' => 'retained-run', 'workflow_wait_ms' => 1 ), static fn(): array => array() );
Workflow_Test::fire_branches();
Workflow_Test::fire_actions( 'wp_agent_workflow_run_resume' );
$old_terminal = Workflow_Test::response( Intelligence_Search_Remote_Workflow::status( $old['operation']['id'] ), 'retained workflow status' );
for ( $i = 0; $i < 101; ++$i ) {
	$next = Intelligence_Search_Remote_Workflow::search( 'later', array( 'providers' => array( 'github' ), 'idempotency_key' => 'later-' . $i, 'workflow_wait_ms' => 1 ), static fn(): array => array() );
	Workflow_Test::fire_branches();
	Workflow_Test::fire_actions( 'wp_agent_workflow_run_resume' );
	Intelligence_Search_Remote_Workflow::status( $next['operation']['id'] );
}
$action_count = Workflow_Test::action_count( 'wp_agent_workflow_branch_run' );
$reconnected = Intelligence_Search_Remote_Workflow::search( 'retained', array( 'providers' => array( 'github' ), 'idempotency_key' => 'retained-run', 'workflow_wait_ms' => 1 ), static fn(): array => array() );
$reconnected_terminal = Workflow_Test::response( Intelligence_Search_Remote_Workflow::status( $old['operation']['id'] ), 'reconnected workflow status' );
workflow_assert( $old['operation']['run_id'] === $reconnected['operation']['run_id'] && $action_count === Workflow_Test::action_count( 'wp_agent_workflow_branch_run' ) && $old_terminal['results'] === $reconnected_terminal['results'], 'per-run recorder survives browsing-index eviction and idempotent reconnect does not redispatch branches' );

echo 'Passed: ' . ( 16 - count( Workflow_Test::$failures ) ) . ', Failed: ' . count( Workflow_Test::$failures ) . "\n";
exit( empty( Workflow_Test::$failures ) ? 0 : 1 );
