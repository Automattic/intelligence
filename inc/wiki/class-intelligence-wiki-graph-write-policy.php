<?php
/**
 * Auto-write policy for root-scoped wiki graph candidates.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Splits graph candidates into automatic writes, staged exceptions, and hard rejections.
 */
class Intelligence_Wiki_Graph_Write_Policy {

	public const PENDING_ACTION_KIND = 'wiki_graph_exception';

	/**
	 * Register the PendingAction resolver for staged graph exceptions.
	 *
	 * @param array $handlers Current handler map.
	 * @return array
	 */
	public static function register_pending_action_handler( array $handlers ): array {
		if ( isset( $handlers[ self::PENDING_ACTION_KIND ] ) ) {
			return $handlers;
		}

		$handlers[ self::PENDING_ACTION_KIND ] = array(
			'apply'       => array( self::class, 'apply_pending_action' ),
			'can_resolve' => array( self::class, 'can_resolve_pending_action' ),
		);

		return $handlers;
	}

	/**
	 * Apply one approved graph exception.
	 *
	 * @param array $apply_input Stored PendingAction apply input.
	 * @return array
	 */
	public static function apply_pending_action( array $apply_input ): array {
		$root         = Intelligence_Wiki_Graph_Store::normalize_root( (string) ( $apply_input['root'] ?? '' ) );
		$payload      = (array) ( $apply_input['payload'] ?? array() );
		$graph_config = (array) ( $apply_input['graph_config'] ?? array() );

		if ( '' === $root || empty( $payload ) || empty( $graph_config ) ) {
			return array(
				'success' => false,
				'message' => 'Graph pending action is missing root, payload, or graph config.',
			);
		}

		return Intelligence_Wiki_Graph_Store::upsert_extraction( $root, $payload, $graph_config );
	}

	/**
	 * Permission gate for resolving staged graph exceptions.
	 *
	 * @param array  $payload Stored PendingAction payload.
	 * @param string $decision accepted|rejected.
	 * @param int    $user_id Resolving user ID.
	 * @param array  $context Resolver context from Data Machine.
	 * @return bool|\WP_Error
	 */
	public static function can_resolve_pending_action( array $payload, string $decision, int $user_id, array $context = array() ) {
		unset( $decision );

		if ( 0 === $user_id && self::is_system_graph_maintenance_resolver( (string) ( $context['resolver'] ?? '' ) ) ) {
			return true;
		}

		$context = isset( $payload['context'] ) && is_array( $payload['context'] ) ? $payload['context'] : array();
		$page_id = (int) ( $context['page_id'] ?? 0 );
		if ( $page_id > 0 ) {
			if ( $user_id > 0 ? user_can( $user_id, 'edit_post', $page_id ) : current_user_can( 'edit_post', $page_id ) ) {
				return true;
			}
		} elseif ( $user_id > 0 ? user_can( $user_id, 'manage_options' ) : current_user_can( 'manage_options' ) ) {
			return true;
		}

		return new \WP_Error(
			'intelligence_forbidden',
			__( 'You do not have permission to resolve this wiki graph action.', 'intelligence' )
		);
	}

	private static function is_system_graph_maintenance_resolver( string $resolver ): bool {
		return in_array(
			$resolver,
			array(
				'system:wiki-graph-maintain',
				'system:wiki-graph-maintain-ai-review',
			),
			true
		);
	}

