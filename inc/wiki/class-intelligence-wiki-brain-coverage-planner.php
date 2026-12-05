<?php
/**
 * Brain source coverage planning.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-intelligence-wiki-roots.php';

/**
 * Builds bounded, idempotent refill plans for source coverage query sets.
 */
class Intelligence_Wiki_Brain_Coverage_Planner {

	/**
	 * Source type metadata retained on tracked refill items for execution correlation.
	 */
	public const PROCESSED_SOURCE_TYPE = 'intelligence_brain_refill';

	/**
	 * Build a prioritized refill plan for a normalized brain.
	 *
	 * @param array       $brain   Normalized brain definition.
	 * @param array       $options Planner options.
	 * @param object|null $adapter Optional processed-item adapter for tests.
	 * @return array<string,mixed>
	 */
	public static function plan( array $brain, array $options = array(), ?object $adapter = null ): array {
		$coverage        = class_exists( 'Intelligence_Wiki_Brains' ) ? Intelligence_Wiki_Brains::coverage_status( $brain ) : array();
		$query_sets      = (array) ( $brain['source_coverage']['query_sets'] ?? array() );
		$source_lanes    = (array) ( $brain['source_coverage']['source_lanes'] ?? array() );
		$root            = (string) ( $brain['root'] ?? '' );
		$flow_step_id    = self::flow_step_id( $root, $options );
		$source_type     = (string) ( $options['source_type'] ?? self::PROCESSED_SOURCE_TYPE );
		$limit           = max( 0, (int) ( $options['limit'] ?? 0 ) );
		$max_age_days    = max( 0, (int) ( $options['stale_after_days'] ?? 0 ) );
		$topic_filter    = Intelligence_Wiki_Roots::normalize_slug( (string) ( $options['topic'] ?? '' ) );
		$source_filter   = Intelligence_Wiki_Roots::normalize_slug( (string) ( $options['source'] ?? $options['source_lane'] ?? '' ) );
		$lane_filter     = Intelligence_Wiki_Roots::normalize_slug( (string) ( $options['lane'] ?? '' ) );
		$summary_only    = ! empty( $options['summary_only'] );
		$selected_limit  = self::optional_non_negative_int( $options['selected_limit'] ?? null );
		$skipped_limit   = self::optional_non_negative_int( $options['skipped_limit'] ?? null );
		$include_queue   = array_key_exists( 'include_queue_patch', $options ) ? (bool) $options['include_queue_patch'] : true;
		$include_items   = ! $summary_only;
		$candidate_limit = self::optional_non_negative_int( $options['candidate_limit'] ?? null );
		if ( array_key_exists( 'include_candidates', $options ) && ! (bool) $options['include_candidates'] ) {
			$candidate_limit = 0;
		}
		if ( $summary_only ) {
			$selected_limit  = 0;
			$skipped_limit   = 0;
			$candidate_limit = 0;
			$include_queue   = false;
		}
		$candidates     = array();
		$selected       = array();
		$skipped        = array();
		$by_source_lane = array();
		$failed         = 0;
		$stale          = 0;
		$processed      = 0;

		$readiness = array();
		foreach ( (array) ( $coverage['queue']['candidates'] ?? array() ) as $candidate ) {
			$readiness[ (string) ( $candidate['query_set'] ?? '' ) ] = $candidate;
		}

		foreach ( $query_sets as $query_set ) {
			if ( ! self::matches_filters( $query_set, $topic_filter, $source_filter, $lane_filter ) ) {
				continue;
			}

			$slug       = (string) ( $query_set['slug'] ?? '' );
			$source     = (string) ( $query_set['source'] ?? '' );
			$lane       = (array) ( $source_lanes[ $source ] ?? array() );
			$plan_items = self::expand_plan_items( $query_set, $readiness[ $slug ] ?? array(), $lane, $flow_step_id, $source_type, $adapter, $max_age_days );
			foreach ( $plan_items as $item ) {
				$candidates[] = $item;
				$source_lane  = (string) ( $item['source'] ?? 'unknown' );
				if ( ! isset( $by_source_lane[ $source_lane ] ) ) {
					$by_source_lane[ $source_lane ] = array(
						'source'    => $source_lane,
						'total'     => 0,
						'eligible'  => 0,
						'selected'  => 0,
						'skipped'   => 0,
						'processed' => 0,
						'stale'     => 0,
					);
				}
				++$by_source_lane[ $source_lane ]['total'];

				if ( ! empty( $item['processed'] ) ) {
					++$processed;
					++$by_source_lane[ $source_lane ]['processed'];
				}
				if ( ! empty( $item['stale'] ) ) {
					++$stale;
					++$by_source_lane[ $source_lane ]['stale'];
				}
				if ( ! empty( $item['failed'] ) ) {
					++$failed;
				}

				if ( ! empty( $item['eligible'] ) ) {
					$selected[] = $item;
					++$by_source_lane[ $source_lane ]['eligible'];
				} else {
					$skipped[] = $item;
					++$by_source_lane[ $source_lane ]['skipped'];
				}
			}
		}

		usort( $selected, array( __CLASS__, 'sort_plan_items' ) );
		usort( $skipped, array( __CLASS__, 'sort_plan_items' ) );

		$remaining = count( $selected );
		if ( $limit > 0 ) {
			$selected = array_slice( $selected, 0, $limit );
		}
		foreach ( $selected as $item ) {
			$source_lane = (string) ( $item['source'] ?? 'unknown' );
			if ( isset( $by_source_lane[ $source_lane ] ) ) {
				++$by_source_lane[ $source_lane ]['selected'];
			}
		}

		$selected_output   = self::bounded_plan_items( $selected, $selected_limit, $include_queue );
		$skipped_output    = self::bounded_plan_items( $skipped, $skipped_limit, $include_queue );
		$candidates_output = self::bounded_plan_items( $candidates, $candidate_limit, $include_queue );
		$remaining_windows = self::remaining_window_summary( $selected );

		if ( ! $include_items ) {
			$selected_output   = array();
			$skipped_output    = array();
			$candidates_output = array();
		}

		$plan = array(
			'success'                 => true,
			'root'                    => $root,
			'flow_step_id'            => $flow_step_id,
			'processed_source_type'   => $source_type,
			'limit'                   => $limit,
			'filters'                 => array(
				'topic'  => $topic_filter,
				'source' => $source_filter,
				'lane'   => $lane_filter,
			),
			'candidate_count'         => count( $candidates ),
			'eligible_count'          => $remaining,
			'selected_count'          => count( $selected ),
			'skipped_count'           => count( $skipped ),
			'processed_count'         => $processed,
			'remaining_count'         => $remaining,
			'stale_count'             => $stale,
			'failed_count'            => $failed,
			'completion_percent'      => self::completion_percent( $processed, $remaining ),
			'window_bounds'           => self::window_bounds( $candidates ),
			'next_window'             => $remaining_windows['next_window'],
			'oldest_remaining_window' => $remaining_windows['oldest_remaining_window'],
			'newest_remaining_window' => $remaining_windows['newest_remaining_window'],
			'output_limits'           => array(
				'summary_only'        => $summary_only,
				'selected_limit'      => $selected_limit,
				'skipped_limit'       => $skipped_limit,
				'candidate_limit'     => $candidate_limit,
				'include_candidates'  => 0 !== $candidate_limit,
				'include_queue_patch' => $include_queue,
			),
			'selected'                => $selected_output,
			'skipped'                 => $skipped_output,
			'candidates'              => $candidates_output,
			'by_source_lane'          => array_values( $by_source_lane ),
			'notes'                   => array(
				'Intelligence builds a bounded refill plan from brain source coverage metadata.',
				'Data Machine owns config-patch queue execution and durable TrackedItems coverage state.',
			),
		);

		$plan['progress'] = self::progress_summary( $plan );

		return $plan;
	}

