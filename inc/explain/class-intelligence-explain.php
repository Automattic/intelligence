<?php
/**
 * Deterministic resolver and adapter dispatch for provider-neutral explain.
 *
 * @package Intelligence\Explain
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Routes explain requests to provider-owned adapters.
 */
final class Intelligence_Explain {

	/**
	 * Resolve and explain a provider-backed reference.
	 *
	 * @param array $input Explain request.
	 * @return array<string,mixed>
	 */
	public static function run( array $input ): array {
		$ref     = trim( (string) ( $input['ref'] ?? '' ) );
		$source  = strtolower( trim( (string) ( $input['source'] ?? '' ) ) );
		$context = $input['context'] ?? array();

		if ( '' === $ref ) {
			return Intelligence_Explain_Envelope::error( '', 'ref_required', 'A ref is required.' );
		}

		if ( ! is_array( $context ) || ( ! empty( $context ) && array_is_list( $context ) ) ) {
			return Intelligence_Explain_Envelope::error( $ref, 'invalid_context', 'Context must be an object.' );
		}

		$resolved = self::resolve( $ref, $source );
		if ( isset( $resolved['error'] ) ) {
			return Intelligence_Explain_Envelope::error(
				$ref,
				$resolved['error'],
				$resolved['message'],
				(array) ( $resolved['resolved'] ?? array() )
			);
		}

		/**
		 * Filters provider-owned explain adapters keyed by adapter slug.
		 *
		 * Each adapter declares a source, callback, and optional JSON Schema for
		 * caller-supplied context. Core does not infer callback arguments.
		 *
		 * @param mixed $adapters Explain adapters (array<string,array<string,mixed>>). Filter
		 *                        callbacks may return any value, so it is validated below.
		 */
		$adapters = apply_filters( 'intelligence_explain_adapters', array() );
		$adapter  = is_array( $adapters ) ? ( $adapters[ $resolved['adapter'] ] ?? null ) : null;

		if ( ! is_array( $adapter ) || (string) ( $adapter['source'] ?? '' ) !== $resolved['source'] || ! is_callable( $adapter['callback'] ?? null ) ) {
			return Intelligence_Explain_Envelope::error( $ref, 'adapter_missing', 'The resolved adapter is unavailable.', $resolved );
		}

		if ( ! self::context_matches_schema( $context, $adapter['context_schema'] ?? null ) ) {
			return Intelligence_Explain_Envelope::error( $ref, 'invalid_context', 'Context does not match the adapter schema.', $resolved );
		}

		$request = array(
			'target'  => array_intersect_key( $resolved, array_flip( array( 'ref', 'source', 'source_label', 'id', 'url', 'adapter', 'via' ) ) ),
			'context' => $context,
			'runtime' => array(
				'agent_slug' => (string) ( $input['agent_slug'] ?? '' ),
				'server'     => (string) ( $input['server'] ?? '' ),
				'principal'  => class_exists( 'Intelligence_Access_Provenance' ) ? Intelligence_Access_Provenance::current_principal() : array(),
			),
		);

		try {
			$response = call_user_func( $adapter['callback'], $request );
		} catch ( Throwable ) {
			return Intelligence_Explain_Envelope::error(
				$ref,
				'adapter_failure',
				'The adapter did not complete.',
				$resolved,
				array(
					'diagnostics' => array(
						array(
							'severity' => 'error',
							'code'     => 'adapter_exception',
							'provider' => $resolved['source'],
							'message'  => 'The explain adapter raised an exception.',
						),
					),
				)
			);
		}

		if ( self::is_wp_error( $response ) ) {
			return self::adapter_failure( $ref, $resolved, $response );
		}

		if ( is_array( $response ) && array_key_exists( 'success', $response ) && false === $response['success'] ) {
			return self::adapter_failure( $ref, $resolved, $response );
		}

		if ( ! is_array( $response ) || ! is_array( $response['explanation'] ?? null ) ) {
			return Intelligence_Explain_Envelope::error( $ref, 'invalid_response', 'The adapter returned an invalid response.', $resolved );
		}

		return Intelligence_Explain_Envelope::success( $ref, $resolved, $response );
	}

