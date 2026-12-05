<?php
/**
 * Smoke test for provider translator passthrough params.
 *
 * Run:
 *   php tests/search/operator-translator-extra-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

$filters = array();

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $callback ) {
		global $filters;
		$filters[ $hook ][] = $callback;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value ) {
		global $filters;
		$args = func_get_args();
		array_shift( $args );

		foreach ( $filters[ $hook ] ?? array() as $callback ) {
			$args[0] = call_user_func_array( $callback, $args );
		}

		return $args[0];
	}
}

require_once __DIR__ . '/../../inc/search/class-intelligence-search-operator-translator.php';

add_filter(
	'intelligence_search_operator_translators',
	static function ( array $translators ): array {
		$translators[] = array(
			'providers' => array( 'example' ),
			'translate' => static function ( string $query, array $operators ): array {
				return array(
					'query'    => $query,
					'consumed' => array( 'state' ),
					'extra'    => array( 'status' => (string) $operators['state'] ),
				);
			},
		);

		return $translators;
	}
);

$result = Intelligence_Search_Operator_Translator::apply(
	'example',
	'checkout',
	array( 'state' => 'open' )
);

$failures = array();
if ( 'checkout' !== $result['query'] ) {
	$failures[] = 'query should pass through unchanged';
}
if ( array( 'state' ) !== $result['consumed'] ) {
	$failures[] = 'state operator should be consumed';
}
if ( array( 'status' => 'open' ) !== $result['extra'] ) {
	$failures[] = 'extra params should be returned';
}

if ( ! empty( $failures ) ) {
	fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
	exit( 1 );
}

echo "operator translator extra smoke passed\n";
