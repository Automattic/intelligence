<?php
/**
 * Per-provider host allowlist for source URL hydration.
 *
 * MCP fetch steps hydrate result items from the source URL each item
 * reports. Hydration only reads URLs whose host is on the allowlist for
 * the context server (and provider) that returned the item:
 *
 *   - `hydration_hosts` on the context server config, either a list that
 *     applies to every provider on the server or a map of provider slug
 *     (or `*`) to a list. Entries are exact hosts or `*.domain` wildcards.
 *   - When unset, the host of the server's own configured `url`. Servers
 *     without a URL (stdio) allow no hosts until configured.
 *   - The `intelligence_provider_hydration_hosts` filter can override the
 *     resolved list.
 *
 * @package Intelligence\Read
 * @since 1.1.4
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../class-intelligence-config-values.php';

/**
 * Resolves and evaluates hydration host allowlists.
 *
 * @since 1.1.4
 */
final class Intelligence_Read_Host_Allowlist {

	/**
	 * Resolve the hydration host patterns for a server and provider.
	 *
	 * @param string $server_key    Context server key.
	 * @param string $provider      Provider slug on that server (may be empty).
	 * @param array  $server_config Server config. Looked up from Intelligence config when empty.
	 * @param string $agent_slug    Agent slug for config lookup.
	 * @return string[] Host patterns (exact hosts or `*.domain`).
	 */
	public static function for_server( string $server_key, string $provider = '', array $server_config = array(), string $agent_slug = '' ): array {
		if ( array() === $server_config && '' !== $server_key && class_exists( 'Intelligence_Context_Client' ) ) {
			$all           = Intelligence_Context_Client::all_server_configs( $agent_slug );
			$server_config = is_array( $all[ $server_key ] ?? null ) ? $all[ $server_key ] : array();
		}

		$hosts = self::configured( $server_config, $provider );
		if ( null === $hosts ) {
			$hosts = self::default_hosts( $server_config );
		}

		if ( function_exists( 'apply_filters' ) ) {
			/**
			 * Filters the hosts a provider's result items may be hydrated from.
			 *
			 * Entries are exact hostnames or `*.domain` wildcards. Invalid
			 * entries are dropped; an empty list disables hydration.
			 *
			 * @since 1.1.4
			 *
			 * @param string[] $hosts         Resolved host patterns.
			 * @param string   $server_key    Context server key.
			 * @param string   $provider      Provider slug.
			 * @param array    $server_config Context server config.
			 * @param string   $agent_slug    Agent slug.
			 */
			$hosts = apply_filters( 'intelligence_provider_hydration_hosts', $hosts, $server_key, $provider, $server_config, $agent_slug );
		}

		return Intelligence_Config_Values::hydration_host_list( $hosts );
	}

	/**
	 * Hosts declared through `hydration_hosts`, or null when not declared.
	 *
	 * @param array  $server_config Server config.
	 * @param string $provider      Provider slug.
	 * @return string[]|null
	 */
	private static function configured( array $server_config, string $provider ): ?array {
		if ( ! array_key_exists( 'hydration_hosts', $server_config ) || null === $server_config['hydration_hosts'] ) {
			return null;
		}

		$declared = Intelligence_Config_Values::hydration_hosts( $server_config['hydration_hosts'] );
		if ( array() === $declared || array_is_list( $declared ) ) {
			return Intelligence_Config_Values::hydration_host_list( $declared );
		}

		$provider = strtolower( $provider );
		if ( '' !== $provider && isset( $declared[ $provider ] ) ) {
			return Intelligence_Config_Values::hydration_host_list( $declared[ $provider ] );
		}

		return isset( $declared['*'] ) ? Intelligence_Config_Values::hydration_host_list( $declared['*'] ) : null;
	}

	/**
	 * Default hosts: the server's own configured endpoint host.
	 *
	 * @param array $server_config Server config.
	 * @return string[]
	 */
	private static function default_hosts( array $server_config ): array {
		$host = self::url_host( (string) ( $server_config['url'] ?? '' ) );
		return '' === $host ? array() : array( $host );
	}

	/**
	 * Whether a URL's host is matched by one of the patterns.
	 *
	 * @param string   $url      Candidate URL.
	 * @param string[] $patterns Host patterns.
	 * @return bool
	 */
	public static function url_allowed( string $url, array $patterns ): bool {
		return self::host_allowed( self::url_host( $url ), $patterns );
	}

	/**
	 * Whether a host is matched by one of the patterns.
	 *
	 * `*.example.com` matches any subdomain of example.com but not
	 * example.com itself.
	 *
	 * @param string   $host     Hostname.
	 * @param string[] $patterns Host patterns.
	 * @return bool
	 */
	public static function host_allowed( string $host, array $patterns ): bool {
		$host = rtrim( strtolower( trim( $host, '[]' ) ), '.' );
		if ( '' === $host ) {
			return false;
		}

		foreach ( $patterns as $pattern ) {
			$pattern = Intelligence_Config_Values::hydration_host( $pattern );
			if ( '' === $pattern ) {
				continue;
			}
			if ( str_starts_with( $pattern, '*.' ) ) {
				if ( str_ends_with( $host, substr( $pattern, 1 ) ) && strlen( $host ) > strlen( $pattern ) - 1 ) {
					return true;
				}
				continue;
			}
			if ( $host === $pattern ) {
				return true;
			}
		}

		return false;
	}

	/**
	 * Lowercased host of an http(s) URL, or ''.
	 *
	 * @param string $url URL.
	 * @return string
	 */
	public static function url_host( string $url ): string {
		if ( '' === $url ) {
			return '';
		}
		$parts = function_exists( 'wp_parse_url' )
			? wp_parse_url( $url )
			// phpcs:ignore WordPress.WP.AlternativeFunctions.parse_url_parse_url -- Host smoke fallback when WordPress is not loaded.
			: parse_url( $url );
		if ( ! is_array( $parts ) || empty( $parts['host'] ) ) {
			return '';
		}
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		if ( 'http' !== $scheme && 'https' !== $scheme ) {
			return '';
		}

		return rtrim( strtolower( trim( (string) $parts['host'], '[]' ) ), '.' );
	}
}
