<?php
/**
 * Wiki brain product abstraction.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-intelligence-wiki-roots.php';
require_once __DIR__ . '/class-intelligence-wiki-brain-normalizer.php';

/**
 * Filter-backed registry for generated domain wiki brains.
 */

class Intelligence_Wiki_Brains {

	/**
	 * Canonical workflow families every brain bundle must keep separate.
	 */
	private const REQUIRED_WORKFLOW_MODES = array( 'generate', 'graph', 'maintain' );

	/**
	 * Core brain templates keyed by root slug.
	 *
	 * Domain brains are bundled through the `intelligence_wiki_brains` filter,
	 * not hardcoded into the generic registry.
	 *
	 * @return array<string,array>
	 */
	public static function defaults(): array {
		return array();
	}

	/**
	 * Return all configured brains after filtering and normalization.
	 *
	 * @return array<string,array>
	 */
	public static function all(): array {
		/**
		 * Filter wiki brain definitions.
		 *
		 * Brain definitions are keyed by root slug and describe one domain agent,
		 * its root scope, workflow modes, and source coverage query sets.
		 *
		 * @param array<string,array> $brains Brain definitions keyed by root slug.
		 */
		/** @var mixed $filtered_brains */
		$filtered_brains = apply_filters( 'intelligence_wiki_brains', self::defaults() );
		if ( ! is_array( $filtered_brains ) ) {
			$filtered_brains = array();
		}

		$normalized = array();
		foreach ( $filtered_brains as $key => $brain ) {
			if ( ! is_array( $brain ) ) {
				continue;
			}

			$root = Intelligence_Wiki_Roots::normalize_slug( (string) ( $brain['root'] ?? $brain['slug'] ?? $key ) );
			if ( '' === $root ) {
				continue;
			}

			$normalized[ $root ] = Intelligence_Wiki_Brain_Normalizer::normalize( $root, $brain );
		}

		return $normalized;
	}

	/**
	 * Return one brain by root slug.
	 *
	 * @param string $root Root slug.
	 * @return array|null
	 */
	public static function get( string $root ): ?array {
		$root   = Intelligence_Wiki_Roots::normalize_slug( $root );
		$brains = self::all();

		return $brains[ $root ] ?? null;
	}

	/**
	 * Public navigation fields of one normalized brain definition.
	 *
	 * Shared by brain navigation and public retrieval surfaces. Workflow,
	 * pipeline, agent, graph, and source coverage configuration are left out.
	 *
	 * @param array $brain Normalized brain definition.
	 * @return array{slug:string,root:string,display_title:string,description:string,bundle_version:string,root_meta:array}
	 */
	public static function public_fields( array $brain ): array {
		$root      = sanitize_title( (string) ( $brain['root'] ?? $brain['slug'] ?? '' ) );
		$root_meta = is_array( $brain['root_meta'] ?? null ) ? $brain['root_meta'] : array();

		$description = trim( (string) ( $brain['description'] ?? '' ) );
		if ( '' === $description ) {
			$description = trim( (string) ( $root_meta['description'] ?? '' ) );
		}

		return array(
			'slug'           => sanitize_title( (string) ( $brain['slug'] ?? $root ) ),
			'root'           => $root,
			'display_title'  => trim( (string) ( $brain['display_title'] ?? ( $root_meta['display_title'] ?? $root ) ) ),
			'description'    => $description,
			'bundle_version' => trim( (string) ( $brain['bundle_version'] ?? '' ) ),
			'root_meta'      => $root_meta,
		);
	}

	/**
	 * Brain definition for a read response, projected for the current principal.
	 *
	 * Principals holding the Intelligence read capability receive the full
	 * normalized definition; everyone else receives only {@see public_fields()}.
	 *
	 * @param string $root Root slug.
	 * @return array|null
	 */
	public static function for_response( string $root ): ?array {
		$brain = self::get( $root );
		if ( null === $brain || Intelligence_Capabilities::can_read() ) {
			return $brain;
		}

		return self::public_fields( $brain );
	}

	/**
	 * Return a status envelope for a root brain.
	 *
	 * @param string $root Root slug.
	 * @return array{success:bool,message:string,brain?:array,coverage?:array,workflows?:array}
	 */
	public static function status( string $root ): array {
		$brain = self::get( $root );
		if ( ! $brain ) {
			return array(
				'success' => false,
				'message' => 'Wiki brain not found for root: ' . Intelligence_Wiki_Roots::normalize_slug( $root ),
			);
		}

		return array(
			'success'   => true,
			'message'   => 'Wiki brain found.',
			'brain'     => $brain,
			'workflows' => $brain['workflows'],
			'contracts' => self::workflow_contracts_for_brain( $brain ),
			'coverage'  => self::coverage_status( $brain ),
		);
	}

	/**
	 * Return the workflow contract report for one brain root.
	 *
	 * @param string $root Root slug.
	 * @return array<string,mixed>
	 */
	public static function workflow_contracts( string $root ): array {
		$brain = self::get( $root );
		if ( ! $brain ) {
			return array(
				'success' => false,
				'message' => 'Wiki brain not found for root: ' . Intelligence_Wiki_Roots::normalize_slug( $root ),
			);
		}

		return self::workflow_contracts_for_brain( $brain );
	}

