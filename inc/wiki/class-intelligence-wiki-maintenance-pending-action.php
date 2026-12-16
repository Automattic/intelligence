<?php
/**
 * Wiki maintenance PendingAction helpers.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stages and applies previewable wiki maintenance mutations.
 */
class Intelligence_Wiki_Maintenance_Pending_Action {

	/**
	 * PendingAction kind used by wiki_maintain structural mutations.
	 *
	 * @var string
	 */
	public const KIND = 'wiki_maintain_mutation';

	/**
	 * Effect type: a wiki article was reparented.
	 *
	 * @var string
	 */
	private const EFFECT_PARENT_CHANGED = 'wiki_post_parent_changed';

	/**
	 * Effect type: a wiki article was trashed.
	 *
	 * @var string
	 */
	private const EFFECT_POST_TRASHED = 'wiki_post_trashed';

	/**
	 * Effect type: a wiki section was created.
	 *
	 * @var string
	 */
	private const EFFECT_POST_CREATED = 'wiki_post_created';

	/**
	 * Stage previewable mutations from an opt-in dry-run scan.
	 *
	 * @param array $issues Actionable scan issues.
	 * @param array $scope  Scope metadata.
	 * @return array<int,array>
	 */
	public static function stage_dry_run_pending_actions( array $issues, array $scope ): array {
		$staged        = array();
		$scope_root_id = (int) ( $scope['root_post_id'] ?? 0 );
		$scope_ids     = array_map( 'intval', (array) ( $scope['post_ids'] ?? array() ) );
		$eligible_ids  = $scope_root_id > 0 ? array_values( array_diff( $scope_ids, array( $scope_root_id ) ) ) : $scope_ids;

		foreach ( $issues as $issue ) {
			$kind = (string) ( $issue['kind'] ?? '' );

			if ( 'taxonomy_group' === $kind ) {
				$parent_id  = (int) ( $issue['parent_id'] ?? 0 );
				$member_ids = array_values( array_intersect( array_map( 'intval', (array) ( $issue['member_post_ids'] ?? array() ) ), $eligible_ids ) );
				if ( $parent_id <= 0 || count( $member_ids ) < 4 || ! in_array( $parent_id, $scope_ids, true ) ) {
					continue;
				}

				$staged[] = self::stage_mutation(
					array(
						'action'             => 'create_section_and_reparent',
						'parent_id'          => $parent_id,
						'new_section_title'  => (string) ( $issue['proposed_title'] ?? '' ),
						'new_section_slug'   => (string) ( $issue['proposed_slug'] ?? '' ),
						'member_post_ids'    => $member_ids,
						'scope_root_post_id' => $scope_root_id,
						'scope_post_ids'     => $eligible_ids,
						'issue_kind'         => 'taxonomy_group',
						'reason'             => (string) ( $issue['reason'] ?? 'Dry-run staged review for creating a wiki section and moving related pages into it.' ),
					)
				);
				continue;
			}

			if ( 'insufficient_source' === $kind ) {
				$article = (array) ( $issue['article'] ?? array() );
				$post_id = (int) ( $article['post_id'] ?? 0 );
				if ( $post_id <= 0 || ! Intelligence_Wiki_Maintenance_Analyzer::can_trash_post( $post_id, $scope_root_id, $eligible_ids ) ) {
					continue;
				}

				$staged[] = self::stage_mutation(
					array(
						'action'             => 'trash',
						'post_id'            => $post_id,
						'scope_root_post_id' => $scope_root_id,
						'scope_post_ids'     => $eligible_ids,
						'issue_kind'         => 'insufficient_source',
						'reason'             => (string) ( $issue['reason'] ?? 'Generated article admits source context is insufficient.' ),
					)
				);
				continue;
			}

			if ( 'stub_leaf' === $kind ) {
				$stub    = (array) ( $issue['stub'] ?? array() );
				$post_id = (int) ( $stub['post_id'] ?? 0 );
				if ( $post_id <= 0 || Intelligence_Wiki_Maintenance_Analyzer::is_structural_stub( $stub, $scope_root_id ) ) {
					continue;
				}

				$staged[] = self::stage_mutation(
					array(
						'action'             => 'trash',
						'post_id'            => $post_id,
						'scope_root_post_id' => $scope_root_id,
						'scope_post_ids'     => $eligible_ids,
						'issue_kind'         => 'stub_leaf',
						'reason'             => 'Dry-run staged review for likely abandoned stub leaf.',
					)
				);
				continue;
			}

			if ( 'duplicate_title_exact' !== $kind ) {
				continue;
			}

			$pair = (array) ( $issue['pair'] ?? array() );
			$a    = (array) ( $pair['a'] ?? array() );
			$b    = (array) ( $pair['b'] ?? array() );
			$keep = self::choose_dry_run_duplicate_winner( $a, $b );
			$lose = (int) ( $a['post_id'] ?? 0 ) === $keep ? (int) ( $b['post_id'] ?? 0 ) : (int) ( $a['post_id'] ?? 0 );

			if ( ! Intelligence_Wiki_Maintenance_Analyzer::can_trash_post( $lose, $scope_root_id, $eligible_ids ) ) {
				continue;
			}

			$staged[] = self::stage_mutation(
				array(
					'action'             => 'trash',
					'post_id'            => $lose,
					'scope_root_post_id' => $scope_root_id,
					'scope_post_ids'     => $eligible_ids,
					'issue_kind'         => 'duplicate_title_exact',
					'keep_post_id'       => $keep,
					'reason'             => 'Dry-run staged review for exact duplicate-title leaf.',
				)
			);
		}

		return $staged;
	}

