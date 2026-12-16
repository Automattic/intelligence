<?php
/**
 * Keeps wiki graph rows in step with their source page's lifecycle.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Removes graph facts extracted from a wiki page once that page leaves the
 * published state, gains a password, is trashed, or is deleted.
 */
class Intelligence_Wiki_Graph_Page_Lifecycle {

	/**
	 * Register post lifecycle hooks.
	 */
	public static function register(): void {
		add_action( 'transition_post_status', array( __CLASS__, 'on_transition_post_status' ), 10, 3 );
		add_action( 'post_updated', array( __CLASS__, 'on_post_updated' ), 10, 3 );
		add_action( 'trashed_post', array( __CLASS__, 'on_page_removed' ) );
		add_action( 'before_delete_post', array( __CLASS__, 'on_page_removed' ) );
	}

	/**
	 * Prune graph rows when a published wiki page becomes non-published.
	 *
	 * @param string       $new_status New post status.
	 * @param string       $old_status Previous post status.
	 * @param WP_Post|null $post       Post object.
	 */
	public static function on_transition_post_status( $new_status, $old_status, $post ): void {
		if ( 'publish' !== (string) $old_status || 'publish' === (string) $new_status ) {
			return;
		}
		if ( ! $post instanceof \WP_Post || 'wiki' !== $post->post_type ) {
			return;
		}

		self::prune_page( (int) $post->ID );
	}

	/**
	 * Prune graph rows when a published wiki page becomes password-protected.
	 *
	 * Extraction skips password-protected pages, so facts extracted before the
	 * password was set are removed.
	 *
	 * @param int          $post_id     Post ID.
	 * @param WP_Post|null $post_after  Post after the update.
	 * @param WP_Post|null $post_before Post before the update.
	 */
	public static function on_post_updated( $post_id, $post_after, $post_before ): void {
		if ( ! $post_after instanceof \WP_Post || 'wiki' !== $post_after->post_type || '' === (string) $post_after->post_password ) {
			return;
		}
		if ( $post_before instanceof \WP_Post && '' !== (string) $post_before->post_password ) {
			return;
		}

		self::prune_page( (int) $post_id );
	}

	/**
	 * Prune graph rows when a wiki page is trashed or deleted.
	 *
	 * @param int $post_id Post ID.
	 */
	public static function on_page_removed( $post_id ): void {
		$post = function_exists( 'get_post' ) ? get_post( (int) $post_id ) : null;
		if ( ! $post instanceof \WP_Post || 'wiki' !== $post->post_type ) {
			return;
		}

		self::prune_page( (int) $post->ID );
	}

	/**
	 * Delete graph rows sourced from one page.
	 *
	 * Relations extracted from the page are deleted. Entities recorded against
	 * the page are deleted when no remaining relation references them; entities
	 * still referenced by other pages are kept, and read policy hides the
	 * page-specific details while the page is not readable.
	 *
	 * @param int $page_id Wiki post ID.
	 * @return array{relations:int,entities:int}
	 */
	public static function prune_page( int $page_id ): array {
		$pruned = array(
			'relations' => 0,
			'entities'  => 0,
		);

		if ( $page_id <= 0 || ! class_exists( 'Intelligence_Wiki_Graph_Tables' ) ) {
			return $pruned;
		}

		global $wpdb;

		Intelligence_Wiki_Graph_Tables::ensure_schema();

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$pruned['relations'] = (int) $wpdb->delete( Intelligence_Wiki_Graph_Tables::relations_table(), array( 'page_id' => $page_id ), array( '%d' ) );

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.PreparedSQL -- Table name from $wpdb->prefix, not user input.
		$entities = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT id, root_slug, canonical_id FROM ' . Intelligence_Wiki_Graph_Tables::entities_table() . ' WHERE page_id = %d',
				$page_id
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL

		foreach ( (array) $entities as $entity ) {
			if ( ! empty( Intelligence_Wiki_Graph_Reader::relation_page_ids_for_entity( (string) $entity['root_slug'], (string) $entity['canonical_id'] ) ) ) {
				continue;
			}
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$pruned['entities'] += (int) $wpdb->delete( Intelligence_Wiki_Graph_Tables::entities_table(), array( 'id' => (int) $entity['id'] ), array( '%d' ) );
		}

		return $pruned;
	}
}