	/**
	 * Return a bounded source-coverage refill plan for a brain root.
	 *
	 * @param string      $root    Root slug.
	 * @param array       $options Planner options.
	 * @param object|null $adapter Optional processed-item adapter for tests.
	 * @return array<string,mixed>
	 */
	public static function coverage_plan( string $root, array $options = array(), ?object $adapter = null ): array {
		$brain = self::get( $root );
		if ( ! $brain ) {
			return array(
				'success' => false,
				'message' => 'Wiki brain not found for root: ' . Intelligence_Wiki_Roots::normalize_slug( $root ),
			);
		}

		if ( ! class_exists( 'Intelligence_Wiki_Brain_Coverage_Planner' ) ) {
			require_once __DIR__ . '/class-intelligence-wiki-brain-coverage-planner.php';
		}

		return Intelligence_Wiki_Brain_Coverage_Planner::plan( $brain, $options, $adapter );
	}

	/**
	 * Validate compiled source-window queue patches for one brain or every brain.
	 *
	 * @param string $root    Root slug, or `all` for every configured root.
	 * @param array  $options Validation options.
	 * @return array<string,mixed>
	 */
	public static function validate_source_windows( string $root = 'all', array $options = array() ): array {
		if ( ! class_exists( 'Intelligence_Wiki_Brain_Coverage_Planner' ) ) {
			require_once __DIR__ . '/class-intelligence-wiki-brain-coverage-planner.php';
		}

		$root   = Intelligence_Wiki_Roots::normalize_slug( $root );
		$brains = self::all();
		if ( '' === $root || 'all' === $root ) {
			$selected = $brains;
		} elseif ( isset( $brains[ $root ] ) ) {
			$report            = Intelligence_Wiki_Brain_Coverage_Planner::validate_source_windows( $brains[ $root ], $options );
			$report['message'] = empty( $report['error_count'] ) ? 'Brain source window validation passed.' : 'Brain source window validation failed.';
			return $report;
		} else {
			return array(
				'success' => false,
				'root'    => $root,
				'message' => 'Wiki brain not found for root: ' . $root,
			);
		}

		$reports       = array();
		$error_count   = 0;
		$warning_count = 0;
		$compiled      = 0;
		foreach ( $selected as $brain_root => $brain ) {
			$report                 = Intelligence_Wiki_Brain_Coverage_Planner::validate_source_windows( $brain, $options );
			$reports[ $brain_root ] = $report;
			$error_count           += (int) ( $report['error_count'] ?? 0 );
			$warning_count         += (int) ( $report['warning_count'] ?? 0 );
			$compiled              += (int) ( $report['compiled_count'] ?? 0 );
		}

		return array(
			'success'        => 0 === $error_count,
			'root'           => $root,
			'brain_count'    => count( $reports ),
			'compiled_count' => $compiled,
			'error_count'    => $error_count,
			'warning_count'  => $warning_count,
			'brains'         => $reports,
			'message'        => 0 === $error_count ? 'Brain source window validation passed.' : 'Brain source window validation failed.',
		);
	}

	/**
	 * Return a preview of brain agent ownership state.
	 *
	 * This is intentionally read-only. Installing missing agent identities belongs
	 * to Data Machine's package-backed `wp datamachine agents install` surface.
	 *
	 * @param object|null $adapter Optional agent lookup adapter for tests.
	 * @return array<string,mixed>
	 */
	public static function agent_ownership_report( ?object $adapter = null ): array {
		$brains = self::all();
		$agents = array();
		$counts = array(
			'total'     => 0,
			'installed' => 0,
			'missing'   => 0,
		);

		foreach ( $brains as $brain ) {
			$agent_slug = (string) ( $brain['agent'] ?? '' );
			if ( '' === $agent_slug ) {
				continue;
			}

			$existing = self::lookup_agent_by_slug( $agent_slug, $adapter );
			$status   = $existing ? 'installed' : 'missing';

			++$counts['total'];
			++$counts[ $status ];

			$agents[] = array(
				'root'             => (string) ( $brain['root'] ?? '' ),
				'agent_slug'       => $agent_slug,
				'agent_name'       => self::brain_agent_name( $brain ),
				'status'           => $status,
				'agent_id'         => $existing ? (int) ( $existing['agent_id'] ?? 0 ) : null,
				'bundle_path'      => self::brain_bundle_path( $agent_slug ),
				'bundle_available' => self::brain_bundle_available( $agent_slug ),
				'install_command'  => self::brain_install_command( $agent_slug ),
				'workflow_modes'   => array_keys( (array) ( $brain['workflows'] ?? array() ) ),
			);
		}

		return array(
			'success'          => true,
			'message'          => 'Brain agent ownership report generated.',
			'counts'           => $counts,
			'agents'           => $agents,
			'install_guidance' => 'Install brain bundles with `wp datamachine agents install <bundle-path-or-url> --owner=<user> --yes`. Intelligence core ships no agent bundles; companion plugins or remote bundle URLs provide package artifacts. Once installed, brain agents are discovered automatically from their agent config.',
		);
	}

