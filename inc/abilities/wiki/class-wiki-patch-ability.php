<?php
/**
 * Wiki Patch Ability — intelligence/wiki-patch
 *
 * Surgical find/replace against an existing wiki article's markdown body.
 * Pure str_replace — no regex interpretation, no interpolation — with a
 * strict uniqueness contract: the `find` string must appear exactly once.
 * Zero-match and multi-match both fail loudly, forcing callers to pass
 * enough surrounding context for an unambiguous edit.
 *
 * This is the cheap mechanical-edit primitive for scheduled and pipeline
 * flows that mutate long-running reference docs (PR tables, run logs,
 * status boards). It removes the read-full → mutate → write-whole
 * round-trip that Phase 1's `wiki-append` only partially mitigated.
 *
 * Storage contract: wiki articles store **raw markdown** in
 * post_content (see `Intelligence_Wiki_Format`). Patch reads
 * `$post->post_content` directly, runs the find/replace, and writes
 * the merged result back via `wp_update_post` — markdown lands in
 * `wp_posts` verbatim.
 *
 * Annotations: destructive=true, idempotent=false. Running the same
 * patch twice errors the second time (zero-match) by design — proves
 * there is no silent no-op path.
 *
 * @package Intelligence\Abilities\Wiki
 * @since   0.11.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-wiki-mutation-outcome.php';

class Intelligence_Wiki_Patch_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-patch';
	public const TOOL_NAME = 'wiki_patch';

	protected static function config(): array {
		return array(
			'label'         => __( 'Patch Wiki Article', 'intelligence' ),
			// Per-article checks on top of the type-level capability.
			'write_targets' => array( 'target' => 'slug' ),
			'description'   => __( 'Surgical find/replace against a wiki article\'s markdown. Requires a unique match — fails loudly on zero or multi match so callers pass enough context.', 'intelligence' ),
			'input_schema'  => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'slug', 'find', 'replace' ),
				'properties'           => array(
					'slug'    => array(
						'type'        => 'string',
						'description' => 'Article identifier — slug, slug-path (e.g. "projects/intelligence"), or numeric ID as string.',
					),
					'find'    => array(
						'type'        => 'string',
						'description' => 'Substring to match in the article markdown. Must appear exactly once; provide enough surrounding context to make the match unique.',
					),
					'replace' => array(
						'type'        => 'string',
						'description' => 'Replacement string. Empty string is permitted (deletion).',
					),
					'preview' => array(
						'type'        => 'boolean',
						'description' => 'When true, stage a preview via agents/resolve-pending-action instead of applying immediately.',
					),
				),
			),
			'output_schema' => array(
				'type'       => 'object',
				'properties' => array(
					'success'     => array( 'type' => 'boolean' ),
					'outcome'     => array(
						'type' => 'string',
						'enum' => array( 'rejected', 'committed', 'unknown' ),
					),
					'retry_safe'  => array( 'type' => 'boolean' ),
					'error_code'  => array( 'type' => 'string' ),
					'message'     => array( 'type' => 'string' ),
					'article'     => array( 'type' => 'object' ),
					'replaced'    => array( 'type' => 'integer' ),
					'occurrences' => array( 'type' => 'integer' ),
				),
			),
			'annotations'   => array(
				'readonly'    => false,
				'destructive' => true,
				'idempotent'  => false,
			),
			'tool'          => array(
				'description' => 'Surgical find/replace on an existing wiki article\'s markdown. Pure substring replacement (no regex). Requires the find string to appear exactly once — zero match or multi match both error. Pass enough surrounding context to make the find unique. Use wiki_update to rewrite the whole body. Pass preview=true to stage for user approval via resolve_pending_action.',
				'parameters'  => array(
					'slug'    => array(
						'type'        => 'string',
						'description' => 'Article identifier.',
					),
					'find'    => array(
						'type'        => 'string',
						'description' => 'Substring to match; must be unique in the article.',
					),
					'replace' => array(
						'type'        => 'string',
						'description' => 'Replacement text. Empty string means deletion.',
					),
					'preview' => array(
						'type'        => 'boolean',
						'description' => 'Stage for approval instead of applying.',
					),
				),
				'required'    => array( 'slug', 'find', 'replace' ),
			),
		);
	}

	public static function execute( array $input ): array {
		$slug = trim( (string) ( $input['slug'] ?? '' ) );
		if ( '' === $slug ) {
			return array(
				'success' => false,
				'message' => 'Slug or ID is required for patch.',
			);
		}

		if ( ! array_key_exists( 'find', $input ) ) {
			return array(
				'success' => false,
				'message' => 'The `find` parameter is required for patch.',
			);
		}
		$find = (string) $input['find'];
		if ( '' === $find ) {
			return array(
				'success' => false,
				'message' => 'The `find` parameter is empty. Provide a non-empty substring to match.',
			);
		}

		if ( ! array_key_exists( 'replace', $input ) ) {
			return array(
				'success' => false,
				'message' => 'The `replace` parameter is required for patch. Pass an empty string to delete the matched text.',
			);
		}
		$replace = (string) $input['replace'];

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

		// post_content is raw markdown — see Intelligence_Wiki_Format.
		$markdown = (string) $post->post_content;

		// Uniqueness contract — zero and multi both fail loudly. A wrong
		// find string can corrupt content in non-obvious ways; forcing
		// the caller to pass enough surrounding context is the only
		// guard rail we have without a user-in-the-loop confirmation.
		$count = substr_count( $markdown, $find );
		if ( 0 === $count ) {
			return array(
				'success'     => false,
				'occurrences' => 0,
				'message'     => 'The `find` string was not found in the article.',
			);
		}
		if ( $count > 1 ) {
			return array(
				'success'     => false,
				'occurrences' => $count,
				'message'     => "The `find` string appears {$count} times in the article. Provide more surrounding context to make the match unique.",
			);
		}

		// str_replace (not preg_replace) — no regex interpretation, no
		// interpolation. Newlines in $find match newlines in the body
		// literally.
		$merged = str_replace( $find, $replace, $markdown );

		// Preview mode: stage for user approval. The uniqueness check above
		// already ran, so the preview reflects the exact edit that will
		// apply. Original and replacement are the matched substring and its
		// replacement so Gutenberg renders a tight localized diff rather
		// than a whole-body rewrite.
		if ( ! empty( $input['preview'] ) ) {
			$apply_input = $input;
			unset( $apply_input['preview'] );

			return self::stage_preview(
				array(
					'post_id'             => $post_id,
					'kind'                => 'wiki_patch',
					'summary'             => sprintf( 'Patch wiki article: %s', $post->post_title ),
					'diff_type'           => 'edit',
					'original_content'    => $find,
					'replacement_content' => $replace,
					'items'               => array(
						array(
							'originalContent'    => $find,
							'replacementContent' => $replace,
						),
					),
					'apply_input'         => $apply_input,
				)
			);
		}

		// post_content stores markdown verbatim — see
		// Intelligence_Wiki_Format for the storage contract.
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

		$updated = get_post( $post_id );

		return array_merge( array(
			'success'    => true,
			'outcome'    => 'committed',
			'retry_safe' => false,
			'message'    => "Patched: {$updated->post_title}",
			'article'    => Intelligence_Wiki_Helpers::format_article( $updated ),
			'replaced'   => 1,
		), $outcome );
	}
}