	/**
	 * Run graph write policy against one candidate payload.
	 *
	 * @param string $root Root slug.
	 * @param array  $payload Candidate extraction payload.
	 * @param array  $graph_config Brain graph config.
	 * @param array  $options Runner options.
	 * @return array<string,mixed>
	 */
	public static function run( string $root, array $payload, array $graph_config, array $options = array() ): array {
		$root             = Intelligence_Wiki_Graph_Store::normalize_root( $root );
		$dry_run          = ! empty( $options['dry_run'] );
		$auto_write       = ! empty( $options['auto_write'] );
		$stage_exceptions = ! empty( $options['stage_exceptions'] );
		$policy           = (array) ( $graph_config['write_policy'] ?? array() );
		$mode             = (string) ( $policy['mode'] ?? '' );

		if ( '' === $root ) {
			return array(
				'success' => false,
				'message' => 'Known wiki root is required.',
			);
		}

		if ( 'auto_with_exceptions' !== $mode ) {
			return array(
				'success' => false,
				'message' => 'Graph auto-write requires graph_config.write_policy.mode=auto_with_exceptions.',
				'root'    => $root,
			);
		}

		$evaluation = self::evaluate( $root, $payload, $graph_config );
		$result     = array(
			'success'    => true,
			'mode'       => $dry_run ? 'dry-run' : 'auto-write',
			'root'       => $root,
			'policy'     => array(
				'mode'                    => $mode,
				'auto_write'              => $auto_write,
				'stage_exceptions'        => $stage_exceptions,
				'dry_run'                 => $dry_run,
				'approved_relation_count' => count( (array) ( $evaluation['approved_payload']['relations'] ?? array() ) ),
				'exception_count'         => count( (array) ( $evaluation['exceptions'] ?? array() ) ),
				'rejected_count'          => count( (array) ( $evaluation['rejected'] ?? array() ) ),
			),
			'approved'   => (array) ( $evaluation['approved_payload'] ?? array() ),
			'exceptions' => (array) ( $evaluation['exceptions'] ?? array() ),
			'rejected'   => (array) ( $evaluation['rejected'] ?? array() ),
		);

		if ( $dry_run ) {
			$result['message'] = 'Graph write policy dry-run completed without writing or staging.';
			return $result;
		}

		if ( $auto_write && ! empty( $evaluation['approved_payload']['relations'] ) ) {
			$write_result      = Intelligence_Wiki_Graph_Store::upsert_extraction( $root, (array) $evaluation['approved_payload'], $graph_config );
			$result['write']   = array(
				'success'        => ! empty( $write_result['success'] ),
				'entity_count'   => count( (array) ( $write_result['entities'] ?? array() ) ),
				'relation_count' => count( (array) ( $write_result['relations'] ?? array() ) ),
				'errors'         => (array) ( $write_result['errors'] ?? array() ),
			);
			$result['success'] = ! empty( $write_result['success'] );
		} else {
			$result['write'] = array(
				'success'        => true,
				'entity_count'   => 0,
				'relation_count' => 0,
			);
		}

		if ( $stage_exceptions && ! empty( $evaluation['exceptions'] ) ) {
			$result['pending_actions'] = self::stage_exceptions( $root, (array) $evaluation['exceptions'], $graph_config );
			foreach ( (array) $result['pending_actions'] as $pending_action ) {
				if ( empty( $pending_action['success'] ) ) {
					$result['success'] = false;
				}
			}
		}

		$result['message'] = empty( $result['success'] )
			? 'Graph write policy completed with errors.'
			: ( empty( $evaluation['rejected'] ) ? 'Graph write policy completed.' : 'Graph write policy completed with auto-rejections.' );

		return $result;
	}

