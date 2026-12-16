<?php
/**
 * MCP fetch hydration reads only remote sources on valid external hosts.
 *
 *   php tests/mcp/hydration-remote-only-smoke.php
 *
 * Refs BET-139.
 *
 * @package Intelligence\Tests
 */

namespace Automattic\PhpMcpClient\Client {
	if ( ! class_exists( McpClient::class, false ) ) {
		class McpClient {}
	}
}

namespace DataMachine\Core {
	if ( ! class_exists( ExecutionContext::class, false ) ) {
		class ExecutionContext {
			/** @var array<int,array{level:string,message:string,context:array}> */
			public array $logs = array();

			public function log( string $level, string $message, array $context = array() ): void {
				$this->logs[] = compact( 'level', 'message', 'context' );
			}

			public function getJobId(): int {
				return 139;
			}

			public function getFlowStepId(): string {
				return 'mcp-hydration-smoke';
			}

			public function getAgentId(): ?int {
				return null;
			}
		}
	}
}

namespace DataMachine\Core\Steps {
	if ( ! trait_exists( HandlerRegistrationTrait::class, false ) ) {
		trait HandlerRegistrationTrait {
			public static function registerHandler( string $slug, string $type, string $class, string $label, string $description, bool $requires_auth = false, $auth_provider = null, $settings_class = null, $extra = null ): void {}
		}
	}
}

namespace DataMachine\Core\Steps\Fetch {
	use DataMachine\Core\ExecutionContext;

	if ( ! class_exists( FreshCandidateCollector::class, false ) ) {
		class FreshCandidateCollector {
			public function __construct( ExecutionContext $context, int $max_items = 0 ) {}
		}
	}
}

