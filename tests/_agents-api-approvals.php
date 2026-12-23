<?php
/**
 * Runs the real Agents API pending action store and resolver on in-memory SQLite.
 *
 * Require this before anything that defines WordPress functions. It exits with
 * SKIP when Agents API or pdo_sqlite is not available.
 *
 * Tests set `$GLOBALS['intel_user']` to the signed-in user, and
 * `$GLOBALS['intel_user_caps'][ $user ]` to capabilities such as `edit_post:5`.
 *
 * @package Intelligence\Tests
 */

namespace {
	// phpcs:disable -- Standalone smoke harness.
	defined( 'ABSPATH' ) || define( 'ABSPATH', dirname( __DIR__ ) . '/' );

	$intel_agents_api = (string) getenv( 'AGENTS_API_PATH' );
	if ( ! is_file( $intel_agents_api . '/tests/fixtures/conversation-sqlite.php' ) || ! extension_loaded( 'pdo_sqlite' ) ) {
		echo "[SKIP] Set AGENTS_API_PATH to an Agents API checkout and enable pdo_sqlite.\n";
		exit( 0 );
	}

	$GLOBALS['intel_user']      = 1;
	$GLOBALS['intel_user_caps'] = array( 1 => array( 'manage_options' ) );

	function get_current_user_id(): int { return $GLOBALS['intel_user']; }
	function user_can( $user, string $cap, ...$args ): bool {
		return in_array( implode( ':', array( $cap, ...$args ) ), $GLOBALS['intel_user_caps'][ (int) $user ] ?? array(), true );
	}
	function current_user_can( string $cap, ...$args ): bool { return user_can( get_current_user_id(), $cap, ...$args ); }
	function wp_generate_uuid4(): string {
		$hex = bin2hex( random_bytes( 16 ) );
		return sprintf( '%s-%s-4%s-8%s-%s', substr( $hex, 0, 8 ), substr( $hex, 8, 4 ), substr( $hex, 13, 3 ), substr( $hex, 17, 3 ), substr( $hex, 20 ) );
	}

	require_once $intel_agents_api . '/tests/fixtures/conversation-sqlite.php';
	require_once $intel_agents_api . '/tests/agents-api-smoke-helpers.php';
	$GLOBALS['wpdb'] = new wpdb();
	// SQLite can't create the wiki graph tables, so tests that use the graph fake its rows.
	update_option( 'intelligence_wiki_graph_schema_version', '2' );
	agents_api_smoke_require_module();

	require_once dirname( __DIR__ ) . '/inc/class-intelligence-pending-actions.php';
	Intelligence_Pending_Actions::register();

	/** Read an action from the store, decided or not. */
	function intel_action( string $id ): AgentsAPI\AI\Approvals\WP_Agent_Pending_Action {
		return AgentsAPI\AI\Approvals\agents_get_pending_action_store()->get( $id, true );
	}

	/** Decide an action as a signed-in user. */
	function intel_decide( string $id, string $decision, int $user = 1, array $context = array() ) {
		$GLOBALS['intel_user'] = $user;
		return AgentsAPI\AI\Approvals\agents_get_pending_action_resolver()->resolve_pending_action(
			$id,
			AgentsAPI\AI\Approvals\WP_Agent_Approval_Decision::from_string( $decision ),
			AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor::from_principal(
				AgentsAPI\AI\WP_Agent_Execution_Principal::user_session( $user, AgentsAPI\AI\Approvals\WP_Agent_Resolution_Actor::WORDPRESS_USER_AGENT_ID )
			),
			array(),
			$context
		);
	}
}

namespace DataMachine\Engine\AI\Actions {
	/** Stages into the real Agents API store, with context where Data Machine keeps it. */
	class PendingActionHelper {
		public static function stage( array $args ): array {
			if ( '' === ( $args['kind'] ?? '' ) || empty( $args['apply_input'] ) ) {
				return array( 'staged' => false, 'error' => 'invalid' );
			}
			$user   = (int) ( $args['user_id'] ?? get_current_user_id() );
			$staged = \AgentsAPI\AI\Approvals\agents_get_pending_action_store()->store(
				\AgentsAPI\AI\Approvals\WP_Agent_Pending_Action::from_array(
					array(
						'action_id'   => $args['action_id'],
						'kind'        => $args['kind'],
						'summary'     => $args['summary'],
						'preview'     => $args['preview_data'] ?? array(),
						'apply_input' => $args['apply_input'],
						'creator'     => $user > 0 ? 'user:' . $user : null,
						'created_at'  => gmdate( 'c' ),
						'metadata'    => array( 'datamachine' => array( 'context' => $args['context'] ?? array() ) ),
					)
				)
			);
			return array(
				'staged'    => $staged,
				'action_id' => $args['action_id'],
				'kind'      => $args['kind'],
				'summary'   => $args['summary'],
				'preview'   => $args['preview_data'] ?? array(),
			);
		}
	}
}
