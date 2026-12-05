<?php
/**
 * Saturation-aware wiki brain backfill queue splitting.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Splits capped backfill windows into smaller child windows.
 */
class Intelligence_Wiki_Brain_Backfill_Saturation {

	/**
	 * Register runtime observers.
	 */
	public static function register(): void {
		add_action( 'datamachine_log', array( __CLASS__, 'capture_fetch_packet_count' ), 10, 3 );
		add_action( 'datamachine_job_complete', array( __CLASS__, 'maybe_split_saturated_window' ), 10, 2 );
	}

	/**
	 * Capture fetch packet counts into engine_data for completion-time decisions.
	 *
	 * @param string $level   Log level.
	 * @param string $message Log message.
	 * @param array  $context Log context.
	 */
	public static function capture_fetch_packet_count( string $level, string $message, array $context ): void {
		if ( 'info' !== $level || 'Fetch handler returned data' !== $message ) {
			return;
		}

		$job_id       = (int) ( $context['job_id'] ?? 0 );
		$packet_count = (int) ( $context['packet_count'] ?? 0 );
		if ( $job_id <= 0 || $packet_count <= 0 || ! function_exists( 'datamachine_merge_engine_data' ) ) {
			return;
		}

		do_action(
			'datamachine_log',
			'info',
			'Intelligence captured backfill fetch packet count',
			array(
				'job_id'       => $job_id,
				'packet_count' => $packet_count,
			)
		);

		datamachine_merge_engine_data(
			$job_id,
			array(
				'intelligence_backfill_fetch' => array(
					'packet_count' => $packet_count,
					'flow_id'      => (int) ( $context['flow_id'] ?? 0 ),
					'flow_step_id' => (string) ( $context['flow_step_id'] ?? '' ),
				),
			)
		);
	}

	/**
	 * Split a saturated queued backfill window into child windows.
	 *
	 * @param int    $job_id Job ID.
	 * @param string $status Final job status.
	 */
	public static function maybe_split_saturated_window( int $job_id, string $status ): void {
		if ( ! in_array( $status, array( 'completed', 'completed_no_items' ), true ) || ! function_exists( 'datamachine_get_engine_data' ) ) {
			return;
		}

		$engine_data = datamachine_get_engine_data( $job_id );
		$fetch       = isset( $engine_data['intelligence_backfill_fetch'] ) && is_array( $engine_data['intelligence_backfill_fetch'] ) ? $engine_data['intelligence_backfill_fetch'] : array();
		$backup      = isset( $engine_data['queued_prompt_backup'] ) && is_array( $engine_data['queued_prompt_backup'] ) ? $engine_data['queued_prompt_backup'] : array();
		$patch       = isset( $backup['patch'] ) && is_array( $backup['patch'] ) ? $backup['patch'] : array();

		$packet_count = (int) ( $fetch['packet_count'] ?? 0 );
		$max_items    = (int) ( $patch['max_items'] ?? $patch['params']['count'] ?? 0 );
		$window       = (string) ( $patch['brain_backfill_window'] ?? '' );
		$root         = sanitize_title( (string) ( $patch['brain_root'] ?? '' ) );
		$query_set    = sanitize_title( (string) ( $patch['brain_query_set'] ?? '' ) );
		$flow_id      = (int) ( $backup['flow_id'] ?? $fetch['flow_id'] ?? 0 );
		$flow_step_id = (string) ( $backup['flow_step_id'] ?? $fetch['flow_step_id'] ?? '' );

		if ( $packet_count <= 0 || $max_items <= 0 || $packet_count < $max_items || '' === $window || '' === $root || '' === $query_set || $flow_id <= 0 || '' === $flow_step_id ) {
			return;
		}

		$children = self::split_window( $window );
		if ( count( $children ) < 2 ) {
			return;
		}

		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'datamachine/config-patch-add' ) : null;
		if ( ! is_object( $ability ) ) {
			return;
		}

		$queued = 0;
		foreach ( $children as $child ) {
			$child_patch = self::apply_child_window( $patch, $child['since'], $child['until'] );
			$result      = $ability->execute(
				array(
					'flow_id'      => $flow_id,
					'flow_step_id' => $flow_step_id,
					'patch'        => $child_patch,
				)
			);
			if ( empty( $result['success'] ) ) {
				continue;
			}

			++$queued;
			self::mark_child_queued( $root, $query_set, (string) $child_patch['brain_backfill_window'], $child_patch );
		}

