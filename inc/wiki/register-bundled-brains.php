<?php
/**
 * Wiki root and brain manifest loader.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Register wiki root and brain definitions supplied by this install.
 */
function intelligence_register_bundled_wiki_brains(): void {
	add_filter( 'intelligence_wiki_roots', 'intelligence_bundled_wiki_roots' );
	add_filter( 'intelligence_wiki_brains', 'intelligence_bundled_wiki_brains' );
	add_filter( 'intelligence_wiki_auto_stub_title', 'intelligence_bundled_wiki_auto_stub_title', 10, 2 );
}

/**
 * Apply bundled root display titles to auto-created wiki stubs.
 *
 * @param string $title Generated display title.
 * @param string $slug  Slug segment being created.
 * @return string
 */
function intelligence_bundled_wiki_auto_stub_title( string $title, string $slug ): string {
	$roots = intelligence_bundled_wiki_roots( array() );

	return isset( $roots[ $slug ]['display_title'] ) && is_string( $roots[ $slug ]['display_title'] )
		? $roots[ $slug ]['display_title']
		: $title;
}

/**
 * Add root metadata declared by this install or installed brain agents.
 *
 * Plugin-supplied definitions win on slug collisions; installed-agent brain
 * definitions are folded in for any root the active plugins do not already ship.
 *
 * @param array<string,array> $roots Root metadata keyed by root slug.
 * @return array<string,array>
 */
function intelligence_bundled_wiki_roots( array $roots ): array {
	foreach ( intelligence_bundled_wiki_root_definitions() as $root => $root_meta ) {
		$roots[ $root ] = $root_meta;
	}

	$plugin_bundled_brain_roots = array();
	foreach ( intelligence_bundled_wiki_brain_definitions() as $root => $brain ) {
		$root_meta = $brain['root_meta'] ?? array();
		if ( ! is_array( $root_meta ) ) {
			$root_meta = array();
		}

		$root_meta['slug']                   = (string) ( $root_meta['slug'] ?? $root );
		$roots[ $root ]                      = $root_meta;
		$plugin_bundled_brain_roots[ $root ] = true;
	}

	foreach ( intelligence_installed_wiki_brain_definitions() as $root => $brain ) {
		if ( isset( $plugin_bundled_brain_roots[ $root ] ) ) {
			continue;
		}

		$root_meta = $brain['root_meta'] ?? array();
		if ( ! is_array( $root_meta ) ) {
			$root_meta = array();
		}

		$root_meta['slug'] = (string) ( $root_meta['slug'] ?? $root );
		$roots[ $root ]    = $root_meta;
	}

	return $roots;
}

/**
 * Return plugin-supplied root declaration paths.
 *
 * @return array<int,string>
 */
function intelligence_bundled_wiki_root_paths(): array {
	$plugin_dir = defined( 'INTELLIGENCE_PLUGIN_DIR' ) ? INTELLIGENCE_PLUGIN_DIR : dirname( __DIR__, 2 ) . '/';
	$paths      = glob( $plugin_dir . 'setup/wiki-roots/*.json' );

	if ( ! is_array( $paths ) ) {
		$paths = array();
	}

	/**
 * Filter wiki root declaration paths.
	 *
	 * @param array<int,string> $paths Absolute root declaration paths.
	 */
	/** @var mixed $filtered */
	$filtered = apply_filters( 'intelligence_wiki_root_declaration_paths', $paths );

	return is_array( $filtered ) ? array_values( array_filter( array_map( 'strval', $filtered ) ) ) : array();
}

/**
 * Load setup-declared standalone wiki roots.
 *
 * @return array<string,array>
 */
function intelligence_bundled_wiki_root_definitions(): array {
	static $definitions = null;

	if ( is_array( $definitions ) ) {
		return $definitions;
	}

	$definitions = array();
	foreach ( intelligence_bundled_wiki_root_paths() as $root_path ) {
		$root = intelligence_bundled_wiki_brain_read_manifest( $root_path );
		$slug = sanitize_title( (string) ( $root['slug'] ?? '' ) );
		if ( '' === $slug ) {
			continue;
		}

		$root['slug']         = $slug;
		$definitions[ $slug ] = $root;
	}

	return $definitions;
}

