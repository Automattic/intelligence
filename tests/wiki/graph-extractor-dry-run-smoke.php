<?php
/**
 * Smoke tests for root-scoped wiki graph extraction dry-run envelopes.
 *
 * Runs via:
 *
 *   php tests/wiki/graph-extractor-dry-run-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

function wp_generate_uuid4(): string { return str_pad( (string) ( count( $GLOBALS['intel_pending_actions'] ?? array() ) + 1 ), 4, '0', STR_PAD_LEFT ); }

if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public int $ID;
		public string $post_type;
		public string $post_status;
		public string $post_name;
		public string $post_title;
		public int $post_parent;
		public string $post_content;
		public string $post_modified;

		public function __construct( array $data ) {
			$this->ID            = (int) ( $data['ID'] ?? 0 );
			$this->post_type     = (string) ( $data['post_type'] ?? 'wiki' );
			$this->post_status   = (string) ( $data['post_status'] ?? 'publish' );
			$this->post_name     = (string) ( $data['post_name'] ?? '' );
			$this->post_title    = (string) ( $data['post_title'] ?? '' );
			$this->post_parent   = (int) ( $data['post_parent'] ?? 0 );
			$this->post_content  = (string) ( $data['post_content'] ?? '' );
			$this->post_modified = (string) ( $data['post_modified'] ?? '2026-05-02 12:00:00' );
		}
	}
}

function __( $text, $_domain = 'default' ) { return $text; }
function has_blocks( string $_content ): bool { return false; }
function do_blocks( string $content ): string { return $content; }
function wp_strip_all_tags( string $text ): string { return strip_tags( $text ); }
function wp_json_encode( $data, int $flags = 0 ) { return json_encode( $data, $flags ); }
function esc_url_raw( string $url ): string { return filter_var( $url, FILTER_SANITIZE_URL ) ? filter_var( $url, FILTER_SANITIZE_URL ) : ''; }
function current_time( string $_type ): string { return '2026-05-02 12:00:00'; }

function get_option( string $key, $default_value = false ) {
	return $GLOBALS['intel_options'][ $key ] ?? $default_value;
}

function update_option( string $key, $value, $_autoload = null ): bool {
	$GLOBALS['intel_options'][ $key ] = $value;
	return true;
}

function sanitize_title( string $title ): string {
	$title = strtolower( trim( $title ) );
	$title = preg_replace( '/[^a-z0-9]+/', '-', $title );
	return trim( (string) $title, '-' );
}

function get_post( $post_id ) {
	return $GLOBALS['intel_posts'][ (int) $post_id ] ?? null;
}

function get_posts( array $args = array() ): array {
	$posts = array_values( $GLOBALS['intel_posts'] );

	$posts = array_values( array_filter( $posts, static function ( WP_Post $post ) use ( $args ): bool {
		if ( isset( $args['post_type'] ) && $post->post_type !== $args['post_type'] ) {
			return false;
		}
		if ( isset( $args['name'] ) && $post->post_name !== $args['name'] ) {
			return false;
		}
		if ( isset( $args['post_parent'] ) && $post->post_parent !== (int) $args['post_parent'] ) {
			return false;
		}
		if ( isset( $args['post_parent__in'] ) && ! in_array( $post->post_parent, (array) $args['post_parent__in'], true ) ) {
			return false;
		}
		return true;
	} ) );

	usort( $posts, static fn( WP_Post $a, WP_Post $b ): int => $a->ID <=> $b->ID );
	$limit = (int) ( $args['posts_per_page'] ?? -1 );
	if ( $limit > 0 ) {
		$posts = array_slice( $posts, 0, $limit );
	}

	if ( 'ids' === ( $args['fields'] ?? '' ) ) {
		return array_map( static fn( WP_Post $post ): int => $post->ID, $posts );
	}

	return $posts;
}

function get_post_meta( int $post_id, string $key, bool $single = false ) {
	$value = $GLOBALS['intel_meta'][ $post_id ][ $key ] ?? ( $single ? '' : array() );
	return $single ? $value : array( $value );
}

function update_post_meta( int $post_id, string $key, $value ): bool {
	$GLOBALS['intel_meta'][ $post_id ][ $key ] = $value;
	return true;
}

function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['intel_filters'][ $hook ][ $priority ][] = compact( 'callback', 'accepted_args' );
}

function remove_filter( string $hook, callable $callback, int $priority = 10 ): void {
	if ( empty( $GLOBALS['intel_filters'][ $hook ][ $priority ] ) ) {
		return;
	}

	$GLOBALS['intel_filters'][ $hook ][ $priority ] = array_values( array_filter(
		$GLOBALS['intel_filters'][ $hook ][ $priority ],
		static fn( array $entry ): bool => $entry['callback'] !== $callback
	) );
}

function apply_filters( string $hook, $value, ...$args ) {
	if ( empty( $GLOBALS['intel_filters'][ $hook ] ) ) {
		return $value;
	}

	ksort( $GLOBALS['intel_filters'][ $hook ] );
	foreach ( $GLOBALS['intel_filters'][ $hook ] as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			$value = call_user_func_array(
				$entry['callback'],
				array_slice( array_merge( array( $value ), $args ), 0, (int) $entry['accepted_args'] )
			);
		}
	}

	return $value;
}

function intel_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

$GLOBALS['intel_filters'] = array();
$GLOBALS['intel_meta']    = array();
$GLOBALS['intel_options'] = array();
$GLOBALS['intel_ai_calls'] = array();
$GLOBALS['intel_pending_actions'] = array();
$GLOBALS['intel_posts']   = array(
	10 => new WP_Post( array( 'ID' => 10, 'post_name' => 'alpha', 'post_title' => 'Alpha', 'post_content' => 'Root', 'post_parent' => 0 ) ),
	11 => new WP_Post( array( 'ID' => 11, 'post_name' => 'system-one', 'post_title' => 'System One', 'post_content' => 'System One depends on API Two.', 'post_parent' => 10 ) ),
	12 => new WP_Post( array( 'ID' => 12, 'post_name' => 'api-two', 'post_title' => 'API Two', 'post_content' => 'API Two powers System One.', 'post_parent' => 10 ) ),
	13 => new WP_Post( array( 'ID' => 13, 'post_name' => 'aaa-container', 'post_title' => 'AAA Container', 'post_content' => "\n\t ", 'post_parent' => 10 ) ),
	20 => new WP_Post( array( 'ID' => 20, 'post_name' => 'beta', 'post_title' => 'Beta', 'post_content' => 'Root', 'post_parent' => 0 ) ),
	21 => new WP_Post( array( 'ID' => 21, 'post_name' => 'system-one', 'post_title' => 'Other System One', 'post_content' => 'Wrong root.', 'post_parent' => 20 ) ),
	30 => new WP_Post( array( 'ID' => 30, 'post_name' => 'gamma', 'post_title' => 'Gamma', 'post_content' => 'Root', 'post_parent' => 0 ) ),
	31 => new WP_Post( array( 'ID' => 31, 'post_name' => 'aaa-technical', 'post_title' => 'Technical Notes', 'post_content' => 'Gamma dependency notes.', 'post_parent' => 30 ) ),
	32 => new WP_Post( array( 'ID' => 32, 'post_name' => 'zzz-adoption-signal', 'post_title' => 'Adoption Signal', 'post_content' => 'Adoption friction blocks the rollout.', 'post_parent' => 30 ) ),
);

eval( <<<'PHP'
namespace DataMachine\Core {
	class PluginSettings {
		public static function resolveModelForAgentMode( ?int $_agent_id, string $mode ): array {
			return 'system' === $mode ? array( 'provider' => 'test-provider', 'model' => 'test-model' ) : array( 'provider' => '', 'model' => '' );
		}
	}
}

namespace DataMachine\Engine\AI {
	class RequestBuilder {
		public static function build( array $messages, string $provider, string $model, array $_tools, array $modes, array $payload = array() ) {
			$directive_result = apply_filters(
				'datamachine_resolved_directives',
				array(
					'directives' => array(
						array( 'class' => 'DataMachine\\Engine\\AI\\Directives\\CoreMemoryFilesDirective' ),
						array( 'class' => 'DataMachine\\Engine\\AI\\Directives\\CallerContextDirective' ),
					),
					'suppressed' => array(),
				),
				array(),
				array( 'modes' => $modes )
			);
			$GLOBALS['intel_ai_calls'][] = compact( 'messages', 'provider', 'model', 'modes', 'payload', 'directive_result' );
			$response = $GLOBALS['intel_ai_response'];
			if ( ! empty( $GLOBALS['intel_ai_responses'] ) && is_array( $GLOBALS['intel_ai_responses'] ) ) {
				$response = array_shift( $GLOBALS['intel_ai_responses'] );
			}
			return array(
				'success' => true,
				'data'    => array(
					'content' => is_string( $response ) ? $response : json_encode( $response ),
				),
			);
		}
	}
}

namespace DataMachine\Engine\AI\Actions {
	class PendingActionHelper {
		public static function stage( array $args ): array {
			$GLOBALS['intel_pending_actions'][] = $args;
			return array(
				'staged'    => true,
				'action_id' => $args['action_id'] ?? '',
			);
		}
	}
}
PHP );

require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-roots.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-provenance.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-brains.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-store.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-canonicalizer.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-schema.php';
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-helpers.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-extractor.php';

add_filter( 'intelligence_wiki_roots', static function ( array $roots ): array {
	$roots['alpha'] = array( 'slug' => 'alpha', 'display_title' => 'Alpha', 'type' => 'domain' );
	$roots['beta']  = array( 'slug' => 'beta', 'display_title' => 'Beta', 'type' => 'domain' );
	$roots['gamma'] = array( 'slug' => 'gamma', 'display_title' => 'Gamma', 'type' => 'domain' );
	return $roots;
} );

add_filter( 'intelligence_wiki_brains', static function ( array $brains ): array {
	$brains['alpha'] = array(
		'root'         => 'alpha',
		'display_title' => 'Alpha',
		'description'  => 'Alpha test brain.',
		'graph_config' => array(
			'enabled'             => true,
			'entity_types'        => array( 'system', 'api', 'product', 'proposal' ),
			'relation_predicates' => array(
				'depends-on'      => array(
					'label'          => 'Depends on',
					'evidence_rules' => array(
						array(
							'effect'           => 'reject',
							'match_any'        => array( '\\bvalidates?|validation|examples?\\b' ),
							'unless_match_any' => array( '\\bdepends? on|requires?|relies on|uses?\\b' ),
							'message'          => 'depends-on requires dependency evidence; validation-only support is insufficient.',
						),
					),
				),
				'powers'          => array( 'label' => 'Powers' ),
				'launched-with'   => array(
					'label'          => 'Launched with',
					'evidence_rules' => array(
						array(
							'effect'           => 'reject',
							'match_any'        => array( '\\boriginat(?:ed|es|ing)?\\b', '\\becosystem\\b', '\\bproposal|proposed|plans?|planned|planning|unconfirmed|draft|candidate|would|could|should\\b', '\\beffectively complete|pending|hand-?off|eta\\b' ),
							'unless_match_any' => array( '\\blaunched?\\b', '\\breleased?\\b', '\\bshipped?\\b' ),
							'message'          => 'launched-with requires confirmed launch evidence; origin language alone is insufficient.',
						),
					),
				),
				'proposes'        => array(
					'label'                 => 'Proposes',
					'allowed_subject_types' => array( 'proposal' ),
				),
				'originated-from' => array(
					'label'          => 'Originated from',
					'evidence_rules' => array(
						array(
							'effect'           => 'reject',
							'match_any'        => array( '\\bproposal|proposed|plans?|planned|planning|support to|on top of|new .* plan|effectively complete|pending|hand-?off|moving|migration|onto\\b' ),
							'unless_match_any' => array( '\\boriginat(?:ed|es|ing)?\\b', '\\bstemm(?:ed|ing)? from\\b', '\\bgrew (?:out of|inside|from)\\b', '\\bproducti[sz]ation\\b', '\\bcame from\\b', '\\bstarted as\\b' ),
							'message'          => 'originated-from requires explicit origin evidence; proposal, plan, migration, or naming language alone is insufficient.',
						),
					),
				),
				'migrated-to'     => array(
					'label'          => 'Migrated to',
					'evidence_rules' => array(
						array(
							'effect'           => 'reject',
							'match_any'        => array( '\\bplans?|planned|planning|proposal|proposed|investigation|implementation plan|new .* plan\\b' ),
							'unless_match_any' => array( '\\bmigrat(?:ed|es|ing|ion)\\b', '\\bmoved?\\b', '\\bonto\\b', '\\bfrom\\b.+\\bto\\b' ),
							'message'          => 'migrated-to requires migration evidence; planning-only support is insufficient.',
						),
					),
				),
				'runs-on'         => array( 'label' => 'Runs on' ),
			),
			'confidence_floor'    => 0.75,
			'extraction_policy'   => array(
				'relation_metadata' => array(
					'alignment_values'             => array( 'green', 'amber', 'red' ),
					'required_for_alignment_edges' => array( 'alignment', 'detail', 'occurred_at' ),
				),
			),
			'decision_graph_profile' => array(
				'enabled'     => true,
				'profile'     => 'decision-alignment',
				'scope'       => 'same_root',
				'description' => 'Extract decision alignment facts inside this root.',
			),
			'extraction_prompt'   => 'Extract explicit Alpha relationships only.',
			'rubric'              => 'Prefer cited relations.',
		),
	);

	$brains['beta'] = array(
		'root'         => 'beta',
		'display_title' => 'Beta',
		'graph_config' => array(
			'enabled' => false,
		),
	);

	$brains['gamma'] = array(
		'root'         => 'gamma',
		'display_title' => 'Gamma',
		'graph_config' => array(
			'enabled'             => true,
			'entity_types'        => array( 'system', 'signal' ),
			'relation_predicates' => array( 'depends-on' => array( 'label' => 'Depends on' ) ),
			'confidence_floor'    => 0.75,
			'extraction_policy'   => array(
				'focus_terms' => array( 'adoption', 'friction' ),
			),
		),
	);

	return $brains;
} );

Intelligence_Wiki_Provenance::upsert_source( 11, array( 'provider' => 'github', 'source_id' => 'issue-1', 'url' => 'https://example.test/issue/1', 'title' => 'Issue 1' ) );
Intelligence_Wiki_Provenance::mark_freshness( 11, array( 'last_checked_at' => '2026-05-02T12:00:00Z', 'stale_reason' => 'fresh' ) );

echo "Wiki graph extraction dry-run smoke\n";

echo "\n[1] Dry run scopes selected pages to one root and builds prompt envelope\n";
$dry_run = Intelligence_Wiki_Graph_Extractor::dry_run( array( 'root' => 'alpha', 'limit' => 2 ) );
intel_assert( true === $dry_run['success'], 'dry-run succeeds for configured root' );
intel_assert( 'dry-run' === $dry_run['mode'], 'dry-run does not request writes' );
intel_assert( 2 === $dry_run['page_count'], 'limit counts non-empty selected pages' );
intel_assert( array( 'alpha/api-two', 'alpha/system-one' ) === array_column( $dry_run['pages'], 'path' ), 'selected pages stay inside requested root' );
intel_assert( ! in_array( 'alpha/aaa-container', array_column( $dry_run['pages'], 'path' ), true ), 'empty container page does not consume extraction limit' );
intel_assert( false !== strpos( (string) ( $dry_run['pages'][1]['plain_text'] ?? '' ), 'depends on API Two' ), 'page content is included as plain text' );
intel_assert( 'github' === ( $dry_run['pages'][1]['sources'][0]['provider'] ?? '' ), 'source provenance is included' );
intel_assert( 'fresh' === ( $dry_run['pages'][1]['freshness']['stale_reason'] ?? '' ), 'freshness context is included' );
intel_assert( in_array( 'depends-on', $dry_run['graph_config']['relation_predicates'], true ), 'prompt envelope carries allowed predicates' );
intel_assert( array( 'green', 'amber', 'red' ) === ( $dry_run['graph_config']['relation_metadata']['alignment_values'] ?? array() ), 'prompt envelope carries relation metadata policy' );
intel_assert( true === ( $dry_run['graph_config']['decision_graph_profile']['enabled'] ?? false ), 'prompt envelope carries decision graph profile' );
intel_assert( 'same_root' === ( $dry_run['prompt']['contract']['decision_graph_profile']['scope'] ?? '' ), 'prompt contract preserves decision graph scope' );
intel_assert( array( 'alignment', 'detail', 'occurred_at' ) === ( $dry_run['prompt']['contract']['relation_metadata']['required_for_alignment_edges'] ?? array() ), 'prompt contract carries required alignment metadata fields' );
intel_assert( true === ( $dry_run['prompt']['contract']['dry_run_only'] ?? false ), 'prompt contract is dry-run only' );

echo "\n[2] Supplied extraction JSON validates against schema and graph config\n";
$payload = array(
	'root'      => 'alpha',
	'entities'  => array(
		array( 'canonical_id' => 'system-one', 'label' => 'System One', 'type' => 'system', 'page_id' => 11 ),
		array( 'canonical_id' => 'api-two', 'label' => 'API Two', 'type' => 'api', 'page_id' => 12 ),
	),
	'relations' => array(
		array( 'subject' => 'system-one', 'predicate' => 'depends-on', 'object' => 'api-two', 'object_kind' => 'entity', 'confidence' => 0.91, 'provenance' => array( 'provider' => 'github', 'source_id' => 'issue-1' ), 'page_id' => 11 ),
	),
);
$validated = Intelligence_Wiki_Graph_Extractor::dry_run( array( 'root' => 'alpha', 'extraction' => $payload ) );
intel_assert( true === ( $validated['validation']['success'] ?? false ), 'allowed fixture validates' );

$unknown_predicate = $payload;
$unknown_predicate['relations'][0]['predicate'] = 'owns';
$rejected = Intelligence_Wiki_Graph_Extractor::dry_run( array( 'root' => 'alpha', 'extraction' => $unknown_predicate ) );
intel_assert( false === ( $rejected['validation']['success'] ?? true ), 'unknown configured predicate is rejected' );

$low_confidence = $payload;
$low_confidence['relations'][0]['confidence'] = 0.5;
$low_confidence_result = Intelligence_Wiki_Graph_Extractor::dry_run( array( 'root' => 'alpha', 'extraction' => $low_confidence ) );
intel_assert( false === ( $low_confidence_result['validation']['success'] ?? true ), 'confidence below graph floor is rejected' );

echo "\n[2b] Entity canonicalization merges exact IDs and exposes review signals\n";
$variant_payload = array(
	'root'      => 'alpha',
	'entities'  => array(
		array( 'canonical_id' => 'jetpack', 'label' => 'Jetpack', 'type' => 'product', 'page_id' => 11 ),
		array( 'canonical_id' => 'alpha:reader', 'label' => 'Reader', 'type' => 'product', 'page_id' => 11 ),
		array( 'canonical_id' => 'product:jetpack', 'label' => 'Jetpack Product', 'type' => 'product', 'aliases' => array( 'JP' ), 'page_id' => 11 ),
		array( 'canonical_id' => 'alpha:product:jetpack', 'label' => 'Jetpack', 'type' => 'product', 'page_id' => 11 ),
		array( 'canonical_id' => 'acme', 'label' => 'Acme', 'type' => 'system', 'page_id' => 11 ),
	),
	'relations' => array(
		array( 'subject' => 'product:jetpack', 'predicate' => 'depends-on', 'object' => 'acme', 'object_kind' => 'entity', 'confidence' => 0.91, 'provenance' => array( 'provider' => 'github', 'source_id' => 'issue-1', 'quote' => 'Jetpack depends on Acme.' ), 'page_id' => 11 ),
		array( 'subject' => 'alpha:product:jetpack', 'predicate' => 'depends-on', 'object' => 'alpha:system:acme', 'object_kind' => 'entity', 'confidence' => 0.91, 'provenance' => array( 'provider' => 'github', 'source_id' => 'issue-1', 'quote' => 'Jetpack depends on Acme.' ), 'page_id' => 11 ),
		array( 'subject' => 'alpha:reader', 'predicate' => 'depends-on', 'object' => 'acme', 'object_kind' => 'entity', 'confidence' => 0.91, 'provenance' => array( 'provider' => 'github', 'source_id' => 'issue-1', 'quote' => 'Reader depends on Acme.' ), 'page_id' => 11 ),
	),
);
$variant_result = Intelligence_Wiki_Graph_Schema::validate_extraction( $variant_payload, 'alpha' );
intel_assert( true === ( $variant_result['success'] ?? false ), 'safe ID variants validate after canonicalization' );
intel_assert( 3 === count( $variant_result['entities'] ?? array() ), 'exact canonical entity duplicates merge' );
intel_assert( 2 === count( $variant_result['relations'] ?? array() ), 'exact canonical relation duplicates are idempotent' );
intel_assert( 'alpha:product:jetpack' === ( $variant_result['entities'][0]['canonical_id'] ?? '' ), 'entity canonical ID uses root:type:slug shape' );
intel_assert( 'alpha:product:reader' === ( $variant_result['entities'][1]['canonical_id'] ?? '' ), 'root-prefixed model IDs infer the entity type segment' );
intel_assert( in_array( 'Jetpack Product', $variant_result['entities'][0]['aliases'] ?? array(), true ), 'duplicate labels are preserved as aliases' );
intel_assert( ! empty( $variant_result['review']['duplicates'] ?? array() ), 'duplicate merge signals are exposed for reviewers' );

$ticket_payload = array(
	'root'      => 'alpha',
	'entities'  => array(
		array( 'canonical_id' => 'ticket:ticket-31591', 'label' => 'Ticket 31591', 'type' => 'ticket', 'page_id' => 11 ),
		array( 'canonical_id' => 'ticket:31591', 'label' => '#31591', 'type' => 'ticket', 'page_id' => 11 ),
		array( 'canonical_id' => 'component:editor', 'label' => 'Editor', 'type' => 'component', 'page_id' => 11 ),
	),
	'relations' => array(
		array( 'subject' => 'ticket:ticket-31591', 'predicate' => 'tracked-in', 'object' => 'component:editor', 'object_kind' => 'entity', 'confidence' => 0.91, 'provenance' => array( 'provider' => 'github', 'source_id' => '31591', 'quote' => 'Ticket 31591 affects the editor.' ), 'page_id' => 11 ),
		array( 'subject' => 'ticket:31591', 'predicate' => 'tracked-in', 'object' => 'component:editor', 'object_kind' => 'entity', 'confidence' => 0.91, 'provenance' => array( 'provider' => 'github', 'source_url' => 'https://core.trac.wordpress.org/ticket/31591' ), 'page_id' => 11 ),
	),
);
$ticket_result = Intelligence_Wiki_Graph_Schema::validate_extraction( $ticket_payload, 'alpha' );
intel_assert( true === ( $ticket_result['success'] ?? false ), 'duplicate ticket ID variants validate after canonicalization' );
intel_assert( 2 === count( $ticket_result['entities'] ?? array() ), 'duplicate ticket ID variants merge into one entity' );
intel_assert( 'alpha:ticket:31591' === ( $ticket_result['entities'][0]['canonical_id'] ?? '' ), 'redundant ticket prefix is removed from canonical ID' );
intel_assert( 1 === count( $ticket_result['relations'] ?? array() ), 'ticket relation duplicates are deduped after endpoint rewrite' );
intel_assert( 'https://core.trac.wordpress.org/ticket/31591' === ( $ticket_result['relations'][0]['provenance']['source_url'] ?? '' ), 'duplicate relation dedupe preserves incoming source URL provenance' );
intel_assert( ! empty( $ticket_result['review']['canonicalizations'] ?? array() ), 'ticket ID normalization is exposed in review output' );

$conflict_payload = $variant_payload;
$conflict_payload['relations'][] = array( 'subject' => 'jetpack', 'predicate' => 'depends-on', 'object' => 'alpha:product:jetpack', 'object_kind' => 'entity', 'confidence' => 0.91, 'provenance' => array( 'provider' => 'github', 'quote' => 'Jetpack depends on itself.' ), 'page_id' => 11 );
$conflict_result = Intelligence_Wiki_Graph_Schema::validate_extraction( $conflict_payload, 'alpha' );
intel_assert( false === ( $conflict_result['success'] ?? true ), 'conflicting canonical relations fail closed before write' );
intel_assert( ! empty( $conflict_result['review']['conflicts'] ?? array() ), 'relation conflicts are exposed in review output' );

$GLOBALS['intel_pending_actions'] = array();
$fuzzy_payload = array(
	'root'      => 'alpha',
	'entities'  => array(
		array( 'canonical_id' => 'system-one', 'label' => 'System One', 'type' => 'system', 'page_id' => 11 ),
		array( 'canonical_id' => 'system-one-v2', 'label' => 'System One', 'type' => 'system', 'page_id' => 12 ),
	),
	'relations' => array(),
);
$fuzzy_result = Intelligence_Wiki_Graph_Schema::validate_extraction( $fuzzy_payload, 'alpha', array( 'stage_pending_actions' => true ) );
intel_assert( true === ( $fuzzy_result['success'] ?? false ), 'fuzzy entity merge candidates remain reviewable without auto-merging' );
intel_assert( ! empty( $fuzzy_result['review']['fuzzy_merges'] ?? array() ), 'fuzzy merge signal is exposed' );
intel_assert( 1 === count( $GLOBALS['intel_pending_actions'] ), 'fuzzy merge signal is staged through PendingActions when requested' );

echo "\n[3] Unconfigured roots fail before extraction\n";
$disabled = Intelligence_Wiki_Graph_Extractor::dry_run( array( 'root' => 'beta' ) );
intel_assert( false === $disabled['success'], 'disabled graph config is rejected' );

echo "\n[3b] Focus terms prioritize matching pages and expose selection metadata\n";
$focused = Intelligence_Wiki_Graph_Extractor::dry_run( array( 'root' => 'gamma', 'limit' => 1 ) );
intel_assert( true === $focused['success'], 'focus-term dry-run succeeds for configured root' );
intel_assert( array( 'adoption', 'friction' ) === ( $focused['graph_config']['focus_terms'] ?? array() ), 'configured focus terms are exposed in graph config metadata' );
intel_assert( array( 'gamma/zzz-adoption-signal' ) === array_column( $focused['pages'], 'path' ), 'focused page outranks earlier alphabetic non-match' );
intel_assert( array( 'adoption', 'friction' ) === ( $focused['pages'][0]['selection']['matched_focus_terms'] ?? array() ), 'matched focus terms are exposed per selected page' );
intel_assert( (int) ( $focused['pages'][0]['selection']['focus_score'] ?? 0 ) > 0, 'focused page exposes a positive selection score' );

echo "\n[4] AI candidate extraction uses configured provider and stays review-only\n";
$GLOBALS['intel_ai_response'] = $payload;
$candidate = Intelligence_Wiki_Graph_Extractor::extract_candidates( array( 'root' => 'alpha', 'limit' => 2 ) );
intel_assert( true === $candidate['success'], 'AI candidate extraction succeeds when payload validates' );
intel_assert( 'candidate-review' === $candidate['mode'], 'AI candidate extraction remains review-only' );
intel_assert( true === ( $candidate['validation']['success'] ?? false ), 'AI candidate is validated against schema and graph config' );
intel_assert( 'alpha:system:system-one' === ( $candidate['candidate']['entities'][0]['canonical_id'] ?? '' ), 'validated candidate payload is canonicalized for review' );
intel_assert( 'alpha:api:api-two' === ( $candidate['candidate']['relations'][0]['object'] ?? '' ), 'validated candidate relation endpoints are canonicalized for review' );
intel_assert( 'test-provider' === ( $candidate['ai']['provider'] ?? '' ), 'configured system provider is reported' );
intel_assert( 1 === count( $GLOBALS['intel_ai_calls'] ), 'AI request is invoked exactly once through the request builder seam' );
intel_assert( array( 'system' ) === ( $GLOBALS['intel_ai_calls'][0]['modes'] ?? array() ), 'AI request uses Data Machine system mode' );
intel_assert( array() === ( $GLOBALS['intel_ai_calls'][0]['directive_result']['directives'] ?? null ), 'graph AI request suppresses ambient Data Machine directives' );
intel_assert( in_array( 'CoreMemoryFilesDirective', $GLOBALS['intel_ai_calls'][0]['directive_result']['suppressed'] ?? array(), true ), 'suppressed directive names are reported for request metadata' );
intel_assert( empty( $GLOBALS['intel_filters']['datamachine_resolved_directives'][10] ?? array() ), 'temporary directive suppression filter is removed after graph AI request' );
intel_assert( false !== strpos( (string) ( $GLOBALS['intel_ai_calls'][0]['messages'][1]['content'] ?? '' ), 'prompt.contract.schema' ), 'AI prompt includes schema-oriented review instructions' );
intel_assert( false !== strpos( (string) ( $GLOBALS['intel_ai_calls'][0]['messages'][1]['content'] ?? '' ), 'allowed_subject_types' ), 'AI prompt explicitly names predicate endpoint type constraints' );
intel_assert( false !== strpos( (string) ( $GLOBALS['intel_ai_calls'][0]['messages'][1]['content'] ?? '' ), 'prompt.contract.decision_graph_profile.enabled' ), 'AI prompt explicitly activates configured decision graph profile' );
intel_assert( false !== strpos( (string) ( $GLOBALS['intel_ai_calls'][0]['messages'][1]['content'] ?? '' ), 'prompt.contract.relation_metadata.alignment_values' ), 'AI prompt explicitly constrains alignment metadata values' );
intel_assert( 2 === ( $GLOBALS['intel_options']['intelligence_wiki_graph_extraction_offsets']['alpha'] ?? null ), 'AI extraction advances the per-root page cursor' );

$rotated = Intelligence_Wiki_Graph_Extractor::extract_candidates( array( 'root' => 'alpha', 'limit' => 1 ) );
intel_assert( true === $rotated['success'], 'rotated AI candidate extraction succeeds' );
intel_assert( array( 'alpha/system-one' ) === array_column( $rotated['pages'], 'path' ), 'next AI extraction rotates away from the first alphabetic page' );

$stable_dry_run = Intelligence_Wiki_Graph_Extractor::dry_run( array( 'root' => 'alpha', 'limit' => 1 ) );
intel_assert( array( 'alpha/api-two' ) === array_column( $stable_dry_run['pages'], 'path' ), 'manual dry-runs remain stable and do not consume the rotation cursor' );

$GLOBALS['intel_ai_response'] = $unknown_predicate;
$bad_candidate = Intelligence_Wiki_Graph_Extractor::extract_candidates( array( 'root' => 'alpha', 'limit' => 2 ) );
intel_assert( false === $bad_candidate['success'], 'invalid AI candidate fails closed' );
intel_assert( false === ( $bad_candidate['validation']['success'] ?? true ), 'invalid AI candidate exposes validation failure for review' );
intel_assert( false === ( $bad_candidate['ai']['repair']['attempted'] ?? true ), 'non-endpoint validation failures are not sent through repair' );

$missing_endpoint = array(
	'root'      => 'alpha',
	'entities'  => array(
		array( 'canonical_id' => 'system-one', 'label' => 'System One', 'type' => 'system', 'page_id' => 11 ),
	),
	'relations' => array(
		array( 'subject' => 'system-one', 'predicate' => 'depends-on', 'object' => 'api-two', 'object_kind' => 'entity', 'confidence' => 0.91, 'provenance' => array( 'provider' => 'github', 'source_id' => 'issue-1', 'quote' => 'System One depends on API Two.' ), 'page_id' => 11 ),
	),
);
$repaired_endpoint = $missing_endpoint;
$repaired_endpoint['entities'][] = array( 'canonical_id' => 'api-two', 'label' => 'API Two', 'type' => 'api', 'page_id' => 11 );
$GLOBALS['intel_ai_responses'] = array( $missing_endpoint, $repaired_endpoint );
$repair_call_start = count( $GLOBALS['intel_ai_calls'] );
$repaired_candidate = Intelligence_Wiki_Graph_Extractor::extract_candidates( array( 'root' => 'alpha', 'limit' => 2 ) );
intel_assert( true === $repaired_candidate['success'], 'endpoint repair retries and validates the corrected candidate' );
intel_assert( true === ( $repaired_candidate['ai']['repair']['attempted'] ?? false ), 'endpoint validation failure records a repair attempt' );
intel_assert( true === ( $repaired_candidate['ai']['repair']['success'] ?? false ), 'successful repair is recorded for reviewers' );
intel_assert( 2 === count( $repaired_candidate['candidate']['entities'] ?? array() ), 'repaired candidate includes the missing endpoint entity' );
intel_assert( 2 === count( array_slice( $GLOBALS['intel_ai_calls'], $repair_call_start ) ), 'endpoint repair makes exactly one additional AI request' );
intel_assert( 'wiki_graph_candidate_repair' === ( $GLOBALS['intel_ai_calls'][ $repair_call_start + 1 ]['payload']['intelligence_task'] ?? '' ), 'repair request is marked with a distinct AI task' );
intel_assert( false !== strpos( (string) ( $GLOBALS['intel_ai_calls'][ $repair_call_start + 1 ]['messages'][1]['content'] ?? '' ), 'validation_error' ), 'repair prompt includes validation feedback' );
$GLOBALS['intel_ai_responses'] = array();

$mixed_json_output = 'The graph candidate follows. {not-json} ' . wp_json_encode( $payload );
$GLOBALS['intel_ai_response'] = $mixed_json_output;
$mixed_json_call_start = count( $GLOBALS['intel_ai_calls'] );
$mixed_json_candidate = Intelligence_Wiki_Graph_Extractor::extract_candidates( array( 'root' => 'alpha', 'limit' => 2, 'rotate_pages' => false ) );
intel_assert( true === $mixed_json_candidate['success'], 'mixed prose response with stray braces extracts the valid JSON object' );
intel_assert( false === ( $mixed_json_candidate['ai']['repair']['attempted'] ?? true ), 'valid embedded JSON does not require malformed-output repair' );
intel_assert( 1 === count( array_slice( $GLOBALS['intel_ai_calls'], $mixed_json_call_start ) ), 'valid embedded JSON does not make a repair request' );

$malformed_candidate = "Here is the candidate:\n{\"root\":\"alpha\",\"entities\":[{\"canonical_id\":\"system-one\",\"label\":\"System One\",\"type\":\"system\",\"page_id\":11}],\"relations\":[";
$GLOBALS['intel_ai_responses'] = array( $malformed_candidate, $payload );
$json_repair_call_start = count( $GLOBALS['intel_ai_calls'] );
$json_repaired_candidate = Intelligence_Wiki_Graph_Extractor::extract_candidates( array( 'root' => 'alpha', 'limit' => 2, 'rotate_pages' => false ) );
intel_assert( true === $json_repaired_candidate['success'], 'malformed first AI response is repaired into a validated candidate' );
intel_assert( true === ( $json_repaired_candidate['validation']['success'] ?? false ), 'JSON-repaired candidate still passes strict extraction validation' );
intel_assert( true === ( $json_repaired_candidate['ai']['repair']['attempted'] ?? false ), 'malformed candidate records a repair attempt' );
intel_assert( true === ( $json_repaired_candidate['ai']['repair']['success'] ?? false ), 'successful malformed candidate repair is recorded' );
intel_assert( 'alpha:system:system-one' === ( $json_repaired_candidate['candidate']['entities'][0]['canonical_id'] ?? '' ), 'JSON repair returns the canonicalized second candidate for review' );
intel_assert( 2 === count( array_slice( $GLOBALS['intel_ai_calls'], $json_repair_call_start ) ), 'malformed candidate repair makes exactly one additional AI request' );
intel_assert( false !== strpos( (string) ( $json_repaired_candidate['ai']['repair']['raw_excerpt'] ?? '' ), 'Here is the candidate' ), 'malformed candidate records a bounded raw output excerpt' );
intel_assert( false === array_key_exists( 'raw_output', (array) ( $json_repaired_candidate['ai']['repair'] ?? array() ) ), 'malformed candidate avoids storing full raw output in repair metadata' );
intel_assert( 'wiki_graph_candidate_json_repair' === ( $GLOBALS['intel_ai_calls'][ $json_repair_call_start + 1 ]['payload']['intelligence_task'] ?? '' ), 'malformed repair request is marked with a distinct AI task' );
$json_repair_prompt = (string) ( $GLOBALS['intel_ai_calls'][ $json_repair_call_start + 1 ]['messages'][1]['content'] ?? '' );
intel_assert( false !== strpos( $json_repair_prompt, 'Here is the candidate' ), 'malformed repair prompt includes raw model output' );
intel_assert( false !== strpos( $json_repair_prompt, 'prompt.contract.schema' ), 'malformed repair prompt includes the existing schema contract' );
$GLOBALS['intel_ai_responses'] = array();

echo "\n[5] OIDC proposal overclaims are rejected with review evidence\n";
$GLOBALS['intel_ai_response'] = array(
	'root'      => 'alpha',
	'entities'  => array(
		array( 'canonical_id' => 'acme/openid-connect', 'label' => 'OpenID Connect proposal', 'type' => 'proposal', 'page_id' => 11 ),
		array( 'canonical_id' => 'acme/wordpress-org', 'label' => 'WordPress.org', 'type' => 'system', 'page_id' => 11 ),
		array( 'canonical_id' => 'acme/account-login', 'label' => 'Account login', 'type' => 'system', 'page_id' => 11 ),
	),
	'relations' => array(
		array(
			'subject'     => 'acme/openid-connect',
			'predicate'   => 'launched-with',
			'object'      => 'acme/account-login',
			'object_kind' => 'entity',
			'confidence'  => 0.94,
			'provenance'  => array(
				'provider'         => 'docs',
				'source_id'        => 'oidc-proposal',
				'status'           => 'proposal',
				'evidence_snippet' => 'This proposal plans OpenID Connect support for account login.',
			),
			'page_id'     => 11,
		),
		array(
			'subject'     => 'acme/openid-connect',
			'predicate'   => 'depends-on',
			'object'      => 'acme/wordpress-org',
			'object_kind' => 'entity',
			'confidence'  => 0.88,
			'provenance'  => array(
				'provider'         => 'docs',
				'source_id'        => 'oidc-validation',
				'evidence_snippet' => 'WordPress.org validates the approach as an example implementation.',
			),
			'page_id'     => 11,
		),
	),
);
$oidc = Intelligence_Wiki_Graph_Extractor::extract_candidates( array( 'root' => 'alpha', 'limit' => 2 ) );
intel_assert( false === $oidc['success'], 'candidate review rejects proposal-shaped launched-with and weak depends-on evidence' );
intel_assert( false === ( $oidc['validation']['success'] ?? true ), 'validation is not write-ready after review rejection' );
$review = (array) ( $oidc['review'] ?? array() );
intel_assert( ! empty( $review['rejections'] ), 'review includes concise rejections' );
intel_assert( ! empty( $review['evidence_snippets'] ), 'review includes evidence snippets for reviewers' );
intel_assert( 'alpha:proposal:acme-openid-connect' === ( $oidc['validation']['entities'][0]['canonical_id'] ?? '' ), 'entity IDs are canonicalized before review' );
intel_assert( 'alpha:proposal:acme-openid-connect' === ( $oidc['validation']['relations'][0]['subject'] ?? '' ), 'relation subjects are canonicalized before review' );
intel_assert( 'alpha:system:acme-account-login' === ( $oidc['validation']['relations'][0]['object'] ?? '' ), 'entity-object endpoints are canonicalized before review' );
intel_assert( str_contains( (string) ( $oidc['review']['rejections'][0]['message'] ?? '' ), 'launched-with' ), 'launched-with proposal overclaim is named in review output' );
intel_assert( str_contains( (string) ( $oidc['review']['rejections'][1]['message'] ?? '' ), 'depends-on' ), 'weak depends-on evidence is named in review output' );

echo "\n[6] Bundle predicate policy handles Acme candidate quality shapes\n";
$acme_entities = array(
	array( 'canonical_id' => 'jetpack', 'label' => 'Jetpack', 'type' => 'product', 'page_id' => 11 ),
	array( 'canonical_id' => 'acme', 'label' => 'Acme', 'type' => 'system', 'page_id' => 11 ),
	array( 'canonical_id' => 'openid-connect-proposal', 'label' => 'OpenID Connect proposal', 'type' => 'proposal', 'page_id' => 11 ),
	array( 'canonical_id' => 'account-login', 'label' => 'Account login', 'type' => 'system', 'page_id' => 11 ),
	array( 'canonical_id' => 'spam-filter', 'label' => 'Spam filter', 'type' => 'product', 'page_id' => 11 ),
	array( 'canonical_id' => 'new-anti-spam-backend', 'label' => 'New anti-spam backend', 'type' => 'system', 'page_id' => 11 ),
	array( 'canonical_id' => 'simple-payments', 'label' => 'Simple payments', 'type' => 'product', 'page_id' => 11 ),
	array( 'canonical_id' => 'simple-payments-backend', 'label' => 'Simple payments backend', 'type' => 'system', 'page_id' => 11 ),
	array( 'canonical_id' => 'widget-subscriptions', 'label' => 'Widget subscriptions', 'type' => 'product', 'page_id' => 11 ),
	array( 'canonical_id' => 'tax-engine', 'label' => 'Tax engine', 'type' => 'system', 'page_id' => 11 ),
	array( 'canonical_id' => 'commerce-workstream-update', 'label' => 'Commerce workstream update', 'type' => 'incident', 'page_id' => 11 ),
	array( 'canonical_id' => 'working-group-proposal', 'label' => 'Working group proposal', 'type' => 'proposal', 'page_id' => 11 ),
);

$jetpack_bad = array(
	'root'      => 'alpha',
	'entities'  => $acme_entities,
	'relations' => array(
		array( 'subject' => 'jetpack', 'predicate' => 'launched-with', 'object' => 'acme', 'object_kind' => 'entity', 'confidence' => 0.91, 'provenance' => array( 'evidence_snippet' => 'Jetpack originated from the Acme ecosystem.' ), 'page_id' => 11 ),
		array( 'subject' => 'jetpack', 'predicate' => 'proposes', 'object' => 'acme', 'object_kind' => 'entity', 'confidence' => 0.91, 'provenance' => array( 'evidence_snippet' => 'The article mentions Jetpack and Acme together.' ), 'page_id' => 11 ),
	),
);
$jetpack_bad_result = Intelligence_Wiki_Graph_Extractor::dry_run( array( 'root' => 'alpha', 'extraction' => $jetpack_bad ) );
intel_assert( false === ( $jetpack_bad_result['validation']['success'] ?? true ), 'Jetpack origin evidence is not accepted as launched-with or proposes' );

$planning_bad = array(
	'root'      => 'alpha',
	'entities'  => $acme_entities,
	'relations' => array(
		array( 'subject' => 'widget-subscriptions', 'predicate' => 'launched-with', 'object' => 'acme', 'object_kind' => 'entity', 'confidence' => 0.91, 'provenance' => array( 'evidence_snippet' => 'Widget Subscriptions work was effectively complete, pending a hand-off call.' ), 'page_id' => 11 ),
		array( 'subject' => 'widget-subscriptions', 'predicate' => 'launched-with', 'object' => 'tax-engine', 'object_kind' => 'entity', 'confidence' => 0.91, 'provenance' => array( 'evidence_snippet' => 'The update said an implementation plan had been published for a new Acme Tax Engine.' ), 'page_id' => 11 ),
		array( 'subject' => 'tax-engine', 'predicate' => 'migrated-to', 'object' => 'acme', 'object_kind' => 'entity', 'confidence' => 0.91, 'provenance' => array( 'evidence_snippet' => 'The update said an implementation plan had been published for a new Acme Tax Engine.' ), 'page_id' => 11 ),
		array( 'subject' => 'commerce-workstream-update', 'predicate' => 'proposes', 'object' => 'working-group-proposal', 'object_kind' => 'entity', 'confidence' => 0.91, 'provenance' => array( 'evidence_snippet' => 'The Acme Payments group announced plans for a cross-team working group.' ), 'page_id' => 11 ),
	),
);
$planning_bad_result = Intelligence_Wiki_Graph_Extractor::dry_run( array( 'root' => 'alpha', 'extraction' => $planning_bad ) );
intel_assert( false === ( $planning_bad_result['validation']['success'] ?? true ), 'planning and handoff evidence is not accepted as launch or migration proof' );

echo "\n[7] Generic graph core contains no Acme ontology hardcoding\n";
$core_graph_source = file_get_contents( dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-schema.php' ) . file_get_contents( dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-canonicalizer.php' ) . file_get_contents( dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-graph-extractor.php' );
foreach ( array( 'Jetpack', 'Akismet', 'WooCommerce', 'Acme', 'launched-with', 'proposes', 'originated-from', 'migrated-to', 'runs-on' ) as $forbidden_core_string ) {
	intel_assert( false === strpos( $core_graph_source, $forbidden_core_string ), "generic graph core does not hardcode {$forbidden_core_string}" );
}

echo "\nWiki graph extraction dry-run smoke passed.\n";
