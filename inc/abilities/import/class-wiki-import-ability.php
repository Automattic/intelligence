<?php
/**
 * Wiki Import Ability — intelligence/wiki-import
 *
 * Source-agnostic importer for bulk-loading a vault (Obsidian, plain
 * markdown folder, and any third-party adapter registered via the
 * `intelligence_wiki_import_adapters` filter) into the wiki CPT.
 *
 * Two-phase by default:
 *
 *   1. preview=true (default): walk the vault, produce an Entity[], stage
 *      it as a PendingAction of kind `wiki_import`. Returns a summary
 *      diff {notes, updates, unresolved_wikilinks, attachments, canvas}
 *      that the caller renders before accepting.
 *   2. preview=false or on resolve: iterate entities and invoke the
 *      per-entity abilities — `intelligence/wiki-upsert` for normal
 *      notes, `intelligence/wiki-observe` for daily notes.
 *
 * The ability itself owns zero Obsidian-specific logic — everything
 * lives in the adapter. Third-party adapters hook the same filter
 * and get the full import pipeline for free.
 *
 * ### CLI
 *   wp intelligence wiki import --source=obsidian --from=/path/to/vault \
 *     [--preview] [--parent=<slug>] [--status=publish|draft|private]
 *
 * Note: the CLI flag is `--from` (not `--path`) because `--path` is a
 * WP-CLI global parameter that re-points the WordPress install root.
 * The ability's input schema still uses `path` — only the CLI surface
 * renames it.
 *
 * ### REST
 *   POST /intelligence/v1/wiki/import
 *
 * @package Intelligence\Abilities\Import
 * @since   0.11.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__, 2 ) . '/class-intelligence-flags.php';
require_once __DIR__ . '/adapters/class-import-path-guard.php';

class Intelligence_Wiki_Import_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-import';
	public const TOOL_NAME = 'wiki_import';

	/**
	 * Post meta keys used to track import provenance for incremental
	 * re-import. `source_id` identifies the entity across runs;
	 * `source_hash` is the sha256 of the canonical body + attachments,
	 * and drives the unchanged/changed decision on re-import.
	 */
	public const META_SOURCE    = '_intelligence_import_source';
	public const META_SOURCE_ID = '_intelligence_import_source_id';
	public const META_HASH      = '_intelligence_import_source_hash';

	/**
	 * Optional constant naming the import directory (string or list of strings).
	 */
	public const IMPORT_DIR_CONSTANT = 'INTELLIGENCE_WIKI_IMPORT_DIR';

	/**
	 * Whether the current call comes from a trusted server-side entry point
	 * (WP-CLI, bundle install, approved pending action) that may import from
	 * any readable directory.
	 *
	 * @var bool
	 */
	private static bool $trusted_source = false;

	protected static function config(): array {
		return array(
			'label'         => __( 'Import Wiki Vault', 'intelligence' ),
			'capability'    => 'manage_options',
			'description'   => __( 'Import a vault from a registered source adapter (Obsidian, markdown folder, or third-party) into the wiki CPT. Stages as a pending action by default for preview/approve.', 'intelligence' ),
			'category'      => 'intelligence-wiki',
			'input_schema'  => array(
				'type'       => 'object',
				'required'   => array( 'source', 'path' ),
				'properties' => array(
					'source'          => array(
						'type'        => 'string',
						'description' => 'Adapter key (e.g. obsidian, markdown-folder).',
					),
					'path'            => array(
						'type'        => 'string',
						'description' => 'Absolute filesystem path to the vault root.',
					),
					'preview'         => array(
						'type'        => 'boolean',
						'description' => 'Default true. When true, stages as a pending action; when false, applies directly.',
					),
					'parent'          => array(
						'type'        => 'string',
						'description' => 'Wiki parent slug/path to anchor the import under. Empty = top-level.',
					),
					'status'          => array(
						'type'        => 'string',
						'description' => 'Default post status for created articles.',
					),
					'adapter_options' => array(
						'type'        => 'object',
						'description' => 'Adapter-specific options forwarded verbatim.',
					),
				),
			),
			'output_schema' => array(
				'type'       => 'object',
				'properties' => array(
					'success'    => array( 'type' => 'boolean' ),
					'action'     => array( 'type' => 'string' ),
					'message'    => array( 'type' => 'string' ),
					'stats'      => array( 'type' => 'object' ),
					'is_preview' => array( 'type' => 'boolean' ),
					'action_id'  => array( 'type' => 'string' ),
				),
			),
			'annotations'   => array(
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => true,
			),
			'tool'          => array(
				'description' => 'Bulk-import a vault (Obsidian, markdown folder, or any registered adapter) into the wiki. Stages as a pending action by default so a human can approve before write. Idempotent: re-running skips unchanged entities via source_hash. Use `source=obsidian` for full parity (wikilinks, frontmatter, attachments, canvas, daily notes) or `source=markdown-folder` for a simple .md tree.',
				'parameters'  => array(
					'source'  => array( 'type' => 'string' ),
					'path'    => array( 'type' => 'string' ),
					'preview' => array( 'type' => 'boolean' ),
					'parent'  => array( 'type' => 'string' ),
					'status'  => array( 'type' => 'string' ),
				),
				'required'    => array( 'source', 'path' ),
			),
		);
	}

	/**
	 * Resolve the adapter registry. Public so the CLI command can print
	 * `--source` choices without touching the filter directly.
	 *
	 * @return array<string, array<string,mixed>>
	 */
	public static function adapters(): array {
		$adapters = apply_filters( 'intelligence_wiki_import_adapters', array() );
		return is_array( $adapters ) ? $adapters : array();
	}

	/**
	 * Run a callback with the import-directory restriction lifted.
	 *
	 * Reserved for server-side entry points whose source path is not
	 * caller-supplied over the network: WP-CLI (`--from`), bundle installs
	 * staging into a plugin-owned temp dir, and applying a pending action
	 * whose path was validated when it was staged.
	 *
	 * @param callable $callback Callback to run.
	 * @return mixed Callback return value.
	 */
	public static function with_trusted_source( callable $callback ) {
		$previous             = self::$trusted_source;
		self::$trusted_source = true;
		try {
			return $callback();
		} finally {
			self::$trusted_source = $previous;
		}
	}

	/**
	 * Execute an import from a trusted server-side entry point.
	 *
	 * @param array $input Ability input.
	 * @return array
	 */
	public static function execute_trusted( array $input ): array {
		return self::with_trusted_source( static fn(): array => self::execute( $input ) );
	}

	/**
	 * Canonical directories that network-facing callers (REST, Abilities API,
	 * MCP) may import from.
	 *
	 * Defaults to `wp-content/intelligence-imports` plus the optional
	 * `INTELLIGENCE_WIKI_IMPORT_DIR` constant. Filterable via
	 * `intelligence_wiki_import_allowed_roots`. Directories that do not exist
	 * are dropped.
	 *
	 * @return array<int, string>
	 */
	public static function allowed_import_roots(): array {
		$roots = array();
		if ( defined( self::IMPORT_DIR_CONSTANT ) ) {
			$configured = constant( self::IMPORT_DIR_CONSTANT );
			foreach ( (array) $configured as $dir ) {
				if ( is_string( $dir ) && '' !== $dir ) {
					$roots[] = $dir;
				}
			}
		}
		if ( defined( 'WP_CONTENT_DIR' ) ) {
			$roots[] = rtrim( (string) WP_CONTENT_DIR, '/\\' ) . '/intelligence-imports';
		}

		/**
		 * Filters the directories wiki imports may read from when the import
		 * is requested through REST, the Abilities API, or MCP.
		 *
		 * @param string[] $roots Absolute directory paths.
		 */
		/** @var mixed $filtered */
		$filtered = apply_filters( 'intelligence_wiki_import_allowed_roots', $roots );

		$canonical = array();
		foreach ( is_array( $filtered ) ? $filtered : array() as $root ) {
			if ( ! is_string( $root ) ) {
				continue;
			}
			$real = Intelligence_Import_Path_Guard::real_root( $root );
			if ( null !== $real ) {
				$canonical[] = $real;
			}
		}
		return array_values( array_unique( $canonical ) );
	}

	/**
	 * Whether a canonical import path sits inside an allowed import root.
	 *
	 * @param string $real_path Canonical import path.
	 */
	public static function is_allowed_import_path( string $real_path ): bool {
		foreach ( self::allowed_import_roots() as $root ) {
			if ( Intelligence_Import_Path_Guard::is_within( $real_path, $root ) ) {
				return true;
			}
		}
		return false;
	}

	public static function execute( array $input ): array {
		$source = trim( (string) ( $input['source'] ?? '' ) );
		$path   = trim( (string) ( $input['path'] ?? '' ) );
		if ( '' === $source || '' === $path ) {
			return array(
				'success' => false,
				'message' => 'Both `source` and `path` are required.',
			);
		}

		$adapters = self::adapters();
		if ( ! isset( $adapters[ $source ] ) ) {
			$available = implode( ', ', array_keys( $adapters ) );
			return array(
				'success' => false,
				'message' => "Unknown import source `{$source}`. Registered sources: {$available}",
			);
		}
		$adapter = $adapters[ $source ];

		if ( ! is_callable( $adapter['extract'] ?? null ) ) {
			return array(
				'success' => false,
				'message' => "Import adapter `{$source}` has no callable `extract` entrypoint.",
			);
		}

		// Absolute + readable path. Must exist BEFORE we invoke the
		// adapter so every adapter can trust its input.
		$real_path = realpath( $path );
		if ( false === $real_path || ! is_dir( $real_path ) || ! is_readable( $real_path ) ) {
			return array(
				'success' => false,
				'message' => "Import path is not a readable directory: {$path}",
			);
		}

		if ( ! self::$trusted_source && ! self::is_allowed_import_path( $real_path ) ) {
			return array(
				'success' => false,
				'message' => "Import path is outside the allowed import directories: {$path}. Place the vault under wp-content/intelligence-imports, or configure the " . self::IMPORT_DIR_CONSTANT . ' constant or the intelligence_wiki_import_allowed_roots filter.',
			);
		}

		$parent_path    = trim( (string) ( $input['parent'] ?? '' ), '/' );
		$default_status = (string) ( $input['status'] ?? 'publish' );
		$adapter_opts   = is_array( $input['adapter_options'] ?? null ) ? $input['adapter_options'] : array();

		$extract_options = array_merge(
			$adapter_opts,
			array(
				'default_status'      => $default_status,
				'default_parent_path' => $parent_path,
			)
		);

		$extracted = call_user_func( $adapter['extract'], $real_path, $extract_options );
		if ( ! is_array( $extracted ) || ! isset( $extracted['entities'] ) ) {
			return array(
				'success' => false,
				'message' => "Adapter `{$source}` returned an invalid extract result.",
			);
		}

		$entities = is_array( $extracted['entities'] ) ? $extracted['entities'] : array();
		$warnings = is_array( $extracted['warnings'] ?? null ) ? $extracted['warnings'] : array();
		$stats    = is_array( $extracted['stats'] ?? null ) ? $extracted['stats'] : array();

		if ( empty( $entities ) ) {
			return array(
				'success'  => false,
				'message'  => 'No entities discovered in the vault — nothing to import.',
				'warnings' => $warnings,
				'stats'    => $stats,
			);
		}

		// Enrich entities with existing-post-id + diff class (new /
		// updated / no_change) up-front so both the preview summary and
		// the apply path agree on the plan.
		$plan = self::plan_entities(
			$source,
			$entities,
			array(
				'parent' => $parent_path,
				// The operator status is a ceiling: vault metadata may only lower it.
				'status' => $default_status,
			)
		);

		$summary = self::build_summary( $source, $real_path, $plan, $extracted );

		$preview = ! array_key_exists( 'preview', $input ) || Intelligence_Flags::truthy( $input['preview'] );
		if ( ! $preview ) {
			return self::apply_plan( $source, $plan, $warnings, $real_path );
		}

		$apply_input = array(
			'source'          => $source,
			'path'            => $real_path,
			'parent'          => $parent_path,
			'status'          => $default_status,
			'adapter_options' => $adapter_opts,
		);

		$envelope = self::stage_preview(
			array(
				'post_id'             => 0, // vault-scoped, no single post.
				'kind'                => 'wiki_import',
				'summary'             => $summary['headline'],
				'diff_type'           => 'insert',
				'original_content'    => '',
				'replacement_content' => $summary['text'],
				'items'               => $summary['items'],
				'apply_input'         => $apply_input,
			)
		);

		if ( empty( $envelope['success'] ) ) {
			// stage_preview returns a structured error when DM isn't
			// loaded — fall through to direct apply so the importer
			// stays usable without DM.
			return self::apply_plan( $source, $plan, $warnings, $real_path );
		}

		return array_merge(
			$envelope,
			array(
				'stats'    => $stats,
				'summary'  => $summary['headline'],
				'warnings' => $warnings,
			)
		);
	}

	// ==================================================================
	// Planning + apply
	// ==================================================================

	/**
	 * Walk entity list, resolve each entity's write target, and classify it
	 * as `new`, `updated`, `no_change`, or `observation`.
	 *
	 * Identity is confined to the import parent subtree: adapter slugs are
	 * single path segments resolved under the entity's parent path (never
	 * post IDs or absolute paths), and existing pages outside the subtree are
	 * never matched, so those entities are created as new pages instead.
	 * The classification drives both the preview summary and the apply
	 * step's dispatch. We do NOT write anything here — strictly read.
	 *
	 * @param string $source   Adapter key.
	 * @param array  $entities Adapter entities.
	 * @param array  $scope    Optional `parent` (import parent path) and
	 *                         `status` (operator status ceiling).
	 */
	public static function plan_entities( string $source, array $entities, array $scope = array() ): array {
		$root    = self::normalize_import_path( (string) ( $scope['parent'] ?? '' ) );
		$ceiling = (string) ( $scope['status'] ?? '' );
		$plan    = array();
		foreach ( $entities as $entity ) {
			$entity = self::confine_entity_identity( $entity );
			if ( '' !== $ceiling ) {
				$entity['status'] = Intelligence_Import_Path_Guard::bound_status( (string) ( $entity['status'] ?? '' ), $ceiling );
			}

			$source_id = (string) ( $entity['source_id'] ?? '' );
			$hash      = (string) ( $entity['source_hash'] ?? '' );
			$existing  = self::find_existing_post( $source, $source_id );
			if ( null !== $existing && ! self::post_within_root( $existing, $root ) ) {
				$existing = null;
			}
			if ( null === $existing && empty( $entity['is_daily_note'] ) ) {
				$existing = self::find_target_post( $entity, $root );
			}

			$classification = 'new';
			if ( null !== $existing ) {
				$existing_hash  = (string) get_post_meta( $existing, self::META_HASH, true );
				$classification = ( '' !== $hash && $existing_hash === $hash ) ? 'no_change' : 'updated';
			}

			if ( ! empty( $entity['is_daily_note'] ) ) {
				$classification = 'observation';
			}

			$plan[] = array(
				'entity'         => $entity,
				'existing_id'    => $existing,
				'classification' => $classification,
				'scope_root'     => $root,
			);
		}
		return $plan;
	}

	/**
	 * Confine an adapter entity's identity to its parent path.
	 *
	 * The slug becomes a single sanitized segment; any leading segments of a
	 * slash slug become sub-sections under the entity's parent path. Numeric
	 * slugs are dropped (the title derives the slug), so vault content can
	 * never name an existing post by ID.
	 *
	 * @param array $entity Adapter entity.
	 * @return array Entity with normalized `parent_path` and `slug`.
	 */
	private static function confine_entity_identity( array $entity ): array {
		$parent = self::normalize_import_path( (string) ( $entity['parent_path'] ?? '' ) );
		$parts  = explode( '/', self::normalize_import_path( (string) ( $entity['slug'] ?? '' ) ) );
		$leaf   = (string) array_pop( $parts );
		if ( ! empty( $parts ) && '' !== $parts[0] ) {
			$parent = trim( $parent . '/' . implode( '/', $parts ), '/' );
		}
		if ( is_numeric( $leaf ) ) {
			$leaf = '';
		}

		$entity['parent_path'] = $parent;
		$entity['slug']        = $leaf;
		return $entity;
	}

	/**
	 * Find the existing page at an entity's target path inside the import root.
	 *
	 * Walks slugs segment by segment (never treating a segment as a post ID)
	 * and returns null when any segment is missing or the target is outside
	 * the root.
	 *
	 * @param array  $entity Confined entity.
	 * @param string $root   Normalized import root path, or '' for the whole wiki.
	 */
	private static function find_target_post( array $entity, string $root ): ?int {
		$leaf = (string) ( $entity['slug'] ?? '' );
		if ( '' === $leaf ) {
			$leaf = self::slug_segment( (string) ( $entity['title'] ?? '' ) );
		}
		if ( '' === $leaf ) {
			return null;
		}

		$path = trim( (string) ( $entity['parent_path'] ?? '' ) . '/' . $leaf, '/' );
		if ( '' !== $root && $path !== $root && ! str_starts_with( $path, $root . '/' ) ) {
			return null;
		}

		$parent_id = 0;
		foreach ( explode( '/', $path ) as $segment ) {
			$found = get_posts( array(
				'post_type'      => 'wiki',
				'post_status'    => 'any',
				'name'           => $segment,
				'post_parent'    => $parent_id,
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'no_found_rows'  => true,
			) );
			if ( empty( $found ) ) {
				return null;
			}
			$parent_id = (int) $found[0];
		}

		return $parent_id > 0 ? $parent_id : null;
	}

	/**
	 * Whether an existing post sits at or under the import root path.
	 *
	 * @param int    $post_id Post ID.
	 * @param string $root    Normalized import root path, or '' for the whole wiki.
	 */
	private static function post_within_root( int $post_id, string $root ): bool {
		if ( '' === $root ) {
			return true;
		}

		$segments = array();
		$seen     = array();
		$post     = get_post( $post_id );
		while ( $post && ! isset( $seen[ (int) $post->ID ] ) ) {
			$seen[ (int) $post->ID ] = true;
			array_unshift( $segments, (string) $post->post_name );
			$post = (int) $post->post_parent > 0 ? get_post( (int) $post->post_parent ) : null;
		}
		$path = implode( '/', $segments );

		return $path === $root || str_starts_with( $path, $root . '/' );
	}

	/**
	 * Normalize a slash path into sanitized, non-empty slug segments.
	 */
	private static function normalize_import_path( string $path ): string {
		return implode( '/', array_values( array_filter( array_map(
			array( self::class, 'slug_segment' ),
			explode( '/', trim( $path, '/' ) )
		) ) ) );
	}

	/**
	 * Slug a single path segment with the adapters' WP-compatible rule.
	 */
	private static function slug_segment( string $value ): string {
		$value = preg_replace( '/[^a-z0-9_-]+/', '-', strtolower( $value ) ) ?? '';
		return trim( $value, '-' );
	}

	/**
	 * Resolve an existing wiki post by (source adapter, source_id). Uses
	 * a meta query on the import provenance keys. Returns null when no
	 * match.
	 */
	private static function find_existing_post( string $source, string $source_id ): ?int {
		if ( '' === $source_id ) {
			return null;
		}
		$posts = get_posts( array(
			'post_type'      => 'wiki',
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'fields'         => 'ids',
			'meta_query'     => array(
				'relation' => 'AND',
				array(
					'key'     => self::META_SOURCE,
					'value'   => $source,
					'compare' => '=',
				),
				array(
					'key'     => self::META_SOURCE_ID,
					'value'   => $source_id,
					'compare' => '=',
				),
			),
		) );
		if ( empty( $posts ) ) {
			return null;
		}
		return (int) $posts[0];
	}

	/**
	 * Apply a pre-computed plan. Called either directly (preview=false)
	 * or via the `wiki_import` PendingAction handler on accept.
	 *
	 * Each entity dispatches to:
	 *   - `intelligence/wiki-observe` when `is_daily_note`
	 *   - `intelligence/wiki-upsert`  otherwise
	 *
	 * Attachments are uploaded before the upsert so markdown references
	 * can be rewritten to final media library URLs.
	 *
	 * @param string $source   Adapter key — stored as provenance.
	 * @param array  $plan     Output of plan_entities().
	 * @param array  $warnings Non-fatal warnings from extract().
	 * @param string $root     Vault root; when set, attachments must resolve inside it.
	 * @return array
	 */
	public static function apply_plan( string $source, array $plan, array $warnings = array(), string $root = '' ): array {
		$results = array(
			'created'     => 0,
			'updated'     => 0,
			'no_change'   => 0,
			'observed'    => 0,
			'skipped'     => 0,
			'errors'      => array(),
			'attachments' => 0,
		);

		foreach ( $plan as $item ) {
			$entity         = $item['entity'];
			$classification = $item['classification'];

			if ( 'no_change' === $classification ) {
				++$results['no_change'];
				continue;
			}

			// Upload attachments first — the upsert body may reference
			// their final URLs.
			$attachment_map          = self::upload_attachments( $entity['attachments'] ?? array(), $root );
			$results['attachments'] += count( $attachment_map );

			$content = self::rewrite_attachment_urls( (string) $entity['content'], $attachment_map );

			if ( 'observation' === $classification ) {
				$observe_result = self::dispatch_observation( $entity, $content );
				if ( is_wp_error( $observe_result ) ) {
					$results['errors'][] = array(
						'source_id' => $entity['source_id'] ?? '',
						'message'   => $observe_result->get_error_message(),
					);
					continue;
				}
				++$results['observed'];
				self::apply_post_meta( (int) ( $observe_result['article']['id'] ?? 0 ), $source, $entity );
				self::apply_tags( (int) ( $observe_result['article']['id'] ?? 0 ), $entity );
				continue;
			}

			$upsert_result = self::dispatch_upsert( $entity, $content, $item );
			if ( is_wp_error( $upsert_result ) ) {
				$results['errors'][] = array(
					'source_id' => $entity['source_id'] ?? '',
					'message'   => $upsert_result->get_error_message(),
				);
				continue;
			}

			$action = (string) ( $upsert_result['action'] ?? '' );
			if ( 'created' === $action ) {
				++$results['created'];
			} elseif ( 'updated' === $action ) {
				++$results['updated'];
			} elseif ( 'no_change' === $action ) {
				++$results['no_change'];
			}

			$post_id = (int) ( $upsert_result['article']['id'] ?? 0 );
			self::apply_post_meta( $post_id, $source, $entity );
			self::apply_tags( $post_id, $entity );
		}

		$message = sprintf(
			'Imported %d new, %d updated, %d unchanged, %d observations. %d attachments. %d errors.',
			$results['created'],
			$results['updated'],
			$results['no_change'],
			$results['observed'],
			$results['attachments'],
			count( $results['errors'] )
		);

		return array(
			'success'  => empty( $results['errors'] ) || 0 < $results['created'] + $results['updated'] + $results['observed'],
			'action'   => 'imported',
			'message'  => $message,
			'results'  => $results,
			'warnings' => $warnings,
		);
	}

	// ==================================================================
	// Per-entity dispatch
	// ==================================================================

	/**
	 * Upsert a normal note.
	 *
	 * Writes target the planned page: the matched existing ID when the plan
	 * found one inside the import root, otherwise a new page at the confined
	 * parent path. Writes are confined to the import root.
	 *
	 * @param array  $entity  Confined entity.
	 * @param string $content Content with attachment URLs rewritten.
	 * @param array  $item    Plan item (existing_id, scope_root).
	 * @return array|\WP_Error
	 */
	private static function dispatch_upsert( array $entity, string $content, array $item = array() ) {
		$status = (string) ( $entity['status'] ?? 'publish' );
		$input  = array(
			'title'   => (string) $entity['title'],
			'content' => $content,
			'status'  => $status,
		);
		$parent = (string) ( $entity['parent_path'] ?? '' );
		if ( ctype_digit( $parent ) ) {
			// A single numeric segment is a slug, not a post ID: resolve it by path.
			$resolved = Intelligence_Wiki_Helpers::resolve_or_create_parent_path( $parent, $status );
			if ( is_wp_error( $resolved ) ) {
				return $resolved;
			}
			$parent = (string) $resolved;
		}
		if ( '' !== $parent ) {
			$input['parent'] = $parent;
		}

		$existing_id = (int) ( $item['existing_id'] ?? 0 );
		$slug        = (string) ( $entity['slug'] ?? '' );
		if ( $existing_id > 0 ) {
			$input['slug'] = (string) $existing_id;
		} elseif ( '' !== $slug && ! is_numeric( $slug ) && ! str_contains( $slug, '/' ) ) {
			$input['slug'] = $slug;
		}

		$scope_root = (string) ( $item['scope_root'] ?? '' );
		if ( '' !== $scope_root ) {
			$input['scope_root'] = $scope_root;
		}

		$env = Intelligence_Ability_Invoker::invoke( 'intelligence/wiki-upsert', $input );
		if ( ! $env['ok'] ) {
			return new \WP_Error( 'wiki_upsert_failed', $env['error'] ? $env['error'] : 'wiki-upsert failed' );
		}
		$result = $env['result'] ?? array();
		if ( empty( $result['success'] ) && 'wiki_write_outside_root' === ( $result['error_code'] ?? '' ) ) {
			return new \WP_Error( 'wiki_write_outside_root', (string) ( $result['message'] ?? 'Import target is outside the import parent.' ) );
		}
		return $result;
	}

	/**
	 * Append a daily note via wiki-observe. Daily-notes become
	 * observation atoms under /observations/YYYY/MM/DD/, which is the
	 * existing calendar scaffolding we get for free.
	 *
	 * @return array|\WP_Error
	 */
	private static function dispatch_observation( array $entity, string $content ) {
		$observed_on = (string) ( $entity['observed_on'] ?? '' );
		if ( '' === $observed_on ) {
			return new \WP_Error( 'missing_observed_on', 'Daily note missing observed_on.' );
		}

		$input = array(
			'title'       => (string) $entity['title'],
			'content'     => $content,
			'source'      => 'vault://' . ( $entity['source_id'] ?? '' ),
			'observed_on' => $observed_on,
			'claim_kind'  => 'other',
			'references'  => array(),
			'visibility'  => 'internal',
		);

		$env = Intelligence_Ability_Invoker::invoke( 'intelligence/wiki-observe', $input );
		if ( ! $env['ok'] ) {
			return new \WP_Error( 'wiki_observe_failed', $env['error'] ? $env['error'] : 'wiki-observe failed' );
		}
		return $env['result'] ?? array();
	}

	// ==================================================================
	// Post-write side effects
	// ==================================================================

	/**
	 * Write provenance + frontmatter + canvas meta onto a post. Called
	 * for both the upsert and observe paths so re-import can find the
	 * post again on its next run.
	 */
	private static function apply_post_meta( int $post_id, string $source, array $entity ): void {
		if ( $post_id <= 0 ) {
			return;
		}
		update_post_meta( $post_id, self::META_SOURCE, $source );
		if ( ! empty( $entity['source_id'] ) ) {
			update_post_meta( $post_id, self::META_SOURCE_ID, (string) $entity['source_id'] );
		}
		if ( ! empty( $entity['source_hash'] ) ) {
			update_post_meta( $post_id, self::META_HASH, (string) $entity['source_hash'] );
		}

		// Frontmatter → `_intelligence_frontmatter_<key>` per-field meta.
		$frontmatter = is_array( $entity['frontmatter'] ?? null ) ? $entity['frontmatter'] : array();
		foreach ( $frontmatter as $key => $value ) {
			// Raw canvas JSON lands under a dedicated key for clarity.
			if ( '_canvas_raw' === $key ) {
				update_post_meta( $post_id, '_intelligence_import_canvas_json', (string) $value );
				continue;
			}
			$meta_key = '_intelligence_frontmatter_' . sanitize_key( (string) $key );
			// wp handles arrays/strings/booleans — just write what we have.
			update_post_meta( $post_id, $meta_key, $value );
		}

		if ( ! empty( $entity['wikilinks_unresolved'] ) ) {
			update_post_meta( $post_id, '_intelligence_import_unresolved_links', $entity['wikilinks_unresolved'] );
		}
	}

	/**
	 * Assign `wiki_tag` terms to a freshly written post. Terms are
	 * created on-the-fly by `wp_set_object_terms()` in the wiki's own
	 * tag taxonomy, so vault tags stay out of the site's core `post_tag`
	 * vocabulary and follow the wiki's visibility.
	 */
	private static function apply_tags( int $post_id, array $entity ): void {
		if ( $post_id <= 0 ) {
			return;
		}
		$tags = $entity['tags'] ?? array();
		if ( ! is_array( $tags ) || empty( $tags ) ) {
			return;
		}
		$taxonomy = class_exists( 'Intelligence_Wiki_Taxonomies' ) ? Intelligence_Wiki_Taxonomies::TAG : 'wiki_tag';
		wp_set_object_terms( $post_id, array_values( array_unique( array_map( 'strval', $tags ) ) ), $taxonomy, false );
	}

	// ==================================================================
	// Attachment upload
	// ==================================================================

	/**
	 * Upload (or dedup) attachments into the media library. Returns
	 * `target_filename => final_url` so the markdown body's
	 * `attachments/foo.png` tokens can be rewritten.
	 *
	 * Only allowlisted media types (images, audio, video, PDF) whose real
	 * type is confirmed by `wp_check_filetype_and_ext()` are sideloaded.
	 *
	 * @param array  $attachments Attachment descriptors from the adapter.
	 * @param string $root        Vault root; when set, sources must resolve inside it.
	 */
	private static function upload_attachments( array $attachments, string $root = '' ): array {
		if ( empty( $attachments ) ) {
			return array();
		}
		if ( ! function_exists( 'wp_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/file.php';
		}
		if ( ! function_exists( 'wp_generate_attachment_metadata' ) ) {
			require_once ABSPATH . 'wp-admin/includes/image.php';
		}
		if ( ! function_exists( 'media_handle_sideload' ) ) {
			require_once ABSPATH . 'wp-admin/includes/media.php';
		}

		$map = array();

		foreach ( $attachments as $attachment ) {
			$local    = (string) ( $attachment['local_path'] ?? '' );
			$filename = (string) ( $attachment['target_filename'] ?? '' );
			if ( '' === $local || '' === $filename || ! is_file( $local ) ) {
				continue;
			}
			if ( ! self::is_allowed_attachment_file( $local, $filename, $root ) ) {
				continue;
			}
			if ( '' !== $root ) {
				$local = (string) Intelligence_Import_Path_Guard::confine_file( $local, $root );
			}

			// Hash-based dedup. Key the existing attachment search on
			// the source file's sha256 so a second vault pass doesn't
			// re-upload.
			$hash = @hash_file( 'sha256', $local ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable vault files are skipped.
			if ( false === $hash ) {
				continue;
			}

			$existing = get_posts( array(
				'post_type'      => 'attachment',
				'posts_per_page' => 1,
				'fields'         => 'ids',
				'post_status'    => 'inherit',
				'meta_query'     => array(
					array(
						'key'     => '_intelligence_import_attachment_hash',
						'value'   => $hash,
						'compare' => '=',
					),
				),
			) );

			if ( ! empty( $existing ) ) {
				$url = wp_get_attachment_url( (int) $existing[0] );
				if ( is_string( $url ) ) {
					$map[ $filename ] = $url;
				}
				continue;
			}

			// Copy to a temp file so wp_handle_sideload doesn't move the
			// source from the vault.
			$tmp = wp_tempnam( $filename );
			if ( ! $tmp || ! @copy( $local, $tmp ) ) { // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Failed vault attachment copies are skipped.
				continue;
			}

			$file_array = array(
				'name'     => $filename,
				'tmp_name' => $tmp,
			);

			$attachment_id = media_handle_sideload( $file_array, 0 );
			if ( is_wp_error( $attachment_id ) ) {
				if ( file_exists( $tmp ) ) {
					wp_delete_file( $tmp );
				}
				continue;
			}

			update_post_meta( $attachment_id, '_intelligence_import_attachment_hash', $hash );
			$url = wp_get_attachment_url( (int) $attachment_id );
			if ( is_string( $url ) ) {
				$map[ $filename ] = $url;
			}
		}

		return $map;
	}

	/**
	 * Whether an attachment may be sideloaded into the media library.
	 *
	 * Requires an allowlisted extension on both the source and target names,
	 * confinement to the vault root when one is known, and a matching real
	 * file type from `wp_check_filetype_and_ext()`.
	 *
	 * @param string $local    Source file path.
	 * @param string $filename Target media library filename.
	 * @param string $root     Vault root, or '' when unknown.
	 */
	public static function is_allowed_attachment_file( string $local, string $filename, string $root = '' ): bool {
		if ( ! Intelligence_Import_Path_Guard::is_allowed_attachment( $filename ) || ! Intelligence_Import_Path_Guard::is_allowed_attachment( $local ) ) {
			return false;
		}
		if ( '' !== $root ) {
			$local = Intelligence_Import_Path_Guard::confine_file( $local, $root );
			if ( null === $local ) {
				return false;
			}
		}
		if ( ! function_exists( 'wp_check_filetype_and_ext' ) ) {
			return false;
		}
		$check = wp_check_filetype_and_ext( $local, $filename );
		$ext   = strtolower( (string) $check['ext'] );
		$type  = (string) $check['type'];
		return '' !== $ext && '' !== $type && in_array( $ext, Intelligence_Import_Path_Guard::ATTACHMENT_EXTS, true );
	}

	/**
	 * Replace `attachments/<target_filename>` tokens with the final
	 * media library URL. Matches what the adapter emitted during
	 * extract().
	 */
	private static function rewrite_attachment_urls( string $content, array $map ): string {
		if ( empty( $map ) ) {
			return $content;
		}
		foreach ( $map as $filename => $url ) {
			$content = str_replace(
				'attachments/' . $filename,
				$url,
				$content
			);
		}
		return $content;
	}

	// ==================================================================
	// Summary
	// ==================================================================

	/**
	 * Build the preview summary shown in the pending-action diff panel.
	 *
	 * @return array { headline: string, text: string, items: array }
	 */
	private static function build_summary( string $source, string $path, array $plan, array $extracted ): array {
		$stats = is_array( $extracted['stats'] ?? null ) ? $extracted['stats'] : array();

		$buckets    = array(
			'new'         => 0,
			'updated'     => 0,
			'no_change'   => 0,
			'observation' => 0,
		);
		$unresolved = 0;
		foreach ( $plan as $item ) {
			$cls             = $item['classification'];
			$buckets[ $cls ] = ( $buckets[ $cls ] ?? 0 ) + 1;
			$unresolved     += count( $item['entity']['wikilinks_unresolved'] ?? array() );
		}

		$headline = sprintf(
			'Import %s → wiki: %d new, %d updated, %d unchanged, %d observations, %d unresolved wikilinks, %d attachments, %d canvas',
			$source,
			$buckets['new'],
			$buckets['updated'],
			$buckets['no_change'],
			$buckets['observation'],
			$unresolved,
			(int) ( $stats['attachments'] ?? 0 ),
			(int) ( $stats['canvas'] ?? 0 )
		);

		$lines = array(
			"Source: {$source}",
			"Path:   {$path}",
			'',
			sprintf( '- %d new articles', $buckets['new'] ),
			sprintf( '- %d updates', $buckets['updated'] ),
			sprintf( '- %d unchanged (skipped)', $buckets['no_change'] ),
			sprintf( '- %d daily-note observations', $buckets['observation'] ),
			sprintf( '- %d unresolved wikilinks', $unresolved ),
			sprintf( '- %d attachments', (int) ( $stats['attachments'] ?? 0 ) ),
			sprintf( '- %d canvas files', (int) ( $stats['canvas'] ?? 0 ) ),
		);
		$text  = implode( "\n", $lines );

		// First-100 sample for the items list.
		$items = array();
		$count = 0;
		foreach ( $plan as $item ) {
			if ( $count >= 100 ) {
				$items[] = array(
					'type'    => 'note',
					'summary' => sprintf( '…and %d more.', count( $plan ) - $count ),
				);
				break;
			}
			$entity  = $item['entity'];
			$items[] = array(
				'type'           => $item['classification'],
				'title'          => (string) $entity['title'],
				'parent_path'    => (string) $entity['parent_path'],
				'status'         => (string) ( $entity['status'] ?? '' ),
				'source_id'      => (string) ( $entity['source_id'] ?? '' ),
				'existing_id'    => $item['existing_id'],
				'tag_count'      => count( $entity['tags'] ?? array() ),
				'attachment_cnt' => count( $entity['attachments'] ?? array() ),
				'unresolved_cnt' => count( $entity['wikilinks_unresolved'] ?? array() ),
			);
			++$count;
		}

		return array(
			'headline' => $headline,
			'text'     => $text,
			'items'    => $items,
		);
	}
}
