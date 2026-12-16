<?php
/**
 * Local source reader — delegates to existing wiki/memory abilities.
 *
 * The read lane's local surface is intentionally thin: every local
 * source already exposes a `read` action via its ability, so this
 * class is a reshape layer that maps ability output into the unified
 * Intelligence_Read_Envelope shape. No business logic.
 *
 *   wiki:<slug>         → intelligence/wiki-read        slug=<slug>
 *   memory:<file>       → datamachine/get-agent-memory  file=<file>
 *   <local-wiki-URL>    → intelligence/wiki-read via canonical path extracted from URL
 *
 * When the underlying ability returns an error envelope, we turn it
 * into a per-ref Intelligence_Read_Envelope::error() so the CLI /
 * REST / MCP surfaces see the same shape whether local or remote.
 *
 * @package Intelligence\Read
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Local read-lane dispatcher.
 *
 * @since 1.0.0
 */
final class Intelligence_Read_Local {

	/**
	 * Read a parsed local-ref descriptor.
	 *
	 * Expected kinds: KIND_LOCAL_REF (wiki:/memory:) or
	 * KIND_LOCAL_URL (home-host URL). Anything else is a programming
	 * error in the orchestrator; we still fail soft with a structured
	 * envelope.
	 *
	 * @since 1.0.0
	 *
	 * @param array $parsed    Output of Intelligence_Read_Ref_Parser::parse().
	 * @param array $opts      Orchestrator options (agent_slug, extra, etc.).
	 * @return array Envelope (success or error).
	 */
	public static function read( array $parsed, array $opts = array() ): array {
		$ref  = (string) ( $parsed['ref'] ?? '' );
		$kind = (string) ( $parsed['kind'] ?? '' );

		if ( Intelligence_Read_Ref_Parser::KIND_LOCAL_URL === $kind ) {
			$parsed = self::resolve_local_url( $parsed );
			$kind   = (string) ( $parsed['kind'] ?? '' );

			if ( Intelligence_Read_Ref_Parser::KIND_LOCAL_URL === $kind ) {
				return Intelligence_Read_Envelope::error(
					$ref,
					'No local post matched this URL.',
					array( 'via' => Intelligence_Read_Envelope::VIA_LOCAL )
				);
			}
		}

		if ( Intelligence_Read_Ref_Parser::KIND_LOCAL_REF !== $kind ) {
			return Intelligence_Read_Envelope::error(
				$ref,
				sprintf( 'Unexpected ref kind `%s` for local lane.', $kind ),
				array( 'via' => Intelligence_Read_Envelope::VIA_LOCAL )
			);
		}

		$source = (string) ( $parsed['source'] ?? '' );
		$id     = (string) ( $parsed['id'] ?? '' );

		switch ( $source ) {
			case 'wiki':
				return self::read_wiki( $ref, $id, (string) ( $opts['local_read_policy'] ?? '' ) );
			case 'memory':
				return self::read_memory( $ref, $id, $opts );
		}

		return Intelligence_Read_Envelope::error(
			$ref,
			sprintf( 'Unknown local source `%s`.', $source ),
			array( 'via' => Intelligence_Read_Envelope::VIA_LOCAL )
		);
	}

	/**
	 * Hydrate a local URL into a local_ref descriptor when the URL
	 * points at a known post type (wiki). Returns the input
	 * parsed array unchanged when no post matches.
	 *
	 * @param array $parsed Parsed KIND_LOCAL_URL descriptor.
	 * @return array
	 */
	private static function resolve_local_url( array $parsed ): array {
		$url       = (string) ( $parsed['url'] ?? '' );
		$path      = trim( (string) wp_parse_url( $url, PHP_URL_PATH ), '/' );
		$wiki_path = self::wiki_path_from_url_path( $path );

		if ( '' === $wiki_path ) {
			return $parsed;
		}

		$post_id = function_exists( 'url_to_postid' ) ? url_to_postid( $url ) : 0;

		if ( $post_id ) {
			$post = get_post( $post_id );
			if ( $post instanceof WP_Post ) {
				if ( 'wiki' === $post->post_type ) {
					$parsed['kind']   = Intelligence_Read_Ref_Parser::KIND_LOCAL_REF;
					$parsed['source'] = 'wiki';
					$parsed['id']     = $wiki_path;
					return $parsed;
				}

				// A resolved non-wiki post cannot be reinterpreted from its URL path.
				return $parsed;
			}
		}

		// Fallback: path-based heuristic when url_to_postid() can't
		// resolve (pretty permalinks disabled, etc.).
		$parsed['kind']   = Intelligence_Read_Ref_Parser::KIND_LOCAL_REF;
		$parsed['source'] = 'wiki';
		$parsed['id']     = $wiki_path;
		return $parsed;
	}

