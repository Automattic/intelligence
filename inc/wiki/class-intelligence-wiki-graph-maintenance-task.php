<?php
/**
 * Wiki Graph Maintenance Task.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use DataMachine\Engine\AI\Actions\PendingActionStore;
use DataMachine\Engine\AI\Actions\ResolvePendingActionAbility;
use DataMachine\Engine\AI\System\Tasks\SystemTask;

/**
 * Deterministic graph pending-action maintenance.
 */
class Intelligence_Wiki_Graph_Maintenance_Task extends SystemTask {

	public function getTaskType(): string {
		return 'wiki_graph_maintain';
	}

	public function requiresAgentContext(): bool {
		return false;
	}

	/**
	 * Declare deterministic maintenance plus optional AI review/finalize steps.
	 *
	 * @param array $params Task parameters from the scheduler.
	 * @return array<string,array>
	 */
	public function getWorkflow( array $params ): array {
		$ai_review = ! empty( $params['ai_review'] ) && ! in_array( (string) $params['ai_review'], array( '0', 'false', 'no' ), true );
		if ( ! $ai_review ) {
			return array(
				'steps' => array(
					array(
						'step_type'          => 'system_task',
						'flow_step_settings' => array(
							'task_type' => $this->getTaskType(),
							'params'    => $params,
						),
					),
				),
			);
		}

		$scan_params                    = $params;
		$scan_params['ai_review']       = false;
		$scan_params['emit_ai_payload'] = true;

		$finalize_params                 = $params;
		$finalize_params['phase']        = 'apply_ai_decisions';
		$finalize_params['apply']        = ! empty( $params['ai_review_apply'] ) && ! in_array( (string) $params['ai_review_apply'], array( '0', 'false', 'no' ), true );
		$finalize_params['review_limit'] = max( 1, min( 150, (int) ( $params['ai_review_limit'] ?? 20 ) ) );

		return array(
			'steps' => array(
				array(
					'step_type'          => 'system_task',
					'flow_step_settings' => array(
						'task_type' => $this->getTaskType(),
						'params'    => $scan_params,
					),
				),
				array(
					'step_type'     => 'ai',
					'label'         => 'Wiki graph exception AI review',
					'agent_modes'   => array( 'system' ),
					'enabled_tools' => array( 'consult_agent' ),
					'system_prompt' => self::aiReviewSystemPrompt(),
					'user_message'  => 'Review the wiki graph exception packet from the previous step. Consult the listed root owner agent before any accept decision. Return only the required JSON decision object.',
				),
				array(
					'step_type'          => 'system_task',
					'flow_step_settings' => array(
						'task_type' => $this->getTaskType(),
						'params'    => $finalize_params,
					),
				),
			),
		);
	}

	public static function getTaskMeta(): array {
		return array(
			'label'           => 'Wiki Graph Maintain',
			'description'     => 'Deterministically drains safe wiki graph PendingActions: rejects malformed/self/validator-junk and accepts already-written idempotent graph exceptions while leaving semantic conflicts for review.',
			'setting_key'     => null,
			'default_enabled' => true,
			'trigger'         => 'Scheduled background maintenance or on-demand CLI run',
			'trigger_type'    => 'manual_or_background',
			'supports_run'    => true,
		);
	}

	/**
	 * This task needs data packets only for the AI-decision finalizer phase.
	 *
	 * @return bool
	 */
	public function needsPipelineContext(): bool {
		return true;
	}

