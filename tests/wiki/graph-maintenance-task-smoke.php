<?php
/**
 * Smoke tests for the maintenance tasks that decide pending actions, using the
 * real Agents API store and resolver.
 *
 *   php tests/wiki/graph-maintenance-task-smoke.php
 *
 * @package Intelligence\Tests
 */

require_once dirname( __DIR__ ) . '/_agents-api-approvals.php';

/** The wiki graph is empty. Everything else goes to the real pending action tables. */
class Intelligence_Empty_Graph_WPDB extends wpdb {
	public function get_row( string $_sql, string $_format = ARRAY_A ): ?array { return null; }
	public function get_results( string $sql, string $format ): array {
		return str_contains( $sql, 'intelligence_wiki_graph' ) ? array() : parent::get_results( $sql, $format );
	}
}
$GLOBALS['wpdb'] = new Intelligence_Empty_Graph_WPDB();

function sanitize_key( string $key ): string { return sanitize_title( str_replace( '_', '-', $key ) ); }
function sanitize_text_field( string $text ): string { return trim( $text ); }
function sanitize_textarea_field( string $text ): string { return trim( $text ); }

eval( <<<'PHP'
namespace DataMachine\Engine\AI\System\Tasks {
	abstract class SystemTask {
		public array $completed = array();
		public array $failed = array();

		abstract public function getTaskType(): string;

		public function completeJob( int $jobId, array $result ): void {
			$this->completed[] = array( $jobId, $result );
		}

		public function failJob( int $jobId, string $message ): void {
			$this->failed[] = array( $jobId, $message );
		}
	}
}
PHP );

require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-store.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-write-policy.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-provenance.php';
abstract class Intelligence_Wiki_Ability_Base {}
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-upsert-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-maintenance-task.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-generated-page-decision-task.php';

function intel_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

echo "Wiki graph maintenance smoke\n";

$self_relation = array(
	'apply_input' => array(
		'root'    => 'woocommerce',
		'payload' => array(
			'relations' => array(
				array(
					'subject'     => 'woocommerce:proposal:example-proposal',
					'predicate'   => 'proposes',
					'object_kind' => 'entity',
					'object'      => 'woocommerce:proposal:example-proposal',
				),
			),
		),
	),
);
$decision = Intelligence_Wiki_Graph_Maintenance_Task::classifyPendingAction( $self_relation );
intel_assert( 'reject' === ( $decision['action'] ?? '' ), 'self-relation graph exception is auto-rejected' );
intel_assert( 'self_relation' === ( $decision['reason'] ?? '' ), 'self-relation rejection is explained' );

$validator_rejected = array(
	'apply_input' => array(
		'root'    => 'woocommerce',
		'reasons' => array( 'validator_rejected' ),
		'payload' => array(
			'relations' => array(
				array(
					'subject'     => 'woocommerce:product:cart-and-checkout-blocks',
					'predicate'   => 'blocks-adoption-of',
					'object_kind' => 'entity',
					'object'      => 'woocommerce:adoption-barrier:weak-evidence',
				),
			),
		),
	),
);
$decision = Intelligence_Wiki_Graph_Maintenance_Task::classifyPendingAction( $validator_rejected );
intel_assert( 'reject' === ( $decision['action'] ?? '' ), 'validator-rejected graph exception is auto-rejected' );
intel_assert( 'validator_rejected' === ( $decision['reason'] ?? '' ), 'validator rejection reason is preserved' );

$confidence_only = array(
	'apply_input' => array(
		'root'    => 'woocommerce',
		'reasons' => array( 'confidence_below_threshold' ),
		'payload' => array(
			'relations' => array(
				array(
					'subject'     => 'woocommerce:product:cart-and-checkout-blocks',
					'predicate'   => 'contributes-to',
					'object_kind' => 'entity',
					'object'      => 'woocommerce:signal:example-signal',
				),
			),
		),
	),
);
$decision = Intelligence_Wiki_Graph_Maintenance_Task::classifyPendingAction( $confidence_only );
intel_assert( 'reject' === ( $decision['action'] ?? '' ), 'non-reviewable old policy misses are auto-rejected' );
intel_assert( 'non_reviewable_policy_miss' === ( $decision['reason'] ?? '' ), 'old policy miss rejection is explained' );

