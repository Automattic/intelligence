<?php
/**
 * Smoke: brain graph write-policy review exceptions survive normalization and
 * keep auto-write from writing risky or low-confidence relations.
 *
 * Runs via:
 *
 *   php tests/wiki/brain-graph-write-policy-exceptions-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Engine\AI\Actions {
	class PendingActionStore {
		public static function generate_id(): string {
			return 'act_' . (string) ( count( $GLOBALS['intel_pending_store'] ?? array() ) + 1 );
		}

		public static function store( string $id, array $payload ): bool {
			$GLOBALS['intel_pending_store'][ $id ] = array_merge(
				array(
					'action_id' => $id,
					'status'    => 'pending',
				),
				$payload
			);
			return true;
		}

		public static function list( array $args ): array {
			$rows   = array_values( $GLOBALS['intel_pending_store'] ?? array() );
			$kind   = (string) ( $args['kind'] ?? '' );
			$status = (string) ( $args['status'] ?? '' );
			$limit  = max( 0, (int) ( $args['limit'] ?? 0 ) );

			$rows = array_values(
				array_filter(
					$rows,
					static function ( array $row ) use ( $kind, $status ): bool {
						if ( '' !== $kind && $kind !== (string) ( $row['kind'] ?? '' ) ) {
							return false;
						}
						if ( '' !== $status && $status !== (string) ( $row['status'] ?? '' ) ) {
							return false;
						}
						return true;
					}
				)
			);

			return $limit > 0 ? array_slice( $rows, 0, $limit ) : $rows;
		}
	}

	class PendingActionHelper {
		public static function stage( array $args ): array {
			$action_id = (string) ( $args['action_id'] ?? PendingActionStore::generate_id() );
			PendingActionStore::store(
				$action_id,
				array(
					'kind'         => (string) ( $args['kind'] ?? '' ),
					'summary'      => (string) ( $args['summary'] ?? '' ),
					'apply_input'  => (array) ( $args['apply_input'] ?? array() ),
					'preview_data' => (array) ( $args['preview_data'] ?? array() ),
					'context'      => (array) ( $args['context'] ?? array() ),
				)
			);

			return array(
				'staged'       => true,
				'action_id'    => $action_id,
				'kind'         => (string) ( $args['kind'] ?? '' ),
				'summary'      => (string) ( $args['summary'] ?? '' ),
				'resolve_with' => 'resolve_pending_action',
			);
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
	}

	if ( ! defined( 'ARRAY_A' ) ) {
		define( 'ARRAY_A', 'ARRAY_A' );
	}

	function __( $text, $_domain = 'default' ) { return $text; }
	function sanitize_title( string $title ): string {
		$title = strtolower( trim( $title ) );
		$title = preg_replace( '/[^a-z0-9]+/', '-', $title );
		return trim( (string) $title, '-' );
	}
	function get_option( string $key, $default_value = false ) { return $GLOBALS['intel_options'][ $key ] ?? $default_value; }
	function update_option( string $key, $value, $_autoload = null ): bool { $GLOBALS['intel_options'][ $key ] = $value; return true; }
	function current_time( string $_type ): string { return '2026-05-03 12:00:00'; }
	function wp_json_encode( $value ): string { $encoded = json_encode( $value ); return false === $encoded ? '' : $encoded; }
	function wp_strip_all_tags( string $text ): string { return strip_tags( $text ); }
	function esc_url_raw( string $url ): string { $clean = filter_var( $url, FILTER_SANITIZE_URL ); return false === $clean ? '' : $clean; }
	function dbDelta( string $_sql ): void {}
	function user_can( int $_user_id, string $_capability, int $_post_id = 0 ): bool { return true; }
	function current_user_can( string $_capability, int $_post_id = 0 ): bool { return true; }
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }

	class WP_Error {
		public function __construct( public string $code, public string $message ) {}
		public function get_error_message(): string { return $this->message; }
	}

	class Intelligence_Graph_Auto_Write_Test_WPDB {
		public string $prefix = 'wp_';
		public array $entities = array();
		public array $relations = array();
		private int $entity_next_id = 1;
		private int $relation_next_id = 1;

		public function get_charset_collate(): string { return 'DEFAULT CHARSET=utf8mb4'; }
		public function prepare( string $query, ...$args ): array { return array( 'query' => $query, 'args' => $args ); }
		public function insert( string $table, array $data ): bool {
			if ( str_contains( $table, 'entities' ) ) {
				$data['id'] = $this->entity_next_id++;
				$this->entities[] = $data;
				return true;
			}
			$data['id'] = $this->relation_next_id++;
			$this->relations[] = $data;
			return true;
		}
		public function update( string $table, array $data, array $where ): bool {
			$rows = str_contains( $table, 'entities' ) ? 'entities' : 'relations';
			foreach ( $this->{$rows} as &$row ) {
				if ( (int) $row['id'] === (int) $where['id'] ) {
					$row = array_merge( $row, $data );
					return true;
				}
			}
			return false;
		}
		public function get_row( $prepared, $_output = ARRAY_A ) {
			$query = $prepared['query'];
			$args  = $prepared['args'];
			if ( str_contains( $query, 'intelligence_wiki_graph_entities' ) ) {
				foreach ( $this->entities as $row ) {
					if ( $row['root_slug'] === $args[0] && $row['canonical_id'] === $args[1] ) {
						return $row;
					}
				}
				return null;
			}
			foreach ( $this->relations as $row ) {
				if ( $row['root_slug'] === $args[0] && $row['relation_key'] === $args[1] ) {
					return $row;
				}
			}
			return null;
		}
	}

	function apply_filters( string $hook_name, $value ) {
		if ( 'intelligence_wiki_roots' === $hook_name ) {
			$value['acme'] = array(
				'slug'          => 'acme',
				'display_title' => 'Acme',
				'type'          => 'domain',
			);
		}
		if ( 'intelligence_wiki_brains' === $hook_name ) {
			$value['acme'] = $GLOBALS['intel_brain_manifest'];
		}
		return $value;
	}

	function intel_assert( bool $condition, string $message, string $detail = '' ): void {
		if ( $condition ) {
			echo "  [PASS] {$message}\n";
			return;
		}

		echo "  [FAIL] {$message}\n";
		if ( '' !== $detail ) {
			echo "         {$detail}\n";
		}
		exit( 1 );
	}

	$GLOBALS['wpdb']                = new Intelligence_Graph_Auto_Write_Test_WPDB();
	$GLOBALS['intel_options']       = array();
	$GLOBALS['intel_pending_store'] = array();

	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-brains.php';
	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-store.php';
	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-canonicalizer.php';
	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-schema.php';
	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-write-policy.php';

	$graph_config = array(
		'enabled'             => true,
		'entity_types'        => array( 'person', 'system' ),
		'relation_predicates' => array( 'owns', 'runs-on' ),
	);

	$brain_with_policy = static function ( array $write_policy ) use ( $graph_config ): array {
		$GLOBALS['intel_brain_manifest'] = array(
			'root'          => 'acme',
			'agent'         => 'acme-wiki',
			'display_title' => 'Acme Wiki Brain',
			'graph_config'  => array_merge( $graph_config, array( 'write_policy' => $write_policy ) ),
		);
		return (array) Intelligence_Wiki_Brains::get( 'acme' );
	};

	echo "Brain graph write-policy exceptions smoke\n";

	echo "\n[1] Review exception keys survive brain normalization\n";
	$brain  = $brain_with_policy(
		array(
			'mode'                         => 'auto_with_exceptions',
			'requires_provenance'          => false,
			'risky_predicates'             => array( 'owns', 'Has_Access_To', '' ),
			'default_confidence_threshold' => 0.99,
			'confidence_thresholds'        => array( 'runs_on' => 0.5, 'Reports To' => 1.7 ),
			'source_confidence_thresholds' => array( 'Docs' => '0.97', 'github' => -1 ),
		)
	);
	$policy = (array) ( $brain['graph_config']['write_policy'] ?? array() );
	intel_assert( 'auto_with_exceptions' === ( $policy['mode'] ?? '' ), 'mode is kept when exceptions are configured', (string) wp_json_encode( $policy ) );
	intel_assert( array( 'owns', 'has-access-to' ) === ( $policy['risky_predicates'] ?? null ), 'risky_predicates survive with sanitized slugs', (string) wp_json_encode( $policy ) );
	intel_assert( 0.99 === ( $policy['default_confidence_threshold'] ?? null ), 'default_confidence_threshold survives', (string) wp_json_encode( $policy ) );
	intel_assert( array( 'runs-on' => 0.5, 'reports-to' => 1.0 ) === ( $policy['confidence_thresholds'] ?? null ), 'confidence_thresholds survive keyed by predicate and clamped', (string) wp_json_encode( $policy ) );
	intel_assert( array( 'docs' => 0.97, 'github' => 0.0 ) === ( $policy['source_confidence_thresholds'] ?? null ), 'source_confidence_thresholds survive keyed by provider and clamped', (string) wp_json_encode( $policy ) );

	echo "\n[2] Auto-write without review exceptions falls back to manual review\n";
	$bare = $brain_with_policy( array( 'mode' => 'auto_with_exceptions' ) );
	intel_assert( 'manual_review' === ( $bare['graph_config']['write_policy']['mode'] ?? '' ), 'auto_with_exceptions without exception keys normalizes to manual_review' );
	$manual = $brain_with_policy( array( 'mode' => 'manual_review' ) );
	intel_assert( ! isset( $manual['graph_config']['write_policy']['risky_predicates'] ), 'policies without exception keys gain no exception keys' );

	echo "\n[3] Normalized policy stages risky relations and holds low-confidence ones\n";
	$brain   = $brain_with_policy(
		array(
			'mode'                         => 'auto_with_exceptions',
			'requires_provenance'          => false,
			'risky_predicates'             => array( 'owns' ),
			'default_confidence_threshold' => 0.99,
		)
	);
	$config  = (array) $brain['graph_config'];
	$payload = array(
		'root'      => 'acme',
		'entities'  => array(
			array( 'canonical_id' => 'alice', 'label' => 'Alice', 'type' => 'person', 'page_id' => 11 ),
			array( 'canonical_id' => 'prod-db', 'label' => 'Prod database', 'type' => 'system', 'page_id' => 11 ),
			array( 'canonical_id' => 'api', 'label' => 'API', 'type' => 'system', 'page_id' => 11 ),
		),
		'relations' => array(
			array( 'subject' => 'alice', 'predicate' => 'owns', 'object' => 'prod-db', 'object_kind' => 'entity', 'confidence' => 0.995, 'page_id' => 11, 'provenance' => array( 'provider' => 'docs', 'quote' => 'Alice owns the prod database.' ) ),
			array( 'subject' => 'api', 'predicate' => 'runs-on', 'object' => 'prod-db', 'object_kind' => 'entity', 'confidence' => 0.95, 'page_id' => 11, 'provenance' => array( 'provider' => 'docs', 'quote' => 'The API runs on the prod database.' ) ),
		),
	);
	$result = Intelligence_Wiki_Graph_Write_Policy::run( 'acme', $payload, $config, array( 'auto_write' => true, 'stage_exceptions' => true ) );
	intel_assert( true === $result['success'], 'auto-write run completes', (string) wp_json_encode( $result ) );
	intel_assert( 0 === count( $GLOBALS['wpdb']->relations ), 'no relation is auto-written', (string) wp_json_encode( $GLOBALS['wpdb']->relations ) );
	intel_assert( 1 === count( $GLOBALS['intel_pending_store'] ) && in_array( 'risky_predicate', (array) ( $result['exceptions'][0]['reasons'] ?? array() ), true ), 'risky predicate relation is staged for review', (string) wp_json_encode( $result ) );
	intel_assert( in_array( 'confidence_below_threshold', (array) ( $result['rejected'][0]['reasons'] ?? array() ), true ), 'relation below the configured threshold is held back', (string) wp_json_encode( $result ) );

	echo "\nAll brain graph write-policy exceptions smoke tests passed.\n";
}
