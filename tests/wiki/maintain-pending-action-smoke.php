<?php
/**
 * Smoke tests for wiki_maintain PendingAction previews.
 *
 * Runs via:
 *   php tests/wiki/maintain-pending-action-smoke.php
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
			$text = trim( preg_replace( '/\s+/', ' ', $text ) );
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
			return array( 'scheduled' => count( $items ), 'batch_id' => 456 );
		}
	}
}

namespace DataMachine\Engine\AI\Actions {
	class PendingActionStore {
		public static function generate_id(): string {
			return 'act_' . str_pad( (string) ( count( $GLOBALS['intel_pending_store'] ?? array() ) + 1 ), 4, '0', STR_PAD_LEFT );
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
			private string $code;
			private string $message;

			public function __construct( string $code = '', string $message = '' ) {
				$this->code    = $code;
				$this->message = $message;
			}

			public function get_error_code(): string {
				return $this->code;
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

	function wp_insert_post( array $data, bool $wp_error = false ) {
		unset( $wp_error );
		$id                = max( array_keys( $GLOBALS['intel_posts'] ) ) + 1;
		$post              = new WP_Post();
		$post->ID          = $id;
		$post->post_type   = (string) ( $data['post_type'] ?? 'wiki' );
		$post->post_status = (string) ( $data['post_status'] ?? 'publish' );
		$post->post_title  = (string) ( $data['post_title'] ?? '' );
		$post->post_name   = (string) ( $data['post_name'] ?? sanitize_title( $post->post_title ) );
		$post->post_parent = (int) ( $data['post_parent'] ?? 0 );
		$post->post_content = (string) ( $data['post_content'] ?? '' );
		$GLOBALS['intel_posts'][ $id ] = $post;
		return $id;
	}

	function sanitize_title( string $title ): string {
		$title = strtolower( trim( $title ) );
		$title = preg_replace( '/[^a-z0-9]+/i', '-', $title );
		return trim( (string) $title, '-' );
	}

	function wp_trash_post( int $post_id ) {
		if ( ! isset( $GLOBALS['intel_posts'][ $post_id ] ) ) {
			return false;
		}
		$GLOBALS['intel_posts'][ $post_id ]->post_status = 'trash';
		$GLOBALS['intel_trashed'][] = $post_id;
		return $GLOBALS['intel_posts'][ $post_id ];
	}

	function get_post_meta( int $post_id, string $key, bool $single = false ) {
		unset( $post_id, $key, $single );
		return '';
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

	function __( string $text, string $domain = '' ): string {
		unset( $domain );
		return $text;
	}

	function current_user_can( string $cap, int $post_id = 0 ): bool {
		return ! empty( $GLOBALS['intel_caps'][ $cap . ':' . $post_id ] );
	}

	function user_can( int $user_id, string $cap, int $post_id = 0 ): bool {
		return ! empty( $GLOBALS['intel_caps'][ $user_id . ':' . $cap . ':' . $post_id ] );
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

	class Intelligence_Wiki_Helpers {
		public const META_OBSERVATION_FLAG = '_intelligence_observation';
		public const META_CALENDAR_PARENT  = '_intelligence_observation_calendar_parent';

		public static function resolve_article_id( string $identifier ) {
			foreach ( $GLOBALS['intel_posts'] as $post ) {
				if ( self::build_path( $post ) === trim( $identifier, '/' ) || (string) $post->ID === $identifier ) {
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

	function intel_assert( bool $condition, string $message ): void {
		if ( $condition ) {
			echo "  [PASS] {$message}\n";
			return;
		}
		echo "  [FAIL] {$message}\n";
		exit( 1 );
	}

	function intel_pending_post( int $id, string $slug, string $title, int $parent_item = 0, ?string $content = null ): WP_Post {
		$post               = new WP_Post();
		$post->ID           = $id;
		$post->post_name    = $slug;
		$post->post_title   = $title;
		$post->post_parent  = $parent_item;
		$post->post_content = null === $content ? str_repeat( 'enough words ', 50 ) : $content;
		return $post;
	}

	function reset_world(): void {
		$GLOBALS['intel_posts']             = array();
		$GLOBALS['intel_completed_jobs']    = array();
		$GLOBALS['intel_failed_jobs']       = array();
		$GLOBALS['intel_pending_store']     = array();
		$GLOBALS['intel_trashed']           = array();
		$GLOBALS['intel_caps']              = array();
		$GLOBALS['intel_orphaned_post_ids'] = array( 7, 12, 13 );

		$GLOBALS['intel_posts'][1]  = intel_pending_post( 1, 'woocommerce', 'WooCommerce' );
		$GLOBALS['intel_posts'][5]  = intel_pending_post( 5, 'shipping', 'Shipping', 1, str_repeat( 'canonical ', 80 ) );
		$GLOBALS['intel_posts'][6]  = intel_pending_post( 6, 'shipping-guide', 'Shipping', 1, str_repeat( 'short ', 10 ) );
		$GLOBALS['intel_posts'][7]  = intel_pending_post( 7, 'support', 'Support', 1, '' );
		$GLOBALS['intel_posts'][8]  = intel_pending_post( 8, 'support-guide', 'Support', 1 );
		$GLOBALS['intel_posts'][9]  = intel_pending_post( 9, 'child', 'Support Child', 7 );
		$GLOBALS['intel_posts'][10] = intel_pending_post( 10, 'payments', 'Payments', 1 );
		$GLOBALS['intel_posts'][12] = intel_pending_post( 12, 'hpos', 'HPOS', 1, '' );
		$GLOBALS['intel_posts'][13] = intel_pending_post( 13, 'checkout', 'Checkout', 10, '' );
		$GLOBALS['intel_posts'][14] = intel_pending_post( 14, 'thin-release-notes', 'Thin Release Notes', 10, 'The fetched excerpt is thin and does not provide the full transcript or enough detail to reliably summarize the source.' );
		$GLOBALS['intel_posts'][20] = intel_pending_post( 20, 'release-notes', 'Release Notes', 1 );
		$GLOBALS['intel_posts'][21] = intel_pending_post( 21, 'acme-release-notes-january-2024', 'Acme Release Notes January 2024', 20 );
		$GLOBALS['intel_posts'][22] = intel_pending_post( 22, 'acme-release-notes-february-2024', 'Acme Release Notes February 2024', 20 );
		$GLOBALS['intel_posts'][23] = intel_pending_post( 23, 'acme-release-notes-march-2024', 'Acme Release Notes March 2024', 20 );
		$GLOBALS['intel_posts'][24] = intel_pending_post( 24, 'acme-release-notes-april-2024', 'Acme Release Notes April 2024', 20 );
		$GLOBALS['intel_posts'][25] = intel_pending_post( 25, 'weekly-summary-january-2024', 'Weekly Summary January 2024', 20 );
		$GLOBALS['intel_posts'][26] = intel_pending_post( 26, 'weekly-summary-february-2024', 'Weekly Summary February 2024', 20 );
		$GLOBALS['intel_posts'][27] = intel_pending_post( 27, 'weekly-summary-march-2024', 'Weekly Summary March 2024', 20 );
		$GLOBALS['intel_posts'][28] = intel_pending_post( 28, 'weekly-summary-april-2024', 'Weekly Summary April 2024', 20 );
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

	function pending_section_count( string $title ): int {
		$count = 0;
		foreach ( $GLOBALS['intel_pending_store'] as $payload ) {
			if ( $title === ( $payload['apply_input']['new_section_title'] ?? '' ) ) {
				$count++;
			}
		}
		return $count;
	}

	echo "=== wiki maintain-pending-action-smoke ===\n";

	reset_world();
	$task = new Intelligence_Wiki_Maintain_Task();
	$task->executeTask( 2001, array( 'dry_run' => true, 'root_path' => 'woocommerce' ) );
	$job = $GLOBALS['intel_completed_jobs'][2001] ?? array();
	intel_assert( empty( $job['pending_actions'] ?? array() ), 'plain dry-run does not stage pending actions by default' );
	intel_assert( empty( $GLOBALS['intel_pending_store'] ), 'plain dry-run leaves PendingActionStore empty' );

	reset_world();
	$task->executeTask( 2002, array( 'dry_run' => true, 'stage_pending_actions' => true, 'root_path' => 'woocommerce' ) );
	$job = $GLOBALS['intel_completed_jobs'][2002] ?? array();
	intel_assert( empty( $GLOBALS['intel_failed_jobs'] ), 'staging dry-run completes without failure' );
	intel_assert( count( $GLOBALS['intel_pending_store'] ) >= 2, 'staging dry-run creates PendingActions for actionable mutations' );
	intel_assert( count( $job['pending_actions'] ?? array() ) === count( $GLOBALS['intel_pending_store'] ), 'completed job records staged PendingActions' );

	$stub_pending = pending_for_post( 13 );
	$thin_pending = pending_for_post( 14 );
	intel_assert( null !== $stub_pending, 'real stub leaf gets a staged trash preview' );
	intel_assert( null !== $thin_pending, 'insufficient-source page gets a staged trash preview' );
	intel_assert( 'wiki_maintain_mutation' === $stub_pending['kind'], 'pending kind is wiki_maintain_mutation' );
	intel_assert( 'insufficient_source' === ( $thin_pending['apply_input']['issue_kind'] ?? '' ), 'thin-source pending action records insufficient_source issue kind' );
	intel_assert( str_contains( $stub_pending['preview_data']['originalContent'], 'Status: publish' ), 'preview includes before status' );
	intel_assert( str_contains( $stub_pending['preview_data']['replacementContent'], 'Status: trash' ), 'preview includes after status' );
	intel_assert( 'trash' === $stub_pending['apply_input']['action'], 'apply_input names trash mutation' );
	intel_assert( ! isset( $GLOBALS['intel_pending_store']['preview'] ), 'pending payload does not use verb preview flag' );

	intel_assert( null === pending_for_post( 7 ), 'structural parent stub is not staged' );
	intel_assert( null === pending_for_post( 12 ), 'direct child of scoped root remains protected from stub staging' );
	intel_assert( 'publish' === $GLOBALS['intel_posts'][13]->post_status, 'staging does not mutate the target post' );

	$handlers = Intelligence_Wiki_Maintain_Task::register_pending_action_handler( array() );
	intel_assert( isset( $handlers['wiki_maintain_mutation'] ), 'PendingAction handler registered' );
	intel_assert( is_callable( $handlers['wiki_maintain_mutation']['apply'] ), 'apply handler is callable' );

	$apply = $handlers['wiki_maintain_mutation']['apply'];
	$result = $apply( $stub_pending['apply_input'] );
	intel_assert( true === ( $result['success'] ?? false ), 'approved PendingAction applies successfully' );
	intel_assert( 'trash' === $GLOBALS['intel_posts'][13]->post_status, 'approved action mutates only the selected post' );
	intel_assert( 'publish' === $GLOBALS['intel_posts'][6]->post_status, 'unapproved duplicate candidate is untouched' );
	intel_assert( 'wiki_post_trashed' === ( $result['effects'][0]['type'] ?? '' ), 'apply result records trash effect for audit/undo' );

	reset_world();
	$task->executeTask( 2003, array( 'dry_run' => true, 'stage_pending_actions' => true, 'organize_taxonomy' => true, 'root_path' => 'woocommerce' ) );
	$job = $GLOBALS['intel_completed_jobs'][2003] ?? array();
	$groups = $job['manual_review']['taxonomy_groups'] ?? array();
	intel_assert( count( $groups ) >= 1, 'organizer detects a sibling series that needs a section' );
	$section_pending = null;
	foreach ( $GLOBALS['intel_pending_store'] as $payload ) {
		if ( 'create_section_and_reparent' === ( $payload['apply_input']['action'] ?? '' ) ) {
			$section_pending = $payload;
			break;
		}
	}
	intel_assert( null !== $section_pending, 'organizer stages a section creation PendingAction' );
	intel_assert( 'Acme Release Notes' === ( $section_pending['apply_input']['new_section_title'] ?? '' ), 'section title is derived from the shared topic' );
	intel_assert( 4 === count( $section_pending['apply_input']['member_post_ids'] ?? array() ), 'section action includes clustered member posts' );
	intel_assert( str_contains( $section_pending['preview_data']['replacementContent'], 'Move articles: 21, 22, 23, 24' ), 'section preview lists moves' );
	$summary_pending = null;
	foreach ( $GLOBALS['intel_pending_store'] as $payload ) {
		if ( 'Weekly Summaries' === ( $payload['apply_input']['new_section_title'] ?? '' ) ) {
			$summary_pending = $payload;
			break;
		}
	}
	intel_assert( null !== $summary_pending, 'organizer pluralizes summary sections as summaries' );

	$GLOBALS['intel_caps']['edit_post:20'] = true;
	$resolver_payload = array( 'context' => array( 'parent_id' => 20, 'mutation_action' => 'create_section_and_reparent' ) );
	intel_assert( true === Intelligence_Wiki_Maintain_Task::can_resolve_pending_action( $resolver_payload, 'accepted', 0 ), 'section resolver checks edit_post on target parent' );
	$result = $apply( $section_pending['apply_input'] );
	intel_assert( true === ( $result['success'] ?? false ), 'approved section PendingAction applies successfully' );
	intel_assert( count( $result['moved_post_ids'] ?? array() ) === 4, 'approved section action reparents clustered posts' );
	intel_assert( 'wiki_post_created' === ( $result['effects'][0]['type'] ?? '' ), 'section action records created section effect' );

	reset_world();
	$GLOBALS['intel_posts'][30] = intel_pending_post( 30, 'communications', 'Communications', 1 );
	$GLOBALS['intel_posts'][31] = intel_pending_post( 31, 'acme-release-notes-may-2024', 'Acme Release Notes May 2024', 30 );
	$GLOBALS['intel_posts'][32] = intel_pending_post( 32, 'acme-release-notes-june-2024', 'Acme Release Notes June 2024', 30 );
	$GLOBALS['intel_posts'][33] = intel_pending_post( 33, 'acme-release-notes-july-2024', 'Acme Release Notes July 2024', 30 );
	$GLOBALS['intel_posts'][34] = intel_pending_post( 34, 'acme-release-notes-august-2024', 'Acme Release Notes August 2024', 30 );
	$task->executeTask( 2004, array( 'dry_run' => true, 'stage_pending_actions' => true, 'organize_taxonomy' => true, 'root_path' => 'woocommerce' ) );
	$job = $GLOBALS['intel_completed_jobs'][2004] ?? array();
	$cross_parent_groups = $job['manual_review']['cross_parent_taxonomy_groups'] ?? array();
	intel_assert( 1 === count( $cross_parent_groups ), 'organizer surfaces repeated section titles across parents for manual review' );
	intel_assert( 'Acme Release Notes' === ( $cross_parent_groups[0]['proposed_title'] ?? '' ), 'cross-parent review names the repeated section title' );
	intel_assert( 2 === (int) ( $cross_parent_groups[0]['parent_count'] ?? 0 ), 'cross-parent review records competing parent count' );
	intel_assert( 0 === pending_section_count( 'Acme Release Notes' ), 'cross-parent section candidates are not auto-staged as local sections' );
	intel_assert( 1 === pending_section_count( 'Weekly Summaries' ), 'unambiguous local section candidates still stage normally' );

	reset_world();
	$GLOBALS['intel_posts'][40] = intel_pending_post( 40, 'weekly-summaries', 'Weekly Summaries', 1 );
	foreach ( array( 25, 26, 27, 28 ) as $post_id ) {
		$GLOBALS['intel_posts'][ $post_id ]->post_parent = 40;
	}
	$task->executeTask( 2005, array( 'dry_run' => true, 'stage_pending_actions' => true, 'organize_taxonomy' => true, 'root_path' => 'woocommerce' ) );
	intel_assert( 0 === pending_section_count( 'Weekly Summaries' ), 'organizer does not stage a section inside a matching parent section' );

	reset_world();
	$task->executeTask( 2006, array( 'organize_taxonomy' => true, 'autonomous_taxonomy_apply' => true, 'root_path' => 'woocommerce' ) );
	$batch_items = $GLOBALS['intel_last_batch']['items'] ?? array();
	$has_taxonomy_apply = false;
	foreach ( $batch_items as $item ) {
		if ( 'taxonomy_group' === ( $item['kind'] ?? '' ) ) {
			$has_taxonomy_apply = true;
			break;
		}
	}
	intel_assert( $has_taxonomy_apply, 'autonomous organizer schedules taxonomy groups as apply jobs' );
	intel_assert( empty( $GLOBALS['intel_pending_store'] ), 'autonomous organizer scheduling does not stage PendingActions' );

	reset_world();
	$task->executeTask(
		2007,
		array(
			'mode'                      => 'apply',
			'kind'                      => 'taxonomy_group',
			'autonomous_taxonomy_apply' => true,
			'scope_root_post_id'        => 1,
			'scope_post_ids'            => array( 20, 21, 22, 23, 24, 25, 26, 27, 28 ),
			'parent_id'                 => 20,
			'proposed_title'            => 'Acme Release Notes',
			'proposed_slug'             => 'acme-release-notes',
			'member_post_ids'           => array( 21, 22, 23, 24 ),
		)
	);
	$apply_job = $GLOBALS['intel_completed_jobs'][2007] ?? array();
	$new_section_id = (int) ( $apply_job['created_section_id'] ?? 0 );
	intel_assert( true === ( $apply_job['success'] ?? false ), 'autonomous taxonomy apply creates a section without approval' );
	intel_assert( $new_section_id > 0 && 'Acme Release Notes' === $GLOBALS['intel_posts'][ $new_section_id ]->post_title, 'autonomous taxonomy apply creates the expected section' );
	intel_assert( 4 === count( $apply_job['moved_post_ids'] ?? array() ), 'autonomous taxonomy apply reparents clustered posts' );
	intel_assert( $new_section_id === $GLOBALS['intel_posts'][21]->post_parent, 'autonomous taxonomy apply moves a member under the new section' );
	intel_assert( empty( $GLOBALS['intel_pending_store'] ), 'autonomous taxonomy apply bypasses PendingActions' );

	$blocked = $apply(
		array(
			'action'             => 'trash',
			'post_id'            => 12,
			'scope_root_post_id' => 1,
			'scope_post_ids'     => array( 5, 6, 7, 8, 9, 10, 12, 13 ),
			'issue_kind'         => 'stub_leaf',
		)
	);
	intel_assert( false === ( $blocked['success'] ?? true ), 'approved-action path still blocks structural stub trashing' );
	intel_assert( 'publish' === $GLOBALS['intel_posts'][12]->post_status, 'blocked structural stub remains published' );

	$payload = array( 'context' => array( 'post_id' => 13, 'mutation_action' => 'trash' ) );
	$denied = Intelligence_Wiki_Maintain_Task::can_resolve_pending_action( $payload, 'accepted', 0 );
	intel_assert( is_wp_error( $denied ), 'trash resolver denies without delete_post cap' );
	$GLOBALS['intel_caps']['delete_post:13'] = true;
	intel_assert( true === Intelligence_Wiki_Maintain_Task::can_resolve_pending_action( $payload, 'accepted', 0 ), 'trash resolver accepts delete_post cap' );

	echo "\n=== maintain-pending-action-smoke: ALL PASS ===\n";
}