	/**
	 * Validate compiled source-window patches for one normalized brain.
	 *
	 * @param array $brain   Normalized brain definition.
	 * @param array $options Validation options.
	 * @return array<string,mixed>
	 */
	public static function validate_source_windows( array $brain, array $options = array() ): array {
		$plan = self::plan(
			$brain,
			array_merge(
				$options,
				array(
					'limit'               => 0,
					'include_candidates'  => true,
					'include_queue_patch' => true,
					'candidate_limit'     => 10000,
				)
			),
			null
		);

		$errors       = array();
		$warnings     = array();
		$compiled     = array();
		$source_lanes = (array) ( $brain['source_coverage']['source_lanes'] ?? array() );
		$query_sets   = (array) ( $brain['source_coverage']['query_sets'] ?? array() );
		$profiles     = self::source_profiles();
		$mcp_servers  = self::validation_mcp_server_configs( $brain );

		foreach ( $source_lanes as $lane ) {
			$profile = trim( (string) ( $lane['source_profile'] ?? '' ) );
			$server  = trim( (string) ( $lane['mcp_server'] ?? '' ) );
			if ( '' !== $profile && ! isset( $profiles[ $profile ] ) ) {
				$errors[] = self::validation_diagnostic(
					'unknown_source_profile',
					array(
						'root'           => (string) ( $brain['root'] ?? '' ),
						'source'         => (string) ( $lane['slug'] ?? '' ),
						'lane'           => (string) ( $lane['slug'] ?? '' ),
						'provider'       => (string) ( $lane['provider'] ?? '' ),
						'source_profile' => $profile,
					)
				);
			}
			if ( '' !== $server && is_array( $mcp_servers ) && ! isset( $mcp_servers[ $server ] ) ) {
				$errors[] = self::validation_diagnostic(
					'mcp_server_not_configured',
					array(
						'root'       => (string) ( $brain['root'] ?? '' ),
						'source'     => (string) ( $lane['slug'] ?? '' ),
						'lane'       => (string) ( $lane['slug'] ?? '' ),
						'provider'   => (string) ( $lane['provider'] ?? '' ),
						'mcp_server' => $server,
					)
				);
			}
		}

		foreach ( $query_sets as $query_set ) {
			$source  = (string) ( $query_set['source'] ?? '' );
			$profile = trim( (string) ( $query_set['source_profile'] ?? '' ) );
			$lane    = (array) ( $source_lanes[ $source ] ?? array() );
			if ( '' !== $source && ! isset( $source_lanes[ $source ] ) ) {
				$errors[] = self::validation_diagnostic( 'unknown_source_lane', $query_set );
			}
			if ( '' !== $profile && ! isset( $profiles[ $profile ] ) ) {
				$errors[] = self::validation_diagnostic( 'unknown_source_profile', $query_set );
			}

			$mcp_error = self::validation_mcp_binding_error( $brain, $query_set, $lane, (array) ( $query_set['queue_patch'] ?? array() ), $mcp_servers );
			if ( ! empty( $mcp_error ) ) {
				$errors[] = $mcp_error;
			}
		}

		foreach ( (array) ( $plan['candidates'] ?? array() ) as $candidate ) {
			$patch       = (array) ( $candidate['queue_patch'] ?? array() );
			$params      = isset( $patch['params'] ) && is_array( $patch['params'] ) ? $patch['params'] : array();
			$diagnostics = (array) ( $candidate['source_contract_errors'] ?? array() );
			foreach ( $diagnostics as $diagnostic ) {
				$errors[] = self::validation_diagnostic( (string) ( $diagnostic['rule'] ?? 'source_contract_invalid' ), $candidate, (array) $diagnostic );
			}

			$encoded_patch = self::json_encode( $patch );
			if ( false === $encoded_patch ) {
				$errors[] = self::validation_diagnostic( 'queue_patch_json_invalid', $candidate );
			}

			if ( empty( $patch ) ) {
				$errors[] = self::validation_diagnostic( 'missing_queue_patch', $candidate );
			}

			foreach ( (array) ( $candidate['warnings'] ?? array() ) as $warning ) {
				$warnings[] = self::validation_diagnostic( (string) ( $warning['code'] ?? 'warning' ), $candidate, array_merge( (array) $warning, array( 'severity' => 'warning' ) ) );
			}

			$compiled[] = array(
				'root'             => (string) ( $candidate['root'] ?? '' ),
				'query_set'        => (string) ( $candidate['query_set'] ?? '' ),
				'query_set_base'   => (string) ( $candidate['query_set_base'] ?? '' ),
				'window'           => (string) ( $candidate['query_set_window'] ?? '' ),
				'source'           => (string) ( $candidate['source'] ?? '' ),
				'lane'             => (string) ( $candidate['lane'] ?? '' ),
				'source_profile'   => (string) ( $candidate['source_profile'] ?? $diagnostics[0]['source_profile'] ?? '' ),
				'eligible'         => ! empty( $candidate['eligible'] ),
				'skip_reasons'     => (array) ( $candidate['skip_reasons'] ?? array() ),
				'params'           => $params,
				'query'            => (string) ( $patch['query'] ?? $params['query'] ?? '' ),
				'queue_patch'      => $patch,
				'diagnostic_count' => count( $diagnostics ),
			);
		}

		return array(
			'success'        => empty( $errors ),
			'root'           => (string) ( $brain['root'] ?? '' ),
			'agent'          => (string) ( $brain['agent'] ?? '' ),
			'query_sets'     => count( $query_sets ),
			'compiled_count' => count( $compiled ),
			'error_count'    => count( $errors ),
			'warning_count'  => count( $warnings ),
			'summary'        => array(
				'query_sets'       => count( $query_sets ),
				'source_lanes'     => count( $source_lanes ),
				'compiled_windows' => count( $compiled ),
				'errors'           => count( $errors ),
				'warnings'         => count( $warnings ),
			),
			'diagnostics'    => array_merge( $errors, $warnings ),
			'errors'         => $errors,
			'warnings'       => $warnings,
			'compiled'       => $compiled,
			'plan_summary'   => self::progress_summary( $plan ),
		);
	}

