<?php
/**
 * Wiki Add Document Ability — intelligence/wiki-add-document
 *
 * Turns a media library file into one wiki article holding the file's full
 * text and a link to the file. Text comes from
 * `Intelligence_Wiki_Document_Text`; the write goes through
 * `Intelligence_Wiki_Upsert_Ability`, so storage, sanitising, parents, terms
 * and status behave as they do for any other wiki write.
 *
 * The article is matched to its attachment by a provenance record carrying
 * the attachment ID, the file hash and how the text was extracted.
 *
 * @package Intelligence\Abilities\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Wiki_Add_Document_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-add-document';
	public const TOOL_NAME = 'wiki_add_document';

	/** Provenance provider for media library files. */
	private const PROVIDER = 'wordpress-media';

	protected static function config(): array {
		$description = sprintf(
			'Creates or updates one wiki article from a media library file (PDF, plain text or markdown, up to %1$d MB and %2$d PDF pages). Input: attachment ID and optional title, parent, status and terms. Output: the article, containing the full extracted text, a heading for each PDF page and a link to the file, and how the text was extracted. An unchanged file returns its existing article unmodified. Returns an error and writes nothing when the full text cannot be extracted.',
			(int) ( Intelligence_Wiki_Document_Text::MAX_BYTES / MB_IN_BYTES ),
			Intelligence_Wiki_Document_Text::MAX_PAGES
		);
		$properties  = array(
			'attachment_id' => array(
				'type'        => 'integer',
				'minimum'     => 1,
				'description' => 'Media library attachment ID.',
			),
			'title'         => array(
				'type'        => 'string',
				'description' => 'Article title. Defaults to the existing article title, then the attachment title.',
			),
			'parent'        => array(
				'type'        => 'string',
				'description' => 'Parent slug, slug-path, or ID. Slash paths auto-create missing intermediate nodes.',
			),
			'status'        => array(
				'type'        => 'string',
				'description' => 'Post status (publish, private, draft, pending). Defaults to the existing article status, then the wiki default.',
			),
		);

		return array(
			'label'         => __( 'Add Document to Wiki', 'intelligence' ),
			'write_targets' => array(
				'parent'        => 'parent',
				'status'        => 'status',
				'create_status' => true,
				'attachment'    => 'attachment_id',
			),
			'description'   => $description,
			'input_schema'  => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'required'             => array( 'attachment_id' ),
				'properties'           => $properties,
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
					'action'     => array(
						'type' => 'string',
						'enum' => array( 'created', 'updated', 'no_change', 'rejected' ),
					),
					'message'    => array( 'type' => 'string' ),
					'extraction' => array(
						'type'        => 'string',
						'enum'        => array( Intelligence_Wiki_Document_Text::VIA_FILTER, Intelligence_Wiki_Document_Text::VIA_TEXT, Intelligence_Wiki_Document_Text::VIA_AI_MODEL ),
						'description' => 'How the stored text was extracted.',
					),
					'article'    => array( 'type' => 'object' ),
				),
			),
			'annotations'   => array(
				'readonly'    => false,
				'destructive' => false,
				'idempotent'  => true,
			),
			'tool'          => array(
				'description' => $description,
				'parameters'  => $properties,
				'required'    => array( 'attachment_id' ),
			),
		);
	}

	public static function execute( array $input ): array {
		$attachment_id = (int) ( $input['attachment_id'] ?? 0 );
		$attachment    = $attachment_id > 0 ? get_post( $attachment_id ) : null;
		if ( ! $attachment instanceof \WP_Post || 'attachment' !== $attachment->post_type ) {
			return self::rejected( 'intelligence_document_not_found', sprintf( 'Attachment #%d was not found.', $attachment_id ) );
		}

		$file = (string) get_attached_file( $attachment_id );
		if ( '' === $file || ! is_file( $file ) || ! is_readable( $file ) ) {
			return self::rejected( 'intelligence_document_unreadable', sprintf( 'The file for attachment #%d could not be read.', $attachment_id ) );
		}
		if ( (int) filesize( $file ) > Intelligence_Wiki_Document_Text::MAX_BYTES ) {
			return self::rejected( 'intelligence_document_too_large', sprintf( 'The file is larger than the %s limit.', size_format( Intelligence_Wiki_Document_Text::MAX_BYTES ) ) );
		}
		$hash = (string) hash_file( 'sha256', $file );

		// Everything that can reject the write is checked before extraction, which may call a paid model.
		$existing = self::find_article( $attachment_id );
		if ( $existing instanceof \WP_Post ) {
			$allowed = self::authorize_resolved_write( $existing, (string) $existing->post_status );
			if ( is_wp_error( $allowed ) ) {
				return self::rejected( (string) $allowed->get_error_code(), $allowed->get_error_message() );
			}

			$stored = self::stored_source( (int) $existing->ID, $attachment_id );
			if ( $hash === ( $stored['source_hash'] ?? '' ) ) {
				$article            = Intelligence_Wiki_Helpers::format_article( $existing );
				$article['sources'] = Intelligence_Wiki_Provenance::get_sources( (int) $existing->ID );
				return array(
					'success'    => true,
					'outcome'    => 'committed',
					'retry_safe' => true,
					'action'     => 'no_change',
					'message'    => "No change: {$existing->post_title}",
					'extraction' => $stored['extraction'] ?? '',
					'article'    => $article,
				);
			}
		}

		$title = trim( wp_strip_all_tags( (string) ( $input['title'] ?? '' ) ) );
		if ( '' === $title ) {
			$title = trim( wp_strip_all_tags( $existing instanceof \WP_Post ? $existing->post_title : $attachment->post_title ) );
		}
		if ( '' === $title ) {
			$title = wp_basename( $file );
		}

		if ( ! $existing instanceof \WP_Post ) {
			// Upsert matches by title and parent, which would replace an unrelated article.
			$taken = Intelligence_Wiki_Upsert_Ability::existing_write_target( array( 'slug' => sanitize_title( $title ) ), (string) ( $input['parent'] ?? '' ) );
			if ( $taken instanceof \WP_Post ) {
				return self::rejected( 'intelligence_document_title_taken', sprintf( 'Wiki article #%d already uses this title and parent and was not created from this file.', (int) $taken->ID ) );
			}
		}
		if ( ! empty( $input['terms'] ) ) {
			$terms = Intelligence_Wiki_Helpers::normalize_terms( $input['terms'], true, ! empty( $input['create_missing_terms'] ) );
			if ( is_wp_error( $terms ) ) {
				return self::rejected( (string) $terms->get_error_code(), $terms->get_error_message() );
			}
		}

		$document = Intelligence_Wiki_Document_Text::extract( $attachment_id, $file );
		if ( is_wp_error( $document ) ) {
			return self::rejected( (string) $document->get_error_code(), $document->get_error_message() );
		}

		$url    = (string) wp_get_attachment_url( $attachment_id );
		$upsert = array_intersect_key( $input, array_flip( array( 'parent', 'status', 'terms', 'terms_mode', 'create_missing_terms' ) ) );

		$upsert['title']      = $title;
		$upsert['content']    = self::source_link( wp_basename( $file ), $url ) . "\n\n" . $document['text'];
		$upsert['provenance'] = array(
			array_merge(
				self::source_key( $attachment_id ),
				array(
					'url'         => $url,
					'title'       => $attachment->post_title,
					'fetched_at'  => gmdate( 'c' ),
					'source_hash' => $hash,
					'extraction'  => $document['via'],
				)
			),
		);
		if ( $existing instanceof \WP_Post ) {
			$upsert['slug'] = (string) $existing->ID;
		}

		$result = Intelligence_Wiki_Upsert_Ability::execute( $upsert );
		if ( ! empty( $result['success'] ) ) {
			$result['extraction'] = $document['via'];
		}

		return $result;
	}

	/**
	 * Find the wiki article created from an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return \WP_Post|null
	 */
	public static function find_article( int $attachment_id ): ?\WP_Post {
		$matches = Intelligence_Wiki_Provenance::find_posts_by_source( self::source_key( $attachment_id ) );
		$post    = empty( $matches ) ? null : get_post( $matches[0] );
		return $post instanceof \WP_Post ? $post : null;
	}

	/**
	 * Provenance fields that identify an attachment.
	 *
	 * @param int $attachment_id Attachment ID.
	 * @return array{provider:string,source_id:string,section:string}
	 */
	private static function source_key( int $attachment_id ): array {
		return array(
			'provider'  => self::PROVIDER,
			'source_id' => (string) $attachment_id,
			'section'   => 'document',
		);
	}

	/**
	 * Provenance record an article holds for an attachment.
	 *
	 * @param int $post_id       Wiki article ID.
	 * @param int $attachment_id Attachment ID.
	 * @return array
	 */
	private static function stored_source( int $post_id, int $attachment_id ): array {
		$key = self::source_key( $attachment_id );
		foreach ( Intelligence_Wiki_Provenance::get_sources( $post_id, $key['section'] ) as $source ) {
			if ( $key['provider'] === $source['provider'] && $key['source_id'] === $source['source_id'] ) {
				return $source;
			}
		}
		return array();
	}

	private static function source_link( string $name, string $url ): string {
		return sprintf(
			'**Source file:** [%1$s](%2$s)',
			addcslashes( $name, '\\[]*_`<>' ),
			str_replace( array( '(', ')', ' ' ), array( '%28', '%29', '%20' ), $url )
		);
	}

	private static function rejected( string $code, string $message ): array {
		return array(
			'success'    => false,
			'outcome'    => 'rejected',
			'retry_safe' => true,
			'action'     => 'rejected',
			'error_code' => $code,
			'message'    => $message,
		);
	}
}
