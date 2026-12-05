<?php
// phpcs:ignoreFile -- This PHPStan-only compatibility fixture intentionally declares multiple optional dependency stubs across namespaces.
/**
 * Agents API workflow contract stubs for standalone Intelligence analysis.
 *
 * The real dependency is exercised by the dedicated integration workflow.
 * These declarations describe only the optional API consumed by this plugin.
 *
 * @package Intelligence\Tests
 */

namespace AgentsAPI\AI\Workflows {
	if ( ! interface_exists( WP_Agent_Workflow_Branch_Executor::class, false ) ) {
		interface WP_Agent_Workflow_Branch_Executor {}
	}

	if ( ! interface_exists( WP_Agent_Workflow_Run_Recorder::class, false ) ) {
		interface WP_Agent_Workflow_Run_Recorder {
			/** @return string|\WP_Error */
			public function start( WP_Agent_Workflow_Run_Result $result );
			/** @return true|\WP_Error */
			public function update( WP_Agent_Workflow_Run_Result $result );
			public function find( string $run_id ): ?WP_Agent_Workflow_Run_Result;
			public function recent( array $args = array() ): array;
		}
	}

	if ( ! class_exists( WP_Agent_Workflow_Spec::class, false ) ) {
		class WP_Agent_Workflow_Spec {
			public static function from_array( array $spec ): self|\WP_Error { return new self(); }
		}
	}

	if ( ! class_exists( WP_Agent_Workflow_Run_Result::class, false ) ) {
		class WP_Agent_Workflow_Run_Result {
			public const STATUS_SUCCEEDED = 'succeeded';
			public const STATUS_FAILED = 'failed';
			public const STATUS_SKIPPED = 'skipped';
			public const STATUS_CANCELLED = 'cancelled';
			public static function from_array( array $result ): self { return new self(); }
			public function get_run_id(): string { return ''; }
			public function get_status(): string { return ''; }
			public function get_output(): array { return array(); }
			public function get_replay_metadata(): array { return array(); }
			public function to_array(): array { return array(); }
			public function with( array $patch ): self { return $this; }
		}
	}

	if ( ! class_exists( WP_Agent_Workflow_Runner::class, false ) ) {
		class WP_Agent_Workflow_Runner {
			public function __construct( WP_Agent_Workflow_Run_Recorder $recorder ) {}
		}
	}

	if ( ! class_exists( WP_Agent_Workflow_Run_Awaiter::class, false ) ) {
		class WP_Agent_Workflow_Run_Awaiter {}
	}

	if ( ! class_exists( WP_Agent_Workflow_Request_Controller::class, false ) ) {
		class WP_Agent_Workflow_Request_Controller {
			public function __construct( WP_Agent_Workflow_Runner $runner, WP_Agent_Workflow_Run_Recorder $recorder, WP_Agent_Workflow_Run_Awaiter $awaiter, string $namespace ) {}
			public function start( string $operation_id, WP_Agent_Workflow_Spec $spec, array $inputs, array $options ): array|\WP_Error { return array(); }
			public function cancel( string $operation_id ): array|\WP_Error { return array(); }
			public function get_status( string $operation_id ): array|\WP_Error { return array(); }
			public function reconnect( string $operation_id, array $options = array() ): array|\WP_Error { return array(); }
		}
	}
}

namespace AgentsAPI\AI {
	if ( ! interface_exists( WP_Agent_Run_Control_Store::class, false ) ) {
		interface WP_Agent_Run_Control_Store {
			public function get_state( string $store_key ): array;
			public function save_state( string $store_key, array $state ): void;
		}
	}

	if ( ! interface_exists( WP_Agent_Atomic_Run_Control_Store::class, false ) ) {
		interface WP_Agent_Atomic_Run_Control_Store extends WP_Agent_Run_Control_Store {
			public function mutate_state( string $store_key, callable $mutation ): mixed;
		}
	}

	if ( ! class_exists( WP_Agent_Run_Control::class, false ) ) {
		class WP_Agent_Run_Control {
			public static function set_store( WP_Agent_Run_Control_Store $store ): void {}
		}
	}
}
