<?php
/**
 * Intelligence — WP-CLI Wiki Brain Command
 *
 * @package Intelligence\Cli
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-intelligence-wiki-brain-cli-renderer.php';

/**
 * Inspect configured wiki brains and source coverage.
 */
class Intelligence_Wiki_Brain_Command {

	/**
	 * List brains or inspect one root.
	 *
	 * ## OPTIONS
	 *
	 * [<root>]
	 * : Optional root slug, or `agents`/`workflow`/`coverage`/`refill`/`validate` for brain-agent ownership, workflow, coverage planning, scheduled refill, and source-window validation commands. Omit to list configured brains.
	 *
	 * [<action>]
	 * : Optional action for root-specific or command-group commands. Supports `validate`, `plan`, `enqueue`, `refill`, `refresh-sources`, and `install`.
	 *
	 * [<args>...]
	 * : Extra positional arguments for nested command groups, such as `workflow status <root>` or `workflow run <root> <mode>`.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * [--dry-run]
	 * : Preview nested workflow or queue operations without dispatching them.
	 *
	 * [--root=<root>]
	 * : Brain root for nested `coverage plan` commands.
	 *
	 * [--all]
	 * : Include all configured brain roots for `refill` and `validate` commands.
	 *
	 * [--limit=<count>]
	 * : Maximum eligible query sets for nested coverage/refill commands. For `refill --all`, this is the global cap.
	 *
	 * [--per-root=<count>]
	 * : Per-brain cap for `refill --all`.
	 *
	 * [--topic=<topic>]
	 * : Restrict nested enqueue/refill/coverage planning to one brain topic.
	 *
	 * [--source=<source>]
	 * : Restrict nested enqueue/refill/coverage planning to one source lane/provider.
	 *
	 * [--source-url=<url>]
	 * : Restrict nested `refresh-sources` to one exact stored source URL.
	 *
	 * [--lane=<lane>]
	 * : Restrict nested refill/coverage planning to one query-set lane label.
	 *
	 * [--flow=<flow-id-or-name>]
	 * : Target Data Machine flow for nested enqueue/refill commands.
	 *
	 * [--step=<flow-step-id>]
	 * : Target Data Machine fetch step for nested enqueue/refill commands.
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence wiki brain
	 *     wp intelligence wiki brain woocommerce
	 *     wp intelligence wiki brain woocommerce plan --format=json
	 *     wp intelligence wiki brain workflow run acme maintain --dry-run --format=json
	 *     wp intelligence wiki brain woocommerce --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function __invoke( $args, $assoc_args ) {
		if ( ! class_exists( 'Intelligence_Wiki_Brains' ) ) {
			require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-brains.php';
		}

		$format = $assoc_args['format'] ?? 'text';
		$root   = isset( $args[0] ) ? (string) $args[0] : '';
		$action = isset( $args[1] ) ? (string) $args[1] : '';

		if ( '' === $root ) {
			$this->list_brains( $format );
			return;
		}

		if ( 'agents' === $root ) {
			$this->brain_agents( $action, $assoc_args );
			return;
		}

		if ( 'workflow' === $root ) {
			$this->brain_workflow_contract( $action, array_slice( $args, 2 ), $assoc_args );
			return;
		}

		if ( 'coverage' === $root ) {
			$this->brain_coverage( $action, $assoc_args );
			return;
		}

		if ( 'refill' === $root ) {
			$this->recurring_refill( $assoc_args );
			return;
		}

		if ( 'validate' === $root ) {
			$this->validate_source_windows( $action, $assoc_args );
			return;
		}

		if ( 'plan' === $action ) {
			$this->output_coverage_plan( $root, $assoc_args );
			return;
		}

		if ( 'validate' === $action ) {
			$this->validate_source_windows( $root, $assoc_args );
			return;
		}

		if ( 'enqueue' === $action ) {
			$this->enqueue_query_set( $root, isset( $args[2] ) ? (string) $args[2] : '', $assoc_args );
			return;
		}

		if ( 'refill' === $action ) {
			$this->refill_query_sets( $root, $assoc_args );
			return;
		}

		if ( 'refresh-sources' === $action ) {
			$this->refresh_source_pages( $root, $assoc_args );
			return;
		}

		if ( 'install' === $action ) {
			$this->install_brain_agent( $root, $assoc_args );
			return;
		}

		$this->show_brain( $root, $format );
	}

	/**
	 * Enqueue one brain query set's queue patch into a Data Machine fetch queue.
	 *
	 * ## OPTIONS
	 *
	 * <root>
	 * : Brain root slug.
	 *
	 * enqueue
	 * : Enqueue action.
	 *
	 * [<query-set>]
	 * : Query set slug. Omit when selecting by --topic/--source.
	 *
	 * [--topic=<topic>]
	 * : Select one query set by topic.
	 *
	 * [--source=<source>]
	 * : Select one query set by source.
	 *
	 * [--flow=<flow-id-or-name>]
	 * : Target Data Machine flow. Omit for dry-run preview.
	 *
	 * [--step=<flow-step-id>]
	 * : Target fetch step. Required when the target flow has multiple fetch steps.
	 *
	 * [--dry-run]
	 * : Preview selected patches without writing to the Data Machine queue.
	 *
	 * [--format=<format>]
	 * : Output format. Supports text or json.
	 *
	 * [--summary-only]
	 * : Return only counts, source-lane summaries, and window bounds.
	 *
	 * [--selected-limit=<count>]
	 * : Maximum selected items to include in output without changing plan counts.
	 *
	 * [--skipped-limit=<count>]
	 * : Maximum skipped items to include in output without changing plan counts.
	 *
	 * [--include-candidates]
	 * : Include expanded candidate items in output. Omit for compact JSON.
	 *
	 * [--include-queue-patch]
	 * : Include queue patch payloads in returned items. Defaults to true for existing detailed plan output.
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence wiki brain woocommerce enqueue launches-docs --flow=2
	 *     wp intelligence wiki brain woocommerce enqueue --topic=launches --source=docs --flow=2 --format=json
	 *
	 * @param string $root       Brain root slug.
	 * @param string $query_set  Optional query set slug.
	 * @param array  $assoc_args Named arguments.
	 */
	private function enqueue_query_set( string $root, string $query_set, array $assoc_args ): void {
		$format    = (string) ( $assoc_args['format'] ?? 'text' );
		$selection = $this->select_query_sets( $root, $query_set, $assoc_args, false );
		if ( empty( $selection['success'] ) ) {
			Intelligence_Wiki_Brain_Cli_Renderer::output_error( $selection, $format );
			return;
		}

		$result = $this->enqueue_selected_patches( $selection['root'], $selection['selected'], $assoc_args );
		Intelligence_Wiki_Brain_Cli_Renderer::output_enqueue_result( $result, $format );
	}

