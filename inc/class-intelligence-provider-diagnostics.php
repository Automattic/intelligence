<?php
/**
 * Structured provider/source diagnostics for search, read, and source status.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds the additive providers[] / diagnostics[] contract.
 */
final class Intelligence_Provider_Diagnostics {

	/**
	 * Build an empty contract.
	 *
	 * @return array{providers:array,diagnostics:array}
	 */
	public static function empty(): array {
		return array(
			'providers'   => array(),
			'diagnostics' => array(),
		);
	}

	/**
	 * Build a normalized provider object.
	 *
	 * @param array $args Provider fields.
	 * @return array<string,mixed>
	 */
	public static function provider( array $args ): array {
		$provider = (string) ( $args['provider'] ?? '' );
		$server   = (string) ( $args['server'] ?? '' );
		$servers  = is_array( $args['servers'] ?? null ) ? array_values( array_filter( array_map( 'strval', $args['servers'] ) ) ) : array();
		if ( '' !== $server && ! in_array( $server, $servers, true ) ) {
			$servers[] = $server;
		}

		$provider = array(
			'provider'      => $provider,
			'label'         => (string) ( $args['label'] ?? self::label( $provider ) ),
			'kind'          => (string) ( $args['kind'] ?? 'mcp_provider' ),
			'source_mode'   => (string) ( $args['source_mode'] ?? 'live' ),
			'configured'    => (bool) ( $args['configured'] ?? false ),
			'indexed'       => (bool) ( $args['indexed'] ?? false ),
			'searchable'    => (bool) ( $args['searchable'] ?? false ),
			'readable'      => (bool) ( $args['readable'] ?? false ),
			'status'        => (string) ( $args['status'] ?? 'unknown' ),
			'servers'       => $servers,
			'subscriptions' => is_array( $args['subscriptions'] ?? null ) ? array_values( $args['subscriptions'] ) : array(),
			'capabilities'  => is_array( $args['capabilities'] ?? null ) ? $args['capabilities'] : array(),
			'diagnostics'   => is_array( $args['diagnostics'] ?? null ) ? array_values( $args['diagnostics'] ) : array(),
		);
		if ( array_key_exists( 'outcome', $args ) ) {
			$provider['outcome'] = (string) $args['outcome'];
		}

		return $provider;
	}

	/**
	 * Build a normalized diagnostic object.
	 *
	 * @param array $args Diagnostic fields.
	 * @return array<string,mixed>
	 */
	public static function diagnostic( array $args ): array {
		return array(
			'severity'      => (string) ( $args['severity'] ?? 'warning' ),
			'code'          => (string) ( $args['code'] ?? 'provider_diagnostic' ),
			'provider'      => (string) ( $args['provider'] ?? '' ),
			'server'        => (string) ( $args['server'] ?? '' ),
			'message'       => self::bounded_message( (string) ( $args['message'] ?? '' ) ),
			'next_commands' => is_array( $args['next_commands'] ?? null ) ? array_values( array_filter( array_map( 'strval', $args['next_commands'] ) ) ) : array(),
		);
	}