	/**
	 * Build source coverage status from normalized query sets.
	 *
	 * @param array $brain Normalized brain definition.
	 * @return array<string,mixed>
	 */
	public static function coverage_status( array $brain ): array {
		$coverage     = (array) ( $brain['source_coverage'] ?? array() );
		$workflows    = (array) ( $brain['workflows'] ?? array() );
		$maintain     = (array) ( $workflows['maintain'] ?? array() );
		$maintain_bg  = (array) ( $maintain['background'] ?? array() );
		$query_sets   = (array) ( $coverage['query_sets'] ?? array() );
		$topics       = (array) ( $coverage['topics'] ?? array() );
		$source_lanes = (array) ( $coverage['source_lanes'] ?? array() );
		$by_source    = array();
		$by_topic     = array();
		$active       = 0;
		$disabled     = 0;

		$status_counts      = array(
			'active'  => 0,
			'planned' => 0,
			'paused'  => 0,
			'retired' => 0,
		);
		$lane_status_counts = array(
			'active'  => 0,
			'planned' => 0,
			'paused'  => 0,
			'retired' => 0,
		);

		$queue_items   = array();
		$weak_queries  = array();
		$profiles      = array();
		$topic_sources = array();
		$deferred      = array();
		$queue_checks  = array();

		foreach ( $query_sets as $query_set ) {
			$source      = (string) ( $query_set['source'] ?? 'unknown' );
			$topic       = (string) ( $query_set['topic'] ?? 'unknown' );
			$slug        = (string) ( $query_set['slug'] ?? '' );
			$status      = (string) ( $query_set['status'] ?? 'active' );
			$lane_status = (string) ( $source_lanes[ $source ]['status'] ?? 'active' );
			if ( ! isset( $by_source[ $source ] ) ) {
				$by_source[ $source ] = array(
					'total'    => 0,
					'active'   => 0,
					'disabled' => 0,
				);
			}
			if ( ! isset( $by_topic[ $topic ] ) ) {
				$by_topic[ $topic ] = array(
					'total'    => 0,
					'active'   => 0,
					'disabled' => 0,
					'sources'  => array(),
				);
			}
			if ( ! isset( $topic_sources[ $topic ] ) ) {
				$topic_sources[ $topic ] = array();
			}

			$enabled   = ! empty( $query_set['enabled'] );
			$active   += $enabled ? 1 : 0;
			$disabled += $enabled ? 0 : 1;
			if ( isset( $status_counts[ $status ] ) ) {
				++$status_counts[ $status ];
			}
			if ( isset( $lane_status_counts[ $lane_status ] ) ) {
				++$lane_status_counts[ $lane_status ];
			}
			++$by_source[ $source ]['total'];
			++$by_source[ $source ][ $enabled ? 'active' : 'disabled' ];
			++$by_topic[ $topic ]['total'];
			++$by_topic[ $topic ][ $enabled ? 'active' : 'disabled' ];
			$by_topic[ $topic ]['sources'][ $source ] = true;
			$topic_sources[ $topic ][ $source ]       = true;

			if ( $enabled && 'active' === $status && 'active' === $lane_status ) {
				$queue_check    = self::queue_readiness_check( $query_set );
				$profile        = self::query_set_coverage_profile( $query_set, (array) ( $source_lanes[ $source ] ?? array() ) );
				$queue_checks[] = $queue_check;
				$profiles[]     = $profile;
				$queue_items[]  = array(
					'query_set'    => $slug,
					'topic'        => $topic,
					'source'       => $source,
					'lane'         => (string) ( $query_set['lane'] ?? $source ),
					'priority'     => (int) ( $query_set['priority'] ?? 50 ),
					'queue_patch'  => (array) ( $query_set['queue_patch'] ?? array() ),
					'scope'        => (array) ( $query_set['scope'] ?? array() ),
					'progress_key' => (string) ( $query_set['state_key'] ?? '' ),
					'queueable'    => $queue_check['queueable'],
					'bounded'      => $queue_check['bounded'],
					'coverage'     => $profile,
					'warnings'     => $queue_check['warnings'],
				);
			} else {
				$deferred_reason = self::query_set_deferred_reason( $query_set, $source_lanes[ $source ] ?? array() );
				$weak_queries[]  = array(
					'query_set'          => $slug,
					'topic'              => $topic,
					'source'             => $source,
					'status'             => $status,
					'source_lane_status' => $lane_status,
					'reason'             => $deferred_reason,
					'scope'              => (array) ( $query_set['scope'] ?? array() ),
				);

				$deferred[] = array(
					'topic'              => $topic,
					'source'             => $source,
					'query_set'          => $slug,
					'status'             => $status,
					'source_lane_status' => $lane_status,
					'reason'             => $deferred_reason,
				);
			}
		}

		foreach ( $by_topic as &$topic ) {
			$topic['sources'] = array_keys( $topic['sources'] );
		}
		unset( $topic );

		$holes    = self::coverage_holes( $topics, $topic_sources );
		$scale    = self::scale_readiness_report( $queue_checks );
		$maturity = self::coverage_maturity_report( $profiles );

		return array(
			'root'               => (string) ( $brain['root'] ?? '' ),
			'agent'              => (string) ( $brain['agent'] ?? '' ),
			'state_key'          => 'wiki_brain_coverage:' . (string) ( $brain['root'] ?? '' ),
			'topics'             => $topics,
			'source_lanes'       => $source_lanes,
			'query_set_count'    => count( $query_sets ),
			'active_queries'     => $active,
			'disabled_queries'   => $disabled,
			'status_counts'      => $status_counts,
			'lane_status_counts' => $lane_status_counts,
			'by_source'          => $by_source,
			'by_topic'           => $by_topic,
			'query_sets'         => array_values( $query_sets ),
			'holes'              => $holes,
			'deferred'           => $deferred,
			'queue'              => array(
				'mode'             => 'config_patch_queue',
				'refill_behavior'  => 'append enabled query_set.queue_patch values, highest priority first; keep disabled/planned entries out of the queue until explicitly enabled',
				'candidate_count'  => count( $queue_items ),
				'queueable_count'  => $scale['queueable_count'],
				'bounded_count'    => $scale['bounded_count'],
				'candidates'       => $queue_items,
				'weak_or_disabled' => $weak_queries,
				'next_candidate'   => $queue_items[0] ?? null,
			),
			'coverage_maturity'  => $maturity,
			'scale_readiness'    => $scale,
			'progress'           => array(
				'processed_items'             => (array) ( $maintain_bg['processed_items'] ?? array() ),
				'pending_backfill_queries'    => $active,
				'weak_or_disabled_queries'    => $disabled,
				'coverage_holes'              => count( $holes ),
				'deferred_coverage_pairs'     => count( $deferred ),
				'graph_extraction_state'      => (string) ( $brain['graph_config']['extraction_state'] ?? 'not_configured' ),
				'pending_maintenance_actions' => array(
					'kind'   => (string) ( $maintain_bg['pending_actions']['kind'] ?? 'wiki_maintain_mutation' ),
					'staged' => null,
				),
			),
		);
	}

