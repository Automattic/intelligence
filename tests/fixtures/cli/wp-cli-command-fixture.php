<?php

$expected_args = json_decode( (string) getenv( 'INTELLIGENCE_EXPECTED_ARGS' ), true );
foreach ( is_array( $expected_args ) ? $expected_args : array() as $expected_arg ) {
	if ( ! in_array( $expected_arg, $argv, true ) ) {
		fwrite( STDERR, "Missing expected WP-CLI argument: {$expected_arg}; received " . json_encode( $argv ) . "\n" );
		exit( 1 );
	}
}

fwrite( STDOUT, "No results for \"needle\".\n" );
