<?php
/**
 * Smoke: wiki-owned taxonomies, the core-term migration, and wiki term writers.
 *
 * - Registration: the wiki post type no longer uses core category/post_tag;
 *   wiki_category (hierarchical) and wiki_tag follow the wiki visibility.
 * - Migration: copies wiki posts' category/post_tag assignments to matching
 *   wiki terms (hierarchy preserved), detaches the core terms and recounts
 *   them; dry runs write nothing; a second run is a no-op; other content
 *   keeps its core terms.
 * - Writers: legacy `category`/`post_tag` term inputs resolve to the wiki
 *   taxonomies.
 *
 *   php tests/wiki/wiki-taxonomies-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}
if ( ! defined( 'MINUTE_IN_SECONDS' ) ) {
	define( 'MINUTE_IN_SECONDS', 60 );
}

class WP_Term {
	public int $term_id          = 0;
	public int $term_taxonomy_id = 0;
	public string $taxonomy      = '';
	public string $name          = '';
	public string $slug          = '';
	public string $description   = '';
	public int $parent           = 0;
	public int $count            = 0;

	public function __construct( array $data ) {
		foreach ( $data as $key => $value ) {
			$this->{$key} = $value;
		}
	}
}

class WP_Error {
	private string $code;
	private $data;
	public function __construct( string $code = '', string $message = '', $data = null ) {
		unset( $message );
		$this->code = $code;
		$this->data = $data;
	}
	public function get_error_code(): string {
		return $this->code;
	}
	public function get_error_message(): string {
		return $this->code;
	}
	public function get_error_data( $code = '' ) {
		return $code === $this->code ? $this->data : null;
	}
}

function _x( $text, $_context = '', $_domain = 'default' ) {
	return $text;
}
function __( $text, $_domain = 'default' ) {
	return $text;
}
function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}
function apply_filters( $_hook, $value, ...$_args ) {
	return $value;
}
function add_action( ...$_args ): void {}
function current_user_can( $_cap ): bool {
	return true;
}
function get_option( $key, $default_value = false ) {
	return $GLOBALS['t_options'][ $key ] ?? $default_value;
}
function update_option( $key, $value, $_autoload = null ): bool {
	$GLOBALS['t_options'][ $key ] = $value;
	return true;
}
function add_option( $key, $value, $_deprecated = '', $_autoload = null ): bool {
	if ( array_key_exists( $key, $GLOBALS['t_options'] ) ) {
		return false;
	}
	$GLOBALS['t_options'][ $key ] = $value;
	return true;
}
function delete_option( $key ): bool {
	unset( $GLOBALS['t_options'][ $key ] );
	return true;
}
function wp_next_scheduled( $hook ) {
	return $GLOBALS['t_cron'][ $hook ] ?? false;
}
function wp_schedule_single_event( $timestamp, $hook ): bool {
	$GLOBALS['t_cron'][ $hook ] = $timestamp;
	return true;
}

// Registration doubles.
function register_post_type( $post_type, $args ): void {
	$GLOBALS['t_post_types'][ $post_type ] = $args;
}
function register_taxonomy( $taxonomy, $object_type, $args ): void {
	$GLOBALS['t_taxonomies'][ $taxonomy ] = array( 'object_type' => (array) $object_type, 'args' => $args );
}
function taxonomy_exists( $taxonomy ): bool {
	return isset( $GLOBALS['t_taxonomies'][ $taxonomy ] );
}
function unregister_taxonomy( $taxonomy ): bool {
	unset( $GLOBALS['t_taxonomies'][ $taxonomy ] );
	return true;
}
function is_taxonomy_hierarchical( $taxonomy ): bool {
	return ! empty( $GLOBALS['t_taxonomies'][ $taxonomy ]['args']['hierarchical'] );
}
function is_object_in_taxonomy( $object_type, $taxonomy ): bool {
	return in_array( $object_type, $GLOBALS['t_taxonomies'][ $taxonomy ]['object_type'] ?? array(), true );
}
function get_taxonomy( $taxonomy ) {
	if ( ! taxonomy_exists( $taxonomy ) ) {
		return false;
	}
	return (object) array( 'name' => $taxonomy, 'cap' => (object) array( 'assign_terms' => 'edit_posts', 'manage_terms' => 'manage_categories' ) );
}

// Term store doubles.
function t_find( callable $match ) {
	foreach ( $GLOBALS['t_terms'] as $term ) {
		if ( $match( $term ) ) {
			return $term;
		}
	}
	return null;
}
function get_term( $term_id, $taxonomy = '' ) {
	return t_find( static fn( $t ) => (int) $term_id === $t->term_id && ( '' === $taxonomy || $taxonomy === $t->taxonomy ) );
}
function get_term_by( $field, $value, $taxonomy ) {
	$term = t_find( static fn( $t ) => $taxonomy === $t->taxonomy && ( 'id' === $field ? (int) $value === $t->term_id : (string) $value === $t->slug ) );
	return $term ?? false;
}
function wp_insert_term( $name, $taxonomy, $args = array() ) {
	$slug = (string) ( $args['slug'] ?? strtolower( (string) $name ) );
	if ( get_term_by( 'slug', $slug, $taxonomy ) ) {
		return new WP_Error( 'term_exists', 'exists', get_term_by( 'slug', $slug, $taxonomy )->term_id );
	}
	$id                   = count( $GLOBALS['t_terms'] ) + 100;
	$GLOBALS['t_terms'][] = new WP_Term(
		array(
			'term_id'          => $id,
			'term_taxonomy_id' => $id + 1000,
			'taxonomy'         => $taxonomy,
			'name'             => (string) $name,
			'slug'             => $slug,
			'description'      => (string) ( $args['description'] ?? '' ),
			'parent'           => (int) ( $args['parent'] ?? 0 ),
		)
	);
	++$GLOBALS['t_inserts'];
	return array( 'term_id' => $id, 'term_taxonomy_id' => $id + 1000 );
}
function wp_get_object_terms( $object_id, $taxonomy ) {
	$ids = $GLOBALS['t_rel'][ (int) $object_id ][ $taxonomy ] ?? array();
	return array_values( array_filter( array_map( static fn( $id ) => get_term( $id, $taxonomy ), $ids ) ) );
}
function wp_set_object_terms( $object_id, $terms, $taxonomy, $append = false ) {
	$current = $append ? ( $GLOBALS['t_rel'][ (int) $object_id ][ $taxonomy ] ?? array() ) : array();
	$GLOBALS['t_rel'][ (int) $object_id ][ $taxonomy ] = array_values( array_unique( array_merge( $current, array_map( 'intval', (array) $terms ) ) ) );
	++$GLOBALS['t_writes'];
	return $terms;
}
function wp_remove_object_terms( $object_id, $terms, $taxonomy ): bool {
	$GLOBALS['t_rel'][ (int) $object_id ][ $taxonomy ] = array_values( array_diff( $GLOBALS['t_rel'][ (int) $object_id ][ $taxonomy ] ?? array(), array_map( 'intval', (array) $terms ) ) );
	++$GLOBALS['t_writes'];
	return true;
}
function wp_update_term_count_now( $tt_ids, $taxonomy ): bool {
	foreach ( (array) $tt_ids as $tt_id ) {
		$GLOBALS['t_recounted'][ $taxonomy ][] = (int) $tt_id;
	}
	return true;
}
function clean_object_term_cache( ...$_args ): void {}

/**
 * Database double answering the migration batch query.
 */