	/**
	 * Build an operator-facing queue readiness check for one query set.
	 *
	 * @param array $query_set Normalized query set.
	 * @return array<string,mixed>
	 */
	private static function queue_readiness_check( array $query_set ): array {
		$slug        = (string) ( $query_set['slug'] ?? '' );
		$mode        = (string) ( $query_set['mode'] ?? '' );
		$queue_patch = (array) ( $query_set['queue_patch'] ?? array() );
		$pagination  = (array) ( $query_set['pagination'] ?? array() );
		$warnings    = array();

		$queueable = ! empty( $queue_patch );
		if ( ! $queueable ) {
			$warnings[] = array(
				'code'    => 'missing_queue_patch',
				'message' => 'Enabled query set has no queue_patch; refill previews may count it, but no Data Machine fetch patch can be enqueued.',
			);
		}

		$bounded = self::queue_patch_has_bound( $queue_patch, $pagination );
		if ( ! $bounded ) {
			$warnings[] = array(
				'code'    => 'unbounded_fetch',
				'message' => 'Enabled query set has no explicit max_items, limit, per-page, or pagination contract; large source lanes can enqueue oversized fetch jobs.',
			);
		}

		if ( 'search' === $mode && empty( $queue_patch['query'] ) ) {
			$warnings[] = array(
				'code'    => 'missing_search_query',
				'message' => 'Search-mode query set is missing the query value in its queue patch.',
			);
		}

		return array(
			'query_set' => $slug,
			'queueable' => $queueable,
			'bounded'   => $bounded,
			'warnings'  => $warnings,
		);
	}

	/**
	 * Whether a queued fetch patch declares an operator-visible bound.
	 *
	 * @param array $queue_patch Queue patch sent to Data Machine.
	 * @param array $pagination  Query-set pagination contract.
	 */
	private static function queue_patch_has_bound( array $queue_patch, array $pagination ): bool {
		foreach ( array( 'max_items', 'limit', 'per_page', 'page_size' ) as $key ) {
			if ( isset( $queue_patch[ $key ] ) && is_numeric( $queue_patch[ $key ] ) && (int) $queue_patch[ $key ] > 0 ) {
				return true;
			}
		}

		foreach ( array( 'max_items', 'limit', 'page_size' ) as $key ) {
			if ( isset( $pagination[ $key ] ) && is_numeric( $pagination[ $key ] ) && (int) $pagination[ $key ] > 0 ) {
				return true;
			}
		}

		return ! empty( $pagination['type'] ) && ( ! empty( $pagination['limit_param'] ) || ! empty( $pagination['page_param'] ) );
	}

	/**
	 * Build a generic coverage profile for one query set from declared source capabilities.
	 *
	 * @param array $query_set   Normalized query set.
	 * @param array $source_lane Normalized source lane metadata.
	 * @return array<string,mixed>
	 */
	private static function query_set_coverage_profile( array $query_set, array $source_lane ): array {
		$capabilities = array_merge(
			(array) ( $source_lane['capabilities'] ?? array() ),
			(array) ( $query_set['capabilities'] ?? array() )
		);
		$profile      = self::source_inventory_profile(
			array(
				'kind'         => (string) ( $query_set['mode'] ?? '' ),
				'provider'     => (string) ( $source_lane['provider'] ?? $query_set['source'] ?? '' ),
				'source'       => (string) ( $query_set['source'] ?? '' ),
				'query_set'    => (string) ( $query_set['slug'] ?? '' ),
				'capabilities' => $capabilities,
			)
		);
		$mode         = (string) ( $profile['coverage_mode'] ?? 'unknown' );

		return array(
			'mode'                 => $mode,
			'confidence'           => (string) ( $profile['confidence'] ?? 'low' ),
			'metric'               => (string) ( $profile['metric'] ?? self::coverage_metric_for_mode( $mode ) ),
			'has_denominator'      => ! empty( $profile['has_denominator'] ),
			'denominator_reliable' => ! empty( $profile['denominator_reliable'] ),
			'capabilities'         => (array) ( $profile['capabilities'] ?? $capabilities ),
		);
	}

