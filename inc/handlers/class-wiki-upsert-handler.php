<?php
/**
 * Wiki Upsert Handler
 *
 * Data Machine upsert-type handler that wraps the `intelligence/wiki`
 * `upsert` action and exposes it as an AI-callable pipeline tool.
 *
 * Pipeline shape this unblocks:
 *
 *   fetch (Slack / GitHub / RSS / etc.) → AI extract+score → wiki_upsert
 *
 * Each invocation upserts a single wiki article. The AI step is expected
 * to call the tool once per knowledge-graph node it wants to persist.
 * Idempotent by design: re-running the same pipeline with the same input
 * produces `no_change` results once the wiki is in sync.
 *
 * Registered by the Intelligence plugin against Data Machine's
 * `datamachine_handlers` filter. Data Machine core has no wiki
 * dependencies — Intelligence is the bridge layer.
 *
 * @package Intelligence\Handlers
 * @since 1.0.0
 */

namespace Intelligence\Handlers;

use DataMachine\Core\Steps\HandlerRegistrationTrait;
use DataMachine\Core\Steps\Upsert\Handlers\UpsertHandler;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/wiki/class-intelligence-wiki-upsert-schema.php';

class WikiUpsertHandler extends UpsertHandler {

	use HandlerRegistrationTrait;

	/**
	 * Data Machine post-tracking meta naming the flow that wrote a post.
	 */
	private const FLOW_ID_META_KEY = '_datamachine_post_flow_id';

	public function __construct() {
		// Data Machine registration mutates the handler registry.
		// @phpstan-ignore staticMethod.resultUnused
		self::registerHandler(
			'wiki_upsert',
			'upsert',
			self::class,
			'Wiki Upsert',
			'Add or update a wiki article by title + optional parent path. Idempotent — safe to re-run pipelines without creating duplicates.',
			false,
			null,
			WikiUpsertSettings::class,
			array( self::class, 'registerTools' )
		);
	}

