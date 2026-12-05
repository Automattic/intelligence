<?php
/** Run: php tests/search/research-result-sets-smoke.php */
define( 'ABSPATH', __DIR__ );
$GLOBALS['sets'] = array();
function get_option( $key, $default = false ) { return $GLOBALS['sets'][ $key ] ?? $default; }
function update_option( $key, $value, $autoload = false ) { $GLOBALS['sets'][ $key ] = $value; return true; }
function get_current_user_id() { return 7; }
function sanitize_key( $key ) { return preg_replace( '/[^a-z0-9_-]/', '', strtolower( $key ) ); }
class Intelligence_Config { public static function resolve_slug( $slug = '' ) { return $slug; } }
require_once __DIR__ . '/../../inc/search/class-intelligence-search-result-sets.php';
$a = array( 'source_type' => 'github', 'id' => '1', 'permalink' => 'https://example.test/1', 'timestamp' => '2026-07-01T00:00:00Z', 'meta' => array( 'team' => 'core' ) );
$b = array( 'source_type' => 'github', 'id' => '1', 'permalink' => 'https://example.test/1', 'timestamp' => '2026-07-01T00:00:00Z', 'meta' => array( 'team' => 'core' ) );
$c = array( 'source_type' => 'slack', 'read_ref' => 'C1:2', 'timestamp' => '2026-07-02T00:00:00Z', 'meta' => array( 'team' => 'growth' ) );
$fail = 0;
$assert = static function ( bool $condition, string $message ) use ( &$fail ): void { if ( ! $condition ) { ++$fail; fwrite( STDERR, $message . "\n" ); } };
$saved = Intelligence_Search_Result_Sets::save( 'research', array( 'query' => 'needle', 'results' => array( $a, $b, $c ) ), 'agent' ); $assert( ! empty( $saved['success'] ), 'save' );
$set = Intelligence_Search_Result_Sets::get( 'research', 'agent' ); $assert( 2 === $set['set']['result_count'], 'dedupe persistence' );
$union = Intelligence_Search_Result_Sets::union( array( 'research' ), 'agent' ); $assert( 2 === count( $union['results'] ), 'union' );
$missing = Intelligence_Search_Result_Sets::union( array( 'research', 'missing' ), 'agent' ); $assert( empty( $missing['success'] ) && array( 'missing' ) === $missing['missing'], 'missing union set is reported' );
$meta_a = array( 'source_type' => 'github', 'id' => 'one', 'meta' => array( 'external_id' => 'shared' ) );
$meta_b = array( 'source_type' => 'github', 'id' => 'two', 'meta' => array( 'external_id' => 'shared' ) );
$assert( 1 === count( Intelligence_Search_Result_Sets::dedupe( array( $meta_a, $meta_b ), array( 'external_id' ) ) ), 'explicit metadata identity dedupes different provider IDs' );
$assert( 1 === count( Intelligence_Search_Result_Sets::dedupe( array( array( 'source_type' => 'slack', 'id' => '', 'read_ref' => 'C1:2' ), array( 'source_type' => 'slack', 'read_ref' => 'C1:2' ) ) ) ), 'empty ID falls back to read_ref' );
$assert( empty( Intelligence_Search_Result_Sets::save( 'Invalid Name', array(), 'agent' )['success'] ), 'invalid names are rejected' );
$assert( empty( Intelligence_Search_Result_Sets::get( 'research', 'other-agent' )['success'] ), 'agent scopes are isolated' );
$facets = Intelligence_Search_Result_Sets::facets( $union['results'], array( 'team' ) ); $assert( 1 === ( $facets['source']['github'] ?? 0 ) && 2 === ( $facets['month']['2026-07'] ?? 0 ) && 1 === ( $facets['meta']['team']['core'] ?? 0 ), 'facets' );
$assert( Intelligence_Search_Result_Sets::delete( 'research', 'agent' ) && empty( Intelligence_Search_Result_Sets::get( 'research', 'agent' )['success'] ), 'delete' );
echo $fail ? "Research result sets smoke failed.\n" : "Research result sets smoke passed.\n"; exit( $fail );
