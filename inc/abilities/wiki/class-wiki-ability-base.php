<?php
/**
 * Wiki Ability Base
 *
 * Shared scaffolding for the per-verb wiki abilities introduced in
 * 0.9.0. Every subclass used to carry an identical ~50-line
 * `register()` / `register_tool()` / `get_tool_definition()` /
 * `handle_tool_call()` pattern; this base collapses that into a
 * single `config()` contract each subclass fills in.
 *
 * Subclass contract (minimum):
 *
 *   class Intelligence_Wiki_Foo_Ability extends Intelligence_Wiki_Ability_Base {
 *       public const NAME      = 'intelligence/wiki-foo';
 *       public const TOOL_NAME = 'wiki_foo';
 *
 *       protected static function config(): array {
 *           return array(
 *               'label'         => __( 'Foo Wiki', 'intelligence' ),
 *               'description'   => __( '…ability description…', 'intelligence' ),
 *               'input_schema'  => array( 'type' => 'object', ... ),
 *               'output_schema' => array( 'type' => 'object', ... ),
 *               'annotations'   => array(
 *                   'readonly'    => true,
 *                   'destructive' => false,
 *                   'idempotent'  => true,
 *               ),
 *               'tool'          => array(
 *                   'description' => '…AI-facing description…',
 *                   'parameters'  => array( ... ),
 *                   'required'    => array( 'slug' ),  // optional
 *               ),
 *
 *               // Optional — defaults to 'edit_pages'.
 *               'capability'    => 'delete_pages',
 *
 *               // Optional — defaults to 'intelligence-wiki'.
 *               'category'      => 'intelligence-wiki',
 *           );
 *       }
 *
 *       public static function execute( array $input ): array { ... }
 *   }
 *
 * The base then provides:
 *   - `register()`            — hook-timing-safe wp_register_ability() call
 *   - `register_tool()`       — datamachine_tools filter callback
 *   - `get_tool_definition()` — pipeline/chat tool def
 *   - `handle_tool_call()`    — tool-result envelope adapter
 *
 * Every method that dispatches stays on the subclass: the Abilities API
 * reads `self::class` from `execute_callback`, and `datamachine_tools`
 * stores `self::class` in the callable references, so late static
 * binding keeps everything routed to the right subclass.
 *
 * The WP Abilities API itself is required by the plugin header
 * (`Requires at least: 7.0`) and gated at bootstrap. No defensive
 * `class_exists( 'WP_Ability' )` / `function_exists( 'wp_register_ability' )`
 * guards are needed in this hierarchy.
 *
 * @package Intelligence\Abilities\Wiki
 * @since   0.9.1
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__, 2 ) . '/class-intelligence-pending-actions.php';

require_once dirname( __DIR__, 2 ) . '/wiki/class-intelligence-wiki-public-read-policy.php';

/**
 * Abstract base for per-verb wiki abilities.
 *
 * @since 1.0.0
 */
abstract class Intelligence_Wiki_Ability_Base {

	/**
	 * Ability slug — subclasses override with `intelligence/wiki-<verb>`.
	 */
	public const NAME = '';

	/**
	 * Tool slug — subclasses override with `wiki_<verb>` (underscore form).
	 */
	public const TOOL_NAME = '';

	/**
	 * Subclass-supplied ability + tool configuration.
	 *
	 * Keys:
	 *   - label          string           Ability label for UIs.
	 *   - description    string           Ability description.
	 *   - input_schema   array            JSON-schema input shape.
	 *   - output_schema  array            JSON-schema output shape.
	 *   - annotations    array            MCP annotations (readonly/destructive/idempotent).
	 *   - capability     string optional  Permission capability. Default `edit_pages`.
	 *   - category       string optional  Ability category. Default `intelligence-wiki`.
	 *   - tool.description string         AI-facing tool description.
	 *   - tool.parameters array           AI-facing parameters map.
	 *   - tool.required   array optional  Required parameter keys.
	 *
	 * @return array
	 */
	abstract protected static function config(): array;

	/**
	 * Execute the ability.
	 *
	 * Subclass implementations return the raw ability result shape.
	 *
	 * @param array $input Input payload.
	 * @return array
	 */
	abstract public static function execute( array $input ): array;