	/**
	 * Refill a Data Machine fetch queue with enabled brain query-set patches.
	 *
	 * ## OPTIONS
	 *
	 * <root>
	 * : Brain root slug.
	 *
	 * refill
	 * : Refill action.
	 *
	 * [--flow=<flow-id-or-name>]
	 * : Target Data Machine flow. Omit for dry-run preview.
	 *
	 * [--step=<flow-step-id>]
	 * : Target fetch step. Required when the target flow has multiple fetch steps.
	 *
	 * [--limit=<count>]
	 * : Maximum number of enabled query-set patches to enqueue.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--topic=<topic>]
	 * : Restrict refill planning to one brain topic.
	 *
	 * [--source=<source>]
	 * : Restrict refill planning to one source lane/provider.
	 *
	 * [--lane=<lane>]
	 * : Restrict refill planning to one query-set lane label.
	 *
	 * [--dry-run]
	 * : Preview selected patches without writing to the Data Machine queue.
	 *
	 * [--format=<format>]
	 * : Output format. Supports text or json.
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence wiki brain woocommerce refill --flow=2 --limit=5 --format=json
	 *
	 * @param string $root       Brain root slug.
	 * @param array  $assoc_args Named arguments.
	 */
	private function refill_query_sets( string $root, array $assoc_args ): void {
		$format    = (string) ( $assoc_args['format'] ?? 'text' );
		$selection = $this->select_query_sets( $root, '', $assoc_args, true );
		if ( empty( $selection['success'] ) ) {
			Intelligence_Wiki_Brain_Cli_Renderer::output_error( $selection, $format );
			return;
		}

		$result = $this->enqueue_selected_patches( $selection['root'], $selection['selected'], $assoc_args );
		if ( isset( $selection['plan'] ) ) {
			$result['plan'] = $selection['plan'];
		}
		Intelligence_Wiki_Brain_Cli_Renderer::output_enqueue_result( $result, $format );
	}

	/**
	 * Refill one or more brain queues with global and per-root caps.
	 *
	 * ## OPTIONS
	 *
	 * refill
	 * : Scheduled-friendly refill command group.
	 *
	 * [--all]
	 * : Consider every configured wiki brain.
	 *
	 * [--root=<root>]
	 * : Consider one wiki brain root. Useful for testing the scheduled command path.
	 *
	 * [--limit=<count>]
	 * : Global cap for selected/enqueued query-set windows.
	 * ---
	 * default: 25
	 * ---
	 *
	 * [--per-root=<count>]
	 * : Per-brain cap for selected/enqueued query-set windows.
	 * ---
	 * default: 10
	 * ---
	 *
	 * [--min-queue-depth=<count>]
	 * : Refill only when a brain's target backfill queue depth is at or below this value.
	 *
	 * [--dry-run]
	 * : Preview selected patches without writing to the Data Machine queue.
	 *
	 * [--format=<format>]
	 * : Output format. Supports text or json.
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence wiki brain refill --all --limit=25 --per-root=5 --dry-run --format=json
	 *
	 * @param array $assoc_args Named arguments.
	 */
	private function recurring_refill( array $assoc_args ): void {
		$format = (string) ( $assoc_args['format'] ?? 'text' );
		if ( ! class_exists( 'Intelligence_Wiki_Brain_Refill_Task' ) ) {
			require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-brain-refill-task.php';
		}

		$roots = $this->recurring_refill_roots( $assoc_args );
		if ( empty( $roots ) ) {
			Intelligence_Wiki_Brain_Cli_Renderer::output_error(
				array(
					'success' => false,
					'error'   => 'missing_refill_scope',
					'message' => 'Provide --all or --root=<root> for recurring refill.',
				),
				$format
			);
			return;
		}

		$global_limit = max( 1, min( 1000, (int) ( $assoc_args['limit'] ?? 25 ) ) );
		$per_root     = max( 1, min( 200, (int) ( $assoc_args['per-root'] ?? min( 10, $global_limit ) ) ) );
		$dry_run      = ! empty( $assoc_args['dry-run'] );
		$params       = array_merge(
			$assoc_args,
			array(
				'dry_run' => $dry_run,
			)
		);

		$remaining = $global_limit;
		$results   = array(
			'success'            => true,
			'dry_run'            => $dry_run,
			'root_count'         => count( $roots ),
			'global_limit'       => $global_limit,
			'per_root_limit'     => $per_root,
			'selected_count'     => 0,
			'queued_patch_count' => 0,
			'skipped_roots'      => 0,
			'errors'             => array(),
			'roots'              => array(),
		);

		foreach ( $roots as $root ) {
			if ( $remaining <= 0 ) {
				++$results['skipped_roots'];
				$results['roots'][] = array(
					'success' => true,
					'root'    => $root,
					'skipped' => true,
					'reason'  => 'global_limit_reached',
				);
				continue;
			}

			$root_params          = $params;
			$root_params['limit'] = min( $per_root, $remaining );
			$result               = Intelligence_Wiki_Brain_Refill_Task::refill_root( $root, $root_params, $dry_run, $this->assoc_int_or_null( $assoc_args, 'min-queue-depth', 'min_queue_depth' ) );
			$selected             = (int) ( $result['selected_count'] ?? 0 );
			$queued               = (int) ( $result['queued_patch_count'] ?? 0 );
			$consumed             = $dry_run ? $selected : $queued;

			$remaining                     -= max( 0, $consumed );
			$results['selected_count']     += $selected;
			$results['queued_patch_count'] += $queued;
			if ( ! empty( $result['skipped'] ) ) {
				++$results['skipped_roots'];
			}
			if ( empty( $result['success'] ) ) {
				$results['success']  = false;
				$results['errors'][] = array(
					'root'  => $root,
					'error' => (string) ( $result['error'] ?? $result['message'] ?? 'refill_failed' ),
				);
			}

			$results['roots'][] = $result;
		}

		$results['remaining_global_capacity'] = max( 0, $remaining );
		$this->output_recurring_refill_result( $results, $format );
	}

	/**
	 * Validate generated source-window queue patches and handler params.
	 *
	 * ## OPTIONS
	 *
	 * validate
	 * : Source-window validation command group.
	 *
	 * [<root>]
	 * : Brain root slug. Defaults to every configured brain.
	 *
	 * [--all]
	 * : Validate every configured brain.
	 *
	 * [--format=<format>]
	 * : Output format. Supports text or json.
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence wiki brain validate acme --format=json
	 *     wp intelligence wiki brain acme validate --format=json
	 *     wp intelligence wiki brain validate --all --format=json
	 *
	 * @param string $root       Optional brain root slug.
	 * @param array  $assoc_args Named arguments.
	 */
	private function validate_source_windows( string $root, array $assoc_args ): void {
		$format = (string) ( $assoc_args['format'] ?? 'text' );
		$all    = \WP_CLI\Utils\get_flag_value( $assoc_args, 'all', false );
		$root   = $all ? 'all' : ( '' !== $root ? $root : (string) ( $assoc_args['root'] ?? 'all' ) );

		$report = Intelligence_Wiki_Brains::validate_source_windows( $root );
		Intelligence_Wiki_Brain_Cli_Renderer::output_source_window_validation( $report, $format );
	}

	/**
	 * Queue refreshes for existing wiki pages from their stored source URLs.
	 *
	 * ## OPTIONS
	 *
	 * <root>
	 * : Brain root slug.
	 *
	 * refresh-sources
	 * : Refresh existing source-backed pages.
	 *
	 * [--source=<source>]
	 * : Restrict to a source provider. Use `all` for any stored HTTP(S) source URL or `github` for GitHub issue/PR URLs.
	 * ---
	 * default: all
	 * ---
	 *
	 * [--source-url=<url>]
	 * : Refresh one exact stored source URL.
	 *
	 * [--limit=<count>]
	 * : Maximum pages to queue. 0 means all matches.
	 * ---
	 * default: 0
	 * ---
	 *
	 * [--flow=<flow-id-or-name>]
	 * : Target Data Machine flow. Omit for dry-run preview.
	 *
	 * [--step=<flow-step-id>]
	 * : Target fetch step. Required when the target flow has multiple fetch steps.
	 *
	 * [--dry-run]
	 * : Preview selected source refreshes without writing to the Data Machine queue.
	 *
	 * [--format=<format>]
	 * : Output format. Supports text or json.
	 *
	 * @param string $root       Brain root slug.
	 * @param array  $assoc_args Named arguments.
	 */
	private function refresh_source_pages( string $root, array $assoc_args ): void {
		$format = (string) ( $assoc_args['format'] ?? 'text' );
		$source = sanitize_title( (string) ( $assoc_args['source'] ?? 'all' ) );

		$selected = $this->select_source_refreshes( $root, $source, $assoc_args );
		if ( empty( $selected['success'] ) ) {
			Intelligence_Wiki_Brain_Cli_Renderer::output_error( $selected, $format );
			return;
		}

		$result                  = $this->schedule_source_refresh_tasks( $root, (array) $selected['selected'], $assoc_args );
		$result['matched_count'] = (int) ( $selected['matched_count'] ?? count( (array) $selected['selected'] ) );
		Intelligence_Wiki_Brain_Cli_Renderer::output_enqueue_result( $result, $format );
	}

