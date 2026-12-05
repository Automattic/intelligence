<?php
/**
 * Wiki Brain Refill Task.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/class-intelligence-flags.php';

use DataMachine\Engine\AI\System\Tasks\SystemTask;

/**
 * Mechanically keeps wiki brain source queues fed from bounded coverage plans.
 */
class Intelligence_Wiki_Brain_Refill_Task extends SystemTask {

	public function getTaskType(): string {
		return 'wiki_brain_refill';
	}

	public function requiresAgentContext(): bool {
		return false;
	}

	public static function getTaskMeta(): array {
		return array(
			'label'           => 'Wiki Brain Refill',
			'description'     => 'Deterministically appends bounded source-coverage windows to wiki brain generation flow queues when those queues need more work.',
			'setting_key'     => null,
			'default_enabled' => true,
			'trigger'         => 'Background wiki brain refill automation or on-demand CLI run',
			'trigger_type'    => 'manual_or_background',
			'supports_run'    => true,
		);
	}

	/**
	 * Refill one or more configured wiki brains.
	 *
	 * Params:
	 * - root: optional brain root. Empty/all means every configured brain.
	 * - limit: optional max windows to enqueue per brain. Defaults to brain background.refill.limit.
	 * - min_queue_depth: refill only when target queue depth is at or below this value. Defaults to 0.
	 * - dry_run: truthy previews without writing queue patches or processed-item markers.
	 *
	 * @param int   $jobId  Data Machine job ID.
	 * @param array $params Task params.
	 */
	public function executeTask( int $jobId, array $params ): void {
		if ( ! class_exists( 'Intelligence_Wiki_Brains' ) ) {
			require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-brains.php';
		}
		if ( ! class_exists( 'Intelligence_Wiki_Brain_Coverage_Planner' ) ) {
			require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-brain-coverage-planner.php';
		}

		$roots     = self::target_roots( $params );
		$dry_run   = Intelligence_Flags::truthy( $params['dry_run'] ?? $params['dry-run'] ?? false );
		$min_depth = self::param_int_or_null( $params, 'min_queue_depth', 'min-queue-depth' );
		$results   = array(
			'dry_run'         => $dry_run,
			'root_count'      => count( $roots ),
			'processed_roots' => 0,
			'queued_patches'  => 0,
			'skipped_roots'   => 0,
			'errors'          => array(),
			'roots'           => array(),
		);

		foreach ( $roots as $root ) {
			$result             = self::refill_root( $root, $params, $dry_run, $min_depth );
			$results['roots'][] = $result;
			if ( ! empty( $result['success'] ) ) {
				++$results['processed_roots'];
				$results['queued_patches'] += (int) ( $result['queued_patch_count'] ?? 0 );
				if ( ! empty( $result['skipped'] ) ) {
					++$results['skipped_roots'];
				}
				continue;
			}

			$results['errors'][] = array(
				'root'  => $root,
				'error' => (string) ( $result['error'] ?? $result['message'] ?? 'refill_failed' ),
			);
		}

		$results['success'] = empty( $results['errors'] );
		// @phpstan-ignore-next-line Runtime SystemTask exposes completeJob(); older CI dependency stubs may not.
		$this->completeJob( $jobId, $results );
	}

