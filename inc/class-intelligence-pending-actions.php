<?php
/**
 * Pending actions kept in the Agents API store.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Resolver;
use AgentsAPI\AI\Approvals\WP_Agent_Pending_Action_Store;
use AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor;
use AgentsAPI\AI\WP_Agent_Execution_Principal;

/**
 * Lists pending actions, builds handlers for them, and lets maintenance tasks decide them.
 */
final class Intelligence_Pending_Actions {

	public const TASK_GENERATED_PAGE_DECISION = 'wiki-generated-page-decision';
	public const TASK_GRAPH_MAINTAIN          = 'wiki-graph-maintain';
	public const TASK_GRAPH_AI_REVIEW         = 'wiki-graph-maintain-ai-review';

	public const UNAVAILABLE = 'The Agents API pending action store or resolver is unavailable.';

	/**
	 * The one kind of action each maintenance task may decide.
	 */
	private const TASK_KINDS = array(
		self::TASK_GENERATED_PAGE_DECISION => 'intelligence_wiki_generated_page_decision',
		self::TASK_GRAPH_MAINTAIN          => 'wiki_graph_exception',
		self::TASK_GRAPH_AI_REVIEW         => 'wiki_graph_exception',
	);

	/**
	 * ID of the action a maintenance task is deciding right now, or ''.
	 *
	 * @var string
	 */
	private static string $task_action_id = '';

	/**
	 * Let maintenance tasks decide the actions they handle.
	 */
	public static function register(): void {
		add_filter( 'agents_pending_action_can_resolve', array( self::class, 'allow_task' ), 10, 4 );
	}

	/**
	 * Make an ID for a new pending action.
	 */
	public static function generate_id(): string {
		return 'act_' . wp_generate_uuid4();
	}

	/**
	 * Whether pending actions can be listed and decided.
	 */
	public static function available(): bool {
		return null !== self::store() && null !== self::resolver();
	}

	/**
	 * List undecided actions of one kind, newest first.
	 *
	 * @param string $kind  Action kind.
	 * @param int    $limit Maximum number of actions. The store returns at most 200.
	 * @return array<int,array<string,mixed>>
	 */
	public static function list_pending( string $kind, int $limit ): array {
		$store = self::store();
		if ( null === $store ) {
			return array();
		}

		$actions = $store->list(
			array(
				'kind'   => $kind,
				'status' => 'pending',
				'limit'  => $limit,
			)
		);

		return array_values( array_map( static fn( WP_Agent_Pending_Action $action ): array => $action->to_array(), $actions ) );
	}

	/**
	 * List undecided actions of one kind for a wiki root that the current user may see, newest first.
	 *
	 * @param string $kind  Action kind.
	 * @param string $root  Wiki root path.
	 * @param int    $limit Maximum number of actions.
	 * @return array<int,array<string,mixed>>|\WP_Error Actions, with `context` and `preview_data` filled in.
	 */
	public static function list_for_root( string $kind, string $root, int $limit ) {
		if ( ! function_exists( 'AgentsAPI\AI\Approvals\agents_list_pending_actions' ) ) {
			return new \WP_Error( 'intelligence_pending_actions_unavailable', self::UNAVAILABLE );
		}

		$found = array();
		$page  = 200;
		for ( $offset = 0; ; $offset += $page ) {
			$result = \AgentsAPI\AI\Approvals\agents_list_pending_actions(
				array(
					'filters' => array(
						'kind'   => $kind,
						'status' => 'pending',
						'limit'  => $page,
						'offset' => $offset,
					),
				)
			);
			if ( is_wp_error( $result ) ) {
				return $result;
			}

			// The store can't filter by root, so read on until enough match.
			foreach ( $result['actions'] as $action ) {
				$context = $action['metadata']['datamachine']['context'] ?? array();
				if ( ! is_array( $context ) || trim( (string) ( $context['root'] ?? '' ), '/ ' ) !== $root ) {
					continue;
				}
				$action['context']      = $context;
				$action['preview_data'] = is_array( $action['preview'] ?? null ) ? $action['preview'] : array();
				$found[]                = $action;
				if ( count( $found ) >= $limit ) {
					return $found;
				}
			}

			if ( count( $result['actions'] ) < $page ) {
				return $found;
			}
		}
	}

	/**
	 * Read the context an action was staged with.
	 *
	 * @param WP_Agent_Pending_Action $action Action.
	 * @return array<string,mixed>
	 */
	public static function context( WP_Agent_Pending_Action $action ): array {
		$metadata = $action->to_array()['metadata'] ?? array();
		$context  = $metadata['datamachine']['context'] ?? array();

		return is_array( $context ) ? $context : array();
	}