	/**
	 * Build one validation diagnostic with common brain/query coordinates.
	 *
	 * @return array<string,mixed>
	 */
	private static function validation_diagnostic( string $rule, array $item, array $extra = array() ): array {
		return array_merge(
			array(
				'severity'       => (string) ( $extra['severity'] ?? ( 'warning' === $rule ? 'warning' : 'error' ) ),
				'code'           => $rule,
				'rule'           => $rule,
				'root'           => (string) ( $item['root'] ?? '' ),
				'query_set'      => (string) ( $item['query_set'] ?? $item['slug'] ?? '' ),
				'query_set_base' => (string) ( $item['query_set_base'] ?? $item['slug'] ?? '' ),
				'window'         => (string) ( $item['query_set_window'] ?? '' ),
				'source'         => (string) ( $item['source'] ?? '' ),
				'lane'           => (string) ( $item['lane'] ?? $item['source'] ?? '' ),
				'provider'       => (string) ( $item['provider'] ?? '' ),
				'source_profile' => (string) ( $item['source_profile'] ?? '' ),
			),
			$extra
		);
	}

	/**
	 * Return optional MCP server configs for validation.
	 *
	 * @return array<string,array<string,mixed>>|null
	 */
	private static function validation_mcp_server_configs( array $brain ): ?array {
		$agent = (string) ( $brain['agent'] ?? '' );
		if ( class_exists( 'Intelligence_Context_Client' ) ) {
			return Intelligence_Context_Client::all_server_configs( $agent );
		}

		return null;
	}

	/**
	 * Validate declared MCP provider/tool names when discovery metadata is available.
	 *
	 * @return array<string,mixed>
	 */
	private static function validation_mcp_binding_error( array $brain, array $query_set, array $source_lane, array $queue_patch, ?array $mcp_servers ): array {
		$server = (string) ( $queue_patch['mcp_server'] ?? $queue_patch['server_key'] ?? $queue_patch['context_server'] ?? $queue_patch['context_server_key'] ?? $source_lane['mcp_server'] ?? '' );
		if ( '' === $server || ! is_array( $mcp_servers ) || ! isset( $mcp_servers[ $server ] ) ) {
			return array();
		}

		$discovery = (array) ( $mcp_servers[ $server ]['discovery'] ?? array() );
		$provider  = (string) ( $queue_patch['provider'] ?? $source_lane['provider'] ?? '' );
		$providers = array_values( array_filter( array_map( 'strval', (array) ( $discovery['providers'] ?? array() ) ) ) );
		if ( '' !== $provider && ! empty( $providers ) && ! in_array( $provider, $providers, true ) ) {
			return self::validation_diagnostic(
				'mcp_provider_not_available',
				$query_set,
				array(
					'mcp_server'          => $server,
					'provider'            => $provider,
					'available_providers' => $providers,
				)
			);
		}

		$tool  = (string) ( $queue_patch['tool'] ?? $query_set['tool'] ?? '' );
		$tools = self::validation_discovered_tool_names( $discovery );
		if ( '' !== $tool && ! empty( $tools ) && ! in_array( $tool, $tools, true ) ) {
			return self::validation_diagnostic(
				'mcp_tool_not_available',
				$query_set,
				array(
					'mcp_server'      => $server,
					'tool'            => $tool,
					'available_tools' => $tools,
				)
			);
		}

		unset( $brain );
		return array();
	}

	/**
	 * Normalize optional discovered MCP tool names.
	 *
	 * @return array<int,string>
	 */
	private static function validation_discovered_tool_names( array $discovery ): array {
		$tools = array();
		foreach ( (array) ( $discovery['tools'] ?? array() ) as $tool ) {
			if ( is_array( $tool ) ) {
				$tool = $tool['name'] ?? '';
			} elseif ( is_object( $tool ) ) {
				$tool = $tool->name ?? '';
			}

			$tool = trim( (string) $tool );
			if ( '' !== $tool ) {
				$tools[] = $tool;
			}
		}

		return array_values( array_unique( $tools ) );
	}

	/**
	 * Return a compact progress summary for a coverage plan.
	 *
	 * @param array $plan Coverage plan.
	 * @return array<string,mixed>
	 */
	public static function progress_summary( array $plan ): array {
		return array(
			'success'                 => (bool) ( $plan['success'] ?? false ),
			'root'                    => (string) ( $plan['root'] ?? '' ),
			'flow_step_id'            => (string) ( $plan['flow_step_id'] ?? '' ),
			'processed_source_type'   => (string) ( $plan['processed_source_type'] ?? '' ),
			'filters'                 => (array) ( $plan['filters'] ?? array() ),
			'candidate_count'         => (int) ( $plan['candidate_count'] ?? 0 ),
			'eligible_count'          => (int) ( $plan['eligible_count'] ?? 0 ),
			'processed_count'         => (int) ( $plan['processed_count'] ?? 0 ),
			'remaining_count'         => (int) ( $plan['remaining_count'] ?? 0 ),
			'total_count'             => (int) ( $plan['processed_count'] ?? 0 ) + (int) ( $plan['remaining_count'] ?? 0 ),
			'completion_percent'      => (float) ( $plan['completion_percent'] ?? 0.0 ),
			'completion_pct'          => (float) ( $plan['completion_percent'] ?? 0.0 ),
			'next_window'             => $plan['next_window'] ?? null,
			'oldest_remaining_window' => $plan['oldest_remaining_window'] ?? null,
			'newest_remaining_window' => $plan['newest_remaining_window'] ?? null,
			'stale_count'             => (int) ( $plan['stale_count'] ?? 0 ),
			'failed_count'            => (int) ( $plan['failed_count'] ?? 0 ),
			'window_bounds'           => (array) ( $plan['window_bounds'] ?? array() ),
			'by_source_lane'          => (array) ( $plan['by_source_lane'] ?? array() ),
		);
	}

	/**
	 * @param mixed $value Optional limit value.
	 */
	private static function optional_non_negative_int( $value ): ?int {
		if ( null === $value || '' === $value ) {
			return null;
		}

		return max( 0, (int) $value );
	}

	/**
	 * @param array<int,array<string,mixed>> $items Plan items.
	 * @return array<int,array<string,mixed>>
	 */
	private static function bounded_plan_items( array $items, ?int $limit, bool $include_queue_patch ): array {
		if ( null !== $limit ) {
			$items = array_slice( $items, 0, $limit );
		}

		if ( $include_queue_patch ) {
			return array_values( $items );
		}

		return array_values(
			array_map(
				static function ( array $item ): array {
					unset( $item['queue_patch'] );
					return $item;
				},
				$items
			)
		);
	}

	private static function completion_percent( int $processed, int $remaining ): float {
		$total = $processed + $remaining;
		if ( $total <= 0 ) {
			return 0.0;
		}

		return round( ( $processed / $total ) * 100, 2 );
	}

