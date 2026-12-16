<?php
/**
 * Root-scoped wiki graph extraction dry-run builder.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds dry-run graph extraction envelopes for one configured wiki brain root.
 */
class Intelligence_Wiki_Graph_Extractor {

	/**
	 * Build a dry-run extraction envelope and optionally validate supplied JSON.
	 *
	 * @param array $input Dry-run input.
	 * @return array<string,mixed>
	 */
	public static function dry_run( array $input ): array {
		$root  = Intelligence_Wiki_Graph_Store::normalize_root( (string) ( $input['root'] ?? '' ) );
		$limit = max( 1, min( 100, (int) ( $input['limit'] ?? 10 ) ) );

		if ( '' === $root ) {
			return array(
				'success' => false,
				'message' => 'Known wiki root is required.',
			);
		}

		$brain = Intelligence_Wiki_Brains::get( $root );
		if ( ! $brain ) {
			return array(
				'success' => false,
				'message' => 'Wiki brain not found for root: ' . $root,
				'root'    => $root,
			);
		}

		$config = (array) ( $brain['graph_config'] ?? array() );
		if ( ! empty( $input['stage_pending_actions'] ) ) {
			$config['stage_pending_actions'] = true;
		}
		$ready = self::validate_graph_config( $config );
		if ( ! $ready['success'] ) {
			$ready['root'] = $root;
			return $ready;
		}

		$policy_limit = (int) ( $config['extraction_policy']['max_pages'] ?? $limit );
		$limit        = max( 1, min( $limit, max( 1, $policy_limit ) ) );

		$root_post = self::find_root_post( $root );
		if ( ! $root_post ) {
			return array(
				'success' => false,
				'message' => 'Wiki root page not found: ' . $root,
				'root'    => $root,
			);
		}

		$focus_terms = self::normalize_focus_terms( (array) ( $config['extraction_policy']['focus_terms'] ?? array() ) );
		$pages       = self::select_pages( $root_post, $root, $limit, ! empty( $input['rotate_pages'] ), $focus_terms );
		$prompt      = self::build_prompt( $root, $brain, $config );

		$result = array(
			'success'      => true,
			'mode'         => 'dry-run',
			'root'         => $root,
			'limit'        => $limit,
			'page_count'   => count( $pages ),
			'graph_config' => array(
				'entity_types'           => array_keys( (array) ( $config['entity_types'] ?? array() ) ),
				'relation_predicates'    => array_keys( (array) ( $config['relation_predicates'] ?? array() ) ),
				'confidence_floor'       => (float) ( $config['confidence_floor'] ?? 0.7 ),
				'focus_terms'            => $focus_terms,
				'relation_metadata'      => (array) ( $config['extraction_policy']['relation_metadata'] ?? array() ),
				'decision_graph_profile' => (array) ( $config['decision_graph_profile'] ?? array() ),
			),
			'prompt'       => $prompt,
			'pages'        => $pages,
		);

		if ( isset( $input['extraction'] ) ) {
			$result['validation'] = Intelligence_Wiki_Graph_Schema::validate_extraction(
				(array) $input['extraction'],
				$root,
				$config
			);
			$result['review']     = (array) ( $result['validation']['review'] ?? array() );
		}

		return $result;
	}

