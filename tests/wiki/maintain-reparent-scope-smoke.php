<?php
/**
 * Smoke: scoped maintenance reparents stay inside their scope root.
 *
 * A direct stub_leaf reparent whose target sits outside the run's scope
 * root fails before any parent stub is created; in-root targets still move.
 * Applying a staged reparent re-checks the live scope root, so a page that
 * moved out of the root after staging is not touched.
 *
 *   php tests/wiki/maintain-reparent-scope-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Engine\AI\System\Tasks {
	class SystemTask {
		protected function resolveSystemModel( array $args ): array {
			return array(
				'provider' => 'test-provider',
				'model'    => 'test-model',
			);
		}

		protected function buildPromptFromTemplate( string $prompt_key, array $vars ): string {
			return $prompt_key;
		}

		protected function completeJob( int $job_id, array $data ): void {
			$GLOBALS['mrs_completed'][ $job_id ] = $data;
		}

		protected function failJob( int $job_id, string $message ): void {
			$GLOBALS['mrs_failed'][ $job_id ] = $message;
		}

		protected function undoEffect( array $effect ): array {
			return array( 'status' => 'skipped' );
		}
	}
}

namespace WordPress\AiClient\Results\DTO {
	class GenerativeAiResult {
		public string $text;
		public function __construct( string $text ) {
			$this->text = $text;
		}
	}
}

namespace DataMachine\Engine\AI {
	class RequestBuilder {
		public static function build( ...$args ) {
			return new \WordPress\AiClient\Results\DTO\GenerativeAiResult( (string) $GLOBALS['mrs_decision'] );
		}

		public static function resultText( \WordPress\AiClient\Results\DTO\GenerativeAiResult $result ): string {
			return $result->text;
		}
	}
}

namespace DataMachine\Engine\Tasks {
	class TaskScheduler {
		public static function scheduleBatch( ...$args ): array {
			return array();
		}
	}
}

namespace {
	require_once __DIR__ . '/_write-path-harness.php';
	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-maintain-task.php';

	echo "=== maintain-reparent-scope-smoke ===\n";

	/**
	 * Seed a scoped root with a stub leaf, plus an unrelated root.
	 */
	function mrs_seed(): array {
		wpw_reset();
		$GLOBALS['mrs_completed'] = array();
		$GLOBALS['mrs_failed']    = array();
		$root                     = wpw_post( 'woo' );
		$section                  = wpw_post( 'payments', $root );
		$other                    = wpw_post( 'shipping', $root );
		$stub                     = wpw_post( 'checkout', $section );
		$elsewhere                = wpw_post( 'handbook' );
		return compact( 'root', 'section', 'other', 'stub', 'elsewhere' );
	}

	function mrs_apply_stub( array $ids, string $target, int $job_id ): void {
		$GLOBALS['mrs_decision'] = wp_json_encode( array(
			'action'      => 'reparent',
			'target_slug' => $target,
			'reason'      => 'test',
		) );
		( new Intelligence_Wiki_Maintain_Task() )->executeTask( $job_id, array(
			'mode'               => 'apply',
			'kind'               => 'stub_leaf',
			'scope_root_post_id' => $ids['root'],
			'scope_post_ids'     => array( $ids['section'], $ids['other'], $ids['stub'] ),
			'stub'               => array(
				'post_id'      => $ids['stub'],
				'slug'         => 'checkout',
				'title'        => 'Checkout',
				'word_count'   => 0,
				'parent_id'    => $ids['section'],
				'parent_title' => 'Payments',
			),
		) );
	}

	echo "\n[1] direct reparent to a new path outside the scope root\n";
	$ids   = mrs_seed();
	$count = count( $GLOBALS['__posts'] );
	mrs_apply_stub( $ids, 'other-root/x', 2001 );
	wpw_assert( isset( $GLOBALS['mrs_failed'][2001] ), 'job failed' );
	wpw_assert( $count === count( $GLOBALS['__posts'] ), 'no parent stubs created' );
	wpw_assert( $ids['section'] === $GLOBALS['__posts'][ $ids['stub'] ]->post_parent, 'stub not moved' );

	echo "\n[2] direct reparent to an existing page in another root\n";
	$ids = mrs_seed();
	mrs_apply_stub( $ids, (string) $ids['elsewhere'], 2002 );
	wpw_assert( isset( $GLOBALS['mrs_failed'][2002] ), 'job failed for numeric out-of-root target' );
	wpw_assert( $ids['section'] === $GLOBALS['__posts'][ $ids['stub'] ]->post_parent, 'stub not moved' );

	$ids = mrs_seed();
	mrs_apply_stub( $ids, 'handbook', 2003 );
	wpw_assert( isset( $GLOBALS['mrs_failed'][2003] ), 'job failed for path out-of-root target' );
	wpw_assert( $ids['section'] === $GLOBALS['__posts'][ $ids['stub'] ]->post_parent, 'stub not moved' );

	echo "\n[3] direct reparent inside the scope root still works\n";
	$ids = mrs_seed();
	mrs_apply_stub( $ids, 'woo/shipping', 2004 );
	wpw_assert( empty( $GLOBALS['mrs_failed'] ), 'no failure: ' . implode( '; ', $GLOBALS['mrs_failed'] ) );
	wpw_assert( 'reparent' === ( $GLOBALS['mrs_completed'][2004]['action'] ?? '' ), 'reparent applied' );
	wpw_assert( $ids['other'] === $GLOBALS['__posts'][ $ids['stub'] ]->post_parent, 'stub moved under in-root target' );

	echo "\n[4] staged reparent re-checks the live scope root at apply time\n";
	$ids = mrs_seed();
	// After staging, the target section was moved out of the scoped root.
	$GLOBALS['__posts'][ $ids['other'] ]->post_parent = $ids['elsewhere'];
	$r = Intelligence_Wiki_Maintenance_Pending_Action::apply_pending_action( array(
		'action'             => 'reparent',
		'post_id'            => $ids['stub'],
		'new_parent_id'      => $ids['other'],
		'scope_root_post_id' => $ids['root'],
		'scope_post_ids'     => array( $ids['section'], $ids['other'], $ids['stub'] ),
	) );
	wpw_assert( empty( $r['success'] ), 'apply refused' );
	wpw_assert( $ids['section'] === $GLOBALS['__posts'][ $ids['stub'] ]->post_parent, 'stub not moved' );

	$ids = mrs_seed();
	$r   = Intelligence_Wiki_Maintenance_Pending_Action::apply_pending_action( array(
		'action'             => 'reparent',
		'post_id'            => $ids['stub'],
		'new_parent_id'      => $ids['other'],
		'scope_root_post_id' => $ids['root'],
		'scope_post_ids'     => array( $ids['section'], $ids['other'], $ids['stub'] ),
	) );
	wpw_assert( ! empty( $r['success'] ), 'in-root staged reparent applies' );
	wpw_assert( $ids['other'] === $GLOBALS['__posts'][ $ids['stub'] ]->post_parent, 'stub moved' );

	echo "\n=== maintain-reparent-scope-smoke: ALL PASS ===\n";
}
