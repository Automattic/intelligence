<?php
/**
 * Wiki graph temporal analytics report builder.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Intelligence_Wiki_Graph_Normalizer' ) ) {
	require_once __DIR__ . '/class-intelligence-wiki-graph-normalizer.php';
}

if ( ! class_exists( 'Intelligence_Wiki_Graph_Quality' ) ) {
	require_once __DIR__ . '/class-intelligence-wiki-graph-quality.php';
}

/**
 * Builds ontology-neutral temporal analytics from formatted relation rows.
 */
class Intelligence_Wiki_Graph_Temporal_Analytics {

	/**
	 * Build a root-scoped temporal analytics response.
	 *
	 * @param string           $root Root slug.
	 * @param array<int,array> $relations Formatted relation rows.
	 * @param array<int,array> $warnings Quality warnings.
	 * @param int              $limit Maximum rows for bounded lists.
	 * @param int              $stale_days Stale relation age window.
	 * @return array<string,mixed>
	 */
	public static function build( string $root, array $relations, array $warnings, int $limit, int $stale_days ): array {
		$limit           = max( 1, min( 200, $limit ) );
		$stale_days      = max( 1, $stale_days );
		$recent          = array_slice( $relations, 0, $limit );
		$stale           = array();
		$unverified      = array();
		$providers       = array();
		$confidence_days = array();
		$now             = Intelligence_Wiki_Graph_Normalizer::now();
		$now_ts          = Intelligence_Wiki_Graph_Normalizer::timestamp( $now );
		$cutoff          = ( $now_ts > 0 ? $now_ts : time() ) - ( $stale_days * 86400 );

		foreach ( $relations as $relation ) {
			$updated_at = (string) ( $relation['updated_at'] ?? '' );
			$updated_ts = Intelligence_Wiki_Graph_Normalizer::timestamp( $updated_at );

			if ( $updated_ts > 0 && $updated_ts < $cutoff && count( $stale ) < $limit ) {
				$stale[] = $relation;
			}

			$provenance = (array) ( $relation['provenance'] ?? array() );
			$provider   = trim( (string) ( $provenance['provider'] ?? '' ) );
			$source_id  = trim( (string) ( $provenance['source_id'] ?? '' ) );
			if ( Intelligence_Wiki_Graph_Quality::provenance_is_unverified( $provenance ) && count( $unverified ) < $limit ) {
				$unverified[] = $relation;
			}

			$provider_key = '' === $provider ? 'unknown' : $provider;
			if ( ! isset( $providers[ $provider_key ] ) ) {
				$providers[ $provider_key ] = array(
					'provider'    => $provider_key,
					'count'       => 0,
					'latest_seen' => '',
					'sources'     => array(),
				);
			}
			++$providers[ $provider_key ]['count'];
			if ( '' !== $updated_at && ( '' === $providers[ $provider_key ]['latest_seen'] || strcmp( $updated_at, $providers[ $provider_key ]['latest_seen'] ) > 0 ) ) {
				$providers[ $provider_key ]['latest_seen'] = $updated_at;
			}
			if ( '' !== $source_id ) {
				$providers[ $provider_key ]['sources'][ $source_id ] = true;
			}

			$day = substr( $updated_at, 0, 10 );
			if ( '' === $day ) {
				$day = 'unknown';
			}
			if ( ! isset( $confidence_days[ $day ] ) ) {
				$confidence_days[ $day ] = array(
					'date'           => $day,
					'count'          => 0,
					'confidence_sum' => 0.0,
					'confidence_min' => 1.0,
					'confidence_max' => 0.0,
				);
			}
			$confidence = (float) ( $relation['confidence'] ?? 0 );
			$bucket     = &$confidence_days[ $day ];
			++$bucket['count'];
			$bucket['confidence_sum'] += $confidence;
			$bucket['confidence_min']  = min( $bucket['confidence_min'], $confidence );
			$bucket['confidence_max']  = max( $bucket['confidence_max'], $confidence );
			unset( $bucket );
		}

		foreach ( $confidence_days as &$bucket ) {
			$count                    = max( 1, (int) $bucket['count'] );
			$bucket['confidence_avg'] = round( $bucket['confidence_sum'] / $count, 4 );
			unset( $bucket['confidence_sum'] );
		}
		unset( $bucket );

		krsort( $confidence_days );
		uasort( $providers, static fn( $a, $b ): int => strcmp( (string) $b['latest_seen'], (string) $a['latest_seen'] ) );

		$provider_rows = array();
		foreach ( $providers as $provider ) {
			$provider['source_count'] = count( $provider['sources'] );
			$provider['sources']      = array_keys( $provider['sources'] );
			$provider_rows[]          = $provider;
		}

		return array(
			'success'          => true,
			'root'             => $root,
			'generated_at'     => $now,
			'window'           => array(
				'limit'      => $limit,
				'stale_days' => $stale_days,
			),
			'counts'           => array(
				'relations'  => count( $relations ),
				'stale'      => count( $stale ),
				'unverified' => count( $unverified ),
				'providers'  => count( $provider_rows ),
				'warnings'   => count( $warnings ),
			),
			'recent_relations' => $recent,
			'stale_relations'  => $stale,
			'unverified'       => $unverified,
			'warnings'         => $warnings,
			'confidence'       => array_values( $confidence_days ),
			'providers'        => $provider_rows,
		);
	}
}
