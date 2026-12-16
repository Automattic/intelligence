<?php
/**
 * Validation for config values that are rendered into agent context.
 *
 * Provider names, subscription types and targets, and the team/role
 * profile labels end up in the sources directive, the AGENTS.md section
 * and USER.md. These helpers confine them to bounded, plain-data shapes
 * both when they are saved and when they are rendered.
 *
 * @package Intelligence
 * @since 1.1.3
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Config value validators.
 *
 * @since 1.1.3
 */
final class Intelligence_Config_Values {

	/**
	 * Maximum length for provider and subscription-type slugs.
	 */
	public const SLUG_MAX_LENGTH = 64;

	/**
	 * Maximum length for subscription targets.
	 */
	public const TARGET_MAX_LENGTH = 100;

	/**
	 * Maximum length for team/role labels.
	 */
	public const LABEL_MAX_LENGTH = 60;

	/**
	 * Maximum number of words for discovered team/role labels.
	 */
	public const LABEL_MAX_WORDS = 6;

	/**
	 * Maximum length for a hydration host pattern.
	 */
	public const HOST_MAX_LENGTH = 253;

	/**
	 * Maximum number of hydration host patterns per list.
	 */
	public const HOSTS_MAX_COUNT = 100;

	/**
	 * Return a provider or subscription-type slug, or '' when it is not a valid slug.
	 *
	 * @param mixed $value Candidate slug.
	 * @return string
	 */
	public static function slug( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$value = trim( (string) $value );
		if ( '' === $value || strlen( $value ) > self::SLUG_MAX_LENGTH ) {
			return '';
		}

		return 1 === preg_match( '/^[A-Za-z0-9][A-Za-z0-9._-]*$/D', $value ) ? $value : '';
	}

	/**
	 * Return a subscription target, or '' when it contains disallowed characters.
	 *
	 * Targets are identifiers (channel names, repo paths, handles, keywords):
	 * letters, digits, spaces, and `. _ - / @ # +` only.
	 *
	 * @param mixed $value Candidate target.
	 * @return string
	 */
	public static function target( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$value = trim( (string) $value );
		if ( '' === $value || self::length( $value ) > self::TARGET_MAX_LENGTH ) {
			return '';
		}

		return 1 === preg_match( '/^[\p{L}\p{N}][\p{L}\p{N} ._\/@#+-]*$/uD', $value ) ? $value : '';
	}

	/**
	 * Validate one subscription record.
	 *
	 * @param mixed $sub Candidate subscription.
	 * @return array{provider:string,type:string,target:string}|null
	 */
	public static function subscription( $sub ): ?array {
		if ( ! is_array( $sub ) ) {
			return null;
		}

		$provider = self::slug( $sub['provider'] ?? '' );
		$type     = self::slug( $sub['type'] ?? '' );
		$target   = self::target( $sub['target'] ?? '' );
		if ( '' === $provider || '' === $type || '' === $target ) {
			return null;
		}

		return array(
			'provider' => $provider,
			'type'     => $type,
			'target'   => $target,
		);
	}

	/**
	 * Strict check for a discovered team/role label.
	 *
	 * Returns the label when it is a short plain phrase (at most 60 chars and
	 * six words of letters, digits, spaces, `. & - _`), or '' otherwise.
	 *
	 * @param mixed $value Candidate label.
	 * @return string
	 */
	public static function discovered_label( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$value = trim( (string) preg_replace( '/\s+/u', ' ', (string) $value ) );
		if ( '' === $value || self::length( $value ) > self::LABEL_MAX_LENGTH ) {
			return '';
		}

		if ( 1 !== preg_match( '/^[\p{L}\p{N}][\p{L}\p{N} .&_-]*$/uD', $value ) ) {
			return '';
		}

		if ( count( explode( ' ', $value ) ) > self::LABEL_MAX_WORDS ) {
			return '';
		}

		return $value;
	}

	/**
	 * Normalize a team/role label for storage or rendering.
	 *
	 * Removes characters outside `[letters digits space . & - _ , ( ) ' /]`,
	 * collapses whitespace, and caps the length. Used for operator-supplied
	 * values and as the render-time guard for stored values.
	 *
	 * @param mixed $value Candidate label.
	 * @return string
	 */
	public static function label( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$value = (string) preg_replace( "/[^\\p{L}\\p{N} .&_,()'\\/-]+/u", ' ', (string) $value );
		$value = trim( (string) preg_replace( '/\s+/u', ' ', $value ) );
		if ( self::length( $value ) > self::LABEL_MAX_LENGTH ) {
			$value = rtrim( function_exists( 'mb_substr' ) ? mb_substr( $value, 0, self::LABEL_MAX_LENGTH ) : substr( $value, 0, self::LABEL_MAX_LENGTH ) );
		}

		return $value;
	}

