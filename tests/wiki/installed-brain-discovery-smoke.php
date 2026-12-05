<?php
/**
 * Smoke tests for installed-agent wiki brain discovery.
 *
 * Runs via:
 *
 *   php tests/wiki/installed-brain-discovery-smoke.php
 *
 * Verifies that brains installed via `wp datamachine agents install` and carried
 * on the agent row at agent_config.intelligence_wiki_brain are discovered even
 * when Intelligence core ships no agent bundles.
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

if ( ! defined( 'INTELLIGENCE_PLUGIN_DIR' ) ) {
	define( 'INTELLIGENCE_PLUGIN_DIR', dirname( __DIR__, 2 ) . '/' );
}

$GLOBALS['intel_filters'] = array();

function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
	$GLOBALS['intel_filters'][ $hook ][ $priority ][] = compact( 'callback', 'accepted_args' );
}

function remove_all_filters( string $hook ): void {
	unset( $GLOBALS['intel_filters'][ $hook ] );
}

function apply_filters( string $hook, $value, ...$args ) {
	if ( empty( $GLOBALS['intel_filters'][ $hook ] ) ) {
		return $value;
	}

	ksort( $GLOBALS['intel_filters'][ $hook ] );
	foreach ( $GLOBALS['intel_filters'][ $hook ] as $callbacks ) {
		foreach ( $callbacks as $entry ) {
			$accepted = (int) $entry['accepted_args'];
			$value    = call_user_func_array( $entry['callback'], array_slice( array_merge( array( $value ), $args ), 0, $accepted ) );
		}
	}

	return $value;
}

function sanitize_title( string $title ): string {
	$title = strtolower( trim( $title ) );
	$title = preg_replace( '/[^a-z0-9]+/', '-', $title );
	return trim( (string) $title, '-' );
}

function intel_assert( bool $condition, string $message, string $detail = '' ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}

	echo "  [FAIL] {$message}\n";
	if ( '' !== $detail ) {
		echo "         {$detail}\n";
	}
	exit( 1 );
}

require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-roots.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-brains.php';
require_once dirname( __DIR__, 2 ) . '/inc/wiki/register-bundled-brains.php';

/**
 * Reset the discovery cache and the test-side filter override before each scenario.
 *
 * @param array<int,array<string,mixed>>|null $rows Agent rows for the next scenario, or null for the default.
 */
function intel_set_installed_agents( ?array $rows ): void {
	remove_all_filters( 'intelligence_installed_wiki_brain_agents' );
	if ( null !== $rows ) {
		add_filter(
			'intelligence_installed_wiki_brain_agents',
			static function ( $_default ) use ( $rows ): array {
				return $rows;
			}
		);
	}

	// Bust the request-scoped static cache so each scenario reads fresh rows.
	intelligence_installed_wiki_brain_definitions( true );
}

/**
 * Build a minimal agent row carrying an intelligence_wiki_brain config.
 *
 * @param string $agent_slug   Agent slug.
 * @param string $root         Brain root slug.
 * @param array  $extra_config Extra fields to merge into the brain config.
 * @param array  $extra_row    Extra fields to merge into the agent row.
 */
function intel_brain_agent_row( string $agent_slug, string $root, array $extra_config = array(), array $extra_row = array() ): array {
	$config = array_merge(
		array(
			'bundle_type'     => 'wiki_brain',
			'slug'            => $root,
			'root'            => $root,
			'agent'           => $agent_slug,
			'display_title'   => ucfirst( $root ) . ' Wiki Brain',
			'description'     => 'Externally installed brain for the ' . $root . ' root.',
			'workflows'       => array(),
			'source_coverage' => array(
				'topics'       => array(),
				'source_lanes' => array(),
				'query_sets'   => array(),
			),
			'root_meta'       => array(
				'slug'          => $root,
				'display_title' => ucfirst( $root ),
				'type'          => 'domain',
			),
		),
		$extra_config
	);

	return array_merge(
		array(
			'agent_id'     => 0,
			'agent_slug'   => $agent_slug,
			'agent_name'   => ucfirst( $root ) . ' Brain',
			'agent_config' => array(
				'intelligence_wiki_brain' => $config,
			),
		),
		$extra_row
	);
}

echo "Installed brain discovery smoke\n";

intelligence_register_bundled_wiki_brains();
intelligence_bundled_wiki_brain_definitions( true );

// -----------------------------------------------------------------------------
// [1] Core has no packaged brain bundles by default.
// -----------------------------------------------------------------------------
echo "\n[1] No core-packaged bundles\n";

intel_set_installed_agents( array() );

$brains = Intelligence_Wiki_Brains::all();
intel_assert( array() === $brains, 'core ships no wiki brain bundles by default' );

$roots = apply_filters( 'intelligence_wiki_roots', array() );
intel_assert( array() === $roots, 'core ships no wiki roots by default' );

// -----------------------------------------------------------------------------
// [2] Installed-only brain (no plugin manifest) surfaces from agents table.
// -----------------------------------------------------------------------------
echo "\n[2] Installed-only brain (no plugin manifest) surfaces\n";

intel_set_installed_agents(
	array(
		intel_brain_agent_row( 'extrachill-wiki', 'extrachill' ),
	)
);

$brains_b = Intelligence_Wiki_Brains::all();
intel_assert( isset( $brains_b['extrachill'] ), 'externally installed brain surfaces in brains registry' );
intel_assert( 'extrachill-wiki' === ( $brains_b['extrachill']['agent'] ?? '' ), 'externally installed brain carries agent slug' );

$roots_b = apply_filters( 'intelligence_wiki_roots', array() );
intel_assert( isset( $roots_b['extrachill'] ), 'externally installed root surfaces in roots filter' );