	/**
	 * Convert search stats into the canonical diagnostics contract.
	 *
	 * @param array $stats Search stats.
	 * @return array{providers:array,diagnostics:array}
	 */
	public static function from_search_stats( array $stats ): array {
		$contract = self::empty();
		foreach ( $stats as $key => $info ) {
			if ( ! is_array( $info ) ) {
				continue;
			}

			// A silent server-planning note (out of scope for a source-scoped search,
			// or undiscovered while other servers cover every requested provider)
			// is not a provider and not failed coverage.
			if ( ! empty( $info['silent'] ) && ( str_ends_with( (string) $key, ':status' ) || str_ends_with( (string) $key, ':inventory' ) ) ) {
				continue;
			}

			$parsed   = self::parse_stat_key( (string) $key, $info );
			$provider = $parsed['provider'];
			$server   = $parsed['server'];
			$error    = (string) ( $info['error'] ?? '' );
			$count    = (int) ( $info['count'] ?? 0 );

			if ( '' === $provider && '' !== $server && '' !== $error ) {
				$contract['diagnostics'][] = self::diagnostic( array(
					'severity'      => str_starts_with( $error, 'unreachable:' ) ? 'error' : 'warning',
					'code'          => self::search_error_code( $error, $info ),
					'server'        => $server,
					'message'       => $error,
					'next_commands' => (array) ( $info['next_steps'] ?? array() ),
				) );
				continue;
			}

			if ( '' === $provider || str_ends_with( $provider, ':operators' ) ) {
				continue;
			}

			$status = self::search_status( $error, $info );
			$diag   = array();
			if ( '' !== $error && ( 'available' !== $status || ! empty( $info['partial'] ) ) ) {
				$diag[]                    = self::diagnostic( array(
					'severity'      => 'no_search_tool' === $status ? 'info' : 'warning',
					'code'          => self::search_error_code( $error, $info ),
					'provider'      => $provider,
					'server'        => $server,
					'message'       => $error,
					'next_commands' => (array) ( $info['next_steps'] ?? array() ),
				) );
				$contract['diagnostics'][] = $diag[0];
			}

			$capabilities = is_array( $info['capabilities'] ?? null ) ? $info['capabilities'] : array();
			if ( is_array( $info['discovery'] ?? null ) ) {
				$capabilities['discovery'] = $info['discovery'];
			}

			$contract['providers'][] = self::provider( array(
				'provider'     => $provider,
				'label'        => (string) ( $info['label'] ?? self::label( $provider ) ),
				'kind'         => in_array( $provider, array( 'wiki', 'memory' ), true ) ? 'local' : 'mcp_provider',
				'source_mode'  => in_array( $provider, array( 'wiki', 'memory' ), true ) ? 'local' : 'live',
				'configured'   => ! in_array( $provider, array( 'wiki', 'memory' ), true ),
				'indexed'      => in_array( $provider, array( 'wiki', 'memory' ), true ),
				'searchable'   => '' === $error || $count > 0,
				'readable'     => in_array( $provider, array( 'wiki', 'memory' ), true ),
				'server'       => $server,
				'status'       => $status,
				'outcome'      => self::search_outcome( $error, $count, $info ),
				'capabilities' => $capabilities,
				'diagnostics'  => $diag,
			) );
		}

		return self::dedupe_contract( $contract );
	}

	/**
	 * Rebuild the search diagnostics contract while retaining diagnostics that
	 * a caller has already added to the response.
	 *
	 * @param array $payload Search response payload.
	 * @return array{providers:array,diagnostics:array}
	 */
	public static function from_search_response( array $payload ): array {
		return self::merge(
			self::from_search_stats( (array) ( $payload['stats'] ?? array() ) ),
			array(
				'providers'   => (array) ( $payload['providers'] ?? array() ),
				'diagnostics' => (array) ( $payload['diagnostics'] ?? array() ),
			)
		);
	}

