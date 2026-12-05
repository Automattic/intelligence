<?php
/**
 * Wiki Import Adapter Interface
 *
 * Contract every import source adapter must satisfy. Deliberately matches
 * the `src/adapters/*.ts` shape from
 * https://github.com/Automattic/data-liberation-agent — each adapter
 * exposes three pure static methods:
 *
 *   - detect( path )   → bool      : "Is this path a vault of my kind?"
 *   - discover( path ) → array     : lightweight inventory (counts, warnings).
 *   - extract( path )  → array     : full walk → Entity[] used by the
 *                                    `intelligence/wiki-import` ability.
 *
 * Adapters register themselves through the
 * `intelligence_wiki_import_adapters` filter:
 *
 *   add_filter( 'intelligence_wiki_import_adapters', function ( $adapters ) {
 *       $adapters['my-source'] = array(
 *           'label'    => 'My Source',
 *           'detect'   => array( My_Source_Adapter::class, 'detect' ),
 *           'discover' => array( My_Source_Adapter::class, 'discover' ),
 *           'extract'  => array( My_Source_Adapter::class, 'extract' ),
 *       );
 *       return $adapters;
 *   } );
 *
 * Third-party adapters (Notion, Roam, Bear, LogSeq…) register the same
 * way with zero Intelligence-core changes.
 *
 * ### Entity shape
 *
 * `extract()` returns a list of associative arrays with this shape:
 *
 *   [
 *     'source_id'            => string  // stable per-vault path/id (for re-import)
 *     'source_hash'          => string  // sha256 of canonical content — diff driver
 *     'title'                => string  // article title (H1 or filename or frontmatter)
 *     'content'              => string  // markdown body minus frontmatter, wikilinks rewritten to slugs
 *     'parent_path'          => string  // slash-separated parent path ("" = top-level)
 *     'status'               => string  // publish|draft|private — adapter default + frontmatter override
 *     'frontmatter'          => array   // raw YAML frontmatter (merged into post meta)
 *     'tags'                 => array   // list of post_tag term slugs/names (frontmatter + inline #tags)
 *     'attachments'          => array   // [ [ 'local_path'=>..., 'target_filename'=>... ], ... ]
 *     'is_daily_note'        => bool    // route through wiki-observe instead of wiki-upsert
 *     'observed_on'          => string  // YYYY-MM-DD for daily-note routing (optional)
 *     'wikilinks_unresolved' => array   // link targets that didn't resolve — surface in pending-action summary
 *   ]
 *
 * Adapters SHOULD fill every key (empty arrays/strings for unused ones)
 * so the apply handler doesn't need to null-coalesce on every field.
 *
 * @package Intelligence\Abilities\Import
 * @since   0.11.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Contract marker interface — since PHP doesn't require `implements` for
 * static-only contracts, this is documentation-first. The filter surface
 * accepts any callable; adapters that happen to implement this interface
 * get a loud "method not found" error if they drift out of contract.
 *
 * @since 1.0.0
 */
interface Intelligence_Import_Adapter_Interface {

	/**
	 * Does the path look like a vault of this kind?
	 *
	 * Cheap check — file existence, directory marker, top-level shape.
	 * Used by the dispatcher when `source` is set to "auto" (future work)
	 * and as a sanity gate before full discovery.
	 *
	 * @param string $path Absolute filesystem path.
	 * @return bool
	 */
	public static function detect( string $path ): bool;

	/**
	 * Lightweight inventory of the vault.
	 *
	 * Walks quickly and returns counts + warnings without actually
	 * extracting full entity content. Useful for preflight summaries
	 * ("412 notes, 38 attachments, 0 canvas files, 5 wikilinks may be
	 * ambiguous…") before a full extract.
	 *
	 * @param string $path    Absolute filesystem path.
	 * @param array  $options Adapter-specific options.
	 * @return array Discovery result — shape is adapter-specific.
	 */
	public static function discover( string $path, array $options = array() ): array;

	/**
	 * Full walk → Entity[].
	 *
	 * This is the meaty call: walks the vault, parses frontmatter,
	 * rewrites wikilinks, enumerates attachments, returns the entity
	 * list the import ability stages.
	 *
	 * Errors during extraction should be collected per-entity under a
	 * `errors` array on the result rather than thrown — a single bad
	 * note should not abort a 5000-note import.
	 *
	 * @param string $path    Absolute filesystem path.
	 * @param array  $options Adapter-specific options. Common keys:
	 *                        - `default_status` (string) — create status.
	 *                        - `default_parent_path` (string) — prepend to parent_path.
	 * @return array {
	 *     @type array  $entities Entity[] (see top of file for shape).
	 *     @type array  $warnings Non-fatal issues surfaced to the user.
	 *     @type array  $stats    Counts for the preview summary.
	 * }
	 */
	public static function extract( string $path, array $options = array() ): array;
}
