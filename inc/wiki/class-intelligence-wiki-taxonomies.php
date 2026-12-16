<?php
/**
 * Wiki taxonomies.
 *
 * The wiki keeps its own vocabulary: a hierarchical `wiki_category` and a flat
 * `wiki_tag`, instead of sharing the site's core `category` and `post_tag`.
 * Their visibility follows the wiki corpus visibility the same way the wiki
 * post type does: in private mode they are not public (no sitemaps, nav-menu
 * picker or tag cloud) but stay queryable and exposed over REST, and
 * Intelligence_Wiki_Private_Access gates term archives, term queries and the
 * term REST routes for principals who cannot view the private wiki.
 *
 * Sites that ran earlier versions have wiki posts assigned to core terms. A
 * one-time, idempotent migration copies those assignments to matching wiki
 * terms (same name and slug, category hierarchy preserved), detaches the wiki
 * posts from the core terms and recounts them. It runs in batches on WP-Cron
 * until the migration version option is stored, and through
 * `wp intelligence wiki migrate-terms`.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Intelligence Wiki Taxonomies.
 */
class Intelligence_Wiki_Taxonomies {

	/**
	 * Hierarchical wiki category taxonomy.
	 */
	public const CATEGORY = 'wiki_category';

	/**
	 * Flat wiki tag taxonomy.
	 */
	public const TAG = 'wiki_tag';

	/**
	 * Core taxonomies earlier versions shared with the wiki, mapped to their wiki taxonomy.
	 */
	public const LEGACY_MAP = array(
		'category' => self::CATEGORY,
		'post_tag' => self::TAG,
	);

	/**
	 * Version stored once the core-term migration has completed.
	 */
	public const MIGRATION_VERSION = '1';

	/**
	 * Option holding the completed migration version.
	 */
	public const MIGRATION_OPTION = 'intelligence_wiki_terms_migration_version';

	/**
	 * Option used as a short-lived lock while a batch runs.
	 */
	public const MIGRATION_LOCK_OPTION = 'intelligence_wiki_terms_migration_lock';

	/**
	 * Cron hook running migration batches.
	 */
	public const MIGRATION_HOOK = 'intelligence_wiki_terms_migration';

	/**
	 * Wiki posts handled per batch.
	 */
	public const BATCH_SIZE = 50;

	/**
	 * Whether a migration batch is running in this request.
	 *
	 * @var bool
	 */
	private static bool $migrating = false;

	/**
	 * Register hooks.
	 */
	public static function register(): void {
		add_action( 'init', array( __CLASS__, 'maybe_schedule_migration' ), 20 );
		add_action( self::MIGRATION_HOOK, array( __CLASS__, 'run_scheduled_migration' ) );
	}

	/**
	 * Wiki taxonomy names.
	 *
	 * @return string[]
	 */
	public static function taxonomies(): array {
		return array( self::CATEGORY, self::TAG );
	}

	/**
	 * Map a legacy core taxonomy name to its wiki taxonomy; other names pass through.
	 *
	 * @param string $taxonomy Taxonomy name.
	 */
	public static function resolve_taxonomy( string $taxonomy ): string {
		return self::LEGACY_MAP[ $taxonomy ] ?? $taxonomy;
	}

