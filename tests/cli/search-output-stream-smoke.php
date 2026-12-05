<?php
/**
 * Smoke test for keeping search CLI result output free of MCP lifecycle logs.
 *
 * Run:
 *   php tests/cli/search-output-stream-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

if ( ! defined( 'WP_CLI' ) ) {
	define( 'WP_CLI', true );
}

class WP_CLI {
	public static array $logs     = array();
	public static array $warnings = array();
	public static array $errors   = array();

	public static function log( string $message ): void {
		self::$logs[] = $message;
	}

	public static function warning( string $message ): void {
		self::$warnings[] = $message;
	}

	public static function error( string $message ): void {
		self::$errors[] = $message;
	}
}

class Intelligence_Context_Client {
	private static int $cli_log_suppression = 0;
	public static bool $wrapped_search      = false;

	public static function without_cli_logs( callable $callback ) {
		self::$wrapped_search = true;
		++self::$cli_log_suppression;
		try {
			return $callback();
		} finally {
			--self::$cli_log_suppression;
		}
	}

	public static function cli_logs_suppressed(): bool {
		return self::$cli_log_suppression > 0;
	}
}

class Intelligence_SearchAbility {
	public static function execute( array $input ): array {
		unset( $input );

		if ( ! Intelligence_Context_Client::cli_logs_suppressed() ) {
			WP_CLI::log( 'Connecting to ContextExample...' );
		}

		return array(
			'results' => array(
				array(
					'source_label' => 'Slack',
					'title'        => 'Relevant thread',
					'snippet'      => 'Search payload only.',
					'permalink'    => 'https://example.com/thread',
					'read_ref'     => 'slack:C123:1710000000.000000',
				),
			),
			'stats'   => array(),
		);
	}
}

function wp_json_encode( $value, int $flags = 0 ): string {
	return (string) json_encode( $value, $flags );
}

require_once dirname( __DIR__, 2 ) . '/inc/cli/class-intelligence-command.php';

$command = new Intelligence_Command();
$command->search( array( 'needle' ), array( 'format' => 'text' ) );

$output = implode( "\n", WP_CLI::$logs );

$failures = array();
if ( ! Intelligence_Context_Client::$wrapped_search ) {
	$failures[] = 'search execution was not wrapped in Intelligence_Context_Client::without_cli_logs()';
}

if ( false !== strpos( $output, 'Connecting to ContextExample' ) ) {
	$failures[] = 'search output included MCP connection lifecycle chatter';
}

if ( false === strpos( $output, 'providers that miss the deadline are reported as partial coverage' ) ) {
	$failures[] = 'broad text search did not emit bounded progress before remote work';
}

if ( false === strpos( $output, '[Slack] Relevant thread' ) ) {
	$failures[] = 'search result output was not rendered';
}

if ( false === strpos( $output, 'read: slack:C123:1710000000.000000' ) ) {
	$failures[] = 'search result output did not render non-URL read_ref';
}

if ( ! empty( WP_CLI::$warnings ) ) {
	$failures[] = 'search output included unexpected warning chatter';
}

WP_CLI::$logs = array();
$command->search( array( 'needle' ), array( 'format' => 'json' ) );
$json_output = implode( "\n", WP_CLI::$logs );
if ( str_contains( $json_output, 'remote coverage will return partial diagnostics' ) || ! is_array( json_decode( $json_output, true ) ) ) {
	$failures[] = 'broad JSON search did not remain a single machine-readable terminal payload';
}

if ( ! empty( $failures ) ) {
	fwrite( STDERR, "Search output stream smoke failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}

echo "Search output stream smoke passed.\n";
