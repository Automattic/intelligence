<?php
/**
 * Wiki brain definition normalizer.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-intelligence-wiki-roots.php';

/**
 * Normalizes raw wiki brain bundle definitions into the runtime registry shape.
 */
class Intelligence_Wiki_Brain_Normalizer {

	/**
	 * Default cap for generated search fetch patches.
	 */
	private const DEFAULT_SEARCH_MAX_ITEMS = 25;

	/**
	 * Normalize one brain definition.
	 *
	 * Bundle-wide defaults (workflows, graph config, backfill windows, source
	 * lanes) are filled in only where the raw definition leaves a value absent,
	 * so explicitly declared keys and slugs always win.
	 *
	 * @param string $root  Root slug.
	 * @param array  $brain Raw definition.
	 * @return array<string,mixed>
	 */
	public static function normalize( string $root, array $brain ): array {
		$root_meta = class_exists( 'Intelligence_Wiki_Roots' ) ? Intelligence_Wiki_Roots::get( $root ) : null;

		$agent = Intelligence_Wiki_Roots::normalize_slug( (string) ( $brain['agent'] ?? '' ) );
		if ( '' === $agent ) {
			$agent = Intelligence_Wiki_Roots::normalize_slug( $root . '-wiki' );
		}
		$slug = Intelligence_Wiki_Roots::normalize_slug( (string) ( $brain['slug'] ?? '' ) );
		if ( '' === $slug ) {
			$slug = $root;
		}

		$coverage   = isset( $brain['source_coverage'] ) && is_array( $brain['source_coverage'] ) ? $brain['source_coverage'] : array();
		$query_sets = self::normalize_query_sets( self::declared_query_sets( $brain ), $root );

		return array(
			'slug'            => $slug,
			'root'            => $root,
			'root_meta'       => $root_meta,
			'agent'           => $agent,
			'display_title'   => trim( (string) ( $brain['display_title'] ?? ( $root_meta['display_title'] ?? $root ) ) ),
			'description'     => trim( (string) ( $brain['description'] ?? '' ) ),
			'bundle_version'  => trim( (string) ( $brain['bundle_version'] ?? '' ) ),
			'graph_config'    => self::normalize_graph_config(
				self::merge_defaults( self::default_graph_config(), isset( $brain['graph_config'] ) && is_array( $brain['graph_config'] ) ? $brain['graph_config'] : array() )
			),
			'workflows'       => self::normalize_workflows( self::workflows_with_defaults( isset( $brain['workflows'] ) && is_array( $brain['workflows'] ) ? $brain['workflows'] : array(), $root ), $root ),
			'source_coverage' => array(
				'topics'       => self::normalize_topics( (array) ( $coverage['topics'] ?? array() ) ),
				'source_lanes' => self::source_lanes_with_inferred( self::normalize_source_lanes( (array) ( $coverage['source_lanes'] ?? array() ) ), $query_sets ),
				'query_sets'   => $query_sets,
			),
		);
	}

	/**
	 * Default workflow families for a brain root.
	 *
	 * @param string $root Brain root slug.
	 * @return array<string,array<string,mixed>>
	 */
	public static function default_workflows( string $root ): array {
		return array(
			'generate' => array(
				'mode'          => 'generate',
				'runner'        => 'pipeline',
				'status'        => 'active',
				'pipeline_slug' => $root . '-history',
				'background'    => array(
					'refill' => array(
						'enabled'          => true,
						'limit'            => 8,
						'stale_after_days' => 14,
						'progress_scope'   => 'wiki_brain_refill:' . $root,
					),
				),
			),
			'maintain' => array(
				'mode'   => 'maintain',
				'task'   => 'wiki_maintain',
				'runner' => 'system_task',
				'status' => 'active',
			),
			'graph'    => array(
				'mode'          => 'graph',
				'task'          => 'wiki_graph_extract',
				'runner'        => 'pipeline',
				'status'        => 'active',
				'pipeline_slug' => $root . '-graph',
				'flow_slug'     => $root . '-graph-queue',
				'params'        => array( 'limit' => 5 ),
			),
			'refresh'  => array(
				'mode'   => 'refresh',
				'status' => 'planned',
			),
			'indexes'  => array(
				'mode'   => 'indexes',
				'status' => 'planned',
			),
			'audit'    => array(
				'mode'   => 'audit',
				'status' => 'planned',
			),
		);
	}

	/**
	 * Default generate flow slug, used only when no generate flow is declared.
	 *
	 * @param string $root Brain root slug.
	 */
	public static function default_generate_flow_slug( string $root ): string {
		return $root . '-history-queue';
	}

	/**
	 * Default query-set backfill window contract (only `since` is required).
	 *
	 * @return array<string,string>
	 */
	public static function default_backfill(): array {
		return array(
			'until'     => 'today',
			'interval'  => 'month',
			'direction' => 'newest-first',
		);
	}

	/**
	 * Standard decision-graph configuration shared by wiki brains.
	 *
	 * @return array<string,mixed>
	 */
	public static function default_graph_config(): array {
		return array(
			'enabled'                => true,
			'confidence_floor'       => 0.75,
			'entity_types'           => array(
				'decision' => array(
					'label'       => 'Decision',
					'description' => 'A recorded choice, ruling, or agreed direction.',
				),
				'proposal' => array(
					'label'       => 'Proposal',
					'description' => 'A suggested change or plan that has not been decided.',
				),
				'project'  => array(
					'label'       => 'Project',
					'description' => 'A named initiative, product, or body of work.',
				),
				'system'   => array(
					'label'       => 'System',
					'description' => 'A codebase, service, component, or API.',
				),
				'person'   => array(
					'label'       => 'Person',
					'description' => 'An individual contributor or decision maker.',
				),
				'team'     => array(
					'label'       => 'Team',
					'description' => 'A group, team, or organization.',
				),
				'incident' => array(
					'label'       => 'Incident',
					'description' => 'An outage, regression, or notable failure.',
				),
				'release'  => array(
					'label'       => 'Release',
					'description' => 'A shipped version or launch milestone.',
				),
			),
			'relation_predicates'    => array(
				'decided-by'     => array(
					'label'                 => 'Decided by',
					'description'           => 'The person or team that made a decision.',
					'allowed_subject_types' => array( 'decision' ),
					'allowed_object_types'  => array( 'person', 'team' ),
				),
				'proposed-by'    => array(
					'label'                 => 'Proposed by',
					'description'           => 'The person or team that proposed a change.',
					'allowed_subject_types' => array( 'proposal' ),
					'allowed_object_types'  => array( 'person', 'team' ),
				),
				'supersedes'     => array(
					'label'                 => 'Supersedes',
					'description'           => 'A decision that replaces an earlier decision.',
					'allowed_subject_types' => array( 'decision' ),
					'allowed_object_types'  => array( 'decision' ),
				),
				'aligns-with'    => array(
					'label'       => 'Aligns with',
					'description' => 'Source-backed agreement between a decision or proposal and another entity.',
				),
				'conflicts-with' => array(
					'label'       => 'Conflicts with',
					'description' => 'Source-backed tension between a decision or proposal and another entity.',
				),
				'affects'        => array(
					'label'       => 'Affects',
					'description' => 'A decision, incident, or release that changes a project or system.',
				),
				'depends-on'     => array(
					'label'       => 'Depends on',
					'description' => 'An explicit dependency between projects or systems.',
				),
				'owned-by'       => array(
					'label'                => 'Owned by',
					'description'          => 'The person or team responsible for a project or system.',
					'allowed_object_types' => array( 'person', 'team' ),
				),
			),
			'extraction_policy'      => array(
				'relation_metadata' => array(
					'alignment_values'             => array( 'green', 'amber', 'red' ),
					'required_for_alignment_edges' => array( 'alignment', 'detail', 'occurred_at' ),
				),
			),
			'decision_graph_profile' => array(
				'enabled' => true,
				'profile' => 'decision-alignment',
				'scope'   => 'same_root',
			),
		);
	}

