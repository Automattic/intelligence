<?php
/**
 * Smoke tests for generic corpus retrieval.
 *
 * Runs via:
 *
 *   php tests/abilities/corpus-retrieve-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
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
			$this->post_modified = (string) ( $data['post_modified'] ?? '2026-06-03 12:00:00' );
			$this->post_type     = (string) ( $data['post_type'] ?? 'wiki' );
		}
	}
}

if ( ! function_exists( '__' ) ) {
	function __( $text, $_domain = 'default' ) { return $text; }
}
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( string $key ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', $key ) ?? '' ); }
}
if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( string $title ): string { return trim( (string) preg_replace( '/[^a-z0-9]+/', '-', strtolower( trim( $title ) ) ), '-' ); }
}
if ( ! function_exists( 'get_post_stati' ) ) {
	function get_post_stati(): array { return array( 'publish' => 'publish', 'draft' => 'draft', 'private' => 'private' ); }
}
if ( ! function_exists( 'has_blocks' ) ) {
	function has_blocks( string $_content ): bool { return false; }
}
if ( ! function_exists( 'do_blocks' ) ) {
	function do_blocks( string $content ): string { return $content; }
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( string $text ): string { return strip_tags( $text ); }
}
if ( ! function_exists( 'esc_url_raw' ) ) {
	function esc_url_raw( string $url ): string { return filter_var( $url, FILTER_SANITIZE_URL ) ? filter_var( $url, FILTER_SANITIZE_URL ) : ''; }
}
if ( ! function_exists( 'get_option' ) ) {
	function get_option( string $key, $default_value = false ) { return $GLOBALS['intel_options'][ $key ] ?? $default_value; }
}
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( string $capability ): bool { return ! empty( $GLOBALS['intel_caps'][ $capability ] ); }
}
if ( ! function_exists( 'get_permalink' ) ) {
	function get_permalink( int $post_id ): string { return 'https://example.test/wiki/' . $post_id; }
}
if ( ! function_exists( 'get_post' ) ) {
	function get_post( $post_id ) { return $GLOBALS['intel_posts'][ (int) $post_id ] ?? null; }
}

if ( ! function_exists( 'get_posts' ) ) {
	function get_posts( array $args = array() ): array {
		$query  = strtolower( (string) ( $args['s'] ?? '' ) );
		$status = $args['post_status'] ?? 'publish';
		$limit  = (int) ( $args['posts_per_page'] ?? 20 );
		$out    = array();

		foreach ( $GLOBALS['intel_posts'] as $post ) {
			if ( 'wiki' !== $post->post_type ) {
				continue;
			}
			if ( 'any' !== $status && $post->post_status !== $status ) {
				continue;
			}
			$haystack = strtolower( $post->post_title . ' ' . $post->post_content );
			if ( '' !== $query && false === strpos( $haystack, $query ) ) {
				continue;
			}
			$out[] = $post;
			if ( count( $out ) >= $limit ) {
				break;
			}
		}

		return $out;
	}
}

if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( int $post_id, string $key, bool $_single = false ) { return $GLOBALS['intel_meta'][ $post_id ][ $key ] ?? ''; }
}
if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( int $post_id, string $key, $value ): bool { $GLOBALS['intel_meta'][ $post_id ][ $key ] = $value; return true; }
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

function intel_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

$GLOBALS['intel_options'] = array();
$GLOBALS['intel_caps']    = array( 'read' => true );
$GLOBALS['intel_filters'] = array();
$GLOBALS['intel_meta']    = array();
$GLOBALS['intel_posts']   = array();

function intel_seed_wiki_post( array $data ): WP_Post {
	if ( function_exists( 'wp_insert_post' ) ) {
		$post_id = wp_insert_post(
			array(
				'post_title'   => (string) ( $data['post_title'] ?? '' ),
				'post_name'    => (string) ( $data['post_name'] ?? '' ),
				'post_status'  => (string) ( $data['post_status'] ?? 'publish' ),
				'post_parent'  => (int) ( $data['post_parent'] ?? 0 ),
				'post_content' => (string) ( $data['post_content'] ?? '' ),
				'post_type'    => (string) ( $data['post_type'] ?? 'wiki' ),
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			throw new RuntimeException( $post_id->get_error_message() );
		}

		$post = get_post( (int) $post_id );
		if ( ! $post instanceof WP_Post ) {
			throw new RuntimeException( 'Failed to load seeded wiki post.' );
		}

		return $post;
	}

	$post                                      = new WP_Post( $data );
	$GLOBALS['intel_posts'][ (int) $post->ID ] = $post;
	return $post;
}

$woocommerce_root      = intel_seed_wiki_post( array( 'ID' => 10, 'post_title' => 'WooCommerce', 'post_name' => 'woocommerce', 'post_content' => 'Root', 'post_parent' => 0 ) );
$woocommerce_store_api = intel_seed_wiki_post( array( 'ID' => 11, 'post_title' => 'Store API', 'post_name' => 'store-api', 'post_content' => 'The Store API powers cart and checkout retrieval.', 'post_parent' => (int) $woocommerce_root->ID ) );
$acme_root             = intel_seed_wiki_post( array( 'ID' => 20, 'post_title' => 'Acme', 'post_name' => 'acme', 'post_content' => 'Root', 'post_parent' => 0 ) );
intel_seed_wiki_post( array( 'ID' => 21, 'post_title' => 'Store API', 'post_name' => 'store-api', 'post_content' => 'Different Store API note in another corpus.', 'post_parent' => (int) $acme_root->ID ) );
$woocommerce_store_api_id = (int) $woocommerce_store_api->ID;

require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-roots.php';
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-public-read-policy.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-provenance.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-ability-base.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-helpers.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/class-corpus-retrieve-ability.php';

echo "Corpus retrieval smoke\n";

add_filter(
	'intelligence_wiki_roots',
	static function ( array $roots ): array {
		$roots['woocommerce'] = array( 'slug' => 'woocommerce', 'display_title' => 'WooCommerce', 'type' => 'domain', 'description' => '' );
		$roots['acme']        = array( 'slug' => 'acme', 'display_title' => 'Acme', 'type' => 'domain', 'description' => '' );
		return $roots;
	}
);

Intelligence_Wiki_Provenance::upsert_source( $woocommerce_store_api_id, array( 'provider' => 'fixture', 'source_id' => 'src-11', 'url' => 'https://example.test/source/11', 'title' => 'Store API source' ) );
Intelligence_Wiki_Provenance::mark_freshness( $woocommerce_store_api_id, array( 'last_checked_at' => '2026-06-03 12:00:00', 'refresh_priority' => 10, 'stale_reason' => 'fresh' ) );

echo "\n[1] Lexical fallback returns citation-ready scoped corpus results\n";
add_filter( 'intelligence_wiki_ability_scoped_root', static fn() => 'woocommerce', 10, 0 );
$result = Intelligence_Corpus_Retrieve_Ability::execute( array( 'query' => 'Store API', 'corpus' => 'wiki', 'limit' => 5 ) );
intel_assert( true === $result['success'], 'retrieval succeeds' );
intel_assert( 1 === $result['count'], 'wiki root scope returns one result' );
intel_assert( 'lexical_wiki' === ( $result['diagnostics']['retrieval_strategy'] ?? '' ), 'diagnostics report lexical fallback strategy' );
intel_assert( true === ( $result['diagnostics']['fallback_used'] ?? false ), 'diagnostics report fallback usage' );
intel_assert( 1 === ( $result['results'][0]['rank'] ?? 0 ), 'rank metadata is returned' );
intel_assert( is_float( $result['results'][0]['score'] ?? null ), 'score metadata is returned' );
intel_assert( 'wiki' === ( $result['results'][0]['corpus'] ?? '' ), 'result identifies the wiki corpus' );
intel_assert( 'woocommerce' === ( $result['results'][0]['metadata']['wiki_root'] ?? '' ), 'result metadata identifies the scoped wiki root' );
intel_assert( 'https://example.test/source/11' === ( $result['results'][0]['citations'][0]['source']['url'] ?? '' ), 'citation source URL is preserved' );
intel_assert( 'fresh' === ( $result['results'][0]['metadata']['freshness']['stale_reason'] ?? '' ), 'freshness metadata is preserved' );
intel_assert( 'public' === ( $result['results'][0]['metadata']['permission']['visibility'] ?? '' ), 'permission metadata is returned' );
intel_assert( 1 === ( $result['diagnostics']['exclusions']['excluded_by_scope'] ?? -1 ), 'diagnostics report wiki scope exclusions' );

echo "\n[2] Empty retrieval exposes no-answer diagnostics\n";
$empty = Intelligence_Corpus_Retrieve_Ability::execute( array( 'query' => 'missing topic', 'corpus' => 'wiki' ) );
intel_assert( true === $empty['success'], 'empty retrieval still returns a successful envelope' );
intel_assert( 0 === $empty['count'], 'empty retrieval returns no results' );
intel_assert( true === ( $empty['diagnostics']['no_answer'] ?? false ), 'no-answer diagnostic is set' );
intel_assert( true === ( $empty['diagnostics']['low_confidence'] ?? false ), 'low-confidence diagnostic is set' );

echo "\n[3] Non-wiki corpora wait for extension retrieval\n";
$unsupported = Intelligence_Corpus_Retrieve_Ability::execute( array( 'query' => 'Store API', 'corpus' => 'woocommerce' ) );
intel_assert( true === $unsupported['success'], 'unsupported local corpus still returns a successful envelope' );
intel_assert( 0 === $unsupported['count'], 'local wiki fallback does not reinterpret corpus slug as wiki root' );
intel_assert( 1 === ( $unsupported['diagnostics']['exclusions']['unsupported_local_corpora'] ?? -1 ), 'diagnostics report unsupported local corpus' );

echo "\n[4] Extension hook can satisfy generic corpus primitives\n";
add_filter(
	'intelligence_corpus_retrieve_results',
	static function ( $retrieval, array $_input, string $query, int $_limit, array $corpora, array $_diagnostics ) {
		return array(
			'success'     => true,
			'query'       => $query,
			'corpus'      => implode( ',', $corpora ),
			'results'     => array(
				array(
					'id'        => 'chunk:1',
					'rank'      => 1,
					'score'     => 0.91,
					'document'  => array( 'id' => 'doc-1', 'title' => 'Fixture Doc', 'url' => 'https://example.test/doc-1' ),
					'snippet'   => 'Fixture chunk.',
					'citations' => array( array( 'document' => array( 'id' => 'doc-1', 'url' => 'https://example.test/doc-1' ) ) ),
				),
			),
			'diagnostics' => array( 'retrieval_strategy' => 'fixture_chunks' ),
		);
	},
	10,
	6
);
$hooked = Intelligence_Corpus_Retrieve_Ability::execute( array( 'query' => 'anything', 'corpus' => 'woocommerce' ) );
intel_assert( 'fixture_chunks' === ( $hooked['diagnostics']['retrieval_strategy'] ?? '' ), 'extension retrieval diagnostics are preserved' );
intel_assert( 'chunk:1' === ( $hooked['results'][0]['id'] ?? '' ), 'extension retrieval result is returned' );

echo "Corpus retrieval smoke passed.\n";
