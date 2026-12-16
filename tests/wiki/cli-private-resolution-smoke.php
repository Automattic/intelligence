<?php
/**
 * Smoke test for CLI private wiki read/list after upsert.
 *
 *   php tests/wiki/cli-private-resolution-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Core\WordPress {
	class ResolvePostByPath {
		public static function resolve( string $identifier, string $post_type = 'page', int $parent_id = 0 ) {
			$identifier = trim( $identifier );
			if ( is_numeric( $identifier ) ) {
				$post = \get_post( (int) $identifier );
				return $post && $post->post_type === $post_type ? (int) $post->ID : new \WP_Error( 'not_found', 'Wiki article not found.' );
			}

			$parts = str_contains( $identifier, '/' )
				? array_values( array_filter( array_map( 'trim', explode( '/', $identifier ) ) ) )
				: array( $identifier );

			$current_parent = $parent_id;
			foreach ( $parts as $part ) {
				$found = \get_posts( array(
					'post_type'      => $post_type,
					'post_status'    => 'any',
					'name'           => $part,
					'post_parent'    => $current_parent,
					'posts_per_page' => 1,
					'fields'         => 'ids',
				) );
				if ( empty( $found ) ) {
					return new \WP_Error( 'not_found', 'Wiki article not found.' );
				}
				$current_parent = (int) $found[0];
			}

			return $current_parent;
		}

		public static function resolve_or_create_stub( string $slug, string $post_type, int $parent_id, string $_stub_meta_key, array $stub_defaults = array() ) {
			$resolved = self::resolve( $slug, $post_type, $parent_id );
			if ( ! \is_wp_error( $resolved ) ) {
				return $resolved;
			}

			$id                         = $GLOBALS['__next_id']++;
			$post                       = new \WP_Post();
			$post->ID                   = $id;
			$post->post_type            = $post_type;
			$post->post_title           = (string) ( $stub_defaults['post_title'] ?? ucwords( str_replace( '-', ' ', $slug ) ) );
			$post->post_name            = $slug;
			$post->post_parent          = $parent_id;
			$post->post_status          = (string) ( $stub_defaults['post_status'] ?? 'publish' );
			$post->post_content         = '';
			$post->post_modified        = '2026-06-04 00:00:00';
			$GLOBALS['__posts'][ $id ]  = $post;
			return $id;
		}
	}
}

namespace DataMachine\Core\Database\Agents {
	class Agents {}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}
	if ( ! defined( 'WP_CLI' ) ) {
		define( 'WP_CLI', true );
	}

	class WP_Error {
		private string $message;
		public function __construct( string $_code = '', string $message = '' ) { $this->message = $message; }
		public function get_error_message(): string { return $this->message; }
	}

	class WP_Post {
		public int $ID = 0;
		public string $post_type = 'wiki';
		public string $post_title = '';
		public string $post_name = '';
		public int $post_parent = 0;
		public string $post_status = 'publish';
		public string $post_content = '';
		public string $post_modified = '2026-06-04 00:00:00';
	}

	$GLOBALS['__posts']   = array();
	$GLOBALS['__next_id'] = 100;
	$GLOBALS['__options'] = array();

	function __( $text, $_domain = 'default' ) { return $text; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
	function current_user_can( string $_capability ): bool { return false; }
	function apply_filters( string $_hook, $value ) { return $value; }
	function get_option( string $key, $default = false ) { return $GLOBALS['__options'][ $key ] ?? $default; }
	function add_option( string $key, $value = '', string $_deprecated = '', bool $_autoload = false ): bool {
		if ( isset( $GLOBALS['__options'][ $key ] ) ) { return false; }
		$GLOBALS['__options'][ $key ] = $value;
		return true;
	}
	function delete_option( string $key ): bool { unset( $GLOBALS['__options'][ $key ] ); return true; }
	function get_post_stati(): array { return array( 'publish' => true, 'private' => true, 'draft' => true, 'pending' => true ); }
	function sanitize_title( $title ): string { return strtolower( trim( preg_replace( '/[^a-z0-9]+/i', '-', (string) $title ), '-' ) ); }
	function esc_url_raw( string $url ): string { return $url; }
	function wp_strip_all_tags( string $text ): string { return strip_tags( $text ); }
	function get_post_meta( int $_post_id, string $_key, bool $single = false ) { return $single ? '' : array(); }
	function get_post( int $post_id ) { return $GLOBALS['__posts'][ $post_id ] ?? null; }

	function get_posts( array $args ): array {
		$posts = array_values( $GLOBALS['__posts'] );
		$posts = array_values( array_filter( $posts, static function ( WP_Post $post ) use ( $args ): bool {
			if ( isset( $args['post_type'] ) && $post->post_type !== $args['post_type'] ) {
				return false;
			}

			$status = $args['post_status'] ?? 'publish';
			if ( 'any' !== $status ) {
				$allowed = is_array( $status ) ? $status : array( $status );
				if ( ! in_array( $post->post_status, $allowed, true ) ) {
					return false;
				}
			}

			if ( isset( $args['name'] ) && $post->post_name !== $args['name'] ) {
				return false;
			}
			if ( isset( $args['post_parent'] ) && $post->post_parent !== (int) $args['post_parent'] ) {
				return false;
			}

			return true;
		} ) );

		$limit = (int) ( $args['posts_per_page'] ?? -1 );
		if ( -1 !== $limit ) {
			$posts = array_slice( $posts, 0, $limit );
		}

		if ( ( $args['fields'] ?? '' ) === 'ids' ) {
			return array_map( static fn( WP_Post $post ): int => $post->ID, $posts );
		}

		return $posts;
	}

	function wp_insert_post( array $input, bool $_wp_error = false ) {
		$id                         = $GLOBALS['__next_id']++;
		$post                       = new WP_Post();
		$post->ID                   = $id;
		$post->post_type            = (string) $input['post_type'];
		$post->post_title           = (string) $input['post_title'];
		$post->post_name            = (string) $input['post_name'];
		$post->post_parent          = (int) $input['post_parent'];
		$post->post_status          = (string) $input['post_status'];
		$post->post_content         = (string) $input['post_content'];
		$GLOBALS['__posts'][ $id ]  = $post;
		return $id;
	}
	function update_post_meta( int $_post_id, string $_key, string $_value ): void {}

	function wp_get_ability( string $name ) {
		if ( 'datamachine/upsert-post' !== $name ) {
			return null;
		}

		return new class() {
			public function execute( array $input ): array {
				$id                         = $GLOBALS['__next_id']++;
				$post                       = new WP_Post();
				$post->ID                   = $id;
				$post->post_type            = (string) $input['post_type'];
				$post->post_title           = (string) $input['title'];
				$post->post_name            = (string) $input['slug'];
				$post->post_parent          = (int) ( $input['parent_id'] ?? 0 );
				$post->post_status          = (string) $input['post_status'];
				$post->post_content         = (string) $input['content'];
				$GLOBALS['__posts'][ $id ]  = $post;

				return array(
					'success' => true,
					'action'  => 'created',
					'post_id' => $id,
				);
			}
		};
	}

	function intel_assert( bool $condition, string $message ): void {
		if ( $condition ) {
			echo "  [PASS] {$message}\n";
			return;
		}
		echo "  [FAIL] {$message}\n";
		exit( 1 );
	}

	// Full Data Machine profile: these paths exercise Data Machine delegation.
	if ( ! defined( 'DATAMACHINE_VERSION' ) ) {
		define( 'DATAMACHINE_VERSION', 'test' );
	}
	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-runtime-capabilities.php';
	require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-ability-base.php';
	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
	require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-helpers.php';
	require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-upsert-ability.php';
	require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-read-ability.php';
	require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-list-ability.php';

	echo "=== CLI private wiki resolution smoke ===\n";

	$upsert = Intelligence_Wiki_Upsert_Ability::execute( array(
		'title'   => 'Private Leaf',
		'content' => '# Private Leaf\n\nPrivate body.',
		'parent'  => 'private-root/subsection',
		'slug'    => 'private-leaf',
		'status'  => 'private',
	) );

	intel_assert( true === $upsert['success'], 'private upsert succeeds' );
	intel_assert( 'private-root/subsection/private-leaf' === $upsert['article']['path'], 'upsert reports full private path' );

	$top_level = Intelligence_Wiki_Upsert_Ability::execute( array(
		'title'   => 'Private Top Level',
		'content' => '# Private Top Level\n\nPrivate body.',
		'slug'    => 'private-top-level',
		'status'  => 'private',
	) );

	intel_assert( true === $top_level['success'], 'top-level private upsert succeeds' );

	$id        = (string) $upsert['article']['id'];
	$read_id   = Intelligence_Wiki_Read_Ability::execute( array( 'slug' => $id, 'status' => 'private' ) );
	$read_slug = Intelligence_Wiki_Read_Ability::execute( array( 'slug' => 'private-top-level', 'status' => 'private' ) );
	$read_path = Intelligence_Wiki_Read_Ability::execute( array( 'slug' => 'private-root/subsection/private-leaf', 'status' => 'private' ) );
	$list      = Intelligence_Wiki_List_Ability::execute( array( 'status' => 'private', 'limit' => 10 ) );

	intel_assert( true === $read_id['success'], 'private article resolves by ID in CLI' );
	intel_assert( true === $read_slug['success'], 'private article resolves by slug in CLI' );
	intel_assert( true === $read_path['success'], 'private article resolves by path in CLI' );
	intel_assert( true === $list['success'], 'private list succeeds in CLI' );
	$private_slugs = array_map(
		static fn( array $article ): string => (string) ( $article['slug'] ?? '' ),
		array_filter( $list['results'], static fn( array $article ): bool => 'private' === $article['status'] )
	);
	intel_assert( in_array( 'private-leaf', $private_slugs, true ) && in_array( 'private-top-level', $private_slugs, true ), 'private list includes upserted private articles' );
	intel_assert( in_array( 'private-root', $private_slugs, true ) && in_array( 'subsection', $private_slugs, true ), 'auto-created parents of a private article are private' );

	echo "\nAll CLI private wiki resolution smoke tests passed.\n";
}
