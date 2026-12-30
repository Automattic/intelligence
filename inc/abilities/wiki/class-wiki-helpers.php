<?php
/**
 * Wiki Helpers
 *
 * Shared utilities consumed by every per-verb wiki ability
 * (intelligence/wiki-*). Owns slug-path resolution, auto-stub parent
 * chain creation, article formatting, provenance resolution, observation
 * identity and calendar-parent scaffolding, status resolution, and
 * chronology date/bucket helpers.
 *
 * Every method here is static and pure (no instance state). Methods
 * that mutate WordPress (auto-stub create, calendar parent create) are
 * explicitly named `resolve_or_create_*`.
 *
 * @package Intelligence\Abilities\Wiki
 * @since   0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__, 2 ) . '/wiki/class-intelligence-wiki-post-path-resolver.php';

class Intelligence_Wiki_Helpers {

	// ------------------------------------------------------------------
	// Observation post meta keys
	// ------------------------------------------------------------------

	public const META_OBSERVATION_FLAG        = '_intelligence_observation';
	public const META_OBSERVATION_KEY         = '_intelligence_observation_key';
	public const META_OBSERVATION_SOURCE      = '_intelligence_observation_source';
	public const META_OBSERVATION_SOURCE_RANK = '_intelligence_observation_source_rank';
	public const META_OBSERVATION_OBSERVED_ON = '_intelligence_observation_observed_on';
	public const META_OBSERVATION_INGESTED_ON = '_intelligence_observation_ingested_on';
	public const META_OBSERVATION_CLAIM_KIND  = '_intelligence_observation_claim_kind';
	public const META_OBSERVATION_ACTORS      = '_intelligence_observation_actors';
	public const META_OBSERVATION_REFERENCES  = '_intelligence_observation_references';
	public const META_OBSERVATION_VISIBILITY  = '_intelligence_observation_visibility';
	public const META_OBSERVATION_PIPELINE    = '_intelligence_observation_pipeline_slug';

	public const META_CALENDAR_PARENT   = '_intelligence_observation_calendar_parent';
	public const META_AUTO_STUB         = '_intelligence_wiki_auto_stub';
	public const META_ORIGINAL_DATE_GMT = '_datamachine_original_date_gmt';

	public const CLAIM_KINDS = array(
		'release_announcement',
		'feature_introduction',
		'deprecation',
		'removal',
		'decision',
		'incident',
		'milestone',
		'campaign',
		'partnership',
		'org_change',
		'strategy_signal',
		'correction',
		'other',
	);

	public const SOURCE_RANKS = array( 'canonical', 'primary', 'secondary' );

	public const VISIBILITIES = array( 'public', 'internal', 'sensitive' );

	// ------------------------------------------------------------------
	// Article identity + path resolution
	// ------------------------------------------------------------------
	//
	/**
	 * Resolve a wiki article ID from a slug, path, or numeric ID string.
	 *
	 * WordPress-native wiki resolver. Accepts:
	 * - Numeric string: "42" → looks up by post ID
	 * - Simple slug: "shared-wikis-via-git" → looks up by post_name
	 * - Path: "architecture/shared-wikis-via-git" → resolves parent then child
	 *
	 * @param string $identifier Slug, path, or numeric ID.
	 * @return int|\WP_Error Post ID on success, WP_Error on failure.
	 */
	public static function resolve_article_id( string $identifier ) {
		return Intelligence_Wiki_Post_Path_Resolver::resolve( $identifier );
	}

	/**
	 * Resolve a slash-delimited parent path, creating missing intermediate
	 * nodes as empty auto-stub wiki articles.
	 *
	 * Stubs are stamped with `META_AUTO_STUB` so existing Intelligence
	 * maintenance pipelines and meta queries keep working.
	 *
	 * Idempotent: re-running with the same path finds existing nodes at
	 * each segment and creates none.
	 *
	 * New stubs are never more visible than the article that caused them:
	 * the leaf status is mapped through `auto_parent_status()`. Existing
	 * parents keep their status, except auto-created stubs that a published
	 * write passes through, which are published alongside it.
	 *
	 * @param string $slug_path   Slash-delimited slug path (e.g. "woocommerce/apis/rest-api").
	 * @param string $leaf_status Status of the article being written under the path.
	 * @return int|\WP_Error Leaf parent post ID on success, WP_Error on failure.
	 */
	public static function resolve_or_create_parent_path( string $slug_path, string $leaf_status = 'publish' ) {
		$parts = array_values(
			array_filter(
				array_map( 'trim', explode( '/', $slug_path ) )
			)
		);

		if ( empty( $parts ) ) {
			return new \WP_Error( 'invalid_path', 'Path is empty.' );
		}

		$stub_status = self::auto_parent_status( $leaf_status );
		$parent_id   = 0;
		foreach ( $parts as $slug ) {
			$resolved = Intelligence_Wiki_Post_Path_Resolver::resolve_or_create_stub(
				$slug,
				$parent_id,
				self::META_AUTO_STUB,
				array(
					'post_title'  => self::normalize_auto_stub_title( $slug, $parent_id, $slug_path, $parts ),
					'post_status' => $stub_status,
				)
			);

			if ( $resolved instanceof \WP_Error ) {
				return $resolved;
			}

			$parent_id = (int) $resolved;
			self::publish_generated_parent( $parent_id, $stub_status, self::META_AUTO_STUB );
		}

		return $parent_id;
	}

	/**
	 * Map an article status to the status of parents created on its behalf.
	 *
	 * Published articles keep publishing their parents. Private articles get
	 * private parents; every other non-public status (draft, pending, future,
	 * custom) gets draft parents so no new ancestor is publicly visible.
	 *
	 * @param string $leaf_status Status of the article being written.
	 * @return string Status for newly created parent nodes.
	 */
	public static function auto_parent_status( string $leaf_status ): string {
		$leaf_status = trim( $leaf_status );
		if ( 'publish' === $leaf_status || 'private' === $leaf_status ) {
			return $leaf_status;
		}

		return 'draft';
	}

	/**
	 * Publish a non-public generated parent when a published write passes through it.
	 *
	 * Only nodes stamped with the given generator marker are touched, so
	 * parents curated by hand keep whatever status they were given.
	 *
	 * @param int    $post_id     Parent post ID.
	 * @param string $stub_status Status requested for the current write's parents.
	 * @param string $marker_key  Generator marker meta key.
	 */
	private static function publish_generated_parent( int $post_id, string $stub_status, string $marker_key ): void {
		if ( 'publish' !== $stub_status || $post_id <= 0 ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post || ! in_array( $post->post_status, array( 'private', 'draft' ), true ) ) {
			return;
		}

		if ( '1' !== (string) get_post_meta( $post_id, $marker_key, true ) ) {
			return;
		}

		wp_update_post(
			array(
				'ID'          => $post_id,
				'post_status' => 'publish',
			)
		);
	}

	/**
	 * Whether a write target sits inside a wiki root subtree.
	 *
	 * Single confinement check for automated writes (pipeline upserts,
	 * maintenance reparents, staged mutations). Targets and roots may be a
	 * post ID (int) or a slash path (string); an empty root path or root ID 0
	 * means the write is unconfined.
	 * A target equal to the root counts as inside it.
	 *
	 * @param int|string $target Post ID, or slash path of the post/parent being written.
	 * @param int|string $root   Root post ID, or root slash path.
	 * @return bool
	 */
	public static function is_within_write_root( $target, $root ): bool {
		$root_path = self::write_root_path( $root );
		if ( null === $root_path ) {
			return false;
		}
		if ( '' === $root_path ) {
			return true;
		}

		$target_path = self::write_root_path( $target );
		if ( null === $target_path || '' === $target_path ) {
			return false;
		}

		return $target_path === $root_path || str_starts_with( $target_path, $root_path . '/' );
	}

	/**
	 * Normalize a post ID or slash path into a comparable wiki path.
	 *
	 * @param int|string $ref Post ID (int) or slash path (string).
	 * @return string|null Normalized path, '' for an empty reference, null when an ID does not resolve.
	 */
	private static function write_root_path( $ref ): ?string {
		if ( is_int( $ref ) ) {
			$post_id = $ref;
			if ( $post_id <= 0 ) {
				return '';
			}

			$post = get_post( $post_id );
			if ( ! $post instanceof \WP_Post || 'wiki' !== $post->post_type ) {
				return null;
			}

			$ref = self::build_path( $post );
		}

		$parts = array_values( array_filter( array_map(
			static fn( string $part ): string => sanitize_title( $part ),
			explode( '/', trim( (string) $ref, "/ \t\n\r\0\x0B" ) )
		) ) );

		return implode( '/', $parts );
	}

	/**
	 * Normalize the display title for an auto-created wiki parent stub.
	 *
	 * Slugs remain authoritative for identity/path stability; this only
	 * affects the generated post_title for newly-created stubs.
	 *
	 * @param string $slug      Slug segment being created.
	 * @param int    $parent_id Parent post ID, or 0 for a top-level root.
	 * @param string $slug_path Full requested slug path.
	 * @param array  $parts     Normalized slug path parts.
	 * @return string Display title for the generated stub.
	 */
	public static function normalize_auto_stub_title( string $slug, int $parent_id = 0, string $slug_path = '', array $parts = array() ): string {
		$title = ucwords( str_replace( array( '-', '_' ), ' ', $slug ) );

		/**
		 * Filters the generated display title for an auto-created wiki parent stub.
		 *
		 * @since 1.0.0
		 *
		 * @param string $title     Generated display title.
		 * @param string $slug      Slug segment being created.
		 * @param int    $parent_id Parent post ID, or 0 for a top-level root.
		 * @param string $slug_path Full requested slug path.
		 * @param array  $parts     Normalized slug path parts.
		 */
		return (string) apply_filters( 'intelligence_wiki_auto_stub_title', $title, $slug, $parent_id, $slug_path, $parts );
	}

	/**
	 * Resolve a `parent` reference for a write-side wiki ability.
	 *
	 * Single resolution rule for `create`, `update`, `upsert`, and `move`:
	 * - **Numeric ID** (`"42"`) — fail-fast via `resolve_article_id()`.
	 *   IDs name a specific post; if the caller supplied an ID, they
	 *   meant THAT post and a typo should error rather than silently
	 *   creating a stub at an unrelated location.
	 * - **Any string slug** (`"woocommerce"` or `"woocommerce/extensions"`)
	 *   — auto-create stubs as needed via
	 *   `resolve_or_create_parent_path()`. The slash-vs-no-slash
	 *   distinction is incidental — `resolve_or_create_stubs()` splits on
	 *   `/` and iterates one segment at a time, so `"woocommerce"` is
	 *   just a one-segment path.
	 *
	 * Earlier versions of these abilities branched on
	 * `str_contains($ref, '/')` and routed single-segment slugs through
	 * the fail-fast resolver, which forced operators to pre-create their
	 * mount point or hack around it with `"woocommerce/index"`. The
	 * fail-fast guard for slug parents was an accident of incremental
	 * implementation, not a deliberate semantic — the only meaningful
	 * distinction is **slug-vs-numeric-ID**.
	 *
	 * @param string $parent_ref  Numeric ID string OR slug OR slash-path.
	 * @param string $leaf_status Status of the article being written; bounds new stub visibility.
	 * @return int|\WP_Error Resolved (or freshly-created) parent post ID.
	 */
	public static function resolve_write_parent( string $parent_ref, string $leaf_status = 'publish' ) {
		if ( ctype_digit( $parent_ref ) ) {
			return self::resolve_article_id( $parent_ref );
		}

		$parent_id = self::resolve_or_create_parent_path( $parent_ref, $leaf_status );
		if ( is_int( $parent_id ) && self::is_withheld( $parent_id ) ) {
			return Intelligence_Wiki_Post_Path_Resolver::not_found( $parent_ref );
		}

		return $parent_id;
	}

	/**
	 * Whether an article's reader list hides it from the current principal.
	 *
	 * @param int $post_id Wiki post ID.
	 */
	public static function is_withheld( int $post_id ): bool {
		return Intelligence_Wiki_Post_Path_Resolver::is_withheld( $post_id );
	}

	// ------------------------------------------------------------------
	// Article output formatting
	// ------------------------------------------------------------------

	/**
	 * Format a wiki post for output.
	 *
	 * @param \WP_Post $post The wiki post.
	 * @return array Formatted article data.
	 */
	/** Shared schema for generic wiki taxonomy inputs. */
	public static function term_properties( bool $write = false ): array {
		$properties = array(
			'terms' => array(
				'type'                 => 'object',
				'description'          => 'Registered wiki taxonomy names (for example wiki_category, wiki_tag) mapped to lists of term slugs or IDs.',
				'additionalProperties' => array(
					'type'  => 'array',
					'items' => array( 'type' => array( 'string', 'integer' ) ),
				),
			),
		);
		if ( $write ) {
			$properties['terms_mode']           = array(
				'type' => 'string',
				'enum' => array( 'replace', 'merge' ),
			);
			$properties['create_missing_terms'] = array(
				'type'    => 'boolean',
				'default' => false,
			);
		}
		return $properties;
	}

	/** Normalize taxonomy slugs/IDs once for both writes and queries. */
	public static function normalize_terms( $raw, bool $assign = false, bool $create = false ) {
		if ( is_string( $raw ) ) {
			if ( '{' === substr( trim( $raw ), 0, 1 ) ) {
				$raw = json_decode( $raw, true );
			} else {
				$map = array();
				foreach ( explode( ',', $raw ) as $pair ) {
					$parts = explode( ':', $pair, 2 );
					if ( 2 !== count( $parts ) ) {
						return new \WP_Error( 'invalid_terms', 'Expected taxonomy:term pairs or a JSON object.' );
					}
					$map[ trim( $parts[0] ) ][] = trim( $parts[1] );
				}
				$raw = $map;
			}
		}
		if ( is_object( $raw ) ) {
			$raw = (array) $raw;
		}
		if ( ! is_array( $raw ) ) {
			return new \WP_Error( 'invalid_terms', 'Terms must be a taxonomy map.' );
		}
		$result = array();
		foreach ( $raw as $taxonomy => $values ) {
			// Earlier versions shared core category/post_tag with the wiki; accept those names for the wiki taxonomies.
			if ( is_string( $taxonomy ) && class_exists( 'Intelligence_Wiki_Taxonomies' ) && ! is_object_in_taxonomy( 'wiki', $taxonomy ) ) {
				$taxonomy = Intelligence_Wiki_Taxonomies::resolve_taxonomy( $taxonomy );
			}
			if ( ! is_string( $taxonomy ) || ! is_object_in_taxonomy( 'wiki', $taxonomy ) ) {
				return new \WP_Error( 'invalid_taxonomy', 'Taxonomy is not registered on wiki: ' . $taxonomy );
			}
			$tax = get_taxonomy( $taxonomy );
			if ( false === $tax ) {
				return new \WP_Error( 'invalid_taxonomy', 'Taxonomy is not registered on wiki: ' . $taxonomy );
			}
			if ( $assign && ! current_user_can( $tax->cap->assign_terms ) ) {
				return new \WP_Error( 'terms_forbidden', 'Cannot assign terms in ' . $taxonomy );
			}
			if ( ! is_array( $values ) || array_values( $values ) !== $values ) {
				return new \WP_Error( 'invalid_terms', 'Each taxonomy requires a list of slugs or IDs.' );
			}
			$result[ $taxonomy ] = array();
			foreach ( $values as $value ) {
				if ( ( ! is_int( $value ) && ! is_string( $value ) ) || '' === trim( (string) $value ) ) {
					return new \WP_Error( 'invalid_terms', 'Term must be a slug or ID.' );
				}
				$is_id = ctype_digit( (string) $value );
				$term  = get_term_by( $is_id ? 'id' : 'slug', $value, $taxonomy );
				if ( ! $term ) {
					if ( ! $assign || ! $create || $is_id ) {
						return new \WP_Error( 'term_not_found', 'Term not found in ' . $taxonomy . ': ' . $value );
					}
					if ( ! current_user_can( $tax->cap->manage_terms ) ) {
						return new \WP_Error( 'terms_forbidden', 'Cannot create terms in ' . $taxonomy );
					}
					// Defer creation until the write is applied (never during preview).
					$result[ $taxonomy ][] = (string) $value;
				} else {
					$result[ $taxonomy ][] = (int) $term->term_id;
				}
			}
		}
		return $result;
	}

	public static function terms_error( \WP_Error $error ): array {
		return array(
			'success' => false,
			'code'    => $error->get_error_code(),
			'message' => $error->get_error_message(),
		);
	}

	public static function apply_terms( int $post_id, array $terms, string $mode ) {
		foreach ( $terms as $taxonomy => $values ) {
			$ids = array();
			foreach ( $values as $value ) {
				if ( is_int( $value ) ) {
					$ids[] = $value;
					continue;
				}
				$created = wp_insert_term( $value, $taxonomy );
				if ( is_wp_error( $created ) ) {
					return $created;
				}
				$ids[] = (int) $created['term_id'];
			}
			$result = wp_set_object_terms( $post_id, $ids, $taxonomy, 'merge' === $mode );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		}
		return true;
	}

	public static function terms_query( array $terms ): array {
		$query = array( 'relation' => 'AND' );
		foreach ( $terms as $taxonomy => $ids ) {
			$query[] = array(
				'taxonomy'         => $taxonomy,
				'field'            => 'term_id',
				'terms'            => $ids,
				'include_children' => false,
			);
		}
		return count( $query ) > 1 ? $query : array();
	}

	public static function article_terms( int $post_id ): array {
		if ( ! function_exists( 'wp_get_object_terms' ) || ! function_exists( 'get_object_taxonomies' ) ) {
			return array();
		}
		$terms = wp_get_object_terms( $post_id, get_object_taxonomies( 'wiki' ) );
		if ( is_wp_error( $terms ) ) {
			return array();
		}
		return array_map( static function ( $term ): array {
			return array(
				'taxonomy' => $term->taxonomy,
				'id'       => (int) $term->term_id,
				'slug'     => $term->slug,
				'name'     => $term->name,
			);
		}, $terms );
	}

	public static function format_article( \WP_Post $post ): array {
		$parent_id    = (int) $post->post_parent;
		$parent_title = '';
		if ( $parent_id ) {
			$parent = get_post( $parent_id );
			if ( $parent instanceof \WP_Post ) {
				if ( ! class_exists( 'Intelligence_Wiki_Public_Read_Policy' ) || Intelligence_Wiki_Public_Read_Policy::can_read_wiki_result( $parent_id, (string) $parent->post_status, $parent ) ) {
					$parent_title = $parent->post_title;
				} else {
					// Parents the principal may not read are not referenced by ID or title.
					$parent_id = 0;
				}
			}
		}

		$path = self::build_path( $post );

		$article = array(
			'id'           => $post->ID,
			'terms'        => self::article_terms( $post->ID ),
			'title'        => $post->post_title,
			'slug'         => $post->post_name,
			'status'       => $post->post_status,
			'parent_id'    => $parent_id,
			'parent_title' => $parent_title,
			'path'         => $path,
			'modified'     => $post->post_modified,
			'modified_gmt' => $post->post_modified_gmt,
			'dateline'     => self::format_dateline( $post ),
		);

		if ( class_exists( 'Intelligence_Wiki_Roots' ) ) {
			$article['root'] = Intelligence_Wiki_Roots::for_path( $path );
		}

		$readers = class_exists( 'Intelligence_Wiki_Public_Read_Policy' ) ? Intelligence_Wiki_Public_Read_Policy::visible_readers( (int) $post->ID ) : null;
		if ( null !== $readers ) {
			$article['readers'] = $readers;
		}

		return $article;
	}

	/**
	 * Format source-date metadata for article presentation.
	 *
	 * The storage source is intentionally hidden from consumers. Themes and
	 * presentation layers receive a stable semantic contract: source date when
	 * available, otherwise the published date.
	 *
	 * @param \WP_Post $post The wiki post.
	 * @return array|null Formatted dateline data, or null when no valid date exists.
	 */
	public static function format_dateline( \WP_Post $post ): ?array {
		$source_date = function_exists( 'get_post_meta' )
			? trim( (string) get_post_meta( (int) $post->ID, self::META_ORIGINAL_DATE_GMT, true ) )
			: '';
		if ( '' !== $source_date ) {
			$timestamp = self::parse_gmt_timestamp( $source_date );
			$type      = 'source';
			$label     = function_exists( '__' ) ? __( 'Source date', 'intelligence' ) : 'Source date';
		} else {
			// Standalone consumers may provide a partial WP_Post test double.
			// @phpstan-ignore nullCoalesce.property
			$timestamp = self::parse_gmt_timestamp( (string) ( $post->post_date_gmt ?? '' ) );
			$type      = 'published';
			$label     = function_exists( '__' ) ? __( 'Published', 'intelligence' ) : 'Published';
		}

		if ( false === $timestamp ) {
			return null;
		}

		return array(
			'type'      => $type,
			'source'    => $type,
			'label'     => $label,
			'date_gmt'  => gmdate( 'Y-m-d H:i:s', $timestamp ),
			'datetime'  => gmdate( 'c', $timestamp ),
			'timestamp' => $timestamp,
		);
	}

	/**
	 * Return the presentation-safe dateline for a wiki article.
	 *
	 * @param int|\WP_Post $post Post ID or wiki post object.
	 * @return array|null Formatted dateline data, or null when no valid date exists.
	 */
	public static function article_dateline( $post ): ?array {
		if ( $post instanceof \WP_Post ) {
			return self::format_dateline( $post );
		}

		$post = function_exists( 'get_post' ) ? get_post( (int) $post ) : null;
		return $post instanceof \WP_Post ? self::format_dateline( $post ) : null;
	}

	/**
	 * Parse a GMT date string into a Unix timestamp.
	 *
	 * @param string $date Date string.
	 * @return int|false Unix timestamp, or false when invalid.
	 */
	private static function parse_gmt_timestamp( string $date ) {
		$date = trim( $date );
		if ( '' === $date || '0000-00-00 00:00:00' === $date ) {
			return false;
		}

		$has_timezone = 1 === preg_match( '/(?:Z|[+-]\d{2}:?\d{2})$/', $date );
		$timestamp    = strtotime( $has_timezone ? $date : $date . ' UTC' );

		return $timestamp;
	}

	/**
	 * Build the full path for a wiki article (e.g. "architecture/shared-wikis-via-git").
	 *
	 * An ancestor the reader list hides ends the path like a missing one.
	 *
	 * @param \WP_Post $post The wiki post.
	 * @return string Full slug path.
	 */
	public static function build_path( \WP_Post $post ): string {
		$parts   = array( $post->post_name );
		$current = $post;

		while ( $current->post_parent ) {
			$current = get_post( $current->post_parent );
			if ( ! $current instanceof \WP_Post || self::is_withheld( (int) $current->ID ) ) {
				break;
			}
			array_unshift( $parts, $current->post_name );
		}

		return implode( '/', $parts );
	}

	// ------------------------------------------------------------------
	// Post status helpers
	// ------------------------------------------------------------------

	/**
	 * Resolve the post status to use when creating an article.
	 *
	 * Resolution order:
	 *   1. Explicit `status` in the input.
	 *   2. Per-agent config `wiki_default_status`.
	 *   3. `intelligence_wiki_default_status` filter (default "publish").
	 *
	 * Invalid values at any layer fall through to the next.
	 *
	 * @param array $input Create input.
	 * @return string A valid post status slug.
	 */
	public static function resolve_create_status( array $input ): string {
		if ( isset( $input['status'] ) ) {
			$explicit = self::sanitize_write_status( $input['status'] );
			if ( null !== $explicit ) {
				return $explicit;
			}
		}

		if ( class_exists( 'Intelligence_Config' ) ) {
			$agent_slug = isset( $input['agent_slug'] ) ? (string) $input['agent_slug'] : '';
			// An agent the caller may not use falls back to the default agent's config.
			if ( ! \Intelligence_Config::can_access_agent_slug( $agent_slug ) ) {
				$agent_slug = '';
			}
			$configured = \Intelligence_Config::get_value( 'wiki_default_status', $agent_slug, '' );

			if ( is_string( $configured ) && '' !== $configured ) {
				$sanitized = self::sanitize_write_status( $configured );
				if ( null !== $sanitized ) {
					return $sanitized;
				}
			}
		}

		/**
		 * Default post status for newly created wiki articles.
		 *
		 * @since 1.0.0
		 *
		 * @param string $status Default status. Defaults to "publish".
		 * @param array  $input  Full create input array.
		 */
		$default = (string) apply_filters( 'intelligence_wiki_default_status', 'publish', $input );

		$default = self::sanitize_write_status( $default );
		return $default ?? 'publish';
	}

	/**
	 * Resolve a post_status query parameter for read-side queries.
	 *
	 * Default is "publish" — read-side queries never leak private content
	 * without explicit opt-in. Accepts a single status or "any" to
	 * include all non-trash statuses.
	 *
	 * @param array $input Action input.
	 * @return string|array Status value suitable for WP_Query / get_posts().
	 */
	public static function resolve_query_status( array $input ) {
		// When no status is requested, privileged principals (authenticated
		// agents/admins, e.g. WP-CLI) default to seeing all of their own
		// non-trash articles — private is the norm for a personal knowledge
		// base. Anonymous/public callers stay clamped to published content so
		// read-side queries never leak private articles.
		$has_status = isset( $input['status'] )
			&& is_string( $input['status'] )
			&& '' !== trim( $input['status'] );

		if ( ! $has_status ) {
			return self::can_read_non_public_statuses() ? 'any' : 'publish';
		}

		$status = trim( $input['status'] );

		if ( ! self::can_read_non_public_statuses() ) {
			return 'publish';
		}

		if ( 'any' === strtolower( $status ) ) {
			return 'any';
		}

		$sanitized = self::sanitize_write_status( $status );
		return $sanitized ?? 'publish';
	}

	/**
	 * Whether the current principal may read a returned wiki post status.
	 *
	 * Public wiki retrieval tools are available to anonymous frontend chat, so
	 * read-side helpers must clamp those callers to published articles.
	 *
	 * @param string $status Post status.
	 * @return bool
	 */
	public static function can_read_status( string $status ): bool {
		return 'publish' === $status || self::can_read_non_public_statuses();
	}

	/**
	 * Whether the current principal may request drafts/private wiki rows.
	 *
	 * @return bool
	 */
	private static function can_read_non_public_statuses(): bool {
		return Intelligence_Wiki_Public_Read_Policy::can_read_non_public_statuses();
	}

	/**
	 * Validate a write-side post status against WordPress's registered list.
	 *
	 * Excludes "trash" and "auto-draft" — neither make sense as an
	 * explicit write target via this ability.
	 *
	 * @param mixed $status Candidate status (string expected).
	 * @return string|null Sanitized status, or null if invalid.
	 */
	public static function sanitize_write_status( $status ): ?string {
		if ( ! is_string( $status ) ) {
			return null;
		}

		$status = trim( $status );
		if ( '' === $status ) {
			return null;
		}

		$registered = get_post_stati();
		$blocked    = array( 'trash', 'auto-draft' );

		if ( ! isset( $registered[ $status ] ) || in_array( $status, $blocked, true ) ) {
			return null;
		}

		return $status;
	}

	// ------------------------------------------------------------------
	// Provenance (agent / pipeline / flow)
	// ------------------------------------------------------------------

	/**
	 * Resolve the set of flow IDs that the list action should restrict to.
	 *
	 * @param array $input List input including optional 'agent' + 'pipeline'.
	 * @return null|int[]|\WP_Error null if no filter; int[] of flow ids;
	 *                              empty array if filter resolved but no
	 *                              matching flows; WP_Error on resolve failure.
	 */
	public static function resolve_provenance_flow_ids( array $input ) {
		$agent    = trim( (string) ( $input['agent'] ?? '' ) );
		$pipeline = trim( (string) ( $input['pipeline'] ?? '' ) );

		if ( '' === $agent && '' === $pipeline ) {
			return null;
		}

		if ( ! class_exists( '\DataMachine\Core\Database\Flows\Flows' )
			|| ! class_exists( '\DataMachine\Core\Database\Pipelines\Pipelines' )
			|| ! class_exists( '\DataMachine\Core\WordPress\PostTracking' )
		) {
			return new \WP_Error(
				Intelligence_Runtime_Capabilities::DATA_MACHINE_REQUIRED,
				Intelligence_Runtime_Capabilities::data_machine_required_message( 'Agent/pipeline filtering' )
			);
		}

		if ( '' !== $pipeline ) {
			$pipeline_id = self::resolve_pipeline_id( $pipeline );
			if ( $pipeline_id instanceof \WP_Error ) {
				return $pipeline_id;
			}

			if ( '' !== $agent ) {
				$agent_id = self::resolve_agent_id( $agent );
				if ( $agent_id instanceof \WP_Error ) {
					return $agent_id;
				}
			}

			return array_values( array_map(
				'intval',
				// @phpstan-ignore-next-line Data Machine is an optional runtime dependency with newer methods than CI stubs expose.
				(array) \DataMachine\Core\WordPress\PostTracking::getFlowIdsForPipeline( $pipeline_id )
			) );
		}

		$agent_id = self::resolve_agent_id( $agent );
		if ( $agent_id instanceof \WP_Error ) {
			return $agent_id;
		}

		// @phpstan-ignore-next-line Data Machine is an optional runtime dependency with newer methods than CI stubs expose.
		$pipelines = ( new \DataMachine\Core\Database\Pipelines\Pipelines() )->get_pipelines_list( null, $agent_id );

		$flow_ids = array();
		foreach ( $pipelines as $row ) {
			$pipeline_id = (int) ( $row['pipeline_id'] ?? 0 );
			if ( $pipeline_id <= 0 ) {
				continue;
			}
			$flow_ids = array_merge(
				$flow_ids,
				// @phpstan-ignore-next-line Data Machine is an optional runtime dependency with newer methods than CI stubs expose.
				\DataMachine\Core\WordPress\PostTracking::getFlowIdsForPipeline( $pipeline_id )
			);
		}

		return array_values( array_unique( array_map( 'intval', $flow_ids ) ) );
	}

	/**
	 * Resolve an agent identifier (slug or numeric ID) to an agent_id.
	 *
	 * @param string $identifier Agent slug or numeric ID as string.
	 * @return int|\WP_Error Agent ID on success, WP_Error on unknown agent.
	 */
	public static function resolve_agent_id( string $identifier ) {
		if ( ! class_exists( '\DataMachine\Core\Database\Agents\Agents' ) ) {
			return new \WP_Error( Intelligence_Runtime_Capabilities::DATA_MACHINE_REQUIRED, Intelligence_Runtime_Capabilities::data_machine_required_message( 'Agent filtering' ) );
		}

		$agents_class = '\DataMachine\Core\Database\Agents\Agents';
		// @phpstan-ignore-next-line Dependency is guarded above but absent in CI scoped lint.
		$agents_db = new $agents_class();

		if ( is_numeric( $identifier ) ) {
			$agent = $agents_db->get_agent( (int) $identifier );
		} else {
			// @phpstan-ignore-next-line Data Machine is an optional runtime dependency with newer methods than CI stubs expose.
			$agent = $agents_db->get_by_slug( $identifier );
		}

		if ( ! $agent ) {
			return new \WP_Error( 'agent_not_found', "Agent not found: {$identifier}" );
		}

		return (int) ( $agent['agent_id'] ?? 0 );
	}

	/**
	 * Resolve a pipeline identifier (name or numeric ID) to a pipeline_id.
	 *
	 * Pipeline names are matched case-insensitively but must match exactly
	 * — no partial/fuzzy matching, to avoid ambiguity.
	 *
	 * @param string $identifier Pipeline name or numeric ID as string.
	 * @return int|\WP_Error Pipeline ID on success, WP_Error on unknown pipeline.
	 */
	public static function resolve_pipeline_id( string $identifier ) {
		if ( ! class_exists( '\DataMachine\Core\Database\Pipelines\Pipelines' ) ) {
			return new \WP_Error( Intelligence_Runtime_Capabilities::DATA_MACHINE_REQUIRED, Intelligence_Runtime_Capabilities::data_machine_required_message( 'Pipeline filtering' ) );
		}

		$pipelines_class = '\DataMachine\Core\Database\Pipelines\Pipelines';
		// @phpstan-ignore-next-line Dependency is guarded above but absent in CI scoped lint.
		$pipelines_db = new $pipelines_class();

		if ( is_numeric( $identifier ) ) {
			// @phpstan-ignore-next-line Data Machine is an optional runtime dependency with newer methods than CI stubs expose.
			$pipeline = $pipelines_db->get_pipeline( (int) $identifier );
			if ( $pipeline ) {
				return (int) ( $pipeline['pipeline_id'] ?? $identifier );
			}
			return new \WP_Error( 'pipeline_not_found', "Pipeline not found: {$identifier}" );
		}

		// @phpstan-ignore-next-line Data Machine is an optional runtime dependency with newer methods than CI stubs expose.
		foreach ( $pipelines_db->get_pipelines_list() as $row ) {
			if ( strcasecmp( (string) ( $row['pipeline_name'] ?? '' ), $identifier ) === 0 ) {
				return (int) $row['pipeline_id'];
			}
		}

		return new \WP_Error( 'pipeline_not_found', "Pipeline not found: {$identifier}" );
	}

	/**
	 * Derive the agent + pipeline that produced a given wiki post.
	 *
	 * Uses `_datamachine_post_flow_id` (stamped by DM's PostTracking) to
	 * JOIN through datamachine_flows to the owning pipeline and agent.
	 * Returns null values when the post has no DM origin (human-authored),
	 * when DM is not active, or when the originating flow is gone.
	 *
	 * @param int $post_id Wiki article post ID.
	 * @return array { flow_id, pipeline_id, pipeline_name, agent_id, agent_slug }
	 */
	public static function resolve_post_provenance( int $post_id ): array {
		$empty = array(
			'flow_id'       => null,
			'pipeline_id'   => null,
			'pipeline_name' => null,
			'agent_id'      => null,
			'agent_slug'    => null,
		);

		$flow_id = (int) get_post_meta( $post_id, '_datamachine_post_flow_id', true );
		if ( $flow_id <= 0 ) {
			return $empty;
		}

		if ( ! class_exists( '\DataMachine\Core\Database\Flows\Flows' ) ) {
			return array_merge( $empty, array( 'flow_id' => $flow_id ) );
		}

		$flows_class = '\DataMachine\Core\Database\Flows\Flows';
		$flow        = ( new $flows_class() )->get_flow( $flow_id );
		if ( ! $flow ) {
			return array_merge( $empty, array( 'flow_id' => $flow_id ) );
		}

		$pipeline_id = (int) ( $flow['pipeline_id'] ?? 0 );
		$agent_id    = (int) ( $flow['agent_id'] ?? 0 );

		$pipeline_name = null;
		if ( $pipeline_id > 0 && class_exists( '\DataMachine\Core\Database\Pipelines\Pipelines' ) ) {
			$pipelines_class = '\DataMachine\Core\Database\Pipelines\Pipelines';
			$pipelines_db    = new $pipelines_class();
			// @phpstan-ignore-next-line Data Machine is an optional runtime dependency with newer methods than CI stubs expose.
			$pipeline = $pipelines_db->get_pipeline( $pipeline_id );
			if ( $pipeline ) {
				$pipeline_name = $pipeline['pipeline_name'] ?? null;
			}
		}

		$agent_slug = null;
		if ( $agent_id > 0 && class_exists( '\DataMachine\Core\Database\Agents\Agents' ) ) {
			$agents_class = '\DataMachine\Core\Database\Agents\Agents';
			$agent        = ( new $agents_class() )->get_agent( $agent_id );
			if ( $agent ) {
				$agent_slug = $agent['agent_slug'] ?? null;
			}
		}

		return array(
			'flow_id'       => $flow_id,
			'pipeline_id'   => $pipeline_id > 0 ? $pipeline_id : null,
			'pipeline_name' => $pipeline_name,
			'agent_id'      => $agent_id > 0 ? $agent_id : null,
			'agent_slug'    => $agent_slug,
		);
	}

	/**
	 * Build a human-readable description of active list filters for output.
	 *
	 * @param array $input List input.
	 * @return array { agent, pipeline, description }
	 */
	public static function describe_list_filters( array $input ): array {
		$agent    = trim( (string) ( $input['agent'] ?? '' ) );
		$pipeline = trim( (string) ( $input['pipeline'] ?? '' ) );

		$parts = array();
		if ( '' !== $agent ) {
			$parts[] = "agent={$agent}";
		}
		if ( '' !== $pipeline ) {
			$parts[] = "pipeline={$pipeline}";
		}

		return array(
			'agent'       => '' !== $agent ? $agent : null,
			'pipeline'    => '' !== $pipeline ? $pipeline : null,
			'description' => implode( ', ', $parts ),
		);
	}

	// ------------------------------------------------------------------
	// Observation-specific helpers
	// ------------------------------------------------------------------

	/**
	 * Sanitize an array input into a list of unique bare slugs.
	 *
	 * Accepts either an array or a comma-separated string. Strips
	 * [[brackets]] in case a caller accidentally passes wikilink syntax.
	 *
	 * @param mixed $raw Input value.
	 * @return array<int,string>
	 */
	public static function sanitize_slug_list( $raw ): array {
		if ( is_string( $raw ) ) {
			$raw = array_map( 'trim', explode( ',', $raw ) );
		}
		if ( ! is_array( $raw ) ) {
			return array();
		}
		$out = array();
		foreach ( $raw as $item ) {
			if ( ! is_string( $item ) ) {
				continue;
			}
			$clean = trim( $item );
			$clean = preg_replace( '/^\[\[|\]\]$/', '', $clean );
			$clean = trim( (string) $clean );
			if ( '' === $clean ) {
				continue;
			}
			$out[] = $clean;
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * Format observation meta for response payloads.
	 *
	 * Decodes the JSON-encoded array meta (actors, references) back to
	 * arrays for API consumers. Returns an empty associative array if
	 * the post is not an observation.
	 *
	 * @param int $post_id Post ID.
	 * @return array Observation-specific metadata.
	 */
	public static function format_observation_meta( int $post_id ): array {
		if ( '1' !== get_post_meta( $post_id, self::META_OBSERVATION_FLAG, true ) ) {
			return array();
		}
		$decode = static function ( string $raw ): array {
			if ( '' === $raw ) {
				return array();
			}
			$decoded = json_decode( $raw, true );
			return is_array( $decoded ) ? $decoded : array();
		};
		return array(
			'key'           => (string) get_post_meta( $post_id, self::META_OBSERVATION_KEY, true ),
			'source'        => (string) get_post_meta( $post_id, self::META_OBSERVATION_SOURCE, true ),
			'source_rank'   => (string) get_post_meta( $post_id, self::META_OBSERVATION_SOURCE_RANK, true ),
			'observed_on'   => (string) get_post_meta( $post_id, self::META_OBSERVATION_OBSERVED_ON, true ),
			'ingested_on'   => (string) get_post_meta( $post_id, self::META_OBSERVATION_INGESTED_ON, true ),
			'claim_kind'    => (string) get_post_meta( $post_id, self::META_OBSERVATION_CLAIM_KIND, true ),
			'actors'        => $decode( (string) get_post_meta( $post_id, self::META_OBSERVATION_ACTORS, true ) ),
			'references'    => $decode( (string) get_post_meta( $post_id, self::META_OBSERVATION_REFERENCES, true ) ),
			'visibility'    => (string) get_post_meta( $post_id, self::META_OBSERVATION_VISIBILITY, true ),
			'pipeline_slug' => (string) get_post_meta( $post_id, self::META_OBSERVATION_PIPELINE, true ),
		);
	}

	/**
	 * Compute an idempotency key for an observation.
	 *
	 * SHA1 of `source | observed_on | claim_kind | sanitize_title(title)`.
	 *
	 * @param string $source      Observation source URL.
	 * @param string $observed_on YYYY-MM-DD.
	 * @param string $claim_kind  One of the closed taxonomy values.
	 * @param string $title       Observation title.
	 * @return string 40-character lowercase hex SHA1.
	 */
	public static function compute_observation_key( string $source, string $observed_on, string $claim_kind, string $title ): string {
		return sha1( implode( '|', array(
			$source,
			$observed_on,
			$claim_kind,
			sanitize_title( $title ),
		) ) );
	}

	/**
	 * Find an existing observation by idempotency key.
	 *
	 * @param string $key Key from compute_observation_key().
	 * @return int|null Post ID if found, null otherwise.
	 */
	public static function find_observation_by_key( string $key ): ?int {
		$found = get_posts( array(
			'post_type'      => 'wiki',
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'meta_key'       => self::META_OBSERVATION_KEY,
			'meta_value'     => $key,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		) );
		return empty( $found ) ? null : (int) $found[0];
	}

	/**
	 * Validate an observed_on date string.
	 *
	 * Accepts YYYY-MM-DD. Rejects invalid dates, future dates > 1 day
	 * ahead of server UTC, and anything older than 1970.
	 *
	 * @param string $raw Input date.
	 * @return string|\WP_Error Normalized YYYY-MM-DD or WP_Error.
	 */
	public static function validate_observation_date( string $raw ) {
		if ( '' === $raw ) {
			return new \WP_Error( 'observe_missing_date', 'observed_on (YYYY-MM-DD) is required for observe.' );
		}
		if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ) {
			return new \WP_Error( 'observe_bad_date', "observed_on must be YYYY-MM-DD, got: {$raw}" );
		}
		$parts = explode( '-', $raw );
		if ( ! checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] ) ) {
			return new \WP_Error( 'observe_bad_date', "observed_on is not a real date: {$raw}" );
		}
		$ts = strtotime( $raw . ' 00:00:00 UTC' );
		if ( false === $ts ) {
			return new \WP_Error( 'observe_bad_date', "observed_on could not be parsed: {$raw}" );
		}
		$now = time();
		if ( $ts > $now + DAY_IN_SECONDS ) {
			return new \WP_Error( 'observe_future_date', "observed_on is in the future: {$raw}" );
		}
		if ( $ts < strtotime( '1970-01-01 00:00:00 UTC' ) ) {
			return new \WP_Error( 'observe_ancient_date', "observed_on is before 1970: {$raw}" );
		}
		return $raw;
	}

	/**
	 * Resolve or create the /observations/YYYY/MM/DD calendar parent chain.
	 *
	 * Creates the chain idempotently. Calendar parents are flagged
	 * META_CALENDAR_PARENT so tree/list can hide them alongside the
	 * observation leaves.
	 *
	 * @param string $observed_on YYYY-MM-DD.
	 * @param string $leaf_status Status of the observation; bounds new calendar node visibility.
	 * @return int|\WP_Error Day-parent post ID, or WP_Error on failure.
	 */
	public static function resolve_or_create_observation_parent( string $observed_on, string $leaf_status = 'publish' ) {
		list( $year, $month, $day ) = explode( '-', $observed_on );

		$status = self::auto_parent_status( $leaf_status );

		$root = self::resolve_or_create_calendar_node( 'observations', 'Observations', 0, true, $status );
		if ( $root instanceof \WP_Error ) {
			return $root;
		}

		$year_id = self::resolve_or_create_calendar_node( $year, $year, $root, true, $status );
		if ( $year_id instanceof \WP_Error ) {
			return $year_id;
		}

		$month_id = self::resolve_or_create_calendar_node( $year . '-' . $month, $year . '-' . $month, $year_id, true, $status );
		if ( $month_id instanceof \WP_Error ) {
			return $month_id;
		}

		$day_id = self::resolve_or_create_calendar_node( $observed_on, $observed_on, $month_id, true, $status );
		if ( $day_id instanceof \WP_Error ) {
			return $day_id;
		}

		return $day_id;
	}

	/**
	 * Get-or-create a single calendar node.
	 *
	 * @param string $slug         Slug (literal — not sanitized further).
	 * @param string $title        Title.
	 * @param int    $parent_id    Parent post ID.
	 * @param bool   $flag_as_node Whether to mark as calendar parent (vs root).
	 * @param string $status       Status for a newly created node (see `auto_parent_status()`).
	 * @return int|\WP_Error Post ID.
	 */
	public static function resolve_or_create_calendar_node( string $slug, string $title, int $parent_id, bool $flag_as_node, string $status = 'publish' ) {
		$status = self::auto_parent_status( $status );

		$found = get_posts( array(
			'post_type'      => 'wiki',
			'post_status'    => 'any',
			'name'           => $slug,
			'post_parent'    => $parent_id,
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		) );
		if ( ! empty( $found ) ) {
			self::publish_generated_parent( (int) $found[0], $status, self::META_CALENDAR_PARENT );
			return (int) $found[0];
		}

		$new_id = wp_insert_post( array(
			'post_type'      => 'wiki',
			'post_title'     => $title,
			'post_name'      => $slug,
			'post_parent'    => $parent_id,
			'post_status'    => $status,
			'post_content'   => '',
			'comment_status' => 'closed',
			'ping_status'    => 'closed',
		), true );

		if ( $new_id instanceof \WP_Error ) {
			return $new_id;
		}

		if ( $flag_as_node ) {
			update_post_meta( (int) $new_id, self::META_CALENDAR_PARENT, '1' );
		}

		return (int) $new_id;
	}

	// ------------------------------------------------------------------
	// Chronology helpers
	// ------------------------------------------------------------------

	/**
	 * Parse a chronology date input.
	 *
	 * Accepts absolute `YYYY-MM-DD` or relative `Nd` / `Nw` / `Nm` / `Ny`
	 * offsets from `$anchor`.
	 *
	 * @param string      $raw    Input string.
	 * @param string      $field  Field name for error messages.
	 * @param string|null $anchor Reference date for relative offsets
	 *                            (YYYY-MM-DD). Defaults to today UTC.
	 * @return string|\WP_Error Normalized YYYY-MM-DD or error.
	 */
	public static function parse_chronology_date( string $raw, string $field, ?string $anchor = null ) {
		$raw = trim( $raw );
		if ( '' === $raw ) {
			return new \WP_Error( 'chronology_empty', "{$field} must not be empty." );
		}
		$anchor_date = $anchor ?? gmdate( 'Y-m-d' );

		if ( preg_match( '/^(\d+)([dwmy])$/i', $raw, $m ) ) {
			$n    = (int) $m[1];
			$unit = strtolower( $m[2] );
			$spec = match ( $unit ) {
				'd' => "-{$n} days",
				'w' => "-{$n} weeks",
				'm' => "-{$n} months",
				'y' => "-{$n} years",
				default => null,
			};
			if ( null === $spec ) {
				return new \WP_Error( 'chronology_bad_relative', "{$field} relative offset not parseable: {$raw}" );
			}
			$ts = strtotime( $anchor_date . ' ' . $spec . ' UTC' );
			if ( false === $ts ) {
				return new \WP_Error( 'chronology_bad_relative', "{$field} relative offset not parseable: {$raw}" );
			}
			return gmdate( 'Y-m-d', $ts );
		}

		if ( preg_match( '/^\d{4}-\d{2}-\d{2}$/', $raw ) ) {
			$parts = explode( '-', $raw );
			if ( ! checkdate( (int) $parts[1], (int) $parts[2], (int) $parts[0] ) ) {
				return new \WP_Error( 'chronology_bad_date', "{$field} is not a real date: {$raw}" );
			}
			return $raw;
		}

		return new \WP_Error( 'chronology_bad_format', "{$field} must be YYYY-MM-DD or relative like `7d`, `2w`, `3m`, `1y` — got: {$raw}" );
	}

	/**
	 * Compute the bucket label for an event timestamp under a given grouping.
	 *
	 * Labels sort chronologically as strings:
	 *  - day:   `YYYY-MM-DD`
	 *  - week:  `YYYY-Www`   (ISO week)
	 *  - month: `YYYY-MM`
	 *
	 * @param string $timestamp MySQL datetime (UTC).
	 * @param string $group     day|week|month.
	 * @return string Label.
	 */
	public static function chronology_bucket_label( string $timestamp, string $group ): string {
		$ts = strtotime( $timestamp . ' UTC' );
		if ( false === $ts ) {
			return $timestamp;
		}
		return match ( $group ) {
			'week'  => gmdate( 'o-\WW', $ts ),
			'month' => gmdate( 'Y-m', $ts ),
			default => gmdate( 'Y-m-d', $ts ),
		};
	}

	/**
	 * Assemble a chronology event entry for a single post.
	 *
	 * @param \WP_Post $post        Wiki post.
	 * @param string   $event_kind  `observed` | `updated`.
	 * @param string   $occurred_at MySQL datetime used for bucketing.
	 * @return array
	 */
	public static function build_chronology_event( \WP_Post $post, string $event_kind, string $occurred_at ): array {
		$is_obs      = '1' === (string) get_post_meta( $post->ID, self::META_OBSERVATION_FLAG, true );
		$claim_kind  = $is_obs ? (string) get_post_meta( $post->ID, self::META_OBSERVATION_CLAIM_KIND, true ) : '';
		$pipeline    = $is_obs ? (string) get_post_meta( $post->ID, self::META_OBSERVATION_PIPELINE, true ) : '';
		$source_rank = $is_obs ? (string) get_post_meta( $post->ID, self::META_OBSERVATION_SOURCE_RANK, true ) : '';

		$event = array(
			'id'             => $post->ID,
			'title'          => $post->post_title,
			'slug'           => $post->post_name,
			'path'           => self::build_path( $post ),
			'event_kind'     => $event_kind,
			'occurred_at'    => $occurred_at,
			'is_observation' => $is_obs,
		);

		if ( $is_obs ) {
			$event['claim_kind']  = $claim_kind;
			$event['source_rank'] = $source_rank;
			if ( '' !== $pipeline ) {
				$event['pipeline_slug'] = $pipeline;
			}
		}

		return $event;
	}

	/**
	 * Expand a parent post ID into the full subtree (self + descendants).
	 *
	 * @param int $parent_id Root of the subtree.
	 * @return int[] IDs of the root + every descendant.
	 */
	public static function expand_parent_subtree( int $parent_id ): array {
		$all      = array( $parent_id );
		$frontier = array( $parent_id );
		while ( ! empty( $frontier ) ) {
			$children = get_posts( array(
				'post_type'       => 'wiki',
				'post_status'     => 'any',
				'post_parent__in' => $frontier,
				'posts_per_page'  => -1,
				'fields'          => 'ids',
				'no_found_rows'   => true,
			) );
			if ( empty( $children ) ) {
				break;
			}
			$frontier = array_diff( $children, $all );
			$all      = array_merge( $all, $frontier );
		}
		return array_values( array_unique( $all ) );
	}

	/**
	 * Apply the wiki content allowlist to stored post_content for output.
	 *
	 * Uses the same sanitiser as the wiki write filter, so content stored
	 * before write-time sanitising is filtered the same way on read.
	 *
	 * @param string $post_content Stored markdown.
	 * @return string
	 */
	public static function stored_content( string $post_content ): string {
		return class_exists( 'Intelligence_Wiki_Format' )
			? Intelligence_Wiki_Format::sanitize_markdown( $post_content )
			: $post_content;
	}

	/**
	 * Convert wiki post_content to readable plain text for search snippets.
	 *
	 * Wiki post_content is markdown (see `Intelligence_Wiki_Format`). Strips tags
	 * and normalizes whitespace for snippet extraction. Text that decodes back
	 * into markup is passed through the wiki content allowlist.
	 *
	 * @param string $post_content Markdown post content.
	 * @return string Plain text suitable for snippet extraction.
	 */
	public static function to_plain_text( string $post_content ): string {
		if ( '' === trim( $post_content ) ) {
			return '';
		}

		$text = wp_strip_all_tags( $post_content );
		$text = self::stored_content( html_entity_decode( $text, ENT_QUOTES | ENT_HTML5, 'UTF-8' ) );

		return trim( (string) preg_replace( '/\s+/', ' ', $text ) );
	}
}