	/**
	 * Stage a single maintenance mutation through Data Machine PendingActions.
	 *
	 * @param array $mutation Mutation payload.
	 * @return array
	 */
	public static function stage_mutation( array $mutation ): array {
		if ( ! class_exists( '\DataMachine\Engine\AI\Actions\PendingActionHelper' )
			|| ! class_exists( '\DataMachine\Abilities\Content\CanonicalDiffPreview' )
			|| ! class_exists( '\DataMachine\Engine\AI\Actions\PendingActionStore' ) ) {
			return array(
				'success' => false,
				'message' => Intelligence_Runtime_Capabilities::data_machine_required_message( 'Wiki maintenance review staging' ),
			);
		}

		$post_id = (int) ( $mutation['post_id'] ?? 0 );
		$action  = (string) ( $mutation['action'] ?? '' );
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		if ( 'create_section_and_reparent' === $action ) {
			$parent = get_post( (int) ( $mutation['parent_id'] ?? 0 ) );
			if ( ! $parent instanceof \WP_Post || 'wiki' !== $parent->post_type ) {
				return array(
					'success' => false,
					'message' => 'Cannot stage wiki maintenance section creation for invalid parent.',
				);
			}
			$mutation['previous_title']  = (string) ( $mutation['new_section_title'] ?? '' );
			$mutation['previous_status'] = 'new';
			$mutation['previous_path']   = rtrim( Intelligence_Wiki_Helpers::build_path( $parent ), '/' ) . '/' . (string) ( $mutation['new_section_slug'] ?? sanitize_title( (string) ( $mutation['new_section_title'] ?? '' ) ) );
		} elseif ( ! $post instanceof \WP_Post || 'wiki' !== $post->post_type ) {
			return array(
				'success' => false,
				'message' => "Cannot stage wiki maintenance mutation for invalid post #{$post_id}.",
			);
		} else {
			$mutation['post_id']            = $post_id;
			$mutation['previous_parent_id'] = (int) $post->post_parent;
			$mutation['previous_status']    = (string) $post->post_status;
			$mutation['previous_title']     = (string) $post->post_title;
			$mutation['previous_path']      = Intelligence_Wiki_Helpers::build_path( $post );
		}

		$summary   = self::mutation_summary( $mutation );
		$preview   = self::mutation_preview_parts( $mutation );
		$action_id = \DataMachine\Engine\AI\Actions\PendingActionStore::generate_id();

		$preview_data = \DataMachine\Abilities\Content\CanonicalDiffPreview::build(
			array(
				'action_id'           => $action_id,
				'diff_type'           => 'reparent' === $action ? 'move' : 'delete',
				'original_content'    => $preview['before'],
				'replacement_content' => $preview['after'],
				'summary'             => $summary,
				'items'               => $preview['items'],
			)
		);

		$envelope = \DataMachine\Engine\AI\Actions\PendingActionHelper::stage(
			array(
				'action_id'    => $action_id,
				'kind'         => self::KIND,
				'summary'      => $summary,
				'apply_input'  => $mutation,
				'preview_data' => $preview_data,
				'context'      => array(
					'post_id'         => $post_id,
					'parent_id'       => (int) ( $mutation['parent_id'] ?? 0 ),
					'mutation_action' => $action,
					'scope_root_id'   => (int) ( $mutation['scope_root_post_id'] ?? 0 ),
				),
			)
		);

		if ( empty( $envelope['staged'] ) ) {
			return array(
				'success' => false,
				'message' => (string) ( $envelope['error'] ?? 'Failed to stage wiki maintenance pending action.' ),
			);
		}

		return array_merge( $envelope, array( 'success' => true ) );
	}

