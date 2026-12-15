<?php
/**
 * Private wiki access gate.
 *
 * When `intelligence_wiki_visibility` is `private`, the wiki post type is
 * registered with `public => false` but stays `publicly_queryable` so that
 * WordPress keeps parsing `/wiki/...` permalinks. This class closes every
 * public-facing read path for visitors who cannot view the private wiki
 * (see Intelligence_Wiki_Public_Read_Policy::can_view_wiki()):
 *
 * - Main front-end queries that target the wiki post type (singular,
 *   archive, feed, embed, `?p=&post_type=wiki`, `?wiki=slug`) return no rows
 *   and resolve to a 404.
 * - Core REST routes for the post type (`/wp/v2/wiki`) refuse the request.
 * - Wiki posts are not oEmbed-able and are dropped from core sitemaps.
 *
 * Authorized team members get the normal wiki template, with `noindex` robots
 * and no-cache headers so a shared page cache never stores private content.
 *
 * In either visibility mode, individual pages citing source material the
 * current principal may not read (see
 * Intelligence_Wiki_Public_Read_Policy::can_read_wiki_post_sources()) are
 * dropped from front-end queries (singular views resolve to a 404), refused on
 * `/wp/v2/wiki/<id>`, and not oEmbed-able.
 *
 * @package Intelligence
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Intelligence Wiki Private Access.
 */
class Intelligence_Wiki_Private_Access {

	/**
	 * Query var flag set on main queries blocked by the gate.
	 */
	public const BLOCKED_QUERY_VAR = 'intelligence_private_wiki_blocked';

