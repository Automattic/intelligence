<?php
/**
 * Apply the wiki content allowlist to content stored before it existed.
 *
 * Since 1.1.3 every wiki write passes through
 * {@see Intelligence_Wiki_Format::sanitize_markdown_on_insert()}. Pages and
 * revisions stored earlier keep their original bytes until rewritten. This
 * backfill runs the same sanitisers over existing wiki `post_content`,
 * `post_title`, and `post_excerpt` (and the revisions of wiki pages) once,
 * in background batches:
 *
 *   - Version-gated: `intelligence_wiki_content_sanitized_version` records
 *     the completed pass. Bump {@see VERSION} to run it again.
 *   - Batched and resumable: posts are walked in ID order and the last
 *     processed ID is stored after each batch, so an interrupted run picks
 *     up where it stopped.
 *   - Idempotent: unchanged rows are skipped. Changed rows are written with
 *     a direct, compare-and-set UPDATE of the content, title, and excerpt
 *     columns only, so
 *     `post_modified`, revisions, and save hooks are untouched and a
 *     concurrent edit is never overwritten.
 *
 * Scheduling uses WP-Cron single events. WP-CLI exposes the same pass as
 * `wp intelligence wiki sanitize-content`.
 *
 * @package Intelligence\Wiki
 * @since   1.1.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Batched backfill of the wiki content allowlist.
 *
 * @since 1.1.4
 */
final class Intelligence_Wiki_Content_Backfill {

	/**
	 * Backfill version. Bump when the sanitiser changes in a way stored
	 * content must be reprocessed for.
	 *
	 * 2: titles and excerpts are restricted as well.
	 */
	public const VERSION = '2';

	/**
	 * Option recording the completed backfill version.
	 */
	public const VERSION_OPTION = 'intelligence_wiki_content_sanitized_version';

	/**
	 * Option holding the last processed post ID of an in-progress run.
	 */
	public const CURSOR_OPTION = 'intelligence_wiki_content_backfill_cursor';

	/**
	 * Scheduled batch hook.
	 */
	public const HOOK = 'intelligence_wiki_content_backfill_batch';

	/**
	 * Transient guarding against overlapping scheduled batches.
	 */
	private const LOCK = 'intelligence_wiki_content_backfill_lock';

	/**
	 * Default rows per batch.
	 */
	public const DEFAULT_BATCH_SIZE = 100;

	/**
	 * Upper bound on rows per batch.
	 */
	public const MAX_BATCH_SIZE = 1000;

	/**
	 * Register the batch handler and the version-gated scheduler.
	 *
	 * @return void
	 */
	public static function register(): void {
		add_action( self::HOOK, array( __CLASS__, 'run_scheduled_batch' ) );
		add_action( 'init', array( __CLASS__, 'maybe_schedule' ) );
	}

	/**
	 * Whether the current backfill version has completed.
	 *
	 * @return bool
	 */
	public static function is_complete(): bool {
		return self::VERSION === (string) get_option( self::VERSION_OPTION, '' );
	}

	/**
	 * Schedule the next background batch when the backfill has not completed.
	 *
	 * @return void
	 */
	public static function maybe_schedule(): void {
		if ( self::is_complete() || false !== wp_next_scheduled( self::HOOK ) ) {
			return;
		}
		wp_schedule_single_event( time() + 30, self::HOOK );
	}

	/**
	 * Scheduled batch: process one batch from the stored cursor.
	 *
	 * @return array Batch report (see {@see run_batch()}).
	 */
	public static function run_scheduled_batch(): array {
		if ( self::is_complete() || false !== get_transient( self::LOCK ) ) {
			return array();
		}
		set_transient( self::LOCK, '1', 5 * MINUTE_IN_SECONDS );

		try {
			$cursor = (int) get_option( self::CURSOR_OPTION, 0 );
			$report = self::run_batch( self::DEFAULT_BATCH_SIZE, $cursor, false );

			if ( $report['done'] ) {
				self::mark_complete();
			} else {
				update_option( self::CURSOR_OPTION, $report['last_id'], false );
				wp_schedule_single_event( time() + 5, self::HOOK );
			}
		} finally {
			delete_transient( self::LOCK );
		}

		return $report;
	}

	/**
	 * Record the completed version and clear the cursor and pending events.
	 *
	 * @return void
	 */
	public static function mark_complete(): void {
		update_option( self::VERSION_OPTION, self::VERSION, true );
		delete_option( self::CURSOR_OPTION );
		wp_clear_scheduled_hook( self::HOOK );
	}

