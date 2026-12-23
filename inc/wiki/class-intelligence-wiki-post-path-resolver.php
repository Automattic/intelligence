<?php
/**
 * WordPress-native hierarchical wiki path resolver.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Wiki_Post_Path_Resolver {

	/**
	 * Resolve a wiki post ID from an ID, slug, or slash-delimited path.
	 *
	 * @param string $identifier Slug, path, or numeric ID.
	 * @return int|\WP_Error
	 */
	public static function resolve( string $identifier ) {
		$identifier = trim( $identifier );
		if ( is_numeric( $identifier ) ) {
			$post = get_post( (int) $identifier );
			return $post instanceof \WP_Post && 'wiki' === $post->post_type && ! self::is_withheld( (int) $post->ID )
				? (int) $post->ID
				: self::not_found( $identifier );
		}

		$parts  = array_values( array_filter( array_map( 'trim', explode( '/', $identifier ) ) ) );
		$parent = 0;
		foreach ( $parts as $slug ) {
			$found = self::find( $slug, $parent );
			if ( 0 === $found || self::is_withheld( $found ) ) {
				return self::not_found( $identifier, $slug );
			}
			$parent = $found;
		}

		return 0 === $parent ? self::not_found( $identifier ) : $parent;
	}

	/**
	 * Error for a missing article, also used for one its reader list withholds.
	 *
	 * @param string $identifier Requested slug, path, or numeric ID.
	 * @param string $failed_at  Path segment that did not resolve. Default the last one.
	 */
	public static function not_found( string $identifier, string $failed_at = '' ): \WP_Error {
		$identifier = trim( $identifier );
		if ( is_numeric( $identifier ) ) {
			return new \WP_Error( 'not_found', sprintf( 'No wiki with ID %s.', $identifier ) );
		}

		$parts = array_values( array_filter( array_map( 'trim', explode( '/', $identifier ) ) ) );
		return new \WP_Error(
			'not_found',
			count( $parts ) > 1
				? sprintf( "wiki not found at path: %s (failed at '%s').", $identifier, '' !== $failed_at ? $failed_at : end( $parts ) )
				: sprintf( 'wiki not found: %s', $identifier )
		);
	}

	/**
	 * Whether an article's reader list hides it from the current principal.
	 *
	 * @param int $post_id Wiki post ID.
	 */
	public static function is_withheld( int $post_id ): bool {
		return class_exists( 'Intelligence_Wiki_Public_Read_Policy' ) && Intelligence_Wiki_Public_Read_Policy::withholds_article( $post_id );
	}

	/**
	 * Resolve or create a single wiki stub under a parent.
	 *
	 * @param string $slug Slug segment.
	 * @param int    $parent_id Parent post ID.
	 * @param string $meta_key Stub marker key.
	 * @param array  $defaults Stub defaults.
	 * @return int|\WP_Error
	 */
	public static function resolve_or_create_stub( string $slug, int $parent_id, string $meta_key, array $defaults = array() ) {
		$found = self::find( $slug, $parent_id );
		if ( 0 !== $found ) {
			return $found;
		}

		$lock_key = '_intelligence_wiki_stub_lock_' . md5( 'wiki|' . $parent_id . '|' . $slug );
		if ( ! self::acquire_lock( $lock_key ) ) {
			$found = self::find( $slug, $parent_id );
			return 0 !== $found
				? $found
				: new \WP_Error( 'stub_lock_timeout', sprintf( 'Timed out waiting to create wiki stub: %s', $slug ) );
		}

		try {
			$found = self::find( $slug, $parent_id );
			if ( 0 !== $found ) {
				return $found;
			}

			$post_data = array_merge(
				array(
					'post_type'      => 'wiki',
					'post_title'     => ucwords( str_replace( array( '-', '_' ), ' ', $slug ) ),
					'post_name'      => $slug,
					'post_parent'    => $parent_id,
					'post_status'    => 'publish',
					'post_content'   => '',
					'comment_status' => 'closed',
					'ping_status'    => 'closed',
				),
				$defaults
			);
			$new_id    = wp_insert_post( $post_data, true );
			if ( is_wp_error( $new_id ) ) {
				return $new_id;
			}

			$created = get_post( (int) $new_id );
			if ( $created instanceof \WP_Post && $created->post_name !== $slug ) {
				$found = self::find( $slug, $parent_id );
				if ( 0 !== $found ) {
					wp_delete_post( (int) $new_id, true );
					return $found;
				}
			}

			if ( '' !== $meta_key ) {
				update_post_meta( (int) $new_id, $meta_key, '1' );
			}

			return (int) $new_id;
		} finally {
			delete_option( $lock_key );
		}
	}

	/** @return int */
	private static function find( string $slug, int $parent_id ): int {
		$found = get_posts( array(
			'post_type'      => 'wiki',
			'post_status'    => 'any',
			'name'           => $slug,
			'post_parent'    => $parent_id,
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		) );
		return empty( $found ) ? 0 : (int) $found[0];
	}

	/** @return bool */
	private static function acquire_lock( string $lock_key ): bool {
		for ( $attempt = 0; $attempt < 40; $attempt++ ) {
			if ( add_option( $lock_key, (string) time(), '', false ) ) {
				return true;
			}
			$locked_at = (int) get_option( $lock_key, 0 );
			if ( $locked_at > 0 && time() - $locked_at > 30 ) {
				delete_option( $lock_key );
				continue;
			}
			usleep( 50000 );
		}
		return false;
	}
}
