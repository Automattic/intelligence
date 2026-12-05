<?php
/**
 * Smoke test source-profile routing on generated backfill queue patches.
 *
 * Run with: php tests/wiki/brain-source-profile-backfill-contract-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

if ( ! function_exists( 'add_filter' ) ) {
	$GLOBALS['intelligence_source_profile_backfill_filters'] = array();

	function add_filter( string $hook_name, callable $callback ): void {
		$GLOBALS['intelligence_source_profile_backfill_filters'][ $hook_name ][] = $callback;
	}

	function apply_filters( string $hook_name, $value ) {
		foreach ( (array) ( $GLOBALS['intelligence_source_profile_backfill_filters'][ $hook_name ] ?? array() ) as $callback ) {
			$value = $callback( $value );
		}

		return $value;
	}
}

if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( string $title ): string {
		return trim( (string) preg_replace( '/[^a-z0-9_]+/', '-', strtolower( $title ) ), '-' );
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-brain-coverage-planner.php';

$failures = 0;

function intelligence_source_profile_backfill_assert( bool $condition, string $message ): void {
	global $failures;
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	++$failures;
}

echo "Intelligence source-profile backfill contract smoke\n";

add_filter(
	'intelligence_wiki_brain_source_profiles',
	static function ( array $profiles ): array {
		$profiles['fixture.blog-via-docs'] = array(
			'slug'     => 'fixture.blog-via-docs',
			'server'   => 'example',
			'provider' => 'docs',
			'tool'     => 'search',
			'window'   => array(
				'transport'     => 'date_params',
				'since_param'   => 'date_from',
				'until_param'   => 'date_to',
				'remove_params' => array( 'since', 'until' ),
			),
		);
		$profiles['fixture.github'] = array(
			'slug'     => 'fixture.github',
			'server'   => 'example',
			'provider' => 'github',
			'tool'     => 'search-issues',
			'window'   => array(
				'transport'     => 'query_range_qualifier',
				'qualifier'     => 'created',
				'remove_params' => array( 'since', 'until' ),
			),
		);

		return $profiles;
	}
);

$brain = array(
	'root'            => 'fixture-root',
	'source_coverage' => array(
		'source_lanes' => array(
			'blog' => array(
				'provider'       => 'blog',
				'source_profile' => 'fixture.blog-via-docs',
			),
		),
		'query_sets'   => array(
			array(
				'slug'        => 'fixture-blog-window',
				'source'      => 'blog',
				'enabled'     => true,
				'queue_patch' => array(
					'provider' => 'blog',
					'params'   => array(
						'query' => 'site:example.wordpress.com release notes',
					),
				),
				'backfill'    => array(
					'windows' => array(
						array(
							'since' => '2026-01-01',
							'until' => '2026-02-01',
						),
					),
				),
			),
			array(
				'slug'           => 'fixture-github-window',
				'source'         => 'github',
				'source_profile' => 'fixture.github',
				'enabled'        => true,
				'queue_patch'    => array(
					'provider' => 'github',
					'params'   => array(
						'query' => 'repo:example/project release milestone',
					),
				),
				'backfill'       => array(
					'windows' => array(
						array(
							'since' => '2024-03-01',
							'until' => '2024-04-01',
						),
					),
				),
			),
		),
	),
);

$plan       = Intelligence_Wiki_Brain_Coverage_Planner::plan(
	$brain,
	array(
		'include_candidates'  => true,
		'candidate_limit'     => 10,
		'include_queue_patch' => true,
	)
);
$queue_patch = (array) ( $plan['candidates'][0]['queue_patch'] ?? array() );
$params      = (array) ( $queue_patch['params'] ?? array() );

intelligence_source_profile_backfill_assert( 'example' === ( $queue_patch['server'] ?? '' ), 'backfill patch applies source-profile server' );
intelligence_source_profile_backfill_assert( 'docs' === ( $queue_patch['provider'] ?? '' ), 'backfill patch applies source-profile provider over source lane provider' );
intelligence_source_profile_backfill_assert( 'search' === ( $queue_patch['tool'] ?? '' ), 'backfill patch applies source-profile tool' );
intelligence_source_profile_backfill_assert( '2026-01-01' === ( $params['date_from'] ?? '' ), 'backfill patch applies profile date_from param' );
intelligence_source_profile_backfill_assert( '2026-02-01' === ( $params['date_to'] ?? '' ), 'backfill patch applies profile date_to param' );

$github_candidate = null;
foreach ( (array) ( $plan['candidates'] ?? array() ) as $candidate ) {
	if ( 'fixture-github-window' === ( $candidate['query_set'] ?? '' ) ) {
		$github_candidate = $candidate;
		break;
	}
}
$github_patch  = (array) ( $github_candidate['queue_patch'] ?? array() );
$github_params = (array) ( $github_patch['params'] ?? array() );

intelligence_source_profile_backfill_assert( false !== strpos( (string) ( $github_params['query'] ?? '' ), 'created:2024-03-01..2024-04-01' ), 'backfill patch maps query_range_qualifier profile to query range operator' );
intelligence_source_profile_backfill_assert( ! array_key_exists( 'since', $github_params ), 'GitHub profile removes unsupported since param' );
intelligence_source_profile_backfill_assert( ! array_key_exists( 'until', $github_params ), 'GitHub profile removes unsupported until param' );

if ( $failures > 0 ) {
	echo "Failures: {$failures}\n";
	exit( 1 );
}

echo "Intelligence source-profile backfill contract smoke passed.\n";
