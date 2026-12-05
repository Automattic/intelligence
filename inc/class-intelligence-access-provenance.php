<?php
/**
 * Provider-neutral access and provenance metadata helpers.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Normalizes permission-aware source metadata for search, read, and wiki records.
 */
final class Intelligence_Access_Provenance {

	public const VISIBILITY_PUBLIC            = 'public';
	public const VISIBILITY_PRIVATE_SITE      = 'private-site';
	public const VISIBILITY_INTERNAL          = 'internal';
	public const VISIBILITY_SOURCE_RESTRICTED = 'source-restricted';
	public const VISIBILITY_UNKNOWN           = 'unknown';

	/**
	 * Source visibility values that must not be exposed through public wiki reads.
	 */
	private const RESTRICTED_VISIBILITIES = array(
		self::VISIBILITY_PRIVATE_SITE,
		self::VISIBILITY_INTERNAL,
		self::VISIBILITY_SOURCE_RESTRICTED,
	);

	/**
	 * Normalize a visibility label into the public contract enum.
	 *
	 * @param mixed $value Raw visibility value.
	 * @return string
	 */
	public static function normalize_visibility( $value ): string {
		$value = strtolower( trim( (string) $value ) );
		$value = str_replace( '_', '-', $value );

		switch ( $value ) {
			case 'public':
				return self::VISIBILITY_PUBLIC;
			case 'private':
			case 'private-site':
			case 'site-private':
				return self::VISIBILITY_PRIVATE_SITE;
			case 'internal':
				return self::VISIBILITY_INTERNAL;
			case 'restricted':
			case 'source-restricted':
				return self::VISIBILITY_SOURCE_RESTRICTED;
			default:
				return self::VISIBILITY_UNKNOWN;
		}
	}

	/**
	 * Whether a visibility class should block public wiki reads.
	 *
	 * @param mixed $value Raw visibility value.
	 * @return bool
	 */
	public static function is_restricted_visibility( $value ): bool {
		return in_array( self::normalize_visibility( $value ), self::RESTRICTED_VISIBILITIES, true );
	}

	/**
	 * Normalize principal/auth context without assuming a provider shape.
	 *
	 * @param mixed $principal Raw principal metadata.
	 * @return array<string,mixed>
	 */
	public static function normalize_principal( $principal ): array {
		if ( ! is_array( $principal ) ) {
			$principal = array();
		}

		$out = array(
			'type'         => self::clean_token( $principal['type'] ?? $principal['kind'] ?? '' ),
			'id'           => self::clean_scalar( $principal['id'] ?? $principal['user_id'] ?? $principal['subject'] ?? '' ),
			'label'        => self::clean_scalar( $principal['label'] ?? $principal['name'] ?? '' ),
			'auth_context' => self::clean_token( $principal['auth_context'] ?? $principal['context'] ?? '' ),
		);

		return self::drop_empty( $out );
	}

	/**
	 * Resolve the current WordPress principal when available.
	 *
	 * @return array<string,mixed>
	 */
	public static function current_principal(): array {
		$principal = array();
		if ( function_exists( 'get_current_user_id' ) ) {
			$user_id = (int) get_current_user_id();
			if ( $user_id > 0 ) {
				$principal = array(
					'type'         => 'wp-user',
					'id'           => (string) $user_id,
					'auth_context' => 'wordpress',
				);
			}
		}

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the provider-neutral current-principal metadata stamped on reads/searches.
			 *
			 * Integrations may replace this with a runtime principal propagated by Agents API
			 * or Data Machine. Keep returned values free of credentials and session tokens.
			 *
			 * @param array<string,mixed> $principal Normalized-ish principal metadata.
			 */
			$principal = apply_filters( 'intelligence_current_principal_metadata', $principal );
		}

