<?php
/**
 * Register Intelligence abilities in both normal and late-loaded runtimes.
 *
 * @package Intelligence\Abilities
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Intelligence_Ability_Registration {

	/** Register through core's public API during its hook, or its initialized registry afterward. */
	public static function ability( string $name, array $args ): void {
		if ( doing_action( 'wp_abilities_api_init' ) ) {
			wp_register_ability( $name, $args );
			return;
		}

		$registry = WP_Abilities_Registry::get_instance();
		if ( null !== $registry && ! $registry->is_registered( $name ) ) {
			$registry->register( $name, $args );
		}
	}

	/** Register categories before the abilities that use them. */
	public static function category( string $slug, array $args ): void {
		if ( doing_action( 'wp_abilities_api_categories_init' ) ) {
			wp_register_ability_category( $slug, $args );
			return;
		}

		$registry = WP_Ability_Categories_Registry::get_instance();
		if ( null !== $registry && ! $registry->is_registered( $slug ) ) {
			$registry->register( $slug, $args );
		}
	}
}
