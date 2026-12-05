<?php
/**
 * Smoke tests for wiki brain manifest defaults.
 *
 * A minimal manifest must normalize to the same runtime-relevant output as the
 * equivalent hand-written full manifest, and explicit values must always win
 * over normalizer defaults.
 *
 * Runs via:
 *
 *   php tests/wiki/brain-manifest-defaults-smoke.php
 *
 * @package Intelligence\Tests
 */

// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput.OutputNotEscaped, WordPress.WP.AlternativeFunctions.json_encode_json_encode

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( string $title ): string {
		$title = strtolower( trim( $title ) );
		$title = preg_replace( '/[^a-z0-9]+/', '-', $title );
		return trim( (string) $title, '-' );
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook_name, $value ) {
		if ( 'intelligence_wiki_brains' === $hook_name ) {
			return $GLOBALS['intelligence_brain_defaults_registry'] ?? $value;
		}

		return $value;
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-brains.php';

$failures = 0;

/**
 * Record one assertion.
 *
 * @param bool   $condition Condition.
 * @param string $message   Message.
 * @param string $detail    Failure detail.
 */
function intelligence_brain_defaults_assert( bool $condition, string $message, string $detail = '' ): void {
	global $failures;
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	if ( '' !== $detail ) {
		echo "         {$detail}\n";
	}
	++$failures;
}

/**
 * Load a manifest fixture.
 *
 * @param string $name Fixture file name.
 * @return array<string,mixed>
 */
function intelligence_brain_defaults_fixture( string $name ): array {
	$decoded = json_decode( (string) file_get_contents( dirname( __DIR__ ) . '/fixtures/wiki-brain/' . $name ), true );
	return is_array( $decoded ) ? $decoded : array();
}

/**
 * Normalize a raw manifest the way the registry does.
 *
 * @param array $manifest Raw manifest.
 * @return array<string,mixed>
 */
function intelligence_brain_defaults_normalize( array $manifest ): array {
	return Intelligence_Wiki_Brain_Normalizer::normalize( (string) $manifest['root'], $manifest );
}

/**
 * Runtime-relevant projection of a normalized brain.
 *
 * @param array $brain Normalized brain.
 * @return array<string,mixed>
 */
function intelligence_brain_defaults_runtime( array $brain ): array {
	return array(
		'slug'         => $brain['slug'],
		'agent'        => $brain['agent'],
		'workflows'    => $brain['workflows'],
		'query_sets'   => $brain['source_coverage']['query_sets'],
		'source_lanes' => $brain['source_coverage']['source_lanes'],
		'graph_config' => $brain['graph_config'],
		'refill'       => $brain['workflows']['generate']['background']['refill'],
	);
}

echo "Wiki brain manifest defaults smoke\n";

$minimal_manifest = intelligence_brain_defaults_fixture( 'minimal-manifest.json' );
$full_manifest    = intelligence_brain_defaults_fixture( 'full-manifest.json' );
intelligence_brain_defaults_assert( ! empty( $minimal_manifest ) && ! empty( $full_manifest ), 'manifest fixtures load' );

$minimal = intelligence_brain_defaults_runtime( intelligence_brain_defaults_normalize( $minimal_manifest ) );
$full    = intelligence_brain_defaults_runtime( intelligence_brain_defaults_normalize( $full_manifest ) );

echo "\n[1] Minimal manifest matches the equivalent full manifest\n";
foreach ( array_keys( $full ) as $section ) {
	intelligence_brain_defaults_assert(
		$full[ $section ] === $minimal[ $section ],
		"minimal manifest {$section} equals full manifest {$section}",
		json_encode( array( 'minimal' => $minimal[ $section ] ) )
	);
}

$GLOBALS['intelligence_brain_defaults_registry'] = array( 'acme' => $minimal_manifest );

$contracts = Intelligence_Wiki_Brains::workflow_contracts( 'acme' );
intelligence_brain_defaults_assert( ! empty( $contracts['success'] ), 'minimal manifest passes generate/graph/maintain workflow contracts', json_encode( $contracts ) );

$status = Intelligence_Wiki_Brains::status( 'acme' );
intelligence_brain_defaults_assert(
	array( 'slug', 'root', 'root_meta', 'agent', 'display_title', 'description', 'bundle_version', 'graph_config', 'workflows', 'source_coverage' ) === array_keys( $status['brain'] ),
	'status() echoes only consumed brain keys'
);

echo "\n[2] Defaults and overrides\n";

/**
 * Table of override cases: name => [ manifest patch, assertion callback ].
 *
 * @var array<string,array{0:array,1:callable}> $cases
 */
$cases = array(
	'filled defaults'                         => array(
		array(),
		static function ( array $brain ): bool {
			$generate = $brain['workflows']['generate'];
			$graph    = $brain['workflows']['graph'];
			$query    = $brain['source_coverage']['query_sets']['acme-github'];
			return 'acme' === $brain['slug']
				&& 'acme-wiki' === $brain['agent']
				&& array( 'generate', 'maintain', 'graph', 'refresh', 'indexes', 'audit' ) === array_keys( $brain['workflows'] )
				&& 'active' === $generate['status']
				&& 'acme-history' === $generate['pipeline_slug']
				&& 'acme-history-queue' === $generate['flow_slug']
				&& true === $generate['background']['refill']['enabled']
				&& 8 === $generate['background']['refill']['limit']
				&& 14 === $generate['background']['refill']['stale_after_days']
				&& 'wiki_brain_refill:acme' === $generate['background']['refill']['progress_scope']
				&& 'wiki_maintain' === $brain['workflows']['maintain']['task']
				&& true === $brain['workflows']['maintain']['params']['dry_run']
				&& 'wiki_graph_extract' === $graph['task']
				&& 'acme-graph' === $graph['pipeline_slug']
				&& 'acme-graph-queue' === $graph['flow_slug']
				&& 5 === $graph['params']['limit']
				&& 'planned' === $brain['workflows']['refresh']['status']
				&& 'planned' === $brain['workflows']['indexes']['status']
				&& 'planned' === $brain['workflows']['audit']['status']
				&& 'github' === $query['source']
				&& 'wiki_brain_query:acme:acme-github' === $query['state_key']
				&& array(
					'until'     => 'today',
					'interval'  => 'month',
					'direction' => 'newest-first',
					'since'     => '2023-01-01',
				) === $query['backfill']
				&& 'github.search-issues' === $brain['source_coverage']['source_lanes']['github']['source_profile']
				&& true === $brain['graph_config']['enabled']
				&& 0.75 === $brain['graph_config']['confidence_floor']
				&& 'configured' === $brain['graph_config']['extraction_state'];
		},
	),
	'custom generate flow_slug wins'          => array(
		array( 'workflows' => array( 'generate' => array( 'flow_slug' => 'acme-custom-queue' ) ) ),
		static function ( array $brain ): bool {
			return 'acme-custom-queue' === $brain['workflows']['generate']['flow_slug']
				&& 'acme-history' === $brain['workflows']['generate']['pipeline_slug'];
		},
	),
	'declared generated flows skip flow_slug' => array(
		array( 'workflows' => array( 'generate' => array( 'flow_generation' => array( 'flows' => array( 'acme-docs-queue' => array( 'source' => 'github' ) ) ) ) ) ),
		static function ( array $brain ): bool {
			return '' === $brain['workflows']['generate']['flow_slug']
				&& isset( $brain['workflows']['generate']['flow_generation']['flows']['acme-docs-queue'] );
		},
	),
	'backfill interval override wins'         => array(
		array(
			'sources' => array(
				array(
					'slug'           => 'acme-github',
					'source_profile' => 'github.search-issues',
					'topic'          => 'architecture',
					'query'          => 'repo:example-org/acme architecture',
					'backfill'       => array(
						'since'    => '2023-01-01',
						'interval' => 'week',
					),
				),
			),
		),
		static function ( array $brain ): bool {
			$backfill = $brain['source_coverage']['query_sets']['acme-github']['backfill'];
			return 'week' === $backfill['interval'] && 'today' === $backfill['until'] && 'newest-first' === $backfill['direction'];
		},
	),
	'refill params carry min_queue_depth'     => array(
		array(
			'workflows' => array(
				'generate' => array(
					'background' => array(
						'refill' => array(
							'limit'           => 3,
							'min_queue_depth' => 40,
						),
					),
				),
			),
		),
		static function ( array $brain ): bool {
			$refill = $brain['workflows']['generate']['background']['refill'];
			return 3 === $refill['limit'] && 40 === $refill['min_queue_depth'] && 14 === $refill['stale_after_days'] && true === $refill['enabled'];
		},
	),
	'system-task graph skips flow defaults'   => array(
		array( 'workflows' => array( 'graph' => array( 'runner' => 'system_task' ) ) ),
		static function ( array $brain ): bool {
			$graph = $brain['workflows']['graph'];
			return 'system_task' === $graph['runner'] && '' === $graph['flow_slug'] && '' === $graph['pipeline_slug'];
		},
	),
	'explicit query_sets win over sources'    => array(
		array(
			'source_coverage' => array(
				'source_lanes' => array(
					'github' => array(
						'provider' => 'gh',
						'status'   => 'paused',
					),
				),
				'query_sets'   => array(
					array(
						'slug'   => 'acme-github',
						'source' => 'github',
						'query'  => 'repo:example-org/acme decisions',
					),
				),
			),
		),
		static function ( array $brain ): bool {
			$lane = $brain['source_coverage']['source_lanes']['github'];
			return 'repo:example-org/acme decisions' === $brain['source_coverage']['query_sets']['acme-github']['query']
				&& 'gh' === $lane['provider']
				&& 'paused' === $lane['status'];
		},
	),
	'declared graph terms replace defaults'   => array(
		array(
			'graph_config' => array(
				'entity_types'        => array( 'system' ),
				'relation_predicates' => array( 'depends-on' ),
				'confidence_floor'    => 0.9,
			),
		),
		static function ( array $brain ): bool {
			return array( 'system' ) === array_keys( $brain['graph_config']['entity_types'] )
				&& array( 'depends-on' ) === array_keys( $brain['graph_config']['relation_predicates'] )
				&& 0.9 === $brain['graph_config']['confidence_floor']
				&& true === $brain['graph_config']['decision_graph_profile']['enabled'];
		},
	),
	'unread keys are not normalized'          => array(
		array(
			'safety'             => array( 'scope' => 'single_root' ),
			'product_operations' => array( 'owner' => 'ops' ),
			'output_pages'       => array( 'overview' => array( 'path' => 'acme/overview' ) ),
			'rubric'             => array( 'goal' => 'Cover decisions.' ),
			'seed_pages'         => array( 'acme/overview' ),
			'memory_policy'      => array( 'sections' => array() ),
			'workflows'          => array(
				'generate' => array(
					'source_lane_flows' => array( 'acme-docs-queue' => array( 'source' => 'github' ) ),
					'background'        => array( 'schedule' => 'every_5_minutes' ),
				),
			),
		),
		static function ( array $brain ): bool {
			foreach ( array( 'safety', 'product_operations', 'output_pages', 'rubric', 'seed_pages', 'memory_policy' ) as $key ) {
				if ( array_key_exists( $key, $brain ) ) {
					return false;
				}
			}

			return ! array_key_exists( 'source_lane_flows', $brain['workflows']['generate'] )
				&& ! array_key_exists( 'schedule', $brain['workflows']['generate']['background'] );
		},
	),
);

foreach ( $cases as $name => $case ) {
	list( $patch, $check ) = $case;
	$manifest              = array_replace( $minimal_manifest, $patch );
	$brain                 = intelligence_brain_defaults_normalize( $manifest );
	intelligence_brain_defaults_assert( (bool) $check( $brain ), $name, json_encode( $brain['workflows']['generate'] ?? array() ) );
}

if ( $failures > 0 ) {
	echo "\n{$failures} wiki brain manifest defaults assertion(s) failed.\n";
	exit( 1 );
}

echo "\nAll wiki brain manifest defaults assertions passed.\n";
