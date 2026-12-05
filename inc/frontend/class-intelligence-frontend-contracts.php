<?php
/**
 * Frontend knowledge surface contracts.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Declares portable frontend routes, navigation, permissions, and REST pairs.
 */
class Intelligence_Frontend_Contracts {

	public const MODE_DEDICATED = 'dedicated';
	public const MODE_EMBEDDED  = 'embedded';

	/**
	 * Return the configured frontend mode.
	 */
	public static function mode(): string {
		$mode = function_exists( 'get_option' )
			? (string) get_option( 'intelligence_frontend_mode', self::MODE_DEDICATED )
			: self::MODE_DEDICATED;

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the frontend deployment mode.
			 *
			 * Supported values are `dedicated` and `embedded`.
			 *
			 * @param string $mode Frontend deployment mode.
			 */
			$mode = (string) apply_filters( 'intelligence_frontend_mode', $mode );
		}

		return self::MODE_EMBEDDED === $mode ? self::MODE_EMBEDDED : self::MODE_DEDICATED;
	}

	/**
	 * Return the private section prefix for embedded knowledge surfaces.
	 */
	public static function section_prefix(): string {
		$default = self::MODE_EMBEDDED === self::mode() ? 'intelligence' : '';
		$prefix  = function_exists( 'get_option' )
			? (string) get_option( 'intelligence_frontend_section_prefix', $default )
			: $default;

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the embedded private-section route prefix.
			 *
			 * Empty prefix keeps dedicated-mode routes at the site root. Non-empty
			 * prefixes mount knowledge surfaces under `/<prefix>/...`.
			 *
			 * @param string $prefix Route prefix without surrounding slashes.
			 */
			$prefix = (string) apply_filters( 'intelligence_frontend_section_prefix', $prefix );
		}

		return trim( sanitize_title( $prefix ), '/' );
	}

	/**
	 * Whether the current principal can view private frontend knowledge surfaces.
	 */
	public static function can_view_private_surface(): bool {
		$allowed = Intelligence_Capabilities::can_read();

		if ( ! function_exists( 'apply_filters' ) ) {
			return $allowed;
		}

		/**
		 * Filters private frontend knowledge-surface visibility.
		 *
		 * Themes should use this helper before rendering Intelligence frontend chrome.
		 *
		 * @param bool $allowed Default Intelligence read-capability decision.
		 */
		return (bool) apply_filters( 'intelligence_frontend_private_surface_readable', $allowed );
	}

	/**
	 * Return the frontend contract envelope.
	 *
	 * @return array<string,mixed>
	 */
	public static function contract(): array {
		$mode     = self::mode();
		$prefix   = self::section_prefix();
		$surfaces = self::surfaces( $prefix );

		return array(
			'mode'           => $mode,
			'section_prefix' => $prefix,
			'base_path'      => self::path( $prefix, '' ),
			'visibility'     => Intelligence_Wiki_Public_Read_Policy::get_wiki_visibility(),
			'permissions'    => array(
				'can_view_private_surface' => self::can_view_private_surface(),
				'view_capability'          => Intelligence_Capabilities::read_capability(),
				'edit_capability'          => 'edit_pages',
				'manage_capability'        => 'manage_options',
			),
			'privacy_model'  => array(
				'users_roles_caps'          => true,
				'private_content_status'    => true,
				'rest_permission_callbacks' => true,
				'auth_sessions'             => true,
				'runtime_proxy_controls'    => 'host-managed',
			),
			'rest_namespace' => 'intelligence/v1',
			'rest_base'      => self::rest_url( '/intelligence/v1' ),
			'surfaces'       => $surfaces,
			'navigation'     => array_values(
				array_map(
					static function ( array $surface ): array {
						return array(
							'id'    => $surface['id'],
							'label' => $surface['label'],
							'path'  => $surface['path'],
							'url'   => $surface['url'],
						);
					},
					$surfaces
				)
			),
		);
	}

	/**
	 * Return a single frontend surface by ID.
	 */
	public static function surface( string $id ): ?array {
		$surfaces = self::surfaces( self::section_prefix() );
		return $surfaces[ $id ] ?? null;
	}

	/**
	 * Build route contracts for all frontend surfaces.
	 *
	 * @return array<string,array<string,mixed>>
	 */
	private static function surfaces( string $prefix ): array {
		$surfaces = array(
			'wiki'            => self::surface_contract(
				'wiki',
				__( 'Wiki', 'intelligence' ),
				'wiki',
				array( '/wiki', '/wiki/tree', '/wiki/search' ),
				array( 'intelligence/wiki-tree', 'intelligence/wiki-breadcrumbs', 'intelligence/wiki-children', 'intelligence/wiki-backlinks' )
			),
			'brains'          => self::surface_contract(
				'brains',
				__( 'Brains', 'intelligence' ),
				'brains',
				array( '/wiki/brains' ),
				array( 'intelligence/wiki-tree' )
			),
			'knowledge_graph' => self::surface_contract(
				'knowledge_graph',
				__( 'Knowledge Graph', 'intelligence' ),
				'knowledge-graph',
				array( '/wiki/graph' ),
				array( 'intelligence/wiki-semantic-graph' )
			),
			'timeline'        => self::surface_contract(
				'timeline',
				__( 'Timeline', 'intelligence' ),
				'timeline',
				array( '/wiki/timeline', '/wiki/chronology' ),
				array()
			),
			'review'          => self::surface_contract(
				'review',
				__( 'Review', 'intelligence' ),
				'review',
				array( '/wiki/brains', '/wiki/timeline' ),
				array( 'intelligence/wiki-tree' )
			),
			'search'          => self::surface_contract(
				'search',
				__( 'Search', 'intelligence' ),
				'search',
				array( '/search', '/read' ),
				array()
			),
		);

		foreach ( $surfaces as $id => $surface ) {
			$surfaces[ $id ]['path'] = self::path( $prefix, (string) $surface['route'] );
			$surfaces[ $id ]['url']  = self::home_url( (string) $surfaces[ $id ]['path'] );
		}

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters frontend surface contracts.
			 *
			 * Use this to add or rename site-specific surfaces while keeping the core
			 * contract shape stable.
			 *
			 * @param array<string,array<string,mixed>> $surfaces Surface contracts keyed by ID.
			 * @param string                            $prefix   Private section prefix.
			 */
			$surfaces = apply_filters( 'intelligence_frontend_surfaces', $surfaces, $prefix );
		}

		return $surfaces;
	}

	/**
	 * Build one surface contract.
	 */
	private static function surface_contract( string $id, string $label, string $route, array $rest_routes, array $blocks ): array {
		return array(
			'id'                  => $id,
			'label'               => $label,
			'route'               => $route,
			'path'                => '',
			'url'                 => '',
			'rest_routes'         => array_map( array( self::class, 'rest_route_contract' ), $rest_routes ),
			'blocks'              => $blocks,
			'required_capability' => Intelligence_Capabilities::read_capability(),
			'frontend_private'    => true,
		);
	}

	/**
	 * Build a REST route contract entry.
	 */
	private static function rest_route_contract( string $route ): array {
		$route = '/' . ltrim( $route, '/' );

		return array(
			'route' => '/intelligence/v1' . $route,
			'url'   => self::rest_url( '/intelligence/v1' . $route ),
		);
	}

	/**
	 * Build a normalized frontend path.
	 */
	private static function path( string $prefix, string $route ): string {
		$parts = array_filter( array( trim( $prefix, '/' ), trim( $route, '/' ) ), static fn( string $part ): bool => '' !== $part );
		return '/' . implode( '/', $parts ) . '/';
	}

	/**
	 * Build a site URL without assuming frontend code runs in a theme context.
	 */
	private static function home_url( string $path ): string {
		return function_exists( 'home_url' ) ? (string) home_url( $path ) : $path;
	}

	/**
	 * Build a REST URL when WordPress helpers are available.
	 */
	private static function rest_url( string $route ): string {
		return function_exists( 'rest_url' ) ? (string) rest_url( ltrim( $route, '/' ) ) : $route;
	}
}
