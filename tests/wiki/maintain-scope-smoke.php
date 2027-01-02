<?php
/**
 * Smoke tests for wiki_maintain subtree scope and structural guards.
 *
 * Runs via:
 *
 *   php tests/wiki/maintain-scope-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Core\Similarity {

	class SimilarityEngine {
		public static function titlesMatch( string $title1, string $title2 ): object {
			$left  = self::normalizeTitle( $title1 );
			$right = self::normalizeTitle( $title2 );

			if ( $left === $right ) {
				return (object) array( 'match' => true, 'score' => 1.0, 'strategy' => 'exact' );
			}

			return (object) array( 'match' => false, 'score' => 0.0, 'strategy' => 'none' );
		}

		public static function normalizeBasic( string $text ): string {
			$text = strtolower( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );
			$text = trim( preg_replace( '/\s+/', ' ', $text ) );
			return (string) preg_replace( '/^(the|a|an)\s+/i', '', $text );
		}

		private static function normalizeTitle( string $text ): string {
			$text = self::normalizeBasic( $text );
			$text = str_replace( array( '—', '–' ), '-', $text );
			foreach ( array( ' - ', ': ', ' | ', '|' ) as $delimiter ) {
				$pos = strpos( $text, $delimiter );
				if ( false !== $pos ) {
					$text = substr( $text, 0, $pos );
					break;
				}
			}
			$text = preg_replace( '/[^a-z0-9\s]/i', '', $text );
			return trim( (string) preg_replace( '/\s+/', ' ', (string) $text ) );
		}
	}
}

namespace DataMachine\Engine\AI\System\Tasks {

	class SystemTask {
		protected function resolveSystemModel( array $args ): array {
			unset( $args );
			return array( 'provider' => 'test-provider', 'model' => 'test-model' );
		}

		protected function buildPromptFromTemplate( string $prompt_key, array $vars ): string {
			return $prompt_key . ':' . json_encode( $vars );
		}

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

namespace WordPress\AiClient\Results\DTO {

	class GenerativeAiResult {
		public string $text;

		public function __construct( string $text ) {
			$this->text = $text;
		}
	}
}

namespace DataMachine\Engine\AI {

	class RequestBuilder {
		public static function build( array $messages, string $provider, string $model, array $tools, array $modes, array $payload = array() ) {
			$GLOBALS['intel_request_builder_calls'][] = compact( 'messages', 'provider', 'model', 'tools', 'modes', 'payload' );
			return new \WordPress\AiClient\Results\DTO\GenerativeAiResult( '{"action":"keep","reason":"DTO response parsed"}' );
		}

		public static function resultText( \WordPress\AiClient\Results\DTO\GenerativeAiResult $result ): string {
			return $result->text;
		}
	}
}

namespace DataMachine\Engine\Tasks {

	class TaskScheduler {
		/** @var array<string, mixed> */
		public static array $last_batch = array();

		public static function scheduleBatch( string $task_type, array $items, array $context ): array {
			self::$last_batch = compact( 'task_type', 'items', 'context' );
			return array( 'scheduled' => count( $items ), 'batch_id' => 123 );
		}
	}
}

namespace DataMachine\Core\Database\ProcessedItems {

	class ProcessedItems {
		public function find_never_processed( string $flow_step_id, string $source_type, array $candidate_identifiers, int $limit = 100 ): array {
			$GLOBALS['intel_processed_calls'][] = compact( 'flow_step_id', 'source_type', 'candidate_identifiers', 'limit' );
			return array_slice( array_values( array_intersect( array_map( 'strval', (array) ( $GLOBALS['intel_processed_never'] ?? array() ) ), array_map( 'strval', $candidate_identifiers ) ) ), 0, $limit );
		}

