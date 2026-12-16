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
 * published state, gains a password, is trashed, is deleted, or has its
 * content changed.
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
		add_action( 'post_updated', array( __CLASS__, 'on_page_updated' ), 10, 3 );
	}

	/**
	 * Drop a page's graph rows when its content changes.
	 *
	 * Facts extracted from the previous content no longer describe the page;
	 * the next extraction run rebuilds them from the current content.
	 *
	 * @param int          $post_id     Post ID.
	 * @param WP_Post|null $post_after  Post object after the update.
	 * @param WP_Post|null $post_before Post object before the update.
	 */
	public static function on_page_updated( $post_id, $post_after, $post_before ): void {
		if ( ! $post_after instanceof \WP_Post || ! $post_before instanceof \WP_Post || 'wiki' !== $post_after->post_type ) {
			return;
		}
		if ( (string) $post_after->post_content === (string) $post_before->post_content && (string) $post_after->post_title === (string) $post_before->post_title ) {
			return;
		}

		self::prune_page( (int) $post_id );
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
	 * Relations extracted from the page are deleted, and the label and aliases
	 * the page contributed are removed from every entity. Entities left without
	 * a contributing page are deleted when no remaining relation references
	 * them; entities still referenced elsewhere are kept with the remaining
	 * contributors' label and aliases.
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

		$like = '%' . $wpdb->esc_like( '"page_id":' . $page_id . ',' ) . '%';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.PreparedSQL -- Table name from $wpdb->prefix, not user input.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . Intelligence_Wiki_Graph_Tables::entities_table() . ' WHERE page_id = %d OR contributions LIKE %s',
				$page_id,
				$like
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL

		foreach ( (array) $rows as $row ) {
			$entity    = Intelligence_Wiki_Graph_Row_Formatter::entity( $row );
			$remaining = array_values(
				array_filter(
					(array) $entity['contributions'],
					static fn( array $contribution ): bool => (int) $contribution['page_id'] !== $page_id
				)
			);
			if ( count( $remaining ) === count( (array) $entity['contributions'] ) && (int) $entity['page_id'] !== $page_id ) {
				continue;
			}

			$sourced = array_filter( $remaining, static fn( array $contribution ): bool => (int) $contribution['page_id'] > 0 );
			if ( empty( $sourced ) && empty( Intelligence_Wiki_Graph_Reader::relation_page_ids_for_entity( (string) $entity['root'], (string) $entity['canonical_id'] ) ) ) {
				// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
				$pruned['entities'] += (int) $wpdb->delete( Intelligence_Wiki_Graph_Tables::entities_table(), array( 'id' => (int) $entity['id'] ), array( '%d' ) );
				continue;
			}

			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update(
				Intelligence_Wiki_Graph_Tables::entities_table(),
				self::entity_without_page( $entity, $remaining ),
				array( 'id' => (int) $entity['id'] )
			);
		}

		return $pruned;
	}

	/**
	 * Entity column values once one page's contribution is removed.
	 *
	 * @param array $entity    Formatted entity.
	 * @param array $remaining Remaining contributions, oldest first.
	 * @return array<string,mixed>
	 */
	private static function entity_without_page( array $entity, array $remaining ): array {
		$labels = array();
		$pages  = array();
		foreach ( $remaining as $contribution ) {
			if ( '' !== (string) $contribution['label'] ) {
				$labels[ strtolower( (string) $contribution['label'] ) ] = (string) $contribution['label'];
			}
			if ( (int) $contribution['page_id'] > 0 ) {
				$pages[] = (int) $contribution['page_id'];
			}
		}

		$label = (string) $entity['label'];
		if ( ! isset( $labels[ strtolower( $label ) ] ) ) {
			$label = empty( $labels ) ? (string) $entity['canonical_id'] : (string) end( $labels );
		}

		return array(
			'label'         => $label,
			'aliases'       => wp_json_encode( Intelligence_Wiki_Graph_Normalizer::contribution_aliases( $remaining ) ),
			'contributions' => wp_json_encode( $remaining ),
			'page_id'       => in_array( (int) $entity['page_id'], $pages, true ) ? (int) $entity['page_id'] : ( empty( $pages ) ? 0 : (int) end( $pages ) ),
		);
	}
}
