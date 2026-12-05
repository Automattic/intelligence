<?php
/**
 * Provider-neutral envelope normalization for the explain lane.
 *
 * @package Intelligence\Explain
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Builds bounded, versioned explain envelopes.
 */
final class Intelligence_Explain_Envelope {

	public const SCHEMA = 'intelligence/explain/v1';

	private const MAX_LIST  = 50;
	private const MAX_TEXT  = 1000;
	private const MAX_DEPTH = 5;

	/**
	 * Build a successful explain envelope.
	 *
	 * @param string $ref      Original ref.
	 * @param array  $resolved Resolved target.
	 * @param array  $response Adapter response.
	 * @return array<string,mixed>
	 */
	public static function success( string $ref, array $resolved, array $response ): array {
		$explanation = is_array( $response['explanation'] ?? null ) ? $response['explanation'] : array();
		$envelope    = array(
			'schema'      => self::SCHEMA,
			'success'     => true,
			'ref'         => self::text( $ref ),
			'resolved'    => self::resolved( $resolved ),
			'explanation' => array(
				'summary'  => self::text( $explanation['summary'] ?? '' ),
				'facts'    => self::records( $explanation['facts'] ?? array(), true ),
				'unknowns' => self::records( $explanation['unknowns'] ?? array(), true ),
				'warnings' => self::records( $explanation['warnings'] ?? array(), true ),
			),
			'evidence'    => self::records( $response['evidence'] ?? array() ),
			'access'      => self::access( $response['access'] ?? array() ),
			'metadata'    => self::map( $response['metadata'] ?? array() ),
		);

		return self::attach_diagnostics( $envelope, $response );
	}

	/**
	 * Build a failed explain envelope.
	 *
	 * @param string $ref      Original ref.
	 * @param string $code     Stable core error code.
	 * @param string $message  Bounded public message.
	 * @param array  $resolved Resolved target, when known.
	 * @param array  $response Provider diagnostics and access metadata.
	 * @return array<string,mixed>
	 */
	public static function error( string $ref, string $code, string $message, array $resolved = array(), array $response = array() ): array {
		$envelope = array(
			'schema'      => self::SCHEMA,
			'success'     => false,
			'ref'         => self::text( $ref ),
			'resolved'    => self::resolved( $resolved ),
			'error'       => array(
				'code'    => self::text( $code ),
				'message' => self::text( $message ),
			),
			'access'      => self::access( $response['access'] ?? array() ),
			'providers'   => array(),
			'diagnostics' => array(),
		);

		return self::attach_diagnostics( $envelope, $response );
	}

	/**
	 * Attach bounded canonical provider diagnostics.
	 *
	 * @param array $envelope Explain envelope.
	 * @param array $response Adapter response.
	 * @return array<string,mixed>
	 */
	private static function attach_diagnostics( array $envelope, array $response ): array {
		$providers   = self::records( $response['providers'] ?? array() );
		$diagnostics = self::diagnostics( $response['diagnostics'] ?? array() );

		if ( class_exists( 'Intelligence_Provider_Diagnostics' ) ) {
			return Intelligence_Provider_Diagnostics::attach(
				$envelope,
				Intelligence_Provider_Diagnostics::merge(
					array(
						'providers'   => array_slice( (array) ( $envelope['providers'] ?? array() ), 0, self::MAX_LIST ),
						'diagnostics' => array_slice( (array) ( $envelope['diagnostics'] ?? array() ), 0, self::MAX_LIST ),
					),
					array(
						'providers'   => $providers,
						'diagnostics' => $diagnostics,
					)
				)
			);
		}

		$envelope['providers']   = $providers;
		$envelope['diagnostics'] = $diagnostics;
		return $envelope;
	}

	/**
	 * Normalize resolved target identity.
	 *
	 * @param array $resolved Raw resolved target.
	 * @return array<string,string>
	 */
	private static function resolved( array $resolved ): array {
		return array(
			'source'       => self::text( $resolved['source'] ?? '' ),
			'source_label' => self::text( $resolved['source_label'] ?? '' ),
			'id'           => self::text( $resolved['id'] ?? '' ),
			'url'          => self::text( $resolved['url'] ?? '' ),
			'adapter'      => self::text( $resolved['adapter'] ?? '' ),
			'via'          => self::text( $resolved['via'] ?? '' ),
		);
	}

