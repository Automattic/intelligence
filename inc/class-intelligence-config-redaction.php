<?php
/**
 * Redacted projection of Intelligence config for responses.
 *
 * Context-server entries can carry credentials: static request headers,
 * bridge environment values, proxy URLs with user info, and token-bearing
 * URLs or CLI arguments. Config responses (REST, abilities, chat/pipeline
 * tools, CLI) return a projection with those values replaced by a
 * placeholder. The placeholder is round-trippable: saving a config that
 * still contains it keeps the stored value at the same path.
 *
 * @package Intelligence
 * @since 1.1.5
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Config redaction helpers.
 */
final class Intelligence_Config_Redaction {

	/**
	 * Placeholder written in place of a credential value.
	 */
	public const PLACEHOLDER = '[redacted]';

	/**
	 * Header-name fragments that mark a header value as credential-bearing.
	 */
	private const SENSITIVE_HEADER_PATTERN = '/(authorization|token|key|cookie|secret|password|passwd|credential|session|auth|signature|jwt)/i';

	/**
	 * Name fragments that mark a config field, CLI flag or query parameter as credential-bearing.
	 *
	 * Narrower than the header pattern so routing keys such as `server_key`
	 * or `auth_provider` stay readable.
	 */
	private const SENSITIVE_FIELD_PATTERN = '/(token|secret|password|passwd|credential|cookie|authorization|api[_-]?key|private[_-]?key|access[_-]?key|signature|jwt|^-*(key|sig|auth)$)/i';

	/**
	 * Context-server keys whose values are maps of credential-bearing strings.
	 */
	private const SECRET_MAP_KEYS = array( 'env' );

	/**
	 * Context-server keys whose values are header maps.
	 */
	private const HEADER_MAP_KEYS = array( 'headers' );

	/**
	 * Return the config with credential values replaced by the placeholder.
	 *
	 * @param array $config Intelligence config.
	 * @return array
	 */
	public static function redact( array $config ): array {
		foreach ( $config as $key => $value ) {
			if ( 'context_servers' === $key && is_array( $value ) ) {
				foreach ( $value as $server_key => $server ) {
					if ( is_array( $server ) ) {
						$value[ $server_key ] = self::redact_server( $server );
					}
				}
				$config[ $key ] = $value;
				continue;
			}

			if ( 'agent_slug' === $key ) {
				continue;
			}

			$config[ $key ] = self::redact_value( (string) $key, $value );
		}

		return $config;
	}

	/**
	 * Return a projection safe to hand to a model (chat/pipeline tools).
	 *
	 * Context servers are reduced to their names and labels: tool callers
	 * never need commands, arguments, URLs or credentials.
	 *
	 * @param array $config Intelligence config.
	 * @return array
	 */
	public static function tool_projection( array $config ): array {
		$config = self::redact( $config );
		if ( isset( $config['context_servers'] ) && is_array( $config['context_servers'] ) ) {
			$servers = array();
			foreach ( $config['context_servers'] as $server_key => $server ) {
				$servers[ (string) $server_key ] = array(
					'server_label' => is_array( $server ) ? (string) ( $server['server_label'] ?? '' ) : '',
				);
			}
			$config['context_servers'] = $servers;
		}

		return $config;
	}

	/**
	 * Restore stored credentials into a context_servers map, per server.
	 *
	 * A placeholder keeps the stored value only while the server still points
	 * at the same destination (transport, url, host, command, args, proxy).
	 * When the destination changed, or the server key is new, placeholders
	 * are dropped and the credential must be entered again.
	 *
	 * @param mixed $incoming Incoming context_servers map.
	 * @param mixed $stored   Stored context_servers map.
	 * @return mixed
	 */
	public static function restore_servers( $incoming, $stored ) {
		if ( ! is_array( $incoming ) ) {
			return $incoming;
		}
		if ( ! class_exists( 'Intelligence_Command_Server_Policy' ) ) {
			require_once __DIR__ . '/class-intelligence-command-server-policy.php';
		}

		$stored = is_array( $stored ) ? $stored : array();
		foreach ( $incoming as $key => $server ) {
			$before = is_array( $stored[ $key ] ?? null ) ? $stored[ $key ] : null;
			if ( null !== $before && is_array( $server ) && self::destination_changed( $before, $server ) ) {
				$before = null;
			}
			$incoming[ $key ] = self::restore( $server, $before );
		}

		return $incoming;
	}

	/**
	 * Whether a submitted server points somewhere other than its stored version.
	 *
	 * Destination fields may themselves carry placeholders (URL credentials,
	 * `--token=` arguments): those compare against the stored value with the
	 * placeholders restored at the same path.
	 *
	 * @param array $before Stored server.
	 * @param array $after  Submitted server.
	 */
	private static function destination_changed( array $before, array $after ): bool {
		$compare = $after;
		foreach ( Intelligence_Command_Server_Policy::DESTINATION_FIELDS as $field ) {
			if ( array_key_exists( $field, $compare ) ) {
				$compare[ $field ] = self::restore( $compare[ $field ], $before[ $field ] ?? null );
			}
		}

		return Intelligence_Command_Server_Policy::destination_changed( $before, $compare );
	}

