<?php
/**
 * Wiki review item contracts backed by Data Machine PendingActions.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Projects raw PendingAction rows into a stable frontend-facing review contract.
 */
class Intelligence_Wiki_Review_Items {

	private const REVIEW_KINDS = array(
		'intelligence_wiki_generated_page_decision',
		'intelligence_wiki_private_identifier_review',
		'wiki_maintain_mutation',
		'wiki_graph_exception',
	);

	/**
	 * List review items for a wiki root.
	 *
	 * @param array $args Query args.
	 * @return array|WP_Error
	 */
	public static function list( array $args ) {
		$root  = self::normalize_root( (string) ( $args['root'] ?? '' ) );
		$limit = max( 1, min( 100, (int) ( $args['limit'] ?? 50 ) ) );

		if ( '' === $root ) {
			return new \WP_Error( 'intelligence_missing_wiki_root', __( 'A wiki root is required.', 'intelligence' ) );
		}

		$list_ability = self::pending_action_ability( 'datamachine/list-pending-actions' );
		if ( $list_ability instanceof \WP_Error ) {
			return $list_ability;
		}

		$items  = array();
		$counts = array_fill_keys( self::REVIEW_KINDS, 0 );
		foreach ( self::REVIEW_KINDS as $kind ) {
			$result = $list_ability->execute(
				array(
					'status'  => 'pending',
					'kind'    => $kind,
					'context' => array( 'root' => $root ),
					'limit'   => $limit,
				)
			);

			if ( empty( $result['success'] ) ) {
				return new \WP_Error(
					'intelligence_pending_action_list_failed',
					(string) ( $result['message'] ?? __( 'Data Machine could not list pending actions.', 'intelligence' ) )
				);
			}

			$rows            = array_filter( isset( $result['actions'] ) && is_array( $result['actions'] ) ? $result['actions'] : array(), array( __CLASS__, 'is_reviewable' ) );
			$counts[ $kind ] = count( $rows );
			foreach ( $rows as $row ) {
				$item = self::from_pending_action_row( (array) $row );
				if ( null !== $item ) {
					$items[] = $item;
				}
			}
		}

		usort(
			$items,
			static fn( array $a, array $b ): int => strcmp( (string) ( $b['created_at'] ?? '' ), (string) ( $a['created_at'] ?? '' ) )
		);

		return array(
			'success' => true,
			'root'    => $root,
			'total'   => count( $items ),
			'counts'  => $counts,
			'items'   => array_slice( $items, 0, $limit ),
		);
	}

	/**
	 * Read one review item by PendingAction id.
	 *
	 * @param string $action_id Pending action id.
	 * @param string $root      Expected wiki root.
	 * @return array|WP_Error
	 */
	public static function get( string $action_id, string $root ) {
		$root = self::normalize_root( $root );
		if ( '' === $action_id || '' === $root ) {
			return new \WP_Error( 'intelligence_invalid_review_item', __( 'A review item id and wiki root are required.', 'intelligence' ) );
		}

		$list = self::list(
			array(
				'root'  => $root,
				'limit' => 100,
			)
		);
		if ( $list instanceof \WP_Error ) {
			return $list;
		}

		foreach ( (array) ( $list['items'] ?? array() ) as $item ) {
			if ( (string) ( $item['id'] ?? '' ) === $action_id ) {
				return array(
					'success' => true,
					'item'    => $item,
				);
			}
		}

		return new \WP_Error( 'intelligence_review_item_not_found', __( 'Review item not found for this wiki root.', 'intelligence' ) );
	}

