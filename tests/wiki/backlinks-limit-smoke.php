<?php
/**
 * Smoke tests for bounded wiki backlink rendering.
 *
 * Runs via:
 *
 *   php tests/wiki/backlinks-limit-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

class WP_Post {
	public int $ID;
	public string $post_type;

	public function __construct( int $id, string $post_type ) {
		$this->ID        = $id;
		$this->post_type = $post_type;
	}
}

function __( $text, $_domain = 'default' ) {
	return $text;
}

function _n( $single, $plural, $number, $_domain = 'default' ) {
	return 1 === (int) $number ? $single : $plural;
}

function esc_html( $text ): string {
	return htmlspecialchars( (string) $text, ENT_QUOTES, 'UTF-8' );
}

function esc_html__( $text, $_domain = 'default' ): string {
	return esc_html( $text );
}

function esc_url( $url ): string {
	return (string) $url;
}

function get_post() {
	return $GLOBALS['intel_current_post'] ?? null;
}

function intel_assert( bool $condition, string $message ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

class Intelligence_Ability_Invoker {
	public static array $last_input = array();

	public static function invoke( string $slug, array $input = array() ): array {
		self::$last_input = array(
			'slug'  => $slug,
			'input' => $input,
		);

		$backlinks = array();
		for ( $i = 1; $i <= 20; ++$i ) {
			$backlinks[] = array(
				'source_id'  => $i,
				'title'      => 'Source ' . $i,
				'permalink'  => 'https://example.test/wiki/source-' . $i . '/',
				'link_count' => $i,
			);
		}

		return array(
			'ok'     => true,
			'result' => array(
				'success'        => true,
				'backlink_count' => count( $backlinks ),
				'backlinks'      => $backlinks,
			),
			'error'  => '',
			'reason' => '',
		);
	}
}

// Full Data Machine profile: these paths exercise Data Machine delegation.
if ( ! defined( 'DATAMACHINE_VERSION' ) ) {
	define( 'DATAMACHINE_VERSION', 'test' );
}
// Render as an editor: the wiki read policy is exercised in tests/access.
if ( ! function_exists( 'current_user_can' ) ) {
	function current_user_can( $capability ): bool {
		return 'edit_pages' === $capability;
	}
}

require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-public-read-policy.php';
require_once dirname( __DIR__, 2 ) . '/inc/class-intelligence-runtime-capabilities.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-template.php';

echo "Wiki backlinks limit smoke\n";

$GLOBALS['intel_current_post'] = new WP_Post( 123, 'wiki' );
$html                          = Intelligence_Wiki_Template::render_backlinks();

intel_assert( 'datamachine/get-backlinks' === Intelligence_Ability_Invoker::$last_input['slug'], 'backlinks render calls Data Machine backlinks ability' );
intel_assert( 123 === Intelligence_Ability_Invoker::$last_input['input']['post_id'], 'backlinks render passes current post ID' );
intel_assert( 'wiki' === Intelligence_Ability_Invoker::$last_input['input']['post_type'], 'backlinks render scopes Data Machine request to wiki posts' );
intel_assert( 12 === Intelligence_Ability_Invoker::$last_input['input']['limit'], 'backlinks render requests bounded ability results' );
intel_assert( 12 === substr_count( $html, '<li>' ), 'backlinks render only displays the capped row count' );
intel_assert( str_contains( $html, 'Source 12' ), 'backlinks render includes the final capped row' );
intel_assert( ! str_contains( $html, 'Source 13' ), 'backlinks render omits rows beyond the cap' );

$GLOBALS['intel_current_post'] = new WP_Post( 456, 'post' );
intel_assert( '' === Intelligence_Wiki_Template::render_backlinks(), 'backlinks render ignores non-wiki posts' );

echo "Wiki backlinks limit smoke passed.\n";