	/**
	 * Profile generic source inventory capabilities through Data Machine when available.
	 *
	 * @param array $source Source descriptor.
	 * @return array<string,mixed>
	 */
	private static function source_inventory_profile( array $source ): array {
		$profiler_class = '\\DataMachine\\Core\\SourceAggregation\\SourceInventoryProfiler';
		if ( class_exists( $profiler_class ) ) {
			$profiler = new $profiler_class();
			$profile  = self::call_object_method_if_exists( $profiler, 'profile', array( $source ) );
			if ( is_array( $profile ) ) {
				return $profile;
			}
		}

		$capabilities = (array) ( $source['capabilities'] ?? array() );
		$mode         = self::coverage_mode_from_capabilities( $capabilities, (string) ( $source['kind'] ?? '' ) );

		return array(
			'coverage_mode'        => $mode,
			'confidence'           => self::coverage_confidence_from_capabilities( $capabilities, $mode ),
			'metric'               => self::coverage_metric_for_mode( $mode ),
			'has_denominator'      => in_array( $mode, array( 'inventory', 'counted_search', 'bounded_window' ), true ),
			'denominator_reliable' => 'inventory' === $mode && ! empty( $capabilities['can_enumerate'] ) && ! empty( $capabilities['stable_ids'] ),
			'capabilities'         => $capabilities,
		);
	}

	/**
	 * Standalone fallback for generic source capability flags.
	 *
	 * @param array  $capabilities Normalized capability flags.
	 * @param string $query_mode   Query-set mode.
	 */
	private static function coverage_mode_from_capabilities( array $capabilities, string $query_mode ): string {
		$explicit = self::normalize_coverage_mode( (string) ( $capabilities['coverage_mode'] ?? '' ) );
		if ( '' !== $explicit ) {
			return $explicit;
		}

		if ( ! empty( $capabilities['can_enumerate'] ) && ! empty( $capabilities['stable_ids'] ) ) {
			return 'inventory';
		}

		if ( ! empty( $capabilities['has_total_count'] ) ) {
			return 'counted_search';
		}

		if ( ! empty( $capabilities['supports_time_windows'] ) && ! empty( $capabilities['stable_ids'] ) ) {
			return 'bounded_window';
		}

		if ( ! empty( $capabilities['stable_ids'] ) || ! empty( $capabilities['supports_query_shards'] ) || 'search' === $query_mode ) {
			return 'sampled_discovery';
		}

		return 'unknown';
	}

	/**
	 * Normalize a declared coverage mode.
	 */
	private static function normalize_coverage_mode( string $mode ): string {
		$mode = str_replace( '-', '_', Intelligence_Wiki_Roots::normalize_slug( $mode ) );
		return in_array( $mode, array( 'inventory', 'counted_search', 'bounded_window', 'sampled_discovery', 'unknown' ), true ) ? $mode : '';
	}

	/**
	 * Decide coverage confidence from capabilities and mode.
	 *
	 * @param array  $capabilities Normalized capability flags.
	 * @param string $mode         Coverage mode.
	 */
	private static function coverage_confidence_from_capabilities( array $capabilities, string $mode ): string {
		$explicit = Intelligence_Wiki_Roots::normalize_slug( (string) ( $capabilities['confidence'] ?? '' ) );
		if ( in_array( $explicit, array( 'high', 'medium', 'low' ), true ) ) {
			return $explicit;
		}

		if ( 'inventory' === $mode && ! empty( $capabilities['stable_ids'] ) && ( ! empty( $capabilities['has_stable_cursor'] ) || ! empty( $capabilities['has_total_count'] ) ) ) {
			return 'high';
		}

		if ( in_array( $mode, array( 'inventory', 'counted_search', 'bounded_window' ), true ) ) {
			return 'medium';
		}

		return 'low';
	}

	/**
	 * Operator-facing metric recommendation for one coverage mode.
	 */
	private static function coverage_metric_for_mode( string $mode ): string {
		if ( 'inventory' === $mode ) {
			return 'known_denominator';
		}
		if ( 'counted_search' === $mode ) {
			return 'reported_total_count';
		}
		if ( 'bounded_window' === $mode ) {
			return 'window_seen_vs_evaluated';
		}

		return 'marginal_yield_saturation';
	}

