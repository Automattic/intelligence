<?php
/**
 * Wiki read policy for objects related to wiki posts.
 *
 * Intelligence_Wiki_Private_Access gates the wiki post type itself. This class
 * carries the same read decision to the core objects and fields that describe
 * a wiki post from the outside, so they reveal nothing the post would not:
 *
 * - `read_post` / `read_page` (and the wiki post type's own read meta cap) are
 *   mapped to `do_not_allow` for wiki posts the current principal may not
 *   read, and for attachments and revisions of those posts. Core checks that
 *   rely on the capability (attachment details in the media modal, gallery
 *   and playlist shortcodes, dashboard and admin list tables) follow it.
 * - Attachments of unreadable wiki posts are dropped from front-end, admin
 *   and REST queries (including `/wp/v2/media`, `?parent=`, and the media
 *   modal), refused on `/wp/v2/media/<id>`, are not oEmbed-able, never a
 *   canonical redirect target, and link to `?attachment_id=` instead of a
 *   path under the wiki page. Viewers who can edit an attachment keep it.
 * - Comments on unreadable wiki posts (and their attachments) are left out
 *   of comment queries (REST list, widgets, blocks, admin lists) and comment
 *   feeds, and refused on `/wp/v2/comments/<id>`.
 * - Readable wiki pages below an unreadable ancestor do not reveal it: their
 *   permalink uses the query-string form (`?p=<id>&post_type=wiki`) instead
 *   of the ancestor path (so feeds, sitemaps, REST `link`, and archives omit
 *   the ancestor slug), REST reports `parent` as 0 and drops the `up` link,
 *   and `parent` / `parent_exclude` collection args ignore unreadable IDs.
 *   Requests for the ancestor-path URL redirect to the query-string form, so
 *   links shared earlier keep working and a correct ancestor slug answers
 *   the same way as a wrong one.
 * - Gallery and playlist shortcodes (and their media-modal previews) leave
 *   out attachments of unreadable wiki posts, including when they name
 *   attachment IDs directly.
 * - The editor's find-posts dialog leaves out unreadable wiki posts.
 * - While the private wiki is closed to the principal, user queries do not
 *   count wiki posts as published posts (`has_published_posts`, REST user
 *   lists and single-user reads).
 *
 * "Unreadable" is the shared wiki read policy: the private wiki is closed to
 * the principal (Intelligence_Wiki_Private_Access::should_block()), or
 * Intelligence_Wiki_Public_Read_Policy::can_read_wiki_result() refuses the
 * post (unpublished or password-locked for principals without non-public
 * read access, or citing source material the principal may not read).
 *
 * @package Intelligence
 * @since 1.1.5
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Intelligence Wiki Related Access.
 */
class Intelligence_Wiki_Related_Access {

	/**
	 * Whether a read-cap decision is being computed (re-entrant checks defer to core).
	 *
	 * @var bool
	 */
	private static bool $mapping = false;

	/**
	 * Whether the post count filter is recounting (re-entrant counts pass through).
	 *
	 * @var bool
	 */
	private static bool $counting = false;

	/**
	 * Register hooks. Every callback re-checks the policy at runtime.
	 */
	public static function register(): void {
		add_filter( 'map_meta_cap', array( __CLASS__, 'filter_map_meta_cap' ), 10, 4 );
		add_filter( 'the_posts', array( __CLASS__, 'filter_related_posts' ), 11, 2 );
		add_action( 'pre_get_posts', array( __CLASS__, 'filter_attachment_query' ), 1 );
		add_filter( 'is_post_embeddable', array( __CLASS__, 'filter_embeddable' ), 11, 2 );
		add_filter( 'redirect_canonical', array( __CLASS__, 'filter_redirect_canonical' ), 11, 2 );
		add_filter( 'attachment_link', array( __CLASS__, 'filter_attachment_link' ), 10, 2 );
		add_filter( 'post_type_link', array( __CLASS__, 'filter_post_type_link' ), 10, 4 );
		add_action( 'template_redirect', array( __CLASS__, 'redirect_hidden_ancestor_path' ), 9 );
		add_filter( 'rest_dispatch_request', array( __CLASS__, 'filter_rest_dispatch_request' ), 11, 4 );
		add_filter( 'rest_prepare_' . Intelligence_Wiki_Post_Type::POST_TYPE, array( __CLASS__, 'filter_rest_prepare_wiki' ), 10, 2 );
		add_filter( 'rest_' . Intelligence_Wiki_Post_Type::POST_TYPE . '_query', array( __CLASS__, 'filter_rest_wiki_query' ), 10, 2 );
		add_filter( 'comments_clauses', array( __CLASS__, 'filter_comments_clauses' ), 10, 2 );
		add_filter( 'comment_feed_where', array( __CLASS__, 'filter_comment_feed_where' ), 10, 2 );
		add_action( 'wp_ajax_find_posts', array( __CLASS__, 'scope_find_posts' ), 0 );
		add_action( 'pre_get_users', array( __CLASS__, 'filter_user_query' ) );
		add_filter( 'get_usernumposts', array( __CLASS__, 'filter_user_post_count' ), 10, 4 );
	}

