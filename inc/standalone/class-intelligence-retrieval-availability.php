<?php
/**
 * Standalone retrieval availability diagnostics.
 *
 * @package Intelligence
 */

/**
 * Inspects retrieval prerequisites without booting WordPress or opening a database connection.
 */
final class Intelligence_Retrieval_Availability {
	public const SCHEMA = 'intelligence/retrieval-availability/v1';

	/**
	 * Collect safe filesystem observations.
	 *
	 * @param string $wordpress_path WordPress installation root.
	 * @param int    $checked_at     Unix timestamp used for freshness observations.
	 * @param string $wp_command     Normal WP-CLI prefix supplied by generated guidance.
	 * @return array<string,mixed>
	 */
	public static function inspect( string $wordpress_path, int $checked_at = 0, string $wp_command = '' ): array {
		$checked_at     = $checked_at > 0 ? $checked_at : time();
		$wordpress_path = self::normalize_path( $wordpress_path );
		$path_exists    = is_dir( $wordpress_path );
		$wp_load        = self::file_state( $wordpress_path . '/wp-load.php' );
		$wp_settings    = self::file_state( $wordpress_path . '/wp-settings.php' );
		$bootstrap_ok   = $path_exists && 'available' === $wp_load['status'] && 'available' === $wp_settings['status'];
		$config         = self::database_config_state( $wordpress_path );
		$projection     = self::projection_state( $wordpress_path . '/AGENTS.md', $checked_at );
		$wp_command     = trim( $wp_command );
		if ( '' === $wp_command ) {
			$wp_command = 'wp';
			if ( function_exists( 'posix_geteuid' ) && 0 === posix_geteuid() ) {
				$wp_command .= ' --allow-root';
			}
			$wp_command .= ' --path=' . self::shell_argument( $wordpress_path );
		}

		return array(
			'schema'       => self::SCHEMA,
			'checked_at'   => gmdate( 'c', $checked_at ),
			'overall'      => array(
				'status' => $bootstrap_ok ? 'runtime_uninspected' : 'bootstrap_unavailable',
			),
			'wordpress'    => array(
				'path'      => $wordpress_path,
				'status'    => $path_exists ? 'observed' : 'unavailable',
				'bootstrap' => array(
					'status'      => $bootstrap_ok ? 'files_available' : 'unavailable',
					'attempted'   => false,
					'wp_load'     => $wp_load,
					'wp_settings' => $wp_settings,
					'observation' => $bootstrap_ok
						? 'Required bootstrap files are readable; runtime bootability was not tested.'
						: 'Required bootstrap files are not readable at the configured path.',
				),
			),
			'database'     => array(
				'status'               => 'uninspected',
				'connection_attempted' => false,
				'configuration'        => $config,
				'observation'          => 'Only configuration-file presence is reported; no values were read and no connection was attempted.',
			),
			'projections'  => array( $projection ),
			'live_sources' => array(
				'status'       => 'uninspected',
				'availability' => 'unknown',
				'inspected'    => false,
				'observation'  => 'Live provider, source configuration, and corpus coverage require WordPress and database-backed runtime inspection.',
			),
			'limitations'  => array(
				'No retrieval was performed.',
				'Generated files are partial projections, not a complete search fallback.',
				'No file content, configuration values, credentials, or corpus data were read.',
			),
			'recovery'     => array(
				'requires_bootstrap' => true,
				'observation'        => 'This diagnostic cannot repair or test WordPress bootstrap. Resolve the bootstrap failure before running these runtime commands.',
				'search'             => "{$wp_command} intelligence search '<query>' --format=json",
				'read'               => "{$wp_command} intelligence read '<ref>' --format=json",
				'sources_doctor'     => "{$wp_command} intelligence sources doctor --format=json",
			),
		);
	}

