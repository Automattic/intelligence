<?php
/**
 * Smoke test wiki brain refill system task registration.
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
		function sanitize_title( $title ) {
			return strtolower( preg_replace( '/[^a-z0-9]+/', '-', trim( (string) $title ) ) );
		}
	}

	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-brain-refill-task.php';

	$failures = 0;
	$assert   = static function ( bool $condition, string $message ) use ( &$failures ): void {
		if ( $condition ) {
			echo "  [PASS] {$message}\n";
			return;
		}
		++$failures;
		echo "  [FAIL] {$message}\n";
	};

	echo "Wiki brain refill task smoke\n";

	$task      = new Intelligence_Wiki_Brain_Refill_Task();
	$meta      = Intelligence_Wiki_Brain_Refill_Task::getTaskMeta();
	$bootstrap = (string) file_get_contents( INTELLIGENCE_PLUGIN_DIR . 'intelligence.php' );
	$system_tasks = (string) file_get_contents( INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/register-system-tasks.php' );
	$source_filter = new ReflectionMethod( Intelligence_Wiki_Brain_Refill_Task::class, 'source_filter' );
	$queued_backfill_depth = new ReflectionMethod( Intelligence_Wiki_Brain_Refill_Task::class, 'queued_backfill_depth' );
	$target_match_score = new ReflectionMethod( Intelligence_Wiki_Brain_Refill_Task::class, 'target_match_score' );

	$assert( 'wiki_brain_refill' === $task->getTaskType(), 'task type is wiki_brain_refill' );
	$assert( false === $task->requiresAgentContext(), 'global refill task can be scheduled without a single agent context' );
	$assert( 'Wiki Brain Refill' === ( $meta['label'] ?? '' ), 'task exposes refill label' );
	$assert( true === ( $meta['supports_run'] ?? false ), 'task supports on-demand run' );
	$assert( false !== strpos( $bootstrap, 'inc/wiki/register-system-tasks.php' ), 'bootstrap loads wiki system task module' );
	$assert( false === strpos( $bootstrap, "\$schedules['wiki_brain_refill']" ), 'bootstrap does not define refill schedule policy' );
	$assert( false !== strpos( $system_tasks, "\$tasks['wiki_brain_refill']" ), 'system task module registers refill task' );
	$assert( false !== strpos( $system_tasks, 'class-intelligence-wiki-brain-refill-task.php' ), 'system task module loads refill task file' );
	$assert( false !== strpos( $system_tasks, "\$schedules['wiki_brain_refill']" ), 'system task module registers global refill schedule' );
	$assert( false !== strpos( $system_tasks, "'interval'           => 'every_5_minutes'" ), 'global refill schedule runs every five minutes' );
	$assert( false !== strpos( $system_tasks, "'root'            => 'all'" ), 'global refill schedule targets all brains' );
	$assert( false !== strpos( $system_tasks, "'limit'           => 100" ), 'global refill schedule enqueues production-sized batches' );
	$assert( false !== strpos( $system_tasks, "'min_queue_depth' => 100" ), 'global refill schedule keeps historical queues saturated' );
	$assert( '' === $source_filter->invoke( null, array( 'source' => 'admin_run_now' ) ), 'task ignores Data Machine run source metadata' );
	$assert( 'docs' === $source_filter->invoke( null, array( 'source_filter' => 'docs', 'source' => 'admin_run_now' ) ), 'task honors explicit source_filter param' );
	$assert( 'github' === $source_filter->invoke( null, array( 'source' => 'github' ) ), 'task preserves CLI source filter param' );
	$assert(
		1 === $queued_backfill_depth->invoke(
			null,
			array(
				array(
					'patch' => array(
						'brain_root'      => 'acme',
						'brain_query_set' => 'evergreen',
					),
				),
				array(
					'patch' => array(
						'brain_root'            => 'acme',
						'brain_query_set'       => 'historical',
						'brain_backfill_window' => '2026-04-01..2026-05-01',
					),
				),
				array(
					'patch' => array(
						'brain_root'            => 'woocommerce',
						'brain_query_set'       => 'historical',
						'brain_backfill_window' => '2026-04-01..2026-05-01',
					),
				),
			),
			'acme'
		),
		'task counts only queued backfill patches for the target root'
	);
	$assert(
		$target_match_score->invoke(
			null,
			array(
				'flow_name'     => 'Example wiki: decisions queue',
				'portable_slug' => 'example-decisions-queue',
			),
			array(
				'handler_configs' => array(
					'source_handler' => array(
						'provider' => 'archive-search',
						'tool'     => 'search-records',
					),
				),
			),
			array(
				'query_set'   => 'decisions-archive',
				'topic'       => 'decisions',
				'source'      => 'archive-search',
				'lane'        => 'repo-history',
				'queue_patch' => array(
					'provider' => 'archive-search',
				),
			)
		) > $target_match_score->invoke(
			null,
			array(
				'flow_name'     => 'Example wiki: packages queue',
				'portable_slug' => 'example-packages-queue',
			),
			array(
				'handler_configs' => array(
					'source_handler' => array(
						'provider' => 'archive-search',
						'tool'     => 'search-records',
					),
				),
			),
			array(
				'query_set'   => 'decisions-archive',
				'topic'       => 'decisions',
				'source'      => 'archive-search',
				'lane'        => 'repo-history',
				'queue_patch' => array(
					'provider' => 'archive-search',
				),
			)
		),
		'target scoring prefers the matching source-lane flow over same-source sibling flows'
	);

	if ( $failures > 0 ) {
		exit( 1 );
	}

	echo "Wiki brain refill task smoke passed.\n";
}