class wpdb {
	public string $posts              = 'wp_posts';
	public string $term_taxonomy      = 'wp_term_taxonomy';
	public string $term_relationships = 'wp_term_relationships';
	private array $args               = array();

	public function prepare( string $query, ...$args ): string {
		$this->args = $args;
		return $query;
	}
	public function get_col( $_query ): array {
		list( $post_type, $tax_a, $tax_b, $after, $limit ) = $this->args;
		$ids = array();
		foreach ( $GLOBALS['t_post_types_by_id'] as $id => $type ) {
			if ( $type !== $post_type || $id <= $after ) {
				continue;
			}
			if ( ! empty( $GLOBALS['t_rel'][ $id ][ $tax_a ] ) || ! empty( $GLOBALS['t_rel'][ $id ][ $tax_b ] ) ) {
				$ids[] = (string) $id;
			}
		}
		sort( $ids );
		return array_slice( $ids, 0, $limit );
	}
}

function t_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

function t_term_slugs( int $post_id, string $taxonomy ): array {
	$slugs = array_map( static fn( $t ) => $t->slug, wp_get_object_terms( $post_id, $taxonomy ) );
	sort( $slugs );
	return $slugs;
}

$GLOBALS['wpdb']         = new wpdb();
$GLOBALS['t_options']    = array();
$GLOBALS['t_cron']       = array();
$GLOBALS['t_post_types'] = array();
$GLOBALS['t_taxonomies'] = array(
	'category' => array( 'object_type' => array( 'post' ), 'args' => array( 'hierarchical' => true ) ),
	'post_tag' => array( 'object_type' => array( 'post' ), 'args' => array( 'hierarchical' => false ) ),
);

