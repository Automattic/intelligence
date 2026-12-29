<?php
/**
 * Smoke test for Intelligence_Wiki_Ability_Base.
 *
 * Validates the scaffolding the base class owns on behalf of every
 * per-verb subclass:
 *
 *   - register() calls wp_register_ability() with the right slug,
 *     schemas, annotations, execute_callback, permission_callback,
 *     and meta.
 *   - register_tool() registers the tool on datamachine_tools with
 *     the correct slug + ability linkage.
 *   - get_tool_definition() builds the pipeline/chat tool def from
 *     the subclass's config, including the optional `required` key.
 *   - handle_tool_call() forwards to execute() and wraps the result.
 *   - A subclass with `capability=delete_pages` gets a permission
 *     callback gated on that capability (proving the override works).
 *
 *   php tests/abilities/wiki-ability-base-smoke.php
 *
 * @package Intelligence\Tests
 * @since   0.9.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

// ---------------------------------------------------------------------
// WP stubs — minimal surface the base touches.
// ---------------------------------------------------------------------
if ( ! function_exists( '__' ) ) {
	function __( $text, $_domain = 'default' ) { return $text; }
}
if ( ! function_exists( 'current_user_can' ) ) {
	// Simulates capability-gated permissions: the test sets which caps
	// the "current user" has via $GLOBALS['__caps'].
	function current_user_can( string $cap ): bool {
		return in_array( $cap, $GLOBALS['__caps'] ?? array(), true );
	}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( string $hook, callable $cb, int $_prio = 10, int $_args = 1 ): bool {
		$GLOBALS['__filters'][ $hook ][] = $cb;
		return true;
	}
}
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook, $value ) {
		foreach ( $GLOBALS['__filters'][ $hook ] ?? array() as $cb ) {
			$value = $cb( $value );
		}
		return $value;
	}
}
if ( ! function_exists( 'add_action' ) ) {
	function add_action( string $hook, callable $cb, int $_prio = 10 ): bool {
		$GLOBALS['__actions'][ $hook ][] = $cb;
		return true;
	}
}
if ( ! function_exists( 'doing_action' ) ) {
	function doing_action( string $hook ): bool {
		return ( $GLOBALS['__doing_action'] ?? '' ) === $hook;
	}
}
if ( ! function_exists( 'did_action' ) ) {
	function did_action( string $hook ): int {
		return (int) ( $GLOBALS['__did_action'][ $hook ] ?? 0 );
	}
}
// wp_register_ability — records the registration so the test can assert
// on the exact shape passed in.
$intel_using_stubbed_abilities_api = false;
if ( ! function_exists( 'wp_register_ability' ) ) {
	$intel_using_stubbed_abilities_api = true;
	function wp_register_ability( string $slug, array $config ): void {
		if ( ! doing_action( 'wp_abilities_api_init' ) ) {
			throw new RuntimeException( 'Core only permits public registration during wp_abilities_api_init.' );
		}
		$GLOBALS['__registered'][ $slug ] = $config;
	}

	final class WP_Abilities_Registry {
		public static function get_instance(): self {
			return new self();
		}

		public function is_registered( string $slug ): bool {
			return isset( $GLOBALS['__registered'][ $slug ] );
		}

		public function register( string $slug, array $config ): void {
			$GLOBALS['__registered'][ $slug ] = $config;
		}
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-ability-base.php';

$intel_has_real_abilities_api = ! $intel_using_stubbed_abilities_api;

// ---------------------------------------------------------------------
// Two subclasses: one with defaults, one overriding capability.
// ---------------------------------------------------------------------
class TestTreeVerb extends Intelligence_Wiki_Ability_Base {
	public const NAME      = 'test/tree';
	public const TOOL_NAME = 'test_tree';

	protected static function config(): array {
		return array(
			'label'         => 'Test Tree',
			'description'   => 'Tree verb description.',
			'input_schema'  => array( 'type' => 'object', 'properties' => array() ),
			'output_schema' => array( 'type' => 'object', 'properties' => array( 'success' => array( 'type' => 'boolean' ) ) ),
			'annotations'   => array( 'readonly' => true, 'destructive' => false, 'idempotent' => true ),
			'tool'          => array(
				'description' => 'Tree tool desc.',
				'parameters'  => array( 'foo' => array( 'type' => 'string' ) ),
				// No `required` — base must omit the key from the definition.
			),
		);
	}

	public static function execute( array $input ): array {
		return array( 'success' => true, 'echo' => $input );
	}
}

class TestDeleteVerb extends Intelligence_Wiki_Ability_Base {
	public const NAME      = 'test/delete';
	public const TOOL_NAME = 'test_delete';

	protected static function config(): array {
		return array(
			'label'         => 'Test Delete',
			'description'   => 'Delete verb description.',
			'capability'    => 'delete_pages',
			'input_schema'  => array(
				'type'       => 'object',
				'required'   => array( 'slug' ),
				'properties' => array( 'slug' => array( 'type' => 'string' ) ),
			),
			'output_schema' => array( 'type' => 'object', 'properties' => array( 'success' => array( 'type' => 'boolean' ) ) ),
			'annotations'   => array( 'readonly' => false, 'destructive' => true, 'idempotent' => false ),
			'tool'          => array(
				'description' => 'Delete tool desc.',
				'parameters'  => array( 'slug' => array( 'type' => 'string' ) ),
				'required'    => array( 'slug' ),
			),
		);
	}

	public static function execute( array $input ): array {
		return array( 'success' => true, 'deleted' => $input['slug'] ?? '' );
	}
}

function intel_assert( bool $cond, string $message ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

function intel_registered_ability_config( string $slug ): ?array {
	if ( isset( $GLOBALS['__registered'][ $slug ] ) ) {
		return $GLOBALS['__registered'][ $slug ];
	}

	if ( ! function_exists( 'wp_get_ability' ) || ! wp_has_ability( $slug ) ) {
		return null;
	}

	$ability = wp_get_ability( $slug );
	if ( ! $ability instanceof WP_Ability ) {
		return null;
	}

	$read_protected = static function ( WP_Ability $ability, string $property ) {
		$reflection = new ReflectionProperty( $ability, $property );
		$reflection->setAccessible( true );
		return $reflection->getValue( $ability );
	};

	return array(
		'label'               => $ability->get_label(),
		'description'         => $ability->get_description(),
		'category'            => $ability->get_category(),
		'input_schema'        => $ability->get_input_schema(),
		'output_schema'       => $ability->get_output_schema(),
		'execute_callback'    => $read_protected( $ability, 'execute_callback' ),
		'permission_callback' => $read_protected( $ability, 'permission_callback' ),
		'meta'                => $ability->get_meta(),
		'ability'             => $ability,
	);
}

function intel_set_current_caps( array $caps ): void {
	$GLOBALS['__caps'] = $caps;

	static $cap_filter_added = false;
	if ( ! $cap_filter_added && function_exists( 'add_filter' ) ) {
		add_filter(
			'user_has_cap',
			static function ( array $allcaps, array $requested_caps ): array {
				$allowed_caps = $GLOBALS['__caps'] ?? array();
				foreach ( $requested_caps as $cap ) {
					$allcaps[ $cap ] = in_array( $cap, $allowed_caps, true );
				}
				return $allcaps;
			},
			1000,
			2
		);
		$cap_filter_added = true;
	}
}

function intel_check_permission( array $registered ): bool {
	if ( isset( $registered['ability'] ) && $registered['ability'] instanceof WP_Ability ) {
		return true === $registered['ability']->check_permissions();
	}

	return true === call_user_func( $registered['permission_callback'] );
}

function intel_ensure_wiki_ability_category(): void {
	if ( ! function_exists( 'wp_register_ability_category' ) || ! function_exists( 'wp_has_ability_category' ) ) {
		return;
	}

	$register_category = static function ( $_registry = null ): void {
		unset( $_registry );

		if ( wp_has_ability_category( 'intelligence-wiki' ) ) {
			return;
		}

		wp_register_ability_category(
			'intelligence-wiki',
			array(
				'label'       => 'Intelligence - Wiki',
				'description' => 'Wiki article CRUD, search, and hierarchy operations.',
			)
		);
	};

	add_action( 'wp_abilities_api_categories_init', $register_category );

	if ( class_exists( 'WP_Ability_Categories_Registry' ) ) {
		WP_Ability_Categories_Registry::get_instance();
	}

	if ( ! wp_has_ability_category( 'intelligence-wiki' ) ) {
		do_action( 'wp_abilities_api_categories_init' );
	}
}

// ---------------------------------------------------------------------
echo "=== wiki-ability-base-smoke ===\n";

$GLOBALS['__filters']      = array();
$GLOBALS['__actions']      = array();
$GLOBALS['__registered']   = array();
$GLOBALS['__caps']         = array();
$GLOBALS['__did_action']   = array();
$GLOBALS['__doing_action'] = 'wp_abilities_api_init';

// -------------------------------------------------------------------------
echo "\n[1] register() → wp_register_ability called with correct shape\n";
if ( $intel_has_real_abilities_api ) {
	intel_ensure_wiki_ability_category();
}
TestTreeVerb::register();
if ( $intel_has_real_abilities_api ) {
	TestDeleteVerb::register();
}
if ( $intel_has_real_abilities_api && ! did_action( 'wp_abilities_api_init' ) ) {
	do_action( 'wp_abilities_api_init' );
}

$registered = intel_registered_ability_config( 'test/tree' );
intel_assert( is_array( $registered ), 'ability was registered' );
intel_assert( 'Test Tree' === $registered['label'], 'label carried' );
intel_assert( 'Tree verb description.' === $registered['description'], 'description carried' );
intel_assert( 'intelligence-wiki' === $registered['category'], 'default category applied' );
intel_assert( array( 'type' => 'object', 'properties' => array() ) === $registered['input_schema'], 'input_schema carried' );
intel_assert( is_callable( $registered['execute_callback'] ), 'execute_callback is callable' );
intel_assert( is_callable( $registered['permission_callback'] ), 'permission_callback is callable' );
intel_assert( true === $registered['meta']['show_in_rest'], 'show_in_rest=true' );
intel_assert( true === $registered['meta']['mcp']['public'], 'mcp.public=true' );
intel_assert( true === $registered['meta']['annotations']['readonly'], 'annotations carried' );
intel_assert( false === $registered['meta']['annotations']['destructive'], 'annotations carried (destructive)' );
$callback_result = call_user_func( $registered['execute_callback'], array( 'q' => 'callback' ) );
intel_assert( 'callback' === $callback_result['echo']['q'], 'registered callback executes the subclass' );

if ( $intel_has_real_abilities_api ) {
	// Exercise WP_Ability itself so its input, permission, callback, and output
	// validation path is covered rather than merely inspecting registration data.
	intel_set_current_caps( array( 'edit_pages' ) );
	$executed = $registered['ability']->execute( array() );
	intel_assert( is_array( $executed ) && true === $executed['success'], 'registered WP_Ability executes its callback' );
	$invalid = $registered['ability']->execute( 'not-an-object' );
	intel_assert( is_wp_error( $invalid ), 'registered WP_Ability rejects invalid input through schema validation' );
}

// -------------------------------------------------------------------------
echo "\n[2] Default capability is edit_pages\n";
intel_set_current_caps( array() );
intel_assert( false === intel_check_permission( $registered ), 'no caps → denied' );
intel_set_current_caps( array( 'edit_pages' ) );
intel_assert( true === intel_check_permission( $registered ), 'edit_pages → allowed' );

// -------------------------------------------------------------------------
echo "\n[3] Subclass overriding capability → delete_pages gate\n";
$del = intel_registered_ability_config( 'test/delete' );
if ( null === $del ) {
	TestDeleteVerb::register();
	$del = intel_registered_ability_config( 'test/delete' );
}
intel_assert( is_array( $del ), 'delete ability was registered' );
intel_assert( array( 'success', 'outcome', 'retry_safe' ) === $del['output_schema']['required'], 'mutation schema requires the durable outcome contract' );
$delete_result = call_user_func( $del['execute_callback'], array() );
intel_assert( true === $delete_result['success'] && 'committed' === $delete_result['outcome'] && true === $delete_result['retry_safe'], 'mutation callback normalizes committed outcomes' );
intel_set_current_caps( array( 'edit_pages' ) );
intel_assert( false === intel_check_permission( $del ), 'edit_pages alone → denied for delete' );
intel_set_current_caps( array( 'delete_pages' ) );
intel_assert( true === intel_check_permission( $del ), 'delete_pages → allowed' );

// -------------------------------------------------------------------------
echo "\n[4] register_tool() → datamachine_tools filter adds the tool\n";
$GLOBALS['__filters'] = array();
TestTreeVerb::register_tool();

$tools = apply_filters( 'datamachine_tools', array() );
intel_assert( isset( $tools['test_tree'] ), 'tool registered under TOOL_NAME' );
intel_assert( 'test/tree' === $tools['test_tree']['ability'], 'ability linkage carried' );
intel_assert( array( 'pipeline', 'chat' ) === $tools['test_tree']['modes'], 'modes are pipeline + chat' );
intel_assert( array( TestTreeVerb::class, 'get_tool_definition' ) === $tools['test_tree']['_callable'], '_callable bound to subclass' );

// -------------------------------------------------------------------------
echo "\n[5] get_tool_definition() → shape + optional `required`\n";
$def_tree = TestTreeVerb::get_tool_definition();
intel_assert( TestTreeVerb::class === $def_tree['class'], 'class bound to subclass' );
intel_assert( 'handle_tool_call' === $def_tree['method'], 'method is handle_tool_call' );
intel_assert( 'Tree tool desc.' === $def_tree['description'], 'description carried' );
intel_assert( isset( $def_tree['parameters']['properties']['foo'] ), 'parameters carried as a JSON Schema object' );
intel_assert( 'object' === $def_tree['parameters']['type'] && array() === $def_tree['parameters']['required'], 'nothing required when not provided' );
intel_assert( 'repeatable' === ( $def_tree['runtime']['duplicate_policy'] ?? '' ), 'read-only tools are repeatable for duplicate detection' );

$def_del = TestDeleteVerb::get_tool_definition();
intel_assert( array( 'slug' ) === $def_del['parameters']['required'], 'required carried when provided' );
intel_assert( ! isset( $def_del['runtime']['duplicate_policy'] ), 'write tools do not become repeatable by default' );

// -------------------------------------------------------------------------
echo "\n[6] handle_tool_call() → forwards to execute(), wraps result\n";
$wrapped = TestTreeVerb::handle_tool_call( array( 'q' => 'hello' ) );
intel_assert( true === $wrapped['success'], 'success=true' );
intel_assert( 'test_tree' === $wrapped['tool_name'], 'tool_name carried' );
intel_assert( is_array( $wrapped['data'] ), 'data is array' );
intel_assert( 'hello' === ( $wrapped['data']['echo']['q'] ?? null ), 'execute() called with input' );

// -------------------------------------------------------------------------
echo "\n[7] Hook timing: register() defers when outside wp_abilities_api_init\n";

if ( $intel_has_real_abilities_api ) {
	echo "  [SKIP] defer timing covered by standalone harness; real WP action state is already fixed\n";
	echo "\nAll wiki-ability-base smoke tests passed.\n";
	return;
}

$GLOBALS['__registered']   = array();
$GLOBALS['__actions']      = array();
$GLOBALS['__doing_action'] = '';  // we are NOT inside the init action
$GLOBALS['__did_action']   = array();

TestTreeVerb::register();
intel_assert( ! isset( $GLOBALS['__registered']['test/tree'] ), 'register deferred — not called yet' );
intel_assert( isset( $GLOBALS['__actions']['wp_abilities_api_init'] ), 'add_action called for wp_abilities_api_init' );

// Fire the deferred callback within the registration action.
$GLOBALS['__doing_action'] = 'wp_abilities_api_init';
$GLOBALS['__did_action']['wp_abilities_api_init'] = 1;
foreach ( $GLOBALS['__actions']['wp_abilities_api_init'] as $cb ) {
	$cb();
}
intel_assert( isset( $GLOBALS['__registered']['test/tree'] ), 'deferred callback ran → ability registered' );

$GLOBALS['__doing_action'] = '';
TestDeleteVerb::register();
intel_assert( isset( $GLOBALS['__registered']['test/delete'] ), 'late-loaded ability registers after the public hook closes' );

echo "\nAll wiki-ability-base smoke tests passed.\n";
