<?php
/**
 * Bounded provider capability/readiness snapshots for search routing.
 *
 * @package Intelligence\Search
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Stores provider-neutral, explicit search capability and readiness evidence.
 */
final class Intelligence_Provider_Health {

	private const OPTION_KEY         = 'intelligence_provider_health_v1';
	private const MAX_ENTRIES        = 100;
	private const READY_TTL          = 300;
	private const CAPABILITY_TTL     = 3600;
	private const AUTH_COOLDOWN      = 300;
	private const TRANSPORT_COOLDOWN = 60;

	/** @var array<string,array<string,mixed>> */
	private static array $memory = array();

	/**
	 * Decide whether a provider should be dispatched.
	 *
	 * Unknown, expired, and configuration-invalidated entries always dispatch.
	 * Exhaustive requests dispatch while retaining the bypassed evidence.
	 */
	public static function route( string $server, string $provider, string $agent_slug = '', bool $exhaustive = false ): array {
		$key      = self::key( $agent_slug, $server, $provider );
		$entries  = self::load();
		$snapshot = is_array( $entries[ $key ] ?? null ) ? $entries[ $key ] : array();
		if ( empty( $snapshot ) && '*' !== $provider ) {
			$server_key = self::key( $agent_slug, $server, '*' );
			if ( is_array( $entries[ $server_key ] ?? null ) ) {
				$key      = $server_key;
				$snapshot = $entries[ $server_key ];
			}
		}
		$now     = self::now();
		$current = self::configuration_fingerprint( $server, $agent_slug );

		if (
			empty( $snapshot )
			|| (int) ( $snapshot['expires_at'] ?? 0 ) <= $now
			|| ! hash_equals( (string) ( $snapshot['configuration_fingerprint'] ?? '' ), $current )
		) {
			if ( isset( $entries[ $key ] ) ) {
				unset( $entries[ $key ] );
				self::save( $entries );
			}
			return array(
				'dispatch'                  => true,
				'decision'                  => 'probe',
				'reason'                    => 'health_unknown',
				'configuration_fingerprint' => $current,
			);
		}

		$proven_unavailable = false === ( $snapshot['search_capable'] ?? null )
			|| false === ( $snapshot['authentication_ready'] ?? null )
			|| false === ( $snapshot['transport_ready'] ?? null );
		$dispatch           = ! $proven_unavailable || $exhaustive;

		return array(
			'dispatch'                  => $dispatch,
			'decision'                  => $dispatch ? ( $proven_unavailable ? 'exhaustive_probe' : 'ready' ) : 'skip',
			'reason'                    => (string) ( $snapshot['reason'] ?? 'health_unavailable' ),
			'failure_class'             => (string) ( $snapshot['failure_class'] ?? '' ),
			'message'                   => (string) ( $snapshot['message'] ?? '' ),
			'checked_at'                => (int) ( $snapshot['checked_at'] ?? 0 ),
			'expires_at'                => (int) ( $snapshot['expires_at'] ?? 0 ),
			'search_capable'            => $snapshot['search_capable'] ?? null,
			'authentication_ready'      => $snapshot['authentication_ready'] ?? null,
			'transport_ready'           => $snapshot['transport_ready'] ?? null,
			'configuration_fingerprint' => $current,
		);
	}

	/** Record explicit capability/readiness evidence from a provider boundary. */
	public static function record( string $server, string $provider, array $state, string $agent_slug = '' ): void {
		$now     = self::now();
		$ttl     = self::ttl( $state );
		$entries = self::load();
		$key     = self::key( $agent_slug, $server, $provider );

		$entries[ $key ] = array(
			'server'                    => $server,
			'provider'                  => $provider,
			'search_capable'            => array_key_exists( 'search_capable', $state ) ? (bool) $state['search_capable'] : null,
			'authentication_ready'      => array_key_exists( 'authentication_ready', $state ) ? (bool) $state['authentication_ready'] : null,
			'transport_ready'           => array_key_exists( 'transport_ready', $state ) ? (bool) $state['transport_ready'] : null,
			'reason'                    => (string) ( $state['reason'] ?? 'health_observed' ),
			'failure_class'             => (string) ( $state['failure_class'] ?? '' ),
			'message'                   => self::bounded_message( (string) ( $state['message'] ?? '' ) ),
			'checked_at'                => $now,
			'expires_at'                => $now + $ttl,
			'configuration_fingerprint' => self::configuration_fingerprint( $server, $agent_slug ),
		);

		uasort( $entries, static fn( array $a, array $b ): int => (int) ( $b['checked_at'] ?? 0 ) <=> (int) ( $a['checked_at'] ?? 0 ) );
		self::save( array_slice( $entries, 0, self::MAX_ENTRIES, true ) );
	}

