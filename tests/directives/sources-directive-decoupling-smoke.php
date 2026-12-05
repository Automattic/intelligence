<?php
/**
 * Sources Directive Decoupling Smoke Test
 *
 * Validates that Intelligence's SourcesDirective file is not required —
 * and therefore does not trigger autoloading of
 * `DataMachine\Engine\AI\Directives\DirectiveInterface` — until the
 * `datamachine_directives` filter actually fires.
 *
 * Context: PR that decoupled Intelligence from DM's parse-time class
 * tree. Previously `inc/directives/class-sources-directive.php` was
 * required unconditionally at `plugins_loaded:20` and its `implements
 * DirectiveInterface` clause hit DM's autoloader at boot. Any
 * perturbation of that autoloader (stale opcache, mid-deploy, DM
 * missing entirely) fataled Intelligence at boot. The fix moves the
 * `require_once` into the filter callback so the interface is only
 * resolved at runtime, well past the plugins_loaded race window.
 *
 * Run:
 *   php tests/directives/sources-directive-decoupling-smoke.php
 *
 * Exit 0 on full pass, 1 on any assertion failure.
 *
 * Coverage:
 *   1. The class file is NOT loaded merely by registering the
 *      `datamachine_directives` filter at bootstrap.
 *   2. When the filter fires, the class file loads, the directive
 *      entry is appended with the expected shape, and — crucially —
 *      the autoloader for DirectiveInterface runs only at this point.
 *   3. `SourcesDirective::get_outputs()` returns `array()` when the
 *      `intelligence_generate_sources_content` helper is unavailable
 *      (the absent-DM path should never fatal).
 *
 * @package Intelligence\Tests
 * @since   0.9.1
 */

declare( strict_types = 1 );

// ---- Assertion helper ------------------------------------------------------

$failed = 0;
$passed = 0;

function intelligence_assert( bool $cond, string $message ): void {
	global $failed, $passed;
	if ( $cond ) {
		++$passed;
		echo "  \e[32m✓\e[0m {$message}\n";
		return;
	}
	++$failed;
	echo "  \e[31m✗\e[0m {$message}\n";
}

// ---- WP stubs --------------------------------------------------------------

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

if ( ! defined( 'INTELLIGENCE_PLUGIN_DIR' ) ) {
	define( 'INTELLIGENCE_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );
}

// Minimal filter registry.
$GLOBALS['intelligence_test_filters'] = array();

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): bool {
		$GLOBALS['intelligence_test_filters'][ $hook ][] = $callback;
		return true;
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook, $value ) {
		$callbacks = $GLOBALS['intelligence_test_filters'][ $hook ] ?? array();
		foreach ( $callbacks as $cb ) {
			$value = $cb( $value );
		}
		return $value;
	}
}

// Track autoloader activations for the DM interface symbol.
$GLOBALS['intelligence_dm_interface_autoload_calls'] = 0;

spl_autoload_register(
	function ( string $class_name ): void {
		if ( 'DataMachine\\Engine\\AI\\Directives\\DirectiveInterface' !== $class_name ) {
			return;
		}
		++$GLOBALS['intelligence_dm_interface_autoload_calls'];
		// Define a local stub so `implements` can resolve when the filter
		// fires. This mirrors what Composer's autoloader does in a live
		// site where DM is installed; the key signal is the call count.
		if ( ! interface_exists( $class_name, false ) ) {
			eval(
				'namespace DataMachine\\Engine\\AI\\Directives;'
				. ' interface DirectiveInterface {'
				. '   public static function get_outputs( string $provider_name, array $tools, ?string $step_id = null, array $payload = array() ): array;'
				. ' }'
			);
		}
	}
);

// ---- Simulate Intelligence's lazy registration -----------------------------
//
// This is the exact add_filter block from `intelligence.php` after the
// decoupling fix. If it is parsed / evaluated without loading the
// directive class file, the test validates step 1.

echo "\n== Step 1: register filter without loading directive file ==\n";

intelligence_assert(
	! class_exists( '\\Intelligence\\Directives\\SourcesDirective', false ),
	'SourcesDirective class is not loaded before filter registration'
);

add_filter(
	'datamachine_directives',
	function ( array $directives ): array {
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/directives/class-sources-directive.php';
		$directives[] = array(
			'class'    => \Intelligence\Directives\SourcesDirective::class,
			'priority' => 22,
			'modes'    => array( 'all' ),
		);
		return $directives;
	}
);

intelligence_assert(
	! class_exists( '\\Intelligence\\Directives\\SourcesDirective', false ),
	'SourcesDirective class is STILL not loaded after add_filter call'
);

intelligence_assert(
	0 === $GLOBALS['intelligence_dm_interface_autoload_calls'],
	'DirectiveInterface autoloader has not been hit yet (parse-time coupling removed)'
);

// ---- Step 2: fire the filter, verify lazy load --------------------------

echo "\n== Step 2: fire filter, expect class + interface to load ==\n";

$directives = apply_filters( 'datamachine_directives', array() );

intelligence_assert(
	class_exists( '\\Intelligence\\Directives\\SourcesDirective', false ),
	'SourcesDirective class is loaded after filter fires'
);

intelligence_assert(
	1 === $GLOBALS['intelligence_dm_interface_autoload_calls'],
	'DirectiveInterface autoloader ran exactly once, at filter-fire time'
);

intelligence_assert(
	is_array( $directives ) && 1 === count( $directives ),
	'Filter appended exactly one directive entry'
);

$entry = $directives[0] ?? array();

intelligence_assert(
	( $entry['class'] ?? '' ) === 'Intelligence\\Directives\\SourcesDirective',
	'Directive entry class points to SourcesDirective FQCN'
);

intelligence_assert(
	22 === ( $entry['priority'] ?? null ),
	'Directive entry priority preserved at 22'
);

intelligence_assert(
	array( 'all' ) === ( $entry['modes'] ?? null ),
	'Directive entry modes set to [all] (matches DM RequestBuilder key)'
);

// ---- Step 3: absent-DM get_outputs ---------------------------------------

echo "\n== Step 3: get_outputs returns [] when helper is absent ==\n";

// The helper `intelligence_generate_sources_content` is not defined in
// this test harness — mirrors a site where Intelligence bootstrap has
// not yet run the context/register.php include.
$outputs = \Intelligence\Directives\SourcesDirective::get_outputs(
	'openai',
	array(),
	null,
	array( 'agent_slug' => 'test-agent' )
);

intelligence_assert(
	array() === $outputs,
	'get_outputs returns empty array when intelligence_generate_sources_content is undefined'
);

// ---- Summary --------------------------------------------------------------

echo "\n";
if ( $failed > 0 ) {
	echo "\e[31m{$failed} assertion(s) failed, {$passed} passed.\e[0m\n";
	exit( 1 );
}
echo "\e[32mAll {$passed} assertions passed.\e[0m\n";
exit( 0 );