	/**
	 * Register the ability with the WP Abilities API.
	 *
	 * Hook-timing-safe: runs inline if we're already inside
	 * `wp_abilities_api_init`, defers to the action if not yet fired,
	 * runs inline if the action has already fired (supports late-loaded
	 * abilities).
	 *
	 * @since 1.0.0
	 */
	private static function taxonomy_properties(): array {
		$write = in_array( static::NAME, array( 'intelligence/wiki-create', 'intelligence/wiki-update', 'intelligence/wiki-upsert', 'intelligence/wiki-add-document' ), true );
		$read  = in_array( static::NAME, array( 'intelligence/wiki-list', 'intelligence/wiki-search', 'intelligence/wiki-chronology' ), true );
		return $write || $read ? Intelligence_Wiki_Helpers::term_properties( $write ) : array();
	}

	/**
	 * Registered input schema: subclass `input_schema` plus shared taxonomy properties.
	 *
	 * Single source of truth for both `wp_register_ability()` (validated by
	 * `WP_Ability::validate_input()`) and the internal invoker's unknown-key
	 * guard, so every declared key validates on both paths.
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	public static function input_schema(): array {
		$config = static::config();
		return array_replace_recursive( $config['input_schema'], array( 'properties' => self::taxonomy_properties() ) );
	}

	public static function register(): void {
		require_once dirname( __DIR__ ) . '/class-intelligence-ability-registration.php';
		$register = static function (): void {
			$config        = static::config();
			$input_schema  = static::input_schema();
			$output_schema = $config['output_schema'];
			if ( false === ( $config['annotations']['readonly'] ?? true ) ) {
				$output_schema['required'] = array_values( array_unique( array_merge(
					$output_schema['required'] ?? array(),
					array( 'success', 'outcome', 'retry_safe' )
				) ) );
			}

			if ( class_exists( 'Intelligence_Ability_Invoker' ) ) {
				Intelligence_Ability_Invoker::register_internal_callback( static::NAME, array( static::class, 'execute' ), $input_schema );
			}

			Intelligence_Ability_Registration::ability(
				static::NAME,
				array(
					'label'               => $config['label'],
					'description'         => $config['description'],
					'category'            => $config['category'] ?? 'intelligence-wiki',
					'input_schema'        => $input_schema,
					'output_schema'       => $output_schema,
					'execute_callback'    => static function ( array $input ): array {
						$result = null !== static::write_targets() ? static::execute_as_caller( $input ) : static::execute( $input );
						if ( false !== ( static::config()['annotations']['readonly'] ?? true ) ) {
							return $result;
						}

						return self::normalize_mutation_response( $result );
					},
					'permission_callback' => self::build_permission_callback( $config ),
					'meta'                => array(
						'show_in_rest' => true,
						'mcp'          => array( 'public' => true ),
						'annotations'  => $config['annotations'],
					),
				)
			);
		};

		if ( doing_action( 'wp_abilities_api_init' ) ) {
			$register();
		} elseif ( ! did_action( 'wp_abilities_api_init' ) ) {
			add_action( 'wp_abilities_api_init', $register );
		} else {
			$register();
		}
	}

	/**
	 * Complete the durable outcome envelope for registered mutation abilities.
	 *
	 * The callback is the registered WordPress Abilities API boundary. Subclasses
	 * retain their verb-specific payloads for other internal callers.
	 *
	 * @param array $result Raw mutation result.
	 * @return array
	 */
	private static function normalize_mutation_response( array $result ): array {
		$success              = (bool) ( $result['success'] ?? false );
		$result['success']    = $success;
		$result['outcome']    = $result['outcome'] ?? ( $success ? 'committed' : 'rejected' );
		$result['retry_safe'] = $result['retry_safe'] ?? ( 'unknown' !== $result['outcome'] );

		if ( ! $success && ! isset( $result['error_code'] ) ) {
			$result['error_code'] = 'intelligence_wiki_mutation_rejected';
		}

		return $result;
	}