		public function find_stale( string $flow_step_id, string $source_type, array $candidate_identifiers, int $max_age_days, int $limit = 100 ): array {
			$GLOBALS['intel_processed_calls'][] = compact( 'flow_step_id', 'source_type', 'candidate_identifiers', 'max_age_days', 'limit' );
			return array_slice( array_values( array_intersect( array_map( 'strval', (array) ( $GLOBALS['intel_processed_stale'] ?? array() ) ), array_map( 'strval', $candidate_identifiers ) ) ), 0, $limit );
		}

		public function add_processed_item( string $flow_step_id, string $source_type, string $item_identifier, int $job_id ): bool {
			$GLOBALS['intel_marked_processed'][] = compact( 'flow_step_id', 'source_type', 'item_identifier', 'job_id' );
			return true;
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
			public string $post_modified = '2026-04-28 00:00:00';
		}
	}

	class WP_Query {
		public array $posts = array();

		public function __construct( array $args ) {
			unset( $args );
			$ids = array();
			foreach ( $GLOBALS['intel_posts'] as $post ) {
				if ( 'wiki' === $post->post_type && 'publish' === $post->post_status ) {
					$ids[] = $post->ID;
				}
			}
			sort( $ids );
			$this->posts = $ids;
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
			if ( ! empty( $args['posts_per_page'] ) && (int) $args['posts_per_page'] > 0 && count( $out ) >= (int) $args['posts_per_page'] ) {
				break;
			}
		}
		return $out;
	}

	function get_post_meta( int $post_id, string $key, bool $single = false ) {
		unset( $post_id, $key, $single );
		return '';
	}

