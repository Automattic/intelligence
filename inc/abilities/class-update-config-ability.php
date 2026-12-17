<?php
/**
 * Update Config Ability
 *
 * Centralizes Intelligence config mutation. All surfaces (REST, CLI, DM tools,
 * MCP) delegate here — zero duplicated config logic.
 *
 * @package Intelligence\Abilities
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../class-intelligence-config-values.php';
require_once __DIR__ . '/../class-intelligence-config-redaction.php';

class Intelligence_UpdateConfigAbility {

	public const NAME      = 'intelligence/update-config';
	public const TOOL_NAME = 'intelligence_update_config';

	private static bool $registered = false;

	/**
	 * Get allowed string config keys.
	 *
	 * Empty by default — keys register themselves from their owning module
	 * via the `intelligence_config_string_keys` filter. For example,
	 * `inc/agent/identity.php` registers `team`, `role`, `organization`
	 * because it is the actual consumer that writes them into USER.md /
	 * SOUL.md. Module-owned keys (wiki's `wiki_default_status`, etc.)
	 * follow the same filter pattern from their own module file.
	 *
	 * Keeping `Intelligence_Config` ignorant of any specific field avoids
	 * the drift that hardcoded central allow-lists invite (the same drift
	 * that historically hid the identity-field flag bug for two minor
	 * versions and left the chat tool's parameter list permanently out
	 * of sync).
	 *
	 * @return array
	 */
	public static function allowed_string_keys(): array {
		return apply_filters( 'intelligence_config_string_keys', array() );
	}

	/**
	 * Identity string keys rendered into USER.md.
	 *
	 * @return string[]
	 */
	private static function identity_label_keys(): array {
		return array( 'team', 'role', 'organization' );
	}

	/**
	 * Get allowed array config keys. Filterable via 'intelligence_config_array_keys'.
	 *
	 * @return array
	 */
	public static function allowed_array_keys(): array {
		return apply_filters( 'intelligence_config_array_keys', array( 'subscriptions' ) );
	}

	/**
	 * Get allowed object config keys. Filterable via 'intelligence_config_object_keys'.
	 *
	 * Object keys are stored as associative arrays with recursively sanitized string values.
	 *
	 * @return array
	 */
	public static function allowed_object_keys(): array {
		return apply_filters( 'intelligence_config_object_keys', array( 'context_servers' ) );
	}

	public function __construct() {
		if ( ! class_exists( 'WP_Ability' ) || self::$registered ) {
			return;
		}

		$this->register();
		self::register_tool();
		self::$registered = true;
	}

	/**
	 * Register the ability as a Data Machine pipeline + chat tool.
	 *
	 * Mirrors the wiki abilities' direct-registration pattern. The
	 * `ability` key lets DM resolve the backing WP_Ability for
	 * category-based policy filtering.
	 *
	 * @since 1.0.0
	 */
	public static function register_tool(): void {
		add_filter(
			'datamachine_tools',
			static function ( array $tools ): array {
				$tools[ self::TOOL_NAME ] = array(
					'_callable'                => array( self::class, 'get_tool_definition' ),
					'modes'                    => array( 'chat', 'pipeline' ),
					'ability'                  => self::NAME,
					// Config writes are opt-in for pipeline AI steps.
					'requires_pipeline_opt_in' => true,
				);
				return $tools;
			}
		);
	}

	public static function get_tool_definition(): array {
		return array(
			'class'                    => self::class,
			'method'                   => 'handle_tool_call',
			'mutating'                 => true,
			'requires_pipeline_opt_in' => true,
			'description'              => 'Update Intelligence operational config — team, role, and subscriptions. Regenerates context files automatically.',
			'parameters'               => array(
				'team'          => array(
					'type'        => 'string',
					'required'    => false,
					'description' => 'Team name (e.g., "Platform").',
				),
				'role'          => array(
					'type'        => 'string',
					'required'    => false,
					'description' => 'Job role (e.g., "Developer").',
				),
				'subscriptions' => array(
					'type'        => 'string',
					'required'    => false,
					'description' => 'JSON array of subscription objects, each with provider, type, and target keys.',
				),
			),
		);
	}

	/**
	 * Pipeline/chat tool entry point.
	 *
	 * AI tool callers can only pass scalars/strings, so `subscriptions`
	 * arrives here as a JSON-encoded string. Decode it before
	 * delegating to `execute()`.
	 *
	 * @since 1.0.0
	 *
	 * @param array $parameters AI-supplied tool parameters.
	 * @param array $tool_def   DM-supplied tool definition (unused).
	 * @return array
	 */
	public static function handle_tool_call( array $parameters, array $tool_def = array() ): array {
		unset( $tool_def );
		$input = array();

		foreach ( array( 'team', 'role', 'agent_slug' ) as $key ) {
			if ( ! empty( $parameters[ $key ] ) ) {
				$input[ $key ] = $parameters[ $key ];
			}
		}

		if ( ! empty( $parameters['subscriptions'] ) && is_string( $parameters['subscriptions'] ) ) {
			$decoded = json_decode( $parameters['subscriptions'], true );

			if ( is_array( $decoded ) ) {
				$input['subscriptions'] = $decoded;
			}
		} elseif ( ! empty( $parameters['subscriptions'] ) && is_array( $parameters['subscriptions'] ) ) {
			$input['subscriptions'] = $parameters['subscriptions'];
		}

		$result = self::execute( $input );

		// Tool results enter the model context: never include context-server details.
		if ( isset( $result['config'] ) && is_array( $result['config'] ) ) {
			$result['config'] = Intelligence_Config_Redaction::tool_projection( $result['config'] );
		}

		return $result;
	}

	private function register(): void {
		$register = function () {
			require_once __DIR__ . '/class-intelligence-ability-registration.php';
			Intelligence_Ability_Registration::ability(
				'intelligence/update-config',
				array(
					'label'               => __( 'Update Intelligence Config', 'intelligence' ),
					'description'         => __( 'Update Intelligence operational config — team, role, and subscriptions. Regenerates USER.md as needed.', 'intelligence' ),
					'category'            => 'intelligence-config',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'team'            => array(
								'type'        => 'string',
								'description' => 'Team name (e.g., "Platform").',
							),
							'role'            => array(
								'type'        => 'string',
								'description' => 'Job role (e.g., "Developer").',
							),
							'context_servers' => array(
								'type'        => 'object',
								'description' => 'Named context servers map. Keys are server names (e.g., "example", "wporg"), values are server config objects (command, args, proxy, tool names, hydration_hosts, etc.).',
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
							'agent_slug'      => array(
								'type'        => 'string',
								'description' => 'Agent slug. Auto-resolved if not specified.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success' => array( 'type' => 'boolean' ),
							'config'  => array( 'type' => 'object' ),
							'message' => array( 'type' => 'string' ),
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
	 * Execute config update.
	 *
	 * @param array $input Partial config — any of team, role, subscriptions.
	 * @return array Updated config result.
	 */
	public static function execute( array $input ): array {
		$agent_slug  = (string) ( $input['agent_slug'] ?? '' );
		$agent_error = Intelligence_Config::agent_slug_error( $agent_slug );
		if ( null !== $agent_error ) {
			return array(
				'success' => false,
				'message' => $agent_error->get_error_message(),
			);
		}

		$config     = Intelligence_Config::get( $agent_slug );
		$agent_slug = $config['agent_slug'] ?? $agent_slug;
		$updated    = false;

		$old_team = $config['team'] ?? '';
		$old_role = $config['role'] ?? '';

		foreach ( self::allowed_string_keys() as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$value = sanitize_text_field( (string) $input[ $key ] );
				// Identity labels are rendered into USER.md: keep them short plain text.
				if ( in_array( $key, self::identity_label_keys(), true ) ) {
					$value = Intelligence_Config_Values::label( $value );
				}
				$config[ $key ] = $value;
				$updated        = true;
			}
		}

		// Handle object keys (e.g. context_servers) — sanitize string values recursively.
		foreach ( self::allowed_object_keys() as $key ) {
			if ( array_key_exists( $key, $input ) && is_array( $input[ $key ] ) ) {
				// Redacted placeholders from a config response keep the stored value.
				// Context-server credentials are kept only while the server destination is unchanged.
				$input[ $key ]  = 'context_servers' === $key
					? Intelligence_Config_Redaction::restore_servers( $input[ $key ], $config[ $key ] ?? array() )
					: Intelligence_Config_Redaction::restore( $input[ $key ], $config[ $key ] ?? array() );
				$config[ $key ] = self::sanitize_object_recursive( $input[ $key ] );
				if ( 'context_servers' === $key ) {
					$config[ $key ] = Intelligence_Config_Values::context_servers( $config[ $key ] );
					require_once dirname( __DIR__ ) . '/class-intelligence-command-server-policy.php';
					$process_error = Intelligence_Command_Server_Policy::context_servers_write_error( Intelligence_Config::get( $agent_slug )['context_servers'] ?? array(), $config[ $key ] );
					if ( null !== $process_error ) {
						return array(
							'success' => false,
							'message' => $process_error,
						);
					}
				}
				$updated = true;
			}
		}

		foreach ( self::allowed_array_keys() as $key ) {
			if ( array_key_exists( $key, $input ) ) {
				$raw = (array) $input[ $key ];

				$sanitized = array();
				foreach ( $raw as $item ) {
					if ( is_array( $item ) && isset( $item['provider'], $item['type'], $item['target'] ) ) {
						$item = Intelligence_Config_Values::subscription(
							array(
								'provider' => sanitize_text_field( (string) $item['provider'] ),
								'type'     => sanitize_text_field( (string) $item['type'] ),
								'target'   => sanitize_text_field( (string) $item['target'] ),
							)
						);
						if ( null !== $item ) {
							$sanitized[] = $item;
						}
					}
				}

				$config[ $key ] = $sanitized;
				$updated        = true;
			}
		}

		if ( ! $updated ) {
			return array(
				'success' => false,
				'config'  => Intelligence_Config_Redaction::redact( $config ),
				'message' => 'No recognized config keys provided. Use: team, role, subscriptions, context_servers.',
			);
		}

		// Build partial update from allowed keys only (don't re-persist agent_slug).
		$partial = array();
		foreach ( self::allowed_string_keys() as $key ) {
			if ( array_key_exists( $key, $config ) ) {
				$partial[ $key ] = $config[ $key ];
			}
		}
		foreach ( self::allowed_object_keys() as $key ) {
			if ( array_key_exists( $key, $config ) ) {
				$partial[ $key ] = $config[ $key ];
			}
		}
		foreach ( self::allowed_array_keys() as $key ) {
			if ( array_key_exists( $key, $config ) ) {
				$partial[ $key ] = $config[ $key ];
			}
		}

		Intelligence_Config::update( $partial, $agent_slug );

		/**
		 * Fires after intelligence config is updated.
		 *
		 * @param string $agent_slug Agent slug.
		 * @param array  $config     Updated intelligence config.
		 */
		do_action( 'intelligence_agent_configured', $agent_slug, $config );

		$team_changed          = ( $config['team'] ?? '' ) !== $old_team;
		$role_changed          = ( $config['role'] ?? '' ) !== $old_role;
		$team_or_role_provided = array_key_exists( 'team', $input ) || array_key_exists( 'role', $input );

		if ( ( $team_changed || $role_changed || $team_or_role_provided ) && function_exists( 'intelligence_write_user_file' ) ) {
			intelligence_write_user_file( $agent_slug );
		}

		return array(
			'success' => true,
			'config'  => Intelligence_Config_Redaction::redact( $config ),
			'message' => 'Config updated.',
		);
	}

	/**
	 * Recursively sanitize an associative array: sanitize string values,
	 * preserve arrays (indexed and associative).
	 *
	 * @param array $data Input data.
	 * @return array Sanitized data.
	 */
	private static function sanitize_object_recursive( array $data ): array {
		$sanitized = array();

		foreach ( $data as $key => $value ) {
			if ( is_string( $value ) ) {
				$sanitized[ $key ] = sanitize_text_field( $value );
			} elseif ( is_array( $value ) ) {
				$sanitized[ $key ] = self::sanitize_object_recursive( $value );
			} else {
				$sanitized[ $key ] = $value;
			}
		}

		return $sanitized;
	}
}
