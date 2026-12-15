<?php
/**
 * Smoke checks for unbounded wiki chronology requests.
 *
 * Runs via:
 *
 *   php tests/wiki/chronology-all-history-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public int $ID;
		public string $post_title;
		public string $post_name;
		public int $post_parent = 0;
		public string $post_date_gmt;
		public string $post_modified_gmt;

		public function __construct( array $data ) {
			foreach ( $data as $key => $value ) {
				$this->{$key} = $value;
			}
		}
	}
}

function current_user_can( string $_capability ): bool {
	return false;
}

function get_posts( array $args ): array {
	$GLOBALS['intel_chronology_get_posts_args'][] = $args;

	if ( 'ids' === ( $args['fields'] ?? '' ) ) {
		return array( 101, 102 );
	}

	$GLOBALS['intel_chronology_full_post_queries'] = ( $GLOBALS['intel_chronology_full_post_queries'] ?? 0 ) + 1;

	return array(
		new WP_Post( array(
			'ID'                => 101,
			'post_title'        => 'Company history begins',
			'post_name'         => 'company-history-begins',
			'post_date_gmt'     => '2005-01-01 00:00:00',
			'post_modified_gmt' => '2005-01-02 00:00:00',
		) ),
		new WP_Post( array(
			'ID'                => 102,
			'post_title'        => 'Recent company history',
			'post_name'         => 'recent-company-history',
			'post_date_gmt'     => '2026-01-01 00:00:00',
			'post_modified_gmt' => '2026-01-02 00:00:00',
		) ),
	);
}

function get_post_meta( int $_post_id, string $_key, bool $_single = false ) {
	return '';
}

function get_post( int $_post_id ) {
	return null;
}

if ( ! isset( $GLOBALS['wpdb'] ) ) {
	$GLOBALS['wpdb'] = new class() {
		public string $posts = 'wp_posts';
		public string $postmeta = 'wp_postmeta';

		public function prepare( string $query, array $args ): string {
			$GLOBALS['intel_chronology_prepared_queries'][] = array(
				'query' => $query,
				'args'  => $args,
			);

			return $query;
		}

		public function get_results( string $query ): array {
			if ( str_contains( $query, 'wp_postmeta' ) ) {
				return array(
					(object) array(
						'post_id'    => 101,
						'meta_key'   => Intelligence_Wiki_Helpers::META_OBSERVATION_FLAG,
						'meta_value' => '1',
					),
					(object) array(
						'post_id'    => 101,
						'meta_key'   => Intelligence_Wiki_Helpers::META_OBSERVATION_CLAIM_KIND,
						'meta_value' => 'milestone',
					),
					(object) array(
						'post_id'    => 101,
						'meta_key'   => Intelligence_Wiki_Helpers::META_OBSERVATION_SOURCE_RANK,
						'meta_value' => 'primary',
					),
				);
			}

			return array(
				(object) array(
					'ID'                => 101,
					'post_title'        => 'Company history begins',
					'post_name'         => 'company-history-begins',
					'post_parent'       => 0,
					'post_status'       => 'publish',
					'post_date_gmt'     => '2005-01-01 00:00:00',
					'post_modified_gmt' => '2005-01-02 00:00:00',
				),
				(object) array(
					'ID'                => 102,
					'post_title'        => 'Recent company history',
					'post_name'         => 'recent-company-history',
					'post_parent'       => 0,
					'post_status'       => 'publish',
					'post_date_gmt'     => '2026-01-01 00:00:00',
					'post_modified_gmt' => '2026-01-02 00:00:00',
				),
			);
		}
	};
}

function is_wp_error( $value ): bool {
	return $value instanceof WP_Error;
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private string $message;

		public function __construct( string $_code, string $message ) {
			$this->message = $message;
		}

		public function get_error_message(): string {
			return $this->message;
		}
	}
}

function intel_chronology_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-helpers.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-ability-base.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-chronology-ability.php';

echo "Wiki chronology all-history smoke\n";

$GLOBALS['intel_chronology_get_posts_args'] = array();
$GLOBALS['intel_chronology_full_post_queries'] = 0;
$result = Intelligence_Wiki_Chronology_Ability::execute( array(
	'since' => 'all',
	'limit' => 0,
	'group' => 'month',
) );

$query_args = $GLOBALS['intel_chronology_get_posts_args'][0] ?? array();
$date_query = $query_args['date_query'][0] ?? array();

intel_chronology_assert( true === ( $result['success'] ?? false ), 'all-history chronology request succeeds' );
intel_chronology_assert( 'all' === ( $result['range']['since'] ?? null ), 'range reports all-history since value' );
intel_chronology_assert( -1 === (int) ( $query_args['posts_per_page'] ?? 0 ), 'limit=0 maps to uncapped get_posts query' );
intel_chronology_assert( ! isset( $date_query['after'] ), 'since=all removes lower date bound' );
intel_chronology_assert( isset( $date_query['before'] ), 'all-history request still keeps upper date bound' );
intel_chronology_assert( 2 === (int) ( $result['total'] ?? 0 ), 'all-history request returns all matching events from query' );
intel_chronology_assert( 'ids' === ( $query_args['fields'] ?? null ), 'chronology fetches matching post IDs without full post hydration' );
intel_chronology_assert( 0 === (int) $GLOBALS['intel_chronology_full_post_queries'], 'chronology does not fall back to full get_posts hydration' );
intel_chronology_assert( 'milestone' === ( $result['buckets'][0]['articles'][0]['claim_kind'] ?? null ), 'chronology renders observation metadata from projected meta query' );

echo "Wiki chronology all-history smoke passed.\n";
