<?php
/**
 * Smoke test for local-wiki recovery guidance after federated search failures.
 *
 * Run:
 *   php tests/cli/search-wiki-recovery-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

if ( ! defined( 'WP_CLI' ) ) {
	define( 'WP_CLI', true );
}

class WP_CLI {
	public static array $logs   = array();
	public static array $errors = array();

	public static function log( string $message ): void {
		self::$logs[] = $message;
	}

	public static function error( string $message ): void {
		self::$errors[] = $message;
	}
}

class Intelligence_SearchAbility {
	public static array $input = array();

	public static function execute( array $input ): array {
		self::$input = $input;

		return array(
			'success' => true,
			'results' => array(
				array(
					'source_label' => 'Wiki',
					'title'        => 'Acme Agent Runtime',
				),
			),
			'stats'   => array(
				'wiki'         => array( 'count' => 1, 'error' => '' ),
				'wporg:status' => array(
					'count'      => 0,
					'error'      => 'unreachable: connection failed',
					'next_steps' => array( 'wp intelligence sources doctor --tools' ),
				),
				'analytics'   => array(
					'count'      => 0,
					'error'      => 'unreachable: authentication failed',
					'next_steps' => array( 'wp intelligence mcp tools', 'wp intelligence search "Acme Agent Runtime" --in=analytics --server=analytics' ),
				),
			),
		);
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/cli/class-intelligence-command.php';

$command = new Intelligence_Command();
$command->search( array( 'Acme Agent Runtime' ), array( 'format' => 'text' ) );

$output   = implode( "\n", WP_CLI::$logs );
$failures = array();

if ( false === ( Intelligence_SearchAbility::$input['include_remote'] ?? false ) || false === ( Intelligence_SearchAbility::$input['include_abilities'] ?? false ) ) {
	$failures[] = 'unscoped top-level search no longer preserves federated dispatch';
}
if ( false === strpos( $output, "try: wp intelligence wiki search 'Acme Agent Runtime'" ) ) {
	$failures[] = 'wiki hits with remote failures do not prioritize the exact wiki search recovery command';
}
if ( false === strpos( $output, "broader local scope: wp intelligence search 'Acme Agent Runtime' --local" ) ) {
	$failures[] = 'broader local search recovery command is missing';
}
if ( false !== strpos( $output, 'try: wp intelligence sources doctor --tools' ) || false !== strpos( $output, 'try: wp intelligence mcp tools' ) ) {
	$failures[] = 'low-value remote remediation commands remain alongside a successful wiki recovery path';
}
if ( false === strpos( $output, 'try: wp intelligence search "Acme Agent Runtime" --in=analytics --server=analytics' ) ) {
	$failures[] = 'distinct actionable provider remediation is missing after wiki recovery guidance';
}

WP_CLI::$logs = array();
$unsafe_query = "Molly's \$(touch /tmp/intelligence-shell-escape) ; *";
$command->search( array( $unsafe_query ), array( 'format' => 'text' ) );
$unsafe_output = implode( "\n", WP_CLI::$logs );
$escaped_query = "'Molly'\\''s \$(touch /tmp/intelligence-shell-escape) ; *'";
if ( false === strpos( $unsafe_output, 'try: wp intelligence wiki search ' . $escaped_query ) ) {
	$failures[] = 'wiki recovery command does not shell-escape embedded quotes and metacharacters';
}
if ( false === strpos( $unsafe_output, 'broader local scope: wp intelligence search ' . $escaped_query . ' --local' ) ) {
	$failures[] = 'broader local recovery command does not shell-escape embedded quotes and metacharacters';
}
if ( ! empty( WP_CLI::$errors ) ) {
	$failures[] = 'search emitted an unexpected CLI error';
}

if ( ! empty( $failures ) ) {
	fwrite( STDERR, "Search wiki recovery smoke failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}

echo "Search wiki recovery smoke passed.\n";
