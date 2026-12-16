<?php
/**
 * Bundle extras → wiki import bridge.
 *
 * Listens for the Data Machine `datamachine_bundle_install_succeeded`
 * action (DM #1828) and, when the installed agent is a wiki brain AND
 * the bundle carried a `wiki/` extras subtree, stages those markdown
 * files in a tempdir and runs the existing markdown-folder importer
 * under the brain's declared root.
 *
 * The hook contract (DM-side):
 *
 *     do_action(
 *         'datamachine_bundle_install_succeeded',
 *         int    $agent_id,
 *         string $slug,
 *         array  $bundle_metadata, // bundle_slug, bundle_version, ...
 *         array  $extras,           // map of <key> => <key>/path => contents
 *         array  $context           // is_upgrade, summary
 *     );
 *
 * DM has already validated that every path in `$extras['wiki']` starts
 * with `wiki/`, contains no `..` segments, and is not absolute. Contents
 * are guaranteed strings. We only need to:
 *
 *   1. Skip when there is no `wiki/` extras key or the agent isn't a
 *      wiki brain (`agent_config.intelligence_wiki_brain.bundle_type
 *      === 'wiki_brain'`).
 *   2. Stage the files in a tempdir (the markdown-folder adapter reads
 *      from disk).
 *   3. Invoke `Intelligence_Wiki_Import_Ability::execute()` with
 *      `source=markdown-folder`, `parent=<brain_root>`, `preview=false`.
 *      Bundle install is a deliberate user action — adding an approval
 *      gate would just create friction.
 *   4. Clean up the tempdir even on failure.
 *
 * Listener failures are logged and swallowed. DM ignores listener
 * exceptions and won't roll back the install, so any error here is the
 * consumer's problem to surface. Logging routes through DM's
 * `datamachine_log` action (the same channel the bundle installer
 * uses for its own listener errors) so all bundle-related events land
 * in the same log stream.
 *
 * @package Intelligence
 * @since   0.25.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-intelligence-wiki-public-read-policy.php';

add_action(
	'datamachine_bundle_install_succeeded',
	'intelligence_bundle_extras_import_wiki',
	10,
	5
);

add_filter(
	'datamachine_bundle_export_extras',
	'intelligence_bundle_export_wiki_extras',
	10,
	3
);

/**
 * Add a wiki brain's generated wiki subtree to Data Machine bundle extras.
 *
 * Data Machine owns the generic extras transport. Intelligence owns the
 * semantics of the `wiki/` tree: when a package-backed agent declares an
 * `intelligence_wiki_brain` config, exporting that agent includes the wiki
 * posts below its configured root as reviewable markdown files. Re-installing
 * the bundle on another site goes through the import listener in this file.
 *
 * @param array<string,array<string,string>> $extras Existing extras map.
 * @param int                                $agent_id Agent ID being exported.
 * @param array                              $agent Agent row.
 * @return array<string,array<string,string>> Extras map with `wiki/` files added when applicable.
 */
function intelligence_bundle_export_wiki_extras( array $extras, int $agent_id, array $agent ): array {
	unset( $agent_id );

	$config = $agent['agent_config']['intelligence_wiki_brain'] ?? null;
	if ( ! is_array( $config ) || 'wiki_brain' !== (string) ( $config['bundle_type'] ?? '' ) ) {
		return $extras;
	}

	$root = sanitize_title( (string) ( $config['root'] ?? '' ) );
	if ( '' === $root ) {
		return $extras;
	}

	$files = intelligence_collect_wiki_export_files_for_root( $root );
	if ( empty( $files ) ) {
		return $extras;
	}

	$existing       = is_array( $extras['wiki'] ?? null ) ? $extras['wiki'] : array();
	$extras['wiki'] = array_merge( $existing, $files );
	ksort( $extras['wiki'], SORT_STRING );

	return $extras;
}

/**
 * Collect markdown export files for a wiki root subtree.
 *
 * File paths are rooted at `wiki/<root>/...` so Data Machine can carry them as
 * opaque extras and the install listener can strip the root before importing
 * under the target brain root. The root page itself is skipped because the
 * markdown-folder importer creates children beneath `parent=<root>`; exporting
 * the root article as a file would round-trip as a duplicate child page.
 *
 * @param string $root Wiki root slug/path.
 * @return array<string,string> Map of `wiki/<path>.md` => markdown contents.
 */
