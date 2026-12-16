<?php
/**
 * Wiki Maintain Task
 *
 * Root-scoped structural maintenance of the Intelligence wiki: detect
 * stub leaves and duplicate-titled siblings within one subtree, ask AI
 * for a per-issue recommendation, and apply mechanically.
 *
 * Operates on wiki articles and their parent/child hierarchy, with
 * Intelligence's existing `wiki_*` abilities as the apply surface and
 * Data Machine's `SystemTask` undo system as the change log.
 *
 * Workflow:
 *
 *   1. SCAN  (parent job)
 *      - Snapshot user-curated wiki articles into engine_data.
 *      - Run Intelligence_Wiki_Health_Analyzer to surface issues.
 *      - For each issue, schedule an APPLY child job via
 *        TaskScheduler::scheduleBatch.
 *
 *   2. APPLY (child jobs, fan-out)
 *      - One AI call per issue, returns a structured decision.
 *      - Decisions execute via wiki_move / wiki_delete (v1 supported set).
 *      - Each effect recorded in engine_data['effects'] for undo replay.
 *
 *   3. UNDO  (on demand via `wp datamachine system task undo <jobId>`)
 *      - SystemTask::undo() walks child jobs in reverse, calls
 *        undoEffect() per recorded effect — wiki_post_parent_changed
 *        restores parent_id, wiki_post_deleted resurrects the post
 *        from the snapshot.
 *
 * v1 scope (deliberately tight):
 *   - Stub leaves: short articles with zero inbound wikilinks. Action:
 *     AI either reparents under a suggested parent OR confirms deletion.
 *   - Duplicate titles: only auto-applied when SimilarityEngine
 *     strategy='exact' AND AI confidence='high'. Otherwise surfaced
 *     for manual review (no mutation, no effect recorded).
 *   - Over-broad parents: surfaced in the scan report, not auto-acted.
 *   - No content merges, no description rewrites — those land in v2.
 *
 * Product strategy:
 *   - Domain brain pipelines create domain knowledge under roots
 *     such as `personal/`, `woocommerce/`, and `acme/`.
 *   - Each domain wiki agent should maintain its own root through a
 *     `maintain` workflow, with a root-specific rubric and approval
 *     posture.
 *   - `wiki_maintain` is the low-level scanner/repair primitive those
 *     workflows may call; it is not a product-level global auto-maintainer.
 *
 * Trigger model: manual or scheduled/background. Prefer root-scoped runs:
 *   `studio wp datamachine system run wiki_maintain --param=root_path:woocommerce --param=dry_run:1`
 *
 * @package Intelligence\Wiki
 * @since   0.13.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use DataMachine\Engine\AI\RequestBuilder;
use DataMachine\Engine\AI\System\Tasks\SystemTask;
use DataMachine\Engine\Tasks\TaskScheduler;

require_once __DIR__ . '/class-intelligence-wiki-maintenance-analyzer.php';
require_once __DIR__ . '/class-intelligence-wiki-maintenance-pending-action.php';
require_once __DIR__ . '/class-intelligence-wiki-semantic-dedupe-analyzer.php';

/**
 * @method void completeJob( int $job_id, array $data )
 * @method void failJob( int $job_id, string $message )
 */
class Intelligence_Wiki_Maintain_Task extends SystemTask {

	/**
	 * Effect type: a wiki article was reparented.
	 *
	 * Payload:
	 *   target.post_id        Article that was moved.
	 *   previous_parent_id    Parent before the move.
	 *
	 * @var string
	 */
	private const EFFECT_PARENT_CHANGED = 'wiki_post_parent_changed';

	/**
	 * Effect type: a wiki article was trashed (soft delete).
	 *
	 * Payload:
	 *   target.post_id        Article that was trashed.
	 *
	 * Undo restores via wp_untrash_post(). The article was in 'publish'
	 * status before the trash, so untrash brings it back live.
	 *
	 * @var string
	 */
	private const EFFECT_POST_TRASHED = 'wiki_post_trashed';

	/**
	 * PendingAction kinds that belong in the maintainer review queue.
	 *
	 * @var string[]
	 */
	private const MAINTAINER_PENDING_DECISION_KINDS = array(
		'intelligence_wiki_generated_page_decision',
		'intelligence_wiki_private_identifier_review',
		'wiki_graph_exception',
	);

	/**
	 * Default score floor for surfaced-only semantic overlap candidates.
	 *
	 * @var float
	 */
	private const DEFAULT_SEMANTIC_DEDUPE_THRESHOLD = 0.64;

	/**
	 * Data Machine processed-items source lane used for background review dedupe.
	 *
	 * @var string
	 */
	private const PROCESSED_SOURCE_TYPE = 'wiki_maintain';

	/**
	 * @return string
	 */
	public function getTaskType(): string {
		return 'wiki_maintain';
	}

	/**
	 * {@inheritDoc}
	 */
	public static function getTaskMeta(): array {
		return array(
			'label'           => 'Wiki Maintain',
			'description'     => 'Root-scoped wiki scanner/repair primitive. Pass root_path (for example personal, woocommerce, or acme) and dry_run=1 to inspect one subtree before any fan-out apply work. Supports domain-brain background workflows with processed-item review windows and PendingAction staging; it never generates source wiki pages or graph facts and is not global whole-wiki automation.',
			'setting_key'     => null,
			'default_enabled' => true,
			'trigger'         => 'On demand via CLI or scheduled per brain root; prefer root_path-scoped dry-runs',
			'trigger_type'    => 'manual_or_background',
			'supports_run'    => true,
		);
	}

	/**
	 * Allow maintain workflows embedded in Data Machine flows to pass review-window knobs.
	 *
	 * @return string[]
	 */
	public function getFlowStepConfigPassthrough(): array {
		return array(
			'root_path',
			'root_post_id',
			'dry_run',
			'stage_pending_actions',
			'min_words',
			'similarity_threshold',
			'semantic_threshold',
			'background',
			'brain_root',
			'processed_flow_step_id',
			'processed_max_age_days',
			'limit',
			'review_limit',
			'pending_decision_limit',
			'organize_taxonomy',
			'autonomous_taxonomy_apply',
			'organize_limit',
		);
	}

	/**
	 * @return bool
	 */
	public function supportsUndo(): bool {
		return true;
	}

	/**
	 * Build a dry-run semantic dedupe preview for one wiki root.
	 *
	 * @param array $params Preview params. Supports root_path/root_post_id and semantic_threshold.
	 * @return array
	 */
	public function previewSemanticDedupe( array $params ): array {
		$scope = $this->resolveScope( $params );
		if ( ! empty( $scope['error'] ) ) {
			return array(
				'success' => false,
				'message' => (string) $scope['error'],
			);
		}

		if ( empty( $scope['scoped'] ) ) {
			return array(
				'success' => false,
				'message' => 'wiki_maintain semantic dedupe requires root_path or root_post_id.',
			);
		}

		$scope_root_id = (int) $scope['root_post_id'];
		$scope_ids     = (array) $scope['post_ids'];
		$eligible_ids  = $scope_root_id > 0 ? array_values( array_diff( $scope_ids, array( $scope_root_id ) ) ) : $scope_ids;
		$snapshot      = $this->filterSnapshotToScope( $this->buildSnapshot(), $eligible_ids );
		$threshold     = (float) ( $params['semantic_threshold'] ?? self::DEFAULT_SEMANTIC_DEDUPE_THRESHOLD );

		return array(
			'success'        => true,
			'mode'           => 'semantic_dedupe_preview',
			'dry_run'        => true,
			'scope'          => $scope,
			'snapshot_count' => count( $snapshot ),
			'threshold'      => $threshold,
			'candidates'     => Intelligence_Wiki_Semantic_Dedupe_Analyzer::find_candidates( $snapshot, $scope_root_id, $threshold ),
			'mutations'      => array(),
		);
	}

	/**
	 * Register the PendingAction handler for staged maintenance mutations.
	 *
	 * @param array $handlers Current handler map.
	 * @return array
	 */
	public static function register_pending_action_handler( array $handlers ): array {
		if ( isset( $handlers[ Intelligence_Wiki_Maintenance_Pending_Action::KIND ] ) ) {
			return $handlers;
		}

		$handlers[ Intelligence_Wiki_Maintenance_Pending_Action::KIND ] = array(
			'apply'       => array( Intelligence_Wiki_Maintenance_Pending_Action::class, 'apply_pending_action' ),
			'can_resolve' => array( Intelligence_Wiki_Maintenance_Pending_Action::class, 'can_resolve_pending_action' ),
		);

		return $handlers;
	}