	/**
	 * @param array<int,array<string,mixed>> $items Plan items.
	 * @return array<string,mixed>
	 */
	private static function window_bounds( array $items ): array {
		$since = null;
		$until = null;
		$count = 0;
		foreach ( $items as $item ) {
			$window = (string) ( $item['query_set_window'] ?? '' );
			if ( '' === $window || false === strpos( $window, '..' ) ) {
				continue;
			}

			list( $window_since, $window_until ) = array_pad( explode( '..', $window, 2 ), 2, '' );
			if ( '' === $window_since || '' === $window_until ) {
				continue;
			}

			++$count;
			$since = null === $since || $window_since < $since ? $window_since : $since;
			$until = null === $until || $window_until > $until ? $window_until : $until;
		}

		return array(
			'window_count' => $count,
			'since'        => $since,
			'until'        => $until,
		);
	}

	/**
	 * @param array<int,array<string,mixed>> $selected Selected remaining plan items.
	 * @return array{next_window:?string,oldest_remaining_window:?string,newest_remaining_window:?string}
	 */
	private static function remaining_window_summary( array $selected ): array {
		$next   = null;
		$oldest = null;
		$newest = null;
		foreach ( $selected as $item ) {
			$window = (string) ( $item['query_set_window'] ?? '' );
			if ( '' === $window ) {
				continue;
			}

			$next   = null === $next ? $window : $next;
			$oldest = null === $oldest || $window < $oldest ? $window : $oldest;
			$newest = null === $newest || $window > $newest ? $window : $newest;
		}

		return array(
			'next_window'             => $next,
			'oldest_remaining_window' => $oldest,
			'newest_remaining_window' => $newest,
		);
	}

	/**
	 * Expand a query set into one or more queueable plan items.
	 *
	 * Query sets without a `backfill` contract emit one item. Query sets with
	 * date-window backfill emit one idempotent item per historical window so refill
	 * can walk all-time history and eventually settle into no-item/new-delta runs.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function expand_plan_items( array $query_set, array $readiness, array $source_lane, string $flow_step_id, string $source_type, ?object $adapter, int $max_age_days ): array {
		$windows = self::backfill_windows( (array) ( $query_set['backfill'] ?? array() ), $source_lane );
		if ( empty( $windows ) ) {
			return array( self::plan_item( $query_set, $readiness, $source_lane, $flow_step_id, $source_type, $adapter, $max_age_days ) );
		}

		$items = array();
		foreach ( $windows as $window ) {
			$windowed = self::apply_backfill_window( $query_set, $window, $source_lane );
			$items[]  = self::plan_item( $windowed, $readiness, $source_lane, $flow_step_id, $source_type, $adapter, $max_age_days );
		}

		return $items;
	}

	/**
	 * Build concrete date windows from a query-set backfill contract.
	 *
	 * Supports either explicit `windows` entries or generated windows from
	 * `start`, `end`, and `interval` (`day`, `week`, `month`, `quarter`, `year`,
	 * or an ISO-8601 DateInterval like `P1M`).
	 *
	 * @return array<int,array<string,int|string>>
	 */
	private static function backfill_windows( array $backfill, array $source_lane = array() ): array {
		if ( empty( $backfill ) ) {
			return array();
		}

		if ( isset( $backfill['windows'] ) && is_array( $backfill['windows'] ) ) {
			return self::normalize_explicit_windows( $backfill['windows'], $backfill, $source_lane );
		}

		$start = self::date_boundary( (string) ( $backfill['start'] ?? $backfill['since'] ?? '' ) );
		$end   = self::date_boundary( (string) ( $backfill['end'] ?? $backfill['until'] ?? 'today' ) );
		if ( null === $start || null === $end || $start >= $end ) {
			return array();
		}

		$interval = self::date_interval( (string) ( $backfill['interval'] ?? 'P1M' ) );
		$windows  = array();
		$current  = $start;
		$limit    = max( 1, min( 10000, (int) ( $backfill['max_windows'] ?? 10000 ) ) );
		$count    = 0;
		while ( $current < $end && $count < $limit ) {
			$next = $current->add( $interval );
			if ( $next <= $current ) {
				break;
			}
			if ( $next > $end ) {
				$next = $end;
			}
			$windows[] = self::window_record( $current, $next, $backfill, $source_lane );
			$current   = $next;
			++$count;
		}

		return self::order_backfill_windows( $windows, $backfill );
	}

	/**
	 * Normalize explicit backfill windows.
	 *
	 * @return array<int,array<string,int|string>>
	 */
	private static function normalize_explicit_windows( array $windows, array $backfill, array $source_lane = array() ): array {
		$normalized = array();
		foreach ( $windows as $window ) {
			if ( ! is_array( $window ) ) {
				continue;
			}
			$since = self::date_boundary( (string) ( $window['since'] ?? $window['start'] ?? '' ) );
			$until = self::date_boundary( (string) ( $window['until'] ?? $window['end'] ?? '' ) );
			if ( null === $since || null === $until || $since >= $until ) {
				continue;
			}
			$normalized[] = self::window_record( $since, $until, array_merge( $backfill, $window ), $source_lane );
		}

		return self::order_backfill_windows( $normalized, $backfill );
	}

	/**
	 * Apply requested refill direction and stamp a stable queue order.
	 *
	 * @return array<int,array<string,string|int>>
	 */
	private static function order_backfill_windows( array $windows, array $backfill ): array {
		$direction = Intelligence_Wiki_Roots::normalize_slug( (string) ( $backfill['direction'] ?? $backfill['order'] ?? 'oldest-first' ) );
		if ( in_array( $direction, array( 'newest-first', 'newest', 'backward', 'backwards', 'reverse', 'desc', 'descending' ), true ) ) {
			$windows = array_reverse( $windows );
		}

		foreach ( $windows as $index => &$window ) {
			$window['sequence'] = $index;
		}
		unset( $window );

		return $windows;
	}