	/**
	 * Merge raw values over defaults.
	 *
	 * Associative arrays merge recursively; lists and scalars from the raw side
	 * replace the default wholesale, so a declared list never inherits default
	 * entries by index.
	 *
	 * @param array $defaults Default values.
	 * @param array $raw      Raw declared values.
	 * @return array<mixed>
	 */
	public static function merge_defaults( array $defaults, array $raw ): array {
		foreach ( $raw as $key => $value ) {
			if ( is_array( $value ) && isset( $defaults[ $key ] ) && is_array( $defaults[ $key ] ) && ! self::is_list( $value ) && ! self::is_list( $defaults[ $key ] ) ) {
				$defaults[ $key ] = self::merge_defaults( $defaults[ $key ], $value );
				continue;
			}

			$defaults[ $key ] = $value;
		}

		return $defaults;
	}

	/**
	 * Whether an array is a list (including the empty array).
	 *
	 * @param array $value Candidate array.
	 */
	private static function is_list( array $value ): bool {
		return array() === $value || array_keys( $value ) === range( 0, count( $value ) - 1 );
	}

	/**
	 * Fill default workflow families under the raw workflow declarations.
	 *
	 * @param array  $workflows Raw workflow declarations.
	 * @param string $root      Brain root slug.
	 * @return array<string,array<string,mixed>>
	 */
	private static function workflows_with_defaults( array $workflows, string $root ): array {
		$raw = array();
		foreach ( $workflows as $key => $workflow ) {
			if ( ! is_array( $workflow ) ) {
				continue;
			}

			$mode = Intelligence_Wiki_Roots::normalize_slug( (string) ( $workflow['mode'] ?? $key ) );
			if ( '' !== $mode ) {
				$raw[ $mode ] = $workflow;
			}
		}

		$merged = array();
		foreach ( self::default_workflows( $root ) as $mode => $defaults ) {
			$declared = $raw[ $mode ] ?? array();
			unset( $raw[ $mode ] );

			if ( 'generate' === $mode && self::declares_generate_flow( $declared ) ) {
				$defaults['flow_slug'] = '';
			} elseif ( 'generate' === $mode ) {
				$defaults['flow_slug'] = self::default_generate_flow_slug( $root );
			}

			if ( 'graph' === $mode && 'system_task' === str_replace( '-', '_', (string) ( $declared['runner'] ?? '' ) ) ) {
				unset( $defaults['flow_slug'], $defaults['pipeline_slug'] );
			}

			$merged[ $mode ] = self::merge_defaults( $defaults, $declared );
		}

		foreach ( $raw as $mode => $workflow ) {
			$merged[ $mode ] = $workflow;
		}

		return $merged;
	}

	/**
	 * Whether a raw generate workflow already declares its flow target(s).
	 *
	 * @param array $workflow Raw generate workflow.
	 */
	private static function declares_generate_flow( array $workflow ): bool {
		return '' !== trim( (string) ( $workflow['flow_slug'] ?? '' ) )
			|| '' !== trim( (string) ( $workflow['flow_name'] ?? '' ) )
			|| ! empty( $workflow['flow_generation']['flows'] );
	}

	/**
	 * Return raw query sets, with `sources` shorthand entries first so explicit
	 * `source_coverage.query_sets` entries win on slug collisions.
	 *
	 * @param array $brain Raw brain definition.
	 * @return array<int|string,mixed>
	 */
	private static function declared_query_sets( array $brain ): array {
		$sources    = isset( $brain['sources'] ) && is_array( $brain['sources'] ) ? $brain['sources'] : array();
		$query_sets = isset( $brain['source_coverage']['query_sets'] ) && is_array( $brain['source_coverage']['query_sets'] ) ? $brain['source_coverage']['query_sets'] : array();

		$declared = array();
		foreach ( array( $sources, $query_sets ) as $group ) {
			foreach ( $group as $key => $query_set ) {
				if ( ! is_array( $query_set ) ) {
					continue;
				}
				if ( ! isset( $query_set['slug'] ) && is_string( $key ) ) {
					$query_set['slug'] = $key;
				}
				$declared[] = $query_set;
			}
		}

		return $declared;
	}

	/**
	 * Add source lanes inferred from query-set source profiles when not declared.
	 *
	 * @param array<string,array> $source_lanes Normalized declared lanes.
	 * @param array<string,array> $query_sets   Normalized query sets.
	 * @return array<string,array>
	 */
	private static function source_lanes_with_inferred( array $source_lanes, array $query_sets ): array {
		$inferred = array();
		foreach ( $query_sets as $query_set ) {
			$source  = (string) ( $query_set['source'] ?? '' );
			$profile = (string) ( $query_set['source_profile'] ?? '' );
			if ( '' === $source || '' === $profile || isset( $source_lanes[ $source ] ) || isset( $inferred[ $source ] ) ) {
				continue;
			}

			$inferred[ $source ] = array( 'source_profile' => $profile );
		}

		ksort( $inferred, SORT_STRING );

		return array_merge( $source_lanes, self::normalize_source_lanes( $inferred ) );
	}

	/**
	 * Default query-set source slug: the provider namespace of its source profile.
	 *
	 * @param string $source_profile Normalized source profile ID (e.g. `github.search-issues`).
	 */
	private static function source_from_profile( string $source_profile ): string {
		if ( '' === $source_profile ) {
			return '';
		}

		$parts = explode( '.', $source_profile );
		return Intelligence_Wiki_Roots::normalize_slug( (string) $parts[0] );
	}

