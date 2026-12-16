<?php
/**
 * Root-scoped wiki timeline event storage helpers.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores distilled timeline events derived from wiki pages and graph context.
 */
class Intelligence_Wiki_Timeline_Store {

	private const SCHEMA_VERSION = '1';
	private const EVENT_TABLE    = 'intelligence_wiki_timeline_events';

	/**
	 * Ensure the timeline event table exists.
	 */
	public static function ensure_schema(): void {
		$installed = (string) get_option( 'intelligence_wiki_timeline_schema_version', '' );
		if ( self::SCHEMA_VERSION === $installed ) {
			return;
		}

		global $wpdb;

		$charset_collate = is_object( $wpdb ) && method_exists( $wpdb, 'get_charset_collate' ) ? $wpdb->get_charset_collate() : '';
		$table           = self::events_table();

		if ( ! function_exists( 'dbDelta' ) ) {
			require_once ABSPATH . 'wp-admin/includes/upgrade.php';
		}

		dbDelta(
			"CREATE TABLE {$table} (
				id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
				root_slug varchar(191) NOT NULL,
				event_key char(40) NOT NULL,
				occurred_at datetime NOT NULL,
				title text NOT NULL,
				gist text NOT NULL,
				event_type varchar(60) NOT NULL DEFAULT 'milestone',
				importance decimal(5,4) NOT NULL DEFAULT 0.5000,
				confidence decimal(5,4) NOT NULL DEFAULT 0.7000,
				status varchar(20) NOT NULL DEFAULT 'active',
				payload longtext NULL,
				created_at datetime NOT NULL,
				updated_at datetime NOT NULL,
				PRIMARY KEY  (id),
				UNIQUE KEY root_event (root_slug, event_key),
				KEY root_date (root_slug, occurred_at),
				KEY root_type (root_slug, event_type),
				KEY root_importance (root_slug, importance)
			) {$charset_collate};"
		);

