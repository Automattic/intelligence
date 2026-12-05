<?php
/**
 * Intelligence Wiki Brain CLI Renderer
 *
 * @package Intelligence\Cli
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Text/JSON rendering helpers for wiki brain WP-CLI commands.
 */
class Intelligence_Wiki_Brain_Cli_Renderer {

	/**
	 * Output a command error as JSON or WP-CLI error.
	 *
	 * @param array  $error  Error envelope.
	 * @param string $format Output format.
	 */
	public static function output_error( array $error, string $format ): void {
		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $error ) );
			return;
		}

		WP_CLI::error( $error['message'] ?? $error['error'] ?? 'Command failed.' );
	}

	/**
	 * Render a human-readable brain-agent ownership report.
	 *
	 * @param array $report Ownership report.
	 */
	public static function output_brain_agents_report( array $report ): void {
		WP_CLI::log( 'Brain agent ownership' );
		$counts = (array) ( $report['counts'] ?? array() );
		WP_CLI::log( sprintf( '  Total: %d  Installed: %d  Missing: %d', (int) ( $counts['total'] ?? 0 ), (int) ( $counts['installed'] ?? 0 ), (int) ( $counts['missing'] ?? 0 ) ) );

		foreach ( (array) ( $report['agents'] ?? array() ) as $agent ) {
			WP_CLI::log( sprintf(
				'  - %s root=%s status=%s%s',
				$agent['agent_slug'] ?? '',
				$agent['root'] ?? '',
				$agent['status'] ?? '',
				! empty( $agent['action'] ) ? ' action=' . $agent['action'] : ''
			) );
		}

		if ( empty( $report['success'] ) ) {
			WP_CLI::error( $report['message'] ?? 'Brain-agent operation failed.' );
		}
	}

	/**
	 * Output enqueue/refill results.
	 *
	 * @param array  $result Result envelope.
	 * @param string $format Output format.
	 */
	public static function output_enqueue_result( array $result, string $format ): void {
		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result ) );
			return;
		}

		WP_CLI::log( sprintf( 'Brain root: %s', $result['root'] ) );
		WP_CLI::log( sprintf( 'Selected query sets: %d', $result['selected_count'] ) );
		if ( array_key_exists( 'scheduled_task_count', $result ) ) {
			WP_CLI::log( 'Target: wiki_source_refresh task jobs' );
		} else {
			WP_CLI::log( sprintf( 'Target flow: %s', $result['target_flow'] ? $result['target_flow'] : 'preview' ) );
			WP_CLI::log( sprintf( 'Target step: %s', $result['target_flow_step'] ? $result['target_flow_step'] : 'preview' ) );
		}
		WP_CLI::log( sprintf( 'Mode: %s', ! empty( $result['dry_run'] ) ? 'dry-run' : 'enqueue' ) );
		if ( ! empty( $result['target_message'] ) ) {
			WP_CLI::log( $result['target_message'] );
		}

		foreach ( (array) $result['selected'] as $item ) {
			WP_CLI::log( sprintf( '  - %s (%s/%s)', $item['query_set'], $item['topic'], $item['source'] ) );
		}

		if ( empty( $result['success'] ) ) {
			WP_CLI::error( $result['message'] ?? 'One or more queue patches failed to enqueue.' );
			return;
		}

		if ( empty( $result['dry_run'] ) ) {
			if ( array_key_exists( 'scheduled_task_count', $result ) ) {
				WP_CLI::success( sprintf( 'Scheduled %d source refresh task job(s).', $result['scheduled_task_count'] ) );
			} else {
				WP_CLI::success( sprintf( 'Queued %d config patch(es).', $result['queued_patch_count'] ) );
			}
		}
	}

	/**
	 * Render workflow contract status.
	 *
	 * @param array  $report Contract report.
	 * @param string $format Output format.
	 */
	public static function output_workflow_contract_report( array $report, string $format ): void {
		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $report ) );
			return;
		}

		if ( empty( $report['success'] ) && empty( $report['workflows'] ) ) {
			WP_CLI::error( $report['message'] ?? 'Brain workflow contract status failed.' );
			return;
		}

		WP_CLI::log( 'Brain workflow contracts' );
		WP_CLI::log( '  Root: ' . ( $report['root'] ?? '' ) );
		foreach ( (array) ( $report['workflows'] ?? array() ) as $workflow ) {
			WP_CLI::log(
				sprintf(
					'  - %s: %s via %s%s',
					$workflow['mode'] ?? '',
					empty( $workflow['success'] ) ? 'invalid' : 'valid',
					$workflow['primitive'] ?? '',
					empty( $workflow['warnings'] ) ? '' : ' warnings=' . implode( ',', (array) $workflow['warnings'] )
				)
			);
			if ( ! empty( $workflow['errors'] ) ) {
				WP_CLI::log( '      errors=' . implode( ',', (array) $workflow['errors'] ) );
			}
		}

		if ( empty( $report['success'] ) ) {
			WP_CLI::error( $report['message'] ?? 'Brain workflow contracts are invalid.' );
		}
	}

	/**
	 * Render source-window validation diagnostics.
	 *
	 * @param array  $report Validation report.
	 * @param string $format Output format.
	 */
	public static function output_source_window_validation( array $report, string $format ): void {
		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $report ) );
			return;
		}

		if ( empty( $report['brains'] ) && isset( $report['compiled_count'] ) ) {
			$report = array(
				'success'        => ! empty( $report['success'] ),
				'brain_count'    => 1,
				'compiled_count' => (int) $report['compiled_count'],
				'error_count'    => (int) ( $report['error_count'] ?? 0 ),
				'warning_count'  => (int) ( $report['warning_count'] ?? 0 ),
				'brains'         => array( $report ),
				'message'        => (string) ( $report['message'] ?? '' ),
			);
		}

		WP_CLI::log( 'Brain source window validation' );
		WP_CLI::log( sprintf( '  Brains: %d  Compiled patches: %d  Errors: %d  Warnings: %d', (int) ( $report['brain_count'] ?? 0 ), (int) ( $report['compiled_count'] ?? 0 ), (int) ( $report['error_count'] ?? 0 ), (int) ( $report['warning_count'] ?? 0 ) ) );

		foreach ( (array) ( $report['brains'] ?? array() ) as $brain ) {
			$summary = (array) ( $brain['summary'] ?? array() );
			WP_CLI::log(
				sprintf(
					'  - %s: %s compiled=%d errors=%d warnings=%d',
					(string) ( $brain['root'] ?? '' ),
					empty( $brain['success'] ) ? 'invalid' : 'valid',
					(int) ( $summary['compiled_windows'] ?? 0 ),
					(int) ( $summary['errors'] ?? 0 ),
					(int) ( $summary['warnings'] ?? 0 )
				)
			);
			foreach ( (array) ( $brain['diagnostics'] ?? array() ) as $diagnostic ) {
				if ( 'error' !== (string) ( $diagnostic['severity'] ?? '' ) ) {
					continue;
				}
				WP_CLI::log( sprintf( '      error=%s query_set=%s window=%s source=%s', (string) ( $diagnostic['code'] ?? '' ), (string) ( $diagnostic['query_set'] ?? '' ), (string) ( $diagnostic['window'] ?? '' ), (string) ( $diagnostic['source'] ?? '' ) ) );
			}
		}

		if ( empty( $report['success'] ) ) {
			WP_CLI::error( $report['message'] ?? 'Brain source window validation failed.' );
		}
	}

	/**
	 * Render a bounded source-coverage refill plan.
	 *
	 * @param array  $plan   Coverage plan.
	 * @param string $root   Brain root slug.
	 * @param string $format Output format.
	 */
	public static function output_coverage_plan( array $plan, string $root, string $format ): void {
		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $plan ) );
			return;
		}

		if ( empty( $plan['success'] ) ) {
			WP_CLI::error( $plan['message'] ?? 'Coverage plan failed.' );
			return;
		}

		WP_CLI::log( 'Brain coverage refill plan' );
		WP_CLI::log( '  Root: ' . ( $plan['root'] ?? $root ) );
		WP_CLI::log( '  Progress scope: ' . ( $plan['flow_step_id'] ?? '' ) . ' / ' . ( $plan['processed_source_type'] ?? '' ) );
		$filters = (array) ( $plan['filters'] ?? array() );
		if ( '' !== (string) ( $filters['topic'] ?? '' ) || '' !== (string) ( $filters['source'] ?? '' ) || '' !== (string) ( $filters['lane'] ?? '' ) ) {
			WP_CLI::log( sprintf( '  Filters: topic=%s source=%s lane=%s', $filters['topic'] ?? '', $filters['source'] ?? '', $filters['lane'] ?? '' ) );
		}
		WP_CLI::log( sprintf( '  Candidates: %d  Eligible: %d  Selected: %d  Skipped: %d', (int) ( $plan['candidate_count'] ?? 0 ), (int) ( $plan['eligible_count'] ?? 0 ), (int) ( $plan['selected_count'] ?? 0 ), (int) ( $plan['skipped_count'] ?? 0 ) ) );
		WP_CLI::log( sprintf( '  Processed: %d  Remaining: %d  Stale: %d  Failed: %d', (int) ( $plan['processed_count'] ?? 0 ), (int) ( $plan['remaining_count'] ?? 0 ), (int) ( $plan['stale_count'] ?? 0 ), (int) ( $plan['failed_count'] ?? 0 ) ) );
		if ( ! empty( $plan['target_message'] ) ) {
			WP_CLI::log( '  ' . $plan['target_message'] );
		}
		foreach ( (array) ( $plan['selected'] ?? array() ) as $item ) {
			WP_CLI::log( sprintf( '  - %s (%s/%s) priority=%d', $item['query_set'] ?? '', $item['topic'] ?? '', $item['source'] ?? '', (int) ( $item['priority'] ?? 0 ) ) );
		}
	}
}