	/**
	 * Resolve one review item through Data Machine.
	 *
	 * @param string $action_id Pending action id.
	 * @param string $root      Expected wiki root.
	 * @param string $decision  accept|reject|keep_pending.
	 * @param string $note      Optional reviewer note.
	 * @return array|WP_Error
	 */
	public static function decide( string $action_id, string $root, string $decision, string $note = '' ) {
		$item = self::get( $action_id, $root );
		if ( $item instanceof \WP_Error ) {
			return $item;
		}

		$datamachine_decision = self::datamachine_decision( $decision );
		if ( 'keep_pending' === $decision ) {
			return array(
				'success'          => true,
				'id'               => $action_id,
				'decision'         => 'keep_pending',
				'pending_decision' => 'keep_pending',
				'result'           => array(
					'success' => true,
					'status'  => 'pending',
					'note'    => $note,
				),
			);
		}

		if ( '' === $datamachine_decision ) {
			return new \WP_Error( 'intelligence_invalid_review_decision', __( 'Review decision must be accept, reject, or keep_pending.', 'intelligence' ) );
		}

		$resolve_ability = self::pending_action_ability( 'agents/resolve-pending-action' );
		if ( $resolve_ability instanceof \WP_Error ) {
			return $resolve_ability;
		}

		$result = $resolve_ability->execute(
			array_filter(
				array(
					'action_id' => $action_id,
					'decision'  => $datamachine_decision,
					'note'      => $note,
					'reason'    => $note,
				),
				static fn( $value ): bool => '' !== $value
			)
		);
		if ( is_wp_error( $result ) ) {
			return new \WP_Error(
				'intelligence_pending_action_resolve_failed',
				$result->get_error_message(),
				array( 'cause' => $result->get_error_code() )
			);
		}

		if ( empty( $result['success'] ) ) {
			return new \WP_Error(
				'intelligence_pending_action_resolve_failed',
				(string) ( $result['message'] ?? __( 'Data Machine could not resolve the pending action.', 'intelligence' ) )
			);
		}

		return array(
			'success'          => true,
			'id'               => $action_id,
			'decision'         => $decision,
			'pending_decision' => $datamachine_decision,
			'result'           => $result,
		);
	}

	/**
	 * Project one Data Machine PendingAction row into the wiki review contract.
	 *
	 * @param array $row Raw PendingAction row.
	 * @return array|null
	 */
	private static function from_pending_action_row( array $row ): ?array {
		$action_id = (string) ( $row['action_id'] ?? $row['id'] ?? '' );
		$kind      = (string) ( $row['kind'] ?? '' );
		if ( '' === $action_id || ! in_array( $kind, self::REVIEW_KINDS, true ) ) {
			return null;
		}

		$context      = isset( $row['context'] ) && is_array( $row['context'] ) ? $row['context'] : array();
		$apply_input  = isset( $row['apply_input'] ) && is_array( $row['apply_input'] ) ? $row['apply_input'] : array();
		$preview_data = isset( $row['preview_data'] ) && is_array( $row['preview_data'] ) ? $row['preview_data'] : array();
		$root         = self::normalize_root( (string) ( $context['root'] ?? $apply_input['root'] ?? $apply_input['identity']['root'] ?? '' ) );

		return array(
			'id'               => $action_id,
			'kind'             => $kind,
			'review_type'      => self::review_type( $kind, $apply_input, $preview_data ),
			'status'           => (string) ( $row['status'] ?? 'pending' ),
			'title'            => self::title( $row, $apply_input, $preview_data ),
			'root'             => $root,
			'proposed_action'  => self::proposed_action( $kind, $apply_input, $preview_data ),
			'source_evidence'  => self::source_evidence( $apply_input, $preview_data ),
			'confidence'       => self::confidence( $apply_input, $preview_data ),
			'risk'             => self::risk( $kind, $apply_input, $preview_data ),
			'affected'         => self::affected( $apply_input, $preview_data, $context ),
			'rollback_notes'   => self::rollback_notes( $kind, $apply_input ),
			'reviewer_actions' => array( 'accept', 'reject', 'keep_pending' ),
			'created_at'       => (string) ( $row['created_at_iso'] ?? $row['created_at'] ?? '' ),
			'summary'          => (string) ( $row['summary'] ?? $preview_data['summary'] ?? '' ),
			'preview'          => self::safe_preview( $preview_data ),
		);
	}

