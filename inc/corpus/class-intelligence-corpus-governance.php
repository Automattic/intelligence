<?php
/**
 * Generic corpus governance, index status, and audit primitives.
 *
 * @package Intelligence\Corpus
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Filter-backed corpus registry plus scrubbed audit event store.
 */
final class Intelligence_Corpus_Governance {

	public const STATE_INDEXED     = 'indexed';
	public const STATE_STALE       = 'stale';
	public const STATE_FAILED      = 'failed';
	public const STATE_EXCLUDED    = 'excluded';
	public const STATE_NEVER_INDEX = 'never_index';
	public const STATE_UNKNOWN     = 'unknown';

	private const AUDIT_OPTION = 'intelligence_corpus_audit_events';
	private const AUDIT_LIMIT  = 200;

	/**
	 * Separate buffer for anonymous traffic so it never evicts signed-in or
	 * system events. Holds one aggregate entry per event type, corpus, and hour.
	 */
	private const ANON_AUDIT_OPTION = 'intelligence_corpus_audit_events_anonymous';
	private const ANON_AUDIT_LIMIT  = 50;
	private const ANON_COUNT_PREFIX = 'intelligence_corpus_anon_audit_';

	/**
	 * Register default corpus providers.
	 */
	public static function register(): void {
		add_filter( 'intelligence_corpora', array( self::class, 'register_wiki_corpus' ) );
		add_filter( 'intelligence_corpus_documents', array( self::class, 'add_wiki_documents' ), 10, 2 );
	}

	/**
	 * Add the built-in wiki corpus without assuming any private brain semantics.
	 *
	 * @param array $corpora Existing corpus definitions.
	 * @return array
	 */
	public static function register_wiki_corpus( array $corpora ): array {
		$visibility = Intelligence_Wiki_Public_Read_Policy::get_wiki_visibility();

		$corpora['wiki'] = array(
			'id'                => 'wiki',
			'label'             => __( 'Wiki', 'intelligence' ),
			'source_type'       => 'wiki',
			'visibility'        => $visibility,
			'read_capability'   => Intelligence_Capabilities::read_capability(),
			'manage_capability' => 'edit_pages',
			'description'       => __( 'Local wiki articles managed by Intelligence.', 'intelligence' ),
		);

		return $corpora;
	}

	/**
	 * Return registered corpora.
	 *
	 * @return array<string,array>
	 */
	public static function corpora(): array {
		/**
		 * Filters registered AI corpora.
		 *
		 * Providers should return source-agnostic metadata only; document-level
		 * inspection happens through `intelligence_corpus_documents`.
		 *
		 * @param array<string,array> $corpora Corpus definitions keyed by corpus id.
		 */
		$corpora = apply_filters( 'intelligence_corpora', array() );

		$normalized = array();
		foreach ( $corpora as $id => $corpus ) {
			$id = sanitize_key( (string) ( $corpus['id'] ?? $id ) );
			if ( '' === $id ) {
				continue;
			}

			$normalized[ $id ] = array(
				'id'                => $id,
				'label'             => sanitize_text_field( (string) ( $corpus['label'] ?? $id ) ),
				'source_type'       => sanitize_key( (string) ( $corpus['source_type'] ?? $id ) ),
				'visibility'        => self::normalize_visibility( (string) ( $corpus['visibility'] ?? 'private' ) ),
				'read_capability'   => sanitize_key( (string) ( $corpus['read_capability'] ?? Intelligence_Capabilities::read_capability() ) ),
				'manage_capability' => sanitize_key( (string) ( $corpus['manage_capability'] ?? 'manage_options' ) ),
				'description'       => sanitize_text_field( (string) ( $corpus['description'] ?? '' ) ),
			);
		}

		return $normalized;
	}

