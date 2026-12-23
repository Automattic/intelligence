<?php
/**
 * Data Machine PHPStan stubs for Intelligence CI.
 *
 * Intelligence integrates with Data Machine at runtime, but the plugin is not a
 * Composer dependency in this repo. Changed-file PHPStan still needs the types.
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Core {
	if ( ! class_exists( ExecutionContext::class, false ) ) {
		class ExecutionContext {
			public function log( string $level, string $message, array $extra = array() ): void {}
			public function getFlowStepId(): ?string { return null; }
			public function getJobId(): ?string { return null; }
			public function getAgentId(): ?int { return null; }
		}
	}

	if ( ! class_exists( PluginSettings::class, false ) ) {
		class PluginSettings {
			/** @return array{provider:string,model:string} */
			public static function resolveModelForAgentMode( ?int $agent_id, string $mode ): array { return array( 'provider' => '', 'model' => '' ); }
		}
	}
}

namespace DataMachine\Core\Steps {
	if ( ! trait_exists( HandlerRegistrationTrait::class, false ) ) {
		trait HandlerRegistrationTrait {
			public static function registerHandler( string $slug, string $type, string $class, string $label, string $description, bool $requires_auth = false, $auth_provider = null, $settings_class = null, $extra = null ): void {}
		}
	}
}

namespace DataMachine\Core\Steps\Fetch {
	use DataMachine\Core\ExecutionContext;

	if ( ! class_exists( FreshCandidateCollector::class, false ) ) {
		class FreshCandidateCollector {
			public function __construct( ExecutionContext $context, int $max_items = 0 ) {}
			public function offer( string $identifier, mixed $payload = null ): bool { return true; }
			public function isFull(): bool { return false; }
			public function markExhausted(): void {}
			public function count(): int { return 0; }
			public function getAccepted(): array { return array(); }
			public function getDiagnostics(): array { return array(); }
		}
	}
}

namespace DataMachine\Core\Steps\Fetch\Handlers {
	if ( ! class_exists( FetchHandler::class, false ) ) {
		abstract class FetchHandler {
			public function __construct( string $slug ) {}
		}
	}
}

namespace DataMachine\Core\Database\Pipelines {
	if ( ! class_exists( Pipelines::class, false ) ) {
		class Pipelines {
			public function get_pipeline( int $pipeline_id ): ?array { return null; }
		}
	}
}

namespace DataMachine\Core\Database\Agents {
	if ( ! class_exists( Agents::class, false ) ) {
		class Agents {
			public function get_by_slug( string $agent_slug ): ?array { return null; }
			public function get_agent( int $agent_id ): ?array { return null; }
			public function get_by_owner_id( int $owner_id ): ?array { return null; }
			public function update_agent( int $agent_id, array $data ): bool { return true; }
			public function get_all( array $args = array() ): array { return array(); }
		}
	}
}

namespace DataMachine\Core\FilesRepository {
	if ( ! class_exists( AgentMemory::class, false ) ) {
		class AgentMemory {
			public function __construct( int $blog_id, int $agent_id, string $filename ) {}
			public function get_file_path(): ?string { return null; }
		}
	}
}

namespace DataMachine\Abilities {
	if ( ! class_exists( PermissionHelper::class, false ) ) {
		class PermissionHelper {
			public static function in_agent_context(): bool { return false; }
			public static function get_acting_agent_id(): int { return 0; }
			public static function acting_user_id(): int { return 0; }
		}
	}
}

namespace DataMachine\Core\Similarity {
	if ( ! class_exists( SimilarityResult::class, false ) ) {
		class SimilarityResult {
			public bool $match = false;
			public float $score = 0.0;
			public string $strategy = '';
		}
	}

	if ( ! class_exists( SimilarityEngine::class, false ) ) {
		class SimilarityEngine {
			public static function titlesMatch( string $title1, string $title2 ): SimilarityResult { return new SimilarityResult(); }
			public static function normalizeBasic( string $text ): string { return $text; }
		}
	}
}