	public static function apply_pending_action( array $apply_input ): array {
		return Intelligence_Wiki_Maintenance_Pending_Action::apply_pending_action( $apply_input );
	}

	public static function can_resolve_pending_action( array $payload, string $decision, int $user_id ) {
		return Intelligence_Wiki_Maintenance_Pending_Action::can_resolve_pending_action( $payload, $decision, $user_id );
	}

	/**
	 * Execute the task.
	 *
	 * Two modes:
	 *
	 *   - mode='scan' (default, parent-job entry): runs the analyzer,
	 *     snapshots state, fans out per-issue child jobs.
	 *
	 *   - mode='apply' (child-job entry): handles ONE issue. Calls AI
	 *     once for a decision, applies it, records the effect.
	 *
	 * @param int   $jobId  Job ID.
	 * @param array $params Task params.
	 */
	public function executeTask( int $jobId, array $params ): void {
		$mode = (string) ( $params['mode'] ?? 'scan' );

		if ( 'apply' === $mode ) {
			$this->executeApply( $jobId, $params );
			return;
		}

		$this->executeScan( $jobId, $params );
	}

	// ─── Scan phase ───────────────────────────────────────────────────

	/**
	 * Parent-job entry. Discovers issues and fans out apply jobs.
	 *
	 * @param int   $jobId  Parent job ID.
	 * @param array $params Task params.
	 */
	private function executeScan( int $jobId, array $params ): void {
		$min_words             = (int) ( $params['min_words'] ?? Intelligence_Wiki_Health_Analyzer::DEFAULT_STUB_WORD_COUNT );
		$threshold             = (float) ( $params['similarity_threshold'] ?? Intelligence_Wiki_Health_Analyzer::DEFAULT_TITLE_SIMILARITY_THRESHOLD );
		$dry_run               = ! empty( $params['dry_run'] );
		$stage_pending_actions = ! empty( $params['stage_pending_actions'] );
		$background            = ! empty( $params['background'] );
		$organize_taxonomy     = ! empty( $params['organize_taxonomy'] );
		$autonomous_taxonomy   = ! empty( $params['autonomous_taxonomy_apply'] );

		$scope = $this->resolveScope( $params );
		if ( ! empty( $scope['error'] ) ) {
			$this->failJob( $jobId, (string) $scope['error'] );
			return;
		}

		if ( $background && empty( $scope['scoped'] ) ) {
			$this->failJob( $jobId, 'wiki_maintain background mode requires root_path or root_post_id.' );
			return;
		}

		$scope_root_id = (int) $scope['root_post_id'];
		$scope_ids     = (array) $scope['post_ids'];
		$eligible_ids  = ! empty( $scope['scoped'] ) ? $scope_ids : null;
		if ( $scope_root_id > 0 ) {
			$eligible_ids = array_values( array_diff( $scope_ids, array( $scope_root_id ) ) );
		}

		$progress = $this->buildBackgroundProgress( $params, $scope, $eligible_ids, $jobId );
		if ( ! empty( $progress['enabled'] ) && isset( $progress['candidate_post_ids'] ) ) {
			$eligible_ids = array_map( 'intval', (array) $progress['candidate_post_ids'] );
		}

		/** @var array<int,array{post_id:int,slug:string,title:string,parent_id:int}> $snapshot */
		$snapshot = $this->filterSnapshotToScope( $this->buildSnapshot(), $eligible_ids );

		$stubs                        = $this->filterRowsToScope( Intelligence_Wiki_Health_Analyzer::find_stub_leaves( $min_words ), $eligible_ids );
		$similar_titles               = Intelligence_Wiki_Maintenance_Analyzer::find_similar_titles( $snapshot, $threshold );
		$semantic_dupes               = Intelligence_Wiki_Semantic_Dedupe_Analyzer::find_candidates(
			$snapshot,
			$scope_root_id,
			(float) ( $params['semantic_threshold'] ?? self::DEFAULT_SEMANTIC_DEDUPE_THRESHOLD )
		);
		$source_quality               = Intelligence_Wiki_Maintenance_Analyzer::find_insufficient_source_pages( $snapshot );
		$overbroad                    = $this->filterRowsToScope( Intelligence_Wiki_Health_Analyzer::find_overbroad_parents(), $eligible_ids );
		$taxonomy_groups              = $organize_taxonomy ? Intelligence_Wiki_Maintenance_Analyzer::find_taxonomy_groups(
			$snapshot,
			$scope_root_id,
			array_map( 'intval', $scope_ids ),
			(int) ( $params['organize_limit'] ?? 10 )
		) : array();
		$taxonomy_split               = Intelligence_Wiki_Maintenance_Analyzer::split_cross_parent_taxonomy_groups( $taxonomy_groups );
		$actionable_taxonomy_groups   = $taxonomy_split['actionable'];
		$cross_parent_taxonomy_groups = $taxonomy_split['cross_parent'];

		$issues = array();

		$structural_stubs = array();
		foreach ( $stubs as $stub ) {
			if ( Intelligence_Wiki_Maintenance_Analyzer::is_structural_stub( $stub, $scope_root_id ) ) {
				$structural_stubs[] = array(
					'kind'     => 'structural_stub',
					'stub'     => $stub,
					'snapshot' => $this->snapshotForPost( $snapshot, $stub['post_id'] ),
					'reason'   => Intelligence_Wiki_Maintenance_Analyzer::structural_stub_reason( $stub, $scope_root_id ),
				);
				continue;
			}

			$issues[] = array(
				'kind'     => 'stub_leaf',
				'stub'     => $stub,
				'snapshot' => $this->snapshotForPost( $snapshot, $stub['post_id'] ),
			);
		}

		foreach ( $similar_titles as $pair ) {
			// v1: only auto-actionable when normalization-equal. Other
			// pairs are surfaced for manual review but not fanned out.
			if ( 'exact' !== ( $pair['strategy'] ?? '' ) ) {
				continue;
			}
			if ( ! Intelligence_Wiki_Maintenance_Analyzer::is_safe_duplicate_pair( $pair, $scope_root_id ) ) {
				continue;
			}
			$issues[] = array(
				'kind'     => 'duplicate_title_exact',
				'pair'     => $pair,
				'snapshot' => array(
					$pair['a']['post_id'] => $this->snapshotForPost( $snapshot, $pair['a']['post_id'] ),
					$pair['b']['post_id'] => $this->snapshotForPost( $snapshot, $pair['b']['post_id'] ),
				),
			);
		}

		foreach ( $source_quality as $issue ) {
			$article = (array) ( $issue['article'] ?? array() );
			$post_id = (int) ( $article['post_id'] ?? 0 );
			if ( $post_id <= 0 || ! Intelligence_Wiki_Maintenance_Analyzer::can_trash_post( $post_id, $scope_root_id, (array) ( $eligible_ids ?? array() ) ) ) {
				continue;
			}

			$issues[] = array(
				'kind'     => 'insufficient_source',
				'article'  => $article,
				'reason'   => (string) ( $issue['reason'] ?? 'Generated article admits source context is insufficient.' ),
				'snapshot' => $this->snapshotForPost( $snapshot, $post_id ),
			);
		}

		foreach ( ( ( $dry_run && $stage_pending_actions ) || ( ! $dry_run && $autonomous_taxonomy ) ) ? $actionable_taxonomy_groups : array() as $group ) {
			$issues[] = array_merge(
				array( 'kind' => 'taxonomy_group' ),
				$group
			);
		}

		// Surfaced-only issues (manual-review category). Recorded in
		// the scan report but not fanned out.
		$manual_review = array(
			'similar_titles_inexact'       => array_values( array_filter(
				$similar_titles,
				static fn( array $p ): bool => 'exact' !== ( $p['strategy'] ?? '' )
			) ),
			'semantic_dedupe_candidates'   => $semantic_dupes,
			'insufficient_source_pages'    => $source_quality,
			'overbroad_parents'            => $overbroad,
			'structural_stubs'             => $structural_stubs,
			'pending_decisions'            => $this->collectPendingDecisionsForScope( $scope, (int) ( $params['pending_decision_limit'] ?? 25 ) ),
			'taxonomy_groups'              => $actionable_taxonomy_groups,
			'cross_parent_taxonomy_groups' => $cross_parent_taxonomy_groups,
		);

		$pending_actions = array();
		if ( $dry_run && $stage_pending_actions ) {
			$pending_actions = Intelligence_Wiki_Maintenance_Pending_Action::stage_dry_run_pending_actions( $issues, $scope );
		}

		if ( $dry_run || empty( $issues ) ) {
			$marked_processed = $this->markMaintenanceProcessedItems( $progress, $jobId );
			$this->completeJob( $jobId, array(
				'mode'                      => 'scan',
				'dry_run'                   => $dry_run,
				'background'                => $background,
				'stage_pending_actions'     => $stage_pending_actions,
				'organize_taxonomy'         => $organize_taxonomy,
				'autonomous_taxonomy_apply' => $autonomous_taxonomy,
				'brain_root'                => (string) ( $params['brain_root'] ?? $scope['root_path'] ),
				'scope'                     => $scope,
				'boundaries'                => $this->maintenanceBoundaries(),
				'progress'                  => array_merge( $progress, array( 'marked_processed' => $marked_processed ) ),
				'snapshot_count'            => count( $snapshot ),
				'issues_found'              => count( $issues ),
				'issues'                    => $issues,
				'manual_review'             => $manual_review,
				'pending_actions'           => $pending_actions,
				'applied_actions'           => array(),
				'staged_actions'            => $pending_actions,
				'children_scheduled'        => 0,
				'completed_at'              => current_time( 'mysql' ),
			) );
			return;
		}

		// Build per-issue child params. Each child gets ONE issue +
		// the per-issue snapshot rows it needs for undo.
		$item_params = array();
		foreach ( $issues as $issue ) {
			$item_params[] = array_merge(
				array(
					'mode'                      => 'apply',
					'scope_root_post_id'        => $scope_root_id,
					'scope_post_ids'            => $eligible_ids ?? array(),
					'stage_pending_actions'     => $stage_pending_actions,
					'autonomous_taxonomy_apply' => $autonomous_taxonomy,
				),
				$issue
			);
		}

		$batch = TaskScheduler::scheduleBatch(
			$this->getTaskType(),
			$item_params,
			array(
				'parent_job_id' => $jobId,
			)
		);
		// @phpstan-ignore-next-line Homeboy CI and local stubs disagree on whether scheduleBatch can return false.
		if ( false === $batch ) {
			$batch = array(
				'scheduled' => 0,
				'batch_id'  => null,
			);
		}

		$scheduled = (int) $batch['scheduled'];

		// Children are stamped with parent_job_id natively by
		// TaskScheduler::scheduleBatch (DM v0.83.0). SystemTask::undo()
		// walks them via Jobs::get_children when this parent has no
		// own effects, so this scan job records none.
		$this->completeJob( $jobId, array(
			'mode'                      => 'scan',
			'dry_run'                   => false,
			'background'                => $background,
			'stage_pending_actions'     => $stage_pending_actions,
			'autonomous_taxonomy_apply' => $autonomous_taxonomy,
			'brain_root'                => (string) ( $params['brain_root'] ?? $scope['root_path'] ),
			'scope'                     => $scope,
			'boundaries'                => $this->maintenanceBoundaries(),
			'progress'                  => $progress,
			'snapshot_count'            => count( $snapshot ),
			'snapshot'                  => $snapshot,
			'issues_found'              => count( $issues ),
			'manual_review'             => $manual_review,
			'applied_actions'           => array(),
			'staged_actions'            => array(),
			'children_scheduled'        => $scheduled,
			'batch_id'                  => $batch['batch_id'] ?? null,
			'completed_at'              => current_time( 'mysql' ),
		) );
	}

