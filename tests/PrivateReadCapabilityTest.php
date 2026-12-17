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

		parent::tearDown();
	}

	public static function filtered_capability(): string {
		return 'site_knowledge_read';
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

	private function rest( string $method, string $route ): WP_REST_Response {
		$request = new WP_REST_Request( $method, $route );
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
