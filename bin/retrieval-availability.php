#!/usr/bin/env php
<?php
/**
 * Standalone Intelligence retrieval availability diagnostic.
 *
 * This entrypoint intentionally does not load WordPress.
 *
 * Usage:
 *   php bin/retrieval-availability.php --wordpress-path=/path/to/wordpress [--format=json|text] [--wp-command='studio wp']
 */

// Refuse every non-CLI SAPI before reading any request-derived argv.
if ( 'cli' !== PHP_SAPI ) {
	exit( 1 );
}

require_once dirname( __DIR__ ) . '/inc/standalone/class-intelligence-retrieval-availability.php';

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_fwrite,WordPress.WP.AlternativeFunctions.json_encode_json_encode -- This standalone bootstrap runs without WordPress APIs; direct CLI streams and native JSON encoding are required.

$options = getopt( '', array( 'wordpress-path:', 'format::', 'wp-command::', 'help' ) );

if ( isset( $options['help'] ) ) {
	fwrite( STDOUT, "Usage: php bin/retrieval-availability.php --wordpress-path=<path> [--format=json|text] [--wp-command=<prefix>]\n" );
	exit( 0 );
}

$wordpress_path = is_string( $options['wordpress-path'] ?? null ) ? trim( $options['wordpress-path'] ) : '';
$format         = is_string( $options['format'] ?? null ) && '' !== $options['format'] ? $options['format'] : 'text';
$wp_command     = is_string( $options['wp-command'] ?? null ) ? trim( $options['wp-command'] ) : '';

if ( '' === $wordpress_path || ! in_array( $format, array( 'json', 'text' ), true ) ) {
	fwrite( STDERR, "Usage: php bin/retrieval-availability.php --wordpress-path=<path> [--format=json|text] [--wp-command=<prefix>]\n" );
	exit( 2 );
}

$report = Intelligence_Retrieval_Availability::inspect( $wordpress_path, 0, $wp_command );

if ( 'json' === $format ) {
	$json = json_encode( $report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
	if ( false === $json ) {
		fwrite( STDERR, "Unable to encode retrieval availability report.\n" );
		exit( 1 );
	}
	fwrite( STDOUT, $json . "\n" );
} else {
	fwrite( STDOUT, Intelligence_Retrieval_Availability::render_text( $report ) );
}