	/**
	 * Register the ability as a Data Machine pipeline + chat tool.
	 *
	 * Tools route through the same `datamachine_tools` filter DM's
	 * own tools use. The `ability` key lets DM discover the backing
	 * WP_Ability for category-based policy resolution.
	 *
	 * @since 1.0.0
	 */
	public static function register_tool(): void {
		add_filter(
			'datamachine_tools',
			static function ( array $tools ): array {
				$entry = array(
					'_callable' => array( static::class, 'get_tool_definition' ),
					'modes'     => array( 'pipeline', 'chat' ),
					'ability'   => static::NAME,
				);
				// Wiki write tools are opt-in for pipeline AI steps: a step
				// must name them (enabled_tools / allow policy) to get them.
				if ( static::is_write_tool() ) {
					$entry['requires_pipeline_opt_in'] = true;
				}
				$tools[ static::TOOL_NAME ] = $entry;
				return $tools;
			}
		);
	}

	/**
	 * Whether this ability changes wiki content (annotations.readonly false).
	 *
	 * @return bool
	 */
	public static function is_write_tool(): bool {
		$config = static::config();
		return false === ( $config['annotations']['readonly'] ?? true );
	}

	/**
	 * Build the pipeline/chat tool definition from subclass config.
	 *
	 * Shape mirrors DM's expectations: `class` / `method` pair for the
	 * handler, a description AI steps see, and a JSON Schema object of parameters. The
	 * `required` list is optional — subclasses omit it when no params
	 * are strictly mandatory.
	 *
	 * @since 1.0.0
	 *
	 * @return array
	 */
	public static function get_tool_definition(): array {
		$config = static::config();
		$tool   = $config['tool'] ?? array();

		$definition = array(
			'class'       => static::class,
			'method'      => 'handle_tool_call',
			'description' => $tool['description'] ?? '',
			'parameters'  => array(
				'type'       => 'object',
				'properties' => array_merge( $tool['parameters'] ?? array(), self::taxonomy_properties() ),
				'required'   => $tool['required'] ?? array(),
			),
		);

		$annotations = is_array( $config['annotations'] ?? null ) ? $config['annotations'] : array();
		if ( ! empty( $annotations['readonly'] ) ) {
			$definition['runtime'] = array(
				'duplicate_policy' => 'repeatable',
			);
		}

		// Classify write tools so pipeline opt-in and autonomous-principal
		// tool filters treat them as write-capable.
		if ( static::is_write_tool() ) {
			$definition['mutating']                 = true;
			$definition['requires_pipeline_opt_in'] = true;
		}

		return $definition;
	}

	/**
	 * Pipeline/chat tool entry point. Forwards to `execute()` and
	 * wraps the result in the standard tool-call envelope.
	 *
	 * @since 1.0.0
	 *
	 * @param array $parameters AI-supplied tool parameters.
	 * @param array $tool_def   DM-supplied tool definition (unused).
	 * @return array
	 */
	public static function handle_tool_call( array $parameters, array $tool_def = array() ): array {
		unset( $tool_def );
		$targets = static::write_targets();
		if ( null !== $targets && ! self::is_system_context() ) {
			$allowed = self::authorize_write_input( $parameters, $targets );
			if ( true !== $allowed ) {
				return array(
					'success'   => false,
					'error'     => $allowed->get_error_message(),
					'data'      => array(
						'success'    => false,
						'error_code' => $allowed->get_error_code(),
						'message'    => $allowed->get_error_message(),
					),
					'tool_name' => static::TOOL_NAME,
				);
			}
		}
		$result = null !== $targets && ! self::is_system_context() ? static::execute_as_caller( $parameters ) : static::execute( $parameters );
		return array(
			'success'   => ! empty( $result['success'] ),
			'data'      => $result,
			'tool_name' => static::TOOL_NAME,
		);
	}

	/**
	 * Users whose per-article write capabilities apply to the running execute().
	 *
	 * Pushed by the ability and tool entry points; empty for internal callers
	 * (CLI, cron, pipelines, pending-action apply), which are authorized at
	 * their own entry point.
	 *
	 * @var int[]
	 */
	private static array $caller_stack = array();

