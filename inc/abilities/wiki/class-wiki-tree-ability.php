<?php
/**
 * Wiki Tree Ability — intelligence/wiki-tree
 *
 * Return the full parent/child structure of the wiki. Observations and
 * calendar parent scaffolding are hidden by default.
 *
 * @package Intelligence\Abilities\Wiki
 * @since   0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Wiki_Tree_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-tree';
	public const TOOL_NAME = 'wiki_tree';

	protected static function config(): array {
		return array(
			'label'               => __( 'Wiki Tree', 'intelligence' ),
			'description'         => __( 'Return the full wiki parent/child tree. Observations and calendar scaffolding hidden by default.', 'intelligence' ),
			'capability'          => Intelligence_Capabilities::read_capability(),
			'permission_callback' => array( 'Intelligence_Wiki_Public_Read_Policy', 'can_use_public_read_ability' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'include_observations' => array(
						'type'        => 'boolean',
						'description' => 'Include observation leaves and /observations/YYYY/MM/DD calendar scaffolding. Default false.',
					),
					'status'               => array(
						'type'        => 'string',
						'description' => 'Post status filter. Single status (publish, private, draft) or "any". Default "publish".',
					),
					'agent_id'             => array(
						'type'        => 'integer',
						'description' => 'Optional Data Machine agent ID used to scope the call to that agent\'s wiki brain root.',
					),
					'agent_slug'           => array(
						'type'        => 'string',
						'description' => 'Optional agent slug used to scope the call to that agent\'s wiki brain root.',
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'success'   => array( 'type' => 'boolean' ),
					'message'   => array( 'type' => 'string' ),
					'roots'     => array( 'type' => 'array' ),
					'tree'      => array( 'type' => 'array' ),
					'tree_text' => array( 'type' => 'string' ),
					'count'     => array( 'type' => 'integer' ),
				),
			),
			'annotations'         => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			'tool'                => array(
				'description' => 'Return the full wiki topic tree — parent/child structure of every article. Includes a nested tree and an ASCII rendering. Observations and calendar scaffolding hidden by default; set include_observations=true to include them.',
				'parameters'  => array(
					'include_observations' => array(
						'type'        => 'boolean',
						'description' => 'Include observation leaves and calendar scaffolding. Default false.',
					),
					'status'               => array(
						'type'        => 'string',
						'description' => 'Optional post status filter (publish, private, draft, any).',
					),
				),
			),
		);
	}

	public static function execute( array $input ): array {
		$include_observations = ! empty( $input['include_observations'] );
		$scoped_root          = self::scoped_wiki_brain_root( $input );
		$index                = self::get_tree_index( $input, $include_observations, $scoped_root );
		if ( null === $index ) {
			return array(
				'success' => false,
				'message' => __( "The wiki's pages couldn't be read.", 'intelligence' ),
			);
		}

		$rows_by_id            = $index['rows_by_id'];
		$children_by_parent_id = $index['children_by_parent_id'];
		$root_id               = $index['root_id'];
		$unregistered_top      = array();

		if ( '' === $scoped_root ) {
			$root_filter              = self::split_registered_root_ids( $children_by_parent_id[0] ?? array(), $rows_by_id );
			$children_by_parent_id[0] = $root_filter['registered'];
			$unregistered_top         = self::top_level_rows_for_ids( $root_filter['unregistered'], $rows_by_id );
		}

		if ( empty( $rows_by_id ) ) {
			return array(
				'success' => true,
				'message' => 'Wiki is empty.',
				'roots'   => self::tree_roots_for_scope( $scoped_root ),
				'tree'    => array(),
				'count'   => 0,
			);
		}

		$build_tree = function ( int $parent_id ) use ( &$build_tree, $children_by_parent_id, $rows_by_id ): array {
			$nodes = array();
			if ( empty( $children_by_parent_id[ $parent_id ] ) ) {
				return $nodes;
			}
			foreach ( $children_by_parent_id[ $parent_id ] as $post_id ) {
				if ( ! isset( $rows_by_id[ $post_id ] ) ) {
					continue;
				}
				$row  = $rows_by_id[ $post_id ];
				$node = array(
					'id'       => $row['id'],
					'title'    => $row['title'],
					'slug'     => $row['slug'],
					'children' => $build_tree( $row['id'] ),
				);

				if ( 0 === $parent_id && class_exists( 'Intelligence_Wiki_Roots' ) ) {
					$node['root'] = Intelligence_Wiki_Roots::get( $row['slug'] );
				}

				$nodes[] = $node;
			}
			return $nodes;
		};

		$tree = '' === $scoped_root ? $build_tree( 0 ) : self::build_scoped_tree( $root_id, $rows_by_id, $build_tree );

		$text_lines  = array();
		$render_tree = function ( array $nodes, string $prefix = '' ) use ( &$render_tree, &$text_lines ): void {
			$count = count( $nodes );
			foreach ( $nodes as $i => $node ) {
				$is_last      = ( $i === $count - 1 );
				$connector    = $is_last ? '└── ' : '├── ';
				$text_lines[] = $prefix . $connector . $node['title'];
				$child_prefix = $prefix . ( $is_last ? '    ' : '│   ' );
				if ( ! empty( $node['children'] ) ) {
					$render_tree( $node['children'], $child_prefix );
				}
			}
		};
		$render_tree( $tree );

		return array(
			'success'                => true,
			'roots'                  => self::tree_roots_for_scope( $scoped_root ),
			'tree'                   => $tree,
			'tree_text'              => implode( "\n", $text_lines ),
			'count'                  => self::count_tree_nodes( $tree ),
			'unregistered_top_level' => $unregistered_top,
		);
	}

	/**
	 * Load the minimal columns needed to render the wiki hierarchy.
	 *
	 * @param array  $input                Ability input.
	 * @param bool   $include_observations Whether observation/calendar rows should be included.
	 * @param string $scoped_root          Root slug, or an empty string for all roots.
	 * @return array|null Tree index, or null if any query failed.
	 */
	private static function get_tree_index( array $input, bool $include_observations, string $scoped_root ): ?array {
		$root_id = 0;
		if ( '' === $scoped_root ) {
			$rows = self::query_tree_rows( $input, $include_observations );
			if ( null === $rows ) {
				return null;
			}
		} else {
			$root_rows = self::query_tree_rows(
				$input,
				$include_observations,
				array( 'p.post_parent = 0', 'p.post_name = %s' ),
				array( $scoped_root ),
				'LIMIT 1'
			);
			if ( null === $root_rows ) {
				return null;
			}
			if ( empty( $root_rows ) ) {
				return array(
					'rows_by_id'            => array(),
					'children_by_parent_id' => array(),
					'root_id'               => 0,
				);
			}

			$rows       = $root_rows;
			$root_id    = self::normalize_tree_row( $root_rows[0] )['id'];
			$parent_ids = array( $root_id );
			while ( ! empty( $parent_ids ) ) {
				$placeholders = implode( ', ', array_fill( 0, count( $parent_ids ), '%d' ) );
				$children     = self::query_tree_rows(
					$input,
					$include_observations,
					array( "p.post_parent IN ({$placeholders})" ),
					$parent_ids
				);
				if ( null === $children ) {
					return null;
				}
				$rows       = array_merge( $rows, $children );
				$parent_ids = array_map(
					static fn( object $row ): int => self::normalize_tree_row( $row )['id'],
					$children
				);
			}
		}

		$rows                  = Intelligence_Wiki_Public_Read_Policy::filter_wiki_results(
			array_map( static fn( object $row ): array => self::normalize_tree_row( $row ), $rows ),
			'id',
			'status'
		)['items'];
		$rows_by_id            = array();
		$children_by_parent_id = array();
		foreach ( $rows as $normalized ) {
			unset( $normalized['post_password'] );
			$rows_by_id[ $normalized['id'] ] = $normalized;
			$parent_id                       = $normalized['parent_id'] > 0 ? $normalized['parent_id'] : 0;
			if ( ! isset( $children_by_parent_id[ $parent_id ] ) ) {
				$children_by_parent_id[ $parent_id ] = array();
			}
			$children_by_parent_id[ $parent_id ][] = $normalized['id'];
		}

		return array(
			'rows_by_id'            => $rows_by_id,
			'children_by_parent_id' => $children_by_parent_id,
			'root_id'               => $root_id,
		);
	}

	/**
	 * Normalize a projected database row into the tree index shape.
	 *
	 * The password column, when projected, is used only by the read policy and
	 * is dropped before rows are indexed.
	 *
	 * @param object $row Projected database row.
	 * @return array{id:int,parent_id:int,slug:string,title:string,status:string|null}
	 */
	private static function normalize_tree_row( object $row ): array {
		$values = get_object_vars( $row );

		$normalized = array(
			'id'        => (int) ( $values['ID'] ?? 0 ),
			'parent_id' => (int) ( $values['post_parent'] ?? 0 ),
			'slug'      => (string) ( $values['post_name'] ?? '' ),
			'title'     => (string) ( $values['post_title'] ?? '' ),
			'status'    => isset( $values['post_status'] ) ? (string) $values['post_status'] : null,
		);
		if ( array_key_exists( 'post_password', $values ) ) {
			$normalized['post_password'] = (string) $values['post_password'];
		}

		return $normalized;
	}

	/**
	 * Query lightweight wiki tree rows.
	 *
	 * @param array  $input                Ability input.
	 * @param bool   $include_observations Whether observation/calendar rows should be included.
	 * @param array  $extra_where          Additional prepared SQL fragments.
	 * @param array  $extra_params         Values for additional SQL fragments.
	 * @param string $limit_sql            Optional LIMIT fragment.
	 * @return array|null Query rows, or null if the query failed.
	 */
	private static function query_tree_rows(
		array $input,
		bool $include_observations,
		array $extra_where = array(),
		array $extra_params = array(),
		string $limit_sql = ''
	): ?array {
		global $wpdb;

		$status = Intelligence_Wiki_Helpers::resolve_query_status( $input );
		$where  = array_merge( array( 'p.post_type = %s' ), $extra_where );
		$params = array_merge( array( 'wiki' ), $extra_params );

		if ( is_array( $status ) ) {
			$placeholders = implode( ', ', array_fill( 0, count( $status ), '%s' ) );
			$where[]      = "p.post_status IN ({$placeholders})";
			$params       = array_merge( $params, array_map( 'strval', $status ) );
		} elseif ( 'any' === $status ) {
			$where[] = "p.post_status NOT IN ('trash', 'auto-draft')";
		} else {
			$where[]  = 'p.post_status = %s';
			$params[] = $status;
		}

		if ( ! $include_observations ) {
			$where[]  = "NOT EXISTS (
				SELECT 1 FROM {$wpdb->postmeta} observation_meta
				WHERE observation_meta.post_id = p.ID AND observation_meta.meta_key = %s
			)";
			$params[] = Intelligence_Wiki_Helpers::META_OBSERVATION_FLAG;
			$where[]  = "NOT EXISTS (
				SELECT 1 FROM {$wpdb->postmeta} calendar_meta
				WHERE calendar_meta.post_id = p.ID AND calendar_meta.meta_key = %s
			)";
			$params[] = Intelligence_Wiki_Helpers::META_CALENDAR_PARENT;
		}

		$sql = "SELECT p.ID, p.post_parent, p.post_name, p.post_title, p.post_status, p.post_password
			FROM {$wpdb->posts} p
			WHERE " . implode( ' AND ', $where ) . '
			ORDER BY p.menu_order ASC, p.post_title ASC ' . $limit_sql;

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Table names are $wpdb-owned; values are prepared above.
		$rows = $wpdb->get_results( $wpdb->prepare( $sql, $params ) );
		return '' === $wpdb->last_error ? $rows : null;
	}

	/**
	 * Build a tree containing only the requested scoped root subtree.
	 *
	 * @param int      $root_id    Root post ID.
	 * @param array    $rows_by_id Lightweight rows keyed by post ID.
	 * @param callable $build_tree Recursive child tree builder.
	 */
	private static function build_scoped_tree( int $root_id, array $rows_by_id, callable $build_tree ): array {
		if ( ! isset( $rows_by_id[ $root_id ] ) ) {
			return array();
		}

		$row  = $rows_by_id[ $root_id ];
		$node = array(
			'id'       => $row['id'],
			'title'    => $row['title'],
			'slug'     => $row['slug'],
			'children' => $build_tree( $root_id ),
		);

		if ( class_exists( 'Intelligence_Wiki_Roots' ) ) {
			$node['root'] = Intelligence_Wiki_Roots::get( $row['slug'] );
		}

		return array( $node );
	}

	/**
	 * Count rendered tree nodes recursively.
	 *
	 * @param array $nodes Rendered tree nodes.
	 */
	private static function count_tree_nodes( array $nodes ): int {
		$count = 0;
		foreach ( $nodes as $node ) {
			++$count;
			if ( ! empty( $node['children'] ) ) {
				$count += self::count_tree_nodes( $node['children'] );
			}
		}

		return $count;
	}

	/**
	 * Return root metadata constrained to a scoped root when present.
	 *
	 * @param string $scoped_root Current wiki-brain root, or empty for all roots.
	 */
	private static function tree_roots_for_scope( string $scoped_root ): array {
		if ( ! class_exists( 'Intelligence_Wiki_Roots' ) ) {
			return array();
		}

		if ( '' === $scoped_root ) {
			return array_values( Intelligence_Wiki_Roots::all() );
		}

		$root = Intelligence_Wiki_Roots::get( $scoped_root );
		return null === $root ? array() : array( $root );
	}

	/**
	 * Split all-root tree nodes into configured roots and organization leaks.
	 *
	 * @param int[]                         $root_ids Top-level wiki post IDs.
	 * @param array<int,array<string,mixed>> $rows_by_id Lightweight rows keyed by post ID.
	 * @return array{registered:int[],unregistered:int[]}
	 */
	private static function split_registered_root_ids( array $root_ids, array $rows_by_id ): array {
		if ( ! class_exists( 'Intelligence_Wiki_Roots' ) ) {
			return array(
				'registered'   => $root_ids,
				'unregistered' => array(),
			);
		}

		$roots = Intelligence_Wiki_Roots::all();
		if ( empty( $roots ) ) {
			return array(
				'registered'   => $root_ids,
				'unregistered' => array(),
			);
		}

		$registered   = array();
		$unregistered = array();
		foreach ( $root_ids as $post_id ) {
			$post_id = (int) $post_id;
			$slug    = (string) ( $rows_by_id[ $post_id ]['slug'] ?? '' );
			if ( isset( $roots[ $slug ] ) ) {
				$registered[] = $post_id;
			} else {
				$unregistered[] = $post_id;
			}
		}

		return array(
			'registered'   => $registered,
			'unregistered' => $unregistered,
		);
	}

	/**
	 * Format unregistered top-level rows for maintenance diagnostics.
	 *
	 * @param int[]                         $post_ids Top-level post IDs outside configured roots.
	 * @param array<int,array<string,mixed>> $rows_by_id Lightweight rows keyed by post ID.
	 * @return array<int,array{id:int,title:string,slug:string}>
	 */
	private static function top_level_rows_for_ids( array $post_ids, array $rows_by_id ): array {
		return array_values( array_filter( array_map(
			static function ( int $post_id ) use ( $rows_by_id ): array {
				$slug = (string) ( $rows_by_id[ $post_id ]['slug'] ?? '' );
				if ( '' === $slug ) {
					return array();
				}

				return array(
					'id'    => $post_id,
					'title' => (string) ( $rows_by_id[ $post_id ]['title'] ?? '' ),
					'slug'  => $slug,
				);
			},
			array_map( 'intval', $post_ids )
		),
			static fn( array $row ): bool => ! empty( $row )
		) );
	}
}
