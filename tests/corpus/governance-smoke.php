<?php
/**
 * Smoke test for generic corpus governance primitives.
 *
 *   php tests/corpus/governance-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

class WP_Post {
	public int $ID;
	public string $post_type = 'wiki';
	public string $post_status = 'publish';
	public string $post_title = '';
	public string $post_name = '';
	public int $post_parent = 0;
	public string $post_modified_gmt = '2026-01-01 00:00:00';
}

function __( $text, $_domain = 'default' ) { return $text; }
function post_type_exists( string $post_type ): bool { return 'wiki' === $post_type; }
function current_user_can( string $capability ): bool { return in_array( $capability, array( 'read', 'manage_options' ), true ); }
function get_current_user_id(): int { return 7; }
function wp_generate_uuid4(): string { return '00000000-0000-4000-8000-000000000001'; }
function sanitize_key( $key ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $key ) ); }
function sanitize_title( $title ): string { return strtolower( trim( preg_replace( '/[^a-z0-9]+/i', '-', (string) $title ), '-' ) ); }
function sanitize_text_field( $value ): string { return trim( wp_strip_all_tags( (string) $value ) ); }
function wp_strip_all_tags( $value ): string { return strip_tags( (string) $value ); }
function get_the_title( WP_Post $post ): string { return $post->post_title; }
function get_option( string $key, $default = false ) { return $GLOBALS['__options'][ $key ] ?? $default; }
function update_option( string $key, $value, bool $_autoload = true ): bool { $GLOBALS['__options'][ $key ] = $value; return true; }
function get_post_meta( int $post_id, string $key, bool $_single = false ) { return $GLOBALS['__post_meta'][ $post_id ][ $key ] ?? ''; }
function get_posts( array $_args ): array { return array_values( $GLOBALS['__posts'] ); }
function add_filter( string $hook, callable $callback, int $_priority = 10, int $_accepted_args = 1 ): bool { $GLOBALS['__filters'][ $hook ][] = $callback; return true; }
function apply_filters( string $hook, $value, ...$args ) {
	foreach ( $GLOBALS['__filters'][ $hook ] ?? array() as $callback ) {
		$ref   = new ReflectionFunction( Closure::fromCallable( $callback ) );
		$count = max( 1, $ref->getNumberOfParameters() );
		$value = $callback( ...array_slice( array_merge( array( $value ), $args ), 0, $count ) );
	}
	return $value;
}

function corpus_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-public-read-policy.php';
require_once dirname( __DIR__, 2 ) . '/inc/corpus/class-intelligence-corpus-governance.php';

$GLOBALS['__filters']   = array();
$GLOBALS['__options']   = array( 'intelligence_wiki_visibility' => 'public' );
$GLOBALS['__post_meta'] = array(
	2 => array( '_intelligence_corpus_index_state' => 'failed', '_intelligence_corpus_index_error' => 'timeout' ),
);

$one             = new WP_Post();
$one->ID         = 1;
$one->post_title = 'Indexed Page';
$one->post_name  = 'indexed-page';

$two              = new WP_Post();
$two->ID          = 2;
$two->post_title  = 'Failed Page';
$two->post_name   = 'failed-page';
$two->post_status = 'draft';

$GLOBALS['__posts'] = array( 1 => $one, 2 => $two );

Intelligence_Corpus_Governance::register();

add_filter( 'intelligence_corpus_never_index_document', static fn( bool $never, WP_Post $post ): bool => $never || 1 === $post->ID, 10, 2 );

$status = Intelligence_Corpus_Governance::status( array( 'corpus' => 'wiki', 'include_documents' => true ) );
$row    = $status['corpora'][0];

corpus_assert( true === $status['success'], 'status succeeds' );
corpus_assert( 1 === $row['counts']['never_index'], 'never-index policy is counted' );
corpus_assert( 1 === $row['counts']['failed'], 'failed index state is counted' );
corpus_assert( 'timeout' === $row['documents'][1]['error_code'], 'document error code is visible' );

$allowed = Intelligence_Corpus_Governance::allowed_sources( array( 'wiki', 'memory' ) );
corpus_assert( array( 'wiki', 'memory' ) === $allowed, 'unregistered sources are preserved' );

$event = Intelligence_Corpus_Governance::record_event(
	'retrieval_query',
	array(
		'corpus'    => 'wiki',
		'query'     => 'secret search terms',
		'counts'    => array( 'results' => 2 ),
		'documents' => array( array( 'id' => '1', 'title' => 'Indexed Page' ) ),
	)
);

corpus_assert( '' !== $event['query_hash'], 'audit event stores a query hash' );
corpus_assert( ! isset( $event['query'] ), 'audit event omits raw query' );
corpus_assert( 19 === $event['query_len'], 'audit event records query length' );

echo "OK\n";