		if ( $queued > 0 && function_exists( 'datamachine_merge_engine_data' ) ) {
			datamachine_merge_engine_data(
				$job_id,
				array(
					'intelligence_backfill_saturation' => array(
						'parent_window' => $window,
						'packet_count'  => $packet_count,
						'max_items'     => $max_items,
						'queued'        => $queued,
					),
				)
			);
		}
	}

	/**
	 * Split a date window into two child windows.
	 *
	 * @return array<int,array{since:string,until:string}>
	 */
	public static function split_window( string $window ): array {
		if ( ! preg_match( '/^(\d{4}-\d{2}-\d{2})\.\.(\d{4}-\d{2}-\d{2})$/', $window, $matches ) ) {
			return array();
		}

		try {
			$since = new DateTimeImmutable( $matches[1], new DateTimeZone( 'UTC' ) );
			$until = new DateTimeImmutable( $matches[2], new DateTimeZone( 'UTC' ) );
		} catch ( Exception $e ) {
			unset( $e );
			return array();
		}

		$seconds     = $until->getTimestamp() - $since->getTimestamp();
		$day_seconds = defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400;
		if ( $seconds <= $day_seconds ) {
			return array();
		}

		$midpoint = $since->modify( '+' . (int) floor( $seconds / 2 ) . ' seconds' )->setTime( 0, 0 );
		if ( $midpoint <= $since ) {
			$midpoint = $since->modify( '+1 day' );
		}
		if ( $midpoint >= $until ) {
			return array();
		}

		return array(
			array(
				'since' => $midpoint->format( 'Y-m-d' ),
				'until' => $until->format( 'Y-m-d' ),
			),
			array(
				'since' => $since->format( 'Y-m-d' ),
				'until' => $midpoint->format( 'Y-m-d' ),
			),
		);
	}

	/**
	 * Apply a child window to a queue patch.
	 */
	private static function apply_child_window( array $patch, string $since, string $until ): array {
		$parent_window = (string) ( $patch['brain_backfill_window'] ?? '' );
		$provider      = sanitize_title( (string) ( $patch['provider'] ?? $patch['brain_source'] ?? '' ) );
		$child_window  = $since . '..' . $until;

		$patch['brain_backfill_window']        = $child_window;
		$patch['brain_backfill_parent_window'] = $parent_window;
		$patch['brain_backfill_split_depth']   = (int) ( $patch['brain_backfill_split_depth'] ?? 0 ) + 1;

		if ( 'slack' === $provider ) {
			$query = self::strip_slack_date_operators( (string) ( $patch['params']['query'] ?? $patch['query'] ?? '' ) );
			$query = trim( $query . ' after:' . $since . ' before:' . $until );
			if ( ! isset( $patch['params'] ) || ! is_array( $patch['params'] ) ) {
				$patch['params'] = array();
			}
			unset( $patch['params']['days'], $patch['params']['lookback'], $patch['params']['period'], $patch['params']['window_days'] );
			$patch['params']['query'] = $query;
			$patch['query']           = $query;
			return $patch;
		}

		if ( ! isset( $patch['params'] ) || ! is_array( $patch['params'] ) ) {
			$patch['params'] = array();
		}
		$patch['since']           = $since;
		$patch['until']           = $until;
		$patch['params']['since'] = $since;
		$patch['params']['until'] = $until;

		return $patch;
	}

	/**
	 * Remove Slack date operators from a query.
	 */
	private static function strip_slack_date_operators( string $query ): string {
		$query = (string) preg_replace( '/\b(?:after|before):\S+/i', '', $query );
		$query = (string) preg_replace( '/\s+/', ' ', $query );
		return trim( $query );
	}

	/**
	 * Mark a runtime-generated child window as queued.
	 */
	private static function mark_child_queued( string $root, string $query_set, string $window, array $patch ): void {
		if ( ! class_exists( 'Intelligence_Wiki_Brain_Coverage_Planner' ) ) {
			require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-brain-coverage-planner.php';
		}

		Intelligence_Wiki_Brain_Coverage_Planner::mark_queued(
			array(
				'flow_step_id'          => (string) ( $patch['brain_backfill_progress_scope'] ?? 'wiki_brain_refill:' . $root ),
				'processed_source_type' => Intelligence_Wiki_Brain_Coverage_Planner::PROCESSED_SOURCE_TYPE,
				'progress_key'          => 'wiki_brain_query:' . $root . ':' . $query_set . ':window:' . $window,
			)
		);
	}
}