	/**
	 * Apply a concrete backfill window to a query set queue patch/progress key.
	 */
	private static function apply_backfill_window( array $query_set, array $window, array $source_lane = array() ): array {
		$since       = (string) ( $window['since'] ?? '' );
		$until       = (string) ( $window['until'] ?? '' );
		$slug        = (string) ( $query_set['slug'] ?? '' );
		$contract    = self::backfill_window_contract( $query_set, $source_lane );
		$since_param = (string) ( $contract['since_param'] ?? $window['since_param'] ?? 'since' );
		$until_param = (string) ( $contract['until_param'] ?? $window['until_param'] ?? 'until' );

		$query_set['queue_patch']           = (array) ( $query_set['queue_patch'] ?? array() );
		$query_set['queue_patch']['params'] = isset( $query_set['queue_patch']['params'] ) && is_array( $query_set['queue_patch']['params'] ) ? $query_set['queue_patch']['params'] : array();

		if ( self::has_query_operator_window( $contract ) ) {
			$query_set['queue_patch'] = self::apply_query_operator_backfill_window( $query_set['queue_patch'], $since, $until, $contract );
		} elseif ( self::has_query_range_window( $contract ) ) {
			$query_set['queue_patch'] = self::apply_query_range_backfill_window( $query_set['queue_patch'], $since, $until, $contract );
		} else {
			if ( 'since' !== $since_param ) {
				unset( $query_set['queue_patch']['since'], $query_set['queue_patch']['params']['since'] );
			}
			if ( 'until' !== $until_param ) {
				unset( $query_set['queue_patch']['until'], $query_set['queue_patch']['params']['until'] );
			}
			$query_set['queue_patch'][ $since_param ]           = $since;
			$query_set['queue_patch'][ $until_param ]           = $until;
			$query_set['queue_patch']['params'][ $since_param ] = $since;
			$query_set['queue_patch']['params'][ $until_param ] = $until;
		}

		$query_set['queue_patch'] = self::apply_source_profile_fetch_contract( $query_set['queue_patch'], $contract );

		$contract_errors = self::source_contract_errors( $query_set, $source_lane, $query_set['queue_patch'], $contract );
		if ( ! empty( $contract_errors ) ) {
			$query_set['source_contract_errors'] = $contract_errors;
		}

		$query_set['queue_patch']['brain_backfill_window'] = (string) ( $window['key'] ?? $since . '..' . $until );
		$query_set['query_set_base']                       = $slug;
		$query_set['query_set_window']                     = (string) ( $window['key'] ?? $since . '..' . $until );
		$query_set['source_profile']                       = (string) ( $contract['source_profile'] ?? $query_set['source_profile'] ?? $source_lane['source_profile'] ?? '' );
		$query_set['backfill_sequence']                    = (int) ( $window['sequence'] ?? 0 );
		$query_set['state_key']                            = (string) ( $query_set['state_key'] ?? 'wiki_brain_query:' . (string) ( $query_set['root'] ?? '' ) . ':' . $slug ) . ':window:' . (string) $query_set['query_set_window'];

		return $query_set;
	}

	/**
	 * Apply profile-owned fetch routing to a generated queue patch.
	 */
	private static function apply_source_profile_fetch_contract( array $queue_patch, array $contract ): array {
		foreach ( array( 'server', 'provider', 'tool' ) as $key ) {
			$value = trim( (string) ( $contract[ $key ] ?? '' ) );
			if ( '' !== $value ) {
				$queue_patch[ $key ] = $value;
			}
		}

		return $queue_patch;
	}

	/**
	 * Merge generic source profile and date-window transport metadata.
	 *
	 * Intelligence core owns the mechanical window compiler/validator, not
	 * provider-specific semantics. Bundles/source lanes can reference a registered
	 * source profile and override the generic contract through capabilities.
	 */
	private static function backfill_window_contract( array $query_set, array $source_lane ): array {
		$lane_capabilities  = isset( $source_lane['capabilities'] ) && is_array( $source_lane['capabilities'] ) ? $source_lane['capabilities'] : array();
		$query_capabilities = isset( $query_set['capabilities'] ) && is_array( $query_set['capabilities'] ) ? $query_set['capabilities'] : array();
		$backfill           = isset( $query_set['backfill'] ) && is_array( $query_set['backfill'] ) ? $query_set['backfill'] : array();
		$profile            = self::source_profile_contract( $query_set, $source_lane );

		return array_merge( $profile, $lane_capabilities, $query_capabilities, $backfill );
	}

	/**
	 * Return a generic source-profile contract referenced by a query set/lane.
	 *
	 * @return array<string,mixed>
	 */
	private static function source_profile_contract( array $query_set, array $source_lane ): array {
		$profile_slug = trim( (string) ( $query_set['source_profile'] ?? '' ) );
		if ( '' === $profile_slug ) {
			$profile_slug = trim( (string) ( $source_lane['source_profile'] ?? '' ) );
		}
		if ( '' === $profile_slug ) {
			return array();
		}

		$profiles = self::source_profiles();
		$profile  = $profiles[ $profile_slug ] ?? array();
		if ( empty( $profile ) ) {
			return array( 'source_profile' => $profile_slug );
		}

		$contract = isset( $profile['contract'] ) && is_array( $profile['contract'] ) ? $profile['contract'] : $profile;
		if ( isset( $contract['window'] ) && is_array( $contract['window'] ) ) {
			$contract = array_merge( $contract['window'], $contract );
		}
		if ( 'query_range_qualifier' === (string) ( $contract['transport'] ?? '' ) && empty( $contract['query_range_operator'] ) && ! empty( $contract['qualifier'] ) ) {
			$contract['query_range_operator'] = (string) $contract['qualifier'];
		}

		$contract['source_profile'] = $profile_slug;

		return $contract;
	}

	/**
	 * Return registered source profiles.
	 *
	 * Private providers register concrete profiles through this filter; core only
	 * consumes the generic contract shape.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	public static function source_profiles(): array {
		$profiles = array();
		if ( function_exists( 'apply_filters' ) ) {
			$profiles = apply_filters( 'intelligence_wiki_brain_source_profiles', $profiles );
		}

		return is_array( $profiles ) ? $profiles : array();
	}

	/**
	 * Whether a source declares date bounds as separate query operators.
	 */
	private static function has_query_operator_window( array $contract ): bool {
		return '' !== trim( (string) ( $contract['query_since_operator'] ?? '' ) )
			&& '' !== trim( (string) ( $contract['query_until_operator'] ?? '' ) );
	}

	/**
	 * Whether a source declares date bounds as one query range qualifier.
	 */
	private static function has_query_range_window( array $contract ): bool {
		return '' !== trim( (string) ( $contract['query_range_operator'] ?? '' ) );
	}

	/**
	 * Apply a date window using generic query operators such as `after`/`before`.
	 */
	private static function apply_query_operator_backfill_window( array $queue_patch, string $since, string $until, array $contract ): array {
		$params         = isset( $queue_patch['params'] ) && is_array( $queue_patch['params'] ) ? $queue_patch['params'] : array();
		$since_operator = trim( (string) ( $contract['query_since_operator'] ?? '' ) );
		$until_operator = trim( (string) ( $contract['query_until_operator'] ?? '' ) );
		$query          = trim( (string) ( $params['query'] ?? $queue_patch['query'] ?? '' ) );
		$query          = self::strip_query_operators( $query, array( $since_operator, $until_operator ) );
		$query          = trim( $query . ' ' . $since_operator . ':' . $since . ' ' . $until_operator . ':' . $until );

		self::unset_param_keys( $params, self::window_param_keys( $contract ) );
		$params['query'] = $query;
		$params          = self::apply_horizon_param( $params, $since, $contract );

		$queue_patch['query']  = $query;
		$queue_patch['params'] = $params;

		return $queue_patch;
	}

	/**
	 * Apply a date window using a generic query range qualifier such as `created`.
	 */
	private static function apply_query_range_backfill_window( array $queue_patch, string $since, string $until, array $contract ): array {
		$params   = isset( $queue_patch['params'] ) && is_array( $queue_patch['params'] ) ? $queue_patch['params'] : array();
		$operator = trim( (string) ( $contract['query_range_operator'] ?? '' ) );
		$query    = trim( (string) ( $params['query'] ?? $queue_patch['query'] ?? '' ) );
		$query    = self::strip_query_operators( $query, array( $operator ) );
		$query    = trim( $query . ' ' . $operator . ':' . $since . '..' . $until );

		self::unset_param_keys( $params, self::window_param_keys( $contract ) );
		$params['query'] = $query;

		$queue_patch['query']  = $query;
		$queue_patch['params'] = $params;
		self::unset_param_keys( $queue_patch, self::window_param_keys( $contract ) );

		return $queue_patch;
	}

