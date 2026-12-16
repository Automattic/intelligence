<?php
/**
 * Remote source reader — dispatches a parsed ref to an MCP provider.
 *
 * Mirror of `Intelligence_Search_Remote` for the read lane. Uses
 * `Intelligence_Provider_Tool_Resolver::pick()` with INTENT_FETCH_BY_ID
 * or INTENT_FETCH_BY_URL to find the best fetch-shaped tool on a
 * configured provider, calls it through `Intelligence_Context_Client`,
 * and wraps the raw response in a unified
 * `Intelligence_Read_Envelope`.
 *
 * The class knows nothing about specific providers — same design
 * principle as the search remote. Provider names enter through generic
 * read resolver declarations.
 *
 * @package Intelligence\Read
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use Automattic\PhpMcpClient\Client\McpClient;

/**
 * Remote read-lane dispatcher.
 *
 * @since 1.0.0
 */
final class Intelligence_Read_Remote {

	/**
	 * Per-provider timeout for a single fetch call. Read calls tend to
	 * hit post-scoped endpoints that are cheaper than search, but we
	 * keep the same 20s ceiling for parity.
	 */
	private const PROVIDER_TIMEOUT = 20.0;

	/**
	 * Read a parsed remote ref.
	 *
	 * @since 1.0.0
	 *
	 * @param array $parsed    Output of Intelligence_Read_Ref_Parser::parse()
	 *                         (expected kinds: KIND_REMOTE_URL, KIND_SOURCE_ID).
	 * @param array $opts      { agent_slug, server_key, extra, via_override }
	 * @return array Envelope (success or error).
	 */
	public static function read( array $parsed, array $opts = array() ): array {
		$ref  = (string) ( $parsed['ref'] ?? '' );
		$kind = (string) ( $parsed['kind'] ?? '' );

		$agent_slug   = (string) ( $opts['agent_slug'] ?? '' );
		$server_key   = (string) ( $opts['server_key'] ?? '' );
		$extra        = is_array( $opts['extra'] ?? null ) ? $opts['extra'] : array();
		$via_override = (string) ( $opts['via_override'] ?? '' );

		$provider = (string) ( $parsed['source'] ?? '' );
		$id       = (string) ( $parsed['id'] ?? '' );
		$url      = (string) ( $parsed['url'] ?? '' );
		$via      = '';

		$target_tool   = '';
		$target_tools  = array();
		$augmentations = array();
		$pinned        = array();

		if ( Intelligence_Read_Ref_Parser::KIND_SOURCE_ID === $kind ) {
			$intent = Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_ID;
			$via    = Intelligence_Read_Envelope::VIA_SOURCE_ID;

			if ( '' !== $url && '' !== $provider ) {
				$match = Intelligence_Read_Url_Matchers::match( $url, $provider );
				if ( '' !== (string) $match['provider'] ) {
					$id            = '' !== (string) $match['id'] ? (string) $match['id'] : $id;
					$target_tool   = (string) $match['tool'];
					$target_tools  = is_array( $match['tools'] ?? null ) ? $match['tools'] : array();
					$augmentations = is_array( $match['augmentations'] ?? null ) ? $match['augmentations'] : array();
					if ( '' !== (string) $match['intent'] ) {
						$intent = (string) $match['intent'];
					}
					if ( ! empty( $match['params'] ) && is_array( $match['params'] ) ) {
						$pinned = $match['params'];
						$extra  = array_merge( $extra, $match['params'] );
					}
					$extra = self::apply_extra_param_aliases( $extra, is_array( $match['extra_param_aliases'] ?? null ) ? $match['extra_param_aliases'] : array() );
				} else {
					$message = sprintf( 'No read resolver for provider `%s` matched this URL. Register a resolver via the `intelligence_read_resolvers` filter or pass a source-qualified id instead.', $provider );
					return Intelligence_Read_Envelope::error(
						$ref,
						$message,
						self::failure_context(
							array(
								'source' => $provider,
								'via'    => '' !== (string) ( $opts['via_override'] ?? '' ) ? (string) $opts['via_override'] : $via,
							),
							'read_unknown_url_resolver',
							$message,
							array( 'provider' => $provider )
						)
					);
				}
			}
		} elseif ( Intelligence_Read_Ref_Parser::KIND_REMOTE_URL === $kind ) {
			// URL → consult provider-declared resolvers to get provider + id.
			$match         = Intelligence_Read_Url_Matchers::match( $url );
			$provider      = (string) $match['provider'];
			$id            = (string) $match['id'];
			$target_tool   = (string) $match['tool'];
			$target_tools  = is_array( $match['tools'] ?? null ) ? $match['tools'] : array();
			$augmentations = is_array( $match['augmentations'] ?? null ) ? $match['augmentations'] : array();
			if ( ! empty( $match['params'] ) && is_array( $match['params'] ) ) {
				$pinned = $match['params'];
				$extra  = array_merge( $extra, $match['params'] );
			}
			$extra  = self::apply_extra_param_aliases( $extra, is_array( $match['extra_param_aliases'] ?? null ) ? $match['extra_param_aliases'] : array() );
			$intent = '' !== (string) $match['intent'] ? (string) $match['intent'] : Intelligence_Provider_Tool_Resolver::INTENT_FETCH_BY_URL;
			$via    = Intelligence_Read_Envelope::VIA_URL_MATCH;

			if ( '' === $provider ) {
				$message = 'Unknown URL — no provider read resolver claimed it. Pass --source=<slug> to force dispatch, or register a resolver via the `intelligence_read_resolvers` filter.';
				return Intelligence_Read_Envelope::error(
					$ref,
					$message,
					self::failure_context(
						array( 'via' => Intelligence_Read_Envelope::VIA_URL_MATCH ),
						'read_unknown_url_resolver',
						$message,
						array( 'url' => $url )
					)
				);
			}
		} else {
			return Intelligence_Read_Envelope::error(
				$ref,
				sprintf( 'Unexpected ref kind `%s` for remote lane.', $kind ),
				array( 'via' => Intelligence_Read_Envelope::VIA_URL_MATCH )
			);
		}

		// Explicit --source= override always wins and is reported as such.
		if ( '' !== $via_override ) {
			$via = $via_override;
		}

		if ( '' === $provider ) {
			return Intelligence_Read_Envelope::error(
				$ref,
				'No source resolved — pass --source=<slug> to force dispatch.',
				array( 'via' => $via )
			);
		}

		// A declared unique owner avoids probing unrelated MCP servers. Integrations
		// supply ownership through the generic context-server configuration filter.
		if ( '' === $server_key && class_exists( 'Intelligence_Source_Inventory' ) ) {
			$server_key = Intelligence_Source_Inventory::unique_owner( $provider, $agent_slug );
		}

		$connect_ctx = array(
			'ref'           => $ref,
			'provider'      => $provider,
			'id'            => $id,
			'url'           => $url,
			'intent'        => $intent,
			'tool'          => $target_tool,
			'tools'         => $target_tools,
			'via'           => $via,
			'extra'         => $extra,
			'pinned'        => $pinned,
			'augmentations' => $augmentations,
		);

		$callback = function ( McpClient $client, array $available_providers, string $active_server = '' ) use ( $connect_ctx, $agent_slug ) {
			$native_provider = Intelligence_Context_Client::context_provider( $connect_ctx['provider'], $agent_slug, $active_server );
			if ( ! self::server_exposes_provider( $available_providers, $native_provider ) ) {
				$message = sprintf( 'Provider `%s` is not available on the connected server.', $connect_ctx['provider'] );
				return Intelligence_Read_Envelope::error(
					$connect_ctx['ref'],
					$message,
					self::failure_context(
						array(
							'source' => $connect_ctx['provider'],
							'via'    => $connect_ctx['via'],
						),
						'read_provider_unavailable',
						$message,
						array(
							'provider'            => $connect_ctx['provider'],
							'native_provider'     => $native_provider,
							'server'              => $active_server,
							'available_providers' => array_values( array_map( 'strval', $available_providers ) ),
						),
						array(
							'provider'        => $connect_ctx['provider'],
							'native_provider' => $native_provider,
							'server'          => $active_server,
							'status'          => 'not-exposed',
							'readable'        => false,
						)
					)
				);
			}

			$connect_ctx['native_provider'] = $native_provider;

			return self::fetch_from_provider( $client, $connect_ctx, $agent_slug, $active_server );
		};

		if ( '' !== $server_key ) {
			$out = Intelligence_Context_Client::connect( $callback, $agent_slug, $server_key );
			return self::unwrap_connect_result( $out, $ref, $via, $provider, $server_key );
		}

		// No server_key: walk every configured server, return the first
		// success. Errors accumulate so we can surface something useful
		// when nothing worked.
		$all = Intelligence_Context_Client::connect_all(
			function ( McpClient $client, array $providers, string $key ) use ( $callback ) {
				return $callback( $client, $providers, $key );
			},
			$agent_slug
		);

		$server_outcomes = is_array( $all['results'] ?? null )
			? $all['results']
			: array();

		$last_error  = '';
		$diagnostics = array();
		$providers   = array();
		foreach ( $server_outcomes as $_key => $outcome ) {
			if ( is_array( $outcome ) && ! empty( $outcome['success'] ) ) {
				return $outcome;
			}
			if ( is_array( $outcome ) && ! empty( $outcome['error'] ) ) {
				$last_error = (string) $outcome['error'];
			}
			if ( is_array( $outcome['diagnostics'] ?? null ) ) {
				$diagnostics = array_merge( $diagnostics, $outcome['diagnostics'] );
			}
			if ( is_array( $outcome['providers'] ?? null ) ) {
				$providers = array_merge( $providers, $outcome['providers'] );
			}
		}

		if ( empty( $diagnostics ) ) {
			$message       = '' !== $last_error ? $last_error : (string) ( $all['error'] ?? 'No configured server could resolve this ref.' );
			$code          = str_contains( $message, 'No context server' ) ? 'read_no_context_servers' : 'read_server_unreachable';
			$diagnostics[] = self::diagnostic(
				$code,
				$message,
				array(
					'provider' => $provider,
				)
			);
		}

		return Intelligence_Read_Envelope::error(
			$ref,
			'' !== $last_error ? $last_error : (string) ( $all['error'] ?? 'No configured server could resolve this ref.' ),
			array(
				'source'      => $provider,
				'via'         => $via,
				'diagnostics' => $diagnostics,
				'providers'   => $providers,
			)
		);
	}

