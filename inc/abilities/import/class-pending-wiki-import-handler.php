<?php
/**
 * Wiki Import Pending Action Handler
 *
 * Applies staged `wiki_import` actions when they are accepted.
 *
 * `intelligence/wiki-import` with `preview: true` reads the vault and stages
 * its own input. Accepting runs the same ability with `preview: false`, which
 * reads the vault again. That keeps the stored action small whatever the size
 * of the vault, and imports the latest content rather than an old snapshot.
 * Unchanged pages are still skipped by their source hash.
 *
 * @package Intelligence\Abilities\Import
 * @since   0.11.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__, 2 ) . '/class-intelligence-pending-actions.php';

class Intelligence_Pending_Wiki_Import_Handler {

	public const KIND = 'wiki_import';

	/**
	 * Wire the handler. Called once from register.php.
	 */
	public static function register(): void {
		add_filter( 'wp_agent_pending_action_handlers', array( self::class, 'register_handler' ) );
	}

	/**
	 * Filter callback — add our kind to the pending action handlers.
	 *
	 * @param mixed $handlers Current kind → handler map.
	 * @return array
	 */
	public static function register_handler( $handlers ): array {
		if ( ! is_array( $handlers ) ) {
			$handlers = array();
		}
		if ( isset( $handlers[ self::KIND ] ) ) {
			return $handlers;
		}
		$handlers[ self::KIND ] = Intelligence_Pending_Actions::handler( array( self::class, 'apply' ), array( self::class, 'may_decide' ) );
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
	 * Whether the current user may decide a staged import. An import writes
	 * across the whole wiki, so it needs `manage_options`.
	 */
	public static function may_decide(): bool {
		return current_user_can( 'manage_options' );
	}
}