$root = dirname( __DIR__, 2 );
require_once $root . '/inc/class-intelligence-capabilities.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-public-read-policy.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-post-type.php';
require_once $root . '/inc/wiki/class-intelligence-wiki-taxonomies.php';
require_once $root . '/inc/abilities/wiki/class-wiki-helpers.php';

echo "=== wiki-taxonomies-smoke ===\n";

// ---------------------------------------------------------------------
// Registration per visibility mode.
// ---------------------------------------------------------------------

foreach ( array( 'private', 'public' ) as $visibility ) {
	echo "\n[registration: {$visibility}]\n";
	$GLOBALS['t_options']['intelligence_wiki_visibility'] = $visibility;
	$is_public                                            = 'public' === $visibility;

	Intelligence_Wiki_Post_Type::register_post_type();
	$post_type_taxonomies = (array) ( $GLOBALS['t_post_types']['wiki']['taxonomies'] ?? array() );
	t_assert( ! in_array( 'category', $post_type_taxonomies, true ) && ! in_array( 'post_tag', $post_type_taxonomies, true ), 'wiki does not register core category/post_tag' );
	t_assert( array( 'wiki_category', 'wiki_tag' ) === $post_type_taxonomies, 'wiki declares wiki_category and wiki_tag' );
	t_assert( ! is_object_in_taxonomy( 'wiki', 'category' ) && ! is_object_in_taxonomy( 'wiki', 'post_tag' ), 'core taxonomies are not attached to the wiki' );

	foreach ( array( 'wiki_category' => true, 'wiki_tag' => false ) as $taxonomy => $hierarchical ) {
		$registered = $GLOBALS['t_taxonomies'][ $taxonomy ] ?? null;
		t_assert( null !== $registered && array( 'wiki' ) === $registered['object_type'], "{$taxonomy} is registered on the wiki" );
		$args = $registered['args'];
		t_assert( $hierarchical === $args['hierarchical'], "{$taxonomy} hierarchy" );
		t_assert( $is_public === $args['public'], "{$taxonomy} public follows visibility" );
		t_assert( $is_public === $args['show_in_nav_menus'] && $is_public === $args['show_tagcloud'], "{$taxonomy} nav menus and tag cloud follow visibility" );
		t_assert( true === $args['publicly_queryable'] && true === $args['show_in_rest'] && ! empty( $args['rewrite']['slug'] ), "{$taxonomy} stays queryable and in REST behind the wiki gate" );
		t_assert( ! empty( $args['rest_base'] ) && $taxonomy !== $args['rest_base'], "{$taxonomy} has its own REST base" );
	}
}