	/**
	 * Normalize graph extraction configuration for a brain.
	 *
	 * @param array $graph_config Raw graph configuration.
	 * @return array<string,mixed>
	 */
	private static function normalize_graph_config( array $graph_config ): array {
		$entity_types        = self::normalize_graph_terms( (array) ( $graph_config['entity_types'] ?? array() ) );
		$relation_predicates = self::normalize_graph_terms( (array) ( $graph_config['relation_predicates'] ?? array() ) );
		$enabled             = ! empty( $graph_config['enabled'] );
		$confidence_floor    = is_numeric( $graph_config['confidence_floor'] ?? null ) ? (float) $graph_config['confidence_floor'] : 0.7;
		$confidence_floor    = max( 0.0, min( 1.0, $confidence_floor ) );
		$extraction_policy   = self::normalize_graph_policy( (array) ( $graph_config['extraction_policy'] ?? array() ) );
		$write_policy        = self::normalize_graph_policy( (array) ( $graph_config['write_policy'] ?? array() ) );

		$extraction_state = str_replace( '-', '_', Intelligence_Wiki_Roots::normalize_slug( (string) ( $graph_config['extraction_state'] ?? $graph_config['state'] ?? '' ) ) );
		if ( ! in_array( $extraction_state, array( 'not_configured', 'configured', 'disabled', 'planned' ), true ) ) {
			$extraction_state = $enabled && ! empty( $entity_types ) && ! empty( $relation_predicates ) ? 'configured' : 'not_configured';
		}

		return array(
			'enabled'                => $enabled,
			'entity_types'           => $entity_types,
			'relation_predicates'    => $relation_predicates,
			'confidence_floor'       => $confidence_floor,
			'extraction_policy'      => $extraction_policy,
			'write_policy'           => $write_policy,
			'decision_graph_profile' => self::normalize_decision_graph_profile( (array) ( $graph_config['decision_graph_profile'] ?? array() ) ),
			'extraction_prompt'      => trim( (string) ( $graph_config['extraction_prompt'] ?? '' ) ),
			'rubric'                 => trim( (string) ( $graph_config['rubric'] ?? '' ) ),
			'extraction_state'       => $extraction_state,
		);
	}

	/**
	 * Normalize generic graph policy metadata.
	 *
	 * @param array $policy Raw graph policy metadata.
	 * @return array<string,mixed>
	 */
	private static function normalize_graph_policy( array $policy ): array {
		$mode = str_replace( '-', '_', Intelligence_Wiki_Roots::normalize_slug( (string) ( $policy['mode'] ?? '' ) ) );
		if ( ! in_array( $mode, array( 'manual_review', 'auto_with_exceptions' ), true ) ) {
			$mode = '';
		}

		$normalized = array(
			'mode'                => $mode,
			'requires_fixture'    => array_key_exists( 'requires_fixture', $policy ) ? (bool) $policy['requires_fixture'] : true,
			'requires_provenance' => array_key_exists( 'requires_provenance', $policy ) ? (bool) $policy['requires_provenance'] : true,
			'review_required'     => array_key_exists( 'review_required', $policy ) ? (bool) $policy['review_required'] : true,
			'max_pages'           => max( 1, min( 100, (int) ( $policy['max_pages'] ?? 10 ) ) ),
		);

		$allowed_providers = array();
		foreach ( (array) ( $policy['allowed_providers'] ?? array() ) as $provider ) {
			$provider = Intelligence_Wiki_Roots::normalize_slug( (string) $provider );
			if ( '' !== $provider ) {
				$allowed_providers[] = $provider;
			}
		}
		$normalized['allowed_providers'] = array_values( array_unique( $allowed_providers ) );

		$focus_terms = array();
		foreach ( (array) ( $policy['focus_terms'] ?? array() ) as $term ) {
			$term = trim( strtolower( (string) $term ) );
			if ( '' !== $term ) {
				$focus_terms[] = $term;
			}
		}
		$normalized['focus_terms']       = array_values( array_unique( $focus_terms ) );
		$normalized['relation_metadata'] = self::normalize_graph_relation_metadata( (array) ( $policy['relation_metadata'] ?? array() ) );

		// Review exceptions consumed by Intelligence_Wiki_Graph_Write_Policy.
		$risky_predicates = array();
		foreach ( (array) ( $policy['risky_predicates'] ?? array() ) as $predicate ) {
			$predicate = self::normalize_graph_policy_predicate( (string) $predicate );
			if ( '' !== $predicate ) {
				$risky_predicates[] = $predicate;
			}
		}
		if ( ! empty( $risky_predicates ) ) {
			$normalized['risky_predicates'] = array_values( array_unique( $risky_predicates ) );
		}

		if ( is_numeric( $policy['default_confidence_threshold'] ?? null ) ) {
			$normalized['default_confidence_threshold'] = self::normalize_graph_policy_threshold( $policy['default_confidence_threshold'] );
		}

		foreach ( array( 'confidence_thresholds', 'source_confidence_thresholds' ) as $key ) {
			$map = array();
			foreach ( (array) ( $policy[ $key ] ?? array() ) as $name => $threshold ) {
				$name = 'confidence_thresholds' === $key ? self::normalize_graph_policy_predicate( (string) $name ) : sanitize_title( (string) $name );
				if ( '' !== $name && is_numeric( $threshold ) ) {
					$map[ $name ] = self::normalize_graph_policy_threshold( $threshold );
				}
			}
			if ( ! empty( $map ) ) {
				$normalized[ $key ] = $map;
			}
		}

		// Auto-write without any configured review exception falls back to review.
		if ( 'auto_with_exceptions' === $mode ) {
			$has_exceptions = false;
			foreach ( array( 'risky_predicates', 'default_confidence_threshold', 'confidence_thresholds', 'source_confidence_thresholds' ) as $key ) {
				$has_exceptions = $has_exceptions || array_key_exists( $key, $normalized );
			}
			if ( ! $has_exceptions ) {
				$normalized['mode'] = 'manual_review';
			}
		}

		return $normalized;
	}

	/**
	 * Normalize a graph write-policy predicate key the way the write policy reads it.
	 *
	 * @param string $predicate Raw predicate.
	 */
	private static function normalize_graph_policy_predicate( string $predicate ): string {
		return sanitize_title( str_replace( '_', '-', trim( $predicate ) ) );
	}

	/**
	 * Clamp a graph write-policy confidence threshold to 0-1.
	 *
	 * @param mixed $threshold Raw threshold.
	 */
	private static function normalize_graph_policy_threshold( $threshold ): float {
		return max( 0.0, min( 1.0, (float) $threshold ) );
	}

	/**
	 * Normalize optional decision-graph profile metadata for graph automation.
	 *
	 * @param array $profile Raw decision graph profile.
	 * @return array<string,mixed>
	 */
	private static function normalize_decision_graph_profile( array $profile ): array {
		$normalized = array(
			'enabled'     => ! empty( $profile['enabled'] ),
			'profile'     => Intelligence_Wiki_Roots::normalize_slug( (string) ( $profile['profile'] ?? '' ) ),
			'scope'       => self::normalize_graph_metadata_token( (string) ( $profile['scope'] ?? '' ) ),
			'description' => trim( (string) ( $profile['description'] ?? '' ) ),
		);

		if ( '' === $normalized['scope'] && $normalized['enabled'] ) {
			$normalized['scope'] = 'same_root';
		}

		return $normalized;
	}