		return self::normalize_principal( $principal );
	}

	/**
	 * Normalize provenance records for additive search/read access metadata.
	 *
	 * @param mixed $records Raw provenance record or list.
	 * @return array<int,array<string,mixed>>
	 */
	public static function normalize_provenance_list( $records ): array {
		if ( empty( $records ) ) {
			return array();
		}

		if ( is_array( $records ) && ! array_is_list( $records ) ) {
			$records = array( $records );
		}

		$out = array();
		foreach ( (array) $records as $record ) {
			if ( is_array( $record ) ) {
				$out[] = self::normalize_provenance_record( $record );
			}
		}

		return array_values( array_filter( $out ) );
	}

	/**
	 * Normalize one source provenance record.
	 *
	 * @param array $record Raw record.
	 * @return array<string,mixed>
	 */
	public static function normalize_provenance_record( array $record ): array {
		$out = array(
			'provider'          => self::clean_token( $record['provider'] ?? $record['source_provider'] ?? $record['source'] ?? '' ),
			'source_id'         => self::clean_scalar( $record['source_id'] ?? $record['id'] ?? '' ),
			'url'               => self::clean_url( $record['url'] ?? $record['source_url'] ?? '' ),
			'title'             => self::clean_scalar( $record['title'] ?? $record['source_title'] ?? '' ),
			'section'           => self::clean_scalar( $record['section'] ?? '' ),
			'source_visibility' => self::normalize_visibility( $record['source_visibility'] ?? $record['visibility'] ?? '' ),
			'fetched_at'        => self::clean_datetime( $record['fetched_at'] ?? '' ),
			'principal'         => self::normalize_principal( $record['principal'] ?? $record['fetched_by'] ?? array() ),
		);

		return self::drop_empty( $out );
	}

	/**
	 * Build the access metadata envelope used by search/read items.
	 *
	 * @param array $parts Access fields.
	 * @return array<string,mixed>
	 */
	public static function build_access( array $parts ): array {
		$visibility  = self::normalize_visibility( $parts['source_visibility'] ?? $parts['visibility'] ?? '' );
		$provenance  = self::normalize_provenance_list( $parts['provenance'] ?? array() );
		$principal   = self::normalize_principal( $parts['principal'] ?? array() );
		$diagnostics = self::normalize_diagnostics( $parts['diagnostics'] ?? array() );

		if ( self::VISIBILITY_UNKNOWN === $visibility ) {
			$visibility = self::visibility_from_provenance( $provenance );
		}

		$out = array(
			'principal'         => $principal,
			'source_visibility' => $visibility,
			'provenance'        => $provenance,
			'diagnostics'       => $diagnostics,
		);

		return self::drop_empty( $out );
	}

	/**
	 * Aggregate the most restrictive visibility from provenance records.
	 *
	 * @param array<int,array<string,mixed>> $records Provenance records.
	 * @return string
	 */
	public static function visibility_from_provenance( array $records ): string {
		$seen_public = false;
		foreach ( $records as $record ) {
			$visibility = self::normalize_visibility( $record['source_visibility'] ?? $record['visibility'] ?? '' );
			if ( self::VISIBILITY_SOURCE_RESTRICTED === $visibility ) {
				return self::VISIBILITY_SOURCE_RESTRICTED;
			}
			if ( self::VISIBILITY_INTERNAL === $visibility ) {
				return self::VISIBILITY_INTERNAL;
			}
			if ( self::VISIBILITY_PRIVATE_SITE === $visibility ) {
				return self::VISIBILITY_PRIVATE_SITE;
			}
			if ( self::VISIBILITY_PUBLIC === $visibility ) {
				$seen_public = true;
			}
		}

		return $seen_public ? self::VISIBILITY_PUBLIC : self::VISIBILITY_UNKNOWN;
	}

	/**
	 * Normalize diagnostic rows without private snippets.
	 *
	 * @param mixed $diagnostics Raw diagnostics.
	 * @return array<int,array<string,string>>
	 */
	private static function normalize_diagnostics( $diagnostics ): array {
		$out = array();
		foreach ( (array) $diagnostics as $diagnostic ) {
			if ( ! is_array( $diagnostic ) ) {
				continue;
			}
			$out[] = self::drop_empty(
				array(
					'severity' => self::clean_token( $diagnostic['severity'] ?? 'warning' ),
					'code'     => self::clean_token( $diagnostic['code'] ?? 'access_diagnostic' ),
					'message'  => self::clean_scalar( $diagnostic['message'] ?? '' ),
				)
			);
		}

		return array_values( array_filter( $out ) );
	}

	/**
	 * Drop empty values from an associative array.
	 *
	 * @param array $value Input.
	 * @return array
	 */
	private static function drop_empty( array $value ): array {
		foreach ( $value as $key => $field ) {
			if ( '' === $field || array() === $field || null === $field ) {
				unset( $value[ $key ] );
			}
		}
		return $value;
	}

	/**
	 * Clean a machine token.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function clean_token( $value ): string {
		$value = strtolower( trim( (string) $value ) );
		$value = preg_replace( '/[^a-z0-9_\-:.]+/', '-', $value );
		return trim( (string) $value, '-' );
	}

	/**
	 * Clean a scalar display value.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function clean_scalar( $value ): string {
		return trim( wp_strip_all_tags( (string) $value ) );
	}

	/**
	 * Clean a URL.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function clean_url( $value ): string {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		return function_exists( 'esc_url_raw' ) ? esc_url_raw( $value ) : $value;
	}

	/**
	 * Normalize a timestamp-ish value.
	 *
	 * @param mixed $value Raw value.
	 * @return string
	 */
	private static function clean_datetime( $value ): string {
		$value = trim( (string) $value );
		if ( '' === $value ) {
			return '';
		}
		$timestamp = strtotime( $value );
		return false === $timestamp ? $value : gmdate( 'c', $timestamp );
	}
}
