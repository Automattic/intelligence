<?php
/**
 * Agent Provision Ability
 *
 * Enables Intelligence on a Data Machine agent: the agent named by `agent`,
 * else the current user's existing agent, else a new agent created through
 * `datamachine/create-agent`. Existing agents keep their slug, name, SOUL.md
 * and USER.md; only the `intelligence_kit` flag and Intelligence config are
 * written. New agents receive the Intelligence SOUL.md/USER.md scaffold from
 * the `datamachine_scaffold_content` filters in inc/agent/identity.php.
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
			require_once __DIR__ . '/class-intelligence-ability-registration.php';
			Intelligence_Ability_Registration::ability(
				'intelligence/provision-agent',
				array(
					'label'               => __( 'Provision Intelligence Agent', 'intelligence' ),
					'description'         => __( 'Enable Intelligence on a Data Machine agent and save its Intelligence config. Targets the given agent, else the current user\'s agent, else creates a new agent with the Intelligence SOUL.md and USER.md scaffold. Existing agents keep their slug, name, SOUL.md and USER.md.', 'intelligence' ),
					'category'            => 'intelligence-agent',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'agent'           => array(
								'type'        => 'string',
								'description' => 'Slug of an existing agent to enable Intelligence on. Defaults to the current user\'s agent.',
							),
							'username'        => array(
								'type'        => 'string',
								'description' => 'Username used to name a new agent (intelligence-<username>). Defaults to the current user\'s login. Ignored for existing agents.',
							),
							'name'            => array(
								'type'        => 'string',
								'description' => 'Display name for a new agent. Defaults to username. Ignored for existing agents.',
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
		$requested_slug = sanitize_title( (string) ( $input['agent'] ?? '' ) );
		$username       = sanitize_title( (string) ( $input['username'] ?? '' ) );
		$team           = $input['team'] ?? '';
		$role           = $input['role'] ?? '';
		$organization   = $input['organization'] ?? '';
		$subscriptions  = $input['subscriptions'] ?? array();

		if ( ! Intelligence_Runtime_Capabilities::has_data_machine() || ! class_exists( '\DataMachine\Core\Database\Agents\Agents' ) ) {
			return array(
				'success'    => false,
				'error_code' => Intelligence_Runtime_Capabilities::DATA_MACHINE_REQUIRED,
				'error'      => Intelligence_Runtime_Capabilities::data_machine_required_message( 'Agent provisioning' ),
			);
		}

		$config_updates = array();
		if ( ! empty( $input['context_servers'] ) && is_array( $input['context_servers'] ) ) {
			$config_updates['context_servers'] = Intelligence_Config_Values::context_servers( $input['context_servers'] );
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

		$agents_repo = new \DataMachine\Core\Database\Agents\Agents();
		$owner_id    = get_current_user_id();

		if ( '' !== $requested_slug ) {
			$agent = $agents_repo->get_by_slug( $requested_slug );
			if ( ! $agent ) {
				return array(
					'success' => false,
					'error'   => "Agent '{$requested_slug}' not found.",
				);
			}
		} else {
			$agent = $owner_id ? $agents_repo->get_by_owner_id( $owner_id ) : null;
		}

		if ( isset( $config_updates['context_servers'] ) ) {
			require_once dirname( __DIR__ ) . '/class-intelligence-command-server-policy.php';
			$existing_servers = $agent['agent_config']['intelligence']['context_servers'] ?? array();
			$process_error    = Intelligence_Command_Server_Policy::context_servers_write_error( $existing_servers, $config_updates['context_servers'] );
			if ( null !== $process_error ) {
				return array(
					'success' => false,
					'error'   => $process_error,
				);
			}
		}

		if ( $agent && ! empty( $agent['agent_slug'] ) ) {
			$agent_slug = (string) $agent['agent_slug'];
			$agent_id   = (int) $agent['agent_id'];

			$agent_config = $agent['agent_config'] ?? array();
			if ( empty( $agent_config['intelligence_kit'] ) ) {
				$agent_config['intelligence_kit'] = true;
				$agents_repo->update_agent( $agent_id, array( 'agent_config' => $agent_config ) );
			}

			$message = "Intelligence enabled on agent '{$agent_slug}'.";
		} else {
			if ( '' === $username ) {
				$user     = wp_get_current_user();
				$username = sanitize_title( (string) ( $user->user_login ?? '' ) );
			}

			if ( '' === $username ) {
				return array(
					'success' => false,
					'error'   => 'Username is required to name a new agent.',
				);
			}

			$agent_slug   = 'intelligence-' . $username;
			$display_name = (string) ( $input['name'] ?? '' );
			$display_name = '' !== $display_name ? $display_name : $username;

			// Identity config is stored at creation so Data Machine's scaffold
			// filters render SOUL.md and USER.md with it.
			$agent_config = array( 'intelligence_kit' => true );
			if ( ! empty( $config_updates ) ) {
				$agent_config['intelligence'] = $config_updates;
			}

			$create = Intelligence_Ability_Invoker::invoke(
				'datamachine/create-agent',
				array(
					'agent_slug'   => $agent_slug,
					'agent_name'   => $display_name,
					'owner_id'     => $owner_id,
					'agent_config' => $agent_config,
				)
			);

			if ( ! $create['ok'] ) {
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

			$agent_id = (int) ( $create_result['agent_id'] ?? 0 );
			$message  = "Agent '{$agent_slug}' created with Intelligence enabled.";
		}

		if ( ! empty( $config_updates ) ) {
			Intelligence_Config::update( $config_updates, $agent_slug );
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
