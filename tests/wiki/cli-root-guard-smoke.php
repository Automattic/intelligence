<?php
/**
 * Smoke test for wiki CLI root placement guardrails.
 *
 * Run:
 *   php tests/wiki/cli-root-guard-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

if ( ! class_exists( 'WP_CLI' ) ) {
	class WP_CLI {
		public static array $logs    = array();
		public static array $success = array();

		public static function log( string $message ): void {
			self::$logs[] = $message;
		}

		public static function success( string $message ): void {
			self::$success[] = $message;
		}

		public static function error( string $message ): void {
			throw new RuntimeException( $message );
		}
	}
}

$GLOBALS['intelligence_cli_root_guard_roots'] = array(
	'acme' => array(
		'slug'          => 'acme',
		'display_title' => 'Acme',
		'type'          => 'domain',
		'description'   => 'Test root.',
	),
);

if ( function_exists( 'add_filter' ) ) {
	add_filter(
		'intelligence_wiki_roots',
		static function () {
			return $GLOBALS['intelligence_cli_root_guard_roots'];
		}
	);
} elseif ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook, $value ) {
		if ( 'intelligence_wiki_roots' === $hook ) {
			return $GLOBALS['intelligence_cli_root_guard_roots'];
		}

		return $value;
	}
}

if ( ! function_exists( 'sanitize_title' ) ) {
	function sanitize_title( string $title ): string {
		$title = strtolower( trim( $title ) );
		$title = preg_replace( '/[^a-z0-9]+/', '-', $title );
		return trim( (string) $title, '-' );
}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $value, int $flags = 0 ): string {
		return (string) json_encode( $value, $flags );
	}
}

/*
 * `personal` stands in for a top-level root that already holds published
 * articles from before the bundle registered any roots at all — it is
 * unregistered but populated. `ghost-root` stands in for a genuinely new,
 * empty, undeclared root that the guard must keep refusing.
 */
$GLOBALS['intelligence_cli_root_guard_existing_root_slugs'] = array( 'personal' );

if ( ! class_exists( 'wpdb' ) ) {
	class wpdb {
		public string $posts = 'wp_posts';

		/**
		 * Minimal `%s`-only stand-in for WordPress' real escaping/prepare.
		 *
		 * @param string $query Query with `%s` placeholders.
		 * @param mixed  ...$args Placeholder values.
		 */
		public function prepare( string $query, ...$args ): string {
			$i = 0;
			return (string) preg_replace_callback(
				'/%s/',
				static function () use ( $args, &$i ): string {
					$value = (string) ( $args[ $i++ ] ?? '' );
					return "'" . addslashes( $value ) . "'";
				},
				$query
			);
		}

		public function get_var( string $query ) {
			if ( ! preg_match( "/post_name = '([^']*)'/", $query, $matches ) ) {
				return null;
			}

			$slug = stripslashes( $matches[1] );
			return in_array( $slug, $GLOBALS['intelligence_cli_root_guard_existing_root_slugs'], true ) ? '1' : null;
		}
	}
}

$wpdb = new wpdb();

if ( ! class_exists( 'Intelligence_Wiki_Create_Ability' ) ) {
	class Intelligence_Wiki_Create_Ability {
		public static array $calls = array();

		public static function execute( array $input ): array {
			self::$calls[] = $input;
			return array(
				'success' => true,
				'message' => 'Created wiki article: ' . (string) ( $input['title'] ?? '' ),
				'article' => array(
					'id'   => 1,
					'path' => (string) ( $input['parent'] ?? sanitize_title( (string) ( $input['title'] ?? '' ) ) ),
				),
			);
		}
	}
}