function intelligence_collect_wiki_export_files_for_root( string $root ): array {
	$root = trim( sanitize_title( $root ), '/' );
	if ( '' === $root || ! class_exists( 'Intelligence_Wiki_Helpers' ) ) {
		return array();
	}

	$root_id = Intelligence_Wiki_Helpers::resolve_article_id( $root );
	if ( is_wp_error( $root_id ) || (int) $root_id <= 0 ) {
		return array();
	}

	$ids = Intelligence_Wiki_Helpers::expand_parent_subtree( (int) $root_id );
	if ( empty( $ids ) ) {
		return array();
	}

	$posts = get_posts(
		array(
			'post_type'      => 'wiki',
			'post_status'    => 'any',
			'post__in'       => array_map( 'intval', $ids ),
			'posts_per_page' => -1,
			'orderby'        => 'ID',
			'order'          => 'ASC',
		)
	);

	$files = array();
	foreach ( $posts as $post ) {
		$path = trim( Intelligence_Wiki_Helpers::build_path( $post ), '/' );
		if ( '' === $path || $path === $root || ! str_starts_with( $path, $root . '/' ) ) {
			continue;
		}
		// Pages citing sources the exporting principal may not read stay out of the bundle.
		if ( ! Intelligence_Wiki_Public_Read_Policy::can_read_wiki_post_sources( (int) $post->ID ) ) {
			continue;
		}

		$files[ 'wiki/' . $path . '.md' ] = intelligence_format_wiki_export_markdown( $post, $path );
	}

	ksort( $files, SORT_STRING );
	return $files;
}

/**
 * Format one wiki post as reviewable markdown with minimal frontmatter.
 *
 * @param WP_Post $post Wiki post.
 * @param string  $path Canonical wiki slug path.
 * @return string Markdown payload.
 */
function intelligence_format_wiki_export_markdown( WP_Post $post, string $path ): string {
	$frontmatter = array(
		'title'  => (string) $post->post_title,
		'slug'   => (string) $post->post_name,
		'path'   => $path,
		'status' => (string) $post->post_status,
	);

	$lines = array( '---' );
	foreach ( $frontmatter as $key => $value ) {
		$lines[] = $key . ': ' . intelligence_yaml_quote_scalar( $value );
	}
	$lines[] = '---';
	$lines[] = '';
	$content = (string) $post->post_content;
	if ( class_exists( 'Intelligence_Wiki_Format' ) ) {
		$content = Intelligence_Wiki_Format::sanitize_markdown( $content );
	}
	$lines[] = rtrim( $content );
	$lines[] = '';

	return implode( "\n", $lines );
}

/**
 * Quote a scalar for the tiny YAML subset emitted by wiki exports.
 *
 * @param string $value Raw value.
 * @return string Double-quoted scalar.
 */
function intelligence_yaml_quote_scalar( string $value ): string {
	return '"' . str_replace( array( '\\', '"' ), array( '\\\\', '\\"' ), $value ) . '"';
}

/**
 * Handle a successful bundle install: import bundle-carried wiki extras.
 *
 * @param int    $agent_id        Newly installed/upgraded agent ID.
 * @param string $slug            Agent slug (unused — kept for hook signature).
 * @param array  $bundle_metadata Bundle metadata (unused — kept for hook signature).
 * @param array  $extras          Map of extras-tree name => file map.
 * @param array  $context         is_upgrade flag, summary.
 */
