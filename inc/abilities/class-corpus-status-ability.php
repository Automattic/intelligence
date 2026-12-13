<?php
/**
 * Corpus status ability.
 *
 * @package Intelligence\Abilities
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Read-only corpus index status inspection.
 */
class Intelligence_CorpusStatusAbility {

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
				'intelligence/corpus-status',
				array(
					'label'               => __( 'Corpus Status', 'intelligence' ),
					'description'         => __( 'Inspect registered corpus governance metadata and index document states without returning raw content.', 'intelligence' ),
					'category'            => 'intelligence-governance',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'corpus'            => array( 'type' => 'string' ),
							'include_documents' => array( 'type' => 'boolean' ),
							'limit'             => array(
								'type'    => 'integer',
								'minimum' => 1,
								'maximum' => 500,
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success' => array( 'type' => 'boolean' ),
							'corpora' => array( 'type' => 'array' ),
							'count'   => array( 'type' => 'integer' ),
						),
					),
					'execute_callback'    => array( self::class, 'execute' ),
					'permission_callback' => fn() => current_user_can( 'manage_options' ),
					'meta'                => array(
						'show_in_rest' => true,
						'mcp'          => array( 'public' => true ),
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
		return Intelligence_Corpus_Governance::status( $input );
	}
}
