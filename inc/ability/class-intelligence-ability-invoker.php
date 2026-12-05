<?php
/**
 * Intelligence Ability Invoker
 *
 * Single helper for resolving and executing WP Abilities API abilities.
 * Centralizes the two-step dance every Intelligence caller used to
 * repeat inline:
 *
 *   1. `$ability = wp_get_ability( $slug )`   — registered as WP_Ability?
 *   2. `is_wp_error( $result )`               — call + surface errors
 *
 * Callers get one call and a single structured envelope:
 *
 *   [
 *     'ok'     => bool,        // true iff ability exists + execute didn't WP_Error
 *     'result' => array|null,  // raw ability return when ok; null otherwise
 *     'error'  => string,      // human message when !ok
 *     'reason' => string,      // '' | 'not_registered' | 'wp_error' | 'invalid_input'
 *   ]
 *
 * Business-level success/failure on the ability's own payload
 * (e.g. `$result['success']`) is left to the caller — that's shape
 * the invoker can't know about.
 *
 * The Abilities API itself is required by the plugin header
 * (`Requires at least: 6.9`), unconditionally loaded by core in
 * `wp-settings.php`, and re-gated at bootstrap via
 * `class_exists( 'WP_Ability' )` before any require_once under `inc/`.
 * `wp_get_ability()` is therefore always defined and `WP_Ability::execute()`
 * is a concrete public method on the base class — no defensive
 * `function_exists()` or `method_exists()` guards are needed here.
 *
 * The `instanceof WP_Ability` check mirrors core's own pattern in
 * `WP_AI_Client_Ability_Function_Resolver::call()` and matches
 * `wp_get_ability()`'s declared `?WP_Ability` return type.
 *
 * @package Intelligence\Ability
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Thin resolver + execute wrapper around the WP Abilities API.
 *
 * @since 1.0.0
 */
final class Intelligence_Ability_Invoker {

	/**
	 * Intelligence-owned callbacks allowed for internal fan-out.
	 *
	 * Public callers still go through `WP_Ability::execute()` and its permission
	 * wrapper. Internal callers can only bypass that wrapper for callbacks
	 * explicitly registered by Intelligence-owned ability classes.
	 *
	 * @var array<string, callable>
	 */
	private static array $internal_callbacks = array();

	/**
	 * Input schemas for internal callbacks that declare a closed input shape.
	 *
	 * `invoke_internal()` bypasses `WP_Ability::validate_input()`, so schemas
	 * with `additionalProperties: false` are enforced here for top-level keys.
	 *
	 * @var array<string, array>
	 */
	private static array $internal_schemas = array();

	/**
	 * Reason codes returned alongside failures.
	 */
	public const REASON_NONE           = '';
	public const REASON_NOT_REGISTERED = 'not_registered';
	public const REASON_WP_ERROR       = 'wp_error';
	public const REASON_INVALID_INPUT  = 'invalid_input';

	/**
	 * Error code for rejected unknown input keys (mutation envelope shape).
	 */
	public const ERROR_CODE_INVALID_INPUT = 'intelligence_invalid_input';

	/**
	 * Resolve an ability instance by slug.
	 *
	 * Returns null when the ability isn't registered (or the registry
	 * returned something that isn't a `WP_Ability`). Callers that don't
	 * care about the reason — e.g. "best-effort write, skip silently
	 * when unavailable" — can use this directly.
	 *
	 * @since 1.0.0
	 *
	 * @param string $slug Ability slug (e.g. `intelligence/wiki-read`).
	 * @return WP_Ability|null Ability instance or null.
	 */
	public static function get( string $slug ): ?WP_Ability {
		$ability = wp_get_ability( $slug );
		return $ability instanceof WP_Ability ? $ability : null;
	}

	/**
	 * Invoke an ability and return a structured envelope.
	 *
	 * @since 1.0.0
	 *
	 * @param string $slug  Ability slug.
	 * @param array  $input Input payload passed verbatim to `execute()`.
	 * @return array{ok:bool,result:?array,error:string,reason:string}
	 */
	public static function invoke( string $slug, array $input = array() ): array {
		$ability = wp_get_ability( $slug );
		if ( ! $ability instanceof WP_Ability ) {
			return self::failure(
				self::REASON_NOT_REGISTERED,
				sprintf( 'Ability `%s` is not registered.', $slug )
			);
		}

		$result = $ability->execute( $input );

		if ( is_wp_error( $result ) ) {
			return self::failure(
				self::REASON_WP_ERROR,
				$result->get_error_message()
			);
		}

		return array(
			'ok'     => true,
			'result' => is_array( $result ) ? $result : array(),
			'error'  => '',
			'reason' => self::REASON_NONE,
		);
	}