	/**
	 * Ask the configured system AI model for a validated graph candidate.
	 *
	 * @param array $input Extraction input.
	 * @return array<string,mixed>
	 */
	public static function extract_candidates( array $input ): array {
		$input['rotate_pages'] = array_key_exists( 'rotate_pages', $input ) ? (bool) $input['rotate_pages'] : true;
		$envelope              = self::dry_run( $input );
		if ( empty( $envelope['success'] ) ) {
			return $envelope;
		}

		if ( empty( $envelope['pages'] ) ) {
			$envelope['mode']      = 'candidate-review';
			$envelope['candidate'] = array(
				'root'      => (string) $envelope['root'],
				'entities'  => array(),
				'relations' => array(),
			);
			$graph_config          = self::graph_config_for_root( (string) $envelope['root'] );
			if ( ! empty( $input['stage_pending_actions'] ) ) {
				$graph_config['stage_pending_actions'] = true;
			}
			$envelope['validation'] = Intelligence_Wiki_Graph_Schema::validate_extraction(
				$envelope['candidate'],
				(string) $envelope['root'],
				$graph_config
			);
			return $envelope;
		}

		$model_route = self::resolve_model_route( (array) $input );
		if ( empty( $model_route['provider'] ) || empty( $model_route['model'] ) ) {
			return array_merge(
				$envelope,
				array(
					'success' => false,
					'mode'    => 'candidate-review',
					'message' => 'No default AI provider/model configured.',
					'error'   => 'Configure the Data Machine system model before AI-backed graph extraction.',
				)
			);
		}

		$response = self::request_candidate( $envelope, (string) $model_route['provider'], (string) $model_route['model'] );
		if ( empty( $response['success'] ) ) {
			return array_merge( $envelope, $response, array( 'mode' => 'candidate-review' ) );
		}

		$candidate = self::scope_candidate_to_pages( self::parse_json_payload( (string) ( $response['content'] ?? '' ) ), $envelope );
		if ( empty( $candidate['success'] ) ) {
			$repair = array(
				'attempted'        => false,
				'success'          => false,
				'original_message' => (string) ( $candidate['message'] ?? 'AI returned invalid JSON.' ),
				'original_error'   => (string) ( $candidate['json_error'] ?? '' ),
				'raw_excerpt'      => (string) ( $candidate['raw_excerpt'] ?? '' ),
			);

			$repair_response = self::request_malformed_candidate_repair(
				$envelope,
				(string) ( $response['content'] ?? '' ),
				(string) $repair['original_message'],
				(string) $model_route['provider'],
				(string) $model_route['model']
			);
			$repair          = array_merge(
				$repair,
				array(
					'attempted' => true,
				)
			);

			if ( ! empty( $repair_response['success'] ) ) {
				$repaired_candidate = self::scope_candidate_to_pages( self::parse_json_payload( (string) ( $repair_response['content'] ?? '' ) ), $envelope );
				if ( ! empty( $repaired_candidate['success'] ) ) {
					$graph_config = self::graph_config_for_root( (string) $envelope['root'] );
					if ( ! empty( $input['stage_pending_actions'] ) ) {
						$graph_config['stage_pending_actions'] = true;
					}
					$repaired_validation = Intelligence_Wiki_Graph_Schema::validate_extraction(
						(array) $repaired_candidate['payload'],
						(string) $envelope['root'],
						$graph_config
					);

					$repair['success']            = ! empty( $repaired_validation['success'] );
					$repair['validation_message'] = (string) ( $repaired_validation['message'] ?? '' );

					return array_merge(
						$envelope,
						array(
							'success'    => ! empty( $repaired_validation['success'] ),
							'mode'       => 'candidate-review',
							'candidate'  => self::candidate_payload_for_review( (array) $repaired_candidate['payload'], $repaired_validation ),
							'validation' => $repaired_validation,
							'review'     => (array) ( $repaired_validation['review'] ?? array() ),
							'ai'         => array(
								'provider' => (string) $model_route['provider'],
								'model'    => (string) $model_route['model'],
								'repair'   => $repair,
							),
							'message'    => ! empty( $repaired_validation['success'] )
								? 'AI graph candidate validated after JSON repair. Review the candidate payload before writing it as a fixture.'
								: (string) ( $repaired_validation['message'] ?? 'AI graph candidate repair failed validation.' ),
						)
					);
				}

				$repair['message'] = (string) ( $repaired_candidate['message'] ?? 'AI returned invalid JSON while repairing candidate.' );
			} else {
				$repair['message'] = (string) ( $repair_response['message'] ?? 'AI candidate JSON repair request failed.' );
			}

			return array_merge(
				$envelope,
				array(
					'success' => false,
					'mode'    => 'candidate-review',
					'ai'      => array(
						'provider' => (string) $model_route['provider'],
						'model'    => (string) $model_route['model'],
						'repair'   => $repair,
					),
					'message' => (string) $repair['message'],
				)
			);
		}

		$graph_config = self::graph_config_for_root( (string) $envelope['root'] );
		if ( ! empty( $input['stage_pending_actions'] ) ) {
			$graph_config['stage_pending_actions'] = true;
		}
		$validation = Intelligence_Wiki_Graph_Schema::validate_extraction(
			(array) $candidate['payload'],
			(string) $envelope['root'],
			$graph_config
		);
		$repair     = array(
			'attempted' => false,
			'success'   => false,
		);

		if ( empty( $validation['success'] ) && self::validation_can_be_repaired( $validation ) ) {
			$repair_response = self::request_candidate_repair(
				$envelope,
				(array) $candidate['payload'],
				$validation,
				(string) $model_route['provider'],
				(string) $model_route['model']
			);
			$repair          = array(
				'attempted' => true,
				'success'   => false,
			);

			if ( ! empty( $repair_response['success'] ) ) {
				$repaired_candidate = self::scope_candidate_to_pages( self::parse_json_payload( (string) ( $repair_response['content'] ?? '' ) ), $envelope );
				if ( ! empty( $repaired_candidate['success'] ) ) {
					$repaired_validation = Intelligence_Wiki_Graph_Schema::validate_extraction(
						(array) $repaired_candidate['payload'],
						(string) $envelope['root'],
						$graph_config
					);

					$repair = array(
						'attempted'          => true,
						'success'            => ! empty( $repaired_validation['success'] ),
						'original_message'   => (string) ( $validation['message'] ?? '' ),
						'validation_message' => (string) ( $repaired_validation['message'] ?? '' ),
					);

					$candidate['payload'] = (array) $repaired_candidate['payload'];
					$validation           = $repaired_validation;
				} else {
					$repair['message'] = (string) ( $repaired_candidate['message'] ?? 'AI returned invalid JSON while repairing candidate.' );
				}
			} else {
				$repair['message'] = (string) ( $repair_response['message'] ?? 'AI candidate repair request failed.' );
			}
		}

		return array_merge(
			$envelope,
			array(
				'success'    => ! empty( $validation['success'] ),
				'mode'       => 'candidate-review',
				'candidate'  => self::candidate_payload_for_review( (array) $candidate['payload'], $validation ),
				'validation' => $validation,
				'review'     => (array) ( $validation['review'] ?? array() ),
				'ai'         => array(
					'provider' => (string) $model_route['provider'],
					'model'    => (string) $model_route['model'],
					'repair'   => $repair,
				),
				'message'    => ! empty( $validation['success'] )
					? 'AI graph candidate validated. Review the candidate payload before writing it as a fixture.'
					: (string) ( $validation['message'] ?? 'AI graph candidate failed validation.' ),
			)
		);
	}

