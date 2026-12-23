<?php
/**
 * WordPress permission matrix for private Intelligence reads.
 *
 * @package Intelligence\Tests
 */

use PHPUnit\Framework\TestCase;

final class PrivateReadCapabilityTest extends TestCase {

	private const SUBSCRIBER_ROLE = 'intelligence_test_subscriber';
	private const TEAM_ROLE       = 'intelligence_test_team';
	private const FILTERED_ROLE   = 'intelligence_test_filtered';

	/** @var int[] */
	private array $user_ids = array();

	/** @var int[] */
	private array $post_ids = array();

	private string $previous_visibility;
	private string $previous_blog_public;

	protected function setUp(): void {
		parent::setUp();

		$this->previous_visibility = (string) get_option( 'intelligence_wiki_visibility', 'public' );
		$this->previous_blog_public = (string) get_option( 'blog_public', '1' );

		remove_role( self::SUBSCRIBER_ROLE );
		remove_role( self::TEAM_ROLE );
		remove_role( self::FILTERED_ROLE );
		add_role( self::SUBSCRIBER_ROLE, 'Intelligence Test Subscriber', array( 'read' => true ) );
		add_role( self::TEAM_ROLE, 'Intelligence Test Team', array( 'read' => true, Intelligence_Capabilities::READ => true ) );
		add_role( self::FILTERED_ROLE, 'Intelligence Test Filtered', array( 'read' => true, 'site_knowledge_read' => true ) );

		update_option( 'intelligence_wiki_visibility', 'private' );
		update_option( 'blog_public', '1' );
	}

	protected function tearDown(): void {
		wp_set_current_user( 0 );
		remove_filter( 'intelligence_read_capability', array( self::class, 'filtered_capability' ) );
		remove_all_filters( 'intelligence_current_principal_metadata' );
		remove_filter( 'intelligence_wiki_roots', array( self::class, 'limited_brain' ) );
		remove_filter( 'intelligence_wiki_brains', array( self::class, 'limited_brain' ) );

		foreach ( $this->post_ids as $post_id ) {
			wp_delete_post( $post_id, true );
		}
		foreach ( $this->user_ids as $user_id ) {
			wp_delete_user( $user_id );
		}

		remove_role( self::SUBSCRIBER_ROLE );
		remove_role( self::TEAM_ROLE );
		remove_role( self::FILTERED_ROLE );
		update_option( 'intelligence_wiki_visibility', $this->previous_visibility );
		update_option( 'blog_public', $this->previous_blog_public );
		Intelligence_Wiki_Post_Type::register_post_type();

		parent::tearDown();
	}

	public static function filtered_capability(): string {
		return 'site_knowledge_read';
	}

	/** Registers the test root both as a wiki root and as a brain. */
	public static function limited_brain( array $definitions ): array {
		$definitions['limitedroot'] = array(
			'root'  => 'limitedroot',
			'agent' => 'limitedroot-wiki',
		);
		return $definitions;
	}

