<?php
/**
 * Shared wiki upsert schema fragments.
 *
 * The wiki upsert ability and the Data Machine handler expose the same
 * provenance, freshness, and generated-page metadata contracts. Keep those
 * fragments here so the handler remains a pipeline adapter while the ability
 * remains the single write implementation.
 *
 * @package Intelligence\Wiki
 * @since   0.12.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Wiki_Upsert_Schema {

	/**
	 * JSON schema for wiki source provenance records.
	 *
	 * OpenAI requires every array schema to declare `items`; omitting this
	 * makes the whole request invalid before the model runs.
	 *
	 * @return array<string,mixed>
	 */
	public static function source_record(): array {
		return array(
			'type'       => 'object',
			'properties' => array(
				'provider'          => array( 'type' => 'string' ),
				'source_id'         => array( 'type' => 'string' ),
				'url'               => array( 'type' => 'string' ),
				'source_visibility' => array(
					'type'        => 'string',
					'enum'        => array( 'public', 'private-site', 'internal', 'source-restricted', 'unknown' ),
					'description' => 'Provider-neutral visibility class for this source. Restricted values prevent public wiki reads unless the current principal can edit pages.',
				),
				'title'             => array( 'type' => 'string' ),
				'section'           => array(
					'type'        => 'string',
					'description' => 'Required for generated pages with quality_gates=true. Name the article section, source section, or evidence-bearing claim area supported by this source record; do not leave blank.',
				),
				'fetched_at'        => array( 'type' => 'string' ),
				'last_verified_at'  => array( 'type' => 'string' ),
				'principal'         => array(
					'type'        => 'object',
					'description' => 'Optional principal/auth context that fetched or verified the source. Do not include credentials or session tokens.',
				),
				'confidence'        => array( 'type' => 'number' ),
				'status'            => array( 'type' => 'string' ),
				'source_hash'       => array(
					'type'        => 'string',
					'description' => 'Optional hash of the source file.',
				),
				'extraction'        => array(
					'type'        => 'string',
					'description' => 'Optional method used to extract text from the source file.',
				),
			),
			'required'   => array( 'section' ),
		);
	}

	/**
	 * JSON schema properties for wiki freshness metadata.
	 *
	 * @return array<string,mixed>
	 */
	public static function freshness_properties(): array {
		return array(
			'last_checked_at'             => array( 'type' => 'string' ),
			'last_updated_from_source_at' => array( 'type' => 'string' ),
			'source_queries'              => array(
				'type'  => 'array',
				'items' => array( 'type' => 'string' ),
			),
			'topic_ids'                   => array(
				'type'  => 'array',
				'items' => array( 'type' => 'string' ),
			),
			'stale_reason'                => array( 'type' => 'string' ),
			'refresh_priority'            => array( 'type' => 'number' ),
			'new_source_since_update'     => array( 'type' => 'boolean' ),
		);
	}

	/**
	 * JSON schema properties for generated-page identity metadata.
	 *
	 * @return array<string,mixed>
	 */
	public static function generated_page_properties(): array {
		return array(
			'root'                 => array( 'type' => 'string' ),
			'canonical_source_id'  => array( 'type' => 'string' ),
			'source_hash'          => array( 'type' => 'string' ),
			'target_slug'          => array( 'type' => 'string' ),
			'target_path'          => array( 'type' => 'string' ),
			'provenance'           => array(
				'type'  => 'array',
				'items' => self::source_record(),
			),
			'minimum_useful_words' => array( 'type' => 'number' ),
		);
	}
}