	/**
	 * Load a provider, pick the best fetch-shaped tool, execute it,
	 * wrap the response in an envelope.
	 *
	 * @param McpClient $client         Connected MCP client.
	 * @param array     $ctx            { ref, provider, id, url, intent, via, extra }.
	 * @param string    $agent_slug     Agent slug.
	 * @param string    $active_server  Active server key.
	 * @return array Envelope.
	 */
	private static function fetch_from_provider( McpClient $client, array $ctx, string $agent_slug, string $active_server ): array {
		$provider        = (string) $ctx['provider'];
		$native_provider = (string) ( $ctx['native_provider'] ?? $provider );
		$ref             = (string) $ctx['ref'];
		$via             = (string) $ctx['via'];

		$tools = Intelligence_Context_Client::load_provider( $client, $native_provider, 30.0, 1, $agent_slug, $active_server );

		if ( empty( $tools ) || isset( $tools['error'] ) ) {
			$message = (string) ( $tools['error'] ?? 'Could not load provider.' );
			return Intelligence_Read_Envelope::error(
				$ref,
				$message,
				self::failure_context(
					array(
						'source' => $provider,
						'via'    => $via,
					),
					'read_provider_load_failed',
					$message,
					array(
						'provider'        => $provider,
						'native_provider' => $native_provider,
						'server'          => $active_server,
					),
					array(
						'provider'        => $provider,
						'native_provider' => $native_provider,
						'server'          => $active_server,
						'status'          => 'load-failed',
						'readable'        => false,
					)
				)
			);
		}

		$top_tools = self::pick_tools( $tools, (string) $ctx['intent'], is_array( $ctx['tools'] ?? null ) ? $ctx['tools'] : (string) ( $ctx['tool'] ?? '' ) );
		if ( empty( $top_tools ) ) {
			return self::search_backed_fallback( $client, $tools, $ctx, $agent_slug, $active_server );
		}

		// Take the first tied tool. Unlike the search lane, fetch ties
		// are rare — when they happen (github has `get-issue` and
		// `get-pull-request` both at +100), the second call would
		// almost always 404 against the other shape. Future work:
		// rank by matcher hint (URL carried `/issues/` vs `/pull/`).
		$tool   = $top_tools[0];
		$params = Intelligence_Provider_Tool_Resolver::build_params(
			$tool,
			(string) $ctx['intent'],
			array(
				'id'     => (string) $ctx['id'],
				'url'    => (string) $ctx['url'],
				'extra'  => is_array( $ctx['extra'] ?? null ) ? $ctx['extra'] : array(),
				'pinned' => is_array( $ctx['pinned'] ?? null ) ? $ctx['pinned'] : array(),
			)
		);

		if ( empty( $params ) ) {
			return Intelligence_Read_Envelope::error(
				$ref,
				sprintf( 'Provider `%s` tool `%s` accepted no resolver-built params for ref.', $provider, (string) $tool['name'] ),
				array(
					'source' => $provider,
					'tool'   => (string) $tool['name'],
					'via'    => $via,
				)
			);
		}

		if ( defined( 'INTEL_READ_DEBUG' ) && INTEL_READ_DEBUG ) {
			// phpcs:ignore WordPress.PHP.DevelopmentFunctions.error_log_error_log -- Explicit opt-in debug constant.
			error_log( sprintf(
				'[intel-read] provider=%s tool=%s params=%s',
				$provider,
				(string) $tool['name'],
				wp_json_encode( $params )
			) );
		}

		$raw = Intelligence_Context_Client::execute_tool(
			$client,
			$native_provider,
			(string) $tool['name'],
			$params,
			self::PROVIDER_TIMEOUT,
			$agent_slug,
			$active_server
		);

		if ( '' === $raw ) {
			return Intelligence_Read_Envelope::error(
				$ref,
				sprintf( 'Empty response from %s.%s.', $provider, (string) $tool['name'] ),
				array(
					'source' => $provider,
					'tool'   => (string) $tool['name'],
					'via'    => $via,
				)
			);
		}

		if ( ! empty( $ctx['augmentations'] ) && is_array( $ctx['augmentations'] ) ) {
			$raw = self::apply_declared_augmentations( $client, $ctx, $raw, $agent_slug, $active_server );
		}

		return self::build_remote_envelope( $ctx, $tool, $raw );
	}

