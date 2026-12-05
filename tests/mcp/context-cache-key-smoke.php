<?php
/**
 * Smoke test for principal-scoped context-server cache keys.
 *
 * Run:
 *   php tests/mcp/context-cache-key-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace Automattic\PhpMcpClient\Client {
	class McpClient {}
	class ClientCapabilities {}
}

namespace Automattic\PhpMcpClient\Transport {
	class StdioTransport {
		public function __construct( string $command = '', array $args = array() ) {
			unset( $command, $args );
		}
	}
}

namespace DataMachine\Abilities {
	class AuthAbilities {}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}
	$GLOBALS['intelligence_cache_key_user_id'] = 1;
	$GLOBALS['intelligence_cache_key_token'] = 'first-secret-token';
	function get_current_user_id(): int { return (int) $GLOBALS['intelligence_cache_key_user_id']; }
	function apply_filters( string $hook, $value ) {
		if ( 'datamachine_auth_providers' !== $hook ) {
			return $value;
		}
		return array(
			'test-auth' => new class {
				public function is_authenticated(): bool { return true; }
				public function get_valid_access_token(): string { return (string) $GLOBALS['intelligence_cache_key_token']; }
			},
		);
	}

	require_once __DIR__ . '/../../inc/class-intelligence-context-client.php';

	$pass = 0;
	$fail = 0;
	$assert = static function ( bool $condition, string $message ) use ( &$pass, &$fail ): void {
		if ( $condition ) {
			++$pass;
			echo "  ok  {$message}\n";
			return;
		}
		++$fail;
		echo "  FAIL  {$message}\n";
	};

	$key_method = new \ReflectionMethod( Intelligence_Context_Client::class, 'connection_cache_key' );
	$config = array( 'auth_provider' => 'test-auth' );
	$first = $key_method->invoke( null, 'context', 'agent-a', $config );

	$GLOBALS['intelligence_cache_key_user_id'] = 2;
	$second_user = $key_method->invoke( null, 'context', 'agent-a', $config );
	$GLOBALS['intelligence_cache_key_user_id'] = 1;
	$second_agent = $key_method->invoke( null, 'context', 'agent-b', $config );
	$GLOBALS['intelligence_cache_key_token'] = 'second-secret-token';
	$second_token = $key_method->invoke( null, 'context', 'agent-a', $config );

	$assert( $first !== $second_user, 'different WordPress principals receive isolated connection cache keys' );
	$assert( $first !== $second_agent, 'different agents receive isolated connection cache keys' );
	$assert( $first !== $second_token, 'refreshed auth credentials receive isolated connection cache keys' );
	$assert( ! str_contains( $first, 'first-secret-token' ), 'cache key stores no raw bearer token' );

	echo "\nContext cache key smoke: {$pass} passed, {$fail} failed\n";
	exit( $fail > 0 ? 1 : 0 );
}