if ( ! class_exists( 'Intelligence_Wiki_Upsert_Ability' ) ) {
	class Intelligence_Wiki_Upsert_Ability {
		public static array $calls = array();

		public static function execute( array $input ): array {
			self::$calls[] = $input;
			return array(
				'success' => true,
				'action'  => 'created',
				'message' => 'Created wiki article: ' . (string) ( $input['title'] ?? '' ),
				'article' => array(
					'id'   => 2,
					'path' => (string) ( $input['slug'] ?? $input['parent'] ?? sanitize_title( (string) ( $input['title'] ?? '' ) ) ),
				),
			);
		}
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/cli/class-intelligence-wiki-command.php';

function intelligence_cli_root_guard_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

function intelligence_cli_root_guard_rejects( callable $callback, string $contains ): void {
	try {
		$callback();
	} catch ( RuntimeException $e ) {
		intelligence_cli_root_guard_assert( false !== strpos( $e->getMessage(), $contains ), 'rejection explains unregistered root' );
		return;
	}

	intelligence_cli_root_guard_assert( false, 'command was expected to reject unregistered root' );
}

echo "=== cli-root-guard-smoke ===\n";

$command = new Intelligence_Wiki_Command();

intelligence_cli_root_guard_rejects(
	static fn () => $command->upsert( array( 'Loose Note' ), array( 'content' => 'Body' ) ),
	'unregistered top-level root'
);
intelligence_cli_root_guard_assert( array() === Intelligence_Wiki_Upsert_Ability::$calls, 'rejected upsert does not call ability' );

$command->upsert( array( 'Placed Note' ), array( 'content' => 'Body', 'parent' => 'acme/growth' ) );
intelligence_cli_root_guard_assert( 'acme/growth' === ( Intelligence_Wiki_Upsert_Ability::$calls[0]['parent'] ?? '' ), 'registered parent path is allowed' );

$command->upsert( array( 'Intentional Root' ), array( 'content' => 'Body', 'slug' => 'work/intentional-root', 'allow-unregistered-root' => true ) );
intelligence_cli_root_guard_assert( 'work/intentional-root' === ( Intelligence_Wiki_Upsert_Ability::$calls[1]['slug'] ?? '' ), 'explicit unregistered-root override is allowed' );

intelligence_cli_root_guard_rejects(
	static fn () => $command->create( array( 'Loose Create' ), array( 'content' => 'Body' ) ),
	'unregistered top-level root'
);
intelligence_cli_root_guard_assert( array() === Intelligence_Wiki_Create_Ability::$calls, 'rejected create does not call ability' );

$command->create( array( 'Placed Create' ), array( 'content' => 'Body', 'parent' => 'acme/growth' ) );
intelligence_cli_root_guard_assert( 'acme/growth' === ( Intelligence_Wiki_Create_Ability::$calls[0]['parent'] ?? '' ), 'registered create parent path is allowed' );

$method  = new ReflectionMethod( Intelligence_Wiki_Command::class, 'mutation_failure_message' );
$message = $method->invoke( null, array( 'message' => 'Storage observer failed.', 'outcome' => 'unknown', 'retry_safe' => false ), 'acme/growth' );
intelligence_cli_root_guard_assert( false !== strpos( $message, 'wiki read' ) && false !== strpos( $message, 'before retrying' ), 'unknown mutation guidance requires a read before retrying' );

// (a) An unregistered but already-populated top-level root (`personal` has
// existing wiki articles even though no bundle ever declared it) is a write
// destination, not a typo — the guard must allow it without --allow-unregistered-root.
$command->upsert( array( 'Populated Root Note' ), array( 'content' => 'Body', 'parent' => 'personal/projects/example-project' ) );
intelligence_cli_root_guard_assert(
	'personal/projects/example-project' === ( end( Intelligence_Wiki_Upsert_Ability::$calls )['parent'] ?? '' ),
	'unregistered but populated root parent path is allowed'
);

$command->create( array( 'Populated Root Create' ), array( 'content' => 'Body', 'parent' => 'personal/projects/example-project' ) );
intelligence_cli_root_guard_assert(
	'personal/projects/example-project' === ( end( Intelligence_Wiki_Create_Ability::$calls )['parent'] ?? '' ),
	'unregistered but populated root create parent path is allowed'
);

// (b) An unregistered and empty top-level root (`ghost-root` has never held
// a wiki article) is still refused — populated-root leniency must not become
// a blanket bypass for genuinely new, undeclared areas.
$upsert_calls_before = count( Intelligence_Wiki_Upsert_Ability::$calls );
intelligence_cli_root_guard_rejects(
	static fn () => $command->upsert( array( 'Empty Root Note' ), array( 'content' => 'Body', 'parent' => 'ghost-root/nested' ) ),
	'unregistered top-level root'
);
intelligence_cli_root_guard_assert(
	$upsert_calls_before === count( Intelligence_Wiki_Upsert_Ability::$calls ),
	'unregistered and empty root still rejects upsert without calling ability'
);

$create_calls_before = count( Intelligence_Wiki_Create_Ability::$calls );
intelligence_cli_root_guard_rejects(
	static fn () => $command->create( array( 'Empty Root Create' ), array( 'content' => 'Body', 'parent' => 'ghost-root/nested' ) ),
	'unregistered top-level root'
);
intelligence_cli_root_guard_assert(
	$create_calls_before === count( Intelligence_Wiki_Create_Ability::$calls ),
	'unregistered and empty root still rejects create without calling ability'
);

// (c) --allow-unregistered-root still bypasses the guard for a genuinely
// new, empty, undeclared root (the populated-root check does not replace it).
$command->create(
	array( 'Empty Root Override' ),
	array( 'content' => 'Body', 'parent' => 'ghost-root/nested', 'allow-unregistered-root' => true )
);
intelligence_cli_root_guard_assert(
	'ghost-root/nested' === ( end( Intelligence_Wiki_Create_Ability::$calls )['parent'] ?? '' ),
	'--allow-unregistered-root still bypasses the guard for an empty root'
);

echo "\nAll CLI root guard smoke tests passed.\n";