	/**
	 * Run execute() on behalf of the current user.
	 *
	 * Abilities that resolve their write target inside execute() (for
	 * example by title, provenance, or generated identity) call
	 * {@see authorize_resolved_write()} once the target is known.
	 *
	 * @param array $input Ability input.
	 * @return array
	 */
	protected static function execute_as_caller( array $input ): array {
		self::$caller_stack[] = (int) get_current_user_id();
		try {
			return static::execute( $input );
		} finally {
			array_pop( self::$caller_stack );
		}
	}

	/**
	 * Authorize a write against the article and parent execute() resolved.
	 *
	 * A no-op for internal callers. For ability and tool calls, requires
	 * `edit_post` on the resolved existing article and on an existing write
	 * parent, and `publish_pages` when the write changes the article to a
	 * public or private status.
	 *
	 * @param \WP_Post|null $existing     Existing article the write updates, if any.
	 * @param string        $final_status Status the write will store.
	 * @param int           $parent_id    Existing parent the article is placed under (0 for none).
	 * @return true|\WP_Error
	 */
	protected static function authorize_resolved_write( ?\WP_Post $existing, string $final_status, int $parent_id = 0 ) {
		if ( empty( self::$caller_stack ) ) {
			return true;
		}
		$user_id = (int) end( self::$caller_stack );
		$can     = static fn( string $cap, ...$args ): bool => $user_id > 0 ? user_can( $user_id, $cap, ...$args ) : current_user_can( $cap, ...$args );

		if ( $existing instanceof \WP_Post && ! $can( 'edit_post', (int) $existing->ID ) ) {
			return new \WP_Error(
				'intelligence_forbidden',
				sprintf( 'You are not allowed to edit wiki article #%d.', (int) $existing->ID )
			);
		}

		if ( $parent_id > 0 && ( ! $existing instanceof \WP_Post || (int) $existing->post_parent !== $parent_id ) && ! $can( 'edit_post', $parent_id ) ) {
			return new \WP_Error(
				'intelligence_forbidden',
				sprintf( 'You are not allowed to place articles under wiki article #%d.', $parent_id )
			);
		}

		$stored = $existing instanceof \WP_Post ? (string) $existing->post_status : '';
		if ( $final_status !== $stored && in_array( $final_status, array( 'publish', 'future', 'private' ), true ) && ! $can( 'publish_pages' ) ) {
			return new \WP_Error(
				'intelligence_forbidden',
				sprintf( 'You are not allowed to set wiki articles to %s.', $final_status )
			);
		}

		return true;
	}

	/**
	 * Whether the call runs as the system (CLI, or cron with no acting user).
	 *
	 * System callers are authorized at their own entry point.
	 */
	private static function is_system_context(): bool {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}

