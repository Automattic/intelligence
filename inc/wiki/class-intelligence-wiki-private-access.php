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
 * - Every other post query (Query Loop blocks, widgets, `get_posts()`) gets
 *   no wiki rows, and pages that render wiki posts for authorized viewers
 *   are kept out of shared page caches.
 * - Core REST routes for the post type (`/wp/v2/wiki` and its sub-routes)
 *   refuse the request. The decision follows the route core actually
 *   dispatched to, so route spelling (letter case, trailing slashes,
 *   `?rest_route=`, embeds, batch) cannot bypass it, and REST queries drop
 *   wiki posts as a fail-closed second layer.
 * - Wiki posts are not oEmbed-able and are dropped from core sitemaps.
 * - The wiki taxonomies (wiki_category, wiki_tag; see
 *   Intelligence_Wiki_Taxonomies) follow the same gate: their REST routes are
 *   refused, their term archives resolve to a 404, their terms are left out
 *   of term queries on every read surface (term search, tag clouds and term
 *   lists, including blocks rendered over REST), and they are dropped from
 *   sitemaps.
 * - As defense in depth for sites whose wiki posts still carry core terms
 *   (before the term migration finishes, or when a filter re-adds a shared
 *   taxonomy), terms of shared taxonomies (category, post_tag) that only wiki
 *   posts use are left out of term lists, term archives, taxonomy sitemaps,
 *   and core term REST routes, and counts exclude wiki posts.
 *
 * Authorized team members get the normal wiki template, with `noindex` robots
 * and no-cache headers so a shared page cache never stores private content.
 *
 * In either visibility mode, individual pages citing source material the
 * current principal may not read (see
 * Intelligence_Wiki_Public_Read_Policy::can_read_wiki_post_sources()) are
 * dropped from front-end, admin, and REST queries (singular views resolve to a
 * 404), refused on `/wp/v2/wiki/<id>`, not oEmbed-able, never the target of a
 * canonical, 404-guess, or old-slug redirect, skipped by previous/next post
 * links and the editor link search, and their terms are not listable via
 * `?post=<id>`.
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
	 * Depth of core term REST write callbacks currently running.
	 *
	 * @var int
	 */
	private static int $term_write_depth = 0;

	/**
	 * Request-local term statistics for wiki taxonomies, keyed by term_taxonomy_id.
	 *
	 * @var array<int,array{count:int,wiki_published:int,other:int}>|null
	 */
	private static ?array $term_stats = null;

	/**
	 * Request-local wiki post IDs hidden from the current principal, keyed by user ID.
	 *
	 * @var array<int,int[]>
	 */
	private static array $hidden_post_ids = array();

	/**
	 * Register hooks. Every callback re-checks visibility at runtime because the
	 * option and its filter can change after registration.
	 */
	public static function register(): void {
		add_action( 'pre_get_posts', array( __CLASS__, 'filter_main_query' ), 1 );
		add_action( 'pre_get_posts', array( __CLASS__, 'filter_secondary_query' ), 1 );
		add_filter( 'the_posts', array( __CLASS__, 'filter_restricted_posts' ), 10, 2 );
		add_action( 'set_current_user', array( __CLASS__, 'forget_rendered_reader' ) );
		add_filter( 'wp_count_posts', array( __CLASS__, 'filter_post_counts' ), 10, 2 );
		add_action( 'wp', array( __CLASS__, 'handle_request' ), 1 );
		add_filter( 'rest_pre_dispatch', array( __CLASS__, 'filter_rest_dispatch' ), 10, 3 );
		add_filter( 'rest_request_before_callbacks', array( __CLASS__, 'enter_rest_callbacks' ), 10, 3 );
		add_filter( 'rest_request_after_callbacks', array( __CLASS__, 'leave_rest_callbacks' ), 10, 3 );
		add_filter( 'rest_dispatch_request', array( __CLASS__, 'filter_rest_dispatch_request' ), 10, 4 );
		add_filter( 'is_post_embeddable', array( __CLASS__, 'filter_embeddable' ), 10, 2 );
		add_filter( 'wp_sitemaps_post_types', array( __CLASS__, 'filter_sitemap_post_types' ) );
		add_filter( 'wp_sitemaps_taxonomies', array( __CLASS__, 'filter_sitemap_taxonomies' ) );
		add_filter( 'redirect_canonical', array( __CLASS__, 'filter_redirect_canonical' ), 10, 2 );
		add_filter( 'pre_redirect_guess_404_permalink', array( __CLASS__, 'filter_redirect_guess_404_permalink' ) );
		add_filter( 'old_slug_redirect_post_id', array( __CLASS__, 'filter_old_slug_redirect_post_id' ) );
		add_filter( 'get_previous_post_where', array( __CLASS__, 'filter_adjacent_post_where' ), 10, 5 );
		add_filter( 'get_next_post_where', array( __CLASS__, 'filter_adjacent_post_where' ), 10, 5 );
		add_filter( 'wp_link_query', array( __CLASS__, 'filter_link_query' ) );
		add_filter( 'terms_clauses', array( __CLASS__, 'filter_terms_clauses' ), 10, 3 );
		add_filter( 'get_term', array( __CLASS__, 'filter_term_count' ), 10, 2 );
	}

	/**
	 * Reset request-local caches.
	 */
	public static function reset_cache(): void {
		self::$term_stats       = null;
		self::$hidden_post_ids  = array();
		self::$term_write_depth = 0;
	}

	/**
	 * Drop the template's request-local page lists when the current user
	 * changes, because they hold what the previous reader may see.
	 */
	public static function forget_rendered_reader(): void {
		if ( class_exists( 'Intelligence_Wiki_Template' ) ) {
			Intelligence_Wiki_Template::reset_render_cache();
		}
	}

	/**
	 * Whether the read policy stands down for the current execution context:
	 * WP-CLI, cron, and Action Scheduler queue runs act as the system.
	 */
	public static function is_trusted_context(): bool {
		return ( defined( 'WP_CLI' ) && WP_CLI )
			|| ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() )
			|| ( function_exists( 'doing_action' ) && doing_action( 'action_scheduler_run_queue' ) );
	}

	/**
	 * Whether every wiki post is withheld from the current principal: the
	 * private wiki is closed to them and no filter grants public wiki data.
	 */
	public static function withholds_all_wiki_posts(): bool {
		return self::should_block() && ! Intelligence_Wiki_Public_Read_Policy::can_read_public_wiki_data();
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
	 * Whether a post is a wiki post the current principal may not view, either
	 * because the private wiki is closed to them or because of its sources.
	 *
	 * @param mixed $post Post object or ID.
	 */
	public static function is_hidden_wiki_post( $post ): bool {
		if ( is_numeric( $post ) ) {
			$post = (int) $post > 0 ? get_post( (int) $post ) : null;
		}
		if ( ! $post instanceof WP_Post || Intelligence_Wiki_Post_Type::POST_TYPE !== $post->post_type ) {
			return false;
		}

		return self::should_block() || ! self::can_view_post( $post );
	}

	/**
	 * Whether the current request is a REST request.
	 */
	private static function is_rest_request(): bool {
		if ( function_exists( 'wp_is_serving_rest_request' ) ) {
			return wp_is_serving_rest_request();
		}

		return defined( 'REST_REQUEST' ) && REST_REQUEST;
	}

	/**
	 * Drop wiki posts the current principal may not view from front-end, admin,
	 * and REST queries. A singular main query left empty resolves to a 404.
	 *
	 * Principals who cannot view the private wiki receive no wiki posts at all
	 * from any query (main or secondary, such as a Query Loop block or a
	 * widget), so a surface that reaches a wiki query without passing a route
	 * gate still fails closed.
	 *
	 * @param mixed    $posts Queried posts.
	 * @param WP_Query $query Query.
	 * @return mixed
	 */
	public static function filter_restricted_posts( $posts, $query = null ) {
		if ( ! is_array( $posts ) || empty( $posts ) || self::is_trusted_context() ) {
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

		$drop_wiki = self::withholds_all_wiki_posts();

		$kept      = array();
		$dropped   = 0;
		$kept_wiki = array();
		foreach ( $posts as $post ) {
			$is_wiki = $post instanceof WP_Post && Intelligence_Wiki_Post_Type::POST_TYPE === $post->post_type;
			if ( ( $drop_wiki && $is_wiki ) || ! self::can_view_post( $post ) ) {
				++$dropped;
				continue;
			}
			if ( $is_wiki ) {
				$kept_wiki[] = (int) $post->ID;
			}
			$kept[] = $post;
		}

		if ( ! empty( $kept_wiki ) && self::delivers_non_public_wiki( $kept_wiki ) ) {
			self::mark_response_uncacheable();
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

		if ( '' !== (string) $query->get( Intelligence_Wiki_Post_Type::POST_TYPE ) ) {
			return true;
		}

		return self::query_targets_wiki_taxonomy( $query );
	}

	/**
	 * Whether a query targets a wiki taxonomy (term archive, `?wiki_tag=`,
	 * `?taxonomy=wiki_tag&term=`, or a tax query on a wiki taxonomy).
	 *
	 * @param WP_Query $query Query.
	 */
	public static function query_targets_wiki_taxonomy( $query ): bool {
		$dedicated = self::dedicated_taxonomies();
		if ( empty( $dedicated ) ) {
			return false;
		}

		foreach ( $dedicated as $taxonomy ) {
			if ( '' !== (string) $query->get( $taxonomy ) ) {
				return true;
			}
		}

		if ( array_intersect( (array) $query->get( 'taxonomy' ), $dedicated ) ) {
			return true;
		}

		$tax_query = $query->tax_query ?? null;
		if ( is_object( $tax_query ) && ! empty( $tax_query->queried_terms ) && array_intersect( array_keys( (array) $tax_query->queried_terms ), $dedicated ) ) {
			return true;
		}

		return false;
	}

	/**
	 * Empty unauthorized front-end main queries for the private wiki.
	 *
	 * @param WP_Query $query Query.
	 */
	public static function filter_main_query( $query ): void {
		// Leave limited articles out in SQL, so totals and pages do not count them.
		if ( $query->is_main_query() && ! $query->is_singular() && ! self::is_trusted_context() ) {
			self::exclude_posts( $query, self::hidden_limited_post_ids() );
		}

		// query_targets_wiki() includes wiki taxonomy archives and term queries.
		if ( is_admin() || ! $query->is_main_query() || ! self::query_targets_wiki( $query ) ) {
			return;
		}

		if ( ! self::should_block() ) {
			// Core limits term archives to searchable post types; the private wiki is not, so name it explicitly.
			if ( '' === $query->get( 'post_type' ) && self::query_targets_wiki_taxonomy( $query ) ) {
				$query->set( 'post_type', Intelligence_Wiki_Post_Type::POST_TYPE );
			}
			return;
		}

		$query->set( 'post__in', array( 0 ) );
		$query->set( self::BLOCKED_QUERY_VAR, true );
	}

	/**
	 * Apply the wiki read policy to every non-main query that lists wiki posts
	 * (Query Loop blocks, widgets, `get_posts()` with filters suppressed).
	 *
	 * `pre_get_posts` fires even when `suppress_filters` is set, so this runs
	 * for queries that skip `the_posts`. Principals the private wiki is closed
	 * to get no wiki rows; others lose the pages whose sources they may not
	 * read. Trusted contexts (CLI, cron, queue runs) are untouched.
	 *
	 * @param mixed $query Query (WP_Query).
	 */
	public static function filter_secondary_query( $query ): void {
		if ( ! $query instanceof WP_Query || $query->is_main_query() || self::is_trusted_context() ) {
			return;
		}

		$post_type     = $query->get( 'post_type' );
		$names_wiki    = in_array( Intelligence_Wiki_Post_Type::POST_TYPE, (array) $post_type, true );
		$targets_wiki  = $names_wiki || ( '' === $post_type && self::query_targets_wiki( $query ) );
		$may_list_wiki = $targets_wiki || 'any' === $post_type;
		if ( ! $may_list_wiki ) {
			return;
		}

		/**
		 * Filters whether the wiki read policy scopes a non-main post query.
		 *
		 * @param bool     $applies Whether the policy applies. Default true.
		 * @param WP_Query $query   Query being prepared.
		 */
		if ( function_exists( 'apply_filters' ) && ! apply_filters( 'intelligence_wiki_query_read_policy_applies', true, $query ) ) {
			return;
		}

		if ( self::withholds_all_wiki_posts() ) {
			if ( ! $targets_wiki ) {
				// `any`: the_posts drops wiki rows for filtered queries; exclude the type for the rest.
				$searchable = function_exists( 'get_post_types' ) ? (array) get_post_types( array( 'exclude_from_search' => false ) ) : array();
				if ( in_array( Intelligence_Wiki_Post_Type::POST_TYPE, $searchable, true ) ) {
					$query->set( 'post_type', array_values( array_diff( array_values( $searchable ), array( Intelligence_Wiki_Post_Type::POST_TYPE ) ) ) );
				}
				return;
			}

			$remaining = $names_wiki ? array_values( array_diff( (array) $post_type, array( Intelligence_Wiki_Post_Type::POST_TYPE ) ) ) : array();
			if ( empty( $remaining ) ) {
				$query->set( 'post__in', array( 0 ) );
				return;
			}
			$query->set( 'post_type', $remaining );
			return;
		}

		self::exclude_posts( $query, self::hidden_wiki_post_ids() );
	}

	/**
	 * Leave posts out of a query.
	 *
	 * @param WP_Query $query  Query.
	 * @param int[]    $hidden Post IDs to leave out.
	 */
	private static function exclude_posts( $query, array $hidden ): void {
		if ( empty( $hidden ) ) {
			return;
		}

		$post_in = array_filter( array_map( 'intval', (array) $query->get( 'post__in' ) ) );
		if ( ! empty( $post_in ) ) {
			$kept = array_values( array_diff( $post_in, $hidden ) );
			if ( count( $kept ) !== count( $post_in ) ) {
				$query->set( 'post__in', empty( $kept ) ? array( 0 ) : $kept );
			}
			return;
		}

		$existing = array_filter( array_map( 'intval', (array) $query->get( 'post__not_in' ) ) );
		$query->set( 'post__not_in', array_values( array_unique( array_merge( $existing, $hidden ) ) ) );
	}

	/**
	 * Whether delivering these wiki posts would put content anonymous visitors
	 * may not see into a front-end response: any wiki post while the wiki is
	 * private, or a page citing restricted sources while it is public.
	 *
	 * @param int[] $post_ids Wiki post IDs being delivered.
	 */
	private static function delivers_non_public_wiki( array $post_ids ): bool {
		if ( is_admin() ) {
			return false;
		}
		if ( Intelligence_Wiki_Public_Read_Policy::is_private_wiki() ) {
			return true;
		}
		if ( ! class_exists( 'Intelligence_Wiki_Provenance' ) || ! class_exists( 'Intelligence_Access_Provenance' ) ) {
			return false;
		}

		foreach ( $post_ids as $post_id ) {
			foreach ( Intelligence_Wiki_Provenance::get_sources( (int) $post_id ) as $record ) {
				if ( Intelligence_Access_Provenance::is_restricted_visibility( $record['source_visibility'] ?? $record['visibility'] ?? '' ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Keep the current response out of shared page caches, so a page rendered
	 * for an authorized viewer (including a preview) is never stored and served
	 * to other visitors.
	 */
	public static function mark_response_uncacheable(): void {
		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true );
		}
		if ( function_exists( 'nocache_headers' ) && ! headers_sent() ) {
			nocache_headers();
		}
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

		if ( ! $wp_query->get( self::BLOCKED_QUERY_VAR ) && self::is_hidden_term_archive( $wp_query ) ) {
			$wp_query->set( self::BLOCKED_QUERY_VAR, true );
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

		self::mark_response_uncacheable();
		add_filter( 'wp_robots', 'wp_robots_no_robots' );
	}

	/**
	 * Core REST route prefix of the wiki post type (for example `/wp/v2/wiki`),
	 * or an empty string when the post type is not exposed over REST.
	 */
	private static function rest_route_prefix(): string {
		$post_type = get_post_type_object( Intelligence_Wiki_Post_Type::POST_TYPE );
		if ( ! $post_type || empty( $post_type->show_in_rest ) ) {
			return '';
		}

		$namespace = is_string( $post_type->rest_namespace ) && '' !== $post_type->rest_namespace ? $post_type->rest_namespace : 'wp/v2';
		$base      = is_string( $post_type->rest_base ) && '' !== $post_type->rest_base ? $post_type->rest_base : $post_type->name;

		return '/' . trim( $namespace, '/' ) . '/' . trim( $base, '/' );
	}

	/**
	 * Core REST route prefixes of the wiki taxonomies (for example
	 * `/wp/v2/wiki-tags`).
	 *
	 * @return string[]
	 */
	private static function taxonomy_rest_route_prefixes(): array {
		$prefixes = array();
		foreach ( self::dedicated_taxonomies() as $taxonomy ) {
			$object = function_exists( 'get_taxonomy' ) ? get_taxonomy( $taxonomy ) : false;
			if ( ! $object || empty( $object->show_in_rest ) ) {
				continue;
			}

			$namespace  = is_string( $object->rest_namespace ) && '' !== $object->rest_namespace ? $object->rest_namespace : 'wp/v2';
			$base       = is_string( $object->rest_base ) && '' !== $object->rest_base ? $object->rest_base : $object->name;
			$prefixes[] = '/' . trim( $namespace, '/' ) . '/' . trim( $base, '/' );
		}

		return $prefixes;
	}

	/**
	 * Whether a route is a wiki taxonomy REST collection or one of its sub-routes.
	 *
	 * @param string $route Route (request path or registered pattern).
	 */
	private static function route_is_wiki_taxonomy( string $route ): bool {
		foreach ( self::taxonomy_rest_route_prefixes() as $prefix ) {
			if ( self::route_is_wiki( $route, $prefix ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Whether a route is the wiki REST collection or one of its sub-routes.
	 *
	 * Core matches routes case-insensitively, so the comparison does too.
	 *
	 * @param string $route  Route (request path or registered pattern).
	 * @param string $prefix Wiki route prefix.
	 */
	private static function route_is_wiki( string $route, string $prefix ): bool {
		if ( '' === $prefix ) {
			return false;
		}

		$route  = strtolower( untrailingslashit( $route ) );
		$prefix = strtolower( $prefix );

		return $route === $prefix || 0 === strpos( $route, $prefix . '/' );
	}

	/**
	 * Error returned when the private wiki is closed to the current principal.
	 */
	private static function wiki_forbidden_error(): WP_Error {
		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to view the wiki.', 'intelligence' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Error returned when one wiki page is not readable by the current principal.
	 */
	private static function wiki_page_forbidden_error(): WP_Error {
		return new WP_Error(
			'rest_forbidden',
			__( 'Sorry, you are not allowed to view this wiki page.', 'intelligence' ),
			array( 'status' => rest_authorization_required_code() )
		);
	}

	/**
	 * Point REST parameters naming an article its reader list withholds at an ID
	 * that cannot exist, so core answers exactly as it does for a missing post.
	 *
	 * @param WP_REST_Request $request Request.
	 * @param mixed           $handler Matched handler.
	 */
	private static function mask_withheld_articles( $request, $handler ): void {
		$controller = is_array( $handler ) && isset( $handler['callback'] ) && is_array( $handler['callback'] ) ? ( $handler['callback'][0] ?? null ) : null;
		if ( self::route_is_wiki( (string) $request->get_route(), self::rest_route_prefix() ) ) {
			$keys = array( 'id', 'parent' );
		} elseif ( $controller instanceof WP_REST_Terms_Controller || $controller instanceof WP_REST_Comments_Controller ) {
			$keys = array( 'post' );
		} elseif ( $controller instanceof WP_REST_Block_Renderer_Controller ) {
			$keys = array( 'post_id' );
		} else {
			return;
		}

		foreach ( $keys as $key ) {
			$value  = $request->get_param( $key );
			$masked = array_map(
				static function ( $id ) {
					$post = is_numeric( $id ) && (int) $id > 0 ? get_post( (int) $id ) : null;
					return $post instanceof WP_Post && Intelligence_Wiki_Post_Type::POST_TYPE === $post->post_type && Intelligence_Wiki_Public_Read_Policy::withholds_article( (int) $post->ID ) ? PHP_INT_MAX : $id;
				},
				(array) $value
			);
			if ( (array) $value !== $masked ) {
				$request->set_param( $key, is_array( $value ) ? $masked : $masked[0] );
			}
		}
	}

	/**
	 * Refuse core REST routes for the private wiki post type.
	 *
	 * Early check on the requested route. The authoritative check runs on the
	 * route core matched (see filter_rest_dispatch_request()).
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

		$prefix = self::rest_route_prefix();
		$route  = untrailingslashit( (string) $request->get_route() );

		if ( self::route_is_wiki_taxonomy( $route ) && self::should_block() ) {
			return self::wiki_forbidden_error();
		}

		if ( ! self::route_is_wiki( $route, $prefix ) ) {
			return $result;
		}

		if ( self::should_block() ) {
			return self::wiki_forbidden_error();
		}

		if ( preg_match( '#^' . preg_quote( $prefix, '#' ) . '/(\d+)(?:/|$)#i', $route, $matches )
			&& ! Intelligence_Wiki_Public_Read_Policy::withholds_article( (int) $matches[1] ) // Core answers not found; see mask_withheld_articles().
			&& ! self::can_view_post( get_post( (int) $matches[1] ) ) ) {
			return self::wiki_page_forbidden_error();
		}

		return $result;
	}

	/**
	 * Enforce the wiki read policy on the route and handler core dispatched to.
	 *
	 * Runs for every matched REST request, including embedded links (`_embed`),
	 * batch requests, and internal `rest_do_request()` calls, after core has
	 * resolved the route. The registered route pattern is canonical, so request
	 * spelling cannot change the decision.
	 *
	 * @param mixed  $result  Dispatch result.
	 * @param mixed  $request Request (WP_REST_Request).
	 * @param string $route   Matched route pattern.
	 * @param mixed  $handler Matched handler.
	 * @return mixed
	 */
	public static function filter_rest_dispatch_request( $result, $request, $route = '', $handler = array() ) {
		// Enforce even when another filter already supplied a result (for example a response cache).
		if ( $result instanceof WP_Error || ! $request instanceof WP_REST_Request ) {
			return $result;
		}

		$controller = is_array( $handler ) && isset( $handler['callback'] ) && is_array( $handler['callback'] ) ? ( $handler['callback'][0] ?? null ) : null;
		$params     = (array) $request->get_url_params();

		if ( self::route_is_wiki( (string) $route, self::rest_route_prefix() ) ) {
			if ( self::should_block() ) {
				return self::wiki_forbidden_error();
			}

			$post_id = (int) ( $params['parent'] ?? $params['id'] ?? 0 );
			if ( $post_id > 0 && ! self::can_view_post( get_post( $post_id ) ) ) {
				return self::wiki_page_forbidden_error();
			}

			return $result;
		}

		if ( self::route_is_wiki_taxonomy( (string) $route ) && self::should_block() ) {
			return self::wiki_forbidden_error();
		}

		if ( ( $controller instanceof WP_REST_Terms_Controller || $controller instanceof WP_REST_Comments_Controller ) && self::request_targets_hidden_wiki_post( $request->get_param( 'post' ) ) ) {
			return self::wiki_page_forbidden_error();
		}

		if ( $controller instanceof WP_REST_Terms_Controller && isset( $params['id'] ) && self::is_read_method( $request ) && self::term_filter_active() ) {
			$term = get_term( (int) $params['id'] );
			if ( $term instanceof WP_Term && self::is_hidden_term( $term ) ) {
				return new WP_Error( 'rest_term_invalid', __( 'Term does not exist.', 'intelligence' ), array( 'status' => 404 ) );
			}
		}

		if ( $controller instanceof WP_REST_Block_Renderer_Controller ) {
			$name = strtolower( (string) ( $params['name'] ?? '' ) );
			if ( 0 === strpos( $name, 'intelligence/wiki' ) && self::should_block() ) {
				return self::wiki_forbidden_error();
			}
			if ( self::is_hidden_wiki_post( (int) $request->get_param( 'post_id' ) ) ) {
				return self::wiki_page_forbidden_error();
			}
		}

		return $result;
	}

	/**
	 * Whether a REST request uses a read method.
	 *
	 * @param mixed $request Request (WP_REST_Request).
	 */
	private static function is_read_method( $request ): bool {
		return ! $request instanceof WP_REST_Request || in_array( strtoupper( (string) $request->get_method() ), array( 'GET', 'HEAD' ), true );
	}

	/**
	 * Whether a `post` request parameter names a wiki post hidden from the principal.
	 *
	 * @param mixed $value Parameter value (ID, list of IDs, or comma-separated IDs).
	 */
	private static function request_targets_hidden_wiki_post( $value ): bool {
		if ( null === $value || '' === $value ) {
			return false;
		}

		$ids = is_array( $value ) ? $value : preg_split( '/[\s,]+/', (string) $value );
		foreach ( (array) $ids as $id ) {
			if ( is_numeric( $id ) && self::is_hidden_wiki_post( (int) $id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Mask withheld articles before core checks permissions, and track entry
	 * into core term REST write callbacks, so the duplicate checks of term
	 * writes keep seeing every term. Every other REST callback (including term
	 * reads, search, and block rendering) is filtered.
	 *
	 * @param mixed $response Response so far.
	 * @param mixed $handler  Matched handler.
	 * @param mixed $request  Request (WP_REST_Request).
	 * @return mixed
	 */
	public static function enter_rest_callbacks( $response, $handler = array(), $request = null ) {
		if ( $request instanceof WP_REST_Request && ! self::should_block() ) {
			self::mask_withheld_articles( $request, $handler );
		}

		if ( self::handler_is_terms_controller( $handler ) && ! self::is_read_method( $request ) ) {
			++self::$term_write_depth;
		}

		return $response;
	}

	/**
	 * Track exit from core term REST write callbacks.
	 *
	 * @param mixed $response Response.
	 * @param mixed $handler  Matched handler.
	 * @param mixed $request  Request (WP_REST_Request).
	 * @return mixed
	 */
	public static function leave_rest_callbacks( $response, $handler = array(), $request = null ) {
		if ( self::handler_is_terms_controller( $handler ) && ! self::is_read_method( $request ) && self::$term_write_depth > 0 ) {
			--self::$term_write_depth;
		}

		return $response;
	}

	/**
	 * Whether a REST handler belongs to the core terms controller.
	 *
	 * @param mixed $handler Matched handler.
	 */
	private static function handler_is_terms_controller( $handler ): bool {
		$controller = is_array( $handler ) && isset( $handler['callback'] ) && is_array( $handler['callback'] ) ? ( $handler['callback'][0] ?? null ) : null;

		return $controller instanceof WP_REST_Terms_Controller;
	}

	/**
	 * Do not issue a canonical redirect that resolves to a hidden wiki post.
	 *
	 * Covers `?p=`, `?page_id=`, and 404 permalink guesses, so a hidden page's
	 * URL is never revealed through a `Location` header.
	 *
	 * @param mixed $redirect_url  Redirect target.
	 * @param mixed $requested_url Requested URL.
	 * @return mixed
	 */
	public static function filter_redirect_canonical( $redirect_url, $requested_url = '' ) {
		unset( $requested_url );
		if ( ! is_string( $redirect_url ) || '' === $redirect_url ) {
			return $redirect_url;
		}

		$candidates = array();
		foreach ( array( 'p', 'page_id', 'attachment_id' ) as $var ) {
			$candidates[] = (int) get_query_var( $var );
		}
		global $wp_query;
		if ( $wp_query instanceof WP_Query && $wp_query->post instanceof WP_Post ) {
			$candidates[] = (int) $wp_query->post->ID;
		}
		if ( function_exists( 'url_to_postid' ) ) {
			$candidates[] = (int) url_to_postid( $redirect_url );
		}

		foreach ( array_unique( array_filter( $candidates ) ) as $post_id ) {
			if ( self::is_hidden_wiki_post( $post_id ) ) {
				return false;
			}
		}

		return $redirect_url;
	}

	/**
	 * Guess the 404 redirect target the way core does, leaving out wiki posts
	 * hidden from the current principal.
	 *
	 * Core's guess (redirect_guess_404_permalink()) is a direct `post_name LIKE`
	 * lookup over viewable post types that no query filter sees, so a hidden
	 * page would otherwise become the `Location` of a 404 redirect. When no
	 * wiki post is hidden, or the wiki is not a guess candidate, core runs its
	 * own guess unchanged.
	 *
	 * @param mixed $pre Short-circuit value from earlier filters.
	 * @return mixed Null to let core guess, false for no redirect, or a URL.
	 */
	public static function filter_redirect_guess_404_permalink( $pre ) {
		global $wpdb;

		if ( null !== $pre || self::is_trusted_context() || ! $wpdb instanceof wpdb ) {
			return $pre;
		}

		$name = (string) get_query_var( 'name' );
		if ( '' === $name ) {
			return $pre;
		}

		$post_types = array_filter( get_post_types( array( 'exclude_from_search' => false ) ), 'is_post_type_viewable' );
		if ( ! in_array( Intelligence_Wiki_Post_Type::POST_TYPE, $post_types, true ) ) {
			return $pre;
		}

		$exclude_wiki = self::should_block();
		$hidden       = $exclude_wiki ? array() : self::hidden_wiki_post_ids();
		if ( ! $exclude_wiki && empty( $hidden ) ) {
			return $pre;
		}
		if ( $exclude_wiki ) {
			$post_types = array_diff( $post_types, array( Intelligence_Wiki_Post_Type::POST_TYPE ) );
		}

		$statuses = array_filter( get_post_stati(), 'is_post_status_viewable' );

		/** This filter is documented in wp-includes/canonical.php */
		if ( apply_filters( 'strict_redirect_guess_404_permalink', false ) ) {
			$where = $wpdb->prepare( 'post_name = %s', $name );
		} else {
			$where = $wpdb->prepare( 'post_name LIKE %s', $wpdb->esc_like( $name ) . '%' );
		}

		$requested_type = get_query_var( 'post_type' );
		if ( $requested_type ) {
			$post_types = array_intersect( (array) $requested_type, $post_types );
		}
		if ( empty( $post_types ) ) {
			return false;
		}
		$where .= " AND post_type IN ('" . implode( "', '", array_map( 'sanitize_key', array_values( $post_types ) ) ) . "')";

		if ( get_query_var( 'year' ) ) {
			$where .= $wpdb->prepare( ' AND YEAR(post_date) = %d', get_query_var( 'year' ) );
		}
		if ( get_query_var( 'monthnum' ) ) {
			$where .= $wpdb->prepare( ' AND MONTH(post_date) = %d', get_query_var( 'monthnum' ) );
		}
		if ( get_query_var( 'day' ) ) {
			$where .= $wpdb->prepare( ' AND DAYOFMONTH(post_date) = %d', get_query_var( 'day' ) );
		}
		if ( ! empty( $hidden ) ) {
			$where .= ' AND ID NOT IN (' . implode( ',', array_map( 'intval', $hidden ) ) . ')';
		}

		$where .= " AND post_status IN ('" . implode( "', '", array_map( 'sanitize_key', array_values( $statuses ) ) ) . "')";

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Mirrors core's guess; every value is prepared, a sanitized key, or an integer.
		$post_id = (int) $wpdb->get_var( "SELECT ID FROM {$wpdb->posts} WHERE {$where}" );
		if ( $post_id <= 0 || self::is_hidden_wiki_post( $post_id ) ) {
			return false;
		}

		if ( get_query_var( 'feed' ) ) {
			return get_post_comments_feed_link( $post_id, get_query_var( 'feed' ) );
		}
		if ( get_query_var( 'page' ) > 1 ) {
			return trailingslashit( (string) get_permalink( $post_id ) ) . user_trailingslashit( get_query_var( 'page' ), 'single_paged' );
		}

		return get_permalink( $post_id );
	}

	/**
	 * Do not redirect old slugs to a hidden wiki post.
	 *
	 * @param mixed $post_id Post ID found for the old slug.
	 * @return mixed
	 */
	public static function filter_old_slug_redirect_post_id( $post_id ) {
		return ( (int) $post_id > 0 && self::is_hidden_wiki_post( (int) $post_id ) ) ? 0 : $post_id;
	}

	/**
	 * Skip hidden wiki posts in previous/next post links.
	 *
	 * @param mixed $where          WHERE clause.
	 * @param mixed $in_same_term   Whether the post must share a term.
	 * @param mixed $excluded_terms Excluded term IDs.
	 * @param mixed $taxonomy       Taxonomy.
	 * @param mixed $post           Current post.
	 * @return mixed
	 */
	public static function filter_adjacent_post_where( $where, $in_same_term = false, $excluded_terms = '', $taxonomy = '', $post = null ) {
		unset( $in_same_term, $excluded_terms, $taxonomy );
		if ( ! is_string( $where ) || ! $post instanceof WP_Post || Intelligence_Wiki_Post_Type::POST_TYPE !== $post->post_type ) {
			return $where;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return $where;
		}

		if ( self::should_block() ) {
			return $where . ' AND 1=0';
		}

		$hidden = self::hidden_wiki_post_ids();
		if ( empty( $hidden ) ) {
			return $where;
		}

		return $where . ' AND p.ID NOT IN (' . implode( ',', array_map( 'intval', $hidden ) ) . ')';
	}

	/**
	 * Wiki post IDs limited to readers the current principal is not among.
	 * Decided afresh on every call.
	 *
	 * @return int[]
	 */
	private static function hidden_limited_post_ids(): array {
		global $wpdb;

		if ( ! $wpdb instanceof wpdb ) {
			return array();
		}

		$limited = $wpdb->get_col(
			$wpdb->prepare(
				// @phpstan-ignore-next-line Core table names are interpolated; every value is a placeholder.
				"SELECT DISTINCT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = %s AND m.meta_key = %s AND m.meta_value <> ''",
				Intelligence_Wiki_Post_Type::POST_TYPE,
				Intelligence_Wiki_Public_Read_Policy::META_READERS
			)
		);

		return array_values(
			array_filter(
				array_map( 'intval', (array) $limited ),
				static fn( int $id ): bool => ! Intelligence_Wiki_Public_Read_Policy::can_read_limited_article( $id )
			)
		);
	}

	/**
	 * Leave limited articles out of wiki post counts.
	 *
	 * @param mixed  $counts Post counts keyed by status.
	 * @param string $type   Post type.
	 * @return mixed
	 */
	public static function filter_post_counts( $counts, $type = '' ) {
		if ( ! is_object( $counts ) || Intelligence_Wiki_Post_Type::POST_TYPE !== $type || self::is_trusted_context() ) {
			return $counts;
		}

		$counts = clone $counts;
		foreach ( self::hidden_limited_post_ids() as $post_id ) {
			$status = (string) get_post_status( $post_id );
			if ( isset( $counts->$status ) ) {
				$counts->$status = max( 0, (int) $counts->$status - 1 );
			}
		}

		return $counts;
	}

	/**
	 * Wiki post IDs the current principal may not read because of a reader
	 * list, or because of the sources of a published page.
	 *
	 * @return int[]
	 */
	public static function hidden_wiki_post_ids(): array {
		return array_values( array_unique( array_merge( self::hidden_source_post_ids(), self::hidden_limited_post_ids() ) ) );
	}

	/**
	 * Published wiki post IDs whose sources the current principal may not read.
	 *
	 * Only pages whose provenance mentions a restricted visibility label are
	 * candidates; each is then checked with can_view_post().
	 *
	 * @return int[]
	 */
	private static function hidden_source_post_ids(): array {
		global $wpdb;

		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( isset( self::$hidden_post_ids[ $user_id ] ) ) {
			return self::$hidden_post_ids[ $user_id ];
		}
		if ( ! $wpdb instanceof wpdb || ! class_exists( 'Intelligence_Wiki_Provenance' ) ) {
			return array();
		}

		$candidates = $wpdb->get_col(
			$wpdb->prepare(
				// @phpstan-ignore-next-line Core table names are interpolated; every value is a placeholder.
				"SELECT DISTINCT p.ID FROM {$wpdb->posts} p INNER JOIN {$wpdb->postmeta} m ON m.post_id = p.ID WHERE p.post_type = %s AND p.post_status = 'publish' AND m.meta_key = %s AND ( m.meta_value LIKE %s OR m.meta_value LIKE %s OR m.meta_value LIKE %s )",
				Intelligence_Wiki_Post_Type::POST_TYPE,
				Intelligence_Wiki_Provenance::META_PROVENANCE,
				'%private%',
				'%internal%',
				'%restricted%'
			)
		);

		$hidden = array();
		foreach ( (array) $candidates as $id ) {
			if ( ! self::can_view_post( get_post( (int) $id ) ) ) {
				$hidden[] = (int) $id;
			}
		}

		self::$hidden_post_ids[ $user_id ] = $hidden;
		return $hidden;
	}

	/**
	 * Drop hidden wiki posts from the editor link search.
	 *
	 * @param mixed $results Link query results.
	 * @return mixed
	 */
	public static function filter_link_query( $results ) {
		if ( ! is_array( $results ) ) {
			return $results;
		}

		return array_values(
			array_filter(
				$results,
				static fn( $item ): bool => ! ( is_array( $item ) && isset( $item['ID'] ) && self::is_hidden_wiki_post( (int) $item['ID'] ) )
			)
		);
	}

	/**
	 * Whether wiki term filtering applies to the current request.
	 *
	 * Applies to principals who cannot view the private wiki on every read
	 * surface: front-end term archives, widgets and taxonomy sitemaps, blocks
	 * rendered over REST (block renderer, `content.rendered`), core term REST
	 * routes, and admin term lists (tag cloud, tag search). Cron, CLI, queue
	 * runs, and core term REST writes are left alone so term writes keep
	 * seeing every term; see is_internal_term_lookup() for the lookups term
	 * writes rely on elsewhere.
	 */
	private static function term_filter_active(): bool {
		if ( self::is_trusted_context() || self::$term_write_depth > 0 ) {
			return false;
		}
		if ( class_exists( 'Intelligence_Wiki_Taxonomies' ) && Intelligence_Wiki_Taxonomies::is_migrating() ) {
			return false;
		}
		if ( ! self::should_block() ) {
			return false;
		}

		/**
		 * Filters whether wiki terms are left out of term queries for the
		 * current principal (who cannot view the private wiki).
		 *
		 * @param bool $active Whether term filtering applies. Default true.
		 */
		return ! function_exists( 'apply_filters' ) || (bool) apply_filters( 'intelligence_wiki_term_filter_active', true );
	}

	/**
	 * Whether a term query is an internal lookup that term writes rely on:
	 * the cached term hierarchy (`fields => id=>parent`, stored in an option),
	 * and, in admin and REST requests, the `get => all` lookups behind
	 * term_exists() and get_term_by() that wp_set_object_terms() and
	 * wp_insert_term() use to reuse existing terms instead of duplicating them.
	 *
	 * @param array $args Term query args.
	 */
	private static function is_internal_term_lookup( array $args ): bool {
		if ( 'id=>parent' === ( $args['fields'] ?? '' ) ) {
			return true;
		}

		return 'all' === ( $args['get'] ?? '' ) && ( is_admin() || self::is_rest_request() );
	}

	/**
	 * Taxonomies owned by the wiki.
	 *
	 * @return string[]
	 */
	private static function dedicated_taxonomies(): array {
		return class_exists( 'Intelligence_Wiki_Taxonomies' ) ? Intelligence_Wiki_Taxonomies::taxonomies() : array();
	}

	/**
	 * Taxonomies whose terms wiki posts may share with other content: the core
	 * taxonomies earlier versions registered on the wiki (until the term
	 * migration detaches them) and any other taxonomy registered on it.
	 *
	 * @return string[]
	 */
	private static function wiki_taxonomies(): array {
		$registered = function_exists( 'get_object_taxonomies' ) ? (array) get_object_taxonomies( Intelligence_Wiki_Post_Type::POST_TYPE ) : array();

		return array_values( array_diff( array_unique( array_merge( array( 'category', 'post_tag' ), $registered ) ), self::dedicated_taxonomies() ) );
	}

	/**
	 * Per-term statistics for wiki taxonomy terms assigned to any wiki post.
	 *
	 * `count` is the stored term count, `wiki_published` the number of published
	 * wiki posts counted in it, and `other` the number of non-wiki objects.
	 *
	 * @return array<int,array{count:int,wiki_published:int,other:int}>
	 */
	private static function term_stats(): array {
		global $wpdb;

		if ( null !== self::$term_stats ) {
			return self::$term_stats;
		}

		$taxonomies = self::wiki_taxonomies();
		if ( empty( $taxonomies ) || ! $wpdb instanceof wpdb ) {
			self::$term_stats = array();
			return self::$term_stats;
		}

		$placeholders = implode( ',', array_fill( 0, count( $taxonomies ), '%s' ) );
		$wiki         = Intelligence_Wiki_Post_Type::POST_TYPE;
		// phpcs:disable WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare, WordPress.DB.PreparedSQLPlaceholders.ReplacementsWrongNumber, WordPress.DB.PreparedSQL.InterpolatedNotPrepared -- table names and a generated placeholder list.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				// @phpstan-ignore-next-line Core table names and a generated placeholder list are interpolated; every value is a placeholder.
				"SELECT tt.term_taxonomy_id, tt.count,
					SUM( CASE WHEN p.post_type = %s AND p.post_status = 'publish' THEN 1 ELSE 0 END ) AS wiki_published,
					SUM( CASE WHEN p.ID IS NULL OR p.post_type <> %s THEN 1 ELSE 0 END ) AS other
				FROM {$wpdb->term_taxonomy} tt
				INNER JOIN {$wpdb->term_relationships} tr ON tr.term_taxonomy_id = tt.term_taxonomy_id
				LEFT JOIN {$wpdb->posts} p ON p.ID = tr.object_id
				WHERE tt.taxonomy IN ( {$placeholders} )
				AND tt.term_taxonomy_id IN (
					SELECT tr2.term_taxonomy_id FROM {$wpdb->term_relationships} tr2
					INNER JOIN {$wpdb->posts} p2 ON p2.ID = tr2.object_id
					WHERE p2.post_type = %s
				)
				GROUP BY tt.term_taxonomy_id, tt.count",
				array_merge( array( $wiki, $wiki ), $taxonomies, array( $wiki ) )
			)
		);
		// phpcs:enable

		$stats = array();
		foreach ( (array) $rows as $row ) {
			$row   = (array) $row;
			$tt_id = (int) $row['term_taxonomy_id'];

			$stats[ $tt_id ] = array(
				'count'          => (int) $row['count'],
				'wiki_published' => (int) $row['wiki_published'],
				'other'          => (int) $row['other'],
			);
		}

		self::$term_stats = $stats;
		return $stats;
	}

	/**
	 * Whether a term is used only by wiki posts.
	 *
	 * @param mixed $term Term.
	 */
	private static function is_hidden_term( $term ): bool {
		if ( $term instanceof WP_Term && in_array( $term->taxonomy, self::dedicated_taxonomies(), true ) ) {
			return true;
		}
		if ( ! $term instanceof WP_Term || ! in_array( $term->taxonomy, self::wiki_taxonomies(), true ) ) {
			return false;
		}

		$stats = self::term_stats()[ (int) $term->term_taxonomy_id ] ?? null;
		return null !== $stats && 0 === $stats['other'];
	}

	/**
	 * Whether the main query is an archive of a term only wiki posts use.
	 *
	 * @param mixed $query Main query (WP_Query).
	 */
	private static function is_hidden_term_archive( $query ): bool {
		if ( ! self::term_filter_active() || ! $query instanceof WP_Query || ! $query->is_main_query() || ! ( ! empty( $query->is_tax ) || ! empty( $query->is_category ) || ! empty( $query->is_tag ) ) ) {
			return false;
		}

		return self::is_hidden_term( $query->get_queried_object() );
	}

	/**
	 * Leave terms that only wiki posts use out of term queries, and terms that
	 * are non-empty only because of wiki posts out of `hide_empty` queries.
	 *
	 * @param mixed $clauses    Query clauses.
	 * @param mixed $taxonomies Queried taxonomies.
	 * @param mixed $args       Query args.
	 * @return mixed
	 */
	public static function filter_terms_clauses( $clauses, $taxonomies = array(), $args = array() ) {
		if ( ! is_array( $clauses ) || ! isset( $clauses['where'] ) || self::is_internal_term_lookup( (array) $args ) || ! self::term_filter_active() ) {
			return $clauses;
		}

		$dedicated = self::dedicated_taxonomies();
		if ( ! empty( $dedicated ) && ( empty( $taxonomies ) || array_intersect( (array) $taxonomies, $dedicated ) ) ) {
			$clauses['where'] .= " AND tt.taxonomy NOT IN ('" . implode( "','", array_map( 'sanitize_key', $dedicated ) ) . "')";
		}

		$wiki_taxonomies = self::wiki_taxonomies();
		if ( ! empty( $taxonomies ) && empty( array_intersect( (array) $taxonomies, $wiki_taxonomies ) ) ) {
			return $clauses;
		}

		$args = (array) $args;
		if ( ! empty( $args['object_ids'] ) ) {
			$object_ids = array_map( 'intval', wp_parse_id_list( $args['object_ids'] ) );
			$has_wiki   = false;
			foreach ( $object_ids as $object_id ) {
				$object = get_post( $object_id );
				if ( $object instanceof WP_Post && Intelligence_Wiki_Post_Type::POST_TYPE === $object->post_type ) {
					$has_wiki = true;
					break;
				}
			}
			if ( ! $has_wiki ) {
				return $clauses;
			}
		}

		$exclude = array();
		foreach ( self::term_stats() as $tt_id => $stats ) {
			if ( 0 === $stats['other'] || ( ! empty( $args['hide_empty'] ) && $stats['count'] - $stats['wiki_published'] <= 0 ) ) {
				$exclude[] = (int) $tt_id;
			}
		}

		if ( ! empty( $exclude ) ) {
			$clauses['where'] .= ' AND tt.term_taxonomy_id NOT IN (' . implode( ',', $exclude ) . ')';
		}

		return $clauses;
	}

	/**
	 * Report term counts without wiki posts.
	 *
	 * @param mixed  $term     Term.
	 * @param string $taxonomy Taxonomy.
	 * @return mixed
	 */
	public static function filter_term_count( $term, $taxonomy = '' ) {
		unset( $taxonomy );
		if ( ! $term instanceof WP_Term || ! self::term_filter_active() || ! in_array( $term->taxonomy, self::wiki_taxonomies(), true ) ) {
			return $term;
		}

		$stats = self::term_stats()[ (int) $term->term_taxonomy_id ] ?? null;
		if ( null !== $stats ) {
			$term->count = max( 0, $stats['count'] - $stats['wiki_published'] );
		}

		return $term;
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

	/**
	 * Keep the private wiki taxonomies out of core sitemaps, even if another
	 * filter makes them public again.
	 *
	 * @param mixed $taxonomies Sitemap taxonomies keyed by name.
	 * @return mixed
	 */
	public static function filter_sitemap_taxonomies( $taxonomies ) {
		if ( is_array( $taxonomies ) && Intelligence_Wiki_Public_Read_Policy::is_private_wiki() ) {
			foreach ( self::dedicated_taxonomies() as $taxonomy ) {
				unset( $taxonomies[ $taxonomy ] );
			}
		}

		return $taxonomies;
	}
}
