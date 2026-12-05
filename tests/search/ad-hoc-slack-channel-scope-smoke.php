<?php
/**
 * Smoke test for ad-hoc provider target source scopes.
 *
 * Run:
 *   php tests/search/ad-hoc-slack-channel-scope-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value ) {
		return $value;
	}
}

if ( ! class_exists( 'Intelligence_Search_Window' ) ) {
	class Intelligence_Search_Window {
		public static function resolve( array $opts ): array {
			return array_filter( $opts );
		}

		public static function filter( array $results, array $window ): array {
			return $results;
		}

		public static function is_active( array $window ): bool {
			return ! empty( $window );
		}
	}
}

if ( ! class_exists( 'Intelligence_Search_Operator_Translator' ) ) {
	class Intelligence_Search_Operator_Translator {
		public static function normalize( array $raw ): array {
			$out = array();
			foreach ( $raw as $key => $value ) {
				$values = is_array( $value ) ? $value : array( $value );
				$values = array_values( array_filter( array_map( 'trim', array_map( 'strval', $values ) ) ) );
				if ( ! empty( $values ) ) {
					$out[ strtolower( (string) $key ) ] = implode( ',', $values );
				}
			}
			return $out;
		}
	}
}

if ( ! class_exists( 'Intelligence_Search_Local' ) ) {
	class Intelligence_Search_Local {
		public static function wiki( string $query, int $per_source, array $window ): array {
			return array();
		}

		public static function memory( string $query, int $per_source, string $agent_slug ): array {
			return array();
		}

	}
}

if ( ! class_exists( 'Intelligence_Search_Abilities' ) ) {
	class Intelligence_Search_Abilities {
		public static function discover(): array {
			return array();
		}

		public static function search( string $query, array $opts = array() ): array {
			return array( 'results' => array(), 'stats' => array() );
		}
	}
}

if ( ! class_exists( 'Intelligence_Search_Remote' ) ) {
	class Intelligence_Search_Remote {
		public static array $last_opts = array();

		public static function search( string $query, array $opts = array(), array $foreground = array() ): array {
			self::$last_opts = $opts;
			return array( 'foreground' => array_map( static fn( callable $task ): array => $task(), $foreground ), 'results' => array(), 'stats' => array( 'slack' => array( 'count' => 0, 'error' => '' ) ) );
		}
	}
}

require_once __DIR__ . '/../../inc/search/class-intelligence-search.php';

$pass = 0;
$fail = 0;

$assert = function ( bool $cond, string $msg ) use ( &$pass, &$fail ) {
	if ( $cond ) {
		$pass++;
		echo "  ok  {$msg}\n";
		return;
	}
	$fail++;
	echo "  FAIL  {$msg}\n";
};

$scope = Intelligence_Search::normalize_source_scopes( array( '#general', 'wiki' ) );
$assert( array( 'slack', 'wiki' ) === $scope['sources'], 'bare #channel becomes slack source plus existing sources' );
$assert( array( '#general' ) === ( $scope['operators']['channel'] ?? null ), 'bare #channel becomes channel operator' );

$scope = Intelligence_Search::normalize_source_scopes( array( 'slack:general', 'slack:#team-updates' ) );
$assert( array( 'slack' ) === $scope['sources'], 'slack:channel scopes dedupe to slack source' );
$assert( array( 'general', '#team-updates' ) === ( $scope['operators']['channel'] ?? null ), 'slack:channel scopes preserve named channel values' );

$scope = Intelligence_Search::normalize_source_scopes( array( 'github:example-org/example-repo', 'linear:ENG' ) );
$assert( array( 'github', 'linear' ) === $scope['sources'], 'provider:target scopes become provider sources' );
$assert( array( 'example-org/example-repo', 'ENG' ) === ( $scope['operators']['channel'] ?? null ), 'provider:target scopes become generic channel operators' );

Intelligence_Search_Remote::$last_opts = array();
Intelligence_Search::run(
	'example-query',
	array(
		'sources'   => array( 'slack:#general' ),
		'operators' => array( 'from' => '@jdoe' ),
	)
);

$remote_opts = Intelligence_Search_Remote::$last_opts;
$assert( array( 'slack' ) === ( $remote_opts['providers'] ?? null ), 'run() sends slack provider to remote search' );
$assert( '@jdoe' === ( $remote_opts['operators']['from'] ?? null ), 'run() preserves caller-provided operators' );
$assert( '#general' === ( $remote_opts['operators']['channel'] ?? null ), 'run() sends ad-hoc channel as Slack channel operator' );

Intelligence_Search_Remote::$last_opts = array();
Intelligence_Search::run(
	'bug',
	array(
		'sources' => array( 'github:example-org/example-repo' ),
	)
);

$remote_opts = Intelligence_Search_Remote::$last_opts;
$assert( array( 'github' ) === ( $remote_opts['providers'] ?? null ), 'run() sends generic ad-hoc provider to remote search' );
$assert( 'example-org/example-repo' === ( $remote_opts['operators']['channel'] ?? null ), 'run() sends generic ad-hoc target as channel operator' );

echo "\n";
echo "Ad-hoc provider target scope smoke: {$pass} passed, {$fail} failed\n";
exit( $fail > 0 ? 1 : 0 );