	/**
	 * Register hooks. Every callback re-checks visibility at runtime because the
	 * option and its filter can change after registration.
	 */
	public static function register(): void {
		add_action( 'pre_get_posts', array( __CLASS__, 'filter_main_query' ), 1 );
		add_filter( 'the_posts', array( __CLASS__, 'filter_restricted_posts' ), 10, 2 );
		add_action( 'wp', array( __CLASS__, 'handle_request' ), 1 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'filter_rest_dispatch' ), 10, 3 );
		add_filter( 'is_post_embeddable', array( __CLASS__, 'filter_embeddable' ), 10, 2 );
		add_filter( 'wp_sitemaps_post_types', array( __CLASS__, 'filter_sitemap_post_types' ) );
	}

	/**
	 * Whether the gate should deny the current principal.
	 */
	public static function should_block(): bool {
		return Intelligence_Wiki_Public_Read_Policy::is_private_wiki()
			&& ! Intelligence_Wiki_Public_Read_Policy::can_view_wiki();
	}

	/**
	 * Whether the current principal may view one wiki post on human surfaces.
	 *
	 * Non-wiki posts are untouched. Wiki posts citing source material the
	 * principal may not read are hidden regardless of corpus visibility.
	 *
	 * @param mixed $post Post object.
	 */
	public static function can_view_post( $post ): bool {
		if ( ! $post instanceof WP_Post || Intelligence_Wiki_Post_Type::POST_TYPE !== $post->post_type ) {
			return true;
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}

		return Intelligence_Wiki_Public_Read_Policy::can_read_wiki_post_sources( (int) $post->ID );
	}

	/**
	 * Drop wiki posts the current principal may not view from front-end and
	 * REST queries. A singular main query left empty resolves to a 404.
	 *
	 * @param mixed    $posts Queried posts.
	 * @param WP_Query $query Query.
	 * @return mixed
	 */
	public static function filter_restricted_posts( $posts, $query = null ) {
		if ( ! is_array( $posts ) || empty( $posts ) || is_admin() || ( defined( 'WP_CLI' ) && WP_CLI ) || ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) ) {
			return $posts;
		}

		$wiki_ids = array();
		foreach ( $posts as $post ) {
			if ( $post instanceof WP_Post && Intelligence_Wiki_Post_Type::POST_TYPE === $post->post_type ) {
				$wiki_ids[] = (int) $post->ID;
			}
		}
		if ( empty( $wiki_ids ) ) {
			return $posts;
		}
		if ( function_exists( 'update_meta_cache' ) ) {
			update_meta_cache( 'post', $wiki_ids );
		}

		$kept    = array();
		$dropped = 0;
		foreach ( $posts as $post ) {
			if ( ! self::can_view_post( $post ) ) {
				++$dropped;
				continue;
			}
			$kept[] = $post;
		}

		if ( 0 === $dropped ) {
			return $posts;
		}

		if ( $query instanceof WP_Query ) {
			$query->found_posts = max( 0, (int) $query->found_posts - $dropped );
			$per_page           = (int) $query->get( 'posts_per_page' );
			if ( $per_page > 0 ) {
				$query->max_num_pages = (int) ceil( $query->found_posts / $per_page );
			}
			if ( empty( $kept ) && $query->is_main_query() && $query->is_singular() ) {
				$query->set( self::BLOCKED_QUERY_VAR, true );
			}
		}

		return $kept;
	}

	/**
	 * Whether a query targets the wiki post type.
	 *
	 * @param WP_Query $query Query.
	 */
	public static function query_targets_wiki( $query ): bool {
		$post_type = $query->get( 'post_type' );
		if ( in_array( Intelligence_Wiki_Post_Type::POST_TYPE, (array) $post_type, true ) ) {
			return true;
		}

		return '' !== (string) $query->get( Intelligence_Wiki_Post_Type::POST_TYPE );
	}

	/**
	 * Empty unauthorized front-end main queries for the private wiki.
	 *
	 * @param WP_Query $query Query.
	 */
	public static function filter_main_query( $query ): void {
		if ( is_admin() || ! $query->is_main_query() || ! self::query_targets_wiki( $query ) ) {
			return;
		}

		if ( ! self::should_block() ) {
			return;
		}

		$query->set( 'post__in', array( 0 ) );
		$query->set( self::BLOCKED_QUERY_VAR, true );
	}

	/**
	 * Resolve blocked requests to a 404 and harden authorized private views.
	 *
	 * Runs on `wp` (after WP::handle_404, before template_redirect) so the
	 * response status and template are settled before any canonical redirect.
	 */
	public static function handle_request(): void {
		global $wp_query;

		if ( is_admin() || ! ( $wp_query instanceof WP_Query ) ) {
			return;
		}

		if ( $wp_query->get( self::BLOCKED_QUERY_VAR ) ) {
			$wp_query->posts      = array();
			$wp_query->post       = null;
			$wp_query->post_count = 0;
			$wp_query->set_404();
			// set_404() keeps is_feed/is_embed; render the theme 404 instead of an empty feed or embed.
			$wp_query->is_feed  = false;
			$wp_query->is_embed = false;
			status_header( 404 );
			nocache_headers();
			return;
		}

		if ( ! Intelligence_Wiki_Public_Read_Policy::is_private_wiki() || ! self::query_targets_wiki( $wp_query ) ) {
			return;
		}

		nocache_headers();
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
	}

	/**
	 * Refuse core REST routes for the private wiki post type.
	 *
	 * @param mixed           $result  Pre-dispatch result.
	 * @param WP_REST_Server  $server  Server.
	 * @param WP_REST_Request $request Request.
	 * @return mixed
	 */
	public static function filter_rest_dispatch( $result, $server, $request ) {
		if ( null !== $result ) {
			return $result;
		}

		$post_type = get_post_type_object( Intelligence_Wiki_Post_Type::POST_TYPE );
		if ( ! $post_type || empty( $post_type->show_in_rest ) ) {
			return $result;
		}

		$namespace = is_string( $post_type->rest_namespace ) && '' !== $post_type->rest_namespace ? $post_type->rest_namespace : 'wp/v2';
		$base      = is_string( $post_type->rest_base ) && '' !== $post_type->rest_base ? $post_type->rest_base : $post_type->name;
		$prefix    = '/' . trim( $namespace, '/' ) . '/' . trim( $base, '/' );
		$route     = untrailingslashit( (string) $request->get_route() );

		if ( $route !== $prefix && 0 !== strpos( $route, $prefix . '/' ) ) {
			return $result;
		}

		if ( self::should_block() ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Sorry, you are not allowed to view the wiki.', 'intelligence' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		if ( preg_match( '#^' . preg_quote( $prefix, '#' ) . '/(\d+)(?:/|$)#', $route, $matches ) && ! self::can_view_post( get_post( (int) $matches[1] ) ) ) {
			return new WP_Error(
				'rest_forbidden',
				__( 'Sorry, you are not allowed to view this wiki page.', 'intelligence' ),
				array( 'status' => rest_authorization_required_code() )
			);
		}

		return $result;
	}

	/**
	 * Disable oEmbed for private wiki posts unless the viewer may read them.
	 *
	 * @param bool  $embeddable Whether the post is embeddable.
	 * @param mixed $post       Post object passed by core.
	 */
	public static function filter_embeddable( $embeddable, $post ): bool {
		if ( $post instanceof WP_Post && Intelligence_Wiki_Post_Type::POST_TYPE === $post->post_type && ( self::should_block() || ! self::can_view_post( $post ) ) ) {
			return false;
		}

		return (bool) $embeddable;
	}

	/**
	 * Keep the private wiki out of core sitemaps, even if another filter makes
	 * the post type public again.
	 *
	 * @param mixed $post_types Sitemap post types keyed by name.
	 * @return mixed
	 */
	public static function filter_sitemap_post_types( $post_types ) {
		if ( is_array( $post_types ) && Intelligence_Wiki_Public_Read_Policy::is_private_wiki() ) {
			unset( $post_types[ Intelligence_Wiki_Post_Type::POST_TYPE ] );
		}

		return $post_types;
	}
}