	/**
	 * Register the `wiki_upsert` AI tool for this handler.
	 *
	 * The tool description is knowledge-graph-specific so that AI steps
	 * choose it for the right reason. "Publish content" language is
	 * deliberately avoided — this tool is for persistent knowledge that
	 * should merge into existing articles when the same concept comes
	 * up again, not for append-log or timeline posts.
	 *
	 * @param array  $tools          Registered tools keyed by tool slug.
	 * @param string $handler_slug   Current handler slug being registered.
	 * @param array  $handler_config Handler configuration snapshot.
	 * @return array Updated tools array.
	 */
	public static function registerTools( $tools, $handler_slug, $handler_config ) {
		if ( 'wiki_upsert' !== $handler_slug ) {
			return $tools;
		}

		// The mount point (if any) is part of the AI's contract for THIS
		// flow. Different flows have different mounts, so we compose the
		// parent_path description dynamically so the AI is told what
		// scope it's operating in.
		$mount = isset( $handler_config['fixed_parent_path'] )
			? trim( trim( (string) $handler_config['fixed_parent_path'] ), '/' )
			: '';

		$mount_context = '' !== $mount ? self::describe_mount_context( $mount ) : '';

		if ( '' !== $mount ) {
			$parent_path_desc = sprintf(
				'Section path inside the flow mount "%1$s/". The mount is automatically prepended. Examples for this flow: parent_path="extensions/checkout" writes /%1$s/extensions/checkout. Use parent_path="" only when updating the /%1$s root overview itself; generated articles should choose an existing section or create a durable section path. Missing intermediate nodes are auto-created as empty stubs.%2$s',
				$mount,
				$mount_context
			);
		} else {
			$parent_path_desc = 'Optional parent slug-path (e.g. "people/jane-doe" or "projects/intelligence"). Omit or pass empty string for top-level articles. Missing intermediate nodes are auto-created as empty stubs.';
		}

		$tools['wiki_upsert'] = array(
			'class'          => self::class,
			'method'         => 'handle_tool_call',
			'handler'        => 'wiki_upsert',
			'handler_config' => $handler_config,
			'description'    => 'Add or update a wiki article by title (and optional parent path). Use this to record knowledge that should persist across sessions — people, projects, decisions, ongoing topics. The wiki is a knowledge graph: if an article about the same concept already exists at the given title + parent, it will be updated rather than duplicated. Idempotent: safe to call repeatedly with the same content. Returns action=created|updated|no_change so you can reason about what actually happened.',
			'parameters'     => array(
				'type'       => 'object',
				'properties' => array(
					'title'          => array(
						'type'        => 'string',
						'description' => 'Article title. Used to derive the slug when no explicit slug is provided.',
					),
					'content'        => array(
						'type'        => 'string',
						'description' => 'Markdown content for the article. Replaces existing content when updating.',
					),
					'parent_path'    => array(
						'type'        => 'string',
						'description' => $parent_path_desc,
					),
					'slug'           => array(
						'type'        => 'string',
						'description' => 'Optional explicit slug, slug-path, or numeric post ID to match against. Use when you know the canonical identifier and want deterministic matching regardless of title drift.',
					),
					'provenance'     => array(
						'type'        => 'array',
						'description' => 'Optional source records supporting this page or section. For generated pages with quality_gates=true, include at least one record whose section field is non-empty and names the article section, source section, or evidence-bearing claim area supported by that source. Preserve clickable source URLs when available.',
						'items'       => \Intelligence_Wiki_Upsert_Schema::source_record(),
					),
					'freshness'      => array(
						'type'        => 'object',
						'description' => 'Optional refresh metadata: last_checked_at, last_updated_from_source_at, source_queries, topic_ids, stale_reason, refresh_priority, new_source_since_update.',
						'properties'  => \Intelligence_Wiki_Upsert_Schema::freshness_properties(),
					),
					'generated_page' => array(
						'type'        => 'object',
						'description' => 'Optional deterministic generated-page identity and quality policy: root, canonical_source_id, source_hash, target_slug, target_path, provenance, minimum_useful_words. target_path may be the full root path or a root-relative path that matches the computed article target. When omitted, identity is derived from root + provenance + target path.',
						'properties'  => \Intelligence_Wiki_Upsert_Schema::generated_page_properties(),
					),
					'quality_gates'  => array(
						'type'        => 'boolean',
						'description' => 'When true, reject or stage generated pages that lack deterministic identity, at least one provenance[].section value, freshness metadata, useful content, or source support.',
					),
				),
				'required'   => array( 'title', 'content' ),
			),
		);

		return $tools;
	}

