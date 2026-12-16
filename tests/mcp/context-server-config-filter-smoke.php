<?php
/**
 * Proves companion integrations can enrich normalized context-server configs.
 *
 * Run: php tests/mcp/context-server-config-filter-smoke.php
 */

namespace Automattic\PhpMcpClient\Client {
	class McpClient {}
	class ClientCapabilities {}
}

namespace Automattic\PhpMcpClient\Transport {
	class StdioTransport {}
}

namespace {
	define( 'ABSPATH', __DIR__ );

	class Intelligence_Config {
		public static function allows_privileged_servers( string $agent_slug = '' ): bool {
			unset( $agent_slug );
			return true;
		}
		public static function get( string $agent_slug = '' ): array {
			unset( $agent_slug );
			return array(
				'context_servers' => array(
					'primary' => array( 'transport' => 'streamable-http' ),
				),
			);
		}
	}

	function apply_filters( $hook, $value, ...$args ) {
		if ( 'intelligence_context_server_configs' !== $hook ) {
			return $value;
		}
		$value['primary']['provider_owners'] = array( 'alpha' );
		$value['filter_agent']               = $args[0] ?? '';
		return $value;
	}

	require_once __DIR__ . '/../../inc/class-intelligence-context-client.php';

	$servers = Intelligence_Context_Client::all_server_configs( 'test-agent' );
	$failed  = array();
	if ( 'streamable-http' !== ( $servers['primary']['transport'] ?? '' ) ) {
		$failed[] = 'filter receives normalized server configuration';
	}
	if ( array( 'alpha' ) !== ( $servers['primary']['provider_owners'] ?? array() ) ) {
		$failed[] = 'filter can attach provider ownership metadata';
	}
	if ( 'test-agent' !== ( $servers['filter_agent'] ?? '' ) ) {
		$failed[] = 'filter receives the requested agent slug';
	}

	if ( ! empty( $failed ) ) {
		fwrite( STDERR, "Context-server config filter smoke failed:\n- " . implode( "\n- ", $failed ) . "\n" );
		exit( 1 );
	}

	echo "Context-server config filter smoke passed.\n";
}