	/**
	 * Coverage command group.
	 *
	 * ## OPTIONS
	 *
	 * coverage
	 * : Coverage command group.
	 *
	 * plan
	 * : Build a bounded refill plan.
	 *
	 * --root=<root>
	 * : Brain root slug.
	 *
	 * [--limit=<count>]
	 * : Maximum eligible query sets to select.
	 *
	 * [--topic=<topic>]
	 * : Restrict planning to one brain topic.
	 *
	 * [--source=<source>]
	 * : Restrict planning to one source lane/provider.
	 *
	 * [--lane=<lane>]
	 * : Restrict planning to one query-set lane label.
	 *
	 * [--flow=<flow-id-or-name>]
	 * : Optional Data Machine flow target used to derive refill progress scope.
	 *
	 * [--step=<flow-step-id>]
	 * : Optional Data Machine fetch step target used to derive refill progress scope.
	 *
	 * [--format=<format>]
	 * : Output format. Supports text or json.
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence wiki brain coverage plan --root=acme --limit=5 --format=json
	 *
	 * @param string $action     Coverage action.
	 * @param array  $assoc_args Named arguments.
	 */
	private function brain_coverage( string $action, array $assoc_args ): void {
		$format = (string) ( $assoc_args['format'] ?? 'text' );
		if ( 'plan' !== $action ) {
			$report = array(
				'success' => false,
				'error'   => 'unknown_coverage_action',
				'message' => 'Use `wp intelligence wiki brain coverage plan --root=<root>`.',
			);
			Intelligence_Wiki_Brain_Cli_Renderer::output_error( $report, $format );
			return;
		}

		$root = isset( $assoc_args['root'] ) ? (string) $assoc_args['root'] : '';
		if ( '' === $root ) {
			$report = array(
				'success' => false,
				'error'   => 'missing_root',
				'message' => 'Provide --root=<root> for coverage planning.',
			);
			Intelligence_Wiki_Brain_Cli_Renderer::output_error( $report, $format );
			return;
		}

		$this->output_coverage_plan( $root, $assoc_args );
	}