	/**
	 * Register an Intelligence-owned callback for internal fan-out.
	 *
	 * @since 1.0.0
	 *
	 * @param string   $slug         Ability slug.
	 * @param callable $callback     Execute callback.
	 * @param array    $input_schema Optional registered input schema. When it
	 *                               declares `additionalProperties: false`,
	 *                               unknown top-level keys are rejected before
	 *                               the callback runs.
	 */
	public static function register_internal_callback( string $slug, callable $callback, array $input_schema = array() ): void {
		self::$internal_callbacks[ $slug ] = $callback;
		if ( empty( $input_schema ) ) {
			unset( self::$internal_schemas[ $slug ] );
		} else {
			self::$internal_schemas[ $slug ] = $input_schema;
		}
	}

	/**
	 * Return top-level input keys not declared by a closed object schema.
	 *
	 * Only schemas with `additionalProperties === false` are closed; open
	 * schemas always return an empty list.
	 *
	 * @param array $schema Input schema.
	 * @param array $input  Input payload.
	 * @return string[] Unknown keys, in input order.
	 */
	public static function unknown_input_keys( array $schema, array $input ): array {
		if ( false !== ( $schema['additionalProperties'] ?? true ) ) {
			return array();
		}

		$properties = is_array( $schema['properties'] ?? null ) ? $schema['properties'] : array();
		$unknown    = array();
		foreach ( array_keys( $input ) as $key ) {
			if ( ! array_key_exists( (string) $key, $properties ) ) {
				$unknown[] = (string) $key;
			}
		}

		return $unknown;
	}

	/**
	 * Build the human message for rejected unknown input keys.
	 *
	 * Mirrors core's `<key> is not a valid property of Object.` wording and
	 * adds a "did you mean" hint when a declared property is close.
	 *
	 * @param string[] $unknown    Unknown keys.
	 * @param string[] $known_keys Declared property names.
	 * @return string
	 */
	public static function unknown_input_keys_message( array $unknown, array $known_keys ): string {
		$parts = array();
		foreach ( $unknown as $key ) {
			$message    = sprintf( 'Unknown input key: %s', $key );
			$suggestion = self::suggest_input_key( $key, $known_keys );
			if ( null !== $suggestion ) {
				$message .= sprintf( ' (did you mean "%s"?)', $suggestion );
			}
			$parts[] = $message . sprintf( '. %s is not a valid property of Object.', $key );
		}

		return implode( ' ', $parts );
	}

	/**
	 * Suggest a declared property for a misspelled/aliased key.
	 *
	 * @param string   $key        Unknown key.
	 * @param string[] $known_keys Declared property names.
	 * @return string|null
	 */
	private static function suggest_input_key( string $key, array $known_keys ): ?string {
		$normalized = strtolower( $key );
		$stripped   = (string) preg_replace( '/_(id|ids|slug|path|ref)$/', '', $normalized );
		$best       = null;
		$best_score = PHP_INT_MAX;
		foreach ( $known_keys as $known ) {
			$known = (string) $known;
			if ( $known === $stripped || (string) preg_replace( '/_(id|ids|slug|path|ref)$/', '', $known ) === $stripped ) {
				return $known;
			}
			$score = levenshtein( $normalized, strtolower( $known ) );
			if ( $score < $best_score ) {
				$best_score = $score;
				$best       = $known;
			}
		}

		return ( null !== $best && $best_score <= 2 ) ? $best : null;
	}