	/**
	 * Whether discovered server capabilities include a provider.
	 *
	 * Some two-step MCP servers do not publish a provider enum on their loader
	 * schema. Match the MCP CLI behavior: an empty discovery list means "try the
	 * load-provider tool and let the server answer" rather than "unavailable".
	 *
	 * @param string[] $providers Discovered provider names.
	 * @param string   $provider  Native provider name.
	 * @return bool
	 */
	private static function server_exposes_provider( array $providers, string $provider ): bool {
		return empty( $providers ) || in_array( $provider, $providers, true );
	}

	/**
	 * Add read-lane diagnostics to an error envelope context.
	 *
	 * @param array  $context          Base read envelope context.
	 * @param string $code             Stable diagnostic code.
	 * @param string $message          Human-readable diagnostic message.
	 * @param array  $diagnostic_extra Extra diagnostic fields.
	 * @param array  $provider_status  Optional provider status row.
	 * @return array
	 */
	private static function failure_context( array $context, string $code, string $message, array $diagnostic_extra = array(), array $provider_status = array() ): array {
		$context['diagnostics'] = array(
			self::diagnostic( $code, $message, $diagnostic_extra ),
		);

		if ( ! empty( $provider_status ) ) {
			$context['providers'] = array(
				self::provider_status( $provider_status ),
			);
		}

		return $context;
	}

