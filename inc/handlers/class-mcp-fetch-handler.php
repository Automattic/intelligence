<?php
/**
 * MCP Fetch Handler
 *
 * Fetches data from any connected MCP server and returns results as
 * DataPackets for pipeline processing. Works with two-step meta-tool
 * servers (load-provider -> execute-tool) and direct MCP servers alike.
 *
 * Registered by the Intelligence plugin against Data Machine's
 * `datamachine_handlers` filter. Data Machine core has no MCP
 * dependencies — Intelligence is the bridge layer.
 *
 * @package Intelligence\Handlers
 * @since 1.0.0
 */

namespace Intelligence\Handlers;

use Automattic\PhpMcpClient\Client\McpClient;
use DataMachine\Core\ExecutionContext;
use DataMachine\Core\Steps\Fetch\FreshCandidateCollector;
use DataMachine\Core\Steps\Fetch\Handlers\FetchHandler;
use DataMachine\Core\Steps\HandlerRegistrationTrait;
use Intelligence_DataMachine_MCP_Adapter;
use Intelligence_Context_Client;
use Intelligence_Config;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../class-intelligence-mcp-limits.php';

if ( ! class_exists( __NAMESPACE__ . '\\MCPFetchContract' ) ) {
	require_once __DIR__ . '/class-mcp-fetch-contract.php';
}

if ( ! class_exists( '\\Intelligence_Read_Host_Allowlist' ) ) {
	require_once __DIR__ . '/../read/class-intelligence-read-host-allowlist.php';
}

class MCPFetchHandler extends FetchHandler {

	use HandlerRegistrationTrait;

	public function __construct() {
		parent::__construct( 'mcp' );

		self::registerHandler(
			'mcp',
			'fetch',
			self::class,
			'MCP Server',
			'Fetch data from any connected MCP server (Slack, GitHub, Linear, blogs, custom)',
			false,
			null,
			MCPFetchSettings::class,
			null
		);
	}

	/**
	 * Fetch data from an MCP server tool and return as pipeline items.
	 *
	 * Supports two modes based on server configuration:
	 * - Two-step servers (load-provider -> execute-tool): requires provider + tool
	 * - Direct servers (callTool): requires tool only
	 *
	 * @param array            $config  Handler configuration.
	 * @param ExecutionContext  $context Execution context.
	 * @return array DataPacket-compatible array or empty on no data.
	 */
	protected function executeFetch( array $config, ExecutionContext $context ): array {
		$server_key = $config['server'] ?? '';
		$provider   = $config['provider'] ?? '';
		$tool       = $config['tool'] ?? '';
		$params     = $this->resolveParams( $config );
		$max_items  = $this->resolveMaxItems( $config );
		$agent_slug = $this->resolveAgentSlug( $context );

		if ( ! empty( $config['read_ref'] ) ) {
			return $this->executeReadRefFetch( $config, $server_key, $provider, $tool, $context, $agent_slug );
		}

		// Validate required fields.
		if ( empty( $server_key ) ) {
			$context->log( 'error', 'MCP: No server configured.' );
			return array();
		}

		if ( empty( $tool ) ) {
			$context->log( 'error', 'MCP: No tool configured.' );
			return array();
		}

		// Verify the server exists in Intelligence config.
		$servers = Intelligence_Context_Client::all_server_configs( $agent_slug );
		if ( ! isset( $servers[ $server_key ] ) ) {
			$available = implode( ', ', array_keys( $servers ) );
			$context->log( 'error', sprintf(
				'MCP: Server "%s" not found. Available: %s',
				$server_key,
				'' !== $available ? $available : '(none configured)'
			) );
			return array();
		}

		$server_config = $servers[ $server_key ];
		$is_two_step   = ! empty( $server_config['load_provider_tool'] );

		// Two-step servers require a provider.
		if ( $is_two_step && empty( $provider ) ) {
			$context->log( 'error', sprintf(
				'MCP: Server "%s" uses the two-step meta-tool pattern — provider is required.',
				$server_key
			) );
			return array();
		}

		$context->log( 'info', sprintf(
			'MCP: Fetching from %s%s/%s',
			$server_key,
			$provider ? "/{$provider}" : '',
			$tool
		), array_filter( array(
			'server'   => $server_key,
			'provider' => $provider,
			'tool'     => $tool,
			'params'   => $params,
		) ) );

		// Connect and execute.
		$result = $this->connectMcp(
			function ( $client, $providers ) use ( $server_key, $provider, $tool, $params, $max_items, $is_two_step, $context, $server_config, $agent_slug, $config ) {
				unset( $providers );
				if ( $is_two_step ) {
					return $this->executeTwoStep( $client, $provider, $tool, $params, $max_items, $server_key, $context, $agent_slug, $config['pagination'] ?? array() );
				}

				return $this->executeDirect( $client, $tool, $params, $context, $server_config );
			},
			$agent_slug,
			$server_key
		);

		// Handle connection failure.
		if ( isset( $result['success'] ) && false === $result['success'] ) {
			$error       = (string) ( $result['error'] ?? 'Connection failed.' );
			$diagnostics = $this->buildFailureDiagnostics( $server_key, $provider, $tool, $params, $error, $result );
			$context->log( 'error', 'MCP: ' . $error, $diagnostics );
			$this->failFetchJob( $context, $error, $diagnostics );
			return array();
		}

		// Connection callback returned the items array directly.
		if ( empty( $result ) ) {
			$context->log( 'info', 'MCP: No data returned.' );
			return array();
		}

		// If result has 'items' key, it came from our normalization.
		if ( isset( $result['items'] ) ) {
			$result = $this->hydrateResultItems( $result, $tool, $context, $agent_slug, $server_key, $provider, $server_config );
			$result = $this->postProcessResult( $result, $config, $context, $server_key, $provider, $tool, $agent_slug );
			if ( $this->isPostProcessFailure( $result ) ) {
				$error       = (string) ( $result['error'] ?? 'MCP fetch result post-processing failed.' );
				$diagnostics = $this->buildFailureDiagnostics( $server_key, $provider, $tool, $params, $error, $result );
				$context->log( 'error', 'MCP: ' . $error, $diagnostics );
				$this->failFetchJob( $context, $error, $diagnostics, (string) ( $result['failure_reason'] ?? '' ) );
				return array();
			}
			if ( ! $this->validateUsableResultItems( $result, $context, $server_key, $provider, $tool ) ) {
				return array();
			}
			$count = count( $result['items'] );
			$context->log( 'info', sprintf( 'MCP: Fetched %d item(s).', $count ), $result['diagnostics'] ?? array() );
			return $result;
		}

		// If result has 'error', the tool call failed inside the callback.
		if ( isset( $result['error'] ) ) {
			$error       = (string) $result['error'];
			$diagnostics = $this->buildFailureDiagnostics( $server_key, $provider, $tool, $params, $error, $result );
			$context->log( 'error', 'MCP: ' . $error, $diagnostics );
			$this->failFetchJob( $context, $error, $diagnostics );
			return array();
		}

		// Unexpected shape — return empty.
		$context->log( 'warning', 'MCP: Unexpected result shape from tool call.' );
		return array();
	}

	/**
	 * Connect through Data Machine's generic MCP contract.
	 *
	 * @param callable $callback   Receives (McpClient $client, array $providers).
	 * @param string   $agent_slug Agent slug.
	 * @param string   $server_key Server key.
	 * @return array
	 */
	private function connectMcp( callable $callback, string $agent_slug, string $server_key ): array {
		if ( ! class_exists( Intelligence_DataMachine_MCP_Adapter::class ) || ! function_exists( 'datamachine_mcp_connect' ) ) {
			return array(
				'success' => false,
				'error'   => 'Data Machine MCP contract is unavailable for MCP fetch execution.',
			);
		}

		$connection = Intelligence_DataMachine_MCP_Adapter::connect( $server_key, $agent_slug );

		if ( is_wp_error( $connection ) ) {
			return array(
				'success' => false,
				'error'   => $connection->get_error_message(),
			);
		}

		if ( is_array( $connection ) && isset( $connection['client'], $connection['providers'] ) ) {
			return $callback( $connection['client'], $connection['providers'] );
		}

		return array(
			'success' => false,
			'error'   => 'Data Machine MCP connector returned an invalid Intelligence connection handle.',
		);
	}

	/**
	 * Resolve the Data Machine agent slug for this execution context.
	 *
	 * @param ExecutionContext $context Execution context.
	 * @return string Agent slug, or empty string to use Intelligence's default config.
	 */
	private function resolveAgentSlug( ExecutionContext $context ): string {
		$agent_id = $context->getAgentId();
		if ( ! $agent_id || ! class_exists( '\\DataMachine\\Core\\Database\\Agents\\Agents' ) ) {
			return '';
		}

		$agents = new \DataMachine\Core\Database\Agents\Agents();
		$agent  = $agents->get_agent( (int) $agent_id );

		return is_array( $agent ) ? (string) ( $agent['agent_slug'] ?? '' ) : '';
	}