	/**
	 * Execute the upsert by delegating to `intelligence/wiki-upsert`.
	 *
	 * `fixed_parent_path` from the handler config is a **mount point**, not
	 * a fallback default — every article this flow writes lives under it.
	 * The AI writes inside the mount. The AI's `parent_path` parameter
	 * names a sub-path RELATIVE to the mount; both are joined here before
	 * the underlying ability sees a single `parent` reference. When no
	 * mount is configured, the AI's `parent_path` becomes the absolute
	 * path (free-range mode for unscoped flows).
	 *
	 *   mount=woocommerce  +  ai=extensions/checkout  →  woocommerce/extensions/checkout
	 *   mount=woocommerce  +  ai=(empty)              →  woocommerce  (write at mount root)
	 *   mount=(empty)      +  ai=extensions           →  extensions   (free-range)
	 *   mount=(empty)      +  ai=(empty)              →  top-level
	 *
	 * Slug-path segments are normalized — leading/trailing slashes on
	 * either input do not produce double slashes, missing slashes, or
	 * empty path segments.
	 *
	 * @param array $parameters     AI-supplied tool parameters (plus job_id, engine).
	 * @param array $handler_config Handler configuration (from pipeline step).
	 * @return array Success/failure response suitable for the AI tool loop.
	 */
	protected function executeUpsert( array $parameters, array $handler_config ): array {
		$title   = isset( $parameters['title'] ) ? trim( (string) $parameters['title'] ) : '';
		$title   = str_contains( $title, '<' ) ? trim( wp_strip_all_tags( $title ) ) : $title;
		$content = $parameters['content'] ?? null;

		if ( '' === $title ) {
			return $this->errorResponse( 'title parameter is required for wiki_upsert.' );
		}

		if ( null === $content ) {
			return $this->errorResponse( 'content parameter is required for wiki_upsert.' );
		}

		$mount          = $handler_config['fixed_parent_path'] ?? '';
		$parent_subpath = $parameters['parent_path'] ?? '';
		$parent         = self::compose_parent_path( $mount, $parent_subpath );
		$mount          = trim( trim( (string) $mount ), '/' );
		$writes_mount   = '' !== $mount && self::is_mount_root_article( $mount, (string) $parent_subpath, $title, (string) ( $parameters['slug'] ?? '' ) );

		if ( '' !== $mount && ! $writes_mount && '' === self::normalize_mounted_subpath( $mount, (string) $parent_subpath ) ) {
			return $this->errorResponse(
				sprintf(
					'wiki_upsert is mounted at /%s. Choose a section parent_path for generated articles; only the root overview may write directly at the brain root.',
					$mount
				),
				array(
					'title' => $title,
					'mount' => $mount,
				)
			);
		}

		$input = array(
			'title'   => $title,
			'content' => (string) $content,
		);

		$engine           = $parameters['engine'] ?? null;
		$fixed_source_url = esc_url_raw( (string) ( $handler_config['fixed_source_url'] ?? '' ) );
		if ( '' !== $fixed_source_url ) {
			$input['source_url'] = $fixed_source_url;
		}

		if ( is_object( $engine ) && method_exists( $engine, 'getSourceUrl' ) ) {
			$source_url = $engine->getSourceUrl();
			if ( ! empty( $source_url ) && '' === $fixed_source_url ) {
				$input['source_url'] = $source_url;
			}
		}
		if ( is_object( $engine ) && method_exists( $engine, 'getOriginalDateGmt' ) ) {
			$original_date_gmt = $engine->getOriginalDateGmt();
			if ( ! empty( $original_date_gmt ) ) {
				$input['original_date_gmt'] = $original_date_gmt;
			}
		}

		$fetch_metadata = self::fetch_metadata_from_job( max( 0, (int) ( $parameters['job_id'] ?? 0 ) ) );
		if ( empty( $input['original_date_gmt'] ) && ! empty( $fetch_metadata['original_date_gmt'] ) ) {
			$input['original_date_gmt'] = (string) $fetch_metadata['original_date_gmt'];
		}

		if ( empty( $input['original_date_gmt'] ) && ! empty( $handler_config['fixed_original_date_gmt'] ) ) {
			$input['original_date_gmt'] = (string) $handler_config['fixed_original_date_gmt'];
		}

		if ( $writes_mount ) {
			$input['slug'] = $mount;
		} elseif ( '' !== $parent ) {
			$input['parent'] = $parent;
		}

		if ( ! $writes_mount && ! empty( $parameters['slug'] ) ) {
			$input['slug'] = (string) $parameters['slug'];
		}

		if ( ! empty( $handler_config['fixed_slug'] ) ) {
			$input['slug'] = (string) $handler_config['fixed_slug'];
		}

		// Unmounted flows have no write root, so a model-supplied numeric ID
		// (as slug or parent) may only name a page this flow wrote itself.
		if ( '' === $mount ) {
			$id_error = self::unowned_numeric_reference_error(
				empty( $handler_config['fixed_slug'] ) ? (string) ( $input['slug'] ?? '' ) : '',
				(string) ( $input['parent'] ?? '' ),
				max( 0, (int) ( $parameters['job_id'] ?? 0 ) )
			);
			if ( '' !== $id_error ) {
				return $this->errorResponse( $id_error, array( 'title' => $title ) );
			}

			// The same rule applies to whatever existing article the write
			// resolves to by path slug, title + parent_path, provenance, or
			// generated identity: the ability rejects updates to pages this
			// flow did not write. An operator-configured fixed slug is a
			// deliberate target and stays exempt.
			$flow_id = self::flow_id_from_job( max( 0, (int) ( $parameters['job_id'] ?? 0 ) ) );
			/**
			 * Filters whether an unmounted wiki_upsert flow is limited to
			 * updating articles it wrote itself.
			 *
			 * @param bool  $restrict       Default true.
			 * @param int   $flow_id        Flow running the write (0 when unknown).
			 * @param array $handler_config Handler configuration.
			 */
			$restrict = (bool) apply_filters( 'intelligence_wiki_upsert_unmounted_owned_updates_only', true, $flow_id, $handler_config );
			if ( $restrict && empty( $handler_config['fixed_slug'] ) ) {
				$input['owner_flow_id'] = $flow_id;
			}
		}

		// Status comes only from the operator-owned step config. Without it,
		// updates keep the stored status and creates use the wiki default.
		$configured_status = \Intelligence_Wiki_Helpers::sanitize_write_status( $handler_config['post_status'] ?? null );
		if ( null !== $configured_status ) {
			$input['status'] = $configured_status;
		}

		if ( '' !== $mount && ! empty( $parameters['generated_page'] ) && is_array( $parameters['generated_page'] ) ) {
			$parameters['generated_page'] = self::normalize_generated_page_paths( $parameters['generated_page'], $mount );
		}

		if ( ! empty( $parameters['provenance'] ) && is_array( $parameters['provenance'] ) ) {
			$input['provenance'] = $parameters['provenance'];
		}

		if ( ! empty( $parameters['freshness'] ) && is_array( $parameters['freshness'] ) ) {
			$input['freshness'] = $parameters['freshness'];
		}

		if ( ! empty( $parameters['generated_page'] ) && is_array( $parameters['generated_page'] ) ) {
			$input['generated_page'] = $parameters['generated_page'];
		}

		// Generated pages always run the quality gates: the model cannot opt
		// out by omitting or clearing the flag.
		if ( ! empty( $input['generated_page'] ) ) {
			$input['quality_gates'] = true;
		} elseif ( array_key_exists( 'quality_gates', $parameters ) ) {
			$input['quality_gates'] = (bool) $parameters['quality_gates'];
		}

		// Pipeline writes are automated: always review private identifiers,
		// keep stored restricted labels, take source visibility from trusted
		// pipeline context, and stay inside the mount.
		$input['automated_write']   = true;
		$input['source_visibility'] = self::resolve_source_visibility( $handler_config, $fetch_metadata );
		if ( '' !== $mount ) {
			$input['scope_root'] = $mount;
		}

		$call = \Intelligence_Ability_Invoker::invoke( 'intelligence/wiki-upsert', $input );

		if ( ! $call['ok'] ) {
			// REASON_NOT_REGISTERED gets the operator-facing hint about
			// plugin state; WP_Error surfaces the underlying ability's
			// error message verbatim so pipelines can diagnose.
			$message = \Intelligence_Ability_Invoker::REASON_WP_ERROR === $call['reason']
				? $call['error']
				: 'intelligence/wiki-upsert ability not registered — ensure the Intelligence plugin is active and the Abilities API is available.';

			if ( \Intelligence_Ability_Invoker::REASON_WP_ERROR === $call['reason'] ) {
				do_action(
					'datamachine_log',
					'error',
					'Wiki Upsert: ability execution failed',
					array(
						'job_id' => $parameters['job_id'] ?? null,
						'title'  => $title,
						'parent' => $parent,
						'error'  => $message,
					)
				);
			}

			return $this->errorResponse( $message );
		}

		$result = $call['result'];

		// Ability-level failure (validation, missing parent, etc.).
		if ( empty( $result['success'] ) ) {
			$error = $result['message'] ?? 'wiki upsert failed';
			$data  = array(
				'title'  => $title,
				'parent' => $parent,
			);
			foreach ( array( 'action', 'quality', 'findings', 'pending', 'candidates' ) as $key ) {
				if ( array_key_exists( $key, $result ) ) {
					$data[ $key ] = $result[ $key ];
				}
			}

			return $this->errorResponse(
				$error,
				$data
			);
		}

		$action  = $result['action'] ?? 'unknown';
		$article = $result['article'] ?? array();
		$post_id = isset( $article['id'] ) ? (int) $article['id'] : 0;

		do_action(
			'datamachine_log',
			'info',
			sprintf( 'Wiki Upsert: %s "%s"', $action, $title ),
			array(
				'job_id'  => $parameters['job_id'] ?? null,
				'action'  => $action,
				'post_id' => $post_id,
				'path'    => $article['path'] ?? '',
			)
		);

		return array(
			'success'   => true,
			'data'      => array(
				'action'     => $action,
				'post_id'    => $post_id,
				'updated_id' => $post_id, // PostTracking::extractPostId looks for this key.
				'path'       => $article['path'] ?? '',
				'title'      => $article['title'] ?? $title,
				'slug'       => $article['slug'] ?? '',
				'parent_id'  => $article['parent_id'] ?? 0,
				'modified'   => $article['modified'] ?? '',
			),
			'message'   => $result['message'] ?? '',
			'tool_name' => 'wiki_upsert',
		);
	}

