<?php
/**
 * Intelligence REST Wiki Controller
 *
 * Unified REST endpoints for wiki article CRUD under /intelligence/v1/wiki.
 * Delegates all business logic to the per-verb Intelligence_Wiki_*_Ability
 * classes introduced in 0.9.0 — the old `intelligence/wiki`
 * megaability is gone, so every handler here targets exactly one
 * per-verb ability.
 *
 * GET    /intelligence/v1/wiki                  — list articles
 * GET    /intelligence/v1/wiki/tree             — full hierarchy as nested JSON
 * GET    /intelligence/v1/wiki/chronology       — time-bucketed chronology via wiki_chronology ability
 * GET    /intelligence/v1/wiki/timeline         — distilled timeline events via wiki_timeline ability
 * GET    /intelligence/v1/wiki/search           — full-text search
 * GET    /intelligence/v1/wiki/(?P<id>[\d]+)    — read single article (`include_history=1` adds who made each change)
 * POST   /intelligence/v1/wiki                  — create article
 * PUT    /intelligence/v1/wiki/(?P<id>[\d]+)    — update article
 * DELETE /intelligence/v1/wiki/(?P<id>[\d]+)    — trash article
 * POST   /intelligence/v1/wiki/(?P<id>[\d]+)/move   — reparent article
 * POST   /intelligence/v1/wiki/(?P<id>[\d]+)/append — append markdown to body
 * POST   /intelligence/v1/wiki/(?P<id>[\d]+)/patch  — unique-match find/replace
 * POST   /intelligence/v1/wiki/(?P<id>[\d]+)/replace-section — heading-bounded section replace
 *
 * All content responses return raw markdown (not HTML).
 *
 * @package Intelligence\Api
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-intelligence-rest-response-helper.php';
require_once dirname( __DIR__ ) . '/wiki/class-intelligence-wiki-public-read-policy.php';
require_once dirname( __DIR__ ) . '/wiki/class-intelligence-wiki-review-items.php';

class Intelligence_Rest_Wiki_Controller {

	private const NAMESPACE = 'intelligence/v1';

	/**
	 * Register wiki REST routes.
	 */
	public static function register_routes(): void {
		// List wiki articles.
		register_rest_route(
			self::NAMESPACE,
			'/wiki',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'list_articles' ),
					'permission_callback' => array( self::class, 'can_read' ),
					'args'                => array(
						'search'   => array(
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'parent'   => array(
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						),
						'per_page' => array(
							'type'              => 'integer',
							'default'           => 20,
							'sanitize_callback' => 'absint',
						),
						'page'     => array(
							'type'              => 'integer',
							'default'           => 1,
							'sanitize_callback' => 'absint',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'create_article' ),
					'permission_callback' => array( self::class, 'can_edit' ),
					'args'                => self::create_args(),
				),
			)
		);

		// Wiki tree — full hierarchy as nested JSON.
		register_rest_route(
			self::NAMESPACE,
			'/wiki/tree',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_tree' ),
				'permission_callback' => array( self::class, 'can_read' ),
			)
		);

		// Wiki brain definitions and root-scoped source coverage.
		register_rest_route(
			self::NAMESPACE,
			'/wiki/brains',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'list_brains' ),
				'permission_callback' => array( self::class, 'can_read' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/wiki/brains/(?P<root>[a-zA-Z0-9_-]+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_brain' ),
				'permission_callback' => array( self::class, 'can_read' ),
				'args'                => array(
					'root' => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		// Semantic graph across configured wiki brains.
		register_rest_route(
			self::NAMESPACE,
			'/wiki/graph',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_global_graph' ),
				'permission_callback' => array( self::class, 'can_read_public_graph' ),
				'args'                => array(
					'roots'        => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'expand_roots' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'mode'         => array(
						'type'              => 'string',
						'default'           => 'summary',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'limit'        => array(
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		// Root-scoped semantic graph data for visual/API consumers.
		register_rest_route(
			self::NAMESPACE,
			'/wiki/graph/(?P<root>[a-zA-Z0-9_-]+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_graph' ),
				'permission_callback' => array( self::class, 'can_read_public_graph' ),
				'args'                => array(
					'root'  => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'limit' => array(
						'type'              => 'integer',
						'default'           => 0,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		// Root-scoped temporal graph analytics from stored relation metadata.
		register_rest_route(
			self::NAMESPACE,
			'/wiki/graph/(?P<root>[a-zA-Z0-9_-]+)/analytics',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_graph_analytics' ),
				'permission_callback' => array( self::class, 'can_read_public_graph' ),
				'args'                => array(
					'root'       => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'limit'      => array(
						'type'              => 'integer',
						'default'           => 25,
						'sanitize_callback' => 'absint',
					),
					'stale_days' => array(
						'type'              => 'integer',
						'default'           => 30,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		// Time-bucketed chronology — thin REST wrapper around wiki_chronology.
		register_rest_route(
			self::NAMESPACE,
			'/wiki/chronology',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_chronology' ),
				'permission_callback' => array( self::class, 'can_read_public_wiki_data' ),
				'args'                => array(
					'since'         => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'until'         => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'group'         => array(
						'type'              => 'string',
						'enum'              => array( 'day', 'week', 'month' ),
						'sanitize_callback' => 'sanitize_text_field',
					),
					'mode'          => array(
						'type'              => 'string',
						'enum'              => array( 'observed', 'updated', 'any' ),
						'sanitize_callback' => 'sanitize_text_field',
					),
					'parent'        => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'claim_kind'    => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'source_rank'   => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'pipeline_slug' => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'references'    => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'actor'         => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'limit'         => array(
						'type'              => 'integer',
						'default'           => 500,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		// Distilled timeline events — thin REST wrapper around wiki_timeline.
		register_rest_route(
			self::NAMESPACE,
			'/wiki/timeline',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_timeline' ),
				'permission_callback' => array( self::class, 'can_read' ),
				'args'                => array(
					'root'           => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'since'          => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'until'          => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'group'          => array(
						'type'              => 'string',
						'enum'              => array( 'day', 'week', 'month' ),
						'sanitize_callback' => 'sanitize_text_field',
					),
					'event_type'     => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'min_importance' => array( 'type' => 'number' ),
					'limit'          => array(
						'type'              => 'integer',
						'default'           => 100,
						'sanitize_callback' => 'absint',
					),
					'materialize'    => array( 'type' => 'boolean' ),
				),
			)
		);

		// Wiki search.
		register_rest_route(
			self::NAMESPACE,
			'/wiki/search',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'search_articles' ),
				'permission_callback' => array( self::class, 'can_read' ),
				'args'                => array(
					'q'     => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'limit' => array(
						'type'              => 'integer',
						'default'           => 20,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		// Frontend-facing wiki review queue backed by Data Machine PendingActions.
		register_rest_route(
			self::NAMESPACE,
			'/wiki/review-items',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'list_review_items' ),
				'permission_callback' => array( self::class, 'can_review_wiki_items' ),
				'args'                => array(
					'root'  => array(
						'type'              => 'string',
						'required'          => true,
						'sanitize_callback' => 'sanitize_text_field',
					),
					'limit' => array(
						'type'              => 'integer',
						'default'           => 50,
						'sanitize_callback' => 'absint',
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/wiki/review-items/(?P<action_id>[a-zA-Z0-9_-]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'get_review_item' ),
					'permission_callback' => array( self::class, 'can_review_wiki_items' ),
					'args'                => self::review_item_args(),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'decide_review_item' ),
					'permission_callback' => array( self::class, 'can_review_wiki_items' ),
					'args'                => array_merge(
						self::review_item_args(),
						array(
							'decision' => array(
								'type'     => 'string',
								'required' => true,
								'enum'     => array( 'accept', 'reject', 'keep_pending' ),
							),
							'note'     => array(
								'type'              => 'string',
								'sanitize_callback' => 'sanitize_textarea_field',
							),
						)
					),
				),
			)
		);

		// Single article: read, update, delete.
		register_rest_route(
			self::NAMESPACE,
			'/wiki/(?P<id>[\d]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'get_article' ),
					'permission_callback' => array( self::class, 'can_read' ),
					'args'                => array(
						'include_history' => array(
							'type'        => 'boolean',
							'description' => 'Also return who made each change to the article.',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( self::class, 'update_article' ),
					'permission_callback' => array( self::class, 'can_edit' ),
					'args'                => self::update_args(),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( self::class, 'delete_article' ),
					'permission_callback' => array( self::class, 'can_delete' ),
				),
			)
		);

		// Move (reparent) article.
		register_rest_route(
			self::NAMESPACE,
			'/wiki/(?P<id>[\d]+)/move',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'move_article' ),
				'permission_callback' => array( self::class, 'can_edit' ),
				'args'                => array(
					'parent' => array(
						'type'        => 'string',
						'required'    => true,
						'description' => 'New parent slug, ID, or "0" for top-level.',
					),
				),
			)
		);

		// Append markdown to article body.
		register_rest_route(
			self::NAMESPACE,
			'/wiki/(?P<id>[\d]+)/append',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'append_article' ),
				'permission_callback' => array( self::class, 'can_edit' ),
				'args'                => array(
					'content'   => array(
						'type'        => 'string',
						'required'    => true,
						'description' => 'Markdown to append to the article body.',
					),
					'separator' => array(
						'type'        => 'string',
						'description' => 'Optional separator between existing and appended markdown. Defaults to one blank line.',
					),
				),
			)
		);

		// Surgical find/replace against the article markdown.
		register_rest_route(
			self::NAMESPACE,
			'/wiki/(?P<id>[\d]+)/patch',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'patch_article' ),
				'permission_callback' => array( self::class, 'can_edit' ),
				'args'                => array(
					'find'    => array(
						'type'        => 'string',
						'required'    => true,
						'description' => 'Substring to match in the article markdown. Must appear exactly once.',
					),
					'replace' => array(
						'type'        => 'string',
						'required'    => true,
						'description' => 'Replacement string. Empty string deletes the matched text.',
					),
				),
			)
		);

		// Vault import (Obsidian, markdown-folder, or any registered adapter).
		register_rest_route(
			self::NAMESPACE,
			'/wiki/import',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'import_vault' ),
				'permission_callback' => array( self::class, 'can_import' ),
				'args'                => array(
					'source'  => array(
						'type'        => 'string',
						'required'    => true,
						'description' => 'Adapter key (obsidian, markdown-folder, or any registered via intelligence_wiki_import_adapters).',
					),
					'path'    => array(
						'type'        => 'string',
						'required'    => true,
						'description' => 'Absolute filesystem path to the vault root.',
					),
					'preview' => array(
						'type'        => 'boolean',
						'default'     => true,
						'description' => 'When true, stage as a pending action; when false, apply directly.',
					),
					'parent'  => array(
						'type'        => 'string',
						'description' => 'Wiki parent slug/path to anchor the import under. Empty = top-level.',
					),
					'status'  => array(
						'type'        => 'string',
						'enum'        => array( 'publish', 'draft', 'private', 'pending' ),
						'default'     => 'publish',
						'description' => 'Default post status for created articles.',
					),
				),
			)
		);

		// Batch reparent many articles in one call.
		register_rest_route(
			self::NAMESPACE,
			'/wiki/move-batch',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'move_batch_articles' ),
				'permission_callback' => array( self::class, 'can_edit' ),
				'args'                => array(
					'moves' => array(
						'type'        => 'array',
						'required'    => true,
						'description' => 'Array of { slug, parent } move operations. Multi-segment slash paths auto-create missing intermediate nodes.',
						'items'       => array(
							'type' => 'object',
						),
					),
				),
			)
		);

		// Heading-bounded section replacement.
		register_rest_route(
			self::NAMESPACE,
			'/wiki/(?P<id>[\d]+)/replace-section',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'replace_section_article' ),
				'permission_callback' => array( self::class, 'can_edit' ),
				'args'                => array(
					'heading' => array(
						'type'        => 'string',
						'required'    => true,
						'description' => 'Full heading line including `#` markers (e.g. "## People"). Must appear exactly once.',
					),
					'content' => array(
						'type'        => 'string',
						'required'    => true,
						'description' => 'New section body. Empty string leaves just the heading.',
					),
				),
			)
		);
	}

	// -- Permission callbacks ------------------------------------------------

	public static function can_read(): bool {
		return Intelligence_Capabilities::can_read();
	}

	/**
	 * Read-only wiki data mirrors public wiki pages for site visitors.
	 */
	public static function can_read_public_wiki_data(): bool {
		return Intelligence_Wiki_Public_Read_Policy::can_read_public_wiki_data();
	}

	/**
	 * Graph visualization data is read-only and mirrors public wiki pages.
	 */
	public static function can_read_public_graph(): bool {
		return Intelligence_Wiki_Public_Read_Policy::can_read_public_wiki_graph();
	}

	public static function can_edit(): bool {
		return current_user_can( 'edit_pages' );
	}

	/**
	 * Trashing an article matches the wiki-delete ability's `delete_pages` gate.
	 */
	public static function can_delete(): bool {
		return current_user_can( 'delete_pages' );
	}

	/**
	 * Permission gate for frontend wiki review queues.
	 *
	 * The default uses the WordPress-native `edit_pages` capability so editors
	 * can review generated knowledge changes from any authenticated frontend.
	 * Installations can map this to a custom role capability with the filter.
	 */
	public static function can_review_wiki_items(): bool {
		$capability = (string) apply_filters( 'intelligence_wiki_review_capability', 'edit_pages' );
		return '' !== $capability && current_user_can( $capability );
	}

	/**
	 * Vault import needs the same permission as the ability itself and
	 * the pending-action resolver — a full bulk write across the wiki.
	 */
	public static function can_import(): bool {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Apply an ability's own permission callback before a handler calls its
	 * `execute()` directly.
	 *
	 * Handlers keep calling `execute()` so REST response shapes stay stable,
	 * but the registered ability's `check_permissions()` still applies, so a
	 * capability added to an ability is enforced on its REST route too. When
	 * the ability is not registered, the route's own permission callback is
	 * the gate.
	 *
	 * @param string $ability_name Registered ability name.
	 * @param array  $input        Input the handler passes to `execute()`.
	 * @return WP_REST_Response|null 403 response when denied, null when allowed.
	 */
	private static function ability_permission_error( string $ability_name, array $input ): ?WP_REST_Response {
		if ( ! function_exists( 'wp_get_ability' ) ) {
			return null;
		}
		if ( function_exists( 'wp_has_ability' ) && ! wp_has_ability( $ability_name ) ) {
			return null;
		}

		$ability = wp_get_ability( $ability_name );
		if ( null === $ability ) {
			return null;
		}

		$allowed = $ability->check_permissions( $input );
		if ( true === $allowed ) {
			return null;
		}

		$message = is_wp_error( $allowed )
			? $allowed->get_error_message()
			: sprintf( 'You are not allowed to run %s.', $ability_name );
		return Intelligence_Rest_Response_Helper::error( $message, 403 );
	}

	// -- Handlers ------------------------------------------------------------

	/**
	 * List wiki articles. Supports search, parent filter, and pagination.
	 */
	public static function list_articles( WP_REST_Request $request ): WP_REST_Response {
		$search   = $request->get_param( 'search' );
		$parent   = $request->get_param( 'parent' );
		$per_page = min( (int) $request->get_param( 'per_page' ), 100 );
		$page     = max( (int) $request->get_param( 'page' ), 1 );

		// Privileged principals (authenticated agents/admins) list all of their
		// own non-trash articles; public/anonymous callers stay clamped to
		// published content so private articles never leak.
		$post_status = Intelligence_Wiki_Public_Read_Policy::can_read_non_public_statuses()
			? 'any'
			: 'publish';

		$query_args = array(
			'post_type'      => 'wiki',
			'post_status'    => $post_status,
			'posts_per_page' => $per_page,
			'paged'          => $page,
			'orderby'        => 'menu_order title',
			'order'          => 'ASC',
		);

		if ( ! empty( $search ) ) {
			$query_args['s']       = $search;
			$query_args['orderby'] = 'relevance';
		}

		if ( null !== $parent ) {
			$query_args['post_parent'] = (int) $parent;
		}

		$terms = Intelligence_Wiki_Helpers::normalize_terms( $request->get_param( 'terms' ) ?? array() );
		if ( is_wp_error( $terms ) ) {
			return new WP_REST_Response( Intelligence_Wiki_Helpers::terms_error( $terms ), 400 );
		}
		$query_args['tax_query'] = Intelligence_Wiki_Helpers::terms_query( $terms );
		$query                   = new WP_Query( $query_args );

		$articles = array();
		$omitted  = 0;
		foreach ( $query->posts as $post ) {
			if ( ! $post instanceof WP_Post ) {
				continue;
			}
			if ( ! Intelligence_Wiki_Public_Read_Policy::can_read_wiki_post_sources( (int) $post->ID ) ) {
				++$omitted;
				continue;
			}
			$articles[] = self::format_article_list_item( $post );
		}

		$response = new WP_REST_Response( $articles );
		$response->header( 'X-WP-Total', (string) max( 0, (int) $query->found_posts - $omitted ) );
		$response->header( 'X-WP-TotalPages', (string) $query->max_num_pages );
		if ( $omitted > 0 ) {
			$response->header( 'X-Intelligence-Restricted-Omitted', (string) $omitted );
		}

		return $response;
	}

	/**
	 * Get full wiki tree as nested JSON.
	 *
	 * Delegates to the per-verb tree ability (intelligence/wiki-tree).
	 */
	public static function get_tree( WP_REST_Request $request ): WP_REST_Response {
		$input = array();

		if ( null !== $request->get_param( 'status' ) ) {
			$input['status'] = (string) $request->get_param( 'status' );
		}

		$denied = self::ability_permission_error( 'intelligence/wiki-tree', $input );
		if ( null !== $denied ) {
			return $denied;
		}
		$result = Intelligence_Wiki_Tree_Ability::execute( $input );

		return new WP_REST_Response( array(
			'tree'                   => $result['tree'] ?? array(),
			'count'                  => $result['count'] ?? 0,
			'unregistered_top_level' => $result['unregistered_top_level'] ?? array(),
		) );
	}

	/**
	 * Read time-bucketed wiki chronology.
	 *
	 * Thin REST wrapper around the wiki_chronology ability.
	 */
	public static function get_chronology( WP_REST_Request $request ): WP_REST_Response {
		$input = array();
		foreach ( array( 'since', 'until', 'group', 'mode', 'parent', 'claim_kind', 'source_rank', 'pipeline_slug', 'references', 'actor', 'limit' ) as $key ) {
			$value = $request->get_param( $key );
			if ( null !== $value ) {
				$input[ $key ] = $value;
			}
		}

		$input['terms'] = $request->get_param( 'terms' ) ?? array();

		$denied = self::ability_permission_error( 'intelligence/wiki-chronology', $input );
		if ( null !== $denied ) {
			return $denied;
		}
		$result = Intelligence_Wiki_Chronology_Ability::execute( $input );
		if ( empty( $result['success'] ) ) {
			return Intelligence_Rest_Response_Helper::error( (string) ( $result['message'] ?? 'Chronology request failed.' ), 400 );
		}

		return new WP_REST_Response( $result );
	}

	/**
	 * Read distilled wiki timeline events.
	 */
	public static function get_timeline( WP_REST_Request $request ): WP_REST_Response {
		$input = array();
		foreach ( array( 'root', 'since', 'until', 'group', 'event_type', 'min_importance', 'limit', 'materialize' ) as $key ) {
			$value = $request->get_param( $key );
			if ( null !== $value ) {
				$input[ $key ] = $value;
			}
		}

		$denied = self::ability_permission_error( 'intelligence/wiki-timeline', $input );
		if ( null !== $denied ) {
			return $denied;
		}
		$result = Intelligence_Wiki_Timeline_Ability::execute( $input );
		if ( empty( $result['success'] ) ) {
			return Intelligence_Rest_Response_Helper::error( (string) ( $result['message'] ?? 'Timeline request failed.' ), 400 );
		}

		return new WP_REST_Response( $result );
	}

	/**
	 * List configured wiki brains.
	 */
	public static function list_brains( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );

		return new WP_REST_Response( array(
			'brains' => array_values( Intelligence_Wiki_Brains::all() ),
		) );
	}

	/**
	 * Inspect one wiki brain and its source coverage state.
	 */
	public static function get_brain( WP_REST_Request $request ): WP_REST_Response {
		$status = Intelligence_Wiki_Brains::status( (string) $request->get_param( 'root' ) );
		if ( empty( $status['success'] ) ) {
			return Intelligence_Rest_Response_Helper::error( (string) $status['message'], 404 );
		}

		return new WP_REST_Response( $status );
	}

	/**
	 * Read root-scoped semantic graph data for visual consumers.
	 */
	public static function get_graph( WP_REST_Request $request ): WP_REST_Response {
		$result = Intelligence_Wiki_Graph_Store::visual_graph(
			(string) $request->get_param( 'root' ),
			(int) $request->get_param( 'limit' )
		);

		if ( empty( $result['success'] ) ) {
			return Intelligence_Rest_Response_Helper::error( (string) ( $result['message'] ?? 'Graph root not found.' ), 404 );
		}

		return new WP_REST_Response( $result );
	}

	/**
	 * Read bounded semantic graph data across configured wiki brains.
	 */
	public static function get_global_graph( WP_REST_Request $request ): WP_REST_Response {
		$roots = $request->get_param( 'roots' );
		if ( is_string( $roots ) ) {
			$roots = array_filter( array_map( 'trim', explode( ',', $roots ) ) );
		}
		if ( ! is_array( $roots ) ) {
			$roots = array();
		}

		$expand_roots = $request->get_param( 'expand_roots' );
		if ( is_string( $expand_roots ) ) {
			$expand_roots = array_filter( array_map( 'trim', explode( ',', $expand_roots ) ) );
		}
		if ( ! is_array( $expand_roots ) ) {
			$expand_roots = array();
		}

		$result = Intelligence_Wiki_Graph_Store::global_visual_graph(
			array_values( array_map( 'strval', $roots ) ),
			(int) $request->get_param( 'limit' ),
			array(
				'expand_roots' => array_values( array_map( 'strval', $expand_roots ) ),
				'mode'         => (string) $request->get_param( 'mode' ),
			)
		);

		return new WP_REST_Response( $result );
	}

	/**
	 * Read root-scoped temporal graph analytics for API consumers.
	 */
	public static function get_graph_analytics( WP_REST_Request $request ): WP_REST_Response {
		$result = Intelligence_Wiki_Graph_Store::temporal_analytics(
			(string) $request->get_param( 'root' ),
			array(
				'limit'      => (int) $request->get_param( 'limit' ),
				'stale_days' => (int) $request->get_param( 'stale_days' ),
			)
		);

		if ( empty( $result['success'] ) ) {
			return Intelligence_Rest_Response_Helper::error( (string) ( $result['message'] ?? 'Graph root not found.' ), 404 );
		}

		return new WP_REST_Response( $result );
	}

	/**
	 * Full-text search wiki articles.
	 *
	 * Delegates to the per-verb search ability (intelligence/wiki-search).
	 */
	public static function search_articles( WP_REST_Request $request ): WP_REST_Response {
		$input = array(
			'query' => $request->get_param( 'q' ),
			'limit' => (int) $request->get_param( 'limit' ),
		);

		if ( null !== $request->get_param( 'status' ) ) {
			$input['status'] = (string) $request->get_param( 'status' );
		}

		$input['terms'] = $request->get_param( 'terms' ) ?? array();

		$denied = self::ability_permission_error( 'intelligence/wiki-search', $input );
		if ( null !== $denied ) {
			return $denied;
		}
		$result = Intelligence_Wiki_Search_Ability::execute( $input );

		if ( empty( $result['success'] ) ) {
			return Intelligence_Rest_Response_Helper::error( (string) $result['message'], 400 );
		}

		$payload = array(
			'results' => $result['results'] ?? array(),
			'count'   => $result['count'] ?? 0,
			'query'   => $result['query'] ?? '',
		);
		if ( ! empty( $result['omitted'] ) ) {
			$payload['omitted']     = (int) $result['omitted'];
			$payload['diagnostics'] = $result['diagnostics'] ?? array();
		}

		return new WP_REST_Response( $payload );
	}

	/**
	 * Read a single wiki article by ID. Returns raw markdown content.
	 *
	 * Delegates to the per-verb read ability (intelligence/wiki-read).
	 */
	public static function get_article( WP_REST_Request $request ): WP_REST_Response {
		$id    = (int) $request->get_param( 'id' );
		$input = array( 'slug' => (string) $id );

		if ( null !== $request->get_param( 'status' ) ) {
			$input['status'] = (string) $request->get_param( 'status' );
		}

		if ( $request->get_param( 'include_history' ) ) {
			$input['include_history'] = true;
		}

		$denied = self::ability_permission_error( 'intelligence/wiki-read', $input );
		if ( null !== $denied ) {
			return $denied;
		}
		$result = Intelligence_Wiki_Read_Ability::execute( $input );

		if ( empty( $result['success'] ) ) {
			return Intelligence_Rest_Response_Helper::error( (string) $result['message'], 404 );
		}

		return new WP_REST_Response( $result['article'] );
	}

	/**
	 * Create a new wiki article.
	 *
	 * Delegates to the per-verb create ability (intelligence/wiki-create).
	 */
	public static function create_article( WP_REST_Request $request ): WP_REST_Response {
		$input = array(
			'title'   => $request->get_param( 'title' ),
			'content' => $request->get_param( 'content' ) ?? '',
		);

		if ( null !== $request->get_param( 'parent' ) ) {
			$input['parent'] = (string) $request->get_param( 'parent' );
		}

		if ( null !== $request->get_param( 'status' ) ) {
			$input['status'] = (string) $request->get_param( 'status' );
		}

		foreach ( array( 'terms', 'create_missing_terms' ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$input[ $key ] = $request->get_param( $key );
			}
		}
		$denied = self::ability_permission_error( 'intelligence/wiki-create', $input );
		if ( null !== $denied ) {
			return $denied;
		}
		$result = Intelligence_Wiki_Create_Ability::execute( $input );

		if ( empty( $result['success'] ) ) {
			return Intelligence_Rest_Response_Helper::error( (string) $result['message'], 400 );
		}

		return new WP_REST_Response( $result['article'], 201 );
	}

	/**
	 * Update a wiki article by ID.
	 *
	 * Delegates to the per-verb update ability (intelligence/wiki-update).
	 */
	public static function update_article( WP_REST_Request $request ): WP_REST_Response {
		$id    = (int) $request->get_param( 'id' );
		$input = array( 'slug' => (string) $id );

		if ( null !== $request->get_param( 'title' ) ) {
			$input['title'] = $request->get_param( 'title' );
		}
		if ( null !== $request->get_param( 'content' ) ) {
			$input['content'] = $request->get_param( 'content' );
		}
		if ( null !== $request->get_param( 'parent' ) ) {
			$input['parent'] = (string) $request->get_param( 'parent' );
		}
		if ( null !== $request->get_param( 'status' ) ) {
			// Validated by the wiki ability against registered post statuses.
			$input['status'] = $request->get_param( 'status' );
		}

		foreach ( array( 'terms', 'terms_mode', 'create_missing_terms' ) as $key ) {
			if ( null !== $request->get_param( $key ) ) {
				$input[ $key ] = $request->get_param( $key );
			}
		}
		$denied = self::ability_permission_error( 'intelligence/wiki-update', $input );
		if ( null !== $denied ) {
			return $denied;
		}
		$result = Intelligence_Wiki_Update_Ability::execute( $input );

		if ( empty( $result['success'] ) ) {
			return Intelligence_Rest_Response_Helper::error( (string) $result['message'], 400 );
		}

		return new WP_REST_Response( $result['article'] );
	}

	/**
	 * Trash a wiki article by ID.
	 *
	 * Delegates to the per-verb delete ability (intelligence/wiki-delete).
	 */
	public static function delete_article( WP_REST_Request $request ): WP_REST_Response {
		$id     = (int) $request->get_param( 'id' );
		$input  = array( 'slug' => (string) $id );
		$denied = self::ability_permission_error( 'intelligence/wiki-delete', $input );
		if ( null !== $denied ) {
			return $denied;
		}
		$result = Intelligence_Wiki_Delete_Ability::execute( $input );

		if ( empty( $result['success'] ) ) {
			return Intelligence_Rest_Response_Helper::error( (string) $result['message'], 404 );
		}

		return new WP_REST_Response( array( 'message' => $result['message'] ) );
	}

	/**
	 * Move (reparent) a wiki article.
	 *
	 * Delegates to the per-verb move ability (intelligence/wiki-move).
	 */
	public static function move_article( WP_REST_Request $request ): WP_REST_Response {
		$id     = (int) $request->get_param( 'id' );
		$input  = array(
			'slug'   => (string) $id,
			'parent' => $request->get_param( 'parent' ),
		);
		$denied = self::ability_permission_error( 'intelligence/wiki-move', $input );
		if ( null !== $denied ) {
			return $denied;
		}
		$result = Intelligence_Wiki_Move_Ability::execute( $input );

		if ( empty( $result['success'] ) ) {
			return Intelligence_Rest_Response_Helper::error( (string) $result['message'], 400 );
		}

		return new WP_REST_Response( $result['article'] );
	}

	/**
	 * Reparent many wiki articles in one call.
	 *
	 * Delegates to intelligence/wiki-move-batch. Per-item errors are
	 * surfaced in the results[] array — the envelope itself always
	 * returns 200 if the batch ran. Returns 400 only if the input
	 * itself is malformed (non-array moves, etc).
	 */
	public static function move_batch_articles( WP_REST_Request $request ): WP_REST_Response {
		$moves = $request->get_param( 'moves' );
		if ( ! is_array( $moves ) ) {
			return Intelligence_Rest_Response_Helper::error( 'moves must be an array.', 400 );
		}

		$denied = self::ability_permission_error( 'intelligence/wiki-move-batch', array( 'moves' => $moves ) );
		if ( null !== $denied ) {
			return $denied;
		}
		$result = Intelligence_Wiki_Move_Batch_Ability::execute( array( 'moves' => $moves ) );

		if ( empty( $result['success'] ) ) {
			$outcome = (string) ( $result['outcome'] ?? '' );
			return new WP_REST_Response( $result, 'unknown' === $outcome ? 409 : 400 );
		}

		return new WP_REST_Response( $result );
	}

	/**
	 * Append markdown to an existing wiki article.
	 */
	public static function append_article( WP_REST_Request $request ): WP_REST_Response {
		$id    = (int) $request->get_param( 'id' );
		$input = array(
			'slug'    => (string) $id,
			'content' => (string) $request->get_param( 'content' ),
		);

		if ( null !== $request->get_param( 'separator' ) ) {
			$input['separator'] = (string) $request->get_param( 'separator' );
		}

		$denied = self::ability_permission_error( 'intelligence/wiki-append', $input );
		if ( null !== $denied ) {
			return $denied;
		}
		$result = Intelligence_Wiki_Append_Ability::execute( $input );

		if ( empty( $result['success'] ) ) {
			return Intelligence_Rest_Response_Helper::error( (string) $result['message'], 400 );
		}

		return new WP_REST_Response( array(
			'article'        => $result['article'],
			'appended_chars' => $result['appended_chars'] ?? 0,
		) );
	}

	/**
	 * Surgically find-and-replace a unique substring in a wiki article.
	 *
	 * Zero-match and multi-match both return HTTP 400 with an
	 * `occurrences` field so API consumers can distinguish the two
	 * without parsing error messages.
	 */
	public static function patch_article( WP_REST_Request $request ): WP_REST_Response {
		$id    = (int) $request->get_param( 'id' );
		$input = array(
			'slug'    => (string) $id,
			'find'    => (string) $request->get_param( 'find' ),
			'replace' => (string) $request->get_param( 'replace' ),
		);

		$denied = self::ability_permission_error( 'intelligence/wiki-patch', $input );
		if ( null !== $denied ) {
			return $denied;
		}
		$result = Intelligence_Wiki_Patch_Ability::execute( $input );

		if ( empty( $result['success'] ) ) {
			$payload = array( 'error' => $result['message'] );
			if ( isset( $result['occurrences'] ) ) {
				$payload['occurrences'] = $result['occurrences'];
			}
			return new WP_REST_Response( $payload, 400 );
		}

		return new WP_REST_Response( array(
			'article'  => $result['article'],
			'replaced' => $result['replaced'] ?? 1,
		) );
	}

	/**
	 * Replace the body under a unique ATX heading.
	 *
	 * Zero-match and multi-match both return HTTP 400 with an
	 * `occurrences` field so API consumers can distinguish the two
	 * without parsing error messages.
	 */
	public static function replace_section_article( WP_REST_Request $request ): WP_REST_Response {
		$id    = (int) $request->get_param( 'id' );
		$input = array(
			'slug'    => (string) $id,
			'heading' => (string) $request->get_param( 'heading' ),
			'content' => (string) $request->get_param( 'content' ),
		);

		$denied = self::ability_permission_error( 'intelligence/wiki-replace-section', $input );
		if ( null !== $denied ) {
			return $denied;
		}
		$result = Intelligence_Wiki_Replace_Section_Ability::execute( $input );

		if ( empty( $result['success'] ) ) {
			$payload = array( 'error' => $result['message'] );
			if ( isset( $result['occurrences'] ) ) {
				$payload['occurrences'] = $result['occurrences'];
			}
			return new WP_REST_Response( $payload, 400 );
		}

		return new WP_REST_Response( array(
			'article'            => $result['article'],
			'section_start_line' => $result['section_start_line'],
			'section_end_line'   => $result['section_end_line'],
			'replaced_lines'     => $result['replaced_lines'],
		) );
	}

	/**
	 * Kick off a vault import. Delegates to
	 * `Intelligence_Wiki_Import_Ability::execute()` — which handles
	 * staging (preview=true) or direct apply (preview=false) itself.
	 *
	 * Zero-entity, bad-path, and unknown-source failures all return
	 * HTTP 400 with the structured `message` surfaced to the caller.
	 */
	public static function import_vault( WP_REST_Request $request ): WP_REST_Response {
		$input = array(
			'source'  => (string) $request->get_param( 'source' ),
			'path'    => (string) $request->get_param( 'path' ),
			'preview' => (bool) $request->get_param( 'preview' ),
			'status'  => (string) $request->get_param( 'status' ),
		);
		if ( null !== $request->get_param( 'parent' ) ) {
			$input['parent'] = (string) $request->get_param( 'parent' );
		}

		$denied = self::ability_permission_error( 'intelligence/wiki-import', $input );
		if ( null !== $denied ) {
			return $denied;
		}
		$result = Intelligence_Wiki_Import_Ability::execute( $input );

		$status = ! empty( $result['success'] ) ? 200 : 400;
		return new WP_REST_Response( $result, $status );
	}

	/**
	 * List normalized wiki review items for one root.
	 */
	public static function list_review_items( WP_REST_Request $request ): WP_REST_Response {
		$result = Intelligence_Wiki_Review_Items::list(
			array(
				'root'  => (string) $request->get_param( 'root' ),
				'limit' => (int) $request->get_param( 'limit' ),
			)
		);

		if ( $result instanceof WP_Error ) {
			return Intelligence_Rest_Response_Helper::error( $result->get_error_message(), 400 );
		}

		return new WP_REST_Response( $result );
	}

	/**
	 * Read one normalized wiki review item.
	 */
	public static function get_review_item( WP_REST_Request $request ): WP_REST_Response {
		$result = Intelligence_Wiki_Review_Items::get( (string) $request->get_param( 'action_id' ), (string) $request->get_param( 'root' ) );
		if ( $result instanceof WP_Error ) {
			return Intelligence_Rest_Response_Helper::error( $result->get_error_message(), 404 );
		}

		return new WP_REST_Response( $result );
	}

	/**
	 * Resolve one wiki review item through Data Machine PendingActions.
	 */
	public static function decide_review_item( WP_REST_Request $request ): WP_REST_Response {
		$result = Intelligence_Wiki_Review_Items::decide(
			(string) $request->get_param( 'action_id' ),
			(string) $request->get_param( 'root' ),
			(string) $request->get_param( 'decision' ),
			(string) $request->get_param( 'note' )
		);
		if ( $result instanceof WP_Error ) {
			return Intelligence_Rest_Response_Helper::error( $result->get_error_message(), 400 );
		}

		return new WP_REST_Response( $result );
	}

	// -- Helpers -------------------------------------------------------------

	/**
	 * Format a wiki post for list responses (no content body).
	 */
	private static function format_article_list_item( WP_Post $post ): array {
		$parent_title = '';
		if ( $post->post_parent ) {
			$parent = get_post( $post->post_parent );
			if ( $parent instanceof WP_Post ) {
				$parent_title = $parent->post_title;
			}
		}

		$item = array(
			'id'           => $post->ID,
			'title'        => $post->post_title,
			'slug'         => $post->post_name,
			'parent_id'    => $post->post_parent,
			'parent_title' => $parent_title,
			'path'         => self::build_path( $post ),
			'terms'        => Intelligence_Wiki_Helpers::article_terms( $post->ID ),
			'modified'     => $post->post_modified,
			'excerpt'      => wp_trim_words( $post->post_content, 30, '...' ),
		);

		if ( class_exists( 'Intelligence_Wiki_Attribution' ) ) {
			$item['last_editor'] = Intelligence_Wiki_Attribution::last_editor( $post );
		}

		return $item;
	}

	/**
	 * Build the full slug path for a wiki article.
	 */
	private static function build_path( WP_Post $post ): string {
		$parts   = array( $post->post_name );
		$current = $post;

		while ( $current->post_parent ) {
			$parent = get_post( $current->post_parent );
			if ( ! $parent instanceof WP_Post ) {
				break;
			}
			$current = $parent;
			array_unshift( $parts, $current->post_name );
		}

		return implode( '/', $parts );
	}

	// -- Argument schemas ----------------------------------------------------

	private static function create_args(): array {
		return array(
			'title'   => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'content' => array(
				'type'    => 'string',
				'default' => '',
			),
			'parent'  => array(
				'type'        => 'string',
				'description' => 'Parent article slug, ID, or path.',
			),
			'status'  => array(
				'type'    => 'string',
				'default' => 'publish',
				'enum'    => array( 'publish', 'draft', 'private' ),
			),
		);
	}

	private static function update_args(): array {
		return array(
			'title'   => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'content' => array(
				'type' => 'string',
			),
			'parent'  => array(
				'type'        => 'string',
				'description' => 'New parent slug, ID, or "0" for top-level.',
			),
			'status'  => array(
				'type' => 'string',
				'enum' => array( 'publish', 'draft', 'private' ),
			),
		);
	}

	private static function review_item_args(): array {
		return array(
			'action_id' => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
			'root'      => array(
				'type'              => 'string',
				'required'          => true,
				'sanitize_callback' => 'sanitize_text_field',
			),
		);
	}
}
