<?php
/**
 * Wiki List Ability — intelligence/wiki-list
 *
 * Flat, paginated list of wiki articles with optional provenance
 * (agent/pipeline) and status filters. Complements wiki-tree and
 * wiki-search.
 *
 * @package Intelligence\Abilities\Wiki
 * @since   0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Wiki_List_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-list';
	public const TOOL_NAME = 'wiki_list';

	protected static function config(): array {
		return array(
			'label'               => __( 'List Wiki Articles', 'intelligence' ),
			'description'         => __( 'Flat paginated list of wiki articles with optional agent/pipeline/status filters, provenance metadata, and the last editor.', 'intelligence' ),
			'capability'          => Intelligence_Capabilities::read_capability(),
			'permission_callback' => array( 'Intelligence_Wiki_Public_Read_Policy', 'can_use_public_read_ability' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'limit'      => array(
						'type'        => 'integer',
						'description' => 'Max results (1-100, default 20).',
					),
					'offset'     => array(
						'type'        => 'integer',
						'description' => 'Pagination offset (default 0).',
					),
					'orderby'    => array(
						'type'        => 'string',
						'enum'        => array( 'modified', 'title', 'created' ),
						'description' => 'Sort field. Default "modified".',
					),
					'agent'      => array(
						'type'        => 'string',
						'description' => 'Filter to articles produced by this agent (slug or numeric ID).',
					),
					'pipeline'   => array(
						'type'        => 'string',
						'description' => 'Filter to articles produced by this pipeline (name or numeric ID).',
					),
					'status'     => array(
						'type'        => 'string',
						'description' => 'Post status filter (default "publish"; accepts "any").',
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
					'success' => array( 'type' => 'boolean' ),
					'filters' => array( 'type' => 'object' ),
					'results' => array( 'type' => 'array' ),
					'count'   => array( 'type' => 'integer' ),
				),
			),
			'annotations'         => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			'tool'                => array(
				'description' => 'List wiki articles with optional agent/pipeline/status filters. Returns articles plus a filter-summary for traceability. Paginate with limit (max 100) + offset. Read-only.',
				'parameters'  => array(
					'limit'    => array(
						'type'        => 'integer',
						'description' => 'Max articles (1-100, default 20).',
					),
					'offset'   => array(
						'type'        => 'integer',
						'description' => 'Pagination offset.',
					),
					'orderby'  => array(
						'type' => 'string',
						'enum' => array( 'modified', 'title', 'created' ),
					),
					'agent'    => array(
						'type'        => 'string',
						'description' => 'Agent slug or ID.',
					),
					'pipeline' => array(
						'type'        => 'string',
						'description' => 'Pipeline name or ID.',
					),
					'status'   => array(
						'type'        => 'string',
						'description' => 'Post status filter.',
					),
				),
			),
		);
	}

	public static function execute( array $input ): array {
		$terms = Intelligence_Wiki_Helpers::normalize_terms( $input['terms'] ?? array() );
		if ( is_wp_error( $terms ) ) {
			return Intelligence_Wiki_Helpers::terms_error( $terms );
		}
		$limit       = (int) ( $input['limit'] ?? 20 );
		$limit       = max( 1, min( $limit, 100 ) );
		$offset      = max( 0, (int) ( $input['offset'] ?? 0 ) );
		$scoped_root = self::scoped_wiki_brain_root( $input );

		$orderby_input             = is_string( $input['orderby'] ?? null ) ? strtolower( trim( $input['orderby'] ) ) : 'modified';
		$orderby_map               = array(
			'modified' => array( 'modified', 'DESC' ),
			'title'    => array( 'title', 'ASC' ),
			'created'  => array( 'date', 'DESC' ),
		);
		[ $orderby_wp, $order_wp ] = $orderby_map[ $orderby_input ] ?? $orderby_map['modified'];

		$flow_ids = Intelligence_Wiki_Helpers::resolve_provenance_flow_ids( $input );
		if ( is_wp_error( $flow_ids ) ) {
			return array(
				'success' => false,
				'message' => $flow_ids->get_error_message(),
			);
		}

		$describe = Intelligence_Wiki_Helpers::describe_list_filters( $input );

		if ( is_array( $flow_ids ) && empty( $flow_ids ) ) {
			return array(
				'success' => true,
				'filters' => $describe,
				'results' => array(),
				'count'   => 0,
			);
		}

		$query_args = array(
			'post_type'      => 'wiki',
			'post_status'    => Intelligence_Wiki_Helpers::resolve_query_status( $input ),
			'posts_per_page' => $limit,
			'offset'         => $offset,
			'orderby'        => $orderby_wp,
			'order'          => $order_wp,
			'no_found_rows'  => true,
		);

		if ( '' !== $scoped_root ) {
			$root_id = Intelligence_Wiki_Helpers::resolve_article_id( $scoped_root );
			if ( is_wp_error( $root_id ) ) {
				$describe['root'] = $scoped_root;

				return array(
					'success' => true,
					'filters' => $describe,
					'results' => array(),
					'count'   => 0,
				);
			}

			$query_args['post__in'] = Intelligence_Wiki_Helpers::expand_parent_subtree( (int) $root_id );
			$describe['root']       = $scoped_root;
		}

		if ( is_array( $flow_ids ) ) {
			$query_args['meta_query'] = array(
				array(
					'key'     => '_datamachine_post_flow_id',
					'value'   => $flow_ids,
					'compare' => 'IN',
				),
			);
		}

		$query_args['tax_query'] = Intelligence_Wiki_Helpers::terms_query( $terms );
		$posts                   = get_posts( $query_args );
		$results                 = array();
		$omitted                 = 0;
		foreach ( $posts as $post ) {
			if ( ! Intelligence_Wiki_Public_Read_Policy::can_read_wiki_result( (int) $post->ID, (string) $post->post_status, $post ) ) {
				++$omitted;
				continue;
			}
			$article               = Intelligence_Wiki_Helpers::format_article( $post );
			$article['provenance'] = Intelligence_Wiki_Helpers::resolve_post_provenance( $post->ID );
			if ( class_exists( 'Intelligence_Wiki_Attribution' ) ) {
				$article['last_editor'] = Intelligence_Wiki_Attribution::last_editor( $post );
			}
			$results[] = $article;
		}

		$response = array(
			'success' => true,
			'filters' => $describe,
			'results' => $results,
			'count'   => count( $results ),
		);

		$omitted = Intelligence_Wiki_Public_Read_Policy::reportable_omitted( $omitted );
		if ( $omitted > 0 ) {
			$response['omitted']     = $omitted;
			$response['diagnostics'] = Intelligence_Wiki_Public_Read_Policy::omission_diagnostics( $omitted );
		}

		return $response;
	}
}
