<?php
/**
 * Reading the wiki of a multisite network from another of its sites.
 *
 * Run with WP_MULTISITE=1, where the bootstrap makes the main site read the
 * wiki of site 2.
 *
 * @package Intelligence\Tests
 */

class NetworkWikiTest extends WP_UnitTestCase {

	private static int $wiki_site;

	private static int $page;

	public static function wpSetUpBeforeClass( WP_UnitTest_Factory $factory ): void {
		if ( ! is_multisite() ) {
			return;
		}

		self::$wiki_site = $factory->blog->create();
		update_network_option( null, Intelligence_Network_Wiki::OPTION, self::$wiki_site );
		switch_to_blog( self::$wiki_site );
		$parent     = $factory->post->create(
			array(
				'post_type'  => 'wiki',
				'post_title' => 'Handbook',
			)
		);
		self::$page = $factory->post->create(
			array(
				'post_type'    => 'wiki',
				'post_status'  => 'private',
				'post_parent'  => $parent,
				'post_title'   => 'Rates',
				'post_content' => '**Annual plans**',
			)
		);
		restore_current_blog();
	}

	public static function wpTearDownAfterClass(): void {
		if ( is_multisite() ) {
			wp_delete_site( self::$wiki_site );
		}
	}

	public function set_up(): void {
		parent::set_up();

		if ( ! is_multisite() ) {
			self::markTestSkipped( 'Network wiki tests require multisite.' );
		}
	}

	public function test_only_other_sites_of_the_network_read_from_the_wiki_site(): void {
		self::assertSame( 2, self::$wiki_site, 'The bootstrap reads from site 2.' );
		self::assertSame( self::$wiki_site, Intelligence_Network_Wiki::site_id() );
		switch_to_blog( self::$wiki_site );
		self::assertSame( 0, Intelligence_Network_Wiki::site_id() );
		restore_current_blog();
		update_network_option( null, Intelligence_Network_Wiki::OPTION, 999 );
		self::assertSame( 0, Intelligence_Network_Wiki::site_id() );
	}

	public function test_reads_the_pages_of_the_wiki_site(): void {
		$this->sign_in( 'subscriber', 'editor' );

		$tree = $this->run_ability( 'wiki-tree', array( 'status' => 'any' ) )->get_data();
		self::assertSame( 'Handbook', $tree['tree'][0]['title'] );
		self::assertSame( self::$page, $tree['tree'][0]['children'][0]['id'] );

		$read = $this->run_ability( 'wiki-read', array( 'slug' => (string) self::$page ) )->get_data();
		self::assertSame( 'Rates', $read['article']['title'] );
		self::assertSame( '**Annual plans**', $read['article']['content'] );
		self::assertSame( get_main_site_id(), get_current_blog_id() );
	}

	public function test_the_wiki_site_decides_who_may_read(): void {
		$this->sign_in( 'administrator', 'subscriber' );
		self::assertSame( 403, $this->run_ability( 'wiki-tree', array( 'status' => 'any' ) )->get_status() );
		self::assertSame( 403, $this->run_ability( 'wiki-read', array( 'slug' => (string) self::$page ) )->get_status() );

		$this->sign_in( 'administrator', null );
		self::assertSame( 403, $this->run_ability( 'wiki-tree', array( 'status' => 'any' ) )->get_status() );
		self::assertSame( get_main_site_id(), get_current_blog_id() );
	}

	public function test_the_reading_site_gets_no_wiki_of_its_own(): void {
		self::assertFalse( is_post_type_viewable( 'wiki' ) );
		self::assertFalse( get_post_type_object( 'wiki' )->show_ui );
		self::assertArrayNotHasKey( '/wp/v2/wiki', rest_get_server()->get_routes() );
		self::assertFalse( wp_has_ability( 'intelligence/wiki-create' ) );
	}

	private function sign_in( string $role, ?string $wiki_role ): void {
		$user = self::factory()->user->create( array( 'role' => $role ) );
		if ( null !== $wiki_role ) {
			add_user_to_blog( self::$wiki_site, $user, $wiki_role );
		}
		wp_set_current_user( $user );
	}

	/**
	 * @param string $name  Ability, without its namespace.
	 * @param array  $input Input.
	 */
	private function run_ability( string $name, array $input ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', "/wp-abilities/v1/abilities/intelligence/{$name}/run" );
		$request->set_query_params( array( 'input' => $input ) );
		return rest_do_request( $request );
	}
}