	/**
	 * Normalize optional graph relation metadata policy.
	 *
	 * @param array $metadata Raw relation metadata policy.
	 * @return array<string,mixed>
	 */
	private static function normalize_graph_relation_metadata( array $metadata ): array {
		$alignment_values = array();
		foreach ( (array) ( $metadata['alignment_values'] ?? array() ) as $value ) {
			$value = Intelligence_Wiki_Roots::normalize_slug( (string) $value );
			if ( '' !== $value ) {
				$alignment_values[ $value ] = $value;
			}
		}

		$required_for_alignment_edges = array();
		foreach ( (array) ( $metadata['required_for_alignment_edges'] ?? array() ) as $field ) {
			$field = self::normalize_graph_metadata_token( (string) $field );
			if ( '' !== $field ) {
				$required_for_alignment_edges[ $field ] = $field;
			}
		}

		return array(
			'alignment_values'             => array_values( $alignment_values ),
			'required_for_alignment_edges' => array_values( $required_for_alignment_edges ),
		);
	}

	/**
	 * Normalize small graph metadata tokens while preserving underscores.
	 *
	 * @param string $value Raw token.
	 */
	private static function normalize_graph_metadata_token( string $value ): string {
		$value = strtolower( trim( $value ) );
		$value = preg_replace( '/[^a-z0-9_-]+/', '-', $value );

		return is_string( $value ) ? trim( $value, '-' ) : '';
	}

	/**
	 * Normalize graph entity type or relation predicate definitions.
	 *
	 * @param array $terms Raw graph terms.
	 * @return array<string,array>
	 */
	private static function normalize_graph_terms( array $terms ): array {
		$normalized = array();
		foreach ( $terms as $key => $term ) {
			$term = is_array( $term ) ? $term : array( 'slug' => (string) $term );
			$slug = Intelligence_Wiki_Roots::normalize_slug( (string) ( $term['slug'] ?? $key ) );
			if ( '' === $slug ) {
				continue;
			}

			$normalized[ $slug ] = array(
				'slug'        => $slug,
				'label'       => trim( (string) ( $term['label'] ?? ucfirst( str_replace( '-', ' ', $slug ) ) ) ),
				'description' => trim( (string) ( $term['description'] ?? '' ) ),
			);

			foreach ( array( 'allowed_subject_types', 'allowed_object_types' ) as $type_key ) {
				$types = array();
				foreach ( (array) ( $term[ $type_key ] ?? array() ) as $type ) {
					$type = Intelligence_Wiki_Roots::normalize_slug( (string) $type );
					if ( '' !== $type ) {
						$types[] = $type;
					}
				}

				if ( ! empty( $types ) ) {
					$normalized[ $slug ][ $type_key ] = array_values( array_unique( $types ) );
				}
			}

			foreach ( array( 'aliases', 'redundant_id_prefixes' ) as $string_list_key ) {
				$values = self::normalize_graph_string_list( (array) ( $term[ $string_list_key ] ?? array() ) );
				if ( ! empty( $values ) ) {
					$normalized[ $slug ][ $string_list_key ] = $values;
				}
			}

			$evidence_rules = self::normalize_graph_evidence_rules( (array) ( $term['evidence_rules'] ?? array() ) );
			if ( ! empty( $evidence_rules ) ) {
				$normalized[ $slug ]['evidence_rules'] = $evidence_rules;
			}
		}

		return $normalized;
	}

	/**
	 * Normalize bundle-declared graph term string lists without losing meaning.
	 *
	 * @param array $values Raw values.
	 * @return array<int,string>
	 */
	private static function normalize_graph_string_list( array $values ): array {
		$normalized = array();
		foreach ( $values as $value ) {
			$value = Intelligence_Wiki_Roots::normalize_slug( (string) $value );
			if ( '' !== $value ) {
				$normalized[ $value ] = $value;
			}
		}

		return array_values( $normalized );
	}

	/**
	 * Normalize bundle-declared evidence review rules for graph predicates.
	 *
	 * @param array $rules Raw evidence rules.
	 * @return array<int,array<string,mixed>>
	 */
	private static function normalize_graph_evidence_rules( array $rules ): array {
		$normalized = array();
		foreach ( $rules as $rule ) {
			if ( ! is_array( $rule ) ) {
				continue;
			}

			$effect = Intelligence_Wiki_Roots::normalize_slug( (string) ( $rule['effect'] ?? 'warn' ) );
			if ( ! in_array( $effect, array( 'warn', 'reject' ), true ) ) {
				$effect = 'warn';
			}

			$entry = array(
				'effect'  => $effect,
				'message' => trim( (string) ( $rule['message'] ?? 'Predicate evidence requires review.' ) ),
			);

			foreach ( array( 'match_any', 'unless_match_any' ) as $pattern_key ) {
				$patterns = array_values( array_filter( array_map( 'strval', (array) ( $rule[ $pattern_key ] ?? array() ) ) ) );
				if ( ! empty( $patterns ) ) {
					$entry[ $pattern_key ] = $patterns;
				}
			}

			if ( ! empty( $entry['match_any'] ) || ! empty( $entry['unless_match_any'] ) ) {
				$normalized[] = $entry;
			}
		}

		return $normalized;
	}

	/**
	 * Normalize workflow mode definitions.
	 *
	 * @param array $workflows Raw workflow definitions.
	 * @return array<string,array>
	 */
	private static function normalize_workflows( array $workflows, string $root ): array {
		$normalized = array();
		foreach ( $workflows as $key => $workflow ) {
			if ( ! is_array( $workflow ) ) {
				continue;
			}
			$mode = Intelligence_Wiki_Roots::normalize_slug( (string) ( $workflow['mode'] ?? $key ) );
			if ( '' === $mode ) {
				continue;
			}

			$task       = trim( (string) ( $workflow['task'] ?? '' ) );
			$runner     = str_replace(
				'-',
				'_',
				Intelligence_Wiki_Roots::normalize_slug( (string) ( $workflow['runner'] ?? ( '' !== $task ? 'system_task' : 'pipeline' ) ) )
			);
			$params     = self::normalize_workflow_params( (array) ( $workflow['params'] ?? array() ), $root, $task );
			$safety     = self::normalize_workflow_safety( (array) ( $workflow['safety'] ?? array() ), $task );
			$background = self::normalize_workflow_background( (array) ( $workflow['background'] ?? array() ), $root, $task, $params, $runner );

			$normalized[ $mode ] = array(
				'mode'            => $mode,
				'label'           => trim( (string) ( $workflow['label'] ?? ucfirst( str_replace( '-', ' ', $mode ) ) ) ),
				'description'     => trim( (string) ( $workflow['description'] ?? '' ) ),
				'task'            => $task,
				'runner'          => $runner,
				'params'          => $params,
				'safety'          => $safety,
				'background'      => $background,
				'flow_slug'       => trim( (string) ( $workflow['flow_slug'] ?? '' ) ),
				'flow_name'       => trim( (string) ( $workflow['flow_name'] ?? '' ) ),
				'pipeline_slug'   => trim( (string) ( $workflow['pipeline_slug'] ?? '' ) ),
				'pipeline_name'   => trim( (string) ( $workflow['pipeline_name'] ?? '' ) ),
				'status'          => trim( (string) ( $workflow['status'] ?? 'planned' ) ),
				'flow_generation' => self::normalize_flow_generation( isset( $workflow['flow_generation'] ) && is_array( $workflow['flow_generation'] ) ? $workflow['flow_generation'] : array() ),
			);
		}

		return $normalized;
	}