	/**
	 * Build one provider-neutral read diagnostic row.
	 *
	 * @param string $code    Stable diagnostic code.
	 * @param string $message Human-readable message.
	 * @param array  $extra   Extra diagnostic fields.
	 * @return array
	 */
	private static function diagnostic( string $code, string $message, array $extra = array() ): array {
		$diagnostic = array_merge(
			array(
				'severity' => 'warning',
				'code'     => $code,
				'message'  => $message,
			),
			$extra
		);

		foreach ( $diagnostic as $key => $value ) {
			if ( '' === $value || array() === $value || null === $value ) {
				unset( $diagnostic[ $key ] );
			}
		}

		return $diagnostic;
	}

	/**
	 * Build one source/search-compatible provider status row for read failures.
	 *
	 * @param array $parts Provider status fields.
	 * @return array
	 */
	private static function provider_status( array $parts ): array {
		$status = array_merge(
			array(
				'provider'    => '',
				'kind'        => 'mcp_provider',
				'source_mode' => 'live',
				'server'      => '',
				'status'      => 'unavailable',
				'readable'    => false,
			),
			$parts
		);

		foreach ( $status as $key => $value ) {
			if ( '' === $value || array() === $value || null === $value ) {
				unset( $status[ $key ] );
			}
		}

		return $status;
	}