	/**
	 * Mark an MCP fetch job failed when the provider/tool call itself failed.
	 *
	 * Returning an empty packet list alone makes Data Machine treat fetch as a
	 * clean no-item tick. Provider auth and transport errors are operational
	 * failures, so route a precise failure first and let the engine preserve it.
	 */
	private function failFetchJob( ExecutionContext $context, string $error, array $diagnostics, string $reason = '' ): void {
		$job_id = (int) $context->getJobId();
		if ( $job_id <= 0 ) {
			return;
		}

		$server_key = (string) ( $diagnostics['server'] ?? '' );
		$provider   = (string) ( $diagnostics['provider'] ?? '' );
		$tool       = (string) ( $diagnostics['tool'] ?? '' );

			do_action(
				'datamachine_fail_job',
				$job_id,
				'' !== $reason ? $reason : $this->failureReason( $error ),
				array_merge( $diagnostics, array(
					'flow_step_id'  => (string) $context->getFlowStepId(),
					'handler'       => 'mcp',
					'server'        => $server_key,
					'provider'      => $provider,
					'tool'          => $tool,
					'error'         => $error,
					'error_message' => $error,
				) )
			);
	}

	/**
	 * Convert common MCP failure messages into stable job status reasons.
	 */
	private function failureReason( string $error ): string {
		$normalized = strtolower( $error );
		foreach ( MCPFetchContract::failureReasonPatterns() as $reason => $patterns ) {
			foreach ( $patterns as $pattern ) {
				if ( str_contains( $normalized, $pattern ) ) {
					return $reason;
				}
			}
		}

		return MCPFetchContract::FAILURE_FETCH_FAILED;
	}

	/**
	 * Build provider-agnostic, bounded MCP failure diagnostics for logs/artifacts.
	 */
	private function buildFailureDiagnostics( string $server_key, string $provider, string $tool, array $params, string $error, array $result = array() ): array {
		$failure_class = (string) ( $result['failure_class'] ?? $this->classifyFailure( $error ) );
		$diagnostics   = array(
			'server'         => $server_key,
			'provider'       => $provider,
			'tool'           => $tool,
			'params_summary' => $this->summarizeDiagnosticValue( $params ),
			'failure_class'  => $failure_class,
			'error_excerpt'  => $this->boundedDiagnosticString( $error ),
		);

		if ( ! empty( $result['raw_error_excerpt'] ) ) {
			$diagnostics['raw_error_excerpt'] = $this->boundedDiagnosticString( (string) $result['raw_error_excerpt'] );
		}

		foreach ( MCPFetchContract::diagnosticResultKeys() as $key ) {
			if ( array_key_exists( $key, $result['diagnostics'] ?? array() ) ) {
				$diagnostics[ $key ] = $this->summarizeDiagnosticValue( $result['diagnostics'][ $key ] );
			}
		}

		foreach ( (array) ( $result['diagnostics'] ?? array() ) as $key => $value ) {
			if ( is_string( $key ) && ! array_key_exists( $key, $diagnostics ) ) {
				$diagnostics[ $key ] = $this->summarizeDiagnosticValue( $value );
			}
		}

		return $diagnostics;
	}

	/**
	 * Classify common MCP fetch failures without provider-specific branches.
	 */
	private function classifyFailure( string $error ): string {
		$normalized = strtolower( $error );
		foreach ( MCPFetchContract::failureClassPatterns() as $failure_class => $patterns ) {
			foreach ( $patterns as $pattern ) {
				if ( str_contains( $normalized, $pattern ) ) {
					return $failure_class;
				}
			}
		}

		return MCPFetchContract::FAILURE_CLASS_PROVIDER_EXCEPTION;
	}

	/**
	 * Fetch one exact source URL through Intelligence's read resolver.
	 *
	 * @param array            $config     Handler configuration.
	 * @param string           $server_key Server key for metadata.
	 * @param string           $provider   Provider name for metadata.
	 * @param string           $tool       Tool name for metadata.
	 * @param ExecutionContext $context    Execution context.
	 * @return array DataPacket-compatible result.
	 */
	private function executeReadRefFetch( array $config, string $server_key, string $provider, string $tool, ExecutionContext $context, string $agent_slug = '' ): array {
		$read_url   = esc_url_raw( (string) ( $config['read_ref_url'] ?? $config['source_url'] ?? $config['query'] ?? '' ) );
		$source_url = esc_url_raw( (string) ( $config['source_url'] ?? $read_url ) );
		if ( '' === $read_url ) {
			$context->log( 'error', 'MCP: read_ref fetch requires read_ref_url, source_url, or query.' );
			return array();
		}

		if ( ! class_exists( '\Intelligence_Read' ) ) {
			$context->log( 'error', 'MCP: Intelligence_Read is unavailable for read_ref fetch.' );
			return array();
		}

		$context->log(
			'info',
			'MCP: Fetching exact source through Intelligence_Read.',
			array(
				'source_url'   => $source_url,
				'read_ref_url' => $read_url,
			)
		);

		// Pipeline reads confine local wiki refs to published articles and
		// never read agent memory or conversations on behalf of step config.
		$envelope = \Intelligence_Read::run( array_filter( array(
			'ref'               => $read_url,
			'agent_slug'        => $agent_slug,
			'server_key'        => $server_key,
			'local_read_policy' => 'publish',
		) ) );
		if ( empty( $envelope['success'] ) ) {
			$context->log(
				'error',
				'MCP: Intelligence_Read returned no successful source.',
				array(
					'source_url'   => $source_url,
					'read_ref_url' => $read_url,
				)
			);
			return array();
		}

		$body = $this->bodyFromReadEnvelope( $envelope );
		if ( '' === $body ) {
			$context->log(
				'error',
				'MCP: Intelligence_Read returned an empty source body.',
				array(
					'source_url'   => $source_url,
					'read_ref_url' => $read_url,
				)
			);
			return array();
		}

		$title = (string) ( $envelope['title'] ?? '' );
		if ( '' === $title ) {
			$title = $this->extractTitle( $body );
		}

		$raw_item = array(
			'source_url' => $source_url,
			'url'        => $source_url,
			'source'     => (string) ( $envelope['resolved']['source'] ?? $envelope['source'] ?? '' ),
			'tool'       => (string) ( $envelope['resolved']['tool'] ?? $envelope['tool'] ?? $tool ),
		);

		$date = $this->dateFromReadEnvelope( $envelope );
		if ( '' !== $date ) {
			$raw_item['created_at'] = $date;
		}

		return array(
			'items'       => array(
				$this->buildItem(
					$title,
					$body,
					$this->buildItemIdentifier( $server_key, $provider, $tool, $source_url ),
					$server_key,
					$provider,
					$tool,
					$raw_item
				),
			),
			'diagnostics' => array(
				'read_ref'     => true,
				'source_url'   => $source_url,
				'read_ref_url' => $read_url,
			),
		);
	}

	/**
	 * Execute via two-step meta-tool pattern (load-provider -> execute-tool).
	 *
	 * Used by two-step provider servers.
	 *
	 * @param McpClient        $client     MCP client.
	 * @param string           $provider   Provider name.
	 * @param string           $tool       Tool name within the provider.
	 * @param array            $params     Tool parameters.
	 * @param int              $max_items  Requested Data Machine max_items.
	 * @param string           $server_key Server key.
	 * @param ExecutionContext $context    Execution context (for selection-time dedupe).
	 * @param string           $agent_slug Agent slug for scoped context-server config.
	 * @return array Normalized items array.
	 */
	private function executeTwoStep( McpClient $client, string $provider, string $tool, array $params, int $max_items, string $server_key, ExecutionContext $context, string $agent_slug = '', array $pagination = array() ): array {
		// Resolve provider alias (e.g. Intelligence slug -> server provider name).
		$resolved_provider = Intelligence_Context_Client::context_provider( $provider, $agent_slug, $server_key );

		// Load the provider first.
		$provider_tools = Intelligence_Context_Client::load_provider( $client, $resolved_provider, 45.0, 2, $agent_slug, $server_key );

		if ( isset( $provider_tools['error'] ) ) {
			return array( 'error' => sprintf( 'Failed to load provider "%s": %s', $provider, $provider_tools['error'] ) );
		}

		$schema = $this->findToolSchema( $provider_tools, $tool );
		if ( empty( $schema ) && ! $this->toolExists( $provider_tools, $tool ) ) {
			return array(
				'error'             => sprintf( 'Missing MCP tool "%s" for provider "%s".', $tool, $provider ),
				'failure_class'     => 'missing_tool',
				'raw_error_excerpt' => 'Available tools: ' . implode( ', ', $this->toolNames( $provider_tools ) ),
			);
		}

		return $this->executeWithPagination(
			$params,
			$schema,
			$pagination,
			$max_items,
			$server_key,
			$provider,
			$tool,
			$context,
			function ( array $page_params ) use ( $client, $resolved_provider, $tool, $server_key, $agent_slug ) {
				return Intelligence_Context_Client::execute_tool_result( $client, $resolved_provider, $tool, $page_params, 60.0, $agent_slug, $server_key );
			}
		);
	}