	/**
	 * Whether the policy is bypassed for the current execution context.
	 */
	private static function is_trusted_context(): bool {
		return Intelligence_Wiki_Private_Access::is_trusted_context();
	}

	/**
	 * Whether the current principal may read a wiki post.
	 *
	 * Non-wiki posts are left to core and return true.
	 *
	 * @param mixed $post Post object or ID.
	 */
	public static function can_read_wiki_post( $post ): bool {
		if ( is_numeric( $post ) ) {
			$post = (int) $post > 0 ? get_post( (int) $post ) : null;
		}
		if ( ! $post instanceof WP_Post || Intelligence_Wiki_Post_Type::POST_TYPE !== $post->post_type || self::is_trusted_context() ) {
			return true;
		}
		if ( Intelligence_Wiki_Private_Access::should_block() ) {
			return false;
		}

		return Intelligence_Wiki_Public_Read_Policy::can_read_wiki_result( (int) $post->ID, (string) $post->post_status, $post );
	}

	/**
	 * The wiki post whose read policy governs a post: the post itself, or the
	 * wiki parent of an attachment or revision. Null when no wiki post applies.
	 *
	 * @param mixed $post Post object or ID.
	 */
	public static function governing_wiki_post( $post ): ?WP_Post {
		if ( is_numeric( $post ) ) {
			$post = (int) $post > 0 ? get_post( (int) $post ) : null;
		}
		if ( ! $post instanceof WP_Post ) {
			return null;
		}
		if ( in_array( $post->post_type, array( 'attachment', 'revision' ), true ) && (int) $post->post_parent > 0 && (int) $post->post_parent !== (int) $post->ID ) {
			$post = get_post( (int) $post->post_parent );
		}

		return $post instanceof WP_Post && Intelligence_Wiki_Post_Type::POST_TYPE === $post->post_type ? $post : null;
	}

	/**
	 * Whether a post (wiki post, or attachment or revision of one) is hidden
	 * from the current principal by the wiki read policy.
	 *
	 * @param mixed $post Post object or ID.
	 */
	public static function is_hidden( $post ): bool {
		$wiki = self::governing_wiki_post( $post );

		return null !== $wiki && ! self::can_read_wiki_post( $wiki );
	}

	/**
	 * Whether an attachment is hidden from the current principal because of
	 * its wiki parent. Viewers who can edit the attachment keep it.
	 *
	 * @param mixed $post Post object or ID.
	 */
	private static function is_hidden_attachment( $post ): bool {
		if ( is_numeric( $post ) ) {
			$post = (int) $post > 0 ? get_post( (int) $post ) : null;
		}
		if ( ! $post instanceof WP_Post || 'attachment' !== $post->post_type || ! self::is_hidden( $post ) ) {
			return false;
		}

		return ! current_user_can( 'edit_post', (int) $post->ID );
	}

