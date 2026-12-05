<?php
/**
 * Benchmark large wiki root rendering.
 *
 * Runs via:
 *
 *   homeboy bench --path . --extension wordpress --scenario wiki-large-render
 *
 * @package Intelligence\Bench
 */

return static function (): array {
	static $root_id = null;
	error_reporting( E_ERROR | E_PARSE );
	ini_set( 'display_errors', '1' );

	if ( ! class_exists( 'Intelligence_Wiki_Template' ) ) {
		require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-template.php';
	}
	if ( class_exists( 'Intelligence_Wiki_Template' ) ) {
		Intelligence_Wiki_Template::register_blocks();
	}

	if ( null === $root_id ) {
		$root_id = intelligence_bench_seed_large_wiki();
	}

	if ( class_exists( 'Intelligence_Wiki_Template' ) && method_exists( 'Intelligence_Wiki_Template', 'reset_render_cache' ) ) {
		Intelligence_Wiki_Template::reset_render_cache();
	}

	$root = get_post( $root_id );
	if ( ! $root instanceof WP_Post ) {
		throw new RuntimeException( 'Large wiki root was not seeded.' );
	}

	$GLOBALS['post'] = $root;
	setup_postdata( $root );
	intelligence_bench_set_singular_wiki_query( $root );

	global $wpdb;
	if ( property_exists( $wpdb, 'save_queries' ) ) {
		$wpdb->save_queries = true;
	}
	$wpdb->queries = array();
	$query_count_before = isset( $wpdb->num_queries ) ? (int) $wpdb->num_queries : 0;

	$start = microtime( true );
	$tree  = do_blocks( '<!-- wp:intelligence/wiki-tree /-->' );
	$tree_elapsed = microtime( true ) - $start;

	$start    = microtime( true );
	$children = Intelligence_Wiki_Template::render_children();
	$children_elapsed = microtime( true ) - $start;

	$query_time = 0.0;
	foreach ( $wpdb->queries as $query ) {
		$query_time += isset( $query[1] ) ? (float) $query[1] : 0.0;
	}

	return array(
		'metrics'  => array(
			'tree_render_ms'     => $tree_elapsed * 1000,
			'children_render_ms' => $children_elapsed * 1000,
			'query_count'        => count( $wpdb->queries ),
			'query_count_delta'  => isset( $wpdb->num_queries ) ? (int) $wpdb->num_queries - $query_count_before : 0,
			'query_time_ms'      => $query_time * 1000,
			'tree_html_bytes'    => strlen( $tree ),
			'children_html_bytes' => strlen( $children ),
			'total_html_bytes'   => strlen( $tree ) + strlen( $children ),
		),
		'metadata' => array(
			'root_id'           => $root_id,
			'root_children'     => 20,
			'children_per_root' => 50,
			'total_posts'       => 1021,
		),
	);
};

/**
 * Seed a large, deterministic wiki tree.
 */
function intelligence_bench_seed_large_wiki(): int {
	$existing = get_page_by_path( 'bench-large-wiki', OBJECT, 'wiki' );
	if ( $existing instanceof WP_Post ) {
		return (int) $existing->ID;
	}

	$root_id = wp_insert_post(
		array(
			'post_type'   => 'wiki',
			'post_status' => 'publish',
			'post_title'  => 'Bench Large Wiki',
			'post_name'   => 'bench-large-wiki',
		),
		true
	);

	if ( is_wp_error( $root_id ) ) {
		throw new RuntimeException( $root_id->get_error_message() );
	}

	for ( $topic = 1; $topic <= 20; ++$topic ) {
		$topic_id = wp_insert_post(
			array(
				'post_type'   => 'wiki',
				'post_status' => 'publish',
				'post_parent' => (int) $root_id,
				'post_title'  => sprintf( 'Bench Topic %02d', $topic ),
				'post_name'   => sprintf( 'bench-topic-%02d', $topic ),
				'menu_order'  => $topic,
			),
			true
		);

		if ( is_wp_error( $topic_id ) ) {
			throw new RuntimeException( $topic_id->get_error_message() );
		}

		for ( $article = 1; $article <= 50; ++$article ) {
			$article_id = wp_insert_post(
				array(
					'post_type'    => 'wiki',
					'post_status'  => 'publish',
					'post_parent'  => (int) $topic_id,
					'post_title'   => sprintf( 'Bench Topic %02d Article %02d', $topic, $article ),
					'post_name'    => sprintf( 'bench-topic-%02d-article-%02d', $topic, $article ),
					'post_excerpt' => 'Synthetic wiki article for large-tree render benchmarking.',
					'menu_order'   => $article,
				),
				true
			);

			if ( is_wp_error( $article_id ) ) {
				throw new RuntimeException( $article_id->get_error_message() );
			}
		}
	}

	clean_post_cache( (int) $root_id );

	return (int) $root_id;
}

/**
 * Configure the global query as a singular wiki request for dynamic blocks.
 */
function intelligence_bench_set_singular_wiki_query( WP_Post $post ): void {
	global $wp_query;

	if ( ! $wp_query instanceof WP_Query ) {
		return;
	}

	$wp_query->is_single           = true;
	$wp_query->is_singular         = true;
	$wp_query->is_page             = false;
	$wp_query->is_archive          = false;
	$wp_query->queried_object      = $post;
	$wp_query->queried_object_id   = (int) $post->ID;
	$wp_query->post                = $post;
	$wp_query->posts               = array( $post );
	$wp_query->post_count          = 1;
	$wp_query->current_post        = 0;
	$wp_query->in_the_loop         = true;
}