	/**
	 * Build background review progress from Data Machine ProcessedItems when available.
	 *
	 * @param array      $params       Task params.
	 * @param array      $scope        Scope metadata.
	 * @param int[]|null $eligible_ids Candidate IDs before review-window filtering.
	 * @param int        $job_id       Job ID.
	 * @return array<string,mixed>
	 */
	private function buildBackgroundProgress( array $params, array $scope, ?array $eligible_ids, int $job_id ): array {
		$background = ! empty( $params['background'] );
		$all_ids    = array_values( array_unique( array_map( 'intval', (array) ( $eligible_ids ?? array() ) ) ) );
		$limit      = max( 1, (int) ( $params['review_limit'] ?? $params['limit'] ?? 100 ) );

		$progress = array(
			'enabled'               => $background,
			'processed_items'       => false,
			'flow_step_id'          => $this->processedFlowStepId( $params, $scope ),
			'source_type'           => self::PROCESSED_SOURCE_TYPE,
			'max_age_days'          => max( 1, (int) ( $params['processed_max_age_days'] ?? 30 ) ),
			'limit'                 => $limit,
			'total_scope_posts'     => count( $all_ids ),
			'candidate_post_ids'    => $background ? array_slice( $all_ids, 0, $limit ) : $all_ids,
			'never_processed_count' => null,
			'stale_count'           => null,
			'selected_count'        => $background ? min( count( $all_ids ), $limit ) : count( $all_ids ),
			'marked_processed'      => false,
			'processed_item_job_id' => $job_id,
			'processed_item_seam'   => 'DataMachine\\Core\\Database\\ProcessedItems\\ProcessedItems',
		);

		if ( ! $background || empty( $all_ids ) || ! class_exists( '\DataMachine\Core\Database\ProcessedItems\ProcessedItems' ) ) {
			return $progress;
		}

		$db                = new \DataMachine\Core\Database\ProcessedItems\ProcessedItems();
		$candidate_strings = array_map( 'strval', $all_ids );
		$never             = $db->find_never_processed( $progress['flow_step_id'], self::PROCESSED_SOURCE_TYPE, $candidate_strings, $limit );
		$remaining         = array_values( array_diff( $candidate_strings, $never ) );
		$stale             = count( $never ) >= $limit ? array() : $db->find_stale( $progress['flow_step_id'], self::PROCESSED_SOURCE_TYPE, $remaining, (int) $progress['max_age_days'], $limit - count( $never ) );
		$selected          = array_slice( array_merge( $never, $stale ), 0, $limit );

		$progress['processed_items']       = true;
		$progress['candidate_post_ids']    = array_map( 'intval', $selected );
		$progress['never_processed_count'] = count( $never );
		$progress['stale_count']           = count( $stale );
		$progress['selected_count']        = count( $selected );

		return $progress;
	}

	/**
	 * Mark articles inspected by a dry-run/background scan as recently reviewed.
	 *
	 * @param array $progress Progress metadata from buildBackgroundProgress().
	 * @param int   $job_id   Job ID.
	 * @return bool
	 */
	private function markMaintenanceProcessedItems( array $progress, int $job_id ): bool {
		if ( empty( $progress['enabled'] ) || empty( $progress['processed_items'] ) || empty( $progress['candidate_post_ids'] ) || ! class_exists( '\DataMachine\Core\Database\ProcessedItems\ProcessedItems' ) ) {
			return false;
		}

		$db      = new \DataMachine\Core\Database\ProcessedItems\ProcessedItems();
		$success = true;
		foreach ( array_map( 'intval', (array) $progress['candidate_post_ids'] ) as $post_id ) {
			if ( $post_id <= 0 ) {
				continue;
			}
			$success = $db->add_processed_item( (string) $progress['flow_step_id'], self::PROCESSED_SOURCE_TYPE, (string) $post_id, $job_id ) && $success;
		}

		return $success;
	}

