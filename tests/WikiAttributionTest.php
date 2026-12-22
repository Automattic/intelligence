<?php
/**
 * WordPress runtime coverage for wiki change attribution.
 *
 * Uses real posts, revisions, and Agents API principals.
 *
 * @package Intelligence\Tests
 */

class WikiAttributionTest extends WP_UnitTestCase {

	/**
	 * Bot the host authenticated for the current request, or empty for none.
	 */
	private string $bot = '';

	private int $ada;

	private int $grace;

	public function set_up(): void {
		parent::set_up();

		if ( ! class_exists( 'WP_Agent_Access' ) ) {
			self::markTestSkipped( 'Agents API is not available.' );
		}
		if ( ! did_action( 'wp_abilities_api_init' ) ) {
			WP_Abilities_Registry::get_instance();
		}

		// The WordPress test case drops registered meta after every test.
		Intelligence_Wiki_Attribution::register_meta();

		$this->bot   = '';
		$this->ada   = self::factory()->user->create( array( 'role' => 'administrator', 'user_login' => 'ada.login', 'display_name' => 'Ada' ) );
		$this->grace = self::factory()->user->create( array( 'role' => 'administrator', 'user_login' => 'grace.login', 'display_name' => 'grace.login' ) );
		wp_set_current_user( $this->ada );

		add_filter(
			'agents_api_execution_principal',
			fn( $principal ) => '' === $this->bot ? $principal : $this->principal( $this->bot )
		);
	}

	public function test_history_credits_each_bot_and_person(): void {
		WP_Agents_Registry::get_instance()->register( 'bot-a', array( 'label' => 'Research Bot' ) );
		$this->bot = 'bot-a';
		// The scope input names another bot; it is not proof of identity.
		$written = $this->run_ability( Intelligence_Wiki_Create_Ability::NAME, array( 'title' => 'Shared page', 'content' => 'One', 'agent_slug' => 'bot-z' ) );
		$id      = (int) $written['article']['id'];
		WP_Agents_Registry::get_instance()->unregister( 'bot-a' );
		self::assertSame( array( 'slug' => 'bot-a', 'label' => 'Research Bot' ), $this->read( $id )['last_editor']['bot'] );
		self::assertSame( array( 'Ada/bot-a' ), $this->credits( $id ), 'an unedited article still has a history entry' );

		$this->bot = 'bot-b';
		$this->run_ability( Intelligence_Wiki_Patch_Ability::NAME, array( 'slug' => (string) $id, 'find' => 'One', 'replace' => 'Two' ) );

		// A person saves in the editor: no ability involved.
		$this->bot = '';
		wp_set_current_user( $this->grace );
		wp_update_post( array( 'ID' => $id, 'post_content' => 'Three' ) );

		self::assertSame( array( 'grace.login/-', 'Ada/bot-b', 'Ada/bot-a' ), $this->credits( $id ) );
		self::assertArrayNotHasKey( 'bot', $this->read( $id )['last_editor'] );
		self::assertSame( 'One', get_post( $this->read( $id )['history'][2]['revision_id'] )->post_content );

		$listed = wp_list_pluck( Intelligence_Wiki_List_Ability::execute( array() )['results'], 'last_editor', 'id' );
		self::assertSame( $this->grace, $listed[ $id ]['person']['id'] );

		// Restoring bot B's version is this person's change, not the bot's.
		wp_restore_post_revision( $this->read( $id )['history'][1]['revision_id'] );
		self::assertSame( '', get_post_meta( $id, Intelligence_Wiki_Attribution::META_BOT, true ) );
		self::assertSame( 'grace.login/-', $this->credits( $id )[0] );
	}

	public function test_a_move_by_someone_else_is_credited_without_a_content_change(): void {
		$id = self::factory()->post->create( array( 'post_type' => 'wiki', 'post_author' => $this->ada ) );

		wp_set_current_user( $this->grace );
		wp_update_post( array( 'ID' => $id, 'menu_order' => 3 ) );
		wp_update_post( array( 'ID' => $id, 'menu_order' => 4 ) );

		self::assertSame( array( 'grace.login/-', 'Ada/-' ), $this->credits( $id ) );
	}