	/**
	 * Evaluate candidate relations against the bundle-owned write policy.
	 *
	 * @param string $root Root slug.
	 * @param array  $payload Candidate payload.
	 * @param array  $graph_config Brain graph config.
	 * @return array<string,mixed>
	 */
	private static function evaluate( string $root, array $payload, array $graph_config ): array {
		$entities           = is_array( $payload['entities'] ?? null ) ? array_values( (array) $payload['entities'] ) : array();
		$approved_entities  = array();
		$approved_relations = array();
		$exceptions         = array();
		$rejected           = array();
		$relaxed_config     = self::relaxed_validation_config( $graph_config );
		$full_validation    = Intelligence_Wiki_Graph_Schema::validate_extraction( $payload, $root, $relaxed_config );
		$full_review        = is_array( $full_validation['review'] ?? null ) ? (array) $full_validation['review'] : array();
		$review_by_relation = self::relation_review_index( $full_review );

		if ( empty( $full_validation['success'] ) && empty( $full_validation['relations'] ) ) {
			return array(
				'approved_payload' => array(
					'root'      => $root,
					'entities'  => array(),
					'relations' => array(),
				),
				'exceptions'       => array(),
				'rejected'         => array(
					array(
						'relation' => null,
						'message'  => (string) ( $full_validation['message'] ?? 'Graph candidate failed validation.' ),
						'reasons'  => array( 'validator_rejected' ),
						'review'   => $full_review,
					),
				),
			);
		}

		foreach ( array_values( (array) ( $payload['relations'] ?? array() ) ) as $index => $relation ) {
			$relation_payload = array(
				'root'      => $root,
				'entities'  => $entities,
				'relations' => array( $relation ),
			);
			$validation       = Intelligence_Wiki_Graph_Schema::validate_extraction( $relation_payload, $root, $relaxed_config );

			if ( empty( $validation['success'] ) && empty( $validation['relations'] ) ) {
				$rejected[] = array(
					'relation' => $index,
					'message'  => (string) ( $validation['message'] ?? 'Relation failed graph validation.' ),
					'reasons'  => array( 'validator_rejected' ),
					'review'   => (array) ( $validation['review'] ?? array() ),
				);
				continue;
			}

			$normalized_relation     = (array) ( $validation['relations'][0] ?? array() );
			$normalized_entities     = (array) ( $validation['entities'] ?? array() );
			$normalized_entity_by_id = array();
			foreach ( $normalized_entities as $entity ) {
				$entity_id = Intelligence_Wiki_Graph_Store::normalize_id( (string) ( $entity['canonical_id'] ?? $entity['id'] ?? '' ) );
				if ( '' !== $entity_id ) {
					$normalized_entity_by_id[ $entity_id ] = $entity;
				}
			}
			$relation_review = self::merge_relation_review( (array) ( $validation['review'] ?? array() ), (array) ( $review_by_relation[ $index ] ?? array() ) );
			$decision        = self::decision_for_relation( $normalized_relation, $relation_review, $graph_config );

			if ( 'approve' === $decision['action'] ) {
				$approved_relations[] = $normalized_relation;
				foreach ( self::relation_entity_ids( $normalized_relation ) as $entity_id ) {
					if ( isset( $normalized_entity_by_id[ $entity_id ] ) ) {
						$approved_entities[ $entity_id ] = $normalized_entity_by_id[ $entity_id ];
					}
				}
				continue;
			}

			if ( 'reject' === $decision['action'] ) {
				$rejected[] = array(
					'relation' => $index,
					'message'  => 'Relation rejected by graph validation policy.',
					'reasons'  => (array) $decision['reasons'],
					'payload'  => array(
						'root'      => $root,
						'entities'  => $normalized_entities,
						'relations' => array( $normalized_relation ),
					),
					'review'   => $relation_review,
				);
				continue;
			}

			$exception_entities = array();
			foreach ( $normalized_entities as $entity ) {
				$entity_id = Intelligence_Wiki_Graph_Store::normalize_id( (string) ( $entity['canonical_id'] ?? $entity['id'] ?? '' ) );
				if ( in_array( $entity_id, self::relation_entity_ids( $normalized_relation ), true ) ) {
					$exception_entities[] = $entity;
				}
			}

			$exceptions[] = array(
				'relation' => $index,
				'reasons'  => (array) $decision['reasons'],
				'payload'  => array(
					'root'      => $root,
					'entities'  => $exception_entities,
					'relations' => array( $normalized_relation ),
				),
				'review'   => $relation_review,
			);
		}

		return array(
			'approved_payload' => array(
				'root'      => $root,
				'entities'  => array_values( $approved_entities ),
				'relations' => $approved_relations,
			),
			'exceptions'       => $exceptions,
			'rejected'         => $rejected,
		);
	}

