<?php
/**
 * Wiki Action Handlers — apply staged wiki edits when they are accepted.
 *
 * Six destructive wiki verbs (update, append, patch, replace-section, delete,
 * move) can be staged for approval with `preview: true`; see
 * `Intelligence_Wiki_Ability_Base::stage_preview()`. Accepting one runs the
 * verb's own `execute()` without the `preview` flag, so the code that built
 * the preview also applies it.
 *
 * Agents API runs the `wp_agent_pending_action_handlers` filter. Without
 * Agents API these handlers are never asked for.
 *
 * @package Intelligence\Abilities\Wiki
 * @since   0.12.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Wiki_Action_Handlers {

	/**
	 * Map of kind → ability class. Each kind's apply path replays the
	 * ability's execute() with `preview` stripped.
	 *
	 * The map lives here (rather than being inferred by naming convention)
	 * so that adding/removing a previewable verb is a single-file change
	 * and mis-registrations fail loudly at bootstrap, not at dispatch time.
	 *
	 * @var array<string, string>
	 */
	private const KIND_CLASS_MAP = array(
		'wiki_update'          => Intelligence_Wiki_Update_Ability::class,
		'wiki_append'          => Intelligence_Wiki_Append_Ability::class,
		'wiki_patch'           => Intelligence_Wiki_Patch_Ability::class,
		'wiki_replace_section' => Intelligence_Wiki_Replace_Section_Ability::class,
		'wiki_delete'          => Intelligence_Wiki_Delete_Ability::class,
		'wiki_move'            => Intelligence_Wiki_Move_Ability::class,
	);

	/**
	 * Wire the handlers. Called once at bootstrap from
	 * register.php after all ability classes are loaded.
	 *
	 * @since 1.0.0
	 */
	public static function register(): void {
		add_filter( 'wp_agent_pending_action_handlers', array( self::class, 'register_handlers' ) );
	}

	/**
	 * Filter callback: add wiki kinds to the pending action handlers.
	 *
	 * Does not overwrite existing keys — if some other plugin has
	 * registered a kind with the same name (unlikely; namespaced to `wiki_`),
	 * we skip it and let the earlier registration win.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $handlers Current kind → handler map.
	 * @return array
	 */
	public static function register_handlers( $handlers ): array {
		if ( ! is_array( $handlers ) ) {
			$handlers = array();
		}

		foreach ( self::KIND_CLASS_MAP as $kind => $class ) {
			if ( isset( $handlers[ $kind ] ) ) {
				continue;
			}

			$handlers[ $kind ] = Intelligence_Pending_Actions::handler(
				static function ( array $apply_input ) use ( $class ): array {
					// Strip the preview flag so we hit the direct-execute path.
					unset( $apply_input['preview'] );
					return $class::execute( $apply_input );
				},
				array( self::class, 'may_decide_wiki_edit' )
			);
		}

		return $handlers;
	}

	/**
	 * Whether the current user may decide a staged wiki edit.
	 *
	 * Checked again here because the person deciding can differ from the one
	 * who staged it. Deleting needs `delete_post` on the article and every
	 * other kind needs `edit_post`. Accepting also needs permission for the
	 * parent and status the replayed input sets.
	 *
	 * @since 1.0.0
	 *
	 * @param \AgentsAPI\AI\Approvals\WP_Agent_Pending_Action $action    Staged edit.
	 * @param bool                                            $accepting Whether the decision is to accept.
	 */
	public static function may_decide_wiki_edit( \AgentsAPI\AI\Approvals\WP_Agent_Pending_Action $action, bool $accepting ): bool {
		$kind    = $action->get_kind();
		$post_id = (int) ( Intelligence_Pending_Actions::context( $action )['post_id'] ?? 0 );
		if ( $post_id <= 0 || ! current_user_can( 'wiki_delete' === $kind ? 'delete_post' : 'edit_post', $post_id ) ) {
			return false;
		}

		$class   = self::KIND_CLASS_MAP[ $kind ] ?? '';
		$targets = '' !== $class ? ( $class::write_targets() ?? array() ) : array();
		if ( ! $accepting || empty( $targets ) ) {
			return true;
		}

		return true === Intelligence_Wiki_Ability_Base::authorize_write_input( (array) $action->get_apply_input(), $targets );
	}
}
