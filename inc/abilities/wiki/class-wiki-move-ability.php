<?php
/**
 * Wiki Move Ability — intelligence/wiki-move
 *
 * Reparent a wiki article. Content is untouched — use wiki-update for
 * content changes. Protects against self-referencing moves.
 *
 * @package Intelligence\Abilities\Wiki
 * @since   0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-wiki-mutation-outcome.php';

class Intelligence_Wiki_Move_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-move';
	public const TOOL_NAME = 'wiki_move';

	protected static function config(): array {
		return array(
			'label'         => __( 'Move Wiki Article', 'intelligence' ),
			// Per-article checks on top of the type-level capability.
			'write_targets' => array(
				'target' => 'slug',
				'parent' => 'parent',
			),
			'description'   => __( 'Reparent a wiki article under a new parent.', 'intelligence' ),
			'input_schema'  => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'slug' ),
				'properties'           => array(
					'slug'    => array(
						'type'        => 'string',
						'description' => 'Article to move — slug, slug-path, or numeric ID.',
					),
					'parent'  => array(
						'type'        => 'string',
						'description' => 'Target parent — slug, slug-path, numeric ID, or "0"/empty for top-level. Multi-segment slash paths auto-create missing intermediate nodes as empty stubs. Single-segment slugs and numeric IDs fail fast when the parent does not exist.',
					),
					'preview' => array(
						'type'        => 'boolean',
						'description' => 'When true, stage a preview via agents/resolve-pending-action instead of moving immediately.',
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
					'article'    => array( 'type' => 'object' ),
				),
			),
			'annotations'   => array(
				'readonly'    => false,
				'destructive' => true,
				'idempotent'  => true,
			),
			'tool'          => array(
				'description' => 'Reparent a wiki article. Protects against self-referencing moves. Content is untouched — use wiki_update for content changes. Pass preview=true to stage for user approval via resolve_pending_action.',
				'parameters'  => array(
					'slug'    => array(
						'type'        => 'string',
						'description' => 'Article to move.',
					),
					'parent'  => array(
						'type'        => 'string',
						'description' => 'New parent — or "0"/empty for top-level.',
					),
					'preview' => array(
						'type'        => 'boolean',
						'description' => 'Stage for approval instead of moving.',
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
				'message' => 'Slug or ID is required for move.',
			);
		}

		$post_id = Intelligence_Wiki_Helpers::resolve_article_id( $slug );
		if ( is_wp_error( $post_id ) ) {
			return array(
				'success' => false,
				'message' => $post_id->get_error_message(),
			);
		}

		$parent_input = (string) ( $input['parent'] ?? '' );

		// Numeric IDs name an exact post; slug paths name a concept and create
		// missing parent stubs consistently with create, update, and upsert.
		if ( '' === $parent_input || '0' === $parent_input ) {
			$new_parent = 0;
		} else {
			$moved    = get_post( $post_id );
			$resolved = Intelligence_Wiki_Helpers::resolve_write_parent(
				$parent_input,
				$moved instanceof \WP_Post ? (string) $moved->post_status : 'draft'
			);
			if ( is_wp_error( $resolved ) ) {
				return array(
					'success' => false,
					'message' => "Parent not found: {$parent_input}",
				);
			}
			$new_parent = (int) $resolved;

			if ( $new_parent === (int) $post_id ) {
				return array(
					'success' => false,
					'message' => 'Cannot move an article under itself.',
				);
			}
		}

		// Preview mode: stage the reparent for user approval. Old/new parent
		// titles land in the summary + items so the user can confirm the
		// placement without having to look up what "0" or a bare ID means.
		if ( ! empty( $input['preview'] ) ) {
			$apply_input = $input;
			unset( $apply_input['preview'] );

			$post            = get_post( $post_id );
			$old_parent_id   = Intelligence_Wiki_Helpers::is_withheld( (int) $post->post_parent ) ? 0 : (int) $post->post_parent;
			$old_parent_name = $old_parent_id ? get_post( $old_parent_id )->post_title : '(top level)';
			$new_parent_name = $new_parent ? get_post( $new_parent )->post_title : '(top level)';

			return Intelligence_Wiki_Ability_Base::stage_preview(
				array(
					'post_id'             => $post_id,
					'kind'                => 'wiki_move',
					'summary'             => sprintf( "Move '%s' from '%s' to '%s'", $post->post_title, $old_parent_name, $new_parent_name ),
					'diff_type'           => 'move',
					'original_content'    => $old_parent_name,
					'replacement_content' => $new_parent_name,
					'items'               => array(
						array(
							'oldParent' => $old_parent_name,
							'newParent' => $new_parent_name,
						),
					),
					'apply_input'         => $apply_input,
				)
			);
		}

		$result = wp_update_post( array(
			'ID'          => $post_id,
			'post_parent' => $new_parent,
		), true );

		$outcome = Intelligence_Wiki_Mutation_Outcome::from_update_result( $result, true );
		if ( empty( $outcome['success'] ) ) {
			return $outcome;
		}

		$post        = get_post( $post_id );
		$parent_name = $new_parent ? get_post( $new_parent )->post_title : '(top level)';

		return array_merge( array(
			'success'    => true,
			'outcome'    => 'committed',
			'retry_safe' => true,
			'message'    => "Moved '{$post->post_title}' under '{$parent_name}'.",
			'article'    => Intelligence_Wiki_Helpers::format_article( $post ),
		), $outcome );
	}
}
