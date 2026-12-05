<?php
/**
 * Smoke tests for first-class wiki root metadata.
 *
 * Runs via:
 *
 *   php tests/wiki/root-metadata-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public int $ID = 0;
		public string $post_type = 'wiki';
		public string $post_status = 'publish';
		public string $post_name = '';
		public string $post_title = '';
		public int $post_parent = 0;
		public string $post_content = '';
		public string $post_modified = '2026-04-28 00:00:00';

		public function __construct( array $data = array() ) {
			foreach ( $data as $key => $value ) {
				$this->{$key} = $value;
			}
		}
	}
}

$intel_filters = array();

function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['intel_filters'][ $hook ][ $priority ][] = compact( 'callback', 'accepted_args' );
}

function remove_all_filters( string $hook ): void {
	unset( $GLOBALS['intel_filters'][ $hook ] );
}

function apply_filters( string $hook, $value, ...$args ) {
	if ( empty( $GLOBALS['intel_filters'][ $hook ] ) ) {
		return $value;
	}

	ksort( $GLOBALS['intel_filters'][ $hook ] );
	foreach ( $GLOBALS['intel_filters'][ $hook ] as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			$accepted = (int) $entry['accepted_args'];
			$value    = call_user_func_array( $entry['callback'], array_slice( array_merge( array( $value ), $args ), 0, $accepted ) );
		}
	}

	return $value;
}

function sanitize_title( string $title ): string {
	$title = strtolower( trim( $title ) );
	$title = preg_replace( '/[^a-z0-9]+/', '-', $title );
	return trim( (string) $title, '-' );
}

function get_post( $post_id ) {
	return $GLOBALS['intel_posts'][ (int) $post_id ] ?? null;
}

function intel_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-roots.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-helpers.php';

echo "Wiki root metadata smoke\n";

$core_defaults = Intelligence_Wiki_Roots::defaults();
intel_assert( array() === $core_defaults, 'core root defaults are empty' );
intel_assert( array() === Intelligence_Wiki_Roots::all(), 'core root registry can run with no bundled filters' );

add_filter(
	'intelligence_wiki_brain_manifest_paths',
	static function (): array {
		return array();
	},
	PHP_INT_MIN
);

require_once dirname( __DIR__, 2 ) . '/inc/wiki/register-bundled-brains.php';

$defaults = Intelligence_Wiki_Roots::all();
intel_assert( array() === $defaults, 'registering loader keeps core roots empty without plugin-supplied manifests' );

$root = Intelligence_Wiki_Roots::get( ' /WordPress.com/ ' );
intel_assert( null === $root, 'unknown root returns null without plugin-supplied metadata' );

$path_root = Intelligence_Wiki_Roots::for_path( '/woocommerce/extensions/subscriptions/' );
intel_assert( null === $path_root, 'for_path returns null for unknown root segment' );
intel_assert( null === Intelligence_Wiki_Roots::for_path( 'unknown/foo' ), 'unknown roots return null' );
intel_assert( null === Intelligence_Wiki_Roots::for_path( '' ), 'empty paths return null' );

add_filter(
	'intelligence_wiki_roots',
	static function ( array $roots ): array {
		$roots['support-wiki'] = array(
			'display_title' => 'Support Wiki',
			'type'          => 'team',
		);
		$roots['bad-root']     = 'not metadata';
		$roots['empty-root']   = array( 'slug' => '///' );
		return $roots;
	}
);

$filtered = Intelligence_Wiki_Roots::all();
intel_assert( isset( $filtered['support-wiki'] ), 'filter can add custom root metadata' );
intel_assert( 'Support Wiki' === $filtered['support-wiki']['display_title'], 'custom root display title is preserved' );
intel_assert( 'team' === $filtered['support-wiki']['type'], 'custom root type is preserved' );
intel_assert( '' === $filtered['support-wiki']['description'], 'missing custom description falls back to empty string' );
intel_assert( ! isset( $filtered['bad-root'] ), 'non-array filter entries are ignored' );
intel_assert( ! isset( $filtered['empty-root'] ), 'empty filter slugs are ignored' );
intel_assert( 'Support Wiki' === Intelligence_Wiki_Roots::for_path( 'support-wiki/foo' )['display_title'], 'for_path sees filtered roots' );

remove_all_filters( 'intelligence_wiki_roots' );
intel_assert( null === Intelligence_Wiki_Roots::get( 'support-wiki' ), 'filter removal restores empty core defaults' );

add_filter(
	'intelligence_wiki_roots',
	static function ( array $roots ): array {
		$roots['personal'] = array(
			'display_title' => 'Personal',
			'type'          => 'personal',
		);
		return $roots;
	}
);

$GLOBALS['intel_posts'] = array();
$root                  = new WP_Post(
	array(
		'ID'         => 1,
		'post_name'  => 'personal',
		'post_title' => 'Personal',
	)
);
$GLOBALS['intel_posts'][1] = $root;

$child              = new WP_Post(
	array(
		'ID'          => 2,
		'post_name'   => 'projects',
		'post_title'  => 'Projects',
		'post_parent' => 1,
	)
);
$GLOBALS['intel_posts'][2] = $child;

$article = Intelligence_Wiki_Helpers::format_article( $child );
intel_assert( 'personal/projects' === $article['path'], 'format_article still builds full article path' );
intel_assert( isset( $article['root'] ) && is_array( $article['root'] ), 'format_article adds root metadata' );
intel_assert( 'personal' === $article['root']['slug'], 'format_article root metadata uses top-level path segment' );
intel_assert( 'personal' === $article['root']['type'], 'format_article root metadata includes type' );

echo "Wiki root metadata smoke passed.\n";