/**
 * Add wiki brain definitions declared by active plugins.
 *
 * Plugin-supplied definitions are added first; installed-agent brain definitions
 * sourced from the Data Machine agents table fill in any roots that active
 * plugins do not supply. Intelligence core ships no agent bundles by default;
 * companion plugins can provide manifests through the filtered path list.
 *
 * @param array<string,array> $brains Brain definitions keyed by root slug.
 * @return array<string,array>
 */
function intelligence_bundled_wiki_brains( array $brains ): array {
	foreach ( intelligence_bundled_wiki_brain_definitions() as $root => $brain ) {
		$brains[ $root ] = $brain;
	}

	foreach ( intelligence_installed_wiki_brain_definitions() as $root => $brain ) {
		if ( isset( $brains[ $root ] ) ) {
			continue;
		}

		$brains[ $root ] = $brain;
	}

	return $brains;
}

/**
 * Return plugin-supplied package manifest paths.
 *
 * @return array<int,string>
 */
function intelligence_bundled_wiki_brain_manifest_paths(): array {
	$plugin_dir = defined( 'INTELLIGENCE_PLUGIN_DIR' ) ? INTELLIGENCE_PLUGIN_DIR : dirname( __DIR__, 2 ) . '/';
	$paths      = glob( $plugin_dir . 'setup/agent-bundles/*/manifest.json' );

	if ( ! is_array( $paths ) ) {
		$paths = array();
	}

	/**
 * Filter wiki brain package manifest paths.
	 *
	 * @param array<int,string> $paths Absolute manifest paths.
	 */
	/** @var mixed $filtered */
	$filtered = apply_filters( 'intelligence_wiki_brain_manifest_paths', $paths );

	return is_array( $filtered ) ? array_values( array_filter( array_map( 'strval', $filtered ) ) ) : array();
}

/**
 * Load wiki brain definitions from bundle manifests.
 *
 * @param bool $reset_cache Whether to clear request-scoped cached definitions.
 * @return array<string,array>
 */
function intelligence_bundled_wiki_brain_definitions( bool $reset_cache = false ): array {
	static $definitions = null;

	if ( $reset_cache ) {
		$definitions = null;
		return array();
	}

	if ( is_array( $definitions ) ) {
		return $definitions;
	}

	$definitions = array();
	foreach ( intelligence_bundled_wiki_brain_manifest_paths() as $manifest_path ) {
		$manifest = intelligence_bundled_wiki_brain_read_manifest( $manifest_path );
		if ( empty( $manifest ) ) {
			continue;
		}

		$agent  = isset( $manifest['agent'] ) && is_array( $manifest['agent'] ) ? $manifest['agent'] : array();
		$config = $agent['agent_config']['intelligence_wiki_brain'] ?? null;
		if ( ! is_array( $config ) || 'wiki_brain' !== (string) ( $config['bundle_type'] ?? '' ) ) {
			continue;
		}

		$root = sanitize_title( (string) ( $config['root'] ?? '' ) );
		if ( '' === $root ) {
			continue;
		}

		$config['root']           = $root;
		$config['slug']           = (string) ( $config['slug'] ?? $root );
		$config['agent']          = sanitize_title( (string) ( $config['agent'] ?? $agent['slug'] ?? '' ) );
		$config['display_title']  = (string) ( $config['display_title'] ?? $agent['label'] ?? '' );
		$config['description']    = (string) ( $config['description'] ?? $agent['description'] ?? '' );
		$config['bundle_version'] = (string) ( $config['bundle_version'] ?? $manifest['bundle_version'] ?? '' );

		$definitions[ $root ] = $config;
	}

	return $definitions;
}

/**
 * Load wiki brain definitions from installed Data Machine agents.
 *
 * Reads every agent whose `agent_config.intelligence_wiki_brain.bundle_type`
 * is `wiki_brain` and returns the same shape as
 * `intelligence_bundled_wiki_brain_definitions()`. The agents table is the
 * authoritative source for externally installed brains: bundles installed via
 * `wp datamachine agents install <bundle>` write the full
 * `intelligence_wiki_brain` block to the agent row, so discovery can pick
 * them up without scanning disk.
 *
 * Tests can supply mock agent rows by hooking the
 * `intelligence_installed_wiki_brain_agents` filter; default behavior queries
 * `\DataMachine\Core\Database\Agents\Agents::get_all()` when the class is
 * available. Agents whose root collides with a plugin-supplied brain are
 * skipped so plugin-bundled definitions remain authoritative — see
 * `intelligence_bundled_wiki_brains()`.
 *
 * @return array<string,array> Brain definitions keyed by root slug.
 */
