<?php
/**
 * Wiki Create Ability — intelligence/wiki-create
 *
 * Create a new wiki article from markdown content. Status resolved via
 * explicit input → per-agent config → filter default.
 *
 * For identity-aware writes (find-or-update-or-create) use
 * intelligence/wiki-upsert instead.
 *
 * @package Intelligence\Abilities\Wiki
 * @since   0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-wiki-mutation-outcome.php';

class Intelligence_Wiki_Create_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-create';
	public const TOOL_NAME = 'wiki_create';

	protected static function config(): array {
		return array(
			'label'         => __( 'Create Wiki Article', 'intelligence' ),
			// Per-article checks on top of the type-level capability.
			'write_targets' => array(
				'parent'        => 'parent',
				'status'        => 'status',
				'create_status' => true,
			),
			'description'   => __( 'Create a new wiki article from markdown content under an optional parent.', 'intelligence' ),
			'input_schema'  => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'title' ),
				'properties'           => array(
					'title'      => array(
						'type'        => 'string',
						'description' => 'Article title.',
					),
					'content'    => array(
						'type'        => 'string',
						'description' => 'Markdown content.',
					),
					'parent'     => array(
						'type'        => 'string',
						'description' => 'Parent slug, slug-path, or ID. Empty or "0" for top-level. Multi-segment slash paths auto-create missing intermediate nodes as empty stubs (stamped META_AUTO_STUB). Single-segment slugs and numeric IDs fail fast when the parent does not exist.',
					),
					'status'     => array(
						'type'        => 'string',
						'description' => 'Override post status (publish, private, draft, pending). Falls through to per-agent config + filter default.',
					),
					'agent_slug' => array(
						'type'        => 'string',
						'description' => 'Optional agent slug whose wiki_default_status config applies when status is omitted.',
					),
					'readers'    => Intelligence_Wiki_Public_Read_Policy::readers_schema(),
				),
			),
			'output_schema' => array(
				'type'       => 'object',
				'properties' => array(
					'success'    => array( 'type' => 'boolean' ),
					'outcome'    => array(
						'type' => 'string',
						'enum' => array( 'rejected', 'committed', 'unknown' ),
					),
					'retry_safe' => array( 'type' => 'boolean' ),
					'error_code' => array( 'type' => 'string' ),
					'message'    => array( 'type' => 'string' ),
					'article'    => array( 'type' => 'object' ),
				),
			),
			'annotations'   => array(
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => false,
			),
			'tool'          => array(
				'description' => 'Create a new wiki article. Not idempotent — repeated calls create multiple articles. For dedupe-safe writes prefer wiki_upsert.',
				'parameters'  => array(
					'title'   => array(
						'type'        => 'string',
						'description' => 'Article title.',
					),
					'content' => array(
						'type'        => 'string',
						'description' => 'Markdown content.',
					),
					'parent'  => array(
						'type'        => 'string',
						'description' => 'Parent slug, slug-path, or ID. Multi-segment slash paths auto-create missing intermediate nodes.',
					),
					'status'  => array(
						'type'        => 'string',
						'description' => 'Optional status override.',
					),
					'readers' => Intelligence_Wiki_Public_Read_Policy::readers_schema(),
				),
				'required'    => array( 'title' ),
			),
		);
	}

	public static function execute( array $input ): array {
		$terms = empty( $input['terms'] ) ? array() : Intelligence_Wiki_Helpers::normalize_terms( $input['terms'], true, ! empty( $input['create_missing_terms'] ) );
		if ( is_wp_error( $terms ) ) {
			return Intelligence_Wiki_Helpers::terms_error( $terms );
		}
		$title = trim( (string) ( $input['title'] ?? '' ) );
		$title = str_contains( $title, '<' ) ? trim( wp_strip_all_tags( $title ) ) : $title;
		if ( '' === $title ) {
			return array(
				'success' => false,
				'message' => 'Title is required for create.',
			);
		}

		$markdown = (string) ( $input['content'] ?? '' );
		if ( '' === trim( wp_strip_all_tags( $markdown ) ) ) {
			return array(
				'success' => false,
				'message' => 'Wiki article content must not be blank. Use parent paths to create structural stubs implicitly.',
			);
		}

		// post_content stores markdown verbatim — see
		// Intelligence_Wiki_Format for the storage contract.
		$post_data = array(
			'post_type'      => 'wiki',
			'post_title'     => $title,
			'post_content'   => $markdown,
			'post_status'    => Intelligence_Wiki_Helpers::resolve_create_status( $input ),
			'comment_status' => 'closed',
			'ping_status'    => 'closed',
		);

		if ( array_key_exists( 'readers', $input ) ) {
			$readers = Intelligence_Wiki_Public_Read_Policy::readers_meta_input( $input['readers'] );
			if ( is_wp_error( $readers ) ) {
				return Intelligence_Wiki_Mutation_Outcome::from_update_result( $readers );
			}
			$post_data['meta_input'] = $readers;
		}

		// Resolve parent. Slug parents (single-segment OR slash-path)
		// auto-create missing intermediate nodes as empty stubs. Only
		// numeric IDs keep fail-fast semantics — IDs name a specific
		// post, slugs name a concept. See `resolve_write_parent()`.
		$parent_ref = trim( (string) ( $input['parent'] ?? '' ) );
		if ( '' !== $parent_ref && '0' !== $parent_ref ) {
			$parent_id = Intelligence_Wiki_Helpers::resolve_write_parent( $parent_ref, (string) $post_data['post_status'] );
			if ( is_wp_error( $parent_id ) ) {
				return array(
					'success' => false,
					'message' => "Parent not found: {$parent_ref}",
				);
			}
			$post_data['post_parent'] = (int) $parent_id;
		}

		$post_id = wp_insert_post( $post_data, true );
		$outcome = Intelligence_Wiki_Mutation_Outcome::from_update_result( $post_id, false );
		if ( empty( $outcome['success'] ) ) {
			return $outcome;
		}
		if ( is_wp_error( $post_id ) ) {
			return $outcome;
		}

		$assigned = empty( $terms ) ? true : Intelligence_Wiki_Helpers::apply_terms( (int) $post_id, $terms, 'replace' );
		if ( is_wp_error( $assigned ) ) {
			return array_merge( Intelligence_Wiki_Helpers::terms_error( $assigned ), array(
				'post_id'    => (int) $post_id,
				'retry_safe' => false,
			) );
		}
		$post = get_post( (int) $post_id );
		if ( ! $post instanceof \WP_Post ) {
			return array_merge( array( 'message' => 'Created wiki article, but its details could not be loaded.' ), $outcome );
		}

		return array_merge( array(
			'success'    => true,
			'outcome'    => 'committed',
			'retry_safe' => false,
			'message'    => "Created wiki article: {$title}",
			'article'    => Intelligence_Wiki_Helpers::format_article( $post ),
		), $outcome );
	}
}