	/**
	 * Apply provider-declared follow-up read augmentations.
	 *
	 * The read dispatcher remains provider-agnostic: URL resolvers declare any
	 * bounded follow-up tool calls they need, and this method stores their decoded
	 * responses under metadata keyed by declaration name.
	 *
	 * @param McpClient $client        Connected MCP client.
	 * @param array     $ctx           Read context.
	 * @param string    $raw           Raw primary response.
	 * @param string    $agent_slug    Agent slug.
	 * @param string    $active_server Active server key.
	 * @return string Possibly augmented raw response.
	 */
	private static function apply_declared_augmentations( McpClient $client, array $ctx, string $raw, string $agent_slug, string $active_server ): string {
		$data = self::decode_mcp_response( $raw );
		if ( empty( $data ) ) {
			return $raw;
		}

		$augmentations = array();
		foreach ( (array) ( $ctx['augmentations'] ?? array() ) as $augmentation ) {
			if ( ! is_array( $augmentation ) ) {
				continue;
			}

			$name   = self::normalize_augmentation_name( (string) ( $augmentation['name'] ?? '' ) );
			$tool   = trim( (string) ( $augmentation['tool'] ?? '' ) );
			$params = is_array( $augmentation['params'] ?? null ) ? self::drop_empty_params( $augmentation['params'] ) : array();
			if ( '' === $name || '' === $tool || empty( $params ) ) {
				continue;
			}

			$response = Intelligence_Context_Client::execute_tool(
				$client,
				(string) ( $ctx['native_provider'] ?? $ctx['provider'] ),
				$tool,
				$params,
				self::PROVIDER_TIMEOUT,
				$agent_slug,
				$active_server
			);

			if ( '' === $response ) {
				continue;
			}

			$decoded                = self::decode_mcp_response( $response );
			$augmentations[ $name ] = ! empty( $decoded ) ? $decoded : $response;
		}

		if ( empty( $augmentations ) ) {
			return $raw;
		}

		$data['_intelligence_read_augmentations'] = array(
			'mode'  => 'provider-declared',
			'names' => array_keys( $augmentations ),
		);
		$data['augmentations']                    = $augmentations;

		return (string) wp_json_encode( $data );
	}

	/**
	 * Decode normal MCP wrapper shapes into provider data.
	 *
	 * @param string $raw Raw response.
	 * @return array
	 */
	private static function decode_mcp_response( string $raw ): array {
		return Intelligence_MCP_Response::decode( $raw );
	}

	/**
	 * Remove empty values from declared follow-up tool params.
	 *
	 * @param array $params Params.
	 * @return array
	 */
	private static function drop_empty_params( array $params ): array {
		$out = array();
		foreach ( $params as $key => $value ) {
			if ( is_string( $value ) && '' === trim( $value ) ) {
				continue;
			}
			if ( null === $value ) {
				continue;
			}
			$out[ $key ] = $value;
		}
		return $out;
	}

	/**
	 * Normalize an augmentation storage key without depending on WordPress helpers.
	 *
	 * @param string $name Name.
	 * @return string
	 */
	private static function normalize_augmentation_name( string $name ): string {
		$name = strtolower( trim( $name ) );
		$name = preg_replace( '/[^a-z0-9_\-]+/', '_', $name );
		return is_string( $name ) ? trim( $name, '_' ) : '';
	}

