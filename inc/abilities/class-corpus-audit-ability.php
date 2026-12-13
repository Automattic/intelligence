<?php
/**
 * Corpus audit ability.
 *
 * @package Intelligence\Abilities
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read recent scrubbed corpus audit events.
 */
class Intelligence_CorpusAuditAbility {

	private static bool $registered = false;

	public function __construct() {
		if ( ! class_exists( 'WP_Ability' ) || self::$registered ) {
			return;
		}

		$this->register();
		self::$registered = true;
	}

	private function register(): void {
		$register = function (): void {
			require_once __DIR__ . '/class-intelligence-ability-registration.php';
			Intelligence_Ability_Registration::ability(
				'intelligence/corpus-audit',
				array(
					'label'               => __( 'Corpus Audit Events', 'intelligence' ),
					'description'         => __( 'Inspect scrubbed retrieval and model-answer audit events without raw content.', 'intelligence' ),
					'category'            => 'intelligence-governance',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'corpus' => array( 'type' => 'string' ),
							'type'   => array( 'type' => 'string' ),
							'limit'  => array(
								'type'    => 'integer',
								'minimum' => 1,
								'maximum' => 200,
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success' => array( 'type' => 'boolean' ),
							'events'  => array( 'type' => 'array' ),
							'count'   => array( 'type' => 'integer' ),
						),
					),
					'execute_callback'    => array( self::class, 'execute' ),
					'permission_callback' => fn() => current_user_can( 'manage_options' ),
					'meta'                => array(
						'show_in_rest' => true,
						'mcp'          => array( 'public' => false ),
						'annotations'  => array(
							'readonly'    => true,
							'destructive' => false,
							'idempotent'  => true,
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

	public static function execute( array $input ): array {
		$events = Intelligence_Corpus_Governance::audit_events( $input );
		return array(
			'success' => true,
			'events'  => $events,
			'count'   => count( $events ),
		);
	}
}
