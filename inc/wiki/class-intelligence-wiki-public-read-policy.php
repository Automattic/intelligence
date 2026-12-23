<?php
/**
 * Shared public wiki read policy.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Intelligence_Wiki_Graph_Normalizer' ) ) {
	require_once __DIR__ . '/class-intelligence-wiki-graph-normalizer.php';
}

/**
 * Centralizes read-only wiki access decisions for REST and abilities.
 */
class Intelligence_Wiki_Public_Read_Policy {

	/**
	 * Public wiki visibility mode.
	 */
	public const VISIBILITY_PUBLIC = 'public';

	/**
	 * Private wiki visibility mode.
	 */
	public const VISIBILITY_PRIVATE = 'private';

	/**
	 * Post meta holding the users and roles an article is limited to, as
	 * `array( 'users' => int[], 'roles' => string[] )`.
	 */
	public const META_READERS = '_intelligence_wiki_readers';

	/**
	 * Default graph node limit for principals that cannot see omitted results.
	 */
	public const PUBLIC_GRAPH_DEFAULT_LIMIT = 200;

	/**
	 * Maximum graph node limit for principals that cannot see omitted results.
	 */
	public const PUBLIC_GRAPH_MAX_LIMIT = 500;

	/**
	 * Return the configured wiki corpus visibility. The wiki is private until a
	 * site deliberately sets it to `public`.
	 */
	public static function get_wiki_visibility(): string {
		$visibility = function_exists( 'get_option' )
			? (string) get_option( 'intelligence_wiki_visibility', self::VISIBILITY_PRIVATE )
			: self::VISIBILITY_PRIVATE;

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters wiki corpus visibility.
			 *
			 * Supported values are `private` (the default) and `public`. Private
			 * closes public-facing surfaces while leaving admin/REST editing
			 * available to capable users; public makes the corpus world-readable.
			 * Any other value is private.
			 *
			 * @param string $visibility Wiki corpus visibility.
			 */
			$visibility = (string) apply_filters( 'intelligence_wiki_visibility', $visibility );
		}

