<?php
/**
 * Wiki Upsert Ability — intelligence/wiki-upsert
 *
 * Find-or-create-or-update a wiki article. When Data Machine is active the
 * final idempotent post write delegates to its generic `datamachine/upsert-post`
 * ability; on plain WordPress `direct_upsert()` performs the same write with
 * core post APIs. Intelligence owns wiki path and parent-stub resolution. The wiki-specific
 * concerns stay here:
 *
 *   1. Markdown storage contract. The `wiki` CPT stores raw markdown
 *      in `post_content` end-to-end (see `Intelligence_Wiki_Format`).
 *      Agent input lands in wp_posts verbatim.
 *   2. Per-agent / filtered status resolution via
 *      `Intelligence_Wiki_Helpers::resolve_create_status()`.
 *   3. `_datamachine_raw_source` postmeta still tracks the original
 *      markdown for compatibility with DM's hash-based dedupe path,
 *      even though post_content now holds the same bytes.
 *   4. Content hash computed over the markdown (the agent's input).
 *
 * Identity resolution priority: explicit `slug` (post ID, slug, or
 * slash-path) > derived slug from `title` within the resolved parent.
 * Multi-segment slash `parent` paths auto-create missing intermediate
 * nodes as empty stubs. Numeric IDs and
 * single-segment slugs keep fail-fast semantics.
 *
 * @package Intelligence\Abilities\Wiki
 * @since   0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__, 2 ) . '/class-intelligence-pending-actions.php';

require_once __DIR__ . '/class-wiki-mutation-outcome.php';

class Intelligence_Wiki_Upsert_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-upsert';
	public const TOOL_NAME = 'wiki_upsert';

	private const PENDING_ACTION_KIND                    = 'intelligence_wiki_generated_page_decision';
	private const PRIVATE_IDENTIFIER_PENDING_ACTION_KIND = 'intelligence_wiki_private_identifier_review';

	/**
	 * Register generated-page PendingAction handlers.
	 */
	public static function register_pending_action_handlers(): void {
		add_filter(
			'wp_agent_pending_action_handlers',
			static function ( $handlers ): array {
				if ( ! is_array( $handlers ) ) {
					$handlers = array();
				}

				if ( ! isset( $handlers[ self::PENDING_ACTION_KIND ] ) ) {
					$handlers[ self::PENDING_ACTION_KIND ] = Intelligence_Pending_Actions::handler( array( self::class, 'apply_pending_action' ), array( self::class, 'may_decide_pending_action' ) );
				}

				// Text with private identifiers can't be published by approval, only turned down.
				if ( ! isset( $handlers[ self::PRIVATE_IDENTIFIER_PENDING_ACTION_KIND ] ) ) {
					$handlers[ self::PRIVATE_IDENTIFIER_PENDING_ACTION_KIND ] = Intelligence_Pending_Actions::handler( null );
				}

				return $handlers;
			}
		);
	}

	/**
	 * Apply a generated-page PendingAction by replaying the staged upsert input.
	 */
	public static function apply_pending_action( array $apply_input ): array {
		$input = isset( $apply_input['input'] ) && is_array( $apply_input['input'] ) ? $apply_input['input'] : array();
		if ( empty( $input ) ) {
			return array(
				'success' => false,
				'error'   => 'Generated-page pending action is missing its upsert input.',
			);
		}

		return self::execute( $input );
	}

	/**
	 * Whether the current user may decide a generated page. Accepting needs `edit_pages`.
	 *
	 * @param \AgentsAPI\AI\Approvals\WP_Agent_Pending_Action $action    Staged page.
	 * @param bool                                            $accepting Whether the decision is to accept.
	 */
	public static function may_decide_pending_action( \AgentsAPI\AI\Approvals\WP_Agent_Pending_Action $action, bool $accepting ): bool {
		unset( $action );
		return ! $accepting || current_user_can( 'edit_pages' );
	}

	protected static function config(): array {
		return array(
			'label'         => __( 'Upsert Wiki Article', 'intelligence' ),
			// Per-article checks on top of the type-level capability.
			'write_targets' => array(
				'target'        => 'slug',
				'parent'        => 'parent',
				'status'        => 'status',
				'create_status' => true,
			),
			'description'   => __( 'Create or update a wiki article idempotently by title+parent or explicit slug. Multi-segment parent paths auto-create missing nodes.', 'intelligence' ),
			'input_schema'  => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'title', 'content' ),
				'properties'           => array(
					'title'             => array(
						'type'        => 'string',
						'description' => 'Article title. Derives slug when none supplied.',
					),
					'content'           => array(
						'type'        => 'string',
						'description' => 'Markdown content — replaces existing content when updating.',
					),
					'parent'            => array(
						'type'        => 'string',
						'description' => 'Parent slug, slug-path, or ID. Slash paths auto-create missing intermediate nodes.',
					),
					'slug'              => array(
						'type'        => 'string',
						'description' => 'Explicit slug/slug-path/ID to target — deterministic matching regardless of title drift.',
					),
					'status'            => array(
						'type'        => 'string',
						'description' => 'Post status override for create path (publish, private, draft, pending).',
					),
					'agent_slug'        => array(
						'type'        => 'string',
						'description' => 'Optional agent slug whose wiki_default_status config applies when status is omitted.',
					),
					'source_url'        => array(
						'type'        => 'string',
						'description' => 'Canonical source URL for the article.',
					),
					'original_date_gmt' => array(
						'type'        => 'string',
						'description' => 'Original source publication date in GMT.',
					),
					'provenance'        => array(
						'type'        => 'array',
						'description' => 'Optional source provenance records to attach to the page.',
						'items'       => Intelligence_Wiki_Upsert_Schema::source_record(),
					),
					'freshness'         => array(
						'type'        => 'object',
						'description' => 'Optional freshness metadata for generated-page refresh workflows.',
						'properties'  => Intelligence_Wiki_Upsert_Schema::freshness_properties(),
					),
					'generated_page'    => array(
						'type'        => 'object',
						'description' => 'Optional deterministic generated-page identity and quality-gate controls. target_path may be a full path under root, or root-relative when it matches the computed article target.',
						'properties'  => Intelligence_Wiki_Upsert_Schema::generated_page_properties(),
					),
					'quality_gates'     => array(
						'type'        => 'boolean',
						'description' => 'When true, reject or stage generated pages that lack identity, provenance, freshness, or useful content.',
					),
					'automated_write'   => array(
						'type'        => 'boolean',
						'description' => 'Set by automated callers such as pipeline handlers. Always runs the private-identifier review and never lowers a stored restricted source visibility label.',
					),
					'source_visibility' => array(
						'type'        => 'string',
						'enum'        => array( 'public', 'private-site', 'internal', 'source-restricted' ),
						'description' => 'Visibility applied to provenance records that are not already restricted. When restricted and no provenance is supplied, a placeholder source record carrying the label is stored so public reads stay closed.',
					),
					'scope_root'        => array(
						'type'        => 'string',
						'description' => 'Optional wiki root path. When set, identity resolution, slug reuse, similar-page matching, and reparenting are confined to this subtree.',
					),
					'owner_flow_id'     => array(
						'type'        => 'integer',
						'description' => 'Optional Data Machine flow ID. When present, the write may only update an existing article that this flow wrote; 0 allows no updates. New articles are unaffected.',
					),
				),
			),
			'output_schema' => array(
				'type'       => 'object',
				'properties' => array(
					'success'           => array(
						'type' => 'boolean',
					),
					'outcome'           => array(
						'type' => 'string',
						'enum' => array( 'rejected', 'committed', 'unknown' ),
					),
					'retry_safe'        => array( 'type' => 'boolean' ),
					'error_code'        => array( 'type' => 'string' ),
					'operation_id'      => array( 'type' => 'string' ),
					'operation'         => array(
						'type' => 'string',
						'enum' => array( 'provenance', 'freshness', 'generated_identity' ),
					),
					'recovery_required' => array( 'type' => 'boolean' ),
					'action'            => array(
						'type' => 'string',
						'enum' => array( 'created', 'updated', 'no_change', 'rejected', 'staged' ),
					),
					'message'           => array(
						'type' => 'string',
					),
					'article'           => array(
						'type' => 'object',
					),
				),
			),
			'annotations'   => array(
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => true,
			),
			'tool'          => array(
				'description' => 'Add or update a wiki article by title (+ optional parent path). Use for persistent knowledge: people, projects, decisions, ongoing topics. Idempotent — re-running with the same content returns no_change. Multi-segment parent paths auto-create missing intermediate nodes as empty stubs so AI-driven deep-tree generation works without pre-seeding.',
				'parameters'  => array(
					'title'             => array(
						'type'        => 'string',
						'description' => 'Article title — derives slug when none supplied.',
					),
					'content'           => array(
						'type'        => 'string',
						'description' => 'Markdown content.',
					),
					'parent'            => array(
						'type'        => 'string',
						'description' => 'Parent slug, slug-path, or ID. Slash paths auto-create missing intermediate nodes.',
					),
					'slug'              => array(
						'type'        => 'string',
						'description' => 'Optional explicit identifier for deterministic matching.',
					),
					'status'            => array(
						'type'        => 'string',
						'description' => 'Optional status override.',
					),
					'source_url'        => array(
						'type'        => 'string',
						'description' => 'Canonical source URL for the article.',
					),
					'original_date_gmt' => array(
						'type'        => 'string',
						'description' => 'Original source publication date in GMT.',
					),
					'provenance'        => array(
						'type'        => 'array',
						'description' => 'Optional source provenance records. Each record may include provider, source_id, url, source_visibility, principal, title, section, fetched_at, last_verified_at, confidence, and status.',
						'items'       => Intelligence_Wiki_Upsert_Schema::source_record(),
					),
					'freshness'         => array(
						'type'        => 'object',
						'description' => 'Optional freshness state: last_checked_at, last_updated_from_source_at, source_queries, topic_ids, stale_reason, refresh_priority, new_source_since_update.',
						'properties'  => Intelligence_Wiki_Upsert_Schema::freshness_properties(),
					),
					'generated_page'    => array(
						'type'        => 'object',
						'description' => 'Optional deterministic generated-page identity: root, canonical_source_id, source_hash, target_slug, target_path, and provenance. target_path may be the full root path or a root-relative path that matches the computed article target. Enables quality gates and duplicate policy seams.',
						'properties'  => Intelligence_Wiki_Upsert_Schema::generated_page_properties(),
					),
					'quality_gates'     => array(
						'type'        => 'boolean',
						'description' => 'When true, generated pages must pass provenance, freshness, path, content, and unsupported-claim checks before write.',
					),
				),
				'required'    => array( 'title', 'content' ),
			),
		);
	}

	public static function execute( array $input ): array {
		$mode = $input['terms_mode'] ?? 'merge';
		if ( ! in_array( $mode, array( 'replace', 'merge' ), true ) ) {
			return array(
				'success' => false,
				'code'    => 'invalid_terms_mode',
				'message' => 'Use replace or merge.',
			);
		}
		$terms = empty( $input['terms'] ) ? array() : Intelligence_Wiki_Helpers::normalize_terms( $input['terms'], true, ! empty( $input['create_missing_terms'] ) );
		if ( is_wp_error( $terms ) ) {
			return Intelligence_Wiki_Helpers::terms_error( $terms );
		}
		$title = trim( (string) ( $input['title'] ?? '' ) );
		$title = str_contains( $title, '<' ) ? trim( wp_strip_all_tags( $title ) ) : $title;
		if ( '' === $title ) {
			return array(
				'success' => false,
				'message' => 'Title is required for upsert.',
			);
		}

		if ( ! array_key_exists( 'content', $input ) ) {
			return array(
				'success' => false,
				'message' => 'Content is required for upsert.',
			);
		}

		$markdown = (string) $input['content'];
		if ( '' === trim( wp_strip_all_tags( $markdown ) ) ) {
			return array(
				'success' => false,
				'action'  => 'rejected',
				'message' => 'Wiki article content must not be blank. Use parent paths to create structural stubs implicitly.',
			);
		}

		$visibility_floor = self::visibility_floor_from_input( $input );
		if ( '' !== $visibility_floor && ! empty( $input['provenance'] ) && is_array( $input['provenance'] ) ) {
			$input['provenance'] = self::apply_visibility_floor( $input['provenance'], $visibility_floor );
		}

		// Wiki post_content is raw markdown. The agent's input lands in
		// wp_posts verbatim — see Intelligence_Wiki_Format for the
		// storage contract.

		// Hash the agent's input. Pre-collapse this comment warned about
		// lossy block round-trips; the round-trip is gone, but hashing
		// the input is still the right thing — the storage shape stays
		// stable across re-runs by definition, so the hash is too.
		$content_hash = '' === $markdown ? '' : hash( 'sha256', $markdown );

		// Build the upsert payload for DM's generic primitive. Identity
		// fields are filled in below depending on what the caller supplied.
		$dm_input = array(
			'post_type'      => 'wiki',
			'title'          => $title,
			'content'        => $markdown,
			'content_format' => 'markdown',
			'raw_source'     => $markdown,
			'content_hash'   => $content_hash,
			'post_status'    => Intelligence_Wiki_Helpers::resolve_create_status( $input ),
		);

		$source_url = self::source_url_from_input( $input );
		if ( '' !== $source_url ) {
			$dm_input['source_url']             = $source_url;
			$dm_input['add_source_attribution'] = true;
		}

		$original_date_gmt = self::original_date_from_input( $input );
		if ( '' !== $original_date_gmt ) {
			$dm_input['original_date_gmt'] = $original_date_gmt;
		}

		$parent_ref       = trim( (string) ( $input['parent'] ?? '' ) );
		$write_parent_ref = $parent_ref;
		$scope_root       = self::normalize_path( (string) ( $input['scope_root'] ?? '' ) );

		// Identity resolution. Preferred path: explicit slug/path/ID. Falls
		// back to deriving a slug from the title within the scope of the
		// resolved parent (DM's slug+parent_id strategy does the lookup).
		if ( ! empty( $input['slug'] ) ) {
			$slug_ref = (string) $input['slug'];

			if ( is_numeric( $slug_ref ) ) {
				$dm_input['post_id'] = (int) $slug_ref;
			} elseif ( str_contains( $slug_ref, '/' ) ) {
				// Path lookup uses Intelligence's wiki-typed resolver. Missing
				// paths create at the requested parent path instead of silently
				// flattening to a top-level leaf.
				$slug_path = self::normalize_path( $slug_ref );
				$resolved  = Intelligence_Wiki_Helpers::resolve_article_id( $slug_ref );
				if ( ! is_wp_error( $resolved ) ) {
					$dm_input['post_id'] = (int) $resolved;
				} else {
					$target_slug = self::path_basename( $slug_path );
					if ( '' !== $target_slug ) {
						$dm_input['slug'] = $target_slug;
						$write_parent_ref = self::path_parent( $slug_path );
					}
				}
			} else {
				$dm_input['slug'] = $slug_ref;
			}
		} else {
			$dm_input['slug'] = sanitize_title( $title );
		}

		$target_path = self::target_path_from_identity_inputs( $parent_ref, (string) ( $input['slug'] ?? '' ), $title );
		$root_path   = self::root_path_from_identity_inputs( $parent_ref, (string) ( $input['slug'] ?? '' ), $target_path );
		$identity    = array();

		if ( '' !== $scope_root ) {
			$scope_error = self::write_scope_error( $scope_root, $dm_input, $write_parent_ref );
			if ( '' !== $scope_error ) {
				return self::scope_rejection( $scope_error, $scope_root );
			}
		}

		if ( class_exists( 'Intelligence_Wiki_Provenance' ) && self::is_generated_page_input( $input ) ) {
			$identity    = self::build_generated_identity( $input, $root_path, $target_path, $content_hash );
			$target_path = self::apply_generated_target_path_to_write_input( $identity, $target_path, $dm_input, $write_parent_ref );
			$root_path   = self::root_path_from_identity_inputs( '', '', $target_path );

			if ( ! empty( $input['quality_gates'] ) ) {
				$quality = Intelligence_Wiki_Provenance::validate_generated_page( array(
					'identity'             => $identity,
					'provenance'           => $input['provenance'] ?? array(),
					'freshness'            => $input['freshness'] ?? array(),
					'title'                => $title,
					'content'              => $markdown,
					'minimum_useful_words' => (int) ( $input['generated_page']['minimum_useful_words'] ?? Intelligence_Wiki_Provenance::DEFAULT_MIN_USEFUL_WORDS ),
				) );

				if ( empty( $quality['success'] ) ) {
					return array(
						'success' => false,
						'action'  => 'rejected',
						'message' => 'Generated wiki article failed quality gates: ' . implode( ' ', $quality['errors'] ),
						'quality' => $quality,
					);
				}
			}

			$identity_matches = array_values( array_filter(
				Intelligence_Wiki_Provenance::find_posts_by_generated_identity( $identity ),
				static fn( $post_id ): bool => ! Intelligence_Wiki_Helpers::is_withheld( (int) $post_id )
			) );
			if ( '' !== $scope_root ) {
				// In-root matches are reusable. An out-of-root match is only
				// reusable when its stored identity places it inside this root,
				// so the write relocates it back under the root.
				$identity_matches = array_values( array_filter(
					$identity_matches,
					static fn( $post_id ): bool => Intelligence_Wiki_Helpers::is_within_write_root( (int) $post_id, $scope_root )
						|| self::stored_identity_within_root( (int) $post_id, $scope_root )
				) );
			}
			if ( empty( $dm_input['post_id'] ) && ! empty( $identity_matches ) ) {
				$dm_input['post_id'] = (int) $identity_matches[0];
				unset( $dm_input['slug'] );
				self::align_generated_match_to_target_path( $identity, $dm_input, $write_parent_ref );
			}
		}

		if ( class_exists( 'Intelligence_Wiki_Provenance' ) && ( ! empty( $input['quality_gates'] ) || ! empty( $input['automated_write'] ) ) ) {
			$private_identifier_findings = Intelligence_Wiki_Provenance::detect_private_identifiers( $markdown );
			if ( ! empty( $private_identifier_findings ) ) {
				$staged = self::stage_generated_page_private_identifier_review( $input, $identity, $private_identifier_findings );
				if ( ! empty( $staged['success'] ) ) {
					return array(
						'success'  => true,
						'action'   => 'staged',
						'message'  => 'Generated wiki article contains private identifiers and was staged for review.',
						'findings' => $private_identifier_findings,
						'pending'  => $staged,
					);
				}

				return array(
					'success'  => false,
					'action'   => 'rejected',
					'message'  => 'Generated wiki article contains private identifiers and requires review before publish.',
					'findings' => $private_identifier_findings,
					'pending'  => $staged,
				);
			}
		}

		if ( empty( $dm_input['post_id'] ) && class_exists( 'Intelligence_Wiki_Provenance' ) && ! empty( $input['provenance'] ) && is_array( $input['provenance'] ) ) {
			$existing_id = self::resolve_existing_post_by_provenance( $input['provenance'], '' !== $scope_root ? $scope_root : $root_path );
			if ( $existing_id > 0 && ! Intelligence_Wiki_Helpers::is_withheld( $existing_id ) ) {
				$dm_input['post_id'] = $existing_id;
				unset( $dm_input['slug'] );
				if ( ! empty( $identity ) ) {
					self::align_generated_match_to_target_path( $identity, $dm_input, $write_parent_ref );
				}
			}
		}

		if ( empty( $dm_input['post_id'] ) && class_exists( 'Intelligence_Wiki_Provenance' ) && self::is_generated_page_input( $input ) ) {
			$similar = Intelligence_Wiki_Provenance::find_similar_generated_pages( array(
				'root'        => $root_path,
				'title'       => $title,
				'target_path' => $target_path,
				'content'     => $markdown,
				// Feed provenance through so that durable canonical URLs (e.g.
				// GitHub PR/issue URLs) cited only in source records — not in
				// the article body — still flag a duplicate. Generic for any
				// generated wiki page; no source-lane logic.
				'provenance'  => is_array( $input['provenance'] ?? null ) ? $input['provenance'] : array(),
			) );
			$similar = array_values( array_filter(
				$similar,
				static fn( array $candidate ): bool => ! Intelligence_Wiki_Helpers::is_withheld( (int) ( $candidate['post_id'] ?? 0 ) )
			) );

			if ( ! empty( $similar ) ) {
				// Only in-root candidates may be reused; out-of-root matches
				// remain review signals and send the write to staging.
				$reusable          = '' === $scope_root ? $similar : array_values( array_filter(
					$similar,
					static fn( array $candidate ): bool => Intelligence_Wiki_Helpers::is_within_write_root( (int) ( $candidate['post_id'] ?? 0 ), $scope_root )
				) );
				$safe_decision     = empty( $reusable )
					? array( 'action' => 'manual_review' )
					: self::classify_generated_page_candidates( $reusable, $title, $target_path );
				$safe_candidate_id = (int) ( $safe_decision['post_id'] ?? 0 );
				if ( $safe_candidate_id > 0 ) {
					$dm_input['post_id'] = $safe_candidate_id;
					unset( $dm_input['slug'] );
					if ( ! empty( $identity ) ) {
						self::align_generated_match_to_target_path( $identity, $dm_input, $write_parent_ref );
					}
				} else {
					$staged = self::stage_generated_page_decision( $input, $identity, $similar );
					if ( ! empty( $staged['success'] ) ) {
						return array(
							'success'    => true,
							'action'     => 'staged',
							'message'    => 'Generated wiki article has similar existing pages and was staged for review.',
							'candidates' => $similar,
							'pending'    => $staged,
						);
					}

					return array(
						'success'    => false,
						'action'     => 'rejected',
						'message'    => 'Generated wiki article has similar existing pages and requires a merge/update decision before create.',
						'candidates' => $similar,
						'pending'    => $staged,
					);
				}
			}
		}

		// Re-check confinement after generated-page matching may have
		// retargeted the write, before any parent stub is created.
		if ( '' !== $scope_root ) {
			$scope_error = self::write_scope_error( $scope_root, $dm_input, $write_parent_ref );
			if ( '' !== $scope_error ) {
				return self::scope_rejection( $scope_error, $scope_root );
			}
		}

		// Updates keep the stored status unless the caller asked for one, and
		// automated writes never make an existing article more visible.
		$existing = self::existing_write_target( $dm_input, $write_parent_ref );
		if ( $existing instanceof \WP_Post && Intelligence_Wiki_Helpers::is_withheld( (int) $existing->ID ) ) {
			$requested = trim( (string) ( $input['slug'] ?? '' ) );
			return array(
				'success' => false,
				'action'  => 'rejected',
				'message' => Intelligence_Wiki_Post_Path_Resolver::not_found( '' !== $requested ? $requested : (string) $existing->post_name )->get_error_message(),
			);
		}
		if ( $existing instanceof \WP_Post ) {
			$dm_input['post_id']     = (int) $existing->ID;
			$dm_input['post_status'] = self::existing_post_status( $input, $existing );
		}

		// The target may have been matched by title + parent, provenance, or
		// generated identity rather than an explicit slug, so the caller's
		// per-article capabilities are checked against what was resolved.
		$resolved_parent_id = 0;
		if ( '' !== $write_parent_ref && '0' !== $write_parent_ref ) {
			$existing_parent    = Intelligence_Wiki_Helpers::resolve_article_id( $write_parent_ref );
			$resolved_parent_id = is_wp_error( $existing_parent ) ? 0 : (int) $existing_parent;
		}
		if ( $existing instanceof \WP_Post && array_key_exists( 'owner_flow_id', $input ) && ! self::written_by_flow( (int) $existing->ID, (int) $input['owner_flow_id'] ) ) {
			return array(
				'success'    => false,
				'action'     => 'rejected',
				'error_code' => 'intelligence_wiki_unowned_target',
				'message'    => sprintf(
					'Wiki article #%d (%s) was not written by this flow, so this write cannot update it. Choose a different title or parent_path, or mount the flow at a wiki root that owns this article.',
					(int) $existing->ID,
					Intelligence_Wiki_Helpers::build_path( $existing )
				),
			);
		}

		$allowed = self::authorize_resolved_write( $existing, (string) $dm_input['post_status'], $resolved_parent_id );
		if ( true !== $allowed ) {
			return array(
				'success'    => false,
				'action'     => 'rejected',
				'error_code' => $allowed->get_error_code(),
				'message'    => $allowed->get_error_message(),
			);
		}

		// Resolve the write parent only after generated-page preflight has had
		// a chance to reject or stage the write. Resolving slug paths creates
		// auto-stub wiki nodes, so doing it earlier leaves visible empty leaves
		// behind when the article never gets written.
		if ( '' !== $write_parent_ref && '0' !== $write_parent_ref ) {
			$resolved = Intelligence_Wiki_Helpers::resolve_write_parent( $write_parent_ref, (string) $dm_input['post_status'] );
			if ( is_wp_error( $resolved ) ) {
				return array(
					'success' => false,
					'message' => "Parent not found: {$write_parent_ref}",
				);
			}
			$dm_input['parent_id'] = (int) $resolved;
		}

		// Data Machine, when active, owns the generic idempotent post write
		// (identity reservations, content-format conversion, post tracking).
		// Plain WordPress installs take the direct write below.
		$delegate  = Intelligence_Runtime_Capabilities::has_data_machine() ? \wp_get_ability( 'datamachine/upsert-post' ) : null;
		$dm_result = is_object( $delegate ) ? $delegate->execute( $dm_input ) : self::direct_upsert( $dm_input );

		$outcome = Intelligence_Wiki_Mutation_Outcome::from_delegated_result( $dm_result, true );
		if ( empty( $outcome['success'] ) ) {
			if ( empty( $outcome['message'] ) ) {
				$outcome['message'] = is_array( $dm_result ) ? ( $dm_result['error'] ?? 'Upsert failed.' ) : 'Upsert did not return a result.';
			}
			return $outcome;
		}

		$post_id = (int) ( $dm_result['post_id'] ?? 0 );
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		if ( ! $post instanceof \WP_Post ) {
			return array_merge( array( 'message' => 'Upsert committed, but its article details could not be loaded.' ), $outcome );
		}

		$action = $dm_result['action'] ?? 'updated';

		$sources = array();
		$records = is_array( $input['provenance'] ?? null ) ? $input['provenance'] : array();
		if ( empty( $records ) && '' !== $visibility_floor && class_exists( 'Intelligence_Access_Provenance' ) && Intelligence_Access_Provenance::is_restricted_visibility( $visibility_floor ) ) {
			$records = array( self::placeholder_source_record( $visibility_floor ) );
		}
		if ( class_exists( 'Intelligence_Wiki_Provenance' ) && ! empty( $records ) ) {
			foreach ( $records as $record ) {
				if ( is_array( $record ) ) {
					$source = Intelligence_Wiki_Provenance::upsert_source( $post_id, $record, ! empty( $input['automated_write'] ) );
					if ( is_wp_error( $source ) ) {
						return self::post_effect_failure( $outcome, 'provenance', $source );
					}
					$sources[] = $source;
				}
			}
		}

		$freshness = array();
		if ( class_exists( 'Intelligence_Wiki_Provenance' ) && ! empty( $input['freshness'] ) && is_array( $input['freshness'] ) ) {
			$freshness = Intelligence_Wiki_Provenance::mark_freshness( $post_id, $input['freshness'] );
			if ( is_wp_error( $freshness ) ) {
				return self::post_effect_failure( $outcome, 'freshness', $freshness );
			}
		}

		$generated_identity = array();
		if ( class_exists( 'Intelligence_Wiki_Provenance' ) && ! empty( $identity ) ) {
			$generated_identity = Intelligence_Wiki_Provenance::mark_generated_identity( $post_id, $identity );
			if ( is_wp_error( $generated_identity ) ) {
				return self::post_effect_failure( $outcome, 'generated_identity', $generated_identity );
			}
		}

		$assigned = empty( $terms ) ? true : Intelligence_Wiki_Helpers::apply_terms( $post_id, $terms, $mode );
		if ( is_wp_error( $assigned ) ) {
			return self::post_effect_failure( $outcome, 'assign_terms', $assigned );
		}
		$article = Intelligence_Wiki_Helpers::format_article( $post );
		if ( ! empty( $sources ) ) {
			$article['sources'] = Intelligence_Wiki_Provenance::get_sources( $post_id );
		}
		if ( ! empty( $freshness ) ) {
			$article['freshness'] = $freshness;
		}
		if ( ! empty( $generated_identity ) ) {
			$article['generated_identity'] = $generated_identity;
		}

		return array_merge( array(
			'success'    => true,
			'outcome'    => 'committed',
			'retry_safe' => true,
			'action'     => $action,
			'message'    => 'no_change' === $action
				? "No change: {$post->post_title}"
				: ucfirst( $action ) . " wiki article: {$post->post_title}",
			'article'    => $article,
		), $outcome );
	}

	/**
	 * Idempotent wiki post write using plain WordPress post APIs.
	 *
	 * Used when Data Machine's `datamachine/upsert-post` is not available.
	 * Mirrors its contract for the wiki payload: identity by `post_id` or
	 * slug + parent, content-hash dedupe (`no_change`), markdown source
	 * attribution, and the same hash/raw-source/source-url meta keys so a
	 * later Data Machine activation keeps deduping existing articles.
	 *
	 * @param array $input Write payload built by execute().
	 * @return array|\WP_Error `{ success, action, post_id }` or a write error.
	 */
	private static function direct_upsert( array $input ) {
		$title             = (string) $input['title'];
		$content           = (string) $input['content'];
		$raw_source        = (string) ( $input['raw_source'] ?? '' );
		$content_hash      = (string) ( $input['content_hash'] ?? '' );
		$post_status       = (string) $input['post_status'];
		$slug              = sanitize_title( (string) ( $input['slug'] ?? '' ) );
		$parent_id         = (int) ( $input['parent_id'] ?? 0 );
		$source_url        = (string) ( $input['source_url'] ?? '' );
		$original_date_gmt = (string) ( $input['original_date_gmt'] ?? '' );

		if ( ! empty( $input['add_source_attribution'] ) && '' !== $source_url && ! str_contains( $content, $source_url ) ) {
			$attribution  = "\n\n**Source:** [{$source_url}]({$source_url})";
			$content     .= $attribution;
			$raw_source   = '' === $raw_source ? '' : $raw_source . $attribution;
			$content_hash = '' === $content_hash ? '' : hash( 'sha256', $content );
		}

		$existing_id = (int) ( $input['post_id'] ?? 0 );
		if ( $existing_id > 0 ) {
			$existing = get_post( $existing_id );
			if ( ! $existing instanceof \WP_Post || 'wiki' !== $existing->post_type ) {
				return new \WP_Error(
					'not_found',
					sprintf( 'Wiki article #%d not found.', $existing_id ),
					array(
						'outcome'    => 'rejected',
						'retry_safe' => true,
					)
				);
			}
		} elseif ( '' !== $slug ) {
			$matches     = get_posts( array(
				'post_type'      => 'wiki',
				'post_status'    => 'any',
				'name'           => $slug,
				'post_parent'    => $parent_id,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			) );
			$existing_id = empty( $matches ) ? 0 : (int) $matches[0];
		}

		$post = $existing_id > 0 ? get_post( $existing_id ) : null;
		if ( $post instanceof \WP_Post && '' !== $content_hash
			&& get_post_meta( $existing_id, '_datamachine_content_hash', true ) === $content_hash
			&& ( $parent_id <= 0 || (int) $post->post_parent === $parent_id )
			&& ( '' === $slug || $post->post_name === $slug )
			&& $post->post_status === $post_status ) {
			return array(
				'success' => true,
				'action'  => 'no_change',
				'post_id' => $existing_id,
			);
		}

		$meta = array();
		if ( '' !== $content_hash ) {
			$meta['_datamachine_content_hash'] = $content_hash;
		}
		if ( '' !== $raw_source ) {
			$meta['_datamachine_raw_source'] = wp_slash( $raw_source );
		}
		if ( '' !== $source_url ) {
			$meta['_datamachine_source_url'] = $source_url;
		}
		if ( '' !== $original_date_gmt ) {
			$meta['_datamachine_original_date_gmt'] = $original_date_gmt;
		}

		$post_data = array(
			'post_type'    => 'wiki',
			'post_title'   => wp_slash( $title ),
			'post_content' => wp_slash( $content ),
			'post_status'  => $post_status,
			'meta_input'   => $meta,
		);
		if ( '' !== $slug ) {
			$post_data['post_name'] = $slug;
		}
		if ( $parent_id > 0 ) {
			$post_data['post_parent'] = $parent_id;
		}
		if ( '' !== $original_date_gmt ) {
			$post_data['post_date_gmt'] = $original_date_gmt;
			$post_data['post_date']     = get_date_from_gmt( $original_date_gmt );
		}

		if ( $post instanceof \WP_Post ) {
			$post_data['ID'] = $existing_id;
			$written         = wp_update_post( $post_data, true );
			$action          = 'updated';
		} else {
			$post_data['comment_status'] = 'closed';
			$post_data['ping_status']    = 'closed';
			$written                     = wp_insert_post( $post_data, true );
			$action                      = 'created';
		}

		if ( is_wp_error( $written ) ) {
			return $written;
		}

		return array(
			'success' => true,
			'action'  => $action,
			'post_id' => (int) $written,
		);
	}

	/**
	 * Whether a Data Machine flow wrote an article (post-tracking meta).
	 *
	 * @param int $post_id Wiki article ID.
	 * @param int $flow_id Data Machine flow ID.
	 * @return bool
	 */
	private static function written_by_flow( int $post_id, int $flow_id ): bool {
		return $flow_id > 0 && $post_id > 0 && (int) get_post_meta( $post_id, '_datamachine_post_flow_id', true ) === $flow_id;
	}

	/**
	 * Find the existing article a pending write will update, without creating parents.
	 *
	 * Mirrors the identity rule of both write paths: explicit post ID first,
	 * then slug under the (already existing) parent.
	 *
	 * @param array  $dm_input         Pending write payload.
	 * @param string $write_parent_ref Parent reference resolved after preflight.
	 * @return \WP_Post|null Existing article, or null for a create.
	 */
	public static function existing_write_target( array $dm_input, string $write_parent_ref ): ?\WP_Post {
		$post_id = (int) ( $dm_input['post_id'] ?? 0 );
		if ( $post_id > 0 ) {
			$post = get_post( $post_id );
			return $post instanceof \WP_Post && 'wiki' === $post->post_type ? $post : null;
		}

		$slug = sanitize_title( (string) ( $dm_input['slug'] ?? '' ) );
		if ( '' === $slug ) {
			return null;
		}

		$parent_ref = trim( $write_parent_ref );
		$parent_id  = 0;
		if ( '' !== $parent_ref && '0' !== $parent_ref ) {
			$parent = Intelligence_Wiki_Helpers::resolve_article_id( $parent_ref );
			if ( is_wp_error( $parent ) ) {
				// The parent does not exist yet, so neither does the article.
				return null;
			}
			$parent_id = (int) $parent;
		}

		$matches = get_posts( array(
			'post_type'      => 'wiki',
			'post_status'    => 'any',
			'name'           => $slug,
			'post_parent'    => $parent_id,
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'no_found_rows'  => true,
		) );
		if ( empty( $matches ) ) {
			return null;
		}

		$post = get_post( (int) $matches[0] );
		return $post instanceof \WP_Post ? $post : null;
	}

	/**
	 * Status to write onto an existing article.
	 *
	 * Without an explicit `status` the stored status is kept (as
	 * `wiki-update` does); the create default never applies to updates.
	 * Automated writes may lower visibility but never raise it.
	 *
	 * @param array    $input    Ability input.
	 * @param \WP_Post $existing Existing article.
	 * @return string Status to write.
	 */
	private static function existing_post_status( array $input, \WP_Post $existing ): string {
		$stored = (string) $existing->post_status;
		if ( ! isset( $input['status'] ) && self::status_visibility_rank( $stored ) > 0 ) {
			return $stored;
		}

		$requested = Intelligence_Wiki_Helpers::resolve_create_status( $input );
		if ( empty( $input['automated_write'] ) || self::status_visibility_rank( $requested ) <= self::status_visibility_rank( $stored ) ) {
			return $requested;
		}

		return self::status_visibility_rank( $stored ) > 0 ? $stored : 'draft';
	}

	/**
	 * Rank a post status by how widely it exposes the article.
	 *
	 * 3 = public now or later, 2 = private, 1 = other non-public statuses,
	 * 0 = trash / auto-draft (never kept on update).
	 *
	 * @param string $status Post status.
	 * @return int Visibility rank.
	 */
	private static function status_visibility_rank( string $status ): int {
		if ( 'publish' === $status || 'future' === $status ) {
			return 3;
		}
		if ( 'private' === $status ) {
			return 2;
		}
		if ( '' === $status || 'trash' === $status || 'auto-draft' === $status ) {
			return 0;
		}

		return 1;
	}

	/**
	 * Report a committed primary write whose required post-effect is unknown.
	 *
	 * @param array     $outcome Primary persistence outcome.
	 * @param string    $operation Failed post-effect name.
	 * @param \WP_Error $error Failed post-effect error.
	 */
	private static function post_effect_failure( array $outcome, string $operation, \WP_Error $error ): array {
		return array_merge(
			$outcome,
			array(
				'success'           => false,
				'outcome'           => 'unknown',
				'retry_safe'        => false,
				'error_code'        => (string) $error->get_error_code(),
				'message'           => $error->get_error_message(),
				'operation'         => $operation,
				'recovery_required' => true,
			)
		);
	}

	/**
	 * Resolve the caller-supplied visibility floor, or '' when none applies.
	 */
	private static function visibility_floor_from_input( array $input ): string {
		if ( ! class_exists( 'Intelligence_Access_Provenance' ) || empty( $input['source_visibility'] ) ) {
			return '';
		}

		$visibility = Intelligence_Access_Provenance::normalize_visibility( $input['source_visibility'] );

		return Intelligence_Access_Provenance::VISIBILITY_UNKNOWN === $visibility ? '' : $visibility;
	}

	/**
	 * Apply a visibility floor to provenance records.
	 *
	 * Records already carrying a restricted label keep it; every other record
	 * (public, missing, or unknown) takes the floor.
	 *
	 * @param array  $records    Raw provenance records.
	 * @param string $visibility Normalized visibility floor.
	 * @return array
	 */
	private static function apply_visibility_floor( array $records, string $visibility ): array {
		foreach ( $records as $index => $record ) {
			if ( ! is_array( $record ) ) {
				continue;
			}

			if ( Intelligence_Access_Provenance::is_restricted_visibility( $record['source_visibility'] ?? $record['visibility'] ?? '' ) ) {
				continue;
			}

			unset( $record['visibility'] );
			$record['source_visibility'] = $visibility;
			$records[ $index ]           = $record;
		}

		return $records;
	}

	/**
	 * Source record stored when a restricted write supplies no provenance.
	 *
	 * Carries no source ID or URL, so it never matches other pages during
	 * provenance-based identity resolution.
	 */
	private static function placeholder_source_record( string $visibility ): array {
		return array(
			'provider'          => 'intelligence',
			'title'             => 'Automated wiki write',
			'source_visibility' => $visibility,
		);
	}

	/**
	 * Check that a pending write stays inside the confined wiki root.
	 *
	 * Covers the matched post (numeric slug, resolved slug path, provenance,
	 * generated-identity, or similar-page match) and the path the article will
	 * land at (parent plus leaf slug), including top-level creates.
	 *
	 * @param string $scope_root       Normalized root path.
	 * @param array  $dm_input         Pending write payload.
	 * @param string $write_parent_ref Parent reference resolved after preflight.
	 * @return string Error message, or empty string when the write is in scope.
	 */
	private static function write_scope_error( string $scope_root, array $dm_input, string $write_parent_ref ): string {
		$post_id    = (int) ( $dm_input['post_id'] ?? 0 );
		$parent_ref = trim( $write_parent_ref );
		$has_parent = '' !== $parent_ref && '0' !== $parent_ref;
		$leaf       = sanitize_title( (string) ( $dm_input['slug'] ?? '' ) );

		if ( $post_id > 0 ) {
			$post = get_post( $post_id );
			if ( ! $post instanceof \WP_Post ) {
				return sprintf( 'Wiki article #%d was not found inside the write root /%s.', $post_id, $scope_root );
			}

			$in_root = Intelligence_Wiki_Helpers::is_within_write_root( $post_id, $scope_root );
			if ( ! $in_root && ( ! $has_parent || ! self::stored_identity_within_root( $post_id, $scope_root ) ) ) {
				return sprintf( 'Wiki article #%d is outside the write root /%s.', $post_id, $scope_root );
			}

			if ( ! $has_parent ) {
				// Updating an in-root post in place.
				return '';
			}

			if ( '' === $leaf ) {
				$leaf = (string) $post->post_name;
			}
		}

		$parent_path = '';
		if ( $has_parent ) {
			if ( ctype_digit( $parent_ref ) ) {
				$parent = get_post( (int) $parent_ref );
				if ( ! $parent instanceof \WP_Post || 'wiki' !== $parent->post_type ) {
					return sprintf( 'Parent %s is outside the write root /%s.', $parent_ref, $scope_root );
				}
				$parent_path = Intelligence_Wiki_Helpers::build_path( $parent );
			} else {
				$parent_path = $parent_ref;
			}
		}

		// The written article lands at parent/leaf: it must be the root itself
		// or sit below it.
		$target = trim( $parent_path . '/' . $leaf, '/' );
		if ( '' !== $leaf && Intelligence_Wiki_Helpers::is_within_write_root( $target, $scope_root ) ) {
			return '';
		}

		return sprintf( 'Wiki path %s is outside the write root /%s.', '' !== $target ? $target : '(top level)', $scope_root );
	}

	/**
	 * Whether a post's stored generated identity targets a path inside the root.
	 *
	 * Such a post was generated for this root, so a confined write may move it
	 * back under the root. The landing path is still checked separately.
	 */
	private static function stored_identity_within_root( int $post_id, string $scope_root ): bool {
		if ( ! class_exists( 'Intelligence_Wiki_Provenance' ) ) {
			return false;
		}

		$stored = Intelligence_Wiki_Provenance::get_generated_identity( $post_id );
		$path   = self::normalize_path( (string) ( $stored['target_path'] ?? '' ) );

		return '' !== $path && Intelligence_Wiki_Helpers::is_within_write_root( $path, $scope_root );
	}

	/**
	 * Build the rejection returned when a confined write leaves its root.
	 */
	private static function scope_rejection( string $message, string $scope_root ): array {
		return array(
			'success'    => false,
			'outcome'    => 'rejected',
			'retry_safe' => true,
			'action'     => 'rejected',
			'error_code' => 'wiki_write_outside_root',
			'message'    => $message,
			'scope_root' => $scope_root,
		);
	}

	/**
	 * Resolve an existing generated article from source provenance.
	 *
	 * @param array<int,array> $records   Incoming source provenance records.
	 * @param string           $root_path Optional root path scope.
	 * @return int Matching post ID, or 0 when none is found.
	 */
	private static function resolve_existing_post_by_provenance( array $records, string $root_path ): int {
		foreach ( $records as $record ) {
			$matches = Intelligence_Wiki_Provenance::find_posts_by_source( $record, $root_path );
			if ( ! empty( $matches ) ) {
				return (int) $matches[0];
			}
		}

		return 0;
	}

	/**
	 * Make generated-page target_path authoritative for the actual write target.
	 *
	 * Agents sometimes send a broad slug such as the mounted root while also
	 * supplying a precise generated_page.target_path. The generated identity is
	 * the durable target contract; if it points below the root, write there
	 * instead of letting slug+parent resolution update the root page.
	 *
	 * @param array  $identity    Normalized generated-page identity.
	 * @param string $target_path Current computed write target path.
	 * @param array  $dm_input    Data Machine upsert input, mutated when needed.
	 * @param string $write_parent_ref Parent reference to resolve after preflight.
	 * @return string Effective generated write target path.
	 */
	private static function apply_generated_target_path_to_write_input( array $identity, string $target_path, array &$dm_input, string &$write_parent_ref ): string {
		$identity_path = self::normalize_path( (string) ( $identity['target_path'] ?? '' ) );
		$target_path   = self::normalize_path( $target_path );

		if ( ! empty( $dm_input['post_id'] ) ) {
			return $target_path;
		}

		if ( '' === $identity_path || $identity_path === $target_path ) {
			return $target_path;
		}

		$parent_path = self::path_parent( $identity_path );
		$target_slug = self::path_basename( $identity_path );
		if ( '' === $target_slug ) {
			return $target_path;
		}

		unset( $dm_input['post_id'] );
		$dm_input['slug'] = $target_slug;
		$write_parent_ref = $parent_path;

		return $identity_path;
	}

	/**
	 * Keep matched generated pages at their deterministic target path.
	 *
	 * Existing-source matches still name the same article, but the stored post may
	 * predate generated target paths or may have leaked outside the mounted root.
	 * When the generated identity points elsewhere, preserve the matched post ID
	 * and update its slug/parent on the Data Machine upsert.
	 *
	 * @param array  $identity         Normalized generated-page identity.
	 * @param array  $dm_input         Data Machine upsert input, mutated when needed.
	 * @param string $write_parent_ref Parent reference to resolve after preflight.
	 */
	private static function align_generated_match_to_target_path( array $identity, array &$dm_input, string &$write_parent_ref ): void {
		$post_id = (int) ( $dm_input['post_id'] ?? 0 );
		if ( $post_id <= 0 ) {
			return;
		}

		$identity_path = self::normalize_path( (string) ( $identity['target_path'] ?? '' ) );
		if ( '' === $identity_path ) {
			return;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		$current_path = self::normalize_path( Intelligence_Wiki_Helpers::build_path( $post ) );
		if ( $current_path === $identity_path ) {
			return;
		}

		$target_slug = self::path_basename( $identity_path );
		if ( '' === $target_slug ) {
			return;
		}

		$dm_input['slug'] = $target_slug;
		$write_parent_ref = self::path_parent( $identity_path );
	}

	/**
	 * Resolve canonical source URL from direct input or provenance.
	 *
	 * @param array $input Wiki upsert input.
	 * @return string Source URL or empty string.
	 */
	private static function source_url_from_input( array $input ): string {
		$url = esc_url_raw( (string) ( $input['source_url'] ?? '' ) );
		if ( '' !== $url ) {
			return $url;
		}

		$records = is_array( $input['provenance'] ?? null ) ? $input['provenance'] : array();
		foreach ( $records as $record ) {
			if ( ! is_array( $record ) ) {
				continue;
			}

			$url = esc_url_raw( (string) ( $record['url'] ?? $record['source_url'] ?? '' ) );
			if ( '' !== $url ) {
				return $url;
			}
		}

		return '';
	}

	/**
	 * Resolve original source date from direct input or freshness metadata.
	 *
	 * @param array $input Wiki upsert input.
	 * @return string Date string or empty string.
	 */
	private static function original_date_from_input( array $input ): string {
		$date = trim( (string) ( $input['original_date_gmt'] ?? '' ) );
		if ( '' !== $date ) {
			return $date;
		}

		$freshness = is_array( $input['freshness'] ?? null ) ? $input['freshness'] : array();
		foreach ( array( 'source_published_at', 'published_at', 'last_updated_from_source_at' ) as $key ) {
			$date = trim( (string) ( $freshness[ $key ] ?? '' ) );
			if ( '' !== $date ) {
				return $date;
			}
		}

		return '';
	}

	/**
	 * Pick the one generated-page candidate that safely names this target.
	 *
	 * Fuzzy matches and shared canonical URLs are useful review signals. A
	 * deterministic text match can still be applied when it points at a single
	 * existing page that clearly names the same target: exact title/path,
	 * exact title/slug in a different branch, or same-parent slug/title variants
	 * such as an added descriptive suffix.
	 *
	 * @param array<int,array> $candidates  Similar generated-page candidates.
	 * @param string           $title       Incoming title.
	 * @param string           $target_path Incoming normalized target path.
	 * @return array<string,mixed> Safe decision: update with post_id, or manual_review.
	 */
	public static function classify_generated_page_candidates( array $candidates, string $title, string $target_path ): array {
		$normalized_title = sanitize_title( $title );
		$normalized_path  = self::normalize_path( $target_path );
		$target_parent    = self::path_parent( $normalized_path );
		$target_slug      = self::path_basename( $normalized_path );
		$matches          = array();

		foreach ( $candidates as $candidate ) {
			$post_id = (int) ( $candidate['post_id'] ?? 0 );
			if ( $post_id <= 0 ) {
				continue;
			}

			$candidate_title = sanitize_title( (string) ( $candidate['title'] ?? '' ) );
			$candidate_path  = self::normalize_path( (string) ( $candidate['path'] ?? '' ) );
			if ( $candidate_title === $normalized_title && $candidate_path === $normalized_path ) {
				$matches[ $post_id ] = 'exact_path';
				continue;
			}

			if ( 'canonical_url' === (string) ( $candidate['match_signal'] ?? '' ) && ! empty( $candidate['shared_urls'] ) ) {
				$matches[ $post_id ] = 'canonical_url';
				continue;
			}

			if ( 'text_similarity' !== (string) ( $candidate['match_signal'] ?? '' ) ) {
				continue;
			}

			$candidate_parent = self::path_parent( $candidate_path );
			$candidate_slug   = self::path_basename( $candidate_path );
			$title_score      = (float) ( $candidate['title_score'] ?? 0.0 );
			$path_score       = (float) ( $candidate['path_score'] ?? 0.0 );

			if ( $candidate_title === $normalized_title && $candidate_slug === $target_slug ) {
				$matches[ $post_id ] = 'title_slug';
				continue;
			}

			if ( $candidate_parent === $target_parent
				&& $title_score >= 0.8
				&& $path_score >= 0.88
				&& self::is_slug_variant( $target_slug, $candidate_slug ) ) {
				$matches[ $post_id ] = 'slug_variant';
			}
		}

		if ( 1 !== count( $matches ) ) {
			return array(
				'action' => 'manual_review',
				'reason' => empty( $matches ) ? 'no_safe_match' : 'multiple_safe_matches',
			);
		}

		$post_id = (int) array_key_first( $matches );
		return array(
			'action'  => 'update',
			'post_id' => $post_id,
			'reason'  => $matches[ $post_id ],
		);
	}

	/**
	 * Return the parent segment of a normalized slash path.
	 */
	private static function path_parent( string $path ): string {
		$parts = explode( '/', trim( $path, '/' ) );
		array_pop( $parts );
		return implode( '/', $parts );
	}

	/**
	 * Return the final segment of a normalized slash path.
	 */
	private static function path_basename( string $path ): string {
		$parts = explode( '/', trim( $path, '/' ) );
		return (string) end( $parts );
	}

	/**
	 * Whether two slugs are deterministic variants of the same target.
	 */
	private static function is_slug_variant( string $left, string $right ): bool {
		if ( '' === $left || '' === $right || $left === $right ) {
			return $left === $right;
		}

		return str_starts_with( $left, $right . '-' ) || str_starts_with( $right, $left . '-' );
	}

	/**
	 * Derive a safe wiki root scope from parent or slug path inputs.
	 *
	 * @param string $parent_ref Parent path or ID from the caller.
	 * @param string $slug_ref   Optional explicit slug/path/ID.
	 * @return string Root path slug, or empty string when not derivable.
	 */
	private static function root_path_from_identity_inputs( string $parent_ref, string $slug_ref, string $target_path = '' ): string {
		foreach ( array( $target_path, $slug_ref, $parent_ref ) as $candidate ) {
			$candidate = trim( $candidate, '/' );
			if ( '' === $candidate || is_numeric( $candidate ) ) {
				continue;
			}

			$parts = array_values( array_filter( array_map( 'trim', explode( '/', $candidate ) ) ) );
			if ( ! empty( $parts ) ) {
				return sanitize_title( (string) $parts[0] );
			}
		}

		return '';
	}

	/**
	 * Determine whether generated-page policy should run for this upsert.
	 *
	 * @param array $input Ability input.
	 */
	private static function is_generated_page_input( array $input ): bool {
		return ! empty( $input['generated_page'] ) || ! empty( $input['quality_gates'] );
	}

	/**
	 * Compose the intended target path from parent/slug/title inputs.
	 */
	private static function target_path_from_identity_inputs( string $parent_ref, string $slug_ref, string $title ): string {
		if ( '' !== trim( $slug_ref ) && ! is_numeric( $slug_ref ) ) {
			$path = trim( $slug_ref, '/' );
			if ( str_contains( $path, '/' ) ) {
				return self::normalize_path( $path );
			}

			return self::normalize_path( trim( $parent_ref, '/' ) . '/' . $path );
		}

		return self::normalize_path( trim( $parent_ref, '/' ) . '/' . sanitize_title( $title ) );
	}

	/**
	 * Build the deterministic generated-page identity from source and target inputs.
	 */
	private static function build_generated_identity( array $input, string $root_path, string $target_path, string $content_hash ): array {
		$config     = is_array( $input['generated_page'] ?? null ) ? $input['generated_page'] : array();
		$provenance = array_values( array_filter( (array) ( $input['provenance'] ?? array() ), 'is_array' ) );
		$source_id  = (string) ( $config['canonical_source_id'] ?? '' );
		if ( '' === $source_id && ! empty( $provenance ) ) {
			$first     = Intelligence_Wiki_Provenance::normalize_source_record( $provenance[0] );
			$source_id = self::canonical_source_id_from_record( $first );
		}

		$identity = array_merge( $config, array(
			'root'                => (string) ( $config['root'] ?? $root_path ),
			'canonical_source_id' => $source_id,
			'source_hash'         => (string) ( $config['source_hash'] ?? $content_hash ),
			'target_slug'         => sanitize_title( (string) ( $config['target_slug'] ?? basename( $target_path ) ) ),
			'target_path'         => self::normalize_generated_target_path( (string) ( $config['target_path'] ?? '' ), (string) ( $config['root'] ?? $root_path ), $target_path ),
			'provenance'          => $provenance,
		) );

		return Intelligence_Wiki_Provenance::normalize_generated_identity( $identity );
	}

	/**
	 * Canonicalize generated-page target paths against the computed write target.
	 */
	private static function normalize_generated_target_path( string $supplied_path, string $root_path, string $target_path ): string {
		$supplied_path = self::normalize_path( $supplied_path );
		$root_path     = self::normalize_path( $root_path );
		$target_path   = self::normalize_path( $target_path );

		if ( '' === $supplied_path ) {
			return $target_path;
		}

		if ( '' !== $root_path && $supplied_path !== $root_path && 0 !== strpos( $supplied_path, $root_path . '/' ) ) {
			$root_relative = self::normalize_path( $root_path . '/' . $supplied_path );
			if ( $root_relative === $target_path ) {
				return $root_relative;
			}
		}

		return $supplied_path;
	}

	/**
	 * Build a canonical source ID from a normalized provenance record.
	 */
	private static function canonical_source_id_from_record( array $record ): string {
		$provider  = (string) ( $record['provider'] ?? '' );
		$source_id = (string) ( $record['source_id'] ?? '' );
		if ( '' !== $source_id ) {
			return '' !== $provider ? $provider . ':' . $source_id : $source_id;
		}

		$url = (string) ( $record['url'] ?? '' );
		if ( '' !== $url ) {
			return '' !== $provider ? $provider . ':' . $url : $url;
		}

		$title = (string) ( $record['title'] ?? '' );
		return '' !== $provider ? $provider . ':' . $title : $title;
	}

	/**
	 * Normalize a slash path without creating empty path segments.
	 */
	private static function normalize_path( string $path ): string {
		$parts = array_values( array_filter( array_map(
			static fn( string $part ): string => sanitize_title( $part ),
			explode( '/', trim( $path, '/' ) )
		) ) );

		return implode( '/', $parts );
	}

	/**
	 * Stage an ambiguous generated-page create through Data Machine PendingActions.
	 *
	 * @param array $input      Original upsert input.
	 * @param array $identity   Generated-page identity.
	 * @param array $candidates Similar existing pages.
	 * @return array
	 */
	private static function stage_generated_page_decision( array $input, array $identity, array $candidates ): array {
		if ( ! class_exists( '\DataMachine\Engine\AI\Actions\PendingActionHelper' ) ) {
			return array(
				'success' => false,
				'message' => Intelligence_Runtime_Capabilities::data_machine_required_message( 'Generated-page review staging' ),
			);
		}

		$action_id = Intelligence_Pending_Actions::generate_id();
		$summary   = sprintf(
			'Review generated wiki page "%s" before create; %d similar root-scoped candidate(s) were found.',
			(string) ( $input['title'] ?? '' ),
			count( $candidates )
		);

		$preview_data = array(
			'actionId'      => $action_id,
			'diffType'      => 'create-or-merge-review',
			'summary'       => $summary,
			'generatedPage' => array(
				'title'    => (string) ( $input['title'] ?? '' ),
				'identity' => $identity,
			),
			'candidates'    => $candidates,
			'status'        => 'pending',
		);

		$envelope = \DataMachine\Engine\AI\Actions\PendingActionHelper::stage( array(
			'action_id'    => $action_id,
			'kind'         => self::PENDING_ACTION_KIND,
			'summary'      => $summary,
			'apply_input'  => array(
				'ability'    => self::NAME,
				'input'      => array_merge( $input, array( 'quality_gates' => true ) ),
				'identity'   => $identity,
				'candidates' => $candidates,
			),
			'preview_data' => $preview_data,
			'context'      => array(
				'root'                => (string) ( $identity['root'] ?? '' ),
				'canonical_source_id' => (string) ( $identity['canonical_source_id'] ?? '' ),
			),
		) );

		if ( empty( $envelope['staged'] ) ) {
			return array(
				'success' => false,
				'message' => (string) ( $envelope['error'] ?? 'Failed to stage generated-page pending action.' ),
			);
		}

		return array_merge( $envelope, array( 'success' => true ) );
	}

	/**
	 * Stage generated pages that contain private identifiers before publish.
	 *
	 * @param array $input    Original upsert input.
	 * @param array $identity Generated-page identity.
	 * @param array $findings Private identifier finding summaries.
	 * @return array
	 */
	private static function stage_generated_page_private_identifier_review( array $input, array $identity, array $findings ): array {
		if ( ! class_exists( '\DataMachine\Engine\AI\Actions\PendingActionHelper' ) ) {
			return array(
				'success' => false,
				'message' => Intelligence_Runtime_Capabilities::data_machine_required_message( 'Generated-page review staging' ),
			);
		}

		$action_id = Intelligence_Pending_Actions::generate_id();
		$summary   = sprintf(
			'Review generated wiki page "%s" before publish; private identifier patterns were detected.',
			(string) ( $input['title'] ?? '' )
		);

		$preview_data = array(
			'actionId'      => $action_id,
			'diffType'      => 'private-identifier-review',
			'summary'       => $summary,
			'generatedPage' => array(
				'title'    => (string) ( $input['title'] ?? '' ),
				'identity' => $identity,
			),
			'findings'      => $findings,
			'status'        => 'pending',
		);

		$envelope = \DataMachine\Engine\AI\Actions\PendingActionHelper::stage( array(
			'action_id'    => $action_id,
			'kind'         => self::PRIVATE_IDENTIFIER_PENDING_ACTION_KIND,
			'summary'      => $summary,
			'apply_input'  => array(
				'ability'  => self::NAME,
				'input'    => array_merge( $input, array( 'quality_gates' => true ) ),
				'identity' => $identity,
				'findings' => $findings,
			),
			'preview_data' => $preview_data,
			'context'      => array(
				'root'                => (string) ( $identity['root'] ?? '' ),
				'canonical_source_id' => (string) ( $identity['canonical_source_id'] ?? '' ),
			),
		) );

		if ( empty( $envelope['staged'] ) ) {
			return array(
				'success' => false,
				'message' => (string) ( $envelope['error'] ?? 'Failed to stage generated-page private identifier review.' ),
			);
		}

		return array_merge( $envelope, array( 'success' => true ) );
	}
}