	/**
	 * Execute via direct callTool (standard MCP servers).
	 *
	 * Used by generic MCP servers that expose tools directly without
	 * a provider namespace.
	 *
	 * @param McpClient        $client        MCP client.
	 * @param string           $tool          Tool name.
	 * @param array            $params        Tool parameters.
	 * @param ExecutionContext  $context       Execution context.
	 * @param array            $server_config Server configuration.
	 * @return array Normalized items array.
	 */
	private function executeDirect( McpClient $client, string $tool, array $params, ExecutionContext $context, array $server_config ): array {
		unset( $server_config );

		$result = Intelligence_Context_Client::safe_call_result( $client, $tool, $params, 60.0 );
		if ( empty( $result['success'] ) ) {
			return array(
				'error'             => (string) ( $result['error'] ?? 'MCP tool call failed.' ),
				'failure_class'     => (string) ( $result['failure_class'] ?? MCPFetchContract::FAILURE_CLASS_PROVIDER_EXCEPTION ),
				'raw_error_excerpt' => (string) ( $result['raw_error_excerpt'] ?? '' ),
			);
		}

		$text = (string) ( $result['text'] ?? '' );

		if ( empty( $text ) ) {
			return array(
				'error'         => 'Empty response from MCP tool.',
				'failure_class' => MCPFetchContract::FAILURE_CLASS_EMPTY_RESPONSE,
			);
		}

		return $this->normalizeResult( $text, '', '', $tool );
	}

	/**
	 * Execute a tool call against an MCP source, walking native pagination and
	 * feeding each normalized candidate to Data Machine's FreshCandidateCollector.
	 *
	 * Intelligence owns MCP/source pagination and the item-identifier extraction
	 * inside `normalizeResult()`. Data Machine core owns processed/claimed/
	 * reprocess eligibility decisions via FreshCandidateCollector, which is the
	 * same contract `FetchHandler::filterProcessed()` enforces at fetch time.
	 *
	 * The collector keeps `getAccepted()` filled with up to `max_items` fresh
	 * candidates, transparently skipping rows that are already processed or
	 * claimed by an in-flight job. Pagination terminates when the collector is
	 * full, the source returns a short page or empty response (natural
	 * exhaustion), or a hard safety budget is reached. The final centralized
	 * dedupe/claim/cap in `FetchHandler::get_fetch_data()` remains authoritative.
	 *
	 * @param array            $params     Base tool params.
	 * @param array            $schema     Tool input schema.
	 * @param array            $pagination Optional source pagination config.
	 * @param int              $max_items  Requested Data Machine max_items (0 = unlimited).
	 * @param string           $server_key Server key.
	 * @param string           $provider   Provider name.
	 * @param string           $tool       Tool name.
	 * @param ExecutionContext $context    Execution context (drives processed/claimed checks).
	 * @param callable         $call       Callback receiving page params and returning raw text.
	 * @return array Normalized items array.
	 */
	private function executeWithPagination( array $params, array $schema, array $pagination, int $max_items, string $server_key, string $provider, string $tool, ExecutionContext $context, callable $call ): array {
		$plan        = $this->buildPaginationPlan( $params, $schema, $max_items, $pagination );
		$collector   = new FreshCandidateCollector( $context, $max_items );
		$anonymous   = array();
		$pages       = 0;
		$raw_count   = 0;
		$stop_reason = MCPFetchContract::STOP_REASON_SINGLE_CALL;

		// Hard safety budget. The collector terminates the loop naturally on
		// `isFull()` or short-page exhaustion; this only guards against a
		// pathological source that returns full pages forever without ever
		// yielding a fresh candidate. Upper-bounded scan keeps cost predictable.
		$page_size    = max( 1, (int) $plan['page_size'] );
		$safety_pages = $plan['use_page'] || $plan['use_offset'] ? max( 50, (int) ceil( max( 1, $max_items ) * 5 / $page_size ) ) : 1;
		$last_page    = $plan['use_page'] || $plan['use_offset']
			? $plan['start_page'] + $safety_pages - 1
			: $plan['start_page'];

		for ( $page = $plan['start_page']; $page <= $last_page; ++$page ) {
			$page_params = $plan['params'];
			if ( $plan['use_page'] ) {
				$page_params['page'] = $page;
			}
			if ( $plan['use_offset'] ) {
				$page_params[ $plan['offset_param'] ] = $plan['start_offset'] + ( ( $page - $plan['start_page'] ) * $page_size );
				$page_params[ $plan['limit_param'] ]  = $page_size;
			}

			$response = $call( $page_params );
			++$pages;

			if ( is_array( $response ) && empty( $response['success'] ) && isset( $response['error'] ) ) {
				$response['diagnostics'] = $this->buildPaginationDiagnostics( $max_items, $plan, $pages, $raw_count, $collector, MCPFetchContract::STOP_REASON_ERROR );
				return $response;
			}

			$text = is_array( $response ) ? (string) ( $response['text'] ?? '' ) : (string) $response;

			if ( empty( $text ) ) {
				if ( 0 === $raw_count && 0 === $collector->count() && empty( $anonymous ) ) {
					return array(
						'error'         => 'Empty response from MCP tool.',
						'failure_class' => MCPFetchContract::FAILURE_CLASS_EMPTY_RESPONSE,
						'diagnostics'   => $this->buildPaginationDiagnostics( $max_items, $plan, $pages, $raw_count, $collector, MCPFetchContract::STOP_REASON_EMPTY_RESPONSE ),
					);
				}
				$stop_reason = MCPFetchContract::STOP_REASON_EMPTY_RESPONSE;
				$collector->markExhausted();
				break;
			}

			$result = $this->normalizeResult( $text, $server_key, $provider, $tool );
			if ( isset( $result['error'] ) ) {
				$result['diagnostics'] = $this->buildPaginationDiagnostics( $max_items, $plan, $pages, $raw_count, $collector, MCPFetchContract::STOP_REASON_ERROR );
				return $result;
			}

			$items      = $result['items'] ?? array();
			$page_count = count( $items );
			$raw_count += $page_count;

			foreach ( $items as $item ) {
				$identifier = (string) ( $item['metadata']['item_identifier'] ?? '' );
				if ( '' === $identifier ) {
					// Identifier-less items bypass the collector but are still
					// returned for the standard FetchHandler path. The collector
					// only governs selection-time dedupe; it has nothing to say
					// about anonymous payloads.
					$anonymous[] = $item;
					continue;
				}

				$collector->offer( $identifier, $item );
				if ( $collector->isFull() ) {
					$stop_reason = MCPFetchContract::STOP_REASON_COLLECTOR_FULL;
					break 2;
				}
			}

			if ( ! $plan['use_page'] && ! $plan['use_offset'] ) {
				$stop_reason = MCPFetchContract::STOP_REASON_NO_NATIVE_PAGE_PARAM;
				$collector->markExhausted();
				break;
			}

			if ( $page_count < $plan['page_size'] ) {
				$stop_reason = MCPFetchContract::STOP_REASON_SHORT_PAGE;
				$collector->markExhausted();
				break;
			}
		}

		if ( MCPFetchContract::STOP_REASON_SINGLE_CALL === $stop_reason && $pages > 1 ) {
			// Loop exited via the safety budget without a natural terminator.
			$stop_reason = MCPFetchContract::STOP_REASON_SAFETY_BUDGET;
		}

		$accepted    = $collector->getAccepted();
		$all_items   = array_merge( $accepted, $anonymous );
		$diagnostics = $this->buildPaginationDiagnostics( $max_items, $plan, $pages, $raw_count, $collector, $stop_reason );

		if ( empty( $all_items ) ) {
			return array();
		}

		return array(
			'items'       => $all_items,
			'diagnostics' => $diagnostics,
		);
	}