	/**
	 * Inspect corpus index state without returning raw document content.
	 *
	 * @param array $args Status arguments.
	 * @return array
	 */
	public static function status( array $args = array() ): array {
		$corpus_filter = sanitize_key( (string) ( $args['corpus'] ?? '' ) );
		$include_docs  = ! empty( $args['include_documents'] );
		$limit         = isset( $args['limit'] ) && (int) $args['limit'] > 0 ? (int) $args['limit'] : 100;
		$limit         = max( 1, min( 500, $limit ) );
		$corpora       = self::corpora();

		$rows = array();
		foreach ( $corpora as $id => $corpus ) {
			if ( '' !== $corpus_filter && $corpus_filter !== $id ) {
				continue;
			}

			$documents = self::documents( $id, $limit );
			$counts    = self::empty_counts();
			foreach ( $documents as $document ) {
				$state = self::normalize_state( (string) ( $document['state'] ?? self::STATE_UNKNOWN ) );
				++$counts[ $state ];
			}

			$row = array(
				'corpus'      => $corpus,
				'permissions' => array(
					'can_query'  => self::can_query( $id ),
					'can_manage' => current_user_can( $corpus['manage_capability'] ),
				),
				'counts'      => $counts,
				'total'       => array_sum( $counts ),
			);

			if ( $include_docs ) {
				$row['documents'] = $documents;
			}

			$rows[] = $row;
		}

		return array(
			'success' => true,
			'corpora' => $rows,
			'count'   => count( $rows ),
		);
	}

	/**
	 * Whether current principal may query a corpus.
	 *
	 * @param string $corpus_id Corpus id.
	 * @param array  $context   Optional request context.
	 * @return bool
	 */
	public static function can_query( string $corpus_id, array $context = array() ): bool {
		$corpora = self::corpora();
		$corpus  = $corpora[ $corpus_id ] ?? null;
		if ( ! is_array( $corpus ) ) {
			return false;
		}

		$allowed = Intelligence_Capabilities::read_capability() === (string) $corpus['read_capability']
			? Intelligence_Capabilities::can_read()
			: current_user_can( (string) $corpus['read_capability'] );
		if ( 'public' === (string) $corpus['visibility'] ) {
			$allowed = true;
		}

		if ( 'wiki' === $corpus_id && class_exists( 'Intelligence_Wiki_Public_Read_Policy' ) ) {
			$allowed = Intelligence_Wiki_Public_Read_Policy::can_read_public_wiki_data();
		}

		/**
		 * Filters corpus query permission.
		 *
		 * @param bool   $allowed   Current decision.
		 * @param string $corpus_id Corpus id.
		 * @param array  $corpus    Corpus metadata.
		 * @param array  $context   Request context.
		 */
		return (bool) apply_filters( 'intelligence_corpus_can_query', $allowed, $corpus_id, $corpus, $context );
	}

	/**
	 * Return source slugs allowed for retrieval.
	 *
	 * @param string[] $sources Source slugs.
	 * @param array    $context Request context.
	 * @return string[]
	 */
	public static function allowed_sources( array $sources, array $context = array() ): array {
		$allowed = array();
		$corpora = self::corpora();
		foreach ( $sources as $source ) {
			$source = sanitize_key( (string) $source );
			if ( '' === $source ) {
				continue;
			}

			if ( ! isset( $corpora[ $source ] ) || self::can_query( $source, $context ) ) {
				$allowed[] = $source;
			}
		}

		return array_values( array_unique( $allowed ) );
	}

