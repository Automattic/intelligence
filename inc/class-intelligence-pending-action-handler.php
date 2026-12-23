<?php
/**
 * Handler for Intelligence's pending actions.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Handler;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Receipt;

/**
 * Applies an accepted action once, using exactly the input that was approved.
 */
final class Intelligence_Pending_Action_Handler implements WP_Agent_Pending_Action_Handler {

	/**
	 * Applies the stored input. Null for a kind that can only be rejected.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $apply;

	/**
	 * Whether the current user may decide.
	 *
	 * @var \Closure|null
	 */
	private ?\Closure $may_decide;

	/**
	 * @param callable|null $apply      Applies the stored input, or null for a kind that can only be rejected.
	 * @param callable|null $may_decide Whether the current user may decide, or null for no further check.
	 */
	public function __construct( ?callable $apply, ?callable $may_decide = null ) {
		$this->apply      = null === $apply ? null : \Closure::fromCallable( $apply );
		$this->may_decide = null === $may_decide ? null : \Closure::fromCallable( $may_decide );
	}

	/** {@inheritDoc} */
	public function can_resolve_pending_action( WP_Agent_Pending_Action $action, WP_Agent_Approval_Decision $decision, array $payload = array(), array $context = array() ): bool {
		unset( $payload, $context );
		if ( null === $this->apply && $decision->is_accepted() ) {
			return false;
		}

		return Intelligence_Pending_Actions::is_task_deciding( $action )
			|| null === $this->may_decide
			|| true === ( $this->may_decide )( $action, $decision->is_accepted() );
	}

	/** {@inheritDoc} */
	public function handle_pending_action( WP_Agent_Pending_Action $action, WP_Agent_Approval_Decision $decision, array $payload = array(), array $context = array() ): mixed {
		unset( $payload );

		// Only a maintenance task's own explanation is kept; anyone else's context is untrusted.
		$review = Intelligence_Pending_Actions::is_task_deciding( $action )
			? array_filter( array_intersect_key( $context, array_flip( array( 'reason', 'evidence', 'consulted_agent' ) ) ) )
			: array();
		$review = array() === $review ? array() : array( 'review' => $review );

		if ( ! $decision->is_accepted() ) {
			return array() === $review ? null : $review;
		}

		$input   = $action->get_apply_input();
		$receipt = $context['receipt'] ?? null;
		if ( null === $this->apply || ! is_array( $input ) || ! $receipt instanceof WP_Agent_Pending_Action_Receipt || ! $receipt->consume( $action->get_kind(), $input ) ) {
			return new \WP_Error( 'intelligence_pending_action_not_approved', 'This action was not approved, or was already applied.' );
		}

		$result = ( $this->apply )( $input );
		if ( is_array( $result ) && false === ( $result['success'] ?? null ) ) {
			$message = (string) ( $result['error'] ?? $result['message'] ?? '' );
			return new \WP_Error( 'intelligence_pending_action_failed', '' !== $message ? $message : 'The approved change could not be applied.' );
		}

		return is_array( $result ) ? $result + $review : $result;
	}
}
