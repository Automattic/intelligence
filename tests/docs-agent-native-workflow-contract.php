<?php
/**
 * Validate the Docs Agent consumer against its checked-out producer chain.
 *
 * Run with: php tests/docs-agent-native-workflow-contract.php <docs-agent-dir> <wp-codebox-dir>
 */

declare( strict_types=1 );

const DOCS_AGENT_COMMIT = '37d2c49251bc402852d301d9d5b42a105413f13e';
const WP_CODEBOX_REF    = 'v0.12.23';
const WP_CODEBOX_COMMIT = 'a2b02cd99ba645ba2250bf58c943bdd1eb13e690';

function docs_agent_contract_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( $message );
	}
}

function docs_agent_contract_command( string $command, array $environment = array() ): string {
	$prefix = '';
	foreach ( $environment as $name => $value ) {
		$prefix .= $name . '=' . escapeshellarg( $value ) . ' ';
	}

	$output = array();
	$status = 0;
	exec( $prefix . $command . ' 2>&1', $output, $status );
	docs_agent_contract_assert( 0 === $status, "Command failed: {$command}\n" . implode( "\n", $output ) );

	return trim( implode( "\n", $output ) );
}

function docs_agent_contract_workflow_call( string $workflow, string $job ): array {
	$pattern = '/^  ' . preg_quote( $job, '/' ) . ':\n(?<body>.*?)(?=^  [a-z0-9-]+:|\z)/ms';
	docs_agent_contract_assert( 1 === preg_match( $pattern, $workflow, $match ), "Missing {$job} workflow job." );
	docs_agent_contract_assert( 1 === preg_match( '/^    uses: (?<uses>[^\n]+)$/m', $match['body'], $uses ), "{$job} must call a reusable workflow." );
	docs_agent_contract_assert( 1 === preg_match( '/^    with:\n(?<with>.*?)(?=^    secrets:)/ms', $match['body'], $inputs ), "{$job} must provide reusable workflow inputs." );
	docs_agent_contract_assert( 1 === preg_match( '/^    secrets:\n(?<secrets>.*)$/ms', $match['body'], $secrets ), "{$job} must provide reusable workflow secrets." );

	$parse = static function ( string $section, string $indent ): array {
		$values = array();
		preg_match_all( '/^' . preg_quote( $indent, '/' ) . '(?<name>[A-Za-z0-9_]+): (?<value>[^\n]+)$/m', $section, $entries, PREG_SET_ORDER );
		foreach ( $entries as $entry ) {
			$values[ $entry['name'] ] = trim( $entry['value'] );
		}
		return $values;
	};

	return array(
		'uses'    => trim( $uses['uses'] ),
		'inputs'  => $parse( $inputs['with'], '      ' ),
		'secrets' => $parse( $secrets['secrets'], '      ' ),
		'body'    => $match['body'],
	);
}

if ( 3 !== $argc ) {
	throw new RuntimeException( 'Producer checkouts are required. Run: php tests/docs-agent-native-workflow-contract.php <docs-agent-dir> <wp-codebox-dir>' );
}

list( , $docs_agent_dir, $wp_codebox_dir ) = $argv;
foreach ( array( $docs_agent_dir => 'Docs Agent', $wp_codebox_dir => 'WP Codebox' ) as $path => $producer ) {
	docs_agent_contract_assert( file_exists( $path . '/.git' ), "{$producer} producer checkout is missing at {$path}." );
}

docs_agent_contract_assert( DOCS_AGENT_COMMIT === docs_agent_contract_command( 'git -C ' . escapeshellarg( $docs_agent_dir ) . ' rev-parse HEAD' ), 'Docs Agent producer must be checked out at the pinned commit.' );
docs_agent_contract_assert( WP_CODEBOX_COMMIT === docs_agent_contract_command( 'git -C ' . escapeshellarg( $wp_codebox_dir ) . ' rev-parse HEAD' ), 'WP Codebox producer must be checked out at v0.12.23.' );

// Run the producer's contract test so the Docs Agent to WP Codebox boundary is validated from source.
docs_agent_contract_command(
	'php ' . escapeshellarg( $docs_agent_dir . '/tests/validate-wp-codebox-run-agent-task-contract.php' ),
	array( 'WP_CODEBOX_DIR' => realpath( $wp_codebox_dir ) )
);

$root              = dirname( __DIR__ );
$consumer_workflow = (string) file_get_contents( $root . '/.github/workflows/docs-agent.yml' );
$producer_workflow = (string) file_get_contents( $docs_agent_dir . '/.github/workflows/maintain-docs.yml' );

docs_agent_contract_assert( str_contains( $producer_workflow, 'schema:"docs-agent/runner-recipe/v1"' ), 'Docs Agent producer must build the runner recipe schema.' );
docs_agent_contract_assert( str_contains( $producer_workflow, 'uses: Automattic/wp-codebox/.github/workflows/run-agent-task.yml@' . WP_CODEBOX_REF ), 'Docs Agent producer must pin WP Codebox v0.12.23.' );
docs_agent_contract_assert( str_contains( $producer_workflow, 'wp_codebox_release_ref: ' . WP_CODEBOX_REF ), 'Docs Agent producer must pass the WP Codebox v0.12.23 release ref.' );
docs_agent_contract_assert( str_contains( $producer_workflow, 'runtime_sources: ${{ needs.prepare.outputs.runtime_sources }}' ), 'Docs Agent producer must pass its prepared runtime sources.' );
docs_agent_contract_assert( str_contains( $producer_workflow, 'ACCESS_TOKEN: ${{ github.token }}' ), 'Docs Agent producer must use github.token for publication.' );
docs_agent_contract_assert( str_contains( $producer_workflow, 'OPENAI_API_KEY: ${{ secrets.OPENAI_API_KEY }}' ), 'Docs Agent producer must forward OPENAI_API_KEY to WP Codebox.' );
docs_agent_contract_assert( str_contains( $producer_workflow, 'EXTERNAL_PACKAGE_SOURCE_POLICY: ${{ secrets.EXTERNAL_PACKAGE_SOURCE_POLICY }}' ), 'Docs Agent producer must forward the external package policy.' );