	/**
	 * Parameter keys that carry date-window bounds for a source contract.
	 *
	 * @return array<int,string>
	 */
	private static function window_param_keys( array $contract ): array {
		$keys = array(
			(string) ( $contract['since_param'] ?? 'since' ),
			(string) ( $contract['until_param'] ?? 'until' ),
		);
		foreach ( (array) ( $contract['remove_params'] ?? array() ) as $key ) {
			$keys[] = (string) $key;
		}

		return array_values( array_filter( array_unique( $keys ) ) );
	}

	/**
	 * Remove keys from an array in-place.
	 *
	 * @param array<string,mixed> $params Array to mutate.
	 * @param array<int,string>   $keys   Keys to remove.
	 */
	private static function unset_param_keys( array &$params, array $keys ): void {
		foreach ( $keys as $key ) {
			unset( $params[ $key ] );
		}
	}

	/**
	 * Remove existing query operators before applying a deterministic window.
	 *
	 * @param array<int,string> $operators Query operator names without trailing colon.
	 */
	private static function strip_query_operators( string $query, array $operators ): string {
		$operators = array_values( array_filter( array_map( 'strval', $operators ) ) );
		if ( empty( $operators ) ) {
			return trim( $query );
		}

		$pattern = '/\b(?:' . implode( '|', array_map( 'preg_quote', $operators ) ) . '):\S+/i';
		$query   = (string) preg_replace( $pattern, '', $query );
		$query   = (string) preg_replace( '/\s+/', ' ', $query );

		return trim( $query );
	}

	/**
	 * Apply an optional generic horizon param for sources with recent defaults.
	 *
	 * @param array<string,mixed> $params Existing tool params.
	 * @return array<string,mixed>
	 */
	private static function apply_horizon_param( array $params, string $since, array $contract ): array {
		$param = trim( (string) ( $contract['horizon_param'] ?? '' ) );
		if ( '' === $param ) {
			return $params;
		}

		$mode   = str_replace( '-', '_', Intelligence_Wiki_Roots::normalize_slug( (string) ( $contract['horizon_mode'] ?? 'days_since' ) ) );
		$offset = (int) ( $contract['horizon_offset'] ?? 1 );
		if ( 'days_since' === $mode ) {
			$params[ $param ] = max( 1, self::days_since( $since ) + $offset );
		}

		return $params;
	}

	/**
	 * Validate the compiled window transport contract before queue execution.
	 *
	 * @return array<int,array<string,mixed>>
	 */
	private static function source_contract_errors( array $query_set, array $source_lane, array $queue_patch, array $contract ): array {
		$errors = array();
		$params = isset( $queue_patch['params'] ) && is_array( $queue_patch['params'] ) ? $queue_patch['params'] : array();
		$param  = trim( (string) ( $contract['horizon_param'] ?? '' ) );

		if ( '' !== $param && self::has_query_operator_window( $contract ) && ! empty( $contract['horizon_conflicts_with_query_window'] ) && array_key_exists( $param, $params ) ) {
			$errors[] = self::source_contract_error( 'horizon_param_conflicts_with_query_window', $query_set, $source_lane, $contract, array( 'param' => $param ) );
		}

		$max = isset( $contract['horizon_max_days'] ) && is_numeric( $contract['horizon_max_days'] ) ? (int) $contract['horizon_max_days'] : null;
		if ( '' !== $param && null !== $max && isset( $params[ $param ] ) && is_numeric( $params[ $param ] ) && (int) $params[ $param ] > $max ) {
			$errors[] = self::source_contract_error(
				'horizon_param_exceeds_max',
				$query_set,
				$source_lane,
				$contract,
				array(
					'param' => $param,
					'value' => (int) $params[ $param ],
					'max'   => $max,
				)
			);
		}

		return $errors;
	}

	/**
	 * Build a source-contract diagnostic envelope.
	 *
	 * @return array<string,mixed>
	 */
	private static function source_contract_error( string $rule, array $query_set, array $source_lane, array $contract, array $extra = array() ): array {
		return array_merge(
			array(
				'rule'           => $rule,
				'root'           => (string) ( $query_set['root'] ?? '' ),
				'query_set'      => (string) ( $query_set['slug'] ?? '' ),
				'source'         => (string) ( $query_set['source'] ?? '' ),
				'lane'           => (string) ( $query_set['lane'] ?? $query_set['source'] ?? '' ),
				'source_lane'    => (string) ( $query_set['source'] ?? '' ),
				'provider'       => (string) ( $source_lane['provider'] ?? '' ),
				'source_profile' => (string) ( $contract['source_profile'] ?? '' ),
			),
			$extra
		);
	}

	/**
	 * Days from a historical date to today, used to defeat recent-only defaults.
	 */
	private static function days_since( string $date ): int {
		try {
			$since = new DateTimeImmutable( $date );
			$today = new DateTimeImmutable( gmdate( 'Y-m-d' ) );
			return max( 0, (int) $since->diff( $today )->format( '%r%a' ) );
		} catch ( Exception $e ) {
			unset( $e );
			return 0;
		}
	}

	/**
	 * Build a normalized window metadata record.
	 */
	private static function window_record( DateTimeImmutable $since, DateTimeImmutable $until, array $backfill, array $source_lane = array() ): array {
		$since_value = $since->format( 'Y-m-d' );
		$until_value = $until->format( 'Y-m-d' );
		$params      = self::backfill_param_names( $backfill, $source_lane );

		return array(
			'since'       => $since_value,
			'until'       => $until_value,
			'key'         => $since_value . '..' . $until_value,
			'since_param' => $params['since'],
			'until_param' => $params['until'],
		);
	}

	/**
	 * Resolve provider/lane-specific date parameter names for generic sources.
	 *
	 * @return array{since:string,until:string}
	 */
	private static function backfill_param_names( array $backfill, array $source_lane ): array {
		$capabilities = isset( $source_lane['capabilities'] ) && is_array( $source_lane['capabilities'] ) ? $source_lane['capabilities'] : array();

		return array(
			'since' => (string) ( $backfill['since_param'] ?? $capabilities['since_param'] ?? 'since' ),
			'until' => (string) ( $backfill['until_param'] ?? $capabilities['until_param'] ?? 'until' ),
		);
	}

	/**
	 * Parse a date boundary used by backfill windows.
	 */
	private static function date_boundary( string $value ): ?DateTimeImmutable {
		$value = trim( strtolower( $value ) );
		if ( '' === $value ) {
			return null;
		}
		if ( in_array( $value, array( 'now', 'today' ), true ) ) {
			return new DateTimeImmutable( gmdate( 'Y-m-d' ) );
		}

		try {
			return new DateTimeImmutable( $value );
		} catch ( Exception $e ) {
			unset( $e );
			return null;
		}
	}