	/**
	 * Register both wiki taxonomies for the current wiki visibility.
	 *
	 * Called from Intelligence_Wiki_Post_Type::register_post_type() so both
	 * follow the same visibility decision.
	 */
	public static function register_taxonomies(): void {
		$visibility = Intelligence_Wiki_Public_Read_Policy::get_wiki_visibility();
		$is_public  = Intelligence_Wiki_Public_Read_Policy::VISIBILITY_PUBLIC === $visibility;

		$definitions = array(
			self::CATEGORY => array(
				'hierarchical' => true,
				'rest_base'    => 'wiki-categories',
				'rewrite_slug' => 'wiki-category',
				'labels'       => array(
					'name'              => _x( 'Wiki Categories', 'Taxonomy general name', 'intelligence' ),
					'singular_name'     => _x( 'Wiki Category', 'Taxonomy singular name', 'intelligence' ),
					'search_items'      => __( 'Search Wiki Categories', 'intelligence' ),
					'all_items'         => __( 'All Wiki Categories', 'intelligence' ),
					'parent_item'       => __( 'Parent Wiki Category', 'intelligence' ),
					'parent_item_colon' => __( 'Parent Wiki Category:', 'intelligence' ),
					'edit_item'         => __( 'Edit Wiki Category', 'intelligence' ),
					'update_item'       => __( 'Update Wiki Category', 'intelligence' ),
					'add_new_item'      => __( 'Add New Wiki Category', 'intelligence' ),
					'new_item_name'     => __( 'New Wiki Category Name', 'intelligence' ),
					'menu_name'         => __( 'Categories', 'intelligence' ),
				),
			),
			self::TAG      => array(
				'hierarchical' => false,
				'rest_base'    => 'wiki-tags',
				'rewrite_slug' => 'wiki-tag',
				'labels'       => array(
					'name'                       => _x( 'Wiki Tags', 'Taxonomy general name', 'intelligence' ),
					'singular_name'              => _x( 'Wiki Tag', 'Taxonomy singular name', 'intelligence' ),
					'search_items'               => __( 'Search Wiki Tags', 'intelligence' ),
					'popular_items'              => __( 'Popular Wiki Tags', 'intelligence' ),
					'all_items'                  => __( 'All Wiki Tags', 'intelligence' ),
					'edit_item'                  => __( 'Edit Wiki Tag', 'intelligence' ),
					'update_item'                => __( 'Update Wiki Tag', 'intelligence' ),
					'add_new_item'               => __( 'Add New Wiki Tag', 'intelligence' ),
					'new_item_name'              => __( 'New Wiki Tag Name', 'intelligence' ),
					'separate_items_with_commas' => __( 'Separate wiki tags with commas', 'intelligence' ),
					'add_or_remove_items'        => __( 'Add or remove wiki tags', 'intelligence' ),
					'choose_from_most_used'      => __( 'Choose from the most used wiki tags', 'intelligence' ),
					'not_found'                  => __( 'No wiki tags found.', 'intelligence' ),
					'menu_name'                  => __( 'Tags', 'intelligence' ),
				),
			),
		);

		foreach ( $definitions as $taxonomy => $definition ) {
			/*
			 * Mirrors the wiki post type: private visibility keeps `public` false
			 * (no sitemaps, nav menus or tag cloud) but stays queryable and in
			 * REST so team members and the editor keep working, while
			 * Intelligence_Wiki_Private_Access refuses everyone else.
			 */
			$args = array(
				'labels'             => $definition['labels'],
				'hierarchical'       => $definition['hierarchical'],
				'public'             => $is_public,
				'publicly_queryable' => true,
				'show_ui'            => true,
				'show_in_menu'       => true,
				'show_in_nav_menus'  => $is_public,
				'show_tagcloud'      => $is_public,
				'show_in_quick_edit' => true,
				'show_admin_column'  => true,
				'show_in_rest'       => true,
				'rest_base'          => $definition['rest_base'],
				'query_var'          => $taxonomy,
				'rewrite'            => array(
					'slug'         => $definition['rewrite_slug'],
					'with_front'   => false,
					'hierarchical' => $definition['hierarchical'],
				),
			);

			if ( function_exists( 'apply_filters' ) ) {
				/**
				 * Filters wiki taxonomy registration args.
				 *
				 * @param array  $args       Taxonomy args passed to register_taxonomy().
				 * @param string $taxonomy   Taxonomy name.
				 * @param string $visibility Wiki corpus visibility: public or private.
				 */
				$args = (array) apply_filters( 'intelligence_wiki_taxonomy_args', $args, $taxonomy, $visibility );
			}

			if ( taxonomy_exists( $taxonomy ) ) {
				// Re-registration (for example after a visibility change) starts from a clean object.
				unregister_taxonomy( $taxonomy );
			}
			register_taxonomy( $taxonomy, Intelligence_Wiki_Post_Type::POST_TYPE, $args );
		}
	}

	/**
	 * Whether a migration batch is running, so read gates leave its term lookups alone.
	 */
	public static function is_migrating(): bool {
		return self::$migrating;
	}

	/**
	 * Whether the core-term migration has completed.
	 */
	public static function migration_complete(): bool {
		return self::MIGRATION_VERSION === (string) get_option( self::MIGRATION_OPTION, '' );
	}

	/**
	 * Schedule migration batches until the migration version is stored.
	 */
	public static function maybe_schedule_migration(): void {
		if ( self::migration_complete() || ! function_exists( 'wp_next_scheduled' ) ) {
			return;
		}

		if ( false === wp_next_scheduled( self::MIGRATION_HOOK ) ) {
			wp_schedule_single_event( time(), self::MIGRATION_HOOK );
		}
	}

	/**
	 * Cron callback: run a few batches, then reschedule if work remains.
	 */
	public static function run_scheduled_migration(): void {
		if ( self::migration_complete() || ! self::acquire_lock() ) {
			return;
		}

		try {
			for ( $i = 0; $i < 10; $i++ ) {
				$result = self::migrate_batch();
				if ( $result['complete'] ) {
					return;
				}
			}
		} finally {
			self::release_lock();
		}

		wp_schedule_single_event( time() + 60, self::MIGRATION_HOOK );
	}

