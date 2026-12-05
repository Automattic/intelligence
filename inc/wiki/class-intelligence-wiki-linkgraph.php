<?php
/**
 * Wiki Linkgraph Bridge — registers a `wikilink` extractor + resolver with
 * Data Machine's generic link graph.
 *
 * Data Machine 0.72.0 (Extra-Chill/data-machine#1146) made the built-in
 * internal-link graph pluggable via the `datamachine_link_extractors` and
 * `datamachine_link_resolvers` filters. Each registered `edge_type` is a
 * first-class participant: DM's own `html_anchor` type is registered the
 * same way we register `wikilink` here.
 *
 * Effect on the wiki UI:
 *   - The existing `intelligence/wiki-backlinks` block consumes
 *     `datamachine/get-backlinks` with `post_type=wiki`. Once the graph
 *     contains wikilink edges, the block populates automatically.
 *   - `datamachine/audit-internal-links` now reports meaningful orphan
 *     counts for wiki content instead of flagging every article as
 *     orphaned.
 *   - `datamachine/link-opportunities` and friends accept `types=wikilink`
 *     to scope aggregates.
 *
 * Architecture:
 *   - Extractor scans raw `post_content` for `[[slug]]` / `[[slug|Display]]`
 *     using the same regex as {@see Intelligence_Wiki_Wikilink_Render} so
 *     the graph and the rendered frontend stay in lockstep.
 *   - Resolver reuses {@see Intelligence_Wiki_Wikilink_Render::normalize_slug()}
 *     and {@see Intelligence_Wiki_Wikilink_Render::resolve_slug()}. A single
 *     slug → post ID path keeps "what the reader clicks" and "what the
 *     backlinks panel shows" identical.
 *   - Gated to wiki source posts. Wikilinks from other post types to wiki
 *     articles could be supported later by loosening the gate, but today's
 *     wiki convention is wiki-only — matching the render filter.
 *   - Registers unconditionally. If Data Machine is not active, the filters
 *     never fire and the callbacks are dead code. This is the correct
 *     composition-by-filter pattern (see AGENTS.md → Composition).
 *
 * @package Intelligence\Wiki
 * @since next
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Wiki_Linkgraph {

	/**
	 * Edge type for body wikilinks (`[[slug]]` / `[[slug|display]]`).
	 */
	const EDGE_TYPE_WIKILINK = 'wikilink';

	/**
	 * Edge type for observation→concept references.
	 *
	 * An observation's `references:` frontmatter / `_intelligence_observation_references`
	 * post meta lists wiki slugs the observation is about. Those land in
	 * the graph as edges of this type so graph consumers can scope to the
	 * chronological layer (`types: ['observation']`) or union it with
	 * wikilinks.
	 */
	const EDGE_TYPE_OBSERVATION = 'observation';

	/**
	 * Cache-bust transient key (DM core).
	 *
	 * DM's `auditInternalLinks` stashes the assembled graph here and
	 * rebuilds on TTL expiry. When a wiki post is saved we bust this so
	 * the next audit reflects the new content immediately instead of
	 * waiting for TTL.
	 */
	const GRAPH_TRANSIENT_KEY = 'datamachine_link_graph_v2';

	/**
	 * Register filters.
	 *
	 * @since next
	 */
	public static function register(): void {
		add_filter( 'datamachine_link_extractors', array( __CLASS__, 'register_extractor' ) );
		add_filter( 'datamachine_link_resolvers', array( __CLASS__, 'register_resolver' ) );

		// Bust DM's cached graph on every wiki post write so new edges
		// appear without waiting for TTL expiry or a forced rebuild.
		// Covers creates, updates, and trashes — all mutate the edge set.
		add_action( 'save_post_wiki', array( __CLASS__, 'bust_graph_cache' ), 10, 0 );
		add_action( 'trashed_post', array( __CLASS__, 'maybe_bust_graph_cache_on_trash' ) );
	}

	/**
	 * Register the wiki extractors (wikilink + observation) with DM's link graph.
	 *
	 * Registers two extractors from one class so body wikilinks and
	 * observation references emit distinct edge types against the same
	 * graph scan pass.
	 *
	 * @param mixed $extractors Existing extractor map keyed by edge type.
	 * @return array
	 */
	public static function register_extractor( $extractors ): array {
		if ( ! is_array( $extractors ) ) {
			$extractors = array();
		}

		$extractors[ self::EDGE_TYPE_WIKILINK ] = array(
			'label'       => __( 'Wiki [[slug]] link', 'intelligence' ),
			'description' => __( 'Obsidian-style wikilinks between wiki articles.', 'intelligence' ),
			'callback'    => array( __CLASS__, 'extract_edges' ),
		);

		$extractors[ self::EDGE_TYPE_OBSERVATION ] = array(
			'label'       => __( 'Observation reference', 'intelligence' ),
			'description' => __( 'Edges from observation atoms to the concept entries they reference via `references:` frontmatter. Reads `_intelligence_observation_references` post meta for posts flagged as observations. Emitted only for observation-flagged wiki posts; no-op on concepts and non-wiki content.', 'intelligence' ),
			'callback'    => array( __CLASS__, 'extract_observation_edges' ),
		);

		return $extractors;
	}

	/**
	 * Register wiki resolvers with DM's link graph.
	 *
	 * Both `wikilink` and `observation` edges resolve the same way — a
	 * slug/path string to a wiki post ID — so one underlying resolver
	 * powers both registrations.
	 *
	 * @param mixed $resolvers Existing resolver map keyed by edge type.
	 * @return array
	 */
	public static function register_resolver( $resolvers ): array {
		if ( ! is_array( $resolvers ) ) {
			$resolvers = array();
		}

		$resolvers[ self::EDGE_TYPE_WIKILINK ] = array(
			'callback' => array( __CLASS__, 'resolve_edge' ),
		);

		$resolvers[ self::EDGE_TYPE_OBSERVATION ] = array(
			'callback' => array( __CLASS__, 'resolve_edge' ),
		);

		return $resolvers;
	}

	/**
	 * Extract `[[slug]]` edges from post content.
	 *
	 * Only emits edges when the source post is a wiki article. Wikilinks in
	 * non-wiki post types are ignored to match the render filter's gating —
	 * a wikilink that does not render as a clickable anchor should not
	 * appear in the graph.
	 *
	 * Uses {@see Intelligence_Wiki_Wikilink_Render::COMBINED_REGEX}, which
	 * alternates between protected regions (`<a>`, `<code>`, `<pre>`) and
	 * wikilink literals. Matches in protected regions are consumed first,
	 * so we never emit an edge for a wikilink inside a code block or
	 * existing anchor tag.
	 *
	 * @param string $content Post content (raw `post_content`, pre-render).
	 * @param array  $context Extraction context from
	 *                        {@see DataMachine\Abilities\InternalLinkingAbilities::dispatchExtractors()}.
	 *                        Reads `post_type` and `post_id`.
	 * @return array List of edges suitable for DM graph storage.
	 */
	public static function extract_edges( string $content, array $context ): array {
		$post_type = isset( $context['post_type'] ) ? (string) $context['post_type'] : '';
		if ( 'wiki' !== $post_type ) {
			return array();
		}

		if ( '' === $content || false === strpos( $content, '[[' ) ) {
			return array();
		}

		if ( ! class_exists( 'Intelligence_Wiki_Wikilink_Render' ) ) {
			return array();
		}

		$matches = array();
		$count   = preg_match_all(
			Intelligence_Wiki_Wikilink_Render::COMBINED_REGEX,
			$content,
			$matches,
			PREG_SET_ORDER
		);

		if ( ! $count ) {
			return array();
		}

		$edges = array();
		$seen  = array();

		foreach ( $matches as $match ) {
			// Protected region (group 1 is `<a>` / `<code>` / `<pre>`)?
			// Drop — DM's dispatch stamps edge_type on returned items, but
			// a protected region is not a wikilink regardless.
			if ( ! empty( $match[1] ) ) {
				continue;
			}

			$slug_raw = isset( $match[4] ) ? (string) $match[4] : '';
			$display  = isset( $match[5] ) ? trim( (string) $match[5] ) : '';

			if ( '' === trim( $slug_raw ) ) {
				continue;
			}

			$slug = Intelligence_Wiki_Wikilink_Render::normalize_slug( $slug_raw );
			if ( '' === $slug ) {
				continue;
			}

			// De-dupe per source post: a wiki article linking to the same
			// slug twice generates one edge with count 2 via DM's graph
			// aggregator. The per-post dedupe here mirrors what DM's
			// html_anchor extractor does with `$seen[$clean_url]`.
			if ( isset( $seen[ $slug ] ) ) {
				continue;
			}
			$seen[ $slug ] = true;

			$edge = array(
				'target_hint' => $slug,
				'edge_type'   => self::EDGE_TYPE_WIKILINK,
				'location'    => 'body',
			);

			if ( '' !== $display ) {
				$edge['display'] = $display;
			}

			$edges[] = $edge;
		}

		return $edges;
	}

	/**
	 * Extract observation→concept edges from a post's `references:` meta.
	 *
	 * Only emits edges for wiki posts flagged as observations (via the
	 * `_intelligence_observation` post meta stamped by the `observe` action
	 * of `intelligence/wiki`). The extractor ignores `$content` entirely;
	 * the authoritative source of an observation's references is the
	 * `_intelligence_observation_references` meta — a JSON-encoded array
	 * of bare slugs. This is deliberate: observations often have zero
	 * wikilinks in body prose (the body is a short claim summary) while
	 * still referencing multiple concepts via frontmatter.
	 *
	 * @param string $content Post content (ignored — observation references
	 *                        live in meta, not body).
	 * @param array  $context Extraction context from DM's
	 *                        `dispatchExtractors()`. Reads `post_type`
	 *                        (must be `wiki`) and `post_id`.
	 * @return array List of edges with `edge_type: observation`.
	 */
	public static function extract_observation_edges( string $content, array $context ): array {
		unset( $content );

		$post_type = isset( $context['post_type'] ) ? (string) $context['post_type'] : '';
		if ( 'wiki' !== $post_type ) {
			return array();
		}

		$post_id = isset( $context['post_id'] ) ? (int) $context['post_id'] : 0;
		if ( $post_id <= 0 ) {
			return array();
		}

		// Only observation-flagged posts participate. Concepts, calendar
		// parents, and hand-authored entries skip this extractor entirely.
		if ( '1' !== (string) get_post_meta( $post_id, '_intelligence_observation', true ) ) {
			return array();
		}

		$raw_refs = (string) get_post_meta( $post_id, '_intelligence_observation_references', true );
		if ( '' === $raw_refs ) {
			return array();
		}

		$decoded = json_decode( $raw_refs, true );
		if ( ! is_array( $decoded ) ) {
			return array();
		}

		$normalize = class_exists( 'Intelligence_Wiki_Wikilink_Render' )
			? array( 'Intelligence_Wiki_Wikilink_Render', 'normalize_slug' )
			: null;

		$edges = array();
		$seen  = array();

		foreach ( $decoded as $raw_slug ) {
			if ( ! is_string( $raw_slug ) ) {
				continue;
			}
			$clean = trim( $raw_slug );
			if ( '' === $clean ) {
				continue;
			}

			// Use the same normalization the wikilink render/resolver
			// uses so observation references and body wikilinks point at
			// identical targets when they refer to the same concept.
			$slug = null !== $normalize ? call_user_func( $normalize, $clean ) : $clean;
			if ( '' === $slug ) {
				continue;
			}

			// Dedupe per source post — DM's aggregator sums repeats into
			// edge weight anyway; emitting duplicates is waste.
			if ( isset( $seen[ $slug ] ) ) {
				continue;
			}
			$seen[ $slug ] = true;

			$edges[] = array(
				'target_hint' => $slug,
				'edge_type'   => self::EDGE_TYPE_OBSERVATION,
				'location'    => 'frontmatter',
			);
		}

		return $edges;
	}

	/**
	 * Resolve a wikilink or observation edge `target_hint` to a wiki post ID.
	 *
	 * Both edge types resolve identically — a slug/path string to a wiki
	 * post ID — so this single resolver is registered under both keys. Thin
	 * wrapper around {@see Intelligence_Wiki_Wikilink_Render::resolve_slug()}
	 * so graph resolution, backlinks, audit, and the render filter share a
	 * single slug → post ID path. Changes to that path affect every consumer
	 * consistently.
	 *
	 * @param string $target_hint Normalized slug produced by an extractor.
	 * @param array  $context     Resolver context (unused; slug lookup is
	 *                            self-contained via `wiki` post type).
	 * @return int|null Post ID, or null if unresolved.
	 */
	public static function resolve_edge( string $target_hint, array $context ): ?int {
		unset( $context );

		if ( '' === $target_hint ) {
			return null;
		}

		if ( ! class_exists( 'Intelligence_Wiki_Wikilink_Render' ) ) {
			return null;
		}

		return Intelligence_Wiki_Wikilink_Render::resolve_slug( $target_hint );
	}

	/**
	 * Bust DM's cached link graph transient.
	 *
	 * Fired on every `save_post_wiki` so newly-created, edited, or
	 * newly-observed entries show up in backlinks / audit / orphan queries
	 * without waiting for TTL expiry. Cheap — one transient delete per
	 * wiki write. No-op when DM is absent (the transient doesn't exist).
	 */
	public static function bust_graph_cache(): void {
		delete_transient( self::GRAPH_TRANSIENT_KEY );
	}

	/**
	 * Bust the graph cache on wiki post trash.
	 *
	 * `trashed_post` fires for every post type so we gate here by the
	 * trashed post's type rather than via a type-scoped hook (there
	 * isn't one for trash). Busts unconditionally for any wiki trash —
	 * trashing removes edges from the graph, same as edits do.
	 *
	 * @param int $post_id ID of the post just trashed.
	 */
	public static function maybe_bust_graph_cache_on_trash( $post_id ): void {
		$post = get_post( (int) $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return;
		}
		if ( 'wiki' !== $post->post_type ) {
			return;
		}
		self::bust_graph_cache();
	}
}