// ---------------------------------------------------------------------
// Migration.
// ---------------------------------------------------------------------

echo "\n[migration]\n";
$GLOBALS['t_options']['default_category'] = 1;
$GLOBALS['t_inserts']                     = 0;
$GLOBALS['t_writes']                      = 0;
$GLOBALS['t_recounted']                   = array();
$GLOBALS['t_terms']                       = array(
	new WP_Term( array( 'term_id' => 1, 'term_taxonomy_id' => 11, 'taxonomy' => 'category', 'name' => 'Uncategorized', 'slug' => 'uncategorized' ) ),
	new WP_Term( array( 'term_id' => 2, 'term_taxonomy_id' => 12, 'taxonomy' => 'category', 'name' => 'Projects', 'slug' => 'projects', 'description' => 'Project notes' ) ),
	new WP_Term( array( 'term_id' => 3, 'term_taxonomy_id' => 13, 'taxonomy' => 'category', 'name' => 'Acme', 'slug' => 'acme', 'parent' => 2 ) ),
	new WP_Term( array( 'term_id' => 4, 'term_taxonomy_id' => 14, 'taxonomy' => 'post_tag', 'name' => 'Acme Merger', 'slug' => 'acme-merger' ) ),
	new WP_Term( array( 'term_id' => 5, 'term_taxonomy_id' => 15, 'taxonomy' => 'post_tag', 'name' => 'News', 'slug' => 'news' ) ),
);
$GLOBALS['t_post_types_by_id'] = array(
	10 => 'wiki',
	11 => 'wiki',
	12 => 'wiki',
	20 => 'post',
);
$GLOBALS['t_rel'] = array(
	10 => array( 'category' => array( 1, 3 ), 'post_tag' => array( 4, 5 ) ),
	11 => array( 'category' => array( 1 ) ),
	12 => array( 'post_tag' => array( 5 ) ),
	20 => array( 'category' => array( 2 ), 'post_tag' => array( 5 ) ),
);
$before = $GLOBALS['t_rel'];

$dry = Intelligence_Wiki_Taxonomies::migrate_all( true, 2 );
t_assert( $before === $GLOBALS['t_rel'] && 0 === $GLOBALS['t_inserts'] && 0 === $GLOBALS['t_writes'] && array() === $GLOBALS['t_recounted'], 'dry run writes nothing' );
t_assert( 3 === $dry['posts'] && 4 === $dry['assignments'] && 6 === $dry['detached'], 'dry run reports posts, assignments and core links' );
t_assert( 4 === $dry['created_terms'], 'dry run reports the wiki terms it would create (including ancestors)' );
t_assert( ! Intelligence_Wiki_Taxonomies::migration_complete(), 'dry run does not mark the migration complete' );

Intelligence_Wiki_Taxonomies::maybe_schedule_migration();
t_assert( false !== wp_next_scheduled( Intelligence_Wiki_Taxonomies::MIGRATION_HOOK ), 'pending migration is scheduled' );

$batch = Intelligence_Wiki_Taxonomies::migrate_batch( 2 );
t_assert( 2 === $batch['posts'] && ! $batch['complete'], 'migration runs in batches' );
Intelligence_Wiki_Taxonomies::run_scheduled_migration();
t_assert( Intelligence_Wiki_Taxonomies::migration_complete(), 'scheduled batches complete the migration and store the version' );
t_assert( ! array_key_exists( Intelligence_Wiki_Taxonomies::MIGRATION_LOCK_OPTION, $GLOBALS['t_options'] ), 'migration lock is released' );