	/**
	 * Index full-payload review signals by relation index.
	 *
	 * @param array $review Full validation review payload.
	 * @return array<int,array<string,array>>
	 */
	private static function relation_review_index( array $review ): array {
		$indexed = array();
		foreach ( array( 'rejections', 'conflicts', 'warnings' ) as $bucket ) {
			foreach ( (array) ( $review[ $bucket ] ?? array() ) as $signal ) {
				if ( ! is_array( $signal ) || ! is_numeric( $signal['relation'] ?? null ) ) {
					continue;
				}

				$relation = (int) $signal['relation'];
				if ( ! isset( $indexed[ $relation ] ) ) {
					$indexed[ $relation ] = array();
				}
				$indexed[ $relation ][ $bucket ][] = $signal;
			}
		}

		return $indexed;
	}

	/**
	 * Merge per-relation validation review with full-payload relation signals.
	 *
	 * @param array $base Per-relation validation review.
	 * @param array $extra Full-payload signals for the same relation.
	 * @return array
	 */
	private static function merge_relation_review( array $base, array $extra ): array {
		foreach ( array( 'rejections', 'conflicts', 'warnings' ) as $bucket ) {
			$base[ $bucket ] = array_merge( (array) ( $base[ $bucket ] ?? array() ), (array) ( $extra[ $bucket ] ?? array() ) );
		}

		return $base;
	}

	/**
	 * Build a validation config that preserves ontology rules but lets write policy handle confidence.
	 *
	 * @param array $graph_config Brain graph config.
	 * @return array
	 */
	private static function relaxed_validation_config( array $graph_config ): array {
		$graph_config['confidence_floor'] = 0;
		return $graph_config;
	}

	/**
	 * Decide whether one normalized relation can be auto-written.
	 *
	 * @param array $relation Normalized relation.
	 * @param array $review Validation review signals.
	 * @param array $graph_config Brain graph config.
	 * @return array{action:string,reasons:array}
	 */
	private static function decision_for_relation( array $relation, array $review, array $graph_config ): array {
		$policy    = (array) ( $graph_config['write_policy'] ?? array() );
		$predicate = sanitize_title( str_replace( '_', '-', (string) ( $relation['predicate'] ?? '' ) ) );
		$reasons   = array();

		if ( ! empty( $review['rejections'] ) ) {
			$reasons[] = 'validator_rejected';
		}
		if ( ! empty( $review['conflicts'] ) ) {
			$reasons[] = 'validator_review_required';
		}

		if ( in_array( $predicate, array_map( 'sanitize_title', (array) ( $policy['risky_predicates'] ?? array() ) ), true ) ) {
			$reasons[] = 'risky_predicate';
		}

		$threshold = self::threshold_for_relation( $predicate, $relation, $policy );
		if ( (float) ( $relation['confidence'] ?? 0 ) < $threshold ) {
			$reasons[] = 'confidence_below_threshold';
		}

		$provenance = (array) ( $relation['provenance'] ?? array() );
		if ( ! empty( $policy['requires_provenance'] ) && empty( $provenance ) ) {
			$reasons[] = 'missing_provenance';
		}

		$provider          = sanitize_title( (string) ( $provenance['provider'] ?? $provenance['source_provider'] ?? '' ) );
		$allowed_providers = array_values( array_filter( array_map( 'sanitize_title', (array) ( $policy['allowed_providers'] ?? array() ) ) ) );
		if ( ! empty( $allowed_providers ) && ( '' === $provider || ! in_array( $provider, $allowed_providers, true ) ) ) {
			$reasons[] = 'provider_not_allowed';
		}

		$reasons          = array_values( array_unique( $reasons ) );
		$reviewable_flags = array( 'validator_review_required', 'risky_predicate' );
		$has_reviewable   = (bool) array_intersect( $reviewable_flags, $reasons );
		$action           = in_array( 'validator_rejected', $reasons, true ) ? 'reject' : ( empty( $reasons ) ? 'approve' : ( $has_reviewable ? 'stage_exception' : 'reject' ) );

		return array(
			'action'  => $action,
			'reasons' => $reasons,
		);
	}