	/**
	 * Normalize MCP tool output into pipeline items.
	 *
	 * Handles three common shapes:
	 * 1. JSON array of objects — each becomes an item
	 * 2. JSON object with a list field — items extracted from the first array field
	 * 3. Plain text — single item with the text as content
	 *
	 * @param string $text       Raw text from the MCP tool.
	 * @param string $server_key Server key for metadata.
	 * @param string $provider   Provider name for metadata.
	 * @param string $tool       Tool name for metadata.
	 * @return array Pipeline items array with { items: [...] } shape.
	 */
	private function normalizeResult( string $text, string $server_key, string $provider, string $tool ): array {
		$decoded = json_decode( $text, true, \Intelligence_MCP_Limits::JSON_DEPTH );

		// Plain text (non-JSON) — single item.
		if ( null === $decoded ) {
			$error = $this->plainTextError( $text );
			if ( null !== $error ) {
				return array( 'error' => $error );
			}

			return array(
				'items' => array(
					$this->buildItem(
						$this->extractTitle( $text ),
						$text,
						$this->buildItemIdentifier( $server_key, $provider, $tool, $text ),
						$server_key,
						$provider,
						$tool
					),
				),
			);
		}

		// JSON object with a 'result' key — unwrap it.
		if ( is_array( $decoded ) && isset( $decoded['result'] ) && is_array( $decoded['result'] ) ) {
			$decoded = $decoded['result'];
		}

		if ( is_array( $decoded ) && array_key_exists( 'error', $decoded ) ) {
			$error = $decoded['error'];
			if ( is_array( $error ) ) {
				// @phpstan-ignore-next-line WordPress supports the flags parameter; the local stub is incomplete.
				$error = wp_json_encode( $error, JSON_UNESCAPED_SLASHES );
			}
			return array( 'error' => (string) $error );
		}

		// JSON array of items.
		if ( is_array( $decoded ) && $this->isSequentialArray( $decoded ) ) {
			return $this->normalizeItemList( $decoded, $server_key, $provider, $tool );
		}

		// JSON object — distinguish collection wrappers from single resources.
		if ( is_array( $decoded ) ) {
			$content_info = $this->sourceContentFromItem( $decoded );

			// Some tools return one structured object that also contains nested
			// arrays (for example, a Trac ticket with comments). Treat those as a
			// single item instead of mistaking the nested array for the result list.
			if ( $this->looksLikeSingleItem( $decoded ) ) {
				return array(
					'items' => array(
						$this->buildItem(
							$this->firstScalarField( $decoded, MCPFetchContract::itemTitleFields(), $tool ),
							$content_info['content'],
							$this->buildItemIdentifier(
								$server_key,
								$provider,
								$tool,
								$this->firstScalarField( $decoded, MCPFetchContract::singleItemIdentifierFields(), $text )
							),
							$server_key,
							$provider,
							$tool,
							$decoded,
							$content_info['status']
						),
					),
				);
			}

			$list = $this->getResultListField( $decoded );
			if ( null !== $list ) {
				return $this->normalizeItemList( $list, $server_key, $provider, $tool );
			}

			// No array field found — treat entire object as a single item.
			return array(
				'items' => array(
					$this->buildItem(
						$this->firstScalarField( $decoded, MCPFetchContract::objectTitleFields(), $tool ),
						$content_info['content'],
						$this->buildItemIdentifier( $server_key, $provider, $tool, $text ),
						$server_key,
						$provider,
						$tool,
						$decoded,
						$content_info['status']
					),
				),
			);
		}

		// Fallback — single text item.
		return array(
			'items' => array(
				$this->buildItem(
					$tool,
					$text,
					$this->buildItemIdentifier( $server_key, $provider, $tool, $text ),
					$server_key,
					$provider,
					$tool
				),
			),
		);
	}

	/**
	 * Normalize a list of items from JSON array.
	 *
	 * @param array  $items      Raw items from MCP tool.
	 * @param string $server_key Server key.
	 * @param string $provider   Provider name.
	 * @param string $tool       Tool name.
	 * @return array Pipeline items array.
	 */
	private function normalizeItemList( array $items, string $server_key, string $provider, string $tool ): array {
		$pipeline_items = array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				// Scalar item — use as content directly.
				$pipeline_items[] = $this->buildItem(
					$tool,
					(string) $item,
					$this->buildItemIdentifier( $server_key, $provider, $tool, (string) $item ),
					$server_key,
					$provider,
					$tool
				);
				continue;
			}

			// Extract title from common field names.
			$title = $this->firstScalarField( $item, MCPFetchContract::itemTitleFields() );

			$content_info = $this->sourceContentFromItem( $item );
			$content      = $content_info['content'];

			// Extract a unique identifier for dedup.
			$item_id = $this->firstScalarField( $item, MCPFetchContract::itemIdentifierFields() );

			$identifier = $this->buildItemIdentifier(
				$server_key,
				$provider,
				$tool,
				'' !== $item_id ? $item_id : $content
			);

