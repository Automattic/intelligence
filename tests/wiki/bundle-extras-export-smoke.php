<?php
/**
 * Smoke tests for wiki bundle extras export.
 *
 * Runs without WordPress:
 *
 *   php tests/wiki/bundle-extras-export-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

$GLOBALS['intel_filters'] = array();
$GLOBALS['intel_posts']   = array();

if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public int $ID = 0;
		public string $post_title = '';
		public string $post_name = '';
		public string $post_status = 'publish';
		public string $post_content = '';
		public int $post_parent = 0;
		public string $path = '';
	}
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ): bool {
		return $value instanceof WP_Error;
	}
}

if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( string $title ): string {
		$title = strtolower( trim( $title ) );
		$title = preg_replace( '/[^a-z0-9]+/', '-', $title );
		return trim( (string) $title, '-' );
	}
}

if ( ! function_exists( 'add_action' ) ) {
	function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
		unset( $hook, $callback, $priority, $accepted_args );
	}
}

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
		$GLOBALS['intel_filters'][ $hook ][ $priority ][] = compact( 'callback', 'accepted_args' );
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook, $value, ...$args ) {
		if ( empty( $GLOBALS['intel_filters'][ $hook ] ) ) {
			return $value;
		}
		ksort( $GLOBALS['intel_filters'][ $hook ] );
		foreach ( $GLOBALS['intel_filters'][ $hook ] as $callbacks ) {
			foreach ( $callbacks as $entry ) {
				$value = call_user_func_array(
					$entry['callback'],
					array_slice( array_merge( array( $value ), $args ), 0, (int) $entry['accepted_args'] )
				);
			}
		}
		return $value;
	}
}

if ( ! function_exists( 'get_posts' ) ) {
	function get_posts( array $args = array() ): array {
		$ids = array_map( 'intval', (array) ( $args['post__in'] ?? array() ) );
		$out = array();
		foreach ( $GLOBALS['intel_posts'] as $post ) {
			if ( empty( $ids ) || in_array( (int) $post->ID, $ids, true ) ) {
				$out[] = $post;
			}
		}
		usort( $out, static fn( $a, $b ) => (int) $a->ID <=> (int) $b->ID );
		return $out;
	}
}

class Intelligence_Wiki_Helpers {
	public static function resolve_article_id( string $identifier ) {
		return 'acme' === $identifier ? 1 : new WP_Error();
	}

	public static function expand_parent_subtree( int $parent_id ): array {
		return 1 === $parent_id ? array( 1, 2, 3 ) : array();
	}

	public static function build_path( WP_Post $post ): string {
		return $post->path;
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/wiki/register-bundle-extras-import.php';

function intel_export_assert( bool $condition, string $message, string $detail = '' ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	if ( '' !== $detail ) {
		echo "         {$detail}\n";
	}
	exit( 1 );
}

function intel_post( int $id, string $path, string $title, string $status, string $content ): WP_Post {
	$post               = new WP_Post();
	$post->ID           = $id;
	$post->path         = $path;
	$post->post_title   = $title;
	$post->post_name    = basename( $path );
	$post->post_status  = $status;
	$post->post_content = $content;
	return $post;
}

echo "Bundle extras wiki export smoke\n";

$GLOBALS['intel_posts'] = array(
	intel_post( 1, 'acme', 'Acme', 'publish', 'Root content should not duplicate.' ),
	intel_post( 2, 'acme/editor/page-performance', 'Page Performance', 'private', "Performance notes.\n" ),
	intel_post( 3, 'acme/incidents/sample-outage', 'Sample Outage', 'publish', "Incident notes.\n" ),
);

$agent = array(
	'agent_config' => array(
		'intelligence_wiki_brain' => array(
			'bundle_type' => 'wiki_brain',
			'root'        => 'acme',
		),
	),
);

$extras = apply_filters( 'datamachine_bundle_export_extras', array(), 7, $agent );

intel_export_assert( isset( $extras['wiki'] ), 'wiki extras key is added for wiki brain agent' );
intel_export_assert( 2 === count( $extras['wiki'] ), 'root page is skipped while descendants export' );
intel_export_assert( isset( $extras['wiki']['wiki/acme/editor/page-performance.md'] ), 'descendant path is rooted under wiki/root' );
intel_export_assert( false !== strpos( $extras['wiki']['wiki/acme/editor/page-performance.md'], 'title: "Page Performance"' ), 'export preserves title frontmatter' );
intel_export_assert( false !== strpos( $extras['wiki']['wiki/acme/editor/page-performance.md'], 'status: "private"' ), 'export preserves status frontmatter' );
intel_export_assert( false !== strpos( $extras['wiki']['wiki/acme/incidents/sample-outage.md'], "Incident notes.\n" ), 'export preserves markdown body' );

$non_brain = apply_filters( 'datamachine_bundle_export_extras', array(), 7, array( 'agent_config' => array() ) );
intel_export_assert( array() === $non_brain, 'non-wiki agents do not export wiki extras' );

echo "Bundle extras wiki export smoke passed.\n";