	/**
	 * Restore stored values wherever the incoming value still holds the placeholder.
	 *
	 * Walks the incoming value alongside the stored one. A string containing
	 * the placeholder is replaced by the stored string at the same path, or
	 * dropped when nothing is stored there.
	 *
	 * @param mixed $incoming Incoming value.
	 * @param mixed $stored   Stored value at the same path.
	 * @return mixed
	 */
	public static function restore( $incoming, $stored ) {
		if ( is_string( $incoming ) ) {
			if ( ! str_contains( $incoming, self::PLACEHOLDER ) ) {
				return $incoming;
			}
			return is_string( $stored ) ? $stored : '';
		}

		if ( ! is_array( $incoming ) ) {
			return $incoming;
		}

		$stored = is_array( $stored ) ? $stored : array();
		foreach ( $incoming as $key => $value ) {
			$restored = self::restore( $value, $stored[ $key ] ?? null );
			if ( is_string( $value ) && str_contains( $value, self::PLACEHOLDER ) && ! is_string( $stored[ $key ] ?? null ) ) {
				unset( $incoming[ $key ] );
				continue;
			}
			$incoming[ $key ] = $restored;
		}

		return $incoming;
	}

	/**
	 * Collect credential strings present in the config.
	 *
	 * Used to scrub diagnostics (connection errors, inventory details) that
	 * may echo configured values.
	 *
	 * @param array $servers Context-server map.
	 * @return string[]
	 */
	public static function secret_values( array $servers ): array {
		$secrets = array();
		foreach ( $servers as $server ) {
			if ( ! is_array( $server ) ) {
				continue;
			}
			self::collect_secrets( $server, self::redact_server( $server ), $secrets );
		}

		$secrets = array_values( array_unique( array_filter( $secrets, static fn( string $value ): bool => strlen( $value ) >= 4 ) ) );
		usort( $secrets, static fn( string $a, string $b ): int => strlen( $b ) <=> strlen( $a ) );
		return $secrets;
	}

	/**
	 * Replace known credential strings and URL credentials in any nested string.
	 *
	 * @param mixed    $data    Data to scrub.
	 * @param string[] $secrets Known credential strings.
	 * @return mixed
	 */
	public static function scrub( $data, array $secrets ) {
		if ( is_string( $data ) ) {
			if ( ! empty( $secrets ) ) {
				$data = str_replace( $secrets, self::PLACEHOLDER, $data );
			}
			return self::redact_url_credentials( $data );
		}

		if ( is_array( $data ) ) {
			foreach ( $data as $key => $value ) {
				$data[ $key ] = self::scrub( $value, $secrets );
			}
		}

		return $data;
	}

	/**
	 * Redact one context-server entry.
	 *
	 * @param array $server Server config.
	 * @return array
	 */
	private static function redact_server( array $server ): array {
		foreach ( $server as $key => $value ) {
			$key = (string) $key;

			if ( in_array( $key, self::HEADER_MAP_KEYS, true ) && is_array( $value ) ) {
				foreach ( $value as $name => $header_value ) {
					if ( 1 === preg_match( self::SENSITIVE_HEADER_PATTERN, (string) $name ) ) {
						$value[ $name ] = self::placeholder_for( $header_value );
					} elseif ( is_string( $header_value ) ) {
						$value[ $name ] = self::redact_url_credentials( $header_value );
					}
				}
				$server[ $key ] = $value;
				continue;
			}

			if ( in_array( $key, self::SECRET_MAP_KEYS, true ) && is_array( $value ) ) {
				foreach ( $value as $name => $env_value ) {
					$value[ $name ] = self::placeholder_for( $env_value );
				}
				$server[ $key ] = $value;
				continue;
			}

			if ( 'args' === $key && is_array( $value ) ) {
				$server[ $key ] = self::redact_args( $value );
				continue;
			}

			$server[ $key ] = self::redact_value( $key, $value );
		}

		return $server;
	}

	/**
	 * Redact a generic value: sensitive names are replaced, URLs lose credentials.
	 *
	 * @param string $key   Key name.
	 * @param mixed  $value Value.
	 * @return mixed
	 */
	private static function redact_value( string $key, $value ) {
		if ( is_string( $value ) ) {
			if ( '' !== $value && self::is_sensitive_name( $key ) && ! self::is_reference_key( $key ) ) {
				return self::PLACEHOLDER;
			}
			return self::redact_url_credentials( $value );
		}

		if ( is_array( $value ) ) {
			foreach ( $value as $child_key => $child ) {
				$value[ $child_key ] = self::redact_value( is_string( $child_key ) ? $child_key : $key, $child );
			}
		}

		return $value;
	}

