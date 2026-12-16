<?php
/**
 * Wiki Move Batch Ability — intelligence/wiki-move-batch
 *
 * Reparent many wiki articles in a single tool call. Each move is
 * applied per-item; one bad slug or self-move does not abort the batch.
 * Inherits the same multi-segment slash-path auto-stub semantics as
 * wiki-move — the maintenance agent can invent new structure and move
 * articles into it in one round-trip.
 *
 * Designed for the maintenance pipeline (companion to the generic
 * wiki-maintainer agent). Saves N-1 LLM round-trips when reorganising
 * large trees after generation-pipeline drift.
 *
 * @package Intelligence\Abilities\Wiki
 * @since   0.10.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Wiki_Move_Batch_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-move-batch';
	public const TOOL_NAME = 'wiki_move_batch';

	protected static function config(): array {
		$outcome_properties = array(
			'outcome'    => array(
				'type' => 'string',
				'enum' => array( 'rejected', 'committed', 'unknown' ),
			),
			'retry_safe' => array( 'type' => 'boolean' ),
			'error_code' => array( 'type' => 'string' ),
		);

		return array(
			'label'         => __( 'Move Wiki Articles (Batch)', 'intelligence' ),
			// Per-article checks on top of the type-level capability.
			'write_targets' => array(
				'batch'  => 'moves',
				'target' => 'slug',
				'parent' => 'parent',
			),
			'description'   => __( 'Reparent many wiki articles in one call. Per-item error handling — one bad slug does not abort the batch.', 'intelligence' ),
			'input_schema'  => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'moves' ),
				'properties'           => array(
					'moves' => array(
						'type'        => 'array',
						'description' => 'Array of move operations.',
						'items'       => array(
							'type'                 => 'object',
							'additionalProperties' => false,
							'required'             => array( 'slug' ),
							'properties'           => array(
								'slug'   => array(
									'type'        => 'string',
									'description' => 'Article to move — slug, slug-path, or numeric ID.',
								),
								'parent' => array(
									'type'        => 'string',
									'description' => 'Target parent — slug, slug-path, numeric ID, or "0"/empty for top-level. Multi-segment slash paths auto-create missing intermediate nodes.',
								),
							),
						),
					),
				),
			),
			'output_schema' => array(
				'type'       => 'object',
				'required'   => array( 'success', 'outcome', 'retry_safe', 'summary', 'results' ),
				'properties' => array(
					'success' => array(
						'type'        => 'boolean',
						'description' => 'False when one or more writes have an unknown durable outcome.',
					),
					...$outcome_properties,
					'message' => array( 'type' => 'string' ),
					'summary' => array(
						'type'       => 'object',
						'properties' => array(
							'total'     => array( 'type' => 'integer' ),
							'moved'     => array( 'type' => 'integer' ),
							'no_change' => array( 'type' => 'integer' ),
							'error'     => array( 'type' => 'integer' ),
						),
					),
					'results' => array(
						'type'  => 'array',
						'items' => array(
							'type'       => 'object',
							'required'   => array( 'slug', 'action', 'outcome', 'retry_safe' ),
							'properties' => array(
								'slug'    => array( 'type' => 'string' ),
								'action'  => array(
									'type'        => 'string',
									'description' => 'moved | no_change | error',
								),
								'article' => array( 'type' => 'object' ),
								'reason'  => array( 'type' => 'string' ),
								...$outcome_properties,
							),
						),
					),
				),
			),
			'annotations'   => array(
				'readonly'    => false,
				'destructive' => true,
				'idempotent'  => true,
			),
			'tool'          => array(
				'description' => 'Reparent many wiki articles in one call. Use when reorganising large trees after structural drift. Multi-segment slash paths auto-create missing intermediate nodes. Per-item errors do not abort the batch — inspect results[] for per-item outcomes.',
				'parameters'  => array(
					'moves' => array(
						'type'        => 'array',
						'description' => 'Array of { slug, parent } move operations.',
						'items'       => array(
							'type'       => 'object',
							'properties' => array(
								'slug'   => array(
									'type'        => 'string',
									'description' => 'Article to move.',
								),
								'parent' => array(
									'type'        => 'string',
									'description' => 'New parent — or "0"/empty for top-level.',
								),
							),
							'required'   => array( 'slug' ),
						),
					),
				),
				'required'    => array( 'moves' ),
			),
		);
	}

	/**
	 * Execute a batch of move operations. Each item is processed in order,
	 * using the same code path as the single-move ability — including the
	 * multi-segment auto-parent-chain behaviour. Per-item failures are
	 * captured as `action: "error"` entries. An unknown item outcome makes
	 * the batch outcome unknown so callers do not replay it blindly.
	 */
	public static function execute( array $input ): array {
		$moves = $input['moves'] ?? null;
		if ( ! is_array( $moves ) ) {
			return array(
				'success'    => false,
				'outcome'    => 'rejected',
				'retry_safe' => true,
				'error_code' => 'intelligence_wiki_invalid_moves',
				'message'    => 'moves[] is required (array of { slug, parent }).',
				'summary'    => array(
					'total'     => 0,
					'moved'     => 0,
					'no_change' => 0,
					'error'     => 1,
				),
				'results'    => array(),
			);
		}

		if ( empty( $moves ) ) {
			return array(
				'success'    => true,
				'outcome'    => 'committed',
				'retry_safe' => true,
				'message'    => 'No moves to apply.',
				'summary'    => array(
					'total'     => 0,
					'moved'     => 0,
					'no_change' => 0,
					'error'     => 0,
				),
				'results'    => array(),
			);
		}

		$results     = array();
		$counts      = array(
			'moved'     => 0,
			'no_change' => 0,
			'error'     => 0,
		);
		$has_unknown = false;

		foreach ( $moves as $i => $move ) {
			$slug_in = is_array( $move ) ? trim( (string) ( $move['slug'] ?? '' ) ) : '';
			if ( '' === $slug_in ) {
				$results[] = array(
					'slug'       => '',
					'action'     => 'error',
					'reason'     => "moves[{$i}]: slug is required.",
					'outcome'    => 'rejected',
					'retry_safe' => true,
					'error_code' => 'intelligence_wiki_invalid_move',
				);
				++$counts['error'];
				continue;
			}

			// Snapshot pre-state so we can detect no_change without
			// re-resolving through the single-move ability's messaging.
			$existing_id = Intelligence_Wiki_Helpers::resolve_article_id( $slug_in );
			if ( is_wp_error( $existing_id ) ) {
				$results[] = array(
					'slug'       => $slug_in,
					'action'     => 'error',
					'reason'     => $existing_id->get_error_message(),
					'outcome'    => 'rejected',
					'retry_safe' => true,
					'error_code' => (string) $existing_id->get_error_code(),
				);
				++$counts['error'];
				continue;
			}

			$existing_post = get_post( (int) $existing_id );
			$old_parent    = $existing_post ? (int) $existing_post->post_parent : 0;

			// Delegate to the single-move ability so all invariants
			// (self-move guard, auto-parent-chains, fail-fast on numeric
			// IDs) are inherited verbatim. Avoids two divergent code paths.
			$single = Intelligence_Wiki_Move_Ability::execute( array(
				'slug'   => (string) $existing_id,
				'parent' => (string) ( $move['parent'] ?? '' ),
			) );

			if ( empty( $single['success'] ) ) {
				$single_outcome = (string) ( $single['outcome'] ?? 'rejected' );
				if ( ! in_array( $single_outcome, array( 'rejected', 'committed', 'unknown' ), true ) ) {
					$single_outcome = 'unknown';
				}
				$single_retry_safe = 'unknown' !== $single_outcome
					&& (bool) ( $single['retry_safe'] ?? ( 'rejected' === $single_outcome ) );
				$results[]         = array(
					'slug'       => $slug_in,
					'action'     => 'error',
					'reason'     => (string) ( $single['message'] ?? 'Unknown error.' ),
					'outcome'    => $single_outcome,
					'retry_safe' => $single_retry_safe,
					'error_code' => (string) ( $single['error_code'] ?? 'intelligence_wiki_mutation_rejected' ),
				);
				$has_unknown       = $has_unknown || 'unknown' === $single_outcome;
				++$counts['error'];
				continue;
			}

			// Compare post-state against pre-state to distinguish moved
			// vs no_change. The single-move ability doesn't surface this
			// distinction, so we derive it here.
			$fresh      = get_post( (int) $existing_id );
			$new_parent = $fresh ? (int) $fresh->post_parent : $old_parent;

			if ( $new_parent === $old_parent ) {
				$results[] = array(
					'slug'       => $slug_in,
					'action'     => 'no_change',
					'article'    => $single['article'] ?? null,
					'outcome'    => 'committed',
					'retry_safe' => true,
				);
				++$counts['no_change'];
			} else {
				$results[] = array(
					'slug'       => $slug_in,
					'action'     => 'moved',
					'article'    => $single['article'] ?? null,
					'outcome'    => 'committed',
					'retry_safe' => true,
				);
				++$counts['moved'];
			}
		}

		$total = count( $moves );

		$response = array(
			'success'    => ! $has_unknown,
			'outcome'    => $has_unknown ? 'unknown' : 'committed',
			'retry_safe' => ! $has_unknown,
			'message'    => sprintf(
				'Batch move: %d moved, %d no_change, %d error (of %d).',
				$counts['moved'],
				$counts['no_change'],
				$counts['error'],
				$total
			),
			'summary'    => array(
				'total'     => $total,
				'moved'     => $counts['moved'],
				'no_change' => $counts['no_change'],
				'error'     => $counts['error'],
			),
			'results'    => $results,
		);
		if ( $has_unknown ) {
			$response['error_code'] = 'intelligence_wiki_mutation_unknown';
		}

		return $response;
	}
}
