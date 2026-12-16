<?php
/**
 * Wiki Action Handlers — register destructive wiki verbs on DM's unified
 * PendingActionStore lane.
 *
 * The six destructive wiki verbs (update, append, patch, replace-section,
 * delete, move) opt into the unified preview/approve workflow by passing
 * `preview: true`. Each verb stages the invocation via
 * `Intelligence_Wiki_Ability_Base::stage_preview()` and returns the DM
 * envelope. This file registers the corresponding `apply` + `can_resolve`
 * callbacks on `datamachine_pending_action_handlers` so that
 * `ResolvePendingActionAbility` can replay the invocation on accept.
 *
 * Each `apply` callback strips the `preview` flag and re-invokes the verb's
 * `execute()` — same code path that built the preview applies it, no
 * duplicate write logic. The shared `can_resolve` callback gates on the
 * resolving user's edit_post / delete_post capability against the staged
 * wiki article id (captured in `context.post_id` at stage time).
 *
 * Soft dependency: only fires if DM core is present (the filter itself is
 * DM-owned; without DM the filter is never applied). Registering the
 * callbacks unconditionally is safe — they're no-ops when DM isn't loaded.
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
	 * Wire the handlers onto DM's filter. Called once at bootstrap from
	 * register.php after all ability classes are loaded.
	 *
	 * @since 1.0.0
	 */
	public static function register(): void {
		add_filter( 'datamachine_pending_action_handlers', array( self::class, 'register_handlers' ) );
	}

	/**
	 * Filter callback: append wiki kinds to DM's handler map.
	 *
	 * Does not overwrite existing keys — if some other plugin has
	 * registered a kind with the same name (unlikely; namespaced to `wiki_`),
	 * we skip it and let the earlier registration win. Matches the
	 * defensive posture of DM's own ContentActionHandlers.
	 *
	 * @since 1.0.0
	 *
	 * @param mixed $handlers Current kind → handler config map.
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

			$handlers[ $kind ] = array(
				'apply'       => static function ( array $apply_input ) use ( $class ): array {
					// Strip the preview flag so we hit the direct-execute path.
					unset( $apply_input['preview'] );
					return $class::execute( $apply_input );
				},
				'can_resolve' => array( self::class, 'can_resolve_wiki_edit' ),
			);
		}

		return $handlers;
	}

	/**
	 * Permission gate for resolving a wiki pending action.
	 *
	 * Wiki articles use the `wiki` CPT which maps to `page` capabilities
	 * (edit_pages / delete_pages). The ability's own permission_callback
	 * already gated the stage step; this re-checks at resolve time because
	 * the resolving user can differ from the staging user (e.g. agent
	 * stages, human accepts from the editor).
	 *
	 * Delete uses the stricter delete_post check; every other kind uses
	 * edit_post. Both evaluate against the staged article id captured in
	 * `context.post_id`.
	 *
	 * @since 1.0.0
	 *
	 * @param array  $payload  Stored PendingAction payload.
	 * @param string $decision accepted|rejected. Accepting also re-checks the
	 *                         parent and status the replayed input sets.
	 * @param int    $user_id  Resolving user id (0 if unauthenticated).
	 * @return bool|\WP_Error True on allow, WP_Error with explanation on deny.
	 */
	public static function can_resolve_wiki_edit( array $payload, string $decision, int $user_id ) {
		$context = isset( $payload['context'] ) && is_array( $payload['context'] ) ? $payload['context'] : array();
		$post_id = isset( $context['post_id'] ) ? (int) $context['post_id'] : 0;
		$kind    = isset( $payload['kind'] ) ? (string) $payload['kind'] : '';

		if ( $post_id <= 0 ) {
			return new \WP_Error(
				'intelligence_invalid_pending_action',
				__( 'Stored wiki pending action is missing its target article id.', 'intelligence' )
			);
		}

		$required_cap = 'wiki_delete' === $kind ? 'delete_post' : 'edit_post';

		$allowed = $user_id > 0 ? user_can( $user_id, $required_cap, $post_id ) : current_user_can( $required_cap, $post_id );
		if ( $allowed ) {
			// The replayed input may also name a new parent or status; the
			// resolving user must be allowed those too.
			$class       = self::KIND_CLASS_MAP[ $kind ] ?? '';
			$apply_input = isset( $payload['apply_input'] ) && is_array( $payload['apply_input'] ) ? $payload['apply_input'] : array();
			$targets     = '' !== $class ? ( $class::write_targets() ?? array() ) : array();
			if ( ! empty( $targets ) && 'accepted' === $decision ) {
				return Intelligence_Wiki_Ability_Base::authorize_write_input( $apply_input, $targets, $user_id );
			}
			return true;
		}

		return new \WP_Error(
			'intelligence_forbidden',
			__( 'You do not have permission to resolve this wiki action.', 'intelligence' )
		);
	}
}