	/**
	 * Apply one approved wiki_maintain PendingAction.
	 *
	 * @param array $apply_input Stored PendingAction apply input.
	 * @return array
	 */
	public static function apply_pending_action( array $apply_input ): array {
		return self::apply_mutation( $apply_input );
	}

	/**
	 * Permission gate for resolving a staged maintenance mutation.
	 *
	 * @param array  $payload  Stored PendingAction payload.
	 * @param string $decision accepted|rejected.
	 * @param int    $user_id  Resolving user ID.
	 * @return bool|\WP_Error
	 */
	public static function can_resolve_pending_action( array $payload, string $decision, int $user_id ) {
		unset( $decision );

		$context = isset( $payload['context'] ) && is_array( $payload['context'] ) ? $payload['context'] : array();
		$post_id = (int) ( $context['post_id'] ?? 0 );
		$action  = (string) ( $context['mutation_action'] ?? '' );
		if ( 'create_section_and_reparent' === $action ) {
			$post_id = (int) ( $context['parent_id'] ?? $post_id );
		}

		if ( $post_id <= 0 ) {
			return new \WP_Error(
				'intelligence_invalid_pending_action',
				__( 'Stored wiki maintenance pending action is missing its target article id.', 'intelligence' )
			);
		}

		$required_cap = 'trash' === $action ? 'delete_post' : 'edit_post';
		if ( $user_id > 0 ) {
			if ( user_can( $user_id, $required_cap, $post_id ) ) {
				return true;
			}
		} elseif ( current_user_can( $required_cap, $post_id ) ) {
			return true;
		}

		return new \WP_Error(
			'intelligence_forbidden',
			__( 'You do not have permission to resolve this wiki maintenance action.', 'intelligence' )
		);
	}

