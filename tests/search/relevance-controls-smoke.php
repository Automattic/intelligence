<?php
/**
 * Smoke test for generic search relevance controls.
 *
 * Run:
 *   php tests/search/relevance-controls-smoke.php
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
			return $raw;
		}
	}
}

if ( ! class_exists( 'Intelligence_Search_Local' ) ) {
	class Intelligence_Search_Local {
		public static function wiki( string $query, int $per_source, array $window ): array {
			return array(
				array(
					'source_type'  => 'wiki',
					'source_label' => 'Wiki',
					'id'           => 'human-wiki',
					'title'        => 'WooCommerce REST API product batch investigation',
					'snippet'      => 'Human notes mention wc/v3/products/batch variations attributes performance.',
					'timestamp'    => '2026-01-01T00:00:00Z',
					'score'        => 0.7,
					'meta'         => array( 'channel' => '#engineering' ),
				),
				array(
					'source_type'  => 'slack',
					'source_label' => 'Slack',
					'id'           => 'bot-mirror',
					'title'        => '#alerts — @github-bot',
					'snippet'      => 'Mirror for issue 26029 includes wc/v3/products/batch.',
					'timestamp'    => '2026-06-01T00:00:00Z',
					'score'        => 1.0,
					'meta'         => array(
						'channel'  => '#alerts',
						'username' => 'github-bot',
						'is_bot'   => true,
					),
				),
				array(
					'source_type'  => 'slack',
					'source_label' => 'Slack',
					'id'           => 'unrelated',
					'title'        => 'Product API log chatter',
					'snippet'      => 'Unrelated product API logs without the exact route.',
					'timestamp'    => '2026-06-01T00:00:00Z',
					'score'        => 0.9,
					'meta'         => array( 'channel' => '#logs' ),
				),
			);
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
		public static function search( string $query, array $opts = array(), array $foreground = array() ): array {
			return array( 'foreground' => array_map( static fn( callable $task ): array => $task(), $foreground ), 'results' => array(), 'stats' => array() );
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

$must = Intelligence_Search::run(
	'WooCommerce REST API',
	array(
		'sources'        => array( 'wiki' ),
		'must'           => array( 'wc/v3/products/batch' ),
		'exclude_bots'   => true,
		'include_remote' => false,
		'debug_plan'     => true,
	)
);

$assert( array( 'human-wiki' ) === array_column( $must['results'], 'id' ), 'must + exclude_bots keeps only human exact-route context' );
$assert( 2 === (int) ( $must['stats']['_relevance']['dropped_count'] ?? 0 ), 'relevance stats count dropped rows' );
$assert( 1 === (int) ( $must['stats']['_relevance']['dropped_by_reason']['botish'] ?? 0 ), 'relevance stats explain bot drops' );
$assert( 1 === (int) ( $must['stats']['_relevance']['dropped_by_reason']['missing_must'] ?? 0 ), 'relevance stats explain must-term drops' );

$excluded = Intelligence_Search::run(
	'WooCommerce REST API',
	array(
		'sources'        => array( 'wiki' ),
		'exclude'        => array( '#alerts', '#logs' ),
		'include_remote' => false,
	)
);

$assert( array( 'human-wiki' ) === array_column( $excluded['results'], 'id' ), 'exclude terms drop noisy channel/log results' );

$demoted = Intelligence_Search::run(
	'WooCommerce REST API',
	array(
		'sources'        => array( 'wiki' ),
		'demote_bots'    => true,
		'include_remote' => false,
		'debug_plan'     => true,
	)
);

$assert( 'human-wiki' === ( $demoted['results'][0]['id'] ?? '' ), 'demote_bots ranks human context above newer bot mirror' );
$assert( true === ( $demoted['results'][1]['meta']['ranking_reasons']['botish'] ?? false ), 'debug ranking reasons identify botish result' );

echo "\n";
echo "Relevance-controls smoke: {$pass} passed, {$fail} failed\n";
exit( $fail > 0 ? 1 : 0 );
