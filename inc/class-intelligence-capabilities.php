<?php
/**
 * Canonical Intelligence capability contract.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Resolves capabilities shared across Intelligence surfaces.
 */
final class Intelligence_Capabilities {

	public const READ = 'intelligence_read';

	/**
	 * Return the primitive capability required for private read access.
	 */
	public static function read_capability(): string {
		$capability = self::READ;

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the primitive capability required for private Intelligence reads.
			 *
			 * @param string $capability Capability name.
			 */
			$capability = (string) apply_filters( 'intelligence_read_capability', $capability );
		}

		if ( function_exists( 'sanitize_key' ) ) {
			return sanitize_key( $capability );
		}

		return strtolower( (string) preg_replace( '/[^a-z0-9_\-]/', '', $capability ) );
	}

	/**
	 * Whether the current principal may read private Intelligence data.
	 */
	public static function can_read(): bool {
		if ( ! function_exists( 'current_user_can' ) ) {
			return false;
		}

		$capability = self::read_capability();
		if ( '' !== $capability && current_user_can( $capability ) ) {
			return true;
		}

		// Preserve access for WordPress editor and administrator roles.
		return current_user_can( 'edit_pages' );
	}
}