$manual = array(
	'apply_input' => array(
		'root'    => 'woocommerce',
		'reasons' => array( 'validator_review_required' ),
		'payload' => array(
			'relations' => array(
				array(
					'subject'     => 'woocommerce:product:cart-and-checkout-blocks',
					'predicate'   => 'contributes-to',
					'object_kind' => 'entity',
					'object'      => 'woocommerce:signal:example-signal',
				),
			),
		),
	),
);
$decision = Intelligence_Wiki_Graph_Maintenance_Task::classifyPendingAction( $manual );
intel_assert( 'manual_review' === ( $decision['action'] ?? '' ), 'semantic conflicts remain pending' );

$mixed_reviewable = $manual;
$mixed_reviewable['apply_input']['reasons'][] = 'confidence_below_threshold';
$decision = Intelligence_Wiki_Graph_Maintenance_Task::classifyPendingAction( $mixed_reviewable );
intel_assert( 'manual_review' === ( $decision['action'] ?? '' ), 'reviewable conflicts still reach AI even with confidence noise' );

// From here the tasks decide actions kept in the real store. Handlers record what they apply.
$applied = array();
add_filter(
	'wp_agent_pending_action_handlers',
	static function () use ( &$applied ): array {
		$apply = static function ( array $input ) use ( &$applied ): array {
			$applied[] = $input;
			return array( 'success' => true );
		};
		$never = static fn(): bool => false; // No signed-in user may decide.
		return array(
			'wiki_graph_exception'                      => Intelligence_Pending_Actions::handler( $apply, $never ),
			'intelligence_wiki_generated_page_decision' => Intelligence_Pending_Actions::handler( $apply, $never ),
		);
	}
);

/** Stage an action the way a scheduled job does, with no user. */
function intel_stage( string $kind, array $row ): string {
	return \DataMachine\Engine\AI\Actions\PendingActionHelper::stage(
		array(
			'action_id'   => Intelligence_Pending_Actions::generate_id(),
			'kind'        => $kind,
			'summary'     => 'x',
			'apply_input' => $row['apply_input'],
			'user_id'     => 0,
		)
	)['action_id'];
}

function intel_run( $task, array $params ): array {
	$task->executeTask( 99, $params );
	return $task->completed[0][1] ?? array();
}

$GLOBALS['intel_user'] = 0;

$self       = intel_stage( 'wiki_graph_exception', $self_relation );
$confidence = intel_stage( 'wiki_graph_exception', $confidence_only );
$reviews    = array( intel_stage( 'wiki_graph_exception', $manual ), intel_stage( 'wiki_graph_exception', $manual ) );

$result = intel_run( new Intelligence_Wiki_Graph_Maintenance_Task(), array( 'limit' => 10 ) );
intel_assert( 4 === $result['inspected'] && 'pending' === intel_action( $self )->get_status(), 'a dry run decides nothing' );

$result = intel_run( new Intelligence_Wiki_Graph_Maintenance_Task(), array( 'apply' => true, 'limit' => 10 ) );
intel_assert( 3 === $result['rejected'] && array() === $result['errors'], 'safe junk, old policy misses and duplicates are rejected' );
intel_assert( 'rejected' === intel_action( $self )->get_status() && 'rejected' === intel_action( $confidence )->get_status(), 'the rejections are stored' );
intel_assert( 'system:wiki-graph-maintain' === intel_action( $self )->get_resolver(), 'they are recorded as decided by the task' );
intel_assert( 1 === count( $result['pending'] ) && array() === $applied, 'the ambiguous action stays pending and nothing is applied' );

$review = array_values( array_filter( $reviews, static fn( string $id ): bool => 'pending' === intel_action( $id )->get_status() ) )[0];
$result = intel_run( new Intelligence_Wiki_Graph_Maintenance_Task(), array( 'apply' => true, 'limit' => 10, 'emit_ai_payload' => true, 'ai_review_limit' => 5 ) );
intel_assert( 'wiki_graph_exception_review' === ( $result['output_data_packets'][0]['type'] ?? '' ), 'the semantic backlog is handed to AI review' );
intel_assert( true === (bool) ( $result['suppress_result_packet'] ?? false ), 'the default result packet is suppressed for the handoff' );

