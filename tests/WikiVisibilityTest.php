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

	public function test_wiki_taxonomies_follow_visibility(): void {
		foreach ( array( 'public' => true, 'private' => false ) as $visibility => $is_public ) {
			$this->register_with_visibility( $visibility );

			self::assertFalse( is_object_in_taxonomy( 'wiki', 'category' ), "{$visibility}: wiki does not use core category" );
			self::assertFalse( is_object_in_taxonomy( 'wiki', 'post_tag' ), "{$visibility}: wiki does not use core post_tag" );
			self::assertSame( array( 'wiki_category', 'wiki_tag' ), get_object_taxonomies( 'wiki' ), $visibility );
			self::assertTrue( is_taxonomy_hierarchical( 'wiki_category' ) );
			self::assertFalse( is_taxonomy_hierarchical( 'wiki_tag' ) );

			foreach ( array( 'wiki_category', 'wiki_tag' ) as $taxonomy ) {
				$object = get_taxonomy( $taxonomy );
				self::assertSame( $is_public, $object->public, "{$visibility}: {$taxonomy} public" );
				self::assertSame( $is_public, $object->show_in_nav_menus, "{$visibility}: {$taxonomy} nav menus" );
				self::assertTrue( $object->publicly_queryable, "{$visibility}: {$taxonomy} queryable" );
				self::assertTrue( $object->show_in_rest, "{$visibility}: {$taxonomy} REST" );
				self::assertSame( $is_public, array_key_exists( $taxonomy, $this->sitemap_taxonomies() ), "{$visibility}: {$taxonomy} sitemap" );
			}
		}
	}

	public function test_private_visibility_gates_wiki_taxonomies(): void {
		$this->register_with_visibility( 'private' );
		// Term writes run as a principal who may view the wiki (editor, REST, CLI, cron).
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		$tag = self::factory()->term->create( array( 'taxonomy' => 'wiki_tag', 'name' => 'acme-merger', 'slug' => 'acme-merger' ) );
		$cat = self::factory()->term->create( array( 'taxonomy' => 'wiki_category', 'name' => 'Projects', 'slug' => 'projects' ) );
		wp_set_object_terms( $this->post_id, array( $tag ), 'wiki_tag' );
		wp_set_object_terms( $this->post_id, array( $cat ), 'wiki_category' );

		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'subscriber' ) ) ) as $user_id ) {
			wp_set_current_user( $user_id );
			foreach ( array( '/wp/v2/wiki-tags', '/wp/v2/WIKI-TAGS', '/wp/v2/wiki-tags/' . $tag, '/wp/v2/wiki-categories', '/wp/v2/wiki-categories/' . $cat ) as $route ) {
				self::assertContains( $this->rest_get( $route )->get_status(), array( 401, 403 ), "{$route} is refused" );
			}

			$request = new WP_REST_Request( 'GET', '/wp/v2/search' );
			$request->set_param( 'type', 'term' );
			$request->set_param( 'search', 'acme' );
			$search = rest_do_request( $request );
			self::assertNotContains( $tag, wp_list_pluck( (array) $search->get_data(), 'id' ), 'term search leaves out wiki terms' );

			foreach ( array( get_term_link( $tag, 'wiki_tag' ), get_term_link( $cat, 'wiki_category' ), home_url( '/?wiki_tag=acme-merger' ) ) as $url ) {
				$this->go_to( $url );
				self::assertTrue( is_404(), "{$url} is a 404" );
				self::assertSame( array(), $GLOBALS['wp_query']->posts, "{$url} loads no wiki posts" );
			}

			self::assertSame( array(), get_terms( array( 'taxonomy' => 'wiki_tag', 'hide_empty' => false ) ), 'front-end term queries return no wiki terms' );
			self::assertArrayNotHasKey( 'wiki_tag', $this->sitemap_taxonomies() );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'editor' ) ) );
		self::assertSame( 200, $this->rest_get( '/wp/v2/wiki-tags' )->get_status() );
		self::assertSame( 200, $this->rest_get( '/wp/v2/wiki-tags/' . $tag )->get_status() );
		$this->go_to( get_term_link( $tag, 'wiki_tag' ) );
		self::assertFalse( is_404(), 'editor sees the wiki tag archive' );
		self::assertContains( $this->post_id, wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
	}

	public function test_public_visibility_serves_wiki_taxonomies(): void {
		$this->register_with_visibility( 'public' );
		$tag = self::factory()->term->create( array( 'taxonomy' => 'wiki_tag', 'name' => 'roadmap', 'slug' => 'roadmap' ) );
		wp_set_object_terms( $this->post_id, array( $tag ), 'wiki_tag' );
		wp_set_current_user( 0 );

		self::assertSame( 200, $this->rest_get( '/wp/v2/wiki-tags' )->get_status() );
		$this->go_to( get_term_link( $tag, 'wiki_tag' ) );
		self::assertFalse( is_404() );
		self::assertContains( $this->post_id, wp_list_pluck( $GLOBALS['wp_query']->posts, 'ID' ) );
	}

	public function test_migration_moves_core_terms_to_wiki_taxonomies(): void {
		$this->register_with_visibility( 'private' );
		delete_option( Intelligence_Wiki_Taxonomies::MIGRATION_OPTION );
		$admin = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $admin );

		$parent  = self::factory()->category->create( array( 'name' => 'Projects', 'slug' => 'projects' ) );
		$child   = self::factory()->category->create( array( 'name' => 'Acme', 'slug' => 'acme', 'parent' => $parent ) );
		$tag     = self::factory()->tag->create( array( 'name' => 'Acme Merger', 'slug' => 'acme-merger' ) );
		$shared  = self::factory()->tag->create( array( 'name' => 'News', 'slug' => 'news' ) );
		$post_id = self::factory()->post->create( array( 'post_status' => 'publish' ) );
		wp_set_object_terms( $post_id, array( $shared ), 'post_tag' );
		// Earlier versions registered core taxonomies on the wiki, so wiki posts carry core terms.
		wp_set_object_terms( $this->post_id, array( $child ), 'category' );
		wp_set_object_terms( $this->post_id, array( $tag, $shared ), 'post_tag' );

		// The migration must not depend on the principal's read access.
		wp_set_current_user( 0 );
		$dry = Intelligence_Wiki_Taxonomies::migrate_all( true );
		wp_set_current_user( $admin );
		self::assertSame( 1, $dry['posts'] );
		self::assertEmpty( term_exists( 'acme', 'wiki_category' ), 'dry run creates no terms' );
		self::assertCount( 2, wp_get_object_terms( $this->post_id, 'post_tag' ), 'dry run detaches nothing' );
		self::assertFalse( Intelligence_Wiki_Taxonomies::migration_complete() );

		wp_set_current_user( 0 );
		Intelligence_Wiki_Taxonomies::migrate_all();
		wp_set_current_user( $admin );
		self::assertTrue( Intelligence_Wiki_Taxonomies::migration_complete() );
		self::assertSame( array(), wp_get_object_terms( $this->post_id, array( 'category', 'post_tag' ) ), 'wiki post is detached from core terms' );
		self::assertEqualsCanonicalizing( array( 'acme-merger', 'news' ), wp_get_object_terms( $this->post_id, 'wiki_tag', array( 'fields' => 'slugs' ) ) );
		self::assertSame( array( 'acme' ), wp_get_object_terms( $this->post_id, 'wiki_category', array( 'fields' => 'slugs' ) ) );
		$wiki_child  = get_term_by( 'slug', 'acme', 'wiki_category' );
		$wiki_parent = get_term_by( 'slug', 'projects', 'wiki_category' );
		self::assertSame( $wiki_parent->term_id, $wiki_child->parent, 'category hierarchy is preserved' );
		self::assertSame( array( $shared ), wp_get_object_terms( $post_id, 'post_tag', array( 'fields' => 'ids' ) ), 'other content keeps its core terms' );
		self::assertSame( 0, get_term( $tag, 'post_tag' )->count, 'core term recounted' );
		self::assertSame( 1, get_term( $shared, 'post_tag' )->count, 'shared core term recounted' );

		$again = Intelligence_Wiki_Taxonomies::migrate_all();
		self::assertSame( 0, $again['posts'], 'second run is a no-op' );
		self::assertCount( 2, wp_get_object_terms( $this->post_id, 'wiki_tag' ) );

		$terms = Intelligence_Wiki_Helpers::normalize_terms( array( 'post_tag' => array( 'news' ) ), true );
		self::assertSame( array( 'wiki_tag' => array( get_term_by( 'slug', 'news', 'wiki_tag' )->term_id ) ), $terms, 'legacy post_tag input resolves to wiki_tag' );
	}

	public function test_private_visibility_restricts_wiki_attachments_comments_and_authors(): void {
		$this->register_with_visibility( 'private' );
		$author_id = self::factory()->user->create( array( 'role' => 'author' ) );
		wp_update_post(
			array(
				'ID'          => $this->post_id,
				'post_author' => $author_id,
			)
		);
		$attachment_id = self::factory()->attachment->create(
			array(
				'post_parent'    => $this->post_id,
				'post_title'     => 'Vision scan',
				'post_mime_type' => 'image/jpeg',
				'post_excerpt'   => 'Vision scan caption',
			)
		);
		$comment_id    = self::factory()->comment->create(
			array(
				'comment_post_ID'  => $this->post_id,
				'comment_approved' => '1',
				'comment_content'  => 'Vision comment',
			)
		);
		Intelligence_Wiki_Private_Access::reset_cache();

		foreach ( array( 0, self::factory()->user->create( array( 'role' => 'subscriber' ) ) ) as $user_id ) {
			wp_set_current_user( $user_id );
			$role = $user_id ? 'subscriber' : 'anonymous';

			self::assertFalse( current_user_can( 'read_post', $this->post_id ), "{$role}: read_post follows the wiki read policy" );
			self::assertFalse( current_user_can( 'read_post', $attachment_id ), "{$role}: attachment read follows its wiki page" );

			$media = $this->rest_get( '/wp/v2/media?parent=' . $this->post_id );
			self::assertSame( array(), $media->get_data(), "{$role}: media list omits the attachment" );
			self::assertNotContains( $attachment_id, wp_list_pluck( (array) $this->rest_get( '/wp/v2/media' )->get_data(), 'id' ) );
			self::assertSame( 404, $this->rest_get( '/wp/v2/media/' . $attachment_id )->get_status(), "{$role}: single media read is refused" );
			self::assertFalse( is_post_embeddable( $attachment_id ), "{$role}: attachment is not oEmbed-able" );
			self::assertFalse( get_oembed_response_data( $attachment_id, 600 ) );
			self::assertStringNotContainsString( 'platform-vision', get_attachment_link( $attachment_id ) );

			$attachments = new WP_Query(
				array(
					'post_type'   => 'attachment',
					'post_status' => 'inherit',
				)
			);
			self::assertNotContains( $attachment_id, wp_list_pluck( $attachments->posts, 'ID' ), "{$role}: attachment queries omit the attachment" );

			self::assertNotContains( $comment_id, wp_list_pluck( (array) $this->rest_get( '/wp/v2/comments' )->get_data(), 'id' ), "{$role}: comment list omits the comment" );
			self::assertSame( 404, $this->rest_get( '/wp/v2/comments/' . $comment_id )->get_status(), "{$role}: single comment read is refused" );
			self::assertNotContains( (string) $comment_id, wp_list_pluck( get_comments( array( 'status' => 'approve' ) ), 'comment_ID' ), "{$role}: comment queries omit the comment" );

			$this->go_to( home_url( '/?feed=comments-rss2' ) );
			self::assertNotContains( (string) $comment_id, wp_list_pluck( (array) $GLOBALS['wp_query']->comments, 'comment_ID' ), "{$role}: comment feed omits the comment" );

			self::assertNotContains( $author_id, wp_list_pluck( (array) $this->rest_get( '/wp/v2/users' )->get_data(), 'id' ), "{$role}: wiki-only authors are not listed" );
			self::assertSame( '0', (string) count_user_posts( $author_id, 'wiki', true ), "{$role}: wiki posts are not counted" );
		}

		wp_set_current_user( self::factory()->user->create( array( 'role' => self::TEAM_ROLE ) ) );
		self::assertTrue( current_user_can( 'read_post', $attachment_id ), 'team member reads the attachment' );
		self::assertSame( 200, $this->rest_get( '/wp/v2/media/' . $attachment_id )->get_status() );
		self::assertSame( 200, $this->rest_get( '/wp/v2/comments/' . $comment_id )->get_status() );
		self::assertContains( $comment_id, wp_list_pluck( (array) $this->rest_get( '/wp/v2/comments' )->get_data(), 'id' ) );
		self::assertSame( '1', (string) count_user_posts( $author_id, 'wiki', true ) );

		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
		self::assertContains( $attachment_id, wp_list_pluck( (array) $this->rest_get( '/wp/v2/media?parent=' . $this->post_id )->get_data(), 'id' ), 'administrators keep the media library' );
		self::assertContains( $author_id, wp_list_pluck( (array) $this->rest_get( '/wp/v2/users?has_published_posts=wiki' )->get_data(), 'id' ) );
	}

	public function test_public_visibility_hides_unreadable_wiki_ancestors_from_readable_children(): void {
		$this->register_with_visibility( 'public' );
		Intelligence_Wiki_Provenance::upsert_source(
			$this->post_id,
			array(
				'provider'          => 'slack',
				'source_id'         => 'group-a:thread-1',
				'title'             => 'Thread',
				'source_visibility' => 'source-restricted',
			)
		);
		$child_id      = self::factory()->post->create(
			array(
				'post_type'    => 'wiki',
				'post_status'  => 'publish',
				'post_title'   => 'Overview',
				'post_name'    => 'overview',
				'post_parent'  => $this->post_id,
				'post_content' => 'Readable overview.',
			)
		);
		$attachment_id = self::factory()->attachment->create(
			array(
				'post_parent'    => $this->post_id,
				'post_title'     => 'Vision scan',
				'post_mime_type' => 'image/jpeg',
			)
		);
		Intelligence_Wiki_Private_Access::reset_cache();
		wp_set_current_user( 0 );

		self::assertStringNotContainsString( 'platform-vision', get_permalink( $child_id ), 'child permalink omits the unreadable ancestor' );
		self::assertSame( $child_id, url_to_postid( get_permalink( $child_id ) ), 'child permalink still resolves' );

		$request = new WP_REST_Request( 'GET', '/wp/v2/wiki/' . $child_id );
		$request->set_param( '_fields', 'id,parent,link' );
		$child = rest_do_request( $request )->get_data();
		self::assertSame( 0, $child['parent'], 'REST parent hides the unreadable ancestor' );
		self::assertStringNotContainsString( 'platform-vision', $child['link'] );

		self::assertSame( array(), $this->rest_get( '/wp/v2/wiki?parent=' . $this->post_id )->get_data(), 'parent arg ignores unreadable IDs' );
		self::assertSame( array(), $this->rest_get( '/wp/v2/wiki?parent=' . ( $this->post_id + 100000 ) )->get_data() );
		self::assertSame( array(), $this->rest_get( '/wp/v2/media?parent=' . $this->post_id )->get_data(), 'attachments of the unreadable ancestor are omitted' );
		self::assertSame( 404, $this->rest_get( '/wp/v2/media/' . $attachment_id )->get_status() );

		$this->go_to( get_permalink( $child_id ) );
		self::assertSame( $child_id, get_queried_object_id(), 'child stays readable' );
		self::assertNull( Intelligence_Wiki_Related_Access::hidden_ancestor_redirect_url(), 'query-string form does not redirect' );
		$this->go_to( home_url( '/wiki/platform-vision/overview/' ) );
		self::assertSame( get_permalink( $child_id ), Intelligence_Wiki_Related_Access::hidden_ancestor_redirect_url(), 'ancestor path redirects to the query-string form' );

		wp_set_current_user( self::factory()->user->create( array( 'role' => self::TEAM_ROLE ) ) );
		self::assertStringContainsString( 'platform-vision/overview', get_permalink( $child_id ), 'readers of the ancestor keep the hierarchical permalink' );
		$request = new WP_REST_Request( 'GET', '/wp/v2/wiki/' . $child_id );
		$request->set_param( '_fields', 'id,parent' );
		self::assertSame( $this->post_id, rest_do_request( $request )->get_data()['parent'] );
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
		$query   = (string) wp_parse_url( $route, PHP_URL_QUERY );
		$request = new WP_REST_Request( 'GET', (string) wp_parse_url( $route, PHP_URL_PATH ) );
		if ( '' !== $query ) {
			parse_str( $query, $params );
			$request->set_query_params( $params );
		}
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

	/**
	 * @return array<string,mixed>
	 */
	private function sitemap_taxonomies(): array {
		return wp_sitemaps_get_server()->registry->get_provider( 'taxonomies' )->get_object_subtypes();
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