	/**
	 * Normalize generated flow declarations without provider-specific semantics.
	 *
	 * @param array $flow_generation Raw flow generation config.
	 * @return array<string,mixed>
	 */
	private static function normalize_flow_generation( array $flow_generation ): array {
		$normalized = self::normalize_metadata_map( $flow_generation );
		if ( isset( $flow_generation['flows'] ) && is_array( $flow_generation['flows'] ) ) {
			$normalized['flows'] = self::normalize_flow_declarations( $flow_generation['flows'] );
		}

		return $normalized;
	}

	/**
	 * Normalize generated flow declaration maps.
	 *
	 * @param array $flows Raw declaration map.
	 * @return array<string,array<string,mixed>>
	 */
	private static function normalize_flow_declarations( array $flows ): array {
		$normalized = array();
		foreach ( $flows as $key => $flow ) {
			if ( ! is_array( $flow ) ) {
				continue;
			}

			$slug = Intelligence_Wiki_Roots::normalize_slug( (string) ( $flow['flow_slug'] ?? $flow['slug'] ?? $key ) );
			if ( '' === $slug ) {
				continue;
			}

			$flow['flow_slug']   = $slug;
			$normalized[ $slug ] = self::normalize_metadata_map( $flow );
		}

		ksort( $normalized, SORT_STRING );

		return $normalized;
	}

	/**
	 * Normalize workflow task params and enforce wiki_maintain root scope defaults.
	 *
	 * @param array  $params Raw workflow params.
	 * @param string $root   Brain root slug.
	 * @param string $task   Workflow system task slug.
	 * @return array<string,mixed>
	 */
	private static function normalize_workflow_params( array $params, string $root, string $task ): array {
		$normalized = array();
		foreach ( $params as $key => $value ) {
			$key = Intelligence_Wiki_Roots::normalize_slug( (string) $key );
			if ( '' === $key ) {
				continue;
			}

			$normalized[ str_replace( '-', '_', $key ) ] = $value;
		}

		if ( 'wiki_maintain' === $task ) {
			$normalized['root_path'] = Intelligence_Wiki_Roots::normalize_slug( (string) ( $normalized['root_path'] ?? $root ) );
			if ( '' === $normalized['root_path'] ) {
				$normalized['root_path'] = $root;
			}

			$normalized['dry_run']                = array_key_exists( 'dry_run', $normalized ) ? (bool) $normalized['dry_run'] : true;
			$normalized['stage_pending_actions']  = array_key_exists( 'stage_pending_actions', $normalized ) ? (bool) $normalized['stage_pending_actions'] : true;
			$normalized['background']             = array_key_exists( 'background', $normalized ) ? (bool) $normalized['background'] : true;
			$normalized['brain_root']             = Intelligence_Wiki_Roots::normalize_slug( (string) ( $normalized['brain_root'] ?? $root ) );
			$normalized['processed_flow_step_id'] = trim( (string) ( $normalized['processed_flow_step_id'] ?? 'wiki_maintain:' . $root ) );
			$normalized['processed_max_age_days'] = max( 1, (int) ( $normalized['processed_max_age_days'] ?? 30 ) );
			$normalized['review_limit']           = max( 1, min( 500, (int) ( $normalized['review_limit'] ?? 100 ) ) );
		}

		if ( 'wiki_graph_extract' === $task ) {
			$normalized['root']             = Intelligence_Wiki_Roots::normalize_slug( (string) ( $normalized['root'] ?? $root ) );
			$normalized['dry_run']          = array_key_exists( 'dry_run', $normalized ) ? (bool) $normalized['dry_run'] : true;
			$normalized['auto_write']       = array_key_exists( 'auto_write', $normalized ) ? (bool) $normalized['auto_write'] : false;
			$normalized['stage_exceptions'] = array_key_exists( 'stage_exceptions', $normalized ) ? (bool) $normalized['stage_exceptions'] : true;
		}

		return $normalized;
	}

	/**
	 * Normalize background scheduling/progress metadata for a workflow mode.
	 *
	 * @param array  $background Raw background metadata.
	 * @param string $root       Brain root slug.
	 * @param string $task       Workflow system task slug.
	 * @param array  $params     Normalized workflow params.
	 * @param string $runner     Normalized workflow runner.
	 * @return array<string,mixed>
	 */
	private static function normalize_workflow_background( array $background, string $root, string $task, array $params, string $runner ): array {
		if ( 'wiki_graph_extract' === $task ) {
			$schedule = str_replace( '-', '_', Intelligence_Wiki_Roots::normalize_slug( (string) ( $background['schedule'] ?? $background['interval'] ?? 'after_generation_or_maintenance' ) ) );
			if ( '' === $schedule ) {
				$schedule = 'after_generation_or_maintenance';
			}

			return array(
				'enabled'                     => array_key_exists( 'enabled', $background ) ? (bool) $background['enabled'] : true,
				'schedule'                    => $schedule,
				'runner'                      => $runner,
				'task'                        => 'wiki_graph_extract',
				'root'                        => (string) ( $params['root'] ?? $root ),
				'dry_run_by_default'          => ! empty( $params['dry_run'] ),
				'auto_write_by_default'       => ! empty( $params['auto_write'] ),
				'stage_exceptions_by_default' => ! empty( $params['stage_exceptions'] ),
				'reorganizes_wiki_structure'  => false,
			);
		}

		if ( 'wiki_maintain' !== $task ) {
			$refill         = isset( $background['refill'] ) && is_array( $background['refill'] ) ? $background['refill'] : array();
			$refill_enabled = array_key_exists( 'enabled', $refill ) ? (bool) $refill['enabled'] : false;
			$progress_scope = trim( (string) ( $refill['progress_scope'] ?? 'wiki_brain_refill:' . $root ) );

			return array(
				'enabled'                     => array_key_exists( 'enabled', $background ) ? (bool) $background['enabled'] : false,
				'runner'                      => '' === $task ? 'pipeline' : 'system_task',
				'refill'                      => array(
					'enabled'          => $refill_enabled,
					'limit'            => max( 1, min( 25, (int) ( $refill['limit'] ?? 3 ) ) ),
					'stale_after_days' => max( 0, min( 365, (int) ( $refill['stale_after_days'] ?? 0 ) ) ),
					'min_queue_depth'  => max( 0, (int) ( $refill['min_queue_depth'] ?? 0 ) ),
					'progress_scope'   => $progress_scope,
				),
				'processed_items'             => array(
					'enabled'      => $refill_enabled,
					'flow_step_id' => $progress_scope,
					'source_type'  => 'intelligence_brain_refill',
				),
				'generates_source_wiki_pages' => '' === $task && $refill_enabled,
				'writes_graph_facts'          => false,
			);
		}

		$schedule = str_replace( '-', '_', Intelligence_Wiki_Roots::normalize_slug( (string) ( $background['schedule'] ?? $background['interval'] ?? 'daily' ) ) );
		if ( '' === $schedule ) {
			$schedule = 'daily';
		}

		return array(
			'enabled'                     => array_key_exists( 'enabled', $background ) ? (bool) $background['enabled'] : true,
			'schedule'                    => $schedule,
			'runner'                      => 'system_task',
			'task'                        => 'wiki_maintain',
			'root_path'                   => (string) ( $params['root_path'] ?? $root ),
			'processed_items'             => array(
				'enabled'      => true,
				'flow_step_id' => (string) ( $params['processed_flow_step_id'] ?? 'wiki_maintain:' . $root ),
				'source_type'  => 'wiki_maintain',
				'max_age_days' => (int) ( $params['processed_max_age_days'] ?? 30 ),
				'review_limit' => (int) ( $params['review_limit'] ?? 100 ),
			),
			'pending_actions'             => array(
				'stage_by_default' => ! empty( $params['stage_pending_actions'] ),
				'kind'             => 'wiki_maintain_mutation',
			),
			'generates_source_wiki_pages' => false,
			'writes_graph_facts'          => false,
		);
	}