	/**
	 * Build the handler for a kind of action.
	 *
	 * @param callable|null $apply      Applies the stored input. Null for a kind that can only be rejected.
	 * @param callable|null $may_decide Whether the current user may decide: `( WP_Agent_Pending_Action, bool $accepting ): bool`.
	 *                                  Null when Agents API's own check is enough.
	 */
	public static function handler( ?callable $apply, ?callable $may_decide = null ): Intelligence_Pending_Action_Handler {
		// Implements an Agents API interface, so it can load only once Agents API asks for handlers.
		require_once __DIR__ . '/class-intelligence-pending-action-handler.php';

		return new Intelligence_Pending_Action_Handler( $apply, $may_decide );
	}

	/**
	 * Decide an action as a maintenance task. It is recorded as decided by `system:<task>`.
	 *
	 * @param string               $task      One of the TASK_ constants.
	 * @param string               $action_id Action ID.
	 * @param bool                 $accept    Whether to accept rather than reject.
	 * @param array<string,string> $review    Why: `reason`, `evidence` and `consulted_agent`. Kept in the action's result.
	 * @return mixed The handler's result, or a WP_Error.
	 */
	public static function decide_as_task( string $task, string $action_id, bool $accept, array $review = array() ) {
		$resolver = self::resolver();
		if ( null === $resolver ) {
			return new \WP_Error( 'intelligence_pending_actions_unavailable', self::UNAVAILABLE );
		}

		$actor = WP_Agent_Resolution_Actor::from_principal(
			new WP_Agent_Execution_Principal(
				0,
				WP_Agent_Resolution_Actor::WORDPRESS_USER_AGENT_ID,
				WP_Agent_Execution_Principal::AUTH_SOURCE_SYSTEM,
				WP_Agent_Execution_Principal::REQUEST_CONTEXT_RUNTIME,
				actor_type: 'system',
				actor_key: $task
			)
		);

		self::$task_action_id = $action_id;
		try {
			return $resolver->resolve_pending_action(
				$action_id,
				$accept ? WP_Agent_Approval_Decision::accepted() : WP_Agent_Approval_Decision::rejected(),
				$actor,
				array(),
				$review
			);
		} finally {
			self::$task_action_id = '';
		}
	}

	/**
	 * Whether a maintenance task is deciding this action right now.
	 *
	 * Handlers aren't told who is deciding, and must not trust the caller's context for it.
	 *
	 * @param WP_Agent_Pending_Action $action Action.
	 */
	public static function is_task_deciding( WP_Agent_Pending_Action $action ): bool {
		return '' !== self::$task_action_id && $action->get_action_id() === self::$task_action_id;
	}

	/**
	 * Filter callback: allow each maintenance task to decide only its own kind of action.
	 *
	 * @param mixed                      $allowed  Whether the actor may decide so far.
	 * @param WP_Agent_Pending_Action    $action   Action.
	 * @param WP_Agent_Approval_Decision $decision Decision.
	 * @param WP_Agent_Resolution_Actor  $actor    Authenticated actor.
	 * @return mixed
	 */
	public static function allow_task( $allowed, WP_Agent_Pending_Action $action, WP_Agent_Approval_Decision $decision, WP_Agent_Resolution_Actor $actor ) {
		unset( $decision );

		$is_task = WP_Agent_Execution_Principal::AUTH_SOURCE_SYSTEM === $actor->auth_source
			&& 'system' === $actor->actor_type
			&& 0 === $actor->acting_user_id
			&& ( self::TASK_KINDS[ (string) $actor->actor_key ] ?? '' ) === $action->get_kind();

		return $is_task ? true : $allowed;
	}

	/**
	 * The active Agents API store, if any.
	 */
	private static function store(): ?WP_Agent_Pending_Action_Store {
		return function_exists( 'AgentsAPI\AI\Approvals\agents_get_pending_action_store' )
			? \AgentsAPI\AI\Approvals\agents_get_pending_action_store()
			: null;
	}

	/**
	 * The active Agents API resolver, if any.
	 */
	private static function resolver(): ?WP_Agent_Pending_Action_Resolver {
		return function_exists( 'AgentsAPI\AI\Approvals\agents_get_pending_action_resolver' )
			? \AgentsAPI\AI\Approvals\agents_get_pending_action_resolver()
			: null;
	}
}