	/**
	 * Summarize corpus maturity signals across active query sets.
	 *
	 * @param array<int,array<string,mixed>> $profiles Query-set coverage profiles.
	 * @return array<string,mixed>
	 */
	private static function coverage_maturity_report( array $profiles ): array {
		$by_mode       = array();
		$by_confidence = array(
			'high'   => 0,
			'medium' => 0,
			'low'    => 0,
		);
		$denominators  = 0;
		$reliable      = 0;

		foreach ( $profiles as $profile ) {
			$mode = (string) ( $profile['mode'] ?? 'unknown' );
			if ( ! isset( $by_mode[ $mode ] ) ) {
				$by_mode[ $mode ] = 0;
			}
			++$by_mode[ $mode ];

			$confidence = (string) ( $profile['confidence'] ?? 'low' );
			if ( ! isset( $by_confidence[ $confidence ] ) ) {
				$by_confidence[ $confidence ] = 0;
			}
			++$by_confidence[ $confidence ];

			if ( ! empty( $profile['has_denominator'] ) ) {
				++$denominators;
			}
			if ( ! empty( $profile['denominator_reliable'] ) ) {
				++$reliable;
			}
		}

		return array(
			'query_sets'                   => count( $profiles ),
			'by_mode'                      => $by_mode,
			'by_confidence'                => $by_confidence,
			'denominator_query_sets'       => $denominators,
			'reliable_denominator_queries' => $reliable,
			'notes'                        => array(
				'Inventory/count/window modes can report denominator-style coverage when the source adapter supplies counts or cursors.',
				'Sampled discovery modes should report marginal yield and saturation instead of a fake percent complete.',
			),
		);
	}

	/**
	 * Summarize queue readiness checks for large wiki generation runs.
	 *
	 * @param array<int,array<string,mixed>> $checks Per-query-set queue checks.
	 * @return array<string,mixed>
	 */
	private static function scale_readiness_report( array $checks ): array {
		$warnings        = array();
		$queueable_count = 0;
		$bounded_count   = 0;

		foreach ( $checks as $check ) {
			if ( ! empty( $check['queueable'] ) ) {
				++$queueable_count;
			}
			if ( ! empty( $check['bounded'] ) ) {
				++$bounded_count;
			}

			foreach ( (array) ( $check['warnings'] ?? array() ) as $warning ) {
				$warning['query_set'] = (string) ( $check['query_set'] ?? '' );
				$warnings[]           = $warning;
			}
		}

		return array(
			'ready'                    => empty( $warnings ),
			'active_query_sets'        => count( $checks ),
			'queueable_count'          => $queueable_count,
			'bounded_count'            => $bounded_count,
			'warning_count'            => count( $warnings ),
			'warnings'                 => $warnings,
			'recommended_refill_limit' => 25,
			'notes'                    => array(
				'Use small refill batches until each enabled query set has an explicit fetch bound and deterministic progress metadata.',
				'Data Machine owns queue execution; Intelligence reports brain-scoped readiness before operators schedule large backfills.',
			),
		);
	}

	/**
	 * Return the display name to use when creating a brain-owned agent.
	 *
	 * @param array $brain Normalized brain definition.
	 */
	public static function brain_agent_name( array $brain ): string {
		$name = trim( (string) ( $brain['agent_name'] ?? '' ) );
		if ( '' !== $name ) {
			return $name;
		}

		$title = trim( (string) ( $brain['display_title'] ?? '' ) );
		if ( '' !== $title ) {
			return $title;
		}

		return trim( (string) ( $brain['agent'] ?? '' ) );
	}

	/**
	 * Build workflow contract validation for one normalized brain.
	 *
	 * @param array $brain Normalized brain definition.
	 * @return array<string,mixed>
	 */
	private static function workflow_contracts_for_brain( array $brain ): array {
		$contracts   = array();
		$error_count = 0;

		foreach ( self::REQUIRED_WORKFLOW_MODES as $mode ) {
			$contract = self::workflow_contract_for_mode( $brain, $mode );

			$error_count += count( (array) ( $contract['errors'] ?? array() ) );

			$contracts[ $mode ] = $contract;
		}

		return array(
			'success'     => 0 === $error_count,
			'message'     => 0 === $error_count ? 'Brain workflow contracts are valid.' : 'Brain workflow contracts have validation errors.',
			'root'        => (string) ( $brain['root'] ?? '' ),
			'required'    => self::REQUIRED_WORKFLOW_MODES,
			'error_count' => $error_count,
			'workflows'   => $contracts,
		);
	}