	/**
	 * Process bounded graph exception pending actions.
	 *
	 * @param int   $jobId Data Machine job ID.
	 * @param array $params Task params.
	 */
	public function executeTask( int $jobId, array $params ): void {
		if ( ! class_exists( PendingActionStore::class ) || ! class_exists( ResolvePendingActionAbility::class ) ) {
			// @phpstan-ignore-next-line Runtime SystemTask exposes failJob(); older CI dependency stubs may not.
			$this->failJob( $jobId, 'Data Machine PendingAction classes are unavailable.' );
			return;
		}

		if ( 'apply_ai_decisions' === (string) ( $params['phase'] ?? '' ) ) {
			$this->applyAiDecisions( $jobId, $params );
			return;
		}

		$limit           = max( 1, min( 500, (int) ( $params['limit'] ?? 100 ) ) );
		$apply           = ! empty( $params['apply'] ) && ! in_array( (string) $params['apply'], array( '0', 'false', 'no' ), true );
		$emit_ai_payload = ! empty( $params['emit_ai_payload'] );
		$ai_review_limit = max( 1, min( 150, (int) ( $params['ai_review_limit'] ?? 20 ) ) );
		// @phpstan-ignore-next-line Runtime Data Machine exposes PendingActionStore::list(); older CI dependency stubs may not.
		$rows = PendingActionStore::list(
			array(
				'kind'   => Intelligence_Wiki_Graph_Write_Policy::PENDING_ACTION_KIND,
				'status' => 'pending',
				'limit'  => $limit,
			)
		);

		$results            = array(
			'inspected' => 0,
			'accepted'  => 0,
			'rejected'  => 0,
			'safe'      => array(),
			'pending'   => array(),
			'errors'    => array(),
			'dry_run'   => ! $apply,
		);
		$seen_relation_keys = array();
		$ai_review_items    = array();

		foreach ( (array) $rows as $row ) {
			++$results['inspected'];

			$action_id    = (string) ( $row['action_id'] ?? '' );
			$relation_key = self::pendingActionRelationKey( (array) $row );
			$decision     = self::classifyPendingAction( (array) $row );

			if ( 'manual_review' === (string) ( $decision['action'] ?? '' ) && '' !== $relation_key && isset( $seen_relation_keys[ $relation_key ] ) ) {
				$decision = array(
					'action'             => 'reject',
					'reason'             => 'duplicate_pending_exception',
					'root'               => (string) ( $decision['root'] ?? '' ),
					'relation_key'       => $relation_key,
					'original_action_id' => (string) $seen_relation_keys[ $relation_key ],
				);
			}

			if ( 'manual_review' === (string) ( $decision['action'] ?? '' ) && '' !== $relation_key && ! isset( $seen_relation_keys[ $relation_key ] ) ) {
				$seen_relation_keys[ $relation_key ] = $action_id;
			}

			$entry = array_merge( array( 'action_id' => $action_id ), $decision );

			if ( ! in_array( (string) ( $decision['action'] ?? '' ), array( 'accept', 'reject' ), true ) ) {
				$results['pending'][] = $entry;
				if ( $emit_ai_payload && count( $ai_review_items ) < $ai_review_limit ) {
					$ai_review_items[] = self::pendingActionReviewItem( (array) $row, $decision );
				}
				continue;
			}

			$results['safe'][] = $entry;
			if ( ! $apply ) {
				continue;
			}

			$resolved = ResolvePendingActionAbility::execute(
				array(
					'action_id' => $action_id,
					'decision'  => 'accept' === $decision['action'] ? 'accepted' : 'rejected',
					'resolver'  => 'system:wiki-graph-maintain',
				)
			);
			if ( is_wp_error( $resolved ) ) {
				$resolved = array(
					'success' => false,
					'error'   => $resolved->get_error_message(),
				);
			}

			if ( ! empty( $resolved['success'] ) ) {
				if ( 'accept' === $decision['action'] ) {
					++$results['accepted'];
				} else {
					++$results['rejected'];
				}
				continue;
			}

			$results['errors'][] = array(
				'action_id' => $action_id,
				'error'     => (string) ( $resolved['error'] ?? 'Failed to resolve pending action.' ),
			);
		}

		if ( $emit_ai_payload && ! empty( $ai_review_items ) ) {
			$results['suppress_result_packet'] = true;
			$results['output_data_packets']    = array(
				array(
					'type'     => 'wiki_graph_exception_review',
					'data'     => array(
						'title' => 'Wiki graph exceptions needing AI review',
						'body'  => wp_json_encode(
							array(
								'task'        => 'wiki_graph_exception_review',
								'instruction' => 'Review these pending semantic graph exceptions. Consult each item root_owner_agent before accepting. Return JSON only.',
								'items'       => $ai_review_items,
							)
						),
					),
					'metadata' => array(
						'source_type' => 'wiki_graph_maintain',
						'count'       => count( $ai_review_items ),
					),
				),
			);
		} elseif ( $emit_ai_payload ) {
			$results['job_status'] = 'completed_no_items';
		}

		// @phpstan-ignore-next-line Runtime SystemTask exposes completeJob(); older CI dependency stubs may not.
		$this->completeJob( $jobId, $results );
	}

