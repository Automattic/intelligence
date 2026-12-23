<?php
/**
 * Wiki SystemTask registration and scheduling.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register wiki SystemTasks with Data Machine.
 *
 * @since 1.0.0
 */
add_filter(
	'datamachine_tasks',
	static function ( array $tasks ): array {
		if ( ! class_exists( '\DataMachine\Engine\AI\System\Tasks\SystemTask' ) ) {
			return $tasks;
		}

		if ( ! class_exists( 'Intelligence_Wiki_Ability_Base' ) ) {
			require_once INTELLIGENCE_PLUGIN_DIR . 'inc/abilities/wiki/class-wiki-ability-base.php';
		}
		if ( ! class_exists( 'Intelligence_Wiki_Helpers' ) ) {
			require_once INTELLIGENCE_PLUGIN_DIR . 'inc/abilities/wiki/class-wiki-helpers.php';
		}
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-health-analyzer.php';
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-maintain-task.php';
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-schema.php';
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-canonicalizer.php';
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-store.php';
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-extractor.php';
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-write-policy.php';
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-extract-task.php';
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-maintenance-task.php';
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-source-refresh-task.php';
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-brain-refill-task.php';
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-generated-page-decision-task.php';
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-timeline-store.php';
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-timeline-materialize-task.php';
		$tasks['wiki_maintain']                = \Intelligence_Wiki_Maintain_Task::class;
		$tasks['wiki_graph_extract']           = \Intelligence_Wiki_Graph_Extract_Task::class;
		$tasks['wiki_graph_maintain']          = \Intelligence_Wiki_Graph_Maintenance_Task::class;
		$tasks['wiki_source_refresh']          = \Intelligence_Wiki_Source_Refresh_Task::class;
		$tasks['wiki_brain_refill']            = \Intelligence_Wiki_Brain_Refill_Task::class;
		$tasks['wiki_generated_page_decision'] = \Intelligence_Wiki_Generated_Page_Decision_Task::class;
		$tasks['wiki_timeline_materialize']    = \Intelligence_Wiki_Timeline_Materialize_Task::class;
		return $tasks;
	}
);

/**
 * Register recurring wiki SystemTask schedules with Data Machine.
 *
 * @since 1.0.0
 */
add_filter(
	'datamachine_recurring_schedules',
	static function ( array $schedules ): array {
		$schedules['wiki_brain_refill'] = array(
			'task_type'          => 'wiki_brain_refill',
			'interval'           => 'every_5_minutes',
			'enabled_setting'    => 'wiki_brain_refill_enabled',
			'default_enabled'    => true,
			'label'              => 'Global wiki brain refill tick',
			'task_params'        => array(
				'root'            => 'all',
				'limit'           => 100,
				'min_queue_depth' => 100,
			),
			'first_run_callback' => 'strtotime',
			'first_run_arg'      => '+1 minute',
		);

		$schedules['wiki_graph_maintain'] = array(
			'task_type'          => 'wiki_graph_maintain',
			'interval'           => 'every_5_minutes',
			'enabled_setting'    => 'wiki_graph_maintain_enabled',
			'default_enabled'    => true,
			'label'              => 'Global wiki graph maintenance tick',
			'task_params'        => array(
				'limit'           => 500,
				'apply'           => true,
				'ai_review'       => true,
				'ai_review_limit' => 150,
				'ai_review_apply' => true,
			),
			'first_run_callback' => 'strtotime',
			'first_run_arg'      => '+2 minutes',
		);

		$schedules['wiki_generated_page_decision'] = array(
			'task_type'          => 'wiki_generated_page_decision',
			'interval'           => 'every_5_minutes',
			'enabled_setting'    => 'wiki_generated_page_decision_enabled',
			'default_enabled'    => true,
			'label'              => 'Generated wiki page decision tick',
			'task_params'        => array(
				'limit' => 200,
				'apply' => true,
			),
			'first_run_callback' => 'strtotime',
			'first_run_arg'      => '+3 minutes',
		);

		$schedules['wiki_timeline_materialize'] = array(
			'task_type'          => 'wiki_timeline_materialize',
			'interval'           => 'daily',
			'enabled_setting'    => 'wiki_timeline_materialize_enabled',
			'default_enabled'    => true,
			'label'              => 'Wiki timeline materialization tick',
			'task_params'        => array(
				'root'  => 'all',
				'limit' => 100,
				'reset' => true,
			),
			'first_run_callback' => 'strtotime',
			'first_run_arg'      => '+20 minutes',
		);

		return $schedules;
	}
);

/**
 * Register the pending action handlers for changes staged by wiki SystemTasks.
 *
 * @since 1.0.0
 */
add_filter(
	'wp_agent_pending_action_handlers',
	static function ( array $handlers ): array {
		if ( ! class_exists( '\DataMachine\Engine\AI\System\Tasks\SystemTask' ) ) {
			return $handlers;
		}
		if ( ! class_exists( 'Intelligence_Wiki_Helpers' ) ) {
			require_once INTELLIGENCE_PLUGIN_DIR . 'inc/abilities/wiki/class-wiki-helpers.php';
		}
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-health-analyzer.php';
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-maintain-task.php';

		$handlers = \Intelligence_Wiki_Maintain_Task::register_pending_action_handler( $handlers );
		return \Intelligence_Wiki_Graph_Write_Policy::register_pending_action_handler( $handlers );
	}
);
