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