	/**
	 * Resolve a ref through exactly one provider declaration.
	 *
	 * @param string $ref             Input ref.
	 * @param string $explicit_source Optional explicit source.
	 * @return array<string,mixed>
	 */
	private static function resolve( string $ref, string $explicit_source ): array {
		$source_from_ref = '';
		$id              = '';
		$url             = filter_var( $ref, FILTER_VALIDATE_URL ) ? $ref : '';

		if ( '' === $url && preg_match( '/^([a-z0-9][a-z0-9_-]*):(.*)$/i', $ref, $match ) ) {
			$source_from_ref = strtolower( $match[1] );
			$id              = trim( $match[2] );
		}

		$source = '' !== $explicit_source ? $explicit_source : $source_from_ref;
		if ( '' === $url && '' !== $source && '' === $id && '' === $source_from_ref ) {
			$id = $ref;
		}

		if ( '' !== $explicit_source && '' !== $source_from_ref && $explicit_source !== $source_from_ref ) {
			return array(
				'error'    => 'no_resolver',
				'message'  => 'The ref source does not match the explicit source.',
				'resolved' => array( 'source' => $explicit_source ),
			);
		}

		if ( '' === $url && '' === $id ) {
			return array(
				'error'    => 'no_resolver',
				'message'  => '' === $source ? 'A bare id requires an explicit source.' : 'The source-qualified ref requires an id.',
				'resolved' => array( 'source' => $source ),
			);
		}

		/**
		 * Filters resolver declarations for provider-backed references.
		 *
		 * Declarations own a source, adapter slug, and either a matcher callback
		 * or URL/source-id patterns. More than one match fails closed.
		 *
		 * @param mixed $declarations Resolver declarations (array<int,array<string,mixed>>).
		 *                            Filter callbacks may return any value, so it is validated below.
		 */
		$declarations = apply_filters( 'intelligence_explain_resolvers', array() );
		$matches      = array();

		foreach ( is_array( $declarations ) ? $declarations : array() as $declaration ) {
			if ( ! self::valid_declaration( $declaration ) || ( '' !== $source && $source !== $declaration['source'] ) ) {
				continue;
			}

			$match = self::match( $declaration, $ref, $id, $url );
			if ( false !== $match ) {
				$matches[] = array_merge( $declaration, array_intersect_key( $match, array_flip( array( 'id', 'url' ) ) ) );
			}
		}

		if ( 0 === count( $matches ) ) {
			return array(
				'error'    => 'no_resolver',
				'message'  => 'No resolver matched this ref.',
				'resolved' => array( 'source' => $source ),
			);
		}

		if ( count( $matches ) > 1 ) {
			return array(
				'error'    => 'ambiguous_ref',
				'message'  => 'More than one resolver matched this ref.',
				'resolved' => array( 'source' => $source ),
			);
		}

		$match = $matches[0];
		return array(
			'ref'          => $ref,
			'source'       => $match['source'],
			'source_label' => (string) ( $match['source_label'] ?? $match['source'] ),
			'id'           => (string) ( $match['id'] ?? $id ),
			'url'          => (string) ( $match['url'] ?? $url ),
			'adapter'      => $match['adapter'],
			'via'          => '' !== $url ? 'url' : ( '' !== $source_from_ref ? 'source-id' : 'explicit-source' ),
		);
	}

	/**
	 * Validate a resolver declaration before using it.
	 *
	 * @param mixed $declaration Candidate declaration.
	 * @return bool
	 */
	private static function valid_declaration( $declaration ): bool {
		if ( ! is_array( $declaration ) ) {
			return false;
		}

		$source  = (string) ( $declaration['source'] ?? '' );
		$adapter = (string) ( $declaration['adapter'] ?? '' );
		if ( ! preg_match( '/^[a-z0-9][a-z0-9_-]*$/', $source ) || ! preg_match( '/^[a-z0-9][a-z0-9_.-]*$/i', $adapter ) ) {
			return false;
		}

		return is_callable( $declaration['matcher'] ?? null )
			|| '' !== (string) ( $declaration['url_pattern'] ?? '' )
			|| '' !== (string) ( $declaration['source_id_pattern'] ?? '' );
	}

	/**
	 * Match a resolver declaration without allowing it to change ownership.
	 *
	 * @param array  $declaration Resolver declaration.
	 * @param string $ref         Original ref.
	 * @param string $id          Parsed id.
	 * @param string $url         Parsed URL.
	 * @return array<string,mixed>|false
	 */
	private static function match( array $declaration, string $ref, string $id, string $url ) {
		if ( is_callable( $declaration['matcher'] ?? null ) ) {
			try {
				$result = call_user_func( $declaration['matcher'], $ref );
			} catch ( Throwable ) {
				return false;
			}

			return is_array( $result ) ? $result : ( $result ? array() : false );
		}

		$pattern = '' !== $url ? (string) ( $declaration['url_pattern'] ?? '' ) : (string) ( $declaration['source_id_pattern'] ?? '' );
		if ( '' === $pattern || 1 !== preg_match( $pattern, '' !== $url ? $url : $id ) ) {
			return false;
		}

		return array();
	}