	/**
	 * Compose a parent reference from the handler's mount point and the
	 * AI-supplied sub-path.
	 *
	 * Public + static so the smoke test can exercise the merge rule
	 * without booting the whole handler stack. Pure function — no I/O,
	 * no globals, no side effects.
	 *
	 * Both inputs are normalized: leading/trailing slashes are stripped
	 * before joining, so `/woocommerce/` + `/extensions/` yields
	 * `woocommerce/extensions`, not `/woocommerce//extensions/`.
	 *
	 * @param string $mount    Operator-configured mount point. Empty
	 *                         means free-range mode (AI sub-path becomes
	 *                         absolute).
	 * @param string $subpath  AI-supplied parent_path. Empty means
	 *                         "write at the mount root" when a mount is
	 *                         set, or "top-level" when not.
	 * @return string Joined slug-path or empty string for top-level.
	 */
	public static function compose_parent_path( string $mount, string $subpath ): string {
		$mount   = trim( trim( $mount ), '/' );
		$subpath = self::normalize_mounted_subpath( $mount, $subpath );

		if ( '' === $mount ) {
			return $subpath; // Free-range — AI path is absolute, or empty for top-level.
		}

		if ( '' === $subpath ) {
			return $mount;   // Write at the mount root.
		}

		return $mount . '/' . $subpath;
	}

