<?php
/**
 * Wiki Append Ability — intelligence/wiki-append
 *
 * Append markdown to the end of an existing wiki article without
 * re-uploading the whole body. Scriptable companion to wiki-update for
 * the common "add a log line / append a section" case.
 *
 * Storage contract: wiki articles store **raw markdown** in
 * post_content (see `Intelligence_Wiki_Format`). Append reads
 * `$post->post_content` directly and re-inserts the merged result as
 * markdown. `wp_update_post` writes the markdown verbatim; the wiki
 * content-format safety hook only fires when block markup sneaks in
 * from editor saves.
 *
 * @package Intelligence\Abilities\Wiki
 * @since   0.11.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-wiki-mutation-outcome.php';

class Intelligence_Wiki_Append_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-append';
	public const TOOL_NAME = 'wiki_append';

	/**
	 * Default separator inserted between existing content and the
	 * appended chunk. One blank line — the common "new paragraph" shape.
	 */
	public const DEFAULT_SEPARATOR = "\n\n";

	protected static function config(): array {
		return array(
			'label'         => __( 'Append to Wiki Article', 'intelligence' ),
			// Per-article checks on top of the type-level capability.
			'write_targets' => array( 'target' => 'slug' ),
			'description'   => __( 'Append markdown to the end of an existing wiki article. Additive, no whole-body rewrite.', 'intelligence' ),
			'input_schema'  => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'slug', 'content' ),
				'properties'           => array(
					'slug'      => array(
						'type'        => 'string',
						'description' => 'Article identifier — slug, slug-path (e.g. "projects/intelligence"), or numeric ID as string.',
					),
					'content'   => array(
						'type'        => 'string',
						'description' => 'Markdown to append to the article body.',
					),
					'separator' => array(
						'type'        => 'string',
						'description' => 'Separator inserted between existing and appended markdown. Defaults to one blank line ("\\n\\n").',
					),
					'preview'   => array(
						'type'        => 'boolean',
						'description' => 'When true, stage a preview via agents/resolve-pending-action instead of applying immediately.',
					),
				),
			),
			'output_schema' => array(
				'type'       => 'object',
				'properties' => array(
					'success'        => array( 'type' => 'boolean' ),
					'outcome'        => array(
						'type' => 'string',
						'enum' => array( 'rejected', 'committed', 'unknown' ),
					),
					'retry_safe'     => array( 'type' => 'boolean' ),
					'error_code'     => array( 'type' => 'string' ),
					'message'        => array( 'type' => 'string' ),
					'article'        => array( 'type' => 'object' ),
					'appended_chars' => array( 'type' => 'integer' ),
				),
			),
			'annotations'   => array(
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => false,
			),
			'tool'          => array(
				'description' => 'Append markdown to an existing wiki article without rewriting the whole body. Ideal for running logs, changelogs, and running-update sections. Use wiki_update when replacing the entire body. Pass preview=true to stage for user approval via resolve_pending_action.',
				'parameters'  => array(
					'slug'      => array(
						'type'        => 'string',
						'description' => 'Article identifier.',
					),
					'content'   => array(
						'type'        => 'string',
						'description' => 'Markdown to append.',
					),
					'separator' => array(
						'type'        => 'string',
						'description' => 'Optional separator between existing and appended markdown. Defaults to one blank line.',
					),
					'preview'   => array(
						'type'        => 'boolean',
						'description' => 'Stage for approval instead of applying.',
					),
				),
				'required'    => array( 'slug', 'content' ),
			),
		);
	}

	public static function execute( array $input ): array {
		$slug = trim( (string) ( $input['slug'] ?? '' ) );
		if ( '' === $slug ) {
			return array(
				'success' => false,
				'message' => 'Slug or ID is required for append.',
			);
		}

		// Accept content === '' as a no-op instead of silently succeeding —
		// a blank append is almost certainly a bug in the caller.
		if ( ! array_key_exists( 'content', $input ) ) {
			return array(
				'success' => false,
				'message' => 'Content is required for append.',
			);
		}
		$addition = (string) $input['content'];
		if ( '' === $addition ) {
			return array(
				'success' => false,
				'message' => 'Content is empty. Provide markdown to append.',
			);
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

		$separator = array_key_exists( 'separator', $input ) && is_string( $input['separator'] )
			? $input['separator']
			: self::DEFAULT_SEPARATOR;

		// post_content is raw markdown — see Intelligence_Wiki_Format.
		$current_md = (string) $post->post_content;

		// Normalize the join: strip trailing newlines from existing, leading
		// newlines from the addition, then glue with the separator. Avoids
		// growing stacks of blank lines when callers pre-wrap their input.
		if ( '' === trim( $current_md ) ) {
			$merged = ltrim( $addition, "\n" );
		} else {
			$merged = rtrim( $current_md, "\n" ) . $separator . ltrim( $addition, "\n" );
		}

		// Preview mode: stage for user approval using the unified PendingActionStore
		// lane. The apply path replays execute() with `preview` stripped, so the
		// merged body we show here is exactly what will be written on accept.
		if ( ! empty( $input['preview'] ) ) {
			$apply_input = $input;
			unset( $apply_input['preview'] );

			return self::stage_preview(
				array(
					'post_id'             => $post_id,
					'kind'                => 'wiki_append',
					'summary'             => sprintf( 'Append %d chars to wiki article: %s', strlen( $addition ), $post->post_title ),
					'diff_type'           => 'insert',
					'original_content'    => $current_md,
					'replacement_content' => $merged,
					'apply_input'         => $apply_input,
				)
			);
		}

		// post_content stores markdown verbatim. The wiki content-format
		// safety hook only fires when content contains <!-- wp: --> markers.
		$result  = wp_update_post(
			array(
				'ID'           => $post_id,
				'post_content' => $merged,
			),
			true
		);
		$outcome = Intelligence_Wiki_Mutation_Outcome::from_update_result( $result, false );
		if ( empty( $outcome['success'] ) ) {
			return $outcome;
		}

		$updated        = get_post( $post_id );
		$appended_chars = strlen( $addition );

		return array_merge( array(
			'success'        => true,
			'outcome'        => 'committed',
			'retry_safe'     => false,
			'message'        => "Appended {$appended_chars} chars to: {$updated->post_title}",
			'article'        => Intelligence_Wiki_Helpers::format_article( $updated ),
			'appended_chars' => $appended_chars,
		), $outcome );
	}
}