function intelligence_installed_wiki_brain_definitions( bool $reset_cache = false ): array {
	static $definitions = null;

	if ( $reset_cache ) {
		$definitions = null;
		return array();
	}

	if ( is_array( $definitions ) ) {
		return $definitions;
	}

	$definitions = array();
	$agents      = intelligence_installed_wiki_brain_agent_rows();

	foreach ( $agents as $agent ) {
		$config = $agent['agent_config']['intelligence_wiki_brain'] ?? null;
		if ( ! is_array( $config ) || 'wiki_brain' !== (string) ( $config['bundle_type'] ?? '' ) ) {
			continue;
		}

		$root = sanitize_title( (string) ( $config['root'] ?? '' ) );
		if ( '' === $root ) {
			continue;
		}

		if ( isset( $definitions[ $root ] ) ) {
			continue;
		}

		$config['root']           = $root;
		$config['slug']           = (string) ( $config['slug'] ?? $root );
		$config['agent']          = sanitize_title( (string) ( $config['agent'] ?? $agent['agent_slug'] ?? '' ) );
		$config['display_title']  = (string) ( $config['display_title'] ?? $agent['agent_name'] ?? '' );
		$config['description']    = (string) ( $config['description'] ?? $agent['agent_description'] ?? '' );
		$config['bundle_version'] = (string) ( $config['bundle_version'] ?? '' );

		$definitions[ $root ] = $config;
	}

	return $definitions;
}

/**
 * Return raw agent rows used by installed-brain discovery.
 *
 * Default implementation queries the Data Machine agents table directly.
 * Tests and integrators can short-circuit discovery via the
 * `intelligence_installed_wiki_brain_agents` filter.
 *
 * @return array<int,array<string,mixed>>
 */
function intelligence_installed_wiki_brain_agent_rows(): array {
	$rows = null;

	/**
	 * Filter the agent rows scanned for installed wiki brain definitions.
	 *
	 * Return an array of agent rows (with decoded `agent_config`) to bypass
	 * the default Data Machine query — primarily useful for tests.
	 *
	 * @param array<int,array<string,mixed>>|null $rows Agent rows or null to query DM.
	 */
	$filtered = apply_filters( 'intelligence_installed_wiki_brain_agents', $rows );
	if ( is_array( $filtered ) ) {
		return $filtered;
	}

	if ( ! class_exists( '\\DataMachine\\Core\\Database\\Agents\\Agents' ) ) {
		return array();
	}

	$agents = new \DataMachine\Core\Database\Agents\Agents();
	$rows   = intelligence_bundled_wiki_call_object_method_if_exists( $agents, 'get_all' );

	return is_array( $rows ) ? $rows : array();
}

/**
 * Call an optional object method without coupling static analysis to external stubs.
 *
 * @param object $target Object to inspect.
 * @param string $method Method name.
 * @param array  $args   Positional arguments.
 * @return mixed|null
 */
function intelligence_bundled_wiki_call_object_method_if_exists( object $target, string $method, array $args = array() ) {
	if ( ! method_exists( $target, $method ) ) {
		return null;
	}

	return $target->{$method}( ...$args );
}

/**
 * Read and decode a package manifest.
 *
 * @param string $manifest_path Absolute manifest path.
 * @return array<string,mixed>
 */
function intelligence_bundled_wiki_brain_read_manifest( string $manifest_path ): array {
	if ( ! is_file( $manifest_path ) ) {
		return array();
	}

	$raw = file_get_contents( $manifest_path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Reads bundled plugin setup manifests from disk.
	if ( ! is_string( $raw ) || '' === $raw ) {
		return array();
	}

	$decoded = json_decode( $raw, true );
	return is_array( $decoded ) ? $decoded : array();
}

intelligence_register_bundled_wiki_brains();