	/**
	 * Apply a previously-approved structural maintenance mutation.
	 *
	 * @param array $mutation Mutation payload.
	 * @return array
	 */
	private static function apply_mutation( array $mutation ): array {
		$action        = (string) ( $mutation['action'] ?? '' );
		$post_id       = (int) ( $mutation['post_id'] ?? 0 );
		$scope_root_id = (int) ( $mutation['scope_root_post_id'] ?? 0 );
		$scope_ids     = array_map( 'intval', (array) ( $mutation['scope_post_ids'] ?? array() ) );

		if ( 'trash' === $action ) {
			$post = $post_id > 0 ? get_post( $post_id ) : null;
			if ( ! $post instanceof \WP_Post || 'wiki' !== $post->post_type ) {
				return array(
					'success' => false,
					'message' => "wiki_maintain: post #{$post_id} is not a wiki article.",
				);
			}

			if ( 'stub_leaf' === (string) ( $mutation['issue_kind'] ?? '' ) && Intelligence_Wiki_Maintenance_Analyzer::is_structural_stub(
				array(
					'post_id'   => $post_id,
					'parent_id' => (int) $post->post_parent,
				),
				$scope_root_id
			) ) {
				return array(
					'success' => false,
					'message' => "wiki_maintain: structural stub guard blocked trashing #{$post_id}.",
				);
			}

			if ( ! Intelligence_Wiki_Maintenance_Analyzer::can_trash_post( $post_id, $scope_root_id, $scope_ids ) ) {
				return array(
					'success' => false,
					'message' => "wiki_maintain: safety guard blocked trashing #{$post_id}.",
				);
			}

			$trashed = wp_trash_post( $post_id );
			if ( ! $trashed ) {
				return array(
					'success' => false,
					'message' => "wiki_maintain: wp_trash_post failed for #{$post_id}.",
				);
			}

			$effects = array(
				array(
					'type'   => self::EFFECT_POST_TRASHED,
					'target' => array( 'post_id' => $post_id ),
				),
			);

			return array(
				'success'      => true,
				'action'       => 'trash',
				'post_id'      => $post_id,
				'effects'      => $effects,
				'completed_at' => current_time( 'mysql' ),
			);
		}

		if ( 'reparent' === $action ) {
			$post = $post_id > 0 ? get_post( $post_id ) : null;
			if ( ! $post instanceof \WP_Post || 'wiki' !== $post->post_type ) {
				return array(
					'success' => false,
					'message' => "wiki_maintain: post #{$post_id} is not a wiki article.",
				);
			}

			$new_parent_id = (int) ( $mutation['new_parent_id'] ?? 0 );
			if ( $new_parent_id <= 0 || ! in_array( $post_id, $scope_ids, true ) || ! in_array( $new_parent_id, $scope_ids, true ) ) {
				return array(
					'success' => false,
					'message' => 'wiki_maintain: reparent mutation is outside the approved scope.',
				);
			}

			// Re-check the live hierarchy: pages may have moved since staging.
			if ( ! self::within_scope_root( array( $post_id, $new_parent_id ), $scope_root_id ) ) {
				return array(
					'success' => false,
					'message' => 'wiki_maintain: reparent mutation is outside the scope root.',
				);
			}

			if ( $post_id === $new_parent_id || in_array( $new_parent_id, Intelligence_Wiki_Helpers::expand_parent_subtree( $post_id ), true ) ) {
				return array(
					'success' => false,
					'message' => 'wiki_maintain: reparent would create a hierarchy cycle.',
				);
			}

			$previous_parent_id = (int) $post->post_parent;
			$result             = wp_update_post(
				array(
					'ID'          => $post_id,
					'post_parent' => $new_parent_id,
				),
				true
			);

			if ( is_wp_error( $result ) ) {
				return array(
					'success' => false,
					'message' => $result->get_error_message(),
				);
			}

			$effects = $previous_parent_id === $new_parent_id ? array() : array(
				array(
					'type'               => self::EFFECT_PARENT_CHANGED,
					'target'             => array( 'post_id' => $post_id ),
					'previous_parent_id' => $previous_parent_id,
				),
			);

			return array(
				'success'       => true,
				'action'        => 'reparent',
				'post_id'       => $post_id,
				'old_parent_id' => $previous_parent_id,
				'new_parent_id' => $new_parent_id,
				'effects'       => $effects,
				'completed_at'  => current_time( 'mysql' ),
			);
		}

		if ( 'create_section_and_reparent' === $action ) {
			$parent_id = (int) ( $mutation['parent_id'] ?? 0 );
			if ( $parent_id <= 0 || ! in_array( $parent_id, $scope_ids, true ) || ! self::within_scope_root( array( $parent_id ), $scope_root_id ) ) {
				return array(
					'success' => false,
					'message' => 'wiki_maintain: section parent is outside the approved scope.',
				);
			}

			$title      = trim( (string) ( $mutation['new_section_title'] ?? '' ) );
			$slug       = sanitize_title( (string) ( $mutation['new_section_slug'] ?? $title ) );
			$member_ids = array_values( array_intersect( array_map( 'intval', (array) ( $mutation['member_post_ids'] ?? array() ) ), $scope_ids ) );
			if ( '' === $title || '' === $slug || count( $member_ids ) < 4 ) {
				return array(
					'success' => false,
					'message' => 'wiki_maintain: section creation requires title, slug, and at least four scoped member pages.',
				);
			}

			$created_id = wp_insert_post(
				array(
					'post_type'    => 'wiki',
					'post_status'  => 'publish',
					'post_title'   => $title,
					'post_name'    => $slug,
					'post_parent'  => $parent_id,
					'post_content' => "# {$title}\n\nThis section groups related wiki pages for easier browsing.",
				),
				true
			);

			if ( is_wp_error( $created_id ) ) {
				return array(
					'success' => false,
					'message' => $created_id->get_error_message(),
				);
			}

			$created_id = (int) $created_id;
			$effects    = array(
				array(
					'type'   => self::EFFECT_POST_CREATED,
					'target' => array( 'post_id' => $created_id ),
				),
			);

			$moved = array();
			foreach ( $member_ids as $member_id ) {
				$member = get_post( $member_id );
				if ( ! $member instanceof \WP_Post || 'wiki' !== $member->post_type || (int) $member->post_parent !== $parent_id ) {
					continue;
				}

				$result = wp_update_post(
					array(
						'ID'          => $member_id,
						'post_parent' => $created_id,
					),
					true
				);

				if ( is_wp_error( $result ) ) {
					continue;
				}

				$moved[]   = $member_id;
				$effects[] = array(
					'type'               => self::EFFECT_PARENT_CHANGED,
					'target'             => array( 'post_id' => $member_id ),
					'previous_parent_id' => $parent_id,
				);
			}

			return array(
				'success'              => true,
				'action'               => 'create_section_and_reparent',
				'created_section_id'   => $created_id,
				'created_section_slug' => $slug,
				'moved_post_ids'       => $moved,
				'effects'              => $effects,
				'completed_at'         => current_time( 'mysql' ),
			);
		}

		return array(
			'success' => false,
			'message' => "wiki_maintain: unsupported pending mutation action '{$action}'.",
		);
	}