	/**
	 * Deterministic processed-items lane for one root-scoped maintain workflow.
	 *
	 * @param array $params Task params.
	 * @param array $scope  Scope metadata.
	 */
	private function processedFlowStepId( array $params, array $scope ): string {
		$explicit = trim( (string) ( $params['processed_flow_step_id'] ?? '' ) );
		if ( '' !== $explicit ) {
			return $explicit;
		}

		$root = trim( (string) ( $params['brain_root'] ?? $scope['root_path'] ?? $params['root_path'] ?? '' ), "/ \t\n\r\0\x0B" );
		if ( '' === $root ) {
			$root = (string) ( $scope['root_post_id'] ?? 'global' );
		}

		$slug = function_exists( 'sanitize_title' )
			? sanitize_title( $root )
			: trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( $root ) ), '-' );

		return 'wiki_maintain:' . $slug;
	}

	/**
	 * Explicit product boundaries for status reports and background logs.
	 *
	 * @return array<string,mixed>
	 */
	private function maintenanceBoundaries(): array {
		return array(
			'owns'                        => array( 'wiki_tree_structure', 'wiki_internal_linking_review', 'wiki_hygiene_review', 'wiki_pending_decision_review' ),
			'generates_source_wiki_pages' => false,
			'writes_graph_facts'          => false,
			'risky_mutations'             => 'pending_actions',
			'safe_mutations'              => 'system_task_effects_with_undo',
		);
	}

	/**
	 * Collect root-scoped pending decisions for maintainer review output.
	 *
	 * The maintainer workflow owns surfacing these queues, but resolution still
	 * goes through Data Machine PendingAction approval handlers.
	 *
	 * @param array $scope Scope metadata.
	 * @param int   $limit Maximum decisions per kind.
	 * @return array<string,mixed>
	 */
	private function collectPendingDecisionsForScope( array $scope, int $limit ): array {
		$root         = trim( (string) ( $scope['root_path'] ?? '' ), "/ \t\n\r\0\x0B" );
		$list_ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( 'datamachine/list-pending-actions' ) : null;
		if ( '' === $root || ! is_object( $list_ability ) ) {
			return array(
				'available' => false,
				'root'      => $root,
				'kinds'     => array_fill_keys( self::MAINTAINER_PENDING_DECISION_KINDS, 0 ),
				'actions'   => array(),
			);
		}

		$limit   = max( 1, min( 50, $limit ) );
		$actions = array();
		$kinds   = array_fill_keys( self::MAINTAINER_PENDING_DECISION_KINDS, 0 );

		foreach ( self::MAINTAINER_PENDING_DECISION_KINDS as $kind ) {
			$result         = $list_ability->execute( array(
				'status'  => 'pending',
				'kind'    => $kind,
				'context' => array( 'root' => $root ),
				'limit'   => $limit,
			) );
			$rows           = isset( $result['actions'] ) && is_array( $result['actions'] ) ? $result['actions'] : array();
			$kinds[ $kind ] = count( $rows );

			foreach ( $rows as $row ) {
				$context   = isset( $row['context'] ) && is_array( $row['context'] ) ? $row['context'] : array();
				$actions[] = array(
					'action_id'      => (string) ( $row['action_id'] ?? '' ),
					'kind'           => (string) ( $row['kind'] ?? '' ),
					'summary'        => (string) ( $row['summary'] ?? '' ),
					'created_at_iso' => (string) ( $row['created_at_iso'] ?? '' ),
					'context'        => array_filter(
						array(
							'root'                => (string) ( $context['root'] ?? '' ),
							'page_id'             => (int) ( $context['page_id'] ?? 0 ),
							'predicate'           => (string) ( $context['predicate'] ?? '' ),
							'canonical_source_id' => (string) ( $context['canonical_source_id'] ?? '' ),
						),
						static fn( $value ) => '' !== $value && 0 !== $value
					),
				);
			}
		}

		return array(
			'available' => true,
			'root'      => $root,
			'kinds'     => $kinds,
			'total'     => count( $actions ),
			'actions'   => $actions,
		);
	}

	// ─── Apply phase ──────────────────────────────────────────────────

	/**
	 * Child-job entry. Resolves ONE issue.
	 *
	 * @param int   $jobId  Child job ID.
	 * @param array $params Per-issue params (kind + payload + snapshot).
	 */
	private function executeApply( int $jobId, array $params ): void {
		$kind = (string) ( $params['kind'] ?? '' );

		switch ( $kind ) {
			case 'stub_leaf':
				$this->applyStubLeaf( $jobId, $params );
				return;

			case 'duplicate_title_exact':
				$this->applyDuplicateTitleExact( $jobId, $params );
				return;

			case 'insufficient_source':
				$this->applyInsufficientSource( $jobId, $params );
				return;

			case 'taxonomy_group':
				$this->applyTaxonomyGroup( $jobId, $params );
				return;

			default:
				$this->failJob( $jobId, "Unknown issue kind: {$kind}" );
		}
	}

	/**
	 * Stage or autonomously apply one taxonomy section creation.
	 *
	 * @param int   $jobId  Child job ID.
	 * @param array $params Issue params.
	 */
	private function applyTaxonomyGroup( int $jobId, array $params ): void {
		$scope_root_id = (int) ( $params['scope_root_post_id'] ?? 0 );
		$scope_ids     = array_map( 'intval', (array) ( $params['scope_post_ids'] ?? array() ) );
		$parent_id     = (int) ( $params['parent_id'] ?? 0 );
		$member_ids    = array_values( array_intersect( array_map( 'intval', (array) ( $params['member_post_ids'] ?? array() ) ), $scope_ids ) );

		$mutation = array(
			'action'             => 'create_section_and_reparent',
			'parent_id'          => $parent_id,
			'new_section_title'  => (string) ( $params['proposed_title'] ?? '' ),
			'new_section_slug'   => (string) ( $params['proposed_slug'] ?? '' ),
			'member_post_ids'    => $member_ids,
			'scope_root_post_id' => $scope_root_id,
			'scope_post_ids'     => $scope_ids,
			'issue_kind'         => 'taxonomy_group',
			'reason'             => (string) ( $params['reason'] ?? 'Autonomous wiki taxonomy organizer created a section and moved related pages into it.' ),
		);

		if ( ! empty( $params['stage_pending_actions'] ) ) {
			$staged = Intelligence_Wiki_Maintenance_Pending_Action::stage_mutation( $mutation );
			$this->completeJob( $jobId, array(
				'kind'            => 'taxonomy_group',
				'action'          => empty( $staged['success'] ) ? 'pending_action_failed' : 'staged_pending_action',
				'pending_action'  => $staged,
				'applied_actions' => array(),
				'staged_actions'  => empty( $staged['success'] ) ? array() : array( $staged ),
				'effects'         => array(),
				'completed_at'    => current_time( 'mysql' ),
			) );
			return;
		}

		if ( empty( $params['autonomous_taxonomy_apply'] ) ) {
			$this->completeJob( $jobId, array(
				'kind'         => 'taxonomy_group',
				'action'       => 'manual_review',
				'reason'       => 'Autonomous taxonomy apply was not enabled for this run.',
				'effects'      => array(),
				'completed_at' => current_time( 'mysql' ),
			) );
			return;
		}

		$result = Intelligence_Wiki_Maintenance_Pending_Action::apply_pending_action( $mutation );
		$this->completeJob( $jobId, array_merge(
			array(
				'kind' => 'taxonomy_group',
			),
			$result
		) );
	}

	/**
	 * Stage or apply one insufficient-source article removal.
	 *
	 * @param int   $jobId  Child job ID.
	 * @param array $params Issue params.
	 */
	private function applyInsufficientSource( int $jobId, array $params ): void {
		$article       = (array) ( $params['article'] ?? array() );
		$post_id       = (int) ( $article['post_id'] ?? 0 );
		$scope_root_id = (int) ( $params['scope_root_post_id'] ?? 0 );
		$scope_ids     = array_map( 'intval', (array) ( $params['scope_post_ids'] ?? array() ) );

		if ( ! Intelligence_Wiki_Maintenance_Analyzer::can_trash_post( $post_id, $scope_root_id, $scope_ids ) ) {
			$this->completeJob( $jobId, array(
				'kind'         => 'insufficient_source',
				'post_id'      => $post_id,
				'action'       => 'manual_review',
				'reason'       => 'Safety guard blocked trashing insufficient-source article.',
				'effects'      => array(),
				'completed_at' => current_time( 'mysql' ),
			) );
			return;
		}

		$mutation = array(
			'action'             => 'trash',
			'post_id'            => $post_id,
			'scope_root_post_id' => $scope_root_id,
			'scope_post_ids'     => $scope_ids,
			'issue_kind'         => 'insufficient_source',
			'reason'             => (string) ( $params['reason'] ?? 'Generated article admits source context is insufficient.' ),
		);

		if ( ! empty( $params['stage_pending_actions'] ) ) {
			$staged = Intelligence_Wiki_Maintenance_Pending_Action::stage_mutation( $mutation );
			$this->completeJob( $jobId, array(
				'kind'         => 'insufficient_source',
				'post_id'      => $post_id,
				'action'       => ! empty( $staged['success'] ) ? 'staged_pending_action' : 'stage_failed',
				'staged'       => $staged,
				'effects'      => array(),
				'completed_at' => current_time( 'mysql' ),
			) );
			return;
		}

		$result = Intelligence_Wiki_Maintenance_Pending_Action::apply_pending_action( $mutation );
		$this->completeJob( $jobId, array_merge(
			array(
				'kind'    => 'insufficient_source',
				'post_id' => $post_id,
			),
			$result
		) );
	}

	/**
	 * Resolve one stub-leaf issue.
	 *
	 * AI returns one of:
	 *   - { action: 'reparent', target_slug: '<slug>' } → wiki_move
	 *   - { action: 'trash' }                           → wp_trash_post
	 *   - { action: 'keep' }                            → no-op
	 *
	 * @param int   $jobId  Child job ID.
	 * @param array $params Per-issue params.
	 */
	private function applyStubLeaf( int $jobId, array $params ): void {
		$stub    = (array) ( $params['stub'] ?? array() );
		$post_id = (int) ( $stub['post_id'] ?? 0 );

		if ( $post_id <= 0 ) {
			$this->failJob( $jobId, 'stub_leaf: missing post_id' );
			return;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || 'wiki' !== $post->post_type ) {
			$this->failJob( $jobId, "stub_leaf: post #{$post_id} not a wiki article" );
			return;
		}

		$scope_root_id = (int) ( $params['scope_root_post_id'] ?? 0 );
		if ( Intelligence_Wiki_Maintenance_Analyzer::is_structural_stub( $stub, $scope_root_id ) ) {
			$this->completeJob( $jobId, array(
				'kind'         => 'structural_stub',
				'post_id'      => $post_id,
				'action'       => 'manual_review',
				'reason'       => Intelligence_Wiki_Maintenance_Analyzer::structural_stub_reason( $stub, $scope_root_id ),
				'effects'      => array(),
				'completed_at' => current_time( 'mysql' ),
			) );
			return;
		}

		$decision = $this->askAiForStubDecision( $jobId, $stub );
		if ( null === $decision ) {
			// askAiForStubDecision already called failJob.
			return;
		}

		$action = (string) ( $decision['action'] ?? 'keep' );

		if ( 'keep' === $action ) {
			$this->completeJob( $jobId, array(
				'kind'         => 'stub_leaf',
				'post_id'      => $post_id,
				'action'       => 'keep',
				'reason'       => (string) ( $decision['reason'] ?? '' ),
				'effects'      => array(),
				'completed_at' => current_time( 'mysql' ),
			) );
			return;
		}

		if ( 'trash' === $action ) {
			if ( ! empty( $params['stage_pending_actions'] ) ) {
				$staged = Intelligence_Wiki_Maintenance_Pending_Action::stage_mutation(
					array(
						'action'             => 'trash',
						'post_id'            => $post_id,
						'scope_root_post_id' => (int) ( $params['scope_root_post_id'] ?? 0 ),
						'scope_post_ids'     => array_map( 'intval', (array) ( $params['scope_post_ids'] ?? array() ) ),
						'reason'             => (string) ( $decision['reason'] ?? '' ),
						'issue_kind'         => 'stub_leaf',
					)
				);

				$this->completeJob( $jobId, array(
					'kind'            => 'stub_leaf',
					'post_id'         => $post_id,
					'action'          => empty( $staged['success'] ) ? 'pending_action_failed' : 'staged_pending_action',
					'pending_action'  => $staged,
					'applied_actions' => array(),
					'staged_actions'  => empty( $staged['success'] ) ? array() : array( $staged ),
					'effects'         => array(),
					'completed_at'    => current_time( 'mysql' ),
				) );
				return;
			}

			$trashed = wp_trash_post( $post_id );
			if ( ! $trashed ) {
				$this->failJob( $jobId, "stub_leaf: wp_trash_post failed for #{$post_id}" );
				return;
			}

			$effects = array(
				array(
					'type'   => self::EFFECT_POST_TRASHED,
					'target' => array( 'post_id' => $post_id ),
				),
			);

			$this->completeJob( $jobId, array(
				'kind'            => 'stub_leaf',
				'post_id'         => $post_id,
				'action'          => 'trash',
				'reason'          => (string) ( $decision['reason'] ?? '' ),
				'applied_actions' => array(
					array(
						'action'  => 'trash',
						'post_id' => $post_id,
					),
				),
				'staged_actions'  => array(),
				'effects'         => $effects,
				'completed_at'    => current_time( 'mysql' ),
			) );
			return;
		}

		if ( 'reparent' === $action ) {
			$target_slug = trim( (string) ( $decision['target_slug'] ?? '' ) );
			if ( '' === $target_slug ) {
				$this->failJob( $jobId, 'stub_leaf: reparent requires target_slug' );
				return;
			}

			$old_parent_id = (int) $post->post_parent;
			$scope_root_id = (int) ( $params['scope_root_post_id'] ?? 0 );

			// Scoped runs may only reparent inside their root. Check before
			// resolving, so an out-of-root target never creates parent stubs.
			$scope_target = ctype_digit( $target_slug ) ? (int) $target_slug : $target_slug;
			if ( $scope_root_id > 0 && ! Intelligence_Wiki_Helpers::is_within_write_root( $scope_target, $scope_root_id ) ) {
				$this->failJob( $jobId, 'stub_leaf: reparent target is outside the scope root: ' . $target_slug );
				return;
			}

			if ( ! empty( $params['stage_pending_actions'] ) ) {
				$target_parent_id = $this->resolveParentIdForMutation( $target_slug );
				if ( $target_parent_id <= 0 ) {
					$this->failJob( $jobId, 'stub_leaf: reparent target could not be resolved: ' . $target_slug );
					return;
				}

				$staged = Intelligence_Wiki_Maintenance_Pending_Action::stage_mutation(
					array(
						'action'             => 'reparent',
						'post_id'            => $post_id,
						'new_parent_id'      => $target_parent_id,
						'scope_root_post_id' => (int) ( $params['scope_root_post_id'] ?? 0 ),
						'scope_post_ids'     => array_map( 'intval', (array) ( $params['scope_post_ids'] ?? array() ) ),
						'reason'             => (string) ( $decision['reason'] ?? '' ),
						'issue_kind'         => 'stub_leaf',
					)
				);

				$this->completeJob( $jobId, array(
					'kind'            => 'stub_leaf',
					'post_id'         => $post_id,
					'action'          => empty( $staged['success'] ) ? 'pending_action_failed' : 'staged_pending_action',
					'pending_action'  => $staged,
					'applied_actions' => array(),
					'staged_actions'  => empty( $staged['success'] ) ? array() : array( $staged ),
					'effects'         => array(),
					'completed_at'    => current_time( 'mysql' ),
				) );
				return;
			}

			$move = Intelligence_Wiki_Move_Ability::execute( array(
				'slug'   => (string) $post_id,
				'parent' => $target_slug,
			) );

			if ( empty( $move['success'] ) ) {
				$this->failJob( $jobId, 'stub_leaf: wiki_move failed: ' . (string) ( $move['message'] ?? 'unknown' ) );
				return;
			}

			$fresh_parent_id = (int) get_post_field( 'post_parent', $post_id );
			if ( $fresh_parent_id === $old_parent_id ) {
				// no-op move (e.g. already under that parent).
				$this->completeJob( $jobId, array(
					'kind'         => 'stub_leaf',
					'post_id'      => $post_id,
					'action'       => 'reparent_noop',
					'reason'       => 'Already under requested parent.',
					'effects'      => array(),
					'completed_at' => current_time( 'mysql' ),
				) );
				return;
			}

			$effects = array(
				array(
					'type'               => self::EFFECT_PARENT_CHANGED,
					'target'             => array( 'post_id' => $post_id ),
					'previous_parent_id' => $old_parent_id,
				),
			);

			$this->completeJob( $jobId, array(
				'kind'            => 'stub_leaf',
				'post_id'         => $post_id,
				'action'          => 'reparent',
				'target_slug'     => $target_slug,
				'old_parent'      => $old_parent_id,
				'new_parent'      => $fresh_parent_id,
				'reason'          => (string) ( $decision['reason'] ?? '' ),
				'applied_actions' => array(
					array(
						'action'        => 'reparent',
						'post_id'       => $post_id,
						'new_parent_id' => $fresh_parent_id,
					),
				),
				'staged_actions'  => array(),
				'effects'         => $effects,
				'completed_at'    => current_time( 'mysql' ),
			) );
			return;
		}

		$this->failJob( $jobId, "stub_leaf: unknown action '{$action}' from AI" );
	}

	/**
	 * Resolve one exact-duplicate-title issue.
	 *
	 * v1 strategy is conservative: AI is told "these two articles have
	 * the same normalized title — pick which to keep, the other will
	 * be trashed." The trashed article's content is NOT merged into
	 * the kept article — that's a v2 problem (block-level merge with
	 * conflict resolution). v1 just picks a winner; the loser is
	 * recoverable via untrash.
	 *
	 * @param int   $jobId  Child job ID.
	 * @param array $params Per-issue params.
	 */
	private function applyDuplicateTitleExact( int $jobId, array $params ): void {
		$pair = (array) ( $params['pair'] ?? array() );
		$a    = (array) ( $pair['a'] ?? array() );
		$b    = (array) ( $pair['b'] ?? array() );

		$id_a = (int) ( $a['post_id'] ?? 0 );
		$id_b = (int) ( $b['post_id'] ?? 0 );

		if ( $id_a <= 0 || $id_b <= 0 ) {
			$this->failJob( $jobId, 'duplicate_title: missing post IDs' );
			return;
		}

		$decision = $this->askAiForDuplicateDecision( $jobId, $a, $b );
		if ( null === $decision ) {
			return;
		}

		$keep = (int) ( $decision['keep_post_id'] ?? 0 );
		if ( $keep !== $id_a && $keep !== $id_b ) {
			$this->failJob( $jobId, "duplicate_title: AI keep_post_id={$keep} not in pair (#{$id_a},#{$id_b})" );
			return;
		}

		$trash_id      = ( $keep === $id_a ) ? $id_b : $id_a;
		$scope_root_id = (int) ( $params['scope_root_post_id'] ?? 0 );
		$scope_ids     = array_map( 'intval', (array) ( $params['scope_post_ids'] ?? array() ) );

		if ( ! Intelligence_Wiki_Maintenance_Analyzer::can_trash_post( $trash_id, $scope_root_id, $scope_ids ) ) {
			$this->completeJob( $jobId, array(
				'kind'         => 'duplicate_title_exact',
				'a'            => $id_a,
				'b'            => $id_b,
				'kept'         => $keep,
				'action'       => 'manual_review',
				'reason'       => "Structural safety guard blocked trashing #{$trash_id}.",
				'effects'      => array(),
				'completed_at' => current_time( 'mysql' ),
			) );
			return;
		}

		// Confidence floor — AI must say 'high' to act. Anything less
		// becomes a no-op record so the operator can see the AI was
		// unsure and act manually.
		$confidence = strtolower( (string) ( $decision['confidence'] ?? 'low' ) );
		if ( 'high' !== $confidence ) {
			$this->completeJob( $jobId, array(
				'kind'         => 'duplicate_title_exact',
				'a'            => $id_a,
				'b'            => $id_b,
				'action'       => 'manual_review',
				'reason'       => 'AI confidence=' . $confidence . '; ' . (string) ( $decision['reason'] ?? '' ),
				'effects'      => array(),
				'completed_at' => current_time( 'mysql' ),
			) );
			return;
		}

		if ( ! empty( $params['stage_pending_actions'] ) ) {
			$staged = Intelligence_Wiki_Maintenance_Pending_Action::stage_mutation(
				array(
					'action'             => 'trash',
					'post_id'            => $trash_id,
					'scope_root_post_id' => $scope_root_id,
					'scope_post_ids'     => $scope_ids,
					'reason'             => (string) ( $decision['reason'] ?? '' ),
					'issue_kind'         => 'duplicate_title_exact',
					'keep_post_id'       => $keep,
				)
			);

			$this->completeJob( $jobId, array(
				'kind'            => 'duplicate_title_exact',
				'a'               => $id_a,
				'b'               => $id_b,
				'kept'            => $keep,
				'pending_action'  => $staged,
				'action'          => empty( $staged['success'] ) ? 'pending_action_failed' : 'staged_pending_action',
				'applied_actions' => array(),
				'staged_actions'  => empty( $staged['success'] ) ? array() : array( $staged ),
				'effects'         => array(),
				'completed_at'    => current_time( 'mysql' ),
			) );
			return;
		}

		$trashed = wp_trash_post( $trash_id );
		if ( ! $trashed ) {
			$this->failJob( $jobId, "duplicate_title: wp_trash_post failed for #{$trash_id}" );
			return;
		}

		$effects = array(
			array(
				'type'   => self::EFFECT_POST_TRASHED,
				'target' => array( 'post_id' => $trash_id ),
			),
		);

		$this->completeJob( $jobId, array(
			'kind'            => 'duplicate_title_exact',
			'a'               => $id_a,
			'b'               => $id_b,
			'kept'            => $keep,
			'trashed'         => $trash_id,
			'action'          => 'trash_loser',
			'reason'          => (string) ( $decision['reason'] ?? '' ),
			'applied_actions' => array(
				array(
					'action'       => 'trash',
					'post_id'      => $trash_id,
					'keep_post_id' => $keep,
				),
			),
			'staged_actions'  => array(),
			'effects'         => $effects,
			'completed_at'    => current_time( 'mysql' ),
		) );
	}

	/**
	 * Resolve a target parent identifier for a staged reparent mutation.
	 *
	 * @param string $target_slug Target slug/path/ID.
	 * @return int
	 */
	private function resolveParentIdForMutation( string $target_slug ): int {
		if ( is_numeric( $target_slug ) ) {
			return (int) $target_slug;
		}

		$resolved = Intelligence_Wiki_Helpers::resolve_article_id( $target_slug );
		return is_wp_error( $resolved ) ? 0 : (int) $resolved;
	}

	// ─── Scope and structural safety helpers ───────────────────────────

	/**
	 * Resolve optional task scope from root_post_id or root_path.
	 *
	 * Scoped runs operate on descendants of the root. The root itself is
	 * retained in metadata so destructive apply jobs can explicitly protect it.
	 *
	 * @param array $params Task params.
	 * @return array{scoped:bool, root_post_id:int, root_path:string, post_ids:int[], error?:string}
	 */
	private function resolveScope( array $params ): array {
		$root_post_id = (int) ( $params['root_post_id'] ?? 0 );
		$root_path    = trim( (string) ( $params['root_path'] ?? '' ) );

		if ( $root_post_id <= 0 && '' === $root_path ) {
			return array(
				'scoped'       => false,
				'root_post_id' => 0,
				'root_path'    => '',
				'post_ids'     => array(),
			);
		}

		if ( $root_post_id <= 0 ) {
			$resolved = Intelligence_Wiki_Helpers::resolve_article_id( $root_path );
			if ( $resolved instanceof \WP_Error ) {
				return array(
					'scoped'       => false,
					'root_post_id' => 0,
					'root_path'    => $root_path,
					'post_ids'     => array(),
					'error'        => 'wiki_maintain: root_path could not be resolved: ' . $resolved->get_error_message(),
				);
			}
			$root_post_id = (int) $resolved;
		}

		$post = get_post( $root_post_id );
		if ( ! $post instanceof \WP_Post || 'wiki' !== $post->post_type ) {
			return array(
				'scoped'       => false,
				'root_post_id' => $root_post_id,
				'root_path'    => $root_path,
				'post_ids'     => array(),
				'error'        => "wiki_maintain: root_post_id #{$root_post_id} is not a wiki article",
			);
		}

		return array(
			'scoped'       => true,
			'root_post_id' => $root_post_id,
			'root_path'    => '' !== $root_path ? $root_path : Intelligence_Wiki_Helpers::build_path( $post ),
			'post_ids'     => Intelligence_Wiki_Helpers::expand_parent_subtree( $root_post_id ),
		);
	}

	/**
	 * @param array<int,array{post_id:int,slug:string,title:string,parent_id:int}> $snapshot     Full snapshot keyed by post_id.
	 * @param int[]|null                                                   $eligible_ids Null for global scope.
	 * @return array<int,array{post_id:int,slug:string,title:string,parent_id:int}>
	 */
	private function filterSnapshotToScope( array $snapshot, ?array $eligible_ids ): array {
		if ( null === $eligible_ids ) {
			return $snapshot;
		}

		$allowed = array_fill_keys( array_map( 'intval', $eligible_ids ), true );
		return array_filter(
			$snapshot,
			static fn( array $row ): bool => isset( $allowed[ (int) $row['post_id'] ] )
		);
	}

	/**
	 * @param array<int,array> $rows Rows with post_id.
	 * @param int[]|null       $eligible_ids Null for global scope.
	 * @return array<int,array>
	 */
	private function filterRowsToScope( array $rows, ?array $eligible_ids ): array {
		if ( null === $eligible_ids ) {
			return $rows;
		}

		$allowed = array_fill_keys( array_map( 'intval', $eligible_ids ), true );
		return array_values( array_filter(
			$rows,
			static fn( array $row ): bool => isset( $allowed[ (int) ( $row['post_id'] ?? 0 ) ] )
		) );
	}

	// ─── AI decision helpers ──────────────────────────────────────────

	/**
	 * Ask AI to decide what to do with a stub leaf.
	 *
	 * Returns the parsed decision array, or null when the AI call
	 * failed and failJob() has already been called.
	 *
	 * @param int   $jobId Job ID (for fail reporting).
	 * @param array $stub  Stub article record from the analyzer.
	 * @return array|null
	 */
	private function askAiForStubDecision( int $jobId, array $stub ): ?array {
		// @phpstan-ignore-next-line Provided by the Data Machine SystemTask base class at runtime.
		$model_route = $this->resolveSystemModel( array() );
		$provider    = (string) $model_route['provider'];
		$model       = (string) $model_route['model'];

		if ( '' === $provider || '' === $model ) {
			$this->failJob( $jobId, 'No system AI provider/model configured' );
			return null;
		}

		$post = get_post( (int) $stub['post_id'] );
		if ( ! $post instanceof \WP_Post ) {
			$this->failJob( $jobId, 'stub_leaf: post vanished mid-job' );
			return null;
		}

		$tree_response = function_exists( 'wp_get_ability' )
			? wp_get_ability( 'intelligence/wiki-tree' )?->execute( array() )
			: null;
		$tree_text     = is_array( $tree_response ) ? (string) ( $tree_response['tree_text'] ?? '' ) : '';

		// post_content is raw markdown — see Intelligence_Wiki_Format.
		$content_md = (string) $post->post_content;

		// @phpstan-ignore-next-line Provided by the Data Machine SystemTask base class at runtime.
		$prompt = $this->buildPromptFromTemplate(
			'stub_decision',
			array(
				'title'        => (string) $post->post_title,
				'slug'         => (string) $post->post_name,
				'word_count'   => (string) ( $stub['word_count'] ?? 0 ),
				'parent_title' => (string) ( $stub['parent_title'] ?? '(top-level)' ),
				'content'      => mb_substr( $content_md, 0, 2000 ),
				'tree'         => $tree_text,
			)
		);

		// @phpstan-ignore-next-line Data Machine runtime dependency is absent in scoped CI stubs.
		$response = RequestBuilder::build(
			array(
				array(
					'role'    => 'user',
					'content' => $prompt,
				),
			),
			$provider,
			$model,
			array(),
			array( 'system' ),
			array( 'wiki_post_id' => (int) $stub['post_id'] )
		);
		$raw      = $this->requestBuilderResponseText( $jobId, $response );
		if ( null === $raw ) {
			return null;
		}

		return $this->parseJsonDecision( $jobId, $raw );
	}

	/**
	 * Ask AI to pick a winner between two duplicate-titled articles.
	 *
	 * @param int   $jobId Job ID.
	 * @param array $a     First article record.
	 * @param array $b     Second article record.
	 * @return array|null Decision or null on failure (failJob called).
	 */
	private function askAiForDuplicateDecision( int $jobId, array $a, array $b ): ?array {
		// @phpstan-ignore-next-line Provided by the Data Machine SystemTask base class at runtime.
		$model_route = $this->resolveSystemModel( array() );
		$provider    = (string) $model_route['provider'];
		$model       = (string) $model_route['model'];

		if ( '' === $provider || '' === $model ) {
			$this->failJob( $jobId, 'No system AI provider/model configured' );
			return null;
		}

		$snapshot_a = $this->articleSnippet( (int) $a['post_id'] );
		$snapshot_b = $this->articleSnippet( (int) $b['post_id'] );

		// @phpstan-ignore-next-line Provided by the Data Machine SystemTask base class at runtime.
		$prompt = $this->buildPromptFromTemplate(
			'duplicate_decision',
			array(
				'a_post_id' => (string) $a['post_id'],
				'a_title'   => (string) $a['title'],
				'a_slug'    => (string) $a['slug'],
				'a_content' => $snapshot_a,
				'b_post_id' => (string) $b['post_id'],
				'b_title'   => (string) $b['title'],
				'b_slug'    => (string) $b['slug'],
				'b_content' => $snapshot_b,
			)
		);

		// @phpstan-ignore-next-line Data Machine runtime dependency is absent in scoped CI stubs.
		$response = RequestBuilder::build(
			array(
				array(
					'role'    => 'user',
					'content' => $prompt,
				),
			),
			$provider,
			$model,
			array(),
			array( 'system' ),
			array( 'duplicate_pair' => array( $a['post_id'], $b['post_id'] ) )
		);
		$raw      = $this->requestBuilderResponseText( $jobId, $response );
		if ( null === $raw ) {
			return null;
		}

		return $this->parseJsonDecision( $jobId, $raw );
	}

	/**
	 * Extract text from Data Machine RequestBuilder output.
	 *
	 * RequestBuilder returns wp-ai-client GenerativeAiResult DTOs.
	 *
	 * @param int   $jobId    Job ID.
	 * @param mixed $response RequestBuilder response.
	 * @return string|null Response text, or null after failJob().
	 */
	private function requestBuilderResponseText( int $jobId, $response ): ?string {
		if ( $response instanceof \WP_Error ) {
			$this->failJob( $jobId, 'AI request failed: ' . $response->get_error_message() );
			return null;
		}

		if ( ! $response instanceof \WordPress\AiClient\Results\DTO\GenerativeAiResult ) {
			$this->failJob( $jobId, 'AI request failed: unsupported RequestBuilder response type.' );
			return null;
		}

		return RequestBuilder::resultText( $response );
	}

	/**
	 * Parse a JSON object out of an AI response. Tolerates code fences
	 * and surrounding prose. Returns null on parse failure (failJob
	 * already called).
	 *
	 * @param int    $jobId Job ID.
	 * @param string $raw   Raw AI text.
	 * @return array|null
	 */
	private function parseJsonDecision( int $jobId, string $raw ): ?array {
		$text = trim( $raw );

		if ( preg_match( '/```(?:json)?\s*(\{.*?\})\s*```/s', $text, $m ) ) {
			$text = $m[1];
		} elseif ( preg_match( '/\{.*\}/s', $text, $m ) ) {
			$text = $m[0];
		}

		$decoded = json_decode( $text, true );
		if ( ! is_array( $decoded ) ) {
			$this->failJob( $jobId, 'AI returned non-JSON decision: ' . mb_substr( $raw, 0, 200 ) );
			return null;
		}

		return $decoded;
	}

	/**
	 * @return array
	 */
	public function getPromptDefinitions(): array {
		return array(
			'stub_decision'      => array(
				'label'       => __( 'Stub Leaf Decision Prompt', 'intelligence' ),
				'description' => __( 'Prompt asking the AI to reparent or trash a short, orphaned wiki article.', 'intelligence' ),
				'default'     => "You are maintaining a personal wiki. The article below is short and has zero inbound wikilinks — it's a likely abandoned stub.\n\n"
					. "Decide ONE of:\n"
					. '- "reparent" — the article has real content but lives at the wrong location. Pick a target_slug from the tree.' . "\n"
					. '- "trash" — the article is genuinely useless (placeholder, leftover scratch, redundant with other content).' . "\n"
					. '- "keep" — the stub is intentional (newly created, awaiting expansion).' . "\n\n"
					. "CRITICAL slug rules for `target_slug`:\n"
					. '- Use the FULL slug-path from the tree, lowercased and with spaces replaced by hyphens. Example: a node shown as "Intelligence" under "Projects" must be referenced as "projects/intelligence", NOT "intelligence". A node shown as "Jane Doe" under "People" is "people/jane-doe".' . "\n"
					. '- For a top-level parent, use the bare slug (e.g. "people").' . "\n"
					. '- Never invent a parent that is not in the tree.' . "\n\n"
					. "Respond with ONLY a JSON object, no prose, no code fences:\n"
					. '  { "action": "reparent" | "trash" | "keep", "target_slug": "<slug-or-slug-path>" (only if reparent), "reason": "<one sentence>" }' . "\n\n"
					. "Article:\n"
					. "  Title: {{title}}\n"
					. "  Slug:  {{slug}}\n"
					. "  Words: {{word_count}}\n"
					. "  Parent today: {{parent_title}}\n\n"
					. "Content:\n{{content}}\n\n"
					. "Existing wiki tree (for choosing reparent target):\n{{tree}}",
				'variables'   => array(
					'title'        => 'Article title',
					'slug'         => 'Article slug',
					'word_count'   => 'Word count of the body',
					'parent_title' => "Current parent title or '(top-level)'",
					'content'      => 'Article body, truncated to 2000 chars',
					'tree'         => 'ASCII rendering of the wiki tree',
				),
			),
			'duplicate_decision' => array(
				'label'       => __( 'Duplicate Title Decision Prompt', 'intelligence' ),
				'description' => __( 'Prompt asking the AI to pick a winner when two wiki articles have the same normalized title.', 'intelligence' ),
				'default'     => "Two wiki articles share a normalized title — they are likely duplicates.\n\n"
					. "Pick which to KEEP. The other will be trashed (recoverable). Set confidence=high ONLY when one is clearly the canonical version (richer content, better slug, more inbound context). When in doubt, set confidence=low and the operator will review manually.\n\n"
					. "Respond with ONLY a JSON object, no prose, no code fences:\n"
					. '  { "keep_post_id": <int>, "confidence": "high" | "low", "reason": "<one sentence>" }' . "\n\n"
					. "Article A:\n"
					. "  ID:    {{a_post_id}}\n"
					. "  Title: {{a_title}}\n"
					. "  Slug:  {{a_slug}}\n"
					. "  Content (truncated):\n{{a_content}}\n\n"
					. "Article B:\n"
					. "  ID:    {{b_post_id}}\n"
					. "  Title: {{b_title}}\n"
					. "  Slug:  {{b_slug}}\n"
					. "  Content (truncated):\n{{b_content}}",
				'variables'   => array(
					'a_post_id' => 'Post ID of article A',
					'a_title'   => 'Title of article A',
					'a_slug'    => 'Slug of article A',
					'a_content' => 'Truncated body of article A',
					'b_post_id' => 'Post ID of article B',
					'b_title'   => 'Title of article B',
					'b_slug'    => 'Slug of article B',
					'b_content' => 'Truncated body of article B',
				),
			),
		);
	}

	// ─── Snapshot helpers ─────────────────────────────────────────────

	/**
	 * Snapshot every user-curated wiki article's identity at scan time.
	 * Stored on the parent job so undo can resurrect trashed posts back
	 * under their original parents even if the live tree has shifted in
	 * the meantime.
	 *
	 * @return array<int, array{post_id:int, slug:string, title:string, parent_id:int}>
	 */
	private function buildSnapshot(): array {
		$articles = Intelligence_Wiki_Health_Analyzer::list_user_articles();
		$snapshot = array();
		foreach ( $articles as $row ) {
			$snapshot[ $row['post_id'] ] = $row;
		}
		return $snapshot;
	}

	/**
	 * Pull one article's snapshot row, or a default if the article
	 * wasn't user-curated at scan time.
	 *
	 * @param array $snapshot Full snapshot keyed by post_id.
	 * @param int   $post_id  Post ID.
	 * @return array
	 */
	private function snapshotForPost( array $snapshot, int $post_id ): array {
		return $snapshot[ $post_id ] ?? array(
			'post_id'   => $post_id,
			'slug'      => '',
			'title'     => '',
			'parent_id' => 0,
		);
	}

	/**
	 * Article body snippet for AI prompts. Truncated to 1500 chars.
	 *
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private function articleSnippet( int $post_id ): string {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return '';
		}
		// post_content is raw markdown — see Intelligence_Wiki_Format.
		return mb_substr( (string) $post->post_content, 0, 1500 );
	}

	// ─── Undo overrides ───────────────────────────────────────────────

	/**
	 * Per-effect undo dispatcher.
	 *
	 * Two wiki-specific effect types live here. Anything else falls
	 * through to parent::undoEffect() which knows the standard
	 * post-content / post-meta / attachment shapes.
	 *
	 * Fan-out walking is handled by the base SystemTask::undo() —
	 * when the scan parent has no own effects it pulls children via
	 * Jobs::get_children() and aggregates their effects through this
	 * dispatcher.
	 *
	 *   - EFFECT_PARENT_CHANGED  → restore previous post_parent.
	 *   - EFFECT_POST_TRASHED    → wp_untrash_post().
	 *
	 * @param array $effect Single effect entry.
	 * @return array
	 */
	protected function undoEffect( array $effect ): array {
		$type = (string) ( $effect['type'] ?? '' );

		switch ( $type ) {
			case self::EFFECT_PARENT_CHANGED:
				return $this->undoParentChanged( $effect );
			case self::EFFECT_POST_TRASHED:
				return $this->undoPostTrashed( $effect );
			default:
				// @phpstan-ignore-next-line Data Machine versions before the release gate stubs expose this at runtime.
				return parent::undoEffect( $effect );
		}
	}

	/**
	 * Restore a wiki article's parent_id to its pre-move value.
	 *
	 * @param array $effect Effect data.
	 * @return array
	 */
	private function undoParentChanged( array $effect ): array {
		$post_id         = (int) ( $effect['target']['post_id'] ?? 0 );
		$previous_parent = (int) ( $effect['previous_parent_id'] ?? 0 );

		if ( $post_id <= 0 ) {
			return array(
				'status' => 'failed',
				'type'   => self::EFFECT_PARENT_CHANGED,
				'reason' => 'Missing post_id',
			);
		}

		$current = get_post( $post_id );
		if ( ! $current ) {
			return array(
				'status' => 'skipped',
				'type'   => self::EFFECT_PARENT_CHANGED,
				'reason' => "Post #{$post_id} no longer exists",
			);
		}

		$result = wp_update_post(
			array(
				'ID'          => $post_id,
				'post_parent' => $previous_parent,
			),
			true
		);

		if ( is_wp_error( $result ) ) {
			return array(
				'status' => 'failed',
				'type'   => self::EFFECT_PARENT_CHANGED,
				'reason' => $result->get_error_message(),
			);
		}

		return array(
			'status'             => 'reverted',
			'type'               => self::EFFECT_PARENT_CHANGED,
			'post_id'            => $post_id,
			'restored_parent_id' => $previous_parent,
		);
	}

	/**
	 * Untrash a wiki article that the apply step trashed.
	 *
	 * @param array $effect Effect data.
	 * @return array
	 */
	private function undoPostTrashed( array $effect ): array {
		$post_id = (int) ( $effect['target']['post_id'] ?? 0 );

		if ( $post_id <= 0 ) {
			return array(
				'status' => 'failed',
				'type'   => self::EFFECT_POST_TRASHED,
				'reason' => 'Missing post_id',
			);
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return array(
				'status' => 'failed',
				'type'   => self::EFFECT_POST_TRASHED,
				'reason' => "Post #{$post_id} not found (hard-deleted?)",
			);
		}

		if ( 'trash' !== $post->post_status ) {
			// Already restored, or never trashed. Idempotent no-op.
			return array(
				'status' => 'skipped',
				'type'   => self::EFFECT_POST_TRASHED,
				'reason' => "Post #{$post_id} status={$post->post_status} (not trashed)",
			);
		}

		// Capture the pre-trash status from the meta WP stamps when
		// it trashes. wp_untrash_post() in modern WP defaults to
		// 'draft' regardless of the original status — we have to
		// hook the wp_untrash_post_status filter to keep 'publish'.
		// The meta record is cleared after wp_untrash_post() runs,
		// so capture it before calling.
		$desired_status = get_post_meta( $post_id, '_wp_trash_meta_status', true );
		if ( empty( $desired_status ) ) {
			$desired_status = 'publish';
		}

		$status_filter = static function ( string $new_status, int $filter_post_id, string $previous_status ) use ( $post_id, $desired_status ): string {
			unset( $previous_status );
			return ( $filter_post_id === $post_id ) ? $desired_status : $new_status;
		};

		add_filter( 'wp_untrash_post_status', $status_filter, 10, 3 );
		$untrashed = wp_untrash_post( $post_id );
		remove_filter( 'wp_untrash_post_status', $status_filter, 10 );

		if ( ! $untrashed ) {
			return array(
				'status' => 'failed',
				'type'   => self::EFFECT_POST_TRASHED,
				'reason' => "wp_untrash_post failed for #{$post_id}",
			);
		}

		return array(
			'status'          => 'reverted',
			'type'            => self::EFFECT_POST_TRASHED,
			'post_id'         => $post_id,
			'restored_status' => $desired_status,
		);
	}
}
