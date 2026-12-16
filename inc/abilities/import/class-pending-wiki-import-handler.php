<?php
/**
 * Wiki Import Pending Action Handler
 *
 * Registers kind `wiki_import` on DM's `datamachine_pending_action_handlers`
 * filter so `ResolvePendingActionAbility` can apply a staged import on
 * accept.
 *
 * Flow:
 *   1. `intelligence/wiki-import` with `preview: true` walks the vault,
 *      stages the Entity[] via `stage_preview()`, and stashes the
 *      original `apply_input` in the PendingAction record.
 *   2. On accept, `ResolvePendingActionAbility` calls our `apply`
 *      callback with the stashed input. We re-invoke the same ability
 *      with `preview: false` — the dispatcher re-extracts (fresh vault
 *      walk, captures any intervening edits) and applies the plan.
 *
 * Re-extracting instead of serializing the entity list is deliberate:
 *
 *   - Keeps the staged payload small (sub-kilobyte) regardless of vault
 *     size — big vaults don't blow up the pending_actions table.
 *   - A vault that mutates between stage and accept gets the latest
 *     content, not a stale snapshot. The source_hash still short-circuits
 *     no-change entities, so the cost of re-walking is just I/O.
 *
 * @package Intelligence\Abilities\Import
 * @since   0.11.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Pending_Wiki_Import_Handler {

	public const KIND = 'wiki_import';

	/**
	 * Wire the handler. Called once from register.php.
	 */
	public static function register(): void {
		add_filter( 'datamachine_pending_action_handlers', array( self::class, 'register_handler' ) );
	}

	/**
	 * Filter callback — append our kind to DM's handler registry.
	 *
	 * @param mixed $handlers Current kind → handler config map.
	 * @return array
	 */
	public static function register_handler( $handlers ): array {
		if ( ! is_array( $handlers ) ) {
			$handlers = array();
		}
		if ( isset( $handlers[ self::KIND ] ) ) {
			return $handlers;
		}
		$handlers[ self::KIND ] = array(
			'apply'       => array( self::class, 'apply' ),
			'can_resolve' => array( self::class, 'can_resolve' ),
		);
		return $handlers;
	}

	/**
	 * Apply a staged import — runs the importer directly (preview=false)
	 * so it classifies + upserts + observes.
	 *
	 * @param array $apply_input The same input shape we stashed at stage
	 *                           time: { source, path, parent, status,
	 *                           adapter_options }.
	 * @return array Ability result envelope.
	 */
	public static function apply( array $apply_input ): array {
		$apply_input['preview'] = false;
		// The staged path was validated when the preview was created.
		$env = Intelligence_Wiki_Import_Ability::with_trusted_source(
			static fn(): array => Intelligence_Ability_Invoker::invoke( 'intelligence/wiki-import', $apply_input )
		);
		if ( ! $env['ok'] ) {
			return array(
				'success' => false,
				'message' => $env['error'] ? $env['error'] : 'wiki-import apply failed',
			);
		}
		return is_array( $env['result'] ) ? $env['result'] : array();
	}

	/**
	 * Permission gate for resolving a staged import. Requires
	 * `manage_options` because a vault import is a bulk write across
	 * the whole wiki surface and can potentially overwrite existing
	 * articles — not a per-post cap check.
	 *
	 * @param array  $payload  Stored PendingAction payload (unused).
	 * @param string $decision Decision (unused — gate is symmetric).
	 * @param int    $user_id  Resolving user id, 0 if unauthenticated.
	 * @return bool|\WP_Error
	 */
	public static function can_resolve( array $payload, string $decision, int $user_id ) {
		if ( $user_id > 0 ) {
			if ( user_can( $user_id, 'manage_options' ) ) {
				return true;
			}
		} elseif ( current_user_can( 'manage_options' ) ) {
			return true;
		}
		return new \WP_Error(
			'intelligence_forbidden',
			__( 'You do not have permission to resolve this wiki import.', 'intelligence' )
		);
	}
}