	/**
	 * Parse a date window interval.
	 */
	private static function date_interval( string $value ): DateInterval {
		$value   = trim( strtolower( $value ) );
		$aliases = array(
			'day'     => 'P1D',
			'daily'   => 'P1D',
			'week'    => 'P1W',
			'weekly'  => 'P1W',
			'month'   => 'P1M',
			'monthly' => 'P1M',
			'quarter' => 'P3M',
			'year'    => 'P1Y',
			'yearly'  => 'P1Y',
		);
		$value   = $aliases[ $value ] ?? strtoupper( '' !== $value ? $value : 'P1M' );

		try {
			return new DateInterval( $value );
		} catch ( Exception $e ) {
			unset( $e );
			return new DateInterval( 'P1M' );
		}
	}

	/**
	 * Whether a query set is inside the requested planner lane/topic scope.
	 */
	private static function matches_filters( array $query_set, string $topic, string $source, string $lane ): bool {
		if ( '' !== $topic && (string) ( $query_set['topic'] ?? '' ) !== $topic ) {
			return false;
		}
		if ( '' !== $source && (string) ( $query_set['source'] ?? '' ) !== $source ) {
			return false;
		}
		if ( '' !== $lane && (string) ( $query_set['lane'] ?? $query_set['source'] ?? '' ) !== $lane ) {
			return false;
		}

		return true;
	}