foreach ( array( 'technical:bootstrap' => true, 'technical:maintenance' => false, 'user:bootstrap' => true, 'user:maintenance' => false ) as $lane => $requires_pr ) {
	$pattern = '/case "\$AUDIENCE:\$RUN_KIND" in.*?' . preg_quote( $lane . ')', '/' ) . '(?<body>.*?);;(?=\n            )/s';
	docs_agent_contract_assert( 1 === preg_match( $pattern, $producer_workflow, $match ), "Docs Agent producer must define {$lane}." );
	docs_agent_contract_assert( str_contains( $match['body'], 'success_requires_pr=' . ( $requires_pr ? 'true' : 'false' ) ), "Docs Agent {$lane} must set success_requires_pr=" . ( $requires_pr ? 'true' : 'false' ) . '.' );
}
docs_agent_contract_assert( str_contains( $producer_workflow, "success_requires_pr: \${{ needs.prepare.outputs.success_requires_pr == 'true' }}" ), 'Docs Agent producer must pass lane publication policy to WP Codebox.' );
docs_agent_contract_assert( str_contains( $producer_workflow, 'value: ${{ jobs.prepare.outputs.success_requires_pr }}' ), 'Docs Agent producer must expose lane publication policy.' );
docs_agent_contract_assert( str_contains( $producer_workflow, 'value: ${{ jobs.run-agent.outputs.projected_outputs_json }}' ), 'Docs Agent producer must expose projected publication outputs.' );

foreach ( array( 'run-docs-agent-manual', 'run-docs-agent-release' ) as $job ) {
	$call = docs_agent_contract_workflow_call( $consumer_workflow, $job );
	docs_agent_contract_assert( 'Automattic/docs-agent/.github/workflows/maintain-docs.yml@' . DOCS_AGENT_COMMIT === $call['uses'], "{$job} must pin the Docs Agent commit." );
	foreach ( array( 'audience', 'run_kind', 'base_ref', 'docs_branch', 'writable_paths', 'verification_commands', 'drift_checks', 'prompt' ) as $input ) {
		docs_agent_contract_assert( isset( $call['inputs'][ $input ] ), "{$job} must pass {$input}." );
	}
	docs_agent_contract_assert( '${{ secrets.OPENAI_API_KEY }}' === ( $call['secrets']['OPENAI_API_KEY'] ?? null ), "{$job} must forward OPENAI_API_KEY." );
	docs_agent_contract_assert( '${{ secrets.EXTERNAL_PACKAGE_SOURCE_POLICY }}' === ( $call['secrets']['EXTERNAL_PACKAGE_SOURCE_POLICY'] ?? null ), "{$job} must forward EXTERNAL_PACKAGE_SOURCE_POLICY." );
	docs_agent_contract_assert( ! isset( $call['secrets']['ACCESS_TOKEN'] ), "{$job} must not forward ACCESS_TOKEN." );
	docs_agent_contract_assert( "'[\"composer validate --no-check-publish\"]'" === $call['inputs']['verification_commands'], "{$job} must send only target-repository verification commands." );
	docs_agent_contract_assert( ! str_contains( $call['inputs']['verification_commands'], 'docs-agent-native-workflow-contract.php' ), "{$job} must not send the producer contract command as live verification." );
}

docs_agent_contract_assert( 1 === preg_match( '/^permissions:\n  contents: read$/m', $consumer_workflow ), 'Workflow default permissions must be read-only.' );
foreach ( array( 'run-docs-agent-manual', 'run-docs-agent-release' ) as $job ) {
	docs_agent_contract_assert( 1 === preg_match( '/^    permissions:\n      contents: write\n      pull-requests: write\n      issues: write$/m', docs_agent_contract_workflow_call( $consumer_workflow, $job )['body'] ), "{$job} permissions must permit github.token publication." );
}
docs_agent_contract_assert( str_contains( $consumer_workflow, 'SUCCESS_REQUIRES_PR: ${{ needs.run-docs-agent-manual.outputs.success_requires_pr }}' ), 'Manual publication report must consume the producer publication requirement.' );
docs_agent_contract_assert( str_contains( $consumer_workflow, 'PROJECTED_OUTPUTS: ${{ needs.run-docs-agent-manual.outputs.projected_outputs_json }}' ), 'Manual publication report must consume the producer publication output.' );
docs_agent_contract_assert( str_contains( $consumer_workflow, 'SUCCESS_REQUIRES_PR: ${{ needs.run-docs-agent-release.outputs.success_requires_pr }}' ), 'Release publication report must consume the producer publication requirement.' );
docs_agent_contract_assert( str_contains( $consumer_workflow, 'PROJECTED_OUTPUTS: ${{ needs.run-docs-agent-release.outputs.projected_outputs_json }}' ), 'Release publication report must consume the producer publication output.' );
docs_agent_contract_assert( 'maintenance' === docs_agent_contract_workflow_call( $consumer_workflow, 'run-docs-agent-release' )['inputs']['run_kind'], 'Release lanes must use maintenance so no-op runs are permitted.' );

fwrite( STDOUT, "Docs Agent native workflow contract passed.\n" );
