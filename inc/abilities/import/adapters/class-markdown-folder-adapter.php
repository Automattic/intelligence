<?php
/**
 * Markdown Folder Import Adapter
 *
 * Baseline importer for "a folder of .md files". No frontmatter parsing,
 * no wikilink rewriting, no attachments — each `.md` file becomes one
 * wiki entity with:
 *
 *   - title: first H1 in the file, else the filename sans extension
 *   - content: file body, minus any leading YAML frontmatter block
 *   - parent_path: the file's directory relative to the vault root
 *
 * Parent paths use forward slashes and are fed straight to
 * `wiki-upsert` which auto-creates missing intermediate nodes.
 *
 * This is the minimum viable importer — useful for generic markdown
 * notes directories (Bear exports, simple notebooks, docs trees).
 * The Obsidian adapter extends this with frontmatter/wikilink/attachment
 * handling.
 *
 * @package Intelligence\Abilities\Import
 * @since   0.11.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-import-adapter-interface.php';
require_once __DIR__ . '/class-import-path-guard.php';

class Intelligence_Markdown_Folder_Adapter implements Intelligence_Import_Adapter_Interface {

	/**
	 * Directory names we never descend into, regardless of adapter.
	 *
	 * Kept here (not on the interface) so subclasses can extend.
	 *
	 * @var array<int, string>
	 */
	protected const SKIP_DIRS = array( '.git', '.svn', '.hg', 'node_modules', '__MACOSX' );

	/**
	 * {@inheritDoc}
	 *
	 * A path qualifies as a markdown folder if it's a readable directory
	 * that contains at least one `.md` file anywhere in its tree. We
	 * stop at the first match to keep detect() cheap.
	 */
	public static function detect( string $path ): bool {
		if ( ! is_dir( $path ) || ! is_readable( $path ) ) {
			return false;
		}

		foreach ( self::walk_md_files( $path ) as $_file ) {
			return true;
		}
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public static function discover( string $path, array $options = array() ): array {
		$count      = 0;
		$total_size = 0;

		if ( is_dir( $path ) ) {
			foreach ( self::walk_md_files( $path ) as $file ) {
				++$count;
				$size = @filesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable files contribute no size.
				if ( false !== $size ) {
					$total_size += (int) $size;
				}
			}
		}

		return array(
			'notes'       => $count,
			'total_bytes' => $total_size,
			'attachments' => 0,
			'canvas'      => 0,
			'warnings'    => array(),
		);
	}

	/**
	 * {@inheritDoc}
	 */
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
				),
			);
		}

		$default_status      = (string) ( $options['default_status'] ?? 'publish' );
		$default_parent_path = trim( (string) ( $options['default_parent_path'] ?? '' ), '/' );
		$vault_root          = rtrim( $path, '/' );

		foreach ( self::walk_md_files( $vault_root ) as $file ) {
			$entity = static::extract_entity( $file, $vault_root, $default_status, $default_parent_path, $options );
			if ( is_string( $entity ) ) {
				$warnings[] = $entity;
				continue;
			}
			$entities[] = $entity;
		}

		return array(
			'entities' => $entities,
			'warnings' => $warnings,
			'stats'    => array(
				'notes'       => count( $entities ),
				'attachments' => 0,
			),
		);
	}

	// ------------------------------------------------------------------
	// Subclass hooks
	// ------------------------------------------------------------------

	/**
	 * Build one entity from one `.md` file. The Obsidian adapter overrides
	 * this to add frontmatter parsing, wikilink rewriting, attachment
	 * handling, and daily-note routing. Returns either a shaped entity
	 * array or a warning string that the caller promotes into `warnings`.
	 *
	 * @param string $file                Absolute path to the `.md` file.
	 * @param string $vault_root          Absolute path to the vault root.
	 * @param string $default_status      Create status default.
	 * @param string $default_parent_path Prefix for every parent path.
	 * @param array  $options             Full adapter options (passed through).
	 * @return array|string Entity array, or warning string on soft failure.
	 */
	protected static function extract_entity(
		string $file,
		string $vault_root,
		string $default_status,
		string $default_parent_path,
		array $options
	) {
		$raw = Intelligence_Import_Path_Guard::read_file( $file, $vault_root );
		if ( false === $raw ) {
			return "Could not read file: {$file}";
		}

		// Baseline: parse a tiny YAML frontmatter subset emitted by wiki
		// bundle exports. Obsidian keeps richer parsing in its subclass.
		$parsed = self::parse_frontmatter( $raw );
		$body   = $parsed['body'];
		$meta   = $parsed['meta'];

		$title  = self::extract_title( $body, $file, $meta );
		$status = self::status_from_frontmatter( $meta, $default_status );

		$relative_dir = self::relative_parent_dir( $file, $vault_root );
		$slug         = '';
		if ( self::is_index_file( $file ) && '' !== $relative_dir ) {
			$parts        = explode( '/', $relative_dir );
			$slug         = (string) array_pop( $parts );
			$relative_dir = implode( '/', $parts );
		}
		$parent_path = '' === $default_parent_path
			? $relative_dir
			: ( '' === $relative_dir ? $default_parent_path : "{$default_parent_path}/{$relative_dir}" );

		$source_id   = self::source_id_for( $file, $vault_root );
		$source_hash = hash( 'sha256', $body );

		return array(
			'source_id'            => $source_id,
			'source_hash'          => $source_hash,
			'title'                => $title,
			'content'              => $body,
			'parent_path'          => $parent_path,
			'slug'                 => $slug,
			'status'               => $status,
			'frontmatter'          => array(),
			'tags'                 => array(),
			'attachments'          => array(),
			'is_daily_note'        => false,
			'observed_on'          => '',
			'wikilinks_unresolved' => array(),
		);
	}

	// ------------------------------------------------------------------
	// Shared helpers
	// ------------------------------------------------------------------

	/**
	 * Generator yielding absolute paths to every `.md` file under $root,
	 * skipping hidden dirs (other than configured opt-ins) and the common
	 * VCS / build directories in SKIP_DIRS. Subclasses extend the skip
	 * list by overriding `should_skip_dir()`.
	 *
	 * Symlinked directories are not descended into, and file entries are
	 * yielded only when their resolved target stays inside the root.
	 *
	 * @param string $root Absolute path to the vault root.
	 * @return \Generator<string>
	 */
	protected static function walk_md_files( string $root ): \Generator {
		$root = rtrim( $root, '/' );
		if ( ! is_dir( $root ) || ! is_readable( $root ) ) {
			return;
		}
		$real_root = Intelligence_Import_Path_Guard::real_root( $root );
		if ( null === $real_root ) {
			return;
		}

		$directory_iter = new \RecursiveDirectoryIterator(
			$root,
			\FilesystemIterator::SKIP_DOTS
		);

		$filter = new \RecursiveCallbackFilterIterator(
			$directory_iter,
			static function ( \SplFileInfo $current ): bool {
				if ( $current->isDir() ) {
					return ! static::should_skip_dir( $current->getBasename() );
				}
				return '.md' === strtolower( '.' . $current->getExtension() );
			}
		);

		$iterator = new \RecursiveIteratorIterator(
			$filter,
			\RecursiveIteratorIterator::LEAVES_ONLY
		);

		foreach ( $iterator as $file ) {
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
	 * Skip policy for directory names. Subclasses override to add more
	 * vault-specific skip entries (`.obsidian`, `.trash`, …).
	 */
	protected static function should_skip_dir( string $basename ): bool {
		return in_array( $basename, self::SKIP_DIRS, true );
	}

	/**
	 * Relative path (directory only) from vault root to the file's
	 * parent dir, using forward slashes. Returns "" for top-level files.
	 */
	protected static function relative_parent_dir( string $file, string $vault_root ): string {
		$dir = dirname( $file );
		if ( $dir === $vault_root ) {
			return '';
		}

		$rel = ltrim( substr( $dir, strlen( $vault_root ) ), '/\\' );
		// Normalize Windows backslashes just in case.
		$rel = str_replace( '\\', '/', $rel );
		// Sluggify each segment so parent_path matches what wiki-upsert
		// will try to resolve (sanitize_title equivalent — keep it dumb
		// here to match WP's own slug rules).
		$parts = array_map(
			static function ( string $seg ): string {
				$seg = strtolower( $seg );
				$seg = preg_replace( '/[^a-z0-9]+/', '-', $seg ) ?? $seg;
				return trim( $seg, '-' );
			},
			explode( '/', $rel )
		);
		return implode( '/', array_filter( $parts ) );
	}

	/**
	 * Whether the file is a folder index that should write to its directory node.
	 */
	protected static function is_index_file( string $file ): bool {
		return 'index' === strtolower( pathinfo( $file, PATHINFO_FILENAME ) );
	}

	/**
	 * Stable per-vault identifier for a file. Used as the re-import key
	 * in `_intelligence_import_source_id`. Relative path is the best
	 * choice because it survives vault relocation but still disambiguates
	 * collisions by folder.
	 */
	protected static function source_id_for( string $file, string $vault_root ): string {
		$rel = ltrim( substr( $file, strlen( $vault_root ) ), '/\\' );
		return str_replace( '\\', '/', $rel );
	}

	/**
	 * Parse the tiny leading YAML frontmatter subset used by wiki exports.
	 *
	 * This intentionally handles only `key: value` scalar lines. Richer
	 * Obsidian frontmatter parsing lives in the Obsidian adapter; this baseline
	 * support preserves title/status across generic markdown-folder round trips.
	 *
	 * @return array{body:string,meta:array<string,string>}
	 */
	protected static function parse_frontmatter( string $raw ): array {
		// Normalize to \n so the regex doesn't need CRLF tolerance.
		$raw    = str_replace( "\r\n", "\n", $raw );
		$result = array(
			'body' => $raw,
			'meta' => array(),
		);

		if ( str_starts_with( $raw, "---\n" ) ) {
			$end = strpos( $raw, "\n---\n", 4 );
			if ( false !== $end ) {
				$result['meta'] = self::parse_frontmatter_block( substr( $raw, 4, $end - 4 ) );
				$result['body'] = ltrim( substr( $raw, $end + 5 ), "\n" );
				return $result;
			}
			// Trailing terminator edge case: file ends on `---`.
			$end = strpos( $raw, "\n---" );
			if ( false !== $end && strlen( $raw ) - 4 === $end ) {
				$result['meta'] = self::parse_frontmatter_block( substr( $raw, 4, $end - 4 ) );
				$result['body'] = '';
				return $result;
			}
		}
		return $result;
	}

	/**
	 * Parse `key: scalar` frontmatter lines.
	 *
	 * @return array<string,string>
	 */
	protected static function parse_frontmatter_block( string $block ): array {
		$meta = array();
		foreach ( explode( "\n", $block ) as $line ) {
			if ( ! preg_match( '/^([A-Za-z0-9_-]+):\s*(.*)$/', $line, $match ) ) {
				continue;
			}
			$key   = strtolower( (string) $match[1] );
			$value = trim( (string) $match[2] );
			if ( strlen( $value ) >= 2 && '"' === $value[0] && '"' === $value[ strlen( $value ) - 1 ] ) {
				$value = substr( $value, 1, -1 );
				$value = str_replace( array( '\\"', '\\\\' ), array( '"', '\\' ), $value );
			}
			$meta[ $key ] = $value;
		}
		return $meta;
	}

	/**
	 * Extract an article title from body + filename. Prefers the first
	 * frontmatter title, then ATX H1 (`# Title`), then a humanized filename.
	 */
	protected static function extract_title( string $body, string $file, array $meta = array() ): string {
		if ( isset( $meta['title'] ) && '' !== trim( (string) $meta['title'] ) ) {
			return trim( (string) $meta['title'] );
		}

		if ( preg_match( '/^\s*#\s+(.+?)\s*$/m', $body, $match ) ) {
			$candidate = trim( $match[1] );
			if ( '' !== $candidate ) {
				return $candidate;
			}
		}

		$basename = pathinfo( $file, PATHINFO_FILENAME );
		// Humanize common separators — "my-note" → "My note", "my_note" → "My note".
		$humanized = preg_replace( '/[-_]+/', ' ', $basename ) ?? $basename;
		return trim( ucfirst( $humanized ) );
	}

	/**
	 * Resolve status from frontmatter, falling back to and bounded by the caller default.
	 */
	protected static function status_from_frontmatter( array $meta, string $default_status ): string {
		$status = strtolower( trim( (string) ( $meta['status'] ?? '' ) ) );
		if ( '' === $status ) {
			return $default_status;
		}
		$status = preg_replace( '/[^a-z0-9_-]+/', '', $status );
		return '' === $status ? $default_status : Intelligence_Import_Path_Guard::bound_status( $status, $default_status );
	}
}
