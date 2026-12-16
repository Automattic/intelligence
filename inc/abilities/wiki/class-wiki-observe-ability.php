<?php
/**
 * Wiki Observe Ability — intelligence/wiki-observe
 *
 * Append a single observation atom. Observations
 * are immutable, dated, sourced entries capturing one thing learned
 * from one source. They form the chronological backbone of the wiki.
 *
 * Auto-creates the /observations/YYYY/MM/DD/ calendar parent chain.
 * Idempotent by key: `(source, observed_on, claim_kind, sanitize_title(title))`.
 *
 * @package Intelligence\Abilities\Wiki
 * @since   0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Wiki_Observe_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-observe';
	public const TOOL_NAME = 'wiki_observe';

	protected static function config(): array {
		return array(
			'label'         => __( 'Append Wiki Observation', 'intelligence' ),
			// Per-article checks on top of the type-level capability.
			'write_targets' => array(
				'status'        => 'status',
				'create_status' => true,
			),
			'description'   => __( 'Append an immutable observation atom sourced from one URL observed on a specific date.', 'intelligence' ),
			'input_schema'  => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'title', 'content', 'source', 'observed_on', 'claim_kind', 'references' ),
				'properties'           => array(
					'title'         => array(
						'type'        => 'string',
						'description' => 'Observation title.',
					),
					'content'       => array(
						'type'        => 'string',
						'description' => 'Markdown body.',
					),
					'source'        => array(
						'type'        => 'string',
						'description' => 'Canonical source URL. Required — no citation, no write.',
					),
					'source_rank'   => array(
						'type'        => 'string',
						'enum'        => Intelligence_Wiki_Helpers::SOURCE_RANKS,
						'description' => 'canonical > primary > secondary. Default "primary".',
					),
					'observed_on'   => array(
						'type'        => 'string',
						'description' => 'Real-world date YYYY-MM-DD (distinct from ingestion date).',
					),
					'claim_kind'    => array(
						'type'        => 'string',
						'enum'        => Intelligence_Wiki_Helpers::CLAIM_KINDS,
						'description' => 'Kind of claim (closed taxonomy).',
					),
					'references'    => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => 'Concept wiki slugs this observation is about. At least one required.',
					),
					'actor'         => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => 'Wiki slugs of actors credited.',
					),
					'visibility'    => array(
						'type'        => 'string',
						'enum'        => Intelligence_Wiki_Helpers::VISIBILITIES,
						'description' => 'Default "public".',
					),
					'pipeline_slug' => array(
						'type'        => 'string',
						'description' => 'Optional pipeline slug that produced this observation.',
					),
					'status'        => array(
						'type'        => 'string',
						'description' => 'Override post status.',
					),
					'agent_slug'    => array(
						'type'        => 'string',
						'description' => 'Optional agent slug whose wiki_default_status config applies when status is omitted.',
					),
				),
			),
			'output_schema' => array(
				'type'       => 'object',
				'properties' => array(
					'success'     => array( 'type' => 'boolean' ),
					'action'      => array(
						'type' => 'string',
						'enum' => array( 'observed', 'no_change' ),
					),
					'message'     => array( 'type' => 'string' ),
					'article'     => array( 'type' => 'object' ),
					'observation' => array( 'type' => 'object' ),
				),
			),
			'annotations'   => array(
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => true,
			),
			'tool'          => array(
				'description' => 'Append an observation atom — one immutable dated sourced claim about one or more concepts. Use for time-stamped events: release announcements, decisions, incidents, milestones. Observations are append-only and idempotent by (source, observed_on, claim_kind, title). Contradictions are filed as new observations with claim_kind=correction, not edits.',
				'parameters'  => array(
					'title'         => array( 'type' => 'string' ),
					'content'       => array(
						'type'        => 'string',
						'description' => 'Markdown body.',
					),
					'source'        => array(
						'type'        => 'string',
						'description' => 'Canonical source URL.',
					),
					'source_rank'   => array(
						'type' => 'string',
						'enum' => Intelligence_Wiki_Helpers::SOURCE_RANKS,
					),
					'observed_on'   => array(
						'type'        => 'string',
						'description' => 'YYYY-MM-DD.',
					),
					'claim_kind'    => array(
						'type' => 'string',
						'enum' => Intelligence_Wiki_Helpers::CLAIM_KINDS,
					),
					'references'    => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => 'Concept slugs — at least one.',
					),
					'actor'         => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'visibility'    => array(
						'type' => 'string',
						'enum' => Intelligence_Wiki_Helpers::VISIBILITIES,
					),
					'pipeline_slug' => array( 'type' => 'string' ),
				),
				'required'    => array( 'title', 'content', 'source', 'observed_on', 'claim_kind', 'references' ),
			),
		);
	}

	public static function execute( array $input ): array {
		$title = trim( (string) ( $input['title'] ?? '' ) );
		$title = str_contains( $title, '<' ) ? trim( wp_strip_all_tags( $title ) ) : $title;
		if ( '' === $title ) {
			return array(
				'success' => false,
				'message' => 'Title is required for observe.',
			);
		}

		$content = (string) ( $input['content'] ?? '' );
		if ( '' === trim( $content ) ) {
			return array(
				'success' => false,
				'message' => 'Content is required for observe — observations must have a body.',
			);
		}

		$source = trim( (string) ( $input['source'] ?? '' ) );
		if ( '' === $source ) {
			return array(
				'success' => false,
				'message' => 'Source URL is required for observe. No citation, no write.',
			);
		}
		$source_validated = filter_var( $source, FILTER_VALIDATE_URL );
		if ( false === $source_validated ) {
			return array(
				'success' => false,
				'message' => "Source is not a valid URL: {$source}",
			);
		}

		$observed_on_raw = trim( (string) ( $input['observed_on'] ?? '' ) );
		$observed_on     = Intelligence_Wiki_Helpers::validate_observation_date( $observed_on_raw );
		if ( is_wp_error( $observed_on ) ) {
			return array(
				'success' => false,
				'message' => $observed_on->get_error_message(),
			);
		}

		$claim_kind = trim( (string) ( $input['claim_kind'] ?? '' ) );
		if ( ! in_array( $claim_kind, Intelligence_Wiki_Helpers::CLAIM_KINDS, true ) ) {
			return array(
				'success' => false,
				'message' => 'claim_kind must be one of: ' . implode( ', ', Intelligence_Wiki_Helpers::CLAIM_KINDS ),
			);
		}

		$references = Intelligence_Wiki_Helpers::sanitize_slug_list( $input['references'] ?? array() );
		if ( empty( $references ) ) {
			return array(
				'success' => false,
				'message' => 'references[] must contain at least one concept slug. Observations without references cannot participate in the knowledge graph.',
			);
		}

		$source_rank_raw = trim( (string) ( $input['source_rank'] ?? '' ) );
		$source_rank     = in_array( $source_rank_raw, Intelligence_Wiki_Helpers::SOURCE_RANKS, true )
			? $source_rank_raw
			: 'primary';

		$actors = Intelligence_Wiki_Helpers::sanitize_slug_list( $input['actor'] ?? array() );

		$visibility_raw = trim( (string) ( $input['visibility'] ?? '' ) );
		$visibility     = in_array( $visibility_raw, Intelligence_Wiki_Helpers::VISIBILITIES, true )
			? $visibility_raw
			: 'public';

		$pipeline_slug = sanitize_title( (string) ( $input['pipeline_slug'] ?? '' ) );

		// Idempotency check.
		$key         = Intelligence_Wiki_Helpers::compute_observation_key( $source, $observed_on, $claim_kind, $title );
		$existing_id = Intelligence_Wiki_Helpers::find_observation_by_key( $key );
		if ( null !== $existing_id ) {
			$existing = get_post( $existing_id );
			return array(
				'success'     => true,
				'action'      => 'no_change',
				'message'     => "Observation already recorded: {$existing->post_title}",
				'article'     => Intelligence_Wiki_Helpers::format_article( $existing ),
				'observation' => Intelligence_Wiki_Helpers::format_observation_meta( $existing_id ),
			);
		}

		$post_status = Intelligence_Wiki_Helpers::resolve_create_status( $input );
		$parent_id   = Intelligence_Wiki_Helpers::resolve_or_create_observation_parent( $observed_on, $post_status );
		if ( is_wp_error( $parent_id ) ) {
			return array(
				'success' => false,
				'message' => $parent_id->get_error_message(),
			);
		}

		// post_content stores markdown verbatim — see
		// Intelligence_Wiki_Format for the storage contract.

		// Deterministic slug — idempotency-key hash prevents collisions under
		// the same calendar parent when two pipelines observe the same subject
		// on the same day from different sources.
		$slug        = 'obs-' . substr( $key, 0, 12 );
		$ingested_on = gmdate( 'Y-m-d H:i:s' );

		$post_data = array(
			'post_type'      => 'wiki',
			'post_title'     => $title,
			'post_name'      => $slug,
			'post_content'   => $content,
			'post_parent'    => $parent_id,
			'post_status'    => $post_status,
			'post_date_gmt'  => $observed_on . ' 12:00:00',
			'post_date'      => get_date_from_gmt( $observed_on . ' 12:00:00' ),
			'comment_status' => 'closed',
			'ping_status'    => 'closed',
		);

		$post_id = wp_insert_post( $post_data, true );
		if ( is_wp_error( $post_id ) ) {
			return array(
				'success' => false,
				'message' => $post_id->get_error_message(),
			);
		}

		update_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_FLAG, '1' );
		update_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_KEY, $key );
		update_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_SOURCE, $source_validated );
		update_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_SOURCE_RANK, $source_rank );
		update_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_OBSERVED_ON, $observed_on );
		update_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_INGESTED_ON, $ingested_on );
		update_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_CLAIM_KIND, $claim_kind );
		update_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_ACTORS, wp_json_encode( $actors ) );
		update_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_REFERENCES, wp_json_encode( $references ) );
		update_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_VISIBILITY, $visibility );
		if ( '' !== $pipeline_slug ) {
			update_post_meta( $post_id, Intelligence_Wiki_Helpers::META_OBSERVATION_PIPELINE, $pipeline_slug );
		}

		/**
		 * Fires after an observation atom has been written.
		 *
		 * @param int   $post_id  Observation post ID.
		 * @param array $snapshot Normalised observation data.
		 */
		do_action(
			'intelligence_wiki_observation_written',
			(int) $post_id,
			array(
				'key'           => $key,
				'source'        => $source_validated,
				'source_rank'   => $source_rank,
				'observed_on'   => $observed_on,
				'ingested_on'   => $ingested_on,
				'claim_kind'    => $claim_kind,
				'actors'        => $actors,
				'references'    => $references,
				'visibility'    => $visibility,
				'pipeline_slug' => $pipeline_slug,
			)
		);

		$post = get_post( $post_id );

		return array(
			'success'     => true,
			'action'      => 'observed',
			'message'     => "Recorded observation: {$title}",
			'article'     => Intelligence_Wiki_Helpers::format_article( $post ),
			'observation' => Intelligence_Wiki_Helpers::format_observation_meta( (int) $post_id ),
		);
	}
}