	/**
	 * Refill one brain root when its target queue needs more work.
	 *
	 * @param string $root      Brain root.
	 * @param array  $params    Task params.
	 * @param bool   $dry_run   Preview only.
	 * @param ?int   $min_depth Queue depth threshold.
	 * @return array<string,mixed>
	 */
	public static function refill_root( string $root, array $params = array(), bool $dry_run = false, ?int $min_depth = null ): array {
		$brain = Intelligence_Wiki_Brains::get( $root );
		if ( ! $brain ) {
			return array(
				'success' => false,
				'root'    => sanitize_title( $root ),
				'error'   => 'brain_not_found',
				'message' => 'Wiki brain not found.',
			);
		}

		$refill = self::refill_config( $brain );
		if ( empty( $refill['enabled'] ) ) {
			return array(
				'success' => true,
				'root'    => (string) $brain['root'],
				'skipped' => true,
				'reason'  => 'refill_disabled',
			);
		}

		$min_depth = max( 0, null !== $min_depth ? $min_depth : (int) ( $refill['min_queue_depth'] ?? 0 ) );

		$target = self::resolve_target( $brain, $params );
		if ( empty( $target['flow_id'] ) || empty( $target['flow_step_id'] ) ) {
			return array_merge(
				array(
					'success' => false,
					'root'    => (string) $brain['root'],
					'error'   => 'target_unresolved',
				),
				$target
			);
		}

		$limit         = isset( $params['limit'] ) ? (int) $params['limit'] : (int) ( $refill['limit'] ?? 3 );
		$limit         = max( 1, min( 200, $limit ) );
		$source_filter = self::source_filter( $params );
		$plan          = Intelligence_Wiki_Brains::coverage_plan(
			(string) $brain['root'],
			array(
				'limit'            => $limit,
				'stale_after_days' => max( 0, (int) ( $params['stale_after_days'] ?? $params['stale-after-days'] ?? $refill['stale_after_days'] ?? 0 ) ),
				'flow_step_id'     => (string) $target['processed_scope'],
				'topic'            => (string) ( $params['topic'] ?? '' ),
				'source'           => $source_filter,
				'lane'             => (string) ( $params['lane'] ?? '' ),
			)
		);

		$selected       = array_values( (array) ( $plan['selected'] ?? array() ) );
		$had_candidates = ! empty( $selected );
		$selected       = self::annotate_targets( $selected, $brain, $params, $target );
		$target_depths  = self::target_depths( $selected, $target, (string) $brain['root'] );
		$selected       = self::filter_selected_by_queue_depth( $selected, $target_depths, $min_depth );
		$primary_depth  = self::queue_depth( (int) $target['flow_id'], (string) $target['flow_step_id'], (string) $brain['root'] );
		$result         = array(
			'success'             => true,
			'root'                => (string) $brain['root'],
			'dry_run'             => $dry_run,
			'target_flow'         => (int) $target['flow_id'],
			'target_flow_step'    => (string) $target['flow_step_id'],
			'processed_scope'     => (string) $target['processed_scope'],
			'queue_depth'         => $primary_depth,
			'min_queue_depth'     => $min_depth,
			'selected_count'      => count( $selected ),
			'queued_patch_count'  => 0,
			'target_depths'       => array_values( $target_depths ),
			'remaining_count'     => (int) ( $plan['remaining_count'] ?? 0 ),
			'processed_count'     => (int) ( $plan['processed_count'] ?? 0 ),
			'selected_query_sets' => array_map(
				static function ( array $item ): string {
					return (string) ( $item['progress_key'] ?? $item['query_set'] ?? '' );
				},
				$selected
			),
			'selected'            => array_map(
				static function ( array $item ): array {
					return array(
						'query_set'    => (string) ( $item['query_set'] ?? '' ),
						'topic'        => (string) ( $item['topic'] ?? '' ),
						'source'       => (string) ( $item['source'] ?? '' ),
						'progress_key' => (string) ( $item['progress_key'] ?? '' ),
						'target_flow'  => (int) ( $item['target_flow_id'] ?? 0 ),
						'target_step'  => (string) ( $item['target_flow_step_id'] ?? '' ),
						'reason'       => 'eligible_refill_candidate_within_caps',
					);
				},
				$selected
			),
		);

		if ( empty( $selected ) && $had_candidates ) {
			$result['skipped'] = true;
			$result['reason']  = 'target_queues_above_threshold';
			return $result;
		}

		if ( empty( $selected ) || $dry_run ) {
			return $result;
		}

		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'datamachine/config-patch-add' ) : null;
		if ( ! is_object( $ability ) ) {
			$result['success'] = false;
			$result['error']   = 'datamachine_config_patch_add_unavailable';
			return $result;
		}

		$errors = array();
		foreach ( $selected as $item ) {
			$queue_result = $ability->execute(
				array(
					'flow_id'      => (int) ( $item['target_flow_id'] ?? $target['flow_id'] ),
					'flow_step_id' => (string) ( $item['target_flow_step_id'] ?? $target['flow_step_id'] ),
					'patch'        => (array) ( $item['queue_patch'] ?? array() ),
				)
			);
			if ( ! empty( $queue_result['success'] ) ) {
				++$result['queued_patch_count'];
				Intelligence_Wiki_Brain_Coverage_Planner::mark_queued( $item );
				continue;
			}

			$errors[] = array(
				'query_set' => (string) ( $item['query_set'] ?? '' ),
				'error'     => (string) ( $queue_result['error'] ?? 'failed_to_enqueue_patch' ),
			);
		}