	/**
	 * Extract the wiki-relative identity from a local wiki URL path.
	 *
	 * @param string $path URL path without leading or trailing slashes.
	 * @return string
	 */
	private static function wiki_path_from_url_path( string $path ): string {
		$segments = explode( '/', $path );
		if ( count( $segments ) < 2 || 'wiki' !== strtolower( $segments[0] ) ) {
			return '';
		}

		$wiki_segments = array_slice( $segments, 1 );
		foreach ( $wiki_segments as $segment ) {
			$segment = rawurldecode( $segment );
			if ( '' === $segment || '.' === $segment || '..' === $segment || str_contains( $segment, '/' ) || str_contains( $segment, '\\' ) ) {
				return '';
			}
		}

		return implode( '/', $wiki_segments );
	}

	/**
	 * Delegate to the intelligence/wiki-read per-verb ability and reshape
	 * the output into the unified read envelope.
	 *
	 * The wiki-read ability clamps statuses to what the current principal may
	 * read. Callers acting on behalf of automation (for example pipeline steps
	 * fed by upstream data) pass the `publish` policy to confine the read to
	 * published articles regardless of the running principal.
	 *
	 * @param string $ref    Original ref.
	 * @param string $slug   Article slug, path, or numeric id.
	 * @param string $policy Optional local read policy (`publish`).
	 * @return array Envelope.
	 */
	private static function read_wiki( string $ref, string $slug, string $policy = '' ): array {
		$published_only = 'publish' === $policy;
		$call           = Intelligence_Ability_Invoker::invoke_internal(
			'intelligence/wiki-read',
			array(
				'slug'   => $slug,
				// Default matches the CLI — the ability still clamps to the principal's visibility.
				'status' => $published_only ? 'publish' : 'any',
			)
		);

		if ( ! $call['ok'] ) {
			$meta = array(
				'source' => 'wiki',
				'via'    => Intelligence_Read_Envelope::VIA_LOCAL,
			);
			// Only stamp the `tool` key once we know the ability executed —
			// a `not_registered` failure shouldn't claim a tool dispatched.
			if ( Intelligence_Ability_Invoker::REASON_WP_ERROR === $call['reason'] ) {
				$meta['tool'] = 'intelligence/wiki-read';
			}
			return Intelligence_Read_Envelope::error( $ref, $call['error'], $meta );
		}

		$result = $call['result'];
		if ( empty( $result['success'] ) || empty( $result['article'] ) ) {
			$message = (string) ( $result['message'] ?? 'Wiki article not found.' );
			$context = array(
				'source' => 'wiki',
				'tool'   => 'intelligence/wiki-read',
				'via'    => Intelligence_Read_Envelope::VIA_LOCAL,
			);
			if ( is_array( $result['diagnostics'] ?? null ) ) {
				$context['diagnostics'] = $result['diagnostics'];
			}
			return Intelligence_Read_Envelope::error(
				$ref,
				$message,
				$context
			);
		}

		$article = $result['article'];
		$post_id = (int) ( $article['id'] ?? 0 );

		if ( $published_only && 'publish' !== (string) ( $article['status'] ?? '' ) ) {
			return Intelligence_Read_Envelope::error(
				$ref,
				'Wiki article not found.',
				array(
					'source' => 'wiki',
					'tool'   => 'intelligence/wiki-read',
					'via'    => Intelligence_Read_Envelope::VIA_LOCAL,
				)
			);
		}

		return Intelligence_Read_Envelope::build(
			array(
				'ref'          => $ref,
				'source'       => 'wiki',
				'source_label' => 'Wiki',
				'id'           => (string) ( $article['slug'] ?? $slug ),
				'url'          => $post_id ? (string) get_permalink( $post_id ) : '',
				'tool'         => 'intelligence/wiki-read',
				'via'          => Intelligence_Read_Envelope::VIA_LOCAL,
				'title'        => (string) ( $article['title'] ?? '' ),
				'body'         => (string) ( $article['content'] ?? '' ),
				'body_format'  => Intelligence_Read_Envelope::FORMAT_MARKDOWN,
				'timestamp'    => (string) ( $article['modified'] ?? '' ),
				'access'       => is_array( $article['access'] ?? null ) ? $article['access'] : array(
					'principal'  => class_exists( 'Intelligence_Access_Provenance' ) ? Intelligence_Access_Provenance::current_principal() : array(),
					'provenance' => is_array( $article['sources'] ?? null ) ? $article['sources'] : array(),
				),
				'metadata'     => array(
					'path'         => (string) ( $article['path'] ?? '' ),
					'parent_id'    => (int) ( $article['parent_id'] ?? 0 ),
					'parent_title' => (string) ( $article['parent_title'] ?? '' ),
					'status'       => (string) ( $article['status'] ?? '' ),
				),
				'children'     => is_array( $article['children'] ?? null ) ? $article['children'] : array(),
			)
		);
	}

