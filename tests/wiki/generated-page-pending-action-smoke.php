<?php
/**
 * Smoke test for generated-page ambiguous-create PendingAction staging.
 *
 * Runs via:
 *
 *   php tests/wiki/generated-page-pending-action-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Engine\AI\Actions {
	class PendingActionStore {
		public static function generate_id(): string {
			return 'act_generated_page_review';
		}

		public static function store( string $id, array $payload ): bool {
			$GLOBALS['__pending_store'][ $id ] = $payload;
			return true;
		}
	}

	class PendingActionHelper {
		public static function stage( array $args ): array {
			$id = (string) ( $args['action_id'] ?? PendingActionStore::generate_id() );
			PendingActionStore::store( $id, array(
				'kind'         => $args['kind'] ?? '',
				'summary'      => $args['summary'] ?? '',
				'apply_input'  => $args['apply_input'] ?? array(),
				'preview_data' => $args['preview_data'] ?? array(),
				'context'      => $args['context'] ?? array(),
			) );

			return array(
				'success'      => true,
				'staged'       => true,
				'action_id'    => $id,
				'kind'         => $args['kind'] ?? '',
				'summary'      => $args['summary'] ?? '',
				'resolve_with' => 'resolve_pending_action',
			);
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', __DIR__ );
	}

	if ( ! function_exists( 'is_wp_error' ) ) {
		function is_wp_error( $value ) { return $value instanceof WP_Error; }
	}

	if ( ! class_exists( 'WP_Error' ) ) {
		class WP_Error {
			private string $message;
			public function __construct( string $code = '', string $message = '' ) { $this->message = $message; }
			public function get_error_message() { return $this->message; }
		}
	}

	if ( ! class_exists( 'WP_Post' ) ) {
		class WP_Post {
			public int $ID = 0;
			public string $post_type = 'wiki';
			public string $post_title = '';
			public string $post_name = '';
			public string $post_status = 'publish';
			public int $post_parent = 0;
			public string $post_content = '';
			public string $post_modified = '2026-05-03 00:00:00';
		}
	}

	$GLOBALS['__posts']         = array();
	$GLOBALS['__meta']          = array();
	$GLOBALS['__upsert_calls']  = array();
	$GLOBALS['__pending_store'] = array();

	function get_post( $id ) { return $GLOBALS['__posts'][ (int) $id ] ?? null; }
	function get_posts( array $args = array() ): array { return array_values( $GLOBALS['__posts'] ); }
	function get_post_meta( int $post_id, string $key, bool $single = false ) {
		$value = $GLOBALS['__meta'][ $post_id ][ $key ] ?? ( $single ? '' : array() );
		return $single ? $value : array( $value );
	}
	function update_post_meta( int $post_id, string $key, $value ): void { $GLOBALS['__meta'][ $post_id ][ $key ] = $value; }
	function wp_strip_all_tags( string $text ): string { return strip_tags( $text ); }
	function esc_url_raw( string $url ): string { return $url; }
	function wp_parse_url( string $url, int $component = -1 ) {
		$parts = parse_url( $url );
		if ( -1 === $component ) { return $parts; }
		$map = array(
			PHP_URL_SCHEME => 'scheme', PHP_URL_HOST => 'host', PHP_URL_PORT => 'port',
			PHP_URL_USER => 'user', PHP_URL_PASS => 'pass', PHP_URL_PATH => 'path',
			PHP_URL_QUERY => 'query', PHP_URL_FRAGMENT => 'fragment',
		);
		$key = $map[ $component ] ?? null;
		if ( null === $key ) { return null; }
		return $parts[ $key ] ?? null;
	}
	function __( $text, $domain = '' ) { return $text; }
	function apply_filters( $tag, $value ) { return $value; }
	function get_post_stati( $args = array() ) { return array( 'publish', 'private', 'draft', 'pending' ); }
	function sanitize_title( $raw ) {
		$raw = strtolower( trim( (string) $raw ) );
		$raw = preg_replace( '/[^a-z0-9\-_\s\/]/', '', $raw );
		$raw = preg_replace( '/[\s_]+/', '-', (string) $raw );
		return trim( (string) $raw, '-/' );
	}
	function wp_get_ability( string $name ) {
		return new class() {
			public function execute( array $input ) {
				$GLOBALS['__upsert_calls'][] = $input;
				return array(
					'success' => true,
					'action'  => isset( $input['post_id'] ) ? 'updated' : 'created',
					'post_id' => isset( $input['post_id'] ) ? (int) $input['post_id'] : 999,
				);
			}
		};
	}

	class Intelligence_Wiki_Helpers {
		public static function is_withheld( int $post_id ): bool { return false; }
		public static function resolve_create_status( array $input ): string { return 'publish'; }
		public static function resolve_article_id( string $ref ) { return new WP_Error( 'missing', 'missing' ); }
		public static function resolve_write_parent( string $ref ) { return 55; }
		public static function format_article( WP_Post $post ): array { return array( 'id' => $post->ID, 'title' => $post->post_title, 'slug' => $post->post_name ); }
		public static function build_path( WP_Post $post ): string {
			$parts = array( $post->post_name );
			while ( $post->post_parent ) {
				$post = get_post( $post->post_parent );
				if ( ! $post ) { break; }
				array_unshift( $parts, $post->post_name );
			}
			return implode( '/', $parts );
		}
	}

	abstract class Intelligence_Wiki_Ability_Base {
		abstract protected static function config(): array;
		abstract public static function execute( array $input ): array;
		protected static function authorize_resolved_write( ?WP_Post $existing, string $final_status, int $parent_id = 0 ) { unset( $existing, $final_status, $parent_id ); return true; }
	}

	// Full Data Machine profile: these paths exercise Data Machine delegation.
	if ( ! defined( 'DATAMACHINE_VERSION' ) ) {
		define( 'DATAMACHINE_VERSION', 'test' );
	}
	require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-runtime-capabilities.php';
	require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-provenance.php';
	require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-upsert-ability.php';

	function gpa_assert( bool $condition, string $message ): void {
		if ( $condition ) {
			echo "  [PASS] {$message}\n";
			return;
		}
		echo "  [FAIL] {$message}\n";
		exit( 1 );
	}

	function gpa_post( int $id, string $title, string $slug, int $parent_item = 0, string $content = '' ): WP_Post {
		$post = new WP_Post();
		$post->ID = $id;
		$post->post_title = $title;
		$post->post_name = $slug;
		$post->post_parent = $parent_item;
		$post->post_content = $content;
		$GLOBALS['__posts'][ $id ] = $post;
		return $post;
	}

	echo "Generated page PendingAction smoke\n";

	gpa_post( 51, 'Acme', 'acme' );
	gpa_post( 55, 'Editor', 'editor', 51 );
	gpa_post( 72, 'Editor Bug Reporting', 'editor-bug-reporting', 55, 'Existing editor bug reporting content with GitHub support channels and source context.' );

	$result = Intelligence_Wiki_Upsert_Ability::execute( array(
		'title'          => 'Editor Bug Reporting',
		'content'        => 'This generated article explains editor bug reporting through GitHub and support channels with useful grounded detail, source provenance, generated target identity, and https://example.com/bugs.',
		'parent'         => 'acme/editor',
		'provenance'     => array( array( 'provider' => 'docs', 'source_id' => 'different', 'url' => 'https://example.com/bugs', 'section' => 'Source section' ) ),
		'freshness'      => array( 'last_checked_at' => '2026-05-03T00:00:00Z', 'last_updated_from_source_at' => '2026-05-03T00:00:00Z' ),
		'generated_page' => array( 'root' => 'acme', 'canonical_source_id' => 'docs:different', 'source_hash' => 'differenthash' ),
		'quality_gates'  => true,
	) );

	gpa_assert( true === $result['success'], 'exact generated page candidate succeeds' );
	gpa_assert( 'updated' === $result['action'], 'exact generated page candidate updates existing page' );
	gpa_assert( 1 === count( $GLOBALS['__upsert_calls'] ), 'exact candidate writes through DM upsert' );
	gpa_assert( 72 === $GLOBALS['__upsert_calls'][0]['post_id'], 'exact candidate selects existing post_id' );
	gpa_assert( empty( $GLOBALS['__pending_store'] ), 'exact candidate does not stage PendingAction' );

	$GLOBALS['__posts']         = array();
	$GLOBALS['__meta']          = array();
	$GLOBALS['__upsert_calls']  = array();
	$GLOBALS['__pending_store'] = array();

	gpa_post( 51, 'Acme', 'acme' );
	gpa_post( 55, 'Messaging', 'messaging', 51 );
	gpa_post( 72, 'Acme Messaging Guide', 'acme-messaging-guide', 55, 'Existing messaging guide content.' );

	$result = Intelligence_Wiki_Upsert_Ability::execute( array(
		'title'          => 'Acme Messaging Guide',
		'content'        => 'This generated article explains the Acme messaging guide positioning with useful grounded detail, source provenance, generated target identity, and enough words for quality gates.',
		'parent'         => 'acme',
		'slug'           => 'acme-messaging-guide',
		'provenance'     => array( array( 'provider' => 'docs', 'source_id' => 'messaging', 'url' => 'https://handbook.example.com/acme-messaging-guide/', 'section' => 'Source section' ) ),
		'freshness'      => array( 'last_checked_at' => '2026-05-03T00:00:00Z', 'last_updated_from_source_at' => '2026-05-03T00:00:00Z' ),
		'generated_page' => array( 'root' => 'acme', 'canonical_source_id' => 'docs:messaging', 'source_hash' => 'messaginghash', 'target_path' => 'acme/acme-messaging-guide' ),
		'quality_gates'  => true,
	) );

	gpa_assert( true === $result['success'], 'same title/slug candidate succeeds across parent placement drift' );
	gpa_assert( 'updated' === $result['action'], 'same title/slug candidate updates existing page' );
	gpa_assert( 72 === $GLOBALS['__upsert_calls'][0]['post_id'], 'same title/slug candidate selects existing post_id' );
	gpa_assert( empty( $GLOBALS['__pending_store'] ), 'same title/slug candidate does not stage PendingAction' );

	$GLOBALS['__posts']         = array();
	$GLOBALS['__meta']          = array();
	$GLOBALS['__upsert_calls']  = array();
	$GLOBALS['__pending_store'] = array();

	gpa_post( 51, 'WooCommerce', 'woocommerce' );
	gpa_post( 55, 'Analytics', 'analytics', 51 );
	gpa_post( 72, 'Analytics categories report term taxonomy ID mismatch bug', 'analytics-categories-report-term-id-vs-term-taxonomy-id-bug', 55, 'Existing issue writeup cites https://github.com/woocommerce/woocommerce/issues/64517 as the canonical source.' );

	$result = Intelligence_Wiki_Upsert_Ability::execute( array(
		'title'          => 'Analytics categories report term ID vs term taxonomy ID bug',
		'content'        => 'This generated article refreshes the analytics categories report bug from the exact canonical GitHub issue with useful grounded detail, source provenance, generated target identity, and enough words for quality gates.',
		'parent'         => 'woocommerce/analytics',
		'slug'           => 'analytics-categories-report-term-id-vs-term-taxonomy-id-bug',
		'provenance'     => array( array( 'provider' => 'github', 'source_id' => 'woocommerce/woocommerce#64517', 'url' => 'https://github.com/woocommerce/woocommerce/issues/64517', 'section' => 'Issue' ) ),
		'freshness'      => array( 'last_checked_at' => '2026-05-03T00:00:00Z', 'last_updated_from_source_at' => '2026-05-03T00:00:00Z' ),
		'generated_page' => array( 'root' => 'woocommerce', 'canonical_source_id' => 'github:woocommerce/woocommerce#64517', 'source_hash' => 'issuehash', 'target_path' => 'woocommerce/analytics/analytics-categories-report-term-id-vs-term-taxonomy-id-bug' ),
		'quality_gates'  => true,
	) );

	gpa_assert( true === $result['success'], 'single canonical URL candidate succeeds' );
	gpa_assert( 'updated' === $result['action'], 'single canonical URL candidate updates existing page' );
	gpa_assert( 72 === $GLOBALS['__upsert_calls'][0]['post_id'], 'single canonical URL candidate selects existing post_id' );
	gpa_assert( empty( $GLOBALS['__pending_store'] ), 'single canonical URL candidate does not stage PendingAction' );

	$GLOBALS['__posts']         = array();
	$GLOBALS['__meta']          = array();
	$GLOBALS['__upsert_calls']  = array();
	$GLOBALS['__pending_store'] = array();

	gpa_post( 51, 'Acme', 'acme' );
	gpa_post( 55, 'Incidents', 'incidents', 51 );
	gpa_post( 72, 'Example PHP object cache warmup latency incident', 'example-php-object-cache-warmup-latency-incident', 55, 'Existing incident content.' );

	$result = Intelligence_Wiki_Upsert_Ability::execute( array(
		'title'          => 'Example PHP Object Cache Warmup Latency',
		'content'        => 'This generated article explains Example PHP object cache warmup latency incident impact with useful grounded detail, source provenance, generated target identity, and enough words for quality gates.',
		'parent'         => 'acme/incidents',
		'slug'           => 'example-php-object-cache-warmup-latency',
		'provenance'     => array( array( 'provider' => 'docs', 'source_id' => 'php73', 'url' => 'https://example.com/incidents/example-php-object-cache-warmup-latency/', 'section' => 'Source section' ) ),
		'freshness'      => array( 'last_checked_at' => '2026-05-03T00:00:00Z', 'last_updated_from_source_at' => '2026-05-03T00:00:00Z' ),
		'generated_page' => array( 'root' => 'acme', 'canonical_source_id' => 'docs:php73', 'source_hash' => 'php73hash', 'target_path' => 'acme/incidents/example-php-object-cache-warmup-latency' ),
		'quality_gates'  => true,
	) );

	gpa_assert( true === $result['success'], 'same-parent slug variant candidate succeeds' );
	gpa_assert( 'updated' === $result['action'], 'same-parent slug variant candidate updates existing page' );
	gpa_assert( 72 === $GLOBALS['__upsert_calls'][0]['post_id'], 'same-parent slug variant candidate selects existing post_id' );
	gpa_assert( empty( $GLOBALS['__pending_store'] ), 'same-parent slug variant candidate does not stage PendingAction' );

	$GLOBALS['__posts']         = array();
	$GLOBALS['__meta']          = array();
	$GLOBALS['__upsert_calls']  = array();
	$GLOBALS['__pending_store'] = array();

	gpa_post( 51, 'Acme', 'acme' );
	gpa_post( 55, 'Editor', 'editor', 51 );
	gpa_post( 72, 'Editor Bug Reporting', 'editor-bug-reporting-guidelines', 55, 'Existing article explains editor bug reporting through GitHub and support channels with useful grounded detail.' );
	gpa_post( 73, 'Editor Bug Reporting', 'reporting-editor-bugs', 55, 'Existing article explains editor bug reporting through GitHub and support channels with useful grounded detail.' );

	$result = Intelligence_Wiki_Upsert_Ability::execute( array(
		'title'          => 'Editor Bug Reporting',
		'content'        => 'This generated article explains editor bug reporting through GitHub and support channels with useful grounded detail, source provenance, generated target identity, and https://example.com/bugs.',
		'parent'         => 'acme/editor',
		'provenance'     => array( array( 'provider' => 'docs', 'source_id' => 'different', 'url' => 'https://example.com/bugs', 'section' => 'Source section' ) ),
		'freshness'      => array( 'last_checked_at' => '2026-05-03T00:00:00Z', 'last_updated_from_source_at' => '2026-05-03T00:00:00Z' ),
		'generated_page' => array( 'root' => 'acme', 'canonical_source_id' => 'docs:different', 'source_hash' => 'differenthash' ),
		'quality_gates'  => true,
	) );

	gpa_assert( true === $result['success'], 'ambiguous generated create succeeds as staged PendingAction' );
	gpa_assert( 'staged' === $result['action'], 'action=staged' );
	gpa_assert( 0 === count( $GLOBALS['__upsert_calls'] ), 'staged decision does not write through DM upsert' );
	gpa_assert( isset( $GLOBALS['__pending_store']['act_generated_page_review'] ), 'PendingAction payload stored' );
	gpa_assert( 'intelligence_wiki_generated_page_decision' === $GLOBALS['__pending_store']['act_generated_page_review']['kind'], 'PendingAction kind is generated-page decision seam' );
	gpa_assert( count( $result['candidates'] ?? array() ) >= 2, 'ambiguous decision returns multiple candidates' );

	$GLOBALS['__posts']         = array();
	$GLOBALS['__meta']          = array();
	$GLOBALS['__upsert_calls']  = array();
	$GLOBALS['__pending_store'] = array();

	gpa_post( 51, 'WooCommerce', 'woocommerce' );
	gpa_post( 55, 'Analytics', 'analytics', 51 );

	$result = Intelligence_Wiki_Upsert_Ability::execute( array(
		'title'          => 'GitHub issue #64517',
		'content'        => 'This generated article explains the analytics categories report bug from the exact canonical GitHub issue with useful grounded detail, source provenance, generated target identity, and https://github.com/woocommerce/woocommerce/issues/64517.',
		'parent'         => 'woocommerce/analytics',
		'provenance'     => array( array( 'provider' => 'github', 'source_id' => 'woocommerce/woocommerce#64517', 'url' => 'https://github.com/woocommerce/woocommerce/issues/64517', 'section' => 'Issue' ) ),
		'freshness'      => array( 'last_checked_at' => '2026-05-03T00:00:00Z', 'last_updated_from_source_at' => '2026-05-03T00:00:00Z' ),
		'generated_page' => array( 'root' => 'woocommerce', 'canonical_source_id' => 'github:woocommerce/woocommerce#64517', 'source_hash' => 'issuehash', 'target_path' => 'woocommerce/analytics/analytics-categories-report-term-id-vs-term-taxonomy-id-bug' ),
		'quality_gates'  => true,
	) );

	gpa_assert( false === $result['success'], 'source identifier-only generated title is rejected' );
	gpa_assert( 'rejected' === $result['action'], 'source identifier-only title action=rejected' );
	gpa_assert( 0 === count( $GLOBALS['__upsert_calls'] ), 'source identifier-only title does not write through DM upsert' );
	gpa_assert( Intelligence_Wiki_Provenance::is_source_identifier_only_title( 'GitHub issue #1111...' ), 'GitHub issue-only title is detected despite trailing punctuation' );
	gpa_assert( Intelligence_Wiki_Provenance::is_source_identifier_only_title( 'Trac ticket #45678' ), 'Trac ticket-only title is detected' );
	gpa_assert( ! Intelligence_Wiki_Provenance::is_source_identifier_only_title( 'Analytics categories report term ID mismatch bug in GitHub issue #64517' ), 'descriptive title may include a GitHub issue number' );

	echo "Generated page PendingAction smoke passed.\n";
}