	/**
	 * Map read caps on unreadable wiki posts (and their attachments and
	 * revisions) to `do_not_allow` for the current principal. A reader list
	 * also closes edit and delete caps, for every user it leaves out.
	 *
	 * Other checks for other users (for example `user_can()` in notifications) are
	 * left to core because the read policy is evaluated for the current
	 * principal. Principals who can edit the wiki post keep read access.
	 *
	 * @param mixed  $caps    Primitive caps.
	 * @param string $cap     Meta cap being checked.
	 * @param int    $user_id User ID.
	 * @param array  $args    Cap arguments (post ID first).
	 * @return mixed
	 */
	public static function filter_map_meta_cap( $caps, $cap = '', $user_id = 0, $args = array() ) {
		if ( ! is_array( $caps ) || empty( $args[0] ) || ! is_numeric( $args[0] ) ) {
			return $caps;
		}
		if ( in_array( $cap, array_merge( self::read_caps(), array( 'edit_post', 'edit_page', 'delete_post', 'delete_page' ) ), true ) ) {
			// A reader list binds editors too, and can be decided for any user.
			$wiki = self::governing_wiki_post( (int) $args[0] );
			if ( null !== $wiki && ( (int) get_current_user_id() === (int) $user_id
				? Intelligence_Wiki_Public_Read_Policy::withholds_article( (int) $wiki->ID )
				: ! Intelligence_Wiki_Public_Read_Policy::can_read_limited_article( (int) $wiki->ID, (int) $user_id ) ) ) {
				return array( 'do_not_allow' );
			}
		}
		if ( self::$mapping || ! in_array( $cap, self::read_caps(), true ) ) {
			return $caps;
		}
		if ( (int) get_current_user_id() !== (int) $user_id ) {
			return $caps;
		}

		self::$mapping = true;
		try {
			$wiki   = self::governing_wiki_post( (int) $args[0] );
			$hidden = null !== $wiki && ! self::can_read_wiki_post( $wiki ) && ! current_user_can( 'edit_post', (int) $wiki->ID );
		} finally {
			self::$mapping = false;
		}

		return $hidden ? array( 'do_not_allow' ) : $caps;
	}

	/**
	 * Read meta caps that resolve against a single post.
	 *
	 * @return string[]
	 */
	private static function read_caps(): array {
		$caps      = array( 'read_post', 'read_page' );
		$post_type = function_exists( 'get_post_type_object' ) ? get_post_type_object( Intelligence_Wiki_Post_Type::POST_TYPE ) : null;
		if ( $post_type && isset( $post_type->cap->read_post ) && is_string( $post_type->cap->read_post ) ) {
			$caps[] = $post_type->cap->read_post;
		}

		return array_values( array_unique( $caps ) );
	}

	/**
	 * Drop attachments of unreadable wiki posts from queries. A singular main
	 * query left empty resolves to a 404.
	 *
	 * @param mixed    $posts Queried posts.
	 * @param WP_Query $query Query.
	 * @return mixed
	 */
	public static function filter_related_posts( $posts, $query = null ) {
		if ( ! is_array( $posts ) || empty( $posts ) || self::is_trusted_context() ) {
			return $posts;
		}

		$kept    = array();
		$dropped = 0;
		foreach ( $posts as $post ) {
			if ( $post instanceof WP_Post && 'attachment' === $post->post_type && (int) $post->post_parent > 0 && self::is_hidden_attachment( $post ) ) {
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
				$query->set( Intelligence_Wiki_Private_Access::BLOCKED_QUERY_VAR, true );
			}
		}

		return $kept;
	}

	/**
	 * Scope attachment queries to attachments the current principal may read.
	 *
	 * Runs on `pre_get_posts`, which fires even for queries that suppress
	 * filters (`get_posts()`, `get_children()`), as the gallery and playlist
	 * shortcodes and their media-modal previews do:
	 *
	 * - a query for the children of an unreadable wiki post returns nothing;
	 * - unreadable wiki parents are dropped from `post_parent__in`;
	 * - explicit IDs (`include`, `ids`, `post__in`) lose attachments of
	 *   unreadable wiki posts;
	 * - other attachment queries that skip `the_posts` exclude them by ID.
	 *
	 * Viewers who can edit an attachment (or its wiki parent) keep it.
	 *
	 * @param mixed $query WP_Query.
	 */
	public static function filter_attachment_query( $query ): void {
		if ( ! $query instanceof WP_Query || self::is_trusted_context() ) {
			return;
		}

		$post_type = $query->get( 'post_type' );
		if ( 'any' !== $post_type && ! in_array( 'attachment', (array) $post_type, true ) ) {
			return;
		}

		$parent = $query->get( 'post_parent' );
		if ( is_numeric( $parent ) && (int) $parent > 0 && self::is_hidden_parent( (int) $parent ) ) {
			$query->set( 'post__in', array( 0 ) );
			return;
		}

		$parents = array_filter( array_map( 'intval', (array) $query->get( 'post_parent__in' ) ) );
		if ( ! empty( $parents ) ) {
			$readable = array_values( array_filter( $parents, static fn( int $id ): bool => ! self::is_hidden_parent( $id ) ) );
			if ( empty( $readable ) ) {
				$query->set( 'post__in', array( 0 ) );
				return;
			}
			if ( count( $readable ) !== count( $parents ) ) {
				$query->set( 'post_parent__in', $readable );
			}
		}

		$post_in = array_filter( array_map( 'intval', (array) $query->get( 'post__in' ) ) );
		if ( ! empty( $post_in ) ) {
			$kept = array_values( array_filter( $post_in, static fn( int $id ): bool => ! self::is_hidden_attachment( $id ) ) );
			if ( count( $kept ) !== count( $post_in ) ) {
				$query->set( 'post__in', empty( $kept ) ? array( 0 ) : $kept );
			}
			return;
		}

		if ( ! $query->get( 'suppress_filters' ) ) {
			// filter_related_posts() handles queries that run the_posts.
			return;
		}

		$hidden = self::hidden_attachment_ids();
		if ( ! empty( $hidden ) ) {
			$existing = array_filter( array_map( 'intval', (array) $query->get( 'post__not_in' ) ) );
			$query->set( 'post__not_in', array_values( array_unique( array_merge( $existing, $hidden ) ) ) );
		}
	}

