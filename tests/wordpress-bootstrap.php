<?php
/**
 * Bootstrap Intelligence in WordPress core's PHPUnit environment.
 *
 * Run with WP_TESTS_DIR pointing at a WordPress core test checkout.
 */

$_tests_dir = getenv( 'WP_TESTS_DIR' );
if ( ! is_string( $_tests_dir ) || '' === $_tests_dir || ! file_exists( $_tests_dir . '/includes/functions.php' ) ) {
	throw new RuntimeException( 'WP_TESTS_DIR must point to WordPress core tests/phpunit.' );
}

require_once $_tests_dir . '/includes/functions.php';

if ( ! defined( 'DATAMACHINE_VERSION' ) ) {
	define( 'DATAMACHINE_VERSION', 'test' );
}

tests_add_filter(
	'muplugins_loaded',
	static function (): void {
		$plugin_dir = dirname( __DIR__ );

		if ( getenv( 'WP_MULTISITE' ) ) {
			require_once $plugin_dir . '/inc/wiki/class-intelligence-network-wiki.php';
			Intelligence_Network_Wiki::register( 2 );
			return;
		}

		// Agents API is optional; tests that need a real principal skip without it.
		$agents_api = (string) getenv( 'AGENTS_API_PATH' );
		$agents_api = '' !== $agents_api ? $agents_api : $plugin_dir . '/.homeboy-dependencies/agents-api';
		if ( file_exists( $agents_api . '/agents-api.php' ) ) {
			require_once $agents_api . '/agents-api.php';
		}

		require_once $plugin_dir . '/inc/class-intelligence-runtime-capabilities.php';
		require_once $plugin_dir . '/inc/class-intelligence-capabilities.php';
		require_once $plugin_dir . '/inc/class-intelligence-access-provenance.php';
		require_once $plugin_dir . '/inc/wiki/class-intelligence-wiki-post-type.php';
		require_once $plugin_dir . '/inc/wiki/class-intelligence-wiki-taxonomies.php';
		require_once $plugin_dir . '/inc/wiki/class-intelligence-wiki-attribution.php';
		require_once $plugin_dir . '/inc/wiki/class-intelligence-wiki-public-read-policy.php';
		require_once $plugin_dir . '/inc/wiki/class-intelligence-wiki-private-access.php';
		require_once $plugin_dir . '/inc/wiki/class-intelligence-wiki-related-access.php';
		require_once $plugin_dir . '/inc/ability/class-intelligence-ability-invoker.php';
		Intelligence_Wiki_Post_Type::register();
		Intelligence_Wiki_Taxonomies::register();
		Intelligence_Wiki_Attribution::register();
		Intelligence_Wiki_Private_Access::register();
		Intelligence_Wiki_Related_Access::register();
		add_action(
			'wp_abilities_api_categories_init',
			static function (): void {
				wp_register_ability_category(
					'intelligence-wiki',
					array(
						'label'       => 'Intelligence - Wiki',
						'description' => 'Wiki article CRUD, search, and hierarchy operations.',
					)
				);
			}
		);
		require_once $plugin_dir . '/inc/abilities/wiki/register.php';
	}
);

require_once $_tests_dir . '/includes/bootstrap.php';