	/**
	 * Normalize AI-supplied section paths into paths relative to the mount.
	 *
	 * @param string $mount   Operator-configured mount point.
	 * @param string $subpath AI-supplied section path.
	 * @return string Root-relative subpath within the mount.
	 */
	public static function normalize_mounted_subpath( string $mount, string $subpath ): string {
		$mount_parts = self::path_parts( $mount );
		$parts       = self::path_parts( $subpath );

		if ( empty( $mount_parts ) ) {
			return implode( '/', $parts );
		}

		do {
			$changed = false;

			if ( self::starts_with_parts( $parts, $mount_parts ) ) {
				$parts   = array_slice( $parts, count( $mount_parts ) );
				$changed = true;
			}

			if ( isset( $parts[0] ) && 'wiki' === $parts[0] ) {
				$parts   = array_slice( $parts, 1 );
				$changed = true;
			}
		} while ( $changed );

		return implode( '/', $parts );
	}

	/**
	 * Normalize generated-page target paths to the mounted wiki root.
	 *
	 * @param array  $generated_page Generated page identity payload.
	 * @param string $mount          Mounted root path.
	 * @return array Normalized payload.
	 */
	public static function normalize_generated_page_paths( array $generated_page, string $mount ): array {
		$mount = trim( trim( $mount ), '/' );
		if ( '' === $mount ) {
			return $generated_page;
		}

		$generated_page['root'] = $mount;
		if ( empty( $generated_page['target_path'] ) ) {
			return $generated_page;
		}

		$subpath                       = self::normalize_mounted_subpath( $mount, (string) $generated_page['target_path'] );
		$generated_page['target_path'] = '' === $subpath ? $mount : $mount . '/' . $subpath;

		return $generated_page;
	}