	/**
	 * Record a scrubbed audit event.
	 *
	 * @param string $type Event type.
	 * @param array  $data Event data.
	 * @return array Stored event.
	 */
	public static function record_event( string $type, array $data = array() ): array {
		$event = array(
			'id'         => wp_generate_uuid4(),
			'type'       => sanitize_key( $type ),
			'timestamp'  => gmdate( 'c' ),
			'user_id'    => get_current_user_id(),
			'agent_slug' => sanitize_title( (string) ( $data['agent_slug'] ?? '' ) ),
			'corpus'     => sanitize_key( (string) ( $data['corpus'] ?? '' ) ),
			'query_hash' => self::hash_text( (string) ( $data['query'] ?? '' ) ),
			'query_len'  => strlen( (string) ( $data['query'] ?? '' ) ),
			'counts'     => self::sanitize_counts( (array) ( $data['counts'] ?? array() ) ),
			'documents'  => self::sanitize_document_refs( (array) ( $data['documents'] ?? array() ) ),
		);

		/**
		 * Filters a scrubbed corpus audit event before it is persisted.
		 *
		 * Raw content is intentionally absent by default. Integrations that need
		 * richer auditing can append non-sensitive metadata here.
		 *
		 * @param array  $event Scrubbed event.
		 * @param string $type  Event type.
		 * @param array  $data  Original event data.
		 */
		$event = (array) apply_filters( 'intelligence_corpus_audit_event', $event, $type, $data );

		if ( self::is_anonymous_principal() ) {
			return self::record_anonymous_event( $event );
		}

		$events = get_option( self::AUDIT_OPTION, array() );
		$events = is_array( $events ) ? $events : array();
		array_unshift( $events, $event );
		$events = array_slice( $events, 0, self::AUDIT_LIMIT );
		update_option( self::AUDIT_OPTION, $events, false );

		return $event;
	}