	/**
	 * Whether a post named as an attachment parent is a wiki post the current
	 * principal may neither read nor edit.
	 *
	 * @param int $post_id Parent post ID.
	 */
	private static function is_hidden_parent( int $post_id ): bool {
		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || Intelligence_Wiki_Post_Type::POST_TYPE !== $post->post_type || self::can_read_wiki_post( $post ) ) {
			return false;
		}

		return ! current_user_can( 'edit_post', $post_id );
	}

	/**
	 * IDs of attachments hidden from the current principal by their wiki parent.
	 *
	 * @return int[]
	 */
	private static function hidden_attachment_ids(): array {
		global $wpdb;

		$subquery = self::hidden_post_ids_subquery();
		if ( '' === $subquery || ! $wpdb instanceof wpdb ) {
			return array();
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared,WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Subquery built from table names, a sanitized post type, and integer IDs.
		$ids = array_map( 'intval', (array) $wpdb->get_col( "SELECT ha.ID FROM {$wpdb->posts} ha WHERE ha.post_type = 'attachment' AND ha.post_parent IN ( {$subquery} )" ) );
		if ( empty( $ids ) || ! current_user_can( 'edit_posts' ) ) {
			return $ids;
		}

		return array_values( array_filter( $ids, static fn( int $id ): bool => ! current_user_can( 'edit_post', $id ) ) );
	}

	/**
	 * Attachments of unreadable wiki posts are not oEmbed-able.
	 *
	 * @param bool  $embeddable Whether the post is embeddable.
	 * @param mixed $post       Post object passed by core.
	 */
	public static function filter_embeddable( $embeddable, $post ): bool {
		if ( $post instanceof WP_Post && 'attachment' === $post->post_type && self::is_hidden( $post ) ) {
			return false;
		}

		return (bool) $embeddable;
	}

	/**
	 * Do not issue a canonical redirect for an attachment of an unreadable
	 * wiki post (the target is either the file or a path under the page).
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

		$candidates = array( (int) get_query_var( 'attachment_id' ) );
		global $wp_query;
		if ( $wp_query instanceof WP_Query && $wp_query->post instanceof WP_Post ) {
			$candidates[] = (int) $wp_query->post->ID;
		}

		foreach ( array_unique( array_filter( $candidates ) ) as $post_id ) {
			if ( self::is_hidden_attachment( $post_id ) ) {
				return false;
			}
		}

		return $redirect_url;
	}

	/**
	 * Link attachments of unreadable wiki posts by ID, not by a path under the page.
	 *
	 * @param mixed $link    Attachment link.
	 * @param mixed $post_id Attachment ID.
	 * @return mixed
	 */
	public static function filter_attachment_link( $link, $post_id = 0 ) {
		if ( ! is_string( $link ) || (int) $post_id <= 0 || ! self::is_hidden( (int) $post_id ) ) {
			return $link;
		}

		return home_url( '/?attachment_id=' . (int) $post_id );
	}

	/**
	 * Whether a wiki post has an ancestor the current principal may not read.
	 *
	 * @param WP_Post $post Wiki post.
	 */
	public static function has_hidden_ancestor( WP_Post $post ): bool {
		if ( (int) $post->post_parent <= 0 || self::is_trusted_context() ) {
			return false;
		}

		foreach ( get_post_ancestors( $post ) as $ancestor_id ) {
			$ancestor = get_post( (int) $ancestor_id );
			if ( $ancestor instanceof WP_Post && Intelligence_Wiki_Post_Type::POST_TYPE === $ancestor->post_type && ! self::can_read_wiki_post( $ancestor ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Use the query-string permalink for wiki pages below an unreadable
	 * ancestor, so the ancestor's slug is not part of the URL.
	 *
	 * @param mixed $link      Permalink.
	 * @param mixed $post      Post.
	 * @param mixed $leavename Whether to keep the post name placeholder.
	 * @param mixed $sample    Whether this is a sample permalink.
	 * @return mixed
	 */
	public static function filter_post_type_link( $link, $post = null, $leavename = false, $sample = false ) {
		unset( $leavename );
		if ( $sample || ! is_string( $link ) || ! $post instanceof WP_Post || Intelligence_Wiki_Post_Type::POST_TYPE !== $post->post_type || ! self::has_hidden_ancestor( $post ) ) {
			return $link;
		}

		return add_query_arg(
			array(
				'p'         => (int) $post->ID,
				'post_type' => Intelligence_Wiki_Post_Type::POST_TYPE,
			),
			home_url( '/' )
		);
	}

	/**
	 * Query-string URL to redirect a path-based request for a wiki page below
	 * an unreadable ancestor to, or null when no redirect applies.
	 */
	public static function hidden_ancestor_redirect_url(): ?string {
		if ( ! is_singular( Intelligence_Wiki_Post_Type::POST_TYPE ) || is_preview() ) {
			return null;
		}
		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- Read-only routing check.
		if ( isset( $_GET['p'] ) ) {
			return null;
		}

		$post = get_queried_object();
		if ( ! $post instanceof WP_Post || ! self::has_hidden_ancestor( $post ) ) {
			return null;
		}

		$link = (string) get_permalink( $post );
		if ( '' === $link ) {
			return null;
		}
		if ( is_feed() ) {
			$feed = (string) get_query_var( 'feed' );
			$link = add_query_arg( 'feed', '' === $feed || 'feed' === $feed ? get_default_feed() : $feed, $link );
		} elseif ( is_embed() ) {
			$link = add_query_arg( 'embed', 'true', $link );
		}

		return $link;
	}

	/**
	 * Redirect path-based requests for wiki pages below an unreadable ancestor
	 * to their query-string permalink.
	 */
	public static function redirect_hidden_ancestor_path(): void {
		$url = self::hidden_ancestor_redirect_url();
		if ( null === $url ) {
			return;
		}

		wp_safe_redirect( $url, 301 );
		exit;
	}

	/**
	 * Report the parent of a readable wiki page as 0 when the principal may not
	 * read it, and drop the `up` link to it.
	 *
	 * @param mixed $response REST response.
	 * @param mixed $post     Post.
	 * @return mixed
	 */
	public static function filter_rest_prepare_wiki( $response, $post = null ) {
		if ( ! $response instanceof WP_REST_Response || ! $post instanceof WP_Post || (int) $post->post_parent <= 0 || self::can_read_wiki_post( (int) $post->post_parent ) ) {
			return $response;
		}

		$data = $response->get_data();
		if ( is_array( $data ) && array_key_exists( 'parent', $data ) ) {
			$data['parent'] = 0;
			$response->set_data( $data );
		}
		$response->remove_link( 'up' );

		return $response;
	}

	/**
	 * Ignore unreadable wiki posts named by the `parent` and `parent_exclude`
	 * collection args, so the result does not depend on whether they exist.
	 *
	 * @param mixed $args    WP_Query args.
	 * @param mixed $request Request.
	 * @return mixed
	 */
	public static function filter_rest_wiki_query( $args, $request = null ) {
		unset( $request );
		if ( ! is_array( $args ) ) {
			return $args;
		}

		foreach ( array( 'post_parent__in', 'post_parent__not_in' ) as $key ) {
			if ( empty( $args[ $key ] ) ) {
				continue;
			}
			$ids      = array_map( 'intval', (array) $args[ $key ] );
			$readable = array_values( array_filter( $ids, static fn( int $id ): bool => self::can_read_wiki_post( $id ) ) );
			if ( count( $readable ) === count( $ids ) ) {
				continue;
			}
			if ( 'post_parent__in' === $key && empty( $readable ) ) {
				$args['post__in'] = array( 0 );
			}
			$args[ $key ] = $readable;
		}

		return $args;
	}

	/**
	 * Refuse single attachment and comment REST reads that belong to an
	 * unreadable wiki post, with core's not-found errors.
	 *
	 * @param mixed  $result  Dispatch result.
	 * @param mixed  $request Request (WP_REST_Request).
	 * @param string $route   Matched route pattern.
	 * @param mixed  $handler Matched handler.
	 * @return mixed
	 */
	public static function filter_rest_dispatch_request( $result, $request, $route = '', $handler = array() ) {
		unset( $route );
		if ( $result instanceof WP_Error || ! $request instanceof WP_REST_Request ) {
			return $result;
		}

		$controller = is_array( $handler ) && isset( $handler['callback'] ) && is_array( $handler['callback'] ) ? ( $handler['callback'][0] ?? null ) : null;
		$params     = (array) $request->get_url_params();
		$id         = isset( $params['id'] ) ? (int) $params['id'] : 0;
		if ( $id <= 0 ) {
			return $result;
		}

		if ( $controller instanceof WP_REST_Attachments_Controller && self::is_hidden_attachment( $id ) ) {
			return new WP_Error( 'rest_post_invalid_id', __( 'Invalid post ID.', 'intelligence' ), array( 'status' => 404 ) );
		}

		if ( $controller instanceof WP_REST_Comments_Controller ) {
			$comment = get_comment( $id );
			if ( $comment instanceof WP_Comment && self::is_hidden( (int) $comment->comment_post_ID ) && ! current_user_can( 'edit_comment', $id ) ) {
				return new WP_Error( 'rest_comment_invalid_id', __( 'Invalid comment ID.', 'intelligence' ), array( 'status' => 404 ) );
			}
		}

		return $result;
	}

	/**
	 * SQL subquery selecting IDs of wiki posts (and their attachments) hidden
	 * from the current principal, or an empty string when none are.
	 */
	public static function hidden_post_ids_subquery(): string {
		global $wpdb;

		if ( self::is_trusted_context() || ! $wpdb instanceof wpdb ) {
			return '';
		}

		$wiki = esc_sql( Intelligence_Wiki_Post_Type::POST_TYPE );
		if ( Intelligence_Wiki_Private_Access::should_block() ) {
			$condition = static fn( string $alias ): string => "{$alias}.post_type = '{$wiki}'";
		} else {
			$ids = Intelligence_Wiki_Private_Access::hidden_wiki_post_ids();
			$all = ! Intelligence_Wiki_Public_Read_Policy::can_read_non_public_statuses();
			if ( empty( $ids ) && ! $all ) {
				return '';
			}
			$id_list   = implode( ',', array_map( 'intval', $ids ) );
			$condition = static function ( string $alias ) use ( $wiki, $id_list, $all ): string {
				$parts = array();
				if ( '' !== $id_list ) {
					$parts[] = "{$alias}.ID IN ({$id_list})";
				}
				if ( $all ) {
					$parts[] = "{$alias}.post_status <> 'publish'";
					$parts[] = "{$alias}.post_password <> ''";
				}
				return "( {$alias}.post_type = '{$wiki}' AND ( " . implode( ' OR ', $parts ) . ' ) )';
			};
		}

		return "SELECT hp.ID FROM {$wpdb->posts} hp LEFT JOIN {$wpdb->posts} hpp ON hpp.ID = hp.post_parent AND hp.post_type = 'attachment' WHERE " . $condition( 'hp' ) . ' OR ' . $condition( 'hpp' );
	}

	/**
	 * Leave comments on unreadable wiki posts out of comment queries.
	 *
	 * @param mixed $clauses Comment query clauses.
	 * @param mixed $query   WP_Comment_Query.
	 * @return mixed
	 */
	public static function filter_comments_clauses( $clauses, $query = null ) {
		unset( $query );
		global $wpdb;
		if ( ! is_array( $clauses ) || ! $wpdb instanceof wpdb ) {
			return $clauses;
		}

		$subquery = self::hidden_post_ids_subquery();
		if ( '' === $subquery ) {
			return $clauses;
		}

		$where            = trim( (string) ( $clauses['where'] ?? '' ) );
		$clauses['where'] = ( '' === $where ? '' : $where . ' AND ' ) . "{$wpdb->comments}.comment_post_ID NOT IN ( {$subquery} )";

		return $clauses;
	}

	/**
	 * Leave comments on unreadable wiki posts out of comment feeds.
	 *
	 * @param mixed $where Comment feed WHERE clause.
	 * @param mixed $query WP_Query.
	 * @return mixed
	 */
	public static function filter_comment_feed_where( $where, $query = null ) {
		unset( $query );
		global $wpdb;
		if ( ! is_string( $where ) || ! $wpdb instanceof wpdb ) {
			return $where;
		}

		$subquery = self::hidden_post_ids_subquery();
		if ( '' === $subquery ) {
			return $where;
		}

		return ( '' === trim( $where ) ? 'WHERE 1=1' : $where ) . " AND {$wpdb->comments}.comment_post_ID NOT IN ( {$subquery} )";
	}

	/**
	 * Scope the find-posts dialog query (it runs with filters suppressed) to
	 * readable wiki posts.
	 */
	public static function scope_find_posts(): void {
		add_action( 'pre_get_posts', array( __CLASS__, 'exclude_hidden_wiki_posts' ) );
	}

	/**
	 * Exclude unreadable wiki posts from a query that lists wiki posts.
	 *
	 * @param mixed $query WP_Query.
	 */
	public static function exclude_hidden_wiki_posts( $query ): void {
		global $wpdb;
		if ( ! $query instanceof WP_Query || ! $wpdb instanceof wpdb ) {
			return;
		}

		$post_type = $query->get( 'post_type' );
		if ( 'any' !== $post_type && ! in_array( Intelligence_Wiki_Post_Type::POST_TYPE, (array) $post_type, true ) ) {
			return;
		}

		$subquery = self::hidden_post_ids_subquery();
		if ( '' === $subquery ) {
			return;
		}

		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared,WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching -- Subquery built from table names, a sanitized post type, and integer IDs.
		$hidden = array_map( 'intval', (array) $wpdb->get_col( $subquery ) );
		if ( ! empty( $hidden ) ) {
			$existing = array_filter( array_map( 'intval', (array) $query->get( 'post__not_in' ) ) );
			$query->set( 'post__not_in', array_values( array_unique( array_merge( $existing, $hidden ) ) ) );
		}
	}

	/**
	 * While the private wiki is closed to the principal, do not treat wiki
	 * posts as published posts in user queries.
	 *
	 * @param mixed $query WP_User_Query.
	 */
	public static function filter_user_query( $query ): void {
		if ( ! $query instanceof WP_User_Query || self::is_trusted_context() || ! Intelligence_Wiki_Private_Access::should_block() ) {
			return;
		}

		$types = $query->get( 'has_published_posts' );
		if ( ! is_array( $types ) || ! in_array( Intelligence_Wiki_Post_Type::POST_TYPE, $types, true ) ) {
			return;
		}

		$types = array_values( array_diff( $types, array( Intelligence_Wiki_Post_Type::POST_TYPE ) ) );
		$query->set( 'has_published_posts', $types );
		if ( empty( $types ) ) {
			// An empty list would disable the restriction; no user qualifies.
			$query->set( 'include', array( 0 ) );
		}
	}

	/**
	 * While the private wiki is closed to the principal, do not count wiki
	 * posts in a user's post count.
	 *
	 * @param mixed        $count       Post count.
	 * @param mixed        $user_id     User ID.
	 * @param string|array $post_type   Post type(s) counted.
	 * @param bool         $public_only Whether only public posts were counted.
	 * @return mixed
	 */
	public static function filter_user_post_count( $count, $user_id = 0, $post_type = 'post', $public_only = false ) {
		if ( self::$counting || self::is_trusted_context() || ! Intelligence_Wiki_Private_Access::should_block() ) {
			return $count;
		}

		$types = (array) $post_type;
		if ( ! in_array( Intelligence_Wiki_Post_Type::POST_TYPE, $types, true ) ) {
			return $count;
		}

		$types = array_values( array_diff( $types, array( Intelligence_Wiki_Post_Type::POST_TYPE ) ) );
		if ( empty( $types ) ) {
			return '0';
		}

		self::$counting = true;
		try {
			return count_user_posts( (int) $user_id, $types, (bool) $public_only );
		} finally {
			self::$counting = false;
		}
	}
}
