<?php
/**
 * OKF Wiki Import Adapter.
 *
 * Imports OKF-compatible JSON documents as wiki entities through the existing
 * wiki import pipeline. Intelligence consumes OKF bundles here and preserves
 * `intelligence` extension metadata; generic OKF storage/profile ownership
 * belongs outside this adapter.
 *
 * @package Intelligence\Abilities\Import
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-import-adapter-interface.php';
require_once __DIR__ . '/class-import-path-guard.php';

class Intelligence_OKF_Adapter implements Intelligence_Import_Adapter_Interface {

	/**
	 * {@inheritDoc}
	 */
	public static function detect( string $path ): bool {
		if ( ! is_dir( $path ) || ! is_readable( $path ) ) {
			return false;
		}

		foreach ( self::walk_okf_files( $path ) as $file ) {
			$doc = self::read_json_file( $file, $path );
			if ( self::is_okf_document( $doc ) ) {
				return true;
			}
		}
		return false;
	}

	/**
	 * {@inheritDoc}
	 */
	public static function discover( string $path, array $options = array() ): array {
		$count    = 0;
		$bytes    = 0;
		$warnings = array();

		if ( is_dir( $path ) ) {
			foreach ( self::walk_okf_files( $path ) as $file ) {
				$size = @filesize( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Unreadable files contribute no size.
				if ( false !== $size ) {
					$bytes += (int) $size;
				}

				$doc = self::read_json_file( $file, $path );
				if ( self::is_okf_document( $doc ) ) {
					++$count;
				} else {
					$warnings[] = 'Skipping non-OKF JSON file: ' . self::relative_path( $file, $path );
				}
			}
		}

		return array(
			'notes'       => $count,
			'total_bytes' => $bytes,
			'attachments' => 0,
			'canvas'      => 0,
			'warnings'    => $warnings,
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
		$root                = rtrim( $path, '/' );

		foreach ( self::walk_okf_files( $root ) as $file ) {
			$doc = self::read_json_file( $file, $root );
			if ( ! self::is_okf_document( $doc ) ) {
				$warnings[] = 'Skipping non-OKF JSON file: ' . self::relative_path( $file, $root );
				continue;
			}

			$entity = self::entity_from_document( $doc, $file, $root, $default_status, $default_parent_path );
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

	/**
	 * Build an import entity from one OKF document.
	 *
	 * @param array<string,mixed> $doc OKF document.
	 * @return array<string,mixed>|string
	 */
	private static function entity_from_document( array $doc, string $file, string $root, string $default_status, string $default_parent_path ) {
		if ( function_exists( 'apply_filters' ) ) {
			$filtered = apply_filters( 'intelligence_okf_import_document', $doc, $file, $root );
			if ( is_array( $filtered ) ) {
				$doc = $filtered;
			}
		}

		$title = trim( (string) ( $doc['title'] ?? '' ) );
		if ( '' === $title ) {
			return 'Skipping OKF document without a title: ' . self::relative_path( $file, $root );
		}

		$content = self::resource_content( $doc['resource'], dirname( $file ), $root );
		if ( '' === trim( $content ) ) {
			$content = trim( (string) ( $doc['description'] ?? '' ) );
		}

		$wordpress    = is_array( $doc['wordpress'] ?? null ) ? $doc['wordpress'] : array();
		$intelligence = is_array( $doc['intelligence'] ?? null ) ? $doc['intelligence'] : array();
		$parent_path  = self::metadata_string( $wordpress, 'parent_path' );
		if ( '' === $parent_path ) {
			$parent_path = self::metadata_string( $intelligence, 'parent_path' );
		}
		if ( '' === $parent_path ) {
			$parent_path = self::relative_parent_dir( $file, $root );
		}
		$parent_path = trim( $parent_path, '/' );
		if ( '' !== $default_parent_path ) {
			$parent_path = '' === $parent_path ? $default_parent_path : $default_parent_path . '/' . $parent_path;
		}

		$status = Intelligence_Import_Path_Guard::bound_status( self::metadata_string( $wordpress, 'status' ), $default_status );

		$frontmatter = array(
			'okf_type'        => (string) $doc['type'],
			'okf_description' => (string) ( $doc['description'] ?? '' ),
			'okf_timestamp'   => (string) ( $doc['timestamp'] ?? '' ),
		);
		if ( ! empty( $wordpress ) ) {
			$frontmatter['wordpress'] = $wordpress;
		}
		if ( ! empty( $intelligence ) ) {
			$frontmatter['intelligence'] = $intelligence;
		}

		$source_id = self::metadata_string( $intelligence, 'source_id' );
		if ( '' === $source_id ) {
			$source_id = self::relative_path( $file, $root );
		}

		return array(
			'source_id'            => $source_id,
			'source_hash'          => hash( 'sha256', self::json_encode( self::canonical_hash_input( $doc, $content ) ) ),
			'title'                => $title,
			'content'              => $content,
			'parent_path'          => $parent_path,
			'slug'                 => self::metadata_string( $wordpress, 'slug' ),
			'status'               => $status,
			'frontmatter'          => $frontmatter,
			'tags'                 => self::normalize_tags( $doc['tags'] ?? array() ),
			'attachments'          => array(),
			'is_daily_note'        => false,
			'observed_on'          => '',
			'wikilinks_unresolved' => array(),
		);
	}

	/**
	 * @return \Generator<string>
	 */
	private static function walk_okf_files( string $root ): \Generator {
		$root = rtrim( $root, '/' );
		if ( ! is_dir( $root ) || ! is_readable( $root ) ) {
			return;
		}
		$real_root = Intelligence_Import_Path_Guard::real_root( $root );
		if ( null === $real_root ) {
			return;
		}

		// Symlinked directories are not descended into; file entries are
		// yielded only when their resolved target stays inside the root.
		$iterator = new \RecursiveIteratorIterator(
			new \RecursiveCallbackFilterIterator(
				new \RecursiveDirectoryIterator( $root, \FilesystemIterator::SKIP_DOTS ),
				static function ( \SplFileInfo $current ): bool {
					if ( $current->isDir() ) {
						return ! in_array( $current->getBasename(), array( '.git', '.svn', '.hg', 'node_modules', '__MACOSX' ), true );
					}
					$ext = strtolower( $current->getExtension() );
					return in_array( $ext, array( 'json', 'okf' ), true );
				}
			),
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
	 * @return array<string,mixed>
	 */
	private static function read_json_file( string $file, string $root ): array {
		$raw = Intelligence_Import_Path_Guard::read_file( $file, $root );
		if ( false === $raw ) {
			return array();
		}
		$decoded = json_decode( $raw, true );
		return is_array( $decoded ) ? $decoded : array();
	}

	/**
	 * @param mixed $doc Candidate decoded JSON.
	 */
	private static function is_okf_document( $doc ): bool {
		return is_array( $doc )
			&& isset( $doc['type'], $doc['title'], $doc['resource'] )
			&& is_string( $doc['type'] )
			&& '' !== trim( $doc['type'] );
	}

	/**
	 * @param mixed $okf_resource OKF resource value.
	 */
	private static function resource_content( $okf_resource, string $base_dir, string $root ): string {
		if ( is_string( $okf_resource ) ) {
			return $okf_resource;
		}
		if ( ! is_array( $okf_resource ) ) {
			return '';
		}

		foreach ( array( 'content', 'markdown', 'text', 'body' ) as $key ) {
			if ( isset( $okf_resource[ $key ] ) && is_string( $okf_resource[ $key ] ) ) {
				return $okf_resource[ $key ];
			}
		}

		$relative_file = '';
		foreach ( array( 'path', 'file' ) as $key ) {
			if ( isset( $okf_resource[ $key ] ) && is_string( $okf_resource[ $key ] ) ) {
				$relative_file = ltrim( $okf_resource[ $key ], '/\\' );
				break;
			}
		}
		if ( '' === $relative_file || str_contains( $relative_file, '..' ) ) {
			return '';
		}

		$raw = Intelligence_Import_Path_Guard::read_file( $base_dir . '/' . $relative_file, $root );
		return false === $raw ? '' : $raw;
	}

	/**
	 * @param array<string,mixed> $meta Metadata block.
	 */
	private static function metadata_string( array $meta, string $key ): string {
		$value = $meta[ $key ] ?? '';
		return is_scalar( $value ) ? trim( (string) $value ) : '';
	}

	private static function relative_parent_dir( string $file, string $root ): string {
		$dir = dirname( $file );
		if ( $dir === $root ) {
			return '';
		}
		$relative = ltrim( substr( $dir, strlen( $root ) ), '/\\' );
		$relative = str_replace( '\\', '/', $relative );
		$parts    = array_map( array( self::class, 'slugify' ), explode( '/', $relative ) );
		return implode( '/', array_filter( $parts ) );
	}

	private static function relative_path( string $file, string $root ): string {
		$relative = ltrim( substr( $file, strlen( rtrim( $root, '/' ) ) ), '/\\' );
		return str_replace( '\\', '/', $relative );
	}

	private static function slugify( string $value ): string {
		$value = strtolower( $value );
		$value = preg_replace( '/[^a-z0-9]+/', '-', $value ) ?? $value;
		return trim( $value, '-' );
	}

	/**
	 * Encode stable hash input without requiring a loaded WordPress runtime.
	 *
	 * @param mixed $value Value to encode.
	 */
	private static function json_encode( $value ): string {
		if ( function_exists( 'wp_json_encode' ) ) {
			$encoded = wp_json_encode( $value );
		} else {
			// phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone smoke fallback before WordPress loads.
			$encoded = json_encode( $value );
		}
		return false === $encoded ? '' : (string) $encoded;
	}

	/**
	 * @param mixed $tags OKF tags value.
	 * @return array<int,string>
	 */
	private static function normalize_tags( $tags ): array {
		if ( is_string( $tags ) ) {
			$tags = array_map( 'trim', explode( ',', $tags ) );
		}
		if ( ! is_array( $tags ) ) {
			return array();
		}
		$out = array();
		foreach ( $tags as $tag ) {
			if ( ! is_scalar( $tag ) ) {
				continue;
			}
			$tag = trim( (string) $tag );
			if ( '' !== $tag ) {
				$out[] = $tag;
			}
		}
		return array_values( array_unique( $out ) );
	}

	/**
	 * @param array<string,mixed> $doc OKF document.
	 * @return array<string,mixed>
	 */
	private static function canonical_hash_input( array $doc, string $content ): array {
		return array(
			'type'         => $doc['type'] ?? '',
			'title'        => $doc['title'] ?? '',
			'description'  => $doc['description'] ?? '',
			'resource'     => $doc['resource'] ?? null,
			'content'      => $content,
			'tags'         => $doc['tags'] ?? array(),
			'timestamp'    => $doc['timestamp'] ?? '',
			'wordpress'    => $doc['wordpress'] ?? array(),
			'intelligence' => $doc['intelligence'] ?? array(),
		);
	}
}
