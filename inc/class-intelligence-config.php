<?php
/**
 * Intelligence Config
 *
 * Central accessor for per-agent intelligence configuration. Reads and writes
 * agent_config['intelligence'] on the Data Machine agent record. On a
 * WordPress-only install it uses the existing single-tenant
 * `intelligence_config` option. Data Machine records always take precedence
 * when the adapter is available; reads never migrate either representation.
 *
 * Agent resolution when no slug is provided:
 *   1. Bearer-token agent context (PermissionHelper::get_acting_agent_id())
 *   2. First agent with intelligence_kit: true in its agent_config
 *
 * @package Intelligence
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Config {
	private const OPTION_KEY = 'intelligence_config';

	/**
	 * Get the full intelligence config for an agent.
	 *
	 * @param string $agent_slug Agent slug. Auto-resolved if empty.
	 * @return array Intelligence config array with agent_slug injected.
	 */
	public static function get( string $agent_slug = '' ): array {
		$agent_slug = self::resolve_slug( $agent_slug );

		$agents_repo = self::agents_repo();
		if ( ! $agents_repo ) {
			$config = get_option( self::OPTION_KEY, array() );
			$config = is_array( $config ) ? $config : array();
			if ( '' !== $agent_slug ) {
				$config['agent_slug'] = $agent_slug;
			}
			return $config;
		}

		if ( empty( $agent_slug ) ) {
			return array();
		}

		$agent = $agents_repo->get_by_slug( $agent_slug );
		if ( ! $agent ) {
			return array();
		}

		$config               = $agent['agent_config']['intelligence'] ?? array();
		$config['agent_slug'] = $agent_slug;

		return $config;
	}

	/**
	 * Get a single config value.
	 *
	 * @param string $key        Config key.
	 * @param string $agent_slug Agent slug. Auto-resolved if empty.
	 * @param mixed  $default_value Default value.
	 * @return mixed
	 */
	public static function get_value( string $key, string $agent_slug = '', $default_value = '' ) {
		$config = self::get( $agent_slug );
		return $config[ $key ] ?? $default_value;
	}

	/**
	 * Merge updates into the agent's intelligence config.
	 *
	 * @param array  $updates    Partial config to merge.
	 * @param string $agent_slug Agent slug. Auto-resolved if empty.
	 * @return bool True on success.
	 */
	public static function update( array $updates, string $agent_slug = '' ): bool {
		$agent_slug = self::resolve_slug( $agent_slug );

		$agents_repo = self::agents_repo();
		if ( ! $agents_repo ) {
			$config = get_option( self::OPTION_KEY, array() );
			$config = is_array( $config ) ? $config : array();
			unset( $updates['agent_slug'] );
			$updates = self::restore_redacted( $updates, $config );
			$updated = update_option( self::OPTION_KEY, array_merge( $config, $updates ), false );
			if ( $updated ) {
				do_action( 'intelligence_config_updated', $agent_slug, $updates );
			}
			return $updated;
		}

		$agent = $agents_repo->get_by_slug( $agent_slug );
		if ( ! $agent ) {
			return false;
		}

		$agent_config = $agent['agent_config'] ?? array();
		$intelligence = $agent_config['intelligence'] ?? array();
		$updates      = self::restore_redacted( $updates, $intelligence );
		$intelligence = array_merge( $intelligence, $updates );

		// Never store agent_slug inside the config — it's the DB key.
		unset( $intelligence['agent_slug'] );

		$agent_config['intelligence'] = $intelligence;

		$updated = $agents_repo->update_agent( (int) $agent['agent_id'], array(
			'agent_config' => $agent_config,
		) );

		if ( $updated ) {
			/**
			 * Fires after Intelligence config is updated for an agent.
			 *
			 * Signals that state feeding the Intelligence AGENTS.md section has
			 * changed. Hooked to `datamachine_composable_invalidation_hooks` so
			 * on-disk composable files regenerate automatically.
			 *
			 * @since 1.0.0
			 *
			 * @param string $agent_slug Agent slug.
			 * @param array  $updates    Partial config that was merged in.
			 */
			do_action( 'intelligence_config_updated', $agent_slug, $updates );
		}

		return $updated;
	}

	/**
	 * Keep stored credentials where an update still carries redaction placeholders.
	 *
	 * @param array $updates Partial config update.
	 * @param array $stored  Stored intelligence config.
	 * @return array
	 */
	private static function restore_redacted( array $updates, array $stored ): array {
		if ( ! class_exists( 'Intelligence_Config_Redaction' ) || ! isset( $updates['context_servers'] ) || ! is_array( $updates['context_servers'] ) ) {
			return $updates;
		}

		$updates['context_servers'] = Intelligence_Config_Redaction::restore_servers( $updates['context_servers'], $stored['context_servers'] ?? array() );
		return $updates;
	}

	/**
	 * Resolve an agent slug using the fallback chain.
	 *
	 * 1. Explicit slug (pass-through)
	 * 2. Bearer-token agent context
	 * 3. First agent with intelligence_kit: true
	 *
	 * @param string $slug Explicit slug, or empty for auto-resolution.
	 * @return string Resolved agent slug, or empty string.
	 */
	public static function resolve_slug( string $slug = '' ): string {
		if ( ! empty( $slug ) ) {
			return $slug;
		}

		// Bearer-token agent context.
		if ( Intelligence_Runtime_Capabilities::has_data_machine()
			&& class_exists( '\DataMachine\Abilities\PermissionHelper' )
			&& \DataMachine\Abilities\PermissionHelper::in_agent_context()
		) {
			$agent_id = \DataMachine\Abilities\PermissionHelper::get_acting_agent_id();
			if ( $agent_id ) {
				$agents_repo = self::agents_repo();
				if ( $agents_repo ) {
					$agent = $agents_repo->get_agent( $agent_id );
					if ( $agent && ! empty( $agent['agent_slug'] ) ) {
						return $agent['agent_slug'];
					}
				}
			}
		}

		$default = self::default_slug();
		if ( '' !== $default ) {
			return $default;
		}

		$config = get_option( self::OPTION_KEY, array() );
		$config = is_array( $config ) ? $config : array();
		$slug   = isset( $config['agent_slug'] ) ? sanitize_key( (string) $config['agent_slug'] ) : '';

		return (string) apply_filters( 'intelligence_default_agent_slug', $slug );
	}

	/**
	 * Whether the current principal may target a caller-supplied agent slug.
	 *
	 * Entry points (abilities, REST routes, chat tools) call this before an
	 * explicit `agent_slug` selects another agent's config. Allowed when:
	 *
	 * - the slug is empty or the default/current agent (what `resolve_slug('')`
	 *   would pick anyway);
	 * - there is no Data Machine agent registry (single-tenant option config,
	 *   the slug selects nothing);
	 * - the request runs under WP-CLI (operator shell);
	 * - the caller holds `manage_options`, or Data Machine agent access to the
	 *   agent (owner, access grant, or agent manager).
	 *
	 * On multisite, an agent scoped to a different site additionally requires
	 * super admin. Network-wide agents (`site_scope` NULL) belong to every site.
	 *
	 * @param string $agent_slug Caller-supplied agent slug.
	 */
	public static function can_access_agent_slug( string $agent_slug ): bool {
		$agent_slug = trim( $agent_slug );
		if ( '' === $agent_slug ) {
			return true;
		}

		$agents_repo = self::agents_repo();
		if ( ! $agents_repo ) {
			return true;
		}

		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}

		if ( self::resolve_slug( '' ) === $agent_slug ) {
			return true;
		}

		$agent = $agents_repo->get_by_slug( $agent_slug );
		if ( ! is_array( $agent ) ) {
			return false;
		}

		if ( function_exists( 'is_multisite' ) && is_multisite() && ! ( function_exists( 'is_super_admin' ) && is_super_admin() ) ) {
			$site_scope = $agent['site_scope'] ?? null;
			if ( null !== $site_scope && '' !== $site_scope && (int) get_current_blog_id() !== (int) $site_scope ) {
				return false;
			}
		}

		if ( current_user_can( 'manage_options' ) ) {
			return true;
		}

		$agent_id = (int) ( $agent['agent_id'] ?? 0 );
		if ( $agent_id > 0 && class_exists( '\DataMachine\Abilities\PermissionHelper' ) ) {
			return (bool) \DataMachine\Abilities\PermissionHelper::can_access_agent( $agent_id );
		}

		return false;
	}

	/**
	 * Whether an agent's stored context servers may use privileged fields.
	 *
	 * Command, args, env, proxy and auth_provider fields start processes,
	 * route traffic or forward site-level credentials. Agent config can be
	 * written outside Intelligence's validated save path, and agent access
	 * (including ownership) does not imply the config was authored by someone
	 * allowed to set those fields. They are honoured only when the agent
	 * owner may manage process fields (`manage_options`, or
	 * `manage_network_options` on multisite). Independent of the caller and of
	 * WP-CLI: the question is who authored the config, not who runs it.
	 *
	 * The single-tenant option store (no Data Machine registry) is written
	 * only through Intelligence's validated save path and stays trusted.
	 *
	 * @param string $agent_slug Agent slug. Auto-resolved if empty.
	 */
	public static function allows_privileged_servers( string $agent_slug = '' ): bool {
		$agents_repo = self::agents_repo();
		if ( ! $agents_repo ) {
			return true;
		}

		$agent_slug = self::resolve_slug( $agent_slug );
		$agent      = '' !== $agent_slug ? $agents_repo->get_by_slug( $agent_slug ) : null;
		if ( ! is_array( $agent ) ) {
			return false;
		}

		if ( ! class_exists( 'Intelligence_Command_Server_Policy' ) ) {
			require_once __DIR__ . '/class-intelligence-command-server-policy.php';
		}

		$allowed = Intelligence_Command_Server_Policy::user_can_manage_process_fields( (int) ( $agent['owner_id'] ?? 0 ) );

		/**
		 * Filters whether an agent's context servers may use privileged fields.
		 *
		 * Defaults to true only when the agent owner holds `manage_options`
		 * (`manage_network_options` on multisite).
		 *
		 * @since 1.1.6
		 *
		 * @param bool   $allowed    Whether command, proxy and auth_provider fields are honoured.
		 * @param string $agent_slug Agent slug.
		 * @param array  $agent      Data Machine agent record.
		 */
		return (bool) apply_filters( 'intelligence_agent_allows_privileged_servers', $allowed, $agent_slug, $agent );
	}

	/**
	 * Return a WP_Error when the caller may not target the given agent slug.
	 *
	 * @param string $agent_slug Caller-supplied agent slug.
	 * @return WP_Error|null Null when allowed.
	 */
	public static function agent_slug_error( string $agent_slug ): ?WP_Error {
		if ( self::can_access_agent_slug( $agent_slug ) ) {
			return null;
		}

		return new WP_Error(
			'intelligence_agent_forbidden',
			'You are not allowed to use this agent.',
			array( 'status' => 403 )
		);
	}

	/**
	 * Find the first agent with intelligence_kit: true.
	 *
	 * @return string Agent slug, or empty string.
	 */
	public static function default_slug(): string {
		$agents_repo = self::agents_repo();
		if ( ! $agents_repo ) {
			return '';
		}

		$agents = $agents_repo->get_all();

		foreach ( $agents as $agent ) {
			$config = $agent['agent_config'] ?? array();
			if ( ! empty( $config['intelligence_kit'] ) ) {
				return $agent['agent_slug'] ?? '';
			}
		}

		return '';
	}

	/**
	 * Get the agent_id for a resolved slug.
	 *
	 * @param string $agent_slug Agent slug. Auto-resolved if empty.
	 * @return int Agent ID, or 0.
	 */
	public static function agent_id( string $agent_slug = '' ): int {
		$agent_slug = self::resolve_slug( $agent_slug );

		if ( empty( $agent_slug ) ) {
			return 0;
		}

		$agents_repo = self::agents_repo();
		if ( ! $agents_repo ) {
			return 0;
		}

		$agent = $agents_repo->get_by_slug( $agent_slug );
		return $agent ? (int) $agent['agent_id'] : 0;
	}

	/**
	 * Get the Agents repository instance.
	 *
	 * @return \DataMachine\Core\Database\Agents\Agents|null
	 */
	private static function agents_repo() {
		if ( ! Intelligence_Runtime_Capabilities::has_data_machine()
			|| ! class_exists( '\DataMachine\Core\Database\Agents\Agents' ) ) {
			return null;
		}

		return new \DataMachine\Core\Database\Agents\Agents();
	}
}
