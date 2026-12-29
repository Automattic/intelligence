<?php
/**
 * Read Ability
 *
 * Unified hydration verb — the companion to `intelligence/search`.
 * Given a URL, a `<source>:<id>` ref, or a local-scheme prefix (wiki:,
 * memory:), `intelligence/read` returns the full body content
 * wrapped in a consistent envelope regardless of where the content
 * lives.
 *
 * Local refs delegate to the existing `intelligence/wiki-read` and
 * `datamachine/get-agent-memory` abilities.
 * Remote refs dispatch through `Intelligence_Read_Remote` and the
 * convention-driven tool resolver.
 *
 * @package Intelligence\Abilities
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Intelligence_ReadAbility
 *
 * @since 1.0.0
 */
class Intelligence_ReadAbility {

	/**
	 * Guard against double registration.
	 *
	 * @var bool
	 */
	private static bool $registered = false;

	/**
	 * Constructor.
	 */
	public function __construct() {
		if ( ! class_exists( 'WP_Ability' ) || self::$registered ) {
			return;
		}

		$this->register();
		self::$registered = true;
	}

	/**
	 * Register the ability with the Abilities API.
	 */
	private function register(): void {
		$register = function () {
			require_once __DIR__ . '/class-intelligence-ability-registration.php';
			Intelligence_Ability_Registration::ability(
				'intelligence/read',
				array(
					'label'               => __( 'Read (Hydrate Ref)', 'intelligence' ),
					'description'         => __( 'Hydrate a ref (URL, <source>:<id>, or wiki:/memory: scheme) into its full body content. Pair with intelligence/search — search finds the ref, read fetches the body. Local refs delegate to the wiki/memory abilities; remote refs dispatch through the configured MCP providers via convention-driven tool resolution.', 'intelligence' ),
					'category'            => 'intelligence-search',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'ref'        => array(
								'type'        => 'string',
								'description' => 'A URL, a <source>:<id> ref, or a local scheme (wiki:<slug>, memory:<file>).',
							),
							'refs'       => array(
								'type'        => 'array',
								'description' => 'Bulk hydration — any number of refs. Mutually exclusive with `ref` only conceptually; mixing is allowed and both lists are deduped into one call.',
								'items'       => array( 'type' => 'string' ),
							),
							'source'     => array(
								'type'        => 'string',
								'description' => 'Force dispatch to this source slug (applies to every ref). Provider-declared read resolver rules still run for URL param-building.',
							),
							'agent_slug' => array(
								'type'        => 'string',
								'description' => 'Agent slug. Auto-resolved if not specified.',
							),
							'server'     => array(
								'type'        => 'string',
								'description' => 'Named context server key (e.g., "example", "wporg"). Empty = try every configured server and return the first success.',
							),
							'extra'      => array(
								'type'        => 'object',
								'description' => 'Tool-level passthrough hints (e.g. depth for page fetchers, section for memory, comments/thread for chat sources, or after/before YYYY-MM-DD ranges with a provider-owned time_column). Keys are mapped to whatever matching param the chosen tool exposes; unrecognized keys are dropped.',
							),
						),
					),
					'output_schema'       => array(
						'type'        => 'object',
						'description' => 'Either a single-item envelope (one ref) or a bulk envelope with an `items` array.',
						'properties'  => array(
							'success'     => array( 'type' => 'boolean' ),
							'ref'         => array( 'type' => 'string' ),
							'resolved'    => array(
								'type'       => 'object',
								'properties' => array(
									'source'       => array( 'type' => 'string' ),
									'source_label' => array( 'type' => 'string' ),
									'id'           => array( 'type' => 'string' ),
									'url'          => array( 'type' => 'string' ),
									'tool'         => array( 'type' => 'string' ),
									'via'          => array( 'type' => 'string' ),
								),
							),
							'title'       => array( 'type' => 'string' ),
							'body'        => array( 'type' => 'string' ),
							'body_format' => array( 'type' => 'string' ),
							'evidence'    => array(
								'type'        => 'object',
								'description' => 'Optional provider-neutral semantic evidence descriptor. `schema` and `projection` identify the body representation for consumers that require a specific evidence corpus.',
								'properties'  => array(
									'schema'     => array( 'type' => 'string' ),
									'projection' => array( 'type' => 'string' ),
								),
							),
							'timestamp'   => array( 'type' => 'string' ),
							'author'      => array( 'type' => 'string' ),
							'access'      => array(
								'type'        => 'object',
								'description' => 'Provider-neutral principal, source_visibility, provenance, and diagnostics metadata for permission-safe citations.',
							),
							'metadata'    => array( 'type' => 'object' ),
							'attachments' => array( 'type' => 'array' ),
							'children'    => array( 'type' => 'array' ),
							'items'       => array(
								'type'        => 'array',
								'description' => 'Present only for bulk calls (>1 ref).',
							),
							'stats'       => array(
								'type'        => 'object',
								'description' => 'Bulk call summary: total, ok, errors.',
							),
							'providers'   => array(
								'type'        => 'array',
								'description' => 'Structured source/provider availability and capability diagnostics.',
							),
							'diagnostics' => array(
								'type'        => 'array',
								'description' => 'Actionable source/provider diagnostics using canonical severity, code, provider, server, message, and next_commands fields.',
							),
							'error'       => array( 'type' => 'string' ),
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

	/**
	 * Execute the read ability.
	 *
	 * @param array $input Ability input.
	 * @return array
	 */
	public static function execute( array $input ): array {
		$ref  = isset( $input['ref'] ) ? (string) $input['ref'] : '';
		$refs = isset( $input['refs'] ) && is_array( $input['refs'] ) ? $input['refs'] : array();

		if ( '' === trim( $ref ) && empty( $refs ) ) {
			return Intelligence_Read_Envelope::error( '', 'Ref is required — pass `ref` or `refs`.' );
		}

		$agent_error = Intelligence_Config::agent_slug_error( (string) ( $input['agent_slug'] ?? '' ) );
		if ( null !== $agent_error ) {
			return Intelligence_Read_Envelope::error( $ref, $agent_error->get_error_message() );
		}

		return Intelligence_Read::run(
			array(
				'ref'        => $ref,
				'refs'       => $refs,
				'source'     => (string) ( $input['source'] ?? '' ),
				'agent_slug' => (string) ( $input['agent_slug'] ?? '' ),
				'server_key' => (string) ( $input['server'] ?? '' ),
				'extra'      => is_array( $input['extra'] ?? null ) ? $input['extra'] : array(),
			)
		);
	}
}
