<?php
/**
 * Smoke tests for wiki brain coverage status and refill planning.
 *
 * Runs via:
 *
 *   php tests/wiki/brain-coverage-status-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}
if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

$GLOBALS['intel_filters'] = array();

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
		$GLOBALS['intel_filters'][ $hook ][ $priority ][] = compact( 'callback', 'accepted_args' );
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook, $value, ...$args ) {
		if ( empty( $GLOBALS['intel_filters'][ $hook ] ) ) {
			return $value;
		}

		ksort( $GLOBALS['intel_filters'][ $hook ] );
		foreach ( $GLOBALS['intel_filters'][ $hook ] as $callbacks ) {
			foreach ( $callbacks as $entry ) {
				$accepted = (int) $entry['accepted_args'];
				$value    = call_user_func_array( $entry['callback'], array_slice( array_merge( array( $value ), $args ), 0, $accepted ) );
			}
		}

		return $value;
	}
}

if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( string $title ): string {
		$title = strtolower( trim( $title ) );
		$title = preg_replace( '/[^a-z0-9]+/', '-', $title );
		return trim( (string) $title, '-' );
	}
}

if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $key, $default_value = false ) {
		return $GLOBALS['intel_options'][ $key ] ?? $default_value;
	}
}

if ( ! function_exists( 'update_option' ) ) {
	function update_option( string $key, $value, $_autoload = null ): bool {
		$GLOBALS['intel_options'][ $key ] = $value;
		return true;
	}
}

$GLOBALS['intel_options'] = array();

function intel_assert( bool $condition, string $message, string $detail = '' ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	if ( '' !== $detail ) {
		echo "         {$detail}\n";
	}
	exit( 1 );
}

class Intelligence_Brain_Coverage_Test_Adapter {
	private array $tracked = array(
		'intelligence:wiki_brain:woocommerce|wiki_brain_query:woocommerce:launches-kb' => array(
			'state'      => 'queued',
			'updated_at' => '2026-05-26 00:00:00',
		),
	);

	public function tracked_item( string $namespace, string $item_id, array $payload ): ?array {
		$payload;
		return $this->tracked[ $namespace . '|' . $item_id ] ?? null;
	}
}

class Intelligence_Brain_Tracked_Items_Test_Adapter {
	public array $upserts = array();

	private array $tracked = array(
		'intelligence:wiki_brain:woocommerce|wiki_brain_query:woocommerce:launches-kb' => array(
			'state'      => 'queued',
			'updated_at' => '2026-05-26 00:00:00',
		),
	);

	public function tracked_item( string $namespace, string $item_id, array $payload ): ?array {
		$payload;
		return $this->tracked[ $namespace . '|' . $item_id ] ?? null;
	}

	public function upsert_tracked_item( array $payload ): bool {
		$this->upserts[] = $payload;
		return true;
	}

}

class Intelligence_Brain_Backfill_Window_Test_Adapter {
	private array $tracked = array(
		'intelligence:wiki_brain:history|wiki_brain_query:history:all-time:window:2026-01-01..2026-02-01' => array(
			'state'      => 'queued',
			'updated_at' => '2026-05-26 00:00:00',
		),
		'intelligence:wiki_brain:history|wiki_brain_query:history:operator-history:window:2026-01-01..2026-02-01' => array(
			'state'      => 'queued',
			'updated_at' => '2026-05-26 00:00:00',
		),
		'intelligence:wiki_brain:history|wiki_brain_query:history:slack-history:window:2026-01-01..2026-02-01' => array(
			'state'      => 'queued',
			'updated_at' => '2026-05-26 00:00:00',
		),
	);

	public function tracked_item( string $namespace, string $item_id, array $payload ): ?array {
		$payload;
		return $this->tracked[ $namespace . '|' . $item_id ] ?? null;
	}
}

if ( ! class_exists( 'Intelligence_Wiki_Roots' ) ) {
	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-roots.php';
}
if ( ! class_exists( 'Intelligence_Wiki_Brain_Coverage_Planner' ) ) {
	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-brain-coverage-planner.php';
}
if ( ! class_exists( 'Intelligence_Wiki_Brain_Backfill_Saturation' ) ) {
	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-brain-backfill-saturation.php';
}
if ( ! class_exists( 'Intelligence_Wiki_Brains' ) ) {
	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-brains.php';
}
if ( ! function_exists( 'intelligence_register_bundled_wiki_brains' ) ) {
	require_once dirname( __DIR__, 2 ) . '/inc/wiki/register-bundled-brains.php';
}

echo "Wiki brain coverage/status smoke\n";

add_filter(
	'intelligence_wiki_brain_source_profiles',
	function ( array $profiles ): array {
		$profiles['fixture.operator.query-window'] = array(
			'contract' => array(
				'query_since_operator' => 'after',
				'query_until_operator' => 'before',
				'remove_params'        => array( 'days' ),
			),
		);
		$profiles['fixture.slack.horizon-window']  = array(
			'contract' => array(
				'query_since_operator'                => 'after',
				'query_until_operator'                => 'before',
				'horizon_param'                       => 'days',
				'horizon_mode'                        => 'days_since',
				'horizon_offset'                      => 1,
				'horizon_max_days'                    => 365,
				'horizon_conflicts_with_query_window' => true,
			),
		);

		return $profiles;
	},
	10,
	1
);

add_filter(
	'intelligence_wiki_brains',
	function ( array $brains ): array {
		$brains['woocommerce'] = array(
			'root'            => 'woocommerce',
			'agent'           => 'woocommerce-wiki',
			'display_title'   => 'WooCommerce Wiki Brain',
			'root_meta'       => array(
				'slug'          => 'woocommerce',
				'display_title' => 'WooCommerce',
				'type'          => 'domain',
			),
			'source_coverage' => array(
				'topics'       => array(
					'launches'     => array( 'priority' => 90 ),
					'releases'     => array( 'priority' => 80 ),
					'architecture' => array( 'priority' => 75 ),
					'docs'         => array( 'priority' => 60 ),
					'support'      => array( 'priority' => 35 ),
				),
				'source_lanes' => array(
					'kb'     => array(
						'provider'     => 'kb',
						'capabilities' => array(
							'coverage_mode'         => 'sampled_discovery',
							'stable_ids'            => true,
							'supports_query_shards' => true,
							'confidence'            => 'low',
						),
					),
					'github' => array(
						'provider'     => 'github',
						'capabilities' => array(
							'coverage_mode'         => 'counted_search',
							'has_total_count'       => true,
							'supports_time_windows' => true,
							'supports_query_shards' => true,
							'stable_ids'            => true,
							'confidence'            => 'medium',
						),
					),
					'docs'   => array(
						'provider'     => 'docs',
						'capabilities' => array(
							'coverage_mode'         => 'sampled_discovery',
							'stable_ids'            => true,
							'supports_query_shards' => true,
							'confidence'            => 'low',
						),
					),
					'notion' => array( 'provider' => 'notion' ),
					'slack'  => array( 'provider' => 'slack' ),
				),
				'query_sets'   => array(
					'launches-kb'         => array( 'topic' => 'launches', 'source' => 'kb', 'query' => 'WooCommerce launch history', 'enabled' => true, 'priority' => 80 ),
					'launches-notion'     => array( 'topic' => 'launches', 'source' => 'notion', 'query' => 'WooCommerce launch retrospective', 'enabled' => false, 'priority' => 65 ),
					'releases-github'     => array( 'topic' => 'releases', 'source' => 'github', 'query' => 'repo:woocommerce/woocommerce release', 'enabled' => true, 'priority' => 70 ),
					'architecture-github' => array( 'topic' => 'architecture', 'source' => 'github', 'query' => 'repo:woocommerce/woocommerce architecture', 'enabled' => true, 'priority' => 68 ),
					'docs-docs'           => array( 'topic' => 'docs', 'source' => 'docs', 'query' => 'WooCommerce documentation', 'enabled' => true, 'priority' => 50 ),
					'support-slack'       => array( 'topic' => 'support', 'source' => 'slack', 'query' => 'WooCommerce support escalation', 'enabled' => false, 'priority' => 20 ),
				),
			),
		);
		$brains['validation']  = array(
			'root'            => 'validation',
			'agent'           => 'validation-wiki',
			'display_title'   => 'Validation Wiki Brain',
			'source_coverage' => array(
				'source_lanes' => array(
					'operator' => array(
						'provider'       => 'operator',
						'source_profile' => 'fixture.operator.query-window',
					),
					'kb'       => array(
						'provider'     => 'kb',
						'capabilities' => array(
							'since_param' => 'date_from',
							'until_param' => 'date_to',
						),
					),
					'github'   => array(
						'provider'     => 'github',
						'capabilities' => array( 'query_range_operator' => 'created' ),
					),
					'slack'    => array(
						'provider'       => 'slack',
						'source_profile' => 'fixture.slack.horizon-window',
					),
				),
				'query_sets'   => array(
					'operator-history' => array(
						'topic'     => 'history',
						'source'    => 'operator',
						'query'     => 'history before:2025-01-01',
						'enabled'   => true,
						'backfill'  => array( 'windows' => array( array( 'since' => '2026-02-01', 'until' => '2026-03-01' ) ) ),
						'max_items' => 25,
					),
					'kb-history'       => array(
						'topic'     => 'history',
						'source'    => 'kb',
						'query'     => 'history',
						'enabled'   => true,
						'params'    => array( 'since' => '2025-01-01', 'until' => '2025-02-01' ),
						'backfill'  => array( 'windows' => array( array( 'since' => '2026-02-01', 'until' => '2026-03-01' ) ) ),
						'max_items' => 25,
					),
					'github-history'   => array(
						'topic'     => 'history',
						'source'    => 'github',
						'query'     => 'repo:WordPress/gutenberg created:2025-01-01..2025-02-01',
						'enabled'   => true,
						'backfill'  => array( 'windows' => array( array( 'since' => '2026-02-01', 'until' => '2026-03-01' ) ) ),
						'max_items' => 25,
					),
					'slack-history'    => array(
						'topic'     => 'history',
						'source'    => 'slack',
						'query'     => 'history',
						'enabled'   => true,
						'backfill'  => array( 'windows' => array( array( 'since' => '2024-01-01', 'until' => '2024-02-01' ) ) ),
						'max_items' => 25,
					),
				),
			),
		);

		return $brains;
	}
);

$brain = Intelligence_Wiki_Brains::get( 'woocommerce' );
intel_assert( is_array( $brain ), 'WooCommerce brain is available' );

$plan = Intelligence_Wiki_Brains::coverage_plan( 'woocommerce', array(), new Intelligence_Brain_Coverage_Test_Adapter() );
intel_assert( true === $plan['success'], 'coverage plan succeeds with tracked-item adapter' );
intel_assert( 1 === $plan['processed_count'], 'coverage plan counts already tracked query-set markers' );
intel_assert( 3 === $plan['remaining_count'], 'coverage plan leaves unprocessed bounded work remaining' );
intel_assert( 4 === $plan['progress']['total_count'], 'coverage plan includes compact progress total' );
intel_assert( 25.0 === $plan['progress']['completion_percent'], 'coverage plan includes compact completion percentage' );
intel_assert( array( 'releases-github', 'architecture-github', 'docs-docs' ) === array_column( $plan['selected'], 'query_set' ), 'coverage plan skips already processed query sets idempotently' );
intel_assert( in_array( 'already_processed', $plan['skipped'][0]['skip_reasons'], true ), 'coverage plan reports already-processed skip reason' );

$tracked_adapter = new Intelligence_Brain_Tracked_Items_Test_Adapter();
$tracked_plan    = Intelligence_Wiki_Brains::coverage_plan( 'woocommerce', array(), $tracked_adapter );
intel_assert( 1 === $tracked_plan['processed_count'], 'coverage plan reads queued state from Data Machine tracked items' );
intel_assert( 'queued' === ( $tracked_plan['skipped'][0]['tracked_state'] ?? '' ), 'coverage plan exposes tracked-item state on skipped rows' );
intel_assert( in_array( 'already_processed', $tracked_plan['skipped'][0]['skip_reasons'], true ), 'tracked-item queued state blocks duplicate refill' );
intel_assert( Intelligence_Wiki_Brain_Coverage_Planner::mark_queued( $tracked_plan['selected'][0], $tracked_adapter ), 'mark_queued writes through tracked-items adapter' );
intel_assert( 'intelligence:wiki_brain:woocommerce' === ( $tracked_adapter->upserts[0]['namespace'] ?? '' ), 'tracked item payload is brain-scoped' );
intel_assert( 'brain_query_set' === ( $tracked_adapter->upserts[0]['item_type'] ?? '' ), 'tracked item payload classifies query-set items' );
intel_assert( 'queued' === ( $tracked_adapter->upserts[0]['state'] ?? '' ), 'tracked item payload records queued state' );

$bounded_plan = Intelligence_Wiki_Brains::coverage_plan(
	'woocommerce',
	array(
		'selected_limit'      => 1,
		'skipped_limit'       => 1,
		'include_candidates'  => false,
		'include_queue_patch' => false,
	),
	new Intelligence_Brain_Coverage_Test_Adapter()
);
intel_assert( 3 === $bounded_plan['remaining_count'], 'bounded coverage plan preserves full remaining count' );
intel_assert( 1 === count( $bounded_plan['selected'] ), 'bounded coverage plan limits selected output only' );
intel_assert( 1 === count( $bounded_plan['skipped'] ), 'bounded coverage plan limits skipped output only' );
intel_assert( array() === $bounded_plan['candidates'], 'bounded coverage plan can omit expanded candidates' );
intel_assert( ! isset( $bounded_plan['selected'][0]['queue_patch'] ), 'bounded coverage plan can omit queue patch payloads' );

$summary_plan = Intelligence_Wiki_Brains::coverage_plan(
	'woocommerce',
	array( 'summary_only' => true ),
	new Intelligence_Brain_Coverage_Test_Adapter()
);
intel_assert( 1 === $summary_plan['processed_count'], 'summary-only coverage plan preserves processed count' );
intel_assert( 3 === $summary_plan['remaining_count'], 'summary-only coverage plan preserves remaining count' );
intel_assert( array() === $summary_plan['selected'], 'summary-only coverage plan omits selected items' );
intel_assert( array() === $summary_plan['skipped'], 'summary-only coverage plan omits skipped items' );
intel_assert( array() === $summary_plan['candidates'], 'summary-only coverage plan omits candidate items' );

$windowed_plan = Intelligence_Wiki_Brain_Coverage_Planner::plan(
	array(
		'root'            => 'history',
		'source_coverage' => array(
			'source_lanes' => array(
				'kb' => array(
					'provider'     => 'kb',
					'status'       => 'active',
					'capabilities' => array(
						'since_param' => 'date_from',
						'until_param' => 'date_to',
					),
				),
			),
			'query_sets'   => array(
				'all-time' => array(
					'slug'        => 'all-time',
					'root'        => 'history',
					'topic'       => 'history',
					'source'      => 'kb',
					'lane'        => 'archive',
					'mode'        => 'search',
					'query'       => 'Example Co history',
					'enabled'     => true,
					'status'      => 'active',
					'priority'    => 90,
					'queue_patch' => array(
						'query'     => 'Example Co history',
						'params'    => array( 'query' => 'Example Co history' ),
						'max_items' => 25,
					),
					'backfill'    => array(
						'since'    => '2026-01-01',
						'until'    => '2026-04-01',
						'interval' => 'month',
					),
					'state_key'   => 'wiki_brain_query:history:all-time',
				),
			),
		),
	),
	array(),
	new Intelligence_Brain_Backfill_Window_Test_Adapter()
);
intel_assert( 3 === $windowed_plan['candidate_count'], 'backfill query expands into one candidate per historical window' );
intel_assert( 1 === $windowed_plan['processed_count'], 'backfill window progress is tracked per window' );
intel_assert( 2 === $windowed_plan['remaining_count'], 'processed historical windows are not requeued' );
intel_assert( 3 === $windowed_plan['progress']['window_bounds']['window_count'], 'compact progress counts backfill windows' );
intel_assert( '2026-01-01' === $windowed_plan['progress']['window_bounds']['since'], 'compact progress reports earliest window bound' );
intel_assert( '2026-04-01' === $windowed_plan['progress']['window_bounds']['until'], 'compact progress reports latest window bound' );
intel_assert( '2026-02-01..2026-03-01' === $windowed_plan['progress']['next_window'], 'compact progress reports next remaining window' );
intel_assert( '2026-02-01..2026-03-01' === $windowed_plan['progress']['oldest_remaining_window'], 'compact progress reports oldest remaining window' );
intel_assert( '2026-03-01..2026-04-01' === $windowed_plan['progress']['newest_remaining_window'], 'compact progress reports newest remaining window' );
intel_assert( array( '2026-02-01..2026-03-01', '2026-03-01..2026-04-01' ) === array_column( $windowed_plan['selected'], 'query_set_window' ), 'backfill selects the remaining windows in order' );
intel_assert( '2026-02-01' === ( $windowed_plan['selected'][0]['queue_patch']['params']['date_from'] ?? '' ), 'KB backfill queue patch carries window date_from param' );
intel_assert( '2026-03-01' === ( $windowed_plan['selected'][0]['queue_patch']['params']['date_to'] ?? '' ), 'KB backfill queue patch carries window date_to param' );
intel_assert( in_array( 'already_processed', $windowed_plan['skipped'][0]['skip_reasons'], true ), 'completed windows report already-processed skip reason' );

$slack_windowed_plan = Intelligence_Wiki_Brain_Coverage_Planner::plan(
	array(
		'root'            => 'history',
		'source_coverage' => array(
			'source_lanes' => array(
				'operator-search' => array(
					'provider'     => 'operator-search',
					'status'       => 'active',
					'capabilities' => array(
						'query_since_operator' => 'after',
						'query_until_operator' => 'before',
						'horizon_param'        => 'days',
						'horizon_mode'         => 'days_since',
						'horizon_offset'       => 1,
					),
				),
			),
			'query_sets'   => array(
				'operator-history' => array(
					'slug'        => 'operator-history',
					'root'        => 'history',
					'topic'       => 'history',
					'source'      => 'operator-search',
					'lane'        => 'scoped-slack',
					'mode'        => 'search',
					'query'       => 'from:@jdoe history before:2025-01-01',
					'enabled'     => true,
					'status'      => 'active',
					'priority'    => 90,
					'queue_patch' => array(
						'query'     => 'from:@jdoe history before:2025-01-01',
						'params'    => array(
							'query' => 'from:@jdoe history before:2025-01-01',
							'days'  => 365,
						),
						'max_items' => 25,
					),
					'backfill'    => array(
						'since'    => '2026-01-01',
						'until'    => '2026-03-01',
						'interval' => 'month',
					),
					'state_key'   => 'wiki_brain_query:history:operator-history',
				),
			),
		),
	),
	array(),
	new Intelligence_Brain_Backfill_Window_Test_Adapter()
);
$operator_patch      = (array) ( $slack_windowed_plan['selected'][0]['queue_patch'] ?? array() );
intel_assert( 2 === $slack_windowed_plan['candidate_count'], 'operator-query backfill expands into one candidate per historical window' );
intel_assert( 1 === $slack_windowed_plan['remaining_count'], 'operator-query backfill skips already processed historical windows' );
intel_assert( false !== strpos( (string) ( $operator_patch['query'] ?? '' ), 'after:2026-02-01 before:2026-03-01' ), 'operator-query backfill appends configured date bounds to the search query' );
intel_assert( false === strpos( (string) ( $operator_patch['query'] ?? '' ), 'before:2025-01-01' ), 'operator-query backfill replaces configured stale date bounds in the search query' );
intel_assert( isset( $operator_patch['params']['days'] ) && $operator_patch['params']['days'] > 1, 'operator-query backfill sets configured historical horizon param' );
intel_assert( ! isset( $operator_patch['params']['since'] ) && ! isset( $operator_patch['params']['until'] ), 'operator-query backfill does not emit unsupported generic date params' );

$profile_operator_plan  = Intelligence_Wiki_Brain_Coverage_Planner::plan(
	array(
		'root'            => 'history',
		'source_coverage' => array(
			'source_lanes' => array(
				'profile-operator-search' => array(
					'provider'       => 'profile-operator-search',
					'status'         => 'active',
					'source_profile' => 'fixture.operator.query-window',
				),
			),
			'query_sets'   => array(
				'profile-operator-history' => array(
					'slug'        => 'profile-operator-history',
					'root'        => 'history',
					'topic'       => 'history',
					'source'      => 'profile-operator-search',
					'lane'        => 'scoped-slack',
					'mode'        => 'search',
					'query'       => 'from:@jdoe history before:2025-01-01',
					'enabled'     => true,
					'status'      => 'active',
					'priority'    => 90,
					'queue_patch' => array(
						'query'     => 'from:@jdoe history before:2025-01-01',
						'params'    => array(
							'query' => 'from:@jdoe history before:2025-01-01',
							'days'  => 365,
						),
						'max_items' => 25,
					),
					'backfill'    => array(
						'windows' => array( array( 'since' => '2026-02-01', 'until' => '2026-03-01' ) ),
					),
					'state_key'   => 'wiki_brain_query:history:profile-operator-history',
				),
			),
		),
	),
	array(),
	null
);
$profile_operator_patch = (array) ( $profile_operator_plan['selected'][0]['queue_patch'] ?? array() );
intel_assert( false !== strpos( (string) ( $profile_operator_patch['query'] ?? '' ), 'after:2026-02-01 before:2026-03-01' ), 'source profile applies query-operator date bounds' );
intel_assert( ! isset( $profile_operator_patch['params']['days'] ), 'source profile remove_params drops stale horizon params when query operators own the window' );

$slack_conflict_plan   = Intelligence_Wiki_Brain_Coverage_Planner::plan(
	array(
		'root'            => 'history',
		'source_coverage' => array(
			'source_lanes' => array(
				'profile-slack-search' => array(
					'provider'       => 'profile-slack-search',
					'status'         => 'active',
					'source_profile' => 'fixture.slack.horizon-window',
				),
			),
			'query_sets'   => array(
				'profile-slack-history' => array(
					'slug'        => 'profile-slack-history',
					'root'        => 'history',
					'topic'       => 'history',
					'source'      => 'profile-slack-search',
					'lane'        => 'scoped-slack',
					'mode'        => 'search',
					'query'       => 'from:@jdoe history',
					'enabled'     => true,
					'status'      => 'active',
					'priority'    => 90,
					'queue_patch' => array(
						'query'     => 'from:@jdoe history',
						'params'    => array( 'query' => 'from:@jdoe history' ),
						'max_items' => 25,
					),
					'backfill'    => array(
						'windows' => array( array( 'since' => '2024-01-01', 'until' => '2024-02-01' ) ),
					),
					'state_key'   => 'wiki_brain_query:history:profile-slack-history',
				),
			),
		),
	),
	array(),
	null
);
$slack_conflict_item   = (array) ( $slack_conflict_plan['skipped'][0] ?? array() );
$slack_contract_errors = (array) ( $slack_conflict_item['source_contract_errors'] ?? array() );
intel_assert( 1 === $slack_conflict_plan['candidate_count'], 'source profile conflict fixture emits a candidate window' );
intel_assert( 0 === $slack_conflict_plan['remaining_count'], 'invalid source profile contract windows are not eligible for queue execution' );
intel_assert( in_array( 'source_contract_invalid', (array) ( $slack_conflict_item['skip_reasons'] ?? array() ), true ), 'invalid source profile contract reports a skip reason' );
intel_assert( 'fixture.slack.horizon-window' === ( $slack_contract_errors[0]['source_profile'] ?? '' ), 'source profile contract diagnostics identify the profile' );
intel_assert( 'horizon_param_conflicts_with_query_window' === ( $slack_contract_errors[0]['rule'] ?? '' ), 'Slack-shaped explicit query window plus generated horizon param is rejected before execution' );
intel_assert( 'horizon_param_exceeds_max' === ( $slack_contract_errors[1]['rule'] ?? '' ), 'bounded horizon params reject windows beyond the profile maximum' );

$validation_report       = Intelligence_Wiki_Brains::validate_source_windows( 'validation' );
$validation_brain_report = (array) ( $validation_report['brains']['validation'] ?? $validation_report );
$compiled_by_query       = array();
foreach ( (array) ( $validation_brain_report['compiled'] ?? array() ) as $compiled_item ) {
	$compiled_by_query[ (string) ( $compiled_item['query_set'] ?? '' ) ] = $compiled_item;
}
$validation_errors = array_column( (array) ( $validation_brain_report['diagnostics'] ?? array() ), 'code' );
intel_assert( false === $validation_report['success'], 'source-window validation fails invalid generated params before queueing jobs' );
intel_assert( 4 === (int) ( $validation_brain_report['summary']['compiled_windows'] ?? 0 ), 'source-window validation compiles every configured generated window' );
intel_assert( false !== strpos( (string) ( $compiled_by_query['operator-history']['query'] ?? '' ), 'after:2026-02-01 before:2026-03-01' ), 'validation output includes compiled operator query params' );
intel_assert( '2026-02-01' === ( $compiled_by_query['kb-history']['params']['date_from'] ?? '' ), 'validation output includes compiled KB date_from param' );
intel_assert( ! isset( $compiled_by_query['kb-history']['params']['since'] ), 'validation output confirms generic since param is removed after mapping' );
intel_assert( false !== strpos( (string) ( $compiled_by_query['github-history']['query'] ?? '' ), 'created:2026-02-01..2026-03-01' ), 'validation output includes compiled GitHub range query params' );
intel_assert( in_array( 'horizon_param_conflicts_with_query_window', $validation_errors, true ), 'validation surfaces profile handler-param conflicts as diagnostics' );
intel_assert( in_array( 'horizon_param_exceeds_max', $validation_errors, true ), 'validation surfaces profile bounds as diagnostics' );

$github_windowed_plan = Intelligence_Wiki_Brain_Coverage_Planner::plan(
	array(
		'root'            => 'history',
		'source_coverage' => array(
			'source_lanes' => array(
				'range-search' => array(
					'provider'     => 'range-search',
					'status'       => 'active',
					'capabilities' => array(
						'query_range_operator' => 'created',
					),
				),
			),
			'query_sets'   => array(
				'range-history' => array(
					'slug'        => 'range-history',
					'root'        => 'history',
					'topic'       => 'history',
					'source'      => 'range-search',
					'lane'        => 'repo-history',
					'mode'        => 'search',
					'query'       => 'repo:WordPress/gutenberg site editor created:2025-01-01..2025-02-01',
					'enabled'     => true,
					'status'      => 'active',
					'priority'    => 90,
					'queue_patch' => array(
						'query'     => 'repo:WordPress/gutenberg site editor created:2025-01-01..2025-02-01',
						'params'    => array( 'query' => 'repo:WordPress/gutenberg site editor created:2025-01-01..2025-02-01' ),
						'max_items' => 25,
					),
					'backfill'    => array(
						'windows' => array( array( 'since' => '2026-02-01', 'until' => '2026-03-01' ) ),
					),
					'state_key'   => 'wiki_brain_query:history:range-history',
				),
			),
		),
	),
	array(),
	null
);
$range_patch          = (array) ( $github_windowed_plan['selected'][0]['queue_patch'] ?? array() );
intel_assert( false !== strpos( (string) ( $range_patch['query'] ?? '' ), 'created:2026-02-01..2026-03-01' ), 'range-query backfill applies configured date windows in the search query' );
intel_assert( false === strpos( (string) ( $range_patch['query'] ?? '' ), 'created:2025-01-01..2025-02-01' ), 'range-query backfill replaces configured stale date qualifiers' );
intel_assert( ! isset( $range_patch['params']['since'] ) && ! isset( $range_patch['params']['until'] ), 'range-query backfill does not emit unsupported generic date params' );

$param_windowed_plan = Intelligence_Wiki_Brain_Coverage_Planner::plan(
	array(
		'root'            => 'history',
		'source_coverage' => array(
			'source_lanes' => array(
				'param-search' => array(
					'provider'     => 'param-search',
					'status'       => 'active',
					'capabilities' => array(
						'since_param' => 'date_from',
						'until_param' => 'date_to',
					),
				),
			),
			'query_sets'   => array(
				'param-history' => array(
					'slug'        => 'param-history',
					'root'        => 'history',
					'topic'       => 'history',
					'source'      => 'param-search',
					'lane'        => 'archive',
					'mode'        => 'search',
					'query'       => 'Jane history',
					'enabled'     => true,
					'status'      => 'active',
					'priority'    => 90,
					'queue_patch' => array(
						'query'     => 'Jane history',
						'params'    => array( 'query' => 'Jane history', 'since' => '2025-01-01', 'until' => '2025-02-01' ),
						'max_items' => 25,
					),
					'backfill'    => array(
						'windows' => array( array( 'since' => '2026-02-01', 'until' => '2026-03-01' ) ),
					),
					'state_key'   => 'wiki_brain_query:history:param-history',
				),
			),
		),
	),
	array(),
	null
);
$param_patch       = (array) ( $param_windowed_plan['selected'][0]['queue_patch'] ?? array() );
intel_assert( '2026-02-01' === ( $param_patch['params']['date_from'] ?? '' ), 'param backfill maps since to configured date_from key' );
intel_assert( '2026-03-01' === ( $param_patch['params']['date_to'] ?? '' ), 'param backfill maps until to configured date_to key' );
intel_assert( ! isset( $param_patch['params']['since'] ) && ! isset( $param_patch['params']['until'] ), 'param backfill removes replaced generic date params' );

$reverse_windowed_plan = Intelligence_Wiki_Brain_Coverage_Planner::plan(
	array(
		'root'            => 'history',
		'source_coverage' => array(
			'source_lanes' => array(
				'slack' => array(
					'provider'     => 'slack',
					'status'       => 'active',
					'capabilities' => array(
						'query_since_operator' => 'after',
						'query_until_operator' => 'before',
					),
				),
			),
			'query_sets'   => array(
				'slack-history' => array(
					'slug'        => 'slack-history',
					'root'        => 'history',
					'topic'       => 'history',
					'source'      => 'slack',
					'lane'        => 'scoped-slack',
					'mode'        => 'search',
					'query'       => 'from:@jdoe',
					'enabled'     => true,
					'status'      => 'active',
					'priority'    => 90,
					'queue_patch' => array(
						'query'     => 'from:@jdoe',
						'params'    => array( 'query' => 'from:@jdoe' ),
						'max_items' => 100,
					),
					'backfill'    => array(
						'since'     => '2026-01-01',
						'until'     => '2026-04-01',
						'interval'  => 'month',
						'direction' => 'newest-first',
					),
					'state_key'   => 'wiki_brain_query:history:slack-history',
				),
			),
		),
	),
	array(),
	new Intelligence_Brain_Backfill_Window_Test_Adapter()
);
intel_assert( array( '2026-03-01..2026-04-01', '2026-02-01..2026-03-01' ) === array_column( $reverse_windowed_plan['selected'], 'query_set_window' ), 'newest-first backfill selects monthly windows moving backward' );
intel_assert( array( 0, 1 ) === array_column( $reverse_windowed_plan['selected'], 'backfill_sequence' ), 'newest-first backfill carries stable queue sequence' );
intel_assert( 'wiki_brain_refill:history' === ( $reverse_windowed_plan['selected'][0]['queue_patch']['brain_backfill_progress_scope'] ?? '' ), 'windowed queue patches carry refill progress scope for runtime child windows' );

$fair_windowed_plan = Intelligence_Wiki_Brain_Coverage_Planner::plan(
	array(
		'root'            => 'history',
		'source_coverage' => array(
			'source_lanes' => array(
				'kb' => array( 'provider' => 'kb', 'status' => 'active' ),
			),
			'query_sets'   => array(
				'high-priority' => array(
					'slug'        => 'high-priority',
					'root'        => 'history',
					'topic'       => 'history',
					'source'      => 'kb',
					'lane'        => 'archive',
					'enabled'     => true,
					'status'      => 'active',
					'priority'    => 95,
					'queue_patch' => array( 'query' => 'high priority', 'params' => array( 'query' => 'high priority' ), 'max_items' => 25 ),
					'backfill'    => array( 'since' => '2026-01-01', 'until' => '2026-04-01', 'interval' => 'month', 'direction' => 'newest-first' ),
					'state_key'   => 'wiki_brain_query:history:high-priority',
				),
				'productive'    => array(
					'slug'        => 'productive',
					'root'        => 'history',
					'topic'       => 'history',
					'source'      => 'kb',
					'lane'        => 'archive',
					'enabled'     => true,
					'status'      => 'active',
					'priority'    => 80,
					'queue_patch' => array( 'query' => 'productive', 'params' => array( 'query' => 'productive' ), 'max_items' => 25 ),
					'backfill'    => array( 'since' => '2026-01-01', 'until' => '2026-04-01', 'interval' => 'month', 'direction' => 'newest-first' ),
					'state_key'   => 'wiki_brain_query:history:productive',
				),
			),
		),
	),
	array( 'limit' => 4 ),
	null
);
intel_assert( array( 'high-priority', 'productive', 'high-priority', 'productive' ) === array_column( $fair_windowed_plan['selected'], 'query_set' ), 'backfill refill interleaves query sets by window before priority' );
intel_assert( array( '2026-03-01..2026-04-01', '2026-03-01..2026-04-01', '2026-02-01..2026-03-01', '2026-02-01..2026-03-01' ) === array_column( $fair_windowed_plan['selected'], 'query_set_window' ), 'fair backfill keeps adjacent query sets on the same recent window' );

$split_windows = Intelligence_Wiki_Brain_Backfill_Saturation::split_window( '2026-05-01..2026-06-01' );
intel_assert( array( '2026-05-16..2026-06-01', '2026-05-01..2026-05-16' ) === array_map( static fn( array $window ): string => $window['since'] . '..' . $window['until'], $split_windows ), 'saturated monthly windows split newest child first' );
intel_assert( array() === Intelligence_Wiki_Brain_Backfill_Saturation::split_window( '2026-05-01..2026-05-02' ), 'one-day saturated windows are not split further' );

$missing = Intelligence_Wiki_Brains::coverage_plan( 'missing-root' );
intel_assert( false === $missing['success'], 'missing root fails cleanly' );

$cli_source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/inc/cli/class-intelligence-wiki-brain-command.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Host smoke reads source text outside a WP runtime.
intel_assert( false !== strpos( $cli_source, 'output_coverage_plan' ), 'CLI exposes coverage plan path' );
intel_assert( false !== strpos( $cli_source, 'coverage' ), 'CLI documents coverage action' );
intel_assert( false !== strpos( $cli_source, 'recurring_refill' ), 'CLI exposes scheduled-friendly recurring refill path' );
intel_assert( false !== strpos( $cli_source, 'per-root' ), 'CLI documents per-root refill cap' );
intel_assert( false !== strpos( $cli_source, 'validate_source_windows' ), 'CLI exposes source-window validation path' );
intel_assert( false !== strpos( $cli_source, 'wp intelligence wiki brain validate acme' ), 'CLI documents the brain validation command' );

echo "Wiki brain coverage/status smoke passed.\n";
