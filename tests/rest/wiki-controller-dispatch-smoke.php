<?php
/**
 * Smoke test for Intelligence_Rest_Wiki_Controller dispatch.
 *
 * The 0.9.0 refactor split the `intelligence/wiki` megaability into per-verb
 * abilities. The REST controller was not fully rewired — some handlers
 * routed to the wrong ability class, and all handlers still forwarded
 * the dead `action` key from the megaability-era input shape.
 *
 * This smoke captures the post-fix contract:
 *
 *   - GET  /wiki/tree           → Intelligence_Wiki_Tree_Ability::execute
 *   - GET  /wiki/chronology     → Intelligence_Wiki_Chronology_Ability::execute
 *   - GET  /wiki/graph          → Intelligence_Wiki_Graph_Store::global_visual_graph
 *   - GET  /wiki/graph/{root}   → Intelligence_Wiki_Graph_Store::visual_graph
 *   - GET  /wiki/search         → Intelligence_Wiki_Search_Ability::execute
 *   - GET  /wiki/(\d+)          → Intelligence_Wiki_Read_Ability::execute
 *   - POST /wiki                → Intelligence_Wiki_Create_Ability::execute
 *   - PUT  /wiki/(\d+)          → Intelligence_Wiki_Update_Ability::execute
 *   - DEL  /wiki/(\d+)          → Intelligence_Wiki_Delete_Ability::execute
 *   - POST /wiki/(\d+)/move     → Intelligence_Wiki_Move_Ability::execute
 *
 * For each: captures the $input the handler built and asserts the
 * `action` key is absent (the per-verb abilities ignore it and treating
 * it as live would mask future schema drift).
 *
 *   php tests/rest/wiki-controller-dispatch-smoke.php
 *
 * @package Intelligence\Tests
 * @since 0.9.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

// ---------------------------------------------------------------------
// WP stubs — just enough to load the REST controller file.
// ---------------------------------------------------------------------
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $_cap ) { return (bool) ( $GLOBALS['__current_user_can'] ?? true ); }
}
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private string $code;
		private string $message;
		public function __construct( string $code = '', string $message = '', $data = null ) {
			$this->code    = $code;
			$this->message = $message;
		}
		public function get_error_message(): string { return $this->message; }
		public function get_error_code(): string { return $this->code; }
	}
}
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
}
if ( ! function_exists( 'get_option' ) ) {
	function get_option( $name, $default = false ) { return $GLOBALS['__options'][ $name ] ?? $default; }
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value ) {
		$args = func_get_args();
		$GLOBALS['__filter_log'][] = array( 'hook' => $hook, 'value' => $value );
		if ( isset( $GLOBALS['__filters'][ $hook ] ) && is_callable( $GLOBALS['__filters'][ $hook ] ) ) {
			return $GLOBALS['__filters'][ $hook ]( ...array_slice( $args, 1 ) );
		}
		return $value;
	}
}
if ( ! function_exists( 'get_post' ) ) {
	function get_post( $id ) { return null; }
}
if ( ! function_exists( 'wp_trim_words' ) ) {
	function wp_trim_words( $text, $_count = 55, $more = null ) { return (string) $text; }
}
if ( ! class_exists( 'WP_REST_Server' ) ) {
	class WP_REST_Server {
		const READABLE  = 'GET';
		const CREATABLE = 'POST';
		const EDITABLE  = 'PUT';
		const DELETABLE = 'DELETE';
	}
}
if ( ! function_exists( 'register_rest_route' ) ) {
	function register_rest_route( $namespace, $route, $args ) {
		$GLOBALS['__registered_routes'][ $namespace . $route ] = $args;
		return true;
	}
}
if ( ! function_exists( 'wp_get_ability' ) ) {
	function wp_get_ability( string $name ) {
		$GLOBALS['__ability_requests'][] = $name;
		if ( 'agents/resolve-pending-action' === $name ) {
			return new class() {
				public function execute( array $input ) {
					$GLOBALS['__pending_action_resolutions'][] = $input;
					if ( ! empty( $GLOBALS['__pending_action_resolution_error'] ) ) {
						return new WP_Error( 'agents_pending_action_failed', $GLOBALS['__pending_action_resolution_error'] );
					}
					return array( 'success' => true, 'resolved' => true );
				}
			};
		}

		return null;
	}
}

// Minimal WP_REST_Request double. Parameters are plain array lookups.
class FakeRestRequest {
	private array $params;
	public function __construct( array $params ) {
		$this->params = $params;
	}
	public function get_param( string $key ) {
		return $this->params[ $key ] ?? null;
	}
	public function get_json_params(): array {
		return $this->params;
	}
}
if ( ! class_exists( 'WP_REST_Request' ) ) {
	class_alias( 'FakeRestRequest', 'WP_REST_Request' );
}

if ( ! class_exists( 'Intelligence_Wiki_Graph_Store' ) ) {
	class Intelligence_Wiki_Graph_Store {
		public static function global_visual_graph( array $roots = array(), int $limit = 50, array $options = array() ): array {
			$GLOBALS['__dispatch_log'][] = array(
				'class' => __CLASS__ . '::global_visual_graph',
				'input' => compact( 'roots', 'limit', 'options' ),
			);
			return array( 'success' => true, 'root' => 'all', 'nodes' => array(), 'edges' => array(), 'counts' => array( 'nodes' => 0, 'edges' => 0 ) );
		}

		public static function visual_graph( string $root, int $limit = 50 ): array {
			$GLOBALS['__dispatch_log'][] = array(
				'class' => __CLASS__ . '::visual_graph',
				'input' => compact( 'root', 'limit' ),
			);
			return array( 'success' => true, 'root' => $root, 'nodes' => array(), 'edges' => array(), 'counts' => array( 'nodes' => 0, 'edges' => 0 ) );
		}

		public static function temporal_analytics( string $root, array $options = array() ): array {
			$GLOBALS['__dispatch_log'][] = array(
				'class' => __CLASS__ . '::temporal_analytics',
				'input' => array( 'root' => $root, 'options' => $options ),
			);
			return array( 'success' => true, 'root' => $root, 'counts' => array( 'relations' => 0, 'stale' => 0, 'unverified' => 0, 'providers' => 0 ) );
		}
	}
}
if ( ! class_exists( 'Intelligence_Wiki_Brains' ) ) {
	class Intelligence_Wiki_Brains {
		public static function all(): array {
			return array(
				'acme' => array(
					'root'          => 'acme',
					'display_title' => 'Acme',
				),
			);
		}

		public static function status( string $root ): array {
			return array( 'success' => true, 'root' => $root );
		}
	}
}
class FakeRestResponse {
	public $data;
	public int $status;
	public array $headers = array();
	public function __construct( $data = null, int $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}
	public function header( string $key, $value ): void {
		$this->headers[ $key ] = $value;
	}
}
if ( ! class_exists( 'WP_REST_Response' ) ) {
	class_alias( 'FakeRestResponse', 'WP_REST_Response' );
}

// ---------------------------------------------------------------------
// Spy abilities — capture the input the controller built so we can
// assert on the shape without invoking the real per-verb abilities.
// ---------------------------------------------------------------------
$GLOBALS['__dispatch_log'] = array();

function intel_spy_ability( string $class_name, array $response ): void {
	// Dynamic class stub: the REST controller calls
	// `Intelligence_Wiki_X_Ability::execute( $input )`. We declare each
	// class with a single static execute() that records the $input and
	// returns the configured response.
	if ( class_exists( $class_name ) ) {
		return;
	}
	eval(
		"class {$class_name} {\n" .
		"    public static array \$response = " . var_export( $response, true ) . ";\n" .
		"    public static function execute( array \$input ): array {\n" .
		"        \$GLOBALS['__dispatch_log'][] = array(\n" .
		"            'class' => '{$class_name}',\n" .
		"            'input' => \$input,\n" .
		"        );\n" .
		"        return self::\$response;\n" .
		"    }\n" .
		'}'
	);
}

// Each spy returns a minimal success envelope the controller expects.
intel_spy_ability( 'Intelligence_Wiki_Tree_Ability', array( 'success' => true, 'tree' => array(), 'count' => 0 ) );
intel_spy_ability( 'Intelligence_Wiki_Chronology_Ability', array( 'success' => true, 'range' => array(), 'filters' => array(), 'buckets' => array(), 'total' => 0 ) );
intel_spy_ability( 'Intelligence_Wiki_Search_Ability', array( 'success' => true, 'results' => array(), 'count' => 0, 'query' => '' ) );
intel_spy_ability( 'Intelligence_Wiki_Read_Ability', array( 'success' => true, 'article' => array( 'id' => 1, 'title' => 't' ) ) );
intel_spy_ability( 'Intelligence_Wiki_Create_Ability', array( 'success' => true, 'article' => array( 'id' => 1, 'title' => 't' ) ) );
intel_spy_ability( 'Intelligence_Wiki_Update_Ability', array( 'success' => true, 'article' => array( 'id' => 1, 'title' => 't' ) ) );
intel_spy_ability( 'Intelligence_Wiki_Delete_Ability', array( 'success' => true, 'message' => 'trashed' ) );
intel_spy_ability( 'Intelligence_Wiki_Move_Ability', array( 'success' => true, 'article' => array( 'id' => 1, 'title' => 't' ) ) );
if ( ! class_exists( 'Intelligence_Wiki_Move_Batch_Ability' ) ) {
	class Intelligence_Wiki_Move_Batch_Ability {
		public static array $result = array();
		public static function execute( array $input ): array {
			$GLOBALS['__dispatch_log'][] = array( 'class' => __CLASS__, 'input' => $input );
			return self::$result;
		}
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-pending-actions.php';
require_once dirname( __DIR__ ) . '/_pending-actions-list.php';
require_once dirname( __DIR__, 2 ) . '/inc/api/class-intelligence-rest-wiki-controller.php';

intel_assert( class_exists( 'Intelligence_Wiki_Public_Read_Policy' ), 'REST controller loads shared public read policy' );

function intel_assert( bool $cond, string $message ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

function intel_last_call(): array {
	$log = $GLOBALS['__dispatch_log'];
	if ( empty( $log ) ) {
		return array( 'class' => '', 'input' => array() );
	}
	return end( $log );
}

echo "=== wiki-controller-dispatch-smoke ===\n";

// -------------------------------------------------------------------------
echo "\n[0] Frontend-facing REST routes remain registered with expected callbacks\n";
$GLOBALS['__registered_routes'] = array();
Intelligence_Rest_Wiki_Controller::register_routes();
$routes = $GLOBALS['__registered_routes'];

intel_assert( isset( $routes['intelligence/v1/wiki/brains'] ), 'brain list route is registered' );
intel_assert( array( 'Intelligence_Rest_Wiki_Controller', 'list_brains' ) === ( $routes['intelligence/v1/wiki/brains']['callback'] ?? null ), 'brain list callback is stable' );
intel_assert( isset( $routes['intelligence/v1/wiki/graph'] ), 'global graph route is registered' );
intel_assert( array( 'Intelligence_Rest_Wiki_Controller', 'get_global_graph' ) === ( $routes['intelligence/v1/wiki/graph']['callback'] ?? null ), 'global graph callback is stable' );
intel_assert( array( 'Intelligence_Rest_Wiki_Controller', 'can_read_public_graph' ) === ( $routes['intelligence/v1/wiki/graph']['permission_callback'] ?? null ), 'global graph route stays public-read gated' );
intel_assert( isset( $routes['intelligence/v1/wiki/graph/(?P<root>[a-zA-Z0-9_-]+)'] ), 'root graph route is registered' );
intel_assert( array( 'Intelligence_Rest_Wiki_Controller', 'get_graph' ) === ( $routes['intelligence/v1/wiki/graph/(?P<root>[a-zA-Z0-9_-]+)']['callback'] ?? null ), 'root graph callback is stable' );
intel_assert( array( 'Intelligence_Rest_Wiki_Controller', 'can_read_public_graph' ) === ( $routes['intelligence/v1/wiki/graph/(?P<root>[a-zA-Z0-9_-]+)']['permission_callback'] ?? null ), 'root graph route stays public-read gated' );
intel_assert( isset( $routes['intelligence/v1/wiki/chronology'] ), 'chronology route is registered' );
intel_assert( array( 'Intelligence_Rest_Wiki_Controller', 'get_chronology' ) === ( $routes['intelligence/v1/wiki/chronology']['callback'] ?? null ), 'chronology callback is stable' );
intel_assert( array( 'Intelligence_Rest_Wiki_Controller', 'can_read_public_wiki_data' ) === ( $routes['intelligence/v1/wiki/chronology']['permission_callback'] ?? null ), 'chronology route stays public-read gated' );
intel_assert( isset( $routes['intelligence/v1/wiki/review-items'] ), 'wiki review queue route is registered' );
intel_assert( array( 'Intelligence_Rest_Wiki_Controller', 'list_review_items' ) === ( $routes['intelligence/v1/wiki/review-items']['callback'] ?? null ), 'wiki review queue list callback is stable' );
intel_assert( array( 'Intelligence_Rest_Wiki_Controller', 'can_review_wiki_items' ) === ( $routes['intelligence/v1/wiki/review-items']['permission_callback'] ?? null ), 'wiki review queue uses dedicated WordPress capability gate' );
intel_assert( isset( $routes['intelligence/v1/wiki/review-items/(?P<action_id>[a-zA-Z0-9_-]+)'] ), 'single wiki review item route is registered' );

// -------------------------------------------------------------------------
echo "\n[0b] GET /wiki/brains returns configured brain values\n";
$response = Intelligence_Rest_Wiki_Controller::list_brains( new WP_REST_Request( array() ) );
intel_assert( array( array( 'root' => 'acme', 'display_title' => 'Acme' ) ) === ( $response->data['brains'] ?? null ), 'brain list payload exposes configured brain list values' );

// -------------------------------------------------------------------------
echo "\n[0c] Wiki review queue uses WordPress-native capabilities\n";
$GLOBALS['__current_user_can'] = true;
unset( $GLOBALS['__filters']['intelligence_wiki_review_capability'] );
intel_assert( true === Intelligence_Rest_Wiki_Controller::can_review_wiki_items(), 'default edit_pages capability allows frontend review' );
$GLOBALS['__filters']['intelligence_wiki_review_capability'] = static fn() => 'review_wiki_changes';
intel_assert( true === Intelligence_Rest_Wiki_Controller::can_review_wiki_items(), 'review capability is filterable for site roles' );
$GLOBALS['__current_user_can'] = false;
intel_assert( false === Intelligence_Rest_Wiki_Controller::can_review_wiki_items(), 'review capability denies users lacking the mapped cap' );
$GLOBALS['__current_user_can'] = true;
unset( $GLOBALS['__filters']['intelligence_wiki_review_capability'] );

// -------------------------------------------------------------------------
echo "\n[1] GET /wiki/tree → Intelligence_Wiki_Tree_Ability (not Search)\n";
$GLOBALS['__dispatch_log'] = array();
$response                  = Intelligence_Rest_Wiki_Controller::get_tree( new WP_REST_Request( array() ) );
$call                      = intel_last_call();
intel_assert( 'Intelligence_Wiki_Tree_Ability' === $call['class'], 'dispatched to Tree ability' );
intel_assert( ! array_key_exists( 'action', $call['input'] ), 'no dead action key in input' );
intel_assert( 200 === $response->status, 'empty tree remains a successful response' );

$message                                  = "The wiki's pages couldn't be read.";
Intelligence_Wiki_Tree_Ability::$response = array( 'success' => false, 'message' => $message );
$response                                 = Intelligence_Rest_Wiki_Controller::get_tree( new WP_REST_Request( array() ) );
intel_assert( 500 === $response->status, 'tree failure returns HTTP 500' );
intel_assert( array( 'error' => $message ) === $response->data, 'tree failure uses the standard REST error envelope' );

// -------------------------------------------------------------------------
echo "\n[2] GET /wiki/chronology → Intelligence_Wiki_Chronology_Ability\n";
$GLOBALS['__dispatch_log'] = array();
Intelligence_Rest_Wiki_Controller::get_chronology( new WP_REST_Request( array( 'since' => '7d', 'group' => 'day', 'parent' => 'acme', 'references' => array( 'jetpack' ), 'limit' => 25 ) ) );
$call = intel_last_call();
intel_assert( 'Intelligence_Wiki_Chronology_Ability' === $call['class'], 'dispatched to Chronology ability' );
intel_assert( '7d' === ( $call['input']['since'] ?? null ), 'since forwarded' );
intel_assert( 'day' === ( $call['input']['group'] ?? null ), 'group forwarded' );
intel_assert( 'acme' === ( $call['input']['parent'] ?? null ), 'parent forwarded' );
intel_assert( array( 'jetpack' ) === ( $call['input']['references'] ?? null ), 'references forwarded' );
intel_assert( 25 === ( $call['input']['limit'] ?? null ), 'limit forwarded' );
intel_assert( ! array_key_exists( 'action', $call['input'] ), 'no dead action key in input' );

// -------------------------------------------------------------------------
echo "\n[3] GET /wiki/search → Intelligence_Wiki_Search_Ability\n";
$GLOBALS['__dispatch_log'] = array();
Intelligence_Rest_Wiki_Controller::search_articles( new WP_REST_Request( array( 'q' => 'foo', 'limit' => 10 ) ) );
$call = intel_last_call();
intel_assert( 'Intelligence_Wiki_Search_Ability' === $call['class'], 'dispatched to Search ability' );
intel_assert( 'foo' === ( $call['input']['query'] ?? null ), 'query forwarded' );
intel_assert( ! array_key_exists( 'action', $call['input'] ), 'no dead action key in input' );

// -------------------------------------------------------------------------
echo "\n[4] GET /wiki/{id} → Intelligence_Wiki_Read_Ability (not Create)\n";
$GLOBALS['__dispatch_log'] = array();
Intelligence_Rest_Wiki_Controller::get_article( new WP_REST_Request( array( 'id' => 42 ) ) );
$call = intel_last_call();
intel_assert( 'Intelligence_Wiki_Read_Ability' === $call['class'], 'dispatched to Read ability' );
intel_assert( '42' === ( $call['input']['slug'] ?? null ), 'slug=id forwarded' );
intel_assert( ! array_key_exists( 'action', $call['input'] ), 'no dead action key in input' );

// -------------------------------------------------------------------------
echo "\n[5] POST /wiki → Intelligence_Wiki_Create_Ability\n";
$GLOBALS['__dispatch_log'] = array();
Intelligence_Rest_Wiki_Controller::create_article(
	new WP_REST_Request( array( 'title' => 'New', 'content' => 'body', 'parent' => 'root' ) )
);
$call = intel_last_call();
intel_assert( 'Intelligence_Wiki_Create_Ability' === $call['class'], 'dispatched to Create ability' );
intel_assert( 'New' === ( $call['input']['title'] ?? null ), 'title forwarded' );
intel_assert( 'root' === ( $call['input']['parent'] ?? null ), 'parent forwarded' );
intel_assert( ! array_key_exists( 'action', $call['input'] ), 'no dead action key in input' );

// -------------------------------------------------------------------------
echo "\n[6] PUT /wiki/{id} → Intelligence_Wiki_Update_Ability\n";
$GLOBALS['__dispatch_log'] = array();
Intelligence_Rest_Wiki_Controller::update_article(
	new WP_REST_Request( array( 'id' => 42, 'title' => 'New title' ) )
);
$call = intel_last_call();
intel_assert( 'Intelligence_Wiki_Update_Ability' === $call['class'], 'dispatched to Update ability' );
intel_assert( '42' === ( $call['input']['slug'] ?? null ), 'slug=id forwarded' );
intel_assert( 'New title' === ( $call['input']['title'] ?? null ), 'title forwarded' );
intel_assert( ! array_key_exists( 'action', $call['input'] ), 'no dead action key in input' );

// -------------------------------------------------------------------------
echo "\n[7] DELETE /wiki/{id} → Intelligence_Wiki_Delete_Ability\n";
$GLOBALS['__dispatch_log'] = array();
Intelligence_Rest_Wiki_Controller::delete_article( new WP_REST_Request( array( 'id' => 42 ) ) );
$call = intel_last_call();
intel_assert( 'Intelligence_Wiki_Delete_Ability' === $call['class'], 'dispatched to Delete ability' );
intel_assert( '42' === ( $call['input']['slug'] ?? null ), 'slug=id forwarded' );
intel_assert( ! array_key_exists( 'action', $call['input'] ), 'no dead action key in input' );

// -------------------------------------------------------------------------
echo "\n[8] POST /wiki/{id}/move → Intelligence_Wiki_Move_Ability\n";
$GLOBALS['__dispatch_log'] = array();
Intelligence_Rest_Wiki_Controller::move_article(
	new WP_REST_Request( array( 'id' => 42, 'parent' => 'new-parent' ) )
);
$call = intel_last_call();
intel_assert( 'Intelligence_Wiki_Move_Ability' === $call['class'], 'dispatched to Move ability' );
intel_assert( '42' === ( $call['input']['slug'] ?? null ), 'slug=id forwarded' );
intel_assert( 'new-parent' === ( $call['input']['parent'] ?? null ), 'parent forwarded' );
intel_assert( ! array_key_exists( 'action', $call['input'] ), 'no dead action key in input' );

// -------------------------------------------------------------------------
echo "\n[8b] POST /wiki/move-batch preserves the durable outcome envelope\n";
$GLOBALS['__dispatch_log'] = array();
Intelligence_Wiki_Move_Batch_Ability::$result = array(
	'success'    => false,
	'outcome'    => 'unknown',
	'retry_safe' => false,
	'error_code' => 'mdi_after_state_not_observed',
	'message'    => 'Post-commit observation failed',
	'summary'    => array( 'total' => 1, 'moved' => 0, 'no_change' => 0, 'error' => 1 ),
	'results'    => array( array( 'slug' => '42', 'action' => 'error', 'outcome' => 'unknown', 'retry_safe' => false, 'error_code' => 'mdi_after_state_not_observed' ) ),
);
$response = Intelligence_Rest_Wiki_Controller::move_batch_articles( new WP_REST_Request( array( 'moves' => array( array( 'slug' => '42', 'parent' => '0' ) ) ) ) );
intel_assert( 409 === $response->status, 'unknown batch outcome returns conflict status' );
intel_assert( 'unknown' === $response->data['outcome'] && false === $response->data['retry_safe'], 'unknown batch outcome fields survive REST' );
intel_assert( 'mdi_after_state_not_observed' === $response->data['results'][0]['error_code'], 'unknown per-item error fields survive REST' );

// -------------------------------------------------------------------------
echo "\n[9] GET /wiki/graph/{root}/analytics → graph temporal analytics helper\n";
$GLOBALS['__dispatch_log'] = array();
Intelligence_Rest_Wiki_Controller::get_graph_analytics( new WP_REST_Request( array( 'root' => 'acme', 'limit' => 7, 'stale_days' => 14 ) ) );
$call = intel_last_call();
intel_assert( 'Intelligence_Wiki_Graph_Store::temporal_analytics' === $call['class'], 'dispatched to temporal analytics helper' );
intel_assert( 'acme' === ( $call['input']['root'] ?? null ), 'root forwarded' );
intel_assert( 7 === ( $call['input']['options']['limit'] ?? null ), 'limit forwarded' );
intel_assert( 14 === ( $call['input']['options']['stale_days'] ?? null ), 'stale_days forwarded' );

// -------------------------------------------------------------------------
echo "\n[10] GET /wiki/graph → global graph helper\n";
$GLOBALS['__dispatch_log'] = array();
Intelligence_Rest_Wiki_Controller::get_global_graph( new WP_REST_Request( array( 'roots' => 'acme,woocommerce', 'expand_roots' => 'woocommerce', 'mode' => 'full', 'limit' => 9 ) ) );
$call = intel_last_call();
intel_assert( 'Intelligence_Wiki_Graph_Store::global_visual_graph' === $call['class'], 'dispatched to global graph helper' );
intel_assert( array( 'acme', 'woocommerce' ) === ( $call['input']['roots'] ?? null ), 'comma roots forwarded as array' );
intel_assert( 9 === ( $call['input']['limit'] ?? null ), 'global limit forwarded' );
intel_assert( array( 'woocommerce' ) === ( $call['input']['options']['expand_roots'] ?? null ), 'global expanded roots forwarded as array' );
intel_assert( 'full' === ( $call['input']['options']['mode'] ?? null ), 'global mode forwarded' );
intel_assert( ! array_key_exists( 'full', $call['input']['options'] ?? array() ), 'global graph has no separate full flag' );

// -------------------------------------------------------------------------
echo "\n[10b] GET /wiki/graph/{root} → root graph helper\n";
$GLOBALS['__dispatch_log'] = array();
Intelligence_Rest_Wiki_Controller::get_graph( new WP_REST_Request( array( 'root' => 'acme', 'limit' => 11 ) ) );
$call = intel_last_call();
intel_assert( 'Intelligence_Wiki_Graph_Store::visual_graph' === $call['class'], 'dispatched to root visual graph helper' );
intel_assert( 'acme' === ( $call['input']['root'] ?? null ), 'root graph root forwarded' );
intel_assert( 11 === ( $call['input']['limit'] ?? null ), 'root graph limit forwarded' );

// -------------------------------------------------------------------------
echo "\n[10c] GET /wiki/review-items → normalized pending action queue\n";
$GLOBALS['intel_pending_actions'] = array(
	array(
		'action_id'      => 'act_generated_page_review',
		'kind'           => 'intelligence_wiki_generated_page_decision',
		'status'         => 'pending',
		'summary'        => 'Review generated wiki page "Editor Bug Reporting" before create.',
		'created_at'     => '2026-06-06T00:00:00Z',
		'apply_input'    => array(
			'input'    => array(
				'title'      => 'Editor Bug Reporting',
				'provenance' => array( array( 'provider' => 'docs', 'url' => 'https://example.com/source' ) ),
			),
			'identity' => array(
				'root'                => 'knowledge-base',
				'canonical_source_id' => 'docs:source',
				'source_hash'         => 'abc123',
			),
		),
		'preview'        => array(
			'diffType'      => 'create-or-merge-review',
			'summary'       => 'Review generated page.',
			'generatedPage' => array( 'title' => 'Editor Bug Reporting' ),
			'candidates'    => array( array( 'post_id' => 72, 'title' => 'Editor Bug Reporting' ) ),
		),
		'metadata'       => array( 'datamachine' => array( 'context' => array(
			'root'                => 'knowledge-base',
			'canonical_source_id' => 'docs:source',
		) ) ),
	),
	array(
		'action_id'    => 'act_graph_exception',
		'kind'         => 'wiki_graph_exception',
		'status'       => 'pending',
		'summary'      => 'Stage wiki graph exception for knowledge-base.',
		'apply_input'  => array(
			'root'    => 'knowledge-base',
			'reasons' => array( 'risky_predicate' ),
			'payload' => array(
				'relations' => array(
					array( 'subject' => 'acme', 'predicate' => 'owns', 'object' => 'editor', 'object_kind' => 'entity', 'confidence' => 0.71 ),
				),
			),
		),
		'preview'      => array(
			'type'      => 'wiki_graph_exception',
			'candidate' => array(
				'relations' => array(
					array( 'subject' => 'acme', 'predicate' => 'owns', 'object' => 'editor', 'object_kind' => 'entity', 'confidence' => 0.71 ),
				),
			),
		),
		'metadata'     => array( 'datamachine' => array( 'context' => array( 'root' => 'knowledge-base', 'page_id' => 42 ) ) ),
	),
	array(
		'action_id' => 'act_other_root',
		'kind'      => 'wiki_graph_exception',
		'status'    => 'pending',
		'metadata'  => array( 'datamachine' => array( 'context' => array( 'root' => 'other-root' ) ) ),
	),
);
$response = Intelligence_Rest_Wiki_Controller::list_review_items( new WP_REST_Request( array( 'root' => 'knowledge-base', 'limit' => 10 ) ) );
intel_assert( true === ( $response->data['success'] ?? false ), 'review queue response succeeds' );
intel_assert( 2 === (int) ( $response->data['total'] ?? 0 ), 'review queue is root-scoped' );
intel_assert( 'generated_page' === ( $response->data['items'][0]['review_type'] ?? '' ), 'generated page review type is normalized' );
intel_assert( 'docs:source' === ( $response->data['items'][0]['source_evidence']['canonical_source_id'] ?? '' ), 'source evidence is projected' );
intel_assert( 'graph_fact' === ( $response->data['items'][1]['review_type'] ?? '' ), 'graph exception review type is normalized' );
intel_assert( array( 'acme', 'editor' ) === ( $response->data['items'][1]['affected']['entities'] ?? null ), 'graph entities are projected' );

// -------------------------------------------------------------------------
echo "\n[10d] POST /wiki/review-items/{id} delegates decisions to Data Machine\n";
$GLOBALS['__pending_action_resolutions'] = array();
$GLOBALS['__ability_requests']           = array();
$response = Intelligence_Rest_Wiki_Controller::decide_review_item( new WP_REST_Request( array( 'action_id' => 'act_generated_page_review', 'root' => 'knowledge-base', 'decision' => 'accept', 'note' => 'Looks grounded.' ) ) );
intel_assert( true === ( $response->data['success'] ?? false ), 'review decision response succeeds' );
intel_assert( 'accepted' === ( $GLOBALS['__pending_action_resolutions'][0]['decision'] ?? '' ), 'accept maps to Data Machine accepted decision' );
intel_assert( 'act_generated_page_review' === ( $GLOBALS['__pending_action_resolutions'][0]['action_id'] ?? '' ), 'decision forwards action id' );
intel_assert( in_array( 'agents/resolve-pending-action', $GLOBALS['__ability_requests'], true ), 'decision resolves the canonical Agents API ability' );

$GLOBALS['__pending_action_resolution_error'] = 'The pending action expired.';
$response = Intelligence_Rest_Wiki_Controller::decide_review_item( new WP_REST_Request( array( 'action_id' => 'act_generated_page_review', 'root' => 'knowledge-base', 'decision' => 'reject', 'note' => '' ) ) );
intel_assert( 400 === $response->status, 'native pending-action WP_Error maps to a client error response' );
intel_assert( 'The pending action expired.' === ( $response->data['error'] ?? '' ), 'native pending-action WP_Error preserves its user-facing message' );
unset( $GLOBALS['__pending_action_resolution_error'] );

$GLOBALS['__pending_action_resolutions'] = array();
$response = Intelligence_Rest_Wiki_Controller::decide_review_item( new WP_REST_Request( array( 'action_id' => 'act_generated_page_review', 'root' => 'knowledge-base', 'decision' => 'keep_pending', 'note' => 'Needs owner review.' ) ) );
intel_assert( true === ( $response->data['success'] ?? false ), 'keep_pending response succeeds' );
intel_assert( 'keep_pending' === ( $response->data['decision'] ?? '' ), 'keep_pending is surfaced as a review decision' );
intel_assert( empty( $GLOBALS['__pending_action_resolutions'] ), 'keep_pending leaves Data Machine pending action unresolved' );

// -------------------------------------------------------------------------
echo "\n[11] Graph routes are public-readable for unauthenticated page views only on a public wiki\n";
$GLOBALS['__current_user_can'] = false;
$GLOBALS['__options']          = array( 'blog_public' => '1' );
intel_assert( false === Intelligence_Rest_Wiki_Controller::can_read_public_wiki_data(), 'public site keeps a default (private) wiki from anonymous readers' );
intel_assert( false === Intelligence_Rest_Wiki_Controller::can_read_public_graph(), 'public site keeps a default (private) graph from anonymous readers' );

$GLOBALS['__options'] = array(
	'blog_public'                  => '1',
	'intelligence_wiki_visibility' => 'public',
);
intel_assert( true === Intelligence_Rest_Wiki_Controller::can_read_public_wiki_data(), 'public site with a public wiki allows anonymous read-only wiki data' );
intel_assert( true === Intelligence_Rest_Wiki_Controller::can_read_public_graph(), 'public site with a public wiki allows anonymous read-only visualization data' );

$GLOBALS['__options'] = array(
	'blog_public'                  => '0',
	'intelligence_wiki_visibility' => 'public',
);
intel_assert( false === Intelligence_Rest_Wiki_Controller::can_read_public_wiki_data(), 'private site blocks anonymous wiki data by default' );
intel_assert( false === Intelligence_Rest_Wiki_Controller::can_read_public_graph(), 'private site blocks anonymous graph reads by default' );
$GLOBALS['__current_user_can'] = true;

echo "\nAll wiki-controller-dispatch smoke tests passed.\n";
