<?php
/**
 * Shared flag parsing for task params and ability input.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Loose boolean flag parsing with one consistent vocabulary.
 */
final class Intelligence_Flags {

	/**
	 * Whether a flag value is truthy.
	 *
	 * `true`, and the strings/numbers `1`, `true`, `yes`, `on` (case- and
	 * whitespace-insensitive) are true. Everything else — including unknown
	 * strings, other numbers, arrays and null — is false.
	 *
	 * @param mixed $value Raw flag value.
	 */
	public static function truthy( mixed $value ): bool {
		if ( is_bool( $value ) ) {
			return $value;
		}

		if ( ! is_scalar( $value ) ) {
			return false;
		}

		return in_array( strtolower( trim( (string) $value ) ), array( '1', 'true', 'yes', 'on' ), true );
	}
}
