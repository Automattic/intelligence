<?php
/**
 * Smoke tests for wiki graph auto-write policy and exception staging.
 *
 * Runs via:
 *
 *   php tests/wiki/graph-auto-write-policy-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace {
	require_once dirname( __DIR__ ) . '/_agents-api-approvals.php';

	function current_time( string $_type ): string { return '2026-05-03 12:00:00'; }
	function wp_strip_all_tags( string $text ): string { return strip_tags( $text ); }
	function esc_url_raw( string $url ): string { $clean = filter_var( $url, FILTER_SANITIZE_URL ); return false === $clean ? '' : $clean; }

	/** Keeps graph rows in arrays. Everything else goes to the real pending action tables. */
	class Intelligence_Graph_Auto_Write_Test_WPDB extends wpdb {
		public array $entities = array();
		public array $relations = array();
		private int $entity_next_id = 1;
		private int $relation_next_id = 1;

		public function prepare( string $sql, ...$args ): string {
			return str_contains( $sql, 'intelligence_wiki_graph' ) ? json_encode( array( 'query' => $sql, 'args' => $args ) ) : parent::prepare( $sql, ...$args );
		}
		public function get_results( string $sql, string $format ): array {
			return str_contains( $sql, 'intelligence_wiki_graph' ) ? array() : parent::get_results( $sql, $format );
		}
		public function insert( string $table, array $data ): int|false {
			if ( ! str_contains( $table, 'intelligence_wiki_graph' ) ) {
				return parent::insert( $table, $data );
			}
			if ( str_contains( $table, 'entities' ) ) {
				$data['id'] = $this->entity_next_id++;
				$this->entities[] = $data;
				return 1;
			}
			$data['id'] = $this->relation_next_id++;
			$this->relations[] = $data;
			return 1;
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
			$prepared = json_decode( $prepared, true );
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

	$GLOBALS['wpdb'] = new Intelligence_Graph_Auto_Write_Test_WPDB();

	/** IDs of the undecided graph exceptions. */
	function intel_pending_ids(): array {
		return array_column( Intelligence_Pending_Actions::list_pending( 'wiki_graph_exception', 200 ), 'action_id' );
	}

	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-store.php';
	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-canonicalizer.php';
	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-schema.php';
	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-write-policy.php';

	$graph_config = array(
		'enabled'             => true,
		'extraction_state'    => 'configured',
		'entity_types'        => array(
			'product' => array( 'slug' => 'product' ),
			'proposal' => array( 'slug' => 'proposal' ),
			'system'  => array( 'slug' => 'system' ),
		),
		'relation_predicates' => array(
			'runs-on'       => array( 'slug' => 'runs-on' ),
			'launched-with' => array( 'slug' => 'launched-with' ),
			'proposes'      => array( 'slug' => 'proposes', 'allowed_subject_types' => array( 'proposal' ) ),
		),
		'confidence_floor'    => 0.75,
		'write_policy'        => array(
			'mode'                         => 'auto_with_exceptions',
			'requires_provenance'          => true,
			'allowed_providers'            => array( 'docs', 'github' ),
			'default_confidence_threshold' => 0.9,
			'confidence_thresholds'        => array( 'launched-with' => 0.95 ),
			'risky_predicates'             => array( 'launched-with' ),
		),
	);

	$payload = array(
		'root'      => 'acme',
		'entities'  => array(
			array( 'canonical_id' => 'reader', 'label' => 'Reader', 'type' => 'product', 'page_id' => 11 ),
			array( 'canonical_id' => 'acme', 'label' => 'Acme', 'type' => 'system', 'page_id' => 11 ),
			array( 'canonical_id' => 'jetpack', 'label' => 'Jetpack', 'type' => 'product', 'page_id' => 12 ),
		),
		'relations' => array(
			array(
				'subject'     => 'reader',
				'predicate'   => 'runs-on',
				'object'      => 'acme',
				'object_kind' => 'entity',
				'confidence'  => 0.93,
				'page_id'     => 11,
				'provenance'  => array( 'provider' => 'docs', 'source_id' => 'docs-1', 'quote' => 'Reader runs on Acme infrastructure.' ),
			),
			array(
				'subject'     => 'reader',
				'predicate'   => 'launched-with',
				'object'      => 'jetpack',
				'object_kind' => 'entity',
				'confidence'  => 0.98,
				'page_id'     => 12,
				'provenance'  => array( 'provider' => 'docs', 'source_id' => 'docs-2', 'quote' => 'Reader and Jetpack launched together.' ),
			),
			array(
				'subject'     => 'jetpack',
				'predicate'   => 'runs-on',
				'object'      => 'acme',
				'object_kind' => 'entity',
				'confidence'  => 0.82,
				'page_id'     => 12,
				'provenance'  => array( 'provider' => 'github', 'source_id' => 'gh-1', 'quote' => 'Jetpack might run on Acme.' ),
			),
		),
	);

	echo "Wiki graph auto-write policy smoke\n";

	echo "\n[1] Dry-run previews decisions without writes or staged actions\n";
	$dry_run = Intelligence_Wiki_Graph_Write_Policy::run( 'acme', $payload, $graph_config, array( 'auto_write' => true, 'stage_exceptions' => true, 'dry_run' => true ) );
	intel_assert( true === $dry_run['success'], 'dry-run succeeds' );
	intel_assert( 1 === (int) $dry_run['policy']['approved_relation_count'], 'dry-run identifies one safe write' );
	intel_assert( 1 === (int) $dry_run['policy']['exception_count'], 'dry-run identifies one reviewable staged exception' );
	intel_assert( 1 === (int) $dry_run['policy']['rejected_count'], 'dry-run auto-rejects low-confidence-only relation' );
	intel_assert( in_array( 'confidence_below_threshold', (array) ( $dry_run['rejected'][0]['reasons'] ?? array() ), true ), 'low-confidence-only relation records confidence rejection reason', (string) wp_json_encode( $dry_run ) );
	intel_assert( 0 === count( $GLOBALS['wpdb']->relations ), 'dry-run does not write graph relations' );
	intel_assert( 0 === count( intel_pending_ids() ), 'dry-run does not stage PendingActions' );

	echo "\n[1b] Full-payload relation conflicts are staged, not batch-written\n";
	$conflict_payload = $payload;
	$conflict_payload['relations'] = array(
		$payload['relations'][0],
		array(
			'subject'     => 'reader',
			'predicate'   => 'runs-on',
			'object'      => 'jetpack',
			'object_kind' => 'entity',
			'confidence'  => 0.93,
			'page_id'     => 11,
			'provenance'  => array( 'provider' => 'docs', 'source_id' => 'docs-conflict', 'quote' => 'Reader runs on Jetpack.' ),
		),
	);
	$conflict = Intelligence_Wiki_Graph_Write_Policy::run( 'acme', $conflict_payload, $graph_config, array( 'auto_write' => true, 'stage_exceptions' => true, 'dry_run' => true ) );
	intel_assert( true === $conflict['success'], 'conflict dry-run succeeds because conflict is staged for review', (string) wp_json_encode( $conflict ) );
	intel_assert( 1 === (int) $conflict['policy']['approved_relation_count'], 'only non-conflicting relation is approved' );
	intel_assert( 1 === (int) $conflict['policy']['exception_count'], 'conflicting relation is staged as exception' );
	intel_assert( in_array( 'validator_review_required', (array) ( $conflict['exceptions'][0]['reasons'] ?? array() ), true ), 'conflict carries validator review reason' );

	echo "\n[2] Auto-write writes safe facts and stages exceptions\n";
	$written = Intelligence_Wiki_Graph_Write_Policy::run( 'acme', $payload, $graph_config, array( 'auto_write' => true, 'stage_exceptions' => true ) );
	intel_assert( true === $written['success'], 'auto-write succeeds and stages through Data Machine', (string) wp_json_encode( $written ) );
	intel_assert( 1 === count( $GLOBALS['wpdb']->relations ), 'only the safe relation is written' );
	intel_assert( 1 === count( intel_pending_ids() ), 'only the reviewable exception PendingAction is staged' );
	intel_assert( 1 === (int) $written['policy']['rejected_count'], 'low-confidence-only relation is rejected during auto-write' );
	intel_assert( in_array( $GLOBALS['wpdb']->relations[0]['predicate'], array( 'runs_on', 'runs-on' ), true ), 'safe relation predicate is stored' );

	echo "\n[2b] Repeated exception staging reuses existing pending actions\n";
	$repeated = Intelligence_Wiki_Graph_Write_Policy::run( 'acme', $payload, $graph_config, array( 'auto_write' => true, 'stage_exceptions' => true ) );
	intel_assert( true === $repeated['success'], 'repeated auto-write succeeds', (string) wp_json_encode( $repeated ) );
	intel_assert( 1 === count( intel_pending_ids() ), 'duplicate exceptions do not create more PendingActions' );
	intel_assert( true === (bool) ( $repeated['pending_actions'][0]['duplicate'] ?? false ), 'first repeated exception is reported as duplicate' );

	echo "\n[3] Hard validation failures are rejected, not staged\n";
	$bad = $payload;
	$bad['relations'] = array( $payload['relations'][0] );
	$bad['relations'][0]['object'] = 'missing-system';
	$rejected = Intelligence_Wiki_Graph_Write_Policy::run( 'acme', $bad, $graph_config, array( 'auto_write' => true, 'stage_exceptions' => true ) );
	intel_assert( true === $rejected['success'], 'candidate with missing entity is auto-rejected without failing the job' );
	intel_assert( 1 === (int) $rejected['policy']['rejected_count'], 'hard rejection is counted' );
	intel_assert( 1 === count( intel_pending_ids() ), 'hard rejection does not add PendingActions' );
	intel_assert( in_array( 'validator_rejected', (array) ( $rejected['rejected'][0]['reasons'] ?? array() ), true ), 'hard rejection records validator_rejected reason', (string) wp_json_encode( $rejected ) );

	echo "\n[3b] Predicate policy rejections are auto-rejected, not staged\n";
	$predicate_rejected = $payload;
	$predicate_rejected['relations'] = array(
		array(
			'subject'     => 'reader',
			'predicate'   => 'proposes',
			'object'      => 'jetpack',
			'object_kind' => 'entity',
			'confidence'  => 0.98,
			'page_id'     => 12,
			'provenance'  => array( 'provider' => 'docs', 'source_id' => 'docs-3', 'quote' => 'Reader shipped with Jetpack.' ),
		),
	);
	$predicate_rejected['relations'][0]['subject'] = 'acme';
	$predicate_result = Intelligence_Wiki_Graph_Write_Policy::run( 'acme', $predicate_rejected, $graph_config, array( 'auto_write' => true, 'stage_exceptions' => true ) );
	intel_assert( true === $predicate_result['success'], 'predicate policy rejection does not fail the job' );
	intel_assert( 1 === (int) $predicate_result['policy']['rejected_count'], 'predicate policy rejection is counted' );
	intel_assert( 1 === count( intel_pending_ids() ), 'predicate policy rejection does not stage PendingActions' );
	intel_assert( in_array( 'validator_rejected', (array) ( $predicate_result['rejected'][0]['reasons'] ?? array() ), true ), 'predicate policy rejection records validator_rejected reason' );

	echo "\n[4] An approved exception is written once, for someone who may edit its page\n";
	add_filter( 'wp_agent_pending_action_handlers', array( Intelligence_Wiki_Graph_Write_Policy::class, 'register_pending_action_handler' ) );
	$action_id = intel_pending_ids()[0];
	intel_assert( is_wp_error( intel_decide( $action_id, 'accepted' ) ), 'someone who cannot edit the page is refused' );
	intel_assert( 1 === count( $GLOBALS['wpdb']->relations ), 'a refusal writes nothing' );
	$GLOBALS['intel_user_caps'][1][] = 'edit_post:12';
	$accepted = intel_decide( $action_id, 'accepted' );
	intel_assert( ! is_wp_error( $accepted ), 'someone who can edit the page may accept it', is_wp_error( $accepted ) ? $accepted->get_error_message() : '' );
	intel_assert( is_wp_error( intel_decide( $action_id, 'accepted' ) ), 'accepting it again is refused' );
	intel_assert( 2 === count( $GLOBALS['wpdb']->relations ), 'the exception writes one relation' );

	echo "\nWiki graph auto-write policy smoke passed.\n";
}
