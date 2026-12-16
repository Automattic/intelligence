<?php
/**
 * Obsidian Vault Import Adapter
 *
 * Full-parity importer for Obsidian vaults. Extends the baseline
 * markdown-folder adapter with:
 *
 *   - YAML frontmatter parsing (native parser — vault frontmatter is trivial)
 *   - `[[wikilink]]` two-pass rewrite with path-aware collision handling
 *   - `![[image.png]]` / `![](path/img.png)` attachment enumeration + link
 *     rewriting to post-import media library URLs
 *   - `#tag` extraction from both frontmatter + body (nested `#a/b` flattened)
 *   - Daily-notes routing (YYYY-MM-DD.md) via wiki-observe
 *   - `.canvas` JSON → post with raw JSON preserved in meta
 *   - Skips `.obsidian/`, `.trash/`
 *
 * Detects by presence of an `.obsidian/` directory at the vault root.
 *
 * @package Intelligence\Abilities\Import
 * @since   0.11.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-import-path-guard.php';
require_once __DIR__ . '/class-markdown-folder-adapter.php';

class Intelligence_Obsidian_Adapter extends Intelligence_Markdown_Folder_Adapter {

	/**
	 * Extension blocklist for the skip-dir filter — Obsidian-specific.
	 *
	 * @var array<int, string>
	 */
	private const OBSIDIAN_SKIP_DIRS = array( '.obsidian', '.trash' );

	/**
	 * Attachment extensions the importer collects from media embeds.
	 *
	 * Mirrors the shared media allowlist (images, audio, video, PDF).
	 *
	 * @var array<int, string>
	 */
	private const ATTACHMENT_EXTS = Intelligence_Import_Path_Guard::ATTACHMENT_EXTS;

	// ==================================================================
	// Interface overrides
	// ==================================================================

	/**
	 * Primary Obsidian signature is the `.obsidian/` settings directory
	 * at the vault root. Fall back to markdown-folder detect when not
	 * present so users can force `--source=obsidian` on bare markdown
	 * trees that should round-trip through the richer adapter anyway.
	 */
	public static function detect( string $path ): bool {
		if ( ! is_dir( $path ) ) {
			return false;
		}
		if ( is_dir( rtrim( $path, '/' ) . '/.obsidian' ) ) {
			return true;
		}
		return parent::detect( $path );
	}

	public static function discover( string $path, array $options = array() ): array {
		$notes       = 0;
		$canvas      = 0;
		$attachments = 0;
		$bytes       = 0;

		if ( is_dir( $path ) ) {
			foreach ( self::walk_all_files( $path ) as $file ) {
				$ext = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
				if ( 'md' === $ext ) {
					++$notes;
				} elseif ( 'canvas' === $ext ) {
					++$canvas;
				} elseif ( in_array( $ext, self::ATTACHMENT_EXTS, true ) ) {
					++$attachments;
				}
				$size = @filesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable files contribute no size.
				if ( false !== $size ) {
					$bytes += (int) $size;
				}
			}
		}

		return array(
			'notes'       => $notes,
			'canvas'      => $canvas,
			'attachments' => $attachments,
			'total_bytes' => $bytes,
			'warnings'    => array(),
		);
	}

	public static function extract( string $path, array $options = array() ): array {
		$entities = array();
		$warnings = array();

		if ( ! is_dir( $path ) ) {
			return array(
				'entities' => array(),
				'warnings' => array( "Import path is not a directory: {$path}" ),
				'stats'    => array(
					'notes'       => 0,
					'attachments' => 0,
					'canvas'      => 0,
				),
			);
		}

		$default_status      = (string) ( $options['default_status'] ?? 'publish' );
		$default_parent_path = trim( (string) ( $options['default_parent_path'] ?? '' ), '/' );
		$vault_root          = rtrim( $path, '/' );

		// First pass — collect every note's (title, path) so wikilink
		// rewrite in the second pass can build a path-aware slug map.
		$notes    = array();
		$md_files = array();
		$canvas   = array();

		foreach ( self::walk_all_files( $vault_root ) as $file ) {
			$ext = strtolower( pathinfo( $file, PATHINFO_EXTENSION ) );
			if ( 'md' === $ext ) {
				$md_files[] = $file;
			} elseif ( 'canvas' === $ext ) {
				$canvas[] = $file;
			}
		}

		// Build title→(path=>slug) map for wikilink resolution.
		$link_map = array();
		foreach ( $md_files as $file ) {
			$relative_dir = self::relative_parent_dir( $file, $vault_root );
			$parent_path  = '' === $default_parent_path
				? $relative_dir
				: ( '' === $relative_dir ? $default_parent_path : "{$default_parent_path}/{$relative_dir}" );

			// Parse frontmatter + body so we can use frontmatter title/aliases.
			$raw = Intelligence_Import_Path_Guard::read_file( $file, $vault_root );
			if ( false === $raw ) {
				$warnings[] = "Could not read file: {$file}";
				continue;
			}
			$parsed      = self::split_frontmatter( $raw );
			$frontmatter = $parsed['frontmatter'];
			$body        = $parsed['body'];

			$title = trim( (string) ( $frontmatter['title'] ?? '' ) );
			if ( '' === $title ) {
				$title = self::extract_title( $body, $file );
			}

			$slug = self::slugify( $title );

			$notes[] = array(
				'file'        => $file,
				'frontmatter' => $frontmatter,
				'body'        => $body,
				'title'       => $title,
				'slug'        => $slug,
				'parent_path' => $parent_path,
			);

			// Path-aware key for collision handling.
			$link_map[ $title ][ $parent_path ] = $slug;

			// Aliases (frontmatter) also resolve to the same slug.
			$aliases = self::normalize_list( $frontmatter['aliases'] ?? array() );
			foreach ( $aliases as $alias ) {
				$link_map[ $alias ][ $parent_path ] = $slug;
			}
		}

		// Second pass — build entities, rewriting wikilinks using the map.
		foreach ( $notes as $note ) {
			$entity     = self::build_note_entity(
				$note,
				$vault_root,
				$link_map,
				$default_status,
				$options
			);
			$entities[] = $entity;
		}

		// Canvas files — one entity per .canvas.
		foreach ( $canvas as $canvas_file ) {
			$entity = self::build_canvas_entity(
				$canvas_file,
				$vault_root,
				$default_status,
				$default_parent_path
			);
			if ( null !== $entity ) {
				$entities[] = $entity;
			} else {
				$warnings[] = "Could not parse canvas file: {$canvas_file}";
			}
		}

		return array(
			'entities' => $entities,
			'warnings' => $warnings,
			'stats'    => array(
				'notes'       => count( $notes ),
				'attachments' => self::count_attachments( $entities ),
				'canvas'      => count( $canvas ),
			),
		);
	}

	// ==================================================================
	// Entity builders
	// ==================================================================

	/**
	 * Build a full note entity: frontmatter-adjusted title/status, body
	 * with wikilinks rewritten and inline tags extracted, attachments
	 * enumerated, daily-note detection.
	 *
	 * @param array  $note           Note record from first pass.
	 * @param string $vault_root     Vault root.
	 * @param array  $link_map       Title/alias → parent_path → slug map.
	 * @param string $default_status Status when frontmatter doesn't override.
	 * @param array  $options        Full options.
	 * @return array Entity.
	 */
	private static function build_note_entity(
		array $note,
		string $vault_root,
		array $link_map,
		string $default_status,
		array $options
	): array {
		$file        = $note['file'];
		$frontmatter = $note['frontmatter'];
		$body        = $note['body'];
		$title       = $note['title'];
		$parent_path = $note['parent_path'];

		// Wikilink rewrite.
		$link_result = self::rewrite_wikilinks( $body, $parent_path, $link_map );
		$body        = $link_result['content'];
		$unresolved  = $link_result['unresolved'];

		// Attachment discovery + link rewrite. `![[img.png]]` → embed
		// directive; `![](path/img.png)` → standard image ref. We don't
		// upload here — apply handler does. We just enumerate and rewrite
		// the markdown to reference the future attachment filename.
		$attachment_result = self::enumerate_and_rewrite_attachments( $body, $file, $vault_root );
		$body              = $attachment_result['content'];
		$attachments       = $attachment_result['attachments'];

		// Tag extraction. Frontmatter + inline `#tag`.
		$tags = self::extract_tags( $frontmatter, $body );

		// Status override from frontmatter, bounded by the operator status.
		$status = $default_status;
		if ( isset( $frontmatter['status'] ) && is_string( $frontmatter['status'] ) ) {
			$status = $frontmatter['status'];
		} elseif ( isset( $frontmatter['draft'] ) && self::yaml_truthy( $frontmatter['draft'] ) ) {
			$status = 'draft';
		} elseif ( isset( $frontmatter['private'] ) && self::yaml_truthy( $frontmatter['private'] ) ) {
			$status = 'private';
		}
		$status = Intelligence_Import_Path_Guard::bound_status( (string) $status, $default_status );

		// Daily-note detection: YYYY-MM-DD.md anywhere in the vault.
		$is_daily    = false;
		$observed_on = '';
		$basename    = pathinfo( $file, PATHINFO_FILENAME );
		if ( preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $basename, $match ) ) {
			$is_daily    = true;
			$observed_on = "{$match[1]}-{$match[2]}-{$match[3]}";
		}

		$source_id   = self::source_id_for( $file, $vault_root );
		$source_hash = hash( 'sha256', $body );

		return array(
			'source_id'            => $source_id,
			'source_hash'          => $source_hash,
			'title'                => $title,
			'content'              => $body,
			'parent_path'          => $parent_path,
			'status'               => $status,
			'frontmatter'          => $frontmatter,
			'tags'                 => $tags,
			'attachments'          => $attachments,
			'is_daily_note'        => $is_daily,
			'observed_on'          => $observed_on,
			'wikilinks_unresolved' => $unresolved,
		);
	}

	/**
	 * Canvas (.canvas) files are Obsidian's visual graph format. The
	 * cheap v1 stores the raw JSON in post meta and creates a stub
	 * article with a placeholder body — power users can render it later
	 * via a dedicated block. Importer's job is to preserve the bytes.
	 *
	 * @return array|null Entity, or null if JSON is unparseable.
	 */
	private static function build_canvas_entity(
		string $file,
		string $vault_root,
		string $default_status,
		string $default_parent_path
	): ?array {
		$raw = Intelligence_Import_Path_Guard::read_file( $file, $vault_root );
		if ( false === $raw ) {
			return null;
		}

		$decoded = json_decode( $raw, true );
		if ( null === $decoded && JSON_ERROR_NONE !== json_last_error() ) {
			return null;
		}

		$title = pathinfo( $file, PATHINFO_FILENAME );

		$relative_dir = self::relative_parent_dir( $file, $vault_root );
		$parent_path  = '' === $default_parent_path
			? $relative_dir
			: ( '' === $relative_dir ? $default_parent_path : "{$default_parent_path}/{$relative_dir}" );

		$body = sprintf(
			"> _Obsidian canvas file: %d nodes, %d edges. Raw graph stored in post meta `_intelligence_import_canvas_json`._\n",
			is_array( $decoded['nodes'] ?? null ) ? count( $decoded['nodes'] ) : 0,
			is_array( $decoded['edges'] ?? null ) ? count( $decoded['edges'] ) : 0
		);

		return array(
			'source_id'            => self::source_id_for( $file, $vault_root ),
			'source_hash'          => hash( 'sha256', $raw ),
			'title'                => $title,
			'content'              => $body,
			'parent_path'          => $parent_path,
			'status'               => $default_status,
			'frontmatter'          => array( '_canvas_raw' => $raw ),
			// No forced tags. The `is_canvas` entity flag + the
			// `_intelligence_import_canvas_json` post meta written by
			// apply_post_meta() are the canvas classifier signals —
			// users shouldn't find a literal "canvas" wiki_tag term
			// appearing in their site tag cloud after an import.
			'tags'                 => array(),
			'attachments'          => array(),
			'is_daily_note'        => false,
			'observed_on'          => '',
			'wikilinks_unresolved' => array(),
			'is_canvas'            => true,
		);
	}

	// ==================================================================
	// Wikilink rewrite
	// ==================================================================

	/**
	 * Rewrite `[[Target]]` and `[[Target|Alias]]` to `[[slug]]` based on
	 * the title→parent→slug map. Unresolved targets become stub markers
	 * (`[[unresolved-slug]]`) and are surfaced to the caller.
	 *
	 * Collision handling: when the same title exists in multiple parent
	 * paths, the importer prefers the one in the current note's parent
	 * (same-folder resolution — matches Obsidian's own behavior). If the
	 * current folder doesn't have a match, we fall back to the only
	 * candidate if unambiguous, or pick the shallowest path otherwise
	 * (deterministic tiebreak, surface the ambiguity to the user).
	 *
	 * `![[…]]` embeds are left alone here — attachments are handled by
	 * `enumerate_and_rewrite_attachments()`.
	 *
	 * @param string $content    Note body.
	 * @param string $parent_item Current note's parent_path (slug form).
	 * @param array  $link_map   title → parent_path → slug.
	 * @return array { content:string, unresolved:array }
	 */
	private static function rewrite_wikilinks( string $content, string $parent_item, array $link_map ): array {
		$unresolved = array();

		// Match non-embed wikilinks: `[[Target]]` or `[[Target|Alias]]`,
		// NOT preceded by `!` (which is the embed syntax).
		$rewritten = preg_replace_callback(
			'/(?<!\!)\[\[([^\]\|\n]+?)(?:\|([^\]\n]+?))?\]\]/',
			static function ( array $match_value ) use ( $parent_item, $link_map, &$unresolved ): string {
				$target = trim( $match_value[1] );
				$alias  = isset( $match_value[2] ) ? trim( $match_value[2] ) : '';

				// Strip `#section` and `^block-ref` — out of scope for v1.
				$base_target = preg_replace( '/[#^].*$/', '', $target ) ?? $target;
				$base_target = trim( $base_target );

				if ( '' === $base_target ) {
					return $match_value[0];
				}

				$candidates = $link_map[ $base_target ] ?? array();

				if ( empty( $candidates ) ) {
					$stub_slug    = self::slugify( $base_target );
					$unresolved[] = array(
						'target' => $base_target,
						'alias'  => $alias,
					);
					return '' !== $alias
						? "[[{$stub_slug}|{$alias}]]"
						: "[[{$stub_slug}]]";
				}

				// Path-aware resolution.
				if ( isset( $candidates[ $parent_item ] ) ) {
					$slug = $candidates[ $parent_item ];
				} elseif ( 1 === count( $candidates ) ) {
					$slug = reset( $candidates );
				} else {
					// Deterministic tie-break: shallowest path wins.
					$sorted = $candidates;
					uksort(
						$sorted,
						static fn( string $a, string $b ): int => substr_count( $a, '/' ) <=> substr_count( $b, '/' )
					);
					$slug = reset( $sorted );
				}

				return '' !== $alias
					? "[[{$slug}|{$alias}]]"
					: "[[{$slug}]]";
			},
			$content
		);

		return array(
			'content'    => null === $rewritten ? $content : $rewritten,
			'unresolved' => $unresolved,
		);
	}

	// ==================================================================
	// Attachments
	// ==================================================================

	/**
	 * Enumerate `![[file]]` and `![](path/file)` references, collect
	 * them as attachments, rewrite the markdown to point at the future
	 * media library filename.
	 *
	 * We defer actual uploads to the apply handler — importer's contract
	 * is "build the plan", not "touch wp_posts". Each attachment carries
	 * the resolved absolute path on disk and the target filename we want
	 * the media library to use, giving the apply handler enough to do
	 * hash-based dedup and rewrite the final URL.
	 *
	 * @return array { content:string, attachments:array<int,array> }
	 */
	private static function enumerate_and_rewrite_attachments(
		string $content,
		string $note_file,
		string $vault_root
	): array {
		$attachments = array();

		// Run the standard-markdown `![alt](href)` regex FIRST. If we
		// ran the `![[…]]` rewrite first, its output (`![](attachments/…)`)
		// would get re-matched by the standard regex on the second pass,
		// producing duplicates and looking up the file again from a bad
		// relative path. Order matters.
		$content = preg_replace_callback(
			'/!\[([^\]]*?)\]\(([^)\s]+?)(?:\s+"[^"]*")?\)/',
			static function ( array $match_value ) use ( $note_file, $vault_root, &$attachments ): string {
				$alt  = $match_value[1];
				$href = $match_value[2];

				// Remote URLs pass through untouched.
				if ( preg_match( '#^[a-z]+://#i', $href ) || str_starts_with( $href, '//' ) ) {
					return $match_value[0];
				}

				$resolved = self::resolve_attachment_path( $href, $note_file, $vault_root );
				if ( null === $resolved ) {
					return $match_value[0];
				}
				$target_filename = self::target_filename_for( $resolved, $vault_root );
				$attachments[]   = array(
					'local_path'      => $resolved,
					'target_filename' => $target_filename,
				);
				return "![{$alt}](attachments/{$target_filename})";
			},
			$content
		) ?? $content;

		// `![[file.ext]]` or `![[file.ext|size]]` embed syntax.
		$content = preg_replace_callback(
			'/!\[\[([^\]\|\n]+?)(?:\|[^\]\n]*?)?\]\]/',
			static function ( array $match_value ) use ( $note_file, $vault_root, &$attachments ): string {
				$ref      = trim( $match_value[1] );
				$resolved = self::resolve_attachment_path( $ref, $note_file, $vault_root );
				if ( null === $resolved ) {
					return $match_value[0];
				}
				$target_filename = self::target_filename_for( $resolved, $vault_root );
				$attachments[]   = array(
					'local_path'      => $resolved,
					'target_filename' => $target_filename,
				);
				return "![](attachments/{$target_filename})";
			},
			$content
		) ?? $content;

		// Dedupe by local_path — both regexes can match the same file
		// when an `![[foo.png]]` gets rewritten to `![](attachments/foo.png)`
		// mid-pass. Upload step would dedupe via hash anyway, but keeping
		// the entity list clean makes stats and preview summaries accurate.
		$seen   = array();
		$unique = array();
		foreach ( $attachments as $att ) {
			$key = $att['local_path'];
			if ( '' === $key || isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$unique[]     = $att;
		}

		return array(
			'content'     => $content,
			'attachments' => $unique,
		);
	}

	/**
	 * Resolve an attachment reference to an absolute filesystem path.
	 *
	 * Attempts in this order:
	 *   1. Relative to the note's own directory (`./img/foo.png`).
	 *   2. Absolute-in-vault (`foo.png` looked up by basename anywhere
	 *      under the vault — Obsidian allows bare filenames).
	 *
	 * Returns null when the file can't be found, resolves outside the vault
	 * root, or is not an allowed media type.
	 */
	private static function resolve_attachment_path( string $ref, string $note_file, string $vault_root ): ?string {
		// Strip any URL fragment / query — Obsidian doesn't produce these,
		// but normal markdown might.
		$ref = explode( '#', $ref, 2 )[0];
		$ref = explode( '?', $ref, 2 )[0];
		$ref = trim( $ref );
		if ( '' === $ref || ! Intelligence_Import_Path_Guard::is_allowed_attachment( $ref ) ) {
			return null;
		}

		$real_vault_root = Intelligence_Import_Path_Guard::real_root( $vault_root );
		if ( null === $real_vault_root ) {
			return null;
		}

		// 1. Relative to note directory.
		$real = Intelligence_Import_Path_Guard::confine_file( dirname( $note_file ) . '/' . $ref, $real_vault_root );
		if ( null !== $real && Intelligence_Import_Path_Guard::is_allowed_attachment( $real ) ) {
			return $real;
		}

		// 2. Bare filename — walk the vault looking for a match. Cached
		// per vault root via a static so a 5000-note vault doesn't re-walk
		// for every `![[foo.png]]`.
		static $indexes = array();
		if ( ! isset( $indexes[ $real_vault_root ] ) ) {
			$index = array();
			foreach ( self::walk_all_files( $vault_root ) as $file ) {
				$index[ strtolower( basename( $file ) ) ] = $file;
			}
			$indexes[ $real_vault_root ] = $index;
		}
		$key   = strtolower( basename( $ref ) );
		$match = $indexes[ $real_vault_root ][ $key ] ?? null;
		if ( null === $match ) {
			return null;
		}
		$real = Intelligence_Import_Path_Guard::confine_file( $match, $real_vault_root );
		if ( null === $real || ! Intelligence_Import_Path_Guard::is_allowed_attachment( $real ) ) {
			return null;
		}
		return $real;
	}

	/**
	 * Build a safe filename for the target media library.
	 *
	 * Uses the vault-relative path (not just the basename) so two
	 * attachments with the same basename in different subdirectories
	 * — e.g. `notes/2025/chart.png` and `notes/2024/chart.png` — don't
	 * collapse to the same target filename. The downstream
	 * `rewrite_attachment_urls()` step does a literal
	 * `str_replace('attachments/<target>', …)` on the rewritten body,
	 * so preserving per-path uniqueness here keeps two different images
	 * from being cross-wired to whichever upload won the hash dedup.
	 *
	 * Falls back to a deterministic short hash suffix when the relative
	 * path can't be derived (edge case: attachment resolved outside the
	 * vault root).
	 */
	private static function target_filename_for( string $abs_path, string $vault_root ): string {
		$ext        = strtolower( pathinfo( $abs_path, PATHINFO_EXTENSION ) );
		$vault_real = realpath( $vault_root );
		$file_real  = realpath( $abs_path );
		$relative   = '';

		if ( false !== $vault_real && false !== $file_real && Intelligence_Import_Path_Guard::is_within( $file_real, $vault_real ) ) {
			$relative = ltrim( substr( $file_real, strlen( $vault_real ) ), '/\\' );
		}

		if ( '' === $relative ) {
			// Outside-vault attachment. Derive a stable hash suffix so
			// repeated imports produce the same target filename.
			$hash = substr( hash( 'sha1', $abs_path ), 0, 8 );
			$bare = self::sluggify_filename( pathinfo( $abs_path, PATHINFO_FILENAME ) );
			$bare = '' === $bare ? 'file' : $bare;
			return "{$bare}-{$hash}.{$ext}";
		}

		// Normalize Windows path separators + drop the extension so we
		// can slug-join each segment into a flat filename.
		$relative = str_replace( '\\', '/', $relative );
		$relative = preg_replace( '/\.[^.\/]+$/', '', $relative ) ?? $relative;

		$parts  = array_values( array_filter( array_map(
			array( self::class, 'sluggify_filename' ),
			explode( '/', $relative )
		) ) );
		$joined = implode( '-', $parts );
		if ( '' === $joined ) {
			$joined = 'file';
		}
		return "{$joined}.{$ext}";
	}

	/**
	 * Lowercase + non-alnum-to-dash collapse, for one filename segment.
	 */
	private static function sluggify_filename( string $segment ): string {
		$s = strtolower( $segment );
		$s = preg_replace( '/[^a-z0-9]+/', '-', $s ) ?? $s;
		return trim( $s, '-' );
	}

	/**
	 * Total attachment count across entity list (for stats).
	 */
	private static function count_attachments( array $entities ): int {
		$count = 0;
		foreach ( $entities as $entity ) {
			$count += count( $entity['attachments'] ?? array() );
		}
		return $count;
	}

	// ==================================================================
	// Tags
	// ==================================================================

	/**
	 * Extract `wiki_tag` term slugs from frontmatter (key `tags`) and
	 * inline `#tag` syntax in the body. Nested tags like `#parent/child`
	 * are flattened to `parent-child`. Unique + sorted for stability.
	 */
	private static function extract_tags( array $frontmatter, string $body ): array {
		$tags = self::normalize_list( $frontmatter['tags'] ?? array() );

		// Inline `#tag` — allow word chars, `-`, `_`, `/` (nested), but
		// reject if preceded by a word character (avoids matching IDs /
		// URL fragments like `#42` inside sentences).
		//
		// Also skip inside fenced code blocks — Obsidian ignores `#tag`
		// there, and so should we. Strip ```…``` blocks before matching.
		$stripped = preg_replace( '/```.*?```/s', '', $body ) ?? $body;
		$stripped = preg_replace( '/`[^`\n]*`/', '', $stripped ) ?? $stripped;

		if ( preg_match_all( '/(?<![\w&])#([a-zA-Z][\w\-\/]*)/', $stripped, $matches ) ) {
			foreach ( $matches[1] as $raw ) {
				$tags[] = $raw;
			}
		}

		$normalized = array();
		foreach ( $tags as $tag ) {
			$tag = strtolower( (string) $tag );
			$tag = str_replace( '/', '-', $tag );
			$tag = preg_replace( '/[^a-z0-9\-]+/', '-', $tag ) ?? $tag;
			$tag = trim( $tag, '-' );
			if ( '' !== $tag ) {
				$normalized[] = $tag;
			}
		}

		$normalized = array_values( array_unique( $normalized ) );
		sort( $normalized );
		return $normalized;
	}

	// ==================================================================
	// Frontmatter parsing (native, no symfony/yaml)
	// ==================================================================

	/**
	 * Split a raw file's contents into { frontmatter: array, body: string }.
	 *
	 * Vault frontmatter is trivial YAML — scalars, lists, and the
	 * occasional quoted string. We don't support anchors, merges, or
	 * multi-line block scalars. That's enough for 99% of real vaults;
	 * unrecognized syntax falls through as a raw string and the import
	 * keeps going.
	 */
	public static function split_frontmatter( string $raw ): array {
		$raw = str_replace( "\r\n", "\n", $raw );
		if ( ! str_starts_with( $raw, "---\n" ) ) {
			return array(
				'frontmatter' => array(),
				'body'        => $raw,
			);
		}
		$end = strpos( $raw, "\n---\n", 4 );
		if ( false === $end ) {
			return array(
				'frontmatter' => array(),
				'body'        => $raw,
			);
		}
		$yaml_raw = substr( $raw, 4, $end - 4 );
		$body     = ltrim( substr( $raw, $end + 5 ), "\n" );

		return array(
			'frontmatter' => self::parse_simple_yaml( $yaml_raw ),
			'body'        => $body,
		);
	}

	/**
	 * Tiny hand-rolled YAML parser. Supports:
	 *
	 *   - `key: value` scalars (quoted or bare)
	 *   - `key: [a, b, c]` inline lists
	 *   - multi-line lists:
	 *         key:
	 *           - a
	 *           - b
	 *   - booleans (`true`/`false`/`yes`/`no`)
	 *
	 * Nested objects and block scalars fall back to treating the
	 * remaining lines as a raw string under the key.
	 */
	private static function parse_simple_yaml( string $yaml ): array {
		$result = array();
		$lines  = explode( "\n", $yaml );
		$total  = count( $lines );
		$i      = 0;

		while ( $i < $total ) {
			$line = $lines[ $i ];
			$trim = rtrim( $line );
			if ( '' === trim( $trim ) || str_starts_with( ltrim( $trim ), '#' ) ) {
				++$i;
				continue;
			}
			if ( ! preg_match( '/^([A-Za-z_][\w\-]*)\s*:\s*(.*)$/', $trim, $match ) ) {
				++$i;
				continue;
			}
			$key   = $match[1];
			$value = $match[2];

			if ( '' === $value ) {
				// Look ahead for multi-line list items starting with `- `.
				$list = array();
				$j    = $i + 1;
				while ( $j < $total ) {
					$next = $lines[ $j ];
					if ( preg_match( '/^\s*-\s*(.*)$/', $next, $lm ) ) {
						$list[] = self::scalar_value( $lm[1] );
						++$j;
						continue;
					}
					if ( '' === trim( $next ) ) {
						++$j;
						continue;
					}
					break;
				}
				$result[ $key ] = $list;
				$i              = $j;
				continue;
			}

			// Inline list.
			if ( str_starts_with( $value, '[' ) && str_ends_with( $value, ']' ) ) {
				$inner          = substr( $value, 1, -1 );
				$items          = array_map(
					static fn( $s ) => self::scalar_value( trim( $s ) ),
					'' === $inner ? array() : explode( ',', $inner )
				);
				$result[ $key ] = array_values( array_filter(
					$items,
					static fn( $v ) => '' !== $v && null !== $v
				) );
				++$i;
				continue;
			}

			$result[ $key ] = self::scalar_value( $value );
			++$i;
		}

		return $result;
	}

	/**
	 * Coerce a YAML scalar. Removes quotes, parses booleans, leaves
	 * dates/numbers as strings so downstream code doesn't have to guess.
	 */
	private static function scalar_value( string $raw ) {
		$v = trim( $raw );
		if ( '' === $v ) {
			return '';
		}
		if ( '"' === $v[0] && '"' === substr( $v, -1 ) ) {
			return stripcslashes( substr( $v, 1, -1 ) );
		}
		if ( "'" === $v[0] && "'" === substr( $v, -1 ) ) {
			return substr( $v, 1, -1 );
		}
		$lower = strtolower( $v );
		if ( 'true' === $lower || 'yes' === $lower ) {
			return true;
		}
		if ( 'false' === $lower || 'no' === $lower ) {
			return false;
		}
		if ( 'null' === $lower || '~' === $v ) {
			return null;
		}
		return $v;
	}

	// ==================================================================
	// Misc utilities
	// ==================================================================

	/**
	 * Obsidian-specific skip list extends the base's `.git` etc.
	 */
	protected static function should_skip_dir( string $basename ): bool {
		if ( parent::should_skip_dir( $basename ) ) {
			return true;
		}
		return in_array( $basename, self::OBSIDIAN_SKIP_DIRS, true );
	}

	/**
	 * Walk every file (any extension) under the vault, respecting the
	 * same skip-dir policy as walk_md_files. Used for attachment index
	 * and stats.
	 *
	 * @return \Generator<string>
	 */
	protected static function walk_all_files( string $root ): \Generator {
		$root = rtrim( $root, '/' );
		if ( ! is_dir( $root ) ) {
			return;
		}
		$real_root = Intelligence_Import_Path_Guard::real_root( $root );
		if ( null === $real_root ) {
			return;
		}

		// Symlinked directories are not descended into; file entries are
		// yielded only when their resolved target stays inside the root.
		$iter   = new \RecursiveDirectoryIterator(
			$root,
			\FilesystemIterator::SKIP_DOTS
		);
		$filter = new \RecursiveCallbackFilterIterator(
			$iter,
			static function ( \SplFileInfo $current ): bool {
				if ( $current->isDir() ) {
					return ! static::should_skip_dir( $current->getBasename() );
				}
				return true;
			}
		);
		$walker = new \RecursiveIteratorIterator( $filter, \RecursiveIteratorIterator::LEAVES_ONLY );

		foreach ( $walker as $file ) {
			if ( ! $file->isFile() ) {
				continue;
			}
			$real = realpath( $file->getPathname() );
			if ( false === $real || ! Intelligence_Import_Path_Guard::is_within( $real, $real_root ) ) {
				continue;
			}
			yield $file->getPathname();
		}
	}

	/**
	 * Normalize a YAML list-or-scalar into a clean string list.
	 *
	 * Frontmatter `tags: foo` and `tags: [foo, bar]` both land here; so
	 * does the multi-line form from parse_simple_yaml.
	 */
	private static function normalize_list( $value ): array {
		if ( is_array( $value ) ) {
			return array_values( array_filter(
				array_map( static fn( $v ) => is_scalar( $v ) ? trim( (string) $v ) : '', $value ),
				static fn( $v ) => '' !== $v
			) );
		}
		if ( is_string( $value ) && '' !== trim( $value ) ) {
			return array( trim( $value ) );
		}
		return array();
	}

	/**
	 * Strict YAML-truthy test — `true` only when the value is the
	 * literal bool `true`, or the string "true"/"yes"/"1" after
	 * trimming + lowercasing. Anything else (empty strings, unknown
	 * words, arrays, null) is `false`.
	 *
	 * Frontmatter needs a conservative default: `draft: maybe` should
	 * NOT be treated as `draft: true`.
	 */
	private static function yaml_truthy( $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}
		if ( is_string( $value ) ) {
			$lower = strtolower( trim( $value ) );
			return in_array( $lower, array( 'true', 'yes', '1' ), true );
		}
		return (bool) $value;
	}

	/**
	 * WP-compatible slug derivation. Mirrors `sanitize_title` minimally
	 * for portability (the adapters must work in tests without WP
	 * loaded).
	 */
	private static function slugify( string $title ): string {
		$s = strtolower( $title );
		$s = preg_replace( '/[^a-z0-9]+/', '-', $s ) ?? $s;
		return trim( $s, '-' );
	}
}
