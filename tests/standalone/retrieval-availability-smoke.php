<?php
/**
 * Standalone retrieval availability diagnostic smoke tests.
 *
 * @package Intelligence\Tests
 */

require_once dirname( __DIR__, 2 ) . '/inc/standalone/class-intelligence-retrieval-availability.php';

$assertions = 0;

/**
 * Assert a diagnostic contract condition.
 */
function intelligence_availability_assert( bool $condition, string $message ): void {
	global $assertions;
	++$assertions;
	if ( ! $condition ) {
		fwrite( STDERR, "Assertion failed: {$message}\n" );
		exit( 1 );
	}
}

$missing = Intelligence_Retrieval_Availability::inspect( '/definitely/missing/intelligence-wordpress', 1700000000 );
intelligence_availability_assert( Intelligence_Retrieval_Availability::SCHEMA === $missing['schema'], 'JSON report has a versioned type' );
intelligence_availability_assert( 'bootstrap_unavailable' === $missing['overall']['status'], 'missing WordPress is distinguished from runtime availability' );
intelligence_availability_assert( false === $missing['wordpress']['bootstrap']['attempted'], 'WordPress bootstrap is never attempted' );
intelligence_availability_assert( 'uninspected' === $missing['database']['status'], 'database state is not inferred from missing configuration' );
intelligence_availability_assert( 'not_observed' === $missing['database']['configuration']['status'], 'missing conventional database configuration is reported safely' );
intelligence_availability_assert( false === $missing['database']['connection_attempted'], 'database connection is never attempted' );
intelligence_availability_assert( 'missing' === $missing['projections'][0]['availability']['status'], 'missing generated projection is typed' );
intelligence_availability_assert( 'unknown' === $missing['live_sources']['availability'] && false === $missing['live_sources']['inspected'], 'live source availability is explicitly unknown' );

$root = sys_get_temp_dir() . '/intelligence-availability-' . getmypid();
if ( ! mkdir( $root, 0700 ) && ! is_dir( $root ) ) {
	throw new RuntimeException( 'Unable to create diagnostic fixture directory.' );
}

$projection_content = "private corpus phrase that must never be emitted\n";
$config_content     = "<?php define( 'DB_PASSWORD', 'never-print-this-secret' );\n";
file_put_contents( $root . '/wp-load.php', "<?php throw new RuntimeException( 'WordPress was loaded' );\n" );
file_put_contents( $root . '/wp-settings.php', "<?php throw new RuntimeException( 'WordPress was loaded' );\n" );
file_put_contents( $root . '/wp-config.php', $config_content );
file_put_contents( $root . '/AGENTS.md', $projection_content );
touch( $root . '/AGENTS.md', 1699999940 );
clearstatcache( true, $root . '/AGENTS.md' );

$observed   = Intelligence_Retrieval_Availability::inspect( $root, 1700000000, "studio wp --url='https://example.test/'" );
$projection = $observed['projections'][0];
$json       = json_encode( $observed, JSON_UNESCAPED_SLASHES );
$text       = Intelligence_Retrieval_Availability::render_text( $observed );

intelligence_availability_assert( 'files_available' === $observed['wordpress']['bootstrap']['status'], 'readable bootstrap files are observed without loading them' );
intelligence_availability_assert( false === $observed['wordpress']['bootstrap']['attempted'], 'available bootstrap files remain unloaded' );
intelligence_availability_assert( 'uninspected' === $observed['database']['status'], 'database remains uninspected when config exists' );
intelligence_availability_assert( 'file_observed' === $observed['database']['configuration']['status'], 'config presence is observed without parsing values' );
intelligence_availability_assert( 'available' === $projection['availability']['status'], 'generated projection availability is reported' );
intelligence_availability_assert( 'unverified' === $projection['provenance'], 'projection provenance is not inferred from its filename' );
intelligence_availability_assert( strlen( $projection_content ) === $projection['metadata']['size_bytes'], 'projection byte size is reported' );
intelligence_availability_assert( false === $projection['metadata']['content_read'], 'projection body is explicitly unread' );
intelligence_availability_assert( 'mtime_observed' === $projection['freshness']['status'], 'filesystem freshness signal is typed' );
intelligence_availability_assert( '2023-11-14T22:12:20+00:00' === $projection['freshness']['modified_at'], 'projection mtime is deterministic' );
intelligence_availability_assert( 60 === $projection['freshness']['age_seconds'], 'projection age is deterministic' );
intelligence_availability_assert( ! str_contains( $json, 'never-print-this-secret' ) && ! str_contains( $text, 'never-print-this-secret' ), 'database secret is not emitted' );
intelligence_availability_assert( ! str_contains( $json, 'private corpus phrase' ) && ! str_contains( $text, 'private corpus phrase' ), 'projection content is not emitted' );
intelligence_availability_assert( str_contains( $text, 'not complete search' ), 'text warns that projections are not search' );
intelligence_availability_assert( true === $observed['recovery']['requires_bootstrap'], 'runtime recovery commands are explicitly conditional on successful bootstrap' );
intelligence_availability_assert( str_contains( $observed['recovery']['observation'], 'cannot repair or test WordPress bootstrap' ), 'structured recovery explains the standalone diagnostic boundary' );
intelligence_availability_assert( str_contains( $text, 'After WordPress can bootstrap, run:' ), 'text does not present runtime commands as a bootstrap recovery' );
intelligence_availability_assert( "studio wp --url='https://example.test/' intelligence sources doctor --format=json" === $observed['recovery']['sources_doctor'], 'supplied canonical source recovery command is preserved exactly' );

$command = array(
	PHP_BINARY,
	dirname( __DIR__, 2 ) . '/bin/retrieval-availability.php',
	'--wordpress-path=' . $root,
	'--format=json',
	'--wp-command=studio wp',
);
$pipes   = array();
$process = proc_open( $command, array( 1 => array( 'pipe', 'w' ), 2 => array( 'pipe', 'w' ) ), $pipes );
intelligence_availability_assert( is_resource( $process ), 'standalone entrypoint starts' );
if ( ! is_resource( $process ) ) {
	throw new RuntimeException( 'Unable to start standalone entrypoint.' );
}
$stdout = stream_get_contents( $pipes[1] );
$stderr = stream_get_contents( $pipes[2] );
fclose( $pipes[1] );
fclose( $pipes[2] );
$exit_code = proc_close( $process );
$entry     = json_decode( $stdout, true );
intelligence_availability_assert( 0 === $exit_code && '' === $stderr, 'standalone entrypoint exits cleanly without stderr' );
intelligence_availability_assert( is_array( $entry ) && Intelligence_Retrieval_Availability::SCHEMA === ( $entry['schema'] ?? '' ), 'entrypoint emits pure typed JSON' );
intelligence_availability_assert( 'studio wp intelligence search \'<query>\' --format=json' === ( $entry['recovery']['search'] ?? '' ), 'entrypoint preserves the supplied recovery prefix' );

foreach ( array( 'wp-load.php', 'wp-settings.php', 'wp-config.php', 'AGENTS.md' ) as $file ) {
	unlink( $root . '/' . $file );
}
rmdir( $root );

echo "Standalone retrieval availability smoke passed ({$assertions} assertions).\n";
