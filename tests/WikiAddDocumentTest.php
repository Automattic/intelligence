<?php
/**
 * WordPress runtime coverage for adding media library files to the wiki.
 *
 * Uses real attachments, a real two-page PDF and core's AI client. Only the
 * model's reply is supplied by the test.
 *
 * @package Intelligence\Tests
 */

class WikiAddDocumentTest extends WP_UnitTestCase {

	private const PDF = __DIR__ . '/fixtures/documents/two-pages.pdf';

	public function set_up(): void {
		parent::set_up();
		if ( ! did_action( 'wp_abilities_api_init' ) ) {
			WP_Abilities_Registry::get_instance();
		}
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'administrator' ) ) );
	}

	public function test_a_pdf_becomes_an_article_traceable_to_its_pages(): void {
		$this->model_reads( array( 1 => 'Refunds are accepted for 30 days.', 2 => 'Shipping takes one week.' ) );
		$attachment = $this->attach( self::PDF );

		$this->expect_plain_write();
		$added   = $this->add( $attachment );
		$article = get_post( $added['article']['id'] );

		self::assertSame( array( 'created', 'ai-model' ), array( $added['action'], $added['extraction'] ) );
		self::assertSame( array( 'application/pdf' ), Intelligence_Fake_Pdf_Model::$files );
		self::assertMatchesRegularExpression( '/two-pages.*Page 1.*Refunds are accepted for 30 days\..*Page 2.*Shipping takes one week\./s', $article->post_content );
		$source = Intelligence_Wiki_Provenance::get_sources( $article->ID, 'document' )[0];
		self::assertSame( array( (string) $attachment, hash_file( 'sha256', self::PDF ), 'ai-model' ), array( $source['source_id'], $source['source_hash'], $source['extraction'] ) );

		// The same file again: same article, and the model is not asked.
		$again = $this->add( $attachment );
		self::assertSame( array( 'no_change', $article->ID ), array( $again['action'], $again['article']['id'] ) );
		self::assertCount( 1, Intelligence_Fake_Pdf_Model::$files );

		// A changed file updates that article.
		file_put_contents( get_attached_file( $attachment ), "\n% changed", FILE_APPEND );
		$this->model_reads( array( 1 => 'Refunds are accepted for 60 days.', 2 => 'Shipping takes one week.' ) );
		$changed = $this->add( $attachment );
		self::assertSame( array( 'updated', $article->ID ), array( $changed['action'], $changed['article']['id'] ) );
		self::assertStringContainsString( '60 days', get_post( $article->ID )->post_content );
	}

	public function test_an_incomplete_transcription_writes_nothing(): void {
		// The model claims the document ended after page 1, but the PDF has two pages.
		$this->model_reads( array( 1 => 'Refunds are accepted for 30 days.' ) );

		$added = $this->add( $this->attach( self::PDF ) );

		self::assertSame( 'intelligence_document_incomplete', $added['error_code'] );
		self::assertSame( array(), get_posts( array( 'post_type' => 'wiki', 'post_status' => 'any' ) ) );
	}

	public function test_a_plugin_can_supply_the_text(): void {
		add_filter( 'intelligence_wiki_document_text', static fn() => 'Text from another extractor.' );
		$this->expect_plain_write();

		$added = $this->add( $this->attach( self::PDF ) );

		self::assertSame( 'filter', $added['extraction'] );
		self::assertStringContainsString( 'Text from another extractor.', get_post( $added['article']['id'] )->post_content );
	}

	public function test_a_person_who_cannot_write_the_wiki_is_refused(): void {
		add_filter( 'intelligence_wiki_document_text', static fn() => 'Text.' );
		$attachment = $this->attach( self::PDF );
		wp_set_current_user( self::factory()->user->create( array( 'role' => 'subscriber' ) ) );

		self::assertWPError( wp_get_ability( Intelligence_Wiki_Add_Document_Ability::NAME )->execute( array( 'attachment_id' => $attachment ) ) );
		self::assertSame( array(), get_posts( array( 'post_type' => 'wiki', 'post_status' => 'any' ) ) );
	}

	public function test_a_limited_article_is_not_revealed(): void {
		add_filter( 'intelligence_wiki_document_text', static fn() => 'Secret text.' );
		$this->expect_plain_write();
		$attachment = $this->attach( self::PDF );
		$limited    = $this->add( $attachment )['article']['id'];
		update_post_meta( $limited, Intelligence_Wiki_Public_Read_Policy::META_READERS, array( 'users' => array( get_current_user_id() ), 'roles' => array() ) );

		$editor = self::factory()->user->create_and_get( array( 'role' => 'editor' ) );
		$editor->add_cap( Intelligence_Capabilities::READ );
		wp_set_current_user( $editor->ID );
		$own = $this->add( $attachment );

		self::assertSame( 'created', $own['action'] );
		self::assertNotSame( $limited, $own['article']['id'] );
	}

	/**
	 * The core test bootstrap declares Data Machine active without loading it, so looking up its ability is reported.
	 */
	private function expect_plain_write(): void {
		if ( ! wp_has_ability( 'datamachine/upsert-post' ) ) {
			$this->setExpectedIncorrectUsage( 'WP_Abilities_Registry::get_registered' );
		}
	}

	private function add( int $attachment ): array {
		$result = wp_get_ability( Intelligence_Wiki_Add_Document_Ability::NAME )->execute( array( 'attachment_id' => $attachment ) );
		self::assertIsArray( $result, is_wp_error( $result ) ? $result->get_error_message() : '' );
		return $result;
	}

	private function attach( string $file ): int {
		$copy = wp_tempnam( 'document' );
		copy( $file, $copy );
		$id = media_handle_sideload( array( 'name' => basename( $file ), 'tmp_name' => $copy ) );
		self::assertIsInt( $id );
		return $id;
	}

	/**
	 * Let core's AI client reach a model that transcribes these pages.
	 *
	 * @param array<int,string> $pages Page number => text.
	 */
	private function model_reads( array $pages ): void {
		require_once __DIR__ . '/fixtures/class-fake-pdf-model.php';
		$registry = WordPress\AiClient\AiClient::defaultRegistry();
		if ( ! $registry->hasProvider( 'fake-pdf' ) ) {
			$registry->registerProvider( Intelligence_Fake_Pdf_Provider::class );
		}

		Intelligence_Fake_Pdf_Model::$files = array();
		Intelligence_Fake_Pdf_Model::$reply = static function ( string $request ) use ( $pages ): string {
			preg_match( '/\[\[(\w+) PAGE n\]\]/', $request, $token );
			$reply = '';
			foreach ( $pages as $number => $text ) {
				$reply .= "[[{$token[1]} PAGE {$number}]]\n{$text}\n";
			}
			return "{$reply}[[{$token[1]} END]]";
		};
	}
}