		update_option( 'intelligence_wiki_timeline_schema_version', self::SCHEMA_VERSION, true );
	}

	/**
	 * Upsert one timeline event.
	 *
	 * @param array $event Event payload.
	 * @return array{success:bool,event?:array,message?:string}
	 */
	public static function upsert_event( array $event ): array {
		$root        = self::normalize_slug( (string) ( $event['root'] ?? $event['root_slug'] ?? '' ) );
		$occurred_at = self::normalize_datetime( (string) ( $event['occurred_at'] ?? '' ) );
		$title       = trim( (string) ( $event['title'] ?? '' ) );
		if ( '' === $root || '' === $occurred_at || '' === $title ) {
			return array(
				'success' => false,
				'message' => 'Timeline event root, occurred_at, and title are required.',
			);
		}

		self::ensure_schema();

		$event_key = (string) ( $event['event_key'] ?? '' );
		if ( '' === $event_key ) {
			$event_key = sha1( implode( '|', array( $root, substr( $occurred_at, 0, 10 ), self::normalize_slug( $title ) ) ) );
		}

		$now  = self::now();
		$data = array(
			'root_slug'   => $root,
			'event_key'   => $event_key,
			'occurred_at' => $occurred_at,
			'title'       => $title,
			'gist'        => trim( (string) ( $event['gist'] ?? '' ) ),
			'event_type'  => self::normalize_event_type( (string) ( $event['event_type'] ?? 'milestone' ) ),
			'importance'  => self::clamp_decimal( (float) ( $event['importance'] ?? 0.5 ) ),
			'confidence'  => self::clamp_decimal( (float) ( $event['confidence'] ?? 0.7 ) ),
			'status'      => self::normalize_status( (string) ( $event['status'] ?? 'active' ) ),
			'payload'     => wp_json_encode( (array) ( $event['payload'] ?? array() ) ),
			'updated_at'  => $now,
		);

		global $wpdb;
		$existing = self::get_event_by_key( $root, $event_key );
		$formats  = array( '%s', '%s', '%s', '%s', '%s', '%s', '%f', '%f', '%s', '%s', '%s' );
		if ( $existing ) {
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->update( self::events_table(), $data, array( 'id' => (int) $existing['id'] ), $formats, array( '%d' ) );
		} else {
			$data['created_at'] = $now;
			$formats[]          = '%s';
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery
			$wpdb->insert( self::events_table(), $data, $formats );
		}

		return array(
			'success' => true,
			'event'   => self::get_event_by_key( $root, $event_key ),
		);
	}

	/**
	 * Materialize deterministic event candidates from wiki pages.
	 *
	 * @param array $args Materialization args.
	 * @return array{success:bool,scanned:int,written:int,events:array<int,array>,message?:string}
	 */
	public static function materialize_from_wiki( array $args = array() ): array {
		$root = self::normalize_slug( (string) ( $args['root'] ?? '' ) );
		if ( '' === $root ) {
			return array(
				'success' => false,
				'scanned' => 0,
				'written' => 0,
				'events'  => array(),
				'message' => 'Timeline materialization requires root.',
			);
		}

		$parent_id = self::resolve_root_post_id( $root );
		if ( $parent_id <= 0 ) {
			return array(
				'success' => false,
				'scanned' => 0,
				'written' => 0,
				'events'  => array(),
				'message' => 'Root wiki page not found.',
			);
		}

		$limit = max( 1, min( 500, (int) ( $args['limit'] ?? 100 ) ) );
		$ids   = class_exists( 'Intelligence_Wiki_Helpers' ) ? Intelligence_Wiki_Helpers::expand_parent_subtree( $parent_id ) : array( $parent_id );
		$posts = get_posts(
			array(
				'post_type'        => 'wiki',
				'post_status'      => 'publish',
				'post__in'         => $ids,
				'posts_per_page'   => $limit,
				'orderby'          => 'date',
				'order'            => 'DESC',
				'no_found_rows'    => true,
				'suppress_filters' => false,
			)
		);

		$written = 0;
		$events  = array();
		foreach ( $posts as $post ) {
			$candidate = self::candidate_from_post( $root, $post );
			if ( empty( $candidate ) ) {
				continue;
			}

			$result = self::upsert_event( $candidate );
			if ( ! empty( $result['success'] ) && ! empty( $result['event'] ) ) {
				++$written;
				$events[] = $result['event'];
			}
		}

		return array(
			'success' => true,
			'scanned' => count( $posts ),
			'written' => $written,
			'events'  => $events,
		);
	}

	/**
	 * Query stored timeline events grouped by time bucket.
	 *
	 * @param array $args Query args.
	 * @return array{success:bool,range:array,filters:array,buckets:array,total:int,message?:string}
	 */
	public static function query_events( array $args = array() ): array {
		self::ensure_schema();

		$until             = self::parse_date_arg( (string) ( $args['until'] ?? '' ), gmdate( 'Y-m-d' ) );
		$default_since_raw = strtotime( $until . ' -1 year UTC' );
		$default_since     = false === $default_since_raw ? gmdate( 'Y-m-d' ) : gmdate( 'Y-m-d', $default_since_raw );
		$since             = self::parse_date_arg( (string) ( $args['since'] ?? '' ), $default_since, $until );
		if ( strtotime( $since . ' UTC' ) > strtotime( $until . ' UTC' ) ) {
			return array(
				'success' => false,
				'range'   => array(),
				'filters' => array(),
				'buckets' => array(),
				'total'   => 0,
				'message' => 'since cannot be after until.',
			);
		}

		$group          = in_array( (string) ( $args['group'] ?? 'month' ), array( 'day', 'week', 'month' ), true ) ? (string) $args['group'] : 'month';
		$root           = self::normalize_slug( (string) ( $args['root'] ?? '' ) );
		$event_type     = self::normalize_event_type( (string) ( $args['event_type'] ?? '' ) );
		$min_importance = max( 0, min( 1, (float) ( $args['min_importance'] ?? 0 ) ) );
		$limit          = max( 1, min( 500, (int) ( $args['limit'] ?? 100 ) ) );

		$where  = array( 'status = %s', 'occurred_at >= %s', 'occurred_at <= %s', 'importance >= %f' );
		$params = array( 'active', $since . ' 00:00:00', $until . ' 23:59:59', $min_importance );
		if ( '' !== $root && 'all' !== $root ) {
			$where[]  = 'root_slug = %s';
			$params[] = $root;
		}
		if ( '' !== $event_type ) {
			$where[]  = 'event_type = %s';
			$params[] = $event_type;
		}
		$params[] = $limit;

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		// phpcs:disable WordPress.DB.PreparedSQL -- Table name is owned by this class.
		$rows = $wpdb->get_results(
			$wpdb->prepare(
				'SELECT * FROM ' . self::events_table() . ' WHERE ' . implode( ' AND ', $where ) . ' ORDER BY occurred_at ASC, importance DESC, id ASC LIMIT %d',
				$params
			),
			ARRAY_A
		);
		// phpcs:enable WordPress.DB.PreparedSQL

		$buckets = array();
		$omitted = 0;
		foreach ( (array) $rows as $row ) {
			$event = self::format_event( $row );
			if ( ! self::can_read_event( $event ) ) {
				++$omitted;
				continue;
			}
			$label = class_exists( 'Intelligence_Wiki_Helpers' ) ? Intelligence_Wiki_Helpers::chronology_bucket_label( $event['occurred_at'], $group ) : substr( $event['occurred_at'], 0, 7 );
			if ( ! isset( $buckets[ $label ] ) ) {
				$buckets[ $label ] = array(
					'label'  => $label,
					'group'  => $group,
					'count'  => 0,
					'events' => array(),
				);
			}
			++$buckets[ $label ]['count'];
			$buckets[ $label ]['events'][] = $event;
		}

		$result = array(
			'success' => true,
			'range'   => array(
				'since' => $since,
				'until' => $until,
				'group' => $group,
			),
			'filters' => array_filter(
				array(
					'root'           => '' !== $root ? $root : null,
					'event_type'     => '' !== $event_type ? $event_type : null,
					'min_importance' => $min_importance > 0 ? $min_importance : null,
				)
			),
			'buckets' => array_values( $buckets ),
			'total'   => array_sum( array_column( $buckets, 'count' ) ),
		);

		$omitted = class_exists( 'Intelligence_Wiki_Public_Read_Policy' ) ? Intelligence_Wiki_Public_Read_Policy::reportable_omitted( $omitted ) : 0;
		if ( $omitted > 0 ) {
			$result['omitted']     = $omitted;
			$result['diagnostics'] = Intelligence_Wiki_Public_Read_Policy::omission_diagnostics( $omitted );
		}

		return $result;
	}

	/**
	 * Whether the current principal may read every wiki page an event cites.
	 *
	 * Events derived from pages that fail the shared wiki result policy
	 * (published status and source provenance) are withheld.
	 *
	 * @param array $event Formatted event.
	 */
	private static function can_read_event( array $event ): bool {
		if ( ! class_exists( 'Intelligence_Wiki_Public_Read_Policy' ) ) {
			return true;
		}

		foreach ( (array) ( $event['payload']['source_page_ids'] ?? array() ) as $page_id ) {
			if ( ! Intelligence_Wiki_Public_Read_Policy::can_read_wiki_result( (int) $page_id ) ) {
				return false;
			}
		}

		return true;
	}

	/**
	 * Delete all stored events for one root.
	 *
	 * @param string $root Root slug.
	 * @return int Deleted rows.
	 */
	public static function delete_root_events( string $root ): int {
		$root = self::normalize_slug( $root );
		if ( '' === $root ) {
			return 0;
		}

		self::ensure_schema();

		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->delete( self::events_table(), array( 'root_slug' => $root ), array( '%s' ) );
	}

	private static function candidate_from_post( string $root, WP_Post $post ): array {
		if ( (int) $post->post_parent <= 0 ) {
			return array();
		}

		$title = trim( (string) $post->post_title );
		if ( '' === $title ) {
			return array();
		}
		if ( self::is_reference_page_title( $title ) ) {
			return array();
		}

		$source_url = (string) get_post_meta( $post->ID, '_datamachine_source_url', true );
		if ( '' === $source_url ) {
			return array();
		}

		$text       = strtolower( $title . "\n" . wp_strip_all_tags( (string) $post->post_content ) );
		$type       = self::classify_text( $text );
		$importance = self::score_text( $text, $type, (int) $post->ID );
		if ( $importance < 0.62 ) {
			return array();
		}

		$occurred_at = (string) get_post_meta( $post->ID, '_datamachine_original_date_gmt', true );
		if ( '' === $occurred_at ) {
			$occurred_at = (string) $post->post_date_gmt;
		}

		$path = class_exists( 'Intelligence_Wiki_Helpers' ) ? Intelligence_Wiki_Helpers::build_path( $post ) : $post->post_name;

		return array(
			'root'        => $root,
			'event_key'   => sha1( implode( '|', array( $root, (int) $post->ID, substr( $occurred_at, 0, 10 ), $type ) ) ),
			'occurred_at' => $occurred_at,
			'title'       => $title,
			'gist'        => self::first_sentence( (string) $post->post_content ),
			'event_type'  => $type,
			'importance'  => $importance,
			'confidence'  => 0.72,
			'payload'     => array(
				'source_page_ids' => array( (int) $post->ID ),
				'source_urls'     => array( $source_url ),
				'wiki_path'       => $path,
			),
		);
	}

	private static function classify_text( string $text ): string {
		$map = array(
			'launch'         => array( 'launch', 'launched', 'launching', 'release', 'released', 'rollout', 'shipped' ),
			'resolution'     => array( 'resolved', 'fixed', 'closed', 'completed' ),
			'decision'       => array( 'decision', 'decided', 'approved', 'chosen', 'aligned' ),
			'proposal'       => array( 'proposal', 'proposes', 'pitch', 'plan' ),
			'strategy_shift' => array( 'strategy', 'shift', 'pivot', 'direction' ),
			'regression'     => array( 'regression', 'regressed' ),
			'incident'       => array( 'incident', 'outage', 'fatal', 'broken', 'failure' ),
		);
		foreach ( $map as $type => $needles ) {
			foreach ( $needles as $needle ) {
				if ( preg_match( '/\b' . preg_quote( $needle, '/' ) . '\b/i', $text ) ) {
					return $type;
				}
			}
		}
		return 'milestone';
	}

	private static function is_reference_page_title( string $title ): bool {
		$title = strtolower( trim( $title ) );
		if ( '' === $title ) {
			return true;
		}

		foreach ( array( 'history', 'overview', 'reference', 'introduction', 'what is', 'how to' ) as $needle ) {
			if ( preg_match( '/\b' . preg_quote( $needle, '/' ) . '\b/i', $title ) ) {
				return true;
			}
		}

		return false;
	}

	private static function score_text( string $text, string $type, int $page_id ): float {
		$score = 'milestone' === $type ? 0.48 : 0.66;
		foreach ( array( 'major', 'important', 'retrospective', 'mvp', 'production', 'architecture' ) as $needle ) {
			if ( str_contains( $text, $needle ) ) {
				$score += 0.05;
			}
		}
		$score += min( 0.15, self::graph_relation_count_for_page( $page_id ) * 0.03 );
		return self::clamp_decimal( $score );
	}

	private static function graph_relation_count_for_page( int $page_id ): int {
		if ( '' === (string) get_option( 'intelligence_wiki_graph_schema_version', '' ) ) {
			return 0;
		}

		global $wpdb;
		$table = $wpdb->prefix . 'intelligence_wiki_graph_relations';
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM ' . $table . ' WHERE page_id = %d', $page_id ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
	}

	private static function get_event_by_key( string $root, string $event_key ): ?array {
		global $wpdb;
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery,WordPress.DB.DirectDatabaseQuery.NoCaching
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::events_table() . ' WHERE root_slug = %s AND event_key = %s LIMIT 1', $root, $event_key ), ARRAY_A ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared
		return is_array( $row ) ? self::format_event( $row ) : null;
	}

	private static function format_event( array $row ): array {
		$payload = json_decode( (string) ( $row['payload'] ?? '' ), true );
		return array(
			'id'          => (int) $row['id'],
			'root'        => (string) $row['root_slug'],
			'event_key'   => (string) $row['event_key'],
			'occurred_at' => (string) $row['occurred_at'],
			'title'       => (string) $row['title'],
			'gist'        => (string) $row['gist'],
			'event_type'  => (string) $row['event_type'],
			'importance'  => (float) $row['importance'],
			'confidence'  => (float) $row['confidence'],
			'status'      => (string) $row['status'],
			'payload'     => is_array( $payload ) ? $payload : array(),
		);
	}

	private static function resolve_root_post_id( string $root ): int {
		$post = get_page_by_path( $root, OBJECT, 'wiki' );
		return $post instanceof WP_Post ? (int) $post->ID : 0;
	}

	private static function parse_date_arg( string $raw, string $fallback, ?string $anchor = null ): string {
		if ( '' !== trim( $raw ) && class_exists( 'Intelligence_Wiki_Helpers' ) ) {
			$parsed = Intelligence_Wiki_Helpers::parse_chronology_date( $raw, 'date', $anchor );
			return is_wp_error( $parsed ) ? $fallback : (string) $parsed;
		}
		return $fallback;
	}

	private static function first_sentence( string $content ): string {
		$lines = preg_split( '/\R/', $content );
		if ( false === $lines ) {
			$lines = array();
		}
		while ( $lines && preg_match( '/^\s*(?:#+\s+.+)?\s*$/', (string) $lines[0] ) ) {
			array_shift( $lines );
		}

		$text = trim( preg_replace( '/\s+/', ' ', wp_strip_all_tags( implode( "\n", $lines ) ) ) ?? '' );
		if ( '' === $text ) {
			return '';
		}
		return mb_substr( $text, 0, 260 );
	}

	private static function normalize_slug( string $value ): string {
		return sanitize_title( $value );
	}

	private static function normalize_datetime( string $value ): string {
		$ts = strtotime( $value . ' UTC' );
		return $ts ? gmdate( 'Y-m-d H:i:s', $ts ) : '';
	}

	private static function normalize_event_type( string $value ): string {
		$value = sanitize_key( $value );
		return in_array( $value, array( 'launch', 'decision', 'incident', 'strategy_shift', 'proposal', 'milestone', 'regression', 'resolution' ), true ) ? $value : '';
	}

	private static function normalize_status( string $value ): string {
		return in_array( $value, array( 'active', 'draft', 'rejected' ), true ) ? $value : 'active';
	}

	private static function clamp_decimal( float $value ): float {
		return max( 0, min( 1, round( $value, 4 ) ) );
	}

	private static function now(): string {
		return gmdate( 'Y-m-d H:i:s' );
	}

	private static function events_table(): string {
		global $wpdb;
		return $wpdb->prefix . self::EVENT_TABLE;
	}
}
