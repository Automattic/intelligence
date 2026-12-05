<?php
/**
 * Smoke test wiki timeline materialization system task registration.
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
	if ( ! function_exists( 'sanitize_title' ) ) {
		function sanitize_title( $title ) { return strtolower( trim( preg_replace( '/[^a-z0-9]+/i', '-', (string) $title ) ?? '', '-' ) ); }
	}

	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-timeline-materialize-task.php';

	$failures = 0;
	$assert   = static function ( bool $condition, string $message ) use ( &$failures ): void {
		if ( $condition ) {
			echo "  [PASS] {$message}\n";
			return;
		}
		++$failures;
		echo "  [FAIL] {$message}\n";
	};

	echo "Wiki timeline materialization task smoke\n";

	$task      = new Intelligence_Wiki_Timeline_Materialize_Task();
	$meta      = Intelligence_Wiki_Timeline_Materialize_Task::getTaskMeta();
	$bootstrap = (string) file_get_contents( INTELLIGENCE_PLUGIN_DIR . 'intelligence.php' );
	$system_tasks = (string) file_get_contents( INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/register-system-tasks.php' );

	$assert( 'wiki_timeline_materialize' === $task->getTaskType(), 'task type is wiki_timeline_materialize' );
	$assert( false === $task->requiresAgentContext(), 'global timeline materialization task can be scheduled without a single agent context' );
	$assert( 'Wiki Timeline Materialize' === ( $meta['label'] ?? '' ), 'task exposes timeline label' );
	$assert( false !== strpos( $bootstrap, 'inc/wiki/register-system-tasks.php' ), 'bootstrap loads wiki system task module' );
	$assert( false === strpos( $bootstrap, "\$schedules['wiki_timeline_materialize']" ), 'bootstrap does not define timeline schedule policy' );
	$assert( false !== strpos( $system_tasks, "\$tasks['wiki_timeline_materialize']" ), 'system task module registers timeline materialize task' );
	$assert( false !== strpos( $system_tasks, 'class-intelligence-wiki-timeline-materialize-task.php' ), 'system task module loads timeline materialize task file' );
	$assert( false !== strpos( $system_tasks, "\$schedules['wiki_timeline_materialize']" ), 'system task module schedules generic timeline materialization' );
	$assert( false !== strpos( $system_tasks, "'root'  => 'all'" ), 'recurring timeline materialization targets all configured brain roots' );
	$assert( false !== strpos( $system_tasks, "'reset' => true" ), 'recurring timeline materialization rebuilds stale root events' );
	$assert( str_contains( (string) ( $meta['description'] ?? '' ), 'root=all' ), 'timeline task documents all-root mode' );

	if ( $failures > 0 ) {
		exit( 1 );
	}

	echo "Wiki timeline materialization task smoke passed.\n";
}
