<?php
/**
 * Smoke test for root-scoped wiki-list pagination.
 *
 *   php tests/wiki/list-root-scope-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace {
	function get_object_taxonomies( $type ) { return array(); }
	function wp_get_object_terms( $id, $taxonomies ) { return array(); }
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	class WP_Error {
		private string $message;

		public function __construct( string $_code = '', string $message = '' ) {
			$this->message = $message;
		}

		public function get_error_message(): string {
			return $this->message;
		}
	}

	class WP_Post {
		public int $ID;
		public string $post_type = 'wiki';
		public string $post_status = 'publish';
		public string $post_title;
		public string $post_name;
		public int $post_parent;
		public string $post_modified;
		public string $post_date_gmt;
		public string $post_modified_gmt;
	}

	function __( $text, $_domain = 'default' ) { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function current_user_can( string $_capability ): bool { return false; }
	function sanitize_title( $title ): string { return strtolower( trim( preg_replace( '/[^a-z0-9]+/i', '-', (string) $title ), '-' ) ); }
	function add_filter( string $hook, callable $callback, int $_priority = 10, int $_accepted_args = 1 ): bool {
		$GLOBALS['__filters'][ $hook ][] = $callback;
		return true;
	}
	function apply_filters( string $hook, $value, ...$args ) {
		foreach ( $GLOBALS['__filters'][ $hook ] ?? array() as $callback ) {
			$ref   = new ReflectionFunction( Closure::fromCallable( $callback ) );
			$count = max( 1, $ref->getNumberOfParameters() );
			$value = $callback( ...array_slice( array_merge( array( $value ), $args ), 0, $count ) );
		}
		return $value;
	}
	function get_post_stati(): array { return array( 'publish' => true, 'draft' => true, 'private' => true ); }
	function get_post_meta( int $post_id, string $key, bool $_single = false ) { return $GLOBALS['__post_meta'][ $post_id ][ $key ] ?? ''; }
	function get_post( int $post_id ) { return $GLOBALS['__posts'][ $post_id ] ?? null; }

	function get_posts( array $args ): array {
		$GLOBALS['__queries'][] = $args;
		$posts                 = array_values( $GLOBALS['__posts'] );

		$posts = array_values( array_filter( $posts, static function ( WP_Post $post ) use ( $args ): bool {
			if ( isset( $args['post_type'] ) && $post->post_type !== $args['post_type'] ) {
				return false;
			}

			if ( isset( $args['name'] ) && $post->post_name !== $args['name'] ) {
				return false;
			}

			if ( isset( $args['post_parent'] ) && $post->post_parent !== (int) $args['post_parent'] ) {
				return false;
			}

			$status = $args['post_status'] ?? 'publish';
			if ( 'any' !== $status && $post->post_status !== $status ) {
				return false;
			}

			if ( isset( $args['post_parent__in'] ) && ! in_array( $post->post_parent, $args['post_parent__in'], true ) ) {
				return false;
			}

			if ( isset( $args['post__in'] ) && ! in_array( $post->ID, $args['post__in'], true ) ) {
				return false;
			}

			if ( isset( $args['meta_query'][0]['key'], $args['meta_query'][0]['value'] ) ) {
				$key    = $args['meta_query'][0]['key'];
				$values = array_map( 'intval', (array) $args['meta_query'][0]['value'] );
				if ( ! in_array( (int) get_post_meta( $post->ID, $key, true ), $values, true ) ) {
					return false;
				}
			}

			return true;
		} ) );

		$orderby = $args['orderby'] ?? 'modified';
		$order   = strtoupper( (string) ( $args['order'] ?? 'DESC' ) );
		usort( $posts, static function ( WP_Post $a, WP_Post $b ) use ( $orderby, $order ): int {
			$field = match ( $orderby ) {
				'title' => 'post_title',
				'date'  => 'post_date_gmt',
				default => 'post_modified',
			};
			$cmp = strcmp( (string) $a->{$field}, (string) $b->{$field} );
			return 'ASC' === $order ? $cmp : -$cmp;
		} );

		$offset = max( 0, (int) ( $args['offset'] ?? 0 ) );
		$limit  = (int) ( $args['posts_per_page'] ?? -1 );
		if ( -1 !== $limit ) {
			$posts = array_slice( $posts, $offset, $limit );
		} elseif ( $offset > 0 ) {
			$posts = array_slice( $posts, $offset );
		}

		if ( ( $args['fields'] ?? '' ) === 'ids' ) {
			return array_map( static fn( WP_Post $post ): int => $post->ID, $posts );
		}

		return $posts;
	}

	function intel_make_post( int $id, string $slug, int $parent, string $modified ): WP_Post {
		$post                    = new WP_Post();
		$post->ID                = $id;
		$post->post_title        = ucwords( str_replace( '-', ' ', $slug ) );
		$post->post_name         = $slug;
		$post->post_parent       = $parent;
		$post->post_modified     = $modified;
		$post->post_date_gmt     = $modified;
		$post->post_modified_gmt = $modified;
		return $post;
	}

	function intel_assert( bool $condition, string $message ): void {
		if ( $condition ) {
			echo "  [PASS] {$message}\n";
			return;
		}
		echo "  [FAIL] {$message}\n";
		exit( 1 );
	}

	require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-ability-base.php';
	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
	require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-helpers.php';
	require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-list-ability.php';

	echo "=== wiki-list root scope smoke ===\n";

	$GLOBALS['__posts']     = array();
	$GLOBALS['__post_meta'] = array();
	$GLOBALS['__queries']   = array();

	$GLOBALS['__posts'][100] = intel_make_post( 100, 'acme', 0, '2026-01-01 00:00:00' );
	$GLOBALS['__posts'][200] = intel_make_post( 200, 'woocommerce', 0, '2026-01-01 00:00:00' );

	for ( $i = 1; $i <= 25; $i++ ) {
		$id                         = 100 + $i;
		$GLOBALS['__posts'][ $id ]   = intel_make_post( $id, "wp-{$i}", 100, sprintf( '2026-01-%02d 00:00:00', $i + 1 ) );
	}

	for ( $i = 1; $i <= 40; $i++ ) {
		$id                         = 200 + $i;
		$GLOBALS['__posts'][ $id ]   = intel_make_post( $id, "woo-{$i}", 200, sprintf( '2026-02-%02d 00:00:00', $i ) );
	}

	add_filter( 'intelligence_wiki_ability_scoped_root', static fn() => 'acme' );

	$result = Intelligence_Wiki_List_Ability::execute( array( 'limit' => 20 ) );

	intel_assert( true === $result['success'], 'scoped list succeeds' );
	intel_assert( 20 === $result['count'], 'scoped list fills requested limit from root subtree' );
	intel_assert( 'acme' === ( $result['filters']['root'] ?? '' ), 'filter summary includes scoped root' );
	intel_assert( count( array_filter( $result['results'], static fn( array $article ): bool => str_starts_with( $article['path'], 'acme/' ) ) ) === 20, 'all returned articles belong to scoped root' );

	$list_query = $GLOBALS['__queries'][ count( $GLOBALS['__queries'] ) - 1 ];
	intel_assert( 20 === $list_query['posts_per_page'], 'scoped query preserves limit before fetching' );
	intel_assert( 0 === $list_query['offset'], 'scoped query preserves default offset' );
	intel_assert( true === $list_query['no_found_rows'], 'scoped query disables found rows' );
	intel_assert( in_array( 100, $list_query['post__in'], true ), 'scoped query includes root ID' );
	intel_assert( in_array( 125, $list_query['post__in'], true ), 'scoped query includes descendants' );
	intel_assert( ! in_array( 200, $list_query['post__in'], true ), 'scoped query excludes other roots' );

	$GLOBALS['__queries'] = array();
	$offset_result        = Intelligence_Wiki_List_Ability::execute( array( 'limit' => 5, 'offset' => 10 ) );
	$offset_query         = $GLOBALS['__queries'][ count( $GLOBALS['__queries'] ) - 1 ];
	intel_assert( 5 === $offset_result['count'], 'scoped list fills offset page' );
	intel_assert( 5 === $offset_query['posts_per_page'], 'offset page preserves limit' );
	intel_assert( 10 === $offset_query['offset'], 'offset page preserves offset' );

	echo "\nAll wiki-list root scope smoke tests passed.\n";
}
