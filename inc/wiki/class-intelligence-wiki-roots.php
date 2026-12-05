<?php
/**
 * Wiki root metadata conventions.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Central filter-backed registry for top-level wiki scope roots.
 */
class Intelligence_Wiki_Roots {

	/**
	 * Core root metadata keyed by root slug.
	 *
	 * Site and domain roots are bundled through the `intelligence_wiki_roots`
	 * filter, not hardcoded into the generic registry.
	 *
	 * @return array<string,array{slug:string,display_title:string,type:string,description:string}>
	 */
	public static function defaults(): array {
		return array();
	}

	/**
	 * Return all known roots after filtering and normalization.
	 *
	 * @return array<string,array{slug:string,display_title:string,type:string,description:string}>
	 */
	public static function all(): array {
		/**
		 * Filter first-class wiki root metadata.
		 *
		 * Each root is keyed by slug and may include `slug`, `display_title`,
		 * `type`, and `description`. Unknown/partial entries are tolerated;
		 * missing optional fields fall back to empty strings.
		 *
		 * @param array<string,array> $roots Root metadata keyed by slug.
		 */
		/** @var mixed $filtered_roots */
		$filtered_roots = apply_filters( 'intelligence_wiki_roots', self::defaults() );
		if ( ! is_array( $filtered_roots ) ) {
			$filtered_roots = array();
		}

		$normalized = array();
		foreach ( $filtered_roots as $key => $root ) {
			if ( ! is_array( $root ) ) {
				continue;
			}

			$slug = self::normalize_slug( (string) ( $root['slug'] ?? $key ) );
			if ( '' === $slug ) {
				continue;
			}

			$normalized[ $slug ] = array(
				'slug'          => $slug,
				'display_title' => trim( (string) ( $root['display_title'] ?? $slug ) ),
				'type'          => trim( (string) ( $root['type'] ?? '' ) ),
				'description'   => trim( (string) ( $root['description'] ?? '' ) ),
			);
		}

		return $normalized;
	}

	/**
	 * Return metadata for a known root slug.
	 *
	 * @param string $slug Root slug.
	 * @return array{slug:string,display_title:string,type:string,description:string}|null
	 */
	public static function get( string $slug ): ?array {
		$slug  = self::normalize_slug( $slug );
		$roots = self::all();

		return $roots[ $slug ] ?? null;
	}

	/**
	 * Return metadata for the root segment of a wiki path.
	 *
	 * @param string $path Wiki path, e.g. `domain/articles/foo`.
	 * @return array{slug:string,display_title:string,type:string,description:string}|null
	 */
	public static function for_path( string $path ): ?array {
		$path = trim( $path, "/ \t\n\r\0\x0B" );
		if ( '' === $path ) {
			return null;
		}

		$parts = explode( '/', $path );
		return self::get( (string) $parts[0] );
	}

	/**
	 * Canonical wiki slug normalizer: trim slashes/whitespace, then sanitize_title().
	 * Shared by roots, brains, the brain normalizer, and the coverage planner.
	 *
	 * @param string $slug Candidate root slug.
	 */
	public static function normalize_slug( string $slug ): string {
		$slug = trim( $slug, "/ \t\n\r\0\x0B" );
		if ( '' === $slug ) {
			return '';
		}

		return sanitize_title( $slug );
	}
}