	/**
	 * Classify one graph PendingAction without semantic guessing.
	 *
	 * @param array $row PendingAction row.
	 * @return array<string,mixed>
	 */
	public static function classifyPendingAction( array $row ): array {
		$apply_input = isset( $row['apply_input'] ) && is_array( $row['apply_input'] ) ? $row['apply_input'] : array();
		$payload     = isset( $apply_input['payload'] ) && is_array( $apply_input['payload'] ) ? $apply_input['payload'] : array();
		$relation    = isset( $payload['relations'][0] ) && is_array( $payload['relations'][0] ) ? $payload['relations'][0] : array();
		$root        = Intelligence_Wiki_Graph_Store::normalize_root( (string) ( $apply_input['root'] ?? $payload['root'] ?? '' ) );
		$reasons     = array_values( array_filter( array_map( 'strval', (array) ( $apply_input['reasons'] ?? array() ) ) ) );

		if ( '' === $root || empty( $relation ) ) {
			return array(
				'action' => 'reject',
				'reason' => 'malformed_graph_exception',
			);
		}

		$subject     = Intelligence_Wiki_Graph_Store::normalize_id( (string) ( $relation['subject'] ?? $relation['subject_id'] ?? '' ) );
		$object_kind = strtolower( (string) ( $relation['object_kind'] ?? 'entity' ) );
		$object      = Intelligence_Wiki_Graph_Store::normalize_id( (string) ( $relation['object'] ?? $relation['object_id'] ?? '' ) );

		if ( 'entity' === $object_kind && '' !== $subject && $subject === $object ) {
			return array(
				'action' => 'reject',
				'reason' => 'self_relation',
				'root'   => $root,
			);
		}

		if ( in_array( 'validator_rejected', $reasons, true ) ) {
			return array(
				'action' => 'reject',
				'reason' => 'validator_rejected',
				'root'   => $root,
			);
		}

		$reviewable_reasons = array( 'validator_review_required', 'risky_predicate' );
		if ( ! empty( $reasons ) && ! array_intersect( $reviewable_reasons, $reasons ) ) {
			return array(
				'action'  => 'reject',
				'reason'  => 'non_reviewable_policy_miss',
				'root'    => $root,
				'reasons' => $reasons,
			);
		}

		$relation_key = Intelligence_Wiki_Graph_Store::relation_key_for( $root, $relation );
		if ( '' !== $relation_key && Intelligence_Wiki_Graph_Store::relation_exists( $root, $relation_key ) ) {
			return array(
				'action'       => 'accept',
				'reason'       => 'already_written_idempotent',
				'root'         => $root,
				'relation_key' => $relation_key,
			);
		}

		return array(
			'action'  => 'manual_review',
			'reason'  => empty( $reasons ) ? 'semantic_review_required' : 'unsafe_to_resolve_automatically',
			'root'    => $root,
			'reasons' => $reasons,
		);
	}

	/**
	 * Return the graph relation key represented by a pending action row.
	 *
	 * @param array $row PendingAction row.
	 * @return string
	 */
	private static function pendingActionRelationKey( array $row ): string {
		$apply_input = isset( $row['apply_input'] ) && is_array( $row['apply_input'] ) ? $row['apply_input'] : array();
		$payload     = isset( $apply_input['payload'] ) && is_array( $apply_input['payload'] ) ? $apply_input['payload'] : array();
		$relation    = isset( $payload['relations'][0] ) && is_array( $payload['relations'][0] ) ? $payload['relations'][0] : array();
		$root        = Intelligence_Wiki_Graph_Store::normalize_root( (string) ( $apply_input['root'] ?? $payload['root'] ?? '' ) );

		if ( '' === $root || empty( $relation ) ) {
			return '';
		}

		return Intelligence_Wiki_Graph_Store::relation_key_for( $root, $relation );
	}