function intelligence_bundle_extras_import_wiki(
	int $agent_id,
	string $slug,
	array $bundle_metadata,
	array $extras,
	array $context
): void {
	unset( $slug, $bundle_metadata );

	if ( empty( $extras['wiki'] ) || ! is_array( $extras['wiki'] ) ) {
		return;
	}

	$brain_root = intelligence_resolve_wiki_brain_root_for_agent( $agent_id );
	if ( '' === $brain_root ) {
		// Not a wiki brain — silently skip. A non-brain bundle that
		// happens to carry an unrelated `wiki/` extra isn't ours.
		return;
	}

	// The wiki-upsert ability requires `edit_pages` (see
	// Intelligence_Wiki_Ability_Base::build_permission_callback). The
	// bundle install hook fires in whatever context Data Machine ran
	// in — typically WP-CLI as user 0, which fails the permission
	// check and turns every per-entity upsert into an error. Resolve
	// the agent owner (with a first-admin fallback) and elevate the
	// current user for the duration of the import, restoring the
	// previous user when we're done.
	$owner_id = intelligence_resolve_bundle_install_owner( $agent_id );
	if ( $owner_id <= 0 ) {
		do_action(
			'datamachine_log',
			'error',
			'Intelligence: no eligible user found to elevate for bundle wiki import; skipping import.',
			array(
				'agent_id'   => $agent_id,
				'root'       => $brain_root,
				'file_count' => count( $extras['wiki'] ),
			)
		);
		return;
	}

	$previous_user_id = get_current_user_id();
	wp_set_current_user( $owner_id );

	$tempdir = null;
	try {
		$tempdir = intelligence_stage_wiki_extras( $extras['wiki'], $brain_root );
		if ( null === $tempdir ) {
			do_action(
				'datamachine_log',
				'error',
				'Intelligence: failed to stage bundle wiki extras to tempdir.',
				array(
					'agent_id'   => $agent_id,
					'root'       => $brain_root,
					'file_count' => count( $extras['wiki'] ),
				)
			);
			return;
		}

		$result = intelligence_run_bundle_wiki_import(
			$tempdir,
			$brain_root,
			(bool) ( $context['is_upgrade'] ?? false )
		);

		if ( empty( $result['success'] ) ) {
			do_action(
				'datamachine_log',
				'error',
				'Intelligence: bundle wiki extras import returned failure.',
				array(
					'agent_id' => $agent_id,
					'root'     => $brain_root,
					'message'  => (string) ( $result['message'] ?? '' ),
				)
			);
			return;
		}

		do_action(
			'datamachine_log',
			'info',
			'Intelligence: imported bundle-carried wiki extras.',
			array(
				'agent_id'   => $agent_id,
				'root'       => $brain_root,
				'is_upgrade' => (bool) ( $context['is_upgrade'] ?? false ),
				'owner_id'   => $owner_id,
				'results'    => $result['results'] ?? array(),
			)
		);
	} catch ( \Throwable $e ) {
		do_action(
			'datamachine_log',
			'error',
			'Intelligence: bundle wiki extras import threw.',
			array(
				'agent_id'    => $agent_id,
				'root'        => $brain_root,
				'error'       => $e->getMessage(),
				'error_class' => get_class( $e ),
			)
		);
	} finally {
		wp_set_current_user( $previous_user_id );
		if ( null !== $tempdir ) {
			intelligence_cleanup_temp_dir( $tempdir );
		}
	}
}

/**
 * Resolve the user ID to elevate to for a bundle wiki import.
 *
 * Priority order:
 *
 *   1. Agent row's `owner_id` — the user who installed the agent.
 *      Only honored when that user can `edit_pages` (the capability
 *      the wiki-upsert ability requires).
 *   2. First administrator who can `edit_pages` — covers programmatic
 *      install paths (REST, MCP, CLI without `--user`) where there
 *      is no established user OR the agent owner has been demoted.
 *   3. `0` — caller skips the import and logs an error. Failing
 *      silently is worse than telling the operator that the install
 *      hook ran but the import was skipped.
 *
 * Tests can short-circuit the resolution by hooking the
 * `intelligence_bundle_extras_install_owner` filter — return a
 * positive int to bypass DM's agents-repo lookup entirely. Returning
 * `0` (or any non-int) falls through to the default chain.
 *
 * @since 1.0.0
 *
 * @param int $agent_id Agent ID being installed/upgraded.
 * @return int User ID to elevate to, or 0 when none is eligible.
 */
