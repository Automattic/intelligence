<?php
/**
 * Import Path Guard
 *
 * Shared filesystem confinement helpers for wiki import adapters and the
 * import ability. Every importer read resolves through `realpath()` and must
 * stay under the vault root; attachments are limited to an allowlist of
 * media types before they reach the media library. Vault-supplied statuses
 * are bounded by the operator's status so a vault can only lower visibility.
 *
 * Kept free of WordPress calls so adapters stay testable without WP loaded.
 *
 * @package Intelligence\Abilities\Import
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Import_Path_Guard {

	/**
	 * Media extensions importers may hand to the media library.
	 *
	 * Images, audio, video, and PDF only. Markup, script, and vector formats
	 * (html, htm, js, svg, xml, php, …) are intentionally absent.
	 *
	 * @var array<int, string>
	 */
	public const ATTACHMENT_EXTS = array(
		'png',
		'jpg',
		'jpeg',
		'gif',
		'webp',
		'bmp',
		'mp3',
		'wav',
		'ogg',
		'm4a',
		'flac',
		'mp4',
		'webm',
		'mov',
		'pdf',
	);

	/**
	 * Resolve a vault root to its canonical absolute path.
	 *
	 * @param string $root Vault root as given by the caller.
	 * @return string|null Canonical root without trailing separator, or null.
	 */
	public static function real_root( string $root ): ?string {
		if ( '' === $root ) {
			return null;
		}
		$real = realpath( $root );
		if ( false === $real || ! is_dir( $real ) ) {
			return null;
		}
		return rtrim( $real, '/\\' );
	}

	/**
	 * Whether a canonical path equals or sits beneath a canonical root.
	 *
	 * The trailing separator keeps sibling prefixes (`/tmp/v-other` for
	 * `/tmp/v`) out.
	 *
	 * @param string $real_path Canonical path.
	 * @param string $real_root Canonical root.
	 */
	public static function is_within( string $real_path, string $real_root ): bool {
		if ( '' === $real_root ) {
			return false;
		}
		if ( $real_path === $real_root ) {
			return true;
		}
		return str_starts_with( $real_path, rtrim( $real_root, '/\\' ) . DIRECTORY_SEPARATOR );
	}

	/**
	 * Resolve a candidate path and confine it to the vault root.
	 *
	 * Symlinks are followed only when their final target stays inside the
	 * vault.
	 *
	 * @param string $path Candidate path (may be relative to CWD or contain links).
	 * @param string $root Vault root (canonicalized here).
	 * @return string|null Canonical path inside the vault, or null.
	 */
	public static function confine( string $path, string $root ): ?string {
		$real_root = self::real_root( $root );
		if ( null === $real_root || '' === $path ) {
			return null;
		}
		$real = realpath( $path );
		if ( false === $real || ! self::is_within( $real, $real_root ) ) {
			return null;
		}
		return $real;
	}

	/**
	 * Resolve a candidate file and confine it to the vault root.
	 *
	 * @param string $path Candidate file path.
	 * @param string $root Vault root.
	 * @return string|null Canonical readable file path inside the vault, or null.
	 */
	public static function confine_file( string $path, string $root ): ?string {
		$real = self::confine( $path, $root );
		if ( null === $real || ! is_file( $real ) || ! is_readable( $real ) ) {
			return null;
		}
		return $real;
	}

	/**
	 * Read a file only when it resolves inside the vault root.
	 *
	 * @param string $path Candidate file path.
	 * @param string $root Vault root.
	 * @return string|false File contents, or false when unreadable or outside the vault.
	 */
	public static function read_file( string $path, string $root ) {
		$real = self::confine_file( $path, $root );
		if ( null === $real ) {
			return false;
		}
		return file_get_contents( $real ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local import source file confined to the vault root.
	}

	/**
	 * Whether a filename carries an allowed attachment extension.
	 *
	 * @param string $filename File name or path.
	 */
	public static function is_allowed_attachment( string $filename ): bool {
		$ext = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
		return '' !== $ext && in_array( $ext, self::ATTACHMENT_EXTS, true );
	}

	/**
	 * Bound a vault-supplied status by the operator's import status.
	 *
	 * The operator status is a ceiling: vault metadata may select a less
	 * visible status (private, draft, pending) but never a more visible one.
	 * Unknown or blank vault statuses fall back to the operator status.
	 *
	 * @param string $vault_status    Status from vault/bundle metadata.
	 * @param string $operator_status Status chosen by the operator.
	 * @return string Bounded status.
	 */
	public static function bound_status( string $vault_status, string $operator_status ): string {
		$operator_status = strtolower( trim( $operator_status ) );
		$vault_status    = strtolower( trim( $vault_status ) );
		if ( '' === $operator_status ) {
			$operator_status = 'publish';
		}
		if ( '' === $vault_status || ! in_array( $vault_status, array( 'publish', 'future', 'private', 'draft', 'pending' ), true ) ) {
			return $operator_status;
		}

		return self::status_rank( $vault_status ) <= self::status_rank( $operator_status ) ? $vault_status : $operator_status;
	}

	/**
	 * Rank a status by how widely it exposes the article.
	 */
	private static function status_rank( string $status ): int {
		if ( 'publish' === $status || 'future' === $status ) {
			return 3;
		}
		if ( 'private' === $status ) {
			return 2;
		}
		return 1;
	}
}
