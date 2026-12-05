<?php
/**
 * Smoke test for search ability internal callback boundaries.
 *
 * Run:
 *   php tests/search/ability-internal-callback-boundary-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

if ( ! class_exists( 'WP_Ability' ) ) {
	class WP_Ability {
		private array $args;

		public function __construct( array $args ) {
			$this->args = $args;
		}

		public function get_label(): string {
			return (string) ( $this->args['label'] ?? '' );
		}

		public function get_input_schema(): array {
			return is_array( $this->args['input_schema'] ?? null ) ? $this->args['input_schema'] : array();
		}

		public function execute( $input = null ) {
			$callback = $this->args['execute_callback'] ?? null;
			return is_callable( $callback ) ? call_user_func( $callback, (array) $input ) : array();
		}
	}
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
if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $thing ): bool {
		return false;
	}
}
if ( ! function_exists( 'wp_strip_all_tags' ) ) {
	function wp_strip_all_tags( $text ): string {
		return strip_tags( (string) $text );
	}
}
if ( ! function_exists( 'wp_get_ability' ) ) {
	function wp_get_ability( string $slug ) {
		return $GLOBALS['__intelligence_test_abilities'][ $slug ] ?? null;
	}
}
if ( ! function_exists( 'wp_get_abilities' ) ) {
	function wp_get_abilities( array $args = array() ): array {
		unset( $args );
		return $GLOBALS['__intelligence_test_abilities'] ?? array();
	}
}

if ( ! function_exists( 'did_action' ) ) {
	function did_action( string $_hook ): int { return 1; }
}
require_once dirname( __DIR__, 2 ) . '/inc/ability/class-intelligence-ability-invoker.php';
require_once dirname( __DIR__, 2 ) . '/inc/search/class-intelligence-search-result.php';
require_once dirname( __DIR__, 2 ) . '/inc/search/class-intelligence-search-normalizer.php';
require_once dirname( __DIR__, 2 ) . '/inc/search/class-intelligence-search-abilities.php';

function intelligence_boundary_test_ability( string $label, callable $callback ): WP_Ability {
	return new WP_Ability(
		array(
			'label'            => $label,
			'input_schema'     => array(
				'type'       => 'object',
				'properties' => array(
					'action' => array(
						'type' => 'string',
						'enum' => array( 'search' ),
					),
				),
			),
			'execute_callback' => $callback,
		)
	);
}

$GLOBALS['__intelligence_test_abilities'] = array(
	'intelligence/registered'   => intelligence_boundary_test_ability(
		'Registered',
		static fn( array $input ): array => array(
			'success' => true,
			'results' => array(
				array(
					'title' => 'Registered ' . (string) ( $input['query'] ?? '' ),
					'url'   => 'https://example.com/registered',
				),
			),
		)
	),
	'intelligence/unregistered' => intelligence_boundary_test_ability(
		'Unregistered',
		static fn(): array => array(
			'success' => true,
			'results' => array(
				array(
					'title' => 'Should not run',
					'url'   => 'https://example.com/unregistered',
				),
			),
		)
	),
);

Intelligence_Ability_Invoker::register_internal_callback(
	'intelligence/registered',
	static fn( array $input ): array => $GLOBALS['__intelligence_test_abilities']['intelligence/registered']->execute( $input )
);

add_filter(
	'intelligence_search_ability_candidates',
	static function ( array $candidates ): array {
		$candidates[] = array(
			'id'       => 'external/filter-candidate',
			'slug'     => 'filter-candidate',
			'label'    => 'Filter Candidate',
			'callback' => static fn(): array => array(
				'success' => true,
				'results' => array(
					array(
						'title' => 'Filter candidate',
						'url'   => 'https://example.com/filter',
					),
				),
			),
		);

		return $candidates;
	}
);

$discovered = Intelligence_Search_Abilities::discover();
$ids        = array_column( $discovered, 'id' );
$outcome    = Intelligence_Search_Abilities::search( 'needle', array( 'per_source' => 5 ) );
$titles     = array_column( $outcome['results'], 'title' );

$failures = array();
if ( ! in_array( 'intelligence/registered', $ids, true ) ) {
	$failures[] = 'registered internal callback candidate should be discovered';
}
if ( in_array( 'intelligence/unregistered', $ids, true ) ) {
	$failures[] = 'unregistered callback candidate should not be discovered';
}
if ( ! in_array( 'external/filter-candidate', $ids, true ) ) {
	$failures[] = 'filter-supplied callback candidate should be preserved';
}
if ( ! in_array( 'Registered needle', $titles, true ) ) {
	$failures[] = 'registered internal callback should execute';
}
if ( in_array( 'Should not run', $titles, true ) ) {
	$failures[] = 'unregistered callback should not execute';
}
if ( ! in_array( 'Filter candidate', $titles, true ) ) {
	$failures[] = 'filter-supplied callback should execute';
}

if ( ! empty( $failures ) ) {
	fwrite( STDERR, implode( PHP_EOL, $failures ) . PHP_EOL );
	exit( 1 );
}

echo "ability internal callback boundary smoke passed\n";