	/**
	 * Delegate to datamachine/get-agent-memory and reshape the output.
	 * Gracefully degrades when Data Machine isn't registered.
	 *
	 * @param string $ref   Original ref.
	 * @param string $file  Memory file name (e.g. MEMORY.md).
	 * @param array  $opts  Orchestrator options (agent_slug, extra section).
	 * @return array Envelope.
	 */
	private static function read_memory( string $ref, string $file, array $opts ): array {
		if ( ! Intelligence_Runtime_Capabilities::has_data_machine() ) {
			return Intelligence_Read_Envelope::error(
				$ref,
				Intelligence_Runtime_Capabilities::data_machine_required_message( 'Reading agent memory' ),
				array(
					'source' => 'memory',
					'via'    => Intelligence_Read_Envelope::VIA_LOCAL,
				)
			);
		}

		$input = array( 'file' => $file );

		// Optional section hint — callers can pass `section` through
		// $opts['extra'] to address a specific heading inside the file.
		$extra = is_array( $opts['extra'] ?? null ) ? $opts['extra'] : array();
		if ( ! empty( $extra['section'] ) ) {
			$input['section'] = (string) $extra['section'];
		}

		$call = Intelligence_Ability_Invoker::invoke( 'datamachine/get-agent-memory', $input );

		if ( ! $call['ok'] ) {
			$meta = array(
				'source' => 'memory',
				'via'    => Intelligence_Read_Envelope::VIA_LOCAL,
			);
			if ( Intelligence_Ability_Invoker::REASON_WP_ERROR === $call['reason'] ) {
				$meta['tool'] = 'datamachine/get-agent-memory';
			}
			return Intelligence_Read_Envelope::error( $ref, $call['error'], $meta );
		}

		$result = $call['result'];
		if ( empty( $result['success'] ) && empty( $result['content'] ) ) {
			$message = (string) ( $result['message'] ?? 'Memory file not found.' );
			return Intelligence_Read_Envelope::error(
				$ref,
				$message,
				array(
					'source' => 'memory',
					'tool'   => 'datamachine/get-agent-memory',
					'via'    => Intelligence_Read_Envelope::VIA_LOCAL,
				)
			);
		}

		return Intelligence_Read_Envelope::build(
			array(
				'ref'          => $ref,
				'source'       => 'memory',
				'source_label' => 'Agent Memory',
				'id'           => $file . ( ! empty( $input['section'] ) ? '#' . $input['section'] : '' ),
				'url'          => '',
				'tool'         => 'datamachine/get-agent-memory',
				'via'          => Intelligence_Read_Envelope::VIA_LOCAL,
				'title'        => $file . ( ! empty( $result['section'] ) ? ' — ' . $result['section'] : '' ),
				'body'         => (string) ( $result['content'] ?? '' ),
				'body_format'  => Intelligence_Read_Envelope::FORMAT_MARKDOWN,
				'timestamp'    => '',
				'metadata'     => array(
					'file'               => $file,
					'section'            => (string) ( $result['section'] ?? '' ),
					'available_sections' => is_array( $result['available_sections'] ?? null ) ? $result['available_sections'] : array(),
				),
			)
		);
	}
}