	/**
	 * A limited article opens for its readers, administrators, and author on
	 * every read path, and looks nonexistent to everyone else.
	 */
	public function test_limited_article_opens_only_for_its_readers_on_every_read_path(): void {
		add_filter( 'intelligence_wiki_roots', array( self::class, 'limited_brain' ) );
		add_filter( 'intelligence_wiki_brains', array( self::class, 'limited_brain' ) );

		$admin  = $this->create_user( 'administrator' );
		$author = $this->create_user( self::SUBSCRIBER_ROLE );
		$named  = $this->create_user( self::SUBSCRIBER_ROLE );
		$member = $this->create_user( self::FILTERED_ROLE );
		$reader = $this->create_user( self::SUBSCRIBER_ROLE );
		$team   = $this->create_user( self::TEAM_ROLE );
		$editor = $this->create_user( 'editor' );
		$closed = $this->create_user( self::SUBSCRIBER_ROLE );
		foreach ( array( $author, $named, $member, $reader ) as $user_id ) {
			get_user_by( 'id', $user_id )->add_cap( Intelligence_Capabilities::READ_WIKI );
		}
		$readers = array(
			'users' => array( $named, $closed ),
			'roles' => array( self::FILTERED_ROLE ),
		);

		wp_set_current_user( $admin );
		$root = $this->create_article( 'publish' );
		wp_update_post(
			array(
				'ID'        => $root,
				'post_name' => 'limitedroot',
			)
		);

		// Unknown readers are refused by name and nothing is written.
		$before  = (int) wp_count_posts( 'wiki' )->publish;
		$article = array(
			'title'   => 'Zanzibar',
			'content' => 'Zanzibar body.',
			'parent'  => 'limitedroot',
			'status'  => 'publish',
		);
		$unknown = array(
			'users' => array( $named, 99999999 ),
			'roles' => array( 'no-such-role' ),
		);
		$refused = $this->run_ability( 'wiki-create', $article + array( 'readers' => $unknown ) );
		self::assertFalse( $refused['success'] );
		self::assertStringContainsString( '99999999', $refused['message'] );
		self::assertStringContainsString( 'no-such-role', $refused['message'] );
		$refused = $this->rest(
			'POST',
			'/wp/v2/wiki',
			array(
				'status'  => 'publish',
				'readers' => $unknown,
			)
		);
		self::assertSame( array( 400, 'intelligence_wiki_invalid_readers' ), array( $refused->get_status(), $refused->get_data()['code'] ) );
		self::assertSame( $before, (int) wp_count_posts( 'wiki' )->publish );

		$created = $this->run_ability( 'wiki-create', $article + array( 'readers' => $readers ) );
		self::assertTrue( $created['success'], (string) wp_json_encode( $created ) );
		self::assertSame( $readers, $created['article']['readers'] );
		$limited          = (int) $created['article']['id'];
		$this->post_ids[] = $limited;
		wp_update_post(
			array(
				'ID'           => $limited,
				'post_author'  => $author,
				'post_name'    => 'quarterly-plan',
				'post_content' => 'Zanzibar launched, body revised.',
			)
		);
		update_post_meta( $limited, '_datamachine_source_url', 'https://example.com/launch' );
		self::assertNotEmpty( wp_get_post_revisions( $limited ) );

		$linker = $this->create_article( 'publish' );
		wp_update_post(
			array(
				'ID'           => $linker,
				'post_parent'  => $root,
				'post_content' => 'See [[quarterly-plan|the plan]].',
			)
		);
		$child = $this->create_article( 'publish' );
		wp_update_post(
			array(
				'ID'          => $child,
				'post_parent' => $limited,
			)
		);
		$attachment       = (int) wp_insert_attachment(
			array(
				'post_title'     => 'Zanzibar map',
				'post_mime_type' => 'image/png',
				'post_status'    => 'inherit',
			),
			'zanzibar.png',
			$limited
		);
		$this->post_ids[] = $attachment;
		$comment          = (int) wp_insert_comment(
			array(
				'comment_post_ID'  => $limited,
				'comment_content'  => 'Zanzibar comment',
				'comment_approved' => 1,
			)
		);

		$other = Intelligence_Wiki_Graph_Store::upsert_entity(
			'limitedroot',
			array(
				'canonical_id' => 'open-thing',
				'label'        => 'Open thing',
				'page_id'      => $root,
			)
		);
		$fact  = Intelligence_Wiki_Graph_Store::upsert_entity(
			'limitedroot',
			array(
				'canonical_id' => 'zanzibar',
				'label'        => 'Zanzibar',
				'page_id'      => $limited,
			)
		);
		self::assertTrue( $other['success'] && $fact['success'], (string) wp_json_encode( array( $other, $fact ) ) );
		$relation = Intelligence_Wiki_Graph_Store::upsert_relation(
			'limitedroot',
			array(
				'subject'     => 'open-thing',
				'predicate'   => 'related_to',
				'object'      => 'Zanzibar',
				'object_kind' => 'literal',
				'page_id'     => $limited,
				'evidence'    => 'Zanzibar evidence',
				'confidence'  => 0.9,
			)
		);
		self::assertTrue( $relation['success'], (string) wp_json_encode( $relation ) );
		$this->run_ability(
			'wiki-timeline',
			array(
				'root'        => 'limitedroot',
				'materialize' => true,
			)
		);
		$restore_backlinks = $this->stub_backlinks( $limited );

		try {
			foreach ( array( 'private', 'public' ) as $visibility ) {
				update_option( 'intelligence_wiki_visibility', $visibility );
				Intelligence_Wiki_Post_Type::register_post_type();

				foreach ( compact( 'admin', 'author', 'named', 'member' ) as $who => $user_id ) {
					wp_set_current_user( $user_id );
					foreach ( $this->limited_article_surfaces( $limited, $linker, $attachment, $comment, $visibility ) as $surface => $output ) {
						self::assertStringContainsString( 'Zanzibar', $output, "{$visibility}: {$who} reads the article on {$surface}" );
					}
				}

				$outsiders = compact( 'reader', 'team', 'editor' ) + ( 'public' === $visibility ? array( 'anonymous' => 0 ) : array() );
				foreach ( $outsiders as $who => $user_id ) {
					wp_set_current_user( $user_id );
					foreach ( $this->limited_article_surfaces( $limited, $linker, $attachment, $comment, $visibility ) as $surface => $output ) {
						self::assertStringNotContainsString( 'Zanzibar', $output, "{$visibility}: {$who} cannot read the article on {$surface}" );
						self::assertStringNotContainsString( '"id":' . $limited, $output, "{$visibility}: {$who} does not learn the ID on {$surface}" );
					}
					$this->assert_looks_nonexistent( $limited, "{$visibility}: {$who}" );

					// Totals leave the article out.
					self::assertSame( 0, (int) $this->rest( 'GET', '/wp/v2/wiki', array( 'search' => 'Zanzibar' ) )->get_headers()['X-WP-Total'] );
					self::assertSame( 0, $this->run_ability( 'wiki-search', array( 'query' => 'Zanzibar' ) )['count'] );
					self::assertSame( $before + 2, (int) wp_count_posts( 'wiki' )->publish );
					// A page below it stays readable without naming it.
					$below = $this->rest( 'GET', '/wp/v2/wiki/' . $child );
					self::assertSame( array( 200, 0 ), array( $below->get_status(), $below->get_data()['parent'] ) );
					self::assertStringNotContainsString( 'quarterly-plan', (string) wp_json_encode( array( $below->get_data(), $this->run_ability( 'wiki-read', array( 'slug' => (string) $child ) ) ) ) );
				}
			}

			// Being listed does not open a private wiki that is closed to the person.
			update_option( 'intelligence_wiki_visibility', 'private' );
			Intelligence_Wiki_Post_Type::register_post_type();
			wp_set_current_user( $closed );
			self::assertFalse( Intelligence_Wiki_Related_Access::can_read_wiki_post( $limited ) );
			self::assertSame( 403, $this->rest( 'GET', '/wp/v2/wiki/' . $limited )->get_status() );
			self::assertInstanceOf( WP_Error::class, $this->run_ability( 'wiki-read', array( 'slug' => (string) $limited ) ) );
		} finally {
			$restore_backlinks();
		}

		// Only people who may edit the article see the list.
		wp_set_current_user( $named );
		self::assertArrayNotHasKey( 'readers', $this->run_ability( 'wiki-read', array( 'slug' => (string) $limited ) )['article'] );
		self::assertArrayNotHasKey( 'readers', $this->rest( 'GET', '/wp/v2/wiki/' . $limited )->get_data() );
		wp_set_current_user( $admin );
		self::assertSame( $readers, $this->run_ability( 'wiki-read', array( 'slug' => (string) $limited ) )['article']['readers'] );
		self::assertSame( $readers, $this->rest( 'GET', '/wp/v2/wiki/' . $limited, array( 'context' => 'edit' ) )->get_data()['readers'] );
		self::assertCount( 1, array_unique( array_column( $this->rest( 'GET', '/wp/v2/wiki/' . $limited . '/revisions' )->get_data(), 'parent' ) ) );

		// An unlisted editor cannot widen it, nor can an administrator's bot acting for a person who cannot read it.
		$open = array(
			'users' => array(),
			'roles' => array(),
		);
		$as   = array(
			'editor' => $editor,
			'bot'    => $admin,
		);
		foreach ( $as as $who => $user_id ) {
			wp_set_current_user( $user_id );
			if ( 'bot' === $who ) {
				add_filter(
					'intelligence_current_principal_metadata',
					static fn(): array => array(
						'type' => 'wp-user',
						'id'   => (string) $editor,
					)
				);
			}
			$update = $this->run_ability(
				'wiki-update',
				array(
					'slug'    => (string) $limited,
					'readers' => $open,
				)
			);
			self::assertFalse( $update['success'], "{$who} cannot update the article" );
			self::assertSame( 404, $this->rest( 'POST', '/wp/v2/wiki/' . $limited, array( 'readers' => $open ) )->get_status(), "{$who} cannot update the article over REST" );
			self::assertSame( $readers, Intelligence_Wiki_Public_Read_Policy::get_readers( $limited ) );
		}
		remove_all_filters( 'intelligence_current_principal_metadata' );

		// A removed role or user loses access on the next read.
		wp_set_current_user( $member );
		self::assertTrue( $this->run_ability( 'wiki-read', array( 'slug' => (string) $limited ) )['success'] );
		get_user_by( 'id', $member )->set_role( self::SUBSCRIBER_ROLE );
		get_user_by( 'id', $member )->add_cap( Intelligence_Capabilities::READ_WIKI );
		wp_set_current_user( 0 );
		wp_set_current_user( $member );
		self::assertFalse( $this->run_ability( 'wiki-read', array( 'slug' => (string) $limited ) )['success'] );

		wp_set_current_user( $admin );
		self::assertSame( 200, $this->rest( 'POST', '/wp/v2/wiki/' . $limited, array( 'readers' => array( 'roles' => array( self::TEAM_ROLE ) ) ) )->get_status() );
		wp_set_current_user( $named );
		self::assertFalse( $this->run_ability( 'wiki-read', array( 'slug' => (string) $limited ) )['success'] );

		// Emptying the list returns the article to everyone who may read the wiki.
		wp_set_current_user( $admin );
		self::assertTrue(
			$this->run_ability(
				'wiki-update',
				array(
					'slug'    => (string) $limited,
					'readers' => $open,
				)
			)['success']
		);
		wp_set_current_user( $reader );
		self::assertTrue( $this->run_ability( 'wiki-read', array( 'slug' => (string) $limited ) )['success'] );
	}

