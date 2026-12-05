<?php
/**
 * WordPress runtime coverage for registered wiki mutation abilities.
 *
 * @package Intelligence\Tests
 */

class WikiMutationAbilityTest extends WP_UnitTestCase {

	private int $user_id;

	protected function setUp(): void {
		parent::setUp();

		if ( ! did_action( 'wp_abilities_api_init' ) ) {
			WP_Abilities_Registry::get_instance();
		}

		$this->user_id = self::factory()->user->create( array( 'role' => 'administrator' ) );
		wp_set_current_user( $this->user_id );
	}

	protected function tearDown(): void {
		wp_set_current_user( 0 );
		wp_delete_user( $this->user_id );

		parent::tearDown();
	}

	public function test_registered_create_ability_executes_success_and_rejection_contracts(): void {
		$ability = wp_get_ability( Intelligence_Wiki_Create_Ability::NAME );

		self::assertInstanceOf( WP_Ability::class, $ability );
		$schema = $ability->get_output_schema();
		self::assertContains( 'success', $schema['required'] );
		self::assertContains( 'outcome', $schema['required'] );
		self::assertContains( 'retry_safe', $schema['required'] );

		$invalid_input = $ability->execute( array() );
		self::assertInstanceOf( WP_Error::class, $invalid_input );

		$rejected = $ability->execute( array( 'title' => '', 'content' => 'Body' ) );
		self::assertIsArray( $rejected );
		self::assertFalse( $rejected['success'] );
		self::assertSame( 'rejected', $rejected['outcome'] );
		self::assertTrue( $rejected['retry_safe'] );
		self::assertSame( 'intelligence_wiki_mutation_rejected', $rejected['error_code'] );

		$created = $ability->execute( array( 'title' => 'Registered ability article', 'content' => 'Body' ) );
		self::assertIsArray( $created );
		self::assertTrue( $created['success'] );
		self::assertSame( 'committed', $created['outcome'] );
		self::assertFalse( $created['retry_safe'] );
		self::assertSame( 'Registered ability article', $created['article']['title'] );
	}

	public function test_registered_move_and_batch_abilities_validate_preview_and_typed_item_results(): void {
		$move_ability = wp_get_ability( Intelligence_Wiki_Move_Ability::NAME );
		self::assertInstanceOf( WP_Ability::class, $move_ability );
		self::assertSame( 'boolean', $move_ability->get_input_schema()['properties']['preview']['type'] );
		self::assertContains( 'outcome', $move_ability->get_output_schema()['required'] );

		$batch_ability = wp_get_ability( Intelligence_Wiki_Move_Batch_Ability::NAME );
		self::assertInstanceOf( WP_Ability::class, $batch_ability );
		self::assertInstanceOf( WP_Error::class, $batch_ability->execute( array() ) );

		$parent_id = self::factory()->post->create( array( 'post_type' => 'wiki', 'post_title' => 'Parent' ) );
		$article_id = self::factory()->post->create( array( 'post_type' => 'wiki', 'post_title' => 'Article' ) );
		$result = $batch_ability->execute(
			array(
				'moves' => array(
					array( 'slug' => (string) $article_id, 'parent' => (string) $parent_id ),
					array( 'slug' => 'missing-article', 'parent' => (string) $parent_id ),
				),
			)
		);

		self::assertIsArray( $result );
		self::assertTrue( $result['success'] );
		self::assertSame( 'committed', $result['outcome'] );
		self::assertCount( 2, $result['results'] );
		self::assertSame( 'moved', $result['results'][0]['action'] );
		self::assertSame( 'committed', $result['results'][0]['outcome'] );
		self::assertTrue( $result['results'][0]['retry_safe'] );
		self::assertSame( 'error', $result['results'][1]['action'] );
		self::assertSame( 'rejected', $result['results'][1]['outcome'] );
		self::assertTrue( $result['results'][1]['retry_safe'] );
		self::assertArrayHasKey( 'error_code', $result['results'][1] );
	}

	public function test_registered_write_abilities_reject_unknown_input_keys(): void {
		$ability = wp_get_ability( Intelligence_Wiki_Create_Ability::NAME );
		self::assertInstanceOf( WP_Ability::class, $ability );
		self::assertFalse( $ability->get_input_schema()['additionalProperties'] );

		$parent_id = self::factory()->post->create( array( 'post_type' => 'wiki', 'post_title' => 'Unknown key parent' ) );
		$before    = wp_count_posts( 'wiki' );

		$rejected = $ability->execute( array( 'title' => 'Misplaced child', 'parent_id' => $parent_id, 'content' => 'Body' ) );
		self::assertInstanceOf( WP_Error::class, $rejected );
		self::assertStringContainsString( 'parent_id', $rejected->get_error_message() );
		self::assertEmpty( get_posts( array( 'post_type' => 'wiki', 'title' => 'Misplaced child', 'post_status' => 'any' ) ) );
		self::assertEquals( $before, wp_count_posts( 'wiki' ) );

		$internal = Intelligence_Ability_Invoker::invoke_internal(
			Intelligence_Wiki_Create_Ability::NAME,
			array( 'title' => 'Misplaced child', 'parent_id' => $parent_id, 'content' => 'Body' )
		);
		self::assertFalse( $internal['ok'] );
		self::assertSame( Intelligence_Ability_Invoker::REASON_INVALID_INPUT, $internal['reason'] );
		self::assertStringContainsString( 'parent_id', $internal['error'] );
		self::assertEmpty( get_posts( array( 'post_type' => 'wiki', 'title' => 'Misplaced child', 'post_status' => 'any' ) ) );

		$created = $ability->execute( array( 'title' => 'Placed child', 'parent' => (string) $parent_id, 'content' => 'Body' ) );
		self::assertIsArray( $created );
		self::assertTrue( $created['success'] );
		self::assertSame( $parent_id, (int) get_post( (int) $created['article']['id'] )->post_parent );

		foreach ( array( Intelligence_Wiki_Update_Ability::NAME, Intelligence_Wiki_Upsert_Ability::NAME, Intelligence_Wiki_Append_Ability::NAME ) as $name ) {
			$write = wp_get_ability( $name );
			self::assertInstanceOf( WP_Ability::class, $write );
			self::assertFalse( $write->get_input_schema()['additionalProperties'], $name );
		}
	}
}
