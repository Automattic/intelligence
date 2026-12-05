<?php
/**
 * Smoke tests for durable wiki source refresh task wiring.
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Engine\AI\System\Tasks {
	abstract class SystemTask {
		public function getWorkflow( array $params ): array { return array( 'steps' => array() ); }
		abstract public function executeTask( int $jobId, array $params ): void;
		abstract public function getTaskType(): string;
		public static function getTaskMeta(): array { return array(); }
		protected function failJob( int $jobId, string $message ): void { unset( $jobId, $message ); }
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
	}
	if ( ! defined( 'INTELLIGENCE_PLUGIN_DIR' ) ) {
		define( 'INTELLIGENCE_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );
	}

	if ( ! function_exists( 'wp_parse_url' ) ) {
		function wp_parse_url( string $url ) { return parse_url( $url ); }
	}
	if ( ! function_exists( 'sanitize_text_field' ) ) {
		function sanitize_text_field( string $text ): string { return trim( preg_replace( '/[^A-Za-z0-9_.-]/', '', $text ) ?? '' ); }
	}
	if ( ! function_exists( 'sanitize_title' ) ) {
		function sanitize_title( string $text ): string { return strtolower( trim( preg_replace( '/[^A-Za-z0-9_-]+/', '-', $text ) ?? '', '-' ) ); }
	}
	if ( ! function_exists( 'esc_url_raw' ) ) {
		function esc_url_raw( string $url ): string { return $url; }
	}
	if ( ! function_exists( 'absint' ) ) {
		function absint( $value ): int { return abs( (int) $value ); }
	}
	if ( ! function_exists( 'wp_json_encode' ) ) {
		function wp_json_encode( $value ): string { return (string) json_encode( $value ); }
	}
	if ( ! function_exists( 'get_post_meta' ) ) {
		function get_post_meta( int $post_id, string $key, bool $single = false ) { unset( $post_id, $key, $single ); return ''; }
	}
	$GLOBALS['intelligence_source_refresh_filters'] = array();
	if ( ! function_exists( 'add_filter' ) ) {
		function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
			unset( $priority, $accepted_args );
			$GLOBALS['intelligence_source_refresh_filters'][ $hook ][] = $callback;
		}
	}
	if ( ! function_exists( 'apply_filters' ) ) {
		function apply_filters( string $hook, $value, ...$args ) {
			foreach ( $GLOBALS['intelligence_source_refresh_filters'][ $hook ] ?? array() as $callback ) {
				$value = $callback( $value, ...$args );
			}
			return $value;
		}
	}

	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-source-refresh-task.php';

	$failures = 0;
	$assert   = static function ( bool $condition, string $message ) use ( &$failures ): void {
		if ( $condition ) {
			echo "  [PASS] {$message}\n";
			return;
		}
		++$failures;
		echo "  [FAIL] {$message}\n";
	};

	echo "Wiki source refresh task smoke\n";

	$unresolved = Intelligence_Wiki_Source_Refresh_Task::source_fetch_config( 'https://github.com/woocommerce/woocommerce/issues/64517' );
	add_filter(
		'intelligence_wiki_source_fetch_config',
		static function ( array $config, string $url ): array {
			if ( ! empty( $config ) ) {
				return $config;
			}

			return array(
				'server'     => 'test-server',
				'provider'   => 'read',
				'tool'       => 'read',
				'query'      => $url,
				'max_items'  => 1,
				'read_ref'   => true,
				'source_url' => $url,
			);
		},
		10,
		2
	);

	$task      = new Intelligence_Wiki_Source_Refresh_Task();
	$meta      = Intelligence_Wiki_Source_Refresh_Task::getTaskMeta();
	$workflow  = $task->getWorkflow(
		array(
			'root'       => 'woocommerce',
			'source_url' => 'https://github.com/woocommerce/woocommerce/issues/64517',
			'post_id'    => 1843,
		)
	);
	$issue     = Intelligence_Wiki_Source_Refresh_Task::source_fetch_config( 'https://github.com/woocommerce/woocommerce/issues/64517' );
	$generic   = Intelligence_Wiki_Source_Refresh_Task::source_fetch_config( 'https://example.com/source-page' );
	$invalid   = Intelligence_Wiki_Source_Refresh_Task::source_fetch_config( 'mailto:test@example.com' );
	$task_file = (string) file_get_contents( INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-source-refresh-task.php' );
	$bootstrap = (string) file_get_contents( INTELLIGENCE_PLUGIN_DIR . 'intelligence.php' );
	$system_tasks = (string) file_get_contents( INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/register-system-tasks.php' );
	$cli       = (string) file_get_contents( INTELLIGENCE_PLUGIN_DIR . 'inc/cli/class-intelligence-wiki-brain-command.php' );
	$handler      = (string) file_get_contents( INTELLIGENCE_PLUGIN_DIR . 'inc/handlers/class-wiki-upsert-handler.php' );
	$mcp          = (string) file_get_contents( INTELLIGENCE_PLUGIN_DIR . 'inc/handlers/class-mcp-fetch-handler.php' );
	$mcp_contract = (string) file_get_contents( INTELLIGENCE_PLUGIN_DIR . 'inc/handlers/class-mcp-fetch-contract.php' );
	$ability      = (string) file_get_contents( INTELLIGENCE_PLUGIN_DIR . 'inc/abilities/wiki/class-wiki-upsert-ability.php' );

	$assert( 'wiki_source_refresh' === $task->getTaskType(), 'task type is wiki_source_refresh' );
	$assert( 'Wiki Source Refresh' === ( $meta['label'] ?? '' ), 'task exposes source refresh label' );
	$assert( 3 === count( $workflow['steps'] ?? array() ), 'task workflow has fetch, AI, and upsert steps' );
	$assert( array( 'fetch', 'ai', 'upsert' ) === array_column( $workflow['steps'], 'step_type' ), 'task workflow emits canonical step types' );
	$assert( 'mcp' === ( $workflow['steps'][0]['handler_slugs'][0] ?? '' ), 'task workflow fetches through MCP handler' );
	$assert( 'wiki_upsert' === ( $workflow['steps'][2]['handler_slugs'][0] ?? '' ), 'task workflow writes through wiki_upsert handler' );
	$assert( array() === array_filter( $workflow['steps'], static fn( array $step ): bool => array_key_exists( 'type', $step ) || array_key_exists( 'handler_slug', $step ) || array_key_exists( 'handler_config', $step ) ), 'task workflow emits no legacy step fields' );
	$assert( array( 'wiki_upsert', 'defer_item', 'reject_source' ) === ( $workflow['steps'][1]['enabled_tools'] ?? array() ), 'source refresh AI step exposes upsert and explicit disposition tools' );
	$assert( false !== strpos( (string) ( $workflow['steps'][1]['system_prompt'] ?? '' ), 'Use the wiki_upsert tool once' ), 'source refresh prompt routes the write through one wiki_upsert call' );
	$assert( false !== strpos( (string) ( $workflow['steps'][1]['system_prompt'] ?? '' ), 'WIKI GENERATION DISPOSITION CONTRACT' ), 'source refresh prompt requires an explicit disposition' );
	$assert( 3 === count( (array) ( $workflow['steps'][1]['completion_assertions']['complete_when_any'] ?? array() ) ), 'source refresh completion assertions accept three explicit dispositions' );
	$assert( '1843' === ( $workflow['steps'][2]['handler_configs']['wiki_upsert']['fixed_slug'] ?? '' ), 'task workflow pins upsert to existing post ID' );
	$assert( 'https://github.com/woocommerce/woocommerce/issues/64517' === ( $workflow['steps'][2]['handler_configs']['wiki_upsert']['fixed_source_url'] ?? '' ), 'task workflow pins upsert to selected source URL' );
	$assert( false !== strpos( $bootstrap, 'inc/wiki/register-system-tasks.php' ), 'bootstrap loads wiki system task registry' );
	$assert( false !== strpos( $system_tasks, "\$tasks['wiki_source_refresh']" ), 'system task registry registers source refresh task' );
	$assert( false !== strpos( $system_tasks, 'class-intelligence-wiki-source-refresh-task.php' ), 'system task registry loads source refresh task file' );
	$assert( empty( $unresolved ), 'core emits no source refresh config without a resolver' );
	$assert( false === strpos( $task_file, "'server'       => 'example'" ) && false === strpos( $task_file, "'server'     => 'example'" ), 'core source refresh task has no hardcoded organization server config' );
	$assert( 'test-server' === ( $issue['server'] ?? '' ), 'source refresh config comes from resolver filter' );
	$assert( 'read' === ( $issue['tool'] ?? '' ), 'resolver supplies fetch tool' );
	$assert( true === ( $issue['read_ref'] ?? false ), 'exact source refreshes use Intelligence_Read resolver' );
	$assert( 'read' === ( $generic['tool'] ?? '' ), 'non-GitHub URLs use generic read_ref fetch config' );
	$assert( true === ( $generic['read_ref'] ?? false ), 'generic source refreshes use Intelligence_Read resolver' );
	$assert( empty( $invalid ), 'non-HTTP source refs are rejected' );
	$assert( false !== strpos( $cli, 'schedule_source_refresh_tasks( $root' ), 'refresh-sources schedules durable task jobs' );
	$assert( false !== strpos( $cli, 'TaskScheduler::scheduleBatch' ), 'refresh-sources uses TaskScheduler batch scheduling' );
	$assert( false !== strpos( $cli, "'agent_slug' => $" . "agent_slug" ), 'refresh-sources schedules tasks with the brain agent context' );
	$assert( false !== strpos( $cli, 'Source refresh uses durable wiki_source_refresh task jobs' ), 'CLI reports durable task target' );
	$assert( false !== strpos( $cli, "default: all" ), 'refresh-sources defaults to all HTTP sources' );
	$assert( false !== strpos( $handler, "'handler_config' => \$handler_config" ), 'wiki upsert tool receives step handler config' );
	$assert( false !== strpos( $handler, "handler_config['fixed_slug']" ), 'wiki upsert handler honors fixed_slug config' );
	$assert( false !== strpos( $handler, "handler_config['fixed_source_url']" ), 'wiki upsert handler honors fixed_source_url config' );
	$assert( false !== strpos( $handler, "handler_config['fixed_original_date_gmt']" ), 'wiki upsert handler preserves fixed original source date' );
	$assert( false !== strpos( $handler, 'fetch_metadata_from_job' ), 'wiki upsert handler recovers fetch metadata for AI tool calls' );
	$assert( false !== strpos( $ability, '! empty( $dm_input[\'post_id\'] )' ), 'wiki upsert keeps explicit post ID authoritative' );
	$assert( false !== strpos( $mcp, "config['read_ref_url']" ), 'MCP read_ref can fetch a canonical URL separately from source attribution' );
	$assert( false !== strpos( $mcp, 'datamachine_fail_job' ), 'MCP fetch failures mark the job failed before returning no packets' );
	$assert( false !== strpos( $mcp_contract, 'mcp_provider_access_forbidden' ), 'MCP access failures use a stable failure reason' );

	if ( $failures > 0 ) {
		exit( 1 );
	}

	echo "Wiki source refresh task smoke passed.\n";
}