		return 0 === get_current_user_id()
			&& ( ( function_exists( 'wp_doing_cron' ) && wp_doing_cron() ) || doing_action( 'action_scheduler_run_queue' ) );
	}

	/**
	 * Resolve the current wiki-brain root from Data Machine runtime context.
	 *
	 * Empty means the caller is not a scoped wiki brain, so broad wiki tools keep
	 * their existing behavior.
	 *
	 * @param array $input Ability/tool input plus runtime payload.
	 */
	protected static function scoped_wiki_brain_root( array $input ): string {
		$agent_id   = (int) ( $input['agent_id'] ?? 0 );
		$agent_slug = sanitize_title( (string) ( $input['agent_slug'] ?? '' ) );

		$filtered = apply_filters( 'intelligence_wiki_ability_scoped_root', null, $input, $agent_id, $agent_slug );
		if ( is_string( $filtered ) ) {
			return sanitize_title( $filtered );
		}

		if ( ! class_exists( '\DataMachine\Core\Database\Agents\Agents' ) ) {
			return '';
		}

		$agents_class = '\DataMachine\Core\Database\Agents\Agents';
		$agents       = new $agents_class();
		$agent        = null;
		if ( $agent_id > 0 ) {
			$agent = $agents->get_agent( $agent_id );
		} elseif ( '' !== $agent_slug ) {
			$agent = $agents->get_by_slug( $agent_slug );
		}

		if ( ! is_array( $agent ) ) {
			return '';
		}

		$config = $agent['agent_config']['intelligence_wiki_brain'] ?? null;
		if ( ! is_array( $config ) || 'wiki_brain' !== (string) ( $config['bundle_type'] ?? '' ) ) {
			return '';
		}

		return sanitize_title( (string) ( $config['root'] ?? '' ) );
	}

	/**
	 * Whether a formatted article belongs to a wiki root.
	 *
	 * @param array  $article Formatted wiki article.
	 * @param string $root    Root slug.
	 */
	protected static function article_is_in_scoped_root( array $article, string $root ): bool {
		$root = sanitize_title( $root );
		if ( '' === $root ) {
			return true;
		}

		$meta = $article['root'] ?? null;
		if ( is_array( $meta ) && ( $meta['slug'] ?? '' ) === $root ) {
			return true;
		}

		$path = trim( (string) ( $article['path'] ?? '' ), '/' );
		return $path === $root || str_starts_with( $path, $root . '/' );
	}

	/**
	 * Whether a wiki post belongs to a wiki root.
	 *
	 * @param \WP_Post $post Wiki post.
	 * @param string   $root Root slug.
	 */
	protected static function post_is_in_scoped_root( \WP_Post $post, string $root ): bool {
		return self::article_is_in_scoped_root( Intelligence_Wiki_Helpers::format_article( $post ), $root );
	}

	/**
	 * Return the standard cross-root denial response.
	 *
	 * @param string $root Current scoped root.
	 */
	protected static function scoped_root_denied_response( string $root ): array {
		return array(
			'success' => false,
			'root'    => $root,
			'message' => sprintf( 'This wiki brain is scoped to the %s root. Ask an approved peer brain with consult_agent for other wiki roots.', $root ),
		);
	}

	/**
	 * Resolve the permission callback for an ability.
	 *
	 * Defaults to `current_user_can( 'edit_pages' )`. Subclasses can
	 * override via `config()[ 'capability' ]` — e.g. the delete
	 * ability bumps to `delete_pages`.
	 *
	 * @param array $config Config returned by the subclass's config().
	 * @return callable
	 */
	private static function build_permission_callback( array $config ): callable {
		if ( isset( $config['permission_callback'] ) && is_callable( $config['permission_callback'] ) ) {
			return $config['permission_callback'];
		}

		$capability = $config['capability'] ?? 'edit_pages';
		$targets    = isset( $config['write_targets'] ) && is_array( $config['write_targets'] ) ? $config['write_targets'] : null;
		if ( null === $targets ) {
			return static fn(): bool => current_user_can( $capability );
		}

		return static function ( $input = null ) use ( $capability, $targets ) {
			if ( ! current_user_can( $capability ) ) {
				return false;
			}

			return self::authorize_write_input( is_array( $input ) ? $input : array(), $targets );
		};
	}

	/**
	 * Per-article write target map declared by the subclass config, if any.
	 *
	 * @return array|null
	 */
	public static function write_targets(): ?array {
		$config = static::config();
		return isset( $config['write_targets'] ) && is_array( $config['write_targets'] ) ? $config['write_targets'] : null;
	}

	/**
	 * Authorize a write against the specific articles it touches.
	 *
	 * The type-level capability (`edit_pages` / `delete_pages`) says the
	 * principal may write wiki articles in general; this checks the per-post
	 * meta capabilities for the target article and the destination parent,
	 * and `publish_pages` when the write sets a public or private status.
	 * References that do not resolve are left to `execute()` to report.
	 *
	 * Internal callers (CLI, cron, pipelines, pending-action apply) call
	 * `execute()` directly and are authorized at their own entry point.
	 *
	 * @param array $input   Ability input.
	 * @param array $targets Write target map from `config()['write_targets']`:
	 *                       `target` (input key naming the article), `target_cap`
	 *                       (meta cap for it, default `edit_post`), `parent`
	 *                       (input key naming the new parent), `status` (input key
	 *                       for the requested status), `create_status` (true when
	 *                       a new article gets the default status), `attachment` (input
	 *                       key naming a media library file the write reads), `batch`
	 *                       (input key holding a list of target/parent items).
	 * @param int   $user_id Optional user to check instead of the current user.
	 * @return true|\WP_Error
	 */
	public static function authorize_write_input( array $input, array $targets, int $user_id = 0 ) {
		$can = static fn( string $cap, ...$args ): bool => $user_id > 0 ? user_can( $user_id, $cap, ...$args ) : current_user_can( $cap, ...$args );

		if ( ! empty( $targets['batch'] ) ) {
			$items        = $input[ $targets['batch'] ] ?? array();
			$item_targets = $targets;
			unset( $item_targets['batch'] );
			foreach ( is_array( $items ) ? $items : array() as $item ) {
				$allowed = self::authorize_write_input( is_array( $item ) ? $item : array(), $item_targets, $user_id );
				if ( true !== $allowed ) {
					return $allowed;
				}
			}
			return true;
		}

		$attachment_id = (int) ( $input[ (string) ( $targets['attachment'] ?? '' ) ] ?? 0 );
		if ( $attachment_id > 0 && 'attachment' === get_post_type( $attachment_id ) && ! $can( 'read_post', $attachment_id ) ) {
			return new \WP_Error(
				'intelligence_forbidden',
				sprintf( 'You are not allowed to read attachment #%d.', $attachment_id )
			);
		}

		$target_id = 0;
		$target    = (string) ( $targets['target'] ?? '' );
		if ( '' !== $target && '' !== trim( (string) ( $input[ $target ] ?? '' ) ) ) {
			$resolved = Intelligence_Wiki_Helpers::resolve_article_id( trim( (string) $input[ $target ] ) );
			if ( ! is_wp_error( $resolved ) && (int) $resolved > 0 ) {
				$target_id  = (int) $resolved;
				$target_cap = (string) ( $targets['target_cap'] ?? 'edit_post' );
				if ( ! $can( $target_cap, $target_id ) ) {
					return new \WP_Error(
						'intelligence_forbidden',
						sprintf( 'delete_post' === $target_cap ? 'You are not allowed to delete wiki article #%d.' : 'You are not allowed to edit wiki article #%d.', $target_id )
					);
				}
			}
		}

		$parent = (string) ( $targets['parent'] ?? '' );
		$ref    = '' !== $parent ? trim( (string) ( $input[ $parent ] ?? '' ) ) : '';
		if ( '' !== $ref && '0' !== $ref ) {
			$resolved = Intelligence_Wiki_Helpers::resolve_article_id( $ref );
			if ( ! is_wp_error( $resolved ) && (int) $resolved > 0 && ! $can( 'edit_post', (int) $resolved ) ) {
				return new \WP_Error(
					'intelligence_forbidden',
					sprintf( 'You are not allowed to place articles under wiki article #%d.', (int) $resolved )
				);
			}
		}

		$status_key = (string) ( $targets['status'] ?? '' );
		$status     = '';
		if ( '' !== $status_key && isset( $input[ $status_key ] ) ) {
			$status = (string) Intelligence_Wiki_Helpers::sanitize_write_status( $input[ $status_key ] );
		} elseif ( ! empty( $targets['create_status'] ) && 0 === $target_id ) {
			$status = Intelligence_Wiki_Helpers::resolve_create_status( $input );
		}
		if ( in_array( $status, array( 'publish', 'future', 'private' ), true ) && ! $can( 'publish_pages' ) ) {
			return new \WP_Error(
				'intelligence_forbidden',
				sprintf( 'You are not allowed to set wiki articles to %s.', $status )
			);
		}

		return true;
	}

	/**
	 * Stage a destructive wiki edit for user approval as a Data Machine
	 * pending action.
	 *
	 * Subclasses call this from their preview branch (`! empty( $input['preview'] )`)
	 * and return the envelope directly. The envelope tells the AI to show the
	 * preview to the user and wait for `resolve_pending_action`.
	 *
	 * Soft dependency on Data Machine: if DM isn't loaded, returns a structured
	 * "requires Data Machine" error for the preview option only. Direct wiki
	 * writes (no `preview` flag) never depend on Data Machine.
	 *
	 * Re-activation path: the apply callback registered in
	 * class-wiki-action-handlers.php re-invokes the subclass's `execute()` with
	 * the `preview` flag stripped, so the same code path that built the preview
	 * also applies it on accept. No duplicate write logic.
	 *
	 * @since 1.0.0
	 *
	 * @param array $args {
	 *     Staging arguments. All keys are forwarded into the canonical preview
	 *     payload and/or the DM pending action envelope.
	 *
	 *     @type int    $post_id             Target wiki article ID. Used for the
	 *                                       `context` scope so can_resolve can gate
	 *                                       on edit_post/delete_post.
	 *     @type string $kind                Required. PendingAction kind — must match
	 *                                       a handler registered on
	 *                                       `wp_agent_pending_action_handlers`.
	 *                                       Wiki verbs use `wiki_<verb>`.
	 *     @type string $summary             Required. Human-readable one-liner.
	 *     @type string $diff_type           Canonical diff type: edit|insert|delete|move.
	 *                                       Defaults to 'edit'.
	 *     @type string $original_content    Markdown before the edit. Empty for insert.
	 *     @type string $replacement_content Markdown after the edit. Empty for delete.
	 *     @type array  $items               Optional. Extra per-region diff items.
	 *     @type array  $apply_input         Required. Input that will be replayed on
	 *                                       accept. Caller must strip the `preview` flag.
	 * }
	 * @return array DM envelope merged with { success: true, is_preview: true, post_id }
	 *               on success, or { success: false, message } on failure.
	 */
	public static function stage_preview( array $args ): array {
		if ( ! class_exists( '\\DataMachine\\Engine\\AI\\Actions\\PendingActionHelper' )
			|| ! class_exists( '\\DataMachine\\Abilities\\Content\\CanonicalDiffPreview' ) ) {
			return Intelligence_Runtime_Capabilities::data_machine_required_response( 'Wiki preview (preview=true)' );
		}

		$post_id             = isset( $args['post_id'] ) ? (int) $args['post_id'] : 0;
		$kind                = isset( $args['kind'] ) ? (string) $args['kind'] : '';
		$summary             = isset( $args['summary'] ) ? (string) $args['summary'] : '';
		$diff_type           = isset( $args['diff_type'] ) ? (string) $args['diff_type'] : 'edit';
		$original_content    = isset( $args['original_content'] ) ? (string) $args['original_content'] : '';
		$replacement_content = isset( $args['replacement_content'] ) ? (string) $args['replacement_content'] : '';
		$items               = isset( $args['items'] ) && is_array( $args['items'] ) ? $args['items'] : array();
		$apply_input         = isset( $args['apply_input'] ) && is_array( $args['apply_input'] ) ? $args['apply_input'] : array();

		if ( '' === $kind || '' === $summary || empty( $apply_input ) ) {
			return array(
				'success'    => false,
				'outcome'    => 'rejected',
				'retry_safe' => true,
				'error_code' => 'intelligence_wiki_preview_invalid',
				'message'    => 'Internal error: stage_preview requires kind, summary, and apply_input.',
			);
		}

		// Pre-generate the action_id so the canonical payload can embed
		// `actionId` at build time. PendingActionHelper::stage() accepts the
		// same id back and reuses it instead of minting a fresh one.
		$action_id = Intelligence_Pending_Actions::generate_id();

		$preview_data = \DataMachine\Abilities\Content\CanonicalDiffPreview::build(
			array(
				'action_id'           => $action_id,
				'diff_type'           => $diff_type,
				'original_content'    => $original_content,
				'replacement_content' => $replacement_content,
				'summary'             => $summary,
				'items'               => $items,
			)
		);

		$envelope = \DataMachine\Engine\AI\Actions\PendingActionHelper::stage(
			array(
				'action_id'    => $action_id,
				'kind'         => $kind,
				'summary'      => $summary,
				'apply_input'  => $apply_input,
				'preview_data' => $preview_data,
				'context'      => $post_id > 0 ? array( 'post_id' => $post_id ) : array(),
			)
		);

		if ( empty( $envelope['staged'] ) ) {
			return array(
				'success'    => false,
				'outcome'    => 'rejected',
				'retry_safe' => true,
				'error_code' => 'intelligence_wiki_preview_not_staged',
				'message'    => $envelope['error'] ?? 'Failed to stage wiki preview.',
			);
		}

		return array_merge(
			$envelope,
			array(
				'success'    => true,
				// The pending action is persisted; the requested edit remains pending.
				'outcome'    => 'committed',
				'retry_safe' => true,
				'is_preview' => true,
				'post_id'    => $post_id,
			)
		);
	}
}
