<?php
/**
 * Corpus Get Ability.
 *
 * @package Intelligence\Abilities
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Corpus_Get_Ability {

	public const NAME      = 'intelligence/corpus-get';
	public const TOOL_NAME = 'intelligence_corpus_get';

	private static bool $registered = false;

	public function __construct() {
		if ( ! class_exists( 'WP_Ability' ) || self::$registered ) {
			return;
		}

		$this->register();
		self::register_tool();
		self::$registered = true;
	}

	public static function register_tool(): void {
		add_filter(
			'datamachine_tools',
			static function ( array $tools ): array {
				$tools[ self::TOOL_NAME ] = array(
					'_callable' => array( self::class, 'get_tool_definition' ),
					'modes'     => array( 'chat', 'pipeline' ),
					'ability'   => self::NAME,
				);
				return $tools;
			}
		);
	}

	public static function get_tool_definition(): array {
		return array(
			'class'       => self::class,
			'method'      => 'handle_tool_call',
			'description' => 'Inspect one configured retrievable corpus.',
			'parameters'  => array(
				'type'       => 'object',
				'properties' => array(
					'slug'       => array(
						'type'        => 'string',
						'description' => 'Corpus slug.',
					),
					'agent_slug' => array(
						'type'        => 'string',
						'description' => 'Agent slug. Auto-resolved if not specified.',
					),
				),
				'required'   => array( 'slug' ),
			),
		);
	}

	public static function handle_tool_call( array $parameters, array $tool_def = array() ): array {
		unset( $tool_def );
		return self::execute( $parameters );
	}

	private function register(): void {
		$register = function () {
			require_once __DIR__ . '/class-intelligence-ability-registration.php';
			Intelligence_Ability_Registration::ability(
				self::NAME,
				array(
					'label'               => __( 'Get Corpus', 'intelligence' ),
					'description'         => __( 'Inspect one configured retrievable corpus.', 'intelligence' ),
					'category'            => 'intelligence-corpus',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'slug'       => array( 'type' => 'string' ),
							'agent_slug' => array( 'type' => 'string' ),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success' => array( 'type' => 'boolean' ),
							'corpus'  => array( 'type' => 'object' ),
							'message' => array( 'type' => 'string' ),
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
		$slug = (string) ( $input['slug'] ?? '' );

		if ( '' === trim( $slug ) ) {
			return array(
				'success' => false,
				'message' => 'Corpus slug is required.',
			);
		}

		$agent_slug = (string) ( $input['agent_slug'] ?? '' );
		if ( ! Intelligence_Config::can_access_agent_slug( $agent_slug ) ) {
			return array(
				'success' => false,
				'message' => 'Corpus not found.',
			);
		}

		$corpus = Intelligence_Corpus_Config::get( $slug, $agent_slug );

		if ( null === $corpus ) {
			return array(
				'success' => false,
				'message' => 'Corpus not found.',
			);
		}

		return array(
			'success' => true,
			'corpus'  => $corpus,
		);
	}
}