	/**
	 * Render concise human-readable output.
	 *
	 * @param array<string,mixed> $report Diagnostic report.
	 */
	public static function render_text( array $report ): string {
		$bootstrap  = $report['wordpress']['bootstrap'];
		$database   = $report['database'];
		$projection = $report['projections'][0];
		$freshness  = $projection['freshness'];
		$modified   = $freshness['modified_at'] ?? 'unknown';
		$age        = isset( $freshness['age_seconds'] ) ? $freshness['age_seconds'] . 's old' : 'age unknown';

		$lines = array(
			'Retrieval availability: ' . $report['overall']['status'],
			'WordPress path: ' . $report['wordpress']['status'] . ' (' . $report['wordpress']['path'] . ')',
			'Bootstrap files: ' . $bootstrap['status'] . ' (WordPress was not loaded)',
			'Database: ' . $database['status'] . '; connection not attempted; config ' . $database['configuration']['status'],
			'AGENTS.md projection candidate: ' . $projection['availability']['status'] . '; provenance unverified; modified ' . $modified . ' (' . $age . '); freshness ' . $freshness['status'],
			'Live providers/sources: uninspected; availability unknown without the WordPress runtime',
			'Generated files are partial projections, not complete search.',
			'This diagnostic cannot repair or test WordPress bootstrap.',
			'After WordPress can bootstrap, run:',
			'  ' . $report['recovery']['search'],
			'  ' . $report['recovery']['read'],
			'  ' . $report['recovery']['sources_doctor'],
		);

		return implode( "\n", $lines ) . "\n";
	}

	/**
	 * Return metadata for a known generated projection without reading its body.
	 *
	 * @return array<string,mixed>
	 */
	private static function projection_state( string $path, int $checked_at ): array {
		$file = self::file_state( $path );
		$meta = array(
			'size_bytes'  => null,
			'modified_at' => null,
			'age_seconds' => null,
		);

		if ( 'available' === $file['status'] ) {
			$size  = filesize( $path );
			$mtime = filemtime( $path );
			if ( false !== $size ) {
				$meta['size_bytes'] = $size;
			}
			if ( false !== $mtime ) {
				$meta['modified_at'] = gmdate( 'c', $mtime );
				$meta['age_seconds'] = max( 0, $checked_at - $mtime );
			}
		}

		return array(
			'id'           => 'agents_md_projection_candidate',
			'logical_name' => 'AGENTS.md',
			'kind'         => 'expected_context_and_source_guidance',
			'provenance'   => 'unverified',
			'availability' => $file,
			'freshness'    => array(
				'status'      => null === $meta['modified_at'] ? 'unknown' : 'mtime_observed',
				'modified_at' => $meta['modified_at'],
				'age_seconds' => $meta['age_seconds'],
				'observation' => 'Filesystem modification time cannot prove provenance or synchronization with live source configuration.',
			),
			'metadata'     => array(
				'size_bytes'   => $meta['size_bytes'],
				'content_read' => false,
			),
		);
	}

	/**
	 * Observe whether WordPress has a conventional config file without reading it.
	 *
	 * @return array<string,string>
	 */
	private static function database_config_state( string $wordpress_path ): array {
		$root_config   = $wordpress_path . '/wp-config.php';
		$parent_config = dirname( $wordpress_path ) . '/wp-config.php';

		if ( is_file( $root_config ) && is_readable( $root_config ) ) {
			return array(
				'status'   => 'file_observed',
				'location' => 'wordpress_root',
			);
		}

		if ( is_file( $parent_config ) && ! is_file( dirname( $wordpress_path ) . '/wp-settings.php' ) && is_readable( $parent_config ) ) {
			return array(
				'status'   => 'file_observed',
				'location' => 'parent_directory',
			);
		}

		return array(
			'status'   => 'not_observed',
			'location' => 'none',
		);
	}

	/**
	 * Return bounded file availability metadata.
	 *
	 * @return array{status:string,exists:bool,readable:bool,regular_file:bool}
	 */
	private static function file_state( string $path ): array {
		$exists       = file_exists( $path );
		$regular_file = is_file( $path );
		$readable     = $regular_file && is_readable( $path );

		return array(
			'status'       => $readable ? 'available' : ( $exists ? 'unreadable' : 'missing' ),
			'exists'       => $exists,
			'readable'     => $readable,
			'regular_file' => $regular_file,
		);
	}

	/**
	 * Normalize a caller-supplied path without requiring it to exist.
	 *
	 * @param string $path Filesystem path.
	 */
	private static function normalize_path( string $path ): string {
		$path = trim( $path );
		if ( '' === $path ) {
			return '.';
		}

		return '/' === $path ? '/' : rtrim( $path, '/\\' );
	}

	/**
	 * Quote a value for the recovery commands shown to the caller.
	 *
	 * @param string $value Argument value.
	 */
	private static function shell_argument( string $value ): string {
		return "'" . str_replace( "'", "'\\''", $value ) . "'";
	}
}
