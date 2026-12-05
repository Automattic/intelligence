<?php
/**
 * Smoke tests for bounded text rendering of canonical federated diagnostics.
 *
 * Run: php tests/cli/search-partial-federation-diagnostics-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

class WP_CLI {
	public static array $lines = array();

	public static function log( $message = '' ): void {
		self::$lines[] = (string) $message;
	}
}

class Intelligence_Source_Inventory {}

class Intelligence_Sources {
	public static function configured_subscriptions( string $agent_slug = '' ): array {
		return array(
			array( 'provider' => 'slack', 'type' => 'channel', 'target' => 'alpha' ),
			array( 'provider' => 'slack', 'type' => 'channel', 'target' => 'beta' ),
			array( 'provider' => 'slack', 'type' => 'channel', 'target' => 'gamma' ),
			array( 'provider' => 'slack', 'type' => 'channel', 'target' => 'delta' ),
		);
	}
}

require_once __DIR__ . '/../../inc/class-intelligence-provider-diagnostics.php';
require_once __DIR__ . '/../../inc/search/class-intelligence-search.php';
require_once __DIR__ . '/../../inc/cli/class-intelligence-command.php';

$assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		echo "[FAIL] {$message}\n";
		exit( 1 );
	}
	echo "[PASS] {$message}\n";
};

$render = static function ( array $providers, array $diagnostics, array $dispositions = array() ): string {
	WP_CLI::$lines = array();
	$method        = new ReflectionMethod( Intelligence_Command::class, 'print_search_footer' );
	$method->invoke( null, $providers, $diagnostics, array(), array(), false, '', $dispositions );
	return implode( "\n", WP_CLI::$lines );
};

$full = $render(
	array(
		array( 'provider' => 'wiki', 'outcome' => 'searched', 'status' => 'available' ),
		array( 'provider' => 'slack', 'outcome' => 'searched_zero', 'status' => 'available' ),
	),
	array()
);
$assert( str_contains( $full, 'complete: 1 searched · 1 searched-zero' ), 'full success identifies searched and searched-zero providers' );

$partial_providers = array(
	array( 'provider' => 'wiki', 'outcome' => 'searched', 'status' => 'available' ),
	array( 'provider' => 'provider-a', 'outcome' => 'searched_zero', 'status' => 'available' ),
	array( 'provider' => 'provider-b', 'outcome' => 'failed', 'status' => 'not_exposed' ),
	array( 'provider' => 'provider-c', 'outcome' => 'failed', 'status' => 'authentication_required' ),
	array( 'provider' => 'provider-d', 'outcome' => 'failed', 'status' => 'unreachable' ),
	array( 'provider' => 'provider-e', 'outcome' => 'timed_out', 'status' => 'timed_out' ),
);
$partial_diagnostics = array(
	array( 'code' => 'provider_unavailable', 'provider' => 'provider-b', 'next_commands' => array( 'wp intelligence sources doctor --tools' ) ),
	array( 'code' => 'provider_authentication_required', 'provider' => 'provider-c', 'next_commands' => array( 'wp intelligence auth reconnect provider-c' ) ),
	array( 'code' => 'provider_transport_unavailable', 'provider' => 'provider-d', 'next_commands' => array( 'wp intelligence sources doctor --server=remote' ) ),
	array( 'code' => 'server_timeout', 'provider' => 'provider-e', 'next_commands' => array( 'wp intelligence search "query" --in=provider-e' ) ),
);
$partial = $render( $partial_providers, $partial_diagnostics );
$assert( str_contains( $partial, 'partial: evidence returned; remote coverage incomplete' ), 'partial success remains explicit after evidence is returned' );
$assert( str_contains( $partial, '1 unavailable · 1 authentication/configuration · 1 transport · 1 timeout' ), 'partial summary uses every stable failure category' );
$assert( ! str_contains( $partial, '! errors:' ), 'text rendering does not flatten raw errors' );

$failed = $render(
	array( array( 'provider' => 'remote', 'outcome' => 'failed', 'status' => 'unreachable' ) ),
	array( array( 'code' => 'provider_transport_unavailable', 'provider' => 'remote' ) )
);
$assert( str_contains( $failed, 'failed: no selected source completed' ), 'all-provider failure is distinct from successful zero results' );

$mixed_refused = $render(
	array(
		array( 'provider' => 'wiki', 'outcome' => 'searched', 'status' => 'available' ),
		array( 'provider' => 'slack', 'outcome' => 'not_searched', 'status' => 'available' ),
	),
	array()
);
$assert( str_contains( $mixed_refused, 'partial: evidence returned; remote coverage incomplete (1 searched · 1 not-searched)' ), 'mixed searched and scope-refused providers remain partial' );
$assert( ! str_contains( $mixed_refused, '— complete:' ), 'refused providers are not counted as completed coverage' );

$all_refused = $render(
	array( array( 'provider' => 'slack', 'outcome' => 'not_searched', 'status' => 'available' ) ),
	array()
);
$assert( str_contains( $all_refused, 'incomplete: no selected source completed (1 not-searched)' ), 'all scope-refused providers remain incomplete' );
$assert( ! str_contains( $all_refused, '— complete:' ), 'all scope-refused providers never render complete coverage' );

$server_only = Intelligence_Provider_Diagnostics::from_search_stats(
	array(
		'remote:status' => array(
			'error'         => 'MCP bridge connection closed.',
			'server'        => 'remote',
			'failure_class' => 'transport_error',
		),
	)
);
$server_failure = $render( $server_only['providers'], $server_only['diagnostics'] );
$assert( str_contains( $server_failure, 'failed: no selected source completed (1 transport)' ), 'server-only failure contributes transport coverage' );
$assert( str_contains( $server_failure, '! transport: remote' ), 'server-only failure renders its server identifier' );

$server_diagnostics = array();
for ( $i = 1; 10 >= $i; ++$i ) {
	$server_diagnostics[] = array( 'code' => 'provider_transport_unavailable', 'provider' => '', 'server' => 'server-' . $i );
}
$bounded_servers = $render( array(), $server_diagnostics );
$assert( str_contains( $bounded_servers, '! transport: server-1, server-2, server-3 +7 more' ), 'server-only diagnostics retain bounded server names' );

$repeated = $render(
	array(
		array( 'provider' => 'one', 'outcome' => 'failed', 'status' => 'unreachable' ),
		array( 'provider' => 'two', 'outcome' => 'failed', 'status' => 'unreachable' ),
	),
	array(
		array( 'code' => 'provider_transport_unavailable', 'provider' => 'one', 'next_commands' => array( 'wp intelligence sources doctor --tools' ) ),
		array( 'code' => 'provider_transport_unavailable', 'provider' => 'two', 'next_commands' => array( 'wp intelligence sources doctor --tools' ) ),
	)
);
$assert( 1 === substr_count( $repeated, 'try: wp intelligence sources doctor --tools' ), 'repeated remediation is rendered once' );

$many_providers   = array();
$many_diagnostics = array();
for ( $i = 1; 10 >= $i; ++$i ) {
	$many_providers[]   = array( 'provider' => 'provider-' . $i, 'outcome' => 'failed', 'status' => 'not_exposed' );
	$many_diagnostics[] = array( 'code' => 'provider_unavailable', 'provider' => 'provider-' . $i, 'next_commands' => array( 'wp intelligence recover provider-' . $i ) );
}
$bounded = $render( $many_providers, $many_diagnostics );
$assert( str_contains( $bounded, '! unavailable: provider-1, provider-2, provider-3 +7 more' ), 'diagnostic source lists are bounded to three names' );
$assert( 3 === substr_count( $bounded, '  try: ' ), 'recovery commands are bounded to three lines' );

$payload  = array( 'success' => true, 'results' => array(), 'stats' => array( 'remote' => array( 'count' => 0, 'error' => 'HTTP 401: Authentication required' ) ) );
$contract = Intelligence_Provider_Diagnostics::from_search_response( $payload );
$json     = Intelligence_Provider_Diagnostics::attach( $payload, $contract );
$render( $json['providers'], $json['diagnostics'] );
$assert( $contract === Intelligence_Provider_Diagnostics::from_search_response( $json ), 'machine-readable provider diagnostics remain stable after text rendering' );
$assert( 'provider_authentication_required' === ( $json['diagnostics'][0]['code'] ?? '' ), 'machine-readable diagnostics classify authentication failures canonically' );

$auth_access = Intelligence_Provider_Diagnostics::from_search_stats(
	array(
		'remote' => array( 'count' => 0, 'error' => 'Access forbidden.', 'failure_class' => 'auth_access' ),
	)
);
$assert( 'authentication_required' === ( $auth_access['providers'][0]['status'] ?? '' ), 'canonical auth_access failure class maps to authentication-required status' );
$assert( 'provider_authentication_required' === ( $auth_access['diagnostics'][0]['code'] ?? '' ), 'canonical auth_access failure class maps to authentication diagnostic' );
$assert( str_contains( $render( $auth_access['providers'], $auth_access['diagnostics'] ), '! authentication/configuration: remote' ), 'access-forbidden diagnostics do not fall through to transport' );

$disposition_method = new ReflectionMethod( Intelligence_Search::class, 'source_dispositions' );
$slack_dispositions = $disposition_method->invoke(
	null,
	array(),
	array(
		array( 'source_type' => 'slack', 'meta' => array( 'channel' => 'alpha' ) ),
		array( 'source_type' => 'slack', 'meta' => array( 'channel' => 'beta' ) ),
		array( 'source_type' => 'youtube', 'meta' => array( 'channel' => 'alpha' ) ),
	)
);
$assert( 4 === count( $slack_dispositions ), 'every configured Slack subscription remains visible as bounded intent' );
$assert( array( 'matched', 'matched', 'not-observed', 'not-observed' ) === array_column( $slack_dispositions, 'disposition' ), 'only results that directly identify a Slack channel mark that subscription matched' );
$unobserved_slack = $disposition_method->invoke( null, array(), array(), array( 'example/slack' => array( 'count' => 0, 'error' => '' ) ) );
$assert( array( 'searched-zero', 'searched-zero', 'searched-zero', 'searched-zero' ) === array_column( $unobserved_slack, 'disposition' ), 'successful provider-wide zero-hit evidence is visible for every intended subscription without inventing a match' );
$pending_slack = $disposition_method->invoke( null, array(), array(), array( 'example/slack' => array( 'count' => 0, 'error' => '', 'pending' => true ) ) );
$assert( array( 'pending', 'pending', 'pending', 'pending' ) === array_column( $pending_slack, 'disposition' ), 'an unfinished remote branch is not reported as a completed zero-result search' );
$assert( str_contains( $render( array(), array(), $pending_slack ), 'slack:alpha pending' ), 'CLI shows pending intended subscriptions during remote enrichment' );
$timed_out_slack = $disposition_method->invoke( null, array(), array(), array( 'example/slack' => array( 'count' => 0, 'error' => 'Request budget exhausted.', 'timed_out' => true ) ) );
$assert( array( 'timed-out', 'timed-out', 'timed-out', 'timed-out' ) === array_column( $timed_out_slack, 'disposition' ), 'timeout evidence is projected consistently onto intended subscriptions' );
$pending_and_timeout = $disposition_method->invoke( null, array(), array(), array( 'example/slack' => array( 'count' => 0, 'error' => '', 'pending' => true ), 'other/slack' => array( 'count' => 0, 'error' => 'Request budget exhausted.', 'timed_out' => true ) ) );
$assert( array( 'timed-out', 'timed-out', 'timed-out', 'timed-out' ) === array_column( $pending_and_timeout, 'disposition' ), 'terminal timeout evidence is not hidden by another pending branch' );
$pending_and_completed = $disposition_method->invoke( null, array(), array(), array( 'example/slack' => array( 'count' => 0, 'error' => '', 'pending' => true ), 'other/slack' => array( 'count' => 0, 'error' => '' ) ) );
$assert( array( 'searched-zero', 'searched-zero', 'searched-zero', 'searched-zero' ) === array_column( $pending_and_completed, 'disposition' ), 'completed zero-result evidence remains authoritative beside pending work' );
$skipped_slack = $disposition_method->invoke( null, array(), array(), array( 'example/slack' => array( 'count' => 0, 'error' => 'Skipped.', 'skipped' => true, 'skip_reason' => 'recent_failure' ) ) );
$assert( array( 'skipped', 'skipped', 'skipped', 'skipped' ) === array_column( $skipped_slack, 'disposition' ), 'routing skips are explicit for every intended subscription' );
$assert( array( 'recent_failure', 'recent_failure', 'recent_failure', 'recent_failure' ) === array_column( $skipped_slack, 'reason' ), 'routing skips retain a bounded reason' );
$transport_failed_slack = $disposition_method->invoke( null, array(), array(), array( 'example/slack' => array( 'count' => 0, 'error' => 'Connection closed.', 'failure_class' => 'transport_error' ) ) );
$assert( array( 'transport-failed', 'transport-failed', 'transport-failed', 'transport-failed' ) === array_column( $transport_failed_slack, 'disposition' ), 'transport failure is distinct from no observed target result' );
$scoped_slack = $disposition_method->invoke( null, array( 'sources' => array( 'slack:alpha' ) ), array(), array( 'example/slack' => array( 'count' => 0, 'error' => '' ) ) );
$assert( array( 'alpha' ) === array_column( $scoped_slack, 'target' ), 'explicit target scope does not report unrelated subscriptions as searched' );
$hash_scoped_slack = $disposition_method->invoke( null, array( 'sources' => array( 'slack:#alpha' ) ), array(), array( 'example/slack' => array( 'count' => 0, 'error' => '' ) ) );
$assert( array( 'alpha' ) === array_column( $hash_scoped_slack, 'target' ), 'Slack target scopes canonicalize hashtag names' );
$broad_and_scoped_slack = $disposition_method->invoke( null, array( 'sources' => array( 'slack', 'slack:#alpha' ) ), array(), array( 'example/slack' => array( 'count' => 0, 'error' => '' ) ) );
$assert( 4 === count( $broad_and_scoped_slack ), 'a broad provider scope retains every configured subscription beside a specific target scope' );
$non_owner_skip_and_timeout = $disposition_method->invoke( null, array(), array(), array( 'other/slack' => array( 'count' => 0, 'error' => '', 'skipped' => 'provider-not-exposed-by-server', 'skip_reason' => 'provider-not-exposed-by-server', 'silent' => true ), 'owner/slack' => array( 'count' => 0, 'error' => 'Request budget exhausted.', 'timed_out' => true, 'failure_class' => 'timeout_budget' ) ) );
$assert( array( 'timed-out', 'timed-out', 'timed-out', 'timed-out' ) === array_column( $non_owner_skip_and_timeout, 'disposition' ), 'non-owner skips with empty errors cannot mask an owning provider timeout as searched-zero' );
$non_owner_skip_and_transport = $disposition_method->invoke( null, array(), array(), array( 'other/slack' => array( 'count' => 0, 'error' => '', 'skipped' => 'provider-not-exposed-by-server', 'skip_reason' => 'provider-not-exposed-by-server', 'silent' => true ), 'owner/slack' => array( 'count' => 0, 'error' => 'Connection closed.', 'failure_class' => 'transport_error' ) ) );
$assert( array( 'transport-failed', 'transport-failed', 'transport-failed', 'transport-failed' ) === array_column( $non_owner_skip_and_transport, 'disposition' ), 'non-owner skips cannot mask an owning provider transport failure' );
$unrelated_failure = $disposition_method->invoke( null, array(), array(), array( 'example/slack' => array( 'count' => 0, 'error' => '' ), 'example/youtube' => array( 'count' => 0, 'error' => 'Connection closed.', 'failure_class' => 'transport_error' ) ) );
$assert( array( 'searched-zero', 'searched-zero', 'searched-zero', 'searched-zero' ) === array_column( $unrelated_failure, 'disposition' ), 'unrelated opportunistic provider failures do not obscure subscription coverage' );
$intended_footer = $render(
	array(
		array( 'provider' => 'slack', 'outcome' => 'searched', 'status' => 'available' ),
		array( 'provider' => 'youtube', 'outcome' => 'failed', 'status' => 'unreachable' ),
	),
	array( array( 'code' => 'provider_transport_unavailable', 'provider' => 'youtube' ) ),
	$slack_dispositions
);
$assert( str_contains( $intended_footer, 'intended subscriptions: slack:alpha matched; slack:beta matched; slack:gamma not-observed; slack:delta not-observed' ), 'CLI preserves not-observed when provider results do not identify the remaining subscriptions' );
$empty_message = new ReflectionMethod( Intelligence_Command::class, 'search_empty_message' );
$message       = $empty_message->invoke( null, 'needle', array( 'youtube' => array( 'error' => 'connection closed' ) ), $slack_dispositions );
$assert( 'No normalized results for "needle"; intended subscription coverage is incomplete.' === $message, 'no-result projection reports unobserved configured targets as incomplete coverage' );

foreach ( array( 'Access forbidden.', 'Forbidden.', 'Permission denied.' ) as $message ) {
	$message_auth = Intelligence_Provider_Diagnostics::from_search_stats( array( 'remote' => array( 'count' => 0, 'error' => $message ) ) );
	$assert( 'authentication_required' === ( $message_auth['providers'][0]['status'] ?? '' ), 'canonical access-denial message maps to authentication-required status: ' . $message );
}

echo "All partial federation diagnostics smoke tests passed.\n";
