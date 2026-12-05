<?php
/** Run with: php tests/search/remote-workflow-targets-smoke.php */
define( 'ABSPATH', __DIR__ . '/' );
$GLOBALS['target_cache'] = array();
$GLOBALS['target_servers'] = array(
	'alpha' => array( 'provider_owners' => array( 'slack' => array( 'label' => 'Slack' ), 'github' => array( 'label' => 'GitHub' ) ), 'providers' => array( 'linear' ) ),
	'beta'  => array( 'provider_owners' => array( 'linear' => array( 'label' => 'Linear' ) ) ),
	'gamma' => array( 'provider_owners' => array() ),
	'delta' => array(),
);
$GLOBALS['target_configured'] = array();
function get_transient( string $key ) { return $GLOBALS['target_cache'][ $key ] ?? false; }
function wp_json_encode( mixed $value ): string { return (string) json_encode( $value ); }
class Intelligence_Context_Client {
	public static function all_server_configs( string $agent = '' ): array {
		return array_map( static fn( array $config ): array => $config + array( 'load_provider_tool' => 'load-provider' ), $GLOBALS['target_servers'] );
	}
	public static function serves_provider_search( array $sc ): bool { return '' !== (string) ( $sc['load_provider_tool'] ?? '' ); }
}
class Intelligence_Sources {
	public static function configured( string $agent = '' ): array {
		return $GLOBALS['target_configured'];
	}
}
require_once __DIR__ . '/../../inc/search/class-intelligence-search-remote-workflow.php';
$method = new ReflectionMethod( Intelligence_Search_Remote_Workflow::class, 'targets' );
$merge = new ReflectionMethod( Intelligence_Search_Remote_Workflow::class, 'merge' );
$failures = 0;
$assert = static function ( bool $ok, string $name ) use ( &$failures ): void { echo ( $ok ? '  PASS ' : '  FAIL ' ) . $name . "\n"; $failures += $ok ? 0 : 1; };

$GLOBALS['target_cache']['intelligence_context_providers_'] = array( 'github' => array( 'label' => 'GitHub' ), 'linear' => array( 'label' => 'Linear' ) );
$plan = $method->invoke( null, array() );
$assert( array( 'alpha/slack', 'alpha/github', 'beta/linear', 'delta/github', 'delta/linear' ) === array_map( static fn( array $target ): string => $target['server'] . '/' . $target['provider'], $plan['targets'] ), 'provider owners take precedence and cached inventory is used only when unavailable' );

$plan = $method->invoke( null, array( 'providers' => array( 'github', 'linear' ) ) );
$assert( array( 'alpha/github', 'beta/linear' ) === array_map( static fn( array $target ): string => $target['server'] . '/' . $target['provider'], $plan['targets'] ) && 'inventory_empty' === ( $plan['stats']['gamma:inventory']['discovery']['status'] ?? '' ) && 'inventory_unavailable' === ( $plan['stats']['delta:inventory']['discovery']['status'] ?? '' ), 'explicit providers distinguish known empty inventory from unavailable inventory without fanout' );

$plan = $method->invoke( null, array( 'providers' => array( 'slack' ) ) );
$assert( array( 'alpha/slack' ) === array_map( static fn( array $target ): string => $target['server'] . '/' . $target['provider'], $plan['targets'] ) && 'not_applicable' === ( $plan['stats']['beta:status']['discovery']['status'] ?? '' ) && true === ( $plan['stats']['beta:status']['silent'] ?? false ) && true === ( $plan['stats']['delta:inventory']['silent'] ?? false ), 'a source-scoped search reports servers without the provider, and undiscovered servers once covered, as quiet out-of-scope notes' );

$plan = $method->invoke( null, array( 'providers' => array( 'jira' ) ) );
$assert( empty( $plan['targets'] ) && true === ( $plan['stats']['beta:status']['silent'] ?? false ) && empty( $plan['stats']['delta:inventory']['silent'] ) && 'inventory_unavailable' === ( $plan['stats']['delta:inventory']['discovery']['status'] ?? '' ), 'an uncovered requested provider keeps undiscovered inventory loud' );

$plan = $method->invoke( null, array( 'providers' => array( 'github' ), 'server_key' => 'gamma' ) );
$assert( empty( $plan['targets'] ) && 'inventory_empty' === ( $plan['stats']['gamma:inventory']['discovery']['status'] ?? '' ) && empty( $plan['stats']['gamma:inventory']['discovery']['override_used'] ), 'explicit server does not override known empty inventory' );

$plan = $method->invoke( null, array( 'providers' => array( 'github' ), 'server_key' => 'delta' ) );
$assert( array( 'delta/github' ) === array_map( static fn( array $target ): string => $target['server'] . '/' . $target['provider'], $plan['targets'] ) && true === ( $plan['stats']['delta:inventory']['discovery']['override_used'] ?? false ), 'explicit server remains a diagnostic override only when inventory is unavailable' );

