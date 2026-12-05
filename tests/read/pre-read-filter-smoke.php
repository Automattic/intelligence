<?php
/**
 * Smoke test for the generic pre-read dispatch filter.
 *
 * Run with: php tests/read/pre-read-filter-smoke.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

$GLOBALS['__intel_filters'] = array();

function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['__intel_filters'][ $hook ][ $priority ][] = array( $callback, $accepted_args );
}

function apply_filters( string $hook, mixed $value, mixed ...$args ): mixed {
	if ( empty( $GLOBALS['__intel_filters'][ $hook ] ) ) {
		return $value;
	}

	ksort( $GLOBALS['__intel_filters'][ $hook ] );
	foreach ( $GLOBALS['__intel_filters'][ $hook ] as $callbacks ) {
		foreach ( $callbacks as [ $callback, $accepted_args ] ) {
			$value = $callback( ...array_slice( array_merge( array( $value ), $args ), 0, $accepted_args ) );
		}
	}

	return $value;
}

require_once dirname( __DIR__, 2 ) . '/inc/read/class-intelligence-read-envelope.php';
require_once dirname( __DIR__, 2 ) . '/inc/read/class-intelligence-read-ref-parser.php';
require_once dirname( __DIR__, 2 ) . '/inc/read/class-intelligence-read.php';

add_filter(
	'intelligence_pre_read_ref',
	function ( $envelope, string $ref, array $parsed, array $opts ): ?array {
		if ( 'https://example.com/private' !== $ref && 'https://example.com/post#comment-123' !== $ref ) {
			return $envelope;
		}
		if ( 'https://example.com/post#comment-123' === $ref ) {
			$extra = is_array( $opts['extra'] ?? null ) ? $opts['extra'] : array();
			return Intelligence_Read_Envelope::build(
				array(
					'ref'         => $ref,
					'source'      => 'example-private',
					'id'          => (string) ( $parsed['url'] ?? '' ),
					'url'         => (string) ( $parsed['url'] ?? '' ),
					'tool'        => 'pre-read-filter',
					'via'         => 'pre-read-filter',
					'title'       => 'Comment example',
					'body'        => 'comments=' . ( ( $extra['comments'] ?? false ) ? 'yes' : 'no' ) . ';comment_id=' . (string) ( $extra['comment_id'] ?? '' ),
					'body_format' => 'text',
				)
			);
		}

		return Intelligence_Read_Envelope::build(
			array(
				'ref'         => $ref,
				'source'      => 'example-private',
				'id'          => (string) ( $parsed['url'] ?? '' ),
				'url'         => (string) ( $parsed['url'] ?? '' ),
				'tool'        => 'pre-read-filter',
				'via'         => 'pre-read-filter',
				'title'       => 'Private example',
				'body'        => 'Hydrated by filter',
				'body_format' => 'text',
			)
		);
	},
	10,
	4
);

$result = Intelligence_Read::run( array( 'ref' => 'https://example.com/private' ) );

if ( empty( $result['success'] ) || 'Hydrated by filter' !== ( $result['body'] ?? '' ) ) {
	fwrite( STDERR, "pre-read filter did not short-circuit read dispatch\n" );
	exit( 1 );
}

$fragment_result = Intelligence_Read::run( array( 'ref' => 'https://example.com/post#comment-123' ) );
if ( empty( $fragment_result['success'] ) || 'comments=yes;comment_id=123' !== ( $fragment_result['body'] ?? '' ) ) {
	fwrite( STDERR, "comment fragment hints were not passed to pre-read filter\n" );
	exit( 1 );
}

echo "=== pre-read-filter-smoke: ALL PASS ===\n";