	/**
	 * Confine candidate rows to the pages sent in this extraction.
	 *
	 * Every entity and relation must name the source page it came from. A
	 * missing or unknown page ID is resolved to the only page when the
	 * extraction covered a single page; otherwise the row is dropped, along
	 * with relations whose endpoint entities were dropped.
	 *
	 * @param array $parsed   Parsed candidate envelope from parse_json_payload().
	 * @param array $envelope Extraction envelope holding the selected pages.
	 * @return array
	 */
	private static function scope_candidate_to_pages( array $parsed, array $envelope ): array {
		if ( empty( $parsed['success'] ) || ! is_array( $parsed['payload'] ?? null ) ) {
			return $parsed;
		}

		$allowed = array();
		foreach ( (array) ( $envelope['pages'] ?? array() ) as $page ) {
			$page_id = (int) ( $page['id'] ?? 0 );
			if ( $page_id > 0 ) {
				$allowed[ $page_id ] = true;
			}
		}
		$fallback = 1 === count( $allowed ) ? (int) array_key_first( $allowed ) : 0;
		$scope    = static function ( $row ) use ( $allowed, $fallback ) {
			if ( ! is_array( $row ) ) {
				return $row;
			}
			$page_id        = is_numeric( $row['page_id'] ?? null ) ? (int) $row['page_id'] : 0;
			$row['page_id'] = isset( $allowed[ $page_id ] ) ? $page_id : $fallback;
			return $row['page_id'] > 0 ? $row : null;
		};

		$payload  = $parsed['payload'];
		$entities = array();
		$dropped  = array();
		foreach ( is_array( $payload['entities'] ?? null ) ? $payload['entities'] : array() as $entity ) {
			$scoped = $scope( $entity );
			if ( null === $scoped ) {
				$dropped[ Intelligence_Wiki_Graph_Store::normalize_id( (string) ( $entity['canonical_id'] ?? $entity['id'] ?? '' ) ) ] = true;
				continue;
			}
			$entities[] = $scoped;
		}
		foreach ( $entities as $entity ) {
			if ( is_array( $entity ) ) {
				unset( $dropped[ Intelligence_Wiki_Graph_Store::normalize_id( (string) ( $entity['canonical_id'] ?? $entity['id'] ?? '' ) ) ] );
			}
		}

		$relations = array();
		foreach ( is_array( $payload['relations'] ?? null ) ? $payload['relations'] : array() as $relation ) {
			$scoped = $scope( $relation );
			if ( null === $scoped ) {
				continue;
			}
			if ( is_array( $scoped ) ) {
				$subject = Intelligence_Wiki_Graph_Store::normalize_id( (string) ( $scoped['subject'] ?? $scoped['subject_id'] ?? '' ) );
				$object  = Intelligence_Wiki_Graph_Store::normalize_id( (string) ( $scoped['object_id'] ?? $scoped['object'] ?? '' ) );
				if ( isset( $dropped[ $subject ] ) || ( 'literal' !== (string) ( $scoped['object_kind'] ?? 'entity' ) && isset( $dropped[ $object ] ) ) ) {
					continue;
				}
			}
			$relations[] = $scoped;
		}

		if ( is_array( $payload['entities'] ?? null ) ) {
			$payload['entities'] = $entities;
		}
		if ( is_array( $payload['relations'] ?? null ) ) {
			$payload['relations'] = $relations;
		}
		$parsed['payload'] = $payload;

		return $parsed;
	}

	/**
	 * Return the canonical validated payload when validation normalized safely.
	 *
	 * @param array $candidate Raw candidate payload.
	 * @param array $validation Validation envelope.
	 * @return array<string,mixed>
	 */
	private static function candidate_payload_for_review( array $candidate, array $validation ): array {
		if ( empty( $validation['success'] ) ) {
			return $candidate;
		}

		return array(
			'root'      => (string) ( $validation['root'] ?? $candidate['root'] ?? '' ),
			'entities'  => array_values( (array) ( $validation['entities'] ?? array() ) ),
			'relations' => array_values( (array) ( $validation['relations'] ?? array() ) ),
		);
	}

	/**
	 * Resolve Data Machine's configured system model.
	 *
	 * @param array $input Extraction input.
	 * @return array{provider:string,model:string}
	 */
	private static function resolve_model_route( array $input ): array {
		if ( ! class_exists( '\DataMachine\Core\PluginSettings' ) ) {
			return array(
				'provider' => '',
				'model'    => '',
			);
		}

		$user_id  = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		$agent_id = (int) ( $input['agent_id'] ?? 0 );
		if ( $agent_id <= 0 && $user_id > 0 && function_exists( 'datamachine_resolve_or_create_agent_id' ) ) {
			$agent_id = (int) datamachine_resolve_or_create_agent_id( $user_id );
		}

		/** @var array{provider?:string,model?:string} $route */
		$route = \DataMachine\Core\PluginSettings::resolveModelForAgentMode( $agent_id > 0 ? $agent_id : null, 'system' );
		return array(
			'provider' => (string) ( $route['provider'] ?? '' ),
			'model'    => (string) ( $route['model'] ?? '' ),
		);
	}

