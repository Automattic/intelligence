<?php
/**
 * Explain Ability.
 *
 * @package Intelligence\Abilities
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Registers the provider-neutral explain ability.
 */
final class Intelligence_Explain_Ability {

	/**
	 * Guard against duplicate registration.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * Register at the correct Abilities API lifecycle point.
	 */
	public function __construct() {
		if ( ! class_exists( 'WP_Ability' ) || self::$registered ) {
			return;
		}

		$this->register();
		self::$registered = true;
	}

	/**
	 * Register the ability.
	 */
	private function register(): void {
		$register = static function (): void {
			require_once __DIR__ . '/class-intelligence-ability-registration.php';
			Intelligence_Ability_Registration::ability(
				'intelligence/explain',
				array(
					'label'               => __( 'Explain Ref', 'intelligence' ),
					'description'         => __( 'Explain a provider-backed reference through an explicitly declared resolver and adapter.', 'intelligence' ),
					'category'            => 'intelligence-search',
					'input_schema'        => array(
						'type'                 => 'object',
						'required'             => array( 'ref' ),
						'additionalProperties' => false,
						'properties'           => array(
							'ref'        => array(
								'type'        => 'string',
								'description' => 'A provider URL, a source:id ref, or a bare id paired with source.',
							),
							'source'     => array(
								'type'        => 'string',
								'description' => 'Explicit source slug for a URL or bare id.',
							),
							'agent_slug' => array(
								'type'        => 'string',
								'description' => 'Explicit agent runtime slug.',
							),
							'server'     => array(
								'type'        => 'string',
								'description' => 'Explicit named runtime server.',
							),
							'context'    => array(
								'type'                 => 'object',
								'description'          => 'Explicit provider-owned adapter context.',
								'additionalProperties' => true,
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array_merge(
							array(
								'schema'      => array( 'type' => 'string' ),
								'success'     => array( 'type' => 'boolean' ),
								'ref'         => array( 'type' => 'string' ),
								'resolved'    => array( 'type' => 'object' ),
								'explanation' => array( 'type' => 'object' ),
								'evidence'    => array( 'type' => 'array' ),
								'access'      => array( 'type' => 'object' ),
								'metadata'    => array( 'type' => 'object' ),
								'error'       => array( 'type' => 'object' ),
							),
							Intelligence_Provider_Diagnostics::output_schema_properties()
						),
					),
					'execute_callback'    => array( self::class, 'execute' ),
					'permission_callback' => array( Intelligence_Capabilities::class, 'can_read' ),
					'meta'                => array(
						'show_in_rest' => true,
						'mcp'          => array( 'public' => true ),
						'annotations'  => array(
							'readonly'    => true,
							'destructive' => false,
						),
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
	 * Execute an explain request.
	 *
	 * @param array $input Ability input.
	 * @return array<string,mixed>
	 */
	public static function execute( array $input ): array {
		$agent_error = Intelligence_Config::agent_slug_error( (string) ( $input['agent_slug'] ?? '' ) );
		if ( null !== $agent_error ) {
			return Intelligence_Explain_Envelope::error( (string) ( $input['ref'] ?? '' ), 'agent_forbidden', $agent_error->get_error_message(), array() );
		}

		return Intelligence_Explain::run( $input );
	}
}
