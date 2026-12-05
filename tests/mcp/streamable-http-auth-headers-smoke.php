<?php
/**
 * Smoke tests for Streamable HTTP MCP auth header resolution.
 *
 *   php tests/mcp/streamable-http-auth-headers-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Abilities {
	class AuthAbilities {}
}

namespace {
	define( 'ABSPATH', __DIR__ );

	$pass      = 0;
	$fail      = 0;
	$providers = array();

	function smoke_assert( string $label, bool $condition, string $detail = '' ): void {
		global $pass, $fail;
		if ( $condition ) {
			$pass++;
			echo "  PASS: {$label}\n";
			return;
		}

		$fail++;
		echo "  FAIL: {$label}" . ( $detail ? "\n        {$detail}" : '' ) . "\n";
	}

	function apply_filters( string $hook, $value, ...$args ) {
		unset( $args );

		if ( 'datamachine_auth_providers' === $hook ) {
			return $GLOBALS['providers'];
		}

		return $value;
	}

	class Test_Auth_Provider {
		public function is_authenticated(): bool {
			return true;
		}

		public function get_valid_access_token(): string {
			return 'resolved-token';
		}
	}

	$GLOBALS['providers'] = array( 'acme' => new Test_Auth_Provider() );

	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-context-client.php';

	$method = new ReflectionMethod( 'Intelligence_Context_Client', 'build_streamable_http_headers' );
	$proxy_method = new ReflectionMethod( 'Intelligence_Context_Client', 'streamable_http_proxy_url' );

	$base_config = array(
		'auth_provider' => 'acme',
		'headers'       => array(),
	);

	echo "[1] missing Authorization uses auth provider token\n";
	$headers = $method->invoke( null, $base_config, 'example' );
	smoke_assert( 'missing Authorization is injected', 'Bearer resolved-token' === ( $headers['Authorization'] ?? '' ) );

	echo "\n[2] placeholder Authorization uses auth provider token\n";
	$headers = $method->invoke(
		null,
		array_merge(
			$base_config,
			array(
				'headers' => array( 'Authorization' => 'Bearer ' ),
			)
		),
		'example'
	);
	smoke_assert( 'placeholder Bearer is replaced', 'Bearer resolved-token' === ( $headers['Authorization'] ?? '' ) );

	echo "\n[3] explicit Authorization remains explicit\n";
	$headers = $method->invoke(
		null,
		array_merge(
			$base_config,
			array(
				'headers' => array( 'Authorization' => 'Bearer explicit-token' ),
			)
		),
		'example'
	);
	smoke_assert( 'explicit Authorization is preserved', 'Bearer explicit-token' === ( $headers['Authorization'] ?? '' ) );

	echo "\n[4] direct HTTP proxy routes use generic server configuration\n";
	$proxy_url = $proxy_method->invoke( null, array(
		'url'       => 'https://example.test/mcp',
		'proxy_url' => 'socks5h://127.0.0.1:8080',
	) );
	smoke_assert( 'proxy_url takes precedence', 'socks5h://127.0.0.1:8080' === $proxy_url );
	$proxy_url = $proxy_method->invoke( null, array(
		'url'   => 'https://example.test/mcp',
		'proxy' => array( 'HTTPS_PROXY' => 'http://proxy.test:8080', 'HTTP_PROXY' => 'http://fallback.test:8080' ),
	) );
	smoke_assert( 'HTTPS proxy map routes HTTPS endpoints', 'http://proxy.test:8080' === $proxy_url );
	$proxy_url = $proxy_method->invoke( null, array( 'url' => 'https://example.test/mcp' ) );
	smoke_assert( 'missing proxy configuration remains unproxied', '' === $proxy_url );

	echo "\nSummary: {$pass} passed, {$fail} failed\n";
	if ( $fail > 0 ) {
		exit( 1 );
	}
}
