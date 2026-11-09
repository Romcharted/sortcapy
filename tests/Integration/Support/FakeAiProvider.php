<?php
/**
 * A provider of the WordPress AI Client for the tests: no plugin, no HTTP.
 *
 * @package SortCapy
 */

declare(strict_types=1);

namespace SortCapy\Tests\Integration\Support;

use WordPress\AiClient\AiClient;
use WordPress\AiClient\Messages\DTO\Message;
use WordPress\AiClient\Messages\DTO\MessagePart;
use WordPress\AiClient\Messages\DTO\ModelMessage;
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

// phpcs:disable WordPress.NamingConventions.ValidFunctionName.MethodNameInvalid, WordPress.NamingConventions.ValidVariableName -- The AI Client's interfaces are camelCase.
// phpcs:disable Generic.Files.OneObjectStructurePerFile.MultipleFound, Squiz.Commenting -- Test doubles kept together.

/**
 * "Fake AI": configured or not, it answers what the test scripted, and keeps
 * the last request so the test can read it.
 */
final class FakeAiProvider implements ProviderInterface {

	public const ID = 'sortcapy-fake-ai';

	/**
	 * Whether the provider has its key (Settings > Connectors).
	 *
	 * @var bool
	 */
	public static bool $configured = false;

	/**
	 * Text of the next answers, in order (the last one repeats).
	 *
	 * @var list<string>
	 */
	public static array $answers = array( '{}' );

	/**
	 * Requests received: system instruction, config and user text.
	 *
	 * @var list<array{system: string, schema: mixed, temperature: float|null, max_tokens: int|null, text: string}>
	 */
	public static array $requests = array();

	/**
	 * Registers the provider once in the default registry (it has no
	 * unregister: tests turn it off with $configured instead).
	 */
	public static function install(): void {
		$registry = AiClient::defaultRegistry();
		if ( ! $registry->hasProvider( self::ID ) ) {
			$registry->registerProvider( self::class );
		}
		self::$configured = true;
		self::$answers    = array( '{}' );
		self::$requests   = array();
	}

	public static function metadata(): ProviderMetadata {
		return new ProviderMetadata( self::ID, 'Fake AI', ProviderTypeEnum::cloud() );
	}

	public static function model( string $modelId, ?ModelConfig $modelConfig = null ): ModelInterface {
		$model = new FakeAiModel();
		if ( null !== $modelConfig ) {
			$model->setConfig( $modelConfig );
		}
		return $model;
	}

	public static function availability(): ProviderAvailabilityInterface {
		return new FakeAiAvailability();
	}

	public static function modelMetadataDirectory(): ModelMetadataDirectoryInterface {
		return new FakeAiDirectory();
	}

	/**
	 * Metadata of the only model: text generation, every option.
	 */
	public static function model_metadata(): ModelMetadata {
		$options = array();
		foreach ( OptionEnum::cases() as $option ) {
			$options[] = new SupportedOption( $option );
		}
		return new ModelMetadata( 'fake-model', 'Fake model', array( CapabilityEnum::textGeneration() ), $options );
	}
}

final class FakeAiAvailability implements ProviderAvailabilityInterface {
	public function isConfigured(): bool {
		return FakeAiProvider::$configured;
	}
}

final class FakeAiDirectory implements ModelMetadataDirectoryInterface {
	public function listModelMetadata(): array {
		return array( FakeAiProvider::model_metadata() );
	}

	public function hasModelMetadata( string $modelId ): bool {
		return 'fake-model' === $modelId;
	}

	public function getModelMetadata( string $modelId ): ModelMetadata {
		return FakeAiProvider::model_metadata();
	}
}

final class FakeAiModel implements ModelInterface, TextGenerationModelInterface {

	private ModelConfig $config;

	public function __construct() {
		$this->config = new ModelConfig();
	}

	public function metadata(): ModelMetadata {
		return FakeAiProvider::model_metadata();
	}

	public function providerMetadata(): ProviderMetadata {
		return FakeAiProvider::metadata();
	}

	public function setConfig( ModelConfig $config ): void {
		$this->config = $config;
	}

	public function getConfig(): ModelConfig {
		return $this->config;
	}

	/**
	 * @param list<Message> $prompt Messages.
	 */
	public function generateTextResult( array $prompt ): GenerativeAiResult {
		$text = '';
		foreach ( $prompt as $message ) {
			foreach ( $message->getParts() as $part ) {
				$text .= (string) $part->getText();
			}
		}
		FakeAiProvider::$requests[] = array(
			'system'      => (string) $this->config->getSystemInstruction(),
			'schema'      => $this->config->getOutputSchema(),
			'temperature' => $this->config->getTemperature(),
			'max_tokens'  => $this->config->getMaxTokens(),
			'text'        => $text,
		);
		$answer                     = count( FakeAiProvider::$answers ) > 1 ? array_shift( FakeAiProvider::$answers ) : FakeAiProvider::$answers[0];

		return new GenerativeAiResult(
			'fake-' . count( FakeAiProvider::$requests ),
			array( new Candidate( new ModelMessage( array( new MessagePart( $answer ) ) ), FinishReasonEnum::stop() ) ),
			new TokenUsage( 120, 18, 138 ),
			FakeAiProvider::metadata(),
			$this->metadata()
		);
	}
}