	/**
	 * Convert source-list/doctor rows into the canonical diagnostics contract.
	 *
	 * @param array $rows CLI rows.
	 * @return array{providers:array,diagnostics:array}
	 */
	public static function from_source_rows( array $rows ): array {
		$contract = self::empty();
		foreach ( $rows as $row ) {
			if ( ! is_array( $row ) ) {
				continue;
			}

			$kind     = (string) ( $row['kind'] ?? '' );
			$name     = (string) ( $row['name'] ?? $row['provider'] ?? '' );
			$status   = (string) ( $row['status'] ?? 'unknown' );
			$details  = (string) ( $row['details'] ?? '' );
			$server   = (string) ( $row['server'] ?? '' );
			$provider = (string) ( $row['provider'] ?? '' );
			if ( '' === $provider ) {
				$provider = $name;
			}

			if ( in_array( $kind, array( 'server', 'mcp-server', 'subscriptions' ), true ) ) {
				if ( in_array( $status, array( 'error', 'missing' ), true ) ) {
					$contract['diagnostics'][] = self::diagnostic( array(
						'severity' => 'error',
						'code'     => 'missing' === $status ? 'server_missing' : 'server_unreachable',
						'server'   => '' !== $server ? $server : $name,
						'message'  => $details,
					) );
				}
				continue;
			}

			if ( '' === $provider ) {
				continue;
			}

			$diagnostics = array();
			if ( in_array( $status, array( 'not-configured', 'unavailable', 'load-failed', 'discovery-failed', 'no-search-tool', 'error', 'missing' ), true ) ) {
				$diagnostics[]             = self::diagnostic( array(
					'severity' => in_array( $status, array( 'error', 'load-failed', 'discovery-failed' ), true ) ? 'error' : 'warning',
					'code'     => str_replace( '-', '_', $status ),
					'provider' => $provider,
					'server'   => $server,
					'message'  => $details,
				) );
				$contract['diagnostics'][] = $diagnostics[0];
			}

			$capabilities            = is_array( $row['capabilities'] ?? null ) ? $row['capabilities'] : self::capabilities_from_details( $details );
			$contract['providers'][] = self::provider( array(
				'provider'      => $provider,
				'label'         => (string) ( $row['label'] ?? self::label( $provider ) ),
				'kind'          => self::provider_kind( $kind ),
				'source_mode'   => self::source_mode( $kind ),
				'configured'    => ! empty( $row['configured'] ) || ( in_array( $kind, array( 'provider', 'subscription', 'local', 'ability' ), true ) && ( 'not-configured' !== $status ) ),
				'indexed'       => in_array( $kind, array( 'subscription', 'local' ), true ),
				'searchable'    => ! empty( $row['search'] ) || ! empty( $capabilities['search'] ) || (int) ( $capabilities['search_tools'] ?? 0 ) > 0 || str_contains( $details, 'searchable' ) || 'ok' === $status || 'configured' === $status,
				'readable'      => ! empty( $row['read'] ) || ! empty( $capabilities['read'] ) || (int) ( $capabilities['read_tools'] ?? 0 ) > 0 || str_contains( $details, 'readable' ) || str_contains( $details, 'read resolver: yes' ),
				'status'        => self::source_status( $status, $kind ),
				'server'        => $server,
				'subscriptions' => self::subscriptions_from_row( $row ),
				'capabilities'  => $capabilities,
				'diagnostics'   => $diagnostics,
			) );
		}

		return self::dedupe_contract( $contract );
	}

	/**
	 * Convert a read envelope into the canonical diagnostics contract.
	 *
	 * @param array $envelope Read envelope.
	 * @return array{providers:array,diagnostics:array}
	 */
	public static function from_read_envelope( array $envelope ): array {
		if ( isset( $envelope['items'] ) && is_array( $envelope['items'] ) ) {
			$merged = self::empty();
			foreach ( $envelope['items'] as $item ) {
				if ( is_array( $item ) ) {
					$merged = self::merge( $merged, self::from_read_envelope( $item ) );
				}
			}
			return $merged;
		}

		$resolved = is_array( $envelope['resolved'] ?? null ) ? $envelope['resolved'] : array();
		$provider = (string) ( $resolved['source'] ?? '' );
		if ( '' === $provider ) {
			return self::empty();
		}

		$error       = (string) ( $envelope['error'] ?? '' );
		$success     = ! empty( $envelope['success'] );
		$via         = (string) ( $resolved['via'] ?? '' );
		$source_mode = 'local' === $via ? 'local' : 'live';
		$diagnostics = array();
		if ( ! $success && '' !== $error ) {
			$diagnostics[] = self::diagnostic( array(
				'severity' => 'warning',
				'code'     => self::read_error_code( $error ),
				'provider' => $provider,
				'message'  => $error,
			) );
		}

		return self::dedupe_contract( array(
			'providers'   => array(
				self::provider( array(
					'provider'    => $provider,
					'kind'        => 'local' === $source_mode ? 'local' : 'mcp_provider',
					'source_mode' => $source_mode,
					'configured'  => 'local' !== $source_mode,
					'indexed'     => 'local' === $source_mode,
					'searchable'  => false,
					'readable'    => $success,
					'status'      => $success ? 'available' : self::read_status( $error ),
					'diagnostics' => $diagnostics,
				) ),
			),
			'diagnostics' => $diagnostics,
		) );
	}