t_assert( array() === t_term_slugs( 10, 'category' ) && array() === t_term_slugs( 10, 'post_tag' ), 'wiki post is detached from core terms' );
t_assert( array() === t_term_slugs( 11, 'category' ) && array() === t_term_slugs( 12, 'post_tag' ), 'every wiki post is detached' );
t_assert( array( 'acme' ) === t_term_slugs( 10, 'wiki_category' ), 'category copied to wiki_category' );
t_assert( array( 'acme-merger', 'news' ) === t_term_slugs( 10, 'wiki_tag' ), 'tags copied to wiki_tag' );
t_assert( array( 'news' ) === t_term_slugs( 12, 'wiki_tag' ), 'shared tag copied for another wiki post' );
t_assert( array() === t_term_slugs( 11, 'wiki_category' ), 'auto-assigned default category is not copied' );
$wiki_acme     = get_term_by( 'slug', 'acme', 'wiki_category' );
$wiki_projects = get_term_by( 'slug', 'projects', 'wiki_category' );
t_assert( $wiki_acme && $wiki_projects && $wiki_acme->parent === $wiki_projects->term_id, 'category hierarchy is preserved' );
t_assert( 'Acme Merger' === get_term_by( 'slug', 'acme-merger', 'wiki_tag' )->name && 'Project notes' === $wiki_projects->description, 'name, slug and description are preserved' );
t_assert( 4 === $GLOBALS['t_inserts'], 'each wiki term is created once' );
$recounted = array_map( static fn( $ids ) => array_values( array_unique( $ids ) ), $GLOBALS['t_recounted'] );
sort( $recounted['category'] );
sort( $recounted['post_tag'] );
t_assert( array( 11, 13 ) === $recounted['category'] && array( 14, 15 ) === $recounted['post_tag'], 'affected core terms are recounted' );
t_assert( $before[20] === $GLOBALS['t_rel'][20], 'other content keeps its core terms' );

$snapshot             = $GLOBALS['t_rel'];
$GLOBALS['t_inserts'] = 0;
$GLOBALS['t_writes']  = 0;
$again                = Intelligence_Wiki_Taxonomies::migrate_all();
t_assert( 0 === $again['posts'] && 0 === $GLOBALS['t_inserts'] && 0 === $GLOBALS['t_writes'] && $snapshot === $GLOBALS['t_rel'], 'second run is a no-op' );

// A wiki post that gains a core term again (for example via a filter) is picked up and merged.
$GLOBALS['t_rel'][12]['post_tag'] = array( 4 );
Intelligence_Wiki_Taxonomies::migrate_all();
t_assert( array( 'acme-merger', 'news' ) === t_term_slugs( 12, 'wiki_tag' ) && array() === t_term_slugs( 12, 'post_tag' ) && 0 === $GLOBALS['t_inserts'], 'rerun reuses existing wiki terms and appends' );

// ---------------------------------------------------------------------
// Writers.
// ---------------------------------------------------------------------

echo "\n[writers]\n";
$terms = Intelligence_Wiki_Helpers::normalize_terms( 'category:projects,post_tag:news', true );
t_assert( ! is_wp_error( $terms ) && array( 'wiki_category', 'wiki_tag' ) === array_keys( $terms ), 'legacy category/post_tag inputs resolve to the wiki taxonomies' );
t_assert( array( $wiki_projects->term_id ) === $terms['wiki_category'], 'legacy input resolves wiki term IDs' );
$terms = Intelligence_Wiki_Helpers::normalize_terms( array( 'wiki_tag' => array( 'fresh' ) ), true, true );
Intelligence_Wiki_Helpers::apply_terms( 30, $terms, 'replace' );
t_assert( array( 'fresh' ) === t_term_slugs( 30, 'wiki_tag' ) && empty( $GLOBALS['t_rel'][30]['post_tag'] ), 'writes land in wiki_tag, never core post_tag' );
t_assert( false === get_term_by( 'slug', 'fresh', 'post_tag' ), 'no core term is created' );
t_assert( 'invalid_taxonomy' === Intelligence_Wiki_Helpers::normalize_terms( array( 'nav_menu' => array( 'x' ) ) )->get_error_code(), 'other core taxonomies stay rejected' );

echo "\nAll wiki taxonomies smoke tests passed.\n";