	/**
	 * Validate explicit adapter context against its declared JSON Schema.
	 *
	 * @param array $context Explicit caller context.
	 * @param mixed $schema  Adapter context schema.
	 * @return bool
	 */
	private static function context_matches_schema( array $context, $schema ): bool {
		if ( null === $schema ) {
			return true;
		}

		if ( ! is_array( $schema ) ) {
			return false;
		}

		$schema['type'] = $schema['type'] ?? 'object';
		if ( function_exists( 'rest_validate_value_from_schema' ) ) {
			$result = rest_validate_value_from_schema( $context, $schema, 'context' );
			return ! self::is_wp_error( $result );
		}

		return self::matches_schema_fallback( $context, $schema );
	}

	/**
	 * Minimal standalone validator used only when WordPress REST is unavailable.
	 *
	 * @param mixed $value  Value to validate.
	 * @param array $schema JSON Schema fragment.
	 * @return bool
	 */
	private static function matches_schema_fallback( $value, array $schema ): bool {
		$type = $schema['type'] ?? null;
		if ( is_array( $type ) ) {
			foreach ( $type as $candidate ) {
				if ( self::matches_schema_fallback( $value, array_merge( $schema, array( 'type' => $candidate ) ) ) ) {
					return true;
				}
			}
			return false;
		}

		$matches_type = match ( $type ) {
			'object'  => is_array( $value ) && ( empty( $value ) || ! array_is_list( $value ) ),
			'array'   => is_array( $value ) && array_is_list( $value ),
			'string'  => is_string( $value ),
			'integer' => is_int( $value ),
			'number'  => is_int( $value ) || is_float( $value ),
			'boolean' => is_bool( $value ),
			'null'    => null === $value,
			default   => true,
		};

		if ( ! $matches_type || ( isset( $schema['enum'] ) && ! in_array( $value, (array) $schema['enum'], true ) ) ) {
			return false;
		}

		if ( 'object' === $type ) {
			$properties = is_array( $schema['properties'] ?? null ) ? $schema['properties'] : array();
			foreach ( (array) ( $schema['required'] ?? array() ) as $key ) {
				if ( ! is_string( $key ) || ! array_key_exists( $key, $value ) ) {
					return false;
				}
			}
			foreach ( $value as $key => $item ) {
				if ( isset( $properties[ $key ] ) && is_array( $properties[ $key ] ) ) {
					if ( ! self::matches_schema_fallback( $item, $properties[ $key ] ) ) {
						return false;
					}
				} elseif ( false === ( $schema['additionalProperties'] ?? true ) ) {
					return false;
				}
			}
		}

		if ( 'array' === $type && is_array( $schema['items'] ?? null ) ) {
			foreach ( $value as $item ) {
				if ( ! self::matches_schema_fallback( $item, $schema['items'] ) ) {
					return false;
				}
			}
		}

		return true;
	}

	/**
	 * Normalize a provider-declared failure without changing the core code.
	 *
	 * @param string              $ref      Original ref.
	 * @param array<string,mixed> $resolved Resolved target.
	 * @param mixed               $response Adapter response.
	 * @return array<string,mixed>
	 */
	private static function adapter_failure( string $ref, array $resolved, $response ): array {
		$payload = array();
		$code    = 'adapter_error';
		$message = 'The explain adapter reported a failure.';

		if ( self::is_wp_error( $response ) ) {
			$code    = (string) $response->get_error_code();
			$message = (string) $response->get_error_message();
			$data    = $response->get_error_data();
			$payload = is_array( $data ) ? $data : array();
		} elseif ( is_array( $response ) ) {
			$payload = $response;
			$error   = $response['error'] ?? array();
			if ( is_array( $error ) ) {
				$code    = (string) ( $error['code'] ?? $code );
				$message = (string) ( $error['message'] ?? $message );
			} elseif ( is_scalar( $error ) ) {
				$message = (string) $error;
			}
		}

		$payload['diagnostics']   = is_array( $payload['diagnostics'] ?? null ) ? $payload['diagnostics'] : array();
		$payload['diagnostics'][] = array(
			'severity' => 'error',
			'code'     => self::bounded_code( $code ),
			'provider' => $resolved['source'],
			'message'  => $message,
		);

		return Intelligence_Explain_Envelope::error(
			$ref,
			'adapter_failure',
			'The adapter did not complete.',
			$resolved,
			$payload
		);
	}

	/**
	 * Detect WP_Error without requiring WordPress in standalone contract tests.
	 *
	 * @param mixed $value Candidate value.
	 * @return bool
	 */
	private static function is_wp_error( $value ): bool {
		return function_exists( 'is_wp_error' ) && is_wp_error( $value );
	}

	/**
	 * Normalize an adapter-owned diagnostic code.
	 *
	 * @param string $code Raw code.
	 * @return string
	 */
	private static function bounded_code( string $code ): string {
		$code = strtolower( (string) preg_replace( '/[^a-z0-9_.-]+/i', '_', $code ) );
		$code = trim( $code, '_' );
		return '' !== $code ? substr( $code, 0, 100 ) : 'adapter_error';
	}
}