	/**
	 * List configured brains.
	 *
	 * @param string $format Output format.
	 */
	private function list_brains( string $format ): void {
		$brains = Intelligence_Wiki_Brains::all();
		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( array( 'brains' => array_values( $brains ) ) ) );
			return;
		}

		if ( empty( $brains ) ) {
			WP_CLI::log( 'No wiki brains configured.' );
			return;
		}

		foreach ( $brains as $brain ) {
			WP_CLI::log(
				sprintf(
					'%s - root=%s agent=%s workflows=%d queries=%d',
					$brain['display_title'],
					$brain['root'],
					$brain['agent'],
					count( $brain['workflows'] ),
					count( $brain['source_coverage']['query_sets'] )
				)
			);
		}
	}

	/**
	 * Preview brain-owned Data Machine agent identities.
	 *
	 * ## OPTIONS
	 *
	 * agents
	 * : Brain-agent ownership command.
	 *
	 * [--format=<format>]
	 * : Output format. Supports text or json.
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence wiki brain agents
	 *
	 * @param string $action     Optional action.
	 * @param array  $assoc_args Named arguments.
	 */
	private function brain_agents( string $action, array $assoc_args ): void {
		$format = (string) ( $assoc_args['format'] ?? 'text' );
		$report = Intelligence_Wiki_Brains::agent_ownership_report();

		if ( '' !== $action ) {
			$report['success'] = false;
			$report['error']   = 'read_only_report';
			$report['message'] = 'Brain-agent installation is handled by Data Machine: run `wp datamachine agents install <bundle-path>` after reviewing this report.';
		}

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $report ) );
			return;
		}

		Intelligence_Wiki_Brain_Cli_Renderer::output_brain_agents_report( $report );
	}

	/**
	 * Show one brain status.
	 *
	 * @param string $root   Root slug.
	 * @param string $format Output format.
	 */
	private function show_brain( string $root, string $format ): void {
		$status = Intelligence_Wiki_Brains::status( $root );
		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $status ) );
			return;
		}

		if ( empty( $status['success'] ) ) {
			WP_CLI::error( $status['message'] );
			return;
		}

		$brain    = is_array( $status['brain'] ?? null ) ? $status['brain'] : array();
		$coverage = is_array( $status['coverage'] ?? null ) ? $status['coverage'] : array();
		WP_CLI::log( $brain['display_title'] );
		WP_CLI::log( "  Root: {$brain['root']}" );
		WP_CLI::log( "  Agent: {$brain['agent']}" );
		WP_CLI::log( '  Workflows: ' . implode( ', ', array_keys( $brain['workflows'] ) ) );
		WP_CLI::log( "  Query sets: {$coverage['query_set_count']} ({$coverage['active_queries']} active, {$coverage['disabled_queries']} disabled)" );
		WP_CLI::log( '  Sources: ' . implode( ', ', array_keys( $coverage['by_source'] ) ) );
		WP_CLI::log( '  Coverage holes: ' . count( $coverage['holes'] ) );
		WP_CLI::log( "  Queue candidates: {$coverage['queue']['candidate_count']}" );
		$scale = (array) ( $coverage['scale_readiness'] ?? array() );
		WP_CLI::log(
			'  Scale readiness: '
			. ( ! empty( $scale['ready'] ) ? 'ready' : 'needs bounds' )
			. ' (' . (int) ( $scale['warning_count'] ?? 0 ) . ' warning(s))'
		);
		if ( ! empty( $coverage['queue']['next_candidate']['query_set'] ) ) {
			WP_CLI::log( '  Next queue candidate: ' . $coverage['queue']['next_candidate']['query_set'] );
		}
	}

	/**
	 * Install the Data Machine agent bundle backing one configured wiki brain.
	 *
	 * ## OPTIONS
	 *
	 * <root>
	 * : Brain root slug.
	 *
	 * install
	 * : Install the brain's bundled Data Machine agent package.
	 *
	 * [--owner=<user>]
	 * : Owner WordPress user ID, login, or email. Defaults to the current user, then the first administrator.
	 *
	 * [--dry-run]
	 * : Preview the install without writing.
	 *
	 * [--reconcile-runtime]
	 * : Replace preserved flow runtime queues and scheduling with the bundle seed on existing bundle-owned flows.
	 *
	 * [--format=<format>]
	 * : Output format. Supports text or json.
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence wiki brain wordpress-core install --owner=1 --format=json
	 *
	 * @param string $root       Brain root slug.
	 * @param array  $assoc_args Named arguments.
	 */
	private function install_brain_agent( string $root, array $assoc_args ): void {
		$format = (string) ( $assoc_args['format'] ?? 'text' );
		$status = Intelligence_Wiki_Brains::status( $root );
		if ( empty( $status['success'] ) ) {
			Intelligence_Wiki_Brain_Cli_Renderer::output_error( $status, $format );
			return;
		}

		$brain      = is_array( $status['brain'] ?? null ) ? $status['brain'] : array();
		$agent_slug = sanitize_title( (string) ( $brain['agent'] ?? '' ) );
		if ( '' === $agent_slug ) {
			Intelligence_Wiki_Brain_Cli_Renderer::output_error(
				array(
					'success' => false,
					'message' => 'Wiki brain does not declare an agent slug.',
				),
				$format
			);
			return;
		}

		$relative_path = Intelligence_Wiki_Brains::brain_bundle_path( $agent_slug );
		if ( '' === $relative_path ) {
			Intelligence_Wiki_Brain_Cli_Renderer::output_error(
				array(
					'success'    => false,
					'error_code' => 'brain_bundle_not_found',
					'message'    => sprintf( 'No bundled agent package found for brain agent "%s".', $agent_slug ),
				),
				$format
			);
			return;
		}

		if ( ! class_exists( '\DataMachine\Core\Agents\AgentBundler' ) ) {
			Intelligence_Wiki_Brain_Cli_Renderer::output_error(
				array(
					'success'    => false,
					'error_code' => Intelligence_Runtime_Capabilities::DATA_MACHINE_REQUIRED,
					'message'    => Intelligence_Runtime_Capabilities::data_machine_required_message( 'Installing wiki brain agent bundles' ),
				),
				$format
			);
			return;
		}

		$bundle_path = str_starts_with( $relative_path, '/' ) ? $relative_path : rtrim( INTELLIGENCE_PLUGIN_DIR, '/\\' ) . '/' . $relative_path;
		$bundler     = new \DataMachine\Core\Agents\AgentBundler();
		try {
			$bundle = $bundler->from_directory( $bundle_path );
		} catch ( \Throwable $e ) {
			Intelligence_Wiki_Brain_Cli_Renderer::output_error(
				array(
					'success'    => false,
					'error_code' => 'brain_bundle_parse_failed',
					'message'    => $e->getMessage(),
				),
				$format
			);
			return;
		}

		if ( ! is_array( $bundle ) ) {
			Intelligence_Wiki_Brain_Cli_Renderer::output_error(
				array(
					'success'    => false,
					'error_code' => 'brain_bundle_parse_failed',
					'message'    => 'Failed to parse brain agent bundle.',
				),
				$format
			);
			return;
		}

		$owner_id          = isset( $assoc_args['owner'] ) ? $this->resolve_owner_id( $assoc_args['owner'] ) : 0;
		$dry_run           = \WP_CLI\Utils\get_flag_value( $assoc_args, 'dry-run', false );
		$reconcile_runtime = \WP_CLI\Utils\get_flag_value( $assoc_args, 'reconcile-runtime', false );
		$result            = $bundler->import( $bundle, null, $owner_id, $dry_run, array( 'reconcile_runtime' => $reconcile_runtime ) );

		if ( is_wp_error( $result ) ) {
			Intelligence_Wiki_Brain_Cli_Renderer::output_error(
				array(
					'success'    => false,
					'error_code' => $result->get_error_code(),
					'message'    => $result->get_error_message(),
				),
				$format
			);
			return;
		}

		$result['root']        = (string) ( $brain['root'] ?? $root );
		$result['agent_slug']  = $agent_slug;
		$result['bundle_path'] = $relative_path;

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result ) );
			return;
		}

		if ( empty( $result['success'] ) ) {
			WP_CLI::error( $result['error'] ?? $result['message'] ?? 'Brain agent install failed.' );
			return;
		}

		WP_CLI::success( $result['message'] ?? sprintf( 'Installed brain agent "%s".', $agent_slug ) );
	}

	/**
	 * Inspect or dispatch one canonical brain workflow family.
	 *
	 * ## OPTIONS
	 *
	 * workflow
	 * : Brain workflow contract command group.
	 *
	 * status|run
	 * : Inspect workflow contracts or dispatch one workflow family.
	 *
	 * <root>
	 * : Brain root slug.
	 *
	 * [<mode>]
	 * : Workflow family to run: generate, graph, or maintain.
	 *
	 * [--dry-run]
	 * : For run, report the Data Machine command without dispatching it.
	 *
	 * [--format=<format>]
	 * : Output format. Supports text or json.
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence wiki brain workflow status acme
	 *     wp intelligence wiki brain workflow run acme maintain --dry-run --format=json
	 *
	 * @param string $action     Command action.
	 * @param array  $args       Remaining positional args.
	 * @param array  $assoc_args Named arguments.
	 */
	private function brain_workflow_contract( string $action, array $args, array $assoc_args ): void {
		$format = (string) ( $assoc_args['format'] ?? 'text' );
		$root   = isset( $args[0] ) ? sanitize_title( (string) $args[0] ) : '';
		$mode   = isset( $args[1] ) ? sanitize_title( (string) $args[1] ) : '';

		if ( ! in_array( $action, array( 'status', 'run' ), true ) || '' === $root ) {
			Intelligence_Wiki_Brain_Cli_Renderer::output_error(
				array(
					'success' => false,
					'error'   => 'invalid_workflow_command',
					'message' => 'Use `wp intelligence wiki brain workflow status <root>` or `wp intelligence wiki brain workflow run <root> generate|graph|maintain`.',
				),
				$format
			);
			return;
		}

		if ( 'status' === $action ) {
			$report = Intelligence_Wiki_Brains::workflow_contracts( $root );
			Intelligence_Wiki_Brain_Cli_Renderer::output_workflow_contract_report( $report, $format );
			return;
		}

		if ( ! in_array( $mode, array( 'generate', 'graph', 'maintain' ), true ) ) {
			Intelligence_Wiki_Brain_Cli_Renderer::output_error(
				array(
					'success' => false,
					'error'   => 'invalid_workflow_mode',
					'message' => 'Workflow run mode must be generate, graph, or maintain.',
				),
				$format
			);
			return;
		}

		$result = $this->dispatch_brain_workflow( $root, $mode, ! empty( $assoc_args['dry-run'] ), $format );
		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result ) );
			return;
		}

		WP_CLI::log( sprintf( 'Brain workflow: %s/%s', $root, $mode ) );
		WP_CLI::log( '  Primitive: ' . ( $result['primitive'] ?? '' ) );
		WP_CLI::log( '  Command: ' . ( $result['command'] ?? '' ) );
		if ( ! empty( $result['dry_run'] ) ) {
			WP_CLI::log( '  Mode: dry-run' );
			return;
		}

		if ( empty( $result['success'] ) ) {
			WP_CLI::error( $result['message'] ?? 'Brain workflow dispatch failed.' );
		}
	}

	/**
	 * Dispatch one workflow through a Data Machine primitive.
	 *
	 * @param string $root    Brain root slug.
	 * @param string $mode    Workflow family.
	 * @param bool   $dry_run Whether to preview the Data Machine command.
	 * @param string $format  Output format for delegated commands.
	 * @return array<string,mixed>
	 */
	private function dispatch_brain_workflow( string $root, string $mode, bool $dry_run, string $format ): array {
		$contracts = Intelligence_Wiki_Brains::workflow_contracts( $root );
		$brain     = Intelligence_Wiki_Brains::get( $root );
		if ( ! $brain ) {
			return array(
				'success' => false,
				'root'    => $root,
				'mode'    => $mode,
				'message' => 'Wiki brain not found for root: ' . sanitize_title( $root ),
			);
		}

		$contract           = (array) ( $contracts['workflows'][ $mode ] ?? array() );
		$workflow           = (array) ( $brain['workflows'][ $mode ] ?? array() );
		$datamachine_format = 'json' === $format ? 'json' : 'table';
		if ( empty( $contracts['success'] ) || empty( $contract['success'] ) ) {
			return array(
				'success'   => false,
				'root'      => $root,
				'mode'      => $mode,
				'primitive' => (string) ( $contract['primitive'] ?? '' ),
				'errors'    => (array) ( $contract['errors'] ?? array() ),
				'message'   => 'Workflow contract must validate before dispatch.',
			);
		}

		if ( 'generate' === $mode ) {
			if ( $dry_run ) {
				return $this->run_delegated_command( 'datamachine flows run ' . (string) $workflow['flow_slug'] . ' --format=' . $datamachine_format, 'datamachine_flow', $root, $mode, true );
			}

			$flow_id = $this->resolve_flow_id_by_name( (string) $workflow['flow_slug'] );
			if ( $flow_id <= 0 ) {
				return array(
					'success'   => false,
					'root'      => $root,
					'mode'      => $mode,
					'primitive' => 'datamachine_flow',
					'command'   => 'wp datamachine flows run ' . (string) $workflow['flow_slug'],
					'message'   => 'Brain generate flow could not be resolved to a Data Machine flow ID.',
				);
			}

			$command = 'datamachine flows run ' . $flow_id . ' --format=' . $datamachine_format;
			return $this->run_delegated_command( $command, 'datamachine_flow', $root, $mode, $dry_run );
		}

		$params = (array) ( $workflow['params'] ?? array() );
		$agent  = sanitize_title( (string) ( $brain['agent'] ?? '' ) );
		if ( '' !== $agent ) {
			$params['agent_slug'] = $agent;
		}

		$encoded_params = wp_json_encode( $params );
		if ( ! is_string( $encoded_params ) ) {
			$encoded_params = '{}';
		}

		$command = 'datamachine system run ' . (string) $workflow['task'] . ' --params=' . $encoded_params . ' --format=' . $datamachine_format;
		if ( ! empty( $params['dry_run'] ) ) {
			$command .= ' --dry-run';
		}

		return $this->run_delegated_command( $command, 'datamachine_system_task', $root, $mode, $dry_run );
	}

	/**
	 * Preview or execute a delegated WP-CLI command.
	 *
	 * @param string $command   WP-CLI command without the wp prefix.
	 * @param string $primitive Data Machine primitive name.
	 * @param string $root      Brain root slug.
	 * @param string $mode      Workflow mode.
	 * @param bool   $dry_run   Whether to preview only.
	 * @return array<string,mixed>
	 */
	private function run_delegated_command( string $command, string $primitive, string $root, string $mode, bool $dry_run ): array {
		$result = array(
			'success'   => true,
			'root'      => $root,
			'mode'      => $mode,
			'primitive' => $primitive,
			'command'   => 'wp ' . $command,
			'dry_run'   => $dry_run,
		);

		if ( $dry_run ) {
			return $result;
		}

		WP_CLI::runcommand( $command, array( 'launch' => false ) );
		return $result;
	}

	/**
	 * Select query sets for enqueue/refill.
	 *
	 * @param string $root        Brain root slug.
	 * @param string $query_set   Optional query set slug.
	 * @param array  $assoc_args  Named arguments.
	 * @param bool   $refill_mode Whether to select all enabled candidates.
	 * @return array<string,mixed>
	 */
	private function select_query_sets( string $root, string $query_set, array $assoc_args, bool $refill_mode ): array {
		$brain = Intelligence_Wiki_Brains::get( $root );
		if ( ! $brain ) {
			return array(
				'success' => false,
				'error'   => 'brain_not_found',
				'message' => 'Wiki brain not found for root: ' . sanitize_title( $root ),
			);
		}

		$query_sets = (array) ( $brain['source_coverage']['query_sets'] ?? array() );
		$selected   = array();

		if ( $refill_mode ) {
			$plan = $this->coverage_plan_for_root( $root, $assoc_args );
			if ( empty( $plan['success'] ) ) {
				return $plan;
			}
			foreach ( (array) ( $plan['selected'] ?? array() ) as $candidate ) {
				$selected[] = $this->queue_selection_item_from_plan( $candidate );
			}
		} else {
			$topic  = isset( $assoc_args['topic'] ) ? sanitize_title( (string) $assoc_args['topic'] ) : '';
			$source = isset( $assoc_args['source'] ) ? sanitize_title( (string) $assoc_args['source'] ) : '';

			if ( '' !== $query_set ) {
				$slug = sanitize_title( $query_set );
				if ( isset( $query_sets[ $slug ] ) ) {
					$selected[] = $this->queue_selection_item( $query_sets[ $slug ] );
				}
			} elseif ( '' !== $topic || '' !== $source ) {
				foreach ( $query_sets as $candidate ) {
					if ( '' !== $topic && (string) ( $candidate['topic'] ?? '' ) !== $topic ) {
						continue;
					}
					if ( '' !== $source && (string) ( $candidate['source'] ?? '' ) !== $source ) {
						continue;
					}
					$selected[] = $this->queue_selection_item( $candidate );
				}
			} else {
				return array(
					'success' => false,
					'error'   => 'missing_query_set',
					'message' => 'Provide a query-set slug or --topic/--source filters.',
				);
			}
		}

		$selected = array_values(
			array_filter(
				$selected,
				static function ( array $item ): bool {
					return ! empty( $item['queue_patch'] );
				}
			)
		);

		if ( empty( $selected ) ) {
			return array(
				'success' => false,
				'error'   => 'no_query_sets_selected',
				'message' => 'No query sets with queue patches matched the selection.',
			);
		}

		if ( ! $refill_mode && count( $selected ) > 1 ) {
			return array(
				'success'  => false,
				'error'    => 'ambiguous_query_set_selection',
				'message'  => 'Selection matched multiple query sets. Provide a query-set slug or narrower --topic/--source filters.',
				'selected' => $selected,
			);
		}

		$result = array(
			'success'  => true,
			'root'     => (string) $brain['root'],
			'selected' => $selected,
		);
		if ( isset( $plan ) ) {
			$result['plan'] = $plan;
		}

		return $result;
	}

	/**
	 * Build a coverage plan for CLI options.
	 *
	 * @param string $root       Brain root slug.
	 * @param array  $assoc_args Named arguments.
	 * @return array<string,mixed>
	 */
	private function coverage_plan_for_root( string $root, array $assoc_args, array $extra_options = array() ): array {
		if ( ! class_exists( 'Intelligence_Wiki_Brain_Coverage_Planner' ) ) {
			require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-brain-coverage-planner.php';
		}

		$options = array(
			'limit'            => max( 0, (int) ( $assoc_args['limit'] ?? 0 ) ),
			'stale_after_days' => max( 0, (int) ( $assoc_args['stale-after-days'] ?? 0 ) ),
			'topic'            => isset( $assoc_args['topic'] ) ? (string) $assoc_args['topic'] : '',
			'source'           => isset( $assoc_args['source'] ) ? (string) $assoc_args['source'] : '',
			'lane'             => isset( $assoc_args['lane'] ) ? (string) $assoc_args['lane'] : '',
		);
		if ( ! empty( $assoc_args['summary-only'] ) ) {
			$options['summary_only'] = true;
		}
		if ( isset( $assoc_args['selected-limit'] ) ) {
			$options['selected_limit'] = max( 0, (int) $assoc_args['selected-limit'] );
		}
		if ( isset( $assoc_args['skipped-limit'] ) ) {
			$options['skipped_limit'] = max( 0, (int) $assoc_args['skipped-limit'] );
		}
		if ( array_key_exists( 'include-candidates', $assoc_args ) ) {
			$options['include_candidates'] = ! empty( $assoc_args['include-candidates'] );
		}
		if ( array_key_exists( 'include-queue-patch', $assoc_args ) ) {
			$options['include_queue_patch'] = ! empty( $assoc_args['include-queue-patch'] );
		}
		$options = array_merge( $options, $extra_options );
		$target  = $this->resolve_queue_target( $assoc_args );
		if ( ! empty( $target['flow_step_id'] ) ) {
			$options['flow_step_id'] = (string) $target['flow_step_id'];
		}

		$plan = Intelligence_Wiki_Brains::coverage_plan( $root, $options );
		if ( isset( $plan['success'] ) && ! $plan['success'] ) {
			return $plan;
		}
		$plan['target_flow']      = $target['flow_id'];
		$plan['target_flow_step'] = $target['flow_step_id'];
		$plan['target_message']   = $target['message'];

		return $plan;
	}

	/**
	 * Build a queue selection item from a coverage plan item.
	 *
	 * @param array $item Plan item.
	 * @return array<string,mixed>
	 */
	private function queue_selection_item_from_plan( array $item ): array {
		return array(
			'query_set'             => (string) ( $item['query_set'] ?? '' ),
			'topic'                 => (string) ( $item['topic'] ?? '' ),
			'source'                => (string) ( $item['source'] ?? '' ),
			'lane'                  => (string) ( $item['lane'] ?? '' ),
			'priority'              => (int) ( $item['priority'] ?? 50 ),
			'queue_patch'           => (array) ( $item['queue_patch'] ?? array() ),
			'progress_key'          => (string) ( $item['progress_key'] ?? '' ),
			'flow_step_id'          => (string) ( $item['flow_step_id'] ?? '' ),
			'processed_source_type' => (string) ( $item['processed_source_type'] ?? Intelligence_Wiki_Brain_Coverage_Planner::PROCESSED_SOURCE_TYPE ),
		);
	}

	/**
	 * Build a queue selection item from a normalized query set.
	 *
	 * @param array $query_set Normalized query set.
	 * @return array<string,mixed>
	 */
	private function queue_selection_item( array $query_set ): array {
		$slug   = (string) ( $query_set['slug'] ?? '' );
		$root   = (string) ( $query_set['root'] ?? '' );
		$topic  = (string) ( $query_set['topic'] ?? '' );
		$source = (string) ( $query_set['source'] ?? '' );
		$patch  = (array) ( $query_set['queue_patch'] ?? array() );

		$patch = array_merge(
			array(
				'brain_root'      => $root,
				'brain_topic'     => $topic,
				'brain_source'    => $source,
				'brain_query_set' => $slug,
			),
			$patch
		);

		return array(
			'query_set'   => $slug,
			'topic'       => $topic,
			'source'      => $source,
			'lane'        => (string) ( $query_set['lane'] ?? $source ),
			'priority'    => (int) ( $query_set['priority'] ?? 50 ),
			'queue_patch' => $patch,
		);
	}

	/**
	 * Enqueue selected query patches or return a dry-run preview.
	 *
	 * @param string $root       Brain root slug.
	 * @param array  $selected   Selected query-set queue items.
	 * @param array  $assoc_args Named arguments.
	 * @return array<string,mixed>
	 */
	private function enqueue_selected_patches( string $root, array $selected, array $assoc_args ): array {
		$target  = $this->resolve_queue_target( $assoc_args );
		$dry_run = ! empty( $assoc_args['dry-run'] ) || empty( $target['flow_id'] ) || ! empty( $target['ambiguous'] );

		$result = array(
			'success'            => true,
			'root'               => $root,
			'target_flow'        => $target['flow_id'],
			'target_flow_step'   => $target['flow_step_id'],
			'dry_run'            => $dry_run,
			'ambiguous_target'   => ! empty( $target['ambiguous'] ),
			'target_message'     => $target['message'],
			'selected_count'     => count( $selected ),
			'queued_patch_count' => 0,
			'selected'           => $selected,
		);

		if ( $dry_run ) {
			return $result;
		}

		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'datamachine/config-patch-add' ) : null;
		if ( ! is_object( $ability ) ) {
			return array_merge(
				$result,
				array(
					'success' => false,
					'error'   => 'datamachine_config_patch_add_unavailable',
					'message' => 'Data Machine config-patch-add ability is unavailable.',
				)
			);
		}

		$queued = 0;
		$errors = array();
		foreach ( $selected as $item ) {
			$queue_result = $ability->execute(
				array(
					'flow_id'      => (int) $target['flow_id'],
					'flow_step_id' => (string) $target['flow_step_id'],
					'patch'        => (array) $item['queue_patch'],
				)
			);
			if ( ! empty( $queue_result['success'] ) ) {
				++$queued;
				$this->mark_refill_item_queued( $item );
				continue;
			}

			$errors[] = array(
				'query_set' => $item['query_set'],
				'error'     => $queue_result['error'] ?? 'failed_to_enqueue_patch',
			);
		}

		$result['queued_patch_count'] = $queued;
		$result['errors']             = $errors;
		$result['success']            = empty( $errors );

		return $result;
	}

	/**
	 * Schedule selected source refreshes as durable Data Machine task jobs.
	 *
	 * @param string $root       Brain root slug.
	 * @param array  $selected   Selected source refresh items.
	 * @param array  $assoc_args Named arguments.
	 * @return array<string,mixed>
	 */
	private function schedule_source_refresh_tasks( string $root, array $selected, array $assoc_args ): array {
		$dry_run = ! empty( $assoc_args['dry-run'] );
		$result  = array(
			'success'              => true,
			'root'                 => $root,
			'target_flow'          => null,
			'target_flow_step'     => null,
			'dry_run'              => $dry_run,
			'ambiguous_target'     => false,
			'target_message'       => 'Source refresh uses durable wiki_source_refresh task jobs, not flow config patches.',
			'selected_count'       => count( $selected ),
			'queued_patch_count'   => 0,
			'scheduled_task_count' => 0,
			'selected'             => $selected,
		);

		if ( $dry_run ) {
			return $result;
		}

		if ( ! class_exists( '\DataMachine\Engine\Tasks\TaskScheduler' ) ) {
			return array_merge(
				$result,
				array(
					'success' => false,
					'error'   => Intelligence_Runtime_Capabilities::DATA_MACHINE_REQUIRED,
					'message' => Intelligence_Runtime_Capabilities::data_machine_required_message( 'Scheduling wiki brain tasks' ),
				)
			);
		}

		if ( ! class_exists( 'Intelligence_Wiki_Source_Refresh_Task' ) ) {
			require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-source-refresh-task.php';
		}

		$brain      = Intelligence_Wiki_Brains::get( $root );
		$agent_slug = is_array( $brain ) ? sanitize_title( (string) ( $brain['agent'] ?? '' ) ) : '';

		$item_params = array();
		foreach ( $selected as $item ) {
			$item_params[] = array(
				'root'          => $root,
				'root_path'     => $root,
				'source'        => (string) ( $item['source'] ?? 'github' ),
				'source_url'    => (string) ( $item['source_url'] ?? '' ),
				'post_id'       => (int) ( $item['post_id'] ?? 0 ),
				'post_title'    => (string) ( $item['post_title'] ?? '' ),
				'query_set'     => (string) ( $item['query_set'] ?? '' ),
				'scheduled_via' => 'wp intelligence wiki brain refresh-sources',
			);
		}

		$batch = \DataMachine\Engine\Tasks\TaskScheduler::scheduleBatch(
			'wiki_source_refresh',
			$item_params,
			array_filter(
				array(
					'user_id'    => get_current_user_id(),
					'agent_slug' => $agent_slug,
				)
			)
		);

		$result['scheduled_task_count'] = (int) ( $batch['scheduled'] ?? 0 );
		$result['batch']                = $batch;
		$result['success']              = count( $selected ) === $result['scheduled_task_count'];
		if ( empty( $result['success'] ) ) {
			$result['message'] = 'One or more wiki_source_refresh task jobs failed to schedule.';
		}

		return $result;
	}

	/**
	 * Record successful refill enqueue through the Data Machine ProcessedItems seam.
	 *
	 * @param array $item Selected queue item.
	 */
	private function mark_refill_item_queued( array $item ): void {
		if ( empty( $item['progress_key'] ) || empty( $item['flow_step_id'] ) ) {
			return;
		}
		if ( ! class_exists( 'Intelligence_Wiki_Brain_Coverage_Planner' ) ) {
			require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-brain-coverage-planner.php';
		}

		Intelligence_Wiki_Brain_Coverage_Planner::mark_queued( $item );
	}

	/**
	 * Select existing wiki posts whose source URL can be refreshed through MCP.
	 *
	 * @param string $root       Brain root slug.
	 * @param string $source     Source provider.
	 * @param array  $assoc_args Named arguments.
	 * @return array<string,mixed>
	 */
	private function select_source_refreshes( string $root, string $source, array $assoc_args ): array {
		if ( ! in_array( $source, array( 'all', 'github' ), true ) ) {
			return array(
				'success' => false,
				'error'   => 'unsupported_source_refresh_provider',
				'message' => 'refresh-sources supports --source=all or --source=github.',
			);
		}

		$scope_ids = $this->wiki_root_scope_ids( $root );
		if ( empty( $scope_ids ) ) {
			return array(
				'success' => false,
				'error'   => 'wiki_root_not_found',
				'message' => 'Wiki root not found for refresh scope: ' . sanitize_title( $root ),
			);
		}

		$limit      = max( 0, (int) ( $assoc_args['limit'] ?? 0 ) );
		$source_url = isset( $assoc_args['source-url'] ) ? esc_url_raw( (string) $assoc_args['source-url'] ) : '';
		$meta_query = array(
			array(
				'key'     => '_datamachine_source_url',
				'value'   => '' !== $source_url ? $source_url : ( 'github' === $source ? 'https://github.com/' : 'http' ),
				'compare' => '' !== $source_url ? '=' : 'LIKE',
			),
		);

		$query = new WP_Query(
			array(
				'post_type'              => 'wiki',
				'post_status'            => 'publish',
				'posts_per_page'         => $limit > 0 ? $limit : -1,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'post__in'               => $scope_ids,
				'meta_query'             => $meta_query,
				'no_found_rows'          => true,
				'update_post_meta_cache' => false,
				'update_post_term_cache' => false,
			)
		);

		$selected = array();
		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			$url   = esc_url_raw( (string) get_post_meta( $post->ID, '_datamachine_source_url', true ) );
			$patch = $this->source_refresh_patch( $url );
			if ( empty( $patch ) ) {
				continue;
			}

			$selected[] = array(
				'query_set'   => 'source-url-' . (int) $post->ID,
				'topic'       => 'source-refresh',
				'source'      => $source,
				'lane'        => 'source-url',
				'priority'    => 100,
				'post_id'     => (int) $post->ID,
				'post_title'  => $post->post_title,
				'source_url'  => $url,
				'queue_patch' => array_merge(
					array(
						'brain_root'      => $root,
						'brain_source'    => $source,
						'brain_topic'     => 'source-refresh',
						'brain_query_set' => 'source-url-' . (int) $post->ID,
					),
					$patch
				),
			);
		}

		if ( empty( $selected ) ) {
			return array(
				'success'       => false,
				'error'         => 'no_source_refreshes_selected',
				'message'       => 'No refreshable source URLs matched the selection.',
				'matched_count' => 0,
			);
		}

		return array(
			'success'       => true,
			'selected'      => $selected,
			'matched_count' => count( $selected ),
		);
	}

	/**
	 * Return IDs in one wiki root subtree, including the root post.
	 *
	 * @param string $root Brain root slug/path.
	 * @return int[]
	 */
	private function wiki_root_scope_ids( string $root ): array {
		$root_post = get_page_by_path( sanitize_title( $root ), OBJECT, 'wiki' );
		if ( ! $root_post instanceof WP_Post ) {
			return array();
		}

		$ids = get_posts(
			array(
				'post_type'       => 'wiki',
				'post_status'     => 'publish',
				'posts_per_page'  => -1,
				'fields'          => 'ids',
				'post_parent__in' => array( (int) $root_post->ID ),
			)
		);

		$all_ids = array( (int) $root_post->ID );
		$queue   = array_map( 'intval', (array) $ids );
		while ( ! empty( $queue ) ) {
			$parent_id = array_shift( $queue );
			$all_ids[] = $parent_id;
			$children  = get_posts(
				array(
					'post_type'      => 'wiki',
					'post_status'    => 'publish',
					'posts_per_page' => -1,
					'fields'         => 'ids',
					'post_parent'    => $parent_id,
				)
			);
			foreach ( (array) $children as $child_id ) {
				$queue[] = (int) $child_id;
			}
		}

		return array_values( array_unique( array_filter( $all_ids ) ) );
	}

	/**
	 * Build an MCP fetch config patch for one exact source URL.
	 *
	 * @param string $url Source URL.
	 * @return array<string,mixed>
	 */
	private function source_refresh_patch( string $url ): array {
		if ( class_exists( 'Intelligence_Wiki_Source_Refresh_Task' ) ) {
			return Intelligence_Wiki_Source_Refresh_Task::source_fetch_config( $url );
		}

		$url    = esc_url_raw( $url );
		$parts  = wp_parse_url( $url );
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( '' === $host || ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return array();
		}

		$config = apply_filters( 'intelligence_wiki_source_fetch_config', array(), $url );
		return is_array( $config ) ? $config : array();
	}

	/**
	 * Resolve the target Data Machine flow and fetch step.
	 *
	 * @param array $assoc_args Named arguments.
	 * @return array{flow_id:?int,flow_step_id:?string,ambiguous:bool,message:string}
	 */
	private function resolve_queue_target( array $assoc_args ): array {
		$flow_ref = isset( $assoc_args['flow'] ) ? trim( (string) $assoc_args['flow'] ) : '';
		if ( '' === $flow_ref ) {
			return array(
				'flow_id'      => null,
				'flow_step_id' => isset( $assoc_args['step'] ) ? (string) $assoc_args['step'] : null,
				'ambiguous'    => true,
				'message'      => 'No --flow target provided; preview only.',
			);
		}

		$flow_id = ctype_digit( $flow_ref ) ? (int) $flow_ref : $this->resolve_flow_id_by_name( $flow_ref );
		if ( $flow_id <= 0 ) {
			return array(
				'flow_id'      => null,
				'flow_step_id' => isset( $assoc_args['step'] ) ? (string) $assoc_args['step'] : null,
				'ambiguous'    => true,
				'message'      => 'Target flow could not be resolved; preview only.',
			);
		}

		$step = isset( $assoc_args['step'] ) ? trim( (string) $assoc_args['step'] ) : '';
		if ( '' !== $step ) {
			return array(
				'flow_id'      => $flow_id,
				'flow_step_id' => $step,
				'ambiguous'    => false,
				'message'      => 'Target flow and step resolved.',
			);
		}

		$fetch_step = $this->resolve_single_fetch_step( $flow_id );
		if ( empty( $fetch_step['success'] ) ) {
			return array(
				'flow_id'      => $flow_id,
				'flow_step_id' => null,
				'ambiguous'    => true,
				'message'      => $fetch_step['message'],
			);
		}

		return array(
			'flow_id'      => $flow_id,
			'flow_step_id' => (string) $fetch_step['step_id'],
			'ambiguous'    => false,
			'message'      => 'Target flow and fetch step resolved.',
		);
	}

	/**
	 * Resolve flow name or portable slug to a single flow ID.
	 *
	 * @param string $flow_ref Flow name or portable slug.
	 */
	private function resolve_flow_id_by_name( string $flow_ref ): int {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! $wpdb instanceof wpdb ) {
			return 0;
		}

		$table = $wpdb->prefix . 'datamachine_flows';
		$rows  = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT flow_id FROM %i WHERE flow_name = %s OR portable_slug = %s',
				$table,
				$flow_ref,
				sanitize_title( $flow_ref )
			),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || 1 !== count( $rows ) ) {
			return 0;
		}

		return (int) ( $rows[0]['flow_id'] ?? 0 );
	}

	/**
	 * Resolve the only fetch step in a flow configuration.
	 *
	 * @param int $flow_id Flow ID.
	 * @return array<string,mixed>
	 */
	private function resolve_single_fetch_step( int $flow_id ): array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! $wpdb instanceof wpdb ) {
			return array(
				'success' => false,
				'message' => 'Cannot inspect flow steps; provide --step explicitly.',
			);
		}

		$table = $wpdb->prefix . 'datamachine_flows';
		$row   = $wpdb->get_row(
			$wpdb->prepare( 'SELECT flow_config FROM %i WHERE flow_id = %d', $table, $flow_id ),
			ARRAY_A
		);
		if ( ! $row || empty( $row['flow_config'] ) ) {
			return array(
				'success' => false,
				'message' => 'Target flow not found; preview only.',
			);
		}

		$config = json_decode( (string) $row['flow_config'], true );
		if ( ! is_array( $config ) ) {
			return array(
				'success' => false,
				'message' => 'Target flow has invalid flow_config; preview only.',
			);
		}

		$fetch_steps = array();
		foreach ( $config as $step_id => $step ) {
			if ( is_array( $step ) && 'fetch' === (string) ( $step['step_type'] ?? '' ) ) {
				$fetch_steps[] = (string) $step_id;
			}
		}

		if ( 1 !== count( $fetch_steps ) ) {
			return array(
				'success' => false,
				'message' => sprintf( 'Target flow has %d fetch steps; provide --step explicitly. Preview only.', count( $fetch_steps ) ),
			);
		}

		return array(
			'success' => true,
			'step_id' => $fetch_steps[0],
		);
	}

	/**
	 * Resolve recurring refill roots from --all or --root.
	 *
	 * @param array $assoc_args Named arguments.
	 * @return string[]
	 */
	private function recurring_refill_roots( array $assoc_args ): array {
		$root = isset( $assoc_args['root'] ) ? sanitize_title( (string) $assoc_args['root'] ) : '';
		if ( '' !== $root && 'all' !== $root ) {
			return array( $root );
		}

		if ( ! empty( $assoc_args['all'] ) || 'all' === $root ) {
			return array_keys( Intelligence_Wiki_Brains::all() );
		}

		return array();
	}

	/**
	 * Render the recurring refill orchestration result.
	 *
	 * @param array  $result Result envelope.
	 * @param string $format Output format.
	 */
	private function output_recurring_refill_result( array $result, string $format ): void {
		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result ) );
			return;
		}

		WP_CLI::log( 'Wiki brain recurring refill' );
		WP_CLI::log( sprintf( '  Mode: %s', ! empty( $result['dry_run'] ) ? 'dry-run' : 'enqueue' ) );
		WP_CLI::log( sprintf( '  Roots: %d  Global cap: %d  Per-root cap: %d', (int) ( $result['root_count'] ?? 0 ), (int) ( $result['global_limit'] ?? 0 ), (int) ( $result['per_root_limit'] ?? 0 ) ) );
		WP_CLI::log( sprintf( '  Selected: %d  Queued: %d  Remaining capacity: %d', (int) ( $result['selected_count'] ?? 0 ), (int) ( $result['queued_patch_count'] ?? 0 ), (int) ( $result['remaining_global_capacity'] ?? 0 ) ) );

		foreach ( (array) ( $result['roots'] ?? array() ) as $root_result ) {
			$root    = (string) ( $root_result['root'] ?? '' );
			$summary = ! empty( $root_result['skipped'] )
				? 'skipped=' . (string) ( $root_result['reason'] ?? 'unknown' )
				: sprintf(
					'selected=%d queued=%d depth=%d threshold=%d',
					(int) ( $root_result['selected_count'] ?? 0 ),
					(int) ( $root_result['queued_patch_count'] ?? 0 ),
					(int) ( $root_result['queue_depth'] ?? 0 ),
					(int) ( $root_result['min_queue_depth'] ?? 0 )
				);
			WP_CLI::log( sprintf( '  - %s: %s', $root, $summary ) );
			foreach ( (array) ( $root_result['selected_query_sets'] ?? array() ) as $query_set ) {
				WP_CLI::log( sprintf( '      enqueue %s: eligible refill candidate within caps', (string) $query_set ) );
			}
		}

		if ( empty( $result['success'] ) ) {
			WP_CLI::error( 'One or more wiki brain refill roots failed.' );
			return;
		}

		if ( empty( $result['dry_run'] ) ) {
			WP_CLI::success( sprintf( 'Queued %d config patch(es).', (int) ( $result['queued_patch_count'] ?? 0 ) ) );
		}
	}

	/**
	 * Return the first present integer CLI option.
	 */
	private function assoc_int_or_null( array $assoc_args, string $key, string $alt_key ): ?int {
		if ( isset( $assoc_args[ $key ] ) ) {
			return max( 0, (int) $assoc_args[ $key ] );
		}
		if ( isset( $assoc_args[ $alt_key ] ) ) {
			return max( 0, (int) $assoc_args[ $alt_key ] );
		}

		return null;
	}

	/**
	 * Resolve a CLI owner value to a WordPress user ID.
	 *
	 * @param mixed $value User ID, login, or email.
	 */
	private function resolve_owner_id( $value ): int {
		if ( is_numeric( $value ) ) {
			$user_id = (int) $value;
			if ( $user_id > 0 && get_user_by( 'id', $user_id ) ) {
				return $user_id;
			}
		}

		$user = get_user_by( 'login', (string) $value );
		if ( ! $user && is_email( (string) $value ) ) {
			$user = get_user_by( 'email', (string) $value );
		}

		if ( $user ) {
			return (int) $user->ID;
		}

		WP_CLI::error( sprintf( 'Could not resolve owner user: %s', (string) $value ) );
		return 0;
	}

	/**
	 * Show a bounded source-coverage refill plan.
	 *
	 * @param string $root       Brain root slug.
	 * @param array  $assoc_args Named arguments.
	 */
	private function output_coverage_plan( string $root, array $assoc_args ): void {
		$format = (string) ( $assoc_args['format'] ?? 'text' );
		$plan   = $this->coverage_plan_for_root( $root, $assoc_args );
		Intelligence_Wiki_Brain_Cli_Renderer::output_coverage_plan( $plan, $root, $format );
	}
}