function intelligence_resolve_bundle_install_owner( int $agent_id ): int {
	/**
	 * Filter the resolved bundle install owner user ID.
	 *
	 * Return a positive integer to bypass the default DM agents-repo
	 * lookup and admin fallback. Primarily a test seam.
	 *
	 * @param int|null $user_id  Resolved user ID, or null to fall through.
	 * @param int      $agent_id Agent ID being resolved.
	 */
	$filtered = apply_filters( 'intelligence_bundle_extras_install_owner', null, $agent_id );
	if ( is_int( $filtered ) ) {
		return $filtered > 0 ? $filtered : 0;
	}

	$owner = 0;
	if ( $agent_id > 0 && class_exists( '\\DataMachine\\Core\\Database\\Agents\\Agents' ) ) {
		$agents = new \DataMachine\Core\Database\Agents\Agents();
		$agent  = intelligence_bundle_extras_call_object_method_if_exists( $agents, 'get_agent', array( $agent_id ) );
		if ( is_array( $agent ) ) {
			$owner = (int) ( $agent['owner_id'] ?? 0 );
		}
	}

	if ( $owner > 0 ) {
		$user = get_user_by( 'id', $owner );
		if ( $user && user_can( $user, 'edit_pages' ) ) {
			return $owner;
		}
	}

	// Fallback: first admin who can edit pages.
	$admins = get_users(
		array(
			'role'   => 'administrator',
			'number' => 5,
			'fields' => array( 'ID' ),
		)
	);
	foreach ( $admins as $admin ) {
		$admin_id = (int) ( is_object( $admin ) ? ( $admin->ID ?? 0 ) : $admin );
		if ( $admin_id <= 0 ) {
			continue;
		}
		if ( user_can( $admin_id, 'edit_pages' ) ) {
			return $admin_id;
		}
	}

	return 0;
}

/**
 * Resolve the wiki brain root for an agent ID.
 *
 * Reads `agent_config.intelligence_wiki_brain.root` from the Data
 * Machine agents table when the row's `bundle_type` is `wiki_brain`.
 * Returns an empty string when DM is unavailable, the agent doesn't
 * exist, or the agent isn't a wiki brain.
 *
 * Tests can short-circuit the lookup by hooking the
 * `intelligence_bundle_extras_brain_root` filter — return the brain
 * root slug to bypass DM's agents repo entirely.
 *
 * @param int $agent_id Agent ID.
 * @return string Brain root slug, or '' when not a wiki brain.
 */
function intelligence_resolve_wiki_brain_root_for_agent( int $agent_id ): string {
	/**
	 * Filter the resolved brain root for a bundle-installed agent.
	 *
	 * Return a non-null string to bypass the default DM agents-repo
	 * lookup. Primarily a test seam.
	 *
	 * @param string|null $root     Brain root slug, or null to fall through.
	 * @param int         $agent_id Agent ID being resolved.
	 */
	$filtered = apply_filters( 'intelligence_bundle_extras_brain_root', null, $agent_id );
	if ( is_string( $filtered ) ) {
		return sanitize_title( $filtered );
	}

	if ( $agent_id <= 0 ) {
		return '';
	}

	if ( ! class_exists( '\\DataMachine\\Core\\Database\\Agents\\Agents' ) ) {
		return '';
	}

	$agents = new \DataMachine\Core\Database\Agents\Agents();
	$agent  = intelligence_bundle_extras_call_object_method_if_exists( $agents, 'get_agent', array( $agent_id ) );
	if ( ! is_array( $agent ) ) {
		return '';
	}

	$config = $agent['agent_config']['intelligence_wiki_brain'] ?? null;
	if ( ! is_array( $config ) ) {
		return '';
	}

	if ( 'wiki_brain' !== (string) ( $config['bundle_type'] ?? '' ) ) {
		return '';
	}

	return sanitize_title( (string) ( $config['root'] ?? '' ) );
}

/**
 * Call an optional object method without coupling static analysis to external stubs.
 *
 * @param object $target Object to inspect.
 * @param string $method Method name.
 * @param array  $args   Positional arguments.
 * @return mixed|null
 */
function intelligence_bundle_extras_call_object_method_if_exists( object $target, string $method, array $args = array() ) {
	if ( ! method_exists( $target, $method ) ) {
		return null;
	}

	return $target->{$method}( ...$args );
}

/**
 * Stage a `wiki/<path> => contents` map to a fresh tempdir.
 *
 * Strips the `wiki/<brain-root>/` prefix when present so the importer
 * sees a clean root: the markdown-folder adapter walks `$tempdir`
 * directly and uses each file's relative directory as its parent path.
 * The brain root is passed separately as the importer's `parent` option.
 *
 * Returns the absolute tempdir path on success, or null on any
 * filesystem failure. Caller is responsible for cleanup via
 * {@see intelligence_cleanup_temp_dir()}.
 *
 * @param array<string,string> $files      Map of `wiki/<rel>` => contents.
 * @param string               $brain_root Wiki brain root slug.
 * @return string|null
 */
