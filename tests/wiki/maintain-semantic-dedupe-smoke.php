<?php
/**
 * Smoke tests for wiki_maintain root-scoped semantic dedupe previews.
 *
 * Runs via:
 *
 *   php tests/wiki/maintain-semantic-dedupe-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Core\Similarity {

	class SimilarityEngine {
		public static function titlesMatch( string $title1, string $title2 ): object {
			$left  = self::normalizeBasic( $title1 );
			$right = self::normalizeBasic( $title2 );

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
	}
}

namespace DataMachine\Engine\Tasks {

	class TaskScheduler {
		public static function scheduleBatch( string $task_type, array $items, array $context ): array {
			unset( $task_type, $items, $context );
			return array( 'scheduled' => 0, 'batch_id' => 0 );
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
			public string $post_modified = '2026-04-30 00:00:00';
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
		if ( isset( $GLOBALS['intel_get_post_calls'] ) ) {
			++$GLOBALS['intel_get_post_calls'];
		}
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
		unset( $key, $single );
		return $GLOBALS['intel_post_meta'][ $post_id ] ?? '';
	}

	function current_time( string $type ): string {
		unset( $type );
		return '2026-04-30 00:00:00';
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
	if ( ! function_exists( 'wp_get_ability' ) ) {
		function wp_get_ability( string $_name ) { return null; }
	}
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

	function intel_post( int $id, string $slug, string $title, int $parent_item = 0, string $content = '' ): WP_Post {
		$post               = new WP_Post();
		$post->ID           = $id;
		$post->post_name    = $slug;
		$post->post_title   = $title;
		$post->post_parent  = $parent_item;
		$post->post_content = '' === $content ? str_repeat( 'durable generated wiki content ', 35 ) : $content;
		return $post;
	}

	function reset_world(): void {
		$GLOBALS['intel_posts']          = array();
		$GLOBALS['intel_post_meta']      = array();
		$GLOBALS['intel_completed_jobs'] = array();
		$GLOBALS['intel_failed_jobs']    = array();

		$GLOBALS['intel_posts'][1]  = intel_post( 1, 'acme', 'Acme' );
		$GLOBALS['intel_posts'][2]  = intel_post( 2, 'commerce', 'Commerce', 1 );
		$GLOBALS['intel_posts'][3]  = intel_post( 3, 'launches', 'Launches', 1 );
		$GLOBALS['intel_posts'][4]  = intel_post( 4, 'checkout-refund-rejection-reason-launch', 'Checkout Refund rejection reason launch', 2, str_repeat( 'checkout refund rejection reason messaging launch visibility ', 20 ) );
		$GLOBALS['intel_posts'][5]  = intel_post( 5, 'checkout-refund-rejection-reason-messaging', 'Checkout Refund rejection reason messaging', 2, str_repeat( 'checkout refund rejection reason messaging launch visibility ', 18 ) );
		$GLOBALS['intel_posts'][6]  = intel_post( 6, 'example-feature-launch-acme', 'Example feature launch Acme', 3, str_repeat( 'example feature launch known issues support mailbox rollout ', 20 ) );
		$GLOBALS['intel_posts'][7]  = intel_post( 7, 'example-feature-launch-known-issues', 'Example feature launch known issues', 3, str_repeat( 'example feature launch known issues support mailbox rollout ', 18 ) );
		$GLOBALS['intel_posts'][8]  = intel_post( 8, 'quality-metrics-dashboards', 'Quality metrics dashboards', 3, str_repeat( 'performance dashboard metrics charts observability ', 20 ) );
		$GLOBALS['intel_posts'][9]  = intel_post( 9, 'editor', 'Editor', 1 );
		$GLOBALS['intel_posts'][10] = intel_post( 10, 'acme-editor-bug-reporting-to-github', 'Acme editor bug reporting to GitHub', 9, str_repeat( 'editor github bug reporting triage flow ', 20 ) );
		$GLOBALS['intel_posts'][11] = intel_post( 11, 'editor-rollout-coordination-2020-01-08', 'Editor Rollout Coordination - 2020-01-08', 3, str_repeat( 'editor rollout coordination classic editor beta ', 20 ) );
		$GLOBALS['intel_posts'][12] = intel_post( 12, 'editor-rollout-coordination-2020-01-22', 'Editor Rollout Coordination - 2020-01-22', 3, str_repeat( 'editor rollout coordination classic editor beta ', 18 ) );
		$GLOBALS['intel_posts'][20] = intel_post( 20, 'woocommerce', 'WooCommerce' );
		$GLOBALS['intel_posts'][21] = intel_post( 21, 'checkout-refund-rejection-reason-launch', 'Checkout Refund rejection reason launch', 20, str_repeat( 'outside root duplicate should not appear ', 20 ) );
	}

	function candidate_has_pair( array $candidates, int $a, int $b ): bool {
		foreach ( $candidates as $candidate ) {
			$ids = array_map( static fn( array $article ): int => (int) ( $article['post_id'] ?? 0 ), (array) ( $candidate['articles'] ?? array() ) );
			sort( $ids );
			$expected = array( min( $a, $b ), max( $a, $b ) );
			if ( $expected === $ids ) {
				return true;
			}
		}
		return false;
	}

	function candidate_for_pair( array $candidates, int $a, int $b ): array {
		foreach ( $candidates as $candidate ) {
			$ids = array_map( static fn( array $article ): int => (int) ( $article['post_id'] ?? 0 ), (array) ( $candidate['articles'] ?? array() ) );
			sort( $ids );
			$expected = array( min( $a, $b ), max( $a, $b ) );
			if ( $expected === $ids ) {
				return $candidate;
			}
		}
		return array();
	}

	echo "=== wiki maintain-semantic-dedupe-smoke ===\n";

	reset_world();
	$GLOBALS['intel_get_post_calls'] = 0;
	$task                            = new Intelligence_Wiki_Maintain_Task();
	$result                          = $task->previewSemanticDedupe( array( 'root_path' => 'acme' ) );

	intel_assert( true === ( $result['success'] ?? false ), 'root-scoped semantic preview succeeds' );
	intel_assert( true === ( $result['dry_run'] ?? false ), 'preview is explicitly dry-run' );
	intel_assert( array() === ( $result['mutations'] ?? null ), 'preview reports no mutations' );
	intel_assert( 11 === (int) ( $result['snapshot_count'] ?? 0 ), 'preview scans descendants under root and excludes the root page' );

	$candidates = (array) ( $result['candidates'] ?? array() );
	intel_assert( candidate_has_pair( $candidates, 4, 5 ), 'commerce overlap candidate is found inside the root' );
	intel_assert( candidate_has_pair( $candidates, 6, 7 ), 'launch overlap candidate is found inside the root' );
	intel_assert( ! candidate_has_pair( $candidates, 4, 21 ), 'article outside root is ignored' );
	intel_assert( ! candidate_has_pair( $candidates, 4, 8 ), 'unrelated sibling does not cross the candidate threshold' );
	intel_assert( ! candidate_has_pair( $candidates, 9, 10 ), 'structural parent pages are protected from semantic dedupe candidates' );
	intel_assert( $GLOBALS['intel_get_post_calls'] < 60, 'semantic preview preloads article summaries instead of recomputing them per pair' );
	$timeline_candidate = candidate_for_pair( $candidates, 11, 12 );
	intel_assert( ! empty( $timeline_candidate ), 'dated timeline sibling candidate is found for review' );
	intel_assert( 'keep_separate_crosslink' === ( $timeline_candidate['action_class'] ?? '' ), 'dated timeline siblings are not marked as merge candidates' );

	$first = $candidates[0] ?? array();
	intel_assert( isset( $first['action_class'] ), 'candidate includes suggested action class' );
	intel_assert( isset( $first['scores']['title'], $first['scores']['path'], $first['scores']['content'] ), 'candidate includes score breakdown' );
	intel_assert( isset( $first['articles'][0]['path'], $first['articles'][0]['word_count'] ), 'candidate includes article metadata for maintainer prompts' );

	reset_world();
	$scan_task = new Intelligence_Wiki_Maintain_Task();
	$scan_task->executeTask( 3221, array( 'dry_run' => true, 'root_path' => 'acme' ) );
	$job = $GLOBALS['intel_completed_jobs'][3221] ?? array();
	intel_assert( candidate_has_pair( (array) ( $job['manual_review']['semantic_dedupe_candidates'] ?? array() ), 4, 5 ), 'wiki_maintain dry-run surfaces semantic candidates in manual_review' );

	echo "\n=== maintain-semantic-dedupe-smoke: ALL PASS ===\n";
}
