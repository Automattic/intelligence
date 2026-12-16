<?php
/**
 * WordPress runtime coverage for public/private wiki visibility.
 *
 * Private visibility must keep the admin list/editor and the `/wiki/` front
 * end readable for capable team members while 404ing every public read path
 * (singular, archive, feed, embed, query-string, core REST, oEmbed, sitemaps)
 * for everyone else.
 *
 * @package Intelligence\Tests
 */

class WikiVisibilityTest extends WP_UnitTestCase {

	private const TEAM_ROLE = 'intelligence_test_wiki_team';

	private int $post_id;

	private string $previous_visibility;

	public function set_up(): void {
		parent::set_up();

		$this->previous_visibility = (string) get_option( 'intelligence_wiki_visibility', '' );
		$this->set_permalink_structure( '/%postname%/' );

		remove_role( self::TEAM_ROLE );
		add_role(
			self::TEAM_ROLE,
			'Intelligence Test Wiki Team',
			array(
				'read'                          => true,
				Intelligence_Capabilities::READ => true,
			)
		);

		$this->post_id = self::factory()->post->create(
			array(
				'post_type'    => 'wiki',
				'post_status'  => 'publish',
				'post_title'   => 'Platform Vision',
				'post_name'    => 'platform-vision',
				'post_content' => 'Secret platform vision body.',
			)
		);
	}

	public function tear_down(): void {
		wp_set_current_user( 0 );
		remove_role( self::TEAM_ROLE );
		$this->register_with_visibility( $this->previous_visibility );

		parent::tear_down();
	}

	public function test_public_visibility_keeps_wiki_public_everywhere(): void {
		$this->register_with_visibility( 'public' );
		$post_type = get_post_type_object( 'wiki' );

		self::assertTrue( $post_type->public );
		self::assertTrue( $post_type->publicly_queryable );
		self::assertTrue( $post_type->show_ui );
		self::assertTrue( $post_type->show_in_menu );
		self::assertTrue( $post_type->show_in_nav_menus );
		self::assertFalse( $post_type->exclude_from_search );

		wp_set_current_user( 0 );
		$this->go_to( get_permalink( $this->post_id ) );
		$this->assert_wiki_singular_rendered();

		$this->go_to( get_post_type_archive_link( 'wiki' ) );
		self::assertFalse( is_404() );
		self::assertTrue( is_post_type_archive( 'wiki' ) );

		self::assertArrayHasKey( 'wiki', $this->sitemap_post_types() );
		self::assertSame( 200, $this->rest_get( '/wp/v2/wiki' )->get_status() );
		self::assertTrue( is_post_embeddable( $this->post_id ) );
	}