	/**
	 * Normalize topic/source matrix definitions.
	 *
	 * @param array $topics Raw topic definitions.
	 * @return array<string,array>
	 */
	private static function normalize_topics( array $topics ): array {
		$normalized = array();
		foreach ( $topics as $key => $topic ) {
			if ( ! is_array( $topic ) ) {
				continue;
			}

			$slug = Intelligence_Wiki_Roots::normalize_slug( (string) ( $topic['slug'] ?? $key ) );
			if ( '' === $slug ) {
				continue;
			}

			$sources = array();
			foreach ( (array) ( $topic['sources'] ?? array() ) as $source ) {
				$source = Intelligence_Wiki_Roots::normalize_slug( (string) $source );
				if ( '' !== $source ) {
					$sources[] = $source;
				}
			}

			$normalized[ $slug ] = array(
				'slug'        => $slug,
				'label'       => trim( (string) ( $topic['label'] ?? ucfirst( str_replace( '-', ' ', $slug ) ) ) ),
				'description' => trim( (string) ( $topic['description'] ?? '' ) ),
				'sources'     => array_values( array_unique( $sources ) ),
				'priority'    => max( 0, min( 100, (int) ( $topic['priority'] ?? 50 ) ) ),
			);
		}

		uasort(
			$normalized,
			static function ( array $a, array $b ): int {
				$priority = $b['priority'] <=> $a['priority'];
				return 0 !== $priority ? $priority : strcmp( $a['slug'], $b['slug'] );
			}
		);

		return $normalized;
	}

	/**
	 * Normalize workflow safety metadata.
	 *
	 * @param array  $safety Raw workflow safety metadata.
	 * @param string $task   Workflow system task slug.
	 * @return array<string,string>
	 */
	private static function normalize_workflow_safety( array $safety, string $task ): array {
		$normalized = array();
		foreach ( $safety as $key => $value ) {
			$key = Intelligence_Wiki_Roots::normalize_slug( (string) $key );
			if ( '' === $key ) {
				continue;
			}

			$normalized[ str_replace( '-', '_', $key ) ] = trim( (string) $value );
		}

		if ( 'wiki_maintain' === $task ) {
			$normalized = array_merge(
				array(
					'scope'             => 'single_root',
					'default'           => 'dry_run',
					'mutation_approval' => 'pending_action',
					'structural_stubs'  => 'manual_review',
					'disposable_verify' => 'required_before_domain_apply',
					'generation'        => 'not_allowed',
					'graph_writes'      => 'not_allowed',
				),
				$normalized
			);
		}

		if ( 'wiki_graph_extract' === $task ) {
			$normalized = array_merge(
				array(
					'scope'          => 'single_root',
					'default'        => 'dry_run',
					'auto_write'     => 'operator_enabled_only',
					'exceptions'     => 'pending_action',
					'wiki_structure' => 'not_allowed',
				),
				$normalized
			);
		}

		return $normalized;
	}

	/**
	 * Normalize source lane definitions.
	 *
	 * @param array $source_lanes Raw source lane definitions.
	 * @return array<string,array>
	 */
	private static function normalize_source_lanes( array $source_lanes ): array {
		$normalized = array();
		foreach ( $source_lanes as $key => $source_lane ) {
			if ( ! is_array( $source_lane ) ) {
				continue;
			}

			$slug = Intelligence_Wiki_Roots::normalize_slug( (string) ( $source_lane['slug'] ?? $key ) );
			if ( '' === $slug ) {
				continue;
			}

			$status = Intelligence_Wiki_Roots::normalize_slug( (string) ( $source_lane['status'] ?? 'active' ) );
			if ( ! in_array( $status, array( 'active', 'planned', 'paused', 'retired' ), true ) ) {
				$status = 'active';
			}

			$normalized[ $slug ] = array(
				'slug'           => $slug,
				'label'          => trim( (string) ( $source_lane['label'] ?? ucfirst( str_replace( '-', ' ', $slug ) ) ) ),
				'provider'       => Intelligence_Wiki_Roots::normalize_slug( (string) ( $source_lane['provider'] ?? $slug ) ),
				'status'         => $status,
				'description'    => trim( (string) ( $source_lane['description'] ?? '' ) ),
				'source_profile' => self::normalize_profile_slug( (string) ( $source_lane['source_profile'] ?? '' ) ),
				'mcp_server'     => Intelligence_Wiki_Roots::normalize_slug( (string) self::first_non_empty( $source_lane, array( 'mcp_server', 'server_key', 'context_server', 'context_server_key' ) ) ),
				'capabilities'   => self::normalize_metadata_map( isset( $source_lane['capabilities'] ) && is_array( $source_lane['capabilities'] ) ? $source_lane['capabilities'] : array() ),
			);
		}

		return $normalized;
	}

