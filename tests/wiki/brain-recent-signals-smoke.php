<?php
/**
 * Smoke tests for root-scoped recent wiki brain signals.
 *
 * Runs via:
 *
 *   php tests/wiki/brain-recent-signals-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private string $message;

		public function __construct( string $_code = '', string $message = '' ) {
			$this->message = $message;
		}

		public function get_error_message(): string {
			return $this->message;
		}
	}
}

if ( ! class_exists( 'WP_Post' ) ) {
	class WP_Post {
		public int $ID;
		public string $post_title;
		public string $post_name;
		public string $post_status;
		public int $post_parent;
		public string $post_content;
		public string $post_modified;
		public string $post_modified_gmt;
		public string $post_date_gmt;
		public string $post_type;

		public function __construct( array $data ) {
			$this->ID                = (int) ( $data['ID'] ?? 0 );
			$this->post_title        = (string) ( $data['post_title'] ?? '' );
			$this->post_name         = (string) ( $data['post_name'] ?? '' );
			$this->post_status       = (string) ( $data['post_status'] ?? 'publish' );
			$this->post_parent       = (int) ( $data['post_parent'] ?? 0 );
			$this->post_content      = (string) ( $data['post_content'] ?? '' );
			$this->post_modified     = (string) ( $data['post_modified'] ?? '2026-05-18 12:00:00' );
			$this->post_modified_gmt = (string) ( $data['post_modified_gmt'] ?? $this->post_modified );
			$this->post_date_gmt     = (string) ( $data['post_date_gmt'] ?? '2026-04-01 12:00:00' );
			$this->post_type         = (string) ( $data['post_type'] ?? 'wiki' );
		}
	}
}

function __( $text, $_domain = 'default' ) { return $text; }
function __return_true(): bool { return true; }
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
function get_post_stati(): array { return array( 'publish' => 'publish', 'draft' => 'draft', 'private' => 'private' ); }
function has_blocks( string $_content ): bool { return false; }
function do_blocks( string $content ): string { return $content; }
function wp_strip_all_tags( string $text ): string { return strip_tags( $text ); }
function current_user_can( string $_capability ): bool { return true; }
function current_time( string $_type ): string { return '2026-05-18 12:00:00'; }
function get_permalink( $post ): string { $post = $post instanceof WP_Post ? $post : $GLOBALS['intel_posts'][ (int) $post ]; return 'https://example.test/wiki/' . $post->post_name . '/'; }

function sanitize_title( string $title ): string {
	$title = strtolower( trim( $title ) );
	$title = preg_replace( '/[^a-z0-9]+/', '-', $title );
	return trim( (string) $title, '-' );
}

function wp_json_encode( $value ): string {
	$encoded = json_encode( $value );
	return false === $encoded ? '' : $encoded;
}

function get_post( $post_id ) {
	return $GLOBALS['intel_posts'][ (int) $post_id ] ?? null;
}

function get_posts( array $args = array() ): array {
	$status      = $args['post_status'] ?? 'publish';
	$limit       = (int) ( $args['posts_per_page'] ?? 20 );
	$parent_ids  = array_map( 'intval', (array) ( $args['post_parent__in'] ?? array() ) );
	$date_query  = (array) ( $args['date_query'][0] ?? array() );
	$date_column = (string) ( $date_query['column'] ?? '' );
	$after       = substr( (string) ( $date_query['after'] ?? '' ), 0, 10 );
	$before      = substr( (string) ( $date_query['before'] ?? '' ), 0, 10 );
	$fields      = (string) ( $args['fields'] ?? '' );
	$out         = array();

	foreach ( $GLOBALS['intel_posts'] as $post ) {
		if ( 'wiki' !== $post->post_type ) {
			continue;
		}
		if ( 'any' !== $status && $post->post_status !== $status ) {
			continue;
		}
		if ( ! empty( $parent_ids ) && ! in_array( (int) $post->post_parent, $parent_ids, true ) ) {
			continue;
		}
		if ( '' !== $date_column ) {
			$value = substr( (string) $post->{$date_column}, 0, 10 );
			if ( '' !== $after && $value < $after ) {
				continue;
			}
			if ( '' !== $before && $value > $before ) {
				continue;
			}
		}

		$out[] = 'ids' === $fields ? $post->ID : $post;
	}

	usort(
		$out,
		static function ( $a, $b ) use ( $args ): int {
			if ( ! $a instanceof WP_Post || ! $b instanceof WP_Post ) {
				return 0;
			}
			$field = 'modified' === ( $args['orderby'] ?? '' ) ? 'post_modified_gmt' : 'post_date_gmt';
			$order = 'DESC' === strtoupper( (string) ( $args['order'] ?? 'DESC' ) ) ? -1 : 1;
			return $order * strcmp( $a->{$field}, $b->{$field} );
		}
	);

	return $limit > 0 ? array_slice( $out, 0, $limit ) : $out;
}

function get_post_meta( int $post_id, string $key, bool $_single = false ) {
	return $GLOBALS['intel_meta'][ $post_id ][ $key ] ?? '';
}

function update_post_meta( int $post_id, string $key, $value ): bool {
	$GLOBALS['intel_meta'][ $post_id ][ $key ] = $value;
	return true;
}

function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['intel_filters'][ $hook ][ $priority ][] = compact( 'callback', 'accepted_args' );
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

if ( ! class_exists( '\\DataMachine\\Core\\WordPress\\ResolvePostByPath' ) ) {
	eval( '
		namespace DataMachine\\Core\\WordPress;
		class ResolvePostByPath {
			public static function resolve( string $identifier, string $_post_type ) {
				$identifier = trim( $identifier, "/ \\t\\n\\r\\0\\x0B" );
				foreach ( $GLOBALS["intel_posts"] as $post ) {
					if ( (string) $post->ID === $identifier || ( 0 === $post->post_parent && $post->post_name === $identifier ) ) {
						return $post->ID;
					}
				}
				return new \\WP_Error( "not_found", "Post not found." );
			}
		}
	' );
}

$GLOBALS['intel_filters'] = array();
$GLOBALS['intel_meta']    = array();
$GLOBALS['intel_posts']   = array(
	10 => new WP_Post( array( 'ID' => 10, 'post_title' => 'Reliability', 'post_name' => 'reliability', 'post_content' => 'Root', 'post_parent' => 0, 'post_date_gmt' => '2026-01-01 00:00:00', 'post_modified_gmt' => '2026-01-01 00:00:00' ) ),
	11 => new WP_Post( array( 'ID' => 11, 'post_title' => 'Status Fixture', 'post_name' => 'status-fixture', 'post_content' => 'Reliability status fixture updated after source review.', 'post_parent' => 10, 'post_date_gmt' => '2026-04-01 09:00:00', 'post_modified_gmt' => '2026-05-18 10:00:00' ) ),
	12 => new WP_Post( array( 'ID' => 12, 'post_title' => 'Launch Notes', 'post_name' => 'launch-notes', 'post_content' => 'Unrelated launch notes.', 'post_parent' => 10, 'post_date_gmt' => '2026-05-17 09:00:00', 'post_modified_gmt' => '2026-05-17 09:00:00' ) ),
	20 => new WP_Post( array( 'ID' => 20, 'post_title' => 'Other Root', 'post_name' => 'other-root', 'post_content' => 'Root', 'post_parent' => 0, 'post_date_gmt' => '2026-01-01 00:00:00', 'post_modified_gmt' => '2026-01-01 00:00:00' ) ),
	21 => new WP_Post( array( 'ID' => 21, 'post_title' => 'Reliability Status Fixture', 'post_name' => 'status-fixture', 'post_content' => 'Other root reliability status.', 'post_parent' => 20, 'post_date_gmt' => '2026-05-18 09:00:00', 'post_modified_gmt' => '2026-05-18 09:00:00' ) ),
);

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-roots.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-provenance.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-brains.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-ability-base.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-helpers.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-chronology-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-brain-recent-signals-ability.php';

echo "Wiki brain recent signals smoke\n";

add_filter(
	'intelligence_wiki_roots',
	static function ( array $roots ): array {
		$roots['reliability'] = array(
			'slug'          => 'reliability',
			'display_title' => 'Reliability',
			'type'          => 'domain',
			'description'   => 'Reliability fixture root.',
		);
		$roots['other-root'] = array(
			'slug'          => 'other-root',
			'display_title' => 'Other Root',
			'type'          => 'domain',
			'description'   => 'Other fixture root.',
		);

		return $roots;
	}
);

add_filter(
	'intelligence_wiki_brains',
	static function ( array $brains ): array {
		$brains['reliability'] = array(
			'root'          => 'reliability',
			'agent'         => 'reliability-wiki',
			'display_title' => 'Reliability Wiki Brain',
		);

		return $brains;
	}
);

Intelligence_Wiki_Provenance::mark_freshness( 11, array( 'last_checked_at' => '2026-05-18 10:30:00', 'refresh_priority' => 80, 'stale_reason' => 'status source changed' ) );

echo "\n[1] Recent signals are root-scoped and topic-filtered\n";
$result = Intelligence_Wiki_Brain_Recent_Signals_Ability::execute( array( 'root' => 'reliability', 'topics' => array( 'status' ), 'since' => '2026-05-15', 'until' => '2026-05-19', 'limit' => 5, 'include_graph' => false ) );
intel_assert( true === $result['success'], 'ability succeeds for known root' );
intel_assert( 'reliability' === $result['root'], 'root is normalized' );
intel_assert( 1 === count( $result['articles'] ), 'one matching recent article is returned' );
intel_assert( 'reliability/status-fixture' === ( $result['articles'][0]['path'] ?? '' ), 'article result is scoped to reliability root' );
intel_assert( 'status source changed' === ( $result['articles'][0]['freshness']['stale_reason'] ?? '' ), 'freshness diagnostic is preserved' );
intel_assert( false !== strpos( (string) ( $result['articles'][0]['snippet'] ?? '' ), 'status fixture' ), 'topic-aware article snippet is returned' );

echo "\n[2] Chronology falls back from observed dates to updated dates\n";
intel_assert( 1 === (int) ( $result['chronology']['total'] ?? 0 ), 'updated chronology returns the recently modified article' );
intel_assert( 'updated' === ( $result['chronology']['mode_used'] ?? '' ), 'updated mode is reported' );
intel_assert( 'updated_after_observed_empty_or_unavailable' === ( $result['chronology']['fallback'] ?? '' ), 'chronology fallback is explicit' );
intel_assert( 'observed_empty' === ( $result['chronology']['observed_diagnostic'] ?? '' ), 'observed empty diagnostic is returned' );
intel_assert( 'updated_after_observed_empty_or_unavailable' === ( $result['diagnostics']['chronology_fallback'] ?? '' ), 'top-level diagnostics expose chronology fallback' );

echo "\n[3] Article fallback is explicit when chronology has no matching evidence\n";
$fallback = Intelligence_Wiki_Brain_Recent_Signals_Ability::execute( array( 'root' => 'reliability', 'topics' => array( 'source review' ), 'since' => '2026-05-15', 'until' => '2026-05-19', 'limit' => 5, 'include_graph' => false ) );
intel_assert( true === $fallback['success'], 'fallback query succeeds' );
intel_assert( 1 === count( $fallback['articles'] ), 'article fallback still returns modified article' );
intel_assert( true === ( $fallback['diagnostics']['article_fallback'] ?? false ), 'article fallback diagnostic is true when chronology is empty' );
intel_assert( false === ( $fallback['diagnostics']['absence_is_evidence'] ?? true ), 'absence is not represented as evidence' );

echo "\n[4] Unknown roots fail closed\n";
$bad = Intelligence_Wiki_Brain_Recent_Signals_Ability::execute( array( 'root' => 'missing-root' ) );
intel_assert( false === $bad['success'], 'unknown root is rejected' );

echo "\nWiki brain recent signals smoke passed.\n";
