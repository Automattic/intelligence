<?php
/**
 * Smoke tests for wiki brain list ability.
 *
 * Runs via:
 *
 *   php tests/wiki/brain-list-ability-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

if ( ! defined( 'OBJECT' ) ) {
	define( 'OBJECT', 'OBJECT' );
}

if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public int $ID;
		public string $post_title;
		public string $post_name;
		public string $post_status;
		public int $post_parent;
		public string $post_content;
		public string $post_modified;
		public string $post_type;

		public function __construct( array $data ) {
			$this->ID            = (int) ( $data['ID'] ?? 0 );
			$this->post_title    = (string) ( $data['post_title'] ?? '' );
			$this->post_name     = (string) ( $data['post_name'] ?? '' );
			$this->post_status   = (string) ( $data['post_status'] ?? 'publish' );
			$this->post_parent   = (int) ( $data['post_parent'] ?? 0 );
			$this->post_content  = (string) ( $data['post_content'] ?? '' );
			$this->post_modified = (string) ( $data['post_modified'] ?? '2026-05-14 12:00:00' );
			$this->post_type     = (string) ( $data['post_type'] ?? 'wiki' );
		}
	}
}

if ( ! class_exists( 'wpdb' ) ) {
	class wpdb {
		public string $posts = 'wp_posts';
		private array $last_prepare_args = array();

		public function prepare( string $query, ...$args ): string {
			$this->last_prepare_args = $args;
			return $query;
		}

		public function get_results( string $_query ): array {
			$post_type = (string) ( $this->last_prepare_args[1] ?? 'wiki' );
			$status    = (string) ( $this->last_prepare_args[2] ?? 'publish' );
			$is_any    = 'trash' === $status;
			$rows      = array();

			foreach ( $GLOBALS['intel_posts'] as $post ) {
				if ( $post->post_type !== $post_type ) {
					continue;
				}

				if ( $is_any ? 'trash' === $post->post_status : $post->post_status !== $status ) {
					continue;
				}

				$rows[] = (object) array(
					'ID'          => $post->ID,
					'post_parent' => $post->post_parent,
					'post_name'   => $post->post_name,
				);
			}

			return $rows;
		}
	}
}

function __( $text, $_domain = 'default' ) { return $text; }
function __return_true(): bool { return true; }

function sanitize_title( string $title ): string {
	$title = strtolower( trim( $title ) );
	$title = preg_replace( '/[^a-z0-9]+/', '-', $title );
	return trim( (string) $title, '-' );
}

function get_post_stati(): array { return array( 'publish' => 'publish', 'draft' => 'draft', 'private' => 'private' ); }
function get_post_type_archive_link( string $post_type ): string { return 'https://example.test/' . $post_type . '/'; }
function get_permalink( $post ): string { $post = $post instanceof WP_Post ? $post : $GLOBALS['intel_posts'][ (int) $post ]; return 'https://example.test/wiki/' . $post->post_name . '/'; }
function get_post( int $post_id ) { return $GLOBALS['intel_posts'][ $post_id ] ?? null; }

function get_page_by_path( string $path, $_output = OBJECT, string $post_type = 'page' ) {
	foreach ( $GLOBALS['intel_posts'] as $post ) {
		if ( $post->post_type === $post_type && 0 === $post->post_parent && $post->post_name === $path ) {
			return $post;
		}
	}

	return null;
}

function get_pages( array $args = array() ): array {
	++$GLOBALS['intel_get_pages_calls'];
	$root_id = (int) ( $args['child_of'] ?? 0 );
	$status  = (string) ( $args['post_status'] ?? 'publish' );
	$out     = array();

	$has_ancestor = function ( WP_Post $post ) use ( $root_id ): bool {
		$current = $post;
		while ( $current->post_parent > 0 ) {
			if ( $current->post_parent === $root_id ) {
				return true;
			}
			$current = $GLOBALS['intel_posts'][ $current->post_parent ] ?? null;
			if ( ! $current instanceof WP_Post ) {
				return false;
			}
		}

		return false;
	};

	foreach ( $GLOBALS['intel_posts'] as $post ) {
		if ( 'wiki' !== $post->post_type || $post->ID === $root_id ) {
			continue;
		}
		if ( 'any' !== $status && $post->post_status !== $status ) {
			continue;
		}
		if ( $has_ancestor( $post ) ) {
			$out[] = 'ids' === ( $args['fields'] ?? '' ) ? $post->ID : $post;
		}
	}

	return $out;
}

function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['intel_filters'][ $hook ][ $priority ][] = compact( 'callback', 'accepted_args' );
}

function add_action( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void { add_filter( $hook, $callback, $priority, $accepted_args ); }
function doing_action( string $_hook ): bool { return true; }
function did_action( string $_hook ): int { return 1; }
function wp_register_ability( string $name, array $args ): void { $GLOBALS['intel_registered_abilities'][ $name ] = $args; }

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

function intel_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

$GLOBALS['wpdb']                 = new wpdb();
$GLOBALS['intel_filters']        = array();
$GLOBALS['intel_get_pages_calls'] = 0;
$GLOBALS['intel_posts']          = array(
	10 => new WP_Post( array( 'ID' => 10, 'post_title' => 'Acme', 'post_name' => 'acme', 'post_parent' => 0 ) ),
	11 => new WP_Post( array( 'ID' => 11, 'post_title' => 'Reader', 'post_name' => 'reader', 'post_parent' => 10 ) ),
	12 => new WP_Post( array( 'ID' => 12, 'post_title' => 'Subscriptions', 'post_name' => 'subscriptions', 'post_parent' => 11 ) ),
);

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-roots.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-brains.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-ability-base.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-helpers.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-brain-list-ability.php';

echo "Wiki brain list ability smoke\n";

add_filter(
	'intelligence_wiki_roots',
	static function ( array $roots ): array {
		$roots['acme'] = array(
			'slug'          => 'acme',
			'display_title' => 'Acme',
			'type'          => 'domain',
			'description'   => 'Acme historical wiki.',
		);
		$roots['woocommerce'] = array(
			'slug'          => 'woocommerce',
			'display_title' => 'WooCommerce',
			'type'          => 'domain',
			'description'   => 'WooCommerce historical wiki.',
		);

		return $roots;
	}
);

add_filter(
	'intelligence_wiki_brains',
	static function ( array $brains ): array {
		$brains['acme'] = array(
			'root'          => 'acme',
			'agent'         => 'acme-wiki',
			'display_title' => 'Acme Wiki Brain',
			'description'   => 'Generated Acme domain wiki.',
			'workflows'     => array(
				'graph' => array(
					'mode'          => 'graph',
					'task'          => 'wiki_graph_extract',
					'runner'        => 'pipeline',
					'flow_slug'     => 'acme-graph-queue',
					'pipeline_slug' => 'acme-graph',
					'params'        => array(
						'root'             => 'acme',
						'dry_run'          => true,
						'auto_write'       => false,
						'stage_exceptions' => true,
					),
					'safety'        => array(
						'wiki_structure' => 'not_allowed',
					),
				),
			),
			'graph_config'  => array(
				'enabled' => true,
			),
		);
		$brains['woocommerce'] = array(
			'root'          => 'woocommerce',
			'agent'         => 'woocommerce-wiki',
			'display_title' => 'WooCommerce Wiki Brain',
		);

		return $brains;
	}
);

$result = Intelligence_Wiki_Brain_List_Ability::execute( array() );

intel_assert( true === $result['success'], 'ability succeeds' );
intel_assert( 'https://example.test/wiki/' === $result['archive_url'], 'archive URL is included' );
intel_assert( 2 === $result['count'], 'configured brains are listed by default' );
intel_assert( true === $result['brains'][0]['root_exists'], 'existing root is marked available' );
intel_assert( 3 === $result['brains'][0]['article_count'], 'root count includes descendants' );
intel_assert( 0 === $GLOBALS['intel_get_pages_calls'], 'root counts use the indexed query path' );
intel_assert( 'coming_online' === $result['brains'][1]['status'], 'missing root is marked coming online' );
intel_assert( 'WooCommerce historical wiki.' === $result['brains'][1]['description'], 'root metadata description falls back when brain description is empty' );

$available = Intelligence_Wiki_Brain_List_Ability::execute( array( 'include_empty' => false ) );
intel_assert( 1 === $available['count'], 'include_empty=false hides missing roots' );

Intelligence_Wiki_Brain_List_Ability::register();
$registered = $GLOBALS['intel_registered_abilities'][ Intelligence_Wiki_Brain_List_Ability::NAME ] ?? array();
intel_assert( is_callable( $registered['permission_callback'] ?? null ), 'ability registers a permission callback' );
intel_assert( false === call_user_func( $registered['permission_callback'] ), 'brain list permission blocks anonymous reads of a default (private) wiki' );
add_filter( 'intelligence_wiki_visibility', static fn() => 'public' );
intel_assert( true === call_user_func( $registered['permission_callback'] ), 'brain list permission allows public read of a public wiki' );

$contracts = Intelligence_Wiki_Brains::workflow_contracts( 'acme' );
$graph_contract = $contracts['workflows']['graph'] ?? array();
$status = Intelligence_Wiki_Brains::status( 'acme' );
intel_assert( true === ( $graph_contract['success'] ?? false ), 'pipeline-backed graph workflow contract succeeds' );
intel_assert( 'datamachine_flow' === ( $graph_contract['primitive'] ?? '' ), 'pipeline-backed graph workflow uses Data Machine flow primitive' );
intel_assert( 'acme-graph-queue' === ( $graph_contract['flow_slug'] ?? '' ), 'graph workflow keeps flow slug' );
intel_assert( 'pipeline' === ( $status['workflows']['graph']['background']['runner'] ?? '' ), 'pipeline-backed graph workflow background keeps runner' );

echo "\nAll wiki brain list ability assertions passed.\n";