	/**
	 * Normalize query set artifacts.
	 *
	 * @param array  $query_sets Raw query set definitions.
	 * @param string $root       Brain root slug.
	 * @return array<string,array>
	 */
	private static function normalize_query_sets( array $query_sets, string $root ): array {
		$normalized = array();
		foreach ( $query_sets as $key => $query_set ) {
			if ( ! is_array( $query_set ) ) {
				continue;
			}

			$slug = Intelligence_Wiki_Roots::normalize_slug( (string) ( $query_set['slug'] ?? $key ) );
			if ( '' === $slug ) {
				continue;
			}

			$source_profile = self::normalize_profile_slug( (string) ( $query_set['source_profile'] ?? '' ) );
			$source         = Intelligence_Wiki_Roots::normalize_slug( (string) ( $query_set['source'] ?? '' ) );
			if ( '' === $source ) {
				$source = self::source_from_profile( $source_profile );
			}
			$query = trim( (string) ( $query_set['query'] ?? '' ) );
			$mode  = Intelligence_Wiki_Roots::normalize_slug( (string) ( $query_set['mode'] ?? ( '' !== $query ? 'search' : '' ) ) );
			$tool  = trim( (string) ( $query_set['tool'] ?? '' ) );
			if ( ! in_array( $mode, array( 'search', 'list', 'fetch' ), true ) ) {
				continue;
			}
			if ( '' === $source ) {
				continue;
			}
			if ( 'search' === $mode && '' === $query ) {
				continue;
			}
			if ( 'search' !== $mode && '' === $tool ) {
				continue;
			}

			$default_status = ! empty( $query_set['enabled'] ) || ! array_key_exists( 'enabled', $query_set ) ? 'active' : 'paused';
			$status         = Intelligence_Wiki_Roots::normalize_slug( (string) ( $query_set['status'] ?? $default_status ) );
			if ( ! in_array( $status, array( 'active', 'planned', 'paused', 'retired' ), true ) ) {
				$status = ! empty( $query_set['enabled'] ) ? 'active' : 'paused';
			}

			$params          = isset( $query_set['params'] ) && is_array( $query_set['params'] ) ? $query_set['params'] : array();
			$pagination      = isset( $query_set['pagination'] ) && is_array( $query_set['pagination'] ) ? $query_set['pagination'] : array();
			$hydrate         = isset( $query_set['hydrate'] ) && is_array( $query_set['hydrate'] ) ? $query_set['hydrate'] : array();
			$has_queue_patch = isset( $query_set['queue_patch'] ) && is_array( $query_set['queue_patch'] );
			$queue_patch     = $has_queue_patch
				? $query_set['queue_patch']
				: array();
			if ( ! $has_queue_patch && 'search' === $mode ) {
				$patch_params = $params;
				if ( ! isset( $patch_params['query'] ) ) {
					$patch_params['query'] = $query;
				}

				$max_items = (int) ( $query_set['max_items'] ?? 0 );
				if ( $max_items <= 0 ) {
					$max_items = self::query_set_page_size( $params, $pagination );
				}
				if ( $max_items <= 0 ) {
					$max_items = self::DEFAULT_SEARCH_MAX_ITEMS;
				}

				$queue_patch = array(
					'query'           => $query,
					'params'          => $patch_params,
					'max_items'       => $max_items,
					'brain_root'      => $root,
					'brain_topic'     => Intelligence_Wiki_Roots::normalize_slug( (string) ( $query_set['topic'] ?? 'general' ) ),
					'brain_source'    => $source,
					'brain_query_set' => $slug,
				);
				if ( ! empty( $pagination ) ) {
					$queue_patch['pagination'] = $pagination;
				}
			} elseif ( ! $has_queue_patch && in_array( $mode, array( 'list', 'fetch' ), true ) ) {
				$queue_patch = self::query_set_fetch_queue_patch( $root, $slug, $query_set, $source, $tool, $params, $pagination, $hydrate );
			}
			if ( 'search' === $mode && ! empty( $queue_patch ) && ! isset( $queue_patch['params'] ) && '' !== (string) ( $queue_patch['query'] ?? '' ) ) {
				$queue_patch['params'] = array( 'query' => (string) $queue_patch['query'] );
			}
			if ( ! empty( $queue_patch ) ) {
				$queue_patch = array_merge(
					array(
						'brain_root'      => $root,
						'brain_topic'     => Intelligence_Wiki_Roots::normalize_slug( (string) ( $query_set['topic'] ?? 'general' ) ),
						'brain_source'    => $source,
						'brain_query_set' => $slug,
					),
					$queue_patch
				);
			}
			if ( 'search' === $mode && ! empty( $queue_patch ) && ! self::queue_patch_has_bound( $queue_patch, array() ) ) {
				$queue_patch['max_items'] = self::DEFAULT_SEARCH_MAX_ITEMS;
			}

			$normalized[ $slug ] = array(
				'slug'            => $slug,
				'root'            => $root,
				'topic'           => Intelligence_Wiki_Roots::normalize_slug( (string) ( $query_set['topic'] ?? 'general' ) ),
				'source'          => $source,
				'lane'            => Intelligence_Wiki_Roots::normalize_slug( (string) ( $query_set['lane'] ?? $source ) ),
				'mode'            => $mode,
				'query'           => $query,
				'tool'            => $tool,
				'params'          => $params,
				'pagination'      => $pagination,
				'hydrate'         => $hydrate,
				'backfill'        => self::normalize_backfill( isset( $query_set['backfill'] ) && is_array( $query_set['backfill'] ) ? $query_set['backfill'] : array() ),
				'flow'            => Intelligence_Wiki_Roots::normalize_slug( (string) ( $query_set['flow'] ?? $query_set['flow_slug'] ?? '' ) ),
				'source_profile'  => $source_profile,
				'enabled'         => array_key_exists( 'enabled', $query_set ) ? (bool) $query_set['enabled'] : true,
				'status'          => $status,
				'priority'        => max( 0, min( 100, (int) ( $query_set['priority'] ?? 50 ) ) ),
				'description'     => trim( (string) ( $query_set['description'] ?? '' ) ),
				'disabled_reason' => trim( (string) ( $query_set['disabled_reason'] ?? '' ) ),
				'capabilities'    => self::normalize_metadata_map( isset( $query_set['capabilities'] ) && is_array( $query_set['capabilities'] ) ? $query_set['capabilities'] : array() ),
				'scope'           => self::normalize_metadata_map( isset( $query_set['scope'] ) && is_array( $query_set['scope'] ) ? $query_set['scope'] : array() ),
				'queue_patch'     => $queue_patch,
				'state_key'       => 'wiki_brain_query:' . $root . ':' . $slug,
			);
		}

		uasort(
			$normalized,
			static function ( array $a, array $b ): int {
				$priority = $b['priority'] <=> $a['priority'];
				return 0 !== $priority ? $priority : strcmp( $a['slug'], $b['slug'] );
			}
		);

		return $normalized;
	}

	/**
	 * Normalize a query-set backfill contract, filling window defaults when declared.
	 *
	 * @param array $backfill Raw backfill contract.
	 * @return array<string,mixed>
	 */
	private static function normalize_backfill( array $backfill ): array {
		$backfill = self::normalize_metadata_map( $backfill );
		if ( empty( $backfill ) ) {
			return array();
		}

		$defaults = self::default_backfill();
		if ( isset( $backfill['end'] ) ) {
			unset( $defaults['until'] );
		}
		if ( isset( $backfill['order'] ) ) {
			unset( $defaults['direction'] );
		}

		return array_merge( $defaults, $backfill );
	}

