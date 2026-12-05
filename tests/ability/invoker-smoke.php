<?php
/**
 * Smoke test for Intelligence_Ability_Invoker.
 *
 * Covers the envelope paths consumers rely on:
 *
 *   - Ability not registered            → ok=false, reason=not_registered
 *   - Registry returned non-WP_Ability  → ok=false, reason=not_registered
 *   - Ability returns WP_Error          → ok=false, reason=wp_error
 *   - Ability returns array payload     → ok=true, result=<payload>
 *   - Ability returns non-array truthy  → ok=true, result normalized to []
 *   - `get()`  shortcut resolves / nulls out the same way
 *   - `is_available()` mirrors get()
 *
 * The Abilities API itself is required by the plugin header
 * (`Requires at least: 6.9`); the invoker assumes `wp_get_ability()`
 * is defined and `WP_Ability::execute()` is concrete.
 *
 *   php tests/ability/invoker-smoke.php
 *
 * @package Intelligence\Tests
 * @since 0.9.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

if ( ! function_exists( 'is_wp_error' ) ) {
	function is_wp_error( $v ) { return $v instanceof WP_Error; }
}
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private string $message;
		public function __construct( string $_code = '', string $message = '' ) {
			$this->message = $message;
		}
		public function get_error_message() { return $this->message; }
	}
}

// Stub WP_Ability — concrete `execute` matches core's contract; the
// invoker checks `instanceof WP_Ability` so the test doubles must
// extend (or class_alias to) this class.
$intel_using_stubbed_ability = false;
if ( ! class_exists( 'WP_Ability' ) ) {
	$intel_using_stubbed_ability = true;
	class WP_Ability {
		/** @var callable */
		private $fn;
		public function __construct( callable $fn_callback ) { $this->fn = $fn_callback; }
		public function execute( $input = null ) { return ( $this->fn )( (array) $input ); }
	}
}

// Ability-registry stub — plain map of slug → object (usually WP_Ability,
// but case [5] stores a non-WP_Ability to verify the invoker's instanceof
// guard. Return type intentionally omitted so the stub can carry the
// wrong-shape value without a TypeError.
$GLOBALS['__abilities'] = array();
if ( ! function_exists( 'wp_get_ability' ) ) {
	function wp_get_ability( string $slug ) {
		return $GLOBALS['__abilities'][ $slug ] ?? null;
	}
}

// Registry already initialised: invoke_internal() must not re-touch it.
if ( ! function_exists( 'did_action' ) ) {
	function did_action( string $_hook ): int { return 1; }
}

require_once dirname( __DIR__, 2 ) . '/inc/ability/class-intelligence-ability-invoker.php';