	/**
	 * Build the compact payload handed from deterministic maintenance to AI.
	 *
	 * @param array $row      PendingAction row.
	 * @param array $decision Deterministic classification.
	 * @return array<string,mixed>
	 */
	private static function pendingActionReviewItem( array $row, array $decision ): array {
		$apply_input  = isset( $row['apply_input'] ) && is_array( $row['apply_input'] ) ? $row['apply_input'] : array();
		$payload      = isset( $apply_input['payload'] ) && is_array( $apply_input['payload'] ) ? $apply_input['payload'] : array();
		$relation     = isset( $payload['relations'][0] ) && is_array( $payload['relations'][0] ) ? $payload['relations'][0] : array();
		$graph_config = isset( $apply_input['graph_config'] ) && is_array( $apply_input['graph_config'] ) ? $apply_input['graph_config'] : array();
		$root         = Intelligence_Wiki_Graph_Store::normalize_root( (string) ( $decision['root'] ?? $apply_input['root'] ?? $payload['root'] ?? '' ) );

		return array(
			'action_id'        => (string) ( $row['action_id'] ?? '' ),
			'root'             => $root,
			'root_owner_agent' => self::rootOwnerAgent( $root ),
			'summary'          => (string) ( $row['summary'] ?? '' ),
			'reasons'          => (array) ( $decision['reasons'] ?? $apply_input['reasons'] ?? array() ),
			'relation'         => $relation,
			'entities'         => (array) ( $payload['entities'] ?? array() ),
			'policy'           => array(
				'confidence_floor' => $graph_config['confidence_floor'] ?? null,
				'write_policy'     => $graph_config['write_policy'] ?? array(),
				'predicate_rules'  => $graph_config['relation_predicates'][ (string) ( $relation['predicate'] ?? '' ) ] ?? array(),
				'rubric'           => (string) ( $graph_config['rubric'] ?? '' ),
			),
		);
	}

	/**
	 * Apply AI decisions emitted by the previous AI step.
	 *
	 * @param int   $jobId  Job ID.
	 * @param array $params Task params.
	 */
	private function applyAiDecisions( int $jobId, array $params ): void {
		$apply     = ! empty( $params['apply'] ) && ! in_array( (string) $params['apply'], array( '0', 'false', 'no' ), true );
		$limit     = max( 1, min( 150, (int) ( $params['review_limit'] ?? 20 ) ) );
		$decisions = self::extractAiDecisions( (array) ( $params['data_packets'] ?? array() ) );

		$results = array(
			'inspected'    => count( $decisions ),
			'accepted'     => 0,
			'rejected'     => 0,
			'kept_pending' => 0,
			'skipped'      => array(),
			'errors'       => array(),
			'dry_run'      => ! $apply,
		);

		foreach ( array_slice( $decisions, 0, $limit ) as $decision ) {
			$normalized = self::normalizeAiDecision( (array) $decision );
			$action_id  = $normalized['action_id'];

			if ( '' === $action_id ) {
				$results['skipped'][] = array(
					'reason' => 'missing_action_id',
				);
				continue;
			}

			if ( 'keep_pending' === $normalized['decision'] ) {
				++$results['kept_pending'];
				continue;
			}

			if ( ! in_array( $normalized['decision'], array( 'accept', 'reject' ), true ) ) {
				$results['skipped'][] = array(
					'action_id' => $action_id,
					'reason'    => 'unsupported_decision',
				);
				continue;
			}

			if ( ! $apply ) {
				continue;
			}

			$resolved = ResolvePendingActionAbility::execute(
				array(
					'action_id' => $action_id,
					'decision'  => 'accept' === $normalized['decision'] ? 'accepted' : 'rejected',
					'resolver'  => 'system:wiki-graph-maintain-ai-review',
					'context'   => array(
						'reason'          => $normalized['reason'],
						'evidence'        => $normalized['evidence'],
						'consulted_agent' => $normalized['consulted_agent'],
					),
				)
			);
			if ( is_wp_error( $resolved ) ) {
				$resolved = array(
					'success' => false,
					'error'   => $resolved->get_error_message(),
				);
			}

			if ( empty( $resolved['success'] ) ) {
				$results['errors'][] = array(
					'action_id' => $action_id,
					'error'     => (string) ( $resolved['error'] ?? 'Failed to resolve pending action.' ),
				);
				continue;
			}

			if ( 'accept' === $normalized['decision'] ) {
				++$results['accepted'];
			} else {
				++$results['rejected'];
			}
		}

		// @phpstan-ignore-next-line Runtime SystemTask exposes completeJob(); older CI dependency stubs may not.
		$this->completeJob( $jobId, $results );
	}

