<?php
/**
 * Wiki Graph Entity Search Ability.
 *
 * @package Intelligence\Abilities\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Wiki_Graph_Search_Entities_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-graph-search-entities';
	public const TOOL_NAME = 'wiki_graph_search_entities';

	protected static function config(): array {
		return array(
			'label'               => __( 'Search Wiki Graph Entities', 'intelligence' ),
			'description'         => __( 'Search extracted wiki graph entities within one wiki root.', 'intelligence' ),
			'capability'          => Intelligence_Capabilities::read_capability(),
			'permission_callback' => array( 'Intelligence_Wiki_Public_Read_Policy', 'can_use_public_read_ability' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'root' ),
				'properties'           => array(
					'root'       => array(
						'type'        => 'string',
						'description' => 'Wiki root slug, e.g. woocommerce.',
					),
					'query'      => array(
						'type'        => 'string',
						'description' => 'Optional entity ID, label, type, or alias query.',
					),
					'limit'      => array(
						'type'        => 'integer',
						'description' => 'Max results (1-100, default 20).',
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
					'success'  => array( 'type' => 'boolean' ),
					'root'     => array( 'type' => 'string' ),
					'entities' => array( 'type' => 'array' ),
					'count'    => array( 'type' => 'integer' ),
				),
			),
			'annotations'         => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			'tool'                => array(
				'description' => 'Search extracted graph entities inside one wiki root. Use this before wiki_graph_related_entities when you need a canonical entity ID. Read-only.',
				'parameters'  => array(
					'root'  => array(
						'type'        => 'string',
						'description' => 'Wiki root slug.',
					),
					'query' => array(
						'type'        => 'string',
						'description' => 'Optional entity query.',
					),
					'limit' => array(
						'type'        => 'integer',
						'description' => 'Max results.',
					),
				),
				'required'    => array( 'root' ),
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

		$limit    = max( 1, min( 100, (int) ( $input['limit'] ?? 20 ) ) );
		$query    = trim( (string) ( $input['query'] ?? '' ) );
		$filtered = Intelligence_Wiki_Public_Read_Policy::filter_graph_entities( Intelligence_Wiki_Graph_Store::search_entities( $root, $query, $limit ) );
		$entities = $filtered['items'];

		$response = array(
			'success'  => true,
			'root'     => $root,
			'query'    => $query,
			'entities' => $entities,
			'count'    => count( $entities ),
		);

		$omitted = Intelligence_Wiki_Public_Read_Policy::reportable_omitted( $filtered['omitted'] );
		if ( $omitted > 0 ) {
			$response['omitted']     = $omitted;
			$response['diagnostics'] = Intelligence_Wiki_Public_Read_Policy::omission_diagnostics( $omitted );
		}

		return $response;
	}
}
