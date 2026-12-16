<?php
/**
 * Smoke: CI workflows use immutable revisions and scoped credentials.
 *
 * - Every external `uses:` reference (actions, reusable workflows, docker
 *   images) is pinned to a full commit SHA or image digest.
 * - Every cross-repository checkout pins `ref:` to a commit SHA (WordPress
 *   core's own release branch is the one documented exception).
 * - No workflow passes `secrets: inherit`.
 * - Workflow-level default permissions are read-only; writes are per job.
 * - Every GitHub validation dependency in homeboy.json pins a revision.
 *
 *   php tests/ci/workflow-pinning-smoke.php
 *
 * @package Intelligence\Tests
 */

// Host CLI smoke: reads repository files directly, no WordPress runtime.
// phpcs:disable WordPress.WP.AlternativeFunctions, WordPress.Security.EscapeOutput.OutputNotEscaped

$root      = dirname( __DIR__, 2 );
$workflows = glob( $root . '/.github/workflows/*.yml' );
$failures  = 0;

function intel_workflow_assert( bool $condition, string $message ): void {
	global $failures;
	echo ( $condition ? '  [PASS] ' : '  [FAIL] ' ) . $message . "\n";
	if ( ! $condition ) {
		++$failures;
	}
}

echo "=== workflow-pinning-smoke ===\n";

intel_workflow_assert( ! empty( $workflows ), 'workflow files found' );

// Checkouts of these repositories may track a release branch: they run
// without secrets under a read-only token.
$branch_ref_allowlist = array( 'WordPress/wordpress-develop' );

foreach ( $workflows as $file ) {
	$name     = basename( $file );
	$contents = (string) file_get_contents( $file );
	$lines    = explode( "\n", $contents );

	foreach ( $lines as $index => $line ) {
		if ( ! preg_match( '/^\s*(?:-\s+)?uses:\s*(\S+)/', $line, $match ) ) {
			continue;
		}
		$ref = $match[1];
		if ( str_starts_with( $ref, './' ) ) {
			continue;
		}
		if ( str_starts_with( $ref, 'docker://' ) ) {
			intel_workflow_assert( 1 === preg_match( '/@sha256:[a-f0-9]{64}$/', $ref ), "{$name}:" . ( $index + 1 ) . " docker image pinned by digest ({$ref})" );
			continue;
		}
		intel_workflow_assert( 1 === preg_match( '/@[a-f0-9]{40}$/', $ref ), "{$name}:" . ( $index + 1 ) . " pinned to a commit SHA ({$ref})" );
	}

	// Cross-repository checkouts: a `repository:` line followed by its `ref:`.
	if ( preg_match_all( '/^(\s+)repository:\s*(\S+)\n(?:\1[^\n]*\n)*?\1ref:\s*(\S+)/m', $contents, $checkouts, PREG_SET_ORDER ) ) {
		foreach ( $checkouts as $checkout ) {
			list( , , $repository, $ref ) = $checkout;
			$ref                          = trim( $ref, "'\"" );
			if ( in_array( $repository, $branch_ref_allowlist, true ) || str_starts_with( $ref, '${{' ) ) {
				continue;
			}
			intel_workflow_assert( 1 === preg_match( '/^[a-f0-9]{40}$/', $ref ), "{$name}: checkout of {$repository} pins a commit SHA ({$ref})" );
		}
	}

	intel_workflow_assert( 1 !== preg_match( '/secrets:\s*inherit/', $contents ), "{$name}: no secrets: inherit" );

	if ( preg_match( '/^permissions:\n((?:  [^\n]*\n)*)/m', $contents, $permissions ) ) {
		intel_workflow_assert( ! str_contains( $permissions[1], 'write' ), "{$name}: workflow default permissions are read-only" );
	} else {
		intel_workflow_assert( false, "{$name}: declares workflow default permissions" );
	}
}

$homeboy = json_decode( (string) file_get_contents( $root . '/homeboy.json' ), true );
foreach ( (array) ( $homeboy['extensions']['wordpress']['settings']['validation_dependencies'] ?? array() ) as $dependency ) {
	if ( 'github' !== ( $dependency['type'] ?? '' ) ) {
		continue;
	}
	intel_workflow_assert( 1 === preg_match( '/^[a-f0-9]{40}$/', (string) ( $dependency['revision'] ?? '' ) ), 'homeboy.json: ' . ( $dependency['repo'] ?? '?' ) . ' pins a revision' );
}

if ( $failures > 0 ) {
	echo "FAILED: {$failures} check(s)\n";
	exit( 1 );
}

echo "workflow-pinning-smoke: all checks passed\n";