	/**
	 * Request a graph candidate through Data Machine's request builder.
	 *
	 * @param array  $envelope Extraction envelope.
	 * @param string $provider AI provider.
	 * @param string $model AI model.
	 * @return array<string,mixed>
	 */
	private static function request_candidate( array $envelope, string $provider, string $model ): array {
		if ( ! class_exists( '\DataMachine\Engine\AI\RequestBuilder' ) ) {
			return array(
				'success' => false,
				'message' => 'Data Machine AI request builder is unavailable.',
			);
		}

		/** @var mixed $response */
		$response = self::request_graph_ai(
			array(
				array(
					'role'    => 'system',
					'content' => 'You extract review-only semantic graph candidates from wiki pages. Return only a JSON object that matches the provided schema. Do not include prose or code fences.',
				),
				array(
					'role'    => 'user',
					'content' => self::candidate_prompt_text( $envelope ),
				),
			),
			$provider,
			$model,
			array(
				'intelligence_task' => 'wiki_graph_extract',
				'root'              => (string) $envelope['root'],
				'page_count'        => (int) $envelope['page_count'],
			)
		);

		return self::normalize_ai_response( $response, 'AI request failed' );
	}

	/**
	 * Ask the model to repair a schema-validating candidate failure without adding new facts.
	 *
	 * @param array  $envelope Candidate extraction envelope.
	 * @param array  $candidate Original candidate payload.
	 * @param array  $validation Validation failure.
	 * @param string $provider AI provider.
	 * @param string $model AI model.
	 * @return array<string,mixed>
	 */
	private static function request_candidate_repair( array $envelope, array $candidate, array $validation, string $provider, string $model ): array {
		if ( ! class_exists( '\DataMachine\Engine\AI\RequestBuilder' ) ) {
			return array(
				'success' => false,
				'message' => 'Data Machine AI request builder is unavailable.',
			);
		}

		$payload = array(
			'validation_error' => array(
				'message' => (string) ( $validation['message'] ?? 'AI graph candidate failed validation.' ),
			),
			'candidate'        => $candidate,
			'prompt'           => (array) ( $envelope['prompt'] ?? array() ),
		);

		/** @var mixed $response */
		$response = self::request_graph_ai(
			array(
				array(
					'role'    => 'system',
					'content' => 'You repair review-only semantic graph candidate JSON. Return only the corrected JSON object. Do not include prose or code fences.',
				),
				array(
					'role'    => 'user',
					'content' => self::candidate_repair_prompt_text( $payload ),
				),
			),
			$provider,
			$model,
			array(
				'intelligence_task' => 'wiki_graph_candidate_repair',
				'root'              => (string) $envelope['root'],
				'page_count'        => (int) $envelope['page_count'],
			)
		);

		return self::normalize_ai_response( $response, 'AI candidate repair request failed' );
	}

	/**
	 * Ask the model to repair malformed candidate output into contract-valid JSON.
	 *
	 * @param array  $envelope Candidate extraction envelope.
	 * @param string $raw_output Raw malformed model output.
	 * @param string $parse_error JSON parse failure message.
	 * @param string $provider AI provider.
	 * @param string $model AI model.
	 * @return array<string,mixed>
	 */
	private static function request_malformed_candidate_repair( array $envelope, string $raw_output, string $parse_error, string $provider, string $model ): array {
		if ( ! class_exists( '\DataMachine\Engine\AI\RequestBuilder' ) ) {
			return array(
				'success' => false,
				'message' => 'Data Machine AI request builder is unavailable.',
			);
		}

		$payload = array(
			'parse_error'      => $parse_error,
			'raw_model_output' => $raw_output,
			'prompt'           => (array) ( $envelope['prompt'] ?? array() ),
		);

		/** @var mixed $response */
		$response = self::request_graph_ai(
			array(
				array(
					'role'    => 'system',
					'content' => 'You repair malformed review-only semantic graph candidate output into valid JSON. Return only the corrected JSON object. Do not include prose or code fences.',
				),
				array(
					'role'    => 'user',
					'content' => self::malformed_candidate_repair_prompt_text( $payload ),
				),
			),
			$provider,
			$model,
			array(
				'intelligence_task' => 'wiki_graph_candidate_json_repair',
				'root'              => (string) $envelope['root'],
				'page_count'        => (int) $envelope['page_count'],
			)
		);

		return self::normalize_ai_response( $response, 'AI candidate JSON repair request failed' );
	}

