<?php
/**
 * Smoke tests for wiki corpus visibility and federated search read policy.
 *
 * Runs via:
 *
 *   php tests/wiki/wiki-visibility-search-policy-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

function _x( $text, $_context = '', $_domain = 'default' ) { return $text; }
function __( $text, $_domain = 'default' ) { return $text; }
function current_user_can( string $capability ): bool { return ! empty( $GLOBALS['intel_caps'][ $capability ] ); }
function get_option( string $name, $default = false ) { return $GLOBALS['intel_options'][ $name ] ?? $default; }
function add_action( string $_hook, callable $_callback, int $_priority = 10, int $_accepted_args = 1 ): void {}
function post_type_exists( string $post_type ): bool { return 'wiki' === $post_type; }
function get_permalink( int $post_id ): string { return 'https://example.test/wiki/' . $post_id; }
function wp_strip_all_tags( string $text ): string { return strip_tags( $text ); }

function apply_filters( string $hook, $value, ...$args ) {
	$GLOBALS['intel_filter_calls'][] = array( $hook, $value, $args );

	if ( 'intelligence_wiki_visibility' === $hook && isset( $GLOBALS['intel_filter_visibility'] ) ) {
		return $GLOBALS['intel_filter_visibility'];
	}

	if ( 'intelligence_public_wiki_data_readable' === $hook && array_key_exists( 'intel_filter_readable', $GLOBALS ) ) {
		return $GLOBALS['intel_filter_readable'];
	}

	return $value;
}

function register_post_type( string $post_type, array $args ): void {
	$GLOBALS['intel_registered_post_types'][ $post_type ] = $args;
}

class WP_Post {
	public int $ID = 123;
	public int $post_author = 1;
	public string $post_title = 'Private Recipe';
	public string $post_content = 'Secret gumbo recipe';
	public string $post_modified_gmt = '2026-06-02 00:00:00';
	public string $post_name = 'private-recipe';
	public string $post_status = 'publish';
	public string $post_password = '';
}

class WP_Query {
	public array $posts;

	public function __construct( array $args ) {
		$GLOBALS['intel_query_count'] = ( $GLOBALS['intel_query_count'] ?? 0 ) + 1;
		$GLOBALS['intel_last_query']  = $args;
		$this->posts                 = array( new WP_Post() );
	}
}

class Intelligence_Search_Result {
	public static function build( array $result ): array {
		return $result;
	}
}

function intel_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-public-read-policy.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-post-type.php';
require_once dirname( __DIR__, 2 ) . '/inc/search/class-intelligence-search-local.php';

echo "Wiki visibility + federated search policy smoke\n";

$GLOBALS['intel_caps']                  = array( 'read' => true );
$GLOBALS['intel_options']               = array(
	'blog_public'                  => '1',
	'intelligence_wiki_visibility' => 'public',
);
$GLOBALS['intel_registered_post_types'] = array();
$GLOBALS['intel_filter_calls']          = array();
$GLOBALS['intel_query_count']           = 0;

Intelligence_Wiki_Post_Type::register_post_type();
$public_args = $GLOBALS['intel_registered_post_types']['wiki'] ?? array();
intel_assert( true === ( $public_args['public'] ?? null ), 'public visibility keeps wiki public' );
intel_assert( true === ( $public_args['publicly_queryable'] ?? null ), 'public visibility keeps wiki publicly queryable' );
intel_assert( false === ( $public_args['exclude_from_search'] ?? null ), 'public visibility keeps wiki in core search' );
intel_assert( true === ( $public_args['show_ui'] ?? null ), 'public visibility shows the wiki admin UI' );
intel_assert( true === ( $public_args['show_in_menu'] ?? null ), 'public visibility shows the wiki admin menu' );
intel_assert( true === Intelligence_Wiki_Public_Read_Policy::can_read_public_wiki_data(), 'read-only principal can read a public corpus' );

$public_results = Intelligence_Search_Local::wiki( 'gumbo', 5 );
intel_assert( 1 === count( $public_results ), 'public federated wiki search returns results' );
intel_assert( 1 === $GLOBALS['intel_query_count'], 'public federated wiki search runs WP_Query' );

$GLOBALS['intel_options']               = array(
	'blog_public'                  => '1',
	'intelligence_wiki_visibility' => 'private',
);
$GLOBALS['intel_registered_post_types'] = array();
$GLOBALS['intel_query_count']           = 0;

Intelligence_Wiki_Post_Type::register_post_type();
$private_args = $GLOBALS['intel_registered_post_types']['wiki'] ?? array();
intel_assert( false === ( $private_args['public'] ?? null ), 'private visibility registers wiki as non-public' );
intel_assert( true === ( $private_args['publicly_queryable'] ?? null ), 'private visibility keeps /wiki/ requests parseable for the private access gate' );
intel_assert( true === ( $private_args['show_ui'] ?? null ), 'private visibility keeps the wiki admin UI' );
intel_assert( true === ( $private_args['show_in_menu'] ?? null ), 'private visibility keeps the wiki admin menu' );
intel_assert( false === ( $private_args['show_in_nav_menus'] ?? null ), 'private visibility hides wiki from the nav-menu picker' );
intel_assert( 'page' === ( $private_args['capability_type'] ?? null ), 'private wiki admin stays gated by page capabilities' );
intel_assert( true === ( $private_args['exclude_from_search'] ?? null ), 'private visibility excludes wiki from core search' );
intel_assert( false === Intelligence_Wiki_Public_Read_Policy::can_read_public_wiki_data(), 'private visibility blocks read-only principal by default' );
intel_assert( false === Intelligence_Wiki_Public_Read_Policy::can_view_wiki(), 'private visibility blocks wiki views for read-only principal' );
$GLOBALS['intel_caps']['read_private_pages'] = true;
intel_assert( true === Intelligence_Wiki_Public_Read_Policy::can_view_wiki(), 'read_private_pages principal can view the private wiki' );
unset( $GLOBALS['intel_caps']['read_private_pages'] );

$private_results = Intelligence_Search_Local::wiki( 'gumbo', 5 );
intel_assert( array() === $private_results, 'private visibility returns zero federated wiki results' );
intel_assert( 0 === $GLOBALS['intel_query_count'], 'private visibility short-circuits before WP_Query' );

$GLOBALS['intel_caps'][ Intelligence_Capabilities::READ ] = true;
intel_assert( true === Intelligence_Wiki_Public_Read_Policy::can_read_public_wiki_data(), 'Intelligence read principal can read private corpus' );

$private_editor_results = Intelligence_Search_Local::wiki( 'gumbo', 5 );
intel_assert( 1 === count( $private_editor_results ), 'Intelligence read principal can federated-search private corpus' );
intel_assert( 1 === $GLOBALS['intel_query_count'], 'Intelligence read principal federated search runs WP_Query' );
intel_assert(
	'any' === ( $GLOBALS['intel_last_query']['post_status'] ?? null ),
	'Intelligence read principal federated search includes non-public statuses (post_status=any)'
);

// A read-only public principal (no edit_pages) still clamps to published even
// when the corpus visibility is public, so private articles never leak.
$GLOBALS['intel_caps']                  = array( 'read' => true );
$GLOBALS['intel_options']               = array(
	'blog_public'                  => '1',
	'intelligence_wiki_visibility' => 'public',
);
$GLOBALS['intel_registered_post_types'] = array();
$GLOBALS['intel_query_count']           = 0;
Intelligence_Wiki_Post_Type::register_post_type();

Intelligence_Search_Local::wiki( 'gumbo', 5 );
intel_assert(
	'publish' === ( $GLOBALS['intel_last_query']['post_status'] ?? null ),
	'public read-only principal federated search stays clamped to published'
);

$post_type_arg_filters = array_values(
	array_filter(
		$GLOBALS['intel_filter_calls'],
		fn( array $call ): bool => 'intelligence_wiki_post_type_args' === $call[0]
	)
);
intel_assert( ! empty( $post_type_arg_filters ), 'wiki post type args filter is applied' );
intel_assert( 'private' === ( $post_type_arg_filters[1][2][0] ?? null ), 'wiki post type args filter receives private visibility' );

echo "\nAll wiki visibility/search policy assertions passed.\n";
