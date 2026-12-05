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

		self::assertSame( $expected, Intelligence_Wiki_Public_Read_Policy::can_read_public_wiki_data(), "{$profile} private wiki permission" );
		self::assertSame( $expected, Intelligence_Wiki_Public_Read_Policy::can_read_public_wiki_graph(), "{$profile} private graph permission" );
		self::assertSame( $expected, Intelligence_Wiki_Public_Read_Policy::can_read_non_public_statuses(), "{$profile} non-public wiki status permission" );
		self::assertSame( $expected, Intelligence_Corpus_Governance::can_query( 'wiki' ), "{$profile} private corpus permission" );

		// Exercise registered permissions rather than matching callback source text.
		foreach ( array( 'read', 'search', 'patterns', 'youtube', 'corpus-list', 'corpus-get' ) as $name ) {
			$ability = wp_get_ability( 'intelligence/' . $name );
			self::assertInstanceOf( WP_Ability::class, $ability );
			self::assertSame( $expected, true === $ability->check_permissions(), "{$profile} permission on {$name}" );
		}
	}
}