	/**
	 * Normalize a bounded list of structured records.
	 *
	 * @param mixed $records     Candidate records.
	 * @param bool  $require_key Whether each record needs a namespaced fact key.
	 * @return array<int,array<string,mixed>>
	 */
	private static function records( $records, bool $require_key = false ): array {
		if ( ! is_array( $records ) ) {
			return array();
		}

		if ( ! array_is_list( $records ) ) {
			$records = array( $records );
		}

		$out = array();
		foreach ( array_slice( $records, 0, self::MAX_LIST ) as $record ) {
			if ( ! is_array( $record ) || array_is_list( $record ) ) {
				continue;
			}

			$key = is_scalar( $record['key'] ?? null ) ? (string) $record['key'] : '';
			if ( $require_key && ! preg_match( '/^[a-z0-9][a-z0-9_.-]*:[a-z0-9][a-z0-9_.-]*$/i', $key ) ) {
				continue;
			}

			$clean = self::map( $record );
			if ( ! empty( $clean ) ) {
				$out[] = $clean;
			}
		}

		return $out;
	}

	/**
	 * Normalize structured metadata recursively.
	 *
	 * @param mixed $value Candidate map.
	 * @return array<string,mixed>
	 */
	private static function map( $value ): array {
		if ( ! is_array( $value ) || ( ! empty( $value ) && array_is_list( $value ) ) ) {
			return array();
		}

		$clean = self::value( $value, 0 );
		return is_array( $clean ) ? $clean : array();
	}

	/**
	 * Recursively preserve safe scalar types and bounded structures.
	 *
	 * @param mixed $value Candidate value.
	 * @param int   $depth Current nesting depth.
	 * @return mixed
	 */
	private static function value( $value, int $depth ) {
		if ( $depth >= self::MAX_DEPTH ) {
			return null;
		}

		if ( is_string( $value ) ) {
			return self::text( $value );
		}

		if ( is_int( $value ) || is_float( $value ) || is_bool( $value ) || null === $value ) {
			return $value;
		}

		if ( ! is_array( $value ) ) {
			return null;
		}

		$out = array();
		foreach ( array_slice( $value, 0, self::MAX_LIST, true ) as $key => $item ) {
			$clean = self::value( $item, $depth + 1 );
			if ( array_is_list( $value ) ) {
				$out[] = $clean;
			} else {
				$out[ self::text( $key ) ] = $clean;
			}
		}

		return $out;
	}

	/**
	 * Normalize access through the shared restrictive provenance contract.
	 *
	 * @param mixed $access Candidate access metadata.
	 * @return array<string,mixed>
	 */
	private static function access( $access ): array {
		$access = is_array( $access ) ? $access : array();
		if ( class_exists( 'Intelligence_Access_Provenance' ) ) {
			return Intelligence_Access_Provenance::build_access( $access );
		}

		return self::map( $access );
	}

	/**
	 * Normalize bounded diagnostic records.
	 *
	 * @param mixed $diagnostics Candidate diagnostics.
	 * @return array<int,array<string,mixed>>
	 */
	private static function diagnostics( $diagnostics ): array {
		if ( ! is_array( $diagnostics ) ) {
			return array();
		}

		if ( ! array_is_list( $diagnostics ) ) {
			$diagnostics = array( $diagnostics );
		}

		$out = array();
		foreach ( array_slice( $diagnostics, 0, self::MAX_LIST ) as $diagnostic ) {
			if ( ! is_array( $diagnostic ) ) {
				continue;
			}

			$next_commands = array();
			foreach ( array_slice( (array) ( $diagnostic['next_commands'] ?? array() ), 0, self::MAX_LIST ) as $command ) {
				if ( is_scalar( $command ) ) {
					$next_commands[] = self::text( $command );
				}
			}

			$out[] = array_filter(
				array(
					'severity'      => self::text( $diagnostic['severity'] ?? 'warning' ),
					'code'          => self::text( $diagnostic['code'] ?? 'explain_diagnostic' ),
					'provider'      => self::text( $diagnostic['provider'] ?? '' ),
					'server'        => self::text( $diagnostic['server'] ?? '' ),
					'message'       => self::text( $diagnostic['message'] ?? '' ),
					'next_commands' => $next_commands,
				),
				static fn( $value ) => '' !== $value && array() !== $value
			);
		}

		return $out;
	}

	/**
	 * Normalize and bound text.
	 *
	 * @param mixed $value Candidate text.
	 * @return string
	 */
	private static function text( $value ): string {
		$value = is_scalar( $value ) ? (string) $value : '';
		$value = trim( (string) preg_replace( '/\s+/', ' ', $value ) );
		return strlen( $value ) > self::MAX_TEXT ? substr( $value, 0, self::MAX_TEXT - 3 ) . '...' : $value;
	}
}
