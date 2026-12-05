<?php
/** Durable, principal-owned public continuations for remote search workflows. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Intelligence_Search_Continuations {
	private const TTL        = 900;
	private const REPLAY_TTL = 300;
	// State and every terminal public envelope share this durable size contract.
	private const MAX_CONTINUATION_BYTES = 65536;
	private const MAX_WAIT_SECONDS       = 20;
	private const MAX_RECONNECTS         = 4;

	/** @return array{token:string,owner:string}|null */
	public static function principal(): ?array {
		$user_id = function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
		if ( $user_id < 1 ) {
			return null; // Public search never receives a resumable capability.
		}
		$session = function_exists( 'wp_get_session_token' ) ? (string) wp_get_session_token() : '';
		return array(
			'token' => hash( 'sha256', $user_id . "\0" . $session ),
			'owner' => (string) $user_id,
		);
	}

	/** Store an opaque continuation only after the workflow controller admitted it. */
	public static function create( string $operation_id, string $query, array $opts, array $operation, array $initial_results = array(), array $initial_stats = array() ): string {
		$principal = self::principal();
		if ( null === $principal || ! self::ready() ) {
			return '';
		}
		self::cleanup();
		$token      = rtrim( strtr( base64_encode( random_bytes( 32 ) ), '+/', '-_' ), '=' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_encode -- opaque continuation capability.
		$state_opts = $opts;
		unset( $state_opts['_intelligence_initial_results'], $state_opts['_intelligence_initial_stats'] );
		$state = array(
			'query'           => substr( $query, 0, 4000 ),
			'opts'            => self::bounded_options( $state_opts ),
			'operation'       => self::operation_shape( $operation_id, $operation ),
			'initial_results' => self::unique_results( $initial_results ),
			'initial_stats'   => $initial_stats,
		);
		$json  = wp_json_encode( $state );
		if ( ! self::within_capacity( $json ) ) {
			return '';
		}
		$cancellation = self::response(
			array(
				'status'   => 'cancelled',
				'terminal' => true,
			),
			$state,
			$token
		);
		if ( is_wp_error( $cancellation ) ) {
			return '';
		}
		unset( $cancellation['_continuation_state'], $cancellation['_controller_response'] );
		if ( ! self::within_capacity( wp_json_encode( $cancellation ) ) ) {
			return '';
		}
		global $wpdb;
		$table    = self::table();
		$now      = time();
		$inserted = $wpdb->insert(
			$table,
			array(
				'token_hash'  => hash( 'sha256', $token ),
				'owner_hash'  => $principal['token'],
				'agent_slug'  => substr( (string) ( $opts['agent_slug'] ?? '' ), 0, 191 ),
				'state_json'  => $json,
				'expires_at'  => $now + self::TTL,
				'lease_until' => 0,
				'lease_token' => '',
				'version'     => 1,
				'updated_at'  => $now,
			),
			array( '%s', '%s', '%s', '%s', '%d', '%d', '%s', '%d', '%d' )
		);
		return 1 === $inserted && empty( $wpdb->last_error ) ? $token : '';
	}

	/**
	 * Authorized lookup happens before recovering agent routing or controller state.
	 *
	 * @param \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Request_Controller $controller
	 */
	public static function resume( string $token, int $wait, object $controller, ?callable $terminalizer = null, ?callable $run_settled = null ): array|\WP_Error {
		$row = self::authorized_row( $token );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		$state = json_decode( (string) $row->state_json, true );
		if ( ! is_array( $state ) ) {
			return new \WP_Error( 'intelligence_search_continuation_expired', 'This search continuation is no longer available.' );
		}
		$operation_id = (string) ( $state['operation']['id'] ?? '' );
		if ( '' === $operation_id ) {
			return new \WP_Error( 'intelligence_search_continuation_expired', 'This search continuation is no longer available.' );
		}
		$replay = self::replay( $row );
		if ( null !== $replay ) {
			return $replay;
		}
		$wait     = max( 0, min( self::MAX_WAIT_SECONDS, $wait ) );
		$observed = array(
			'requested_seconds' => $wait,
			'reconnects'        => 0,
			'exhausted'         => false,
		);
		// wait=0 is a strict status read: it must not advance provider work. The one
		// exception does no provider work either: background workers already drove
		// the run terminal, so the controller only needs to record that outcome.
		$settle_only = false;
		if ( 0 === $wait ) {
			$response    = call_user_func( array( $controller, 'get_status' ), $operation_id );
			$settle_only = null !== $run_settled && is_array( $response ) && empty( $response['terminal'] ) && $run_settled( $response );
			if ( ! $settle_only ) {
				return self::response( $response, $state, $token, $observed );
			}
		}
		$lease = self::claim( $token, (int) $row->version );
		if ( '' === $lease ) {
			$observed['contended'] = true;
			$fresh_replay          = self::replay( self::authorized_row( $token ) );
			if ( null !== $fresh_replay ) {
				return $fresh_replay;
			}
			return self::response( call_user_func( array( $controller, 'get_status' ), $operation_id ), $state, $token, $observed );
		}
		$version = (int) $row->version + 1;
		try {
			$deadline = microtime( true ) + $wait;
			$response = call_user_func( array( $controller, 'get_status' ), $operation_id );
			if ( $settle_only && is_array( $response ) && empty( $response['terminal'] ) ) {
				// A zero await records the terminal outcome without draining any work.
				$response = call_user_func( array( $controller, 'reconnect' ), $operation_id, array( 'await' => array( 'time_limit_ms' => 0 ) ) );
				++$observed['reconnects'];
			}
			$attempt = 0;
			while ( $attempt < self::MAX_RECONNECTS && is_array( $response ) && empty( $response['terminal'] ) ) {
				if ( microtime( true ) >= $deadline ) {
					break;
				}
				$remaining = max( 1, (int) floor( ( $deadline - microtime( true ) ) * 1000 ) );
				$response  = call_user_func( array( $controller, 'reconnect' ), $operation_id, array( 'await' => array( 'time_limit_ms' => min( 5000, $remaining ) ) ) );
				++$observed['reconnects'];
				++$attempt;
			}
			$observed['exhausted'] = is_array( $response ) && empty( $response['terminal'] );
			$out                   = self::response( $response, $state, $token, $observed );
			if ( is_wp_error( $out ) || ! is_array( $response ) || empty( $response['terminal'] ) ) {
				return $out;
			}
			$replay = null === $terminalizer ? $out : $terminalizer( $out, $state );
			if ( is_wp_error( $replay ) ) {
				return $replay;
			}
			unset( $replay['_continuation_state'], $replay['_controller_response'] );
			if ( ! self::save_replay( $token, $replay, $lease, $version ) ) {
				return new \WP_Error( 'intelligence_search_continuation_unavailable', 'Search continuation replay storage is unavailable.' );
			}
			return $replay;
		} finally {
			self::release( $token, $lease, $version );
		}
	}

	/**
	 * Cancel an opaque continuation after resolving its private controller identity.
	 *
	 * @param \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Request_Controller $controller
	 */
	public static function cancel( string $token, object $controller ): array|\WP_Error {
		$row = self::authorized_row( $token );
		if ( is_wp_error( $row ) ) {
			return $row;
		}
		$replay = self::replay( $row, true );
		if ( null !== $replay ) {
			return $replay;
		}
		$state        = json_decode( (string) $row->state_json, true );
		$operation_id = is_array( $state ) ? (string) ( $state['operation']['id'] ?? '' ) : '';
		if ( '' === $operation_id ) {
			return new \WP_Error( 'intelligence_search_continuation_expired', 'This search continuation is no longer available.' );
		}
		$lease = self::claim( $token, (int) $row->version );
		if ( '' === $lease ) {
			$fresh_replay = self::replay( self::authorized_row( $token ), true );
			if ( null !== $fresh_replay ) {
				return $fresh_replay;
			}
			return self::response( call_user_func( array( $controller, 'get_status' ), $operation_id ), $state, $token, array( 'contended' => true ) );
		}
		$version = (int) $row->version + 1;
		try {
			$out = self::response( call_user_func( array( $controller, 'cancel' ), $operation_id ), $state, $token );
			if ( is_wp_error( $out ) ) {
				return $out;
			}
			if ( ! empty( $out['_controller_response']['terminal'] ) ) {
				$replay = $out;
				unset( $replay['_continuation_state'], $replay['_controller_response'] );
				if ( ! self::save_replay( $token, $replay, $lease, $version ) ) {
					return new \WP_Error( 'intelligence_search_continuation_unavailable', 'Search continuation replay storage is unavailable.' );
				}
			}
			unset( $out['_continuation_state'], $out['_controller_response'] );
			return $out;
		} finally {
			self::release( $token, $lease, $version );
		}
	}

	private static function response( array|\WP_Error $response, array $state, string $token, array $wait = array() ): array|\WP_Error {
		if ( is_wp_error( $response ) ) {
			return $response;
		}
		$operation                 = self::operation_shape( (string) ( $state['operation']['id'] ?? '' ), $response );
		$operation['continuation'] = $token;
		$operation['agent_slug']   = (string) ( $state['opts']['agent_slug'] ?? '' );
		if ( ! empty( $wait ) ) {
			$operation['wait'] = $wait;
		}
		return array(
			'success'              => true,
			'results'              => self::unique_results( (array) ( $state['initial_results'] ?? array() ) ),
			'stats'                => (array) ( $state['initial_stats'] ?? array() ),
			'operation'            => $operation,
			'remote_operation'     => $operation,
			'_continuation_state'  => $state,
			'_controller_response' => $response,
		);
	}

	private static function authorized_row( string $token ): mixed {
		if ( ! preg_match( '/^[A-Za-z0-9_-]{43}$/', $token ) ) {
			return new \WP_Error( 'intelligence_search_continuation_invalid', 'The search continuation is invalid.' );
		}
		if ( null === self::principal() ) {
			return new \WP_Error( 'intelligence_search_continuation_forbidden', 'The search continuation is unavailable.' );
		}
		if ( ! self::ready() ) {
			return new \WP_Error( 'intelligence_search_continuation_unavailable', 'Search continuation storage is unavailable.' );
		}
		global $wpdb;
		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM ' . self::table() . ' WHERE token_hash = %s AND owner_hash = %s', hash( 'sha256', $token ), self::principal()['token'] ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is WPDB-derived.
		if ( ! is_object( $row ) ) {
			return new \WP_Error( 'intelligence_search_continuation_forbidden', 'The search continuation is unavailable.' );
		}
		$row_data = (array) $row;
		return (int) ( $row_data['expires_at'] ?? 0 ) > time() ? $row : new \WP_Error( 'intelligence_search_continuation_expired', 'This search continuation has expired.' );
	}

	private static function claim( string $token, int $version ): string {
		global $wpdb;
		$lease = bin2hex( random_bytes( 16 ) );
		$now   = time();
		$sql   = $wpdb->prepare( 'UPDATE ' . self::table() . ' SET lease_token = %s, lease_until = %d, version = version + 1, updated_at = %d WHERE token_hash = %s AND owner_hash = %s AND version = %d AND lease_until <= %d AND expires_at > %d', $lease, $now + self::MAX_WAIT_SECONDS + 2, $now, hash( 'sha256', $token ), self::principal()['token'], $version, $now, $now ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is WPDB-derived.
		// phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- $sql is prepared above.
		return 1 === $wpdb->query( $sql ) ? $lease : '';
	}

	private static function release( string $token, string $lease, int $version ): void {
		global $wpdb;
		$wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET lease_token = \'\', lease_until = 0 WHERE token_hash = %s AND owner_hash = %s AND lease_token = %s AND version = %d', hash( 'sha256', $token ), self::principal()['token'], $lease, $version ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is WPDB-derived.
	}

	/** Save the final public envelope so later reads never rerun terminal work. */
	public static function save_replay( string $token, array $payload, string $lease, int $version ): bool {
		$json = wp_json_encode( self::project_replay( $payload ) );
		if ( ! self::within_capacity( $json ) ) {
			return false;
		}
		global $wpdb;
		return 1 === $wpdb->query( $wpdb->prepare( 'UPDATE ' . self::table() . ' SET replay_json = %s, replay_expires_at = %d WHERE token_hash = %s AND owner_hash = %s AND lease_token = %s AND version = %d', $json, time() + self::REPLAY_TTL, hash( 'sha256', $token ), self::principal()['token'], $lease, $version ) ) && empty( $wpdb->last_error ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is WPDB-derived.
	}

	private static function ready(): bool {
		global $wpdb;
		if ( ! is_object( $wpdb ) || empty( $wpdb->prefix ) || ! method_exists( $wpdb, 'query' ) ) {
			return false;
		}
		$wpdb->query( 'CREATE TABLE IF NOT EXISTS ' . self::table() . ' (token_hash char(64) NOT NULL, owner_hash char(64) NOT NULL, agent_slug varchar(191) NOT NULL, state_json longtext NOT NULL, replay_json longtext NULL, expires_at bigint NOT NULL, replay_expires_at bigint NOT NULL DEFAULT 0, lease_until bigint NOT NULL DEFAULT 0, lease_token varchar(64) NOT NULL, version bigint NOT NULL DEFAULT 1, updated_at bigint NOT NULL, PRIMARY KEY (token_hash), KEY owner_expiry (owner_hash, expires_at))' ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is WPDB-derived.
		return empty( $wpdb->last_error );
	}

	private static function cleanup(): void {
		global $wpdb;
		if ( self::ready() ) {
			$wpdb->query( $wpdb->prepare( 'DELETE FROM ' . self::table() . ' WHERE expires_at <= %d', time() ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared -- table name is WPDB-derived.
		}
	}

	private static function table(): string {
		global $wpdb;
		return $wpdb->prefix . 'intelligence_search_continuations'; }
	private static function within_capacity( mixed $json ): bool {
		return is_string( $json ) && strlen( $json ) <= self::MAX_CONTINUATION_BYTES; }
	private static function replay( mixed $row, bool $allow_expired = false ): ?array {
		if ( ! is_object( $row ) || ( ! $allow_expired && (int) ( $row->replay_expires_at ?? 0 ) <= time() ) || empty( $row->replay_json ) ) {
			return null;
		}
		$replay = json_decode( (string) $row->replay_json, true );
		return is_array( $replay ) ? $replay : null;
	}

	/** Preserve the terminal envelope contract while fitting it into durable replay storage. */
	private static function project_replay( array $payload ): array {
		if ( self::within_capacity( wp_json_encode( $payload ) ) ) {
			return $payload;
		}
		foreach ( array( array( 4096, 20, 100 ), array( 1024, 10, 50 ), array( 256, 5, 25 ), array( 64, 1, 20 ) ) as $limits ) {
			list( $string_limit, $result_limit, $array_limit ) = $limits;
			$projected = self::project_value( $payload, $string_limit, $array_limit );
			if ( isset( $payload['results'] ) && is_array( $payload['results'] ) ) {
				$projected['results'] = array_slice( self::project_value( $payload['results'], $string_limit, $array_limit ), 0, $result_limit );
			}
			if ( self::within_capacity( wp_json_encode( $projected ) ) ) {
				return $projected;
			}
		}
		return self::project_value(
			array(
				'success'          => ! empty( $payload['success'] ),
				'results'          => array_slice( (array) ( $payload['results'] ?? array() ), 0, 1 ),
				'stats'            => (array) ( $payload['stats'] ?? array() ),
				'operation'        => (array) ( $payload['operation'] ?? array() ),
				'remote_operation' => (array) ( $payload['remote_operation'] ?? array() ),
			),
			32,
			10
		);
	}

	private static function project_value( mixed $value, int $string_limit, int $array_limit, int $depth = 0 ): mixed {
		if ( is_string( $value ) ) {
			return substr( $value, 0, $string_limit );
		}
		if ( ! is_array( $value ) || $depth >= 5 ) {
			return is_scalar( $value ) || null === $value ? $value : null;
		}
		$out = array();
		foreach ( array_slice( $value, 0, $array_limit, true ) as $key => $item ) {
			$out[ is_int( $key ) ? $key : substr( (string) $key, 0, 128 ) ] = self::project_value( $item, $string_limit, $array_limit, $depth + 1 );
		}
		return $out;
	}
	/** Keep continuation rows bounded even when an API client bypasses JSON schema validation. */
	private static function bounded_options( array $opts ): array {
		$remaining = 80;
		$bound     = static function ( $value, int $depth = 0 ) use ( &$bound, &$remaining ) {
			if ( $remaining-- < 1 || $depth > 4 ) {
				return null;
			}
			if ( is_string( $value ) ) {
				return substr( $value, 0, 1024 );
			}
			if ( is_scalar( $value ) || null === $value ) {
				return $value;
			}
			if ( ! is_array( $value ) ) {
				return null;
			}
			$out = array();
			foreach ( $value as $key => $item ) {
				if ( count( $out ) >= 20 ) {
					break;
				}
				$out[ is_int( $key ) ? $key : substr( (string) $key, 0, 64 ) ] = $bound( $item, $depth + 1 );
			}
			return $out;
		};
		return (array) $bound( array_slice( $opts, 0, 40, true ) );
	}
	private static function operation_shape( string $id, array $response ): array {
		$operation = array(
			'id'            => $id,
			'run_id'        => (string) ( $response['run_id'] ?? '' ),
			'status'        => (string) ( $response['status'] ?? 'running' ),
			'reconnectable' => ! empty( $response['reconnectable'] ),
			'cancelable'    => ! empty( $response['reconnectable'] ),
		);
		// The remote workflow owns the drain-diagnostic contract; continuations also
		// load on their own, where there is no workflow response to interpret.
		return class_exists( 'Intelligence_Search_Remote_Workflow' )
			? Intelligence_Search_Remote_Workflow::with_drain_diagnostic( $operation, $response )
			: $operation;
	}
	private static function unique_results( array $results ): array {
		$out  = array();
		$seen = array();
		foreach ( $results as $result ) {
			$key = (string) wp_json_encode( is_array( $result ) ? $result : array( $result ) );
			if ( ! isset( $seen[ $key ] ) ) {
				$seen[ $key ] = true;
				$out[]        = $result; }
		}
		return $out;
	}
}