	public function test_private_visibility_keeps_admin_ui_for_page_capable_users(): void {
		$this->register_with_visibility( 'private' );
		$post_type = get_post_type_object( 'wiki' );

		self::assertFalse( $post_type->public );
		self::assertTrue( $post_type->publicly_queryable, 'WordPress must keep parsing /wiki/ requests' );
		self::assertTrue( $post_type->show_ui );
		self::assertTrue( $post_type->show_in_menu );
		self::assertTrue( $post_type->show_in_admin_bar );
		self::assertFalse( $post_type->show_in_nav_menus );
		self::assertTrue( $post_type->exclude_from_search );
		self::assertSame( 'edit_pages', $post_type->cap->edit_posts );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		self::assertTrue( current_user_can( $post_type->cap->edit_posts ) );
		self::assertTrue( current_user_can( 'edit_post', $this->post_id ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );
		self::assertFalse( current_user_can( $post_type->cap->edit_posts ) );
	}

	public function test_wiki_is_private_unless_a_site_chooses_public(): void {
		foreach ( array( 'option unset' => '', 'unknown value' => 'everyone' ) as $name => $visibility ) {
			$this->register_with_visibility( $visibility );
			wp_set_current_user( 0 );

			self::assertSame( 'private', Intelligence_Wiki_Public_Read_Policy::get_wiki_visibility(), $name );
			self::assertFalse( get_post_type_object( 'wiki' )->public, $name );
			$this->assert_blocked_front_end();
		}
	}

	public function test_private_visibility_404s_every_front_end_path_for_anonymous_visitors(): void {
		$this->register_with_visibility( 'private' );
		wp_set_current_user( 0 );

		$this->assert_blocked_front_end();
	}

	public function test_private_visibility_404s_for_logged_in_users_without_private_read(): void {
		$this->register_with_visibility( 'private' );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		$this->assert_blocked_front_end();
	}

	public function test_private_visibility_renders_for_capable_team_members(): void {
		$this->register_with_visibility( 'private' );

		foreach ( array( 'editor', 'administrator', self::TEAM_ROLE ) as $role ) {
			wp_set_current_user( self::factory()->user->create( array( 'role' => $role ) ) );

			$this->go_to( get_permalink( $this->post_id ) );
			$this->assert_wiki_singular_rendered( $role );

			$this->go_to( get_post_type_archive_link( 'wiki' ) );
			self::assertFalse( is_404(), "{$role} archive is not a 404" );
			self::assertTrue( is_post_type_archive( 'wiki' ), "{$role} sees the wiki archive" );
			self::assertContains( $this->post_id, wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );

			self::assertSame( 200, $this->rest_get( '/wp/v2/wiki/' . $this->post_id )->get_status() );
			self::assertFalse( is_post_embeddable( $this->post_id ), "{$role}: private wiki is never oEmbed-able (core embeddable follows public)" );
		}
	}

	public function test_private_visibility_closes_sitemaps_rest_oembed_and_search(): void {
		$this->register_with_visibility( 'private' );
		wp_set_current_user( 0 );

		self::assertArrayNotHasKey( 'wiki', $this->sitemap_post_types() );
		self::assertArrayNotHasKey(
			'wiki',
			Intelligence_Wiki_Private_Access::filter_sitemap_post_types( array( 'wiki' => get_post_type_object( 'wiki' ) ) ),
			'sitemap filter drops wiki even if another filter re-adds it'
		);

		$collection = $this->rest_get( '/wp/v2/wiki' );
		self::assertSame( 401, $collection->get_status() );
		$single = $this->rest_get( '/wp/v2/wiki/' . $this->post_id );
		self::assertSame( 401, $single->get_status() );
		self::assertSame( 200, $this->rest_get( '/wp/v2/posts' )->get_status(), 'other REST routes stay open' );

		self::assertFalse( is_post_embeddable( $this->post_id ) );
		self::assertFalse( get_oembed_response_data( $this->post_id, 600 ) );

		$this->go_to( home_url( '/?s=platform' ) );
		self::assertNotContains( $this->post_id, wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ), 'core search excludes private wiki' );

		$this->go_to( home_url( '/feed/' ) );
		self::assertNotContains( $this->post_id, wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ), 'main feed excludes private wiki' );
	}

	public function test_private_visibility_refuses_every_rest_route_spelling(): void {
		$this->register_with_visibility( 'private' );
		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'subscriber' ) ) ) as $user_id ) {
			wp_set_current_user( $user_id );
			foreach ( array( '/wp/v2/WIKI', '/wp/v2/Wiki/' . $this->post_id, '/wp/v2/wIkI/' . $this->post_id . '/revisions' ) as $route ) {
				self::assertContains( $this->rest_get( $route )->get_status(), array( 401, 403 ), "{$route} is refused" );
			}
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		self::assertSame( 200, $this->rest_get( '/wp/v2/WIKI' )->get_status() );
	}

	private function assert_blocked_front_end(): void {
		$slug  = get_post_field( 'post_name', $this->post_id );
		$paths = array(
			'singular'       => get_permalink( $this->post_id ),
			'archive'        => get_post_type_archive_link( 'wiki' ),
			'archive feed'   => get_post_type_archive_feed_link( 'wiki' ),
			'singular feed'  => get_post_comments_feed_link( $this->post_id ),
			'embed'          => get_post_embed_url( $this->post_id ),
			'p + post_type'  => home_url( '/?p=' . $this->post_id . '&post_type=wiki' ),
			'query var'      => home_url( '/?wiki=' . $slug ),
			'post_type list' => home_url( '/?post_type=wiki' ),
			'search wiki'    => home_url( '/?s=platform&post_type=wiki' ),
		);

		foreach ( $paths as $label => $url ) {
			$this->go_to( $url );
			self::assertTrue( is_404(), "{$label} ({$url}) is a 404" );
			self::assertFalse( is_feed(), "{$label} does not render a feed" );
			self::assertFalse( is_embed(), "{$label} does not render an embed" );
			self::assertSame( array(), $GLOBALS['wp_query']->posts, "{$label} loads no wiki posts" );
		}

		$this->go_to( home_url( '/?p=' . $this->post_id ) );
		self::assertSame( array(), $GLOBALS['wp_query']->posts, '?p= does not resolve a private wiki post' );
	}

	private function assert_wiki_singular_rendered( string $profile = 'anonymous' ): void {
		self::assertFalse( is_404(), "{$profile} singular is not a 404" );
		self::assertTrue( is_singular( 'wiki' ), "{$profile} resolves the wiki article" );
		self::assertSame( $this->post_id, get_queried_object_id() );
	}

	private function rest_get( string $route ): WP_REST_Response {
		$request = new WP_REST_Request( 'GET', $route );
		// Skip rendered content so the test does not depend on built core assets.
		$request->set_param( '_fields', 'id' );
		return rest_do_request( $request );
	}

	/**
	 * @return array<string,mixed>
	 */
	private function sitemap_post_types(): array {
		$provider = wp_sitemaps_get_server()->registry->get_provider( 'posts' );
		return $provider->get_object_subtypes();
	}

	/** An empty visibility leaves the option unset. */
	private function register_with_visibility( string $visibility ): void {
		if ( '' === $visibility ) {
			delete_option( 'intelligence_wiki_visibility' );
		} else {
			update_option( 'intelligence_wiki_visibility', $visibility );
		}

		if ( post_type_exists( 'wiki' ) ) {
			unregister_post_type( 'wiki' );
		}

		Intelligence_Wiki_Post_Type::register_post_type();
		flush_rewrite_rules( false );
	}
}
