<?php
/**
 * Regression smoke for Intelligence bootstrap dependencies.
 *
 * h2bc's package-mode hooks once registered REST filters with a null callback
 * when Composer included hooks.php inside its helper function. Intelligence no
 * longer depends on BFB/h2bc directly; Data Machine owns the content-format
 * substrate. Keep that dependency out of Intelligence so WP-CLI bootstrap does
 * not autoload the bad hook path again.
 */

$root     = dirname( __DIR__, 2 );
$composer_json = file_get_contents( $root . '/composer.json' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Host smoke reads composer metadata outside a WP runtime.
$lock_json     = file_get_contents( $root . '/composer.lock' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Host smoke reads composer metadata outside a WP runtime.
$composer      = json_decode( false === $composer_json ? '' : $composer_json, true );
$lock          = json_decode( false === $lock_json ? '' : $lock_json, true );
$failures = array();

function dependency_smoke_assert( bool $condition, string $message ): void {
	global $failures;
	if ( ! $condition ) {
		$failures[] = $message;
	}
}

$forbidden = array(
	'chubes4/block-format-bridge',
	'chubes4/html-to-blocks-converter',
);

$requires = array_merge(
	(array) ( $composer['require'] ?? array() ),
	(array) ( $composer['require-dev'] ?? array() )
);

foreach ( $forbidden as $package ) {
	dependency_smoke_assert( ! array_key_exists( $package, $requires ), "composer.json does not require {$package}" );
}

$repositories = array_map(
	static fn( array $repo ): string => (string) ( $repo['url'] ?? '' ),
	(array) ( $composer['repositories'] ?? array() )
);

foreach ( array( 'block-format-bridge', 'html-to-blocks-converter' ) as $repo_slug ) {
	$matches = array_filter(
		$repositories,
		static fn( string $url ): bool => str_contains( $url, $repo_slug )
	);
	dependency_smoke_assert( array() === $matches, "composer.json has no {$repo_slug} VCS repository" );
}

$locked_packages = array_map(
	static fn( array $package ): string => (string) ( $package['name'] ?? '' ),
	(array) ( $lock['packages'] ?? array() )
);

foreach ( $forbidden as $package ) {
	dependency_smoke_assert( ! in_array( $package, $locked_packages, true ), "composer.lock does not install {$package}" );
}

if ( $failures ) {
	fwrite( STDERR, "BFB bootstrap dependency smoke failed:\n- " . implode( "\n- ", $failures ) . "\n" );
	exit( 1 );
}

echo "BFB bootstrap dependency smoke passed (6 assertions)\n";