	/**
	 * Normalize a display label (e.g. a provider label) for markdown headings.
	 *
	 * @param mixed  $value    Candidate label.
	 * @param string $fallback Fallback when nothing survives.
	 * @return string
	 */
	public static function display_label( $value, string $fallback = '' ): string {
		$label = self::label( $value );
		return '' !== $label ? $label : $fallback;
	}

	/**
	 * Return a hydration host pattern, or '' when it is not a valid pattern.
	 *
	 * Accepts an exact hostname (`docs.example.com`) or a subdomain wildcard
	 * (`*.example.com`, which matches subdomains but not the bare domain). A
	 * wildcard must name at least two labels so it cannot cover a whole TLD.
	 * Values are lowercased; schemes, ports, paths, and IP literals are not
	 * accepted.
	 *
	 * @param mixed $value Candidate host pattern.
	 * @return string
	 */
	public static function hydration_host( $value ): string {
		if ( ! is_scalar( $value ) ) {
			return '';
		}

		$value = rtrim( strtolower( trim( (string) $value ) ), '.' );
		if ( '' === $value || strlen( $value ) > self::HOST_MAX_LENGTH ) {
			return '';
		}

		$wildcard = str_starts_with( $value, '*.' );
		$host     = $wildcard ? substr( $value, 2 ) : $value;
		$label    = '[a-z0-9](?:[a-z0-9-]{0,61}[a-z0-9])?';
		if ( 1 !== preg_match( '/^' . $label . '(?:\.' . $label . ')*$/D', $host ) ) {
			return '';
		}
		if ( false !== filter_var( $host, FILTER_VALIDATE_IP ) || 1 === preg_match( '/^[0-9.]+$/D', $host ) ) {
			return '';
		}
		if ( $wildcard && ! str_contains( $host, '.' ) ) {
			return '';
		}

		return $value;
	}

	/**
	 * Normalize a list of hydration host patterns, dropping invalid entries.
	 *
	 * @param mixed $value Candidate list.
	 * @return string[]
	 */
	public static function hydration_host_list( $value ): array {
		if ( is_string( $value ) ) {
			$value = preg_split( '/[\s,]+/', $value );
		}
		if ( ! is_array( $value ) ) {
			return array();
		}

		$hosts = array();
		foreach ( $value as $candidate ) {
			$host = self::hydration_host( $candidate );
			if ( '' !== $host && ! in_array( $host, $hosts, true ) ) {
				$hosts[] = $host;
			}
			if ( count( $hosts ) >= self::HOSTS_MAX_COUNT ) {
				break;
			}
		}

		return $hosts;
	}

	/**
	 * Normalize a context server's `hydration_hosts` value.
	 *
	 * Two shapes are accepted: a list of host patterns that applies to every
	 * provider on the server, or a map of provider slug (or `*`) to a list.
	 *
	 * @param mixed $value Candidate value.
	 * @return array<int,string>|array<string,string[]>
	 */
	public static function hydration_hosts( $value ): array {
		if ( ! is_array( $value ) || array() === $value || array_is_list( $value ) ) {
			return self::hydration_host_list( $value );
		}

		$map = array();
		foreach ( $value as $provider => $hosts ) {
			$provider = '*' === $provider ? '*' : strtolower( self::slug( $provider ) );
			if ( '' === $provider ) {
				continue;
			}
			$map[ $provider ] = self::hydration_host_list( $hosts );
		}

		return $map;
	}

	/**
	 * Validate the `hydration_hosts` entry of every server in a context_servers map.
	 *
	 * Other server keys are returned unchanged.
	 *
	 * @param mixed $servers Candidate context_servers map.
	 * @return array
	 */
	public static function context_servers( $servers ): array {
		if ( ! is_array( $servers ) ) {
			return array();
		}

		foreach ( $servers as $key => $server ) {
			if ( is_array( $server ) && array_key_exists( 'hydration_hosts', $server ) ) {
				$servers[ $key ]['hydration_hosts'] = self::hydration_hosts( $server['hydration_hosts'] );
			}
		}

		return $servers;
	}

	/**
	 * Character length helper.
	 *
	 * @param string $value Value.
	 * @return int
	 */
	private static function length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value );
	}
}