			$pipeline_items[] = $this->buildItem(
				$title,
				$content,
				$identifier,
				$server_key,
				$provider,
				$tool,
				$item,
				$content_info['status']
			);
		}

		if ( empty( $pipeline_items ) ) {
			return array();
		}

		return array( 'items' => $pipeline_items );
	}

	/**
	 * Detect plain-text MCP/provider error responses.
	 *
	 * Some MCP bridges return errors as plain text instead of JSON envelopes.
	 * Treat those as fetch errors rather than source items so pipelines do not
	 * hand provider/tool failures to the AI step as content.
	 *
	 * @param string $text Raw MCP tool output.
	 * @return string|null Error message, or null when the text is ordinary content.
	 */
	private function plainTextError( string $text ): ?string {
		$trimmed = trim( $text );
		if ( preg_match( MCPFetchContract::plainTextErrorPattern(), $trimmed ) ) {
			return $trimmed;
		}

		return null;
	}

	/**
	 * Extract source text from a provider-normalized object.
	 *
	 * Metadata-only objects must not be serialized as pseudo-content. Returning an
	 * explicit status lets the generic fetch guard fail before AI relevance.
	 *
	 * @param array $item Raw provider item.
	 * @return array{content:string,status:string}
	 */
	private function sourceContentFromItem( array $item ): array {
		foreach ( MCPFetchContract::sourceContentFields() as $field ) {
			if ( ! array_key_exists( $field, $item ) || is_array( $item[ $field ] ) ) {
				continue;
			}

			$content = trim( (string) $item[ $field ] );
			if ( '' !== $content ) {
				return array(
					'content' => $content,
					'status'  => MCPFetchContract::STATUS_USABLE,
				);
			}
		}

		return array(
			'content' => '',
			'status'  => MCPFetchContract::STATUS_MISSING_SOURCE_CONTENT,
		);
	}

	/**
	 * Validate that normalized MCP items contain usable source content.
	 *
	 * This guard runs after optional hydration and before Data Machine can enqueue
	 * the packet for AI relevance. Empty provider responses still remain clean
	 * no-item fetches; only non-empty, metadata-only packets become retryable
	 * fetch/hydration failures. Mixed packets keep usable items and drop only the
	 * unusable records so one failed hydration does not poison the full fetch.
	 *
	 * @param array            $result     Normalized MCP result.
	 * @param ExecutionContext $context    Execution context.
	 * @param string           $server_key Server key.
	 * @param string           $provider   Provider name.
	 * @param string           $tool       Tool name.
	 * @return bool True when the result has no items or at least one usable item.
	 */
	private function validateUsableResultItems( array &$result, ExecutionContext $context, string $server_key, string $provider, string $tool ): bool {
		$items = $result['items'] ?? array();
		if ( empty( $items ) || ! is_array( $items ) ) {
			return true;
		}

		$missing = array();
		$usable  = array();
		foreach ( $items as $item ) {
			if ( ! is_array( $item ) || $this->hasUsableSourceContent( $item ) ) {
				$usable[] = $item;
				continue;
			}

			$metadata  = is_array( $item['metadata'] ?? null ) ? $item['metadata'] : array();
			$missing[] = array_filter( array(
				'item_identifier'       => (string) ( $metadata['item_identifier'] ?? '' ),
				'source_url'            => (string) ( $metadata['source_url'] ?? '' ),
				'source_content_status' => (string) ( $metadata['source_content_status'] ?? '' ),
				'hydration_status'      => (string) ( $metadata['hydration_status'] ?? '' ),
			) );
		}

		if ( empty( $missing ) ) {
			return true;
		}

		$diagnostic_items = array_slice( $missing, 0, 10 );

		$result['diagnostics']['usable_source_content_items']  = count( $usable );
		$result['diagnostics']['dropped_source_content_items'] = count( $missing );
		$result['diagnostics']['missing_source_content_items'] = $diagnostic_items;

		if ( ! empty( $usable ) ) {
			$result['items'] = $usable;
			$context->log(
				'warning',
				sprintf( 'MCP: Dropped %d item(s) missing usable source content after hydration.', count( $missing ) ),
				array(
					'server'                       => $server_key,
					'provider'                     => $provider,
					'tool'                         => $tool,
					'usable_source_content_items'  => count( $usable ),
					'dropped_source_content_items' => count( $missing ),
					'missing_source_content_items' => $diagnostic_items,
				)
			);
			return true;
		}

		$error       = sprintf( 'MCP: %d item(s) missing usable source content after hydration.', count( $missing ) );
		$diagnostics = array(
			'server'                       => $server_key,
			'provider'                     => $provider,
			'tool'                         => $tool,
			'failure_class'                => MCPFetchContract::FAILURE_CLASS_MISSING_SOURCE_CONTENT,
			'error_excerpt'                => $this->boundedDiagnosticString( $error ),
			'missing_source_content_items' => $diagnostic_items,
		);
		$context->log(
			'error',
			$error,
			array_merge( $diagnostics, array( 'diagnostics' => $result['diagnostics'] ?? array() ) )
		);
		$this->failFetchJob( $context, $error, $diagnostics, MCPFetchContract::FAILURE_MISSING_SOURCE_CONTENT );

		return false;
	}

	/**
	 * Determine whether a normalized item has source text/context suitable for AI.
	 *
	 * @param array $item Normalized item.
	 * @return bool True when the item can be handed to AI relevance.
	 */
	private function hasUsableSourceContent( array $item ): bool {
		$metadata = is_array( $item['metadata'] ?? null ) ? $item['metadata'] : array();
		foreach ( MCPFetchContract::sourceStatusMetadataFields() as $status_key ) {
			$status = strtolower( (string) ( $metadata[ $status_key ] ?? '' ) );
			if ( in_array( $status, MCPFetchContract::unusableSourceStatuses(), true ) ) {
				return false;
			}
		}

		$content = trim( (string) ( $item['content'] ?? '' ) );
		return '' !== $content;
	}

	/**
	 * Build a single pipeline item.
	 *
	 * @param string $title       Item title.
	 * @param string $content     Item content.
	 * @param string $identifier  Dedup identifier.
	 * @param string $server_key  Server key.
	 * @param string $provider    Provider name.
	 * @param string $tool        Tool name.
	 * @param array  $raw_item    Optional raw item for additional metadata.
	 * @return array Pipeline item.
	 */
	private function buildItem( string $title, string $content, string $identifier, string $server_key, string $provider, string $tool, array $raw_item = array(), string $source_content_status = MCPFetchContract::STATUS_USABLE ): array {
		$metadata = array(
			'source_type'           => MCPFetchContract::SOURCE_TYPE,
			'item_identifier'       => $identifier,
			'mcp_server'            => $server_key,
			'mcp_tool'              => $tool,
			'source_content_status' => $source_content_status,
		);

		if ( ! empty( $provider ) ) {
			$metadata['mcp_provider'] = $provider;
		}

		// Carry through common fields as metadata.
		foreach ( MCPFetchContract::metadataFields() as $field ) {
			if ( isset( $raw_item[ $field ] ) ) {
				$value                      = $raw_item[ $field ];
				$metadata[ "mcp_{$field}" ] = $this->metadataValueToString( $value );
			}
		}

		if ( ! empty( $raw_item ) ) {
			$metadata['mcp_raw_item'] = $this->boundRawItemMetadata( $raw_item );
		}

		foreach ( array_diff( MCPFetchContract::sourceStatusMetadataFields(), array( 'source_content_status' ) ) as $status_field ) {
			if ( isset( $raw_item[ $status_field ] ) && ! is_array( $raw_item[ $status_field ] ) ) {
				$metadata[ $status_field ] = (string) $raw_item[ $status_field ];
			}
		}

		// Set original_date_gmt from common date fields.
		$date_field = $this->firstScalarField( $raw_item, MCPFetchContract::itemDateFields() );
		if ( ! empty( $date_field ) ) {
			$metadata['original_date_gmt'] = $date_field;
		}

		// Set source_url from common URL fields.
		$url_field = $this->firstScalarField( $raw_item, MCPFetchContract::itemSourceUrlFields() );
		if ( ! empty( $url_field ) ) {
			$metadata['source_url'] = $url_field;
		}

		// Provider-reported source visibility, so downstream writes can label
		// pages from fetch context rather than model output.
		$access     = is_array( $raw_item['access'] ?? null ) ? $raw_item['access'] : array();
		$visibility = $access['source_visibility'] ?? $raw_item['source_visibility'] ?? '';
		$visibility = is_scalar( $visibility ) ? trim( (string) $visibility ) : '';
		if ( '' !== $visibility ) {
			$metadata['source_visibility'] = $visibility;
		}

		$engine_data = array();
		if ( ! empty( $url_field ) ) {
			$engine_data['source_url'] = $url_field;
		}
		if ( '' !== $visibility ) {
			$engine_data['source_visibility'] = $visibility;
		}
		if ( ! empty( $date_field ) ) {
			$engine_data['original_date_gmt'] = $date_field;
		}
		if ( ! empty( $engine_data ) ) {
			$metadata['_engine_data'] = $engine_data;
		}

		return array(
			'title'    => $title,
			'content'  => $content,
			'metadata' => $metadata,
		);
	}

	/**
	 * Return the first scalar value from a prioritized list of provider fields.
	 *
	 * @param array  $item     Provider item.
	 * @param array  $fields   Field names in priority order.
	 * @param string $fallback Value returned when no scalar field is present.
	 * @return string Field value or fallback.
	 */
	private function firstScalarField( array $item, array $fields, string $fallback = '' ): string {
		foreach ( $fields as $field ) {
			if ( isset( $item[ $field ] ) && is_scalar( $item[ $field ] ) ) {
				return (string) $item[ $field ];
			}
		}

		return $fallback;
	}

	/**
	 * Hydrate search-like MCP hits to full source bodies when possible.
	 *
	 * Only item URLs on the server's hydration host list are read; see
	 * Intelligence_Read_Host_Allowlist for how the list is resolved.
	 *
	 * @param array            $result        Normalized MCP result.
	 * @param string           $tool          MCP tool name.
	 * @param ExecutionContext $context       Execution context for logging.
	 * @param string           $agent_slug    Agent slug for scoped config.
	 * @param string           $server_key    Context server that returned the items.
	 * @param string           $provider      Provider on that server.
	 * @param array            $server_config Context server config, when already loaded.
	 * @return array Result with hydrated item bodies where available.
	 */
	private function hydrateResultItems( array $result, string $tool, ExecutionContext $context, string $agent_slug = '', string $server_key = '', string $provider = '', array $server_config = array() ): array {
		if ( empty( $result['items'] ) || ! is_array( $result['items'] ) ) {
			return $result;
		}

		$allowed_hosts = null;
		$hydrated      = 0;
		$rejected      = 0;
		foreach ( $result['items'] as $index => $item ) {
			if ( ! is_array( $item ) || ! $this->shouldHydrateItem( $item, $tool ) ) {
				continue;
			}

			$url = $this->itemSourceUrl( $item );
			if ( '' === $url ) {
				continue;
			}

			if ( null === $allowed_hosts ) {
				$allowed_hosts = \Intelligence_Read_Host_Allowlist::for_server( $server_key, $provider, $server_config, $agent_slug );
			}
			if ( ! \Intelligence_Read_Host_Allowlist::url_allowed( $url, $allowed_hosts ) ) {
				++$rejected;
				continue;
			}

			// Item URLs come from the remote response: hydrate only through
			// remote provider resolvers on allowlisted external hosts, never locally.
			$envelope = \Intelligence_Read::run( array_filter( array(
				'ref'         => $url,
				'agent_slug'  => $agent_slug,
				'server_key'  => $server_key,
				'remote_only' => true,
			) ) + array( 'allowed_hosts' => $allowed_hosts ) );
			if ( empty( $envelope['success'] ) ) {
				continue;
			}

			$body = $this->bodyFromReadEnvelope( $envelope );
			if ( '' === $body || strlen( $body ) <= strlen( (string) ( $item['content'] ?? '' ) ) ) {
				continue;
			}

			$result['items'][ $index ]['content'] = $body;
			if ( ! empty( $envelope['title'] ) ) {
				$result['items'][ $index ]['title'] = (string) $envelope['title'];
			}

			$metadata                          = is_array( $result['items'][ $index ]['metadata'] ?? null ) ? $result['items'][ $index ]['metadata'] : array();
			$metadata['source_url']            = $url;
			$metadata['source_content_status'] = MCPFetchContract::STATUS_USABLE;
			$metadata['mcp_hydrated_source']   = array(
				'url'    => $url,
				'source' => (string) ( $envelope['resolved']['source'] ?? $envelope['source'] ?? '' ),
				'tool'   => (string) ( $envelope['resolved']['tool'] ?? $envelope['tool'] ?? '' ),
			);

			$date = $this->dateFromReadEnvelope( $envelope );
			if ( '' !== $date ) {
				$metadata['original_date_gmt'] = $date;
			}

			$engine_data               = is_array( $metadata['_engine_data'] ?? null ) ? $metadata['_engine_data'] : array();
			$engine_data['source_url'] = $url;
			if ( '' !== $date ) {
				$engine_data['original_date_gmt'] = $date;
			}
			$metadata['_engine_data'] = $engine_data;

			$result['items'][ $index ]['metadata'] = $metadata;
			++$hydrated;
		}

		if ( $rejected > 0 ) {
			$result['diagnostics']['hydration_host_rejected_items'] = $rejected;
			$context->log( 'info', sprintf( 'MCP: Skipped hydration for %d item(s) whose source host is not on the hydration host list.', $rejected ) );
		}

		if ( $hydrated > 0 ) {
			$result['diagnostics']['hydrated_items'] = $hydrated;
			$context->log( 'info', sprintf( 'MCP: Hydrated %d item(s) from source URLs.', $hydrated ) );
		}

		return $result;
	}

	/**
	 * Run provider-specific post-processing over normalized MCP items/results.
	 *
	 * Integrations can adjust normalized item content/metadata or aggregate the
	 * final result without replacing the full fetch handler. Returning a result
	 * with `success => false` or an `error` marks the fetch as failed.
	 *
	 * @param array            $result     Normalized MCP result.
	 * @param array            $config     Handler configuration.
	 * @param ExecutionContext $context    Execution context.
	 * @param string           $server_key MCP server key.
	 * @param string           $provider   MCP provider.
	 * @param string           $tool       MCP tool.
	 * @param string           $agent_slug Agent slug, when known.
	 * @return array Post-processed result.
	 */
	private function postProcessResult( array $result, array $config, ExecutionContext $context, string $server_key, string $provider, string $tool, string $agent_slug ): array {
		$items        = isset( $result['items'] ) && is_array( $result['items'] ) ? $result['items'] : array();
		$hook_context = array(
			'result'            => $result,
			'items'             => $items,
			'config'            => $config,
			'execution_context' => $context,
			'server_key'        => $server_key,
			'provider'          => $provider,
			'tool'              => $tool,
			'agent_slug'        => $agent_slug,
		);

		if ( function_exists( 'apply_filters' ) && ! empty( $items ) ) {
			$processed_items = array();
			foreach ( $items as $index => $item ) {
				$item_context          = $hook_context;
				$item_context['index'] = $index;
				$processed_items[]     = apply_filters( 'intelligence_mcp_fetch_item', $item, $item_context );
			}
			$result['items']        = $processed_items;
			$hook_context['result'] = $result;
			$hook_context['items']  = $processed_items;
		}

		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'intelligence_mcp_fetch_result', $result, $hook_context );
			if ( is_array( $filtered ) ) {
				return $filtered;
			}
		}

		return $result;
	}

	/**
	 * Whether a post-processor marked the fetch result as failed.
	 *
	 * @param array $result Post-processed result.
	 * @return bool True when the result should fail the fetch job.
	 */
	private function isPostProcessFailure( array $result ): bool {
		return ( isset( $result['success'] ) && false === $result['success'] ) || isset( $result['error'] );
	}

	/**
	 * Decide whether an MCP result should be full-source hydrated.
	 *
	 * @param array  $item Normalized pipeline item.
	 * @param string $tool MCP tool name.
	 * @return bool True when the item is search/snippet-like.
	 */
	private function shouldHydrateItem( array $item, string $tool ): bool {
		if ( false !== stripos( $tool, 'search' ) ) {
			return true;
		}

		$metadata = is_array( $item['metadata'] ?? null ) ? $item['metadata'] : array();
		$raw      = is_array( $metadata['mcp_raw_item'] ?? null ) ? $metadata['mcp_raw_item'] : array();
		foreach ( MCPFetchContract::hydrationSignalFields() as $key ) {
			if ( array_key_exists( $key, $raw ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Extract a source URL from a normalized item.
	 *
	 * @param array $item Normalized item.
	 * @return string Source URL or empty string.
	 */
	private function itemSourceUrl( array $item ): string {
		$metadata = is_array( $item['metadata'] ?? null ) ? $item['metadata'] : array();
		$url      = (string) ( $metadata['source_url'] ?? '' );
		if ( '' !== $url && filter_var( $url, FILTER_VALIDATE_URL ) ) {
			return $url;
		}

		$raw = is_array( $metadata['mcp_raw_item'] ?? null ) ? $metadata['mcp_raw_item'] : array();
		foreach ( MCPFetchContract::sourceUrlFields() as $key ) {
			$url = (string) ( $raw[ $key ] ?? '' );
			if ( '' !== $url && filter_var( $url, FILTER_VALIDATE_URL ) ) {
				return $url;
			}
		}

		return '';
	}

	/**
	 * Extract useful text from a read envelope.
	 *
	 * @param array $envelope Read envelope.
	 * @return string Body text.
	 */
	private function bodyFromReadEnvelope( array $envelope ): string {
		$metadata = is_array( $envelope['metadata'] ?? null ) ? $envelope['metadata'] : array();
		$post     = $this->postFromReadEnvelope( $envelope );
		$result   = $this->sourceContextMetadata( $metadata );
		$body     = '';
		foreach ( array( $post, $result ) as $source ) {
			foreach ( MCPFetchContract::readBodyFields() as $key ) {
				if ( ! empty( $source[ $key ] ) && is_scalar( $source[ $key ] ) ) {
					$body = (string) $source[ $key ];
					break 2;
				}
			}
		}

		if ( '' === $body ) {
			$body = is_scalar( $envelope['body'] ?? null ) ? (string) $envelope['body'] : '';
		}

		$source_context = $this->sourceContextFromReadEnvelope( $envelope );
		if ( '' === $source_context ) {
			return $body;
		}

		return $source_context . "\n\n" . $body;
	}

	/**
	 * Build a compact, readable source context block from structured read metadata.
	 *
	 * @param array $envelope Read envelope.
	 * @return string Context block or empty string.
	 */
	private function sourceContextFromReadEnvelope( array $envelope ): string {
		$raw_metadata          = is_array( $envelope['metadata'] ?? null ) ? $envelope['metadata'] : array();
		$metadata              = $this->sourceContextMetadata( $raw_metadata );
		$lines                 = array();
		$has_structured_signal = false;

		$title = is_scalar( $envelope['title'] ?? null ) ? trim( (string) $envelope['title'] ) : '';
		if ( '' !== $title ) {
			$lines[] = '- Title: ' . $title;
		}

		foreach ( MCPFetchContract::sourceContextScalarLabels() as $key => $label ) {
			if ( ! empty( $metadata[ $key ] ) && is_scalar( $metadata[ $key ] ) ) {
				$lines[] = '- ' . $label . ': ' . (string) $metadata[ $key ];
				if ( ! in_array( $key, MCPFetchContract::sourceContextSignalKeys(), true ) ) {
					$has_structured_signal = true;
				}
			}
		}

		$labels = $this->sourceContextLabels( $metadata['labels'] ?? array() );
		if ( ! empty( $labels ) ) {
			$lines[]               = '- Labels: ' . implode( ', ', $labels );
			$has_structured_signal = true;
		}

		$closing_prs = $this->sourceContextClosingPullRequests( $metadata );
		if ( ! empty( $closing_prs ) ) {
			$lines[]               = '- Closing pull requests: ' . implode( ', ', $closing_prs );
			$has_structured_signal = true;
		}

		if ( empty( $lines ) || ! $has_structured_signal ) {
			return '';
		}

		return "Source context:\n" . implode( "\n", array_values( array_unique( $lines ) ) );
	}

	/**
	 * Normalize provider metadata wrappers to the source object.
	 *
	 * @param array $metadata Read metadata.
	 * @return array
	 */
	private function sourceContextMetadata( array $metadata ): array {
		foreach ( MCPFetchContract::sourceContextWrappers() as $key ) {
			if ( is_array( $metadata[ $key ] ?? null ) ) {
				return $metadata[ $key ];
			}
		}

		return $metadata;
	}

	/**
	 * Extract label names from common provider metadata shapes.
	 *
	 * @param mixed $labels Raw labels value.
	 * @return string[]
	 */
	private function sourceContextLabels( $labels ): array {
		if ( ! is_array( $labels ) ) {
			return array();
		}

		$out = array();
		foreach ( $labels as $label ) {
			if ( is_scalar( $label ) ) {
				$out[] = trim( (string) $label );
			} elseif ( is_array( $label ) && is_scalar( $label['name'] ?? null ) ) {
				$out[] = trim( (string) $label['name'] );
			}
		}

		return array_values( array_filter( array_unique( $out ) ) );
	}

	/**
	 * Extract closing PR references from common GitHub metadata shapes.
	 *
	 * @param array $metadata Read metadata.
	 * @return string[]
	 */
	private function sourceContextClosingPullRequests( array $metadata ): array {
		$refs = array();
		foreach ( MCPFetchContract::closingPullRequestFields() as $key ) {
			if ( is_array( $metadata[ $key ] ?? null ) ) {
				$refs = array_merge( $refs, $metadata[ $key ] );
			}
		}

		$out = array();
		foreach ( $refs as $ref ) {
			if ( is_scalar( $ref ) ) {
				$out[] = trim( (string) $ref );
				continue;
			}

			if ( ! is_array( $ref ) ) {
				continue;
			}

			$number = is_scalar( $ref['number'] ?? null ) ? '#' . (string) $ref['number'] : '';
			$url    = is_scalar( $ref['url'] ?? null ) ? (string) $ref['url'] : '';
			$out[]  = trim( trim( $number . ' ' . $url ) );
		}

		return array_values( array_filter( array_unique( $out ) ) );
	}

	/**
	 * Extract source publication date from a read envelope.
	 *
	 * @param array $envelope Read envelope.
	 * @return string Date string or empty string.
	 */
	private function dateFromReadEnvelope( array $envelope ): string {
		$metadata = is_array( $envelope['metadata'] ?? null ) ? $envelope['metadata'] : array();
		foreach ( array( $this->postFromReadEnvelope( $envelope ), $this->sourceContextMetadata( $metadata ) ) as $source ) {
			foreach ( MCPFetchContract::readDateFields() as $key ) {
				if ( ! empty( $source[ $key ] ) && is_scalar( $source[ $key ] ) ) {
					return (string) $source[ $key ];
				}
			}
		}

		return '';
	}

	/**
	 * Extract the primary post object from a read envelope.
	 *
	 * Some read providers return structured JSON as the envelope body instead of
	 * metadata. Keep exact-source refreshes grounded in that source payload.
	 *
	 * @param array $envelope Read envelope.
	 * @return array Source post object, or empty array.
	 */
	private function postFromReadEnvelope( array $envelope ): array {
		$metadata = is_array( $envelope['metadata'] ?? null ) ? $envelope['metadata'] : array();
		foreach ( array( $metadata, $this->sourceContextMetadata( $metadata ), $this->decodedReadEnvelopeBody( $envelope ) ) as $source ) {
			if ( is_array( $source['posts'][0] ?? null ) ) {
				return $source['posts'][0];
			}
		}

		return array();
	}

	/**
	 * Decode JSON bodies returned by read providers.
	 *
	 * @param array $envelope Read envelope.
	 * @return array Decoded object, or empty array.
	 */
	private function decodedReadEnvelopeBody( array $envelope ): array {
		$body = is_scalar( $envelope['body'] ?? null ) ? trim( (string) $envelope['body'] ) : '';
		if ( '' === $body || ! in_array( $body[0], array( '{', '[' ), true ) ) {
			return array();
		}

		$decoded = json_decode( $body, true, \Intelligence_MCP_Limits::JSON_DEPTH );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Convert MCP metadata values into a readable scalar string.
	 *
	 * GitHub and similar providers return nested arrays for fields like labels
	 * and user. Avoid raw implode() on nested arrays so metadata promotion does
	 * not emit PHP array conversion warnings during fetch.
	 *
	 * @param mixed $value Raw metadata value.
	 * @return string Stringified metadata value.
	 */
	private function metadataValueToString( $value ): string {
		if ( is_scalar( $value ) || null === $value ) {
			return (string) $value;
		}

		if ( is_array( $value ) ) {
			$parts = array();
			foreach ( $value as $item ) {
				if ( is_scalar( $item ) || null === $item ) {
					$parts[] = (string) $item;
					continue;
				}

				if ( is_array( $item ) ) {
					$label = $item['name'] ?? $item['login'] ?? $item['title'] ?? $item['id'] ?? null;
					if ( null !== $label && ! is_array( $label ) ) {
						$parts[] = (string) $label;
					}
				}
			}

			return implode( ', ', array_filter( $parts, static fn( $part ) => '' !== $part ) );
		}

		return '';
	}

	/**
	 * Bound raw MCP item metadata so provider fields survive without unbounded payloads.
	 *
	 * @param mixed $value Raw metadata value.
	 * @param int   $depth Current recursion depth.
	 * @return mixed Bounded metadata value.
	 */
	private function boundRawItemMetadata( $value, int $depth = 0 ) {
		if ( $depth >= 4 ) {
			return is_scalar( $value ) || null === $value ? $value : '[truncated]';
		}

		if ( is_string( $value ) ) {
			return mb_strlen( $value ) > 2000 ? mb_substr( $value, 0, 1997 ) . '...' : $value;
		}

		if ( is_scalar( $value ) || null === $value ) {
			return $value;
		}

		if ( ! is_array( $value ) ) {
			return '[unsupported]';
		}

		$bounded = array();
		$count   = 0;
		foreach ( $value as $key => $item ) {
			if ( $count >= 50 ) {
				$bounded['__truncated'] = true;
				break;
			}

			$bounded[ $key ] = $this->boundRawItemMetadata( $item, $depth + 1 );
			++$count;
		}

		return $bounded;
	}

	/**
	 * Bound and redact diagnostic values before they are written to job artifacts.
	 *
	 * @param mixed $value Raw diagnostic value.
	 * @param int   $depth Current recursion depth.
	 * @return mixed Bounded diagnostic value.
	 */
	private function summarizeDiagnosticValue( $value, int $depth = 0 ) {
		if ( $depth >= 3 ) {
			return is_scalar( $value ) || null === $value ? $value : '[truncated]';
		}

		if ( is_string( $value ) ) {
			return $this->boundedDiagnosticString( $value, 500 );
		}

		if ( is_scalar( $value ) || null === $value ) {
			return $value;
		}

		if ( ! is_array( $value ) ) {
			return '[unsupported]';
		}

		$bounded = array();
		$count   = 0;
		foreach ( $value as $key => $item ) {
			if ( $count >= 30 ) {
				$bounded['__truncated'] = true;
				break;
			}

			$key_string = (string) $key;
			if ( preg_match( '/(authorization|token|secret|password|cookie|api[_-]?key|bearer)/i', $key_string ) ) {
				$bounded[ $key ] = '[redacted]';
			} else {
				$bounded[ $key ] = $this->summarizeDiagnosticValue( $item, $depth + 1 );
			}

			++$count;
		}

		return $bounded;
	}

	/**
	 * Return a bounded diagnostic string.
	 */
	private function boundedDiagnosticString( string $value, int $limit = 2000 ): string {
		$value = trim( $value );
		return mb_strlen( $value ) > $limit ? mb_substr( $value, 0, $limit - 3 ) . '...' : $value;
	}

	/**
	 * Build a deterministic item identifier for dedup.
	 *
	 * @param string $server_key Server key.
	 * @param string $provider   Provider name.
	 * @param string $tool       Tool name.
	 * @param string $unique     Unique value (ID, URL, or content hash).
	 * @return string Identifier string.
	 */
	private function buildItemIdentifier( string $server_key, string $provider, string $tool, string $unique ): string {
		$parts  = array_filter( array( 'mcp', $server_key, $provider, $tool ) );
		$prefix = implode( '_', $parts );

		// If the unique value is short enough to be an ID/URL, use it directly.
		if ( strlen( $unique ) <= 256 ) {
			return $prefix . '_' . $unique;
		}

		// Long content — hash it.
		return $prefix . '_' . md5( $unique );
	}

	/**
	 * Extract a title from text content (first line or first N chars).
	 *
	 * @param string $text Content text.
	 * @return string Extracted title.
	 */
	private function extractTitle( string $text ): string {
		$first_line = strtok( $text, "\n" );

		if ( ! $first_line ) {
			return 'MCP Result';
		}

		// Strip markdown heading prefix.
		$first_line = ltrim( $first_line, '# ' );

		// Truncate if too long.
		if ( mb_strlen( $first_line ) > 120 ) {
			return mb_substr( $first_line, 0, 117 ) . '...';
		}

		return $first_line;
	}

	/**
	 * Check if an array is sequential (list) vs associative (object).
	 *
	 * @param array $arr Array to check.
	 * @return bool True if sequential.
	 */
	private function isSequentialArray( array $arr ): bool {
		if ( empty( $arr ) ) {
			return true;
		}

		return array_keys( $arr ) === range( 0, count( $arr ) - 1 );
	}

	/**
	 * Check whether a decoded MCP object is itself the item, not a list wrapper.
	 *
	 * @param array $item Decoded associative object.
	 * @return bool True when scalar item fields are present.
	 */
	private function looksLikeSingleItem( array $item ): bool {
		foreach ( MCPFetchContract::singleItemFields() as $field ) {
			if ( isset( $item[ $field ] ) && ! is_array( $item[ $field ] ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Get a named result-list field from a decoded MCP response object.
	 *
	 * This intentionally avoids the old "first array field wins" heuristic:
	 * single resources often contain nested arrays such as comments, labels, or
	 * attachments that are part of the resource, not the result collection.
	 *
	 * @param array $decoded Decoded associative object.
	 * @return array|null List field value, or null when none is present.
	 */
	private function getResultListField( array $decoded ): ?array {
		foreach ( MCPFetchContract::resultListFields() as $field ) {
			$value = $decoded[ $field ] ?? null;
			if ( is_array( $value ) && $this->isSequentialArray( $value ) ) {
				return $value;
			}
		}

		return null;
	}

	/**
	 * Find a tool input schema by name.
	 *
	 * @param array  $tools Tool definitions.
	 * @param string $tool  Tool name.
	 * @return array Tool input schema, or empty array when unavailable.
	 */
	private function findToolSchema( array $tools, string $tool ): array {
		foreach ( $tools as $definition ) {
			$definition = is_object( $definition ) ? (array) $definition : $definition;
			if ( ! is_array( $definition ) || ( $definition['name'] ?? '' ) !== $tool ) {
				continue;
			}

			$schema = $definition['inputSchema'] ?? array();
			return is_array( $schema ) ? $schema : ( is_object( $schema ) ? (array) $schema : array() );
		}

		return array();
	}

	/**
	 * Whether the loaded provider exposed the requested tool.
	 */
	private function toolExists( array $tools, string $tool ): bool {
		foreach ( $tools as $definition ) {
			$definition = is_object( $definition ) ? (array) $definition : $definition;
			if ( is_array( $definition ) && ( $definition['name'] ?? '' ) === $tool ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Return a bounded list of loaded provider tool names for diagnostics.
	 *
	 * @return string[]
	 */
	private function toolNames( array $tools ): array {
		$names = array();
		foreach ( $tools as $definition ) {
			$definition = is_object( $definition ) ? (array) $definition : $definition;
			$name       = is_array( $definition ) ? (string) ( $definition['name'] ?? '' ) : '';
			if ( '' !== $name ) {
				$names[] = $name;
			}

			if ( count( $names ) >= 50 ) {
				$names[] = '[truncated]';
				break;
			}
		}

		return $names;
	}

	/**
	 * Build a native pagination plan from tool params, schema, and max_items.
	 *
	 * The plan describes how to walk the source efficiently — page size and
	 * starting page only. Termination is driven by Data Machine's
	 * FreshCandidateCollector at scan time, not by a precomputed page upper
	 * bound, because already-processed rows are skipped during the scan.
	 *
	 * @param array $params    Explicit tool params.
	 * @param array $schema    Tool input schema.
	 * @param int   $max_items Requested Data Machine max_items (0 = unlimited).
	 * @param array $pagination Optional source pagination config.
	 * @return array Pagination plan.
	 */
	private function buildPaginationPlan( array $params, array $schema, int $max_items, array $pagination = array() ): array {
		$properties = $schema['properties'] ?? array();
		$properties = is_object( $properties ) ? (array) $properties : $properties;
		$properties = is_array( $properties ) ? $properties : array();
		foreach ( $properties as $name => $property ) {
			if ( is_object( $property ) ) {
				$properties[ $name ] = (array) $property;
			}
		}
		$per_page_key      = isset( $properties['per_page'] ) ? 'per_page' : ( isset( $properties['perPage'] ) ? 'perPage' : '' );
		$has_per_page      = '' !== $per_page_key;
		$has_page          = isset( $properties['page'] );
		$explicit_per_page = $has_per_page && array_key_exists( $per_page_key, $params );
		$explicit_page     = array_key_exists( 'page', $params );
		$per_page_property = $has_per_page ? ( $properties[ $per_page_key ] ?? array() ) : array();
		$page_size         = $explicit_per_page ? max( 1, absint( $params[ $per_page_key ] ) ) : max( 1, $this->schemaDefaultInt( $per_page_property, 10 ) );

		if ( $max_items > 0 && $has_per_page && ! $explicit_per_page ) {
			// Pull a full schema-allowed page so the collector can survive a
			// run of already-processed rows at the head of the feed without
			// burning an extra round-trip per skipped candidate.
			$schema_max              = $this->schemaMaximumInt( $per_page_property );
			$max_page_size           = $schema_max > 0 ? min( $schema_max, max( $max_items, $page_size ) ) : max( $max_items, $page_size );
			$page_size               = max( $page_size, $max_page_size );
			$params[ $per_page_key ] = $page_size;
		}

		$start_page = $explicit_page ? max( 1, absint( $params['page'] ) ) : max( 1, $this->schemaDefaultInt( $properties['page'] ?? array(), 1 ) );
		$use_page   = $max_items > 0 && $has_page && ! $explicit_page;

		$pagination_type = (string) ( $pagination['type'] ?? '' );
		$limit_param     = (string) ( $pagination['limit_param'] ?? 'limit' );
		$offset_param    = (string) ( $pagination['offset_param'] ?? 'offset' );
		$use_offset      = $max_items > 0 && MCPFetchContract::PAGINATION_OFFSET_LIMIT === $pagination_type && '' !== $limit_param && '' !== $offset_param;
		$start_offset    = isset( $params[ $offset_param ] ) ? max( 0, absint( $params[ $offset_param ] ) ) : 0;

		if ( $use_offset ) {
			$page_size = isset( $params[ $limit_param ] ) ? max( 1, absint( $params[ $limit_param ] ) ) : $page_size;
		}

		if ( $max_items > 0 && $has_page && ! $explicit_page ) {
			$params['page'] = $start_page;
		}

		if ( $use_offset ) {
			$params[ $offset_param ] = $start_offset;
			$params[ $limit_param ]  = $page_size;
		}

		return array(
			'params'            => $params,
			'page_size'         => $page_size,
			'start_page'        => $start_page,
			'use_page'          => $use_page,
			'has_per_page'      => $has_per_page,
			'has_page'          => $has_page,
			'use_offset'        => $use_offset,
			'limit_param'       => $limit_param,
			'offset_param'      => $offset_param,
			'start_offset'      => $start_offset,
			'explicit_per_page' => $explicit_per_page,
			'explicit_page'     => $explicit_page,
		);
	}

	/**
	 * Read an integer default from a schema property.
	 *
	 * @param array $property Schema property.
	 * @param int   $fallback Fallback value.
	 * @return int Positive integer default.
	 */
	private function schemaDefaultInt( array $property, int $fallback ): int {
		$value = isset( $property['default'] ) ? absint( $property['default'] ) : 0;
		return $value > 0 ? $value : $fallback;
	}

	/**
	 * Read an integer maximum from schema metadata or description text.
	 *
	 * @param array $property Schema property.
	 * @return int Positive maximum, or 0 when unknown.
	 */
	private function schemaMaximumInt( array $property ): int {
		if ( isset( $property['maximum'] ) ) {
			return absint( $property['maximum'] );
		}

		$description = (string) ( $property['description'] ?? '' );
		if ( preg_match( '/\bmax(?:imum)?\s*:?\s*(\d+)\b/i', $description, $matches ) ) {
			return absint( $matches[1] );
		}

		return 0;
	}

	/**
	 * Build pagination diagnostics for logs and returned handler metadata.
	 *
	 * Selection-time accounting from the FreshCandidateCollector is folded in
	 * under the `collector` key so consumers can see processed/claimed skip
	 * counts without reaching into a separate diagnostic surface.
	 *
	 * @param int                     $max_items   Requested Data Machine max_items.
	 * @param array                   $plan        Pagination plan.
	 * @param int                     $pages       Pages fetched.
	 * @param int                     $raw_count   Raw normalized item count before selection.
	 * @param FreshCandidateCollector $collector   Selection-time collector.
	 * @param string                  $stop_reason Stop reason.
	 * @return array Diagnostics.
	 */
	private function buildPaginationDiagnostics( int $max_items, array $plan, int $pages, int $raw_count, FreshCandidateCollector $collector, string $stop_reason ): array {
		$accepted = $collector->count();

		return array(
			'requested_max_items' => $max_items,
			'native_page_size'    => $plan['page_size'],
			'pages_fetched'       => $pages,
			'raw_item_count'      => $raw_count,
			'filtered_count'      => $accepted,
			'scheduled_count'     => $max_items > 0 ? min( $accepted, $max_items ) : $accepted,
			'stop_reason'         => $stop_reason,
			'used_native_page'    => $plan['use_page'],
			'used_offset_limit'   => $plan['use_offset'],
			'has_native_per_page' => $plan['has_per_page'],
			'has_native_page'     => $plan['has_page'],
			'offset_param'        => $plan['offset_param'],
			'limit_param'         => $plan['limit_param'],
			'explicit_per_page'   => $plan['explicit_per_page'],
			'explicit_page'       => $plan['explicit_page'],
			'collector'           => $collector->getDiagnostics(),
		);
	}

	/**
	 * Resolve params from config — supports both JSON string and array.
	 *
	 * @param array $config Handler configuration.
	 * @return array Resolved params.
	 */
	private function resolveParams( array $config ): array {
		$params = $config['params'] ?? array();

		if ( is_string( $params ) ) {
			$decoded = json_decode( $params, true );
			return is_array( $decoded ) ? $decoded : array();
		}

		return is_array( $params ) ? $params : array();
	}

	/**
	 * Resolve max_items from config.
	 *
	 * @param array $config Handler configuration.
	 * @return int Positive max_items value, or 0 when unset.
	 */
	private function resolveMaxItems( array $config ): int {
		return isset( $config['max_items'] ) ? absint( $config['max_items'] ) : 0;
	}

	/**
	 * Get the display label.
	 *
	 * @return string Handler label.
	 */
	public static function get_label(): string {
		return __( 'MCP Server', 'intelligence' );
	}
}
