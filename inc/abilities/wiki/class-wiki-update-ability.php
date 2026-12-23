<?php
/**
 * Wiki Update Ability — intelligence/wiki-update
 *
 * Update an existing wiki article in place. Accepts partial updates —
 * title, content, parent, and status are all optional.
 *
 * @package Intelligence\Abilities\Wiki
 * @since   0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-wiki-mutation-outcome.php';

class Intelligence_Wiki_Update_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-update';
	public const TOOL_NAME = 'wiki_update';

	protected static function config(): array {
		return array(
			'label'         => __( 'Update Wiki Article', 'intelligence' ),
			// Per-article checks on top of the type-level capability.
			'write_targets' => array(
				'target' => 'slug',
				'parent' => 'parent',
				'status' => 'status',
			),
			'description'   => __( 'Update an existing wiki article. Requires slug/path/ID.', 'intelligence' ),
			'input_schema'  => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'slug' ),
				'properties'           => array(
					'slug'    => array(
						'type'        => 'string',
						'description' => 'Article identifier — slug, slug-path, or numeric ID.',
					),
					'title'   => array(
						'type'        => 'string',
						'description' => 'New title (optional).',
					),
					'content' => array(
						'type'        => 'string',
						'description' => 'New markdown content (optional).',
					),
					'parent'  => array(
						'type'        => 'string',
						'description' => 'New parent (slug, slug-path, ID, or "0" for top-level). Multi-segment slash paths auto-create missing intermediate nodes as empty stubs. Single-segment slugs and numeric IDs fail fast when the parent does not exist.',
					),
					'status'  => array(
						'type'        => 'string',
						'description' => 'New post status (publish, private, draft, pending).',
					),
					'preview' => array(
						'type'        => 'boolean',
						'description' => 'When true, stage a preview via agents/resolve-pending-action instead of applying immediately.',
					),
					'readers' => Intelligence_Wiki_Public_Read_Policy::readers_schema(),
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
				'destructive' => true,
				'idempotent'  => true,
			),
			'tool'          => array(
				'description' => 'Update an existing wiki article. All fields other than slug are optional — pass only what changes. Pass preview=true to stage for user approval via resolve_pending_action.',
				'parameters'  => array(
					'slug'    => array(
						'type'        => 'string',
						'description' => 'Article identifier.',
					),
					'title'   => array(
						'type'        => 'string',
						'description' => 'New title.',
					),
					'content' => array(
						'type'        => 'string',
						'description' => 'Markdown content.',
					),
					'parent'  => array(
						'type'        => 'string',
						'description' => 'New parent.',
					),
					'status'  => array(
						'type'        => 'string',
						'description' => 'Post status.',
					),
					'preview' => array(
						'type'        => 'boolean',
						'description' => 'Stage for approval instead of applying.',
					),
					'readers' => Intelligence_Wiki_Public_Read_Policy::readers_schema(),
				),
				'required'    => array( 'slug' ),
			),
		);
	}

	public static function execute( array $input ): array {
		$mode = $input['terms_mode'] ?? 'replace';
		if ( ! in_array( $mode, array( 'replace', 'merge' ), true ) ) {
			return array(
				'success' => false,
				'code'    => 'invalid_terms_mode',
				'message' => 'Use replace or merge.',
			);
		}
		$terms = empty( $input['terms'] ) ? array() : Intelligence_Wiki_Helpers::normalize_terms( $input['terms'], true, ! empty( $input['create_missing_terms'] ) );
		if ( is_wp_error( $terms ) ) {
			return Intelligence_Wiki_Helpers::terms_error( $terms );
		}
		$slug = trim( $input['slug'] ?? '' );
		if ( '' === $slug ) {
			return array(
				'success' => false,
				'message' => 'Slug or ID is required for update.',
			);
		}

		$status = null;
		if ( isset( $input['status'] ) ) {
			$status = Intelligence_Wiki_Helpers::sanitize_write_status( $input['status'] );
			if ( null === $status ) {
				return array(
					'success' => false,
					'message' => "Invalid status '{$input['status']}'. Use a single WordPress post status (e.g. publish, private, draft, pending).",
				);
			}
		}

		$post_id = Intelligence_Wiki_Helpers::resolve_article_id( $slug );
		if ( is_wp_error( $post_id ) ) {
			return array(
				'success' => false,
				'message' => $post_id->get_error_message(),
			);
		}

		$post = get_post( $post_id );
		if ( ! $post ) {
			return array(
				'success' => false,
				'message' => "Wiki article not found: {$slug}",
			);
		}

		$post_data = array( 'ID' => $post_id );

		if ( isset( $input['title'] ) ) {
			$title                   = (string) $input['title'];
			$post_data['post_title'] = str_contains( $title, '<' ) ? trim( wp_strip_all_tags( $title ) ) : $title;
		}

		if ( isset( $input['content'] ) ) {
			// post_content stores markdown verbatim — see
			// Intelligence_Wiki_Format for the storage contract.
			$post_data['post_content'] = (string) $input['content'];
		}

		if ( null !== $status ) {
			$post_data['post_status'] = $status;
		}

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
		if ( isset( $input['parent'] ) ) {
			$parent_ref = (string) $input['parent'];
			if ( '' === $parent_ref || '0' === $parent_ref ) {
				$post_data['post_parent'] = 0;
			} else {
				$parent_id = Intelligence_Wiki_Helpers::resolve_write_parent( $parent_ref, null !== $status ? $status : (string) $post->post_status );
				if ( is_wp_error( $parent_id ) ) {
					return array(
						'success' => false,
						'message' => "Parent not found: {$input['parent']}",
					);
				}
				$post_data['post_parent'] = (int) $parent_id;
			}
		}

		// Preview mode: stage the invocation for user approval before applying.
		// All validation above has already run so the previewed edit is the
		// same edit the apply path will execute — we don't stage invalid input.
		if ( ! empty( $input['preview'] ) ) {
			$apply_input = $input;
			unset( $apply_input['preview'] );

			// post_content is raw markdown — see Intelligence_Wiki_Format.
			$original_md = (string) $post->post_content;
			$new_md      = isset( $input['content'] )
				? (string) $input['content']
				: $original_md;

			return self::stage_preview(
				array(
					'post_id'             => $post_id,
					'kind'                => 'wiki_update',
					'summary'             => sprintf( 'Update wiki article: %s', $post->post_title ) . ( isset( $post_data['meta_input'] ) ? ' (changes who may read it)' : '' ),
					'diff_type'           => 'edit',
					'original_content'    => $original_md,
					'replacement_content' => $new_md,
					'apply_input'         => $apply_input,
				)
			);
		}

		$result  = wp_update_post( $post_data, true );
		$outcome = Intelligence_Wiki_Mutation_Outcome::from_update_result( $result );
		if ( empty( $outcome['success'] ) ) {
			return $outcome;
		}

		$assigned = empty( $terms ) ? true : Intelligence_Wiki_Helpers::apply_terms( (int) $post_id, $terms, $mode );
		if ( is_wp_error( $assigned ) ) {
			return array_merge( Intelligence_Wiki_Helpers::terms_error( $assigned ), array(
				'post_id'    => (int) $post_id,
				'retry_safe' => false,
			) );
		}
		$post = get_post( $post_id );

		return array_merge( array(
			'success'    => true,
			'outcome'    => 'committed',
			'retry_safe' => true,
			'message'    => "Updated wiki article: {$post->post_title}",
			'article'    => Intelligence_Wiki_Helpers::format_article( $post ),
		), $outcome );
	}
}