	/**
	 * Run the full migration (CLI). Batches until complete.
	 *
	 * @param bool $dry_run Report what would change without writing.
	 * @return array{posts:int,assignments:int,created_terms:int,detached:int,recounted:int,complete:bool}
	 */
	public static function migrate_all( bool $dry_run = false, int $batch_size = self::BATCH_SIZE ): array {
		$totals = array(
			'posts'         => 0,
			'assignments'   => 0,
			'created_terms' => 0,
			'detached'      => 0,
			'recounted'     => 0,
			'complete'      => false,
		);

		$after_id  = 0;
		$created   = array();
		$recounted = array();
		do {
			$result   = self::migrate_batch( $batch_size, $dry_run, $after_id );
			$after_id = $result['last_id'];
			foreach ( array( 'posts', 'assignments', 'detached' ) as $key ) {
				$totals[ $key ] += $result[ $key ];
			}
			$created   += array_flip( $result['created_keys'] );
			$recounted += array_flip( $result['recounted_keys'] );
		} while ( ! $result['complete'] );

		$totals['created_terms'] = count( $created );
		$totals['recounted']     = count( $recounted );
		$totals['complete']      = ! $dry_run;
		return $totals;
	}

	/**
	 * Migrate one batch of wiki posts that still carry core category/post_tag terms.
	 *
	 * Idempotent: wiki terms are matched by slug before being created, wiki
	 * terms are appended, and migrated posts no longer match the batch query.
	 * Stores the migration version once a real (non dry-run) batch finds no
	 * further work.
	 *
	 * @param int  $batch_size Maximum wiki posts in this batch.
	 * @param bool $dry_run    Report what would change without writing.
	 * @param int  $after_id   Only consider post IDs above this (cursor for dry runs).
	 * @return array{posts:int,assignments:int,created_terms:int,detached:int,recounted:int,created_keys:string[],recounted_keys:string[],last_id:int,complete:bool}
	 */
	public static function migrate_batch( int $batch_size = self::BATCH_SIZE, bool $dry_run = false, int $after_id = 0 ): array {
		$previous        = self::$migrating;
		self::$migrating = true;
		try {
			return self::run_batch( $batch_size, $dry_run, $after_id );
		} finally {
			self::$migrating = $previous;
		}
	}

	/**
	 * Body of migrate_batch().
	 *
	 * @param int  $batch_size Maximum wiki posts in this batch.
	 * @param bool $dry_run    Report what would change without writing.
	 * @param int  $after_id   Only consider post IDs above this.
	 * @return array{posts:int,assignments:int,created_terms:int,detached:int,recounted:int,created_keys:string[],recounted_keys:string[],last_id:int,complete:bool}
	 */
	private static function run_batch( int $batch_size, bool $dry_run, int $after_id ): array {
		global $wpdb;

		$result = array(
			'posts'          => 0,
			'assignments'    => 0,
			'created_terms'  => 0,
			'detached'       => 0,
			'recounted'      => 0,
			'created_keys'   => array(),
			'recounted_keys' => array(),
			'last_id'        => $after_id,
			'complete'       => false,
		);

		$legacy     = array_keys( self::LEGACY_MAP );
		$batch_size = max( 1, $batch_size );
		$post_ids   = array_map(
			'intval',
			(array) $wpdb->get_col(
				$wpdb->prepare(
					// @phpstan-ignore-next-line Core table names are interpolated; every value is a placeholder.
					"SELECT DISTINCT tr.object_id FROM {$wpdb->term_relationships} tr
					INNER JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id
					INNER JOIN {$wpdb->posts} p ON p.ID = tr.object_id
					WHERE p.post_type = %s AND tt.taxonomy IN ( %s, %s ) AND tr.object_id > %d
					ORDER BY tr.object_id ASC LIMIT %d",
					Intelligence_Wiki_Post_Type::POST_TYPE,
					$legacy[0],
					$legacy[1],
					$after_id,
					$batch_size
				)
			)
		);

		$default_category = (int) get_option( 'default_category', 0 );
		$created          = array();
		$recount          = array();

		foreach ( $post_ids as $post_id ) {
			++$result['posts'];
			$result['last_id'] = max( $result['last_id'], $post_id );

			foreach ( self::LEGACY_MAP as $core_taxonomy => $wiki_taxonomy ) {
				$core_terms = wp_get_object_terms( $post_id, $core_taxonomy );
				if ( is_wp_error( $core_terms ) || empty( $core_terms ) ) {
					continue;
				}

				$wiki_ids = array();
				$core_ids = array();
				foreach ( $core_terms as $core_term ) {
					$core_ids[] = (int) $core_term->term_id;

					$recount[ $core_taxonomy ][ (int) $core_term->term_taxonomy_id ] = true;
					// Core assigned its default category automatically; it carries no wiki meaning.
					if ( 'category' === $core_taxonomy && (int) $core_term->term_id === $default_category ) {
						continue;
					}
					++$result['assignments'];
					$wiki_id = self::ensure_wiki_term( $core_term, $wiki_taxonomy, $dry_run, $created );
					if ( $wiki_id > 0 ) {
						$wiki_ids[] = $wiki_id;
					}
				}

				$result['detached'] += count( $core_ids );
				if ( $dry_run ) {
					continue;
				}
				if ( ! empty( $wiki_ids ) ) {
					wp_set_object_terms( $post_id, array_values( array_unique( $wiki_ids ) ), $wiki_taxonomy, true );
				}
				wp_remove_object_terms( $post_id, $core_ids, $core_taxonomy );
			}

			if ( ! $dry_run ) {
				clean_object_term_cache( $post_id, Intelligence_Wiki_Post_Type::POST_TYPE );
			}
		}

		$result['created_terms'] = count( $created );
		$result['created_keys']  = array_keys( $created );

		foreach ( $recount as $core_taxonomy => $tt_ids ) {
			$result['recounted'] += count( $tt_ids );
			foreach ( array_keys( $tt_ids ) as $tt_id ) {
				$result['recounted_keys'][] = $core_taxonomy . ':' . $tt_id;
			}
			if ( ! $dry_run ) {
				wp_update_term_count_now( array_keys( $tt_ids ), $core_taxonomy );
			}
		}

		if ( count( $post_ids ) < $batch_size ) {
			$result['complete'] = true;
			if ( ! $dry_run ) {
				update_option( self::MIGRATION_OPTION, self::MIGRATION_VERSION, false );
			}
		}

		return $result;
	}