	/**
	 * Whether the event comes from a signed-out visitor.
	 *
	 * CLI, cron, and Action Scheduler runs are system principals and keep
	 * per-event auditing.
	 */
	private static function is_anonymous_principal(): bool {
		if ( get_current_user_id() > 0 ) {
			return false;
		}
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return false;
		}
		if ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) {
			return false;
		}

		return ! ( function_exists( 'doing_action' ) && doing_action( 'action_scheduler_run_queue' ) );
	}

	/**
	 * Aggregate an anonymous event into an hourly bucket.
	 *
	 * The first call in a bucket stores one summary entry in the anonymous
	 * buffer; later calls only bump a transient counter, so anonymous
	 * traffic costs no option write per request.
	 *
	 * @param array $event Scrubbed event.
	 * @return array Aggregate event.
	 */
	private static function record_anonymous_event( array $event ): array {
		$hour   = gmdate( 'YmdH' );
		$bucket = substr( md5( (string) ( $event['type'] ?? '' ) . '|' . (string) ( $event['corpus'] ?? '' ) . '|' . $hour ), 0, 16 );
		$key    = self::ANON_COUNT_PREFIX . $bucket;
		$count  = (int) get_transient( $key ) + 1;
		set_transient( $key, $count, DAY_IN_SECONDS );

		$aggregate = array(
			'id'         => 'anon-' . $bucket,
			'type'       => (string) ( $event['type'] ?? '' ),
			'timestamp'  => gmdate( 'Y-m-d\\TH:00:00+00:00' ),
			'user_id'    => 0,
			'agent_slug' => '',
			'corpus'     => (string) ( $event['corpus'] ?? '' ),
			'anonymous'  => true,
			'bucket'     => $bucket,
			'calls'      => $count,
		);
		if ( $count > 1 ) {
			return $aggregate;
		}

		$events = get_option( self::ANON_AUDIT_OPTION, array() );
		$events = is_array( $events ) ? $events : array();
		array_unshift( $events, $aggregate );
		update_option( self::ANON_AUDIT_OPTION, array_slice( $events, 0, self::ANON_AUDIT_LIMIT ), false );

		return $aggregate;
	}

	/**
	 * Return recent scrubbed audit events.
	 *
	 * @param array $args Query args.
	 * @return array[]
	 */
	public static function audit_events( array $args = array() ): array {
		$limit     = isset( $args['limit'] ) && (int) $args['limit'] > 0 ? (int) $args['limit'] : 50;
		$limit     = max( 1, min( self::AUDIT_LIMIT, $limit ) );
		$type      = sanitize_key( (string) ( $args['type'] ?? '' ) );
		$corpus_id = sanitize_key( (string) ( $args['corpus'] ?? '' ) );
		$events    = get_option( self::AUDIT_OPTION, array() );
		$events    = is_array( $events ) ? $events : array();
		$anonymous = get_option( self::ANON_AUDIT_OPTION, array() );
		if ( is_array( $anonymous ) && ! empty( $anonymous ) ) {
			foreach ( $anonymous as $i => $aggregate ) {
				if ( is_array( $aggregate ) && '' !== (string) ( $aggregate['bucket'] ?? '' ) ) {
					$live                     = (int) get_transient( self::ANON_COUNT_PREFIX . $aggregate['bucket'] );
					$anonymous[ $i ]['calls'] = max( (int) ( $aggregate['calls'] ?? 0 ), $live );
				}
			}
			$events = array_merge( $events, $anonymous );
			usort(
				$events,
				static fn( $a, $b ): int => strcmp( (string) ( is_array( $b ) ? ( $b['timestamp'] ?? '' ) : '' ), (string) ( is_array( $a ) ? ( $a['timestamp'] ?? '' ) : '' ) )
			);
		}

		$events = array_values(
			array_filter(
				$events,
				static function ( $event ) use ( $type, $corpus_id ): bool {
					if ( ! is_array( $event ) ) {
						return false;
					}
					if ( '' !== $type && (string) ( $event['type'] ?? '' ) !== $type ) {
						return false;
					}
					if ( '' !== $corpus_id && (string) ( $event['corpus'] ?? '' ) !== $corpus_id ) {
						return false;
					}
					return true;
				}
			)
		);

		return array_slice( $events, 0, $limit );
	}

	/**
	 * Add wiki documents to corpus status inspection.
	 *
	 * @param array  $documents Existing documents.
	 * @param string $corpus_id Corpus id.
	 * @return array
	 */
	public static function add_wiki_documents( array $documents, string $corpus_id ): array {
		if ( 'wiki' !== $corpus_id || ! post_type_exists( 'wiki' ) ) {
			return $documents;
		}

		$posts = get_posts(
			array(
				'post_type'      => 'wiki',
				'post_status'    => array( 'publish', 'private', 'draft', 'pending', 'future' ),
				// phpcs:ignore WordPress.WP.PostsPerPage.posts_per_page_posts_per_page -- Bounded status inspection intentionally samples up to the endpoint cap.
				'posts_per_page' => 500,
				'orderby'        => 'modified',
				'order'          => 'DESC',
			)
		);

		foreach ( $posts as $post ) {
			$state = self::wiki_document_state( $post );
			$path  = class_exists( 'Intelligence_Wiki_Helpers' ) ? Intelligence_Wiki_Helpers::build_path( $post ) : (string) $post->post_name;

			$documents[] = array(
				'id'          => (string) $post->ID,
				'title'       => get_the_title( $post ),
				'path'        => $path,
				'status'      => (string) $post->post_status,
				'state'       => $state,
				'indexed_at'  => (string) get_post_meta( (int) $post->ID, '_intelligence_corpus_indexed_at', true ),
				'error_code'  => sanitize_key( (string) get_post_meta( (int) $post->ID, '_intelligence_corpus_index_error', true ) ),
				'modified_at' => (string) $post->post_modified_gmt,
			);
		}

		return $documents;
	}

	/**
	 * Resolve documents for a corpus.
	 *
	 * @param string $corpus_id Corpus id.
	 * @param int    $limit     Max documents.
	 * @return array[]
	 */
	private static function documents( string $corpus_id, int $limit ): array {
		/**
		 * Filters corpus document status rows.
		 *
		 * Rows should avoid raw content. Required keys: id, state. Suggested keys:
		 * title, path, status, indexed_at, error_code, modified_at.
		 *
		 * @param array[] $documents Existing document rows.
		 * @param string  $corpus_id Corpus id.
		 */
		$documents = apply_filters( 'intelligence_corpus_documents', array(), $corpus_id );
		$rows      = array();

		foreach ( $documents as $document ) {
			$document['state'] = self::normalize_state( (string) ( $document['state'] ?? self::STATE_UNKNOWN ) );
			$rows[]            = self::sanitize_document_row( $document );
			if ( count( $rows ) >= $limit ) {
				break;
			}
		}

		return $rows;
	}

	/**
	 * Resolve wiki document index state.
	 *
	 * @param WP_Post $post Wiki post.
	 * @return string
	 */
	private static function wiki_document_state( WP_Post $post ): string {
		$state = (string) get_post_meta( (int) $post->ID, '_intelligence_corpus_index_state', true );
		if ( '' === $state ) {
			$state = 'publish' === (string) $post->post_status ? self::STATE_INDEXED : self::STATE_EXCLUDED;
		}

		if ( class_exists( 'Intelligence_Wiki_Provenance' ) ) {
			$freshness = Intelligence_Wiki_Provenance::get_freshness( (int) $post->ID );
			if ( ! empty( $freshness['stale_reason'] ) || ! empty( $freshness['new_source_since_update'] ) ) {
				$state = self::STATE_STALE;
			}
		}

		/**
		 * Filters whether a document must never be indexed.
		 *
		 * @param bool    $never_index Current decision.
		 * @param WP_Post $post        Source post.
		 * @param string  $corpus_id   Corpus id.
		 */
		if ( (bool) apply_filters( 'intelligence_corpus_never_index_document', false, $post, 'wiki' ) ) {
			return self::STATE_NEVER_INDEX;
		}

		/**
		 * Filters document index state.
		 *
		 * @param string  $state     Index state.
		 * @param WP_Post $post      Source post.
		 * @param string  $corpus_id Corpus id.
		 */
		return self::normalize_state( (string) apply_filters( 'intelligence_corpus_document_index_state', $state, $post, 'wiki' ) );
	}

	/**
	 * @return array<string,int>
	 */
	private static function empty_counts(): array {
		return array(
			self::STATE_INDEXED     => 0,
			self::STATE_STALE       => 0,
			self::STATE_FAILED      => 0,
			self::STATE_EXCLUDED    => 0,
			self::STATE_NEVER_INDEX => 0,
			self::STATE_UNKNOWN     => 0,
		);
	}

	private static function normalize_state( string $state ): string {
		$state = sanitize_key( $state );
		return in_array( $state, array_keys( self::empty_counts() ), true ) ? $state : self::STATE_UNKNOWN;
	}

	private static function normalize_visibility( string $visibility ): string {
		$visibility = sanitize_key( $visibility );
		return in_array( $visibility, array( 'public', 'private' ), true ) ? $visibility : 'private';
	}

	private static function hash_text( string $text ): string {
		$text = trim( $text );
		return '' === $text ? '' : hash( 'sha256', $text );
	}

	private static function sanitize_counts( array $counts ): array {
		$clean = array();
		foreach ( $counts as $key => $value ) {
			$clean[ sanitize_key( (string) $key ) ] = is_numeric( $value ) ? (int) $value : 0;
		}
		return $clean;
	}

	private static function sanitize_document_refs( array $documents ): array {
		$refs = array();
		foreach ( array_slice( $documents, 0, 50 ) as $document ) {
			if ( ! is_array( $document ) ) {
				continue;
			}
			$refs[] = array(
				'corpus' => sanitize_key( (string) ( $document['corpus'] ?? $document['source_type'] ?? '' ) ),
				'id'     => sanitize_text_field( (string) ( $document['id'] ?? '' ) ),
				'title'  => sanitize_text_field( (string) ( $document['title'] ?? '' ) ),
			);
		}
		return $refs;
	}

	private static function sanitize_document_row( array $document ): array {
		return array(
			'id'          => sanitize_text_field( (string) ( $document['id'] ?? '' ) ),
			'title'       => sanitize_text_field( (string) ( $document['title'] ?? '' ) ),
			'path'        => sanitize_text_field( (string) ( $document['path'] ?? '' ) ),
			'status'      => sanitize_key( (string) ( $document['status'] ?? '' ) ),
			'state'       => self::normalize_state( (string) ( $document['state'] ?? self::STATE_UNKNOWN ) ),
			'indexed_at'  => sanitize_text_field( (string) ( $document['indexed_at'] ?? '' ) ),
			'error_code'  => sanitize_key( (string) ( $document['error_code'] ?? '' ) ),
			'modified_at' => sanitize_text_field( (string) ( $document['modified_at'] ?? '' ) ),
		);
	}
}
