<?php
/**
 * Smoke tests for MCP source context projection.
 *
 * Runs via:
 *
 *   php tests/mcp-fetch-source-context-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Core\Steps\Fetch\Handlers {
	class FetchHandler {
		public function __construct( string $handler = '' ) {
			unset( $handler );
		}
	}
}

namespace DataMachine\Core\Steps {
	trait HandlerRegistrationTrait {
		public static function registerHandler( ...$args ): void {
			unset( $args );
		}
	}
}

namespace DataMachine\Core {
	class ExecutionContext {
		private ?int $agent_id;
		public array $logs = array();

		public function __construct( ?int $agent_id = null ) {
			$this->agent_id = $agent_id;
		}

		public function getAgentId(): ?int {
			return $this->agent_id;
		}

		public function getJobId(): ?string {
			return null;
		}

		public function getFlowStepId(): ?string {
			return null;
		}

		public function log( string $level, string $message, array $context = array() ): void {
			$this->logs[] = compact( 'level', 'message', 'context' );
		}
	}
}

namespace DataMachine\Core\Database\Agents {
	class Agents {
		public function get_agent( int $agent_id ): ?array {
			if ( 6 === $agent_id ) {
				return array( 'agent_slug' => 'wordpress-core-wiki' );
			}

			return null;
		}
	}
}

namespace DataMachine\Core\Steps\Fetch {
	class FreshCandidateCollector {}
}

namespace Automattic\PhpMcpClient\Client {
	class McpClient {}
}

namespace Intelligence\Handlers {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	class MCPFetchSettings {}
}

namespace {
	require_once __DIR__ . '/../inc/handlers/class-mcp-fetch-handler.php';

	class Intelligence_Read {
		public static array $calls = array();

		public static function run( array $opts = array() ): array {
			self::$calls[] = $opts;

			return array(
				'success'  => true,
				'title'    => 'Hydrated source',
				'body'     => 'Full hydrated body from scoped read.',
				'resolved' => array(
					'source' => 'docs',
					'tool'   => 'acme.content-authoring/posts.get',
				),
			);
		}
	}

	function intel_source_context_assert( bool $condition, string $message ): void {
		if ( $condition ) {
			echo "  [PASS] {$message}\n";
			return;
		}

		echo "  [FAIL] {$message}\n";
		exit( 1 );
	}

	echo "=== mcp-fetch-source-context-smoke ===\n";

	$reflection = new ReflectionClass( Intelligence\Handlers\MCPFetchHandler::class );
	$handler    = $reflection->newInstanceWithoutConstructor();
	$method     = $reflection->getMethod( 'bodyFromReadEnvelope' );
	$date       = $reflection->getMethod( 'dateFromReadEnvelope' );
	$agent_slug = $reflection->getMethod( 'resolveAgentSlug' );
	$hydrate    = $reflection->getMethod( 'hydrateResultItems' );

	intel_source_context_assert(
		'wordpress-core-wiki' === $agent_slug->invoke( $handler, new DataMachine\Core\ExecutionContext( 6 ) ),
		'flow execution context resolves the scoped agent slug'
	);
	intel_source_context_assert(
		'' === $agent_slug->invoke( $handler, new DataMachine\Core\ExecutionContext() ),
		'missing agent context falls back to default Intelligence config'
	);

	$body = $method->invoke(
		$handler,
		array(
			'title'    => 'Term ID bug',
			'body'     => 'Issue body text.',
			'metadata' => array(
				'html_url'                        => 'https://github.com/woocommerce/woocommerce/issues/64517',
				'state'                           => 'CLOSED',
				'stateReason'                     => 'COMPLETED',
				'closedAt'                        => '2026-05-06T08:44:43Z',
				'labels'                          => array(
					array( 'name' => 'Bug' ),
					array( 'name' => 'Reports/Analytics' ),
				),
				'closedByPullRequestsReferences' => array(
					array(
						'number' => 64548,
						'url'    => 'https://github.com/woocommerce/woocommerce/pull/64548',
					),
				),
			),
		)
	);

	intel_source_context_assert( str_starts_with( $body, 'Source context:' ), 'structured GitHub metadata is prepended' );
	intel_source_context_assert( false !== strpos( $body, 'State: CLOSED' ), 'state is included' );
	intel_source_context_assert( false !== strpos( $body, 'State reason: COMPLETED' ), 'state reason is included' );
	intel_source_context_assert( false !== strpos( $body, '#64548 https://github.com/woocommerce/woocommerce/pull/64548' ), 'closing PR is included' );
	intel_source_context_assert( str_ends_with( $body, 'Issue body text.' ), 'original body is preserved' );

	$wrapped = $method->invoke(
		$handler,
		array(
			'body'     => '{"result":{"body":"Wrapped issue body."}}',
			'metadata' => array(
				'result' => array(
					'title'        => 'Wrapped issue',
					'html_url'     => 'https://github.com/woocommerce/woocommerce/issues/64517',
					'state'        => 'closed',
					'state_reason' => 'completed',
					'created_at'   => '2026-05-01T08:12:34Z',
					'closed_at'    => '2026-05-06T08:44:43Z',
					'labels'       => array( 'Bug', 'Reports/Analytics' ),
					'body'         => 'Wrapped issue body.',
				),
			),
		)
	);

	intel_source_context_assert( false !== strpos( $wrapped, 'State: closed' ), 'wrapped result state is included' );
	intel_source_context_assert( false !== strpos( $wrapped, 'State reason: completed' ), 'wrapped result state reason is included' );
	intel_source_context_assert( str_ends_with( $wrapped, 'Wrapped issue body.' ), 'wrapped result body is preferred' );
	intel_source_context_assert( '2026-05-01T08:12:34Z' === $date->invoke( $handler, array( 'metadata' => array( 'result' => array( 'created_at' => '2026-05-01T08:12:34Z' ) ) ) ), 'wrapped result date is used as source date' );

	$blog_body = json_encode(
		array(
			'posts' => array(
				array(
					'date'         => '2023-06-09T22:01:19+00:00',
					'title'        => 'Sample Blog Post',
					'content_text' => 'Full blog page body from posts-text.',
				),
			),
		)
	);
	$blog_post = array(
		'title'    => 'Sample Blog Post',
		'body'     => $blog_body,
		'metadata' => array(),
	);

	intel_source_context_assert( 'Full blog page body from posts-text.' === $method->invoke( $handler, $blog_post ), 'read_ref JSON body posts expose full source body' );
	intel_source_context_assert( '2023-06-09T22:01:19+00:00' === $date->invoke( $handler, $blog_post ), 'read_ref JSON body posts expose source date' );
	intel_source_context_assert( '' === $date->invoke( $handler, array( 'timestamp' => '2026-05-17T00:13:39Z' ) ), 'read envelope timestamp is not treated as source date' );

	Intelligence_Read::$calls = array();
	$hydrated_result          = $hydrate->invoke(
		$handler,
		array(
			'items' => array(
				array(
					'title'    => 'Snippet source',
					'content'  => 'Snippet.',
					'metadata' => array(
						'source_url'   => 'https://example.com/2020/01/01/sample-post/',
						'mcp_raw_item' => array( 'matching_content' => array( 'Snippet.' ) ),
					),
				),
			),
		),
		'search',
		new DataMachine\Core\ExecutionContext( 6 ),
		'wordpress-core-wiki',
		'example',
		'',
		array(
			'url'             => 'https://mcp.example.test/mcp',
			'hydration_hosts' => array( 'example.com' ),
		)
	);
	intel_source_context_assert( 'Full hydrated body from scoped read.' === $hydrated_result['items'][0]['content'], 'search hit hydration replaces snippets with full source body' );
	intel_source_context_assert( 'wordpress-core-wiki' === ( Intelligence_Read::$calls[0]['agent_slug'] ?? '' ), 'search hit hydration passes scoped agent slug to read resolver' );
	intel_source_context_assert( 'example' === ( Intelligence_Read::$calls[0]['server_key'] ?? '' ), 'search hit hydration passes scoped context server to read resolver' );

	$plain = $method->invoke(
		$handler,
		array(
			'title'    => 'Plain source',
			'body'     => 'Plain body.',
			'metadata' => array( 'html_url' => 'https://example.com/plain' ),
		)
	);

	intel_source_context_assert( 'Plain body.' === $plain, 'plain URL metadata alone does not add context block' );

	echo "\nMCP source context smoke passed.\n";
}
