<?php
/**
 * Agent Provision Ability
 *
 * Provisions an Intelligence agent. If the current user already has a
 * Data Machine agent (e.g., a default created on activation), that agent
 * is adopted — renamed to 'intelligence-{username}' with all existing
 * memory and context preserved. Otherwise creates a fresh agent.
 *
 * Writes SOUL.md and USER.md with team/role. Sources are injected
 * dynamically at runtime via SourcesDirective.
 *
 * @package Intelligence\Abilities
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_AgentProvisionAbility {

	private static bool $registered = false;

	public function __construct() {
		if ( ! class_exists( 'WP_Ability' ) || self::$registered ) {
			return;
		}

		$this->register();
		self::$registered = true;
	}

	private function register(): void {
		$register = function () {
			wp_register_ability(
				'intelligence/provision-agent',
				array(
					'label'               => __( 'Provision Intelligence Agent', 'intelligence' ),
					'description'         => __( 'Provision a new Intelligence agent. Creates a Data Machine agent with SOUL.md and USER.md.', 'intelligence' ),
					'category'            => 'intelligence-agent',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'username' ),
						'properties' => array(
							'username'        => array(
								'type'        => 'string',
								'description' => 'Username (used as agent slug).',
							),
							'name'            => array(
								'type'        => 'string',
								'description' => 'Display name for the agent. Defaults to username.',
							),
							'team'            => array(
								'type'        => 'string',
								'description' => 'Team name (e.g., "Platform").',
							),
							'role'            => array(
								'type'        => 'string',
								'description' => 'Job role (e.g., "Developer", "Engineer").',
							),
							'organization'    => array(
								'type'        => 'string',
								'description' => 'Organization affiliation (e.g., "Automattic", "Stripe", "Independent").',
							),
							'context_servers' => array(
								'type'        => 'object',
								'description' => 'Named context servers map. Keys are server names (e.g., "example", "wporg"), values are server config objects.',
							),
							'subscriptions'   => array(
								'type'        => 'array',
								'items'       => array(
									'type'       => 'object',
									'properties' => array(
										'provider' => array( 'type' => 'string' ),
										'type'     => array( 'type' => 'string' ),
										'target'   => array( 'type' => 'string' ),
									),
								),
								'description' => 'Typed subscriptions — array of {provider, type, target} objects.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'    => array( 'type' => 'boolean' ),
							'agent_slug' => array( 'type' => 'string' ),
							'agent_id'   => array( 'type' => 'integer' ),
							'message'    => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'execute' ),
					'permission_callback' => fn() => current_user_can( 'manage_options' ),
					'meta'                => array(
						'show_in_rest' => true,
						'mcp'          => array( 'public' => true ),
					),
				)
			);
		};

		if ( doing_action( 'wp_abilities_api_init' ) ) {
			$register();
		} elseif ( ! did_action( 'wp_abilities_api_init' ) ) {
			add_action( 'wp_abilities_api_init', $register );
		} else {
			$register();
		}
	}

	/**
	 * Execute agent provisioning.
	 *
	 * @param array $input Ability input.
	 * @return array Provisioning result.
	 */
	public static function execute( array $input ): array {
		$username      = sanitize_title( $input['username'] ?? '' );
		$display_name  = $input['name'] ?? $username;
		$team          = $input['team'] ?? '';
		$role          = $input['role'] ?? '';
		$organization  = $input['organization'] ?? '';
		$subscriptions = $input['subscriptions'] ?? array();

		if ( empty( $username ) ) {
			return array(
				'success' => false,
				'error'   => 'Username is required.',
			);
		}

		if ( ! Intelligence_Runtime_Capabilities::has_data_machine() || ! class_exists( '\DataMachine\Core\Database\Agents\Agents' ) ) {
			return array(
				'success'    => false,
				'error_code' => Intelligence_Runtime_Capabilities::DATA_MACHINE_REQUIRED,
				'error'      => Intelligence_Runtime_Capabilities::data_machine_required_message( 'Agent provisioning' ),
			);
		}

		$agent_slug = 'intelligence-' . $username;

		$agents_repo = new \DataMachine\Core\Database\Agents\Agents();
		$existing    = $agents_repo->get_by_slug( $agent_slug );

		if ( $existing ) {
			$agent_id     = (int) $existing['agent_id'];
			$display_name = $existing['agent_name'] ?? $username;
			$message      = "Agent '{$agent_slug}' config updated.";

			// Ensure intelligence_kit flag is set on pre-existing agents
			// (e.g., created by wp-coding-agents before Intelligence provisioning).
			$agent_config = $existing['agent_config'] ?? array();
			if ( empty( $agent_config['intelligence_kit'] ) ) {
				$agent_config['intelligence_kit'] = true;
				$agents_repo->update_agent( $agent_id, array( 'agent_config' => $agent_config ) );
			}
		} else {
			// Before creating a new agent, check if the current user already has
			// a default agent (e.g., 'admin', 'jdoe', etc.) created by Data Machine
			// on activation. If so, adopt it by renaming to the Intelligence slug.
			// This prevents duplicate agents for the same user.
			$owner_id    = get_current_user_id();
			$owner_agent = $agents_repo->get_by_owner_id( $owner_id );
			$adopted     = false;

			if ( $owner_agent && ! empty( $owner_agent['agent_slug'] ) && $owner_agent['agent_slug'] !== $agent_slug ) {
				$rename = Intelligence_Ability_Invoker::invoke(
					'datamachine/rename-agent',
					array(
						'old_slug' => $owner_agent['agent_slug'],
						'new_slug' => $agent_slug,
					)
				);

				if ( $rename['ok'] && ! empty( $rename['result']['success'] ) ) {
					$agent_id = (int) $owner_agent['agent_id'];
					$adopted  = true;
					$message  = sprintf(
						"Adopted existing agent '%s' as '%s'. All memory and context preserved.",
						$owner_agent['agent_slug'],
						$agent_slug
					);

					// Set intelligence_kit flag on the adopted agent.
					$agent_config                     = $owner_agent['agent_config'] ?? array();
					$agent_config['intelligence_kit'] = true;
					$agents_repo->update_agent( $agent_id, array( 'agent_config' => $agent_config ) );
				}
			}

			if ( ! $adopted ) {
				// No existing agent to adopt — create a fresh one.
				$create = Intelligence_Ability_Invoker::invoke(
					'datamachine/create-agent',
					array(
						'agent_slug'   => $agent_slug,
						'agent_name'   => $display_name,
						'owner_id'     => $owner_id,
						'agent_config' => array( 'intelligence_kit' => true ),
					)
				);

				if ( ! $create['ok'] ) {
					// Preserve the exact pre-refactor message for the
					// not-registered case (used by operator error reports).
					$error = Intelligence_Ability_Invoker::REASON_WP_ERROR === $create['reason']
						? "Failed to create agent: {$create['error']}"
						: 'datamachine/create-agent ability not available.';
					return array(
						'success' => false,
						'error'   => $error,
					);
				}

				$create_result = $create['result'];
				if ( empty( $create_result['success'] ) ) {
					$error = $create_result['error'] ?? 'Unknown error';
					return array(
						'success' => false,
						'error'   => "Failed to create agent: {$error}",
					);
				}

				$agent_id = $create_result['agent_id'] ?? 0;
				$message  = "Agent '{$agent_slug}' provisioned with SOUL.md and USER.md.";
			}
		}

		// Now that the agent exists with intelligence_kit flag, persist config.
		// This must happen after agent creation/flagging so resolve_slug() works.
		$config_updates = array();

		if ( ! empty( $input['context_servers'] ) && is_array( $input['context_servers'] ) ) {
			$config_updates['context_servers'] = $input['context_servers'];
		}

		if ( ! empty( $team ) ) {
			$config_updates['team'] = $team;
		}
		if ( ! empty( $role ) ) {
			$config_updates['role'] = $role;
		}
		if ( ! empty( $organization ) ) {
			$config_updates['organization'] = $organization;
		}
		if ( ! empty( $subscriptions ) ) {
			$config_updates['subscriptions'] = $subscriptions;
		}

		if ( ! empty( $config_updates ) ) {
			Intelligence_Config::update( $config_updates, $agent_slug );
		}

		// Write SOUL.md (scaffold only — user owns it after this).
		// Best-effort: if the write ability isn't registered the agent is
		// still provisioned and callers get a usable record.
		$soul_content = intelligence_generate_soul( $agent_slug, $display_name, $organization );
		Intelligence_Ability_Invoker::invoke(
			'datamachine/write-agent-file',
			array(
				'filename' => 'SOUL.md',
				'content'  => $soul_content,
			)
		);

		// Write USER.md.
		if ( function_exists( 'intelligence_write_user_file' ) ) {
			intelligence_write_user_file( $agent_slug );
		}

		$config = Intelligence_Config::get( $agent_slug );

		/**
		 * Fires after an agent is fully provisioned (created or updated).
		 *
		 * @param string $agent_slug Agent slug.
		 * @param int    $agent_id   Agent ID.
		 * @param array  $config     Current intelligence_config.
		 */
		do_action( 'intelligence_agent_provisioned', $agent_slug, $agent_id, $config );

		return array(
			'success'    => true,
			'agent_slug' => $agent_slug,
			'agent_id'   => $agent_id,
			'message'    => $message,
		);
	}
}
