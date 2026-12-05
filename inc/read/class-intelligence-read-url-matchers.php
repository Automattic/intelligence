<?php
/**
 * Provider-declared ref resolver evaluation for the read lane.
 *
 * Providers declare URL/ref patterns, optional tools/intent targets, and
 * capture-to-param mappings. This class only evaluates those declarations;
 * provider URL semantics live in declaration registrars, not here.
 *
 * Declaration shape:
 *
 * array(
 *   'provider'  => 'slack',
 *   'resolvers' => array(
 *     array(
 *       'pattern' => '#^https?://[^/]+\.slack\.com/archives/(?<channel>[^/?#]+)/?$#i',
 *       'intent'  => Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_ID,
 *       'tools'   => array( 'messages' ),
 *       'id'      => '$channel',
 *       'params'  => array(
 *         'channel' => '$channel',
 *         'limit'   => 20,
 *       ),
 *     ),
 *   ),
 * )
 *
 * `params` values may reference named captures (`$channel`) or built-ins
 * (`$ref`, `$url`, `$id`). Literal values become defaults; array values are
 * rendered recursively so provider declarations can target list-shaped params.
 *
 * @package Intelligence\Read
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Generic read ref resolver evaluator.
 *
 * @since 1.0.0
 */
final class Intelligence_Read_Url_Matchers {

	/**
	 * Resolve a ref/URL to a provider, target hint, and params.
	 *
	 * @since 1.0.0
	 *
	 * @param string $ref      User ref or URL.
	 * @param string $provider Optional provider slug filter for explicit --source.
	 * @return array { provider: string, id: string, params: array, tool: string, intent: string }
	 */
	public static function match( string $ref, string $provider = '' ): array {
		$ref      = trim( $ref );
		$provider = strtolower( trim( $provider ) );

		if ( '' === $ref ) {
			return self::empty_match();
		}

		foreach ( self::all_resolvers() as $resolver ) {
			$resolver_provider = strtolower( (string) ( $resolver['provider'] ?? '' ) );
			if ( '' === $resolver_provider || ( '' !== $provider && $provider !== $resolver_provider ) ) {
				continue;
			}

			$pattern = (string) ( $resolver['pattern'] ?? '' );
			if ( '' === $pattern || ! self::looks_like_regex( $pattern ) ) {
				continue;
			}

			$captures = self::capture( $pattern, $ref );
			if ( null === $captures ) {
				continue;
			}

			$id            = self::render_value( $resolver['id'] ?? '', $captures, $ref, '' );
			$params        = self::render_params( is_array( $resolver['params'] ?? null ) ? $resolver['params'] : array(), $captures, $ref, $id );
			$augmentations = self::render_augmentations( is_array( $resolver['augmentations'] ?? null ) ? $resolver['augmentations'] : array(), $captures, $ref, $id );
			$aliases       = self::normalize_aliases( is_array( $resolver['extra_param_aliases'] ?? null ) ? $resolver['extra_param_aliases'] : array() );

			$tools = self::normalize_tools( $resolver['tools'] ?? ( $resolver['tool'] ?? null ) );

			return array(
				'provider'            => $resolver_provider,
				'id'                  => $id,
				'params'              => $params,
				'tool'                => (string) ( $tools[0] ?? '' ),
				'tools'               => $tools,
				'intent'              => (string) ( $resolver['intent'] ?? '' ),
				'extra_param_aliases' => $aliases,
				'augmentations'       => $augmentations,
			);
		}

		return self::empty_match();
	}

	/**
	 * Return flattened provider resolver declarations.
	 *
	 * @return array[]
	 */
	public static function all_resolvers(): array {
		/**
		 * Filter provider-declared read resolver declarations.
		 *
		 * Each provider declaration may include a `provider` slug and a
		 * `resolvers` list. Each resolver declares a regex `pattern`, optional
		 * `tool`, optional `intent`, optional `id` template, and `params` map.
		 *
		 * @since 1.0.0
		 *
		 * @param array[] $declarations Provider read resolver declarations.
		 */
		$declarations = (array) apply_filters( 'intelligence_read_resolvers', array() );
		$declarations = array_merge( $declarations, self::source_metadata_declarations() );

		$resolvers = array();
		foreach ( $declarations as $declaration ) {
			$provider = strtolower( trim( (string) ( $declaration['provider'] ?? '' ) ) );
			if ( '' === $provider ) {
				continue;
			}

			$declared_resolvers = is_array( $declaration['resolvers'] ?? null ) ? $declaration['resolvers'] : array();
			foreach ( $declared_resolvers as $resolver ) {
				if ( ! is_array( $resolver ) ) {
					continue;
				}
				$resolver['provider'] = $provider;
				$resolvers[]          = $resolver;
			}
		}

		return $resolvers;
	}

	/**
	 * Load read resolver declarations embedded in source/provider metadata.
	 *
	 * @return array[]
	 */
	private static function source_metadata_declarations(): array {
		if ( ! class_exists( 'Intelligence_Sources' ) ) {
			return array();
		}

		$declarations = array();
		$sources      = Intelligence_Sources::all();
		foreach ( $sources as $provider => $metadata ) {
			$read_resolvers = $metadata['read_resolvers'] ?? array();
			if ( empty( $read_resolvers ) ) {
				continue;
			}
			$declarations[] = array(
				'provider'  => $provider,
				'resolvers' => $read_resolvers,
			);
		}

		return $declarations;
	}