	/**
	 * Merge two diagnostics contracts.
	 *
	 * @param array $a First contract.
	 * @param array $b Second contract.
	 * @return array{providers:array,diagnostics:array}
	 */
	public static function merge( array $a, array $b ): array {
		return self::dedupe_contract( array(
			'providers'   => array_merge( (array) ( $a['providers'] ?? array() ), (array) ( $b['providers'] ?? array() ) ),
			'diagnostics' => array_merge( (array) ( $a['diagnostics'] ?? array() ), (array) ( $b['diagnostics'] ?? array() ) ),
		) );
	}

	/**
	 * Output schema fragment used by abilities.
	 *
	 * @return array<string,array>
	 */
	public static function output_schema_properties(): array {
		return array(
			'providers'   => array(
				'type'        => 'array',
				'description' => 'Structured source/provider availability and capability diagnostics.',
			),
			'diagnostics' => array(
				'type'        => 'array',
				'description' => 'Actionable source/provider diagnostics using canonical severity, code, provider, server, message, and next_commands fields.',
			),
		);
	}

	/**
	 * Add canonical diagnostics to a payload.
	 *
	 * @param array $payload  Existing payload.
	 * @param array $contract Diagnostics contract.
	 * @return array
	 */
	public static function attach( array $payload, array $contract ): array {
		$payload['providers']   = array_values( (array) ( $contract['providers'] ?? array() ) );
		$payload['diagnostics'] = array_values( (array) ( $contract['diagnostics'] ?? array() ) );
		return $payload;
	}

	/**
	 * Deduplicate and merge provider entries.
	 *
	 * @param array $contract Diagnostics contract.
	 * @return array{providers:array,diagnostics:array}
	 */
	private static function dedupe_contract( array $contract ): array {
		$providers = array();
		foreach ( (array) ( $contract['providers'] ?? array() ) as $provider ) {
			if ( ! is_array( $provider ) || '' === (string) ( $provider['provider'] ?? '' ) ) {
				continue;
			}
			$provider = self::provider( $provider );
			$key      = (string) $provider['provider'];
			if ( ! isset( $providers[ $key ] ) ) {
				$providers[ $key ] = $provider;
				continue;
			}

			$providers[ $key ]['configured']    = ! empty( $providers[ $key ]['configured'] ) || ! empty( $provider['configured'] );
			$providers[ $key ]['indexed']       = ! empty( $providers[ $key ]['indexed'] ) || ! empty( $provider['indexed'] );
			$providers[ $key ]['searchable']    = ! empty( $providers[ $key ]['searchable'] ) || ! empty( $provider['searchable'] );
			$providers[ $key ]['readable']      = ! empty( $providers[ $key ]['readable'] ) || ! empty( $provider['readable'] );
			$providers[ $key ]['servers']       = array_values( array_unique( array_merge( (array) $providers[ $key ]['servers'], (array) $provider['servers'] ) ) );
			$providers[ $key ]['subscriptions'] = array_values( array_merge( (array) $providers[ $key ]['subscriptions'], (array) $provider['subscriptions'] ) );
			$providers[ $key ]['diagnostics']   = self::dedupe_diagnostics( array_merge( (array) $providers[ $key ]['diagnostics'], (array) $provider['diagnostics'] ) );
			if ( isset( $providers[ $key ]['outcome'] ) || isset( $provider['outcome'] ) ) {
				$providers[ $key ]['outcome'] = self::reconcile_search_outcome(
					(string) ( $providers[ $key ]['outcome'] ?? 'unknown' ),
					(string) ( $provider['outcome'] ?? 'unknown' )
				);
			}
			if ( 'available' !== (string) $providers[ $key ]['status'] && 'available' === (string) $provider['status'] ) {
				$providers[ $key ]['status'] = 'available';
			}
		}

		return array(
			'providers'   => array_values( $providers ),
			'diagnostics' => self::dedupe_diagnostics( (array) ( $contract['diagnostics'] ?? array() ) ),
		);
	}