// -----------------------------------------------------------------------------
// [3] Duplicate installed roots keep the first discovered agent.
// -----------------------------------------------------------------------------
echo "\n[3] Duplicate installed roots keep first agent\n";

intel_set_installed_agents(
	array(
		intel_brain_agent_row(
			'extrachill-wiki',
			'extrachill',
			array( 'description' => 'First installed brain' )
		),
		intel_brain_agent_row(
			'extrachill-alt-wiki',
			'extrachill',
			array( 'description' => 'Second installed brain' )
		),
	)
);

$brains_c = Intelligence_Wiki_Brains::all();
$extra    = $brains_c['extrachill'] ?? array();
intel_assert( 'extrachill-wiki' === ( $extra['agent'] ?? '' ), 'first installed brain wins duplicate root' );

$extrachill_keys = array_filter( array_keys( $brains_c ), static fn( string $key ): bool => 'extrachill' === $key );
intel_assert( 1 === count( $extrachill_keys ), 'no duplicate extrachill key in brains array' );

// -----------------------------------------------------------------------------
// [4] Non-brain agents are ignored (bundle_type must be wiki_brain).
// -----------------------------------------------------------------------------
echo "\n[4] Agents without bundle_type=wiki_brain are skipped\n";

intel_set_installed_agents(
	array(
		array(
			'agent_id'     => 99,
			'agent_slug'   => 'random-helper',
			'agent_name'   => 'Random Helper',
			'agent_config' => array(
				'intelligence_wiki_brain' => array(
					'bundle_type' => 'something_else',
					'root'        => 'should-not-register',
				),
			),
		),
		array(
			'agent_id'     => 100,
			'agent_slug'   => 'plain-agent',
			'agent_name'   => 'Plain Agent',
			'agent_config' => array(),
		),
	)
);

$brains_d = Intelligence_Wiki_Brains::all();
intel_assert( ! isset( $brains_d['should-not-register'] ), 'agent without bundle_type=wiki_brain is not registered as a brain' );

// -----------------------------------------------------------------------------
// [5] Removing the agent (filter returns empty) drops the brain.
// -----------------------------------------------------------------------------
echo "\n[5] Removing agent rows drops the externally installed brain\n";

intel_set_installed_agents( array() );

$brains_e = Intelligence_Wiki_Brains::all();
intel_assert( ! isset( $brains_e['extrachill'] ), 'externally installed brain disappears once agent row is removed' );
intel_assert( array() === $brains_e, 'no packaged brains remain after external rows are dropped' );

// -----------------------------------------------------------------------------
// [6] brain_bundle_available + brain_install_command for externally installed.
// -----------------------------------------------------------------------------
echo "\n[6] Ownership report exposes the externally installed brain\n";

intel_set_installed_agents(
	array(
		intel_brain_agent_row( 'extrachill-wiki', 'extrachill' ),
	)
);

$adapter = new class() {
	public function get_by_slug( string $agent_slug ): ?array {
		if ( 'extrachill-wiki' === $agent_slug ) {
			return array(
				'agent_id'   => 42,
				'agent_slug' => 'extrachill-wiki',
				'agent_name' => 'Extrachill Brain',
			);
		}

		return null;
	}
};

$report = Intelligence_Wiki_Brains::agent_ownership_report( $adapter );
intel_assert( true === $report['success'], 'ownership report succeeds with installed brain present' );

$by_root = array();
foreach ( (array) $report['agents'] as $entry ) {
	$by_root[ (string) ( $entry['root'] ?? '' ) ] = $entry;
}

intel_assert( isset( $by_root['extrachill'] ), 'externally installed brain is included in ownership report' );
intel_assert( 'installed' === ( $by_root['extrachill']['status'] ?? '' ), 'externally installed brain reports installed status' );
intel_assert( '' === (string) ( $by_root['extrachill']['bundle_path'] ?? 'x' ), 'externally installed brain has empty bundle_path' );
intel_assert( true === ( $by_root['extrachill']['bundle_available'] ?? false ), 'externally installed brain is bundle_available' );
intel_assert( '' === (string) ( $by_root['extrachill']['install_command'] ?? 'x' ), 'externally installed brain has empty install_command' );

intel_assert(
	false !== strpos( (string) ( $report['install_guidance'] ?? '' ), '<bundle-path-or-url>' ),
	'install_guidance points to external bundle path or URL'
);

// -----------------------------------------------------------------------------
// [7] Companion plugin bundle paths resolve through the manifest-path filter.
// -----------------------------------------------------------------------------
echo "\n[7] Companion plugin bundle path resolves\n";

$bundle_dir = sys_get_temp_dir() . '/intel-brain-bundle-' . bin2hex( random_bytes( 4 ) );
mkdir( $bundle_dir, 0777, true );
file_put_contents(
	$bundle_dir . '/manifest.json',
	json_encode(
		array(
			'agent'          => array(
				'slug'         => 'companion-wiki',
				'agent_config' => array(
					'intelligence_wiki_brain' => array(
						'bundle_type' => 'wiki_brain',
						'root'        => 'companion',
						'agent'       => 'companion-wiki',
					),
				),
			),
			'bundle_slug'    => 'companion-wiki',
			'bundle_version' => '1',
		)
	)
);
add_filter(
	'intelligence_wiki_brain_manifest_paths',
	static function ( array $paths ) use ( $bundle_dir ): array {
		$paths[] = $bundle_dir . '/manifest.json';
		return $paths;
	}
);

intel_assert( $bundle_dir === Intelligence_Wiki_Brains::brain_bundle_path( 'companion-wiki' ), 'companion plugin bundle returns absolute package path' );

unlink( $bundle_dir . '/manifest.json' );
rmdir( $bundle_dir );

echo "\nInstalled brain discovery smoke passed.\n";
