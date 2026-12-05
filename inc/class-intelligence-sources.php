<?php
/**
 * Intelligence Sources Registry
 *
 * Centralized registry for context server data providers and typed
 * subscriptions. Provider metadata is discovered dynamically from
 * context server; active subscriptions are stored per-agent via
 * Intelligence_Config.
 *
 * @package Intelligence
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Sources {

	/**
	 * Return all known providers with metadata.
	 *
	 * Reads from the cached context server provider list. Falls back to
	 * configured subscription providers if no cache exists.
	 *
	 * @param string $agent_slug Agent slug. Auto-resolved if empty.
	 * @return array<string, array{label: string, read_resolvers?: array<int, array>}>
	 */
	public static function all( string $agent_slug = '' ): array {
		$agent_slug = Intelligence_Config::resolve_slug( $agent_slug );
		$cached     = get_transient( 'intelligence_context_providers_' . $agent_slug );

		if ( is_array( $cached ) && ! empty( $cached ) ) {
			return apply_filters( 'intelligence_sources', $cached );
		}

		$providers = array();
		foreach ( self::configured( $agent_slug ) as $slug ) {
			$providers[ $slug ] = array( 'label' => self::label_from_slug( $slug ) );
		}

		return apply_filters( 'intelligence_sources', $providers );
	}

	/**
	 * Return all known provider slugs.
	 *
	 * @param string $agent_slug Agent slug. Auto-resolved if empty.
	 * @return string[]
	 */
	public static function slugs( string $agent_slug = '' ): array {
		return array_keys( self::all( $agent_slug ) );
	}

	/**
	 * Return unique provider slugs from active subscriptions.
	 *
	 * @param string $agent_slug Agent slug. Auto-resolved if empty.
	 * @return string[]
	 */
	public static function configured( string $agent_slug = '' ): array {
		$subscriptions = self::configured_subscriptions( $agent_slug );

		if ( empty( $subscriptions ) ) {
			return array();
		}

		$providers = array_unique( array_column( $subscriptions, 'provider' ) );

		return array_values( $providers );
	}

	/**
	 * Return all subscription objects from intelligence config.
	 *
	 * @param string $agent_slug Agent slug. Auto-resolved if empty.
	 * @return array<int, array{provider: string, type: string, target: string}>
	 */
	public static function configured_subscriptions( string $agent_slug = '' ): array {
		$config        = Intelligence_Config::get( $agent_slug );
		$subscriptions = $config['subscriptions'] ?? array();

		return ! empty( $subscriptions ) ? array_values( $subscriptions ) : array();
	}

	/**
	 * Return subscriptions filtered by provider.
	 *
	 * @param string $provider   Provider slug.
	 * @param string $agent_slug Agent slug. Auto-resolved if empty.
	 * @return array<int, array{provider: string, type: string, target: string}>
	 */
	public static function subscriptions_for( string $provider, string $agent_slug = '' ): array {
		$subscriptions = self::configured_subscriptions( $agent_slug );

		return array_values(
			array_filter(
				$subscriptions,
				fn( array $sub ) => $sub['provider'] === $provider
			)
		);
	}

	/**
	 * Add a subscription and persist to config.
	 *
	 * @param string $provider   Provider slug.
	 * @param string $type       Subscription type (channel, user, keyword, blog, repo).
	 * @param string $target     Target identifier.
	 * @param string $agent_slug Agent slug. Auto-resolved if empty.
	 * @return bool True if added (false if duplicate).
	 */
	public static function add_subscription( string $provider, string $type, string $target, string $agent_slug = '' ): bool {
		$config        = Intelligence_Config::get( $agent_slug );
		$subscriptions = $config['subscriptions'] ?? array();

		foreach ( $subscriptions as $sub ) {
			if ( $sub['provider'] === $provider && $sub['type'] === $type && $sub['target'] === $target ) {
				return false;
			}
		}

		$subscriptions[] = array(
			'provider' => sanitize_text_field( $provider ),
			'type'     => sanitize_text_field( $type ),
			'target'   => sanitize_text_field( $target ),
		);

		Intelligence_Config::update( array( 'subscriptions' => $subscriptions ), $agent_slug );

		/**
		 * Fires after a subscription is added.
		 *
		 * Signals that state feeding the Intelligence AGENTS.md section has
		 * changed. Hooked to `datamachine_composable_invalidation_hooks` so
		 * on-disk composable files regenerate automatically.
		 *
		 * @since 1.0.0
		 *
		 * @param string $provider   Provider slug.
		 * @param string $type       Subscription type.
		 * @param string $target     Target identifier.
		 * @param string $agent_slug Resolved agent slug.
		 */
		do_action( 'intelligence_subscriptions_updated', $provider, $type, $target, $agent_slug );

		return true;
	}

	/**
	 * Remove a subscription and persist to config.
	 *
	 * @param string $provider   Provider slug.
	 * @param string $type       Subscription type.
	 * @param string $target     Target identifier.
	 * @param string $agent_slug Agent slug. Auto-resolved if empty.
	 * @return bool True if removed (false if not found).
	 */
	public static function remove_subscription( string $provider, string $type, string $target, string $agent_slug = '' ): bool {
		$config        = Intelligence_Config::get( $agent_slug );
		$subscriptions = $config['subscriptions'] ?? array();
		$found         = false;

		$subscriptions = array_values(
			array_filter(
				$subscriptions,
				function ( array $sub ) use ( $provider, $type, $target, &$found ) {
					if ( $sub['provider'] === $provider && $sub['type'] === $type && $sub['target'] === $target ) {
						$found = true;
						return false;
					}
					return true;
				}
			)
		);

		if ( ! $found ) {
			return false;
		}

		Intelligence_Config::update( array( 'subscriptions' => $subscriptions ), $agent_slug );

		/** This action is documented in inc/class-intelligence-sources.php */
		do_action( 'intelligence_subscriptions_updated', $provider, $type, $target, $agent_slug );

		return true;
	}

	/**
	 * Cache discovered providers from context server.
	 *
	 * @param string[] $provider_slugs Context server provider names.
	 * @param string   $agent_slug     Agent slug. Auto-resolved if empty.
	 */
	public static function cache_providers( array $provider_slugs, string $agent_slug = '' ): void {
		$agent_slug = Intelligence_Config::resolve_slug( $agent_slug );
		$providers  = array();

		foreach ( $provider_slugs as $slug ) {
			$providers[ $slug ] = array( 'label' => self::label_from_slug( $slug ) );
		}

		set_transient( 'intelligence_context_providers_' . $agent_slug, $providers, DAY_IN_SECONDS );
	}

	/**
	 * Return the label for a source slug.
	 *
	 * @param string $source Provider slug.
	 * @return string Label, or generated from slug if unknown.
	 */
	public static function label_for( string $source ): string {
		$providers = self::all();

		return $providers[ $source ]['label'] ?? self::label_from_slug( $source );
	}

	/**
	 * Generate a human-readable label from a provider slug.
	 *
	 * @param string $slug Provider slug.
	 * @return string Generated label.
	 */
	private static function label_from_slug( string $slug ): string {
		return ucwords( str_replace( array( '-', '_' ), ' ', $slug ) );
	}
}
