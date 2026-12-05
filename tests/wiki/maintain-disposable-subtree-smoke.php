<?php
/**
 * Smoke tests for production-shaped wiki_maintain disposable subtree verification.
 *
 * Runs via:
 *
 *   php tests/wiki/maintain-disposable-subtree-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Core\Similarity {

	class SimilarityEngine {
		public static function titlesMatch( string $title1, string $title2 ): object {
			$left  = self::normalizeBasic( $title1 );
			$right = self::normalizeBasic( $title2 );

			return (object) array(
				'match'    => $left === $right,
				'score'    => $left === $right ? 1.0 : 0.0,
				'strategy' => $left === $right ? 'exact' : 'none',
			);
		}

		public static function normalizeBasic( string $text ): string {
			$text = strtolower( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$text = trim( (string) preg_replace( '/\s+/', ' ', $text ) );
			return (string) preg_replace( '/^(the|a|an)\s+/i', '', $text );
		}
	}
}

namespace DataMachine\Engine\AI\System\Tasks {

	class SystemTask {
		protected function completeJob( int $job_id, array $data ): void {
			$GLOBALS['intel_completed_jobs'][ $job_id ] = $data;
		}

		protected function failJob( int $job_id, string $message ): void {
			$GLOBALS['intel_failed_jobs'][ $job_id ] = $message;
		}

		protected function undoEffect( array $effect ): array {
			return array( 'status' => 'skipped', 'effect' => $effect );
		}
	}
}

namespace DataMachine\Engine\Tasks {

	class TaskScheduler {
		public static function scheduleBatch( string $task_type, array $items, array $context ): array {
			$GLOBALS['intel_last_batch'] = compact( 'task_type', 'items', 'context' );
			return array( 'scheduled' => count( $items ), 'batch_id' => 789 );
		}
	}
}

namespace DataMachine\Engine\AI\Actions {

	class PendingActionStore {
		public static function generate_id(): string {
			return 'sandbox_act_' . str_pad( (string) ( count( $GLOBALS['intel_pending_store'] ?? array() ) + 1 ), 4, '0', STR_PAD_LEFT );
		}

		public static function store( string $id, array $payload ): bool {
			$GLOBALS['intel_pending_store'][ $id ] = $payload;
			return true;
		}
	}

	class PendingActionHelper {
		public static function stage( array $args ): array {
			$action_id = (string) ( $args['action_id'] ?? PendingActionStore::generate_id() );
			PendingActionStore::store(
				$action_id,
				array(
					'kind'         => $args['kind'] ?? '',
					'summary'      => $args['summary'] ?? '',
					'apply_input'  => $args['apply_input'] ?? array(),
					'preview_data' => $args['preview_data'] ?? array(),
					'context'      => $args['context'] ?? array(),
				)
			);

			return array(
				'staged'       => true,
				'action_id'    => $action_id,
				'kind'         => $args['kind'] ?? '',
				'summary'      => $args['summary'] ?? '',
				'preview'      => $args['preview_data'] ?? array(),
				'resolve_with' => 'resolve_pending_action',
			);
		}
	}
}

namespace DataMachine\Abilities\Content {

	class CanonicalDiffPreview {
		public static function build( array $args ): array {
			return array(
				'actionId'           => $args['action_id'] ?? '',
				'diffType'           => $args['diff_type'] ?? '',
				'originalContent'    => $args['original_content'] ?? '',
				'replacementContent' => $args['replacement_content'] ?? '',
				'summary'            => $args['summary'] ?? '',
				'items'              => $args['items'] ?? array(),
				'status'             => 'pending',
			);
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error {
			private string $message;

			public function __construct( string $code = '', string $message = '' ) {
				unset( $code );
				$this->message = $message;
			}

			public function get_error_message(): string {
				return $this->message;
			}
		}
	}

	if ( ! class_exists( 'WP_Post' ) ) {
		class WP_Post {
			public int $ID = 0;
			public string $post_type = 'wiki';
			public string $post_status = 'publish';
			public string $post_name = '';
			public string $post_title = '';
			public int $post_parent = 0;
			public string $post_content = '';
			public string $post_modified = '2026-04-29 00:00:00';
		}
	}

	class WP_Query {
		public array $posts = array();

		public function __construct( array $args ) {
			unset( $args );
			$this->posts = array_keys( $GLOBALS['intel_posts'] );
		}
	}

	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}

	function get_post( $post_id ) {
		return $GLOBALS['intel_posts'][ (int) $post_id ] ?? null;
	}

	function get_posts( array $args ): array {
		$out = array();
		foreach ( $GLOBALS['intel_posts'] as $post ) {
			if ( ( $args['post_type'] ?? 'post' ) !== $post->post_type ) {
				continue;
			}
			if ( isset( $args['post_status'] ) && 'any' !== $args['post_status'] && $args['post_status'] !== $post->post_status ) {
				continue;
			}
			if ( array_key_exists( 'post_parent', $args ) && (int) $args['post_parent'] !== $post->post_parent ) {
				continue;
			}
			if ( isset( $args['post_parent__in'] ) && ! in_array( $post->post_parent, array_map( 'intval', (array) $args['post_parent__in'] ), true ) ) {
				continue;
			}
			$out[] = ! empty( $args['fields'] ) && 'ids' === $args['fields'] ? $post->ID : $post;
		}

		return $out;
	}

	function wp_update_post( array $data, bool $wp_error = false ) {
		$id = (int) ( $data['ID'] ?? 0 );
		if ( ! isset( $GLOBALS['intel_posts'][ $id ] ) ) {
			return $wp_error ? new WP_Error( 'not_found', "Post #{$id} not found" ) : 0;
		}
		if ( array_key_exists( 'post_parent', $data ) ) {
			$GLOBALS['intel_posts'][ $id ]->post_parent = (int) $data['post_parent'];
		}
		return $id;
	}

	function wp_trash_post( int $post_id ) {
		if ( ! isset( $GLOBALS['intel_posts'][ $post_id ] ) ) {
			return false;
		}
		$GLOBALS['intel_posts'][ $post_id ]->post_status = 'trash';
		$GLOBALS['intel_trashed'][]                      = $post_id;
		return $GLOBALS['intel_posts'][ $post_id ];
	}

	function wp_untrash_post( int $post_id ) {
		if ( ! isset( $GLOBALS['intel_posts'][ $post_id ] ) || 'trash' !== $GLOBALS['intel_posts'][ $post_id ]->post_status ) {
			return false;
		}
		$GLOBALS['intel_posts'][ $post_id ]->post_status = 'publish';
		$GLOBALS['intel_untrashed'][]                    = $post_id;
		return $GLOBALS['intel_posts'][ $post_id ];
	}

	function get_post_meta( int $post_id, string $key, bool $single = false ) {
		unset( $post_id, $key, $single );
		return '';
	}

	function wp_get_ability( string $name ) {
		if ( 'datamachine/get-orphaned-posts' !== $name ) {
			return null;
		}

		return new class() {
			public function execute( array $args ): array {
				unset( $args );
				return array(
					'success'        => true,
					'orphaned_posts' => array_map(
						static fn( int $id ): array => array( 'post_id' => $id ),
						array_map( 'intval', $GLOBALS['intel_orphaned_post_ids'] ?? array() )
					),
				);
			}
		};
	}

	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
		$GLOBALS['intel_filters'][ $hook ][ $priority ][] = compact( 'callback', 'accepted_args' );
	}

	function remove_filter( string $hook, callable $callback, int $priority = 10 ): void {
		unset( $callback );
		if ( isset( $GLOBALS['intel_filters'][ $hook ][ $priority ] ) ) {
			array_pop( $GLOBALS['intel_filters'][ $hook ][ $priority ] );
		}
	}

	function current_time( string $type ): string {
		unset( $type );
		return '2026-04-29 00:00:00';
	}

	function wp_strip_all_tags( string $text ): string {
		return strip_tags( $text );
	}

	function strip_shortcodes( string $text ): string {
		return $text;
	}

	class Intelligence_Wiki_Helpers {
		public const META_OBSERVATION_FLAG = '_intelligence_observation';
		public const META_CALENDAR_PARENT  = '_intelligence_observation_calendar_parent';

		public static function resolve_article_id( string $identifier ) {
			foreach ( $GLOBALS['intel_posts'] as $post ) {
				if ( self::build_path( $post ) === trim( $identifier, '/' ) ) {
					return $post->ID;
				}
			}
			return new WP_Error( 'not_found', "Article not found: {$identifier}" );
		}

		public static function build_path( WP_Post $post ): string {
			$parts   = array( $post->post_name );
			$current = $post;
			while ( $current->post_parent ) {
				$current = get_post( $current->post_parent );
				if ( ! $current ) {
					break;
				}
				array_unshift( $parts, $current->post_name );
			}
			return implode( '/', $parts );
		}

		public static function expand_parent_subtree( int $parent_id ): array {
			$all      = array( $parent_id );
			$frontier = array( $parent_id );
			while ( $frontier ) {
				$children = get_posts(
					array(
						'post_type'       => 'wiki',
						'post_status'     => 'any',
						'post_parent__in' => $frontier,
						'fields'          => 'ids',
					)
				);
				$frontier = array_values( array_diff( array_map( 'intval', $children ), $all ) );
				$all      = array_merge( $all, $frontier );
			}
			return array_values( array_unique( $all ) );
		}
	}

	// Full Data Machine profile: these paths exercise Data Machine delegation.
	if ( ! defined( 'DATAMACHINE_VERSION' ) ) {
		define( 'DATAMACHINE_VERSION', 'test' );
	}
	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-runtime-capabilities.php';
	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-health-analyzer.php';
	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-maintain-task.php';

	class Intelligence_Wiki_Maintain_Task_Probe extends Intelligence_Wiki_Maintain_Task {
		public function probeUndoEffect( array $effect ): array {
			return $this->undoEffect( $effect );
		}
	}

	function intel_assert( bool $condition, string $message ): void {
		if ( $condition ) {
			echo "  [PASS] {$message}\n";
			return;
		}
		echo "  [FAIL] {$message}\n";
		exit( 1 );
	}

	function sandbox_post( int $id, string $slug, string $title, int $parent_item = 0, string $content = 'stable article content ' ): WP_Post {
		$post               = new WP_Post();
		$post->ID           = $id;
		$post->post_name    = $slug;
		$post->post_title   = $title;
		$post->post_parent  = $parent_item;
		$post->post_content = str_repeat( $content, 20 );
		return $post;
	}

	function reset_sandbox_world(): void {
		$GLOBALS['intel_posts']             = array();
		$GLOBALS['intel_completed_jobs']    = array();
		$GLOBALS['intel_failed_jobs']       = array();
		$GLOBALS['intel_pending_store']     = array();
		$GLOBALS['intel_trashed']           = array();
		$GLOBALS['intel_untrashed']         = array();
		$GLOBALS['intel_filters']           = array();
		$GLOBALS['intel_orphaned_post_ids'] = array( 104, 105, 106, 202 );

		$GLOBALS['intel_posts'][100] = sandbox_post( 100, 'maintenance-sandbox', 'Maintenance Sandbox' );
		$GLOBALS['intel_posts'][101] = sandbox_post( 101, 'run-20260429', 'Run 20260429', 100 );
		$GLOBALS['intel_posts'][102] = sandbox_post( 102, 'canonical-checkout', 'Checkout', 101, 'canonical checkout detail ' );
		$GLOBALS['intel_posts'][103] = sandbox_post( 103, 'checkout-copy', 'Checkout', 101, 'tiny ' );
		$GLOBALS['intel_posts'][104] = sandbox_post( 104, 'orphan-leaf', 'Orphan Leaf', 105, '' );
		$GLOBALS['intel_posts'][105] = sandbox_post( 105, 'empty-section', 'Empty Section', 101, '' );
		$GLOBALS['intel_posts'][106] = sandbox_post( 106, 'empty-child', 'Empty Child', 101, '' );

		$GLOBALS['intel_posts'][200] = sandbox_post( 200, 'woocommerce', 'WooCommerce' );
		$GLOBALS['intel_posts'][201] = sandbox_post( 201, 'checkout', 'Checkout', 200 );
		$GLOBALS['intel_posts'][202] = sandbox_post( 202, 'outside-orphan', 'Outside Orphan', 200, '' );
	}

	function pending_for_post( int $post_id ): ?array {
		foreach ( $GLOBALS['intel_pending_store'] as $action_id => $payload ) {
			if ( $post_id === (int) ( $payload['apply_input']['post_id'] ?? 0 ) ) {
				$payload['action_id'] = $action_id;
				return $payload;
			}
		}
		return null;
	}

	echo "=== wiki maintain-disposable-subtree-smoke ===\n";

	reset_sandbox_world();
	$task = new Intelligence_Wiki_Maintain_Task_Probe();
	$task->executeTask(
		3001,
		array(
			'dry_run'               => true,
			'stage_pending_actions' => true,
			'root_path'             => 'maintenance-sandbox/run-20260429',
		)
	);
	$job = $GLOBALS['intel_completed_jobs'][3001] ?? array();

	intel_assert( empty( $GLOBALS['intel_failed_jobs'] ), 'disposable dry-run completes without failure' );
	intel_assert( 'maintenance-sandbox/run-20260429' === ( $job['scope']['root_path'] ?? '' ), 'dry-run scope is the disposable subtree path' );
	intel_assert( true === ( $job['scope']['scoped'] ?? false ), 'dry-run is explicitly scoped' );
	intel_assert( 5 === (int) ( $job['snapshot_count'] ?? 0 ), 'snapshot includes only disposable descendants, not the root or other wiki roots' );
	intel_assert( count( $GLOBALS['intel_pending_store'] ) >= 2, 'dry-run stages reviewable sandbox PendingActions' );

	$leaf_pending = pending_for_post( 104 );
	$dupe_pending = pending_for_post( 103 );
	intel_assert( null !== $leaf_pending, 'disposable orphan leaf gets a staged action' );
	intel_assert( null !== $dupe_pending, 'disposable duplicate leaf gets a staged action' );
	intel_assert( null === pending_for_post( 105 ), 'structural sandbox parent stub is manual-review only' );
	intel_assert( null === pending_for_post( 106 ), 'direct child of the disposable root stays protected as structure' );
	intel_assert( null === pending_for_post( 202 ), 'outside-root orphan never gets staged' );
	intel_assert( 'publish' === $GLOBALS['intel_posts'][202]->post_status, 'outside-root article is unchanged after dry-run' );

	$apply = array( Intelligence_Wiki_Maintain_Task::class, 'apply_pending_action' );
	foreach ( array( $leaf_pending, $dupe_pending ) as $pending ) {
		$result = $apply( $pending['apply_input'] );
		intel_assert( true === ( $result['success'] ?? false ), 'approved sandbox PendingAction applies successfully' );
		intel_assert( ! empty( $result['effects'][0]['target']['post_id'] ), 'approved sandbox mutation records undo/audit effect metadata' );
		$undo = $task->probeUndoEffect( $result['effects'][0] );
		intel_assert( 'reverted' === ( $undo['status'] ?? '' ), 'sandbox mutation effect is undoable' );
	}

	intel_assert( 'publish' === $GLOBALS['intel_posts'][104]->post_status, 'sandbox orphan leaf is restored after undo' );
	intel_assert( 'publish' === $GLOBALS['intel_posts'][103]->post_status, 'sandbox duplicate leaf is restored after undo' );
	intel_assert( 'publish' === $GLOBALS['intel_posts'][202]->post_status, 'outside-root article remains unchanged after apply and undo' );
	intel_assert( array( 104, 103 ) === $GLOBALS['intel_trashed'], 'only approved disposable posts were trashed during verification' );
	intel_assert( array( 104, 103 ) === $GLOBALS['intel_untrashed'], 'only approved disposable posts were restored during verification' );

	echo "\n=== maintain-disposable-subtree-smoke: ALL PASS ===\n";
}
