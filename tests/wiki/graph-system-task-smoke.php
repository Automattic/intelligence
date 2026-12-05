<?php
/**
 * Smoke test wiki graph system task registration.
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Engine\AI\System\Tasks {
	abstract class SystemTask {
		abstract public function executeTask( int $jobId, array $params ): void;
		abstract public function getTaskType(): string;
		public static function getTaskMeta(): array { return array(); }
		public function requiresAgentContext(): bool { return true; }
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
	}
	if ( ! defined( 'INTELLIGENCE_PLUGIN_DIR' ) ) {
		define( 'INTELLIGENCE_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );
	}

	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-store.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-write-policy.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-extract-task.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-maintenance-task.php';

	$failures = 0;
	$assert = static function ( bool $condition, string $message ) use ( &$failures ): void {
		if ( $condition ) {
			echo "  [PASS] {$message}\n";
			return;
		}
		++$failures;
		echo "  [FAIL] {$message}\n";
	};

	echo "Wiki graph system task smoke\n";

	$task = new Intelligence_Wiki_Graph_Extract_Task();
	$meta = Intelligence_Wiki_Graph_Extract_Task::getTaskMeta();
	$maintenance_task = new Intelligence_Wiki_Graph_Maintenance_Task();
	$maintenance_meta = Intelligence_Wiki_Graph_Maintenance_Task::getTaskMeta();
	$bootstrap = (string) file_get_contents( INTELLIGENCE_PLUGIN_DIR . 'intelligence.php' );
	$system_tasks = (string) file_get_contents( INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/register-system-tasks.php' );

	$assert( 'wiki_graph_extract' === $task->getTaskType(), 'task type is wiki_graph_extract' );
	$assert( 'Wiki Graph Extract' === ( $meta['label'] ?? '' ), 'task exposes graph label' );
	$assert( false !== strpos( $bootstrap, 'inc/wiki/register-system-tasks.php' ), 'bootstrap loads wiki system task module' );
	$assert( false === strpos( $bootstrap, "\$schedules['wiki_graph_maintain']" ), 'bootstrap does not define graph maintenance schedule policy' );
	$assert( false !== strpos( $system_tasks, "\$tasks['wiki_graph_extract']" ), 'system task module registers graph extract task' );
	$assert( false !== strpos( $system_tasks, 'class-intelligence-wiki-graph-extract-task.php' ), 'system task module loads graph extract task file' );
	$assert( 'wiki_graph_maintain' === $maintenance_task->getTaskType(), 'maintenance task type is wiki_graph_maintain' );
	$assert( false === $maintenance_task->requiresAgentContext(), 'global graph maintenance task can be scheduled without a single agent context' );
	$assert( 'Wiki Graph Maintain' === ( $maintenance_meta['label'] ?? '' ), 'maintenance task exposes graph label' );
	$assert( false !== strpos( $system_tasks, "\$tasks['wiki_graph_maintain']" ), 'system task module registers graph maintenance task' );
	$assert( false !== strpos( $system_tasks, 'class-intelligence-wiki-graph-maintenance-task.php' ), 'system task module loads graph maintenance task file' );
	$assert( false !== strpos( $system_tasks, "\$schedules['wiki_graph_maintain']" ), 'system task module schedules graph maintenance task' );
	$assert( false !== strpos( $system_tasks, "\$schedules['wiki_generated_page_decision']" ), 'system task module schedules generated page decision maintenance task' );
	$assert( false !== strpos( $system_tasks, "'limit'           => 500" ), 'graph maintenance schedule inspects larger backlog batches' );
	$assert( false !== strpos( $system_tasks, "'ai_review_limit' => 150" ), 'graph maintenance schedule reviews larger AI batches' );
	$assert( false !== strpos( $system_tasks, "'interval'           => 'every_5_minutes'" ), 'wiki approval automation uses five-minute recurring cadence' );
	$assert( false !== strpos( $system_tasks, "'ai_review_limit' => 150" ), 'graph maintenance schedule uses max AI review batch size' );
	$assert( false !== strpos( $system_tasks, "'ai_review'       => true" ), 'graph maintenance schedule enables AI review step' );
	$assert( false === strpos( $system_tasks, "wiki_graph_adjudicate" ), 'system task module does not register a separate graph adjudication task' );
	$workflow = $maintenance_task->getWorkflow( array( 'ai_review' => true, 'ai_review_limit' => 150 ) );
	$deterministic_workflow = $maintenance_task->getWorkflow( array( 'ai_review' => false ) );
	$assert( 3 === count( $workflow['steps'] ?? array() ), 'graph maintenance AI review workflow has three steps' );
	$assert( 'system_task' === ( $workflow['steps'][0]['step_type'] ?? '' ), 'graph maintenance workflow starts with deterministic system task' );
	$assert( 'ai' === ( $workflow['steps'][1]['step_type'] ?? '' ), 'graph maintenance workflow includes AI review step' );
	$assert( 'system_task' === ( $workflow['steps'][2]['step_type'] ?? '' ), 'graph maintenance workflow ends with system task finalizer' );
	$assert( array() === array_filter( $workflow['steps'], static fn( array $step ): bool => array_key_exists( 'type', $step ) ), 'graph maintenance workflow emits no legacy type keys' );
	$assert( 'system_task' === ( $deterministic_workflow['steps'][0]['step_type'] ?? '' ), 'deterministic graph maintenance workflow uses the canonical step key' );
	$assert( 150 === (int) ( $workflow['steps'][2]['flow_step_settings']['params']['review_limit'] ?? 0 ), 'graph maintenance finalizer applies max AI review batch size' );

	if ( $failures > 0 ) {
		exit( 1 );
	}

	echo "Wiki graph system task smoke passed.\n";
}