function intel_assert( bool $cond, string $message ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

function intel_register_invoker_smoke_ability( string $slug, callable $callback ): void {
	global $intel_using_stubbed_ability;

	if ( $intel_using_stubbed_ability ) {
		$GLOBALS['__abilities'][ $slug ] = new WP_Ability( $callback );
		return;
	}

	add_action(
		'wp_abilities_api_init',
		static function () use ( $slug, $callback ): void {
			if ( wp_has_ability( $slug ) ) {
				return;
			}

			wp_register_ability(
				$slug,
				array(
					'label'               => 'Test Ability',
					'description'         => 'Test ability for invoker smoke.',
					'category'            => 'site',
					'input_schema'        => array( 'type' => 'object' ),
					'output_schema'       => array( 'type' => 'object' ),
					'execute_callback'    => $callback,
					'permission_callback' => static fn(): bool => true,
				)
			);
		}
	);
}

intel_register_invoker_smoke_ability( 'thing/boom', static function ( array $_in ) {
	return new WP_Error( 'permission_denied', 'permission denied' );
} );
intel_register_invoker_smoke_ability( 'thing/good', static function ( array $input ) {
	return array(
		'success' => true,
		'echoed'  => $input,
	);
} );
intel_register_invoker_smoke_ability( 'thing/scalar', static function ( array $_in ) {
	return 'weird-scalar-return';
} );

echo "=== ability-invoker-smoke ===\n";

// -------------------------------------------------------------------------
echo "\n[1] Ability not registered → not_registered\n";
unset( $GLOBALS['__abilities']['intelligence/missing'] );
$out = Intelligence_Ability_Invoker::invoke( 'intelligence/missing', array() );
intel_assert( false === $out['ok'], 'ok=false' );
intel_assert( Intelligence_Ability_Invoker::REASON_NOT_REGISTERED === $out['reason'], 'reason=not_registered' );
intel_assert( str_contains( $out['error'], 'intelligence/missing' ), 'error names the slug' );
intel_assert( null === $out['result'], 'result=null' );
intel_assert( null === Intelligence_Ability_Invoker::get( 'intelligence/missing' ), 'get() returns null when unregistered' );
intel_assert( false === Intelligence_Ability_Invoker::is_available( 'intelligence/missing' ), 'is_available() false when unregistered' );

// -------------------------------------------------------------------------
echo "\n[2] WP_Error return → wp_error\n";
$out = Intelligence_Ability_Invoker::invoke( 'thing/boom', array() );
intel_assert( false === $out['ok'], 'ok=false' );
intel_assert( Intelligence_Ability_Invoker::REASON_WP_ERROR === $out['reason'], 'reason=wp_error' );
intel_assert( 'permission denied' === $out['error'], 'WP_Error message surfaced verbatim' );
intel_assert( null === $out['result'], 'result=null on WP_Error' );

// -------------------------------------------------------------------------
echo "\n[3] Array payload → ok=true, result passthrough\n";
$out = Intelligence_Ability_Invoker::invoke( 'thing/good', array( 'q' => 'hi' ) );
intel_assert( true === $out['ok'], 'ok=true' );
intel_assert( Intelligence_Ability_Invoker::REASON_NONE === $out['reason'], 'reason cleared' );
intel_assert( '' === $out['error'], 'error empty on success' );
intel_assert( is_array( $out['result'] ), 'result is array' );
intel_assert( true === ( $out['result']['success'] ?? false ), 'payload carried' );
intel_assert( 'hi' === ( $out['result']['echoed']['q'] ?? null ), 'input forwarded to execute()' );
intel_assert( null !== Intelligence_Ability_Invoker::get( 'thing/good' ), 'get() resolves WP_Ability' );
intel_assert( true === Intelligence_Ability_Invoker::is_available( 'thing/good' ), 'is_available() mirrors get()' );

// -------------------------------------------------------------------------
echo "\n[4] Non-array truthy return → normalized to empty array\n";
// Defensive behavior: if an ability returns a scalar or object, the
// invoker still reports ok=true but normalizes result so callers can
// treat result as always-array.
if ( $intel_using_stubbed_ability ) {
	$out = Intelligence_Ability_Invoker::invoke( 'thing/scalar', array() );
	intel_assert( true === $out['ok'], 'ok=true for non-error non-array' );
	intel_assert( array() === $out['result'], 'result normalized to []' );
} else {
	echo "  [SKIP] real WP_Ability validates scalar output before invoker normalization\n";
}

// -------------------------------------------------------------------------
echo "\n[5] Registry returned non-WP_Ability → not_registered\n";
// Defends against a future Abilities API that returns a stand-in /
// proxy that doesn't extend WP_Ability. Same envelope as not-registered.
$GLOBALS['__abilities']['thing/wrong-shape'] = new stdClass();
$out = Intelligence_Ability_Invoker::invoke( 'thing/wrong-shape', array() );
intel_assert( false === $out['ok'], 'ok=false for non-WP_Ability registration' );
intel_assert( Intelligence_Ability_Invoker::REASON_NOT_REGISTERED === $out['reason'], 'reason=not_registered (non-WP_Ability)' );
intel_assert( null === Intelligence_Ability_Invoker::get( 'thing/wrong-shape' ), 'get() rejects non-WP_Ability too' );

// -------------------------------------------------------------------------
echo "\n[6] Internal callbacks are explicit registrations only\n";
$out = Intelligence_Ability_Invoker::invoke_internal( 'thing/good', array( 'q' => 'blocked' ) );
intel_assert( false === $out['ok'], 'unregistered internal callback is rejected even when WP_Ability exists' );
intel_assert( Intelligence_Ability_Invoker::REASON_NOT_REGISTERED === $out['reason'], 'reason=not_registered for missing internal callback' );

Intelligence_Ability_Invoker::register_internal_callback(
	'thing/good',
	static function ( array $input ): array {
		return array(
			'success' => true,
			'echoed'  => $input,
			'via'     => 'internal',
		);
	}
);

$out = Intelligence_Ability_Invoker::invoke_internal( 'thing/good', array( 'q' => 'allowed' ) );
intel_assert( true === $out['ok'], 'registered internal callback executes' );
intel_assert( 'internal' === ( $out['result']['via'] ?? '' ), 'internal callback payload returned' );
intel_assert( 'allowed' === ( $out['result']['echoed']['q'] ?? null ), 'internal callback receives input' );

echo "\nAll ability-invoker smoke tests passed.\n";
