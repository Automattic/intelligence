<?php
/**
 * Smoke test for reconnecting remote search operations from WP-CLI.
 *
 * Run: php tests/cli/search-operation-status-smoke.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

if ( ! defined( 'WP_CLI' ) ) {
	define( 'WP_CLI', true );
}

class WP_Error {
	public function __construct( private string $code, private string $message ) {}
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

function wp_json_encode( $value, int $flags = 0 ): string {
	return (string) json_encode( $value, $flags );
}

function intelligence_wp_cli_command_prefix(): string {
	return 'wp --path=/runtime/nondefault';
}

class WP_CLI {
	public static array $logs   = array();
	public static array $errors = array();
	public static array $commands = array();

	public static function log( string $message ): void {
		self::$logs[] = $message;
	}

	public static function error( string $message ): void {
		self::$errors[] = $message;
	}

	public static function warning( string $message ): void {
		self::$logs[] = 'Warning: ' . $message;
	}

	public static function add_command( string $name, $callable, array $args = array() ): void {
		unset( $args );
		self::$commands[ $name ] = $callable;
	}
}

function add_action( string $hook, $callback, int $priority = 10 ): void {
	unset( $hook, $callback, $priority );
}

class Intelligence_Source_Inventory {}

class Intelligence_Provider_Diagnostics {
	public static function from_search_response( array $response ): array {
		return array();
	}

	public static function attach( array $response, array $diagnostics ): array {
		unset( $diagnostics );
		return $response;
	}
}

class Intelligence_SearchAbility {
	public static int $calls = 0;

	public static function execute( array $input ): array {
		unset( $input );
		++self::$calls;
		return array(
			'success'          => true,
			'query'            => 'needle',
			'results'          => array(),
			'stats'            => array(),
			'remote_operation' => array(
				'id'            => 'operation-pending',
				'status'        => 'running',
				'reconnectable' => true,
			),
		);
	}
}

class Intelligence_Search_Remote_Workflow {
	public static array $responses = array();
	public static array $operation_ids = array(); public static array $waits = array(); public static array $reconnect_options = array(); public static int $status_calls = 0; public static int $reconnect_calls = 0;

	public static function status( string $operation_id, int $wait = 0 ): array|WP_Error {
		self::$operation_ids[] = $operation_id;
		self::$waits[] = $wait;
		self::$status_calls += 0 === $wait ? 1 : 0;
		self::$reconnect_calls += 0 < $wait ? 1 : 0;
		if ( 0 < $wait ) { self::$reconnect_options[] = array( 'await' => array( 'time_limit_ms' => $wait * 1000 ) ); }
		return array_shift( self::$responses );
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/cli/class-intelligence-command.php';
require_once dirname( __DIR__, 2 ) . '/inc/cli/register.php';

$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "[FAIL] {$message}\n" );
		exit( 1 );
	}
	echo "[PASS] {$message}\n";
};

$reset = static function (): void {
	WP_CLI::$logs                                   = array();
	WP_CLI::$errors                                 = array();
	Intelligence_Search_Remote_Workflow::$responses = array();
	Intelligence_Search_Remote_Workflow::$operation_ids = array(); Intelligence_Search_Remote_Workflow::$waits = array(); Intelligence_Search_Remote_Workflow::$reconnect_options = array(); Intelligence_Search_Remote_Workflow::$status_calls = 0; Intelligence_Search_Remote_Workflow::$reconnect_calls = 0;
};

$registered_command = WP_CLI::$commands['intelligence'] ?? null;
$assert( 'Intelligence_Command' === $registered_command && method_exists( $registered_command, 'search_status' ), 'registered intelligence CLI surface dispatches search_status' );
$command = new $registered_command();

$reset();
$command->search( array( 'needle' ), array( 'format' => 'json' ) );
$pending = json_decode( implode( "\n", WP_CLI::$logs ), true );
$assert( 1 === Intelligence_SearchAbility::$calls, 'initial search starts one operation' );
$assert( 'operation-pending' === ( $pending['remote_operation']['id'] ?? '' ) && 'running' === ( $pending['remote_operation']['status'] ?? '' ), 'initial pending response preserves operation identity and status' );
$expected_command = "wp --path=/runtime/nondefault intelligence search-status 'operation-pending' --wait=60";
$assert( $expected_command === ( $pending['remote_operation']['follow_up_command'] ?? '' ), 'initial pending JSON response includes the registered reconnect command in the runtime context' );

$reset();
Intelligence_Search_Remote_Workflow::$responses[] = array(
	'success'   => true,
	'results'   => array(),
	'stats'     => array(),
	'operation' => array( 'id' => 'operation-pending', 'status' => 'running', 'reconnectable' => true ),
);
$command->search_status( array( 'operation-pending' ), array( 'format' => 'json' ) );
$reconnected = json_decode( implode( "\n", WP_CLI::$logs ), true );
$assert( array( 'operation-pending' ) === Intelligence_Search_Remote_Workflow::$operation_ids && 1 === Intelligence_SearchAbility::$calls, 'status reconnect reads the existing operation without starting another search' );
$assert( 'running' === ( $reconnected['operation']['status'] ?? '' ) && $expected_command === ( $reconnected['operation']['follow_up_command'] ?? '' ), 'reconnect preserves pending status and follow-up command' );
$assert( array( 0 ) === Intelligence_Search_Remote_Workflow::$waits && 1 === Intelligence_Search_Remote_Workflow::$status_calls && 0 === Intelligence_Search_Remote_Workflow::$reconnect_calls, 'ordinary raw-ID status reads do not advance an operation' );

$reset();
Intelligence_Search_Remote_Workflow::$responses[] = array(
	'success'   => true,
	'results'   => array(),
	'stats'     => array(),
	'operation' => array(
		'id'            => 'operation-stalled',
		'status'        => 'running',
		'reconnectable' => true,
		'stalled'       => true,
		'diagnostic'    => array( 'code' => 'scoped_drain_claim_failed', 'message' => 'Action Scheduler could not claim workflow actions.' ),
	),
);
$command->search_status( array( 'operation-stalled' ), array() );
$stalled_output = implode( "\n", WP_CLI::$logs );
$assert( str_contains( $stalled_output, 'Remote operation operation-stalled is stalled: Action Scheduler could not claim workflow actions. (scoped_drain_claim_failed)' ) && ! str_contains( $stalled_output, 'still pending' ), 'a stalled operation reports its drain diagnostic instead of pending' );

$reset(); Intelligence_Search_Remote_Workflow::$responses[] = array( 'success' => true, 'results' => array(), 'stats' => array(), 'operation' => array( 'id' => str_repeat( 'a', 43 ), 'status' => 'succeeded', 'reconnectable' => false ) );
$command->search_status( array( str_repeat( 'a', 43 ) ), array( 'wait' => 7, 'format' => 'json' ) );
$assert( array( 7 ) === Intelligence_Search_Remote_Workflow::$waits && 1 === Intelligence_Search_Remote_Workflow::$reconnect_calls && 7000 === ( Intelligence_Search_Remote_Workflow::$reconnect_options[0]['await']['time_limit_ms'] ?? 0 ), 'positive raw-ID wait performs one bounded reconnect' );

// A --wait beyond the remote 20-second await window must keep polling until the
// deadline instead of spending the leftover budget as a single oversized drain.
$reset();
Intelligence_Search_Remote_Workflow::$responses = array(
	array( 'success' => true, 'results' => array(), 'stats' => array(), 'operation' => array( 'id' => 'operation-draining', 'status' => 'running', 'reconnectable' => true ) ),
	array( 'success' => true, 'results' => array(), 'stats' => array(), 'operation' => array( 'id' => 'operation-draining', 'status' => 'succeeded', 'reconnectable' => false ) ),
);
$command->search_status( array( 'operation-draining' ), array( 'wait' => 25 ) );
$drain_waits = Intelligence_Search_Remote_Workflow::$waits;
$assert(
	1 < count( $drain_waits ) && 20 === $drain_waits[0] && 0 < $drain_waits[1],
	'--wait beyond the 20-second drain cap polls again with a non-zero wait'
);

$reset();
Intelligence_Search_Remote_Workflow::$responses[] = array(
	'success'   => true,
	'query'     => 'needle',
	'results'   => array( array( 'source_label' => 'Slack', 'title' => 'Remote hit', 'snippet' => 'Terminal result.' ) ),
	'stats'     => array( 'slack' => array( 'count' => 1 ) ),
	'providers' => array( array( 'provider' => 'slack', 'outcome' => 'searched', 'status' => 'available' ), array( 'provider' => 'github', 'outcome' => 'failed', 'status' => 'unreachable' ) ),
	'diagnostics' => array( array( 'code' => 'provider_transport_unavailable', 'provider' => 'github' ) ),
	'operation' => array( 'id' => 'operation-pending', 'status' => 'succeeded', 'reconnectable' => false ),
);
$command->search_status( array( 'operation-pending' ), array() );
$terminal_output = implode( "\n", WP_CLI::$logs );
$assert( str_contains( $terminal_output, '[Slack] Remote hit' ) && str_contains( $terminal_output, 'partial: evidence returned; remote coverage incomplete' ) && str_contains( $terminal_output, '! transport: github' ), 'terminal reconnect renders normalized results and partial diagnostics' );

$reset();
Intelligence_Search_Remote_Workflow::$responses[] = array(
	'success'     => false,
	'query'       => 'needle',
	'results'     => array(),
	'stats'       => array( 'slack' => array( 'count' => 0, 'error' => 'timed out' ) ),
	'providers'   => array( array( 'provider' => 'slack', 'outcome' => 'timed_out', 'status' => 'timed_out' ) ),
	'diagnostics' => array( array( 'code' => 'server_timeout', 'provider' => 'slack' ) ),
	'operation'   => array( 'id' => 'operation-pending', 'status' => 'failed', 'reconnectable' => false ),
);
$command->search_status( array( 'operation-pending' ), array() );
$assert( str_contains( implode( "\n", WP_CLI::$logs ), 'failed: no selected source completed (1 timeout)' ), 'terminal partial failure retains canonical diagnostics' );

foreach ( array( 'unknown' => 'Remote search operation was not found.', 'expired' => 'Remote search operation has expired.' ) as $code => $message ) {
	$reset();
	Intelligence_Search_Remote_Workflow::$responses[] = new WP_Error( $code, $message );
	$command->search_status( array( 'operation-pending' ), array() );
	$assert( array( $message ) === WP_CLI::$errors, $code . ' operation is reported without dispatching a replacement search' );
}

if ( ! function_exists( 'proc_open' ) ) {
	fwrite( STDERR, "Actual WP-CLI dispatch smoke requires proc_open.\n" );
	exit( 1 );
}

$runtime_root = sys_get_temp_dir() . '/intelligence-search-status-' . uniqid();
register_shutdown_function(
	static function () use ( $runtime_root ): void {
		foreach ( array( 'wp-load.php', 'wp-config.php', 'wp-settings.php', 'wp-includes/version.php', 'wp-admin/includes/admin.php' ) as $file ) {
			$path = $runtime_root . '/' . $file;
			if ( is_file( $path ) ) {
				unlink( $path );
			}
		}

		foreach ( array( 'wp-includes', 'wp-admin/includes', 'wp-admin', '' ) as $directory ) {
			$path = $runtime_root . ( '' === $directory ? '' : '/' . $directory );
			if ( is_dir( $path ) ) {
				rmdir( $path );
			}
		}
	}
);
mkdir( $runtime_root, 0777, true );
$fixture = dirname( __DIR__ ) . '/fixtures/cli/search-operation-status-command-fixture.php';
mkdir( $runtime_root . '/wp-includes', 0777, true );
mkdir( $runtime_root . '/wp-admin/includes', 0777, true );
file_put_contents( $runtime_root . '/wp-includes/version.php', '<?php $wp_version = "6.9";' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The isolated WP-CLI fixture needs WordPress core version metadata.
file_put_contents( $runtime_root . '/wp-admin/includes/admin.php', '<?php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- WP-CLI loads this core bootstrap after the command is registered.
file_put_contents( $runtime_root . '/wp-load.php', '<?php require ABSPATH . "wp-config.php";' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The isolated WP-CLI fixture needs a minimal bootstrap at its explicit --path.
file_put_contents( $runtime_root . '/wp-config.php', '<?php require ABSPATH . "wp-settings.php";' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The isolated WP-CLI fixture follows the standard config-to-settings bootstrap chain.
file_put_contents( $runtime_root . '/wp-settings.php', '<?php require ' . var_export( $fixture, true ) . ';' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- The isolated WP-CLI fixture registers its command after the settings bootstrap.
$prefix  = 'wp --path=' . escapeshellarg( $runtime_root );
$environment = getenv();
$environment['INTELLIGENCE_WP_CLI_PREFIX'] = $prefix;

$run = static function ( string $command ) use ( $environment ): array {
	$process = proc_open( array( '/bin/sh', '-c', $command ), array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes, null, $environment );
	if ( ! is_resource( $process ) ) {
		return array( 1, '', 'Could not start WP-CLI.' );
	}
	$stdout = stream_get_contents( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	return array( proc_close( $process ), $stdout, $stderr );
};

$assert_actual_wp = static function ( bool $condition, string $message, string $command, int $status, string $stdout, string $stderr ) use ( $assert, $run ): void {
	if ( ! $condition ) {
		// Resolve wp in the same shell and environment as the failed subprocess.
		list( $lookup_status, $wp_path ) = $run( 'command -v wp' );
		$wp_path = 0 === $lookup_status ? trim( $wp_path ) : '(not found)';
		$message .= "\nCommand: {$command}\nExit status: {$status}\ncommand -v wp: {$wp_path}";
		foreach ( array( 'stdout' => $stdout, 'stderr' => $stderr ) as $stream => $output ) {
			$excerpt   = substr( $output, 0, 4096 );
			$truncated = strlen( $output ) > 4096 ? "\n[truncated]" : '';
			$message .= "\n{$stream}:\n{$excerpt}{$truncated}";
		}
	}
	$assert( $condition, $message );
};

$wp_command = $prefix . ' intelligence search needle --format=json';
list( $status, $stdout, $stderr ) = $run( $wp_command );
$actual_pending = json_decode( $stdout, true );
$actual_command = (string) ( $actual_pending['remote_operation']['follow_up_command'] ?? '' );
$assert_actual_wp(
	0 === $status && str_contains( $actual_command, $runtime_root ) && str_contains( $actual_command, 'intelligence search-status' ) && str_contains( $actual_command, '--wait=60' ),
	'actual WP-CLI search emits the registered status continuation with its nondefault path and drain wait',
	$wp_command,
	$status,
	$stdout,
	$stderr
);

$wp_command = $actual_command . ' --format=json';
list( $status, $stdout, $stderr ) = $run( $wp_command );
$actual_status = json_decode( $stdout, true );
$assert_actual_wp(
	0 === $status && 'succeeded' === ( $actual_status['operation']['status'] ?? '' ),
	'actual WP-CLI dispatch drains the emitted search-status continuation to settlement',
	$wp_command,
	$status,
	$stdout,
	$stderr
);

// A resumed continuation carries two identities: `id` names the internal
// workflow run, `continuation` is the opaque token status can resume. Emitting
// `id` hands the caller an identity that no longer selects the continuation
// branch, so the next poll reports the run instead of advancing it and the
// caller loops forever. The continuation must win in both the rendered
// identity and the follow-up command.
$reset();
$continuation_token = str_repeat( 'b', 43 );
Intelligence_Search_Remote_Workflow::$responses[] = array(
	'success'          => true,
	'results'          => array(),
	'stats'            => array(),
	'operation'        => array(
		'id'            => 'intelligence-search-workflow-run-identity',
		'continuation'  => $continuation_token,
		'status'        => 'running',
		'reconnectable' => true,
	),
	'remote_operation' => array(
		'id'            => 'intelligence-search-workflow-run-identity',
		'continuation'  => $continuation_token,
		'status'        => 'running',
		'reconnectable' => true,
	),
);
$command->search_status( array( $continuation_token ), array( 'format' => 'json' ) );
$resumed          = json_decode( implode( "\n", WP_CLI::$logs ), true );
$resumed_command  = (string) ( $resumed['remote_operation']['follow_up_command'] ?? '' );
$assert(
	str_contains( $resumed_command, $continuation_token ) && ! str_contains( $resumed_command, 'workflow-run-identity' ),
	'resumed continuation emits the pollable token rather than the workflow run identity'
);

$reset();
Intelligence_Search_Remote_Workflow::$responses[] = array(
	'success'          => true,
	'results'          => array(),
	'stats'            => array(),
	'remote_operation' => array(
		'id'            => 'intelligence-search-workflow-run-identity',
		'continuation'  => $continuation_token,
		'status'        => 'running',
		'reconnectable' => true,
	),
);
$command->search_status( array( $continuation_token ), array() );
$printed = implode( "\n", WP_CLI::$logs );
$assert(
	str_contains( $printed, $continuation_token ) && ! str_contains( $printed, 'workflow-run-identity' ),
	'text rendering prints the pollable continuation token'
);
$assert( str_contains( $printed, 'check: ' ) && str_contains( $printed, '--wait=60' ), 'printed pending follow-up includes the 60-second drain wait' );

echo "Search operation status smoke passed.\n";