	/**
	 * Determine whether the tool call targets the mounted root article itself.
	 */
	private static function is_mount_root_article( string $mount, string $subpath, string $title, string $slug ): bool {
		if ( '' !== trim( $slug ) ) {
			return false;
		}

		if ( '' !== self::normalize_mounted_subpath( $mount, $subpath ) ) {
			return false;
		}

		$mount_parts = self::path_parts( $mount );
		$mount_leaf  = end( $mount_parts );

		return \sanitize_title( $title ) === $mount_leaf;
	}

	/**
	 * Build positive tool context for mounted wiki flows.
	 */
	private static function describe_mount_context( string $mount ): string {
		$mount = trim( trim( $mount ), '/' );
		if ( '' === $mount ) {
			return '';
		}

		$lines = array( sprintf( ' Work inside /%s as the canonical root.', $mount ) );

		if ( function_exists( 'get_page_by_path' ) && function_exists( 'get_pages' ) ) {
			$root = get_page_by_path( $mount, OBJECT, 'wiki' );
			if ( $root instanceof \WP_Post ) {
				$children = get_pages( array(
					'post_type'   => 'wiki',
					'post_status' => 'publish',
					'parent'      => (int) $root->ID,
					'sort_column' => 'post_title',
					'number'      => 12,
				) );
				$children = is_array( $children ) ? $children : array();

				$sections = array();
				foreach ( $children as $child ) {
					$sections[] = sprintf( '%s (%s)', $child->post_title, $child->post_name );
				}

				if ( ! empty( $sections ) ) {
					$lines[] = ' Current top-level sections: ' . implode( '; ', $sections ) . '.';
				}
			}
		}

		$lines[] = ' Choose an existing section when it matches the source topic; create a new section for a distinct durable topic.';

		return implode( '', $lines );
	}

	/**
	 * Read source metadata captured by the fetch step for the current job.
	 *
	 * AI tool calls can omit provenance fields even when the fetch packet carried
	 * them. Exact source-refresh jobs should still preserve that source metadata.
	 *
	 * @param int $job_id Data Machine job ID.
	 * @return array<string,string>
	 */
	private static function fetch_metadata_from_job( int $job_id ): array {
		if ( $job_id <= 0 ) {
			return array();
		}

		global $wpdb;
		if ( ! $wpdb instanceof \wpdb ) {
			return array();
		}

		$table = $wpdb->prefix . 'datamachine_jobs';
		$json  = $wpdb->get_var( $wpdb->prepare( 'SELECT engine_data FROM %i WHERE job_id = %d', $table, $job_id ) );
		$data  = json_decode( (string) $json, true );
		if ( ! is_array( $data ) ) {
			return array();
		}

		foreach ( (array) ( $data['direct_step_data_packets'] ?? array() ) as $packets ) {
			foreach ( is_array( $packets ) ? $packets : array() as $packet ) {
				$metadata    = is_array( $packet['metadata'] ?? null ) ? $packet['metadata'] : array();
				$engine_data = is_array( $metadata['_engine_data'] ?? null ) ? $metadata['_engine_data'] : array();
				$date        = (string) ( $engine_data['original_date_gmt'] ?? $metadata['original_date_gmt'] ?? '' );
				$source_url  = (string) ( $engine_data['source_url'] ?? $metadata['source_url'] ?? '' );
				$visibility  = (string) ( $engine_data['source_visibility'] ?? $metadata['source_visibility'] ?? '' );

				if ( '' !== $date || '' !== $source_url || '' !== $visibility ) {
					return array_filter(
						array(
							'original_date_gmt' => $date,
							'source_url'        => $source_url,
							'source_visibility' => $visibility,
						)
					);
				}
			}
		}

		return array();
	}

