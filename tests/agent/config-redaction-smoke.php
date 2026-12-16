<?php
/**
 * Smoke: Intelligence config responses redact context-server credentials.
 *
 * Refs BET-167.
 *
 * - Config read responses redact header, env, argument, proxy, and URL
 *   credentials while keeping names, commands, and reference keys.
 * - The update-config chat/pipeline tool result only carries server labels.
 * - The update-config ability response is redacted.
 * - Saving a redacted config back keeps the stored credentials.
 * - Diagnostics scrubbing removes configured credential values.
 *
 *   php tests/agent/config-redaction-smoke.php
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Core\Database\Agents {
	class Agents {
		public static array $rows = array();

		public function get_by_slug( $slug ) {
			foreach ( self::$rows as $row ) {
				if ( $row['agent_slug'] === $slug ) {
					return $row;
				}
			}
			return null;
		}
		public function get_agent( $agent_id ) {
			return self::$rows[ $agent_id ] ?? null;
		}
		public function get_all() {
			return array_values( self::$rows );
		}
		public function update_agent( $agent_id, $data ) {
			self::$rows[ $agent_id ] = array_merge( self::$rows[ $agent_id ], $data );
			return true;
		}
	}
}

namespace {
	if ( ! defined( 'ABSPATH' ) ) {
		define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
	}
	define( 'DATAMACHINE_VERSION', 'test' );

	class WP_Error {
		public function __construct( private string $code = '', private string $message = '' ) {}
		public function get_error_message(): string {
			return $this->message;
		}
	}

	function add_filter( ...$args ) {
		unset( $args );
	}
	function add_action( ...$args ) {
		unset( $args );
	}
	function apply_filters( $hook, $value ) {
		unset( $hook );
		return $value;
	}
	function do_action( ...$args ) {
		unset( $args );
	}
	function sanitize_key( $key ) {
		return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $key ) );
	}
	function sanitize_text_field( $value ) {
		return trim( preg_replace( '/[\r\n\t ]+/', ' ', strip_tags( (string) $value ) ) );
	}
	function current_user_can( $cap ) {
		return 'manage_options' === $cap;
	}
	function get_option( $key, $default_value = false ) {
		unset( $key );
		return $default_value;
	}
	function wp_get_current_user() {
		return (object) array(
			'display_name' => 'Admin',
			'user_login'   => 'admin',
		);
	}

	$root = dirname( __DIR__, 2 );
	require_once $root . '/inc/class-intelligence-runtime-capabilities.php';
	require_once $root . '/inc/class-intelligence-config-values.php';
	require_once $root . '/inc/class-intelligence-config.php';
	require_once $root . '/inc/abilities/class-update-config-ability.php';

	$failures = 0;
	function intel_redact_assert( bool $condition, string $message ): void {
		global $failures;
		echo ( $condition ? '  [PASS] ' : '  [FAIL] ' ) . $message . "\n";
		if ( ! $condition ) {
			++$failures;
		}
	}

	echo "=== config-redaction-smoke ===\n";

	$secrets = array( 'hdr-cobalt-7731', 'env-cobalt-8842', 'arg-cobalt-9953', 'next-cobalt-1064', 'proxypass-cobalt', 'query-cobalt-2175' );
	$servers = array(
		'corp' => array(
			'server_label'  => 'Corp',
			'command'       => 'npx',
			'args'          => array( 'corp-mcp', '--token=arg-cobalt-9953', '--api-key', 'next-cobalt-1064', '--verbose' ),
			'url'           => 'https://mcp.example.test/mcp?access_token=query-cobalt-2175&team=core',
			'auth_provider' => 'corp_oauth',
			'headers'       => array(
				'Authorization' => 'Bearer hdr-cobalt-7731',
				'X-Team'        => 'core',
			),
			'env'           => array( 'JWT_TOKEN' => 'env-cobalt-8842' ),
			'proxy'         => array( 'HTTPS_PROXY' => 'http://user:proxypass-cobalt@proxy.internal:3128' ),
		),
	);

	\DataMachine\Core\Database\Agents\Agents::$rows = array(
		1 => array(
			'agent_id'     => 1,
			'agent_slug'   => 'house',
			'owner_id'     => 1,
			'site_scope'   => null,
			'agent_config' => array(
				'intelligence_kit' => true,
				'intelligence'     => array(
					'team'            => 'Core',
					'context_servers' => $servers,
				),
			),
		),
	);

	$exposed = static function ( $data ) use ( $secrets ): array {
		$encoded = (string) json_encode( $data, JSON_UNESCAPED_SLASHES );
		return array_values( array_filter( $secrets, static fn( string $secret ): bool => str_contains( $encoded, $secret ) ) );
	};

	$has_redaction = class_exists( 'Intelligence_Config_Redaction' );
	intel_redact_assert( $has_redaction, 'redaction helper is available' );

	$stored = Intelligence_Config::get( 'house' );

	if ( $has_redaction ) {
		$redacted = Intelligence_Config_Redaction::redact( $stored );
		intel_redact_assert( array() === $exposed( $redacted ), 'config read response carries no credential values' );
		$corp = $redacted['context_servers']['corp'];
		intel_redact_assert( 'npx' === $corp['command'] && 'corp-mcp' === $corp['args'][0] && '--verbose' === $corp['args'][4], 'commands and plain arguments are kept' );
		intel_redact_assert( 'core' === $corp['headers']['X-Team'] && 'corp_oauth' === $corp['auth_provider'], 'non-credential headers and reference keys are kept' );
		intel_redact_assert( str_contains( $corp['url'], 'mcp.example.test' ) && str_contains( $corp['url'], 'team=core' ), 'URL host and plain query parameters are kept' );
		intel_redact_assert( 'Core' === $redacted['team'], 'plain config values are kept' );

		// Round trip: saving the redacted response keeps stored credentials.
		$saved = Intelligence_UpdateConfigAbility::execute(
			array(
				'agent_slug'      => 'house',
				'context_servers' => $redacted['context_servers'],
			)
		);
		$after = Intelligence_Config::get( 'house' );
		intel_redact_assert( true === ( $saved['success'] ?? null ), 'redacted config saves successfully' );
		intel_redact_assert( $servers['corp']['headers'] === $after['context_servers']['corp']['headers'], 'saved headers keep stored credentials' );
		intel_redact_assert( $servers['corp']['env'] === $after['context_servers']['corp']['env'], 'saved env keeps stored credentials' );
		intel_redact_assert( $servers['corp']['args'] === $after['context_servers']['corp']['args'], 'saved arguments keep stored credentials' );
		intel_redact_assert( ! str_contains( (string) json_encode( $after ), Intelligence_Config_Redaction::PLACEHOLDER ), 'no placeholder is persisted' );
		intel_redact_assert( $servers['corp'] === $after['context_servers']['corp'], 'saved server config matches the stored config, URL and proxy included' );

		// New credentials replace stored ones.
		$changed                                     = $redacted['context_servers'];
		$changed['corp']['headers']['Authorization'] = 'Bearer rotated-value';
		Intelligence_UpdateConfigAbility::execute(
			array(
				'agent_slug'      => 'house',
				'context_servers' => $changed,
			)
		);
		$after = Intelligence_Config::get( 'house' );
		intel_redact_assert( 'Bearer rotated-value' === $after['context_servers']['corp']['headers']['Authorization'], 'a new credential value replaces the stored one' );
		Intelligence_Config::update( array( 'context_servers' => $servers ), 'house' );

		// Diagnostics scrubbing.
		$diagnostic = array( 'errors' => array( 'connect failed: 401 for Bearer hdr-cobalt-7731 via http://user:proxypass-cobalt@proxy.internal:3128' ) );
		$scrubbed   = Intelligence_Config_Redaction::scrub( $diagnostic, Intelligence_Config_Redaction::secret_values( $servers ) );
		intel_redact_assert( array() === $exposed( $scrubbed ), 'diagnostics are scrubbed of configured credentials' );
	}

	// Ability response and chat/pipeline tool result.
	$result = Intelligence_UpdateConfigAbility::execute(
		array(
			'agent_slug' => 'house',
			'team'       => 'Platform',
		)
	);
	intel_redact_assert( array() === $exposed( $result ), 'update-config ability response carries no credential values' );

	$tool = Intelligence_UpdateConfigAbility::handle_tool_call(
		array(
			'agent_slug' => 'house',
			'team'       => 'Platform',
		)
	);
	intel_redact_assert( array() === $exposed( $tool ), 'update-config tool result carries no credential values' );
	intel_redact_assert( array( 'server_label' => 'Corp' ) === ( $tool['config']['context_servers']['corp'] ?? null ), 'tool result reduces servers to their labels' );

	// Stored credentials are untouched by redacted responses.
	$after = Intelligence_Config::get( 'house' );
	intel_redact_assert( $servers['corp'] === $after['context_servers']['corp'], 'stored server config is unchanged' );

	if ( $failures > 0 ) {
		echo "FAILED: {$failures} check(s)\n";
		exit( 1 );
	}

	echo "config-redaction-smoke: all checks passed\n";
}