	/**
	 * Process one batch of wiki posts and wiki revisions after a post ID.
	 *
	 * @param int  $batch_size Rows to scan (clamped to 1..MAX_BATCH_SIZE).
	 * @param int  $after_id   Process rows with ID greater than this.
	 * @param bool $dry_run    Report changes without writing them.
	 * @return array{scanned:int,changed:int,updated:int,changed_ids:int[],last_id:int,done:bool}
	 */
	public static function run_batch( int $batch_size, int $after_id = 0, bool $dry_run = false ): array {
		global $wpdb;

		$batch_size = max( 1, min( self::MAX_BATCH_SIZE, $batch_size ) );
		$report     = array(
			'scanned'     => 0,
			'changed'     => 0,
			'updated'     => 0,
			'changed_ids' => array(),
			'last_id'     => $after_id,
			'done'        => false,
		);

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- One-time batched maintenance pass over wiki rows.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				"SELECT p.ID, p.post_content, p.post_title, p.post_excerpt FROM {$wpdb->posts} p
				LEFT JOIN {$wpdb->posts} parent ON p.post_type = 'revision' AND parent.ID = p.post_parent
				WHERE p.ID > %d AND ( p.post_type = %s OR ( p.post_type = 'revision' AND parent.post_type = %s ) )
				ORDER BY p.ID ASC
				LIMIT %d",
				$after_id,
				'wiki',
				'wiki',
				$batch_size
			)
		);
		$rows = is_array( $rows ) ? $rows : array();

		foreach ( $rows as $row ) {
			$id      = (int) $row->ID;
			$content = (string) $row->post_content;
			$title   = (string) ( $row->post_title ?? '' );
			$excerpt = (string) ( $row->post_excerpt ?? '' );

			++$report['scanned'];
			$report['last_id'] = max( $report['last_id'], $id );

			$clean_content = Intelligence_Wiki_Format::sanitize_markdown( $content );
			$clean_title   = Intelligence_Wiki_Format::sanitize_title_text( $title );
			$clean_excerpt = Intelligence_Wiki_Format::sanitize_excerpt( $excerpt );
			if ( $clean_content === $content && $clean_title === $title && $clean_excerpt === $excerpt ) {
				continue;
			}

			++$report['changed'];
			$report['changed_ids'][] = $id;
			if ( $dry_run ) {
				continue;
			}

			// Compare-and-set on the bytes just read: a concurrent edit wins
			// (and was already sanitised by the write filter).
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- Cache is cleared below.
			$updated = $wpdb->query(
				$wpdb->prepare(
					"UPDATE {$wpdb->posts} SET post_content = %s, post_title = %s, post_excerpt = %s
					WHERE ID = %d AND post_content = %s AND post_title = %s AND post_excerpt = %s",
					$clean_content,
					$clean_title,
					$clean_excerpt,
					$id,
					$content,
					$title,
					$excerpt
				)
			);
			if ( $updated ) {
				++$report['updated'];
				clean_post_cache( $id );
			}
		}

		$report['done'] = count( $rows ) < $batch_size;
		return $report;
	}

	/**
	 * Run the full pass in batches from the start.
	 *
	 * A completed non-dry run records the backfill version so the
	 * background schedule stops.
	 *
	 * @param int           $batch_size Rows per batch.
	 * @param bool          $dry_run    Report without writing.
	 * @param callable|null $on_batch   Optional callback receiving each batch report.
	 * @return array{scanned:int,changed:int,updated:int,changed_ids:int[],batches:int}
	 */
	public static function run_all( int $batch_size = self::DEFAULT_BATCH_SIZE, bool $dry_run = false, ?callable $on_batch = null ): array {
		$totals = array(
			'scanned'     => 0,
			'changed'     => 0,
			'updated'     => 0,
			'changed_ids' => array(),
			'batches'     => 0,
		);
		$cursor = 0;

		do {
			$report = self::run_batch( $batch_size, $cursor, $dry_run );
			++$totals['batches'];
			$totals['scanned']    += $report['scanned'];
			$totals['changed']    += $report['changed'];
			$totals['updated']    += $report['updated'];
			$totals['changed_ids'] = array_merge( $totals['changed_ids'], $report['changed_ids'] );
			$cursor                = $report['last_id'];
			if ( null !== $on_batch ) {
				$on_batch( $report );
			}
		} while ( ! $report['done'] );

		if ( ! $dry_run ) {
			self::mark_complete();
		}

		return $totals;
	}
}