	/**
	 * Find or create the wiki term matching a core term (by slug), creating
	 * missing category ancestors first so the hierarchy is preserved.
	 *
	 * @param WP_Term             $core_term     Core term.
	 * @param string              $wiki_taxonomy Wiki taxonomy.
	 * @param bool                $dry_run       Do not create terms.
	 * @param array<string,int>   $created       Terms created (or that would be) in this run, keyed taxonomy:slug.
	 * @return int Wiki term ID, or 0 in dry runs for terms that do not exist yet.
	 */
	private static function ensure_wiki_term( $core_term, string $wiki_taxonomy, bool $dry_run, array &$created ): int {
		$existing = get_term_by( 'slug', $core_term->slug, $wiki_taxonomy );
		if ( $existing instanceof WP_Term ) {
			return (int) $existing->term_id;
		}

		$key = $wiki_taxonomy . ':' . $core_term->slug;
		if ( $dry_run ) {
			$created[ $key ] = 0;
			if ( is_taxonomy_hierarchical( $wiki_taxonomy ) && (int) $core_term->parent > 0 ) {
				$parent = get_term( (int) $core_term->parent, $core_term->taxonomy );
				if ( $parent instanceof WP_Term ) {
					self::ensure_wiki_term( $parent, $wiki_taxonomy, true, $created );
				}
			}
			return 0;
		}

		$parent_id = 0;
		if ( is_taxonomy_hierarchical( $wiki_taxonomy ) && (int) $core_term->parent > 0 ) {
			$parent = get_term( (int) $core_term->parent, $core_term->taxonomy );
			if ( $parent instanceof WP_Term ) {
				$parent_id = self::ensure_wiki_term( $parent, $wiki_taxonomy, false, $created );
			}
		}

		$inserted = wp_insert_term(
			$core_term->name,
			$wiki_taxonomy,
			array(
				'slug'        => $core_term->slug,
				'description' => (string) $core_term->description,
				'parent'      => $parent_id,
			)
		);

		if ( is_wp_error( $inserted ) ) {
			// A concurrent batch may have created it; reuse the existing term.
			$term_id = (int) $inserted->get_error_data( 'term_exists' );
			return $term_id > 0 ? $term_id : 0;
		}

		$created[ $key ] = (int) $inserted['term_id'];
		return (int) $inserted['term_id'];
	}

	/**
	 * Take the migration lock. Stale locks (older than ten minutes) are replaced.
	 */
	private static function acquire_lock(): bool {
		if ( add_option( self::MIGRATION_LOCK_OPTION, (string) time(), '', false ) ) {
			return true;
		}

		$locked_at = (int) get_option( self::MIGRATION_LOCK_OPTION, 0 );
		if ( $locked_at > 0 && time() - $locked_at < 10 * MINUTE_IN_SECONDS ) {
			return false;
		}

		update_option( self::MIGRATION_LOCK_OPTION, (string) time(), false );
		return true;
	}

	/**
	 * Release the migration lock.
	 */
	private static function release_lock(): void {
		delete_option( self::MIGRATION_LOCK_OPTION );
	}
}
