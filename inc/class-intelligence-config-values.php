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
	 * Character length helper.
	 *
	 * @param string $value Value.
	 * @return int
	 */
	private static function length( string $value ): int {
		return function_exists( 'mb_strlen' ) ? mb_strlen( $value ) : strlen( $value );
	}
}
