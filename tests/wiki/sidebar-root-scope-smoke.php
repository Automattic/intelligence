<?php
/**
 * Smoke tests for root-scoped wiki sidebar rendering.
 *
 * Runs via:
 *
 *   php tests/wiki/sidebar-root-scope-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

if ( ! defined( 'ARRAY_A' ) ) {
	define( 'ARRAY_A', 'ARRAY_A' );
}

if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}

if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public int $ID = 0;
		public string $post_type = 'wiki';
		public string $post_status = 'publish';
		public string $post_name = '';
		public string $post_title = '';
		public int $post_parent = 0;

		public function __construct( array $data = array() ) {
			foreach ( $data as $key => $value ) {
				$this->{$key} = $value;
			}
		}
	}
}

if ( ! class_exists( 'wpdb' ) ) {
	class wpdb {
		public string $posts = 'wp_posts';
		public string $postmeta = 'wp_postmeta';

		public function get_results( string $query, string $output = OBJECT ): array {
			$rows = array();
			foreach ( $GLOBALS['intel_posts'] as $post ) {
				if ( 'wiki' !== $post->post_type || 'publish' !== $post->post_status ) {
					continue;
				}

				if ( '1' === (string) ( $GLOBALS['intel_post_meta'][ $post->ID ]['_intelligence_observation'] ?? '' )
					|| '1' === (string) ( $GLOBALS['intel_post_meta'][ $post->ID ]['_intelligence_observation_calendar_parent'] ?? '' ) ) {
					continue;
				}

				$rows[] = array(
					'ID'          => $post->ID,
					'post_parent' => $post->post_parent,
					'post_name'   => $post->post_name,
					'post_title'  => $post->post_title,
				);
			}

			usort(
				$rows,
				static function ( array $a, array $b ): int {
					return ( $a['post_parent'] <=> $b['post_parent'] ) ?: strcmp( $a['post_title'], $b['post_title'] );
				}
			);

			return $rows;
		}
	}
}

$intel_current_post = null;
$intel_is_singular  = false;
$intel_get_posts_calls = 0;
$intel_get_permalink_calls = 0;
$intel_posts        = array(
	1 => new WP_Post(
		array(
			'ID'         => 1,
			'post_name'  => 'acme',
			'post_title' => 'Acme',
		)
	),
	2 => new WP_Post(
		array(
			'ID'          => 2,
			'post_name'   => 'sharing',
			'post_title'  => 'Sharing',
			'post_parent' => 1,
		)
	),
	3 => new WP_Post(
		array(
			'ID'          => 3,
			'post_name'   => 'publicize',
			'post_title'  => 'Publicize',
			'post_parent' => 2,
		)
	),
	4 => new WP_Post(
		array(
			'ID'         => 4,
			'post_name'  => 'woocommerce',
			'post_title' => 'WooCommerce',
		)
	),
	5 => new WP_Post(
		array(
			'ID'         => 5,
			'post_name'  => 'observations',
			'post_title' => 'Observations',
		)
	),
	6 => new WP_Post(
		array(
			'ID'          => 6,
			'post_name'   => 'obs-example',
			'post_title'  => 'Observation Example',
			'post_parent' => 5,
		)
	),
);

$intel_post_meta = array(
	5 => array( '_intelligence_observation_calendar_parent' => '1' ),
	6 => array( '_intelligence_observation' => '1' ),
);

$wpdb = new wpdb();

function get_post( $post_id = null ) {
	if ( null === $post_id ) {
		return $GLOBALS['intel_current_post'];
	}

	return $GLOBALS['intel_posts'][ (int) $post_id ] ?? null;
}

function is_singular( $post_types = '' ): bool {
	if ( '' === $post_types || 'wiki' === $post_types || ( is_array( $post_types ) && in_array( 'wiki', $post_types, true ) ) ) {
		return (bool) $GLOBALS['intel_is_singular'];
	}

	return false;
}

function get_posts( array $args = array() ): array {
	++$GLOBALS['intel_get_posts_calls'];

	return array_values( $GLOBALS['intel_posts'] );
}

function get_post_meta( int $post_id, string $key, bool $single = false ) {
	$value = $GLOBALS['intel_post_meta'][ $post_id ][ $key ] ?? ( $single ? '' : array() );
	return $single ? $value : array( $value );
}

function get_post_type_archive_link( string $post_type ): string {
	return 'wiki' === $post_type ? 'https://example.test/wiki/' : '';
}

function get_permalink( $post ): string {
	++$GLOBALS['intel_get_permalink_calls'];

	$post = $post instanceof WP_Post ? $post : get_post( (int) $post );
	return $post instanceof WP_Post ? 'https://example.test/wiki/' . $post->post_name . '/' : '';
}

function wp_count_posts( string $post_type ): object {
	return (object) array( 'publish' => count( $GLOBALS['intel_posts'] ) );
}

function esc_html__( string $text, string $domain = '' ): string {
	return $text;
}

function __( string $text, string $domain = '' ): string {
	return $text;
}

function _n( string $single, string $plural, int $number, string $domain = '' ): string {
	return 1 === $number ? $single : $plural;
}

function esc_html( string $text ): string {
	return htmlspecialchars( $text, ENT_QUOTES, 'UTF-8' );
}

function esc_url( string $url ): string {
	return htmlspecialchars( $url, ENT_QUOTES, 'UTF-8' );
}

function esc_attr__( string $text, string $domain = '' ): string {
	return esc_html( $text );
}

function esc_attr( string $text ): string {
	return esc_html( $text );
}

function intel_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

// Render as an editor: the wiki read policy is exercised in tests/access.
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $capability ): bool {
		return 'edit_pages' === $capability;
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-public-read-policy.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-template.php';

echo "Wiki sidebar root scope smoke\n";

$GLOBALS['intel_current_post'] = $GLOBALS['intel_posts'][2];
$GLOBALS['intel_is_singular']  = true;
$scoped_html                   = Intelligence_Wiki_Template::render_tree();

intel_assert( str_contains( $scoped_html, 'Acme' ), 'single view includes current root' );
intel_assert( str_contains( $scoped_html, 'wiki-tree-home' ), 'single view renders current root as tree home' );
intel_assert( ! str_contains( $scoped_html, '<span class="wiki-tree-title">Acme</span>' ), 'single view does not repeat current root as tree item' );
intel_assert( str_contains( $scoped_html, 'Sharing' ), 'single view includes current subtree article' );
intel_assert( str_contains( $scoped_html, 'Publicize' ), 'single view includes nested subtree article' );
intel_assert( str_contains( $scoped_html, 'https://example.test/wiki/acme/sharing/' ), 'single view uses hierarchy URLs in tree links' );
intel_assert( ! str_contains( $scoped_html, 'WooCommerce' ), 'single view excludes sibling brain root' );
intel_assert( str_contains( $scoped_html, '3 articles' ), 'single view count is scoped to current root subtree' );
intel_assert( str_contains( $scoped_html, '1 child' ), 'current branch count includes descendants' );
intel_assert( 1 === $GLOBALS['intel_get_permalink_calls'], 'tree rendering avoids per-node permalink hydration' );

$children_html = Intelligence_Wiki_Template::render_children();

intel_assert( str_contains( $children_html, 'Publicize' ), 'children list preserves recursive descendant rendering' );
intel_assert( 0 === $GLOBALS['intel_get_posts_calls'], 'tree and children render share the lean hierarchy cache without hydrated post queries' );

$GLOBALS['intel_current_post'] = $GLOBALS['intel_posts'][1];
$GLOBALS['intel_is_singular']  = false;
$archive_html                  = Intelligence_Wiki_Template::render_tree();

intel_assert( str_contains( $archive_html, 'Acme' ), 'archive view includes first root' );
intel_assert( str_contains( $archive_html, 'WooCommerce' ), 'archive view includes sibling root' );
intel_assert( ! str_contains( $archive_html, 'Observations' ), 'archive view excludes observation calendar root' );
intel_assert( ! str_contains( $archive_html, 'Observation Example' ), 'archive view excludes observation leaves' );
intel_assert( str_contains( $archive_html, '6 articles' ), 'archive view count stays global' );

echo "Wiki sidebar root scope smoke passed.\n";
