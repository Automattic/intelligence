<?php
/**
 * Smoke tests for lightweight wiki tree indexing and scoped rendering.
 *
 * Runs via:
 *
 *   php tests/wiki/wiki-tree-query-index-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

function __( $text, $_domain = 'default' ) { return $text; }
function current_user_can( string $_capability ): bool { return true; }
function get_option( string $_name, $default = false ) { return $default; }
function get_post_stati(): array { return array( 'publish' => 'publish', 'draft' => 'draft', 'private' => 'private' ); }
function sanitize_title( string $title ): string { return trim( strtolower( preg_replace( '/[^a-z0-9]+/', '-', $title ) ), '-' ); }
function apply_filters( string $hook, $value, ...$args ) {
	unset( $args );
	if ( 'intelligence_wiki_ability_scoped_root' === $hook ) {
		return $GLOBALS['intel_scoped_root'] ?? $value;
	}
	if ( 'intelligence_wiki_roots' === $hook ) {
		return array(
			'acme'       => array(
				'slug'          => 'acme',
				'display_title' => 'Acme',
				'type'          => 'brain',
				'description'   => 'Acme root',
			),
			'other-root' => array(
				'slug'          => 'other-root',
				'display_title' => 'Other Root',
				'type'          => 'brain',
				'description'   => 'Other root',
			),
		);
	}
	return $value;
}

function get_posts( array $_args ): array {
	$GLOBALS['intel_get_posts_calls'] = ( $GLOBALS['intel_get_posts_calls'] ?? 0 ) + 1;
	return array();
}

function get_post( int $_post_id ) {
	$GLOBALS['intel_get_post_calls'] = ( $GLOBALS['intel_get_post_calls'] ?? 0 ) + 1;
	return null;
}

function intel_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

class Intel_Wiki_Tree_Test_DB {
	public string $posts       = 'wp_posts';
	public string $postmeta    = 'wp_postmeta';
	public string $last_error  = '';
	public array $queries      = array();
	public int $fail_on_query  = 0;
	public bool $empty         = false;
	private array $last_params = array();

	public function prepare( string $query, array $params = array() ): string {
		$this->last_params = $params;
		$this->queries[]   = array(
			'query'  => $query,
			'params' => $params,
		);
		return $query;
	}

	public function get_results( string $query ): array {
		$this->last_error = '';
		if ( $this->fail_on_query === count( $this->queries ) ) {
			$this->last_error = 'refused ORDER BY';
			return array();
		}
		if ( $this->empty ) {
			return array();
		}

		$exclude_observations = str_contains( $query, 'observation_meta' );
		$rows                 = array(
			$this->row( 1, 0, 'acme', 'Acme' ),
			$this->row( 2, 1, 'growth', 'Growth' ),
			$this->row( 3, 2, 'signals', 'Signals' ),
			$this->row( 4, 0, 'other-root', 'Other Root' ),
			$this->row( 5, 4, 'outside', 'Outside' ),
			$this->row( 6, 1, 'observation-day', 'Observation Day' ),
			$this->row( 7, 0, 'orphan-topic', 'Orphan Topic' ),
		);

		if ( $exclude_observations ) {
			$rows = array_values( array_filter( $rows, static fn( object $row ): bool => 6 !== (int) $row->ID ) );
		}

		if ( str_contains( $query, 'p.post_parent = 0' ) ) {
			$rows = array_values( array_filter( $rows, static fn( object $row ): bool => 0 === (int) $row->post_parent ) );
		}

		if ( str_contains( $query, 'p.post_name = %s' ) ) {
			$slug = (string) ( $this->last_params[1] ?? '' );
			$rows = array_values( array_filter( $rows, static fn( object $row ): bool => $slug === (string) $row->post_name ) );
		}

		if ( str_contains( $query, 'p.post_parent IN' ) ) {
			$parent_ids = array_values( array_filter( $this->last_params, 'is_int' ) );
			$rows       = array_values( array_filter( $rows, static fn( object $row ): bool => in_array( (int) $row->post_parent, $parent_ids, true ) ) );
		}

		return $rows;
	}

	private function row( int $id, int $parent, string $slug, string $title ): object {
		return (object) array(
			'ID'          => $id,
			'post_parent' => $parent,
			'post_name'   => $slug,
			'post_title'  => $title,
		);
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-ability-base.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-helpers.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-roots.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-tree-ability.php';

echo "Wiki tree query index smoke\n";

$GLOBALS['wpdb']                  = new Intel_Wiki_Tree_Test_DB();
$GLOBALS['intel_scoped_root']     = 'acme';
$GLOBALS['intel_get_posts_calls'] = 0;
$GLOBALS['intel_get_post_calls']  = 0;

$scoped = Intelligence_Wiki_Tree_Ability::execute( array() );

intel_assert( true === $scoped['success'], 'scoped tree succeeds' );
intel_assert( 3 === $scoped['count'], 'scoped tree counts only root descendants' );
intel_assert( 'acme' === ( $scoped['tree'][0]['slug'] ?? '' ), 'scoped tree starts at requested root' );
intel_assert( 'growth' === ( $scoped['tree'][0]['children'][0]['slug'] ?? '' ), 'scoped tree includes child branch' );
intel_assert( ! str_contains( $scoped['tree_text'], 'Other Root' ), 'scoped tree excludes sibling roots' );
intel_assert( ! str_contains( $scoped['tree_text'], 'Observation Day' ), 'observation rows stay excluded by default' );
intel_assert( 0 === $GLOBALS['intel_get_posts_calls'], 'tree ability does not hydrate posts with get_posts' );
intel_assert( 0 === $GLOBALS['intel_get_post_calls'], 'tree ability does not walk parents with get_post' );

$query = $GLOBALS['wpdb']->queries[0]['query'] ?? '';
intel_assert( str_contains( $query, 'SELECT p.ID, p.post_parent, p.post_name, p.post_title' ), 'tree query selects only projected columns' );
intel_assert( ! str_contains( $query, 'post_content' ), 'tree query does not select content columns' );

$GLOBALS['intel_scoped_root'] = null;
$full                         = Intelligence_Wiki_Tree_Ability::execute( array( 'include_observations' => true ) );
intel_assert( 6 === $full['count'], 'full tree can include observations when requested' );
intel_assert( str_contains( $full['tree_text'], 'Other Root' ), 'full tree includes sibling roots' );
intel_assert( str_contains( $full['tree_text'], 'Observation Day' ), 'include_observations preserves observation rows' );
intel_assert( ! str_contains( $full['tree_text'], 'Orphan Topic' ), 'full tree excludes unregistered top-level articles' );
intel_assert( 'orphan-topic' === ( $full['unregistered_top_level'][0]['slug'] ?? '' ), 'full tree reports unregistered top-level articles separately' );

$failure = array(
	'success' => false,
	'message' => "The wiki's pages couldn't be read.",
);

$GLOBALS['wpdb']                = new Intel_Wiki_Tree_Test_DB();
$GLOBALS['wpdb']->fail_on_query = 1;
intel_assert( $failure === Intelligence_Wiki_Tree_Ability::execute( array() ), 'full tree query failure returns a public-safe error' );

$GLOBALS['wpdb']->empty = true;
intel_assert(
	array(
		'success' => true,
		'message' => 'Wiki is empty.',
		'roots'   => array_values( Intelligence_Wiki_Roots::all() ),
		'tree'    => array(),
		'count'   => 0,
	) === Intelligence_Wiki_Tree_Ability::execute( array() ),
	'a successful query with no rows still returns the empty wiki response'
);

$GLOBALS['intel_scoped_root'] = 'acme';
foreach ( array( 1 => 'root lookup', 3 => 'descendant lookup' ) as $query_number => $lookup ) {
	$GLOBALS['wpdb']                = new Intel_Wiki_Tree_Test_DB();
	$GLOBALS['wpdb']->fail_on_query = $query_number;
	intel_assert( $failure === Intelligence_Wiki_Tree_Ability::execute( array() ), "scoped $lookup failure returns an error instead of an empty or partial tree" );
	intel_assert( $query_number === count( $GLOBALS['wpdb']->queries ), "scoped traversal stops on failed $lookup" );
}

echo "\nAll wiki tree query index assertions passed.\n";
