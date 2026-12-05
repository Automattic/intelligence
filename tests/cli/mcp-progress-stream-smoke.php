<?php
/**
 * Public MCP output stream regression smoke test.
 *
 * @package Intelligence\Tests
 */

if ( '--fixture' === ( $argv[1] ?? '' ) ) {
	define( 'ABSPATH', __DIR__ );

	class WP_CLI {
		public static function log( $message = '' ): void {
			fwrite( STDOUT, $message . PHP_EOL );
		}

		public static function error( $message ): void {
			throw new RuntimeException( $message );
		}
	}

	function wp_json_encode( $value, $flags = 0 ) {
		return json_encode( $value, $flags );
	}

	class Intelligence_Context_Client {
		public static function all_server_configs( string $agent = '' ): array {
			return array( 'fixture' => array( 'transport' => 'stdio' ) );
		}

		public static function connect( callable $callback, string $agent = '', string $server = '' ): array {
			Intelligence_CLI_Output::progress( 'Connecting to fixture...' );
			Intelligence_CLI_Output::progress( '  Bridge running on port 51920.' );
			$client = new class() {
				public function listTools(): array {
					return array( array( 'name' => 'search', 'inputSchema' => array( 'type' => 'object' ) ) );
				}
			};
			return $callback( $client, array() );
		}

		public static function safe_call_result( $client, string $tool, array $params = array(), float $timeout = 60.0 ): array {
			return array( 'success' => true, 'text' => '{"result":{"total_count":1,"url":"https://example.com/issues/1113"}}' );
		}
	}

	require_once __DIR__ . '/../../inc/cli/class-intelligence-mcp-command.php';
	( new Intelligence_MCP_Command() )->exec( array( 'fixture', 'search' ), array( 'format' => 'json', 'params' => '{}' ) );
	exit( 0 );
}

$cases = array(
	'mcp exec JSON' => array(
		'result' => array( 'total_count' => 1, 'url' => 'https://example.com/issues/1113' ),
	),
);
foreach ( $cases as $name => $expected ) {
	$process = proc_open(
		array( PHP_BINARY, '-d', 'error_reporting=-1', '-d', 'display_errors=stderr', __FILE__, '--fixture' ),
		array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ),
		$pipes
	);
	if ( ! is_resource( $process ) ) {
		throw new RuntimeException( 'Could not start CLI fixture.' );
	}
	$stdout = stream_get_contents( $pipes[1] );
	$stderr = stream_get_contents( $pipes[2] );
	fclose( $pipes[1] );
	fclose( $pipes[2] );
	$status = proc_close( $process );
	if ( 0 !== $status
		|| $expected !== json_decode( $stdout, true )
		|| str_contains( $stdout, '\\/' )
		|| ! str_contains( $stdout, "\n    \"result\": {" )
		|| "Connecting to fixture...\n  Bridge running on port 51920.\n" !== $stderr
	) {
		throw new RuntimeException( "{$name}: unexpected streams or exit status: {$status}\nstdout: {$stdout}\nstderr: {$stderr}" );
	}
	echo "ok: {$name} keeps progress on stderr and readable JSON on stdout\n";
}