	/** Build a routing stat that remains distinct from a successful zero-hit search. */
	public static function skipped_stat( string $server, string $provider, array $routing ): array {
		$message = (string) ( $routing['message'] ?? '' );
		if ( '' === $message ) {
			$message = 'Provider skipped because fresh capability/readiness evidence proves search unavailable.';
		}

		return array(
			'count'         => 0,
			'error'         => $message,
			'server'        => $server,
			'skipped'       => 'health-unavailable',
			'diagnostic'    => (string) ( $routing['reason'] ?? 'health_unavailable' ),
			'failure_class' => (string) ( $routing['failure_class'] ?? '' ),
			'routing'       => $routing,
		);
	}

	/** Remove test/process-local state; persistent state remains operator-owned. */
	public static function reset_memory(): void {
		self::$memory = array();
	}

	private static function ttl( array $state ): int {
		if ( isset( $state['ttl'] ) ) {
			return max( 1, (int) $state['ttl'] );
		}
		if ( false === ( $state['search_capable'] ?? null ) ) {
			return self::CAPABILITY_TTL;
		}
		if ( false === ( $state['authentication_ready'] ?? null ) ) {
			return self::AUTH_COOLDOWN;
		}
		if ( false === ( $state['transport_ready'] ?? null ) ) {
			return self::TRANSPORT_COOLDOWN;
		}
		return self::READY_TTL;
	}

	private static function configuration_fingerprint( string $server, string $agent_slug ): string {
		$config        = array();
		$config_loader = explode( ' ', 'Intelligence_Context_Client all_server_configs' );
		if ( is_callable( $config_loader ) ) {
			$servers = call_user_func( $config_loader, $agent_slug );
			$config  = is_array( $servers[ $server ] ?? null ) ? $servers[ $server ] : array();
		}

		// Hash configuration shape and auth identity without persisting credentials.
		foreach ( array( 'headers', 'env', 'token', 'access_token', 'secret' ) as $sensitive ) {
			if ( array_key_exists( $sensitive, $config ) ) {
				$config[ $sensitive ] = hash( 'sha256', self::encode( $config[ $sensitive ] ) );
			}
		}
		$auth_loader = explode( ' ', 'Intelligence_Context_Client auth_token_fingerprint' );
		if ( is_callable( $auth_loader ) ) {
			$config['_auth_fingerprint'] = call_user_func( $auth_loader, $config );
		}
		return hash( 'sha256', self::encode( $config ) );
	}

	/** Encode configuration deterministically without object deserialization risk. */
	private static function encode( $value ): string {
		$value = self::canonicalize( $value );
		if ( function_exists( 'wp_json_encode' ) ) {
			$encoded = wp_json_encode( $value );
		} else {
			$encoded = json_encode( $value ); // phpcs:ignore WordPress.WP.AlternativeFunctions.json_encode_json_encode -- Standalone smoke runtime has no WordPress encoder.
		}
		return false === $encoded ? '' : (string) $encoded;
	}

	/** Recursively sort maps while retaining list order. */
	private static function canonicalize( $value ) {
		if ( ! is_array( $value ) ) {
			return $value;
		}
		foreach ( $value as $key => $item ) {
			$value[ $key ] = self::canonicalize( $item );
		}
		if ( ! array_is_list( $value ) ) {
			ksort( $value );
		}
		return $value;
	}

	private static function key( string $agent_slug, string $server, string $provider ): string {
		return hash( 'sha256', $agent_slug . "\0" . $server . "\0" . $provider );
	}

	/** @return array<string,array<string,mixed>> */
	private static function load(): array {
		if ( function_exists( 'get_option' ) ) {
			$stored = get_option( self::OPTION_KEY, array() );
			return is_array( $stored ) ? $stored : array();
		}
		return self::$memory;
	}

	private static function save( array $entries ): void {
		self::$memory = $entries;
		if ( function_exists( 'update_option' ) ) {
			update_option( self::OPTION_KEY, $entries, false );
		}
	}

	private static function now(): int {
		$now = time();
		return function_exists( 'apply_filters' ) ? (int) apply_filters( 'intelligence_provider_health_now', $now ) : $now;
	}

	private static function bounded_message( string $message ): string {
		$message = trim( preg_replace( '/\s+/', ' ', $message ) ?? $message );
		return strlen( $message ) > 500 ? substr( $message, 0, 497 ) . '...' : $message;
	}
}