	/**
	 * Resolve confidence threshold from predicate/source policy.
	 *
	 * @param string $predicate Predicate slug.
	 * @param array  $relation Normalized relation.
	 * @param array  $policy Write policy.
	 * @return float
	 */
	private static function threshold_for_relation( string $predicate, array $relation, array $policy ): float {
		$threshold     = is_numeric( $policy['default_confidence_threshold'] ?? null ) ? (float) $policy['default_confidence_threshold'] : 0.9;
		$per_predicate = (array) ( $policy['confidence_thresholds'] ?? array() );
		if ( is_numeric( $per_predicate[ $predicate ] ?? null ) ) {
			$threshold = (float) $per_predicate[ $predicate ];
		}

		$provenance = (array) ( $relation['provenance'] ?? array() );
		$provider   = sanitize_title( (string) ( $provenance['provider'] ?? $provenance['source_provider'] ?? '' ) );
		$per_source = (array) ( $policy['source_confidence_thresholds'] ?? array() );
		if ( '' !== $provider && is_numeric( $per_source[ $provider ] ?? null ) ) {
			$threshold = max( $threshold, (float) $per_source[ $provider ] );
		}

		return max( 0, min( 1, $threshold ) );
	}

	/**
	 * Entity IDs referenced by a relation.
	 *
	 * @param array $relation Normalized relation.
	 * @return array<int,string>
	 */
	private static function relation_entity_ids( array $relation ): array {
		$ids = array( Intelligence_Wiki_Graph_Store::normalize_id( (string) ( $relation['subject'] ?? '' ) ) );
		if ( 'entity' === (string) ( $relation['object_kind'] ?? '' ) ) {
			$ids[] = Intelligence_Wiki_Graph_Store::normalize_id( (string) ( $relation['object'] ?? '' ) );
		}
		return array_values( array_filter( array_unique( $ids ) ) );
	}

	/**
	 * Stage exception relations through Data Machine PendingActions.
	 *
	 * @param string $root Root slug.
	 * @param array  $exceptions Exception rows.
	 * @param array  $graph_config Brain graph config snapshot.
	 * @return array<int,array>
	 */
	private static function stage_exceptions( string $root, array $exceptions, array $graph_config ): array {
		$out = array();
		foreach ( $exceptions as $exception ) {
			$out[] = self::stage_exception( $root, (array) $exception, $graph_config );
		}
		return $out;
	}

