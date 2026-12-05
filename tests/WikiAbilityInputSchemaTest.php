<?php
/**
 * WordPress runtime coverage: every wiki ability rejects unknown input keys.
 *
 * Regression for `intelligence/wiki-create`
 * called with `parent_id` (the real key is `parent`) silently created a
 * top-level article and reported `success: true, outcome: committed`.
 *
 * @package Intelligence\Tests
 */

class WikiAbilityInputSchemaTest extends WP_UnitTestCase {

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

	/**
	 * Map every `inc/abilities/wiki/class-wiki-*-ability.php` file to its class.
	 *
	 * @return array<string, string> File basename => class name.
	 */
	private static function wiki_ability_classes(): array {
		$classes = array();
		foreach ( glob( dirname( __DIR__ ) . '/inc/abilities/wiki/class-wiki-*-ability.php' ) as $file ) {
			$base = basename( $file, '.php' );
			if ( 'class-wiki-ability-base' === $base ) {
				continue;
			}
			$words            = explode( '-', substr( $base, strlen( 'class-wiki-' ), -strlen( '-ability' ) ) );
			$classes[ $base ] = 'Intelligence_Wiki_' . implode( '_', array_map( 'ucfirst', $words ) ) . '_Ability';
		}

		return $classes;
	}

	public function test_every_wiki_ability_input_schema_disallows_additional_properties(): void {
		$classes = self::wiki_ability_classes();
		self::assertGreaterThanOrEqual( 21, count( $classes ) );

		foreach ( $classes as $file => $class ) {
			self::assertTrue( class_exists( $class ), "{$file}: {$class} is loaded" );
			self::assertFalse( $class::input_schema()['additionalProperties'] ?? null, "{$class}: input_schema additionalProperties === false" );

			$name    = $class::NAME;
			$ability = wp_get_ability( $name );
			self::assertInstanceOf( WP_Ability::class, $ability, "{$name} is registered" );
			$schema = $ability->get_input_schema();
			self::assertFalse( $schema['additionalProperties'] ?? null, "{$name}: registered additionalProperties === false" );
			foreach ( (array) ( $schema['required'] ?? array() ) as $required ) {
				self::assertArrayHasKey( $required, $schema['properties'], "{$name}: required `{$required}` is declared" );
			}
		}
	}

	public function test_wiki_create_with_parent_id_fails_validation_naming_the_key(): void {
		$ability   = wp_get_ability( Intelligence_Wiki_Create_Ability::NAME );
		$parent_id = self::factory()->post->create( array( 'post_type' => 'wiki', 'post_title' => 'Schema test parent' ) );

		$rejected = $ability->execute( array( 'title' => 'Schema test child', 'parent_id' => $parent_id ) );

		self::assertInstanceOf( WP_Error::class, $rejected );
		self::assertSame( 'ability_invalid_input', $rejected->get_error_code() );
		self::assertStringContainsString( 'parent_id', $rejected->get_error_message() );
		self::assertEmpty( get_posts( array( 'post_type' => 'wiki', 'title' => 'Schema test child', 'post_status' => 'any' ) ) );
	}

	public function test_wiki_create_with_valid_input_still_succeeds(): void {
		$ability   = wp_get_ability( Intelligence_Wiki_Create_Ability::NAME );
		$parent_id = self::factory()->post->create( array( 'post_type' => 'wiki', 'post_title' => 'Schema test valid parent' ) );

		$created = $ability->execute( array( 'title' => 'Schema test valid child', 'parent' => (string) $parent_id, 'content' => 'Body' ) );

		self::assertIsArray( $created );
		self::assertTrue( $created['success'] );
		self::assertSame( 'committed', $created['outcome'] );
		self::assertSame( $parent_id, (int) get_post( (int) $created['article']['id'] )->post_parent );
	}

	public function test_read_abilities_reject_unknown_keys_and_accept_declared_ones(): void {
		$ability = wp_get_ability( Intelligence_Wiki_Read_Ability::NAME );

		$rejected = $ability->execute( array( 'slug' => 'missing', 'post_id' => 5 ) );
		self::assertInstanceOf( WP_Error::class, $rejected );
		self::assertStringContainsString( 'post_id', $rejected->get_error_message() );

		$search = wp_get_ability( Intelligence_Wiki_Search_Ability::NAME );
		$result = $search->execute( array( 'query' => 'schema test', 'limit' => 5, 'status' => 'any', 'agent_slug' => '' ) );
		self::assertIsArray( $result );
		self::assertArrayHasKey( 'success', $result );

		$internal = Intelligence_Ability_Invoker::invoke_internal( Intelligence_Wiki_Search_Ability::NAME, array( 'query' => 'x', 'per_page' => 5 ) );
		self::assertFalse( $internal['ok'] );
		self::assertSame( Intelligence_Ability_Invoker::REASON_INVALID_INPUT, $internal['reason'] );
		self::assertStringContainsString( 'per_page', $internal['error'] );
	}
}