	/**
	 * Pick a declared tool target when present, otherwise use generic scoring.
	 *
	 * @param array  $tools       Provider tools.
	 * @param string $intent      Read intent.
	 * @param string|string[] $target_tool Declared tool name hint(s).
	 * @return array[]
	 */
	private static function pick_tools( array $tools, string $intent, $target_tool = '' ): array {
		$target_tools = is_array( $target_tool ) ? $target_tool : array( $target_tool );
		$target_tools = array_values( array_filter( array_map( static fn( $tool ) => strtolower( trim( (string) $tool ) ), $target_tools ) ) );
		if ( ! empty( $target_tools ) ) {
			foreach ( $tools as $tool ) {
				if ( is_array( $tool ) && in_array( strtolower( (string) ( $tool['name'] ?? '' ) ), $target_tools, true ) ) {
					return array( $tool );
				}
			}
		}

		return Intelligence_Provider_Tool_Resolver::pick( $tools, $intent );
	}

	/**
	 * Apply resolver-declared aliases for caller hint params.
	 *
	 * @param array $extra   Caller and matcher params.
	 * @param array $aliases Map of caller hint name to provider param name.
	 * @return array
	 */
	private static function apply_extra_param_aliases( array $extra, array $aliases ): array {
		if ( empty( $extra ) || empty( $aliases ) ) {
			return $extra;
		}

		foreach ( $aliases as $from => $to ) {
			$from = strtolower( trim( (string) $from ) );
			$to   = trim( (string) $to );
			if ( '' === $from || '' === $to || array_key_exists( $to, $extra ) ) {
				continue;
			}

			foreach ( $extra as $key => $value ) {
				if ( is_string( $key ) && strtolower( $key ) === $from ) {
					$extra[ $to ] = $value;
					break;
				}
			}
		}

		return $extra;
	}

	/**
	 * Fallback for search-only providers.
	 *
	 * Some providers can discover resources but cannot hydrate a single
	 * resource by id/path. In that case, return the best normalized search
	 * hit as a clearly-marked snippet-backed envelope instead of forcing
	 * callers to bypass the read front door.
	 *
	 * @param McpClient $client         Connected MCP client.
	 * @param array     $tools          Provider tools.
	 * @param array     $ctx            { ref, provider, id, url, intent, via, extra }.
	 * @param string    $agent_slug     Agent slug.
	 * @param string    $active_server  Active server key.
	 * @return array Envelope.
	 */
	private static function search_backed_fallback( McpClient $client, array $tools, array $ctx, string $agent_slug, string $active_server ): array {
		$provider        = (string) $ctx['provider'];
		$native_provider = (string) ( $ctx['native_provider'] ?? $provider );
		$ref             = (string) $ctx['ref'];
		$via             = (string) $ctx['via'];

		$search_tools = Intelligence_Provider_Tool_Resolver::pick(
			$tools,
			Intelligence_Provider_Tool_Resolver::INTENT_SEARCH
		);
		if ( empty( $search_tools ) ) {
			$message = sprintf( 'Provider `%s` exposes no fetch-shaped tool for this intent and no search-shaped fallback tool.', $provider );
			return Intelligence_Read_Envelope::error(
				$ref,
				$message,
				self::failure_context(
					array(
						'source' => $provider,
						'via'    => $via,
					),
					'read_no_fetch_tool',
					$message,
					array(
						'provider'        => $provider,
						'native_provider' => $native_provider,
						'server'          => $active_server,
					),
					array(
						'provider'        => $provider,
						'native_provider' => $native_provider,
						'server'          => $active_server,
						'status'          => 'raw-only',
						'readable'        => false,
					)
				)
			);
		}

		$query  = self::fallback_query( $ctx );
		$hints  = self::search_fallback_hints( $search_tools[0], $ctx );
		$errors = array();

		foreach ( $search_tools as $tool ) {
			$params = Intelligence_Provider_Tool_Resolver::build_params(
				$tool,
				Intelligence_Provider_Tool_Resolver::INTENT_SEARCH,
				array(
					'query'      => $query,
					'per_source' => 5,
					'window'     => array(),
					'extra'      => $hints,
				)
			);

			$raw = Intelligence_Context_Client::execute_tool(
				$client,
				$native_provider,
				(string) $tool['name'],
				$params,
				self::PROVIDER_TIMEOUT,
				$agent_slug,
				$active_server
			);

			if ( '' === $raw ) {
				$errors[] = 'empty response from ' . (string) $tool['name'];
				continue;
			}

			$normalized = Intelligence_Search_Normalizer::normalize( $raw, $provider, ucfirst( $provider ) );
			if ( empty( $normalized ) ) {
				$errors[] = 'no normalized results from ' . (string) $tool['name'];
				continue;
			}

			$hit = self::best_search_fallback_hit( $normalized, $ctx );
			if ( ! empty( $hit ) ) {
				return self::build_search_backed_envelope( $ctx, $tool, $hit );
			}
		}

		$message = sprintf(
			'Provider `%s` exposes no fetch-shaped tool; search-backed fallback produced no readable result%s.',
			$provider,
			! empty( $errors ) ? ' (' . implode( '; ', array_slice( $errors, 0, 3 ) ) . ')' : ''
		);

		return Intelligence_Read_Envelope::error(
			$ref,
			$message,
			self::failure_context(
				array(
					'source' => $provider,
					'tool'   => (string) ( $search_tools[0]['name'] ?? '' ),
					'via'    => $via,
				),
				'read_search_fallback_failed',
				$message,
				array(
					'provider'        => $provider,
					'native_provider' => $native_provider,
					'server'          => $active_server,
					'tool'            => (string) ( $search_tools[0]['name'] ?? '' ),
					'fallback_errors' => array_slice( $errors, 0, 3 ),
				),
				array(
					'provider'        => $provider,
					'native_provider' => $native_provider,
					'server'          => $active_server,
					'tool'            => (string) ( $search_tools[0]['name'] ?? '' ),
					'status'          => 'searchable',
					'readable'        => false,
				)
			)
		);
	}