	/**
	 * Reconcile search execution outcomes across multiple servers.
	 *
	 * A successful search is authoritative over a sibling's routing skip or
	 * failure. Within successful searches, results outrank a zero-hit response.
	 * When no search succeeded, retain the most actionable failure state.
	 *
	 * @param string $a First outcome.
	 * @param string $b Second outcome.
	 * @return string
	 */
	private static function reconcile_search_outcome( string $a, string $b ): string {
		$precedence = array(
			'unknown'       => 0,
			'not_searched'  => 1,
			'failed'        => 2,
			'timed_out'     => 3,
			'searched_zero' => 4,
			'searched'      => 5,
			'partial'       => 6,
		);

		return ( $precedence[ $b ] ?? 0 ) > ( $precedence[ $a ] ?? 0 ) ? $b : $a;
	}

	/**
	 * Deduplicate diagnostic rows.
	 *
	 * @param array $diagnostics Diagnostics.
	 * @return array
	 */
	private static function dedupe_diagnostics( array $diagnostics ): array {
		$seen = array();
		$out  = array();
		foreach ( $diagnostics as $diagnostic ) {
			if ( ! is_array( $diagnostic ) ) {
				continue;
			}
			$key = implode( '|', array(
				(string) ( $diagnostic['code'] ?? '' ),
				(string) ( $diagnostic['provider'] ?? '' ),
				(string) ( $diagnostic['server'] ?? '' ),
				(string) ( $diagnostic['message'] ?? '' ),
			) );
			if ( isset( $seen[ $key ] ) ) {
				continue;
			}
			$seen[ $key ] = true;
			$out[]        = $diagnostic;
		}
		return $out;
	}

	/**
	 * Parse a stats key into server/provider parts.
	 *
	 * @param string $key  Stats key.
	 * @param array  $info Stats value.
	 * @return array{server:string,provider:string}
	 */
	private static function parse_stat_key( string $key, array $info ): array {
		$server   = (string) ( $info['server'] ?? '' );
		$provider = $key;

		if ( str_contains( $key, '/' ) ) {
			$parts    = explode( '/', $key, 2 );
			$server   = (string) $parts[0];
			$provider = (string) $parts[1];
		}

		if ( str_ends_with( $provider, ':status' ) ) {
			$provider = '';
		}

		return array(
			'server'   => $server,
			'provider' => $provider,
		);
	}

	/**
	 * Map a search stat error to a status.
	 *
	 * @param string $error Error text.
	 * @param array  $info  Stats value.
	 * @return string
	 */
	private static function search_status( string $error, array $info ): string {
		$diagnostic = (string) ( $info['diagnostic'] ?? '' );
		if ( '' === $error ) {
			return 'available';
		}
		if ( ! empty( $info['partial'] ) ) {
			return 'available';
		}
		if ( self::is_timeout( $error, $info ) ) {
			return 'timed_out';
		}
		// A server failure (busy bridge, unreachable, unauthenticated) is
		// classified as that failure, never as a provider that is not exposed.
		if ( in_array( $diagnostic, array( 'provider_authentication_required', 'provider_configuration_missing' ), true ) || self::is_authentication_failure( $error, $info ) ) {
			return 'authentication_required';
		}
		if ( 'provider_transport_unavailable' === $diagnostic || str_starts_with( $error, 'unreachable:' ) || self::is_transport_failure( $error, $info ) ) {
			return 'unreachable';
		}
		if ( ! empty( $info['unmatched'] ) ) {
			return 'not_exposed';
		}
		if ( 'provider not exposed by server' === strtolower( $error ) ) {
			return 'not_exposed';
		}
		if ( 'no-text-search' === $error ) {
			return 'no_search_tool';
		}
		if ( 'no_search_tool' === $diagnostic ) {
			return 'no_search_tool';
		}
		return 'load_failed';
	}