	/**
	 * Redact credential-shaped CLI arguments.
	 *
	 * Handles `--token=value`, `--token value`, and URL user info.
	 *
	 * @param array $args Arguments.
	 * @return array
	 */
	private static function redact_args( array $args ): array {
		$redact_next = false;
		foreach ( $args as $index => $arg ) {
			if ( ! is_string( $arg ) ) {
				continue;
			}

			if ( $redact_next ) {
				$args[ $index ] = self::PLACEHOLDER;
				$redact_next    = false;
				continue;
			}

			if ( preg_match( '/^(--?[A-Za-z0-9_.-]+)=(.*)$/s', $arg, $match ) && self::is_sensitive_name( $match[1] ) && '' !== $match[2] ) {
				$args[ $index ] = $match[1] . '=' . self::PLACEHOLDER;
				continue;
			}

			if ( preg_match( '/^--?[A-Za-z0-9_.-]+$/', $arg ) && self::is_sensitive_name( $arg ) ) {
				$redact_next = true;
				continue;
			}

			$args[ $index ] = self::redact_url_credentials( $arg );
		}

		return $args;
	}

	/**
	 * Replace user info passwords and credential query parameters in URLs found in a string.
	 *
	 * @param string $value Value.
	 * @return string
	 */
	public static function redact_url_credentials( string $value ): string {
		if ( ! str_contains( $value, '://' ) ) {
			return $value;
		}

		$value = (string) preg_replace_callback(
			'#([A-Za-z][A-Za-z0-9+.-]*://)([^/\s:@]*)(:[^/\s@]*)?@#',
			static function ( array $parts ): string {
				$user = $parts[2];
				if ( '' === ( $parts[3] ?? '' ) ) {
					return $parts[1] . self::PLACEHOLDER . '@';
				}
				return $parts[1] . $user . ':' . self::PLACEHOLDER . '@';
			},
			$value
		);

		return (string) preg_replace_callback(
			'#([?&])([^=&\s\#]+)=([^&\s\#]*)#',
			static function ( array $parts ): string {
				if ( '' === $parts[3] || ! self::is_sensitive_name( rawurldecode( $parts[2] ) ) ) {
					return $parts[0];
				}
				return $parts[1] . $parts[2] . '=' . self::PLACEHOLDER;
			},
			$value
		);
	}

	/**
	 * Placeholder for a non-empty scalar; other values pass through.
	 *
	 * @param mixed $value Value.
	 * @return mixed
	 */
	private static function placeholder_for( $value ) {
		if ( is_scalar( $value ) && '' !== (string) $value ) {
			return self::PLACEHOLDER;
		}
		return $value;
	}

	/**
	 * Whether a key name looks credential-bearing.
	 *
	 * @param string $name Key name.
	 */
	private static function is_sensitive_name( string $name ): bool {
		return 1 === preg_match( self::SENSITIVE_FIELD_PATTERN, $name );
	}

	/**
	 * Keys that name a credential source rather than hold one.
	 *
	 * `auth_provider` names a Data Machine auth provider, `auth_url` and
	 * `*_tool` keys are routing metadata.
	 *
	 * @param string $key Key name.
	 */
	private static function is_reference_key( string $key ): bool {
		return in_array( $key, array( 'auth_provider', 'auth_url', 'provider_aliases', 'search_provider_aliases', 'load_provider_tool', 'execute_tool_tool' ), true )
			|| str_ends_with( $key, '_tool' )
			|| str_ends_with( $key, '_url' );
	}

	/**
	 * Collect stored strings that the redacted projection changed.
	 *
	 * @param mixed    $raw      Stored value.
	 * @param mixed    $redacted Redacted value.
	 * @param string[] $secrets  Collected secrets.
	 */
	private static function collect_secrets( $raw, $redacted, array &$secrets ): void {
		if ( is_string( $raw ) ) {
			if ( $raw === $redacted ) {
				return;
			}
			if ( self::PLACEHOLDER === $redacted ) {
				$secrets[] = $raw;
				return;
			}
			if ( is_string( $redacted ) ) {
				// Partially redacted (URL credentials or `--flag=value`): collect the removed fragments.
				if ( preg_match_all( '#://[^/\s:@]*:([^/\s@]+)@#', $raw, $matches ) ) {
					foreach ( $matches[1] as $password ) {
						$secrets[] = $password;
					}
				}
				if ( preg_match_all( '#[?&][^=&\s\#]+=([^&\s\#]+)#', $raw, $matches ) ) {
					foreach ( $matches[1] as $query_value ) {
						if ( ! str_contains( $redacted, $query_value ) ) {
							$secrets[] = $query_value;
						}
					}
				}
				if ( preg_match( '/^--?[A-Za-z0-9_.-]+=(.+)$/s', $raw, $match ) && ! str_contains( $redacted, $match[1] ) ) {
					$secrets[] = $match[1];
				}
			}
			return;
		}

		if ( is_array( $raw ) && is_array( $redacted ) ) {
			foreach ( $raw as $key => $value ) {
				self::collect_secrets( $value, $redacted[ $key ] ?? null, $secrets );
			}
		}
	}
}