	function wp_get_ability( string $name ) {
		if ( 'datamachine/get-orphaned-posts' === $name ) {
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
		if ( 'intelligence/wiki-tree' === $name && isset( $GLOBALS['intel_tree_response'] ) ) {
			return new class() {
				public function execute( array $args ): array {
					return $GLOBALS['intel_tree_response'];
				}
			};
		}
		return null;
	}

	function current_time( string $type ): string {
		unset( $type );
		return '2026-04-28 00:00:00';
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
			while ( ! empty( $frontier ) ) {
				$children = get_posts( array(
					'post_type'       => 'wiki',
					'post_status'     => 'any',
					'post_parent__in' => $frontier,
					'posts_per_page'  => -1,
					'fields'          => 'ids',
				) );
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
	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-pending-actions.php';
	require_once dirname( __DIR__ ) . '/_pending-actions-list.php';
	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-health-analyzer.php';
	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-maintain-task.php';

	function intel_assert( bool $condition, string $message ): void {
		if ( $condition ) {
			echo "  [PASS] {$message}\n";
			return;
		}
		echo "  [FAIL] {$message}\n";
		exit( 1 );
	}

	function intel_post( int $id, string $slug, string $title, int $parent_item = 0 ): WP_Post {
		$post               = new WP_Post();
		$post->ID           = $id;
		$post->post_name    = $slug;
		$post->post_title   = $title;
		$post->post_parent  = $parent_item;
		$post->post_content = str_repeat( 'enough words ', 50 );
		return $post;
	}

	function reset_world(): void {
		$GLOBALS['intel_posts']             = array();
		$GLOBALS['intel_completed_jobs']    = array();
		$GLOBALS['intel_failed_jobs']       = array();
		$GLOBALS['intel_orphaned_post_ids'] = array();
		$GLOBALS['intel_processed_calls']   = array();
		$GLOBALS['intel_processed_never']   = array();
		$GLOBALS['intel_processed_stale']   = array();
		$GLOBALS['intel_marked_processed']  = array();
		$GLOBALS['intel_pending_actions']   = array();
		$GLOBALS['intel_request_builder_calls']  = array();
		// @phpstan-ignore-next-line Smoke stub shadows the production class in this file.
		\DataMachine\Engine\Tasks\TaskScheduler::$last_batch = array();

		$GLOBALS['intel_posts'][1]  = intel_post( 1, 'woocommerce', 'WooCommerce' );
		$GLOBALS['intel_posts'][2]  = intel_post( 2, 'woocommerce', 'WooCommerce', 1 );
		$GLOBALS['intel_posts'][3]  = intel_post( 3, 'onboarding', 'Onboarding' );
		$GLOBALS['intel_posts'][4]  = intel_post( 4, 'onboarding', 'Onboarding', 1 );
		$GLOBALS['intel_posts'][5]  = intel_post( 5, 'shipping', 'Shipping', 1 );
		$GLOBALS['intel_posts'][6]  = intel_post( 6, 'shipping-guide', 'Shipping', 1 );
		$GLOBALS['intel_posts'][7]  = intel_post( 7, 'support', 'Support', 1 );
		$GLOBALS['intel_posts'][8]  = intel_post( 8, 'support-guide', 'Support', 1 );
		$GLOBALS['intel_posts'][9]  = intel_post( 9, 'child', 'Support Child', 7 );
		$GLOBALS['intel_posts'][10] = intel_post( 10, 'payments', 'Payments', 1 );
		$GLOBALS['intel_posts'][11] = intel_post( 11, 'onboarding', 'Onboarding', 10 );
		$GLOBALS['intel_posts'][12] = intel_post( 12, 'hpos', 'HPOS', 1 );
		$GLOBALS['intel_posts'][13] = intel_post( 13, 'checkout', 'Checkout', 10 );
		$GLOBALS['intel_posts'][14] = intel_post( 14, 'release-notes-may-2024', 'Acme Release Notes: May 2024', 10 );
		$GLOBALS['intel_posts'][15] = intel_post( 15, 'release-notes-january-2025', 'Acme Release Notes: January 2025', 10 );
		$GLOBALS['intel_posts'][16] = intel_post( 16, 'thin-release-notes', 'Thin Release Notes', 10 );

		$GLOBALS['intel_posts'][7]->post_content  = '';
		$GLOBALS['intel_posts'][12]->post_content = '';
		$GLOBALS['intel_posts'][13]->post_content = '';
		$GLOBALS['intel_posts'][16]->post_content = 'The fetched excerpt is thin and does not provide the full transcript or enough detail to reliably summarize the source.';
		$GLOBALS['intel_orphaned_post_ids']        = array( 7, 12, 13 );
	}

	function issue_pairs( array $job ): array {
		$pairs = array();
		foreach ( (array) ( $job['issues'] ?? array() ) as $issue ) {
			if ( 'duplicate_title_exact' !== ( $issue['kind'] ?? '' ) ) {
				continue;
			}
			$pairs[] = array(
				(int) $issue['pair']['a']['post_id'],
				(int) $issue['pair']['b']['post_id'],
			);
		}
		return $pairs;
	}

	function has_pair( array $pairs, int $a, int $b ): bool {
		foreach ( $pairs as $pair ) {
			if ( array( $a, $b ) === $pair || array( $b, $a ) === $pair ) {
				return true;
			}
		}
		return false;
	}

	function issue_ids_by_kind( array $job, string $kind ): array {
		$ids = array();
		foreach ( (array) ( $job['issues'] ?? array() ) as $issue ) {
			if ( $kind !== ( $issue['kind'] ?? '' ) ) {
				continue;
			}
			$ids[] = (int) ( $issue['stub']['post_id'] ?? $issue['article']['post_id'] ?? 0 );
		}
		sort( $ids );
		return $ids;
	}

	function manual_review_ids( array $job, string $bucket ): array {
		$ids = array();
		foreach ( (array) ( $job['manual_review'][ $bucket ] ?? array() ) as $issue ) {
			$ids[] = (int) ( $issue['stub']['post_id'] ?? 0 );
		}
		sort( $ids );
		return $ids;
	}

	function scheduled_stub_ids(): array {
		$ids = array();
		// @phpstan-ignore-next-line Smoke stub shadows the production class in this file.
		foreach ( (array) ( \DataMachine\Engine\Tasks\TaskScheduler::$last_batch['items'] ?? array() ) as $item ) {
			if ( 'stub_leaf' === ( $item['kind'] ?? '' ) ) {
				$ids[] = (int) ( $item['stub']['post_id'] ?? 0 );
			}
		}
		sort( $ids );
		return $ids;
	}

	echo "=== wiki maintain-scope-smoke ===\n";

	$meta = Intelligence_Wiki_Maintain_Task::getTaskMeta();
	intel_assert( str_contains( $meta['description'], 'Root-scoped' ), 'task metadata frames wiki_maintain as root-scoped' );
	intel_assert( str_contains( $meta['description'], 'root_path' ), 'task metadata names root_path as the public scope affordance' );
	intel_assert( str_contains( $meta['description'], 'dry_run=1' ), 'task metadata tells operators to inspect before mutation' );
	intel_assert( str_contains( $meta['description'], 'not global whole-wiki automation' ), 'task metadata rejects global auto-maintainer framing' );
	$passthrough = ( new Intelligence_Wiki_Maintain_Task() )->getFlowStepConfigPassthrough();
	intel_assert( in_array( 'root_path', $passthrough, true ), 'flow/system passthrough preserves root_path scope' );
	intel_assert( in_array( 'root_post_id', $passthrough, true ), 'flow/system passthrough preserves root_post_id scope' );
	intel_assert( in_array( 'dry_run', $passthrough, true ), 'flow/system passthrough preserves dry_run mode' );
	intel_assert( in_array( 'stage_pending_actions', $passthrough, true ), 'flow/system passthrough preserves staging mode' );
	intel_assert( in_array( 'pending_decision_limit', $passthrough, true ), 'flow/system passthrough preserves pending decision review limit' );

	reset_world();
	$GLOBALS['intel_pending_actions'] = array(
		array(
			'action_id'      => 'act_generated',
			'kind'           => 'intelligence_wiki_generated_page_decision',
			'summary'        => 'Review generated WooCommerce page',
			'status'         => 'pending',
			'created_at'     => '2026-04-28T00:00:00+00:00',
			'metadata'       => array( 'datamachine' => array( 'context' => array( 'root' => 'woocommerce', 'canonical_source_id' => 'source-1' ) ) ),
		),
		array(
			'action_id'      => 'act_graph',
			'kind'           => 'wiki_graph_exception',
			'summary'        => 'Stage wiki graph exception',
			'status'         => 'pending',
			'created_at'     => '2026-04-28T00:00:00+00:00',
			'metadata'       => array( 'datamachine' => array( 'context' => array( 'root' => 'woocommerce', 'page_id' => 13, 'predicate' => 'depends-on' ) ) ),
		),
		array(
			'action_id' => 'act_other_root',
			'kind'      => 'wiki_graph_exception',
			'summary'   => 'Other root graph exception',
			'status'    => 'pending',
			'metadata'  => array( 'datamachine' => array( 'context' => array( 'root' => 'acme' ) ) ),
		),
	);
	$task = new Intelligence_Wiki_Maintain_Task();
	$task->executeTask( 1001, array( 'dry_run' => true, 'root_path' => 'woocommerce', 'pending_decision_limit' => 5 ) );
	$job   = $GLOBALS['intel_completed_jobs'][1001] ?? array();
	$pairs = issue_pairs( $job );

	intel_assert( empty( $GLOBALS['intel_failed_jobs'] ), 'scoped dry-run completes without failure' );
	intel_assert( true === ( $job['scope']['scoped'] ?? false ), 'scope metadata marks run as scoped' );
	intel_assert( 14 === (int) ( $job['snapshot_count'] ?? 0 ), 'root_path=woocommerce snapshots descendants only, excluding the root' );

	intel_assert( array( 13 ) === issue_ids_by_kind( $job, 'stub_leaf' ), 'real empty leaf deeper in the scoped tree remains an actionable stub_leaf' );
	intel_assert( array( 16 ) === issue_ids_by_kind( $job, 'insufficient_source' ), 'thin-source article becomes an actionable insufficient_source issue' );
	intel_assert( 1 === count( (array) ( $job['manual_review']['insufficient_source_pages'] ?? array() ) ), 'thin-source article is also visible in manual review output' );
	intel_assert( array( 7, 12 ) === manual_review_ids( $job, 'structural_stubs' ), 'structural stubs are surfaced for manual review, not fan-out' );
	$pending_decisions = (array) ( $job['manual_review']['pending_decisions'] ?? array() );
	intel_assert( true === ( $pending_decisions['available'] ?? false ), 'maintainer review includes pending decision queue status' );
	intel_assert( 'woocommerce' === ( $pending_decisions['root'] ?? '' ), 'pending decisions are scoped to the maintained root' );
	intel_assert( 2 === (int) ( $pending_decisions['total'] ?? 0 ), 'pending decisions include generated-page and graph queues for the root only' );
	intel_assert( 1 === (int) ( $pending_decisions['kinds']['intelligence_wiki_generated_page_decision'] ?? 0 ), 'generated-page decisions are counted' );
	intel_assert( 1 === (int) ( $pending_decisions['kinds']['wiki_graph_exception'] ?? 0 ), 'graph exceptions are counted' );
	intel_assert( 'act_generated' === ( $pending_decisions['actions'][0]['action_id'] ?? '' ), 'pending decision output keeps action id for approval workflow' );

	intel_assert( has_pair( $pairs, 5, 6 ), 'same-title leaf siblings under the same parent remain actionable' );
	intel_assert( ! has_pair( $pairs, 3, 4 ), 'duplicate titles across scope boundary are not compared' );
	intel_assert( ! has_pair( $pairs, 1, 2 ), 'scope root is never selected as a duplicate loser candidate' );
	intel_assert( ! has_pair( $pairs, 4, 11 ), 'same title under different scoped branches is not actionable' );
	intel_assert( ! has_pair( $pairs, 7, 8 ), 'parent page with children is protected from duplicate-title trashing' );
	intel_assert( ! has_pair( $pairs, 14, 15 ), 'dated series siblings are not actionable duplicate titles' );

	reset_world();
	$task = new Intelligence_Wiki_Maintain_Task();
	$task->executeTask( 1002, array( 'root_path' => 'woocommerce' ) );
	$scheduled_stub_ids = scheduled_stub_ids();

	intel_assert( in_array( 13, $scheduled_stub_ids, true ), 'apply scan still schedules real empty leaf stubs' );
	intel_assert( ! in_array( 7, $scheduled_stub_ids, true ), 'empty parent with descendants is not scheduled for stub apply' );
	intel_assert( ! in_array( 12, $scheduled_stub_ids, true ), 'empty direct child of scoped root is not scheduled for stub apply' );

	reset_world();
	$GLOBALS['intel_processed_never'] = array( '13' );
	$GLOBALS['intel_processed_stale'] = array( '5', '6' );
	$task = new Intelligence_Wiki_Maintain_Task();
	$task->executeTask( 1004, array(
		'background'             => true,
		'brain_root'             => 'woocommerce',
		'dry_run'                => true,
		'root_path'              => 'woocommerce',
		'processed_max_age_days' => 14,
		'review_limit'           => 3,
	) );
	$background_job = $GLOBALS['intel_completed_jobs'][1004] ?? array();

	intel_assert( true === ( $background_job['background'] ?? false ), 'background dry-run records background mode' );
	intel_assert( 'woocommerce' === ( $background_job['brain_root'] ?? '' ), 'background dry-run records brain root' );
	intel_assert( 'wiki_maintain:woocommerce' === ( $background_job['progress']['flow_step_id'] ?? '' ), 'background dry-run uses deterministic processed-item flow step' );
	intel_assert( 3 === (int) ( $background_job['progress']['selected_count'] ?? 0 ), 'background dry-run limits review candidates through ProcessedItems' );
	intel_assert( 3 === (int) ( $background_job['snapshot_count'] ?? 0 ), 'background dry-run scans only selected review candidates' );
	intel_assert( array( 13 ) === issue_ids_by_kind( $background_job, 'stub_leaf' ), 'background dry-run still finds actionable candidate stubs' );
	intel_assert( has_pair( issue_pairs( $background_job ), 5, 6 ), 'background dry-run still compares selected duplicate siblings' );
	intel_assert( false === ( $background_job['boundaries']['generates_source_wiki_pages'] ?? true ), 'maintain boundary says source page generation is not allowed' );
	intel_assert( false === ( $background_job['boundaries']['writes_graph_facts'] ?? true ), 'maintain boundary says graph writes are not allowed' );
	intel_assert( 3 === count( $GLOBALS['intel_marked_processed'] ), 'background dry-run marks reviewed candidates processed' );

	reset_world();
	$task = new Intelligence_Wiki_Maintain_Task();
	$task->executeTask( 1005, array( 'background' => true, 'dry_run' => true ) );
	intel_assert( isset( $GLOBALS['intel_failed_jobs'][1005] ), 'background mode requires an explicit root scope' );

	reset_world();
	$task = new Intelligence_Wiki_Maintain_Task();
	$task->executeTask( 1003, array(
		'mode'               => 'apply',
		'kind'               => 'stub_leaf',
		'scope_root_post_id' => 1,
		'scope_post_ids'     => array( 2, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13 ),
		'stub'               => array(
			'post_id'      => 12,
			'slug'         => 'hpos',
			'title'        => 'HPOS',
			'word_count'   => 0,
			'parent_id'    => 1,
			'parent_title' => 'WooCommerce',
		),
	) );
	$apply_job = $GLOBALS['intel_completed_jobs'][1003] ?? array();

	intel_assert( 'structural_stub' === ( $apply_job['kind'] ?? '' ), 'apply-phase guard reclassifies stale direct-child stub jobs' );
	intel_assert( 'manual_review' === ( $apply_job['action'] ?? '' ), 'apply-phase guard records manual review instead of mutation' );
	intel_assert( array() === ( $apply_job['effects'] ?? null ), 'apply-phase structural guard records no effects' );

	reset_world();
	$task = new Intelligence_Wiki_Maintain_Task();
	$apply_stub = array(
		'mode'               => 'apply',
		'kind'               => 'stub_leaf',
		'scope_root_post_id' => 1,
		'scope_post_ids'     => array( 2, 4, 5, 6, 7, 8, 9, 10, 11, 12, 13 ),
		'stub'               => array(
			'post_id'      => 13,
			'slug'         => 'checkout',
			'title'        => 'Checkout',
			'word_count'   => 0,
			'parent_id'    => 10,
			'parent_title' => 'Payments',
		),
	);
	$task->executeTask( 1006, $apply_stub );
	$dto_apply_job = $GLOBALS['intel_completed_jobs'][1006] ?? array();
	intel_assert( empty( $GLOBALS['intel_failed_jobs'] ), 'apply-phase AI decision accepts RequestBuilder DTO responses' );
	intel_assert( 'keep' === ( $dto_apply_job['action'] ?? '' ), 'DTO response text is parsed into the stub decision' );
	intel_assert( 1 === count( $GLOBALS['intel_request_builder_calls'] ), 'apply-phase stub decision called RequestBuilder once' );

	reset_world();
	$message                        = "The wiki's pages couldn't be read.";
	$GLOBALS['intel_tree_response'] = array( 'success' => false, 'message' => $message );
	$task                           = new Intelligence_Wiki_Maintain_Task();
	$task->executeTask( 1007, $apply_stub );
	intel_assert( $message === ( $GLOBALS['intel_failed_jobs'][1007] ?? null ), 'tree failure fails the maintenance job with its message' );
	intel_assert( empty( $GLOBALS['intel_request_builder_calls'] ), 'maintenance does not ask AI to decide using a failed tree' );

	echo "\n=== maintain-scope-smoke: ALL PASS ===\n";
}
