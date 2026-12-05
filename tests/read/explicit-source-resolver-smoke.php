<?php
/**
 * Smoke test for explicit --source URL resolver param building.
 *
 * Runs via:
 *
 *   php tests/read/explicit-source-resolver-smoke.php
 *
 * @package Intelligence\Tests
 * @since 0.24.0
 */

namespace Automattic\PhpMcpClient\Client {
	class McpClient {}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	$GLOBALS['__filters'] = array();
	$GLOBALS['__executed_tools'] = array();

	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( string $hook, $value ) {
			$args = array_slice( func_get_args(), 2 );
			if ( ! empty( $GLOBALS['__filters'][ $hook ] ) ) {
				foreach ( $GLOBALS['__filters'][ $hook ] as $cb ) {
					$value = call_user_func_array( $cb, array_merge( array( $value ), $args ) );
				}
			}
			return $value;
		}
	}
	if ( ! function_exists( 'add_filter' ) ) {
		function add_filter( string $hook, callable $cb ): void {
			$GLOBALS['__filters'][ $hook ][] = $cb;
		}
	}
	if ( ! function_exists( 'wp_parse_url' ) ) {
		function wp_parse_url( $url, $component = -1 ) {
			return parse_url( $url, $component );
		}
	}
	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $data, $flags = 0 ) {
			return json_encode( $data, $flags );
		}
	}

	class Intelligence_Context_Client {
		public static function context_provider( string $slug, string $agent_slug = '', string $server_key = '' ): string {
			unset( $agent_slug, $server_key );
			return $slug;
		}

		public static function connect_all( callable $callback, string $agent_slug = '' ): array {
			unset( $agent_slug );
			return array(
				'results' => array(
					'example' => $callback( new \Automattic\PhpMcpClient\Client\McpClient(), array(), 'example' ),
				),
			);
		}

		public static function connect( callable $callback, string $agent_slug = '', string $server_key = '' ) {
			unset( $agent_slug, $server_key );
			return $callback( new \Automattic\PhpMcpClient\Client\McpClient(), array(), 'example' );
		}

		public static function load_provider( \Automattic\PhpMcpClient\Client\McpClient $client, string $provider ): array {
			unset( $client );
			if ( 'acme' === $provider ) {
				return array(
					array(
						'name'        => 'reader',
						'description' => 'Get recent posts from the Example Reader.',
						'inputSchema' => array(
							'type'       => 'object',
							'properties' => array(
								'number' => array( 'type' => 'integer' ),
							),
						),
					),
					array(
						'name'        => 'posts-text',
						'description' => 'Fetch posts and pages from a single blog with content reduced to plaintext.',
						'inputSchema' => array(
							'type'       => 'object',
							'properties' => array(
								'site'             => array( 'type' => 'string' ),
								'slugs'            => array( 'type' => 'array' ),
								'include_comments' => array( 'type' => 'boolean' ),
							),
						),
					),
				);
			}
			return array(
				array(
					'name'        => 'get',
					'description' => 'get a message or thread from a Slack URL',
					'inputSchema' => array(
						'type'       => 'object',
						'properties' => array(
							'url' => array( 'type' => 'string' ),
						),
					),
				),
				array(
					'name'        => 'messages',
					'description' => 'get recent messages from a channel',
					'inputSchema' => array(
						'type'       => 'object',
						'properties' => array(
							'channel' => array( 'type' => 'string' ),
							'limit'   => array( 'type' => 'integer' ),
						),
					),
				),
			);
		}

		public static function execute_tool( \Automattic\PhpMcpClient\Client\McpClient $client, string $provider, string $tool, array $params ): string {
			unset( $client );
			$GLOBALS['__executed_tools'][] = compact( 'provider', 'tool', 'params' );
			return wp_json_encode(
				array(
					'title' => 'Slack result',
					'text'  => 'Readable Slack content',
				)
			);
		}
	}

	require_once dirname( __DIR__, 1 ) . '/../inc/search/class-intelligence-provider-tool-resolver.php';
	require_once dirname( __DIR__, 1 ) . '/../inc/class-intelligence-mcp-response.php';
	require_once dirname( __DIR__, 1 ) . '/../inc/read/class-intelligence-read-envelope.php';
	require_once dirname( __DIR__, 1 ) . '/../inc/read/class-intelligence-read-hydration.php';
	require_once dirname( __DIR__, 1 ) . '/../inc/read/class-intelligence-read-ref-parser.php';
	require_once dirname( __DIR__, 1 ) . '/../inc/read/class-intelligence-bundled-read-resolvers.php';
	require_once dirname( __DIR__, 1 ) . '/../inc/read/class-intelligence-read-url-matchers.php';
	require_once dirname( __DIR__, 1 ) . '/../inc/read/class-intelligence-read-remote.php';
	require_once dirname( __DIR__, 1 ) . '/../inc/read/class-intelligence-read.php';

	function intel_assert( bool $cond, string $message ): void {
		if ( $cond ) {
			echo "  [PASS] {$message}\n";
			return;
		}
		echo "  [FAIL] {$message}\n";
		exit( 1 );
	}

	echo "=== explicit-source-resolver-smoke ===\n";
	Intelligence_Bundled_Read_Resolvers::register();

	echo "\n[1] explicit Slack channel URL maps via declaration\n";
	$out  = Intelligence_Read::run(
		array(
			'ref'    => 'https://example.slack.com/archives/D0EXAMPLE01',
			'source' => 'slack',
		)
	);
	$call = $GLOBALS['__executed_tools'][0] ?? array();
	intel_assert( ! empty( $out['success'] ), 'read succeeds through stub MCP path' );
	intel_assert( 'messages' === ( $call['tool'] ?? '' ), 'declared tool target selected' );
	intel_assert( 'D0EXAMPLE01' === ( $call['params']['channel'] ?? '' ), 'channel param built from declaration' );
	intel_assert( 20 === ( $call['params']['limit'] ?? null ), 'limit default carried' );
	intel_assert( 'explicit' === ( $out['resolved']['via'] ?? '' ), 'explicit source via is preserved' );

	echo "\n[2] explicit Slack message URL maps to get(url)\n";
	$GLOBALS['__executed_tools'] = array();
	$url = 'https://example.slack.com/archives/C123/p1234567890123456';
	$out = Intelligence_Read::run(
		array(
			'ref'    => $url,
			'source' => 'slack',
		)
	);
	$call = $GLOBALS['__executed_tools'][0] ?? array();
	intel_assert( ! empty( $out['success'] ), 'message URL read succeeds through stub MCP path' );
	intel_assert( 'get' === ( $call['tool'] ?? '' ), 'declared get tool target selected' );
	intel_assert( $url === ( $call['params']['url'] ?? '' ), 'url param built from declaration' );

	echo "\n[3] explicit URL without provider resolver fails before tool guessing\n";
	$GLOBALS['__executed_tools'] = array();
	$out = Intelligence_Read::run(
		array(
			'ref'    => 'https://example.wordpress.com/2026/01/01/sample-post/#comment-123',
			'source' => 'acme',
		)
	);
	intel_assert( empty( $out['success'] ), 'unresolved explicit provider URL fails cleanly' );
	intel_assert( false !== strpos( (string) ( $out['error'] ?? '' ), 'No read resolver for provider `acme` matched this URL' ), 'error explains missing provider resolver' );
	intel_assert( array() === $GLOBALS['__executed_tools'], 'no provider tool was guessed or executed' );

	echo "\n[4] provider-supplied blog comment permalink maps to posts-text with comments alias\n";
	add_filter( 'intelligence_read_resolvers', function ( array $declarations ): array {
		$declarations[] = array(
			'provider'  => 'acme',
			'resolvers' => array(
				array(
					'pattern'             => '~^https?://(?<host>[^/?#]+\.wordpress\.com)/\d{4}/\d{2}/\d{2}/(?<slug>[^/?#]+)/?(?:[?#].*)?$~i',
					'intent'              => Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_ID,
					'tool'                => 'posts-text',
					'id'                  => '$slug',
					'params'              => array(
						'site'  => 'https://$host',
						'slugs' => array( '$slug' ),
					),
					'extra_param_aliases' => array(
						'comments' => 'include_comments',
					),
				),
			),
		);
		return $declarations;
	} );

	$GLOBALS['__executed_tools'] = array();
	$url = 'https://example.wordpress.com/2026/01/01/sample-post/#comment-123';
	$out = Intelligence_Read::run(
		array(
			'ref'    => $url,
			'source' => 'acme',
		)
	);
	$call = $GLOBALS['__executed_tools'][0] ?? array();
	intel_assert( ! empty( $out['success'] ), 'Blog permalink read succeeds through stub MCP path' );
	intel_assert( 'posts-text' === ( $call['tool'] ?? '' ), 'declared posts-text target selected' );
	intel_assert( 'https://example.wordpress.com' === ( $call['params']['site'] ?? '' ), 'site param built from permalink host' );
	intel_assert( array( 'sample-post' ) === ( $call['params']['slugs'] ?? array() ), 'slugs array built from permalink slug' );
	intel_assert( true === ( $call['params']['include_comments'] ?? null ), 'comment fragment requests comments and aliases to include_comments' );
	intel_assert( '123' === ( $out['metadata']['comment_fragment']['id'] ?? '' ), 'comment fragment id is reported in metadata' );
	intel_assert( false === ( $out['metadata']['comment_fragment']['resolved'] ?? true ), 'missing comment id is diagnosed as unresolved' );
	intel_assert( ! array_key_exists( 'number', $call['params'] ?? array() ), 'reader number param is not selected' );

	echo "\nAll explicit source resolver smoke tests passed.\n";
}
