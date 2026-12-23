<?php
/**
 * Wiki Chronology Ability — intelligence/wiki-chronology
 *
 * Return wiki articles grouped into time buckets (day / week / month)
 * over an arbitrary date range. Primary read surface for the
 * observation-atom backbone.
 *
 * Time axis is driven by `post_date_gmt` (observed_on for observations,
 * creation date for concepts). `mode=updated` uses `post_modified_gmt`;
 * `mode=any` unions both.
 *
 * @package Intelligence\Abilities\Wiki
 * @since   0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Wiki_Chronology_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-chronology';
	public const TOOL_NAME = 'wiki_chronology';

	private const CHRONOLOGY_META_KEYS = array(
		Intelligence_Wiki_Helpers::META_OBSERVATION_FLAG,
		Intelligence_Wiki_Helpers::META_OBSERVATION_CLAIM_KIND,
		Intelligence_Wiki_Helpers::META_OBSERVATION_PIPELINE,
		Intelligence_Wiki_Helpers::META_OBSERVATION_SOURCE_RANK,
	);

	protected static function config(): array {
		return array(
			'label'               => __( 'Wiki Chronology', 'intelligence' ),
			'description'         => __( 'Time-bucketed view over the wiki. Supports claim_kind / source_rank / pipeline / references / actor filters.', 'intelligence' ),
			'capability'          => Intelligence_Capabilities::read_capability(),
			'permission_callback' => array( 'Intelligence_Wiki_Public_Read_Policy', 'can_use_public_read_ability' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'since'         => array(
						'type'        => 'string',
						'description' => 'Range start — YYYY-MM-DD or relative (7d, 2w, 3m, 1y). Default 30 days before until.',
					),
					'until'         => array(
						'type'        => 'string',
						'description' => 'Range end — YYYY-MM-DD. Default today UTC.',
					),
					'group'         => array(
						'type'        => 'string',
						'enum'        => array( 'day', 'week', 'month' ),
						'description' => 'Bucket granularity. Default "day".',
					),
					'mode'          => array(
						'type'        => 'string',
						'enum'        => array( 'observed', 'updated', 'any' ),
						'description' => 'Which timestamp drives bucketing. Default "observed".',
					),
					'parent'        => array(
						'type'        => 'string',
						'description' => 'Restrict to a subtree (slug, slug-path, or ID).',
					),
					'claim_kind'    => array(
						'type' => 'string',
						'enum' => Intelligence_Wiki_Helpers::CLAIM_KINDS,
					),
					'source_rank'   => array(
						'type' => 'string',
						'enum' => Intelligence_Wiki_Helpers::SOURCE_RANKS,
					),
					'pipeline_slug' => array( 'type' => 'string' ),
					'references'    => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => 'Must reference ALL given concept slugs (AND semantics).',
					),
					'actor'         => array(
						'type'        => 'array',
						'items'       => array( 'type' => 'string' ),
						'description' => 'Must list ALL given actor slugs (AND semantics).',
					),
					'limit'         => array(
						'type'        => 'integer',
						'description' => 'Max events (1-2000, default 500).',
					),
					'status'        => array(
						'type'        => 'string',
						'description' => 'Post status filter (default "publish").',
					),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'success' => array( 'type' => 'boolean' ),
					'range'   => array( 'type' => 'object' ),
					'filters' => array( 'type' => 'object' ),
					'buckets' => array( 'type' => 'array' ),
					'total'   => array( 'type' => 'integer' ),
				),
			),
			'annotations'         => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			'tool'                => array(
				'description' => 'Time-bucketed chronology view over wiki + observations. Answer questions like "what did we learn this week" (since=7d), "when was X first observed" (references=X), or "every release announcement in 2024" (claim_kind=release_announcement since=2024-01-01 until=2024-12-31 group=month). Read-only.',
				'parameters'  => array(
					'since'         => array( 'type' => 'string' ),
					'until'         => array( 'type' => 'string' ),
					'group'         => array(
						'type' => 'string',
						'enum' => array( 'day', 'week', 'month' ),
					),
					'mode'          => array(
						'type' => 'string',
						'enum' => array( 'observed', 'updated', 'any' ),
					),
					'parent'        => array( 'type' => 'string' ),
					'claim_kind'    => array(
						'type' => 'string',
						'enum' => Intelligence_Wiki_Helpers::CLAIM_KINDS,
					),
					'source_rank'   => array(
						'type' => 'string',
						'enum' => Intelligence_Wiki_Helpers::SOURCE_RANKS,
					),
					'pipeline_slug' => array( 'type' => 'string' ),
					'references'    => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'actor'         => array(
						'type'  => 'array',
						'items' => array( 'type' => 'string' ),
					),
					'limit'         => array( 'type' => 'integer' ),
				),
			),
		);
	}

	public static function execute( array $input ): array {
		$terms = Intelligence_Wiki_Helpers::normalize_terms( $input['terms'] ?? array() );
		if ( is_wp_error( $terms ) ) {
			return Intelligence_Wiki_Helpers::terms_error( $terms );
		}
		$until_raw = trim( (string) ( $input['until'] ?? '' ) );
		$until     = '' !== $until_raw
			? Intelligence_Wiki_Helpers::parse_chronology_date( $until_raw, 'until' )
			: gmdate( 'Y-m-d' );
		if ( is_wp_error( $until ) ) {
			return array(
				'success' => false,
				'message' => $until->get_error_message(),
			);
		}

		$since_raw = trim( (string) ( $input['since'] ?? '' ) );
		$since_all = 'all' === strtolower( $since_raw );
		if ( $since_all ) {
			$since = null;
		} elseif ( '' !== $since_raw ) {
			$since = Intelligence_Wiki_Helpers::parse_chronology_date( $since_raw, 'since', $until );
		} else {
			$since_timestamp = strtotime( $until . ' -30 days UTC' );
			$since           = gmdate( 'Y-m-d', false === $since_timestamp ? null : $since_timestamp );
		}
		if ( null !== $since && is_wp_error( $since ) ) {
			return array(
				'success' => false,
				'message' => $since->get_error_message(),
			);
		}

		if ( null !== $since && strtotime( $since . ' UTC' ) > strtotime( $until . ' UTC' ) ) {
			return array(
				'success' => false,
				'message' => "since ({$since}) cannot be after until ({$until}).",
			);
		}

		$group_raw = strtolower( trim( (string) ( $input['group'] ?? 'day' ) ) );
		$group     = in_array( $group_raw, array( 'day', 'week', 'month' ), true ) ? $group_raw : 'day';

		$mode_raw = strtolower( trim( (string) ( $input['mode'] ?? 'observed' ) ) );
		$mode     = in_array( $mode_raw, array( 'observed', 'updated', 'any' ), true ) ? $mode_raw : 'observed';

		$meta_query = array( 'relation' => 'AND' );

		// Always hide calendar parent scaffolding.
		$meta_query[] = array(
			'key'     => Intelligence_Wiki_Helpers::META_CALENDAR_PARENT,
			'compare' => 'NOT EXISTS',
		);

		$claim_kind = trim( (string) ( $input['claim_kind'] ?? '' ) );
		if ( '' !== $claim_kind ) {
			$meta_query[] = array(
				'key'     => Intelligence_Wiki_Helpers::META_OBSERVATION_CLAIM_KIND,
				'value'   => $claim_kind,
				'compare' => '=',
			);
		}

		$source_rank = trim( (string) ( $input['source_rank'] ?? '' ) );
		if ( in_array( $source_rank, Intelligence_Wiki_Helpers::SOURCE_RANKS, true ) ) {
			$meta_query[] = array(
				'key'     => Intelligence_Wiki_Helpers::META_OBSERVATION_SOURCE_RANK,
				'value'   => $source_rank,
				'compare' => '=',
			);
		}

		$pipeline_slug = trim( (string) ( $input['pipeline_slug'] ?? '' ) );
		if ( '' !== $pipeline_slug ) {
			$meta_query[] = array(
				'key'     => Intelligence_Wiki_Helpers::META_OBSERVATION_PIPELINE,
				'value'   => $pipeline_slug,
				'compare' => '=',
			);
		}

		/*
		 * references / actor — AND semantics via LIKE against JSON-encoded meta.
		 * wp_json_encode() does NOT escape forward slashes on this PHP build; if
		 * a future PHP/WP combo starts emitting `\/` the LIKE stops matching —
		 * at which point move to a taxonomy mirror.
		 */
		$references = Intelligence_Wiki_Helpers::sanitize_slug_list( $input['references'] ?? array() );
		foreach ( $references as $slug ) {
			$meta_query[] = array(
				'key'     => Intelligence_Wiki_Helpers::META_OBSERVATION_REFERENCES,
				'value'   => '"' . $slug . '"',
				'compare' => 'LIKE',
			);
		}

		$actors = Intelligence_Wiki_Helpers::sanitize_slug_list( $input['actor'] ?? array() );
		foreach ( $actors as $actor ) {
			$meta_query[] = array(
				'key'     => Intelligence_Wiki_Helpers::META_OBSERVATION_ACTORS,
				'value'   => '"' . $actor . '"',
				'compare' => 'LIKE',
			);
		}

		$parent_id  = 0;
		$parent_raw = (string) ( $input['parent'] ?? '' );
		if ( '' !== $parent_raw && '0' !== $parent_raw ) {
			$resolved = Intelligence_Wiki_Helpers::resolve_article_id( $parent_raw );
			// A parent the principal may not read is reported like a missing one.
			if ( is_wp_error( $resolved ) || ! Intelligence_Wiki_Public_Read_Policy::can_read_wiki_result( (int) $resolved ) ) {
				return array(
					'success' => false,
					'message' => "Parent not found: {$parent_raw}",
				);
			}
			$parent_id = (int) $resolved;
		}

		$date_column       = 'observed' === $mode || 'any' === $mode ? 'post_date_gmt' : 'post_modified_gmt';
		$date_query_clause = array(
			'column'    => $date_column,
			'before'    => $until . ' 23:59:59',
			'inclusive' => true,
		);
		if ( null !== $since ) {
			$date_query_clause['after'] = $since . ' 00:00:00';
		}
		$date_query = array( $date_query_clause );

		$limit = (int) ( $input['limit'] ?? 500 );
		$limit = 0 === $limit ? 0 : max( 1, min( $limit, 2000 ) );

		$status = Intelligence_Wiki_Helpers::resolve_query_status( $input );

		$query_args = array(
			'post_type'              => 'wiki',
			'post_status'            => $status,
			'posts_per_page'         => 0 === $limit ? -1 : $limit,
			'orderby'                => 'date',
			'order'                  => 'ASC',
			'date_query'             => $date_query,
			'no_found_rows'          => true,
			'update_post_meta_cache' => false,
			'update_post_term_cache' => false,
			'suppress_filters'       => false,
		);
		if ( count( $meta_query ) > 1 ) {
			$query_args['meta_query'] = $meta_query;
		}
		if ( $parent_id > 0 ) {
			$query_args['post_parent__in'] = Intelligence_Wiki_Helpers::expand_parent_subtree( $parent_id );
		}

		$query_args['tax_query'] = Intelligence_Wiki_Helpers::terms_query( $terms );
		$posts_observed          = self::query_chronology_posts( $query_args );
		$posts_updated           = array();

		if ( 'any' === $mode || 'updated' === $mode ) {
			$upd_args                            = $query_args;
			$upd_args['date_query'][0]['column'] = 'post_modified_gmt';
			$upd_args['orderby']                 = 'modified';
			$posts_updated                       = self::query_chronology_posts( $upd_args );
		}

		$posts_observed = Intelligence_Wiki_Public_Read_Policy::filter_wiki_results( $posts_observed, 'ID', 'post_status' )['items'];
		$posts_updated  = Intelligence_Wiki_Public_Read_Policy::filter_wiki_results( $posts_updated, 'ID', 'post_status' )['items'];

		$events = array();

		if ( 'observed' === $mode || 'any' === $mode ) {
			foreach ( $posts_observed as $post ) {
				$events[] = self::build_projected_chronology_event( $post, 'observed', self::projected_post_datetime( $post, 'post_date_gmt' ) );
			}
		}
		if ( 'updated' === $mode || 'any' === $mode ) {
			foreach ( $posts_updated as $post ) {
				$post_date_gmt     = self::projected_post_datetime( $post, 'post_date_gmt' );
				$post_modified_gmt = self::projected_post_datetime( $post, 'post_modified_gmt' );
				if ( 'any' === $mode && substr( $post_date_gmt, 0, 10 ) === substr( $post_modified_gmt, 0, 10 ) ) {
					continue;
				}
				$events[] = self::build_projected_chronology_event( $post, 'updated', $post_modified_gmt );
			}
		}

		usort( $events, static fn( $a, $b ): int => strcmp( $a['occurred_at'], $b['occurred_at'] ) );

		$buckets = array();
		foreach ( $events as $ev ) {
			$label = Intelligence_Wiki_Helpers::chronology_bucket_label( $ev['occurred_at'], $group );
			if ( ! isset( $buckets[ $label ] ) ) {
				$buckets[ $label ] = array(
					'label'    => $label,
					'group'    => $group,
					'count'    => 0,
					'articles' => array(),
				);
			}
			++$buckets[ $label ]['count'];
			$buckets[ $label ]['articles'][] = $ev;
		}

		ksort( $buckets );
		$buckets = array_values( $buckets );

		return array(
			'success' => true,
			'range'   => array(
				'since' => $since_all ? 'all' : $since,
				'until' => $until,
				'group' => $group,
				'mode'  => $mode,
			),
			'filters' => array_filter(
				array(
					'parent'        => $parent_id > 0 ? $parent_id : null,
					'claim_kind'    => '' !== $claim_kind ? $claim_kind : null,
					'source_rank'   => '' !== $source_rank ? $source_rank : null,
					'pipeline_slug' => '' !== $pipeline_slug ? $pipeline_slug : null,
					'references'    => ! empty( $references ) ? $references : null,
					'actor'         => ! empty( $actors ) ? $actors : null,
					'status'        => $status,
				),
				static fn( $v ): bool => null !== $v
			),
			'buckets' => $buckets,
			'total'   => array_sum( array_column( $buckets, 'count' ) ),
		);
	}

	/**
	 * Query only IDs through WordPress filters, then fetch chronology projection columns.
	 *
	 * @param array $query_args Base WP query arguments.
	 * @return array<int, WP_Post|array<string, mixed>> Projected post rows.
	 */
	private static function query_chronology_posts( array $query_args ): array {
		global $wpdb;

		if ( ! is_object( $wpdb ) || ! method_exists( $wpdb, 'prepare' ) || ! method_exists( $wpdb, 'get_results' ) ) {
			$hydrated_posts = array();
			foreach ( get_posts( $query_args ) as $hydrated_post ) {
				if ( $hydrated_post instanceof WP_Post ) {
					$hydrated_posts[] = $hydrated_post;
				}
			}

			return $hydrated_posts;
		}

		$id_args           = $query_args;
		$id_args['fields'] = 'ids';

		$raw_ids = get_posts( $id_args );
		$ids     = array();
		foreach ( $raw_ids as $raw_id ) {
			if ( is_numeric( $raw_id ) ) {
				$ids[] = (int) $raw_id;
			}
		}
		if ( empty( $ids ) ) {
			return array();
		}

		$rows = self::fetch_projected_post_rows( $ids );
		$meta = self::fetch_projected_post_meta( $ids );

		$projected = array();
		foreach ( $ids as $id ) {
			if ( ! isset( $rows[ $id ] ) ) {
				continue;
			}

			$row                    = $rows[ $id ];
			$row['chronology_meta'] = $meta[ $id ] ?? array();
			$projected[]            = $row;
		}

		return $projected;
	}

	/**
	 * Fetch post columns needed by chronology responses.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int, array<string, mixed>>
	 */
	private static function fetch_projected_post_rows( array $ids ): array {
		global $wpdb;

		$by_id = array();
		foreach ( array_chunk( $ids, 1000 ) as $chunk ) {
			$placeholders = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$query = "SELECT ID, post_title, post_name, post_parent, post_status, post_password, post_date_gmt, post_modified_gmt
				FROM {$wpdb->posts}
				WHERE ID IN ({$placeholders})";
			$sql   = $wpdb->prepare(
				$query,
				$chunk
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above with generated placeholders for the current chunk.
			foreach ( $wpdb->get_results( $sql ) as $row ) {
				$by_id[ (int) $row->ID ] = get_object_vars( $row );
			}
		}

		return $by_id;
	}

	/**
	 * Fetch only the meta fields needed to render chronology events.
	 *
	 * @param int[] $ids Post IDs.
	 * @return array<int, array<string, string>> Meta map by post ID.
	 */
	private static function fetch_projected_post_meta( array $ids ): array {
		global $wpdb;

		$keys = self::CHRONOLOGY_META_KEYS;
		$meta = array();
		foreach ( array_chunk( $ids, 1000 ) as $chunk ) {
			$id_placeholders  = implode( ', ', array_fill( 0, count( $chunk ), '%d' ) );
			$key_placeholders = implode( ', ', array_fill( 0, count( $keys ), '%s' ) );
			// phpcs:disable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
			$query = "SELECT post_id, meta_key, meta_value
				FROM {$wpdb->postmeta}
				WHERE post_id IN ({$id_placeholders})
				AND meta_key IN ({$key_placeholders})";
			$sql   = $wpdb->prepare(
				$query,
				array_merge( $chunk, $keys )
			);
			// phpcs:enable WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQL.NotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare

			// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- Prepared above with generated placeholders for the current chunk.
			foreach ( $wpdb->get_results( $sql ) as $row ) {
				$post_id = (int) $row->post_id;
				if ( ! isset( $meta[ $post_id ] ) ) {
					$meta[ $post_id ] = array();
				}
				$meta[ $post_id ][ (string) $row->meta_key ] = (string) $row->meta_value;
			}
		}

		return $meta;
	}

	/**
	 * Build the stable chronology event shape from projected post/meta data.
	 *
	 * @param WP_Post|array<string, mixed> $post        Projected post row.
	 * @param string                       $event_kind  `observed` | `updated`.
	 * @param string                       $occurred_at MySQL datetime used for bucketing.
	 * @return array
	 */
	private static function build_projected_chronology_event( $post, string $event_kind, string $occurred_at ): array {
		if ( $post instanceof WP_Post ) {
			return Intelligence_Wiki_Helpers::build_chronology_event( $post, $event_kind, $occurred_at );
		}

		$meta        = is_array( $post['chronology_meta'] ?? null ) ? $post['chronology_meta'] : array();
		$is_obs      = '1' === (string) ( $meta[ Intelligence_Wiki_Helpers::META_OBSERVATION_FLAG ] ?? '' );
		$claim_kind  = $is_obs ? (string) ( $meta[ Intelligence_Wiki_Helpers::META_OBSERVATION_CLAIM_KIND ] ?? '' ) : '';
		$pipeline    = $is_obs ? (string) ( $meta[ Intelligence_Wiki_Helpers::META_OBSERVATION_PIPELINE ] ?? '' ) : '';
		$source_rank = $is_obs ? (string) ( $meta[ Intelligence_Wiki_Helpers::META_OBSERVATION_SOURCE_RANK ] ?? '' ) : '';

		$event = array(
			'id'             => (int) ( $post['ID'] ?? 0 ),
			'title'          => (string) ( $post['post_title'] ?? '' ),
			'slug'           => (string) ( $post['post_name'] ?? '' ),
			'path'           => self::build_projected_path( $post ),
			'event_kind'     => $event_kind,
			'occurred_at'    => $occurred_at,
			'is_observation' => $is_obs,
		);

		if ( $is_obs ) {
			$event['claim_kind']  = $claim_kind;
			$event['source_rank'] = $source_rank;
			if ( '' !== $pipeline ) {
				$event['pipeline_slug'] = $pipeline;
			}
		}

		return $event;
	}

	/**
	 * Build a wiki slug path without hydrating the event post itself.
	 *
	 * @param array<string, mixed> $post Projected post row.
	 * @return string Full slug path.
	 */
	private static function build_projected_path( array $post ): string {
		$parts     = array( (string) ( $post['post_name'] ?? '' ) );
		$parent_id = (int) ( $post['post_parent'] ?? 0 );

		while ( $parent_id > 0 ) {
			$parent = get_post( $parent_id );
			if ( ! $parent instanceof WP_Post || Intelligence_Wiki_Helpers::is_withheld( $parent_id ) ) {
				break;
			}

			array_unshift( $parts, $parent->post_name );
			$parent_id = (int) $parent->post_parent;
		}

		return implode( '/', $parts );
	}

	/**
	 * Read a chronology datetime from a hydrated or projected post.
	 *
	 * @param WP_Post|array<string, mixed> $post Projected or hydrated post.
	 * @param string                       $key  Datetime field name.
	 * @return string
	 */
	private static function projected_post_datetime( $post, string $key ): string {
		if ( $post instanceof WP_Post ) {
			return (string) $post->{$key};
		}

		return (string) ( $post[ $key ] ?? '' );
	}
}