	/**
	 * Request graph extraction through Data Machine without ambient agent directives.
	 *
	 * Graph extraction builds a complete task prompt from the selected wiki pages and
	 * schema contract. Data Machine's normal site/memory directives add unrelated
	 * agent context and can make the OpenAI request too large for reliable graph
	 * dry-runs.
	 *
	 * @param array  $messages AI messages.
	 * @param string $provider AI provider.
	 * @param string $model AI model.
	 * @param array  $payload Request payload metadata.
	 * @return mixed Data Machine request builder response.
	 */
	private static function request_graph_ai( array $messages, string $provider, string $model, array $payload ) {
		$filter = static function ( array $result ): array {
			$directives = (array) ( $result['directives'] ?? array() );
			$suppressed = (array) ( $result['suppressed'] ?? array() );

			foreach ( $directives as $directive ) {
				$class = is_array( $directive ) ? (string) ( $directive['class'] ?? '' ) : '';
				if ( '' !== $class ) {
					$separator    = strrpos( $class, '\\' );
					$suppressed[] = false === $separator ? $class : substr( $class, $separator + 1 );
				}
			}

			return array(
				'directives' => array(),
				'suppressed' => array_values( array_unique( $suppressed ) ),
			);
		};

		add_filter( 'datamachine_resolved_directives', $filter, 10, 1 );
		try {
			return \DataMachine\Engine\AI\RequestBuilder::build(
				$messages,
				$provider,
				$model,
				array(),
				array( 'system' ),
				$payload
			);
		} finally {
			remove_filter( 'datamachine_resolved_directives', $filter, 10 );
		}
	}

	/**
	 * Normalize Data Machine AI response shapes.
	 *
	 * @param mixed  $response AI response.
	 * @param string $failure_prefix Prefix for failure messages.
	 * @return array<string,mixed>
	 */
	private static function normalize_ai_response( $response, string $failure_prefix ): array {
		if ( function_exists( 'is_wp_error' ) && is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'message' => $failure_prefix . ': ' . $response->get_error_message(),
			);
		}

		if ( is_array( $response ) ) {
			if ( empty( $response['success'] ) ) {
				return array(
					'success' => false,
					'message' => $failure_prefix . ': ' . (string) ( $response['error'] ?? 'unknown' ),
				);
			}

			return array(
				'success' => true,
				'content' => (string) ( $response['data']['content'] ?? $response['content'] ?? '' ),
			);
		}

		if ( is_object( $response ) && method_exists( $response, 'toText' ) ) {
			try {
				return array(
					'success' => true,
					'content' => (string) $response->toText(),
				);
			} catch ( \Throwable $e ) {
				if ( str_contains( $e->getMessage(), 'No text content found' ) ) {
					return array(
						'success' => true,
						'content' => '',
					);
				}

				return array(
					'success' => false,
					'message' => $failure_prefix . ' text extraction failed: ' . $e->getMessage(),
				);
			}
		}