	/**
	 * Validate one canonical workflow family.
	 *
	 * @param array  $brain Normalized brain definition.
	 * @param string $mode  Workflow family.
	 * @return array<string,mixed>
	 */
	private static function workflow_contract_for_mode( array $brain, string $mode ): array {
		$root      = (string) ( $brain['root'] ?? '' );
		$workflow  = (array) ( $brain['workflows'][ $mode ] ?? array() );
		$errors    = array();
		$warnings  = array();
		$primitive = '';

		if ( empty( $workflow ) ) {
			return array(
				'mode'      => $mode,
				'success'   => false,
				'status'    => 'missing',
				'primitive' => '',
				'errors'    => array( 'missing_workflow' ),
				'warnings'  => array(),
			);
		}

		$runner        = (string) ( $workflow['runner'] ?? '' );
		$task          = (string) ( $workflow['task'] ?? '' );
		$flow_slug     = (string) ( $workflow['flow_slug'] ?? '' );
		$pipeline_slug = (string) ( $workflow['pipeline_slug'] ?? '' );
		$params        = (array) ( $workflow['params'] ?? array() );

		if ( 'generate' === $mode ) {
			$primitive = 'datamachine_flow';
			if ( 'pipeline' !== $runner ) {
				$errors[] = 'generate_must_use_pipeline_runner';
			}
			if ( '' === $flow_slug ) {
				$errors[] = 'generate_requires_flow_slug';
			}
			if ( '' === $pipeline_slug ) {
				$errors[] = 'generate_requires_pipeline_slug';
			}
			if ( '' !== $task ) {
				$errors[] = 'generate_must_not_declare_system_task';
			}
		} elseif ( 'graph' === $mode ) {
			$primitive = 'pipeline' === $runner ? 'datamachine_flow' : 'datamachine_system_task';
			if ( ! in_array( $runner, array( 'system_task', 'pipeline' ), true ) ) {
				$errors[] = 'graph_must_use_system_task_or_pipeline_runner';
			}
			if ( 'wiki_graph_extract' !== $task ) {
				$errors[] = 'graph_requires_wiki_graph_extract_task';
			}
			if ( 'pipeline' === $runner ) {
				if ( '' === $flow_slug ) {
					$errors[] = 'graph_pipeline_requires_flow_slug';
				}
				if ( '' === $pipeline_slug ) {
					$errors[] = 'graph_pipeline_requires_pipeline_slug';
				}
			} elseif ( '' !== $flow_slug || '' !== $pipeline_slug ) {
				$errors[] = 'graph_system_task_must_not_dispatch_flow';
			}
			if ( (string) ( $params['root'] ?? $params['root_path'] ?? '' ) !== $root ) {
				$errors[] = 'graph_params_must_scope_to_root';
			}
			if ( empty( $params['dry_run'] ) ) {
				$errors[] = 'graph_must_default_to_dry_run';
			}
			if ( ! empty( $params['auto_write'] ) ) {
				$errors[] = 'graph_must_not_auto_write_by_default';
			}
			if ( 'not_allowed' !== (string) ( $workflow['safety']['wiki_structure'] ?? '' ) ) {
				$errors[] = 'graph_must_not_reorganize_wiki_structure';
			}
			if ( empty( $brain['graph_config']['enabled'] ) ) {
				$warnings[] = 'graph_config_not_enabled';
			}
		} elseif ( 'maintain' === $mode ) {
			$primitive = 'datamachine_system_task';
			if ( 'system_task' !== $runner ) {
				$errors[] = 'maintain_must_use_system_task_runner';
			}
			if ( 'wiki_maintain' !== $task ) {
				$errors[] = 'maintain_requires_wiki_maintain_task';
			}
			if ( '' !== $flow_slug || '' !== $pipeline_slug ) {
				$errors[] = 'maintain_must_not_dispatch_generation_flow';
			}
			if ( (string) ( $params['root_path'] ?? '' ) !== $root ) {
				$errors[] = 'maintain_params_must_scope_to_root_path';
			}
			if ( empty( $params['dry_run'] ) ) {
				$errors[] = 'maintain_must_default_to_dry_run';
			}
			if ( 'pending_action' !== (string) ( $workflow['safety']['mutation_approval'] ?? '' ) ) {
				$errors[] = 'maintain_requires_pending_action_approval';
			}
		}

		return array(
			'mode'      => $mode,
			'success'   => empty( $errors ),
			'status'    => (string) ( $workflow['status'] ?? 'planned' ),
			'primitive' => $primitive,
			'runner'    => $runner,
			'task'      => $task,
			'flow_slug' => $flow_slug,
			'params'    => $params,
			'errors'    => $errors,
			'warnings'  => $warnings,
		);
	}

	/**
	 * Package path for a plugin-supplied brain agent.
	 *
	 * Returns a relative `setup/agent-bundles/<slug>` path for bundles shipped by
	 * Intelligence, or an absolute package path for bundles supplied by companion
	 * plugins through `intelligence_wiki_brain_manifest_paths`. Returns an empty
	 * string for externally installed brains and unknown agent slugs.
	 */
	public static function brain_bundle_path( string $agent_slug ): string {
		$slug = Intelligence_Wiki_Roots::normalize_slug( $agent_slug );
		if ( '' === $slug ) {
			return '';
		}

		if ( ! function_exists( 'intelligence_bundled_wiki_brain_manifest_paths' ) ) {
			return '';
		}

		$plugin_root = dirname( __DIR__, 2 );
		foreach ( intelligence_bundled_wiki_brain_manifest_paths() as $manifest_path ) {
			$manifest = function_exists( 'intelligence_bundled_wiki_brain_read_manifest' )
				? intelligence_bundled_wiki_brain_read_manifest( $manifest_path )
				: array();
			$agent    = isset( $manifest['agent'] ) && is_array( $manifest['agent'] ) ? $manifest['agent'] : array();
			$config   = $agent['agent_config']['intelligence_wiki_brain'] ?? array();
			if ( ! is_array( $config ) ) {
				$config = array();
			}

			$manifest_agent = Intelligence_Wiki_Roots::normalize_slug( (string) ( $config['agent'] ?? $agent['slug'] ?? $agent['agent_slug'] ?? '' ) );
			if ( $manifest_agent !== $slug ) {
				continue;
			}

			$bundle_dir = dirname( $manifest_path );
			$prefix     = rtrim( $plugin_root, '/\\' ) . '/';
			if ( str_starts_with( $bundle_dir . '/', $prefix ) ) {
				return ltrim( substr( $bundle_dir, strlen( $prefix ) ), '/\\' );
			}

			return $bundle_dir;
		}

		return '';
	}

