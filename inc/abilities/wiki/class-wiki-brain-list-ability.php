<?php
/**
 * Wiki Brain List Ability.
 *
 * @package Intelligence\Abilities\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Wiki_Brain_List_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-brain-list';
	public const TOOL_NAME = 'wiki_brain_list';

	protected static function config(): array {
		return array(
			'label'               => __( 'List Wiki Brains', 'intelligence' ),
			'description'         => __( 'List configured wiki brains with root article availability and archive URLs.', 'intelligence' ),
			'capability'          => Intelligence_Capabilities::read_capability(),
			// Root IDs, URLs, and article counts are not filtered per article.
			'permission_callback' => array( 'Intelligence_Wiki_Public_Read_Policy', 'can_use_full_read_ability' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'include_empty' => array(
						'type'        => 'boolean',
						'description' => 'Include configured brains whose root article does not exist yet. Default true.',
					),
					'status'        => array(
						'type'        => 'string',
						'description' => 'Post status used for root lookup and article counts. Default publish.',
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'success'     => array( 'type' => 'boolean' ),
					'archive_url' => array( 'type' => 'string' ),
					'brains'      => array( 'type' => 'array' ),
					'count'       => array( 'type' => 'integer' ),
				),
			),
			'annotations'         => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			'tool'                => array(
				'description' => 'List configured wiki brain roots and whether each root has published wiki content. Use this for navigation cards and brain discovery. Read-only.',
				'parameters'  => array(
					'include_empty' => array(
						'type'        => 'boolean',
						'description' => 'Include brains without root content yet. Default true.',
					),
					'status'        => array(
						'type'        => 'string',
						'description' => 'Optional post status filter.',
					),
				),
			),
		);
	}

	public static function execute( array $input ): array {
		$include_empty   = array_key_exists( 'include_empty', $input ) ? (bool) $input['include_empty'] : true;
		$resolved_status = Intelligence_Wiki_Helpers::resolve_query_status( $input );
		$status          = is_string( $resolved_status ) ? $resolved_status : 'any';
		static $cache    = array();
		$cache_key       = ( $include_empty ? '1' : '0' ) . ':' . $status . ':' . implode( ',', Intelligence_Wiki_Public_Read_Policy::principal_user_ids() );
		if ( isset( $cache[ $cache_key ] ) ) {
			return $cache[ $cache_key ];
		}

		$brains     = class_exists( 'Intelligence_Wiki_Brains' ) ? Intelligence_Wiki_Brains::all() : array();
		$post_index = self::wiki_post_index( $brains, $status );
		$items      = array();

		foreach ( $brains as $brain ) {
			$item = self::format_brain( $brain, $status, $post_index );
			if ( ! $include_empty && empty( $item['root_exists'] ) ) {
				continue;
			}

			$items[] = $item;
		}

		$cache[ $cache_key ] = array(
			'success'     => true,
			'archive_url' => (string) get_post_type_archive_link( 'wiki' ),
			'brains'      => $items,
			'count'       => count( $items ),
		);

		return $cache[ $cache_key ];
	}

	/**
	 * Format one configured brain for navigation surfaces.
	 *
	 * @param array  $brain      Normalized brain definition.
	 * @param string $status     Post status filter.
	 * @param array  $post_index Wiki post index keyed by root slug.
	 * @return array<string,mixed>
	 */
	private static function format_brain( array $brain, string $status, array $post_index ): array {
		$fields    = Intelligence_Wiki_Brains::public_fields( $brain );
		$root      = $fields['root'];
		$root_post = '' !== $root ? self::root_post( $root, $status, $post_index ) : null;
		$count     = isset( $post_index['counts'][ $root ] ) ? (int) $post_index['counts'][ $root ] : 0;

		return array(
			'slug'           => $fields['slug'],
			'root'           => $root,
			'display_title'  => $fields['display_title'],
			'description'    => $fields['description'],
			'agent'          => sanitize_title( (string) ( $brain['agent'] ?? '' ) ),
			'bundle_version' => $fields['bundle_version'],
			'root_exists'    => $root_post instanceof WP_Post,
			'root_id'        => $root_post instanceof WP_Post ? (int) $root_post->ID : 0,
			'root_url'       => $root_post instanceof WP_Post ? get_permalink( $root_post ) : '',
			'article_count'  => $root_post instanceof WP_Post ? $count : 0,
			'status'         => $root_post instanceof WP_Post ? 'available' : 'coming_online',
			'root_meta'      => $fields['root_meta'],
		);
	}

	/**
	 * Build a lightweight wiki post index for all configured root counts.
	 *
	 * @param array<int|string,mixed> $brains Configured brain definitions.
	 * @param string                  $status Post status filter.
	 * @return array{posts:array<string,WP_Post>,counts:array<string,int>}
	 */
	private static function wiki_post_index( array $brains, string $status ): array {
		$roots = array();
		foreach ( $brains as $brain ) {
			if ( ! is_array( $brain ) ) {
				continue;
			}

			$root = sanitize_title( (string) ( $brain['root'] ?? $brain['slug'] ?? '' ) );
			if ( '' !== $root ) {
				$roots[ $root ] = true;
			}
		}

		if ( empty( $roots ) ) {
			return array(
				'posts'  => array(),
				'counts' => array(),
			);
		}

		global $wpdb;
		if ( ! $wpdb instanceof wpdb ) {
			return self::wiki_post_index_fallback( array_keys( $roots ), $status );
		}

		if ( 'any' === $status ) {
			$query = $wpdb->prepare(
				'SELECT ID, post_parent, post_name FROM %i WHERE post_type = %s AND post_status <> %s',
				$wpdb->posts,
				'wiki',
				'trash'
			);
		} else {
			$query = $wpdb->prepare(
				'SELECT ID, post_parent, post_name FROM %i WHERE post_type = %s AND post_status = %s',
				$wpdb->posts,
				'wiki',
				$status
			);
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$rows = $wpdb->get_results( $query );
		if ( ! is_array( $rows ) ) {
			return self::wiki_post_index_fallback( array_keys( $roots ), $status );
		}

		$children = array();
		$root_ids = array();
		$hidden   = class_exists( 'Intelligence_Wiki_Private_Access' ) ? array_flip( Intelligence_Wiki_Private_Access::hidden_wiki_post_ids() ) : array();
		foreach ( $rows as $row ) {
			$id     = (int) ( $row->ID ?? 0 );
			$parent = (int) ( $row->post_parent ?? 0 );
			$name   = (string) ( $row->post_name ?? '' );

			if ( $id <= 0 || isset( $hidden[ $id ] ) ) {
				continue;
			}

			$children[ $parent ][] = $id;
			if ( 0 === $parent && isset( $roots[ $name ] ) ) {
				$root_ids[ $name ] = $id;
			}
		}

		if ( function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( array_values( $root_ids ), false, false );
		}

		$posts  = array();
		$counts = array();
		foreach ( $root_ids as $root => $root_id ) {
			$post = get_post( $root_id );
			if ( ! $post instanceof WP_Post ) {
				continue;
			}

			$posts[ $root ]  = $post;
			$counts[ $root ] = self::count_indexed_descendants( $root_id, $children );
		}

		return array(
			'posts'  => $posts,
			'counts' => $counts,
		);
	}

	/**
	 * Resolve the root wiki post for a brain.
	 *
	 * @param string $root       Root slug.
	 * @param string $status     Post status filter.
	 * @param array  $post_index Wiki post index keyed by root slug.
	 * @return WP_Post|null
	 */
	private static function root_post( string $root, string $status, array $post_index ): ?WP_Post {
		if ( isset( $post_index['posts'][ $root ] ) && $post_index['posts'][ $root ] instanceof WP_Post ) {
			return $post_index['posts'][ $root ];
		}

		$post = get_page_by_path( $root, OBJECT, 'wiki' );
		if ( ! $post instanceof WP_Post || ! Intelligence_Wiki_Public_Read_Policy::can_read_wiki_post_sources( (int) $post->ID ) ) {
			return null;
		}

		if ( 'any' !== $status && $post->post_status !== $status ) {
			return null;
		}

		return $post;
	}

	/**
	 * Count a root plus all descendants from an indexed parent map.
	 *
	 * @param int               $root_id  Root post ID.
	 * @param array<int,int[]>  $children Child post IDs keyed by parent ID.
	 * @return int
	 */
	private static function count_indexed_descendants( int $root_id, array $children ): int {
		$count = 0;
		$stack = array( $root_id );

		while ( ! empty( $stack ) ) {
			$current = (int) array_pop( $stack );
			++$count;

			foreach ( $children[ $current ] ?? array() as $child_id ) {
				$stack[] = (int) $child_id;
			}
		}

		return $count;
	}

	/**
	 * Fallback path for tests or unusual runtimes without a wpdb instance.
	 *
	 * @param string[] $roots  Root slugs.
	 * @param string   $status Post status filter.
	 * @return array{posts:array<string,WP_Post>,counts:array<string,int>}
	 */
	private static function wiki_post_index_fallback( array $roots, string $status ): array {
		$posts  = array();
		$counts = array();

		foreach ( $roots as $root ) {
			$post = get_page_by_path( $root, OBJECT, 'wiki' );
			if ( ! $post instanceof WP_Post || ! Intelligence_Wiki_Public_Read_Policy::can_read_wiki_post_sources( (int) $post->ID ) ) {
				continue;
			}

			if ( 'any' !== $status && $post->post_status !== $status ) {
				continue;
			}

			$posts[ $root ]  = $post;
			$counts[ $root ] = self::count_root_articles( $post, $status );
		}

		return array(
			'posts'  => $posts,
			'counts' => $counts,
		);
	}

	/**
	 * Count the root article plus every descendant wiki article.
	 *
	 * @param WP_Post $root_post Root post.
	 * @param string  $status    Post status filter.
	 * @return int
	 */
	private static function count_root_articles( WP_Post $root_post, string $status ): int {
		$children = get_pages(
			array(
				'post_type'   => 'wiki',
				'post_status' => $status,
				'child_of'    => (int) $root_post->ID,
				'fields'      => 'ids',
			)
		);

		return 1 + count( is_array( $children ) ? $children : array() );
	}
}
