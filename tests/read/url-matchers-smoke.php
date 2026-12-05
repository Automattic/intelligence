<?php
/**
 * Smoke tests for provider-declared read resolvers.
 *
 * Runs via:
 *
 *   php tests/read/url-matchers-smoke.php
 *
 * @package Intelligence\Tests
 * @since 0.24.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

$GLOBALS['__filters'] = array();
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook, $value ) {
		$args = array_slice( func_get_args(), 2 );
		if ( ! empty( $GLOBALS['__filters'][ $hook ] ) ) {
			foreach ( $GLOBALS['__filters'][ $hook ] as $cb ) {
				$value = call_user_func_array( $cb, array_merge( array( $value ), $args ) );
			}
		}
		return $value;
	}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( string $hook, callable $cb ): void {
		$GLOBALS['__filters'][ $hook ][] = $cb;
	}
}
if ( ! class_exists( 'Intelligence_Sources' ) ) {
	class Intelligence_Sources {
		public static function all( string $agent_slug = '' ): array {
			unset( $agent_slug );
			return array(
				'wporg-trac' => array(
					'label'          => 'WordPress.org Trac',
					'read_resolvers' => array(
						array(
							'pattern' => '~^https?://core\.trac\.wordpress\.org/ticket/(?<ticket>\d+)$~',
							'id'      => '$ticket',
							'params'  => array( 'ticket' => '$ticket' ),
						),
					),
				),
			);
		}
	}
}

require_once dirname( __DIR__, 1 ) . '/../inc/search/class-intelligence-provider-tool-resolver.php';
require_once dirname( __DIR__, 1 ) . '/../inc/read/class-intelligence-bundled-read-resolvers.php';
require_once dirname( __DIR__, 1 ) . '/../inc/read/class-intelligence-read-url-matchers.php';

function intel_assert( bool $cond, string $message ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

echo "=== url-matchers-smoke ===\n";

echo "\n[1] no declarations by default\n";
$m = Intelligence_Read_Url_Matchers::match( 'https://github.com/example-org/example-repo/issues/42' );
intel_assert( '' === $m['provider'], 'no hardcoded github matcher before declarations register' );

Intelligence_Bundled_Read_Resolvers::register();

echo "\n[2] linear issue declaration\n";
$m = Intelligence_Read_Url_Matchers::match( 'https://linear.app/acme/issue/ENG-42/some-slug' );
intel_assert( 'linear' === $m['provider'], 'provider=linear' );
intel_assert( 'ENG-42' === $m['id'], 'id=ENG-42' );
intel_assert( 'ENG-42' === ( $m['params']['id'] ?? '' ), 'id param mapped' );
intel_assert( 'issue' === $m['tool'], 'linear issue URL pins issue tool' );

echo "\n[3] github issue declaration\n";
$m = Intelligence_Read_Url_Matchers::match( 'https://github.com/example-org/example-repo/issues/42' );
intel_assert( 'github' === $m['provider'], 'provider=github' );
intel_assert( 'get-issue' === $m['tool'], 'issue tool target declared' );
intel_assert( array( 'get-issue', 'issue' ) === ( $m['tools'] ?? array() ), 'issue tool aliases declared' );
intel_assert( '42' === $m['id'], 'issue number' );
intel_assert( 'example-org' === ( $m['params']['owner'] ?? '' ), 'owner capture mapped' );
intel_assert( 'example-repo' === ( $m['params']['repo'] ?? '' ), 'repo capture mapped' );
intel_assert( '42' === ( $m['params']['issue_number'] ?? '' ), 'issue_number mapped' );
intel_assert( 'get' === ( $m['params']['method'] ?? '' ), 'issue method defaults to get' );

echo "\n[4] github pull request declaration\n";
$m = Intelligence_Read_Url_Matchers::match( 'https://github.com/example-org/example-repo/pull/43' );
intel_assert( '43' === $m['id'], 'pull number carried' );
intel_assert( 'get-pull-request' === $m['tool'], 'pull request tool target declared' );
intel_assert( array( 'get-pull-request', 'pull-request' ) === ( $m['tools'] ?? array() ), 'pull request tool aliases declared' );
intel_assert( '43' === ( $m['params']['pull_number'] ?? '' ), 'pull_number mapped' );

echo "\n[5] github blob declaration\n";
$m = Intelligence_Read_Url_Matchers::match( 'https://github.com/example-org/example-repo/blob/main/inc/read/class-intelligence-read.php' );
intel_assert( 'github' === $m['provider'], 'provider=github for blob URL' );
intel_assert( 'file' === $m['tool'], 'file tool target declared' );
intel_assert( 'inc/read/class-intelligence-read.php' === $m['id'], 'blob id is file path' );
intel_assert( 'example-org' === ( $m['params']['owner'] ?? '' ), 'blob owner parsed' );
intel_assert( 'example-repo' === ( $m['params']['repo'] ?? '' ), 'blob repo parsed' );
intel_assert( 'main' === ( $m['params']['ref'] ?? '' ), 'blob ref parsed' );
intel_assert( 'inc/read/class-intelligence-read.php' === ( $m['params']['path'] ?? '' ), 'blob path parsed' );

echo "\n[6] slack archive declaration\n";
$m = Intelligence_Read_Url_Matchers::match( 'https://example.slack.com/archives/D0EXAMPLE01' );
intel_assert( 'slack' === $m['provider'], 'provider=slack' );
intel_assert( 'messages' === $m['tool'], 'tool=messages' );
intel_assert( 'D0EXAMPLE01' === $m['id'], 'channel id carried' );
intel_assert( 'D0EXAMPLE01' === ( $m['params']['channel'] ?? '' ), 'channel param mapped' );
intel_assert( 20 === ( $m['params']['limit'] ?? null ), 'limit default mapped' );

echo "\n[7] slack message declaration\n";
$url = 'https://example.slack.com/archives/C123/p1234567890123456';
$m   = Intelligence_Read_Url_Matchers::match( $url );
intel_assert( 'slack' === $m['provider'], 'provider=slack' );
intel_assert( 'get' === $m['tool'], 'tool=get' );
intel_assert( $url === ( $m['params']['url'] ?? '' ), 'url param mapped from $url' );
intel_assert( 3 === count( $m['augmentations'] ?? array() ), 'message declares three follow-up augmentations' );
intel_assert( 'previous_messages' === ( $m['augmentations'][0]['name'] ?? '' ), 'previous_messages augmentation declared' );
intel_assert( 'messages' === ( $m['augmentations'][0]['tool'] ?? '' ), 'previous_messages uses messages tool' );
intel_assert( 'C123' === ( $m['augmentations'][0]['params']['channel'] ?? '' ), 'augmentation channel param mapped' );
intel_assert( '1234567890.123456' === ( $m['augmentations'][0]['params']['latest'] ?? '' ), 'augmentation timestamp param mapped' );
intel_assert( 'next_messages' === ( $m['augmentations'][1]['name'] ?? '' ), 'next_messages augmentation declared' );
intel_assert( 'thread' === ( $m['augmentations'][2]['tool'] ?? '' ), 'thread augmentation declared' );

echo "\n[8] explicit provider filters declarations\n";
$m = Intelligence_Read_Url_Matchers::match( 'https://example.slack.com/archives/D0EXAMPLE01', 'github' );
intel_assert( '' === $m['provider'], 'provider filter rejects non-matching declaration' );
$m = Intelligence_Read_Url_Matchers::match( 'https://example.slack.com/archives/D0EXAMPLE01', 'slack' );
intel_assert( 'slack' === $m['provider'], 'provider filter accepts matching declaration' );

echo "\n[9] generic custom declaration\n";
add_filter( 'intelligence_read_resolvers', function ( array $declarations ): array {
	$declarations[] = array(
		'provider'  => 'hn',
		'resolvers' => array(
			array(
				'pattern' => '#^https?://news\.ycombinator\.com/item\?id=(?<item>\d+)$#',
				'tool'    => 'item',
				'id'      => '$item',
				'params'  => array( 'id' => '$item' ),
			),
		),
	);
	return $declarations;
} );

$m = Intelligence_Read_Url_Matchers::match( 'https://news.ycombinator.com/item?id=12345' );
intel_assert( 'hn' === $m['provider'], 'custom declaration picks up' );
intel_assert( '12345' === $m['id'], 'custom id template rendered' );
intel_assert( 'item' === $m['tool'], 'singular tool declaration is normalized' );

echo "\n[10] source metadata declaration\n";
$m = Intelligence_Read_Url_Matchers::match( 'https://core.trac.wordpress.org/ticket/123' );
intel_assert( 'wporg-trac' === $m['provider'], 'source metadata declaration picks up' );
intel_assert( '123' === ( $m['params']['ticket'] ?? '' ), 'source metadata params mapped' );

echo "\n[11] unknown host\n";
$m = Intelligence_Read_Url_Matchers::match( 'https://example.com/nope' );
intel_assert( '' === $m['provider'], 'no declaration match -> empty provider' );
intel_assert( array() === $m['params'], 'no declaration match -> empty params' );

echo "\nAll url-matchers smoke tests passed.\n";
