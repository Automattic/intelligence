<?php
/**
 * Smoke test: an unavailable auth provider fails as a prompt, actionable
 * authentication error instead of a transport timeout.
 *
 * Drives the real connect path, the real MCP client, and a real bridge. The
 * stdio upstream is a Node server that never answers `initialize`, the way
 * an MCP proxy behaves while it waits on an interactive browser login.
 *
 * Run:
 *   php tests/mcp/auth-provider-failure-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace {
	define( 'ABSPATH', __DIR__ );
	define( 'INTELLIGENCE_VERSION', 'test' );

	require_once __DIR__ . '/../../vendor/autoload.php';

	$GLOBALS['auth_smoke_filters']   = array();
	$GLOBALS['auth_smoke_providers'] = array();
	$GLOBALS['auth_smoke_servers']   = array();

	function apply_filters( string $hook, $value, ...$args ) {
		unset( $args );
		if ( 'datamachine_auth_providers' === $hook ) {
			return $GLOBALS['auth_smoke_providers'];
		}
		if ( isset( $GLOBALS['auth_smoke_filters'][ $hook ] ) ) {
			return ( $GLOBALS['auth_smoke_filters'][ $hook ] )( $value );
		}
		return $value;
	}

	function is_wp_error( $value ): bool {
		return $value instanceof Auth_Smoke_WP_Error;
	}

	class Auth_Smoke_WP_Error {
		public function __construct( private string $message ) {}

		public function get_error_message(): string {
			return $this->message;
		}
	}

	/** Real HTTP POST through PHP's stream wrapper, shaped like WordPress's. */
	function wp_remote_post( string $url, array $args ) {
		$header_lines = array();
		foreach ( (array) ( $args['headers'] ?? array() ) as $name => $value ) {
			$header_lines[] = "{$name}: {$value}";
		}
		$context = stream_context_create(
			array(
				'http' => array(
					'method'        => 'POST',
					'header'        => implode( "\r\n", $header_lines ),
					'content'       => (string) ( $args['body'] ?? '' ),
					'timeout'       => (float) ( $args['timeout'] ?? 5 ),
					'ignore_errors' => true,
				),
			)
		);
		$body = @file_get_contents( $url, false, $context );
		if ( false === $body ) {
			return new Auth_Smoke_WP_Error( 'request failed' );
		}
		$headers = $http_response_header ?? array();
		preg_match( '{HTTP/\S+ (\d+)}', (string) ( $headers[0] ?? '' ), $m );
		return array(
			'response' => array( 'code' => (int) ( $m[1] ?? 0 ) ),
			'headers'  => $headers,
			'body'     => $body,
		);
	}

	function wp_remote_retrieve_response_code( $response ): int {
		return (int) ( $response['response']['code'] ?? 0 );
	}

	function wp_remote_retrieve_header( $response, string $name ): string {
		foreach ( (array) ( $response['headers'] ?? array() ) as $line ) {
			if ( 0 === stripos( (string) $line, "{$name}:" ) ) {
				return trim( substr( (string) $line, strlen( $name ) + 1 ) );
			}
		}
		return '';
	}

	function wp_remote_retrieve_body( $response ): string {
		return (string) ( $response['body'] ?? '' );
	}

	class Intelligence_Environment {
		public static function has_shell(): bool {
			return true;
		}

		public static function is_studio(): bool {
			return false;
		}
	}

	class Intelligence_Config {
		public static function allows_privileged_servers( string $agent_slug = '' ): bool {
			unset( $agent_slug );
			return true;
		}
		public static function get( string $agent_slug = '' ): array {
			unset( $agent_slug );
			return array( 'context_servers' => $GLOBALS['auth_smoke_servers'] );
		}
	}

	/** Provider double: expired token, as reported by a real OAuth provider. */
	class Auth_Smoke_Expired_Provider {
		public function is_authenticated(): bool {
			return false;
		}

		public function get_valid_access_token(): object {
			return new class() {
				public function get_error_code(): string {
					return 'acme_auth_token_expired';
				}

				public function get_error_message(): string {
					return 'The WordPress.com token has expired.';
				}
			};
		}
	}

	require_once __DIR__ . '/../../inc/class-intelligence-context-client.php';

	$pass   = 0;
	$fail   = 0;
	$assert = static function ( bool $condition, string $message, string $detail = '' ) use ( &$pass, &$fail ): void {
		if ( $condition ) {
			++$pass;
			echo "  ok  {$message}\n";
			return;
		}
		++$fail;
		echo "  FAIL  {$message}" . ( '' !== $detail ? "\n        {$detail}" : '' ) . "\n";
	};

	$state_dir = sys_get_temp_dir() . '/intelligence-auth-smoke-' . getmypid();
	@mkdir( $state_dir, 0777, true );
	$GLOBALS['auth_smoke_filters']['intelligence_bridge_state_dir'] = static fn() => $state_dir;
	$GLOBALS['auth_smoke_providers'] = array( 'test-oauth' => new Auth_Smoke_Expired_Provider() );

	// An HTTP listener that records every request it receives.
	$http_log = "{$state_dir}/http-requests.log";
	$http     = proc_open(
		array( 'php', '-S', '127.0.0.1:0', '-t', $state_dir ),
		array( 1 => array( 'pipe', 'w' ), 2 => array( 'file', $http_log, 'a' ) ),
		$http_pipes
	);
	$http_port = 0;
	for ( $i = 0; $i < 50 && 0 === $http_port; $i++ ) {
		usleep( 100000 );
		if ( preg_match( '/127\.0\.0\.1:(\d+)/', (string) @file_get_contents( $http_log ), $m ) ) {
			$http_port = (int) $m[1];
		}
	}

	$never_answers = "{$state_dir}/never-answers.js";
	file_put_contents( $never_answers, "process.stdin.resume(); setInterval(() => {}, 1000);\n" );

	$GLOBALS['auth_smoke_servers'] = array(
		'http'  => array(
			'transport'     => 'streamable-http',
			'url'           => "http://127.0.0.1:{$http_port}/mcp",
			'server_label'  => 'HTTP Test',
			'auth_provider' => 'test-oauth',
		),
		'stdio' => array(
			'command'       => 'node',
			'args'          => array( $never_answers ),
			'proxy'         => array(),
			'server_label'  => 'Stdio Test',
			'auth_provider' => 'test-oauth',
		),
	);

	try {
		echo "[1] streamable-http with an unavailable auth provider sends no request\n";
		$assert( $http_port > 0, 'request-recording HTTP listener started' );
		$before  = substr_count( (string) @file_get_contents( $http_log ), ' /mcp' );
		$started = microtime( true );
		$http_r  = Intelligence_Context_Client::connect( static fn() => array( 'success' => true ), '', 'http' );
		$elapsed = microtime( true ) - $started;
		$after   = substr_count( (string) @file_get_contents( $http_log ), ' /mcp' );
		$assert( 'authentication' === ( $http_r['failure_class'] ?? '' ), 'classified as authentication', (string) ( $http_r['error'] ?? '' ) );
		$assert( $before === $after, 'no HTTP request reached the server' );
		$assert( $elapsed < 1.0, sprintf( 'returned immediately (%.2fs)', $elapsed ) );
		$assert( str_contains( (string) ( $http_r['error'] ?? '' ), 'The WordPress.com token has expired. (acme_auth_token_expired)' ), 'carries the provider error message and code' );
		$assert( str_contains( (string) ( $http_r['error'] ?? '' ), 'wp datamachine auth connect test-oauth' ), 'names the reconnect command' );
		$assert( in_array( 'wp datamachine auth connect test-oauth', (array) ( $http_r['next_steps'] ?? array() ), true ), 'next_steps carry the reconnect command' );

		echo "\n[2] HTTP 401 from a server is an authentication rejection\n";
		$GLOBALS['auth_smoke_providers'] = array();
		file_put_contents( "{$state_dir}/router.php", "<?php http_response_code( 401 ); echo 'unauthorized';\n" );
		proc_terminate( $http );
		$http_log_401 = "{$state_dir}/http-401.log";
		$http         = proc_open(
			array( 'php', '-S', "127.0.0.1:{$http_port}", "{$state_dir}/router.php" ),
			array( 1 => array( 'pipe', 'w' ), 2 => array( 'file', $http_log_401, 'a' ) ),
			$http_pipes
		);
		// Wait for the listener to announce itself instead of a fixed pause,
		// which loses the race on a loaded host.
		for ( $i = 0; $i < 100 && ! str_contains( (string) @file_get_contents( $http_log_401 ), 'started' ); $i++ ) {
			usleep( 100000 );
		}
		$rejected = Intelligence_Context_Client::connect( static fn() => array( 'success' => true ), '', 'http', 10.0 );
		$assert( 'authentication' === ( $rejected['failure_class'] ?? '' ), 'HTTP 401 classified as authentication', (string) ( $rejected['error'] ?? '' ) );
		$assert( empty( $rejected['timed_out'] ), 'HTTP 401 is not reported as a timeout' );
		$GLOBALS['auth_smoke_providers'] = array( 'test-oauth' => new Auth_Smoke_Expired_Provider() );

		echo "\n[3] stdio server stuck in an interactive login is bounded and classified\n";
		$started = microtime( true );
		$stdio_r = Intelligence_Context_Client::connect( static fn() => array( 'success' => true ), '', 'stdio' );
		$elapsed = microtime( true ) - $started;
		$assert( 'authentication' === ( $stdio_r['failure_class'] ?? '' ), 'classified as authentication, not timeout', (string) ( $stdio_r['error'] ?? '' ) );
		$assert( empty( $stdio_r['timed_out'] ), 'not reported as timed out' );
		$assert( $elapsed < 40.0, sprintf( 'bounded well under the 60s request timeout (%.1fs)', $elapsed ) );
		$assert( str_contains( (string) ( $stdio_r['error'] ?? '' ), 'wp datamachine auth connect test-oauth' ), 'names the reconnect command' );

		echo "\n[4] a handshake cut short by the caller's budget is not blamed on authentication\n";
		$all = Intelligence_Context_Client::connect_all( static fn() => array( 'success' => true ), '', 'stdio', 0.0, 3.0 );
		$assert( 'timeout_budget' === ( $all['servers']['stdio']['failure_class'] ?? '' ), 'budget-limited handshake stays a timeout', (string) ( $all['servers']['stdio']['failure_class'] ?? '' ) );

		echo "\n[5] connect_all keeps the authentication class when the full window was granted\n";
		// The 20s unauthenticated handshake window is granted only when the budget
		// left after transport setup still covers it. Reusing the bridge forks
		// ps/lsof ownership probes that take seconds on a loaded host, so a 30s
		// budget silently shrank the window below 20s and the run was
		// (correctly) not blamed on authentication. Leave ample headroom: the
		// handshake limit still bounds the call to ~20s.
		$all = Intelligence_Context_Client::connect_all( static fn() => array( 'success' => true ), '', 'stdio', 0.0, 120.0 );
		$assert( 'authentication' === ( $all['servers']['stdio']['failure_class'] ?? '' ), 'server status keeps authentication', (string) ( $all['servers']['stdio']['failure_class'] ?? '' ) );
		$assert( empty( $all['servers']['stdio']['timed_out'] ), 'server status is not marked timed out' );
	} finally {
		if ( is_resource( $http ) ) {
			proc_terminate( $http );
		}
		foreach ( glob( "{$state_dir}/mcp-bridge-*.json" ) ?: array() as $state_file ) {
			$state = json_decode( (string) file_get_contents( $state_file ), true );
			if ( ! empty( $state['pid'] ) ) {
				posix_kill( (int) $state['pid'], SIGTERM );
			}
		}
		usleep( 300000 );
		shell_exec( 'rm -rf ' . escapeshellarg( $state_dir ) );
	}

	echo "\nAuth provider failure smoke: {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