$second    = intel_stage( 'wiki_graph_exception', $manual );
$kept      = intel_stage( 'wiki_graph_exception', $manual );
$generated = intel_stage( 'intelligence_wiki_generated_page_decision', $manual );
$why       = array(
	'reason'          => 'evidence is only a co-mention',
	'evidence'        => 'quote',
	'consulted_agent' => 'acme-wiki',
);
$decisions = array(
	array( 'action_id' => $review, 'decision' => 'accept' ) + $why,
	array( 'action_id' => $second, 'decision' => 'reject' ) + $why,
	array( 'action_id' => $kept, 'decision' => 'keep_pending' ),
	array( 'action_id' => $generated, 'decision' => 'accept' ) + $why,
);
$ai_params = array(
	'phase'        => 'apply_ai_decisions',
	'apply'        => true,
	'review_limit' => 10,
	'data_packets' => array(
		array(
			'type' => 'ai_response',
			'data' => array( 'body' => json_encode( array( 'decisions' => $decisions ) ) ),
		),
	),
);
$result = intel_run( new Intelligence_Wiki_Graph_Maintenance_Task(), $ai_params );
intel_assert( 1 === $result['accepted'] && 1 === $result['rejected'] && 1 === $result['kept_pending'], 'AI decisions are carried out' );
intel_assert( array( $manual['apply_input'] ) == $applied, 'the accepted input is applied once' );
foreach ( array( $review => 'accepted', $second => 'rejected' ) as $action_id => $status ) {
	$action = intel_action( $action_id );
	intel_assert( $status === $action->get_status() && 'system:wiki-graph-maintain-ai-review' === $action->get_resolver(), "{$status} by the AI review" );
	intel_assert( $why == ( $action->get_resolution_result()['review'] ?? null ), "the {$status} action keeps the reason, evidence and consulted agent" );
}
intel_assert( 'pending' === intel_action( $kept )->get_status(), 'keep_pending decides nothing' );
intel_assert( 'pending' === intel_action( $generated )->get_status() && $generated === $result['errors'][0]['action_id'], 'the graph AI review cannot decide a generated page' );

$result = intel_run( new Intelligence_Wiki_Graph_Maintenance_Task(), $ai_params );
intel_assert( 0 === $result['accepted'] && 1 === count( $applied ), 'the same AI decisions cannot be applied again' );

echo "\nGenerated page decisions\n";
$page_input = array(
	'input'      => array( 'title' => 'Editor Bug Reporting', 'parent' => 'acme/editor' ),
	'candidates' => array( array( 'id' => 72, 'post_id' => 72, 'title' => 'Editor Bug Reporting', 'slug' => 'editor-bug-reporting', 'path' => 'acme/editor/editor-bug-reporting' ) ),
);
$safe   = Intelligence_Wiki_Generated_Page_Decision_Task::classifyPendingAction( array( 'apply_input' => $page_input ) );
intel_assert( 'manual_review' !== ( $safe['action'] ?? 'manual_review' ), 'an exact match is safe to accept' );
$page   = intel_stage( 'intelligence_wiki_generated_page_decision', array( 'apply_input' => $page_input ) );
$result = intel_run( new Intelligence_Wiki_Generated_Page_Decision_Task(), array( 'apply' => true ) );
intel_assert( 1 === $result['accepted'] && $page_input == end( $applied ), 'the task applies it' );
intel_assert( 'system:wiki-generated-page-decision' === intel_action( $page )->get_resolver(), 'it is recorded as decided by the task' );
intel_assert( is_wp_error( Intelligence_Pending_Actions::decide_as_task( Intelligence_Pending_Actions::TASK_GENERATED_PAGE_DECISION, $kept, false ) ), 'the task cannot decide a graph exception' );
intel_assert( is_wp_error( Intelligence_Pending_Actions::decide_as_task( 'wiki-other', $kept, false ) ), 'an unknown task cannot decide anything' );

$GLOBALS['intel_user_caps'][2] = array();
intel_assert( is_wp_error( intel_decide( $kept, 'rejected', 2, array( 'actor_type' => 'system', 'actor_key' => 'wiki-graph-maintain' ) ) ), 'a person cannot pose as a task through context' );
intel_assert( 'pending' === intel_action( $kept )->get_status(), 'the action stays pending after every refusal' );

add_filter( 'agents_api_enable_default_store', static fn(): bool => false );
foreach ( array( new Intelligence_Wiki_Graph_Maintenance_Task(), new Intelligence_Wiki_Generated_Page_Decision_Task() ) as $task ) {
	$task->executeTask( 1, array() );
	intel_assert( Intelligence_Pending_Actions::UNAVAILABLE === ( $task->failed[0][1] ?? '' ) && array() === $task->completed, $task->getTaskType() . ' fails clearly without a store' );
}

echo "\nWiki graph maintenance smoke passed.\n";