	/**
	 * Empty resolver result.
	 *
	 * @return array
	 */
	private static function empty_match(): array {
		return array(
			'provider'            => '',
			'id'                  => '',
			'params'              => array(),
			'tool'                => '',
			'tools'               => array(),
			'intent'              => '',
			'extra_param_aliases' => array(),
			'augmentations'       => array(),
		);
	}

	/**
	 * Normalize resolver-declared preferred tool names.
	 *
	 * @param mixed $tools Optional tool-name list.
	 * @return string[]
	 */
	private static function normalize_tools( $tools ): array {
		$out = array();
		if ( is_string( $tools ) ) {
			$tools = array( $tools );
		}
		if ( is_array( $tools ) ) {
			foreach ( $tools as $tool ) {
				$tool = trim( (string) $tool );
				if ( '' !== $tool ) {
					$out[] = $tool;
				}
			}
		}

		return array_values( array_unique( $out ) );
	}

	/**
	 * Render follow-up read augmentations from resolver declarations.
	 *
	 * @param array  $augmentations Augmentation declarations.
	 * @param array  $captures      Regex captures.
	 * @param string $ref           Original ref.
	 * @param string $id            Resolved id.
	 * @return array[]
	 */
	private static function render_augmentations( array $augmentations, array $captures, string $ref, string $id ): array {
		$out = array();
		foreach ( $augmentations as $augmentation ) {
			if ( ! is_array( $augmentation ) ) {
				continue;
			}

			$tool = trim( (string) ( $augmentation['tool'] ?? '' ) );
			$name = trim( (string) ( $augmentation['name'] ?? $tool ) );
			if ( '' === $tool || '' === $name ) {
				continue;
			}

			$out[] = array(
				'name'   => $name,
				'tool'   => $tool,
				'params' => self::render_params( is_array( $augmentation['params'] ?? null ) ? $augmentation['params'] : array(), $captures, $ref, $id ),
			);
		}

		return $out;
	}

	/**
	 * Capture named and numeric regex matches.
	 *
	 * @param string $pattern Regex pattern.
	 * @param string $ref     Ref to match.
	 * @return array|null
	 */
	private static function capture( string $pattern, string $ref ): ?array {
		$matches = array();
		$result  = preg_match( $pattern, $ref, $matches );
		if ( 1 !== $result ) {
			return null;
		}

		$captures = array();
		foreach ( $matches as $key => $value ) {
			if ( is_string( $key ) ) {
				$captures[ $key ] = rawurldecode( (string) $value );
			}
		}

		return $captures;
	}

	/**
	 * Render a parameter map from templates/defaults.
	 *
	 * @param array  $params   Param declaration map.
	 * @param array  $captures Regex captures.
	 * @param string $ref      Original ref.
	 * @param string $id       Resolved id.
	 * @return array
	 */
	private static function render_params( array $params, array $captures, string $ref, string $id ): array {
		$out = array();
		foreach ( $params as $name => $value ) {
			if ( ! is_string( $name ) || '' === $name ) {
				continue;
			}
			$out[ $name ] = self::render_param_value( $value, $captures, $ref, $id );
		}
		return $out;
	}

	/**
	 * Render a parameter value, preserving nested arrays and scalar defaults.
	 *
	 * @param mixed  $value    Template/default value.
	 * @param array  $captures Regex captures.
	 * @param string $ref      Original ref.
	 * @param string $id       Resolved id.
	 * @return mixed
	 */
	private static function render_param_value( $value, array $captures, string $ref, string $id ) {
		if ( is_array( $value ) ) {
			$out = array();
			foreach ( $value as $key => $item ) {
				$out[ $key ] = self::render_param_value( $item, $captures, $ref, $id );
			}
			return $out;
		}

		return is_string( $value ) ? self::render_value( $value, $captures, $ref, $id ) : $value;
	}

	/**
	 * Normalize resolver-declared caller hint aliases.
	 *
	 * @param array $aliases Raw alias map.
	 * @return array<string,string>
	 */
	private static function normalize_aliases( array $aliases ): array {
		$out = array();
		foreach ( $aliases as $from => $to ) {
			$from = strtolower( trim( (string) $from ) );
			$to   = trim( (string) $to );
			if ( '' === $from || '' === $to ) {
				continue;
			}
			$out[ $from ] = $to;
		}
		return $out;
	}

	/**
	 * Render a scalar template value.
	 *
	 * @param mixed  $value    Template/default value.
	 * @param array  $captures Regex captures.
	 * @param string $ref      Original ref.
	 * @param string $id       Resolved id.
	 * @return string
	 */
	private static function render_value( $value, array $captures, string $ref, string $id ): string {
		if ( ! is_string( $value ) ) {
			return is_scalar( $value ) ? (string) $value : '';
		}

		$vars = array_merge(
			array(
				'ref' => $ref,
				'url' => $ref,
				'id'  => $id,
			),
			$captures
		);

		return (string) preg_replace_callback(
			'/\$([A-Za-z_][A-Za-z0-9_]*)/',
			static function ( array $m ) use ( $vars ): string {
				$key = $m[1];
				return array_key_exists( $key, $vars ) ? (string) $vars[ $key ] : '';
			},
			$value
		);
	}

	/**
	 * True if a pattern string looks like a regex.
	 *
	 * @param string $pattern Candidate pattern.
	 * @return bool
	 */
	private static function looks_like_regex( string $pattern ): bool {
		if ( strlen( $pattern ) < 3 ) {
			return false;
		}
		$first = $pattern[0];
		if ( ctype_alnum( $first ) ) {
			return false;
		}
		$body = rtrim( substr( $pattern, 1 ), 'imsxuADSUXJ' );
		return '' !== $body && substr( $body, -1 ) === $first;
	}
}