namespace DataMachine\Core\Steps\Fetch\Handlers {
	if ( ! class_exists( FetchHandler::class, false ) ) {
		abstract class FetchHandler {
			public function __construct( string $slug ) {}
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
	}

	$GLOBALS['intel_hydration_pre_read'] = array();
	$GLOBALS['intel_hydration_wiki']     = array();

	function __( string $text, string $domain = 'default' ): string {
		unset( $domain );
		return $text;
	}
	function wp_json_encode( $data, $flags = 0 ) {
		return json_encode( $data, $flags );
	}
	function absint( $value ): int {
		return abs( (int) $value );
	}
	function do_action( string $hook, ...$args ): void {
		unset( $hook, $args );
	}
	function is_wp_error( $value ): bool {
		unset( $value );
		return false;
	}
	function home_url(): string {
		return 'https://site.example.test';
	}
	function wp_parse_url( $url, $component = -1 ) {
		return parse_url( $url, $component );
	}
	function esc_url_raw( $url ): string {
		return (string) $url;
	}
	function get_permalink( $id ): string {
		return 'https://site.example.test/wiki/page-' . (int) $id . '/';
	}
	function apply_filters( string $hook, $value, ...$args ) {
		if ( 'intelligence_pre_read_ref' === $hook ) {
			$ref                                   = (string) ( $args[0] ?? '' );
			$GLOBALS['intel_hydration_pre_read'][] = $ref;
			if ( 'remote_url' !== ( $args[1]['kind'] ?? '' ) ) {
				return null;
			}
			return Intelligence_Read_Envelope::build(
				array(
					'ref'    => $ref,
					'source' => 'docs',
					'tool'   => 'get-doc',
					'via'    => Intelligence_Read_Envelope::VIA_URL_MATCH,
					'title'  => 'Remote doc',
					'body'   => 'Full remote document body that is longer than the snippet.',
				)
			);
		}
		return $value;
	}

	require_once dirname( __DIR__, 2 ) . '/inc/ability/class-intelligence-ability-invoker.php';
	require_once dirname( __DIR__, 2 ) . '/inc/read/class-intelligence-read-envelope.php';
	require_once dirname( __DIR__, 2 ) . '/inc/read/class-intelligence-read-ref-parser.php';
	require_once dirname( __DIR__, 2 ) . '/inc/read/class-intelligence-read-local.php';
	require_once dirname( __DIR__, 2 ) . '/inc/read/class-intelligence-read.php';
	require_once dirname( __DIR__, 2 ) . '/inc/handlers/class-mcp-fetch-handler.php';

	Intelligence_Ability_Invoker::register_internal_callback(
		'intelligence/wiki-read',
		static function ( array $input ): array {
			$GLOBALS['intel_hydration_wiki'][] = $input;
			return array(
				'success' => true,
				'article' => array(
					'id'      => 42,
					'slug'    => (string) $input['slug'],
					'title'   => 'Runbook',
					'content' => 'PRIVATE RUNBOOK BODY that is much longer than any snippet returned by the server.',
					'status'  => 'private',
				),
			);
		}
	);

	$failures = 0;
	$assert   = static function ( bool $condition, string $message, $detail = null ) use ( &$failures ): void {
		if ( $condition ) {
			echo "  [PASS] {$message}\n";
			return;
		}
		++$failures;
		echo "  [FAIL] {$message}" . ( null === $detail ? '' : ': ' . wp_json_encode( $detail ) ) . "\n";
	};

	$handler = new \Intelligence\Handlers\MCPFetchHandler();
	$hydrate = new \ReflectionMethod( $handler, 'hydrateResultItems' );
	$item    = static function ( string $url ): array {
		return array(
			'title'    => 'Hit',
			'content'  => 'x',
			'metadata' => array( 'source_url' => $url ),
		);
	};

	echo "=== hydration-remote-only-smoke ===\n";

	echo "\n[1] Same-site wiki URL is not hydrated\n";
	$result = $hydrate->invoke(
		$handler,
		array( 'items' => array( $item( 'https://site.example.test/wiki/secrets/runbook' ) ) ),
		'search',
		new \DataMachine\Core\ExecutionContext()
	);
	$assert( 'x' === ( $result['items'][0]['content'] ?? null ), 'item content stays as returned by the server', $result );
	$assert( ! isset( $result['items'][0]['metadata']['mcp_hydrated_source'] ), 'item carries no hydrated-source metadata', $result );
	$assert( array() === $GLOBALS['intel_hydration_wiki'], 'local wiki reader was never called', $GLOBALS['intel_hydration_wiki'] );

	echo "\n[2] Private and loopback hosts are not hydrated\n";
	$GLOBALS['intel_hydration_pre_read'] = array();
	$result                              = $hydrate->invoke(
		$handler,
		array(
			'items' => array(
				$item( 'http://10.0.0.5/internal' ),
				$item( 'http://127.0.0.1:8080/admin' ),
				$item( 'http://169.254.169.254/latest/meta-data' ),
				$item( 'http://localhost/wiki/page' ),
				$item( 'http://user:pass@docs.example.com/page' ),
			),
		),
		'search',
		new \DataMachine\Core\ExecutionContext()
	);
	$contents = array_column( $result['items'], 'content' );
	$assert( array( 'x', 'x', 'x', 'x', 'x' ) === $contents, 'no internal-host item was hydrated', $contents );
	$assert( array() === $GLOBALS['intel_hydration_pre_read'], 'no internal-host URL reached a read resolver', $GLOBALS['intel_hydration_pre_read'] );

	echo "\n[3] Remote provider URL on an allowlisted host still hydrates\n";
	$GLOBALS['intel_hydration_pre_read'] = array();
	$result                              = $hydrate->invoke(
		$handler,
		array( 'items' => array( $item( 'https://docs.example.com/page' ) ) ),
		'search',
		new \DataMachine\Core\ExecutionContext(),
		'',
		'docs-server',
		'docs',
		array( 'hydration_hosts' => array( 'docs.example.com' ) )
	);
	$assert( str_starts_with( (string) ( $result['items'][0]['content'] ?? '' ), 'Full remote document body' ), 'remote body replaces snippet', $result );
	$assert( 'docs' === ( $result['items'][0]['metadata']['mcp_hydrated_source']['source'] ?? null ), 'hydrated source is the remote provider', $result );

	echo "\n[4] Remote-only and published-only read options\n";
	$GLOBALS['intel_hydration_wiki'] = array();
	$remote_only                     = Intelligence_Read::run(
		array(
			'ref'         => 'wiki:secrets/runbook',
			'remote_only' => true,
		)
	);
	$assert( empty( $remote_only['success'] ), 'remote_only rejects wiki: refs', $remote_only );
	$memory = Intelligence_Read::run(
		array(
			'ref'               => 'memory:MEMORY.md',
			'local_read_policy' => 'publish',
		)
	);
	$assert( empty( $memory['success'] ), 'published-only policy rejects agent memory refs', $memory );
	$private = Intelligence_Read::run(
		array(
			'ref'               => 'https://site.example.test/wiki/secrets/runbook',
			'local_read_policy' => 'publish',
		)
	);
	$assert( empty( $private['success'] ), 'published-only policy rejects a private wiki page', $private );
	$assert( 'publish' === ( $GLOBALS['intel_hydration_wiki'][0]['status'] ?? '' ), 'published-only policy requests publish status', $GLOBALS['intel_hydration_wiki'] );

	echo "\n[5] read_ref fetch applies the published-only policy\n";
	$read_ref = new \ReflectionMethod( $handler, 'executeReadRefFetch' );
	$packet   = $read_ref->invoke(
		$handler,
		array( 'read_ref_url' => 'https://site.example.test/wiki/secrets/runbook' ),
		'',
		'',
		'',
		new \DataMachine\Core\ExecutionContext()
	);
	$assert( array() === $packet, 'read_ref fetch of a private local wiki page yields no item', $packet );

	if ( $failures > 0 ) {
		echo "\n{$failures} failure(s).\n";
		exit( 1 );
	}

	echo "\nAll hydration remote-only smoke tests passed.\n";
}