	/**
	 * Report the execution outcome separately from provider availability.
	 *
	 * A provider can be available yet return zero hits; callers should not need
	 * to infer that distinction from a provider-specific stats error string.
	 *
	 * @param string $error Error string.
	 * @param int    $count Result count.
	 * @param array  $info  Stats entry.
	 * @return string
	 */
	private static function search_outcome( string $error, int $count, array $info ): string {
		if ( ! empty( $info['partial'] ) ) {
			return 'partial';
		}
		if ( self::is_timeout( $error, $info ) ) {
			return 'timed_out';
		}
		if ( ! empty( $info['skipped'] ) || ! empty( $info['skip_reason'] ) ) {
			return 'not_searched';
		}
		if ( '' !== $error ) {
			return 'failed';
		}
		return $count > 0 ? 'searched' : 'searched_zero';
	}

	/**
	 * Determine whether a stats failure exhausted a bounded request budget.
	 *
	 * @param string $error Error string.
	 * @param array  $info  Stats entry.
	 * @return bool
	 */
	private static function is_timeout( string $error, array $info ): bool {
		return ! empty( $info['timed_out'] )
			|| 'timeout_budget' === (string) ( $info['failure_class'] ?? '' )
			|| str_contains( strtolower( $error ), 'timed out' )
			|| str_contains( strtolower( $error ), 'time budget exhausted' );
	}

	/**
	 * Identify authorization and configuration failures in the canonical contract.
	 */
	private static function is_authentication_failure( string $error, array $info ): bool {
		$failure_class = (string) ( $info['failure_class'] ?? '' );
		$error         = strtolower( $error );
		return in_array( $failure_class, array( 'auth_access', 'authentication', 'authorization', 'configuration' ), true )
			|| str_contains( $error, 'authentication required' )
			|| str_contains( $error, 'authorization failure' )
			|| str_contains( $error, 'access forbidden' )
			|| str_contains( $error, 'forbidden' )
			|| str_contains( $error, 'permission denied' )
			|| str_contains( $error, 'unauthorized' )
			|| str_contains( $error, 'http 401' );
	}

	/**
	 * Identify connection failures without carrying transport details into renderers.
	 */
	private static function is_transport_failure( string $error, array $info ): bool {
		$failure_class = (string) ( $info['failure_class'] ?? '' );
		$error         = strtolower( $error );
		return 'transport' === $failure_class
			|| str_contains( $error, 'connection closed' )
			|| str_contains( $error, 'transport handshake' )
			|| str_contains( $error, 'connection failed' );
	}

	/**
	 * Map source row status to canonical status.
	 *
	 * @param string $status Row status.
	 * @param string $kind   Row kind.
	 * @return string
	 */
	private static function source_status( string $status, string $kind ): string {
		if ( 'mcp-provider' === $kind && 'discovered' === $status ) {
			return 'discovered';
		}
		$map = array(
			'available'           => 'available',
			'ok'                  => 'available',
			'configured'          => 'configured_only',
			'exposed'             => 'available',
			'searchable'          => 'available',
			'searchable-readable' => 'available',
			'readable'            => 'available',
			'raw-only'            => 'no_search_tool',
			'no-search-tool'      => 'no_search_tool',
			'not-configured'      => 'not_configured',
			'unavailable'         => 'not_exposed',
			'not-exposed'         => 'not_exposed',
			'load-failed'         => 'load_failed',
			'discovery-failed'    => 'discovery_failed',
			'error'               => 'unreachable',
			'missing'             => 'not_configured',
		);
		return $map[ $status ] ?? 'unknown';
	}

	/**
	 * Map a source row kind to the canonical provider kind.
	 *
	 * @param string $kind Row kind.
	 * @return string
	 */
	private static function provider_kind( string $kind ): string {
		$map = array(
			'local'        => 'local',
			'ability'      => 'ability',
			'subscription' => 'indexed_source',
			'mcp-provider' => 'mcp_provider',
			'provider'     => 'mcp_provider',
		);
		return $map[ $kind ] ?? 'mcp_provider';
	}

