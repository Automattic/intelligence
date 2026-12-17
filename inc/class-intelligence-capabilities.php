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
	 * Reads the published articles of a private wiki, and nothing else.
	 *
	 * No role holds it by default; grant it with WordPress's `add_cap()`.
	 */
	public const READ_WIKI = 'intelligence_read_wiki';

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

	/**
	 * Whether the current principal may read published wiki articles.
	 *
	 * True for everyone who passes can_read(), and for holders of READ_WIKI.
	 * Use can_read() for drafts, restricted sources, and every other surface.
	 */
	public static function can_read_wiki(): bool {
		return self::can_read()
			|| ( function_exists( 'current_user_can' ) && current_user_can( self::READ_WIKI ) );
	}
}
