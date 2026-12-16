<?php
/**
 * Wiki Replace-Section Ability — intelligence/wiki-replace-section
 *
 * Replace the body of an ATX-heading-delimited section in a wiki
 * article's markdown. The section spans from the matched heading line
 * up to (but not including) the next heading of the same-or-higher
 * level, or end-of-file — whichever comes first. The heading line
 * itself is preserved; only the body beneath it is replaced.
 *
 * Companion to intelligence/wiki-patch. Where `patch` does literal
 * substring replacement, `replace-section` replaces a semantically
 * bounded region. Both enforce the same uniqueness contract: the
 * target heading must appear exactly once, so a wrong match can never
 * clobber the wrong section.
 *
 * Heading matching rules:
 *   - Full heading including `#` level markers (e.g. `## People`).
 *     Missing `#` is rejected outright — forces the caller to declare
 *     intent rather than silently guessing the level.
 *   - Case-sensitive exact match on the whole line (rtrim'd both
 *     sides so CRLF vs LF and trailing whitespace don't false-miss).
 *   - 0 or >1 matches both fail loudly with occurrence count in the
 *     envelope.
 *
 * Boundary rules:
 *   - EOF terminator: no further heading exists → section runs to end.
 *   - Same-level: `## X` section ends at the next `## Y` or `# Y`.
 *   - Higher-level: `### X` section ends at `###`, `##`, or `#`.
 *   - Lower-level headings inside the section are preserved (a `### Sub`
 *     under `## X` is not a terminator).
 *
 * Storage contract: wiki articles store **raw markdown** in
 * post_content (see `Intelligence_Wiki_Format`). Replace-section reads
 * `$post->post_content` directly, edits the section, and writes the
 * merged result back via `wp_update_post`.
 *
 * Annotations: destructive=true, idempotent=false. A wrong heading
 * match would silently clobber the wrong section; the uniqueness
 * contract is the only guard rail without a user-in-the-loop
 * confirmation step.
 *
 * @package Intelligence\Abilities\Wiki
 * @since   0.11.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-wiki-mutation-outcome.php';

class Intelligence_Wiki_Replace_Section_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-replace-section';
	public const TOOL_NAME = 'wiki_replace_section';

	protected static function config(): array {
		return array(
			'label'         => __( 'Replace Wiki Section', 'intelligence' ),
			// Per-article checks on top of the type-level capability.
			'write_targets' => array( 'target' => 'slug' ),
			'description'   => __( 'Replace the body under a unique ATX heading up to the next same-or-higher-level heading (or EOF). Heading must include `#` level markers.', 'intelligence' ),
			'input_schema'  => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'slug', 'heading', 'content' ),
				'properties'           => array(
					'slug'    => array(
						'type'        => 'string',
						'description' => 'Article identifier — slug, slug-path, or numeric ID as string.',
					),
					'heading' => array(
						'type'        => 'string',
						'description' => 'Full heading line including `#` level markers (e.g. "## People"). Must appear exactly once in the article.',
					),
					'content' => array(
						'type'        => 'string',
						'description' => 'New body for the section (everything after the heading up to the terminator). Empty string keeps just the heading.',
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
					'success'            => array( 'type' => 'boolean' ),
					'outcome'            => array(
						'type' => 'string',
						'enum' => array( 'rejected', 'committed', 'unknown' ),
					),
					'retry_safe'         => array( 'type' => 'boolean' ),
					'error_code'         => array( 'type' => 'string' ),
					'message'            => array( 'type' => 'string' ),
					'article'            => array( 'type' => 'object' ),
					'section_start_line' => array( 'type' => 'integer' ),
					'section_end_line'   => array( 'type' => 'integer' ),
					'replaced_lines'     => array( 'type' => 'integer' ),
					'occurrences'        => array( 'type' => 'integer' ),
				),
			),
			'annotations'   => array(
				'readonly'    => false,
				'destructive' => true,
				'idempotent'  => false,
			),
			'tool'          => array(
				'description' => 'Replace the body under a unique ATX heading in a wiki article. The section spans from the heading to the next same-or-higher-level heading (or EOF). Heading string must include `#` level markers. Use wiki_patch for surgical find/replace that is not heading-bounded. Pass preview=true to stage for user approval via resolve_pending_action.',
				'parameters'  => array(
					'slug'    => array(
						'type'        => 'string',
						'description' => 'Article identifier.',
					),
					'heading' => array(
						'type'        => 'string',
						'description' => 'Full heading with `#` markers, e.g. "## People". Must be unique in the article.',
					),
					'content' => array(
						'type'        => 'string',
						'description' => 'New section body (everything after the heading line). Empty string keeps just the heading.',
					),
					'preview' => array(
						'type'        => 'boolean',
						'description' => 'Stage for approval instead of applying.',
					),
				),
				'required'    => array( 'slug', 'heading', 'content' ),
			),
		);
	}

	public static function execute( array $input ): array {
		$slug = trim( (string) ( $input['slug'] ?? '' ) );
		if ( '' === $slug ) {
			return array(
				'success' => false,
				'message' => 'Slug or ID is required for replace-section.',
			);
		}

		if ( ! array_key_exists( 'heading', $input ) ) {
			return array(
				'success' => false,
				'message' => 'The `heading` parameter is required for replace-section.',
			);
		}
		$heading = (string) $input['heading'];
		if ( '' === trim( $heading ) ) {
			return array(
				'success' => false,
				'message' => 'The `heading` parameter is empty. Provide a heading like "## Name".',
			);
		}

		// Require explicit `#` level markers. Without them we would have
		// to guess the level, and a wrong guess silently clobbers the
		// wrong section.
		if ( ! preg_match( '/^(#{1,6})\s+\S/', rtrim( $heading ), $m ) ) {
			return array(
				'success' => false,
				'message' => 'The `heading` must include `#` level markers (e.g. "## People"). Pass the full heading line, not just the title text.',
			);
		}
		$target_level = strlen( $m[1] );

		if ( ! array_key_exists( 'content', $input ) ) {
			return array(
				'success' => false,
				'message' => 'The `content` parameter is required for replace-section. Pass an empty string to leave just the heading.',
			);
		}
		$new_body = (string) $input['content'];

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
		$lines    = explode( "\n", $markdown );

		// Locate exact matches for the target heading. rtrim both sides
		// so CRLF-on-disk vs LF-in-argument doesn't false-miss, and
		// trailing whitespace doesn't either. Still case-sensitive.
		$target  = rtrim( $heading );
		$indices = array();
		foreach ( $lines as $i => $line ) {
			if ( rtrim( $line ) === $target ) {
				$indices[] = $i;
			}
		}

		if ( empty( $indices ) ) {
			return array(
				'success'     => false,
				'occurrences' => 0,
				'message'     => "Heading not found in article: {$heading}",
			);
		}
		if ( count( $indices ) > 1 ) {
			$count = count( $indices );
			return array(
				'success'     => false,
				'occurrences' => $count,
				'message'     => "Heading appears {$count} times in the article. Provide a unique heading.",
			);
		}

		$start = $indices[0];

		// Scan forward for the terminator: next heading at same-or-higher
		// level (i.e. equal or fewer `#` markers).
		$end_exclusive = count( $lines );
		for ( $j = $start + 1, $n = count( $lines ); $j < $n; $j++ ) {
			if ( preg_match( '/^(#{1,6})\s+\S/', $lines[ $j ], $hm ) ) {
				$level = strlen( $hm[1] );
				if ( $level <= $target_level ) {
					$end_exclusive = $j;
					break;
				}
			}
		}

		$head = array_slice( $lines, 0, $start + 1 );
		$tail = array_slice( $lines, $end_exclusive );

		// Empty new body means "keep just the heading". Non-empty body
		// slots in as its own lines; we explode on \n so downstream
		// implode("\n") produces the exact same byte sequence the
		// caller passed.
		$body_lines = '' === $new_body ? array() : explode( "\n", $new_body );

		$merged_lines = array_merge( $head, $body_lines, $tail );
		$merged       = implode( "\n", $merged_lines );

		// Preview mode: stage for user approval. All heading-location and
		// uniqueness validation above has already run so the preview
		// reflects the exact section rewrite that will apply. Original is
		// the old section body, replacement is the new body — the heading
		// line itself is preserved and not part of the diff.
		if ( ! empty( $input['preview'] ) ) {
			$apply_input = $input;
			unset( $apply_input['preview'] );

			$old_section_body = implode( "\n", array_slice( $lines, $start + 1, $end_exclusive - ( $start + 1 ) ) );

			return self::stage_preview(
				array(
					'post_id'             => $post_id,
					'kind'                => 'wiki_replace_section',
					'summary'             => sprintf( 'Replace section `%s` in wiki article: %s', $target, $post->post_title ),
					'diff_type'           => 'edit',
					'original_content'    => $old_section_body,
					'replacement_content' => $new_body,
					'items'               => array(
						array(
							'heading'            => $target,
							'originalContent'    => $old_section_body,
							'replacementContent' => $new_body,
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

		$updated        = get_post( $post_id );
		$replaced_lines = $end_exclusive - ( $start + 1 );

		return array_merge( array(
			'success'            => true,
			'outcome'            => 'committed',
			'retry_safe'         => false,
			'message'            => "Replaced section under `{$target}` in: {$updated->post_title}",
			'article'            => Intelligence_Wiki_Helpers::format_article( $updated ),
			'section_start_line' => $start + 1,         // 1-indexed heading line
			'section_end_line'   => $end_exclusive + 1, // 1-indexed next-heading line (or count+1 = just past EOF)
			'replaced_lines'     => $replaced_lines,
		), $outcome );
	}
}