	/**
	 * Reject numeric article IDs that do not name a page written by this flow.
	 *
	 * Matching is by the flow's own Data Machine post-tracking provenance
	 * (`_datamachine_post_flow_id`), never by model output.
	 *
	 * @param string $slug       Model-supplied slug reference.
	 * @param string $parent_ref Composed parent reference.
	 * @param int    $job_id     Current Data Machine job ID.
	 * @return string Error message, or '' when the references are allowed.
	 */
	private static function unowned_numeric_reference_error( string $slug, string $parent_ref, int $job_id ): string {
		$refs = array();
		if ( '' !== trim( $slug ) && is_numeric( trim( $slug ) ) ) {
			$refs[] = (int) trim( $slug );
		}
		if ( ctype_digit( trim( $parent_ref ) ) ) {
			$refs[] = (int) trim( $parent_ref );
		}
		if ( empty( $refs ) ) {
			return '';
		}

		$flow_id = self::flow_id_from_job( $job_id );
		foreach ( $refs as $post_id ) {
			if ( $flow_id <= 0 || $post_id <= 0 || (int) get_post_meta( $post_id, self::FLOW_ID_META_KEY, true ) !== $flow_id ) {
				return sprintf(
					'wiki_upsert is not mounted, so article #%d cannot be targeted by ID: it was not written by this flow. Use the article title and parent_path instead.',
					$post_id
				);
			}
		}

		return '';
	}

	/**
	 * Resolve the flow that owns a Data Machine job.
	 *
	 * @param int $job_id Data Machine job ID.
	 * @return int Flow ID, or 0 when unknown.
	 */
	private static function flow_id_from_job( int $job_id ): int {
		if ( $job_id <= 0 || ! class_exists( '\DataMachine\Core\Database\Jobs\Jobs' ) ) {
			return 0;
		}

		// @phpstan-ignore-next-line Data Machine is an optional runtime dependency.
		$job = ( new \DataMachine\Core\Database\Jobs\Jobs() )->get_job( $job_id );

		return is_array( $job ) ? (int) ( $job['flow_id'] ?? 0 ) : 0;
	}

	/**
	 * Resolve the source visibility for a pipeline write from trusted context.
	 *
	 * Labels come from the handler config (operator-owned) and the fetch step
	 * metadata (provider-owned), never from model output. The most restrictive
	 * known label wins; when neither source supplies a known label the write
	 * fails closed to source-restricted.
	 *
	 * @param array $handler_config Handler configuration.
	 * @param array $fetch_metadata Fetch step metadata for the current job.
	 * @return string Normalized visibility label.
	 */
	public static function resolve_source_visibility( array $handler_config, array $fetch_metadata ): string {
		if ( ! class_exists( '\Intelligence_Access_Provenance' ) ) {
			return 'source-restricted';
		}

		$restricted = \Intelligence_Access_Provenance::VISIBILITY_SOURCE_RESTRICTED;
		$labels     = array();
		foreach ( array( $handler_config['source_visibility'] ?? '', $fetch_metadata['source_visibility'] ?? '' ) as $raw ) {
			$label = \Intelligence_Access_Provenance::normalize_visibility( $raw );
			if ( \Intelligence_Access_Provenance::VISIBILITY_UNKNOWN !== $label ) {
				$labels[] = $label;
			}
		}

		if ( empty( $labels ) ) {
			return $restricted;
		}

		foreach ( $labels as $label ) {
			if ( \Intelligence_Access_Provenance::is_restricted_visibility( $label ) ) {
				return $label;
			}
		}

		return \Intelligence_Access_Provenance::VISIBILITY_PUBLIC;
	}

	/**
	 * Split a slug path into sanitized path segments.
	 *
	 * @return string[]
	 */
	private static function path_parts( string $path ): array {
		return array_values( array_filter( array_map(
			static fn( string $part ): string => \sanitize_title( $part ),
			explode( '/', trim( trim( $path ), '/' ) )
		) ) );
	}

	/**
	 * Check whether a path begins with a segment prefix.
	 *
	 * @param string[] $parts
	 * @param string[] $prefix
	 */
	private static function starts_with_parts( array $parts, array $prefix ): bool {
		if ( count( $parts ) < count( $prefix ) ) {
			return false;
		}

		foreach ( $prefix as $index => $part ) {
			if ( ( $parts[ $index ] ?? null ) !== $part ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Handler display label.
	 *
	 * @return string
	 */
	public static function get_label(): string {
		return __( 'Wiki Upsert', 'intelligence' );
	}
}
