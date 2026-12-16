<?php
/**
 * Wiki render blocks — dynamic wiki data surfaces.
 *
 * Intelligence core exposes generic server-rendered blocks that themes can use
 * inside theme-owned wiki layouts, navigation, and styling.
 *
 * Dynamic blocks (PHP-only, WordPress 7.0+ autoRegister):
 * - intelligence/wiki-tree       — Topic tree for wiki index and article contexts.
 * - intelligence/wiki-breadcrumbs — Breadcrumb data for the current wiki article.
 * - intelligence/wiki-children   — Child articles / sub-topics list.
 * - intelligence/wiki-backlinks  — "Linked from" section via DM link graph.
 * - intelligence/wiki-semantic-graph — Root-scoped semantic graph preview.
 *
 * @package Intelligence
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Wiki_Template {

	/**
	 * Maximum backlink rows rendered in the article-side panel.
	 */
	private const WIKI_BACKLINKS_LIMIT = 12;

	/**
	 * Published wiki posts grouped by parent for the current request.
	 *
	 * @var array<int,object[]>|null
	 */
	private static ?array $wiki_posts_by_parent = null;

	/**
	 * Lean root tree for index-context tree rendering.
	 *
	 * @var array|null
	 */
	private static ?array $wiki_archive_tree = null;

	/**
	 * Lean wiki hierarchy rows for tree rendering.
	 *
	 * @var array<int,array{ID:int|string,post_parent:int|string,post_name:string,post_title:string}>|null
	 */
	private static ?array $wiki_hierarchy_rows = null;

	/**
	 * Register hooks.
	 *
	 * @since 1.0.0
	 */
	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'register_blocks' ) );
	}

	/**
	 * Reset request-local render caches.
	 */
	public static function reset_render_cache(): void {
		self::$wiki_posts_by_parent = null;
		self::$wiki_archive_tree    = null;
		self::$wiki_hierarchy_rows  = null;
	}

	/**
	 * Register PHP-only dynamic blocks using WordPress 7.0 autoRegister.
	 *
	 * Each block is server-rendered with no JS build step. WordPress
	 * auto-generates editor controls from the attribute schema.
	 *
	 * @since 1.0.0
	 */
	public static function register_blocks(): void {
		register_block_type(
			'intelligence/wiki-tree',
			array(
				'title'           => __( 'Wiki Tree', 'intelligence' ),
				'attributes'      => array(
					'mode' => array(
						'type'    => 'string',
						'default' => 'summary',
					),
				),
				'render_callback' => array( __CLASS__, 'render_tree' ),
				'supports'        => array(
					'autoRegister' => true,
					'html'         => false,
					'multiple'     => false,
				),
			)
		);

		register_block_type(
			'intelligence/wiki-breadcrumbs',
			array(
				'title'           => __( 'Wiki Breadcrumbs', 'intelligence' ),
				'uses_context'    => array( 'postId', 'postType' ),
				'render_callback' => array( __CLASS__, 'render_breadcrumbs' ),
				'supports'        => array(
					'autoRegister' => true,
					'html'         => false,
					'multiple'     => false,
				),
			)
		);

		register_block_type(
			'intelligence/wiki-children',
			array(
				'title'           => __( 'Wiki Children', 'intelligence' ),
				'uses_context'    => array( 'postId', 'postType' ),
				'render_callback' => array( __CLASS__, 'render_children' ),
				'supports'        => array(
					'autoRegister' => true,
					'html'         => false,
					'multiple'     => false,
				),
			)
		);

		register_block_type(
			'intelligence/wiki-backlinks',
			array(
				'title'           => __( 'Wiki Backlinks', 'intelligence' ),
				'description'     => __( 'Shows articles that link to the current wiki article.', 'intelligence' ),
				'uses_context'    => array( 'postId', 'postType' ),
				'render_callback' => array( __CLASS__, 'render_backlinks' ),
				'supports'        => array(
					'autoRegister' => true,
					'html'         => false,
					'multiple'     => false,
				),
			)
		);

		register_block_type(
			'intelligence/wiki-semantic-graph',
			array(
				'title'           => __( 'Wiki Semantic Graph', 'intelligence' ),
				'description'     => __( 'Shows stored semantic graph connections for a wiki root.', 'intelligence' ),
				'uses_context'    => array( 'postId', 'postType' ),
				'render_callback' => array( __CLASS__, 'render_semantic_graph' ),
				'attributes'      => array(
					'root'  => array(
						'type'    => 'string',
						'default' => '',
					),
					'limit' => array(
						'type'    => 'number',
						'default' => 12,
					),
				),
				'supports'        => array(
					'autoRegister' => true,
					'html'         => false,
				),
			)
		);
	}

	// ------------------------------------------------------------------
	// Block render callbacks
	// ------------------------------------------------------------------

	/**
	 * Render the wiki topic tree.
	 *
	 * @since 1.0.0
	 *
	 * @return string HTML.
	 */
	public static function render_tree( array $attributes = array() ): string {
		if ( ! Intelligence_Wiki_Public_Read_Policy::can_view_wiki() ) {
			return '';
		}

		$current    = is_singular( 'wiki' ) ? get_post() : null;
		$current_id = ( $current instanceof WP_Post && 'wiki' === $current->post_type ) ? (int) $current->ID : 0;
		$root       = $current_id > 0 ? self::current_root_post() : null;
		$mode       = (string) ( $attributes['mode'] ?? 'summary' );
		$tree       = array();
		$count      = 0;

		if ( $root instanceof WP_Post ) {
			$root_tree = self::build_tree( (int) $root->ID );
			$root_node = $root_tree[0] ?? null;
			$tree      = is_array( $root_node ) ? ( $root_node['children'] ?? array() ) : array();
			$count     = is_array( $root_node ) ? 1 + (int) ( $root_node['child_count'] ?? 0 ) : 0;
		} else {
			$tree  = 'full' === $mode ? self::build_tree() : self::build_archive_tree();
			$count = Intelligence_Wiki_Public_Read_Policy::can_see_omitted_results() ? (int) wp_count_posts( 'wiki' )->publish : count( self::wiki_hierarchy_rows() );
		}

		if ( empty( $tree ) && ! ( $root instanceof WP_Post ) ) {
			return '<p class="wiki-empty">' . esc_html__( 'No articles yet. The wiki grows as your AI agent learns and documents knowledge.', 'intelligence' ) . '</p>';
		}

		$archive_url = (string) get_post_type_archive_link( 'wiki' );
		$tree_url    = $root instanceof WP_Post ? (string) get_permalink( $root ) : $archive_url;
		$tree_label  = $root instanceof WP_Post ? $root->post_title : __( 'Wiki', 'intelligence' );

		$html = '<div class="wiki-tree-wrap">';

		$html .= '<div class="wiki-tree-header">';
		$html .= '<a class="wiki-tree-home" href="' . esc_url( $tree_url ) . '">' . esc_html( $tree_label ) . '</a>';
		$html .= '<span class="wiki-article-count">' . esc_html( sprintf(
			/* translators: %d: number of articles */
			_n( '%d article', '%d articles', $count, 'intelligence' ),
			$count
		) ) . '</span>';
		$html .= '</div>';

		if ( ! empty( $tree ) ) {
			$html .= '<nav class="wiki-tree" role="tree" aria-label="' . esc_attr__( 'Wiki topics', 'intelligence' ) . '" data-current-id="' . (int) $current_id . '">';
			$html .= self::render_tree_html( $tree, 0, $current_id );
			$html .= '</nav>';
		}

		$html .= '</div>';

		return $html;
	}

	/**
	 * Render breadcrumb navigation for the current wiki article.
	 *
	 * @since 1.0.0
	 *
	 * @return string HTML.
	 */
	public static function render_breadcrumbs(): string {
		if ( ! Intelligence_Wiki_Public_Read_Policy::can_view_wiki() ) {
			return '';
		}

		$post = get_post();

		if ( ! $post instanceof WP_Post || 'wiki' !== $post->post_type ) {
			return '';
		}

		$ancestors   = self::get_breadcrumbs( $post );
		$archive_url = (string) get_post_type_archive_link( 'wiki' );

		if ( empty( $ancestors ) ) {
			return '<nav class="wiki-breadcrumbs" aria-label="' . esc_attr__( 'Breadcrumbs', 'intelligence' ) . '">'
				. '<a href="' . esc_url( $archive_url ) . '">' . esc_html__( 'Wiki', 'intelligence' ) . '</a>'
				. '</nav>';
		}

		$html  = '<nav class="wiki-breadcrumbs" aria-label="' . esc_attr__( 'Breadcrumbs', 'intelligence' ) . '">';
		$html .= '<a href="' . esc_url( $archive_url ) . '">' . esc_html__( 'Wiki', 'intelligence' ) . '</a>';

		foreach ( $ancestors as $ancestor ) {
			$html .= '<span class="wiki-breadcrumb-sep" aria-hidden="true">/</span>';
			$html .= '<a href="' . esc_url( get_permalink( $ancestor ) ) . '">' . esc_html( $ancestor->post_title ) . '</a>';
		}

		$html .= '</nav>';

		return $html;
	}

	/**
	 * Render child articles for the current wiki article.
	 *
	 * @since 1.0.0
	 *
	 * @return string HTML.
	 */
	public static function render_children(): string {
		if ( ! Intelligence_Wiki_Public_Read_Policy::can_view_wiki() ) {
			return '';
		}

		$post = get_post();

		if ( ! $post instanceof WP_Post || 'wiki' !== $post->post_type ) {
			return '';
		}

		$by_parent = self::wiki_posts_by_parent();
		$children  = array_slice( $by_parent[ (int) $post->ID ] ?? array(), 0, 100 );

		if ( empty( $children ) ) {
			return '';
		}

		$html  = '<div class="wiki-children">';
		$html .= '<h2>' . esc_html__( 'Topics', 'intelligence' ) . '</h2>';
		$html .= self::render_children_list( $children, $by_parent );
		$html .= '</div>';

		return $html;
	}

	/**
	 * Render backlinks — articles that link to the current article.
	 *
	 * Consumes the datamachine/get-backlinks ability which reads from
	 * Data Machine's cached internal link graph. Falls back gracefully
	 * if Data Machine is not active.
	 *
	 * NOTE: DM's current extractor scans `<a href>` tags pointing to the
	 * home host and does not see wiki `[[slug]]` syntax, so this block
	 * renders empty on wiki content today. The fix lives in Extra-Chill/
	 * data-machine#1143 (extractor + resolver filter surface on
	 * InternalLinkingAbilities): once that lands, Intelligence registers
	 * a wikilink extractor + slug resolver and this block starts
	 * populating without any change here.
	 *
	 * @since 1.0.0
	 *
	 * @return string HTML.
	 */
	public static function render_backlinks(): string {
		if ( ! Intelligence_Wiki_Public_Read_Policy::can_view_wiki() ) {
			return '';
		}

		$post = get_post();

		if ( ! $post instanceof WP_Post || 'wiki' !== $post->post_type || ! Intelligence_Runtime_Capabilities::has_data_machine() ) {
			return '';
		}

		$call = Intelligence_Ability_Invoker::invoke(
			'datamachine/get-backlinks',
			array(
				'post_id'   => $post->ID,
				'post_type' => 'wiki',
				'limit'     => self::WIKI_BACKLINKS_LIMIT,
			)
		);

		if ( ! $call['ok'] || empty( $call['result']['success'] ) || empty( $call['result']['backlinks'] ) ) {
			return '';
		}

		$result    = $call['result'];
		$backlinks = array_values( array_filter(
			array_slice( (array) $result['backlinks'], 0, self::WIKI_BACKLINKS_LIMIT ),
			static function ( $backlink ): bool {
				return is_array( $backlink ) && Intelligence_Wiki_Public_Read_Policy::can_read_wiki_result( (int) ( $backlink['source_id'] ?? 0 ) );
			}
		) );
		if ( empty( $backlinks ) ) {
			return '';
		}

		$html  = '<div class="wiki-backlinks">';
		$html .= '<h2>' . esc_html__( 'Linked from', 'intelligence' ) . '</h2>';
		$html .= '<ul class="wiki-backlinks-list">';

		foreach ( $backlinks as $backlink ) {
			$html .= '<li>';
			$html .= '<a href="' . esc_url( $backlink['permalink'] ) . '">';
			$html .= esc_html( $backlink['title'] );
			$html .= '</a>';
			if ( $backlink['link_count'] > 1 ) {
				$html .= '<span class="wiki-backlink-count">' . esc_html(
					sprintf(
						/* translators: %d: number of links from this article */
						_n( '%d link', '%d links', $backlink['link_count'], 'intelligence' ),
						$backlink['link_count']
					)
				) . '</span>';
			}
			$html .= '</li>';
		}

		$html .= '</ul>';
		$html .= '</div>';

		return $html;
	}

	/**
	 * Render a root-scoped semantic graph preview from stored graph rows.
	 *
	 * @param array $attributes Block attributes.
	 * @return string HTML.
	 */
	public static function render_semantic_graph( array $attributes = array() ): string {
		if ( ! Intelligence_Wiki_Public_Read_Policy::can_view_wiki() ) {
			return '';
		}

		$root = trim( (string) ( $attributes['root'] ?? '' ) );
		if ( '' === $root ) {
			$root = self::current_root_slug();
		}

		if ( '' === $root || ! class_exists( 'Intelligence_Wiki_Graph_Store' ) ) {
			return '';
		}

		$graph = Intelligence_Wiki_Graph_Store::visual_graph( $root, (int) ( $attributes['limit'] ?? 12 ) );
		if ( empty( $graph['success'] ) || empty( $graph['nodes'] ) ) {
			return '';
		}

		$nodes     = array_slice( (array) $graph['nodes'], 0, 12 );
		$edges     = (array) $graph['edges'];
		$positions = array();
		$count     = max( 1, count( $nodes ) );
		$radius    = 36;

		foreach ( $nodes as $index => $node ) {
			$angle                             = ( 2 * M_PI * $index / $count ) - ( M_PI / 2 );
			$positions[ (string) $node['id'] ] = array(
				'x' => 50 + ( $radius * cos( $angle ) ),
				'y' => 50 + ( $radius * sin( $angle ) ),
			);
		}

		$html  = '<section class="wiki-semantic-graph" data-root="' . esc_attr( $graph['root'] ) . '">';
		$html .= '<div class="wiki-semantic-graph-header">';
		$html .= '<h2>' . esc_html__( 'Semantic graph', 'intelligence' ) . '</h2>';
		$html .= '<span>' . esc_html( sprintf(
			/* translators: 1: node count, 2: edge count */
			__( '%1$d nodes, %2$d edges', 'intelligence' ),
			(int) $graph['counts']['nodes'],
			(int) $graph['counts']['edges']
		) ) . '</span>';
		$html .= '</div>';
		$html .= '<svg class="wiki-semantic-graph-canvas" viewBox="0 0 100 100" role="img" aria-label="' . esc_attr__( 'Stored semantic graph connections', 'intelligence' ) . '">';

		foreach ( $edges as $edge ) {
			$source = $positions[ (string) ( $edge['source'] ?? '' ) ] ?? null;
			$target = $positions[ (string) ( $edge['target'] ?? '' ) ] ?? null;
			if ( ! $source || ! $target ) {
				continue;
			}
			$html .= '<line class="wiki-semantic-graph-edge" x1="' . esc_attr( (string) round( $source['x'], 2 ) ) . '" y1="' . esc_attr( (string) round( $source['y'], 2 ) ) . '" x2="' . esc_attr( (string) round( $target['x'], 2 ) ) . '" y2="' . esc_attr( (string) round( $target['y'], 2 ) ) . '">';
			$html .= '<title>' . esc_html( (string) ( $edge['predicate'] ?? '' ) ) . '</title>';
			$html .= '</line>';
		}

		foreach ( $nodes as $node ) {
			$point = $positions[ (string) $node['id'] ];
			$html .= '<g class="wiki-semantic-graph-node">';
			$html .= '<circle cx="' . esc_attr( (string) round( $point['x'], 2 ) ) . '" cy="' . esc_attr( (string) round( $point['y'], 2 ) ) . '" r="4">';
			$html .= '<title>' . esc_html( (string) $node['label'] ) . '</title>';
			$html .= '</circle>';
			$html .= '<text x="' . esc_attr( (string) round( $point['x'], 2 ) ) . '" y="' . esc_attr( (string) round( $point['y'] + 8, 2 ) ) . '" text-anchor="middle">' . esc_html( (string) $node['label'] ) . '</text>';
			$html .= '</g>';
		}

		$html .= '</svg>';
		$html .= '<ul class="wiki-semantic-graph-edges">';
		foreach ( array_slice( $edges, 0, 8 ) as $edge ) {
			$html .= '<li>' . esc_html( (string) $edge['source'] . ' ' . (string) $edge['predicate'] . ' ' . (string) $edge['target'] ) . '</li>';
		}
		$html .= '</ul>';
		$html .= '</section>';

		return $html;
	}

	/**
	 * Recursively render a list of wiki children with their sub-topics.
	 *
	 * @param object[]          $children  Array of lean child post rows.
	 * @param array<int,array>  $by_parent Published wiki rows grouped by parent ID.
	 * @param int       $depth     Current nesting depth (max 3 to prevent runaway).
	 * @return string HTML.
	 */
	private static function render_children_list( array $children, array $by_parent, int $depth = 0 ): string {
		if ( empty( $children ) || $depth > 3 ) {
			return '';
		}

		$html = '<ul class="wiki-children-list wiki-children-depth-' . (int) $depth . '">';

		foreach ( $children as $child ) {
			$post_id = (int) ( $child->ID ?? 0 );
			if ( $post_id <= 0 ) {
				continue;
			}

			$html .= '<li>';

			$permalink = get_permalink( $post_id );
			$html     .= '<a href="' . esc_url( false === $permalink ? '' : $permalink ) . '">';
			$html     .= '<strong>' . esc_html( (string) ( $child->post_title ?? '' ) ) . '</strong>';
			if ( ! empty( $child->post_excerpt ) ) {
				$html .= '<span class="wiki-child-excerpt">' . esc_html( $child->post_excerpt ) . '</span>';
			}
			$html .= '</a>';

			$grandchildren = array_slice( $by_parent[ $post_id ] ?? array(), 0, 100 );

			if ( ! empty( $grandchildren ) ) {
				$html .= self::render_children_list( $grandchildren, $by_parent, $depth + 1 );
			}

			$html .= '</li>';
		}

		$html .= '</ul>';

		return $html;
	}

	// ------------------------------------------------------------------
	// Tree builder
	// ------------------------------------------------------------------

	/**
	 * Build the archive root list without hydrating every wiki post.
	 *
	 * The archive only needs top-level roots and descendant counts. Mirror the
	 * calendar query pattern from Data Machine Events: fetch the smallest row set
	 * needed for the first paint, then aggregate in PHP instead of transferring
	 * full post rows plus postmeta for every wiki article.
	 *
	 * @return array<int,array<string,mixed>> Root nodes with descendant counts.
	 */
	private static function build_archive_tree(): array {
		if ( null !== self::$wiki_archive_tree ) {
			return self::$wiki_archive_tree;
		}

		$rows = self::wiki_hierarchy_rows();

		if ( empty( $rows ) ) {
			self::$wiki_archive_tree = array();
			return self::$wiki_archive_tree;
		}

		$by_parent = array();
		$roots     = array();
		foreach ( $rows as $row ) {
			$post_id   = (int) $row['ID'];
			$parent_id = (int) $row['post_parent'];

			if ( ! isset( $by_parent[ $parent_id ] ) ) {
				$by_parent[ $parent_id ] = array();
			}
			$by_parent[ $parent_id ][] = $post_id;

			if ( 0 === $parent_id ) {
				$roots[] = $row;
			}
		}

		$descendant_counts = array();
		$count_descendants = function ( int $parent_id ) use ( &$count_descendants, &$descendant_counts, $by_parent ): int {
			if ( isset( $descendant_counts[ $parent_id ] ) ) {
				return $descendant_counts[ $parent_id ];
			}

			$count = 0;
			foreach ( $by_parent[ $parent_id ] ?? array() as $child_id ) {
				++$count;
				$count += $count_descendants( (int) $child_id );
			}

			$descendant_counts[ $parent_id ] = $count;
			return $count;
		};

		$registered_roots = self::registered_wiki_root_slugs();
		if ( ! empty( $registered_roots ) ) {
			$roots = array_values( array_filter(
				$roots,
				static function ( array $row ) use ( $registered_roots ): bool {
					return isset( $registered_roots[ (string) $row['post_name'] ] );
				}
			) );
		}

		self::$wiki_archive_tree = array_map(
			static function ( array $row ) use ( $count_descendants ): array {
				$slug = (string) $row['post_name'];

				return array(
					'id'          => (int) $row['ID'],
					'title'       => (string) $row['post_title'],
					'slug'        => $slug,
					'url'         => self::wiki_tree_url( array( $slug ) ),
					'child_count' => $count_descendants( (int) $row['ID'] ),
					'children'    => array(),
				);
			},
			$roots
		);

		return self::$wiki_archive_tree;
	}

	/**
	 * Build the wiki tree.
	 *
	 * @return array Nested tree structure.
	 */
	private static function build_tree( int $root_id = 0 ): array {
		$rows = self::wiki_hierarchy_rows();

		if ( empty( $rows ) ) {
			return array();
		}

		$by_parent = array();
		$by_id     = array();
		foreach ( $rows as $row ) {
			$post_id   = (int) $row['ID'];
			$parent_id = (int) $row['post_parent'];

			$by_id[ $post_id ] = $row;
			if ( ! isset( $by_parent[ $parent_id ] ) ) {
				$by_parent[ $parent_id ] = array();
			}
			$by_parent[ $parent_id ][] = $row;
		}

		$descendant_counts = array();
		$count_descendants = function ( int $parent_id ) use ( &$count_descendants, &$descendant_counts, $by_parent ): int {
			if ( isset( $descendant_counts[ $parent_id ] ) ) {
				return $descendant_counts[ $parent_id ];
			}

			if ( empty( $by_parent[ $parent_id ] ) ) {
				$descendant_counts[ $parent_id ] = 0;
				return 0;
			}

			$count = 0;
			foreach ( $by_parent[ $parent_id ] as $row ) {
				++$count;
				$count += $count_descendants( (int) $row['ID'] );
			}

			$descendant_counts[ $parent_id ] = $count;

			return $count;
		};

		$build = function ( int $parent_id, array $parent_path = array() ) use ( &$build, $by_parent, $count_descendants ): array {
			if ( empty( $by_parent[ $parent_id ] ) ) {
				return array();
			}

			$nodes = array();
			foreach ( $by_parent[ $parent_id ] as $row ) {
				$slug = (string) $row['post_name'];
				$path = array_merge( $parent_path, array( $slug ) );

				$nodes[] = array(
					'id'          => (int) $row['ID'],
					'title'       => (string) $row['post_title'],
					'slug'        => $slug,
					'url'         => self::wiki_tree_url( $path ),
					'child_count' => $count_descendants( (int) $row['ID'] ),
					'children'    => $build( (int) $row['ID'], $path ),
				);
			}

			return $nodes;
		};

		if ( $root_id > 0 ) {
			$root = $by_id[ $root_id ] ?? null;
			if ( ! is_array( $root ) ) {
				return array();
			}

			$root_slug = (string) $root['post_name'];

			return array(
				array(
					'id'          => (int) $root['ID'],
					'title'       => (string) $root['post_title'],
					'slug'        => $root_slug,
					'url'         => self::wiki_tree_url( array( $root_slug ) ),
					'child_count' => $count_descendants( (int) $root['ID'] ),
					'children'    => $build( (int) $root['ID'], array( $root_slug ) ),
				),
			);
		}

		$registered_roots = self::registered_wiki_root_slugs();
		if ( empty( $registered_roots ) ) {
			return $build( 0 );
		}

		return array_values( array_filter(
			$build( 0 ),
			static function ( array $node ) use ( $registered_roots ): bool {
				return isset( $registered_roots[ (string) $node['slug'] ] );
			}
		) );
	}

	/**
	 * Return configured wiki root slugs keyed for fast membership checks.
	 *
	 * @return array<string,bool>
	 */
	private static function registered_wiki_root_slugs(): array {
		if ( ! class_exists( 'Intelligence_Wiki_Roots' ) ) {
			return array();
		}

		$roots = Intelligence_Wiki_Roots::all();
		if ( empty( $roots ) ) {
			return array();
		}

		return array_fill_keys( array_keys( $roots ), true );
	}

	/**
	 * Build a wiki permalink from a hierarchy path.
	 *
	 * @param string[] $path Ordered wiki slugs from root to node.
	 */
	private static function wiki_tree_url( array $path ): string {
		$archive_url = (string) get_post_type_archive_link( 'wiki' );
		if ( '' === $archive_url || empty( $path ) ) {
			return '';
		}

		$encoded_path = array_map(
			static function ( string $slug ): string {
				return rawurlencode( $slug );
			},
			array_filter(
				$path,
				static function ( string $slug ): bool {
					return '' !== $slug;
				}
			)
		);

		return rtrim( $archive_url, '/' ) . '/' . implode( '/', $encoded_path ) . '/';
	}

	/**
	 * Return lean published wiki hierarchy rows for tree rendering.
	 *
	 * @return array<int,array{ID:int|string,post_parent:int|string,post_name:string,post_title:string}>
	 */
	private static function wiki_hierarchy_rows(): array {
		if ( null !== self::$wiki_hierarchy_rows ) {
			return self::$wiki_hierarchy_rows;
		}

		global $wpdb;
		if ( ! $wpdb instanceof wpdb ) {
			self::$wiki_hierarchy_rows = array();
			return self::$wiki_hierarchy_rows;
		}

		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching,WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- Tree rendering needs a lean hierarchy scan; WP_Query would hydrate all post rows and meta.
		$rows = $wpdb->get_results(
			"SELECT p.ID, p.post_parent, p.post_name, p.post_title, p.post_status, p.post_password
			FROM {$wpdb->posts} p
			WHERE p.post_type = 'wiki'
				AND p.post_status = 'publish'
				AND NOT EXISTS (
					SELECT 1
					FROM {$wpdb->postmeta} pm
					WHERE pm.post_id = p.ID
						AND pm.meta_key IN ( '_intelligence_observation', '_intelligence_observation_calendar_parent' )
						AND pm.meta_value = '1'
				)
			ORDER BY p.post_parent ASC, p.menu_order ASC, p.post_title ASC",
			ARRAY_A
		);

		// Pages the principal may not read are left out of every tree, children,
		// and count rendering, along with the subtrees beneath them.
		$rows = Intelligence_Wiki_Public_Read_Policy::filter_wiki_results( is_array( $rows ) ? $rows : array(), 'ID', 'post_status' )['items'];

		self::$wiki_hierarchy_rows = array();
		foreach ( $rows as $row ) {
			self::$wiki_hierarchy_rows[] = array(
				'ID'          => $row['ID'],
				'post_parent' => $row['post_parent'],
				'post_name'   => (string) ( $row['post_name'] ?? '' ),
				'post_title'  => (string) ( $row['post_title'] ?? '' ),
			);
		}

		return self::$wiki_hierarchy_rows;
	}

	/**
	 * Return lean published wiki rows grouped by parent ID for this request.
	 *
	 * @return array<int,object[]>
	 */
	private static function wiki_posts_by_parent(): array {
		if ( null !== self::$wiki_posts_by_parent ) {
			return self::$wiki_posts_by_parent;
		}

		$by_parent = array();
		foreach ( self::wiki_hierarchy_rows() as $row ) {
			$parent_id = ! empty( $row['post_parent'] ) ? (int) $row['post_parent'] : 0;
			if ( ! isset( $by_parent[ $parent_id ] ) ) {
				$by_parent[ $parent_id ] = array();
			}

			$by_parent[ $parent_id ][] = (object) array(
				'ID'           => (int) $row['ID'],
				'post_parent'  => $parent_id,
				'post_name'    => (string) $row['post_name'],
				'post_title'   => (string) $row['post_title'],
				'post_excerpt' => '',
			);
		}

		self::$wiki_posts_by_parent = $by_parent;

		return self::$wiki_posts_by_parent;
	}

	/**
	 * Count all nodes in a rendered tree.
	 *
	 * @param array $nodes Tree nodes.
	 */
	private static function count_tree_nodes( array $nodes ): int {
		$count = 0;
		foreach ( $nodes as $node ) {
			++$count;
			if ( ! empty( $node['children'] ) && is_array( $node['children'] ) ) {
				$count += self::count_tree_nodes( $node['children'] );
			}
		}

		return $count;
	}

	/**
	 * Resolve the current wiki page's top-level root slug.
	 */
	private static function current_root_slug(): string {
		$root = self::current_root_post();

		return $root instanceof WP_Post ? sanitize_title( (string) $root->post_name ) : '';
	}

	/**
	 * Resolve the current wiki page's top-level root post.
	 */
	private static function current_root_post(): ?WP_Post {
		if ( ! is_singular( 'wiki' ) ) {
			return null;
		}

		$post = get_post();
		if ( ! $post instanceof WP_Post || 'wiki' !== $post->post_type ) {
			return null;
		}

		$root = $post;
		$seen = array( (int) $root->ID => true );
		while ( ! empty( $root->post_parent ) ) {
			$parent = get_post( (int) $root->post_parent );
			if ( ! $parent instanceof WP_Post || isset( $seen[ (int) $parent->ID ] ) ) {
				break;
			}
			$seen[ (int) $parent->ID ] = true;
			$root                      = $parent;
		}

		return Intelligence_Wiki_Public_Read_Policy::can_read_wiki_result( (int) $root->ID, (string) $root->post_status, $root ) ? $root : null;
	}

	/**
	 * Render the tree as progressively-revealed nested lists.
	 *
	 * Each branch (a node with children) is wrapped in a <details> element so it
	 * can collapse by default past depth 0. The markup exposes current-article
	 * state for theme-owned behavior. Leaves render as plain <a> links.
	 *
	 * @param array $nodes      Tree nodes.
	 * @param int   $depth      Current depth.
	 * @param int   $current_id Current article ID (for ancestor pre-expansion).
	 * @return string HTML.
	 */
	private static function render_tree_html( array $nodes, int $depth, int $current_id = 0 ): string {
		if ( empty( $nodes ) ) {
			return '';
		}

		$html = '<ul class="wiki-tree-level wiki-tree-level-' . (int) $depth . '" role="group">';

		foreach ( $nodes as $node ) {
			$child_count   = isset( $node['child_count'] ) ? (int) $node['child_count'] : 0;
			$has_children  = ! empty( $node['children'] );
			$child_count   = $child_count > 0 ? $child_count : ( $has_children ? self::count_tree_nodes( $node['children'] ) : 0 );
			$is_current    = ( $current_id > 0 && (int) $node['id'] === $current_id );
			$has_current   = $has_children && self::contains_current( $node['children'], $current_id );
			$should_open   = ( 0 === $depth && $is_current ) || $has_current;
			$permalink     = ! empty( $node['url'] ) ? (string) $node['url'] : (string) get_permalink( $node['id'] );
			$slug          = isset( $node['slug'] ) ? (string) $node['slug'] : '';
			$item_classes  = 'wiki-tree-item';
			$item_classes .= $has_children ? ' has-children' : ' is-leaf';
			$item_classes .= $is_current ? ' is-current' : '';

			$html .= '<li class="' . esc_attr( $item_classes ) . '" role="treeitem"'
				. ' data-id="' . (int) $node['id'] . '"'
				. ' data-slug="' . esc_attr( $slug ) . '"'
				. ( $is_current ? ' aria-current="page"' : '' )
				. ( $has_children ? ' aria-expanded="' . ( $should_open ? 'true' : 'false' ) . '"' : '' )
				. '>';

			if ( $has_children ) {
				$html .= '<details class="wiki-tree-branch"' . ( $should_open ? ' open' : '' ) . '>';
				$html .= '<summary class="wiki-tree-summary">';
				$html .= '<span class="wiki-tree-chevron" aria-hidden="true"></span>';
				$html .= '<a href="' . esc_url( $permalink ) . '" class="wiki-tree-link">';
				$html .= '<span class="wiki-tree-title">' . esc_html( $node['title'] ) . '</span>';
				/* translators: %d: Number of child wiki articles. */
				$html .= '<span class="wiki-tree-count" aria-label="' . esc_attr( sprintf( _n( '%d child', '%d children', $child_count, 'intelligence' ), $child_count ) ) . '">' . (int) $child_count . '</span>';
				$html .= '</a>';
				$html .= '</summary>';
				$html .= self::render_tree_html( $node['children'], $depth + 1, $current_id );
				$html .= '</details>';
			} else {
				$html .= '<a href="' . esc_url( $permalink ) . '" class="wiki-tree-link">';
				$html .= '<span class="wiki-tree-chevron wiki-tree-chevron--leaf" aria-hidden="true"></span>';
				$html .= '<span class="wiki-tree-title">' . esc_html( $node['title'] ) . '</span>';
				if ( $child_count > 0 ) {
					/* translators: %d: Number of child wiki articles. */
					$html .= '<span class="wiki-tree-count" aria-label="' . esc_attr( sprintf( _n( '%d child', '%d children', $child_count, 'intelligence' ), $child_count ) ) . '">' . (int) $child_count . '</span>';
				}
				$html .= '</a>';
			}

			$html .= '</li>';
		}

		$html .= '</ul>';

		return $html;
	}

	/**
	 * Check whether any node in a subtree is the current article.
	 *
	 * Used to decide whether to default-expand a branch so the current
	 * article is visible in the tree on load without JS.
	 *
	 * @param array $nodes      Tree nodes.
	 * @param int   $current_id Current article ID.
	 * @return bool True if subtree contains the current article.
	 */
	private static function contains_current( array $nodes, int $current_id ): bool {
		if ( $current_id <= 0 ) {
			return false;
		}
		foreach ( $nodes as $node ) {
			if ( (int) $node['id'] === $current_id ) {
				return true;
			}
			if ( ! empty( $node['children'] ) && self::contains_current( $node['children'], $current_id ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * Get breadcrumb trail for a wiki post (ancestors, root first).
	 *
	 * @param WP_Post $post The wiki post.
	 * @return WP_Post[] Array of ancestor posts, root first.
	 */
	private static function get_breadcrumbs( WP_Post $post ): array {
		$ancestors = array();
		$current   = $post;

		while ( $current->post_parent ) {
			$parent = get_post( $current->post_parent );
			if ( ! $parent instanceof WP_Post ) {
				break;
			}
			// Ancestors the principal may not read are left out of the trail.
			if ( Intelligence_Wiki_Public_Read_Policy::can_read_wiki_result( (int) $parent->ID, (string) $parent->post_status, $parent ) ) {
				array_unshift( $ancestors, $parent );
			}
			$current = $parent;
		}

		return $ancestors;
	}
}