$GLOBALS['target_cache']['intelligence_context_providers_'] = array( 'github', array( 'slug' => 'linear' ), 'slack' => array( 'label' => 'Slack' ) );
$plan = $method->invoke( null, array() );
$assert( array( 'alpha/slack', 'alpha/github', 'beta/linear', 'delta/github', 'delta/linear', 'delta/slack' ) === array_map( static fn( array $target ): string => $target['server'] . '/' . $target['provider'], $plan['targets'] ), 'list and metadata inventory shapes normalize to deterministic slugs' );

$GLOBALS['target_servers'] = array( 'alpha' => array() );
$GLOBALS['target_cache']['intelligence_context_providers_'] = array();
$GLOBALS['target_configured'] = array( 'slack' );
$plan = $method->invoke( null, array() );
$assert( array( 'alpha/slack' ) === array_map( static fn( array $target ): string => $target['server'] . '/' . $target['provider'], $plan['targets'] ) && true === ( $plan['stats']['alpha:discovery']['discovery']['fallback_used'] ?? false ), 'configured subscriptions backstop empty asynchronous broad inventory with typed stats' );

$GLOBALS['target_servers'] = array( 'alpha' => array( 'provider_owners' => array( 'slack' => array() ) ), 'delta' => array() );
$GLOBALS['target_configured'] = array();
$async  = $method->invoke( null, array() );
$inline = $method->invoke( null, array(), true );
$assert( 'No cached provider inventory is available for asynchronous broad search.' === ( $async['stats']['delta:status']['error'] ?? '' ) && array( 'alpha/slack', 'delta/' ) === array_map( static fn( array $target ): string => $target['server'] . '/' . $target['provider'], $inline['targets'] ) && ! isset( $inline['stats']['delta:status'] ), 'foreground discovery plans one server-wide target for a server with unknown inventory' );

$GLOBALS['target_servers'] = array(
	'alpha'  => array( 'provider_owners' => array( 'slack' => array() ) ),
	'direct' => array( 'load_provider_tool' => '', 'provider_owners' => array( 'blog' => array() ) ),
	'bare'   => array( 'load_provider_tool' => '' ),
);
$broad  = $method->invoke( null, array(), true );
$scoped = $method->invoke( null, array( 'providers' => array( 'blog' ) ), true );
$assert( array( 'alpha/slack' ) === array_map( static fn( array $target ): string => $target['server'] . '/' . $target['provider'], $broad['targets'] ) && true === ( $broad['stats']['bare:status']['silent'] ?? false ) && empty( $scoped['targets'] ) && empty( $scoped['stats']['direct:status']['silent'] ) && array( 'blog' ) === ( $scoped['stats']['direct:status']['discovery']['requested_providers'] ?? null ), 'a server without a load-provider tool gets no search lane, and reports a gap only for a provider it owns' );

$merged = $merge->invoke( null, array( array( 'id' => 'local' ), array( 'id' => 'duplicate' ) ), array( 'wiki' => array( 'count' => 2 ) ), array( array( 'id' => 'duplicate' ), array( 'id' => 'remote' ) ), array( 'slack' => array( 'count' => 2, 'error' => '' ) ) );
$assert( array( 'local', 'duplicate', 'remote' ) === array_column( $merged['results'], 'id' ) && 2 === ( $merged['stats']['wiki']['count'] ?? 0 ) && 2 === ( $merged['stats']['slack']['count'] ?? 0 ), 'terminal workflow merges frozen local evidence and provider output without duplicates' );

$stalled = Intelligence_Search_Remote_Workflow::with_drain_diagnostic( array( 'status' => 'running' ), array( 'terminal' => false, 'drain' => array( 'diagnostic' => array( 'code' => 'scoped_drain_claim_failed', 'message' => 'Action Scheduler could not claim workflow actions.', 'actionable' => true ) ) ) );
$quiet = Intelligence_Search_Remote_Workflow::with_drain_diagnostic( array( 'status' => 'running' ), array( 'terminal' => false, 'drain' => array( 'diagnostic' => array( 'code' => 'budget', 'message' => 'Time budget reached.', 'actionable' => false ) ) ) );
$legacy = Intelligence_Search_Remote_Workflow::with_drain_diagnostic( array( 'status' => 'running' ), array( 'terminal' => false ) );
$assert( true === ( $stalled['stalled'] ?? false ) && 'scoped_drain_claim_failed' === ( $stalled['diagnostic']['code'] ?? '' ) && ! isset( $quiet['stalled'] ) && ! isset( $legacy['stalled'] ), 'only an actionable drain diagnostic marks a running operation stalled, and older responses are unchanged' );

echo "Remote workflow target inventory: " . ( 12 - $failures ) . " passed, {$failures} failed\n";
exit( $failures ? 1 : 0 );