		return array(
			'success' => false,
			'message' => $failure_prefix . ' returned an unsupported response shape.',
		);
	}

	/**
	 * Build compact model-facing prompt text from the existing dry-run envelope.
	 *
	 * @param array $envelope Extraction envelope.
	 * @return string
	 */
	private static function candidate_prompt_text( array $envelope ): string {
		$pages = array();
		foreach ( (array) ( $envelope['pages'] ?? array() ) as $page ) {
			$pages[] = array(
				'id'         => (int) ( $page['id'] ?? 0 ),
				'title'      => (string) ( $page['title'] ?? '' ),
				'path'       => (string) ( $page['path'] ?? '' ),
				'plain_text' => mb_substr( (string) ( $page['plain_text'] ?? '' ), 0, 4000 ),
				'sources'    => (array) ( $page['sources'] ?? array() ),
				'freshness'  => (array) ( $page['freshness'] ?? array() ),
				'selection'  => (array) ( $page['selection'] ?? array() ),
			);
		}

		$payload = array(
			'prompt' => (array) ( $envelope['prompt'] ?? array() ),
			'pages'  => $pages,
		);

		$json = wp_json_encode( $payload, JSON_PRETTY_PRINT );

		return "Extract semantic graph candidates from these wiki pages.\n"
			. "Rules:\n"
			. "- Return ONLY JSON matching prompt.contract.schema.\n"
			. "- Use prompt.contract.root for the root field.\n"
			. "- Use only configured entity types and relation predicates.\n"
			. "- Every relation subject must exactly match one entities[].canonical_id after normalization.\n"
			. "- Every relation object with object_kind=entity must exactly match one entities[].canonical_id after normalization.\n"
			. "- If a relation needs a new entity endpoint, include that entity in entities[]; otherwise omit the relation.\n"
			. "- Honor each configured predicate description, type constraint, and evidence rule in prompt.contract.relation_predicates.\n"
			. "- For predicates declaring allowed_subject_types or allowed_object_types, relation endpoints must use those configured entity types; otherwise omit the relation.\n"
			. "- Include only explicit facts supported by page text and provenance.\n"
			. "- Set page_id on every entity and relation to the pages[].id of the page that states it; omit anything you cannot attribute to one listed page.\n"
			. "- For every relation, include provenance.quote, provenance.evidence_snippet, or provenance.summary with the shortest text that proves the edge.\n"
			. "- When prompt.contract.decision_graph_profile.enabled is true, extract source-backed decision entities and alignment/tension relationships inside prompt.contract.root.\n"
			. "- When prompt.contract.relation_metadata defines alignment values, include relation.metadata only for explicit metadata supported by the cited source text.\n"
			. "- For alignment metadata, use only prompt.contract.relation_metadata.alignment_values and include the configured required metadata fields when the source supports them.\n"
			. "- Prefer the most specific configured predicate instead of using a generic mention, plan, or related-to edge.\n"
			. "- If evidence does not satisfy a configured predicate policy, omit the relation rather than guessing.\n"
			. "- Candidate output is review-only and must not assume writes.\n\n"
			. (string) $json;
	}

	/**
	 * Build model-facing candidate repair prompt text.
	 *
	 * @param array $payload Repair payload.
	 * @return string
	 */
	private static function candidate_repair_prompt_text( array $payload ): string {
		$json = wp_json_encode( $payload, JSON_PRETTY_PRINT );

		return "Repair this semantic graph candidate so it passes the provided validation error.\n"
			. "Rules:\n"
			. "- Return ONLY the full corrected JSON candidate object.\n"
			. "- Do not add facts that are not already present in the candidate or supported by its provenance.\n"
			. "- Every relation subject must exactly match one entities[].canonical_id after normalization.\n"
			. "- Every relation object with object_kind=entity must exactly match one entities[].canonical_id after normalization.\n"
			. "- If an entity endpoint is missing but clearly implied by a relation and provenance, add that entity with a configured type.\n"
			. "- If an endpoint cannot be repaired safely, remove that relation.\n"
			. "- Preserve root, provenance, confidence, and configured predicate semantics.\n\n"
			. (string) $json;
	}

	/**
	 * Build model-facing malformed candidate repair prompt text.
	 *
	 * @param array $payload Repair payload.
	 * @return string
	 */
	private static function malformed_candidate_repair_prompt_text( array $payload ): string {
		$json = wp_json_encode( $payload, JSON_PRETTY_PRINT );

		return "Repair this malformed semantic graph candidate response into JSON matching prompt.contract.schema.\n"
			. "Rules:\n"
			. "- Return ONLY the full corrected JSON candidate object.\n"
			. "- Use prompt.contract.root for the root field.\n"
			. "- Use only configured entity types and relation predicates from prompt.contract.\n"
			. "- Preserve facts, provenance, confidence, and configured predicate semantics from the raw model output.\n"
			. "- Do not invent facts or add unsupported entities or relations while repairing JSON syntax/shape.\n"
			. "- Candidate output is review-only; it must still pass strict validation before any fixture write path can use it.\n\n"
			. (string) $json;
	}

	/**
	 * Determine whether a validation failure is safe to send through one repair pass.
	 *
	 * @param array $validation Validation result.
	 * @return bool
	 */
	private static function validation_can_be_repaired( array $validation ): bool {
		$message = (string) ( $validation['message'] ?? '' );

		return str_contains( $message, 'must reference an entity in the payload' );
	}

	/**
	 * Parse a JSON object from a model response.
	 *
	 * @param string $raw Raw model output.
	 * @return array<string,mixed>
	 */
	private static function parse_json_payload( string $raw ): array {
		$text       = trim( $raw );
		$candidates = array( $text );
		if ( preg_match_all( '/```(?:json)?\s*(\{.*?\})\s*```/s', $text, $matches ) ) {
			$candidates = array_merge( $matches[1], $candidates );
		}
		$candidates = array_merge( $candidates, self::extract_json_object_candidates( $text ) );

		$json_error = '';
		foreach ( array_unique( $candidates ) as $candidate ) {
			$decoded = json_decode( trim( (string) $candidate ), true );
			if ( is_array( $decoded ) && self::is_graph_payload_candidate( $decoded ) ) {
				return array(
					'success' => true,
					'payload' => $decoded,
				);
			}

			$json_error = is_array( $decoded ) ? 'Decoded JSON object did not match graph payload shape.' : json_last_error_msg();
		}

		if ( '' === $json_error ) {
			$json_error = 'No JSON object candidate found.';
		}

		return array(
			'success'     => false,
			'message'     => 'AI returned non-JSON graph extraction output.',
			'json_error'  => $json_error,
			'raw_excerpt' => self::raw_output_excerpt( $raw ),
		);
	}

	/**
	 * Check whether a decoded JSON object looks like a graph extraction payload.
	 *
	 * @param array $payload Decoded JSON object.
	 * @return bool
	 */
	private static function is_graph_payload_candidate( array $payload ): bool {
		return array_key_exists( 'root', $payload ) || array_key_exists( 'entities', $payload ) || array_key_exists( 'relations', $payload );
	}

	/**
	 * Extract balanced JSON-object candidates from mixed model output.
	 *
	 * @param string $text Raw model output.
	 * @return array<int,string>
	 */
	private static function extract_json_object_candidates( string $text ): array {
		$candidates = array();
		$length     = strlen( $text );

		for ( $start = 0; $start < $length; ++$start ) {
			if ( '{' !== $text[ $start ] ) {
				continue;
			}

			$depth     = 0;
			$in_string = false;
			$escaped   = false;
			for ( $pos = $start; $pos < $length; ++$pos ) {
				$char = $text[ $pos ];

				if ( $in_string ) {
					if ( $escaped ) {
						$escaped = false;
						continue;
					}
					if ( '\\' === $char ) {
						$escaped = true;
						continue;
					}
					if ( '"' === $char ) {
						$in_string = false;
					}
					continue;
				}

				if ( '"' === $char ) {
					$in_string = true;
					continue;
				}

				if ( '{' === $char ) {
					++$depth;
				} elseif ( '}' === $char ) {
					--$depth;
					if ( 0 === $depth ) {
						$candidates[] = substr( $text, $start, $pos - $start + 1 );
						break;
					}
				}
			}
		}

		return $candidates;
	}

	/**
	 * Return a bounded raw-output excerpt for diagnostics.
	 *
	 * @param string $raw Raw model output.
	 * @return string
	 */
	private static function raw_output_excerpt( string $raw ): string {
		$excerpt = trim( preg_replace( '/\s+/', ' ', $raw ) ?? $raw );
		if ( strlen( $excerpt ) > 500 ) {
			return substr( $excerpt, 0, 500 ) . '...';
		}

		return $excerpt;
	}

	/**
	 * Fetch graph config for a root.
	 *
	 * @param string $root Root slug.
	 * @return array<string,mixed>
	 */
	private static function graph_config_for_root( string $root ): array {
		$brain = Intelligence_Wiki_Brains::get( $root );
		return (array) ( $brain['graph_config'] ?? array() );
	}

	/**
	 * Ensure the brain graph config is enabled and bounded enough to extract.
	 *
	 * @param array $config Normalized brain graph config.
	 * @return array<string,mixed>
	 */
	private static function validate_graph_config( array $config ): array {
		if ( empty( $config['enabled'] ) ) {
			return array(
				'success' => false,
				'message' => 'Wiki brain graph extraction is disabled for this root.',
			);
		}

		if ( 'configured' !== (string) ( $config['extraction_state'] ?? '' ) ) {
			return array(
				'success' => false,
				'message' => 'Wiki brain graph extraction is not configured for this root.',
			);
		}

		if ( empty( $config['entity_types'] ) || empty( $config['relation_predicates'] ) ) {
			return array(
				'success' => false,
				'message' => 'Wiki brain graph extraction requires entity types and relation predicates.',
			);
		}

		return array( 'success' => true );
	}

	/**
	 * Find the top-level wiki page that owns a root slug.
	 *
	 * @param string $root Root slug.
	 * @return WP_Post|null
	 */
	private static function find_root_post( string $root ) {
		$posts = get_posts( array(
			'name'           => $root,
			'post_type'      => 'wiki',
			'post_status'    => 'any',
			'post_parent'    => 0,
			'posts_per_page' => 1,
			'no_found_rows'  => true,
		) );

		return $posts[0] ?? null;
	}

	/**
	 * Select descendant wiki pages under one root.
	 *
	 * @param WP_Post $root_post Root wiki post.
	 * @param string  $root Root slug.
	 * @param int     $limit Maximum pages.
	 * @param bool    $rotate Whether to advance the per-root extraction cursor.
	 * @param array   $focus_terms Optional terms to prioritize in selected pages.
	 * @return array<int,array<string,mixed>>
	 */
	private static function select_pages( \WP_Post $root_post, string $root, int $limit, bool $rotate = false, array $focus_terms = array() ): array {
		$ids = Intelligence_Wiki_Helpers::expand_parent_subtree( (int) $root_post->ID );
		$ids = array_values( array_filter( $ids, static fn( int $id ): bool => $id !== (int) $root_post->ID ) );

		// Only published pages without a password feed the graph, which is
		// readable wherever the published wiki is.
		$posts = array();
		foreach ( $ids as $id ) {
			$post = get_post( $id );
			if ( $post instanceof \WP_Post && 'wiki' === (string) $post->post_type && 'publish' === (string) $post->post_status && empty( $post->post_password ) ) {
				$posts[] = $post;
			}
		}

		usort(
			$posts,
			static fn( \WP_Post $a, \WP_Post $b ): int => strcmp(
				Intelligence_Wiki_Helpers::build_path( $a ),
				Intelligence_Wiki_Helpers::build_path( $b )
			)
		);

		if ( $rotate && count( $posts ) > 1 ) {
			$offset = self::page_rotation_offset( $root, count( $posts ) );
			if ( $offset > 0 ) {
				$posts = array_merge( array_slice( $posts, $offset ), array_slice( $posts, 0, $offset ) );
			}
		}

		if ( ! empty( $focus_terms ) ) {
			$indexed_posts = array();
			foreach ( $posts as $index => $post ) {
				$article = Intelligence_Wiki_Helpers::format_article( $post );
				$plain   = Intelligence_Wiki_Helpers::to_plain_text( (string) $post->post_content );
				$focus   = self::focus_match( $post, (string) ( $article['path'] ?? $post->post_name ), $plain, $focus_terms );

				$indexed_posts[] = array(
					'index' => $index,
					'post'  => $post,
					'focus' => $focus,
				);
			}

			usort(
				$indexed_posts,
				static function ( array $a, array $b ): int {
					$score_compare = (int) $b['focus']['score'] <=> (int) $a['focus']['score'];
					return 0 !== $score_compare ? $score_compare : (int) $a['index'] <=> (int) $b['index'];
				}
			);

			$posts = array_map( static fn( array $entry ): \WP_Post => $entry['post'], $indexed_posts );
		}

		$pages = array();
		foreach ( $posts as $post ) {
			$article = Intelligence_Wiki_Helpers::format_article( $post );
			$plain   = Intelligence_Wiki_Helpers::to_plain_text( (string) $post->post_content );
			$path    = (string) ( $article['path'] ?? $post->post_name );
			if ( '' === trim( $plain ) ) {
				continue;
			}

			$focus = self::focus_match( $post, $path, $plain, $focus_terms );

			$pages[] = array(
				'id'         => (int) $post->ID,
				'title'      => (string) $post->post_title,
				'path'       => $path,
				'modified'   => (string) $post->post_modified,
				'content'    => (string) $post->post_content,
				'plain_text' => $plain,
				'sources'    => Intelligence_Wiki_Provenance::get_sources( (int) $post->ID ),
				'freshness'  => Intelligence_Wiki_Provenance::get_freshness( (int) $post->ID ),
				'selection'  => array(
					'focus_score'         => (int) $focus['score'],
					'matched_focus_terms' => (array) $focus['terms'],
				),
			);

			if ( count( $pages ) >= $limit ) {
				break;
			}
		}

		if ( $rotate && ! empty( $pages ) ) {
			self::advance_page_rotation_offset( $root, count( $posts ), count( $pages ) );
		}

		return $pages;
	}

	/**
	 * Normalize configured focus terms for graph page selection.
	 *
	 * @param array $terms Raw focus terms.
	 * @return array<int,string>
	 */
	private static function normalize_focus_terms( array $terms ): array {
		$normalized = array();
		foreach ( $terms as $term ) {
			$term = trim( strtolower( (string) $term ) );
			if ( '' !== $term ) {
				$normalized[] = $term;
			}
		}

		return array_values( array_unique( $normalized ) );
	}

	/**
	 * Score a page against configured focus terms.
	 *
	 * @param WP_Post $post Wiki post.
	 * @param string  $path Wiki path.
	 * @param string  $plain Plain text content.
	 * @param array   $focus_terms Normalized focus terms.
	 * @return array{score:int,terms:array<int,string>}
	 */
	private static function focus_match( \WP_Post $post, string $path, string $plain, array $focus_terms ): array {
		if ( empty( $focus_terms ) ) {
			return array(
				'score' => 0,
				'terms' => array(),
			);
		}

		$heading_text = strtolower( $path . ' ' . (string) $post->post_title );
		$body_text    = strtolower( $plain );
		$score        = 0;
		$matched      = array();

		foreach ( $focus_terms as $term ) {
			$heading_match = str_contains( $heading_text, $term );
			$body_match    = str_contains( $body_text, $term );
			if ( ! $heading_match && ! $body_match ) {
				continue;
			}

			$matched[] = $term;
			$score    += $heading_match ? 3 : 1;
			$score    += $body_match ? 1 : 0;
		}

		return array(
			'score' => $score,
			'terms' => array_values( array_unique( $matched ) ),
		);
	}

	/**
	 * Return the per-root page selection cursor.
	 *
	 * @param string $root Root slug.
	 * @param int    $count Candidate page count.
	 */
	private static function page_rotation_offset( string $root, int $count ): int {
		if ( $count < 2 || ! function_exists( 'get_option' ) ) {
			return 0;
		}

		$offsets = get_option( 'intelligence_wiki_graph_extraction_offsets', array() );
		if ( ! is_array( $offsets ) ) {
			$offsets = array();
		}

		return max( 0, (int) ( $offsets[ $root ] ?? 0 ) ) % $count;
	}

	/**
	 * Advance the per-root page selection cursor after an AI extraction pass.
	 *
	 * @param string $root Root slug.
	 * @param int    $count Candidate page count.
	 * @param int    $step Selected non-empty page count.
	 */
	private static function advance_page_rotation_offset( string $root, int $count, int $step ): void {
		if ( $count < 2 || $step < 1 || ! function_exists( 'get_option' ) || ! function_exists( 'update_option' ) ) {
			return;
		}

		$offsets = get_option( 'intelligence_wiki_graph_extraction_offsets', array() );
		if ( ! is_array( $offsets ) ) {
			$offsets = array();
		}

		$offsets[ $root ] = ( self::page_rotation_offset( $root, $count ) + $step ) % $count;
		update_option( 'intelligence_wiki_graph_extraction_offsets', $offsets, false );
	}

	/**
	 * Build the model-facing extraction prompt envelope.
	 *
	 * @param string $root Root slug.
	 * @param array  $brain Normalized brain.
	 * @param array  $config Normalized graph config.
	 * @return array<string,mixed>
	 */
	private static function build_prompt( string $root, array $brain, array $config ): array {
		$entity_types = (array) ( $config['entity_types'] ?? array() );
		$predicates   = (array) ( $config['relation_predicates'] ?? array() );

		return array(
			'instructions' => trim( (string) ( $config['extraction_prompt'] ?? '' ) ),
			'rubric'       => trim( (string) ( $config['rubric'] ?? '' ) ),
			'contract'     => array(
				'root'                   => $root,
				'schema'                 => Intelligence_Wiki_Graph_Schema::schema(),
				'entity_types'           => array_values( $entity_types ),
				'relation_predicates'    => array_values( $predicates ),
				'relation_metadata'      => (array) ( $config['extraction_policy']['relation_metadata'] ?? array() ),
				'decision_graph_profile' => (array) ( $config['decision_graph_profile'] ?? array() ),
				'confidence_floor'       => (float) ( $config['confidence_floor'] ?? 0.7 ),
				'dry_run_only'           => true,
				'provenance_required'    => true,
				'allowed_output_roots'   => array( $root ),
			),
			'brain'        => array(
				'root'          => $root,
				'display_title' => (string) ( $brain['display_title'] ?? $root ),
				'description'   => (string) ( $brain['description'] ?? '' ),
			),
		);
	}
}
