<?php
/**
 * Wiki Read Ability — intelligence/wiki-read
 *
 * Read a single wiki article by slug, slug-path, or numeric ID. Returns
 * the article, its markdown content, and a shallow list of children.
 *
 * @package Intelligence\Abilities\Wiki
 * @since   0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Wiki_Read_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-read';
	public const TOOL_NAME = 'wiki_read';

	protected static function config(): array {
		return array(
			'label'               => __( 'Read Wiki Article', 'intelligence' ),
			'description'         => __( 'Read a wiki article by slug, slug-path, or ID. Returns markdown content, the last editor, and children.', 'intelligence' ),
			'capability'          => Intelligence_Capabilities::read_capability(),
			'permission_callback' => array( 'Intelligence_Wiki_Public_Read_Policy', 'can_use_public_read_ability' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'slug' ),
				'properties'           => array(
					'slug'            => array(
						'type'        => 'string',
						'description' => 'Article identifier — slug, slug-path (e.g. "projects/intelligence"), or numeric ID as string.',
					),
					'status'          => array(
						'type'        => 'string',
						'description' => 'Post status filter for children (default "publish"). Use "any" to include all non-trash statuses.',
					),
					'include_history' => array(
						'type'        => 'boolean',
						'description' => 'Also return article.history: who made each change (person, and bot when one was acting), newest first, up to 100 entries.',
					),
					'agent_id'        => array(
						'type'        => 'integer',
						'description' => 'Optional Data Machine agent ID used to scope the call to that agent\'s wiki brain root.',
					),
					'agent_slug'      => array(
						'type'        => 'string',
						'description' => 'Optional agent slug used to scope the call to that agent\'s wiki brain root.',
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'success' => array( 'type' => 'boolean' ),
					'article' => array( 'type' => 'object' ),
				),
			),
			'annotations'         => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			'tool'                => array(
				'description' => 'Read a wiki article by slug, slug-path, or numeric ID. Returns the article metadata, full markdown content, and a list of direct children. Read-only.',
				'parameters'  => array(
					'slug'            => array(
						'type'        => 'string',
						'description' => 'Article identifier — slug, slug-path, or numeric ID.',
					),
					'status'          => array(
						'type'        => 'string',
						'description' => 'Optional post status filter for children.',
					),
					'include_history' => array(
						'type'        => 'boolean',
						'description' => 'Also return who made each change, newest first.',
					),
				),
				'required'    => array( 'slug' ),
			),
		);
	}

	public static function execute( array $input ): array {
		$slug = trim( $input['slug'] ?? '' );
		if ( '' === $slug ) {
			return array(
				'success' => false,
				'message' => 'Slug or ID is required for read.',
			);
		}

		$not_found = array(
			'success' => false,
			'message' => 'Wiki article not found.',
		);

		// Principals that may not see omitted pages get one response for missing,
		// unpublished, password-protected, and source-restricted articles.
		$privileged = Intelligence_Wiki_Public_Read_Policy::can_see_omitted_results();

		$post_id = Intelligence_Wiki_Helpers::resolve_article_id( $slug );
		if ( is_wp_error( $post_id ) ) {
			return $privileged ? array(
				'success' => false,
				'message' => $post_id->get_error_message(),
			) : $not_found;
		}

		$post = get_post( $post_id );
		if ( ! $post instanceof WP_Post || ! Intelligence_Wiki_Helpers::can_read_status( (string) $post->post_status ) ) {
			return $not_found;
		}

		if ( ! Intelligence_Wiki_Public_Read_Policy::can_read_limited_article( (int) $post_id ) ) {
			return $privileged ? array(
				'success' => false,
				'message' => Intelligence_Wiki_Post_Path_Resolver::not_found( $slug )->get_error_message(),
			) : $not_found;
		}

		if ( ! Intelligence_Wiki_Public_Read_Policy::can_read_wiki_result( (int) $post_id, (string) $post->post_status, $post ) ) {
			if ( ! $privileged ) {
				return $not_found;
			}

			return array(
				'success'     => false,
				'message'     => 'Wiki article cites source-restricted material and requires an authorized principal.',
				'diagnostics' => Intelligence_Wiki_Public_Read_Policy::restricted_source_diagnostics( (int) $post_id ),
			);
		}

		$scoped_root = self::scoped_wiki_brain_root( $input );
		if ( class_exists( 'Intelligence_Corpus_Governance' ) && ! Intelligence_Corpus_Governance::can_query( 'wiki', $input ) ) {
			return array(
				'success' => false,
				'message' => 'Current user cannot query the wiki corpus.',
			);
		}

		if ( '' !== $scoped_root && ! self::post_is_in_scoped_root( $post, $scoped_root ) ) {
			return self::scoped_root_denied_response( $scoped_root );
		}

		$children = get_posts( array(
			'post_type'      => 'wiki',
			'post_parent'    => $post_id,
			'post_status'    => Intelligence_Wiki_Helpers::resolve_query_status( $input ),
			'posts_per_page' => 100,
			'orderby'        => 'menu_order title',
			'order'          => 'ASC',
		) );
		$children = Intelligence_Wiki_Public_Read_Policy::filter_wiki_results( $children )['items'];

		// post_content is raw markdown — see Intelligence_Wiki_Format
		// for the storage contract and the wp_insert_post_data hook
		// that keeps it that way regardless of which write path
		// landed it in wp_posts. The content allowlist is re-applied
		// here so rows stored before write-time sanitising are never
		// returned as-is.
		$article              = Intelligence_Wiki_Helpers::format_article( $post );
		$article['content']   = Intelligence_Wiki_Helpers::stored_content( (string) $post->post_content );
		$article['sources']   = class_exists( 'Intelligence_Wiki_Provenance' ) ? Intelligence_Wiki_Provenance::get_sources( (int) $post_id ) : array();
		$article['freshness'] = class_exists( 'Intelligence_Wiki_Provenance' ) ? Intelligence_Wiki_Provenance::get_freshness( (int) $post_id ) : array();
		if ( class_exists( 'Intelligence_Wiki_Attribution' ) ) {
			$article['last_editor'] = Intelligence_Wiki_Attribution::last_editor( $post );
			if ( ! empty( $input['include_history'] ) ) {
				$article['history'] = Intelligence_Wiki_Attribution::history( $post );
			}
		}
		$article['access']   = class_exists( 'Intelligence_Access_Provenance' ) ? Intelligence_Access_Provenance::build_access(
			array(
				'principal'  => Intelligence_Access_Provenance::current_principal(),
				'provenance' => $article['sources'],
			)
		) : array();
		$article['children'] = array_map( static function ( $child ): array {
			return array(
				'id'    => $child->ID,
				'title' => $child->post_title,
				'slug'  => $child->post_name,
			);
		}, $children );

		$result = array(
			'success' => true,
			'article' => $article,
		);

		if ( class_exists( 'Intelligence_Corpus_Governance' ) ) {
			Intelligence_Corpus_Governance::record_event(
				'retrieval_read',
				array(
					'corpus'     => 'wiki',
					'query'      => $slug,
					'agent_slug' => (string) ( $input['agent_slug'] ?? '' ),
					'counts'     => array( 'results' => 1 ),
					'documents'  => array( $article ),
				)
			);
		}

		return $result;
	}
}