	/**
	 * Extract AI review JSON decisions from AI response packets.
	 *
	 * @param array $packets Data packets.
	 * @return array<int,array>
	 */
	private static function extractAiDecisions( array $packets ): array {
		foreach ( $packets as $packet ) {
			if ( ! is_array( $packet ) ) {
				continue;
			}

			$body = (string) ( $packet['data']['body'] ?? '' );
			if ( '' === trim( $body ) ) {
				continue;
			}

			$decoded = self::parseJsonObject( $body );
			if ( isset( $decoded['decisions'] ) && is_array( $decoded['decisions'] ) ) {
				return $decoded['decisions'];
			}
		}

		return array();
	}

	/**
	 * Parse a JSON object from model output.
	 *
	 * @param string $raw Raw output.
	 * @return array<string,mixed>
	 */
	private static function parseJsonObject( string $raw ): array {
		$text = trim( $raw );
		if ( preg_match( '/```(?:json)?\s*(\{.*?\})\s*```/s', $text, $matches ) ) {
			$text = $matches[1];
		} elseif ( preg_match( '/\{.*\}/s', $text, $matches ) ) {
			$text = $matches[0];
		}

		$decoded = json_decode( $text, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * Normalize one AI decision.
	 *
	 * @param array $decision Raw decision.
	 * @return array{action_id:string,decision:string,reason:string,evidence:string,consulted_agent:string}
	 */
	private static function normalizeAiDecision( array $decision ): array {
		$value = sanitize_key( str_replace( '-', '_', (string) ( $decision['decision'] ?? $decision['action'] ?? 'keep_pending' ) ) );
		if ( ! in_array( $value, array( 'accept', 'reject', 'keep_pending' ), true ) ) {
			$value = 'keep_pending';
		}

		return array(
			'action_id'       => sanitize_text_field( (string) ( $decision['action_id'] ?? '' ) ),
			'decision'        => $value,
			'reason'          => sanitize_text_field( (string) ( $decision['reason'] ?? '' ) ),
			'evidence'        => sanitize_textarea_field( (string) ( $decision['evidence'] ?? '' ) ),
			'consulted_agent' => sanitize_title( (string) ( $decision['consulted_agent'] ?? '' ) ),
		);
	}

	/**
	 * Resolve a root's owning wiki brain agent slug.
	 *
	 * @param string $root Wiki root.
	 * @return string
	 */
	private static function rootOwnerAgent( string $root ): string {
		if ( '' === $root || ! class_exists( 'Intelligence_Wiki_Brains' ) ) {
			return '';
		}

		$brain = Intelligence_Wiki_Brains::get( $root );
		return is_array( $brain ) ? sanitize_title( (string) ( $brain['agent'] ?? '' ) ) : '';
	}

	/**
	 * Prompt for the workflow AI step.
	 *
	 * @return string
	 */
	private static function aiReviewSystemPrompt(): string {
		return 'You review pending wiki graph exceptions after deterministic maintenance. Use the wiki_graph_exception_review packet. For every candidate, choose one of accept, reject, or keep_pending. Accept only when the evidence directly supports the exact subject-predicate-object relation and the predicate policy shape is satisfied. Reject weak, vague, co-mention-only, wrong-predicate, wrong-entity, self-relation, or unsupported relations. Keep pending when the evidence is insufficient for a safe decision. Consult the listed root_owner_agent before any accept decision. Return only JSON with this shape: {"decisions":[{"action_id":"...","decision":"accept|reject|keep_pending","reason":"...","evidence":"...","consulted_agent":"agent-slug-or-empty"}]}. Do not call resolve_pending_action; a later system step applies explicit decisions.';
	}
}
