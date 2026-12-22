<?php
/**
 * Verify wiki term options without bootstrapping WordPress or WP-CLI.
 *
 * Run with: php tests/cli/wiki-terms-synopsis-smoke.php
 */

define( 'ABSPATH', __DIR__ );
require_once __DIR__ . '/../../inc/cli/class-intelligence-wiki-command.php';

function wiki_terms_synopsis_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

$term_options = array( 'terms', 'terms_mode', 'create_missing_terms' );
$expected     = array(
	'create'     => $term_options,
	'update'     => $term_options,
	'upsert'     => $term_options,
	'add_document' => $term_options,
	'list'       => array( 'terms' ),
	'search'     => array( 'terms' ),
	'chronology' => array( 'terms' ),
	'read'       => array(),
);

foreach ( $expected as $command => $options ) {
	$method = new ReflectionMethod( Intelligence_Wiki_Command::class, $command );
	$doc    = $method->getDocComment();
	wiki_terms_synopsis_assert( false !== $doc, "{$command}: missing docblock" );
	$sections = explode( '## EXAMPLES', $doc, 2 );
	preg_match_all( '/^\s*\* \[--(terms|terms_mode|create_missing_terms)(?:=<[^>]+>)?\]\s*$/m', $sections[0], $matches );
	$declared = $matches[1];
	sort( $declared );
	sort( $options );
	wiki_terms_synopsis_assert( $options === $declared, "{$command}: unexpected term option declarations" );
	foreach ( $options as $option ) {
		$synopsis = '--' . $option;
		if ( 'create_missing_terms' !== $option ) {
			$synopsis .= 'terms_mode' === $option ? '=<mode>' : '=<terms>';
		}
		wiki_terms_synopsis_assert(
			1 === preg_match( '/\[' . preg_quote( $synopsis, '/' ) . '\]\R\s*\* : \S/', $sections[0] ),
			"{$command}: --{$option} needs the correct value syntax and a description"
		);
	}

	// Read the reflected method body too: both direct assoc_args access and
	// the mutation handlers' array_intersect_key allowlists contain quoted keys.
	$lines  = file( $method->getFileName() );
	$source = implode( '', array_slice( $lines, $method->getStartLine() - 1, $method->getEndLine() - $method->getStartLine() + 1 ) );
	foreach ( $term_options as $option ) {
		$consumes = (bool) preg_match( '/[\'\"]' . preg_quote( $option, '/' ) . '[\'\"]/', $source );
		wiki_terms_synopsis_assert( $consumes === in_array( $option, $declared, true ), "{$command}: --{$option} synopsis/handler mismatch" );
	}
	if ( empty( $options ) ) {
		continue;
	}
	wiki_terms_synopsis_assert( false !== strpos( $sections[0], '{"wiki_category":["news"]}' ), "{$command}: missing JSON documentation" );
	wiki_terms_synopsis_assert( false !== strpos( $sections[0], 'wiki_category:news,wiki_tag:x' ), "{$command}: missing shorthand documentation" );
	wiki_terms_synopsis_assert(
		isset( $sections[1] ) && 1 === preg_match( '/wp intelligence wiki ' . str_replace( '_', '-', $command ) . ' .*--terms=/', $sections[1] ),
		"{$command}: missing terms example"
	);
}

echo "PASS: wiki term-consuming commands declare their term options and examples.\n";