	public function test_publishing_a_scheduled_article_is_not_an_edit(): void {
		$this->bot = 'bot-a';
		$id        = self::factory()->post->create(
			array(
				'post_type'   => 'wiki',
				'post_author' => $this->ada,
				'post_status' => 'future',
				'post_date'   => gmdate( 'Y-m-d H:i:s', time() + DAY_IN_SECONDS ),
			)
		);

		$this->bot = '';
		wp_set_current_user( 0 );
		wp_publish_post( $id );
		wp_set_current_user( $this->grace );
		self::assertSame( array( 'Ada/bot-a' ), $this->credits( $id ) );

		wp_update_post( array( 'ID' => $id, 'post_content' => 'Edited' ) );
		self::assertSame( array( 'grace.login/-', 'Ada/bot-a' ), $this->credits( $id ) );
	}

	public function test_active_model_dispatch_names_the_bot(): void {
		$dispatcher = 'AgentsAPI\AI\Abilities\WP_Agent_Ability_Dispatcher';
		if ( ! is_callable( array( $dispatcher, 'current_model_principal' ) ) ) {
			self::markTestSkipped( 'This Agents API version has no model principal.' );
		}

		$this->bot = 'bot-outer';
		$created   = $dispatcher::dispatch_for_model(
			Intelligence_Wiki_Create_Ability::NAME,
			array( 'title' => 'Dispatched', 'content' => 'Body' ),
			$dispatcher::CALLER_TOOL_EXECUTOR,
			'bot-claimed',
			$this->principal( 'bot-model' )
		);

		self::assertSame( array( 'Ada/bot-model' ), $this->credits( (int) $created['article']['id'] ) );
	}

	public function test_bot_meta_cannot_be_written_by_callers(): void {
		$claim = array( 'slug' => 'bot-z', 'label' => 'Z' );
		$id    = wp_insert_post(
			array(
				'post_type'   => 'wiki',
				'post_title'  => 'Claimed',
				'post_status' => 'publish',
				'meta_input'  => array( Intelligence_Wiki_Attribution::META_BOT => $claim ),
			)
		);

		$request = new WP_REST_Request( 'POST', "/wp/v2/wiki/{$id}" );
		$request->set_param( '_fields', 'id,meta' );
		$request->set_param( 'content', 'Via REST' );
		$request->set_param( 'meta', array( Intelligence_Wiki_Attribution::META_BOT => $claim ) );
		$response = rest_get_server()->dispatch( $request );

		self::assertSame( 200, $response->get_status() );
		self::assertArrayNotHasKey( Intelligence_Wiki_Attribution::META_BOT, $response->get_data()['meta'] );
		self::assertSame( array( 'Ada/-', 'Ada/-' ), $this->credits( $id ) );
		self::assertFalse( current_user_can( 'edit_post_meta', $id, Intelligence_Wiki_Attribution::META_BOT ) );
	}

	public function test_anonymous_history_follows_the_read_policy_and_hides_logins(): void {
		$this->bot = 'bot-a';
		$public    = self::factory()->post->create( array( 'post_type' => 'wiki', 'post_author' => $this->grace ) );
		$draft     = self::factory()->post->create( array( 'post_type' => 'wiki', 'post_status' => 'draft' ) );

		$this->bot = '';
		wp_set_current_user( 0 );

		self::assertSame( array( 'Wiki contributor/bot-a' ), $this->credits( $public ) );
		self::assertStringNotContainsString( 'grace.login', (string) wp_json_encode( $this->read( $public ) ) );

		$denied = Intelligence_Wiki_Read_Ability::execute( array( 'slug' => (string) $draft, 'include_history' => true ) );
		self::assertFalse( $denied['success'] );
		self::assertArrayNotHasKey( 'article', $denied );
	}

	private function principal( string $bot ): object {
		return AgentsAPI\AI\WP_Agent_Execution_Principal::user_session( get_current_user_id(), $bot );
	}

	/**
	 * @param array<string, mixed> $input Ability input.
	 * @return array<string, mixed>
	 */
	private function run_ability( string $name, array $input ): array {
		$result = wp_get_ability( $name )->execute( $input );
		self::assertIsArray( $result );
		self::assertTrue( $result['success'], (string) wp_json_encode( $result ) );

		return $result;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function read( int $id ): array {
		return Intelligence_Wiki_Read_Ability::execute( array( 'slug' => (string) $id, 'include_history' => true ) )['article'];
	}

	/**
	 * History as "person/bot", newest first.
	 *
	 * @return string[]
	 */
	private function credits( int $id ): array {
		return array_map(
			static fn( array $entry ): string => ( $entry['person']['name'] ?? '-' ) . '/' . ( $entry['bot']['slug'] ?? '-' ),
			$this->read( $id )['history']
		);
	}
}