	/**
	 * Lookup an installed Data Machine agent by slug.
	 *
	 * @param string      $agent_slug Agent slug.
	 * @param object|null $adapter    Optional test adapter with get_by_slug().
	 * @return array|null
	 */
	private static function lookup_agent_by_slug( string $agent_slug, ?object $adapter = null ): ?array {
		if ( $adapter && is_callable( array( $adapter, 'get_by_slug' ) ) ) {
			$agent = $adapter->get_by_slug( $agent_slug );
			return is_array( $agent ) ? $agent : null;
		}

		if ( ! class_exists( '\DataMachine\Core\Database\Agents\Agents' ) ) {
			return null;
		}

		$agents = new \DataMachine\Core\Database\Agents\Agents();
		$agent  = self::call_object_method_if_exists( $agents, 'get_by_slug', array( $agent_slug ) );

		return is_array( $agent ) ? $agent : null;
	}

	/**
	 * Call an optional object method without coupling static analysis to external stubs.
	 *
	 * @param object $target Object to inspect.
	 * @param string $method Method name.
	 * @param array  $args   Positional arguments.
	 * @return mixed|null
	 */
	private static function call_object_method_if_exists( object $target, string $method, array $args = array() ) {
		if ( ! method_exists( $target, $method ) ) {
			return null;
		}

		return $target->{$method}( ...$args );
	}

	/**
	 * Whether a brain bundle is reachable on this install.
	 *
	 * Returns true when EITHER a plugin-supplied manifest exists on disk OR an
	 * installed Data Machine agent already carries the brain config for the
	 * given agent slug. The latter covers brains installed from a remote URL
	 * via `wp datamachine agents install <url>`.
	 */
	private static function brain_bundle_available( string $agent_slug ): bool {
		$slug = Intelligence_Wiki_Roots::normalize_slug( $agent_slug );
		if ( '' === $slug ) {
			return false;
		}

		if ( '' !== self::brain_bundle_path( $slug ) ) {
			return true;
		}

		if ( ! function_exists( 'intelligence_installed_wiki_brain_definitions' ) ) {
			return false;
		}

		foreach ( intelligence_installed_wiki_brain_definitions() as $definition ) {
			if ( ( $definition['agent'] ?? '' ) === $slug ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Canonical install command for a plugin-supplied brain agent.
	 *
	 * Returns the `wp datamachine agents install setup/agent-bundles/<slug>`
	 * command only when an active plugin ships the brain on disk. Externally
	 * installed brains (already in the agents table) return an empty string;
	 * the agent_ownership_report consumer should already mark those as
	 * `installed` and surface no install command.
	 */
	private static function brain_install_command( string $agent_slug ): string {
		$bundle_path = self::brain_bundle_path( $agent_slug );
		if ( '' === $bundle_path ) {
			return '';
		}

		return 'wp datamachine agents install ' . $bundle_path . ' --owner=<user> --yes';
	}

	/**
	 * Find topic/source pairs declared in the matrix without a query set.
	 *
	 * @param array $topics        Normalized topics.
	 * @param array $topic_sources Sources present in query sets by topic.
	 * @return array<int,array<string,string>>
	 */
	private static function coverage_holes( array $topics, array $topic_sources ): array {
		$holes = array();
		foreach ( $topics as $topic_slug => $topic ) {
			foreach ( (array) ( $topic['sources'] ?? array() ) as $source ) {
				if ( empty( $topic_sources[ $topic_slug ][ $source ] ) ) {
					$holes[] = array(
						'topic'  => (string) $topic_slug,
						'source' => (string) $source,
						'reason' => 'declared topic/source pair has no query_set artifact',
					);
				}
			}
		}

		return $holes;
	}

	/**
	 * Explain why a declared query-set artifact is not an active refill candidate.
	 *
	 * @param array $query_set   Normalized query-set artifact.
	 * @param array $source_lane Normalized source-lane metadata.
	 */
	private static function query_set_deferred_reason( array $query_set, array $source_lane ): string {
		$explicit = trim( (string) ( $query_set['disabled_reason'] ?? '' ) );
		if ( '' !== $explicit ) {
			return $explicit;
		}

		$status      = (string) ( $query_set['status'] ?? 'active' );
		$lane_status = (string) ( $source_lane['status'] ?? 'active' );
		if ( 'active' !== $lane_status ) {
			return 'Source lane is ' . $lane_status . '; query set is tracked for coverage but excluded from active refill queues.';
		}

		if ( 'active' !== $status ) {
			return 'Query set is ' . $status . '; coverage is deferred until the query is promoted to active.';
		}

		if ( empty( $query_set['enabled'] ) ) {
			return 'Query set is disabled; coverage is deferred until an operator enables it.';
		}

		return trim( (string) ( $query_set['description'] ?? 'Query set is not an active refill candidate.' ) );
	}
}