	private static function pending_action_ability( string $name ) {
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $name ) : null;
		if ( ! is_object( $ability ) ) {
			return new \WP_Error(
				'intelligence_pending_actions_unavailable',
				sprintf(
					/* translators: %s: Data Machine ability name. */
					__( 'Data Machine pending-action ability %s is unavailable. This review queue depends on Data Machine generic pending-action list/apply support.', 'intelligence' ),
					$name
				)
			);
		}

		return $ability;
	}

	private static function normalize_root( string $root ): string {
		return trim( $root, "/ \t\n\r\0\x0B" );
	}

	private static function datamachine_decision( string $decision ): string {
		return array(
			'accept' => 'accepted',
			'reject' => 'rejected',
		)[ $decision ] ?? '';
	}

	private static function review_type( string $kind, array $apply_input, array $preview_data ): string {
		if ( 'wiki_maintain_mutation' === $kind ) {
			return 'wiki_structure';
		}
		if ( 'wiki_graph_exception' === $kind ) {
			return 'graph_fact';
		}
		if ( 'intelligence_wiki_private_identifier_review' === $kind ) {
			return 'audit_finding';
		}
		if ( 'create-or-merge-review' === (string) ( $preview_data['diffType'] ?? '' ) ) {
			return 'generated_page';
		}

		return (string) ( $apply_input['review_type'] ?? 'wiki_change' );
	}

	private static function title( array $row, array $apply_input, array $preview_data ): string {
		return (string) ( $preview_data['generatedPage']['title'] ?? $apply_input['input']['title'] ?? $apply_input['previous_title'] ?? $row['summary'] ?? __( 'Wiki review item', 'intelligence' ) );
	}

	private static function proposed_action( string $kind, array $apply_input, array $preview_data ): array {
		$action = (string) ( $apply_input['action'] ?? $preview_data['diffType'] ?? '' );
		if ( 'wiki_graph_exception' === $kind ) {
			$action = 'accept_graph_fact';
		}

		return array_filter(
			array(
				'action'  => '' !== $action ? $action : 'review',
				'label'   => (string) ( $preview_data['summary'] ?? '' ),
				'reasons' => (array) ( $apply_input['reasons'] ?? $preview_data['reasons'] ?? array() ),
			),
			static fn( $value ): bool => array() !== $value && '' !== $value
		);
	}

	private static function source_evidence( array $apply_input, array $preview_data ): array {
		$input      = isset( $apply_input['input'] ) && is_array( $apply_input['input'] ) ? $apply_input['input'] : array();
		$identity   = isset( $apply_input['identity'] ) && is_array( $apply_input['identity'] ) ? $apply_input['identity'] : (array) ( $preview_data['generatedPage']['identity'] ?? array() );
		$provenance = isset( $input['provenance'] ) && is_array( $input['provenance'] ) ? $input['provenance'] : array();

		return array_filter(
			array(
				'canonical_source_id' => (string) ( $identity['canonical_source_id'] ?? '' ),
				'source_hash'         => (string) ( $identity['source_hash'] ?? '' ),
				'provenance'          => $provenance,
				'graph_candidate'     => (array) ( $preview_data['candidate'] ?? array() ),
				'findings'            => (array) ( $preview_data['findings'] ?? array() ),
			),
			static fn( $value ): bool => array() !== $value && '' !== $value
		);
	}

	private static function confidence( array $apply_input, array $preview_data ) {
		$relation = (array) ( $preview_data['candidate']['relations'][0] ?? $apply_input['payload']['relations'][0] ?? array() );
		if ( isset( $relation['confidence'] ) ) {
			return (float) $relation['confidence'];
		}

		return $apply_input['confidence'] ?? null;
	}

	private static function risk( string $kind, array $apply_input, array $preview_data ): array {
		$level = 'medium';
		if ( 'wiki_graph_exception' === $kind || 'intelligence_wiki_private_identifier_review' === $kind ) {
			$level = 'high';
		} elseif ( 'trash' === (string) ( $apply_input['action'] ?? '' ) ) {
			$level = 'high';
		} elseif ( 'create-or-merge-review' === (string) ( $preview_data['diffType'] ?? '' ) ) {
			$level = 'medium';
		}

		return array(
			'level'   => $level,
			'reasons' => (array) ( $apply_input['reasons'] ?? $preview_data['reasons'] ?? array() ),
		);
	}

	private static function affected( array $apply_input, array $preview_data, array $context ): array {
		$pages    = array_values( array_filter( array_map( 'intval', array_merge(
			array( $apply_input['post_id'] ?? 0, $apply_input['parent_id'] ?? 0, $context['post_id'] ?? 0, $context['page_id'] ?? 0 ),
			(array) ( $apply_input['member_post_ids'] ?? array() )
		) ) ) );
		$entities = array();
		$relation = (array) ( $preview_data['candidate']['relations'][0] ?? $apply_input['payload']['relations'][0] ?? array() );
		foreach ( array( 'subject', 'object' ) as $key ) {
			if ( '' !== (string) ( $relation[ $key ] ?? '' ) ) {
				$entities[] = (string) $relation[ $key ];
			}
		}

		return array_filter(
			array(
				'pages'    => array_values( array_unique( $pages ) ),
				'entities' => array_values( array_unique( $entities ) ),
			),
			static fn( array $value ): bool => ! empty( $value )
		);
	}

	/**
	 * Whether the current principal may read every article a pending action
	 * touches or compares against, as far as reader lists go.
	 *
	 * @param mixed $row Raw PendingAction row.
	 */
	private static function is_reviewable( $row ): bool {
		$row = (array) $row;
		$ids = array();
		foreach ( array( 'apply_input', 'preview_data', 'context' ) as $key ) {
			$data = (array) ( $row[ $key ] ?? array() );
			array_walk_recursive(
				$data,
				static function ( $value, $name ) use ( &$ids ): void {
					if ( is_numeric( $value ) && in_array( $name, array( 'post_id', 'parent_id', 'page_id' ), true ) ) {
						$ids[] = (int) $value;
					}
				}
			);
		}
		$ids = array_merge( $ids, array_map( 'intval', (array) ( $row['apply_input']['member_post_ids'] ?? array() ) ) );

		foreach ( array_unique( $ids ) as $post_id ) {
			if ( Intelligence_Wiki_Public_Read_Policy::withholds_article( $post_id ) ) {
				return false;
			}
		}

		return true;
	}

	private static function rollback_notes( string $kind, array $apply_input ): string {
		if ( 'wiki_maintain_mutation' === $kind ) {
			return 'Structural maintenance actions are staged through Data Machine PendingActions and carry wiki_maintain effect metadata for cleanup or undo.';
		}
		if ( 'wiki_graph_exception' === $kind ) {
			return 'Accepted graph facts are written through the wiki graph store; reject or keep pending when provenance is insufficient.';
		}
		if ( isset( $apply_input['input'] ) ) {
			return 'Generated page writes replay the original wiki upsert input through Data Machine PendingActions.';
		}

		return '';
	}

	private static function safe_preview( array $preview_data ): array {
		return array_filter(
			array(
				'type'       => (string) ( $preview_data['type'] ?? $preview_data['diffType'] ?? '' ),
				'summary'    => (string) ( $preview_data['summary'] ?? '' ),
				'items'      => (array) ( $preview_data['items'] ?? array() ),
				'candidates' => (array) ( $preview_data['candidates'] ?? array() ),
				'findings'   => (array) ( $preview_data['findings'] ?? array() ),
			),
			static fn( $value ): bool => array() !== $value && '' !== $value
		);
	}
}