	/**
	 * Map a source row kind to the canonical source mode.
	 *
	 * @param string $kind Row kind.
	 * @return string
	 */
	private static function source_mode( string $kind ): string {
		$map = array(
			'local'        => 'local',
			'ability'      => 'ability',
			'subscription' => 'indexed',
			'mcp-provider' => 'live',
			'provider'     => 'live',
		);
		return $map[ $kind ] ?? 'live';
	}

	/**
	 * Extract the subscription carried by a source inventory row.
	 *
	 * @param array $row Source row.
	 * @return array<int,array<string,string>>
	 */
	private static function subscriptions_from_row( array $row ): array {
		return is_array( $row['subscription'] ?? null ) ? array( $row['subscription'] ) : array();
	}

	/**
	 * Map a search error to a diagnostic code.
	 *
	 * @param string $error Error text.
	 * @param array  $info  Stats value.
	 * @return string
	 */
	private static function search_error_code( string $error, array $info ): string {
		if ( ! empty( $info['diagnostic'] ) ) {
			return str_replace( '-', '_', (string) $info['diagnostic'] );
		}
		if ( self::is_timeout( $error, $info ) ) {
			return 'server_timeout';
		}
		if ( self::is_authentication_failure( $error, $info ) ) {
			return 'provider_authentication_required';
		}
		if ( self::is_transport_failure( $error, $info ) ) {
			return 'provider_transport_unavailable';
		}
		if ( ! empty( $info['unmatched'] ) ) {
			return 'provider_unavailable';
		}
		if ( 'no-text-search' === $error ) {
			return 'no_search_tool';
		}
		if ( str_starts_with( $error, 'unreachable:' ) ) {
			return 'server_unreachable';
		}
		return 'provider_load_failed';
	}

	/**
	 * Map a read error to a status.
	 *
	 * @param string $error Error text.
	 * @return string
	 */
	private static function read_status( string $error ): string {
		if ( str_contains( $error, 'not available' ) ) {
			return 'not_exposed';
		}
		if ( str_contains( $error, 'no fetch-shaped tool' ) ) {
			return 'no_read_tool';
		}
		if ( str_contains( $error, 'no provider read resolver' ) || str_contains( $error, 'no source resolved' ) ) {
			return 'resolver_missing';
		}
		return 'load_failed';
	}

	/**
	 * Map a read error to a diagnostic code.
	 *
	 * @param string $error Error text.
	 * @return string
	 */
	private static function read_error_code( string $error ): string {
		return str_replace( '-', '_', self::read_status( strtolower( $error ) ) );
	}

	/**
	 * Extract simple capability counts from human details.
	 *
	 * @param string $details Details text.
	 * @return array<string,mixed>
	 */
	private static function capabilities_from_details( string $details ): array {
		$capabilities = array();
		if ( preg_match( '/search tools: (\d+)/', $details, $m ) ) {
			$capabilities['search_tools'] = (int) $m[1];
		}
		if ( preg_match( '/read tools: (\d+)/', $details, $m ) ) {
			$capabilities['read_tools'] = (int) $m[1];
		}
		$capabilities['operator_translator'] = str_contains( $details, 'operator translator: yes' );
		$capabilities['read_resolver']       = str_contains( $details, 'read resolver: yes' );
		return $capabilities;
	}

	/**
	 * Human label from a provider slug.
	 *
	 * @param string $provider Provider slug.
	 * @return string
	 */
	private static function label( string $provider ): string {
		return '' === $provider ? '' : ucwords( str_replace( array( '-', '_' ), ' ', $provider ) );
	}

	/**
	 * Bound provider/server error strings returned to JSON consumers.
	 *
	 * @param string $message Message.
	 * @return string
	 */
	private static function bounded_message( string $message ): string {
		$normalized = preg_replace( '/\s+/', ' ', $message );
		$message    = trim( null !== $normalized ? $normalized : $message );
		return strlen( $message ) > 500 ? substr( $message, 0, 497 ) . '...' : $message;
	}
}
