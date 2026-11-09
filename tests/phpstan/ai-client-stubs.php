<?php
/**
 * PHPStan stubs: the few classes of the PHP AI Client bundled with
 * WordPress 7.0+ (wp-includes/php-ai-client) that SortCapy uses. The
 * WordPress stubs declare WP_AI_Client_Prompt_Builder but not this library.
 *
 * Signatures copied from WordPress 7.1.4. Never loaded at runtime.
 *
 * @package SortCapy
 */

// phpcs:disable

namespace WordPress\AiClient {

	class AiClient {
		public static function defaultRegistry(): Providers\ProviderRegistry {}
	}
}

namespace WordPress\AiClient\Providers {

	class ProviderRegistry {
		/**
		 * @return list<string>
		 */
		public function getRegisteredProviderIds(): array {}
		public function isProviderConfigured( string $idOrClassName ): bool {}
		/**
		 * @return class-string<Contracts\ProviderInterface>
		 */
		public function getProviderClassName( string $idOrClassName ): string {}
		/**
		 * @param class-string<Contracts\ProviderInterface> $className
		 */
		public function registerProvider( string $className ): void {}
	}
}

namespace WordPress\AiClient\Providers\Contracts {

	interface ProviderInterface {
		public static function metadata(): \WordPress\AiClient\Providers\DTO\ProviderMetadata;
	}
}

namespace WordPress\AiClient\Providers\DTO {

	class ProviderMetadata {
		public function getId(): string {}
		public function getName(): string {}
	}
}

namespace WordPress\AiClient\Providers\Models\DTO {

	class ModelMetadata {
		public function getId(): string {}
		public function getName(): string {}
	}
}

namespace WordPress\AiClient\Providers\Http\DTO {

	class RequestOptions {
		public const KEY_TIMEOUT = 'timeout';
		/**
		 * @param array<string, mixed> $array
		 */
		public static function fromArray( array $array ): self {}
	}
}

namespace WordPress\AiClient\Results\DTO {

	class TokenUsage {
		public function getPromptTokens(): int {}
		public function getCompletionTokens(): int {}
		public function getTotalTokens(): int {}
	}

	class GenerativeAiResult {
		public function getTokenUsage(): TokenUsage {}
		public function getProviderMetadata(): \WordPress\AiClient\Providers\DTO\ProviderMetadata {}
		public function getModelMetadata(): \WordPress\AiClient\Providers\Models\DTO\ModelMetadata {}
		public function toText(): string {}
	}
}
