<?php
/** Run: php tests/cli/patterns-dispatch-smoke.php */
if ( ! defined( 'ABSPATH' ) ) { define( 'ABSPATH', __DIR__ ); }
if ( ! defined( 'WP_CLI' ) ) { define( 'WP_CLI', true ); }
$standalone = ! class_exists( 'Intelligence_Patterns_Ability' );
if ( ! function_exists( 'wp_json_encode' ) ) { function wp_json_encode( $value, int $flags = 0 ): string { return json_encode( $value, $flags ); } }
if ( $standalone ) { class WP_CLI { public static array $logs = array(); public static array $errors = array(); public static function log( string $message ): void { self::$logs[] = $message; } public static function error( string $message ): void { self::$errors[] = $message; } public static function warning( string $message ): void {} } }
if ( $standalone ) { class Intelligence_Patterns_Ability { public static array $input = array(); public static array $response = array(); public static function execute( array $input ): array { self::$input = $input; return self::$response ?: array( 'success' => true, 'patterns' => array( array( 'label' => 'gateway timeout', 'count' => 2, 'signal_score' => 0.8, 'representative' => array( 'title' => 'Evidence', 'url' => 'https://example.test/1', 'ref' => 'slack:1' ) ) ), 'corpus' => array( 'bounded_results' => 2, 'hydrated' => 2 ), 'diagnostics' => array( array( 'code' => 'corpus-similarity', 'pair_count' => 1, 'pairs_at_or_above_threshold' => 1, 'threshold' => 0.3, 'max_similarity' => 0.75 ) ) ); } } }
require_once dirname( __DIR__, 2 ) . '/inc/cli/class-intelligence-command.php';
if ( $standalone ) {
	( new Intelligence_Command() )->patterns( array( 'checkout' ), array( 'in' => 'slack', 'since' => '7d', 'evidence-projection' => 'intelligence/structured-evidence/v1' ) );
	$output = implode( "\n", WP_CLI::$logs );
	if ( 'checkout' !== ( Intelligence_Patterns_Ability::$input['query'] ?? '' ) || array( 'slack' ) !== ( Intelligence_Patterns_Ability::$input['sources'] ?? array() ) || 'intelligence/structured-evidence/v1' !== ( Intelligence_Patterns_Ability::$input['required_evidence_projection'] ?? '' ) || false === strpos( $output, 'gateway timeout' ) || false === strpos( $output, 'read: slack:1' ) || false === strpos( $output, '1/1 pairs >= 0.3000; strongest 0.7500' ) || ! empty( WP_CLI::$errors ) ) { fwrite( STDERR, "Patterns CLI dispatch smoke failed.\n" ); exit( 1 ); }
	WP_CLI::$logs = array();
	WP_CLI::$errors = array();
	Intelligence_Patterns_Ability::$response = array( 'success' => false, 'status' => 'failed', 'error_code' => 'corpus_collection_failed', 'error' => 'Corpus collection failed: all selected providers failed.', 'patterns' => array(), 'corpus' => array( 'bounded_results' => 0, 'hydrated' => 0 ) );
	( new Intelligence_Command() )->patterns( array( 'checkout' ), array( 'in' => 'zendesk' ) );
	if ( array( 'Corpus collection failed: all selected providers failed.' ) !== WP_CLI::$errors || false !== strpos( implode( "\n", WP_CLI::$logs ), 'No repeated patterns found' ) ) { fwrite( STDERR, "Patterns CLI failure dispatch smoke failed.\n" ); exit( 1 ); }
} elseif ( ! method_exists( 'Intelligence_Command', 'patterns' ) ) {
	fwrite( STDERR, "Patterns CLI command is not registered.\n" );
	exit( 1 );
}
echo "Patterns CLI dispatch smoke passed.\n";