	/**
	 * Pick the query text for a search-backed fallback.
	 *
	 * @param array $ctx Read context.
	 * @return string
	 */
	private static function fallback_query( array $ctx ): string {
		$id  = (string) ( $ctx['id'] ?? '' );
		$url = (string) ( $ctx['url'] ?? '' );
		$ref = (string) ( $ctx['ref'] ?? '' );

		if ( '' !== $id ) {
			return $id;
		}
		if ( '' !== $url ) {
			return $url;
		}
		return $ref;
	}

	/**
	 * Build provider-neutral search hints from the ref shape.
	 *
	 * @param array $tool Search tool definition.
	 * @param array $ctx  Read context.
	 * @return array
	 */
	private static function search_fallback_hints( array $tool, array $ctx ): array {
		$extra = is_array( $ctx['extra'] ?? null ) ? $ctx['extra'] : array();
		$id    = (string) ( $ctx['id'] ?? '' );

		// A slash-bearing source id is usually a path (code search, file
		// listings). If the search tool explicitly exposes a type/kind/mode
		// enum with `path`, set it generically; otherwise do nothing.
		if ( '' !== $id && str_contains( $id, '/' ) && self::tool_accepts_enum_value( $tool, array( 'type', 'kind', 'mode' ), 'path' ) ) {
			$extra['type'] = 'path';
		}

		return $extra;
	}

	/**
	 * True when a tool has a named string enum accepting a value.
	 *
	 * @param array    $tool       Tool definition.
	 * @param string[] $prop_names Property names to inspect.
	 * @param string   $value      Enum value to find.
	 * @return bool
	 */
	private static function tool_accepts_enum_value( array $tool, array $prop_names, string $value ): bool {
		$schema = $tool['inputSchema'] ?? array();
		$props  = is_array( $schema ) ? ( $schema['properties'] ?? $schema ) : array();
		if ( ! is_array( $props ) ) {
			return false;
		}

		foreach ( $props as $prop_key => $def ) {
			if ( ! is_string( $prop_key ) || ! is_array( $def ) ) {
				continue;
			}
			if ( ! in_array( strtolower( $prop_key ), $prop_names, true ) ) {
				continue;
			}
			$enum = is_array( $def['enum'] ?? null ) ? $def['enum'] : array();
			foreach ( $enum as $candidate ) {
				if ( strtolower( (string) $candidate ) === strtolower( $value ) ) {
					return true;
				}
			}
		}

		return false;
	}

