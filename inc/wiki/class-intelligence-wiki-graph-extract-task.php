<?php
/**
 * Wiki Graph Extract Task.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use DataMachine\Engine\AI\System\Tasks\SystemTask;

class Intelligence_Wiki_Graph_Extract_Task extends SystemTask {

	/**
	 * @return string
	 */
	public function getTaskType(): string {
		return 'wiki_graph_extract';
	}

	/**
	 * {@inheritDoc}
	 */
	public static function getTaskMeta(): array {
		return array(
			'label'           => 'Wiki Graph Extract',
			'description'     => 'Root-scoped semantic graph extraction primitive. Pass root, dry_run=1, and stage_exceptions=1 from per-brain workflows; auto_write must be explicitly enabled by an operator.',
			'setting_key'     => null,
			'default_enabled' => true,
			'trigger'         => 'On demand via CLI or scheduled per brain root; defaults to dry-run review mode',
			'trigger_type'    => 'manual_or_background',
			'supports_run'    => true,
		);
	}

	/**
	 * Execute graph extraction through the existing extractor and write policy.
	 *
	 * @param int   $jobId  Job ID.
	 * @param array $params Task params.
	 */
	public function executeTask( int $jobId, array $params ): void {
		$root = Intelligence_Wiki_Graph_Store::normalize_root( (string) ( $params['root'] ?? $params['root_path'] ?? '' ) );
		if ( '' === $root ) {
			// @phpstan-ignore-next-line Provided by the Data Machine SystemTask base class at runtime.
			$this->failJob( $jobId, 'wiki_graph_extract requires a root.' );
			return;
		}

		$brain = Intelligence_Wiki_Brains::get( $root );
		if ( ! $brain ) {
			// @phpstan-ignore-next-line Provided by the Data Machine SystemTask base class at runtime.
			$this->failJob( $jobId, 'Wiki brain not found for root: ' . $root );
			return;
		}

		$dry_run    = array_key_exists( 'dry_run', $params ) ? (bool) $params['dry_run'] : true;
		$auto_write = array_key_exists( 'auto_write', $params ) ? (bool) $params['auto_write'] : false;
		if ( ! $dry_run && ! $auto_write ) {
			// @phpstan-ignore-next-line Provided by the Data Machine SystemTask base class at runtime.
			$this->failJob( $jobId, 'wiki_graph_extract requires dry_run=1 or auto_write=1.' );
			return;
		}

		$candidate = Intelligence_Wiki_Graph_Extractor::extract_candidates(
			array(
				'root'  => $root,
				'limit' => max( 1, min( 100, (int) ( $params['limit'] ?? 10 ) ) ),
			)
		);

		if ( empty( $candidate['success'] ) && empty( $candidate['candidate'] ) ) {
			// @phpstan-ignore-next-line Provided by the Data Machine SystemTask base class at runtime.
			$this->failJob( $jobId, (string) ( $candidate['message'] ?? 'Graph extraction failed.' ) );
			return;
		}

		$result = Intelligence_Wiki_Graph_Write_Policy::run(
			$root,
			(array) ( $candidate['candidate'] ?? array() ),
			(array) ( $brain['graph_config'] ?? array() ),
			array(
				'auto_write'       => $auto_write,
				'stage_exceptions' => array_key_exists( 'stage_exceptions', $params ) ? (bool) $params['stage_exceptions'] : true,
				'dry_run'          => $dry_run,
			)
		);

		// @phpstan-ignore-next-line Provided by the Data Machine SystemTask base class at runtime.
		$this->completeJob(
			$jobId,
			array(
				'root'       => $root,
				'task_type'  => $this->getTaskType(),
				'params'     => array(
					'limit'            => (int) ( $candidate['limit'] ?? ( $params['limit'] ?? 10 ) ),
					'dry_run'          => $dry_run,
					'auto_write'       => $auto_write,
					'stage_exceptions' => array_key_exists( 'stage_exceptions', $params ) ? (bool) $params['stage_exceptions'] : true,
				),
				'extraction' => array(
					'mode'       => (string) ( $candidate['mode'] ?? 'candidate-review' ),
					'page_count' => (int) ( $candidate['page_count'] ?? 0 ),
				),
				'result'     => $result,
			)
		);
	}
}