	/**
	 * Mark a planned query set as queued in durable Data Machine tracked-item state.
	 *
	 * @param array       $item    Planned item.
	 * @param object|null $adapter Optional coverage-state adapter for tests.
	 */
	public static function mark_queued( array $item, ?object $adapter = null ): bool {
		$flow_step_id    = (string) ( $item['flow_step_id'] ?? '' );
		$source_type     = (string) ( $item['processed_source_type'] ?? self::PROCESSED_SOURCE_TYPE );
		$item_identifier = (string) ( $item['progress_key'] ?? '' );
		if ( '' === $flow_step_id || '' === $item_identifier ) {
			return false;
		}

		if ( self::upsert_tracked_item( $item, 'queued', $adapter ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Build a single query-set plan item.
	 *
	 * @param array       $query_set      Normalized query set.
	 * @param array       $readiness      Coverage readiness record.
	 * @param array       $source_lane    Source lane metadata.
	 * @param string      $flow_step_id   Data Machine processed-item flow step id.
	 * @param string      $source_type    Data Machine processed-item source type.
	 * @param object|null $adapter        Optional processed-item adapter.
	 * @param int         $max_age_days   Optional stale threshold.
	 * @return array<string,mixed>
	 */
	private static function plan_item( array $query_set, array $readiness, array $source_lane, string $flow_step_id, string $source_type, ?object $adapter, int $max_age_days ): array {
		$slug            = (string) ( $query_set['slug'] ?? '' );
		$status          = (string) ( $query_set['status'] ?? 'active' );
		$lane_status     = (string) ( $source_lane['status'] ?? 'active' );
		$progress_key    = (string) ( $query_set['state_key'] ?? '' );
		$tracked_item    = self::tracked_item( $query_set, $flow_step_id, $source_type, $progress_key, $adapter );
		$tracked_at      = self::tracked_item_timestamp( $tracked_item );
		$is_processed    = self::tracked_item_blocks_refill( $tracked_item );
		$day_seconds     = defined( 'DAY_IN_SECONDS' ) ? DAY_IN_SECONDS : 86400;
		$is_stale        = $is_processed && $max_age_days > 0 && null !== $tracked_at && $tracked_at < ( time() - ( $max_age_days * $day_seconds ) );
		$queueable       = (bool) ( $readiness['queueable'] ?? ! empty( $query_set['queue_patch'] ) );
		$bounded         = (bool) ( $readiness['bounded'] ?? false );
		$queue_patch     = (array) ( $query_set['queue_patch'] ?? array() );
		$contract_errors = (array) ( $query_set['source_contract_errors'] ?? array() );
		$reasons         = array();

		if ( ! empty( $source_lane['provider'] ) && ! isset( $queue_patch['provider'] ) ) {
			$queue_patch['provider'] = (string) $source_lane['provider'];
		}
		if ( ! empty( $query_set['query_set_window'] ) ) {
			$queue_patch['brain_backfill_progress_scope'] = $flow_step_id;
		}

		if ( empty( $query_set['enabled'] ) ) {
			$reasons[] = 'query_set_disabled';
		}
		if ( 'active' !== $status ) {
			$reasons[] = 'query_set_' . $status;
		}
		if ( 'active' !== $lane_status ) {
			$reasons[] = 'source_lane_' . $lane_status;
		}
		if ( ! $queueable ) {
			$reasons[] = 'missing_queue_patch';
		}
		if ( ! $bounded ) {
			$reasons[] = 'unbounded_fetch';
		}
		if ( $is_processed && ! $is_stale ) {
			$reasons[] = 'already_processed';
		}
		if ( ! empty( $contract_errors ) ) {
			$reasons[] = 'source_contract_invalid';
		}

		return array(
			'root'                   => (string) ( $query_set['root'] ?? '' ),
			'query_set'              => $slug,
			'query_set_base'         => (string) ( $query_set['query_set_base'] ?? $slug ),
			'query_set_window'       => (string) ( $query_set['query_set_window'] ?? '' ),
			'backfill_sequence'      => (int) ( $query_set['backfill_sequence'] ?? PHP_INT_MAX ),
			'topic'                  => (string) ( $query_set['topic'] ?? '' ),
			'source'                 => (string) ( $query_set['source'] ?? '' ),
			'lane'                   => (string) ( $query_set['lane'] ?? $query_set['source'] ?? '' ),
			'status'                 => $status,
			'source_lane_status'     => $lane_status,
			'priority'               => (int) ( $query_set['priority'] ?? 50 ),
			'source_profile'         => (string) ( $query_set['source_profile'] ?? $source_lane['source_profile'] ?? '' ),
			'queueable'              => $queueable,
			'bounded'                => $bounded,
			'processed'              => $is_processed,
			'stale'                  => $is_stale,
			'failed'                 => false,
			'tracked_state'          => (string) ( $tracked_item['state'] ?? '' ),
			'tracked_at'             => $tracked_at,
			'processed_at'           => $tracked_at,
			'progress_key'           => $progress_key,
			'flow_step_id'           => $flow_step_id,
			'processed_source_type'  => $source_type,
			'queue_patch'            => $queue_patch,
			'source_contract_errors' => $contract_errors,
			'coverage'               => (array) ( $readiness['coverage'] ?? array() ),
			'scope'                  => (array) ( $query_set['scope'] ?? array() ),
			'warnings'               => (array) ( $readiness['warnings'] ?? array() ),
			'eligible'               => empty( $reasons ),
			'skip_reasons'           => $reasons,
		);
	}

	/**
	 * Read durable tracked-item state for a planned coverage item.
	 */
	private static function tracked_item( array $query_set, string $flow_step_id, string $source_type, string $progress_key, ?object $adapter ): ?array {
		$item = self::tracked_item_payload(
			array(
				'root'                  => (string) ( $query_set['root'] ?? '' ),
				'query_set'             => (string) ( $query_set['slug'] ?? '' ),
				'query_set_base'        => (string) ( $query_set['query_set_base'] ?? $query_set['slug'] ?? '' ),
				'query_set_window'      => (string) ( $query_set['query_set_window'] ?? '' ),
				'topic'                 => (string) ( $query_set['topic'] ?? '' ),
				'source'                => (string) ( $query_set['source'] ?? '' ),
				'lane'                  => (string) ( $query_set['lane'] ?? $query_set['source'] ?? '' ),
				'progress_key'          => $progress_key,
				'flow_step_id'          => $flow_step_id,
				'processed_source_type' => $source_type,
			)
		);

		if ( empty( $item['namespace'] ) || empty( $item['item_id'] ) ) {
			return null;
		}

		if ( $adapter && method_exists( $adapter, 'tracked_item' ) ) {
			$value = $adapter->tracked_item( (string) $item['namespace'], (string) $item['item_id'], $item );
			return is_array( $value ) ? $value : null;
		}

		$tracked_items = self::tracked_items_repository();
		if ( $tracked_items && method_exists( $tracked_items, 'get' ) ) {
			$value = call_user_func( array( $tracked_items, 'get' ), (string) $item['namespace'], (string) $item['item_id'] );
			return is_array( $value ) ? $value : null;
		}

		return null;
	}

	/**
	 * Write durable tracked-item state for queued coverage/refill work.
	 */
	private static function upsert_tracked_item( array $item, string $state, ?object $adapter ): bool {
		$payload = self::tracked_item_payload( $item, $state );
		if ( empty( $payload['namespace'] ) || empty( $payload['item_id'] ) ) {
			return false;
		}

		if ( $adapter && method_exists( $adapter, 'upsert_tracked_item' ) ) {
			return (bool) $adapter->upsert_tracked_item( $payload );
		}

		$tracked_items = self::tracked_items_repository();
		if ( $tracked_items && method_exists( $tracked_items, 'upsert' ) ) {
			return is_array( call_user_func( array( $tracked_items, 'upsert' ), $payload ) );
		}

		return false;
	}

	/**
	 * Build the generic tracked-item payload consumed by Data Machine core.
	 *
	 * @param array  $item  Planned coverage item.
	 * @param string $state Optional tracked-item state.
	 * @return array<string,mixed>
	 */
	private static function tracked_item_payload( array $item, string $state = 'discovered' ): array {
		$root         = (string) ( $item['root'] ?? '' );
		$progress_key = (string) ( $item['progress_key'] ?? '' );
		if ( '' === $root || '' === $progress_key ) {
			return array();
		}

		$window = (string) ( $item['query_set_window'] ?? '' );
		return array(
			'namespace' => 'intelligence:wiki_brain:' . $root,
			'item_id'   => $progress_key,
			'item_type' => '' !== $window ? 'brain_backfill_window' : 'brain_query_set',
			'state'     => $state,
			'metadata'  => array_filter(
				array(
					'root'                  => $root,
					'query_set'             => (string) ( $item['query_set'] ?? '' ),
					'query_set_base'        => (string) ( $item['query_set_base'] ?? $item['query_set'] ?? '' ),
					'query_set_window'      => $window,
					'topic'                 => (string) ( $item['topic'] ?? '' ),
					'source'                => (string) ( $item['source'] ?? '' ),
					'lane'                  => (string) ( $item['lane'] ?? '' ),
					'flow_step_id'          => (string) ( $item['flow_step_id'] ?? '' ),
					'processed_source_type' => (string) ( $item['processed_source_type'] ?? self::PROCESSED_SOURCE_TYPE ),
				),
				static fn( string $value ): bool => '' !== $value
			),
		);
	}

	/**
	 * Whether tracked state should block another refill enqueue.
	 */
	private static function tracked_item_blocks_refill( ?array $item ): bool {
		if ( empty( $item ) ) {
			return false;
		}

		return in_array( (string) ( $item['state'] ?? '' ), array( 'queued', 'generated', 'reviewed', 'excluded' ), true );
	}

	/**
	 * Return a comparable timestamp from tracked-item state.
	 */
	private static function tracked_item_timestamp( ?array $item ): ?int {
		if ( empty( $item ) ) {
			return null;
		}

		foreach ( array( 'updated_at', 'last_seen_at', 'first_seen_at' ) as $key ) {
			$value = (string) ( $item[ $key ] ?? '' );
			if ( '' === $value ) {
				continue;
			}

			$timestamp = strtotime( $value );
			if ( false !== $timestamp ) {
				return $timestamp;
			}
		}

		return null;
	}

	/**
	 * Return the processed-item flow step ID for the plan.
	 *
	 * @param string $root    Brain root.
	 * @param array  $options Planner options.
	 */
	private static function flow_step_id( string $root, array $options ): string {
		$flow_step_id = trim( (string) ( $options['flow_step_id'] ?? '' ) );
		if ( '' !== $flow_step_id ) {
			return $flow_step_id;
		}

		return 'wiki_brain_refill:' . $root;
	}

	/**
	 * Return the Data Machine TrackedItems repository when available.
	 */
	private static function tracked_items_repository(): ?object {
		$class_name = '\\DataMachine\\Core\\Database\\TrackedItems\\TrackedItems';
		if ( ! class_exists( $class_name ) ) {
			return null;
		}

		return new $class_name();
	}

	/**
	 * Sort backfills across query sets by window first, then priority.
	 *
	 * Historical plans can contain hundreds of windows per query set. Ordering by
	 * priority first lets one high-priority query monopolize refill for years of
	 * history before adjacent lanes get the same recent-window coverage.
	 */
	private static function sort_plan_items( array $a, array $b ): int {
		$sequence = (int) ( $a['backfill_sequence'] ?? PHP_INT_MAX ) <=> (int) ( $b['backfill_sequence'] ?? PHP_INT_MAX );
		if ( 0 !== $sequence ) {
			return $sequence;
		}

		$priority = (int) ( $b['priority'] ?? 0 ) <=> (int) ( $a['priority'] ?? 0 );
		if ( 0 !== $priority ) {
			return $priority;
		}

		return strcmp( (string) ( $a['query_set'] ?? '' ), (string) ( $b['query_set'] ?? '' ) );
	}

	/**
	 * Encode JSON in WordPress and host-smoke contexts.
	 *
	 * @param mixed $value Value to encode.
	 * @return string|false
	 */
	private static function json_encode( $value ) {
		if ( function_exists( 'wp_json_encode' ) ) {
			return wp_json_encode( $value );
		}

		return json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Host smoke runs without WordPress loaded.
	}
}
