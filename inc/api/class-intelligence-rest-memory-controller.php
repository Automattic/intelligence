<?php
/**
 * Intelligence REST Memory Controller
 *
 * REST endpoints for reading and writing the agent's MEMORY.md file
 * under /intelligence/v1/memory. Delegates to Data Machine's
 * AgentMemoryAbilities for the actual file operations.
 *
 * GET /intelligence/v1/memory — read MEMORY.md (raw markdown)
 * PUT /intelligence/v1/memory — write/update MEMORY.md
 *
 * @package Intelligence\Api
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Rest_Memory_Controller {

	private const NAMESPACE = 'intelligence/v1';

	/**
	 * Register memory REST routes.
	 */
	public static function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/memory',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'get_memory' ),
					'permission_callback' => array( self::class, 'can_read_memory' ),
					'args'                => array(
						'section' => array(
							'type'              => 'string',
							'description'       => 'Read a specific section (without ##). Omit for full file.',
							'sanitize_callback' => 'sanitize_text_field',
						),
					),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( self::class, 'update_memory' ),
					'permission_callback' => array( self::class, 'can_manage' ),
					'args'                => array(
						'content' => array(
							'type'        => 'string',
							'description' => 'Markdown content to write.',
						),
						'section' => array(
							'type'              => 'string',
							'description'       => 'Section name (without ##) to update. If omitted, replaces entire file.',
							'sanitize_callback' => 'sanitize_text_field',
						),
						'mode'    => array(
							'type'        => 'string',
							'default'     => 'set',
							'enum'        => array( 'set', 'append' ),
							'description' => 'Write mode: "set" replaces section, "append" adds to it.',
						),
					),
				),
			)
		);
	}

	// -- Permission callbacks ------------------------------------------------

	public static function can_read(): bool {
		return Intelligence_Capabilities::can_read();
	}

	/**
	 * Permission callback for reading MEMORY.md.
	 *
	 * MEMORY.md is an agent-layer Data Machine file, so the read follows Data
	 * Machine's own memory permission (the same gate `memory:` refs hit through
	 * `datamachine/get-agent-memory`). Without Data Machine the file is only
	 * readable by site administrators.
	 *
	 * @param WP_REST_Request|null $request REST request.
	 */
	public static function can_read_memory( $request = null ): bool {
		if ( ! self::can_read() ) {
			return false;
		}

		$section = $request instanceof WP_REST_Request ? $request->get_param( 'section' ) : null;
		return self::memory_permission( self::memory_input( is_string( $section ) ? $section : '' ) );
	}

	public static function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	// -- Handlers ------------------------------------------------------------

	/**
	 * Read MEMORY.md content (raw markdown).
	 */
	public static function get_memory( WP_REST_Request $request ): WP_REST_Response {
		$section = $request->get_param( 'section' );

		$input = self::memory_input( is_string( $section ) ? $section : '' );

		if ( ! self::memory_permission( $input ) ) {
			return self::response( array( 'error' => 'You are not allowed to read agent memory.' ), 403 );
		}

		// Try Data Machine's ability if available.
		$agent_memory_abilities = self::dm_abilities_class();
		if ( null !== $agent_memory_abilities ) {
			$result = self::run_dm_memory_ability( 'datamachine/get-agent-memory', 'getMemory', $input );
			if ( is_wp_error( $result ) ) {
				return self::response( array( 'error' => $result->get_error_message() ), 'ability_invalid_permissions' === $result->get_error_code() ? 403 : 404 );
			}

			if ( ! empty( $result['success'] ) ) {
				$content  = $result['content'] ?? '';
				$sections = $result['available_sections'] ?? array();

				// DM may not return sections list — extract from content.
				if ( empty( $sections ) && ! empty( $content ) ) {
					$sections = self::list_sections( $content );
				}

				return new WP_REST_Response( array(
					'content'  => $content,
					'section'  => $result['section'] ?? null,
					'sections' => $sections,
				) );
			}

			return self::response( array( 'error' => $result['message'] ?? 'Failed to read memory.' ), 404 );
		}

		// Fallback: read MEMORY.md directly from the agent directory.
		$path = self::memory_file_path();

		if ( ! $path || ! file_exists( $path ) ) {
			return new WP_REST_Response( array(
				'content'  => '',
				'sections' => array(),
				'message'  => 'MEMORY.md not found.',
			) );
		}

		$content = file_get_contents( $path ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local agent memory fallback.
		if ( false === $content ) {
			$content = '';
		}

		$full_content = $content;

		if ( ! empty( $section ) ) {
			$content = self::extract_section( $content, $section );
		}

		return new WP_REST_Response( array(
			'content'  => $content,
			'section'  => $section ? $section : null,
			'sections' => self::list_sections( $full_content ),
		) );
	}

	/**
	 * Write/update MEMORY.md content.
	 *
	 * Persistence is fully delegated to Data Machine's memory abilities.
	 * The controller is a thin REST wrapper — it does not own memory-store
	 * selection or gate on host capabilities anymore.
	 */
	public static function update_memory( WP_REST_Request $request ): WP_REST_Response {
		$agent_id = self::get_agent_id();
		$content  = $request->get_param( 'content' );
		$section  = $request->get_param( 'section' );
		$mode     = $request->get_param( 'mode' ) ?? 'set';

		if ( null === $content ) {
			return self::response( array( 'error' => 'Content is required.' ), 400 );
		}

		// Try Data Machine's ability if available.
		$agent_memory_abilities = self::dm_abilities_class();
		if ( null !== $agent_memory_abilities ) {
			$input = array(
				'agent_id' => $agent_id,
				'file'     => 'MEMORY.md',
				'content'  => $content,
				'mode'     => $mode,
			);

			if ( ! empty( $section ) ) {
				$input['section'] = $section;
			}

			$result = self::run_dm_memory_ability( 'datamachine/update-agent-memory', 'updateMemory', $input );
			if ( is_wp_error( $result ) ) {
				return self::response( array( 'error' => $result->get_error_message() ), 'ability_invalid_permissions' === $result->get_error_code() ? 403 : 500 );
			}

			if ( ! empty( $result['success'] ) ) {
				return new WP_REST_Response( array(
					'message' => $result['message'] ?? 'Memory updated.',
				) );
			}

			return self::response( array( 'error' => $result['message'] ?? 'Failed to update memory.' ), 500 );
		}

		// Fallback: write MEMORY.md directly to disk. Only viable when a
		// writable filesystem is available. On managed hosts, Data Machine
		// memory abilities should handle persistence before this branch.
		if ( ! Intelligence_Environment::has_writable_content_directory() ) {
			return self::response(
				array( 'error' => 'Memory write unavailable — Data Machine agent memory abilities are not registered and the host has no writable filesystem for a disk fallback.' ),
				500
			);
		}

		$path = self::memory_file_path();

		if ( ! $path ) {
			return self::response(
				array( 'error' => 'Cannot determine agent memory path. Data Machine may not be configured.' ),
				500
			);
		}

		// Ensure directory exists.
		$dir = dirname( $path );
		if ( ! is_dir( $dir ) ) {
			wp_mkdir_p( $dir );
		}

		if ( ! empty( $section ) ) {
			// Section-level update.
			$existing = file_exists( $path ) ? file_get_contents( $path ) : ''; // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Local agent memory fallback.
			if ( false === $existing ) {
				$existing = '';
			}

			if ( 'append' === $mode ) {
				$existing = self::append_to_section( $existing, $section, $content );
			} else {
				$existing = self::replace_section( $existing, $section, $content );
			}

			$content = $existing;
		}

		$written = file_put_contents( $path, $content ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Local agent memory fallback.

		if ( false === $written ) {
			return self::response( array( 'error' => 'Failed to write MEMORY.md.' ), 500 );
		}

		return new WP_REST_Response( array( 'message' => 'Memory updated.' ) );
	}

	// -- Helpers -------------------------------------------------------------

	/**
	 * Build a REST response with a status without depending on constructor arity stubs.
	 */
	private static function response( array $data, int $status ): WP_REST_Response {
		// PHPStan's lightweight WP stubs model only one constructor arg, but WordPress
		// supports the `$status` argument and the runtime REST API depends on it.
		return new WP_REST_Response( $data, $status ); // @phpstan-ignore arguments.count
	}

	/**
	 * Build the Data Machine memory input for MEMORY.md.
	 *
	 * @param string $section Optional section name.
	 * @return array
	 */
	private static function memory_input( string $section = '' ): array {
		$input = array(
			'agent_id' => self::get_agent_id(),
			'file'     => 'MEMORY.md',
		);

		if ( '' !== $section ) {
			$input['section'] = $section;
		}

		return $input;
	}

	/**
	 * Whether the current principal may read the given agent memory file.
	 *
	 * Delegates to Data Machine's `checkMemoryPermission()` when Data Machine
	 * is loaded; otherwise requires `manage_options`.
	 *
	 * @param array $input Data Machine memory input.
	 */
	private static function memory_permission( array $input ): bool {
		$agent_memory_abilities = self::dm_abilities_class();
		if ( null !== $agent_memory_abilities && is_callable( array( $agent_memory_abilities, 'checkMemoryPermission' ) ) ) {
			return true === call_user_func( array( $agent_memory_abilities, 'checkMemoryPermission' ), $input ); // @phpstan-ignore argument.type
		}

		return current_user_can( 'manage_options' );
	}

	/**
	 * Run a Data Machine memory ability with its permission check.
	 *
	 * Executes the registered ability so `WP_Ability::execute()` enforces its
	 * permission callback. When the ability is not registered (Data Machine
	 * loaded without the Abilities API registry), the same permission
	 * callback runs before the static method.
	 *
	 * @param string $slug   Ability slug.
	 * @param string $method Static method on AgentMemoryAbilities.
	 * @param array  $input  Ability input.
	 * @return array|WP_Error
	 */
	private static function run_dm_memory_ability( string $slug, string $method, array $input ) {
		$ability = function_exists( 'wp_get_ability' ) ? wp_get_ability( $slug ) : null;
		if ( $ability instanceof WP_Ability ) {
			$result = $ability->execute( $input );
			return is_wp_error( $result ) ? $result : ( is_array( $result ) ? $result : array() );
		}

		if ( ! self::memory_permission( $input ) ) {
			return new WP_Error( 'ability_invalid_permissions', 'You are not allowed to access agent memory.' );
		}

		$agent_memory_abilities = (string) self::dm_abilities_class();
		$result                 = call_user_func( array( $agent_memory_abilities, $method ), $input ); // @phpstan-ignore argument.type
		return is_wp_error( $result ) ? $result : ( is_array( $result ) ? $result : array() );
	}

	/**
	 * Resolve Data Machine's memory abilities class without forcing static analysis to load it.
	 *
	 * @return string|null
	 */
	private static function dm_abilities_class(): ?string {
		$class = sprintf( '%sMemoryAbilities', '\DataMachine\Abilities\Agent' );
		return class_exists( $class ) ? $class : null;
	}

	/**
	 * Get the resolved agent ID for the current context.
	 */
	private static function get_agent_id(): int {
		return Intelligence_Config::agent_id();
	}

	/**
	 * Resolve the MEMORY.md file path for the current agent.
	 */
	private static function memory_file_path(): ?string {
		if ( ! class_exists( '\DataMachine\Core\FilesRepository\AgentMemory' ) ) {
			return null;
		}

		$agent_id = self::get_agent_id();
		$memory   = new \DataMachine\Core\FilesRepository\AgentMemory( 0, $agent_id, 'MEMORY.md' );

		return $memory->get_file_path();
	}

	/**
	 * Extract a section from markdown content.
	 */
	private static function extract_section( string $content, string $section ): string {
		$pattern = '/^## ' . preg_quote( $section, '/' ) . '\s*$/m';

		if ( ! preg_match( $pattern, $content, $match, PREG_OFFSET_CAPTURE ) ) {
			return '';
		}

		$start = $match[0][1];
		// Find the next ## heading or end of file.
		$rest = substr( $content, $start + strlen( $match[0][0] ) );

		if ( preg_match( '/^## /m', $rest, $next_match, PREG_OFFSET_CAPTURE ) ) {
			return trim( substr( $content, $start, strlen( $match[0][0] ) + $next_match[0][1] ) );
		}

		return trim( substr( $content, $start ) );
	}

	/**
	 * List all ## section names from markdown content.
	 */
	private static function list_sections( string $content ): array {
		preg_match_all( '/^## (.+)$/m', $content, $matches );
		return $matches[1];
	}

	/**
	 * Replace a section's content in markdown.
	 */
	private static function replace_section( string $full, string $section, string $new_content ): string {
		$pattern = '/^(## ' . preg_quote( $section, '/' ) . '\s*\n)(.*?)(?=^## |\z)/ms';

		if ( preg_match( $pattern, $full ) ) {
			return preg_replace( $pattern, '$1' . $new_content . "\n", $full, 1 );
		}

		// Section doesn't exist — append as new section.
		return rtrim( $full ) . "\n\n## {$section}\n{$new_content}\n";
	}

	/**
	 * Append content to a section in markdown.
	 */
	private static function append_to_section( string $full, string $section, string $new_content ): string {
		$pattern = '/^(## ' . preg_quote( $section, '/' ) . '\s*\n)(.*?)(?=^## |\z)/ms';

		if ( preg_match( $pattern, $full, $match ) ) {
			$replacement = $match[1] . rtrim( $match[2] ) . "\n" . $new_content . "\n";
			return preg_replace( $pattern, $replacement, $full, 1 );
		}

		// Section doesn't exist — create it with the content.
		return rtrim( $full ) . "\n\n## {$section}\n{$new_content}\n";
	}
}