		$result['errors']  = $errors;
		$result['success'] = empty( $errors );
		return $result;
	}

	/**
	 * @param array $params Task params.
	 * @return array<int,string>
	 */
	private static function target_roots( array $params ): array {
		$root = sanitize_title( (string) ( $params['root'] ?? '' ) );
		if ( '' !== $root && 'all' !== $root ) {
			return array( $root );
		}

		return array_keys( Intelligence_Wiki_Brains::all() );
	}

	/**
	 * @param array $brain Normalized brain definition.
	 * @return array<string,mixed>
	 */
	private static function refill_config( array $brain ): array {
		$background = (array) ( $brain['workflows']['generate']['background'] ?? array() );
		return isset( $background['refill'] ) && is_array( $background['refill'] ) ? $background['refill'] : array();
	}

	/**
	 * Resolve the queue target flow and fetch step for a brain.
	 *
	 * @param array $brain  Normalized brain definition.
	 * @param array $params Task params.
	 * @return array<string,mixed>
	 */
	private static function resolve_target( array $brain, array $params ): array {
		$workflow = (array) ( $brain['workflows']['generate'] ?? array() );
		$refill   = self::refill_config( $brain );
		$flow_ref = trim( (string) ( $params['flow'] ?? $workflow['flow_slug'] ?? $workflow['flow_name'] ?? '' ) );
		if ( '' === $flow_ref ) {
			return array(
				'flow_id'         => null,
				'flow_step_id'    => null,
				'processed_scope' => (string) ( $refill['progress_scope'] ?? 'wiki_brain_refill:' . (string) ( $brain['root'] ?? '' ) ),
				'message'         => 'No generate flow target configured.',
			);
		}

		$flow_id = ctype_digit( $flow_ref ) ? (int) $flow_ref : self::resolve_flow_id_by_name( $flow_ref );
		if ( $flow_id <= 0 ) {
			return array(
				'flow_id'         => null,
				'flow_step_id'    => null,
				'processed_scope' => (string) ( $refill['progress_scope'] ?? 'wiki_brain_refill:' . (string) ( $brain['root'] ?? '' ) ),
				'message'         => 'Generate flow target could not be resolved.',
			);
		}

		$step = trim( (string) ( $params['step'] ?? '' ) );
		if ( '' === $step ) {
			$step_result = self::resolve_single_fetch_step( $flow_id );
			if ( empty( $step_result['success'] ) ) {
				return array(
					'flow_id'         => $flow_id,
					'flow_step_id'    => null,
					'processed_scope' => (string) ( $refill['progress_scope'] ?? 'wiki_brain_refill:' . (string) ( $brain['root'] ?? '' ) ),
					'message'         => (string) ( $step_result['message'] ?? 'Fetch step target could not be resolved.' ),
				);
			}
			$step = (string) $step_result['step_id'];
		}

		return array(
			'flow_id'         => $flow_id,
			'flow_step_id'    => $step,
			'processed_scope' => (string) ( $refill['progress_scope'] ?? 'wiki_brain_refill:' . (string) ( $brain['root'] ?? '' ) ),
			'message'         => 'Target flow and fetch step resolved.',
		);
	}

	private static function resolve_flow_id_by_name( string $flow_ref ): int {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! $wpdb instanceof wpdb ) {
			return 0;
		}

		$table = $wpdb->prefix . 'datamachine_flows';
		$rows  = $wpdb->get_results(
			$wpdb->prepare( 'SELECT flow_id FROM %i WHERE flow_name = %s OR portable_slug = %s', $table, $flow_ref, sanitize_title( $flow_ref ) ),
			ARRAY_A
		);
		if ( ! is_array( $rows ) || 1 !== count( $rows ) ) {
			return 0;
		}

		return (int) ( $rows[0]['flow_id'] ?? 0 );
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function resolve_single_fetch_step( int $flow_id ): array {
		$config = self::flow_config( $flow_id );
		if ( empty( $config ) ) {
			return array(
				'success' => false,
				'message' => 'Target flow not found or has invalid flow_config.',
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
				'message' => sprintf( 'Target flow has %d fetch steps; provide step explicitly.', count( $fetch_steps ) ),
			);
		}

		return array(
			'success' => true,
			'step_id' => $fetch_steps[0],
		);
	}

	/**
	 * Attach the best runtime queue target to each selected refill candidate.
	 *
	 * The brain-level generate workflow is the fallback, but source-coverage
	 * backfills often span provider-specific flows. Route each item to the fetch
	 * queue whose existing flow metadata and handler config best match the item.
	 *
	 * @param array<int,array<string,mixed>> $selected Selected plan items.
	 * @param array<string,mixed>            $brain    Normalized brain definition.
	 * @param array<string,mixed>            $params   Refill params.
	 * @param array<string,mixed>            $fallback Brain-level target.
	 * @return array<int,array<string,mixed>>
	 */
	private static function annotate_targets( array $selected, array $brain, array $params, array $fallback ): array {
		$forced = ! empty( $params['flow'] ) || ! empty( $params['step'] );
		foreach ( $selected as $index => $item ) {
			$target = $forced ? $fallback : self::resolve_item_target( $brain, $item, $fallback );

			$selected[ $index ]['target_flow_id']      = (int) ( $target['flow_id'] ?? $fallback['flow_id'] ?? 0 );
			$selected[ $index ]['target_flow_step_id'] = (string) ( $target['flow_step_id'] ?? $fallback['flow_step_id'] ?? '' );
		}

		return $selected;
	}

	/**
	 * Resolve a queue target for one refill item.
	 *
	 * @param array<string,mixed> $brain    Normalized brain definition.
	 * @param array<string,mixed> $item     Selected plan item.
	 * @param array<string,mixed> $fallback Brain-level target.
	 * @return array<string,mixed>
	 */
	private static function resolve_item_target( array $brain, array $item, array $fallback ): array {
		$patch = isset( $item['queue_patch'] ) && is_array( $item['queue_patch'] ) ? $item['queue_patch'] : array();

		$explicit_flow = trim( (string) ( $patch['target_flow'] ?? $patch['target_flow_id'] ?? $patch['flow'] ?? '' ) );
		if ( '' !== $explicit_flow ) {
			$flow_id = ctype_digit( $explicit_flow ) ? (int) $explicit_flow : self::resolve_flow_id_by_name( $explicit_flow );
			$step    = trim( (string) ( $patch['target_flow_step'] ?? $patch['target_flow_step_id'] ?? $patch['step'] ?? '' ) );
			if ( $flow_id > 0 ) {
				if ( '' === $step ) {
					$step_result = self::resolve_single_fetch_step( $flow_id );
					$step        = ! empty( $step_result['success'] ) ? (string) $step_result['step_id'] : '';
				}
				if ( '' !== $step ) {
					return array(
						'flow_id'      => $flow_id,
						'flow_step_id' => $step,
					);
				}
			}
		}

		$inferred = self::infer_item_target_from_agent_flows( $brain, $item, $fallback );
		return ! empty( $inferred ) ? $inferred : $fallback;
	}

	/**
	 * Infer the best existing fetch flow for a refill item from the agent's flows.
	 *
	 * @param array<string,mixed> $brain    Normalized brain definition.
	 * @param array<string,mixed> $item     Selected plan item.
	 * @param array<string,mixed> $fallback Brain-level target.
	 * @return array<string,mixed>
	 */
	private static function infer_item_target_from_agent_flows( array $brain, array $item, array $fallback ): array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! $wpdb instanceof wpdb ) {
			return array();
		}

		$agent_id = self::agent_id_for_brain( $brain );
		if ( $agent_id <= 0 ) {
			return array();
		}

		$rows = $wpdb->get_results(
			$wpdb->prepare( 'SELECT flow_id, flow_name, portable_slug, flow_config FROM %i WHERE agent_id = %d', $wpdb->prefix . 'datamachine_flows', $agent_id ),
			ARRAY_A
		);
		if ( ! is_array( $rows ) ) {
			return array();
		}

		$best       = array();
		$best_score = 0;
		foreach ( $rows as $row ) {
			$config = json_decode( (string) ( $row['flow_config'] ?? '' ), true );
			if ( ! is_array( $config ) ) {
				continue;
			}

			foreach ( $config as $step_id => $step ) {
				if ( ! is_array( $step ) || 'fetch' !== (string) ( $step['step_type'] ?? '' ) ) {
					continue;
				}

				$score = self::target_match_score( $row, $step, $item );
				if ( $score > $best_score ) {
					$best_score = $score;
					$best       = array(
						'flow_id'      => (int) ( $row['flow_id'] ?? 0 ),
						'flow_step_id' => (string) $step_id,
					);
				}
			}
		}

		$fallback_key = (int) ( $fallback['flow_id'] ?? 0 ) . ':' . (string) ( $fallback['flow_step_id'] ?? '' );
		$best_key     = (int) ( $best['flow_id'] ?? 0 ) . ':' . (string) ( $best['flow_step_id'] ?? '' );
		return $best_score >= 5 && $best_key !== $fallback_key ? $best : array();
	}

	/**
	 * Get the Data Machine agent ID for a brain definition.
	 *
	 * @param array<string,mixed> $brain Normalized brain definition.
	 */
	private static function agent_id_for_brain( array $brain ): int {
		$agent_slug = sanitize_title( (string) ( $brain['agent'] ?? '' ) );
		if ( '' === $agent_slug ) {
			return 0;
		}

		global $wpdb;
		if ( ! $wpdb instanceof \wpdb ) {
			return 0;
		}

		// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared
		$agent = $wpdb->get_row(
			$wpdb->prepare(
				'SELECT agent_id FROM %i WHERE agent_slug = %s LIMIT 1',
				$wpdb->base_prefix . 'datamachine_agents',
				$agent_slug
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.NotPrepared

		return is_array( $agent ) ? (int) ( $agent['agent_id'] ?? 0 ) : 0;
	}

	/**
	 * Score how well a fetch step matches a selected refill item.
	 *
	 * @param array<string,mixed> $flow Flow row.
	 * @param array<string,mixed> $step Flow step config.
	 * @param array<string,mixed> $item Selected plan item.
	 */
	private static function target_match_score( array $flow, array $step, array $item ): int {
		$patch    = isset( $item['queue_patch'] ) && is_array( $item['queue_patch'] ) ? $item['queue_patch'] : array();
		$configs  = isset( $step['handler_configs'] ) && is_array( $step['handler_configs'] ) ? $step['handler_configs'] : array();
		$encoded  = self::target_match_text( $configs );
		$haystack = sanitize_title(
			(string) ( $flow['flow_name'] ?? '' ) . ' '
			. (string) ( $flow['portable_slug'] ?? '' ) . ' '
			. (string) $encoded
		);
		$score    = 0;

		foreach ( array(
			'query_set'      => 5,
			'query_set_base' => 5,
			'topic'          => 4,
			'source'         => 2,
			'lane'           => 2,
		) as $key => $weight ) {
			$value = sanitize_title( (string) ( $item[ $key ] ?? '' ) );
			if ( '' !== $value && false !== strpos( $haystack, $value ) ) {
				$score += $weight;
			}
		}

		foreach ( array(
			'provider' => 2,
			'tool'     => 1,
		) as $key => $weight ) {
			$value = sanitize_title( (string) ( $patch[ $key ] ?? '' ) );
			if ( '' !== $value && false !== strpos( $haystack, $value ) ) {
				$score += $weight;
			}
		}

		return $score;
	}

	/**
	 * Flatten nested handler config values into searchable text.
	 *
	 * @param mixed $value Handler config value.
	 */
	private static function target_match_text( $value ): string {
		if ( is_array( $value ) ) {
			$parts = array();
			foreach ( $value as $key => $child ) {
				$parts[] = (string) $key;
				$parts[] = self::target_match_text( $child );
			}

			return implode( ' ', array_filter( $parts ) );
		}

		if ( is_scalar( $value ) || null === $value ) {
			return (string) $value;
		}

		return '';
	}

	/**
	 * @param array<int,array<string,mixed>> $selected Selected items.
	 * @param array<string,mixed>            $fallback Brain-level target.
	 * @return array<string,array<string,mixed>>
	 */
	private static function target_depths( array $selected, array $fallback, string $root ): array {
		$targets = array();
		foreach ( $selected as $item ) {
			$flow_id = (int) ( $item['target_flow_id'] ?? $fallback['flow_id'] ?? 0 );
			$step_id = (string) ( $item['target_flow_step_id'] ?? $fallback['flow_step_id'] ?? '' );
			if ( $flow_id <= 0 || '' === $step_id ) {
				continue;
			}

			$key = $flow_id . ':' . $step_id;
			if ( ! isset( $targets[ $key ] ) ) {
				$targets[ $key ] = array(
					'flow_id'      => $flow_id,
					'flow_step_id' => $step_id,
					'queue_depth'  => self::queue_depth( $flow_id, $step_id, $root ),
				);
			}
		}

		return $targets;
	}

	/**
	 * @param array<int,array<string,mixed>>    $selected Selected items.
	 * @param array<string,array<string,mixed>> $target_depths Target depth records.
	 * @return array<int,array<string,mixed>>
	 */
	private static function filter_selected_by_queue_depth( array $selected, array $target_depths, int $min_depth ): array {
		return array_values(
			array_filter(
				$selected,
				static function ( array $item ) use ( $target_depths, $min_depth ): bool {
					$key   = (int) ( $item['target_flow_id'] ?? 0 ) . ':' . (string) ( $item['target_flow_step_id'] ?? '' );
					$depth = (int) ( $target_depths[ $key ]['queue_depth'] ?? 0 );
					return $depth <= $min_depth;
				}
			)
		);
	}

	private static function queue_depth( int $flow_id, string $flow_step_id, string $root ): int {
		$config = self::flow_config( $flow_id );
		$step   = isset( $config[ $flow_step_id ] ) && is_array( $config[ $flow_step_id ] ) ? $config[ $flow_step_id ] : array();
		$queue  = isset( $step['config_patch_queue'] ) && is_array( $step['config_patch_queue'] ) ? $step['config_patch_queue'] : array();
		return self::queued_backfill_depth( $queue, $root );
	}

	/**
	 * Count queued historical backfill patches for one brain root.
	 *
	 * Fetch queues may also contain evergreen seed patches. Those should not block
	 * historical corpus refill, which is keyed by brain_backfill_window.
	 *
	 * @param array<int,mixed> $queue Config patch queue entries.
	 * @param string           $root  Brain root slug.
	 * @return int
	 */
	private static function queued_backfill_depth( array $queue, string $root ): int {
		$root  = sanitize_title( $root );
		$count = 0;

		foreach ( $queue as $entry ) {
			if ( ! is_array( $entry ) ) {
				continue;
			}

			$patch = isset( $entry['patch'] ) && is_array( $entry['patch'] ) ? $entry['patch'] : $entry;
			if ( sanitize_title( (string) ( $patch['brain_root'] ?? '' ) ) !== $root ) {
				continue;
			}

			if ( '' === trim( (string) ( $patch['brain_backfill_window'] ?? '' ) ) ) {
				continue;
			}

			++$count;
		}

		return $count;
	}

	/**
	 * @return array<string,mixed>
	 */
	private static function flow_config( int $flow_id ): array {
		global $wpdb;
		if ( ! isset( $wpdb ) || ! $wpdb instanceof wpdb ) {
			return array();
		}

		$table = $wpdb->prefix . 'datamachine_flows';
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT flow_config FROM %i WHERE flow_id = %d', $table, $flow_id ), ARRAY_A );
		if ( ! $row || empty( $row['flow_config'] ) ) {
			return array();
		}

		$config = json_decode( (string) $row['flow_config'], true );
		return is_array( $config ) ? $config : array();
	}

	private static function param_int_or_null( array $params, string $key, string $alt_key ): ?int {
		if ( isset( $params[ $key ] ) ) {
			return max( 0, (int) $params[ $key ] );
		}

		if ( isset( $params[ $alt_key ] ) ) {
			return max( 0, (int) $params[ $alt_key ] );
		}

		return null;
	}

	/**
	 * Return the requested brain source-lane filter without treating Data Machine
	 * task trigger metadata as a source-coverage filter.
	 */
	private static function source_filter( array $params ): string {
		$explicit = trim( (string) ( $params['source_filter'] ?? $params['source-filter'] ?? $params['source_lane'] ?? $params['source-lane'] ?? '' ) );
		if ( '' !== $explicit ) {
			return $explicit;
		}

		$source = trim( (string) ( $params['source'] ?? '' ) );
		if ( in_array( $source, array( 'admin_run_now', 'scheduled', 'cron', 'system' ), true ) ) {
			return '';
		}

		return $source;
	}
}