	/**
	 * Choose the best normalized search hit for a read fallback.
	 *
	 * @param array[] $hits Normalized search results.
	 * @param array   $ctx  Read context.
	 * @return array
	 */
	private static function best_search_fallback_hit( array $hits, array $ctx ): array {
		$id = strtolower( (string) ( $ctx['id'] ?? '' ) );
		if ( '' === $id ) {
			return is_array( $hits[0] ?? null ) ? $hits[0] : array();
		}

		foreach ( $hits as $hit ) {
			$haystacks = array(
				(string) ( $hit['id'] ?? '' ),
				(string) ( $hit['title'] ?? '' ),
				(string) ( $hit['permalink'] ?? '' ),
			);
			$meta      = is_array( $hit['meta'] ?? null ) ? $hit['meta'] : array();
			foreach ( array( 'path', 'file', 'filename', 'slug', 'url', 'permalink' ) as $key ) {
				if ( is_scalar( $meta[ $key ] ?? null ) ) {
					$haystacks[] = (string) $meta[ $key ];
				}
			}

			foreach ( $haystacks as $haystack ) {
				if ( '' !== $haystack && str_contains( strtolower( $haystack ), $id ) ) {
					return $hit;
				}
			}
		}

		return is_array( $hits[0] ?? null ) ? $hits[0] : array();
	}

	/**
	 * Build a limited, search-backed read envelope from a normalized result.
	 *
	 * @param array $ctx  Read context.
	 * @param array $tool Search tool definition.
	 * @param array $hit  Normalized search result.
	 * @return array Envelope.
	 */
	private static function build_search_backed_envelope( array $ctx, array $tool, array $hit ): array {
		return Intelligence_Read_Hydration::from_search_result_preview( $ctx, $tool, $hit );
	}

	/**
	 * Wrap a raw MCP response in an Intelligence_Read_Envelope.
	 *
	 * Tries to decode JSON and cherry-pick conventional fields
	 * (`title`, `body`/`content`/`html`/`markdown`, `url`, `updated_at`,
	 * `timestamp`, `author`). Falls back to treating the whole raw
	 * response as the body. Generic — no provider-specific logic.
	 *
	 * @param array  $ctx  Call context (ref, provider, via, etc.).
	 * @param array  $tool Tool definition.
	 * @param string $raw  Raw MCP response string.
	 * @return array Envelope.
	 */
	private static function build_remote_envelope( array $ctx, array $tool, string $raw ): array {
		return Intelligence_Read_Hydration::from_mcp_response( $ctx, $tool, $raw );
	}

	/**
	 * Coerce a connect() return into an envelope. connect() passes the
	 * callback return through untouched for non-array or non-success
	 * shapes, so we re-wrap any stray values as a structured error.
	 *
	 * @param mixed  $out Value returned by connect().
	 * @param string $ref Original ref.
	 * @param string $via VIA_* constant.
	 * @return array Envelope.
	 */
	private static function unwrap_connect_result( $out, string $ref, string $via, string $provider = '', string $server_key = '' ): array {
		if ( is_array( $out ) && isset( $out['success'] ) && ( ! empty( $out['success'] ) || isset( $out['ref'] ) ) ) {
			return $out;
		}

		if ( is_array( $out ) && isset( $out['success'] ) && empty( $out['success'] ) ) {
			$message = (string) ( $out['error'] ?? 'Context server connection failed.' );
			$code    = str_contains( $message, 'No context server' ) ? 'read_no_context_servers' : 'read_server_unreachable';
			return Intelligence_Read_Envelope::error(
				$ref,
				$message,
				self::failure_context(
					array(
						'source' => $provider,
						'via'    => $via,
					),
					$code,
					$message,
					array(
						'provider' => $provider,
						'server'   => $server_key,
					),
					array(
						'provider' => $provider,
						'server'   => $server_key,
						'status'   => 'unreachable',
						'readable' => false,
					)
				)
			);
		}

		return Intelligence_Read_Envelope::error(
			$ref,
			'Unexpected response shape from context client.',
			self::failure_context(
				array(
					'source' => $provider,
					'via'    => $via,
				),
				'read_server_unreachable',
				'Unexpected response shape from context client.',
				array(
					'provider' => $provider,
					'server'   => $server_key,
				)
			)
		);
	}
}
