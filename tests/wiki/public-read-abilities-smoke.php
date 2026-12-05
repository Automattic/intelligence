<?php
/**
 * Smoke tests for public read-only wiki ability access.
 *
 * Runs via:
 *
 *   php tests/wiki/public-read-abilities-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

function __( $text, $_domain = 'default' ) { return $text; }
function get_post_stati(): array { return array( 'publish' => 'publish', 'draft' => 'draft', 'private' => 'private' ); }
function current_user_can( string $capability ): bool { return ! empty( $GLOBALS['intel_caps'][ $capability ] ); }
function get_option( string $name, $default = false ) { return $GLOBALS['intel_options'][ $name ] ?? $default; }
function apply_filters( string $_hook, $value ) { return $value; }
function doing_action( string $_hook ): bool { return true; }
function did_action( string $_hook ): int { return 1; }
function add_action( string $_hook, callable $_callback, int $_priority = 10, int $_accepted_args = 1 ): void {}
function add_filter( string $_hook, callable $_callback, int $_priority = 10, int $_accepted_args = 1 ): void {}
function wp_register_ability( string $name, array $args ): void { $GLOBALS['intel_registered_abilities'][ $name ] = $args; }

function intel_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-ability-base.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-helpers.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-read-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-search-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-tree-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-list-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-chronology-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-brain-retrieve-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-brain-recent-signals-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-graph-search-entities-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-graph-related-entities-ability.php';

echo "Public wiki read ability smoke\n";

$GLOBALS['intel_caps'] = array();
$GLOBALS['intel_options'] = array( 'blog_public' => '1' );
Intelligence_Wiki_Read_Ability::register();
intel_assert( false === call_user_func( $GLOBALS['intel_registered_abilities'][ Intelligence_Wiki_Read_Ability::NAME ]['permission_callback'] ), 'public site blocks anonymous reads of a default (private) wiki' );
$GLOBALS['intel_options'] = array(
	'blog_public'                  => '1',
	'intelligence_wiki_visibility' => 'public',
);

$read_classes = array(
	Intelligence_Wiki_Read_Ability::class,
	Intelligence_Wiki_Search_Ability::class,
	Intelligence_Wiki_Tree_Ability::class,
	Intelligence_Wiki_List_Ability::class,
	Intelligence_Wiki_Chronology_Ability::class,
	Intelligence_Wiki_Brain_Retrieve_Ability::class,
	Intelligence_Wiki_Brain_Recent_Signals_Ability::class,
	Intelligence_Wiki_Graph_Search_Entities_Ability::class,
	Intelligence_Wiki_Graph_Related_Entities_Ability::class,
);

foreach ( $read_classes as $class ) {
	$class::register();
	$registered = $GLOBALS['intel_registered_abilities'][ $class::NAME ] ?? array();
	intel_assert( is_callable( $registered['permission_callback'] ?? null ), "{$class} registers permission callback" );
	intel_assert( array( 'Intelligence_Wiki_Public_Read_Policy', 'can_use_public_read_ability' ) === $registered['permission_callback'], "{$class} uses shared public read policy" );
	intel_assert( true === call_user_func( $registered['permission_callback'] ), "{$class} allows public read" );
	intel_assert( true === ( $registered['meta']['annotations']['readonly'] ?? false ), "{$class} remains read-only" );
}

$GLOBALS['intel_options'] = array(
	'blog_public'                  => '0',
	'intelligence_wiki_visibility' => 'public',
);
$private_site_registered = $GLOBALS['intel_registered_abilities'][ Intelligence_Wiki_Read_Ability::NAME ] ?? array();
intel_assert( false === call_user_func( $private_site_registered['permission_callback'] ), 'private site blocks anonymous public read abilities' );
$GLOBALS['intel_options'] = array(
	'blog_public'                  => '1',
	'intelligence_wiki_visibility' => 'public',
);

intel_assert( 'publish' === Intelligence_Wiki_Helpers::resolve_query_status( array( 'status' => 'any' ) ), 'anonymous status=any is clamped to publish' );
intel_assert( 'publish' === Intelligence_Wiki_Helpers::resolve_query_status( array( 'status' => 'private' ) ), 'anonymous private status is clamped to publish' );
intel_assert( 'publish' === Intelligence_Wiki_Helpers::resolve_query_status( array() ), 'anonymous default (no status) clamps to publish' );
intel_assert( true === Intelligence_Wiki_Helpers::can_read_status( 'publish' ), 'anonymous can read publish' );
intel_assert( false === Intelligence_Wiki_Helpers::can_read_status( 'draft' ), 'anonymous cannot read draft' );

$GLOBALS['intel_caps']['edit_pages'] = true;

intel_assert( 'any' === Intelligence_Wiki_Helpers::resolve_query_status( array( 'status' => 'any' ) ), 'editor status=any is preserved' );
intel_assert( 'private' === Intelligence_Wiki_Helpers::resolve_query_status( array( 'status' => 'private' ) ), 'editor private status is preserved' );
intel_assert( 'any' === Intelligence_Wiki_Helpers::resolve_query_status( array() ), 'editor default (no status) includes non-public statuses' );
intel_assert( 'any' === Intelligence_Wiki_Helpers::resolve_query_status( array( 'status' => '' ) ), 'editor blank status includes non-public statuses' );
intel_assert( true === Intelligence_Wiki_Helpers::can_read_status( 'draft' ), 'editor can read draft' );

echo "\nAll public wiki read ability assertions passed.\n";
