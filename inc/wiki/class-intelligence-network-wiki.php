<?php
/**
 * Reads a multisite network's wiki from the site that holds it.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * On a site whose network names another site as the wiki's home, Intelligence
 * only registers `intelligence/wiki-tree` and `intelligence/wiki-read`. Both
 * the permission check and the read run on the site holding the wiki, so its
 * roles, visibility, and reader lists decide, and nothing is copied.
 */
final class Intelligence_Network_Wiki {

	/**
	 * Network option with the ID of the site that holds the wiki.
	 */
	public const OPTION = 'intelligence_wiki_site';

	/**
	 * ID of the other site that holds this site's wiki, or 0 when it uses its own.
	 */
	public static function site_id(): int {
		if ( ! is_multisite() ) {
			return 0;
		}

		$site_id = (int) get_network_option( null, self::OPTION, 0 );
		$site    = $site_id > 0 && get_current_blog_id() !== $site_id ? get_site( $site_id ) : null;

		return $site && get_current_network_id() === (int) $site->network_id ? $site_id : 0;
	}

	/**
	 * Load the two read abilities, answered by another site.
	 *
	 * @param int $site_id Site that holds the wiki.
	 */
	public static function register( int $site_id ): void {
		$inc = dirname( __DIR__ );
		require_once $inc . '/class-intelligence-capabilities.php';
		require_once $inc . '/class-intelligence-access-provenance.php';
		require_once $inc . '/class-intelligence-runtime-capabilities.php';
		require_once $inc . '/class-intelligence-config.php';
		require_once $inc . '/wiki/class-intelligence-wiki-post-type.php';
		require_once $inc . '/wiki/class-intelligence-wiki-taxonomies.php';
		require_once $inc . '/wiki/class-intelligence-wiki-roots.php';
		require_once $inc . '/wiki/class-intelligence-wiki-provenance.php';
		require_once $inc . '/wiki/class-intelligence-wiki-format.php';
		require_once $inc . '/wiki/class-intelligence-wiki-attribution.php';
		require_once $inc . '/abilities/class-intelligence-ability-registration.php';
		require_once $inc . '/abilities/wiki/class-wiki-ability-base.php';
		require_once $inc . '/abilities/wiki/class-wiki-helpers.php';
		require_once $inc . '/abilities/wiki/class-wiki-tree-ability.php';
		require_once $inc . '/abilities/wiki/class-wiki-read-ability.php';

		// WordPress needs the type to check permissions on a page. It has no screens, URLs, or REST route here.
		add_action(
			'init',
			static function (): void {
				register_post_type(
					Intelligence_Wiki_Post_Type::POST_TYPE,
					array(
						'public'          => false,
						'hierarchical'    => true,
						'rewrite'         => false,
						'query_var'       => false,
						'can_export'      => false,
						'capability_type' => 'page',
						'map_meta_cap'    => true,
					)
				);
			}
		);

		add_action(
			'wp_abilities_api_categories_init',
			static function (): void {
				Intelligence_Ability_Registration::category(
					'intelligence-wiki',
					array(
						'label'       => __( 'Intelligence - Wiki', 'intelligence' ),
						'description' => __( 'Reads the wiki held by another site of this network.', 'intelligence' ),
					)
				);
			}
		);

		add_filter(
			'wp_register_ability_args',
			static function ( array $args, string $name ) use ( $site_id ): array {
				if ( in_array( $name, array( Intelligence_Wiki_Tree_Ability::NAME, Intelligence_Wiki_Read_Ability::NAME ), true ) ) {
					foreach ( array( 'permission_callback', 'execute_callback' ) as $key ) {
						$args[ $key ] = self::on_site( $site_id, $args[ $key ] );
					}
				}
				return $args;
			},
			10,
			2
		);
		Intelligence_Wiki_Tree_Ability::register();
		Intelligence_Wiki_Read_Ability::register();
	}

	/**
	 * Run a callback on another site, as the current user with their roles there.
	 *
	 * @param int      $site_id  Site ID.
	 * @param callable $callback Callback.
	 */
	private static function on_site( int $site_id, callable $callback ): callable {
		return static function ( ...$args ) use ( $site_id, $callback ) {
			switch_to_blog( $site_id );
			try {
				return $callback( ...$args );
			} finally {
				restore_current_blog();
			}
		};
	}
}
