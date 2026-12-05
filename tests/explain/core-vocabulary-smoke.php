<?php
/**
 * Proves the generic explain core does not name integration domains.
 *
 * php tests/explain/core-vocabulary-smoke.php
 */

$files     = glob( dirname( __DIR__, 2 ) . '/inc/explain/*.php' );
$forbidden = array( 'superset', 'acme', 'tracks', 'chart', 'sql', 'slack', 'github', 'zendesk' );

foreach ( $files as $file ) {
	$contents = strtolower( (string) file_get_contents( $file ) );
	foreach ( $forbidden as $word ) {
		if ( str_contains( $contents, $word ) ) {
			fwrite( STDERR, "[FAIL] {$word} appears in {$file}\n" );
			exit( 1 );
		}
	}
}

echo "[PASS] explain core contains no provider-specific vocabulary\n";
