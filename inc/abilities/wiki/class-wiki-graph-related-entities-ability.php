<?php
/**
 * Wiki Graph Related Entities Ability.
 *
 * @package Intelligence\Abilities\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Wiki_Graph_Related_Entities_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-graph-related-entities';
	public const TOOL_NAME = 'wiki_graph_related_entities';

	protected static function config(): array {
		return array(
			'label'               => __( 'Read Related Wiki Graph Entities', 'intelligence' ),
			'description'         => __( 'Read relations touching one entity within one wiki root.', 'intelligence' ),
			'capability'          => Intelligence_Capabilities::read_capability(),
			'permission_callback' => array( 'Intelligence_Wiki_Public_Read_Policy', 'can_use_public_read_ability' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'root', 'entity' ),
				'properties'           => array(
					'root'       => array(
						'type'        => 'string',
						'description' => 'Wiki root slug, e.g. woocommerce.',
					),
					'entity'     => array(
						'type'        => 'string',
						'description' => 'Entity canonical ID, label, or alias.',
					),
					'limit'      => array(
						'type'        => 'integer',
						'description' => 'Max relations (1-100, default 20).',
					),
					'agent_id'   => array(
						'type'        => 'integer',
						'description' => 'Optional Data Machine agent ID used to scope the call to that agent\'s wiki brain root.',
					),
					'agent_slug' => array(
						'type'        => 'string',
						'description' => 'Optional agent slug used to scope the call to that agent\'s wiki brain root.',
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'success'   => array( 'type' => 'boolean' ),
					'root'      => array( 'type' => 'string' ),
					'entity'    => array( 'type' => 'object' ),
					'relations' => array( 'type' => 'array' ),
					'count'     => array( 'type' => 'integer' ),
				),
			),
			'annotations'         => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			'tool'                => array(
				'description' => 'Read graph relations touching one entity inside one wiki root. Returns source/page provenance when available. Read-only.',
				'parameters'  => array(
					'root'   => array(
						'type'        => 'string',
						'description' => 'Wiki root slug.',
					),
					'entity' => array(
						'type'        => 'string',
						'description' => 'Entity canonical ID, label, or alias.',
					),
					'limit'  => array(
						'type'        => 'integer',
						'description' => 'Max relations.',
					),
				),
				'required'    => array( 'root', 'entity' ),
			),
		);
	}

	public static function execute( array $input ): array {
		$root        = Intelligence_Wiki_Graph_Store::normalize_root( (string) ( $input['root'] ?? '' ) );
		$scoped_root = self::scoped_wiki_brain_root( $input );
		if ( '' !== $scoped_root && '' !== $root && $root !== $scoped_root ) {
			return self::scoped_root_denied_response( $scoped_root );
		}
		if ( '' !== $scoped_root ) {
			$root = $scoped_root;
		}
		if ( '' === $root ) {
			return array(
				'success' => false,
				'message' => 'Known wiki root is required.',
			);
		}

		$entity = trim( (string) ( $input['entity'] ?? '' ) );
		if ( '' === $entity ) {
			return array(
				'success' => false,
				'message' => 'Entity is required.',
			);
		}

		$limit   = max( 1, min( 100, (int) ( $input['limit'] ?? 20 ) ) );
		$related = Intelligence_Wiki_Graph_Store::related_entities( $root, $entity, $limit );

		// An entity derived only from pages the principal may not read is
		// reported exactly like a missing one so its existence is not disclosed.
		$related['entity'] = Intelligence_Wiki_Public_Read_Policy::readable_graph_entity( $related['entity'] );
		if ( ! $related['entity'] ) {
			return array(
				'success' => false,
				'message' => 'Entity not found in root.',
				'root'    => $root,
			);
		}

		$relations = Intelligence_Wiki_Public_Read_Policy::filter_graph_relations( $root, $related['relations'] );

		$response = array(
			'success'   => true,
			'root'      => $root,
			'entity'    => $related['entity'],
			'relations' => $relations['items'],
			'count'     => count( $relations['items'] ),
		);

		$omitted = Intelligence_Wiki_Public_Read_Policy::reportable_omitted( $relations['omitted'] );
		if ( $omitted > 0 ) {
			$response['omitted']     = $omitted;
			$response['diagnostics'] = Intelligence_Wiki_Public_Read_Policy::omission_diagnostics( $omitted );
		}

		return $response;
	}
}