	/**
	 * Invoke an ability's execute callback without re-running permissions.
	 *
	 * Use this only for internal fan-out after the entry-point command, REST
	 * route, or ability has already performed its permission check. Re-entering
	 * `WP_Ability::execute()` from CLI/system contexts can fail because there is
	 * no logged-in current user even though the outer operation is allowed.
	 *
	 * @since 1.0.0
	 *
	 * @param string $slug  Ability slug.
	 * @param array  $input Input payload passed to the ability execute callback.
	 * @return array{ok:bool,result:?array,error:string,reason:string}
	 */
	public static function invoke_internal( string $slug, array $input = array() ): array {
		$callback = self::get_internal_callback( $slug );
		if ( null === $callback ) {
			return self::failure(
				self::REASON_NOT_REGISTERED,
				sprintf( 'Ability `%s` is not registered for internal invocation.', $slug )
			);
		}

		// Internal fan-out skips WP_Ability::validate_input(), so enforce
		// closed input schemas here: unknown keys (e.g. `parent_id` for
		// `parent`) must fail loudly instead of silently writing elsewhere.
		$schema  = self::$internal_schemas[ $slug ] ?? array();
		$unknown = self::unknown_input_keys( $schema, $input );
		if ( ! empty( $unknown ) ) {
			$known   = array_map( 'strval', array_keys( is_array( $schema['properties'] ?? null ) ? $schema['properties'] : array() ) );
			$message = sprintf(
				'Ability `%s` has invalid input. %s',
				$slug,
				self::unknown_input_keys_message( $unknown, $known )
			);

			return array(
				'ok'     => false,
				'result' => array(
					'success'      => false,
					'outcome'      => 'rejected',
					'retry_safe'   => true,
					'error_code'   => self::ERROR_CODE_INVALID_INPUT,
					'message'      => $message,
					'invalid_keys' => $unknown,
				),
				'error'  => $message,
				'reason' => self::REASON_INVALID_INPUT,
			);
		}

		try {
			$result = call_user_func( $callback, $input );
		} catch ( Throwable $e ) {
			return self::failure( self::REASON_WP_ERROR, $e->getMessage() );
		}

		if ( is_wp_error( $result ) ) {
			return self::failure(
				self::REASON_WP_ERROR,
				$result->get_error_message()
			);
		}

		return array(
			'ok'     => true,
			'result' => is_array( $result ) ? $result : array(),
			'error'  => '',
			'reason' => self::REASON_NONE,
		);
	}

	/**
	 * Test whether an ability is resolvable without executing it.
	 *
	 * Useful for feature gates that want to know "is this optional
	 * surface available?" without building an input payload.
	 *
	 * @since 1.0.0
	 *
	 * @param string $slug Ability slug.
	 * @return bool
	 */
	public static function is_available( string $slug ): bool {
		return null !== self::get( $slug );
	}

	/**
	 * Return an explicitly registered internal callback.
	 *
	 * @since 1.0.0
	 *
	 * @param string $slug Ability slug.
	 * @return callable|null
	 */
	public static function get_internal_callback( string $slug ): ?callable {
		if ( ! isset( self::$internal_callbacks[ $slug ] ) ) {
			self::ensure_registry_initialized();
		}

		return self::$internal_callbacks[ $slug ] ?? null;
	}

	/**
	 * Initialise the WordPress Abilities registry when nothing has touched it yet.
	 *
	 * Intelligence abilities register their internal callbacks from the lazy
	 * `wp_abilities_api_init` action, which core only fires the first time
	 * `WP_Abilities_Registry::get_instance()` runs. On a plain WordPress site
	 * nothing else may have touched the registry before an internal fan-out
	 * (e.g. `wp intelligence read wiki:<slug>`), so instantiate it here. The
	 * registry refuses initialisation before `init`, so skip until then.
	 *
	 * @since 1.0.0
	 */
	private static function ensure_registry_initialized(): void {
		if ( did_action( 'wp_abilities_api_init' ) || ! did_action( 'init' ) || ! class_exists( 'WP_Abilities_Registry' ) ) {
			return;
		}

		WP_Abilities_Registry::get_instance();
	}

	/**
	 * Build a standard failure envelope.
	 *
	 * @param string $reason  One of the REASON_* constants.
	 * @param string $message Human-facing message.
	 * @return array{ok:bool,result:null,error:string,reason:string}
	 */
	private static function failure( string $reason, string $message ): array {
		return array(
			'ok'     => false,
			'result' => null,
			'error'  => $message,
			'reason' => $reason,
		);
	}
}
