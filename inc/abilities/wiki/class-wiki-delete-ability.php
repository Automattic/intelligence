<?php
/**
 * Wiki Delete Ability — intelligence/wiki-delete
 *
 * Trash a wiki article. Children are orphaned (not cascaded) — callers
 * should reparent them first if that matters.
 *
 * @package Intelligence\Abilities\Wiki
 * @since   0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-wiki-mutation-outcome.php';

class Intelligence_Wiki_Delete_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-delete';
	public const TOOL_NAME = 'wiki_delete';

	protected static function config(): array {
		return array(
			'label'         => __( 'Delete Wiki Article', 'intelligence' ),
			// Per-article checks on top of the type-level capability.
			'write_targets' => array(
				'target'     => 'slug',
				'target_cap' => 'delete_post',
			),
			'description'   => __( 'Trash a wiki article. Children are orphaned.', 'intelligence' ),
			// Delete requires a higher capability than the other verbs.
			'capability'    => 'delete_pages',
			'input_schema'  => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'slug' ),
				'properties'           => array(
					'slug'    => array(
						'type'        => 'string',
						'description' => 'Article identifier — slug, slug-path, or numeric ID.',
					),
					'preview' => array(
						'type'        => 'boolean',
						'description' => 'When true, stage a preview via agents/resolve-pending-action instead of trashing immediately.',
					),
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
				),
			),
			'annotations'   => array(
				'readonly'    => false,
				'destructive' => true,
				'idempotent'  => false,
			),
			'tool'          => array(
				'description' => 'Trash a wiki article. Children become orphaned — reparent them first if that matters. Destructive. Pass preview=true to stage for user approval via resolve_pending_action.',
				'parameters'  => array(
					'slug'    => array(
						'type'        => 'string',
						'description' => 'Article identifier.',
					),
					'preview' => array(
						'type'        => 'boolean',
						'description' => 'Stage for approval instead of trashing.',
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
				'message' => 'Slug or ID is required for delete.',
			);
		}

		$post_id = Intelligence_Wiki_Helpers::resolve_article_id( $slug );
		if ( is_wp_error( $post_id ) ) {
			return array(
				'success' => false,
				'message' => $post_id->get_error_message(),
			);
		}

		$post  = get_post( $post_id );
		$title = $post->post_title;

		$children = get_posts( array(
			'post_type'      => 'wiki',
			'post_parent'    => $post_id,
			'post_status'    => 'any',
			'posts_per_page' => 1,
			'fields'         => 'ids',
		) );

		// Preview mode: stage the trash for user approval. The orphan-children
		// warning is baked into the summary so the user sees it at preview
		// time, not just after it's done.
		if ( ! empty( $input['preview'] ) ) {
			$apply_input = $input;
			unset( $apply_input['preview'] );

			$summary = ! empty( $children )
				? sprintf( 'Trash wiki article: %s (children will be orphaned)', $title )
				: sprintf( 'Trash wiki article: %s', $title );

			// post_content is raw markdown — see Intelligence_Wiki_Format.
			$current_md = (string) $post->post_content;

			return Intelligence_Wiki_Ability_Base::stage_preview(
				array(
					'post_id'             => $post_id,
					'kind'                => 'wiki_delete',
					'summary'             => $summary,
					'diff_type'           => 'delete',
					'original_content'    => $current_md,
					'replacement_content' => '',
					'apply_input'         => $apply_input,
				)
			);
		}

		$result = wp_trash_post( $post_id );

		$outcome = Intelligence_Wiki_Mutation_Outcome::from_update_result( $result, false );
		if ( empty( $outcome['success'] ) ) {
			$outcome['message'] = "Failed to delete article: {$title}";
			return $outcome;
		}

		$message = "Deleted wiki article: {$title}";
		if ( ! empty( $children ) ) {
			$message .= ' (note: this article had child articles which are now orphaned)';
		}

		return array_merge( array(
			'success'    => true,
			'outcome'    => 'committed',
			'retry_safe' => false,
			'message'    => $message,
		), $outcome );
	}
}
