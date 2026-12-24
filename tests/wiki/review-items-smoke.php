<?php
/**
 * The wiki review list reads what was staged in the real Agents API store.
 *
 *   AGENTS_API_PATH=/path/to/agents-api php tests/wiki/review-items-smoke.php
 *
 * @package Intelligence\Tests
 */

require_once dirname( __DIR__ ) . '/_agents-api-approvals.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-review-items.php';

function wp_is_serving_rest_request(): bool { return false; }
function wp_doing_cron(): bool { return false; }
function rest_get_authenticated_app_password() { return null; }

class Intelligence_Wiki_Public_Read_Policy {
	public static function withholds_article( int $post_id ): bool { return 13 === $post_id; }
}

function intel_check( bool $ok, string $message ): void {
	echo ( $ok ? '  [PASS] ' : '  [FAIL] ' ) . $message . "\n";
	$ok || exit( 1 );
}

function intel_stage( string $id, string $root, int $page_id ): void {
	DataMachine\Engine\AI\Actions\PendingActionHelper::stage(
		array(
			'action_id'    => $id,
			'kind'         => 'wiki_maintain_mutation',
			'summary'      => $id,
			'apply_input'  => array( 'action' => 'move' ),
			'preview_data' => array( 'summary' => 'Move it.', 'post_id' => $page_id ),
			'context'      => array( 'root' => $root ),
		)
	);
}

intel_stage( 'act_wanted', 'acme', 12 );
intel_stage( 'act_withheld', 'acme', 13 );
// More than one page of newer actions for another root.
for ( $i = 0; $i < 201; $i++ ) {
	intel_stage( 'act_other_' . $i, 'other', 12 );
}

$list = Intelligence_Wiki_Review_Items::list( array( 'root' => '/acme/' ) );
intel_check( array( 'act_wanted' ) === array_column( $list['items'], 'id' ), 'lists the root\'s actions, minus withheld articles' );
intel_check( 'Move it.' === $list['items'][0]['proposed_action']['label'], 'includes the preview' );
intel_check( '' !== $list['items'][0]['created_at'], 'includes when it was staged' );

$GLOBALS['intel_user'] = 7;
$list                  = Intelligence_Wiki_Review_Items::list( array( 'root' => 'acme' ) );
intel_check( array() === $list['items'], 'hides other people\'s actions from someone who doesn\'t manage the site' );