	/**
	 * Stage one exception relation through Data Machine PendingActions.
	 *
	 * @param string $root Root slug.
	 * @param array  $exception Exception row.
	 * @param array  $graph_config Brain graph config snapshot.
	 * @return array
	 */
	private static function stage_exception( string $root, array $exception, array $graph_config ): array {
		if ( ! class_exists( '\DataMachine\Engine\AI\Actions\PendingActionHelper' )
			|| ! class_exists( '\DataMachine\Engine\AI\Actions\PendingActionStore' ) ) {
			return array(
				'success' => false,
				'message' => Intelligence_Runtime_Capabilities::data_machine_required_message( 'Wiki graph review staging' ),
			);
		}

		$payload  = (array) ( $exception['payload'] ?? array() );
		$relation = (array) ( $payload['relations'][0] ?? array() );
		$summary  = sprintf(
			'Stage wiki graph exception for %s: %s %s %s',
			$root,
			(string) ( $relation['subject'] ?? '' ),
			(string) ( $relation['predicate'] ?? '' ),
			(string) ( $relation['object'] ?? '' )
		);
		$existing = self::find_existing_pending_exception( $root, $relation );
		if ( null !== $existing ) {
			return array(
				'success'      => true,
				'staged'       => false,
				'duplicate'    => true,
				'action_id'    => (string) ( $existing['action_id'] ?? '' ),
				'kind'         => self::PENDING_ACTION_KIND,
				'summary'      => (string) ( $existing['summary'] ?? $summary ),
				'resolve_with' => 'resolve_pending_action',
			);
		}

		$action_id = \DataMachine\Engine\AI\Actions\PendingActionStore::generate_id();
		$envelope  = \DataMachine\Engine\AI\Actions\PendingActionHelper::stage(
			array(
				'action_id'    => $action_id,
				'kind'         => self::PENDING_ACTION_KIND,
				'summary'      => $summary,
				'apply_input'  => array(
					'root'         => $root,
					'payload'      => $payload,
					'graph_config' => $graph_config,
					'reasons'      => (array) ( $exception['reasons'] ?? array() ),
				),
				'preview_data' => array(
					'type'      => 'wiki_graph_exception',
					'summary'   => $summary,
					'reasons'   => (array) ( $exception['reasons'] ?? array() ),
					'candidate' => $payload,
				),
				'context'      => array(
					'root'      => $root,
					'page_id'   => (int) ( $relation['page_id'] ?? 0 ),
					'predicate' => (string) ( $relation['predicate'] ?? '' ),
				),
			)
		);

		if ( empty( $envelope['staged'] ) ) {
			return array(
				'success' => false,
				'message' => (string) ( $envelope['error'] ?? 'Failed to stage wiki graph pending action.' ),
			);
		}

		return array_merge( $envelope, array( 'success' => true ) );
	}

	/**
	 * Find an open graph exception for the same root/relation.
	 *
	 * @param string $root Root slug.
	 * @param array  $relation Relation payload.
	 * @return array<string,mixed>|null
	 */
	private static function find_existing_pending_exception( string $root, array $relation ): ?array {
		// @phpstan-ignore function.alreadyNarrowedType (Older Data Machine versions may not expose this method.)
		if ( ! method_exists( '\DataMachine\Engine\AI\Actions\PendingActionStore', 'list' ) ) {
			return null;
		}

		$relation_key = Intelligence_Wiki_Graph_Store::relation_key_for( $root, $relation );
		if ( '' === $relation_key ) {
			return null;
		}

		// @phpstan-ignore-next-line Runtime Data Machine exposes PendingActionStore::list(); older CI dependency stubs may not.
		$rows = \DataMachine\Engine\AI\Actions\PendingActionStore::list(
			array(
				'kind'   => self::PENDING_ACTION_KIND,
				'status' => 'pending',
				'limit'  => 500,
			)
		);

		foreach ( (array) $rows as $row ) {
			if ( self::pending_exception_relation_key( (array) $row ) === $relation_key ) {
				return (array) $row;
			}
		}

		return null;
	}

	/**
	 * Return the relation key represented by a pending graph exception row.
	 *
	 * @param array $row PendingAction row.
	 * @return string
	 */
	private static function pending_exception_relation_key( array $row ): string {
		$apply_input = isset( $row['apply_input'] ) && is_array( $row['apply_input'] ) ? $row['apply_input'] : array();
		$payload     = isset( $apply_input['payload'] ) && is_array( $apply_input['payload'] ) ? $apply_input['payload'] : array();
		$root        = Intelligence_Wiki_Graph_Store::normalize_root( (string) ( $apply_input['root'] ?? $payload['root'] ?? '' ) );
		$relation    = isset( $payload['relations'][0] ) && is_array( $payload['relations'][0] ) ? $payload['relations'][0] : array();

		if ( '' === $root || empty( $relation ) ) {
			return '';
		}

		return Intelligence_Wiki_Graph_Store::relation_key_for( $root, $relation );
	}
}