	/**
	 * Whether every post currently sits inside the scope root subtree.
	 *
	 * Unscoped mutations (root ID 0) are not confined.
	 *
	 * @param int[] $post_ids      Post IDs to check.
	 * @param int   $scope_root_id Scope root post ID.
	 * @return bool
	 */
	private static function within_scope_root( array $post_ids, int $scope_root_id ): bool {
		if ( $scope_root_id <= 0 ) {
			return true;
		}

		$subtree = array_map( 'intval', Intelligence_Wiki_Helpers::expand_parent_subtree( $scope_root_id ) );

		return array() === array_diff( array_map( 'intval', $post_ids ), $subtree );
	}

	/**
	 * Deterministically pick a duplicate winner for dry-run preview staging.
	 *
	 * @param array $a First duplicate row.
	 * @param array $b Second duplicate row.
	 * @return int
	 */
	private static function choose_dry_run_duplicate_winner( array $a, array $b ): int {
		$id_a  = (int) ( $a['post_id'] ?? 0 );
		$id_b  = (int) ( $b['post_id'] ?? 0 );
		$len_a = strlen( self::article_snippet( $id_a ) );
		$len_b = strlen( self::article_snippet( $id_b ) );

		if ( $len_a === $len_b ) {
			return min( $id_a, $id_b );
		}

		return $len_a > $len_b ? $id_a : $id_b;
	}

