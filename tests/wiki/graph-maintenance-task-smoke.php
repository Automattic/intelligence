<?php
/**
 * Smoke tests for deterministic wiki graph maintenance decisions.
 *
 * Runs via:
 *
 *   php tests/wiki/graph-maintenance-task-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

function __( $text, $_domain = 'default' ) { return $text; }
function sanitize_title( string $title ): string {
	$title = strtolower( trim( $title ) );
	$title = preg_replace( '/[^a-z0-9]+/', '-', $title );
	return trim( (string) $title, '-' );
}
function sanitize_key( string $key ): string { return sanitize_title( str_replace( '_', '-', $key ) ); }
function sanitize_text_field( string $text ): string { return trim( $text ); }
function sanitize_textarea_field( string $text ): string { return trim( $text ); }
function wp_json_encode( $value ) { return json_encode( $value ); }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

class WP_Error {
	public function __construct( public string $code, public string $message ) {}
	public function get_error_message(): string { return $this->message; }
}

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

namespace DataMachine\Engine\AI\Actions {
	class PendingActionStore {
		public static array $rows = array();

		public static function list( array $_args ): array {
			return self::$rows;
		}
	}

	class ResolvePendingActionAbility {
		public static array $calls = array();

		public static function execute( array $input ): array {
			self::$calls[] = $input;
			return array( 'success' => true );
		}
	}
}
PHP );

require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-store.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-write-policy.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-maintenance-task.php';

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

\DataMachine\Engine\AI\Actions\PendingActionStore::$rows = array(
	array_merge( array( 'action_id' => 'pa-self' ), $self_relation ),
	array_merge( array( 'action_id' => 'pa-confidence' ), $confidence_only ),
	array_merge( array( 'action_id' => 'pa-review' ), $manual ),
	array_merge( array( 'action_id' => 'pa-review-duplicate' ), $manual ),
);
$task = new Intelligence_Wiki_Graph_Maintenance_Task();
$task->executeTask( 99, array( 'apply' => true, 'limit' => 10 ) );
$result = $task->completed[0][1] ?? array();
intel_assert( 4 === (int) ( $result['inspected'] ?? 0 ), 'maintenance inspects pending graph actions' );
intel_assert( 3 === (int) ( $result['rejected'] ?? 0 ), 'maintenance rejects safe junk, old policy misses, and duplicate exceptions when apply is enabled' );
intel_assert( 1 === count( $result['pending'] ?? array() ), 'maintenance leaves ambiguous graph actions pending' );
intel_assert( 'rejected' === ( \DataMachine\Engine\AI\Actions\ResolvePendingActionAbility::$calls[0]['decision'] ?? '' ), 'maintenance resolves safe rejection through PendingActions' );
intel_assert( 'rejected' === ( \DataMachine\Engine\AI\Actions\ResolvePendingActionAbility::$calls[1]['decision'] ?? '' ), 'maintenance resolves duplicate exception through PendingActions' );
intel_assert( 'non_reviewable_policy_miss' === ( $result['safe'][1]['reason'] ?? '' ), 'old policy miss rejection is explained in maintenance output' );
intel_assert( 'duplicate_pending_exception' === ( $result['safe'][2]['reason'] ?? '' ), 'duplicate exception rejection is explained' );

\DataMachine\Engine\AI\Actions\PendingActionStore::$rows = array( array_merge( array( 'action_id' => 'pa-review' ), $manual ) );
$task = new Intelligence_Wiki_Graph_Maintenance_Task();
$task->executeTask( 100, array( 'apply' => true, 'limit' => 10, 'emit_ai_payload' => true, 'ai_review_limit' => 5 ) );
$result = $task->completed[0][1] ?? array();
intel_assert( 'wiki_graph_exception_review' === ( $result['output_data_packets'][0]['type'] ?? '' ), 'maintenance emits AI review packet for semantic backlog' );
intel_assert( true === (bool) ( $result['suppress_result_packet'] ?? false ), 'maintenance suppresses default result packet during AI handoff' );

\DataMachine\Engine\AI\Actions\ResolvePendingActionAbility::$calls = array();
$task = new Intelligence_Wiki_Graph_Maintenance_Task();
$task->executeTask(
	101,
	array(
		'phase'        => 'apply_ai_decisions',
		'apply'        => true,
		'review_limit' => 10,
		'data_packets' => array(
			array(
				'type' => 'ai_response',
				'data' => array(
					'body' => json_encode(
						array(
							'decisions' => array(
								array(
									'action_id'       => 'pa-review',
									'decision'        => 'reject',
									'reason'          => 'evidence is only a co-mention',
									'evidence'        => 'quote',
									'consulted_agent' => 'acme-wiki',
								),
								array(
									'action_id' => 'pa-keep',
									'decision'  => 'keep_pending',
								),
							),
						)
					),
				),
			),
		),
	)
);
$result = $task->completed[0][1] ?? array();
intel_assert( 1 === (int) ( $result['rejected'] ?? 0 ), 'AI finalizer applies reject decisions through PendingActions' );
intel_assert( 1 === (int) ( $result['kept_pending'] ?? 0 ), 'AI finalizer leaves keep_pending decisions unresolved' );
intel_assert( 'rejected' === ( \DataMachine\Engine\AI\Actions\ResolvePendingActionAbility::$calls[0]['decision'] ?? '' ), 'AI finalizer resolves rejected action through PendingActions' );
intel_assert( 'system:wiki-graph-maintain-ai-review' === ( \DataMachine\Engine\AI\Actions\ResolvePendingActionAbility::$calls[0]['resolver'] ?? '' ), 'AI finalizer records maintenance AI resolver' );

echo "\nWiki graph maintenance smoke passed.\n";
