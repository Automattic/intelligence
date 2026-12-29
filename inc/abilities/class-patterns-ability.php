<?php
/**
 * Deterministic pattern analysis over a bounded federated corpus.
 *
 * @package Intelligence\Abilities
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/class-intelligence-context-request-deadline.php';

// phpcs:disable WordPress.Arrays.ArrayDeclarationSpacing,WordPress.Arrays.MultipleStatementAlignment,Generic.Formatting.MultipleStatementAlignment,Generic.Formatting.DisallowMultipleStatements,Squiz.ControlStructures.ControlSignature.NewlineAfterOpenBrace,WordPress.WhiteSpace.ControlStructureSpacing,Universal.Operators.DisallowShortTernary,WordPress.PHP.YodaConditions.NotYoda
class Intelligence_Patterns_Ability {

	private const DEFAULT_LIMIT = 50;
	private const MAX_LIMIT     = 100;
	private const MIN_CLUSTER   = 2;
	private const SIMILARITY_THRESHOLD = 0.3;
	private const SAME_IDENTITY_DUPLICATE_THRESHOLD = 0.7;
	private const DIAGNOSTIC_PAIR_LIMIT = 5;

	private static bool $registered = false;

	public function __construct() {
		if ( ! class_exists( 'WP_Ability' ) || self::$registered ) {
			return;
		}

		$this->register();
		self::$registered = true;
	}

	private function register(): void {
		$register = function () {
			require_once __DIR__ . '/class-intelligence-ability-registration.php';
			Intelligence_Ability_Registration::ability(
				'intelligence/patterns',
				array(
					'label'               => __( 'Evidence Patterns', 'intelligence' ),
					'description'         => __( 'Find repeated actionable patterns in a bounded, filtered source corpus. Uses federated search and provider-declared ref hydration; it is read-only and provider-agnostic.', 'intelligence' ),
					'category'            => 'intelligence-search',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'query' ),
						'properties' => array(
							'query'              => array( 'type' => 'string', 'minLength' => 1, 'description' => 'Search query used to collect the source corpus.' ),
							'sources'            => array( 'type' => 'array', 'items' => array( 'type' => 'string' ), 'description' => 'Selected source/provider scopes. Empty searches all available sources.' ),
							'limit'              => array( 'type' => 'integer', 'minimum' => 2, 'maximum' => self::MAX_LIMIT, 'default' => self::DEFAULT_LIMIT, 'description' => 'Maximum search results and hydration attempts.' ),
							'after'              => array( 'type' => 'string' ),
							'before'             => array( 'type' => 'string' ),
							'since'              => array( 'type' => 'string' ),
							'until'              => array( 'type' => 'string' ),
							'timeframe'          => array( 'type' => 'string' ),
							'operators'          => array( 'type' => 'object', 'description' => 'Provider-agnostic search filters.' ),
							'must'               => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
							'exclude'            => array( 'type' => 'array', 'items' => array( 'type' => 'string' ) ),
							'exclude_bots'       => array( 'type' => 'boolean', 'default' => true ),
							'include_singletons' => array( 'type' => 'boolean', 'default' => false, 'description' => 'Include one-document clusters. Disabled by default so patterns require repeated evidence.' ),
							'required_evidence_projection' => array( 'type' => 'string', 'description' => 'Only analyze hydrated bodies declaring this provider-neutral evidence schema or projection identity. Omit to analyze mixed full-content corpora.' ),
							'agent_slug'         => array( 'type' => 'string' ),
							'server'             => array( 'type' => 'string' ),
						),
					),
					'output_schema'       => self::output_schema(),
					'execute_callback'    => array( self::class, 'execute' ),
					'permission_callback' => array( Intelligence_Capabilities::class, 'can_read' ),
					'meta'                => array( 'show_in_rest' => true, 'mcp' => array( 'public' => true ), 'annotations' => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ) ),
				)
			);
		};

		if ( doing_action( 'wp_abilities_api_init' ) ) {
			$register();
		} elseif ( ! did_action( 'wp_abilities_api_init' ) ) {
			add_action( 'wp_abilities_api_init', $register );
		} else {
			$register();
		}
	}

	private static function output_schema(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'success'     => array( 'type' => 'boolean' ),
				'status'      => array( 'type' => 'string' ),
				'query'       => array( 'type' => 'string' ),
				'patterns'    => array( 'type' => 'array', 'items' => array( 'type' => 'object' ) ),
				'corpus'      => array( 'type' => 'object', 'description' => 'Bounded corpus, hydration, and exclusion counts.' ),
				'diagnostics' => array( 'type' => 'array' ),
				'providers'   => array( 'type' => 'array' ),
				'provider_counts' => array( 'type' => 'object' ),
				'window'      => array( 'type' => 'object' ),
				'error_code'  => array( 'type' => 'string' ),
				'error'       => array( 'type' => 'string' ),
			),
		);
	}

	/**
	 * Collect a bounded corpus through existing search/read contracts.
	 *
	 * @param array $input Ability input.
	 * @return array Stable patterns result.
	 */
	public static function execute( array $input ): array {
		$query = trim( (string) ( $input['query'] ?? '' ) );
		if ( '' === $query ) {
			return array( 'success' => false, 'error' => 'Query is required.', 'query' => '', 'patterns' => array(), 'corpus' => self::empty_corpus() );
		}

		$limit = min( self::MAX_LIMIT, max( 2, (int) ( $input['limit'] ?? self::DEFAULT_LIMIT ) ) );
		$search = Intelligence_SearchAbility::execute(
			array(
				'query'             => $query,
				'sources'           => (array) ( $input['sources'] ?? array() ),
				'limit'             => $limit,
				'per_source'        => $limit,
				'agent_slug'        => (string) ( $input['agent_slug'] ?? '' ),
				'server'            => (string) ( $input['server'] ?? '' ),
				'include_remote'    => ! isset( $input['include_remote'] ) || (bool) $input['include_remote'],
				'include_abilities' => ! isset( $input['include_abilities'] ) || (bool) $input['include_abilities'],
				'after'             => (string) ( $input['after'] ?? '' ),
				'before'            => (string) ( $input['before'] ?? '' ),
				'since'             => (string) ( $input['since'] ?? '' ),
				'until'             => (string) ( $input['until'] ?? '' ),
				'timeframe'         => (string) ( $input['timeframe'] ?? '' ),
				'operators'         => is_array( $input['operators'] ?? null ) ? $input['operators'] : array(),
				'must'              => (array) ( $input['must'] ?? array() ),
				'exclude'           => (array) ( $input['exclude'] ?? array() ),
				'exclude_bots'      => ! isset( $input['exclude_bots'] ) || (bool) $input['exclude_bots'],
			)
		);

		if ( $search instanceof \WP_Error ) {
			return array( 'success' => false, 'error' => $search->get_error_message(), 'query' => $query, 'patterns' => array(), 'corpus' => self::empty_corpus(), 'diagnostics' => array() );
		}

		if ( empty( $search['success'] ) ) {
			return array( 'success' => false, 'error' => (string) ( $search['error'] ?? 'Corpus search failed.' ), 'query' => $query, 'patterns' => array(), 'corpus' => self::empty_corpus(), 'diagnostics' => (array) ( $search['diagnostics'] ?? array() ) );
		}

		$results = array_slice( (array) ( $search['results'] ?? array() ), 0, $limit );
		$providers = (array) ( $search['providers'] ?? array() );
		$provider_counts = array( 'successful' => 0, 'failed' => 0 );
		foreach ( $providers as $provider ) {
			if ( 'available' === ( $provider['status'] ?? '' ) ) {
				++$provider_counts['successful'];
			} elseif ( '' !== ( $provider['status'] ?? '' ) ) {
				++$provider_counts['failed'];
			}
		}
		if ( empty( $results ) && $provider_counts['failed'] > 0 && 0 === $provider_counts['successful'] ) {
			return array(
				'success'         => false,
				'status'          => 'failed',
				'error_code'      => 'corpus_collection_failed',
				'error'           => 'Corpus collection failed: all selected providers failed.',
				'query'           => $query,
				'patterns'        => array(),
				'corpus'          => array_merge( self::empty_corpus(), array( 'providers' => $provider_counts ) ),
				'providers'       => $providers,
				'diagnostics'     => (array) ( $search['diagnostics'] ?? array() ),
				'provider_counts' => $provider_counts,
			);
		}
		$documents = array();
		$required_projection = trim( (string) ( $input['required_evidence_projection'] ?? '' ) );
		$exclusions = array( 'missing_read_ref' => 0, 'hydration_failed' => 0, 'evidence_projection' => 0 );
		$hydration = array( 'structured' => 0, 'fallback' => 0, 'failed' => 0, 'excluded' => 0 );
		$projection_diagnostics = array( 'accepted' => array(), 'excluded' => array(), 'excluded_refs' => array() );
		$hydration_timeout = max( 0.0, (float) apply_filters( 'intelligence_patterns_hydration_timeout', 120.0 ) );
		$hydration_attempted = 0;
		$hydration_skipped = 0;
		$hydrate = static function () use ( $results, $input, $required_projection, &$documents, &$exclusions, &$hydration, &$projection_diagnostics, &$hydration_attempted, &$hydration_skipped ): void {
			foreach ( $results as $index => $result ) {
				if ( Intelligence_Context_Request_Deadline::remaining() <= 0.0 ) {
					$hydration_skipped = count( $results ) - $index;
					break;
				}
				$ref = (string) ( $result['read_ref'] ?? '' );
				if ( '' === $ref ) {
					++$exclusions['missing_read_ref'];
					++$hydration['failed'];
					continue;
				}
				++$hydration_attempted;
				$read = Intelligence_ReadAbility::execute( array( 'ref' => $ref, 'agent_slug' => (string) ( $input['agent_slug'] ?? '' ), 'server' => (string) ( $input['server'] ?? '' ) ) );
				if ( empty( $read['success'] ) || '' === trim( (string) ( $read['body'] ?? '' ) ) ) {
					++$exclusions['hydration_failed'];
					++$hydration['failed'];
					continue;
				}
				$projections = self::evidence_projections( $read );
				$projection = $projections[0] ?? '';
				if ( '' === $projection ) {
					++$hydration['fallback'];
				} else {
					++$hydration['structured'];
				}
				if ( '' !== $required_projection && ! in_array( $required_projection, $projections, true ) ) {
					++$exclusions['evidence_projection'];
					++$hydration['excluded'];
					self::count_projection( $projection_diagnostics['excluded'], $projection );
					if ( count( $projection_diagnostics['excluded_refs'] ) < self::DIAGNOSTIC_PAIR_LIMIT ) {
						$projection_diagnostics['excluded_refs'][] = $ref;
					}
					continue;
				}
				self::count_projection( $projection_diagnostics['accepted'], $projection );
				$documents[] = self::document_from_envelope( $result, $read );
			}
		};
		if ( $hydration_timeout > 0.0 && Intelligence_Context_Request_Deadline::remaining() > 0.0 ) {
			Intelligence_Context_Request_Deadline::run( min( $hydration_timeout, Intelligence_Context_Request_Deadline::remaining() ), $hydrate );
		} elseif ( $hydration_timeout <= 0.0 && Intelligence_Context_Request_Deadline::remaining() > 0.0 ) {
			$hydrate();
		} else {
			$hydration_skipped = count( $results );
		}

		$analysis = self::analyze_documents( $documents, ! empty( $input['include_singletons'] ) );
		$analysis['success']     = true;
		$analysis['status']      = $provider_counts['failed'] > 0 || $hydration_skipped > 0 ? 'partial' : 'complete';
		$analysis['query']       = $query;
		$analysis['providers']   = $providers;
		$analysis['provider_counts'] = $provider_counts;
		$analysis['diagnostics'] = array_merge( (array) ( $search['diagnostics'] ?? array() ), $analysis['diagnostics'] );
		if ( '' !== $required_projection ) {
			$analysis['diagnostics'][] = array( 'code' => 'evidence-projection', 'severity' => 'info', 'required' => $required_projection, 'accepted' => $projection_diagnostics['accepted'], 'excluded' => $projection_diagnostics['excluded'], 'excluded_refs' => $projection_diagnostics['excluded_refs'], 'message' => 'Only hydrated bodies declaring the required evidence projection were included in recurrence analysis.' );
		}
		if ( $hydration_skipped > 0 ) {
			$analysis['diagnostics'][] = array( 'code' => 'pattern_hydration_deadline', 'severity' => 'warning', 'timeout' => $hydration_timeout, 'attempted' => $hydration_attempted, 'hydrated' => count( $documents ), 'skipped' => $hydration_skipped, 'message' => 'Pattern corpus hydration stopped when its request deadline was exhausted.' );
		}
		$analysis['corpus']      = array_merge(
			$analysis['corpus'],
			array( 'search_results' => count( (array) ( $search['results'] ?? array() ) ), 'bounded_results' => count( $results ), 'hydration_attempted' => $hydration_attempted, 'hydrated' => count( $documents ), 'hydration' => $hydration, 'exclusions' => $exclusions, 'providers' => $provider_counts )
		);
		if ( isset( $search['window'] ) ) {
			$analysis['window'] = $search['window'];
		}
		return $analysis;
	}

	/**
	 * Analyze already hydrated documents. Public for deterministic integrations/tests.
	 *
	 * @param array[] $documents Provider-neutral documents.
	 */
	public static function analyze_documents( array $documents, bool $include_singletons = false ): array {
		$input_count = count( $documents );
		$documents   = array_slice( $documents, 0, self::MAX_LIMIT );
		$excluded    = array( 'bounded_documents' => max( 0, $input_count - count( $documents ) ), 'generic_noise' => 0, 'empty_body' => 0, 'singleton' => 0, 'near_duplicate' => 0, 'language_stopword_tokens' => 0 );
		$usable = array();
		foreach ( $documents as $document ) {
			$body = trim( (string) ( $document['body'] ?? '' ) );
			if ( '' === $body ) {
				++$excluded['empty_body'];
				continue;
			}
			if ( self::is_noise( $document ) ) {
				++$excluded['generic_noise'];
				continue;
			}
			$stopword_count      = 0;
			$document['_tokens'] = self::tokens( $body, $stopword_count );
			$excluded['language_stopword_tokens'] += $stopword_count;
			if ( count( $document['_tokens'] ) < 3 ) {
				++$excluded['generic_noise'];
				continue;
			}
			$usable[] = $document;
		}

		$eligible_count = count( $usable );
		$deduplication  = self::collapse_duplicate_documents( $usable );
		$usable         = $deduplication['documents'];
		$excluded['near_duplicate'] = $deduplication['excluded'];
		$weights    = self::corpus_weights( $usable );
		$clustering = self::cluster_documents( $usable, $weights );
		$clusters   = $clustering['clusters'];

		$patterns = array();
		foreach ( $clusters as $cluster ) {
			if ( count( $cluster['documents'] ) < self::MIN_CLUSTER && ! $include_singletons ) {
				++$excluded['singleton'];
				continue;
			}
			$patterns[] = self::pattern_from_cluster( $cluster['documents'], $weights );
		}
		usort( $patterns, static fn( array $a, array $b ): int => ( $b['signal_score'] <=> $a['signal_score'] ) ?: strcmp( $a['label'], $b['label'] ) );

		return array(
			'patterns'    => $patterns,
			'corpus'      => array( 'input' => $input_count, 'eligible' => $eligible_count, 'independent_evidence' => count( $usable ), 'clusters' => count( $clusters ), 'patterns' => count( $patterns ), 'excluded' => $excluded ),
			'diagnostics' => array(
				array( 'code' => 'deterministic-token-clustering', 'severity' => 'info', 'strategy' => 'tf-idf-cosine', 'message' => 'Patterns use deterministic corpus-weighted token clustering; no AI model was used.' ),
				$clustering['diagnostics'],
				array( 'code' => 'independent-evidence', 'severity' => 'info', 'near_duplicates_excluded' => $deduplication['excluded'], 'language_stopword_tokens_excluded' => $excluded['language_stopword_tokens'], 'message' => 'Near-duplicate follow-ups are collapsed for evidence counting while their source citations are retained; common language connectives are excluded from similarity.' ),
			),
		);
	}

	private static function document_from_envelope( array $result, array $read ): array {
		$resolved = is_array( $read['resolved'] ?? null ) ? $read['resolved'] : array();
		$access   = array_replace_recursive(
			is_array( $result['access'] ?? null ) ? $result['access'] : array(),
			is_array( $read['access'] ?? null ) ? $read['access'] : array()
		);
		return array(
			'body' => self::clustering_text( $read ), 'ref' => (string) ( $read['ref'] ?? $result['read_ref'] ?? '' ),
			'url' => (string) ( $resolved['url'] ?? $result['permalink'] ?? '' ), 'title' => (string) ( $read['title'] ?? $result['title'] ?? '' ),
			'source' => (string) ( $resolved['source'] ?? $result['source_type'] ?? '' ), 'timestamp' => (string) ( $read['timestamp'] ?? $result['timestamp'] ?? '' ),
			'score' => (float) ( $result['score'] ?? 0.5 ), 'metadata' => array_merge( (array) ( $result['meta'] ?? array() ), (array) ( $read['metadata'] ?? array() ) ),
			'author' => (string) ( $read['author'] ?? '' ),
			'access' => $access,
		);
	}

	private static function evidence_projections( array $read ): array {
		$evidence = is_array( $read['evidence'] ?? null ) ? $read['evidence'] : array();
		$projections = array();
		foreach ( array( 'projection', 'schema' ) as $key ) {
			if ( is_scalar( $evidence[ $key ] ?? null ) && '' !== trim( (string) $evidence[ $key ] ) ) {
				$projections[] = trim( (string) $evidence[ $key ] );
			}
		}
		return array_values( array_unique( $projections ) );
	}

	private static function count_projection( array &$counts, string $projection ): void {
		$key = '' === $projection ? 'fallback' : $projection;
		$counts[ $key ] = (int) ( $counts[ $key ] ?? 0 ) + 1;
		ksort( $counts );
	}

	/**
	 * Project a hydrated envelope to human-authored text for clustering.
	 *
	 * JSON read bodies may contain an entire provider response. Recursively
	 * select conventional content fields without admitting structural keys,
	 * identifiers, or tool metadata into the semantic corpus.
	 */
	private static function clustering_text( array $read ): string {
		$body = (string) ( $read['body'] ?? '' );
		if ( 'json' !== (string) ( $read['body_format'] ?? '' ) ) {
			return $body;
		}

		$decoded = json_decode( $body, true );
		if ( ! is_array( $decoded ) ) {
			return '';
		}

		return implode( "\n", self::content_fields( $decoded ) );
	}

	/**
	 * Recursively collect one preferred human-content field per object.
	 *
	 * @return string[]
	 */
	private static function content_fields( array $node, bool $augmentation_map = false ): array {
		$parts = array();
		if ( array_is_list( $node ) || $augmentation_map ) {
			foreach ( $node as $value ) {
				if ( is_array( $value ) ) {
					$parts = array_merge( $parts, self::content_fields( $value ) );
				}
			}
			return array_values( array_unique( $parts ) );
		}

		foreach ( array( 'plain_body', 'content_text', 'body', 'content', 'text', 'markdown', 'description', 'message', 'summary', 'source_context', 'context', 'snippet', 'matching_content', 'excerpt' ) as $key ) {
			if ( isset( $node[ $key ] ) && is_scalar( $node[ $key ] ) && '' !== trim( (string) $node[ $key ] ) ) {
				$parts[] = trim( (string) $node[ $key ] );
				break;
			}
		}

		$containers = array_flip( array( 'children', 'comments', 'conversation', 'conversations', 'data', 'entries', 'issues', 'item', 'items', 'messages', 'posts', 'pull_requests', 'records', 'replies', 'result', 'results', 'thread', 'threads', 'tickets' ) );
		foreach ( $node as $key => $value ) {
			if ( ! is_array( $value ) ) {
				continue;
			}
			if ( 'augmentations' === $key ) {
				$parts = array_merge( $parts, self::content_fields( $value, true ) );
			} elseif ( isset( $containers[ $key ] ) ) {
				$parts = array_merge( $parts, self::content_fields( $value ) );
			}
		}

		return array_values( array_unique( $parts ) );
	}

	/**
	 * Build order-independent single-link clusters from pairwise similarity.
	 *
	 * @param array[] $documents Tokenized documents.
	 * @return array[] Document clusters.
	 */
	private static function cluster_documents( array $documents, array $weights ): array {
		usort( $documents, static fn( array $a, array $b ): int => strcmp( (string) ( $a['ref'] ?? '' ), (string) ( $b['ref'] ?? '' ) ) );
		$count     = count( $documents );
		$adjacency = array_fill( 0, $count, array() );
		$scores    = array();
		$pairs     = array();

		for ( $left = 0; $left < $count; ++$left ) {
			for ( $right = $left + 1; $right < $count; ++$right ) {
				$score    = self::similarity( $documents[ $left ]['_tokens'], $documents[ $right ]['_tokens'], $weights );
				$scores[] = $score;
				$pairs[]  = array( 'similarity' => $score, 'left' => $left, 'right' => $right );
				if ( $score >= self::SIMILARITY_THRESHOLD ) {
					$adjacency[ $left ][]  = $right;
					$adjacency[ $right ][] = $left;
				}
			}
		}

		$visited  = array_fill( 0, $count, false );
		$clusters = array();

		for ( $start = 0; $start < $count; ++$start ) {
			if ( $visited[ $start ] ) {
				continue;
			}

			$visited[ $start ] = true;
			$queue             = array( $start );
			$members           = array();
			while ( ! empty( $queue ) ) {
				$current   = array_shift( $queue );
				$members[] = $documents[ $current ];
				foreach ( $adjacency[ $current ] as $candidate ) {
					if ( $visited[ $candidate ] ) {
						continue;
					}
					$visited[ $candidate ] = true;
					$queue[]               = $candidate;
				}
			}
			$clusters[] = array( 'documents' => $members );
		}

		return array(
			'clusters'    => $clusters,
			'diagnostics' => self::similarity_diagnostics( $documents, $scores, $pairs ),
		);
	}

	/**
	 * Summarize pairwise scores without exposing hydrated document bodies.
	 */
	private static function similarity_diagnostics( array $documents, array $scores, array $pairs ): array {
		sort( $scores, SORT_NUMERIC );
		usort(
			$pairs,
			static fn( array $a, array $b ): int => ( $b['similarity'] <=> $a['similarity'] )
				?: strcmp( (string) ( $documents[ $a['left'] ]['ref'] ?? '' ), (string) ( $documents[ $b['left'] ]['ref'] ?? '' ) )
				?: strcmp( (string) ( $documents[ $a['right'] ]['ref'] ?? '' ), (string) ( $documents[ $b['right'] ]['ref'] ?? '' ) )
		);

		$candidates = array();
		foreach ( $pairs as $pair ) {
			if ( $pair['similarity'] <= 0.0 || count( $candidates ) >= self::DIAGNOSTIC_PAIR_LIMIT ) {
				break;
			}
			$candidates[] = array(
				'similarity' => round( $pair['similarity'], 4 ),
				'left'       => self::source_ref( $documents[ $pair['left'] ] ),
				'right'      => self::source_ref( $documents[ $pair['right'] ] ),
			);
		}

		return array(
			'code'                        => 'corpus-similarity',
			'severity'                    => 'info',
			'threshold'                   => self::SIMILARITY_THRESHOLD,
			'pair_count'                  => count( $scores ),
			'pairs_at_or_above_threshold' => count( array_filter( $scores, static fn( float $score ): bool => $score >= self::SIMILARITY_THRESHOLD ) ),
			'max_similarity'              => empty( $scores ) ? 0.0 : round( $scores[ count( $scores ) - 1 ], 4 ),
			'percentiles'                 => array(
				'p50' => self::percentile( $scores, 0.5 ),
				'p90' => self::percentile( $scores, 0.9 ),
				'p95' => self::percentile( $scores, 0.95 ),
			),
			'candidate_pairs'             => $candidates,
			'message'                     => 'Pairwise similarity diagnostics are bounded and contain source references, not hydrated body text.',
		);
	}

	private static function percentile( array $sorted_scores, float $percentile ): float {
		if ( empty( $sorted_scores ) ) {
			return 0.0;
		}
		$index = max( 0, (int) ceil( $percentile * count( $sorted_scores ) ) - 1 );
		return round( $sorted_scores[ $index ], 4 );
	}

	private static function pattern_from_cluster( array $documents, array $weights ): array {
		usort( $documents, static fn( array $a, array $b ): int => ( (float) ( $b['score'] ?? 0 ) <=> (float) ( $a['score'] ?? 0 ) ) ?: strcmp( (string) ( $a['ref'] ?? '' ), (string) ( $b['ref'] ?? '' ) ) );
		$common = self::common_tokens( $documents, $weights );
		$score = round( min( 1.0, ( count( $documents ) / 5 ) * 0.6 + ( array_sum( array_column( $documents, 'score' ) ) / count( $documents ) ) * 0.25 + ( min( 1.0, count( $common ) / 5 ) * 0.15 ) ), 4 );
		$sources = array();
		foreach ( $documents as $document ) {
			$sources = array_merge( $sources, (array) ( $document['_citations'] ?? array( self::source_ref( $document ) ) ) );
		}
		return array(
			'label' => ! empty( $common ) ? implode( ' ', array_slice( $common, 0, 4 ) ) : (string) ( $documents[0]['title'] ?? 'Repeated evidence' ),
			'count' => count( $documents ), 'citation_count' => count( $sources ), 'signal_score' => $score,
			'representative' => self::source_ref( $documents[0] ),
			'sources' => $sources,
			'shared_metadata' => self::shared_metadata( $documents ), 'ownership_hints' => self::ownership_hints( $documents ),
		);
	}

	private static function source_ref( array $document ): array { return array( 'ref' => (string) ( $document['ref'] ?? '' ), 'url' => (string) ( $document['url'] ?? '' ), 'title' => (string) ( $document['title'] ?? '' ), 'source' => (string) ( $document['source'] ?? '' ), 'timestamp' => (string) ( $document['timestamp'] ?? '' ), 'access' => is_array( $document['access'] ?? null ) ? $document['access'] : array() ); }
	private static function shared_metadata( array $documents ): array {
		$shared = is_array( $documents[0]['metadata'] ?? null ) ? $documents[0]['metadata'] : array();
		foreach ( array_slice( $documents, 1 ) as $document ) { foreach ( $shared as $key => $value ) { if ( ! array_key_exists( $key, (array) ( $document['metadata'] ?? array() ) ) || $document['metadata'][ $key ] !== $value || ! is_scalar( $value ) ) { unset( $shared[ $key ] ); } } }
		ksort( $shared ); return $shared;
	}
	private static function ownership_hints( array $documents ): array {
		$hints = array(); foreach ( $documents as $document ) { $metadata = (array) ( $document['metadata'] ?? array() ); foreach ( array( 'owner', 'assignee', 'team', 'project' ) as $key ) { if ( ! empty( $metadata[ $key ] ) && is_scalar( $metadata[ $key ] ) ) { $hints[ $key ][] = (string) $metadata[ $key ]; } } if ( ! empty( $document['author'] ) ) { $hints['author'][] = (string) $document['author']; } } foreach ( $hints as $key => $values ) { $hints[ $key ] = array_values( array_unique( $values ) ); sort( $hints[ $key ], SORT_STRING ); } ksort( $hints ); return $hints;
	}
	private static function corpus_weights( array $documents ): array { $counts = array(); foreach ( $documents as $document ) { foreach ( array_unique( (array) $document['_tokens'] ) as $token ) { $counts[ $token ] = (int) ( $counts[ $token ] ?? 0 ) + 1; } } $total = count( $documents ); $weights = array(); foreach ( $counts as $token => $count ) { $weights[ $token ] = 0.5 + log( ( $total + 1 ) / ( $count + 1 ) ); } ksort( $weights ); return $weights; }
	private static function common_tokens( array $documents, array $weights ): array { $counts = array(); foreach ( $documents as $document ) { foreach ( array_unique( (array) $document['_tokens'] ) as $token ) { $counts[ $token ] = (int) ( $counts[ $token ] ?? 0 ) + 1; } } $tokens = array_keys( array_filter( $counts, static fn( int $count ): bool => $count === count( $documents ) ) ); usort( $tokens, static fn( string $a, string $b ): int => ( ( $weights[ $b ] ?? 0.0 ) <=> ( $weights[ $a ] ?? 0.0 ) ) ?: strcmp( $a, $b ) ); return $tokens; }
	private static function similarity( array $a, array $b, array $weights ): float { $dot = 0.0; $norm_a = 0.0; $norm_b = 0.0; foreach ( array_unique( $a ) as $token ) { $weight = (float) ( $weights[ $token ] ?? 0.0 ); $norm_a += $weight * $weight; } foreach ( array_unique( $b ) as $token ) { $weight = (float) ( $weights[ $token ] ?? 0.0 ); $norm_b += $weight * $weight; } foreach ( array_intersect( array_unique( $a ), array_unique( $b ) ) as $token ) { $weight = (float) ( $weights[ $token ] ?? 0.0 ); $dot += $weight * $weight; } return $norm_a <= 0.0 || $norm_b <= 0.0 ? 0.0 : $dot / sqrt( $norm_a * $norm_b ); }
	private static function collapse_duplicate_documents( array $documents ): array {
		$weights = self::corpus_weights( $documents );
		usort( $documents, static fn( array $a, array $b ): int => ( (float) ( $b['score'] ?? 0 ) <=> (float) ( $a['score'] ?? 0 ) ) ?: strcmp( (string) ( $a['ref'] ?? '' ), (string) ( $b['ref'] ?? '' ) ) );
		$independent = array();
		$excluded    = 0;
		foreach ( $documents as $document ) {
			$identity = self::evidence_identity( $document );
			foreach ( $independent as &$candidate ) {
				$same_identity = '' !== $identity && $identity === self::evidence_identity( $candidate );
				$same_ref = '' !== (string) ( $document['ref'] ?? '' ) && (string) ( $document['ref'] ?? '' ) === (string) ( $candidate['ref'] ?? '' );
				if ( ! $same_ref && ! $same_identity ) {
					continue;
				}
				if ( ! $same_ref && self::similarity( $document['_tokens'], $candidate['_tokens'], $weights ) < self::SAME_IDENTITY_DUPLICATE_THRESHOLD ) {
					continue;
				}
				$candidate['_citations']   = array_merge( (array) ( $candidate['_citations'] ?? array( self::source_ref( $candidate ) ) ), array( self::source_ref( $document ) ) );
				++$excluded;
				continue 2;
			}
			unset( $candidate );
			$independent[] = $document;
		}
		unset( $candidate );

		return array( 'documents' => $independent, 'excluded' => $excluded );
	}

	private static function evidence_identity( array $document ): string {
		$metadata = (array) ( $document['metadata'] ?? array() );
		foreach ( array( 'requester_id', 'customer_id' ) as $key ) {
			$value = isset( $metadata[ $key ] ) && is_scalar( $metadata[ $key ] ) ? trim( (string) $metadata[ $key ] ) : '';
			if ( '' !== $value ) {
				return $key . ':' . $value;
			}
		}
		return '';
	}

	private static function tokens( string $text, int &$stopword_count = 0 ): array {
		if ( class_exists( 'Normalizer' ) ) {
			$text = Normalizer::normalize( $text, Normalizer::FORM_KC ) ?: $text;
		}
		$text = wp_strip_all_tags( $text );
		$text = function_exists( 'mb_strtolower' ) ? mb_strtolower( $text, 'UTF-8' ) : strtolower( $text );
		$text = preg_replace( '~https?://\S+~iu', ' ', $text );
		preg_match_all( '/[\p{L}\p{N}][\p{L}\p{N}_-]{2,}/u', (string) $text, $matches );
		$stop = array(
			'about', 'after', 'again', 'also', 'and', 'are', 'but', 'for', 'from', 'have', 'into', 'not', 'that', 'the', 'this', 'was', 'with', 'would', 'you', 'your',
			'abord', 'afin', 'aide', 'ainsi', 'alors', 'apres', 'après', 'avec', 'avoir', 'cela', 'cette', 'comme', 'dans', 'des', 'elle', 'elles', 'encore', 'entre', 'est', 'etre', 'être', 'faire', 'leur', 'mais', 'nous', 'par', 'pas', 'plus', 'pour', 'que', 'qui', 'sans', 'ses', 'son', 'sur', 'tout', 'une', 'vous',
			'aber', 'auch', 'aus', 'das', 'dem', 'den', 'der', 'des', 'die', 'ein', 'eine', 'fuer', 'für', 'ist', 'mit', 'nicht', 'oder', 'und', 'von', 'was', 'wie', 'wir', 'zur',
			'con', 'como', 'del', 'desde', 'esta', 'este', 'hay', 'las', 'los', 'mas', 'más', 'para', 'pero', 'por', 'que', 'sin', 'una',
			'alla', 'anche', 'che', 'come', 'con', 'dalla', 'delle', 'non', 'per', 'una',
			'com', 'como', 'das', 'dos', 'esta', 'mais', 'nao', 'não', 'para', 'pela', 'por', 'que', 'uma',
		);
		$stop = array_flip( $stop );
		$tokens = array();
		foreach ( $matches[0] as $token ) {
			if ( isset( $stop[ $token ] ) ) {
				++$stopword_count;
				continue;
			}
			if ( ctype_digit( $token ) || preg_match( '/^\d{4}-\d{2}-\d{2}/', $token ) || ( strlen( $token ) > 24 && preg_match( '/[a-z]/', $token ) && preg_match( '/\d/', $token ) ) ) {
				continue;
			}
			$tokens[] = $token;
		}
		return array_values( array_unique( $tokens ) );
	}
	private static function is_noise( array $document ): bool { $body = trim( strtolower( wp_strip_all_tags( (string) ( $document['body'] ?? '' ) ) ) ); $noise = array( '/^(thanks|thank you|following|\+1|bump)[!. ]*$/', '/^(closed|resolved|fixed)[!. ]*$/' ); $noise = apply_filters( 'intelligence_patterns_noise_patterns', $noise ); foreach ( (array) $noise as $pattern ) { if ( is_string( $pattern ) && preg_match( $pattern, $body ) ) { return true; } } return (bool) apply_filters( 'intelligence_patterns_is_noise', false, $document ); }
	private static function empty_corpus(): array { return array( 'input' => 0, 'eligible' => 0, 'independent_evidence' => 0, 'clusters' => 0, 'patterns' => 0, 'excluded' => array( 'bounded_documents' => 0, 'generic_noise' => 0, 'empty_body' => 0, 'singleton' => 0, 'near_duplicate' => 0, 'language_stopword_tokens' => 0 ), 'search_results' => 0, 'bounded_results' => 0, 'hydration_attempted' => 0, 'hydrated' => 0, 'hydration' => array( 'structured' => 0, 'fallback' => 0, 'failed' => 0, 'excluded' => 0 ), 'exclusions' => array() ); }
}
