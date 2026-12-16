<?php
/**
 * Smoke test for the generic corpus configuration model and inspection routes.
 *
 *   php tests/corpus/config-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $key ) { return strtolower( preg_replace( '/[^a-zA-Z0-9_\-]/', '', (string) $key ) ?? '' ); }
}
if ( ! function_exists( 'sanitize_text_field' ) ) {
	function sanitize_text_field( $value ) { return trim( strip_tags( (string) $value ) ); }
}
if ( ! function_exists( 'sanitize_textarea_field' ) ) {
	function sanitize_textarea_field( $value ) { return trim( strip_tags( (string) $value ) ); }
}
if ( ! function_exists( '__' ) ) {
	function __( $text, $domain = 'default' ) { unset( $domain ); return $text; }
}
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $capability ) { unset( $capability ); return true; }
}
if ( ! function_exists( 'register_rest_route' ) ) {
	function register_rest_route( $namespace, $route, $args ) {
		$GLOBALS['__registered_routes'][ $namespace . $route ] = $args;
		return true;
	}
}

if ( ! class_exists( 'WP_REST_Server' ) ) {
	class WP_REST_Server {
		const READABLE = 'GET';
	}
}

class FakeCorpusRestRequest {
	private array $params;

	public function __construct( array $params = array() ) {
		$this->params = $params;
	}

	public function get_param( string $key ) {
		return $this->params[ $key ] ?? null;
	}
}

if ( ! class_exists( 'WP_REST_Request' ) ) {
	class_alias( 'FakeCorpusRestRequest', 'WP_REST_Request' );
}

class FakeCorpusRestResponse {
	public $data;
	public int $status;

	public function __construct( $data = null, int $status = 200 ) {
		$this->data   = $data;
		$this->status = $status;
	}
}

if ( ! class_exists( 'WP_REST_Response' ) ) {
	class_alias( 'FakeCorpusRestResponse', 'WP_REST_Response' );
}

class Intelligence_Config {
	public static array $config = array(
		'agent_slug' => 'test-agent',
	);

	public static function get( string $agent_slug = '' ): array {
		unset( $agent_slug );
		return self::$config;
	}

	public static function update( array $updates, string $agent_slug = '' ): bool {
		unset( $agent_slug );
		self::$config = array_merge( self::$config, $updates );
		return true;
	}

	public static function can_access_agent_slug( string $agent_slug ): bool {
		unset( $agent_slug );
		return true;
	}

	public static function agent_slug_error( string $agent_slug ): ?WP_Error {
		unset( $agent_slug );
		return null;
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-corpus-config.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/class-corpus-list-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/class-corpus-get-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/api/class-intelligence-rest-corpus-controller.php';

function intel_corpus_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

echo "=== corpus config smoke ===\n";

$saved = Intelligence_Corpus_Config::upsert(
	array(
		'slug'             => 'Docs Corpus!',
		'label'            => 'Docs <b>Corpus</b>',
		'description'      => "Reusable docs knowledge base\nwith generic scope.",
		'source_scope'     => array(
			'post_types' => array( 'post', 'page' ),
			'statuses'   => array( 'publish' ),
			'exclude'    => array( 'paths' => array( '/excluded-example' ) ),
		),
		'freshness_policy' => array(
			'refresh_cadence' => 'daily',
			'stale_after'     => '7d',
		),
		'permissions'      => array(
			'visibility' => 'private',
			'read'       => array( 'read_private_posts' ),
		),
		'retrieval_policy' => array(
			'default_limit' => 10,
		),
		'citations'        => array(
			'include_urls' => true,
		),
	)
);

intel_corpus_assert( true === $saved['success'], 'corpus upsert succeeds' );
intel_corpus_assert( 'docscorpus' === $saved['corpus']['slug'], 'corpus slug is normalized' );
intel_corpus_assert( 'Docs Corpus' === $saved['corpus']['label'], 'label is sanitized' );
intel_corpus_assert( 'daily' === $saved['corpus']['freshness_policy']['refresh_cadence'], 'freshness policy is preserved' );

$list = Intelligence_Corpus_List_Ability::execute( array() );
intel_corpus_assert( true === $list['success'], 'list ability succeeds' );
intel_corpus_assert( 1 === $list['count'], 'list ability returns configured corpus count' );
intel_corpus_assert( 'docscorpus' === $list['corpora'][0]['slug'], 'list ability returns normalized corpus' );

$get = Intelligence_Corpus_Get_Ability::execute( array( 'slug' => 'docscorpus' ) );
intel_corpus_assert( true === $get['success'], 'get ability succeeds for configured corpus' );
intel_corpus_assert( array( 'post', 'page' ) === $get['corpus']['source_scope']['post_types'], 'source scope is preserved generically' );
intel_corpus_assert( true === $get['corpus']['citations']['include_urls'], 'citation preferences are preserved generically' );

$missing = Intelligence_Corpus_Get_Ability::execute( array( 'slug' => 'missing' ) );
intel_corpus_assert( false === $missing['success'], 'get ability reports missing corpus' );

$GLOBALS['__registered_routes'] = array();
Intelligence_Rest_Corpus_Controller::register_routes();
intel_corpus_assert( isset( $GLOBALS['__registered_routes']['intelligence/v1/corpora'] ), 'corpora list route is registered' );
intel_corpus_assert( isset( $GLOBALS['__registered_routes']['intelligence/v1/corpora/(?P<slug>[a-zA-Z0-9_-]+)'] ), 'corpus get route is registered' );

$response = Intelligence_Rest_Corpus_Controller::get_corpus( new WP_REST_Request( array( 'slug' => 'docscorpus' ) ) );
intel_corpus_assert( 200 === $response->status, 'REST get returns 200 for configured corpus' );
intel_corpus_assert( 'docscorpus' === $response->data['corpus']['slug'], 'REST get returns corpus payload' );

echo "\nAll corpus config assertions passed.\n";
