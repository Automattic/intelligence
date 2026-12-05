<?php
/**
 * Smoke tests for rejecting blank first-class wiki pages.
 *
 * Runs via:
 *
 *   php tests/wiki/blank-leaf-pages-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ) {
		return strip_tags( (string) $text );
	}
}

if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( string $title ): string {
		$title = strtolower( $title );
		$title = preg_replace( '/[^a-z0-9]+/', '-', $title );
		return trim( (string) $title, '-' );
	}
}

if ( ! function_exists( '__' ) ) {
	function __( string $text, string $domain = '' ): string {
		return $text;
	}
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ): bool {
		return false;
	}
}

if ( ! class_exists( 'Intelligence_Wiki_Ability_Base' ) ) {
	abstract class Intelligence_Wiki_Ability_Base {
	}
}

if ( ! class_exists( 'Intelligence_Wiki_Upsert_Schema' ) ) {
	class Intelligence_Wiki_Upsert_Schema {
		public static function source_record(): array {
			return array( 'type' => 'object' );
		}

		public static function freshness_properties(): array {
			return array();
		}

		public static function generated_page_properties(): array {
			return array();
		}
	}
}

if ( ! class_exists( 'Intelligence_Wiki_Helpers' ) ) {
	class Intelligence_Wiki_Helpers {
		public static function resolve_create_status( array $input ): string {
			return 'publish';
		}
	}
}

function intel_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-create-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-upsert-ability.php';

echo "Blank wiki leaf pages smoke\n";

$blank_create = Intelligence_Wiki_Create_Ability::execute(
	array(
		'title'   => 'Admin',
		'content' => "\n\t ",
	)
);

intel_assert( empty( $blank_create['success'] ), 'create rejects blank markdown content' );
intel_assert( str_contains( $blank_create['message'], 'must not be blank' ), 'create returns a blank-content reason' );

$blank_upsert = Intelligence_Wiki_Upsert_Ability::execute(
	array(
		'title'   => 'Admin',
		'content' => '<p> </p>',
	)
);

intel_assert( empty( $blank_upsert['success'] ), 'upsert rejects blank HTML-like content' );
intel_assert( 'rejected' === ( $blank_upsert['action'] ?? '' ), 'upsert labels blank content as rejected' );

echo "Blank wiki leaf pages smoke passed.\n";