	/** @return array<string,string> What the current user receives on each read path. */
	private function limited_article_surfaces( int $limited, int $linker, int $attachment, int $comment, string $visibility ): array {
		$root = array( 'root' => 'limitedroot' );
		$json = static fn( $value ): string => (string) wp_json_encode( $value );
		$out  = array(
			'read'             => $json( $this->run_ability( 'wiki-read', array( 'slug' => 'limitedroot/quarterly-plan' ) ) ),
			'search'           => $json( $this->run_ability( 'wiki-search', array( 'query' => 'Zanzibar' ) )['results'] ),
			'list'             => $json( $this->run_ability( 'wiki-list', array( 'limit' => 100 ) ) ),
			'tree'             => $json( $this->run_ability( 'wiki-tree', array() ) ),
			'timeline'         => $json( $this->run_ability( 'wiki-timeline', $root + array( 'group' => 'day' ) ) ),
			'chronology'       => $json(
				$this->run_ability(
					'wiki-chronology',
					array(
						'mode'   => 'updated',
						'parent' => 'limitedroot',
					)
				)
			),
			'brain retrieve'   => $json( $this->run_ability( 'wiki-brain-retrieve', $root + array( 'query' => 'body revised' ) ) ),
			'recent signals'   => $json( $this->run_ability( 'wiki-brain-recent-signals', $root + array( 'since' => gmdate( 'Y-m-d', time() - DAY_IN_SECONDS ) ) ) ),
			'graph entities'   => $json( $this->run_ability( 'wiki-graph-search-entities', $root + array( 'query' => 'zan' ) ) ),
			'graph relations'  => $json( $this->run_ability( 'wiki-graph-related-entities', $root + array( 'entity' => 'open-thing' ) ) ),
			'visual graph'     => $json( Intelligence_Wiki_Graph_Store::visual_graph( 'limitedroot' ) ),
			'REST item'        => $json( $this->rest( 'GET', '/wp/v2/wiki/' . $limited )->get_data() ),
			'REST collection'  => $json( $this->rest( 'GET', '/wp/v2/wiki', array( 'per_page' => 100 ) )->get_data() ),
			'REST media'       => $json( $this->rest( 'GET', '/wp/v2/media/' . $attachment )->get_data() ),
			'REST comment'     => $json( $this->rest( 'GET', '/wp/v2/comments/' . $comment )->get_data() ),
			'REST comments'    => $json( $this->rest( 'GET', '/wp/v2/comments', array( 'post' => $limited ) )->get_data() ),
			'export'           => implode( "\n", intelligence_collect_wiki_export_files_for_root( 'limitedroot' ) ),
			'federated search' => $json( Intelligence_Search_Local::wiki( 'Zanzibar' ) ),
			'front-end page'   => $this->visit(
				add_query_arg(
					array(
						'p'         => $limited,
						'post_type' => 'wiki',
					),
					home_url( '/' )
				)
			),
			'feed'             => $this->visit(
				add_query_arg(
					array(
						'post_type' => 'wiki',
						'feed'      => 'rss2',
					),
					home_url( '/' )
				)
			),
			'suppressed query' => $json(
				wp_list_pluck(
					get_posts(
						array(
							'post_type'   => 'wiki',
							'numberposts' => -1,
						)
					),
					'post_title'
				)
			),
			'template tree'    => Intelligence_Wiki_Template::render_tree( array( 'mode' => 'full' ) ),
		);

		$this->visit(
			add_query_arg(
				array(
					'p'         => $linker,
					'post_type' => 'wiki',
				),
				home_url( '/' )
			)
		);
		$GLOBALS['post']  = get_post( $linker ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Blocks render for the current post.
		$out['backlinks'] = Intelligence_Wiki_Template::render_backlinks();
		$this->visit(
			add_query_arg(
				array(
					'p'         => (int) get_post( $linker )->post_parent,
					'post_type' => 'wiki',
				),
				home_url( '/' )
			)
		);
		$GLOBALS['post'] = get_post( get_post( $linker )->post_parent ); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Blocks render for the current post.
		$out['children'] = Intelligence_Wiki_Template::render_children();
		if ( 'public' === $visibility ) {
			$embed          = get_oembed_response_data( $limited, 600 );
			$out['embed']   = $embed ? $json( $embed['title'] ) : '';
			$sitemap        = wp_sitemaps_get_server()->registry->get_provider( 'posts' )->get_url_list( 1, 'wiki' );
			$out['sitemap'] = in_array( get_permalink( $limited ), array_column( $sitemap, 'loc' ), true ) ? 'Zanzibar' : '';
		}

		return $out;
	}

	/** Refusals must match the answers for an article that was never written. */
	private function assert_looks_nonexistent( int $limited, string $profile ): void {
		$missing = 88888888;
		$answers = function ( int $id, string $slug ) use ( $limited, $missing ): array {
			$out = array(
				$this->run_ability( 'wiki-read', array( 'slug' => (string) $id ) ),
				$this->run_ability( 'wiki-read', array( 'slug' => 'limitedroot/' . $slug ) ),
				$this->run_ability( 'wiki-chronology', array( 'parent' => (string) $id ) ),
			);
			if ( current_user_can( 'edit_pages' ) ) {
				$out[] = $this->run_ability(
					'wiki-update',
					array(
						'slug'  => (string) $id,
						'title' => 'x',
					)
				);
				$out[] = $this->run_ability(
					'wiki-create',
					array(
						'title'   => 'x',
						'content' => 'x',
						'parent'  => (string) $id,
					)
				);
			}
			$requests = array(
				array( 'GET', "/wp/v2/wiki/{$id}", array() ),
				array( 'GET', "/wp/v2/wiki/{$id}", array( 'context' => 'edit' ) ),
				array( 'GET', "/wp/v2/wiki/{$id}/revisions", array() ),
				array( 'GET', "/wp/v2/wiki/{$id}/autosaves", array() ),
				array( 'POST', "/wp/v2/wiki/{$id}", array() ),
				array( 'DELETE', "/wp/v2/wiki/{$id}", array() ),
				array( 'GET', '/wp/v2/comments', array( 'post' => $id ) ),
				array( 'GET', '/wp/v2/wiki-tags', array( 'post' => $id ) ),
				array( 'GET', "/intelligence/v1/wiki/{$id}", array() ),
				array( 'POST', "/intelligence/v1/wiki/{$id}", array( 'title' => 'x' ) ),
				array( 'DELETE', "/intelligence/v1/wiki/{$id}", array() ),
			);
			foreach ( $requests as $request ) {
				$response = $this->rest( ...$request );
				$out[]    = array( $response->get_status(), $response->get_data() );
			}
			foreach ( array(
				array( 'p' => $id ),
				array( 'wiki' => 'limitedroot/' . $slug ),
				array(
					'p'     => $id,
					'embed' => 1,
				),
			) as $vars ) {
				$out[] = $this->visit( add_query_arg( $vars + array( 'post_type' => 'wiki' ), home_url( '/' ) ) );
				$out[] = array( is_404(), is_singular(), get_queried_object_id() );
			}
			return json_decode( str_replace( array( (string) $limited, 'quarterly-plan' ), array( (string) $missing, 'never-written' ), (string) wp_json_encode( $out ) ), true );
		};

		self::assertSame( $answers( $missing, 'never-written' ), $answers( $limited, 'quarterly-plan' ), "{$profile} gets the not-found answers" );
	}

	/** Run a front-end request and return the titles it delivers. */
	private function visit( string $url ): string {
		$GLOBALS['wp_the_query'] = new WP_Query(); // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Front-end request.
		$GLOBALS['wp_query']     = $GLOBALS['wp_the_query']; // phpcs:ignore WordPress.WP.GlobalVariablesOverride.Prohibited -- Front-end request.
		wp_parse_str( (string) wp_parse_url( $url, PHP_URL_QUERY ), $vars );
		$GLOBALS['wp_the_query']->query( $vars );
		$GLOBALS['wp']->handle_404();
		Intelligence_Wiki_Private_Access::handle_request();
		return implode( "\n", wp_list_pluck( $GLOBALS['wp_query']->posts, 'post_title' ) );
	}

	/** Answer Data Machine's backlink lookup with the limited article. */
	private function stub_backlinks( int $source_id ): callable {
		$property  = new ReflectionProperty( WP_Abilities_Registry::class, 'registered_abilities' );
		$registry  = WP_Abilities_Registry::get_instance();
		$original  = $property->getValue( $registry );
		$backlinks = array(
			array(
				'source_id'  => $source_id,
				'title'      => 'Zanzibar',
				'permalink'  => home_url( '/' ),
				'link_count' => 1,
			),
		);
		$stub      = new WP_Ability(
			'datamachine/get-backlinks',
			array(
				'label'               => 'Backlinks',
				'description'         => 'Backlinks.',
				'category'            => 'intelligence-wiki',
				'input_schema'        => array( 'type' => 'object' ),
				'output_schema'       => array( 'type' => 'object' ),
				'execute_callback'    => static fn(): array => array(
					'success'   => true,
					'backlinks' => $backlinks,
				),
				'permission_callback' => '__return_true',
			)
		);
		$property->setValue( $registry, array_merge( $original, array( 'datamachine/get-backlinks' => $stub ) ) );

		return static fn() => $property->setValue( $registry, $original );
	}

	public function test_private_read_matrix(): void {
		wp_set_current_user( 0 );
		$this->assert_private_access( false, 'anonymous' );

		wp_set_current_user( $this->create_user( self::SUBSCRIBER_ROLE ) );
		$this->assert_private_access( false, 'subscriber' );

		wp_set_current_user( $this->create_user( self::TEAM_ROLE ) );
		$this->assert_private_access( true, 'team' );

		wp_set_current_user( $this->create_user( 'editor' ) );
		$this->assert_private_access( true, 'editor' );

		wp_set_current_user( $this->create_user( 'administrator' ) );
		$this->assert_private_access( true, 'administrator' );
	}

	public function test_wiki_reader_reads_published_articles_and_nothing_else(): void {
		$published  = $this->create_article( 'publish' );
		$restricted = $this->create_article( 'publish' );
		$protected  = $this->create_article( 'publish', 'secret' );
		$hidden     = array(
			$this->create_article( 'draft' ),
			$this->create_article( 'private' ),
			$protected,
			$restricted,
		);
		Intelligence_Wiki_Provenance::upsert_source(
			$restricted,
			array(
				'provider'          => 'slack',
				'source_id'         => 'group-a:thread-1',
				'title'             => 'Thread',
				'source_visibility' => 'source-restricted',
			)
		);

		$user_id = $this->create_user( 'subscriber' );
		wp_set_current_user( $user_id );
		$this->assert_private_access( false, 'subscriber' );
		self::assertInstanceOf( WP_Error::class, $this->run_ability( 'wiki-read', array( 'slug' => (string) $published ) ) );
		self::assertContains( $this->rest( 'GET', '/wp/v2/wiki' )->get_status(), array( 401, 403 ) );

		wp_get_current_user()->add_cap( Intelligence_Capabilities::READ_WIKI );
		self::assertTrue( Intelligence_Capabilities::can_read_wiki() );
		self::assertTrue( Intelligence_Wiki_Public_Read_Policy::can_view_wiki() );
		$this->assert_full_read_surfaces( false, 'wiki reader' );

		$read = $this->run_ability( 'wiki-read', array( 'slug' => (string) $published ) );
		self::assertSame( $published, $read['article']['id'] ?? 0 );
		self::assertSame( 200, $this->rest( 'GET', '/wp/v2/wiki/' . $published )->get_status() );

		$search = $this->run_ability( 'wiki-search', array( 'query' => 'quokkafacts', 'status' => 'any' ) );
		$list   = $this->run_ability( 'wiki-list', array( 'limit' => 100, 'status' => 'any' ) );
		$listed = array(
			'wiki-search' => $search['results'],
			'wiki-list'   => $list['results'],
			'/wp/v2/wiki' => $this->rest( 'GET', '/wp/v2/wiki' )->get_data(),
		);
		foreach ( $listed as $surface => $items ) {
			$ids = array_column( $items, 'id' );
			self::assertContains( $published, $ids, "{$surface} lists the published article" );
			// Core REST lists password-protected posts; their content is checked below.
			$expected_hidden = '/wp/v2/wiki' === $surface ? array_diff( $hidden, array( $protected ) ) : $hidden;
			self::assertSame( array(), array_values( array_intersect( $expected_hidden, $ids ) ), "{$surface} leaves out unreadable articles" );
		}
		foreach ( $hidden as $post_id ) {
			$denied = $this->run_ability( 'wiki-read', array( 'slug' => (string) $post_id ) );
			self::assertFalse( $denied['success'], "wiki-read withholds {$post_id}" );
		}
		self::assertNotSame( 200, $this->rest( 'GET', '/wp/v2/wiki/' . $restricted )->get_status() );
		self::assertStringNotContainsString( 'All about', (string) wp_json_encode( $this->rest( 'GET', '/wp/v2/wiki/' . $protected )->get_data() ) );

		$this->assert_abilities( true, array( 'wiki-tree', 'wiki-timeline', 'wiki-chronology', 'wiki-brain-retrieve', 'wiki-brain-recent-signals', 'wiki-graph-search-entities', 'wiki-graph-related-entities' ), 'wiki reader' );
		$this->assert_abilities( false, array( 'wiki-brain-list', 'corpus-retrieve', 'explain', 'wiki-create', 'wiki-update', 'wiki-delete' ), 'wiki reader' );
		self::assertSame( 403, $this->rest( 'POST', '/wp/v2/wiki' )->get_status() );
		self::assertSame( 403, $this->rest( 'POST', '/wp/v2/wiki/' . $published )->get_status() );
	}

	public function test_public_wiki_stays_anonymous_without_exposing_private_surfaces(): void {
		update_option( 'intelligence_wiki_visibility', 'public' );
		wp_set_current_user( 0 );

		self::assertTrue( Intelligence_Wiki_Public_Read_Policy::can_read_public_wiki_data() );
		self::assertTrue( Intelligence_Wiki_Public_Read_Policy::can_read_public_wiki_graph() );
		self::assertTrue( Intelligence_Corpus_Governance::can_query( 'wiki' ) );
		self::assertFalse( Intelligence_Frontend_Contracts::can_view_private_surface() );
	}

	public function test_read_capability_name_is_filterable(): void {
		add_filter( 'intelligence_read_capability', array( self::class, 'filtered_capability' ) );
		wp_set_current_user( $this->create_user( self::FILTERED_ROLE ) );

		self::assertSame( 'site_knowledge_read', Intelligence_Capabilities::read_capability() );
		$this->assert_private_access( true, 'filtered role' );
		self::assertSame( 'site_knowledge_read', Intelligence_Frontend_Contracts::contract()['permissions']['view_capability'] );
		foreach ( Intelligence_Frontend_Contracts::contract()['surfaces'] as $surface ) {
			self::assertSame( 'site_knowledge_read', $surface['required_capability'] );
		}
		$corpora = Intelligence_Corpus_Governance::register_wiki_corpus( array() );
		self::assertSame( 'site_knowledge_read', $corpora['wiki']['read_capability'] );
	}

	private function create_article( string $status, string $password = '' ): int {
		$post_id = wp_insert_post(
			array(
				'post_type'     => 'wiki',
				'post_status'   => $status,
				'post_password' => $password,
				'post_title'    => uniqid( 'Quokkafacts ' ),
				'post_content'  => 'All about quokkafacts.',
			)
		);

		self::assertGreaterThan( 0, $post_id );
		$this->post_ids[] = $post_id;
		return $post_id;
	}

	/** @return mixed */
	private function run_ability( string $name, array $input ) {
		return wp_get_ability( 'intelligence/' . $name )->execute( $input );
	}

	private function rest( string $method, string $route, array $params = array() ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
		foreach ( $params as $key => $value ) {
			$request->set_param( $key, $value );
		}
		if ( 'POST' === $method ) {
			$request->set_param( 'title', 'Changed' );
		}
		return rest_do_request( $request );
	}

	private function create_user( string $role ): int {
		$user_id = wp_insert_user(
			array(
				'user_login' => uniqid( 'intelligence-test-', true ),
				'user_pass'  => wp_generate_password( 24 ),
				'user_email' => uniqid( 'intelligence-test-', true ) . '@example.test',
				'role'       => $role,
			)
		);

		self::assertIsInt( $user_id );
		$this->user_ids[] = $user_id;
		return $user_id;
	}

	private function assert_private_access( bool $expected, string $profile ): void {
		$this->assert_full_read_surfaces( $expected, $profile );
		self::assertSame( $expected, Intelligence_Wiki_Public_Read_Policy::can_read_public_wiki_data(), "{$profile} private wiki permission" );
		self::assertSame( $expected, Intelligence_Wiki_Public_Read_Policy::can_read_public_wiki_graph(), "{$profile} private graph permission" );
		self::assertSame( $expected, Intelligence_Corpus_Governance::can_query( 'wiki' ), "{$profile} private corpus permission" );
	}

	/** Surfaces that need the full read capability, which a wiki reader lacks. */
	private function assert_full_read_surfaces( bool $expected, string $profile ): void {
		$callbacks = array(
			'frontend' => array( Intelligence_Frontend_Contracts::class, 'can_view_private_surface' ),
			'rest'     => array( Intelligence_Rest_Controller::class, 'can_read' ),
			'wiki'     => array( Intelligence_Rest_Wiki_Controller::class, 'can_read' ),
			'memory'   => array( Intelligence_Rest_Memory_Controller::class, 'can_read' ),
			'sources'  => array( Intelligence_Rest_Sources_Controller::class, 'can_read' ),
			'corpus'   => array( Intelligence_Rest_Corpus_Controller::class, 'can_read' ),
			'youtube'  => array( Intelligence_Rest_YouTube_Controller::class, 'can_read' ),
		);

		foreach ( $callbacks as $surface => $callback ) {
			self::assertSame( $expected, call_user_func( $callback ), "{$profile} permission on {$surface}" );
		}

		self::assertSame( $expected, Intelligence_Wiki_Public_Read_Policy::can_read_non_public_statuses(), "{$profile} non-public wiki status permission" );

		$this->assert_abilities( $expected, array( 'read', 'search', 'patterns', 'youtube', 'corpus-list', 'corpus-get' ), $profile );
	}

	/** Exercise registered permissions rather than matching callback source text. */
	private function assert_abilities( bool $expected, array $names, string $profile ): void {
		foreach ( $names as $name ) {
			$ability = wp_get_ability( 'intelligence/' . $name );
			self::assertInstanceOf( WP_Ability::class, $ability );
			self::assertSame( $expected, true === $ability->check_permissions(), "{$profile} permission on {$name}" );
		}
	}
}
