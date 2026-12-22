<?php
/**
 * An AI provider for WordPress core's AI client whose only model reads PDFs.
 *
 * @package Intelligence\Tests
 */

use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\ModelMessage;
use WordPress\AiClient\Messages\Enums\ModalityEnum;
use WordPress\AiClient\Providers\Contracts\ModelMetadataDirectoryInterface;
use WordPress\AiClient\Providers\Contracts\ProviderAvailabilityInterface;
use WordPress\AiClient\Providers\Contracts\ProviderInterface;
use WordPress\AiClient\Providers\DTO\ProviderMetadata;
use WordPress\AiClient\Providers\Enums\ProviderTypeEnum;
use WordPress\AiClient\Providers\Models\Contracts\ModelInterface;
use WordPress\AiClient\Providers\Models\DTO\ModelConfig;
use WordPress\AiClient\Providers\Models\DTO\ModelMetadata;
use WordPress\AiClient\Providers\Models\DTO\SupportedOption;
use WordPress\AiClient\Providers\Models\Enums\CapabilityEnum;
use WordPress\AiClient\Providers\Models\Enums\OptionEnum;
use WordPress\AiClient\Providers\Models\TextGeneration\Contracts\TextGenerationModelInterface;
use WordPress\AiClient\Results\DTO\Candidate;
use WordPress\AiClient\Results\DTO\GenerativeAiResult;
use WordPress\AiClient\Results\DTO\TokenUsage;
use WordPress\AiClient\Results\Enums\FinishReasonEnum;

final class Intelligence_Fake_Pdf_Provider implements ProviderInterface, ModelMetadataDirectoryInterface, ProviderAvailabilityInterface {

	public static function metadata(): ProviderMetadata {
		return new ProviderMetadata( 'fake-pdf', 'Fake PDF', ProviderTypeEnum::cloud() );
	}

	public static function model( string $modelId, ?ModelConfig $modelConfig = null ): ModelInterface {
		$model = new Intelligence_Fake_Pdf_Model();
		$model->setConfig( $modelConfig ?? new ModelConfig() );
		return $model;
	}

	public static function availability(): ProviderAvailabilityInterface {
		return new self();
	}

	public static function modelMetadataDirectory(): ModelMetadataDirectoryInterface {
		return new self();
	}

	public function isConfigured(): bool {
		return true;
	}

	public function listModelMetadata(): array {
		return array( $this->getModelMetadata( 'reader' ) );
	}

	public function hasModelMetadata( string $modelId ): bool {
		return 'reader' === $modelId;
	}

	public function getModelMetadata( string $modelId ): ModelMetadata {
		return new ModelMetadata(
			'reader',
			'Reader',
			array( CapabilityEnum::textGeneration() ),
			array(
				new SupportedOption( OptionEnum::inputModalities(), array( array( ModalityEnum::text(), ModalityEnum::document() ) ) ),
				new SupportedOption( OptionEnum::outputModalities(), array( array( ModalityEnum::text() ) ) ),
				new SupportedOption( OptionEnum::systemInstruction() ),
				new SupportedOption( OptionEnum::maxTokens() ),
			)
		);
	}
}

/**
 * The model. `$reply` receives the request text and returns the model's output.
 */
final class Intelligence_Fake_Pdf_Model implements ModelInterface, TextGenerationModelInterface {

	/** @var callable */
	public static $reply;

	/** @var string[] MIME type of the file in each request. */
	public static array $files = array();

	private ?ModelConfig $config = null;

	public function metadata(): ModelMetadata {
		return ( new Intelligence_Fake_Pdf_Provider() )->getModelMetadata( 'reader' );
	}

	public function providerMetadata(): ProviderMetadata {
		return Intelligence_Fake_Pdf_Provider::metadata();
	}

	public function setConfig( ModelConfig $config ): void {
		$this->config = $config;
	}

	public function getConfig(): ModelConfig {
		return $this->config;
	}

	public function generateTextResult( array $prompt ): GenerativeAiResult {
		$text = '';
		foreach ( $prompt as $message ) {
			foreach ( $message->getParts() as $part ) {
				$text .= (string) $part->getText();
				if ( $part->getFile() ) {
					self::$files[] = $part->getFile()->getMimeType();
				}
			}
		}

		return new GenerativeAiResult(
			'fake',
			array( new Candidate( new ModelMessage( array( new MessagePart( ( self::$reply )( $text ) ) ) ), FinishReasonEnum::stop() ) ),
			new TokenUsage( 1, 1, 2 ),
			$this->providerMetadata(),
			$this->metadata()
		);
	}
}
