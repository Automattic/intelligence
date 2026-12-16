<?php
/**
 * Wiki Post Type registration.
 *
 * Registers a hierarchical `wiki` custom post type for personal
 * knowledge base articles. Based on the Karpathy LLM Wiki pattern —
 * structured, interlinked markdown articles that AI agents build
 * and maintain.
 *
 * Hierarchical like pages (parent/child nesting for topic trees)
 * but separate from posts and pages so it doesn't clutter the
 * standard content model.
 *
 * @package Intelligence
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Intelligence Wiki Post Type.
 *
 * @since 1.0.0
 */
class Intelligence_Wiki_Post_Type {

	/**
	 * Post type slug.
	 *
	 * @var string
	 */
	const POST_TYPE = 'wiki';

	/**
	 * Register hooks.
	 *
	 * @since 1.0.0
	 */
	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'register_post_type' ) );
	}

	/**
	 * Register the wiki post type.
	 *
	 * @since 1.0.0
	 */
	public static function register_post_type(): void {
		$labels = array(
			'name'                  => _x( 'Wiki', 'Post type general name', 'intelligence' ),
			'singular_name'         => _x( 'Article', 'Post type singular name', 'intelligence' ),
			'add_new'               => __( 'Add Article', 'intelligence' ),
			'add_new_item'          => __( 'Add New Article', 'intelligence' ),
			'edit_item'             => __( 'Edit Article', 'intelligence' ),
			'new_item'              => __( 'New Article', 'intelligence' ),
			'view_item'             => __( 'View Article', 'intelligence' ),
			'view_items'            => __( 'View Wiki', 'intelligence' ),
			'search_items'          => __( 'Search Wiki', 'intelligence' ),
			'not_found'             => __( 'No articles found.', 'intelligence' ),
			'not_found_in_trash'    => __( 'No articles found in Trash.', 'intelligence' ),
			'parent_item_colon'     => __( 'Parent Article:', 'intelligence' ),
			'all_items'             => __( 'All Articles', 'intelligence' ),
			'archives'              => __( 'Wiki Archives', 'intelligence' ),
			'attributes'            => __( 'Article Attributes', 'intelligence' ),
			'insert_into_item'      => __( 'Insert into article', 'intelligence' ),
			'uploaded_to_this_item' => __( 'Uploaded to this article', 'intelligence' ),
			'menu_name'             => _x( 'Wiki', 'Admin menu name', 'intelligence' ),
		);

		$visibility = Intelligence_Wiki_Public_Read_Policy::get_wiki_visibility();
		$is_public  = Intelligence_Wiki_Public_Read_Policy::VISIBILITY_PUBLIC === $visibility;

		/*
		 * Private visibility keeps `public` false (no sitemaps, no core search,
		 * no nav-menu picker, no public post-type listings) but stays
		 * `publicly_queryable` so WordPress still parses `/wiki/...` requests.
		 * Intelligence_Wiki_Private_Access then 404s those requests for anyone
		 * who cannot view the private wiki, while team members can read it.
		 * The admin list/editor stays available to page-capable users.
		 */

		$args = array(
			'labels'              => $labels,
			'description'         => __( 'Personal knowledge base articles maintained by AI agents.', 'intelligence' ),
			'public'              => $is_public,
			'publicly_queryable'  => true,
			'show_ui'             => true,
			'show_in_menu'        => true,
			'show_in_admin_bar'   => true,
			'hierarchical'        => true,
			'show_in_rest'        => true,
			'rest_base'           => 'wiki',
			'supports'            => array(
				'title',
				'editor',
				'author',
				'thumbnail',
				'revisions',
				'page-attributes',
				'custom-fields',
				'excerpt',
			),
			// Wiki-owned taxonomies (see Intelligence_Wiki_Taxonomies); the wiki does not share core category/post_tag.
			'taxonomies'          => class_exists( 'Intelligence_Wiki_Taxonomies' ) ? Intelligence_Wiki_Taxonomies::taxonomies() : array(),
			'menu_icon'           => 'dashicons-book-alt',
			'menu_position'       => 25,
			'has_archive'         => true,
			'rewrite'             => array(
				'slug'       => 'wiki',
				'with_front' => false,
			),
			'capability_type'     => 'page',
			'map_meta_cap'        => true,
			'delete_with_user'    => false,
			'show_in_nav_menus'   => $is_public,
			'exclude_from_search' => ! $is_public,
		);

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters wiki post type registration args.
			 *
			 * @param array  $args       Post type args passed to register_post_type().
			 * @param string $visibility Wiki corpus visibility: public or private.
			 */
			$args = (array) apply_filters( 'intelligence_wiki_post_type_args', $args, $visibility );
		}

		register_post_type( self::POST_TYPE, $args );

		if ( class_exists( 'Intelligence_Wiki_Taxonomies' ) ) {
			Intelligence_Wiki_Taxonomies::register_taxonomies();
		}
	}
}
