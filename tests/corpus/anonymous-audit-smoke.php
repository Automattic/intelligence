<?php
/**
 * Smoke test: anonymous corpus audit events are aggregated separately.
 *
 *   php tests/corpus/anonymous-audit-smoke.php
 *
 * Covers:
 *   - signed-out retrievals cost no per-request option write: one hourly
 *     aggregate entry plus a transient counter;
 *   - aggregates live in their own buffer, so signed-in and system events
 *     are never evicted by anonymous traffic;
 *   - `audit_events()` merges both buffers and reports the live call count.
 *
 * Refs BET-177.
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}
define( 'DAY_IN_SECONDS', 86400 );

function __( $text, $_domain = 'default' ) { return $text; }
function get_current_user_id(): int { return (int) $GLOBALS['__user_id']; }
function wp_generate_uuid4(): string { return 'uuid-' . ( ++$GLOBALS['__uuid'] ); }
function sanitize_key( $key ): string { return strtolower( preg_replace( '/[^a-z0-9_\-]/', '', (string) $key ) ); }
function sanitize_title( $title ): string { return strtolower( trim( preg_replace( '/[^a-z0-9]+/i', '-', (string) $title ), '-' ) ); }
function sanitize_text_field( $value ): string { return trim( strip_tags( (string) $value ) ); }
function get_option( string $key, $default = false ) { return $GLOBALS['__options'][ $key ] ?? $default; }
function update_option( string $key, $value, $_autoload = null ): bool {
	$GLOBALS['__option_writes'][ $key ] = ( $GLOBALS['__option_writes'][ $key ] ?? 0 ) + 1;
	$GLOBALS['__options'][ $key ]       = $value;
	return true;
}
function get_transient( string $key ) { return $GLOBALS['__transients'][ $key ] ?? false; }
function set_transient( string $key, $value, int $_ttl = 0 ): bool { $GLOBALS['__transients'][ $key ] = $value; return true; }
function add_filter( ...$args ): bool { return true; }
function apply_filters( string $hook, $value, ...$args ) { return $value; }

function audit_assert( bool $condition, string $message ): void {
	echo ( $condition ? '  [PASS] ' : '  [FAIL] ' ) . $message . "\n";
	if ( ! $condition ) {
		exit( 1 );
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/corpus/class-intelligence-corpus-governance.php';

$GLOBALS['__options']       = array();
$GLOBALS['__transients']    = array();
$GLOBALS['__option_writes'] = array();
$GLOBALS['__uuid']          = 0;

echo "anonymous-audit-smoke\n";

echo "\n[1] signed-in events are recorded individually\n";
$GLOBALS['__user_id'] = 1;
$admin                = Intelligence_Corpus_Governance::record_event( 'retrieval_query', array( 'corpus' => 'wiki', 'query' => 'roadmap' ) );
audit_assert( 1 === $admin['user_id'], 'signed-in event keeps the user' );
audit_assert( 1 === count( get_option( 'intelligence_corpus_audit_events', array() ) ), 'signed-in event is stored' );

echo "\n[2] anonymous traffic is aggregated in its own buffer\n";
$GLOBALS['__user_id']       = 0;
$GLOBALS['__option_writes'] = array();
for ( $i = 0; $i < 250; $i++ ) {
	Intelligence_Corpus_Governance::record_event(
		'retrieval_query',
		array(
			'corpus'    => 'wiki',
			'query'     => 'q' . $i,
			'documents' => array( array( 'id' => (string) $i ) ),
		)
	);
}
$stored = get_option( 'intelligence_corpus_audit_events', array() );
audit_assert( 1 === count( $stored ) && 'uuid-1' === $stored[0]['id'], 'signed-in event survives 250 anonymous requests' );
audit_assert( empty( $GLOBALS['__option_writes']['intelligence_corpus_audit_events'] ), 'anonymous requests never write the main audit buffer' );
audit_assert( 1 === ( $GLOBALS['__option_writes']['intelligence_corpus_audit_events_anonymous'] ?? 0 ), 'anonymous requests write one aggregate entry per hour' );
$anonymous = get_option( 'intelligence_corpus_audit_events_anonymous', array() );
audit_assert( 1 === count( $anonymous ), 'one aggregate entry is stored' );
audit_assert( ! isset( $anonymous[0]['documents'] ) && ! isset( $anonymous[0]['query_hash'] ), 'aggregate stores no per-request detail' );

echo "\n[3] audit_events() reports both buffers\n";
$events = Intelligence_Corpus_Governance::audit_events( array( 'limit' => 200 ) );
$ids    = array_column( $events, 'id' );
audit_assert( in_array( 'uuid-1', $ids, true ), 'signed-in event is listed' );
$aggregate = array_values( array_filter( $events, static fn( $e ) => ! empty( $e['anonymous'] ) ) );
audit_assert( 1 === count( $aggregate ) && 250 === $aggregate[0]['calls'], 'aggregate reports the live anonymous call count' );
audit_assert( array() === Intelligence_Corpus_Governance::audit_events( array( 'corpus' => 'other' ) ), 'corpus filter applies to aggregates' );

echo "\nAll anonymous-audit checks passed.\n";