		return self::VISIBILITY_PUBLIC === $visibility
			? self::VISIBILITY_PUBLIC
			: self::VISIBILITY_PRIVATE;
	}

	/**
	 * Whether the current principal may call read-only public wiki abilities.
	 *
	 * Ability execution still clamps non-public statuses separately, so anonymous
	 * callers and wiki readers can only retrieve published wiki content.
	 */
	public static function can_read_public_wiki_data(): bool {
		return Intelligence_Capabilities::can_read_wiki() || self::is_wiki_data_public();
	}

	/**
	 * Whether wiki data is open to visitors without any Intelligence capability.
	 */
	private static function is_wiki_data_public(): bool {
		$visibility = self::get_wiki_visibility();
		$readable   = false;

		$is_public_site = function_exists( 'get_option' )
			? '0' !== (string) get_option( 'blog_public', '1' )
			: true;

		if ( self::VISIBILITY_PUBLIC === $visibility && $is_public_site ) {
			$readable = true;
		}

		if ( ! function_exists( 'apply_filters' ) ) {
			return $readable;
		}

		/**
		 * Filters whether anonymous visitors may read public wiki data.
		 *
		 * @param bool $readable Default visibility/read-cap decision.
		 */
		return (bool) apply_filters( 'intelligence_public_wiki_data_readable', $readable );
	}

	/**
	 * Users and roles an article is limited to. Both empty means no limit.
	 *
	 * @param int $post_id Wiki post ID.
	 * @return array{users:int[],roles:string[]}|null Null when the article is not limited.
	 */
	public static function get_readers( int $post_id ): ?array {
		$stored = $post_id > 0 && function_exists( 'get_post_meta' ) ? get_post_meta( $post_id, self::META_READERS, true ) : '';
		if ( '' === $stored || false === $stored || null === $stored ) {
			return null;
		}

		$stored  = is_array( $stored ) ? $stored : array( 'users' => array( 0 ) ); // Unreadable data keeps the article limited.
		$readers = array(
			'users' => array_values( array_map( 'intval', (array) ( $stored['users'] ?? array() ) ) ),
			'roles' => array_values( array_map( 'strval', (array) ( $stored['roles'] ?? array() ) ) ),
		);

		return empty( $readers['users'] ) && empty( $readers['roles'] ) ? null : $readers;
	}

	/**
	 * Whether an article's reader list lets a user read it.
	 *
	 * The list only narrows access: callers still apply the wiki, status, and
	 * source decisions. Administrators and the article's author always pass.
	 * Never cached, so a removed user or role loses access on the next read.
	 *
	 * @param int      $post_id Wiki post ID.
	 * @param int|null $user_id User to check, or null for the current principal.
	 */
	public static function can_read_limited_article( int $post_id, ?int $user_id = null ): bool {
		$readers = self::get_readers( $post_id );
		if ( null === $readers ) {
			return true;
		}

		$user_ids = null === $user_id ? self::principal_user_ids() : array_filter( array( $user_id ) );
		foreach ( $user_ids as $id ) {
			$user = get_userdata( $id );
			if ( ! $user
				|| ! ( in_array( $id, $readers['users'], true )
					|| array_intersect( $readers['roles'], (array) $user->roles )
					|| (int) get_post_field( 'post_author', $post_id ) === $id
					|| user_can( $user, 'manage_options' ) ) ) {
				return false;
			}
		}
		if ( empty( $user_ids ) ) {
			return false;
		}

		// Anything rendered from here on may carry the article, so shared page caches must not keep it.
		if ( null === $user_id && class_exists( 'Intelligence_Wiki_Private_Access' ) ) {
			Intelligence_Wiki_Private_Access::mark_response_uncacheable();
		}

		return true;
	}

	/**
	 * Whether an article must look nonexistent because of its reader list.
	 *
	 * Unlike can_read_limited_article(), this stands down for system work with
	 * nobody to check (CLI, cron, queue runs), so maintenance can find it.
	 *
	 * @param int $post_id Wiki post ID.
	 */
	public static function withholds_article( int $post_id ): bool {
		if ( self::can_read_limited_article( $post_id ) || ( defined( 'WP_CLI' ) && WP_CLI ) ) {
			return false;
		}

		return ! empty( self::principal_user_ids() )
			|| ! class_exists( 'Intelligence_Wiki_Private_Access' )
			|| ! Intelligence_Wiki_Private_Access::is_trusted_context();
	}

	/**
	 * Users the current request acts as: the current user, the runtime principal
	 * an integration reports, and the person a Data Machine agent acts for. Each
	 * of them must be allowed to read.
	 *
	 * @return int[]
	 */
	public static function principal_user_ids(): array {
		$ids = array( function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0 );
		if ( class_exists( '\DataMachine\Abilities\PermissionHelper' ) ) {
			$ids[] = \DataMachine\Abilities\PermissionHelper::acting_user_id();
		}

		$principal = class_exists( 'Intelligence_Access_Provenance' ) ? Intelligence_Access_Provenance::current_principal() : array();
		if ( in_array( $principal['type'] ?? '', array( 'user', 'wp-user', 'wp_user' ), true ) && ctype_digit( (string) ( $principal['id'] ?? '' ) ) ) {
			$ids[] = (int) $principal['id'];
		}

		return array_values( array_unique( array_filter( $ids ) ) );
	}

	/**
	 * Validate a submitted reader list.
	 *
	 * @param mixed $raw `users` (IDs) and `roles` (slugs). Both empty removes the limit.
	 * @return array{users:int[],roles:string[]}|\WP_Error
	 */
	public static function normalize_readers( $raw ) {
		$raw = is_object( $raw ) ? get_object_vars( $raw ) : $raw;
		if ( ! is_array( $raw ) || array_diff( array_keys( $raw ), array( 'users', 'roles' ) ) || ! is_array( $raw['users'] ?? array() ) || ! is_array( $raw['roles'] ?? array() ) ) {
			return self::invalid_readers_error( 'Readers must be an object with `users` (a list of user IDs) and `roles` (a list of role slugs).' );
		}

		$readers = array(
			'users' => array(),
			'roles' => array(),
		);
		$unknown = array(
			'users' => array(),
			'roles' => array(),
		);
		foreach ( $raw['users'] ?? array() as $user ) {
			$known = ( is_int( $user ) || ( is_string( $user ) && ctype_digit( $user ) ) ) && get_userdata( (int) $user );
			if ( $known ) {
				$readers['users'][] = (int) $user;
			} else {
				$unknown['users'][] = is_scalar( $user ) ? (string) $user : gettype( $user );
			}
		}
		foreach ( $raw['roles'] ?? array() as $role ) {
			if ( is_string( $role ) && wp_roles()->is_role( $role ) ) {
				$readers['roles'][] = $role;
			} else {
				$unknown['roles'][] = is_scalar( $role ) ? (string) $role : gettype( $role );
			}
		}

		$messages = array();
		if ( ! empty( $unknown['users'] ) ) {
			$messages[] = 'Unknown reader user IDs: ' . implode( ', ', $unknown['users'] ) . '.';
		}
		if ( ! empty( $unknown['roles'] ) ) {
			$messages[] = 'Unknown reader roles: ' . implode( ', ', $unknown['roles'] ) . '.';
		}
		if ( ! empty( $messages ) ) {
			return self::invalid_readers_error( implode( ' ', $messages ) );
		}

		return array(
			'users' => array_values( array_unique( $readers['users'] ) ),
			'roles' => array_values( array_unique( $readers['roles'] ) ),
		);
	}

	/**
	 * `meta_input` storing a submitted reader list with the post write.
	 *
	 * @param mixed $raw Submitted list; null removes the limit.
	 * @return array<string,mixed>|\WP_Error
	 */
	public static function readers_meta_input( $raw ) {
		$readers = self::normalize_readers( $raw ?? array() );
		if ( is_wp_error( $readers ) ) {
			return $readers;
		}

		return array( self::META_READERS => array_filter( $readers ) ? $readers : '' );
	}

	/**
	 * Rejection for a reader list that cannot be stored.
	 *
	 * @param string $message Reason.
	 */
	private static function invalid_readers_error( string $message ): \WP_Error {
		return new \WP_Error(
			'intelligence_wiki_invalid_readers',
			$message,
			array(
				'status'     => 400,
				'outcome'    => 'rejected',
				'retry_safe' => true,
			)
		);
	}

	/**
	 * JSON schema of the reader list, shared by the abilities and core REST.
	 */
	public static function readers_schema(): array {
		return array(
			'type'                 => 'object',
			'additionalProperties' => false,
			'description'          => 'Limit who may read the article: a listed user or a member of a listed role, if they may read the wiki at all. Administrators and the author always can. Replaces the stored list; empty lists remove the limit.',
			'properties'           => array(
				'users' => array(
					'type'        => 'array',
					'items'       => array( 'type' => 'integer' ),
					'description' => 'User IDs.',
				),
				'roles' => array(
					'type'        => 'array',
					'items'       => array( 'type' => 'string' ),
					'description' => 'Role slugs.',
				),
			),
		);
	}

	/**
	 * The reader list, for principals who may edit the article.
	 *
	 * @param int $post_id Wiki post ID.
	 * @return array{users:int[],roles:string[]}|null Null when there is no limit or it may not be shown.
	 */
	public static function visible_readers( int $post_id ): ?array {
		$readers = self::get_readers( $post_id );

		return null !== $readers && current_user_can( 'edit_post', $post_id ) ? $readers : null;
	}

	/**
	 * Whether the current principal may read one wiki post: its reader list,
	 * then its source material.
	 *
	 * Public corpus reads remain allowed for ordinary published pages, but source
	 * provenance is enforced through WordPress-native principal/capability checks
	 * so private material is not downgraded into public wiki output.
	 *
	 * @param int $post_id Wiki post ID.
	 * @return bool
	 */
	public static function can_read_wiki_post_sources( int $post_id ): bool {
		if ( ! self::can_read_limited_article( $post_id ) ) {
			return false;
		}

		if ( $post_id <= 0 || ! class_exists( 'Intelligence_Wiki_Provenance' ) ) {
			return true;
		}

		return self::can_read_sources( Intelligence_Wiki_Provenance::get_sources( $post_id ), $post_id );
	}

	/**
	 * Per-item source-provenance decision shared by every wiki read path.
	 *
	 * Items without restricted source visibility are always readable. Items
	 * citing restricted sources are readable only for principals holding the
	 * Intelligence read capability, unless an integration narrows or widens the
	 * decision (for example by group scope) through the filter below. The
	 * decision is evaluated per request and never cached, so revoked membership
	 * takes effect on the next read.
	 *
	 * @param array $sources Provenance records for the item.
	 * @param int   $post_id Optional wiki post ID the records belong to.
	 * @return bool
	 */
	public static function can_read_sources( array $sources, int $post_id = 0 ): bool {
		if ( ! class_exists( 'Intelligence_Access_Provenance' ) ) {
			return true;
		}

		$restricted = false;
		foreach ( $sources as $record ) {
			if ( is_array( $record ) && Intelligence_Access_Provenance::is_restricted_visibility( $record['source_visibility'] ?? $record['visibility'] ?? '' ) ) {
				$restricted = true;
				break;
			}
		}

		if ( ! $restricted ) {
			return true;
		}

		$readable = Intelligence_Capabilities::can_read();
		if ( ! function_exists( 'apply_filters' ) ) {
			return $readable;
		}

		/**
		 * Filters whether the current principal may read a wiki item that cites
		 * restricted source material.
		 *
		 * Applied on every wiki read path (direct read, search, list, brain
		 * retrieval, graph, REST, export) so policy cannot drift between
		 * representations.
		 *
		 * @param bool  $readable Default decision (Intelligence read capability).
		 * @param array $sources  Provenance records of the item.
		 * @param int   $post_id  Wiki post ID, or 0 when unknown.
		 */
		return (bool) apply_filters( 'intelligence_wiki_restricted_sources_readable', $readable, $sources, $post_id );
	}

	/**
	 * Drop items whose wiki post cites sources the current principal may not read.
	 *
	 * @param array  $items  List of items.
	 * @param string $id_key Key holding the wiki post ID (items with no ID are kept).
	 * @return array{items:array<int,array>,omitted:int}
	 */
	public static function filter_readable_items( array $items, string $id_key = 'id' ): array {
		$out     = array();
		$omitted = 0;
		foreach ( $items as $item ) {
			$post_id = is_array( $item ) ? (int) ( $item[ $id_key ] ?? 0 ) : 0;
			if ( $post_id > 0 && ! self::can_read_wiki_post_sources( $post_id ) ) {
				++$omitted;
				continue;
			}
			$out[] = $item;
		}

		return array(
			'items'   => $out,
			'omitted' => $omitted,
		);
	}

	/**
	 * Whether graph facts extracted from one wiki page may be shown.
	 *
	 * Graph rows are only as readable as the page they were extracted from:
	 * principals without non-public read access only see facts from published
	 * pages (an allowlist, so draft, pending, private, future, trashed, and
	 * missing pages are all excluded), and every principal is subject to the
	 * page's source-provenance decision. Rows without a source page are only
	 * shown to principals with non-public read access.
	 *
	 * @param int $page_id Source wiki post ID.
	 */
	public static function can_read_graph_page( int $page_id ): bool {
		if ( $page_id <= 0 ) {
			return self::can_read_non_public_statuses();
		}

		return self::can_read_graph_page_status( $page_id ) && self::can_read_wiki_post_sources( $page_id );
	}

	/**
	 * Whether the current principal may see facts from a page in its current status.
	 *
	 * @param int $page_id Source wiki post ID.
	 */
	private static function can_read_graph_page_status( int $page_id ): bool {
		if ( $page_id <= 0 || ! function_exists( 'get_post' ) || self::can_read_non_public_statuses() ) {
			return true;
		}

		$post = get_post( $page_id );
		return $post instanceof \WP_Post && 'publish' === $post->post_status;
	}

	/**
	 * Drop graph entities derived from wiki pages the principal may not read.
	 *
	 * Each entity is projected onto the pages that contributed its label and
	 * aliases; see readable_graph_entity().
	 *
	 * @param array $entities Formatted graph entities.
	 * @return array{items:array<int,array>,omitted:int}
	 */
	public static function filter_graph_entities( array $entities ): array {
		$out     = array();
		$omitted = 0;
		foreach ( $entities as $entity ) {
			$readable = is_array( $entity ) ? self::readable_graph_entity( $entity ) : null;
			if ( null === $readable ) {
				++$omitted;
				continue;
			}
			$out[] = $readable;
		}

		return array(
			'items'   => $out,
			'omitted' => $omitted,
		);
	}

	/**
	 * Return the readable projection of one graph entity, or null when hidden.
	 *
	 * Labels and aliases are kept only when a readable page contributed them,
	 * and the source page ID and URL point at a readable contributor. When no
	 * contributing page is readable, the entity is dropped unless every
	 * contributor is hidden only by its status and a readable page asserts a
	 * relation about it; it is then kept without page ID, URL, or aliases, and
	 * with a label that adds nothing beyond its canonical ID.
	 *
	 * @param array|null $entity Formatted graph entity.
	 * @return array|null
	 */
	public static function readable_graph_entity( ?array $entity ): ?array {
		if ( null === $entity ) {
			return null;
		}

		$contributions = self::graph_entity_contributions( $entity );
		unset( $entity['contributions'] );

		$readable = array();
		foreach ( $contributions as $contribution ) {
			if ( self::can_read_graph_page( (int) $contribution['page_id'] ) ) {
				$readable[] = $contribution;
			}
		}

		if ( count( $readable ) === count( $contributions ) && ! empty( $readable ) ) {
			return $entity;
		}

		if ( ! empty( $readable ) ) {
			return self::project_graph_entity( $entity, $readable );
		}

		if ( ! self::graph_contributors_source_readable( $contributions ) || ! self::has_readable_graph_relation( $entity ) ) {
			return null;
		}

		$canonical_id = (string) ( $entity['canonical_id'] ?? '' );
		$label        = (string) ( $entity['label'] ?? '' );
		if ( Intelligence_Wiki_Graph_Normalizer::label_key( $label ) !== Intelligence_Wiki_Graph_Normalizer::label_key( $canonical_id ) ) {
			$entity['label'] = $canonical_id;
		}
		$entity['page_id'] = 0;
		$entity['aliases'] = array();
		unset( $entity['page_url'] );

		return $entity;
	}

	/**
	 * Restrict an entity's label, aliases, and source page to readable contributors.
	 *
	 * @param array $entity   Formatted graph entity without contributions.
	 * @param array $readable Readable contributions, oldest first.
	 * @return array
	 */
	private static function project_graph_entity( array $entity, array $readable ): array {
		$allowed = array();
		$labels  = array();
		$pages   = array();
		foreach ( Intelligence_Wiki_Graph_Normalizer::contribution_aliases( $readable ) as $alias ) {
			$allowed[ strtolower( $alias ) ] = $alias;
		}
		foreach ( $readable as $contribution ) {
			if ( '' !== (string) $contribution['label'] ) {
				$labels[ strtolower( (string) $contribution['label'] ) ] = (string) $contribution['label'];
			}
			if ( (int) $contribution['page_id'] > 0 ) {
				$pages[] = (int) $contribution['page_id'];
			}
		}

		$aliases = array();
		foreach ( array_merge( (array) ( $entity['aliases'] ?? array() ), array_values( $allowed ) ) as $alias ) {
			$key = strtolower( trim( (string) $alias ) );
			if ( isset( $allowed[ $key ] ) && ! isset( $aliases[ $key ] ) ) {
				$aliases[ $key ] = $allowed[ $key ];
			}
		}
		$entity['aliases'] = array_values( $aliases );

		if ( ! isset( $labels[ strtolower( (string) ( $entity['label'] ?? '' ) ) ] ) ) {
			$entity['label'] = empty( $labels ) ? (string) ( $entity['canonical_id'] ?? '' ) : (string) end( $labels );
		}

		unset( $entity['page_url'] );
		if ( ! in_array( (int) ( $entity['page_id'] ?? 0 ), $pages, true ) ) {
			$entity['page_id'] = empty( $pages ) ? 0 : (int) end( $pages );
		}
		if ( $entity['page_id'] > 0 && function_exists( 'get_permalink' ) ) {
			$entity['page_url'] = get_permalink( $entity['page_id'] );
		}

		return $entity;
	}

	/**
	 * Per-page label/alias contributions recorded for a formatted entity.
	 *
	 * @param array $entity Formatted graph entity.
	 * @return array<int,array{page_id:int,label:string,aliases:array<int,string>}>
	 */
	private static function graph_entity_contributions( array $entity ): array {
		if ( is_array( $entity['contributions'] ?? null ) ) {
			return Intelligence_Wiki_Graph_Normalizer::contributions( $entity['contributions'] );
		}

		return Intelligence_Wiki_Graph_Normalizer::legacy_contributions(
			(int) ( $entity['page_id'] ?? 0 ),
			(string) ( $entity['label'] ?? '' ),
			(array) ( $entity['aliases'] ?? array() )
		);
	}

	/**
	 * Whether no contributing page cites sources the principal may not read.
	 *
	 * @param array $contributions Normalized contributions.
	 */
	private static function graph_contributors_source_readable( array $contributions ): bool {
		foreach ( $contributions as $contribution ) {
			$page_id = (int) $contribution['page_id'];
			if ( $page_id > 0 && ! self::can_read_wiki_post_sources( $page_id ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Whether a relation endpoint entity may be referenced by a readable relation.
	 *
	 * @param array $entity Formatted graph entity.
	 */
	private static function graph_endpoint_readable( array $entity ): bool {
		$contributions = self::graph_entity_contributions( $entity );
		foreach ( $contributions as $contribution ) {
			if ( self::can_read_graph_page( (int) $contribution['page_id'] ) ) {
				return true;
			}
		}

		return self::graph_contributors_source_readable( $contributions );
	}

	/**
	 * Whether one graph entity may be shown to the current principal.
	 *
	 * @param array|null $entity Formatted graph entity.
	 */
	public static function can_read_graph_entity( ?array $entity ): bool {
		return null === $entity || null !== self::readable_graph_entity( $entity );
	}

	/**
	 * Whether a readable page asserts a relation about the entity.
	 *
	 * @param array $entity Formatted graph entity.
	 */
	private static function has_readable_graph_relation( array $entity ): bool {
		$root         = (string) ( $entity['root'] ?? '' );
		$canonical_id = (string) ( $entity['canonical_id'] ?? '' );
		if ( '' === $root || '' === $canonical_id || ! class_exists( 'Intelligence_Wiki_Graph_Reader' ) ) {
			return false;
		}

		foreach ( Intelligence_Wiki_Graph_Reader::relation_page_ids_for_entity( $root, $canonical_id ) as $page_id ) {
			if ( $page_id > 0 && self::can_read_graph_page( $page_id ) ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Drop graph relations whose page, subject, or object entity is not readable.
	 *
	 * Relation labels, literal values, and evidence are derived from the
	 * relation's own source page, so that page must be readable; relations
	 * without a source page are only shown to principals with non-public read
	 * access. Endpoint entities are checked against their contributing pages;
	 * a readable relation already corroborates an endpoint whose contributors
	 * are only status-hidden.
	 *
	 * @param string $root      Graph root slug.
	 * @param array  $relations Formatted graph relations.
	 * @param array  $entities  Optional formatted entities already loaded for the root.
	 * @return array{items:array<int,array>,omitted:int}
	 */
	public static function filter_graph_relations( string $root, array $relations, array $entities = array() ): array {
		$out      = array();
		$omitted  = 0;
		$readable = array();
		foreach ( $entities as $entity ) {
			if ( is_array( $entity ) && '' !== (string) ( $entity['canonical_id'] ?? '' ) ) {
				$readable[ (string) $entity['canonical_id'] ] = self::graph_endpoint_readable( $entity );
			}
		}
		$endpoint_readable = static function ( string $canonical_id ) use ( $root, &$readable ): bool {
			if ( '' === $canonical_id || ! class_exists( 'Intelligence_Wiki_Graph_Reader' ) ) {
				return true;
			}
			if ( ! array_key_exists( $canonical_id, $readable ) ) {
				$entity                    = Intelligence_Wiki_Graph_Reader::entity( $root, $canonical_id );
				$readable[ $canonical_id ] = null === $entity || self::graph_endpoint_readable( $entity );
			}
			return $readable[ $canonical_id ];
		};

		foreach ( $relations as $relation ) {
			if ( ! is_array( $relation ) ) {
				continue;
			}
			$page_id = (int) ( $relation['page_id'] ?? 0 );
			$ok      = self::can_read_graph_page( $page_id )
				&& self::can_read_graph_page( (int) ( $relation['provenance']['page_id'] ?? $page_id ) )
				&& $endpoint_readable( (string) ( $relation['subject_id'] ?? '' ) )
				&& ( 'entity' !== ( $relation['object_kind'] ?? '' ) || $endpoint_readable( (string) ( $relation['object_id'] ?? '' ) ) );
			if ( ! $ok ) {
				++$omitted;
				continue;
			}
			$out[] = $relation;
		}

		return array(
			'items'   => $out,
			'omitted' => $omitted,
		);
	}

	/**
	 * Whether the current principal may receive omission counts and access
	 * diagnostics for results it cannot read.
	 *
	 * Counts of omitted results depend on the caller's query, so they are only
	 * reported to principals that may read restricted and non-public pages.
	 */
	public static function can_see_omitted_results(): bool {
		return self::can_read_non_public_statuses();
	}

	/**
	 * Omitted-result count safe to report to the current principal.
	 *
	 * @param int $omitted Number of results dropped by the read policy.
	 * @return int The count for privileged principals, otherwise 0.
	 */
	public static function reportable_omitted( int $omitted ): int {
		return $omitted > 0 && self::can_see_omitted_results() ? $omitted : 0;
	}

	/**
	 * Graph node limit to apply for the current principal.
	 *
	 * Principals that may see omitted results keep the requested limit (zero
	 * meaning all). Everyone else gets a bounded read: zero selects the
	 * default, and larger values are capped at the maximum.
	 *
	 * @param int $limit Requested limit. Zero means all.
	 */
	public static function graph_limit( int $limit ): int {
		$limit = max( 0, $limit );
		if ( self::can_see_omitted_results() ) {
			return $limit;
		}

		/** @var array<string,mixed> $limits */
		$limits = array(
			'default' => self::PUBLIC_GRAPH_DEFAULT_LIMIT,
			'max'     => self::PUBLIC_GRAPH_MAX_LIMIT,
		);
		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the graph node limits applied to principals that cannot
			 * see omitted results (for example anonymous visitors of a public wiki).
			 *
			 * @param array<string,mixed> $limits Default (`default`) and maximum (`max`) node limits.
			 */
			$limits = (array) apply_filters( 'intelligence_public_wiki_graph_limits', $limits );
		}

		$max     = max( 1, (int) ( $limits['max'] ?? self::PUBLIC_GRAPH_MAX_LIMIT ) );
		$default = min( $max, max( 1, (int) ( $limits['default'] ?? self::PUBLIC_GRAPH_DEFAULT_LIMIT ) ) );

		return 0 === $limit ? $default : min( $limit, $max );
	}

	/**
	 * Whether stored graph totals may be reported to the current principal.
	 *
	 * Totals count every stored entity and relation, including those hidden
	 * by the read policy, so they are reported only to principals that may
	 * see omitted results.
	 */
	public static function can_see_graph_totals(): bool {
		return self::can_see_omitted_results();
	}

	/**
	 * Bounded diagnostic describing restricted items omitted from a response.
	 *
	 * Reports a count only — never titles, IDs, or snippets of omitted items —
	 * and only to principals allowed to see omissions.
	 *
	 * @param int $omitted Number of omitted items.
	 * @return array<int,array<string,mixed>> Empty when nothing was omitted.
	 */
	public static function omission_diagnostics( int $omitted ): array {
		$omitted = self::reportable_omitted( $omitted );
		if ( $omitted <= 0 ) {
			return array();
		}

		return array(
			array(
				'severity' => 'info',
				'code'     => 'wiki_source_restricted_omitted',
				'message'  => 'Some results cite source-restricted material and were omitted for the current principal.',
				'omitted'  => $omitted,
			),
		);
	}

	/**
	 * Return diagnostics for a denied source-visibility read.
	 *
	 * @param int $post_id Wiki post ID.
	 * @return array<int,array<string,string>>
	 */
	public static function restricted_source_diagnostics( int $post_id ): array {
		if ( ! class_exists( 'Intelligence_Wiki_Provenance' ) || ! class_exists( 'Intelligence_Access_Provenance' ) ) {
			return array();
		}

		$visibilities = array();
		foreach ( Intelligence_Wiki_Provenance::get_sources( $post_id ) as $record ) {
			$visibility = Intelligence_Access_Provenance::normalize_visibility( $record['source_visibility'] ?? '' );
			if ( Intelligence_Access_Provenance::is_restricted_visibility( $visibility ) ) {
				$visibilities[] = $visibility;
			}
		}

		$visibilities = array_values( array_unique( $visibilities ) );
		if ( empty( $visibilities ) ) {
			return array();
		}

		return array(
			array(
				'severity'   => 'warning',
				'code'       => 'wiki_source_visibility_restricted',
				'message'    => 'Wiki article cites source-restricted material and requires an authorized principal.',
				'visibility' => implode( ',', $visibilities ),
			),
		);
	}

	/**
	 * Whether the current principal may read public wiki graph data.
	 */
	public static function can_read_public_wiki_graph(): bool {
		$readable = self::can_read_public_wiki_data();

		if ( ! function_exists( 'apply_filters' ) ) {
			return $readable;
		}

		/**
		 * Filters whether anonymous visitors may read public wiki graph data.
		 *
		 * @param bool $readable Public wiki data visibility decision.
		 */
		return (bool) apply_filters( 'intelligence_public_wiki_graph_readable', $readable );
	}

	/**
	 * Ability API permission callback for read-only public wiki tools.
	 */
	public static function can_use_public_read_ability(): bool {
		return self::can_read_public_wiki_data();
	}

	/**
	 * Ability API permission callback for read-only tools that a wiki-only
	 * reader may not call on a private wiki.
	 *
	 * Used by abilities that reach beyond the wiki or whose results are not
	 * fully filtered by can_read_wiki_result(). On a public wiki they stay open
	 * to everyone, like the other read-only tools.
	 */
	public static function can_use_full_read_ability(): bool {
		return Intelligence_Capabilities::can_read() || self::is_wiki_data_public();
	}

	/**
	 * Whether the configured wiki corpus visibility is private.
	 */
	public static function is_private_wiki(): bool {
		return self::VISIBILITY_PRIVATE === self::get_wiki_visibility();
	}

	/**
	 * Whether the current principal may view wiki articles on human surfaces.
	 *
	 * Public visibility keeps the corpus world-readable. Private visibility keeps
	 * the front end, core REST routes, and embeds readable for logged-in team
	 * members who can `read_private_pages` (editors/administrators by default)
	 * or hold the Intelligence read or wiki read capability; everyone else gets
	 * a 404.
	 */
	public static function can_view_wiki(): bool {
		if ( ! self::is_private_wiki() ) {
			return true;
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}

		$readable = ( function_exists( 'current_user_can' ) && current_user_can( 'read_private_pages' ) )
			|| Intelligence_Capabilities::can_read_wiki();

		if ( ! function_exists( 'apply_filters' ) ) {
			return $readable;
		}

		/**
		 * Filters whether the current principal may view the private wiki.
		 *
		 * Only applied while `intelligence_wiki_visibility` is `private`.
		 *
		 * @param bool $readable Default `read_private_pages` / Intelligence read or wiki read capability decision.
		 */
		return (bool) apply_filters( 'intelligence_private_wiki_viewable', $readable );
	}

	/**
	 * Whether the current principal may query drafts/private wiki rows.
	 */
	public static function can_read_non_public_statuses(): bool {
		if ( defined( 'WP_CLI' ) ) {
			return true;
		}

		return Intelligence_Capabilities::can_read();
	}

	/**
	 * Whether the current principal may receive one wiki post in a read result.
	 *
	 * Shared result policy for every wiki read path that emits page content or
	 * page references (titles, slugs, IDs, URLs): principals that cannot read
	 * non-public statuses only receive published posts that are not
	 * password-protected (unless their password cookie unlocks the post), and
	 * every principal is held to the reader list and source-provenance decision. Pass
	 * the status (and the post or row, when loaded) to avoid reloading it.
	 *
	 * @param int                $post_id Wiki post ID.
	 * @param string|null        $status  Known post status, or null to load it.
	 * @param WP_Post|array|null $post    Loaded post or row, when available.
	 * @return bool
	 */
	public static function can_read_wiki_result( int $post_id, ?string $status = null, $post = null ): bool {
		if ( ! self::can_read_non_public_statuses() ) {
			if ( null === $status ) {
				$post   = $post instanceof WP_Post ? $post : self::load_post( $post_id );
				$status = $post instanceof WP_Post ? (string) $post->post_status : '';
			}
			if ( 'publish' !== $status || self::is_password_locked( $post_id, $post ) ) {
				return false;
			}
		}

		return self::can_read_wiki_post_sources( $post_id );
	}

	/**
	 * Whether a wiki post is password-protected and not unlocked for the
	 * current request.
	 *
	 * Rows that carry a `post_password` column are decided without loading the
	 * post; otherwise the post is loaded.
	 *
	 * @param int                $post_id Wiki post ID.
	 * @param WP_Post|array|null $post    Loaded post or row, when available.
	 */
	private static function is_password_locked( int $post_id, $post = null ): bool {
		if ( is_array( $post ) && array_key_exists( 'post_password', $post ) ) {
			$password = (string) $post['post_password'];
			$post     = null;
		} else {
			$post     = $post instanceof WP_Post ? $post : self::load_post( $post_id );
			$password = $post instanceof WP_Post ? (string) $post->post_password : '';
		}

		if ( '' === $password ) {
			return false;
		}

		if ( ! function_exists( 'post_password_required' ) ) {
			return true;
		}

		$post = $post instanceof WP_Post ? $post : self::load_post( $post_id );

		return ! $post instanceof WP_Post || post_password_required( $post );
	}

	/**
	 * Load a post by ID when the WordPress API is available.
	 *
	 * @param int $post_id Post ID.
	 */
	private static function load_post( int $post_id ): ?WP_Post {
		$post = $post_id > 0 && function_exists( 'get_post' ) ? get_post( $post_id ) : null;

		return $post instanceof WP_Post ? $post : null;
	}

	/**
	 * Apply the shared wiki result policy to a list of posts or rows.
	 *
	 * Items that fail are dropped entirely so neither the page nor its
	 * provenance (source IDs, URLs, titles, quotes) reaches the response.
	 *
	 * @param array  $items      WP_Post objects or row arrays.
	 * @param string $id_key     Row key holding the wiki post ID.
	 * @param string $status_key Row key holding the post status, when present.
	 * @return array{items:array<int,mixed>,omitted:int}
	 */
	public static function filter_wiki_results( array $items, string $id_key = 'id', string $status_key = '' ): array {
		$rows = array();
		foreach ( $items as $item ) {
			if ( $item instanceof WP_Post ) {
				$rows[] = array( $item, (int) $item->ID, (string) $item->post_status );
			} elseif ( is_array( $item ) ) {
				$status = '' !== $status_key && isset( $item[ $status_key ] ) ? (string) $item[ $status_key ] : null;
				$rows[] = array( $item, (int) ( $item[ $id_key ] ?? 0 ), $status );
			}
		}

		$ids = array_values( array_filter( array_unique( array_column( $rows, 1 ) ) ) );
		if ( ! empty( $ids ) && function_exists( 'update_meta_cache' ) ) {
			update_meta_cache( 'post', $ids );
		}
		// Rows without a post_password column need their posts for the password check.
		if ( ! empty( $ids ) && ! self::can_read_non_public_statuses() && function_exists( '_prime_post_caches' ) ) {
			_prime_post_caches( $ids, false, false );
		}

		$out     = array();
		$omitted = 0;
		foreach ( $rows as $row ) {
			if ( ! self::can_read_wiki_result( $row[1], $row[2], $row[0] ) ) {
				++$omitted;
				continue;
			}
			$out[] = $row[0];
		}

		return array(
			'items'   => $out,
			'omitted' => $omitted,
		);
	}
}
