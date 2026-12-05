<?php
/**
 * Smoke checks for deterministic wiki timeline quality helpers.
 *
 * Runs via:
 *
 *   php tests/wiki/timeline-quality-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ) {
		return strip_tags( (string) $text );
	}
}

require_once __DIR__ . '/../../inc/wiki/class-intelligence-wiki-timeline-store.php';

$pass = 0;
$fail = 0;

$assert = function ( bool $condition, string $message ) use ( &$pass, &$fail ): void {
	if ( $condition ) {
		++$pass;
		fwrite( STDOUT, "ok: {$message}\n" );
		return;
	}

	++$fail;
	fwrite( STDERR, "FAIL: {$message}\n" );
};

$reflection       = new ReflectionClass( 'Intelligence_Wiki_Timeline_Store' );
$classify         = $reflection->getMethod( 'classify_text' );
$reference_title  = $reflection->getMethod( 'is_reference_page_title' );
$first_sentence   = $reflection->getMethod( 'first_sentence' );

$assert( true === $reference_title->invoke( null, 'WordPress VIP history' ), 'reference/history titles are rejected before materialization' );
$assert( false === $reference_title->invoke( null, 'Example Feature' ), 'specific launch titles can materialize' );
$assert( 'launch' === $classify->invoke( null, 'Example Feature is launching across the site.' ), 'launch language classifies as launch' );
$assert( 'resolution' === $classify->invoke( null, 'The broken flow was fixed and closed.' ), 'resolution language wins before generic failure language' );
$assert( 'milestone' === $classify->invoke( null, 'The historical overview mentions a failover mode.' ), 'partial historical words do not force event classification' );
$assert(
	'Example Feature support is now available.' === $first_sentence->invoke( null, "# Example Feature\n\nExample Feature support is now available." ),
	'gist skips leading markdown headings'
);

if ( $fail > 0 ) {
	fwrite( STDERR, "Timeline quality smoke checks failed: {$fail}\n" );
	exit( 1 );
}

fwrite( STDOUT, "Timeline quality smoke checks passed: {$pass}\n" );