	/**
	 * Normalize generic query-set metadata maps without source-specific logic.
	 *
	 * @param array $metadata Raw metadata map.
	 * @return array<string,mixed>
	 */
	private static function normalize_metadata_map( array $metadata ): array {
		$normalized = array();
		foreach ( $metadata as $key => $value ) {
			$key = Intelligence_Wiki_Roots::normalize_slug( (string) $key );
			if ( '' === $key ) {
				continue;
			}

			$normalized[ str_replace( '-', '_', $key ) ] = self::normalize_metadata_value( $value );
		}

		return $normalized;
	}

	/**
	 * Normalize source profile IDs while preserving dotted provider namespaces.
	 *
	 * @param string $slug Candidate profile slug.
	 */
	private static function normalize_profile_slug( string $slug ): string {
		$slug = strtolower( trim( $slug, ".-/ \t\n\r\0\x0B" ) );
		if ( '' === $slug ) {
			return '';
		}

		$slug = preg_replace( '/[^a-z0-9._-]+/', '-', $slug );
		return trim( (string) $slug, '.-' );
	}

	/**
	 * Return the first non-empty value for any candidate key.
	 *
	 * @param array<int,string> $keys Candidate keys.
	 * @return mixed
	 */
	private static function first_non_empty( array $values, array $keys ) {
		foreach ( $keys as $key ) {
			if ( '' !== trim( (string) ( $values[ $key ] ?? '' ) ) ) {
				return $values[ $key ];
			}
		}

		return '';
	}

	/**
	 * Normalize generic source coverage metadata values.
	 *
	 * @param mixed $value Raw metadata value.
	 * @return mixed
	 */
	private static function normalize_metadata_value( $value ) {
		if ( is_array( $value ) ) {
			$is_list    = array_keys( $value ) === range( 0, count( $value ) - 1 );
			$normalized = array();
			foreach ( $value as $key => $item ) {
				$normalized_value = self::normalize_metadata_value( $item );
				if ( $is_list ) {
					$normalized[] = $normalized_value;
					continue;
				}

				$key = Intelligence_Wiki_Roots::normalize_slug( (string) $key );
				if ( '' !== $key ) {
					$normalized[ str_replace( '-', '_', $key ) ] = $normalized_value;
				}
			}

			return $normalized;
		}

		if ( is_bool( $value ) || is_int( $value ) || is_float( $value ) || null === $value ) {
			return $value;
		}

		return trim( (string) $value );
	}

	/**
	 * Build a Data Machine fetch config patch for list/fetch query sets.
	 *
	 * @param string $root       Brain root slug.
	 * @param string $slug       Query-set slug.
	 * @param array  $query_set  Raw query-set definition.
	 * @param string $source     Normalized source slug.
	 * @param string $tool       Fetch tool name.
	 * @param array  $params     Tool params.
	 * @param array  $pagination Pagination contract.
	 * @param array  $hydrate    Optional hydration metadata.
	 * @return array<string,mixed>
	 */
	private static function query_set_fetch_queue_patch( string $root, string $slug, array $query_set, string $source, string $tool, array $params, array $pagination, array $hydrate ): array {
		$patch_params = $params;
		$page_size    = self::query_set_page_size( $params, $pagination );

		if ( $page_size > 0 ) {
			$patch_params = self::apply_pagination_defaults( $patch_params, $pagination, $page_size );
		}

		$patch = array(
			'tool'            => $tool,
			'brain_root'      => $root,
			'brain_topic'     => Intelligence_Wiki_Roots::normalize_slug( (string) ( $query_set['topic'] ?? 'general' ) ),
			'brain_source'    => $source,
			'brain_query_set' => $slug,
		);

		if ( ! empty( $patch_params ) ) {
			$patch['params'] = $patch_params;
		}

		if ( $page_size > 0 ) {
			$patch['max_items'] = $page_size;
		}

		if ( ! empty( $pagination ) ) {
			$patch['pagination'] = $pagination;
		}

		if ( ! empty( $hydrate ) ) {
			$patch['hydrate'] = $hydrate;
		}

		return $patch;
	}

	/**
	 * Derive a conservative per-queued-fetch bound from params or pagination.
	 *
	 * @param array $params     Tool params.
	 * @param array $pagination Pagination contract.
	 */
	private static function query_set_page_size( array $params, array $pagination ): int {
		foreach ( array( 'max_items', 'limit', 'per_page', 'page_size' ) as $key ) {
			if ( isset( $params[ $key ] ) && is_numeric( $params[ $key ] ) && (int) $params[ $key ] > 0 ) {
				return (int) $params[ $key ];
			}
		}

		foreach ( array( 'max_items', 'limit', 'page_size' ) as $key ) {
			if ( isset( $pagination[ $key ] ) && is_numeric( $pagination[ $key ] ) && (int) $pagination[ $key ] > 0 ) {
				return (int) $pagination[ $key ];
			}
		}

		return 0;
	}

	/**
	 * Apply pagination contract defaults to queued tool params.
	 *
	 * @param array $params     Tool params.
	 * @param array $pagination Pagination contract.
	 * @param int   $page_size  Positive page size.
	 * @return array<string,mixed>
	 */
	private static function apply_pagination_defaults( array $params, array $pagination, int $page_size ): array {
		$limit_param = (string) ( $pagination['limit_param'] ?? '' );
		if ( '' !== $limit_param && ! isset( $params[ $limit_param ] ) ) {
			$params[ $limit_param ] = $page_size;
		}

		$per_page_param = (string) ( $pagination['per_page_param'] ?? '' );
		if ( '' !== $per_page_param && ! isset( $params[ $per_page_param ] ) ) {
			$params[ $per_page_param ] = $page_size;
		}

		$page_param = (string) ( $pagination['page_param'] ?? '' );
		if ( '' !== $page_param && ! isset( $params[ $page_param ] ) ) {
			$params[ $page_param ] = 1;
		}

		$offset_param = (string) ( $pagination['offset_param'] ?? '' );
		if ( '' !== $offset_param && ! isset( $params[ $offset_param ] ) ) {
			$params[ $offset_param ] = 0;
		}

		return $params;
	}

	/**
	 * Whether a queued fetch patch declares an operator-visible bound.
	 *
	 * @param array $queue_patch Queue patch sent to Data Machine.
	 * @param array $pagination  Query-set pagination contract.
	 */
	private static function queue_patch_has_bound( array $queue_patch, array $pagination ): bool {
		foreach ( array( 'max_items', 'limit', 'per_page', 'page_size' ) as $key ) {
			if ( isset( $queue_patch[ $key ] ) && is_numeric( $queue_patch[ $key ] ) && (int) $queue_patch[ $key ] > 0 ) {
				return true;
			}
		}

		foreach ( array( 'max_items', 'limit', 'page_size' ) as $key ) {
			if ( isset( $pagination[ $key ] ) && is_numeric( $pagination[ $key ] ) && (int) $pagination[ $key ] > 0 ) {
				return true;
			}
		}

		return ! empty( $pagination['type'] ) && ( ! empty( $pagination['limit_param'] ) || ! empty( $pagination['page_param'] ) );
	}
}
