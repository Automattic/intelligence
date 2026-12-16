<?php
/**
 * MCP fetch hydration only reads item URLs on the provider's hydration host list.
 *
 * Covers the default (the server's own URL host), exact and wildcard
 * `hydration_hosts` entries, per-provider maps, rejection of other hosts,
 * re-checking a resolved URL that moves to another host, redirects being
 * disabled for WordPress HTTP requests made while hydrating, the
 * `intelligence_provider_hydration_hosts` filter, and config validation.
 *
 *   php tests/mcp/hydration-host-allowlist-smoke.php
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
				return 'mcp-hydration-hosts-smoke';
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

	$GLOBALS['hha_filters']  = array();
	$GLOBALS['hha_pre_read'] = array();
	$GLOBALS['hha_http']     = array();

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
	function add_filter( string $hook, $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		$GLOBALS['hha_filters'][ $hook ][] = array( $callback, $priority, $accepted_args );
		return true;
	}
	function remove_filter( string $hook, $callback, int $priority = 10 ): bool {
		foreach ( $GLOBALS['hha_filters'][ $hook ] ?? array() as $index => $entry ) {
			if ( $entry[0] === $callback && $entry[1] === $priority ) {
				unset( $GLOBALS['hha_filters'][ $hook ][ $index ] );
				return true;
			}
		}
		return false;
	}
	function apply_filters( string $hook, $value, ...$args ) {
		$entries = $GLOBALS['hha_filters'][ $hook ] ?? array();
		usort( $entries, static fn( $a, $b ) => $a[1] <=> $b[1] );
		foreach ( $entries as $entry ) {
			$value = $entry[0]( $value, ...array_slice( $args, 0, max( 0, $entry[2] - 1 ) ) );
		}
		return $value;
	}

	require_once dirname( __DIR__, 2 ) . '/inc/ability/class-intelligence-ability-invoker.php';
	require_once dirname( __DIR__, 2 ) . '/inc/read/class-intelligence-read-envelope.php';
	require_once dirname( __DIR__, 2 ) . '/inc/read/class-intelligence-read-ref-parser.php';
	require_once dirname( __DIR__, 2 ) . '/inc/read/class-intelligence-read-local.php';
	require_once dirname( __DIR__, 2 ) . '/inc/read/class-intelligence-read.php';
	require_once dirname( __DIR__, 2 ) . '/inc/handlers/class-mcp-fetch-handler.php';

	// Integration-style resolver: records refs, simulates an HTTP fetch of the
	// item URL through the WordPress HTTP args filter, and reports a resolved
	// URL. `/moved` URLs report a resolved URL on another host.
	add_filter(
		'intelligence_pre_read_ref',
		static function ( $envelope, $ref, $parsed ) {
			unset( $envelope );
			$GLOBALS['hha_pre_read'][] = $ref;
			$GLOBALS['hha_http'][]     = apply_filters( 'http_request_args', array( 'redirection' => 5 ), $ref );
			$resolved                  = (string) $parsed['url'];
			if ( str_contains( $ref, '/moved' ) ) {
				parse_str( (string) parse_url( $ref, PHP_URL_QUERY ), $query );
				$resolved = 'https://' . ( $query['to'] ?? 'elsewhere.example.net' ) . '/landing';
			}
			return Intelligence_Read_Envelope::build(
				array(
					'ref'    => $ref,
					'source' => 'docs',
					'tool'   => 'get-doc',
					'url'    => $resolved,
					'via'    => Intelligence_Read_Envelope::VIA_URL_MATCH,
					'title'  => 'Remote doc',
					'body'   => 'Full remote document body that is longer than the snippet.',
				)
			);
		},
		10,
		3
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
	$run     = static function ( array $urls, array $server_config, string $provider = 'docs' ) use ( $handler, $hydrate ): array {
		$GLOBALS['hha_pre_read'] = array();
		$items                   = array();
		foreach ( $urls as $url ) {
			$items[] = array(
				'title'    => 'Hit',
				'content'  => 'x',
				'metadata' => array( 'source_url' => $url ),
			);
		}
		return $hydrate->invoke( $handler, array( 'items' => $items ), 'search', new \DataMachine\Core\ExecutionContext(), '', 'docs-server', $provider, $server_config );
	};
	$hydrated = static function ( array $result ): array {
		$out = array();
		foreach ( $result['items'] as $item ) {
			$out[] = 'x' !== $item['content'];
		}
		return $out;
	};

	echo "=== hydration-host-allowlist-smoke ===\n";

	echo "\n[1] Default allowlist is the server's own URL host\n";
	$http_server = array(
		'transport' => 'streamable-http',
		'url'       => 'https://mcp.example.com/mcp',
	);
	$result      = $run( array( 'https://mcp.example.com/doc/1', 'https://docs.example.com/page' ), $http_server );
	$assert( array( true, false ) === $hydrated( $result ), 'server host hydrates, other host does not', $result );
	$assert( array( 'https://mcp.example.com/doc/1' ) === $GLOBALS['hha_pre_read'], 'other host never reaches a read resolver', $GLOBALS['hha_pre_read'] );
	$assert( 1 === ( $result['diagnostics']['hydration_host_rejected_items'] ?? 0 ), 'rejected item is counted in diagnostics', $result['diagnostics'] ?? null );

	echo "\n[2] Servers without a URL hydrate nothing until configured\n";
	$result = $run( array( 'https://docs.example.com/page' ), array( 'transport' => 'stdio' ) );
	$assert( array( false ) === $hydrated( $result ), 'stdio server with no hydration_hosts does not hydrate', $result );
	$assert( array() === $GLOBALS['hha_pre_read'], 'no read resolver call', $GLOBALS['hha_pre_read'] );
	$result = $run( array( 'https://mcp.example.com/doc/1' ), $http_server + array( 'hydration_hosts' => array() ) );
	$assert( array( false ) === $hydrated( $result ), 'an explicit empty list disables hydration', $result );

	echo "\n[3] Exact and wildcard hydration_hosts\n";
	$wild   = array(
		'transport'       => 'stdio',
		'hydration_hosts' => array( 'docs.example.com', '*.example.org' ),
	);
	$result = $run(
		array(
			'https://docs.example.com/page',
			'https://a.example.org/page',
			'https://deep.b.example.org/page',
			'https://example.org/page',
			'https://evil-example.org/page',
			'https://docs.example.com.evil.test/page',
			'https://mcp.example.com/doc/1',
		),
		$wild
	);
	$assert( array( true, true, true, false, false, false, false ) === $hydrated( $result ), 'exact host and subdomains hydrate; bare domain, look-alikes, and unlisted hosts do not', $hydrated( $result ) );

	echo "\n[4] Per-provider hydration_hosts map\n";
	$map    = array(
		'url'             => 'https://mcp.example.com/mcp',
		'hydration_hosts' => array(
			'github' => array( 'github.com' ),
			'*'      => array( 'docs.example.com' ),
		),
	);
	$result = $run( array( 'https://github.com/o/r/issues/1', 'https://docs.example.com/page' ), $map, 'github' );
	$assert( array( true, false ) === $hydrated( $result ), 'provider entry applies to its provider', $hydrated( $result ) );
	$result = $run( array( 'https://github.com/o/r/issues/1', 'https://docs.example.com/page' ), $map, 'linear' );
	$assert( array( false, true ) === $hydrated( $result ), '`*` entry applies to other providers', $hydrated( $result ) );

	echo "\n[5] Same-site and private hosts stay rejected even when listed\n";
	$result = $run(
		array( 'https://site.example.test/wiki/secrets/runbook', 'http://10.0.0.5/internal' ),
		array( 'hydration_hosts' => array( 'site.example.test', '10.0.0.5' ) )
	);
	$assert( array( false, false ) === $hydrated( $result ), 'listed same-site host does not hydrate', $result );

	echo "\n[6] Resolved URL that moves to another host is re-checked\n";
	$result = $run( array( 'https://docs.example.com/moved' ), array( 'hydration_hosts' => array( 'docs.example.com' ) ) );
	$assert( array( false ) === $hydrated( $result ), 'hop to an unlisted host is not hydrated', $result );
	$result = $run( array( 'https://docs.example.com/moved?to=cdn.example.com' ), array( 'hydration_hosts' => array( 'docs.example.com', 'cdn.example.com' ) ) );
	$assert( array( true ) === $hydrated( $result ), 'hop to a listed host is hydrated', $result );
	$result = $run( array( 'https://docs.example.com/moved?to=127.0.0.1' ), array( 'hydration_hosts' => array( '*.example.com' ) ) );
	$assert( array( false ) === $hydrated( $result ), 'hop to a loopback host is not hydrated', $result );

	echo "\n[7] WordPress HTTP requests do not follow redirects while hydrating\n";
	$GLOBALS['hha_http'] = array();
	$run( array( 'https://docs.example.com/page' ), array( 'hydration_hosts' => array( 'docs.example.com' ) ) );
	$assert( 0 === ( $GLOBALS['hha_http'][0]['redirection'] ?? null ), 'redirection is 0 during the hydration read', $GLOBALS['hha_http'] );
	$after = apply_filters( 'http_request_args', array( 'redirection' => 5 ), 'https://docs.example.com/page' );
	$assert( 5 === $after['redirection'], 'redirect override is removed after the read', $after );

	echo "\n[8] intelligence_provider_hydration_hosts filter overrides the list\n";
	$override = static function ( array $hosts, string $server_key, string $provider ): array {
		unset( $hosts );
		return 'docs-server' === $server_key && 'docs' === $provider ? array( 'docs.example.com', 'not a host', '*.com' ) : array();
	};
	add_filter( 'intelligence_provider_hydration_hosts', $override, 10, 3 );
	$result = $run( array( 'https://docs.example.com/page', 'https://mcp.example.com/doc/1' ), $http_server );
	$assert( array( true, false ) === $hydrated( $result ), 'filtered list replaces the default', $hydrated( $result ) );
	$assert( array( 'docs.example.com' ) === Intelligence_Read_Host_Allowlist::for_server( 'docs-server', 'docs', $http_server ), 'invalid filtered entries are dropped', Intelligence_Read_Host_Allowlist::for_server( 'docs-server', 'docs', $http_server ) );
	remove_filter( 'intelligence_provider_hydration_hosts', $override, 10 );

	echo "\n[9] hydration_hosts config validation\n";
	$servers = Intelligence_Config_Values::context_servers(
		array(
			'a' => array(
				'url'             => 'https://mcp.example.com/mcp',
				'hydration_hosts' => array( 'Docs.Example.com.', '*.example.org', '*.com', '*', 'https://x.test/', '10.0.0.1', 'a b', 'ok-host.test', 'ok-host.test' ),
			),
			'b' => array(
				'hydration_hosts' => array(
					'GitHub'  => array( 'github.com', 'bad host' ),
					'*'       => 'docs.example.com, *.example.net',
					'bad key' => array( 'x.test' ),
				),
			),
			'c' => array( 'url' => 'https://other.example.com' ),
		)
	);
	$assert( array( 'docs.example.com', '*.example.org', 'ok-host.test' ) === $servers['a']['hydration_hosts'], 'list entries are normalized and invalid ones dropped', $servers['a']['hydration_hosts'] );
	$assert(
		array(
			'github' => array( 'github.com' ),
			'*'      => array( 'docs.example.com', '*.example.net' ),
		) === $servers['b']['hydration_hosts'],
		'provider map is normalized',
		$servers['b']['hydration_hosts']
	);
	$assert( ! array_key_exists( 'hydration_hosts', $servers['c'] ) && 'https://other.example.com' === $servers['c']['url'], 'servers without hydration_hosts are unchanged', $servers['c'] );

	if ( $failures > 0 ) {
		echo "\n{$failures} failure(s).\n";
		exit( 1 );
	}

	echo "\nAll hydration host allowlist smoke tests passed.\n";
}