	/**
	 * Build a concise PendingAction summary.
	 *
	 * @param array $mutation Mutation payload.
	 * @return string
	 */
	private static function mutation_summary( array $mutation ): string {
		$title  = (string) ( $mutation['previous_title'] ?? '' );
		$reason = trim( (string) ( $mutation['reason'] ?? '' ) );

		if ( 'create_section_and_reparent' === ( $mutation['action'] ?? '' ) ) {
			$summary = sprintf(
				"Create wiki section '%s' and move %d related articles into it",
				(string) ( $mutation['new_section_title'] ?? '' ),
				count( (array) ( $mutation['member_post_ids'] ?? array() ) )
			);
		} elseif ( 'reparent' === ( $mutation['action'] ?? '' ) ) {
			$new_parent = get_post( (int) ( $mutation['new_parent_id'] ?? 0 ) );
			$target     = $new_parent instanceof \WP_Post ? (string) $new_parent->post_title : '#' . (int) ( $mutation['new_parent_id'] ?? 0 );
			$summary    = "Move wiki article '{$title}' under '{$target}'";
		} else {
			$summary = "Trash wiki article '{$title}'";
		}

		return '' === $reason ? $summary : $summary . ' — ' . $reason;
	}

	/**
	 * Build before/after preview strings and structured diff items.
	 *
	 * @param array $mutation Mutation payload.
	 * @return array{before:string, after:string, items:array<int,array>}
	 */
	private static function mutation_preview_parts( array $mutation ): array {
		$post_id      = (int) ( $mutation['post_id'] ?? 0 );
		$before_path  = (string) ( $mutation['previous_path'] ?? '' );
		$before_title = (string) ( $mutation['previous_title'] ?? '' );
		$before       = "ID: {$post_id}\nTitle: {$before_title}\nPath: {$before_path}\nStatus: " . (string) ( $mutation['previous_status'] ?? '' );

		if ( 'create_section_and_reparent' === ( $mutation['action'] ?? '' ) ) {
			$parent      = get_post( (int) ( $mutation['parent_id'] ?? 0 ) );
			$parent_path = $parent instanceof \WP_Post ? Intelligence_Wiki_Helpers::build_path( $parent ) : '';
			$after       = 'Create section: ' . (string) ( $mutation['new_section_title'] ?? '' ) . "\nPath: " . rtrim( $parent_path, '/' ) . '/' . (string) ( $mutation['new_section_slug'] ?? '' ) . "\nMove articles: " . implode( ', ', array_map( 'intval', (array) ( $mutation['member_post_ids'] ?? array() ) ) );
			$items       = array(
				array(
					'type'   => 'section',
					'before' => null,
					'after'  => (string) ( $mutation['new_section_title'] ?? '' ),
				),
				array(
					'type'   => 'reparent_count',
					'before' => 0,
					'after'  => count( (array) ( $mutation['member_post_ids'] ?? array() ) ),
				),
			);
		} elseif ( 'reparent' === ( $mutation['action'] ?? '' ) ) {
			$new_parent = get_post( (int) ( $mutation['new_parent_id'] ?? 0 ) );
			$child_post = get_post( $post_id );
			$after_path = $new_parent instanceof \WP_Post && $child_post instanceof \WP_Post ? rtrim( Intelligence_Wiki_Helpers::build_path( $new_parent ), '/' ) . '/' . (string) $child_post->post_name : $before_path;
			$after      = "ID: {$post_id}\nTitle: {$before_title}\nPath: {$after_path}\nStatus: " . (string) ( $mutation['previous_status'] ?? '' );
			$items      = array(
				array(
					'type'   => 'parent',
					'before' => (int) ( $mutation['previous_parent_id'] ?? 0 ),
					'after'  => (int) ( $mutation['new_parent_id'] ?? 0 ),
				),
			);
		} else {
			$after = "ID: {$post_id}\nTitle: {$before_title}\nPath: {$before_path}\nStatus: trash";
			$items = array(
				array(
					'type'   => 'status',
					'before' => (string) ( $mutation['previous_status'] ?? '' ),
					'after'  => 'trash',
				),
			);
		}

		return array(
			'before' => $before,
			'after'  => $after,
			'items'  => $items,
		);
	}

	/**
	 * @param int $post_id Post ID.
	 * @return string
	 */
	private static function article_snippet( int $post_id ): string {
		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return '';
		}

		return mb_substr( trim( wp_strip_all_tags( strip_shortcodes( (string) $post->post_content ) ) ), 0, 1400 );
	}
}