function intelligence_stage_wiki_extras( array $files, string $brain_root ): ?string {
	if ( empty( $files ) ) {
		return null;
	}

	// wp_tempnam returns a *file* path; we need a directory.
	$tempfile = wp_tempnam( 'intelligence-bundle-wiki-' );
	if ( '' === $tempfile ) {
		return null;
	}

	if ( file_exists( $tempfile ) ) {
		wp_delete_file( $tempfile );
	}

	if ( ! wp_mkdir_p( $tempfile ) ) {
		return null;
	}

	foreach ( $files as $relative_path => $contents ) {
		$relative_path = (string) $relative_path;
		$contents      = (string) $contents;

		// DM has validated paths start with `wiki/` and contain no
		// `..`/absolute segments, but defend in depth: the listener
		// must not write outside the tempdir if the contract ever
		// regresses.
		if ( ! str_starts_with( $relative_path, 'wiki/' ) ) {
			continue;
		}

		$root_prefix = 'wiki/' . trim( $brain_root, '/' ) . '/';
		$clean_path  = str_starts_with( $relative_path, $root_prefix )
			? substr( $relative_path, strlen( $root_prefix ) )
			: substr( $relative_path, strlen( 'wiki/' ) );
		if ( '' === $clean_path ) {
			continue;
		}

		if ( false !== strpos( $clean_path, '..' ) ) {
			continue;
		}

		$abs = $tempfile . '/' . $clean_path;
		$dir = dirname( $abs );
		if ( ! wp_mkdir_p( $dir ) ) {
			return null;
		}

		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Writing to a freshly created tempdir; WP_Filesystem isn't initialized in install hook context.
		$written = file_put_contents( $abs, $contents );
		if ( false === $written ) {
			return null;
		}
	}

	return $tempfile;
}

/**
 * Invoke the existing markdown-folder importer over a staged tempdir.
 *
 * Calls {@see Intelligence_Wiki_Import_Ability::execute()} directly
 * with `preview=false` so the import applies in-place. The ability
 * already handles upsert-vs-create dedup via `source_id`/`source_hash`
 * provenance meta, so re-installs and upgrades update existing
 * articles instead of duplicating them — no extra logic here.
 *
 * @param string $tempdir    Absolute path to the staged wiki tree.
 * @param string $brain_root Wiki brain root slug.
 * @param bool   $is_upgrade Whether this is a bundle upgrade (kept for future use).
 * @return array Result from the import ability's execute() — same shape as direct apply.
 */
function intelligence_run_bundle_wiki_import( string $tempdir, string $brain_root, bool $is_upgrade ): array {
	unset( $is_upgrade );

	if ( ! class_exists( 'Intelligence_Wiki_Import_Ability' ) ) {
		return array(
			'success' => false,
			'message' => 'Intelligence_Wiki_Import_Ability is not loaded.',
		);
	}

	// The staged tempdir is plugin-owned, so it bypasses the import-directory
	// restriction that applies to network-facing callers.
	return Intelligence_Wiki_Import_Ability::execute_trusted(
		array(
			'source'  => 'markdown-folder',
			'path'    => $tempdir,
			'parent'  => $brain_root,
			'preview' => false,
			'status'  => 'publish',
		)
	);
}

/**
 * Recursively delete a tempdir and its contents.
 *
 * Defensive: bails out unless the path actually starts with the
 * system temp dir (no upward escape into the WordPress install). If
 * the staged path was relocated by a filter or symlink, we'd rather
 * leak the tempdir than risk a wider delete.
 *
 * @param string $dir Absolute directory path.
 */
function intelligence_cleanup_temp_dir( string $dir ): void {
	if ( '' === $dir || ! is_dir( $dir ) ) {
		return;
	}

	$real = realpath( $dir );
	if ( false === $real ) {
		return;
	}

	$temp_root = realpath( sys_get_temp_dir() );
	if ( false === $temp_root || 0 !== strpos( $real, $temp_root ) ) {
		return;
	}

	$entries = @scandir( $real ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Listing a doomed tempdir; failure means nothing to clean.
	if ( false === $entries ) {
		return;
	}

	foreach ( $entries as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}
		$path = $real . '/' . $entry;
		if ( is_dir( $path ) && ! is_link( $path ) ) {
			intelligence_cleanup_temp_dir( $path );
		} else {
			wp_delete_file( $path );
		}
	}

	// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged,WordPress.WP.AlternativeFunctions.file_system_operations_rmdir -- Best-effort tempdir teardown; WP_Filesystem isn't initialized in install hook context.
	@rmdir( $real );
}
