<?php
/**
 * Intelligence REST Controller
 *
 * Unified REST surface wrapping all Intelligence abilities. Each POST handler
 * delegates to the corresponding ability — the controller is a routing
 * shim, not business logic.
 *
 * GET  /intelligence/v1/config            — read current config
 * GET  /intelligence/v1/frontend          — frontend route contract
 * GET  /intelligence/v1/search?q=         — intelligence/search ability
 * PUT  /intelligence/v1/config            — intelligence/update-config ability
 * POST /intelligence/v1/read              — intelligence/read ability
 * POST /intelligence/v1/provision-agent   — intelligence/provision-agent ability
 *
 * Sub-controllers (registered from this class):
 * - Wiki:    /intelligence/v1/wiki/*     — Intelligence_Rest_Wiki_Controller
 * - Corpora: /intelligence/v1/corpora/*  — Intelligence_Rest_Corpus_Controller
 * - Sources: /intelligence/v1/sources/*  — Intelligence_Rest_Sources_Controller
 * - Memory:  /intelligence/v1/memory     — Intelligence_Rest_Memory_Controller
 * - YouTube: /intelligence/v1/youtube/*  — Intelligence_Rest_YouTube_Controller
 *
 * @package Intelligence\Api
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Rest_Controller {

	private const NAMESPACE = 'intelligence/v1';

	public static function register(): void {
		add_action( 'rest_api_init', array( self::class, 'register_routes' ) );
	}

	public static function register_routes(): void {
		// Sub-controllers — wiki, sources, corpora, memory, youtube.
		Intelligence_Rest_Wiki_Controller::register_routes();
		Intelligence_Rest_Corpus_Controller::register_routes();
		Intelligence_Rest_Sources_Controller::register_routes();
		Intelligence_Rest_Memory_Controller::register_routes();
		Intelligence_Rest_YouTube_Controller::register_routes();

		// Config: GET (plain read) + PUT (ability).
		register_rest_route(
			self::NAMESPACE,
			'/config',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'handle_config_get' ),
					'permission_callback' => array( self::class, 'can_manage_options' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( self::class, 'handle_config_put' ),
					'permission_callback' => array( self::class, 'can_manage_options' ),
					'args'                => self::config_put_args(),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/search/operations/(?P<operation_id>[^/]+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'handle_search_operation_status' ),
					'permission_callback' => array( self::class, 'can_read' ),
					'args'                => self::search_operation_status_args(),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( self::class, 'handle_search_operation_cancel' ),
					'permission_callback' => array( self::class, 'can_read' ),
				),
			)
		);

		// Frontend route contract: routes, navigation, capabilities, REST pairs.
		register_rest_route(
			self::NAMESPACE,
			'/frontend',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'handle_frontend' ),
				'permission_callback' => array( self::class, 'can_view_private_frontend' ),
			)
		);

		// Search — unified frontend-safe query verb.
		register_rest_route(
			self::NAMESPACE,
			'/search',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'handle_search' ),
					'permission_callback' => array( self::class, 'can_read' ),
					'args'                => self::search_args(),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'handle_search' ),
					'permission_callback' => array( self::class, 'can_read' ),
					'args'                => self::search_args(),
				),
			)
		);

		// Read — unified hydration verb.
		register_rest_route(
			self::NAMESPACE,
			'/read',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'handle_read' ),
				'permission_callback' => array( self::class, 'can_read' ),
			)
		);

		// Provision agent.
		register_rest_route(
			self::NAMESPACE,
			'/provision-agent',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( self::class, 'handle_provision' ),
				'permission_callback' => array( self::class, 'can_manage_options' ),
			)
		);
	}

	// -- Permission callbacks ------------------------------------------------

	public static function can_manage_options(): bool {
		return current_user_can( 'manage_options' );
	}

	public static function can_read(): bool {
		return Intelligence_Capabilities::can_read();
	}

	public static function can_view_private_frontend(): bool {
		return Intelligence_Frontend_Contracts::can_view_private_surface();
	}

	// -- Handlers ------------------------------------------------------------

	public static function handle_frontend( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );

		return new WP_REST_Response( Intelligence_Frontend_Contracts::contract() );
	}

	public static function handle_search( WP_REST_Request $request ): WP_REST_Response {
		$input  = self::get_search_input( $request );
		$result = Intelligence_SearchAbility::execute( $input );
		return self::search_operation_response( $result );
	}

	public static function handle_search_operation_status( WP_REST_Request $request ): WP_REST_Response {
		$result = Intelligence_Search_Remote_Workflow::status( (string) $request['operation_id'], max( 0, min( 20, (int) $request->get_param( 'wait' ) ) ) );
		return self::search_operation_response( $result );
	}

	public static function handle_search_operation_cancel( WP_REST_Request $request ): WP_REST_Response {
		$result = Intelligence_Search_Remote_Workflow::cancel( (string) $request['operation_id'] );
		return self::search_operation_response( $result );
	}

	private static function search_operation_response( array|WP_Error $result ): WP_REST_Response {
		if ( is_array( $result ) ) {
			return new WP_REST_Response( $result, 200 );
		}
		return new WP_REST_Response(
			array(
				'code'  => $result->get_error_code(),
				'error' => $result->get_error_message(),
			),
			self::search_operation_error_status( $result )
		);
	}

	/** Keep ability, operation-status, and cancellation error identity aligned. */
	private static function search_operation_error_status( WP_Error $error ): int {
		$data = $error->get_error_data();
		if ( is_array( $data ) && isset( $data['status'] ) && is_numeric( $data['status'] ) ) {
			$status = (int) $data['status'];
			if ( 400 <= $status && 599 >= $status ) {
				return $status;
			}
		}
		return match ( $error->get_error_code() ) {
			'intelligence_search_continuation_invalid' => 400,
			'intelligence_remote_operation_forbidden', 'intelligence_search_continuation_forbidden' => 403,
			'intelligence_remote_operation_unavailable', 'intelligence_search_continuation_unavailable' => 503,
			'intelligence_search_continuation_expired' => 410,
			default => 404,
		};
	}

	public static function handle_config_get( WP_REST_Request $request ): WP_REST_Response {
		$agent_slug = (string) ( $request->get_param( 'agent_slug' ) ?? '' );
		if ( ! Intelligence_Config::can_access_agent_slug( $agent_slug ) ) {
			return new WP_REST_Response( array( 'error' => 'You are not allowed to use this agent.' ), 403 );
		}

		return new WP_REST_Response( Intelligence_Config_Redaction::redact( Intelligence_Config::get( $agent_slug ) ) );
	}

	public static function handle_config_put( WP_REST_Request $request ): WP_REST_Response {
		$params = $request->get_json_params();

		if ( empty( $params ) ) {
			return new WP_REST_Response(
				array( 'error' => 'Request body must be a JSON object.' ),
				400
			);
		}

		$result = Intelligence_UpdateConfigAbility::execute( $params );

		$status = ! empty( $result['success'] ) ? 200 : 400;
		return new WP_REST_Response( $result, $status );
	}

	public static function handle_read( WP_REST_Request $request ): WP_REST_Response {
		$result = Intelligence_ReadAbility::execute( self::get_input( $request ) );
		$status = ! empty( $result['success'] ) ? 200 : 400;
		return new WP_REST_Response( $result, $status );
	}

	public static function handle_provision( WP_REST_Request $request ): WP_REST_Response {
		$result = Intelligence_AgentProvisionAbility::execute( self::get_input( $request ) );

		$status = ! empty( $result['success'] ) ? 200 : 400;
		return new WP_REST_Response( $result, $status );
	}

	// -- Helpers -------------------------------------------------------------

	private static function get_input( WP_REST_Request $request ): array {
		$params = $request->get_json_params();
		return $params;
	}

	private static function get_search_input( WP_REST_Request $request ): array {
		if ( WP_REST_Server::CREATABLE === $request->get_method() ) {
			return self::get_input( $request );
		}

		$input = array(
			'query' => (string) $request->get_param( 'q' ),
		);

		foreach ( array( 'limit', 'per_source', 'agent_slug', 'server', 'after', 'before', 'since', 'until', 'timeframe', 'idempotency_key', 'continuation', 'wait' ) as $key ) {
			$value = $request->get_param( $key );
			if ( null !== $value && '' !== $value ) {
				$input[ $key ] = $value;
			}
		}

		foreach ( array( 'must', 'exclude' ) as $key ) {
			$value = $request->get_param( $key );
			if ( is_string( $value ) && '' !== trim( $value ) ) {
				$input[ $key ] = array_values( array_filter( array_map( 'trim', explode( ',', $value ) ) ) );
			} elseif ( is_array( $value ) ) {
				$input[ $key ] = array_values( array_map( 'strval', $value ) );
			}
		}

		foreach ( array( 'exclude_bots', 'demote_bots', 'debug_plan' ) as $key ) {
			$value = $request->get_param( $key );
			if ( null !== $value && '' !== $value ) {
				$input[ $key ] = filter_var( $value, FILTER_VALIDATE_BOOLEAN );
			}
		}

		$sources = $request->get_param( 'sources' );
		if ( is_string( $sources ) && '' !== trim( $sources ) ) {
			$input['sources'] = array_values( array_filter( array_map( 'trim', explode( ',', $sources ) ) ) );
		} elseif ( is_array( $sources ) ) {
			$input['sources'] = array_values( array_map( 'strval', $sources ) );
		}

		return $input;
	}

	/**
	 * Build REST args from the live UpdateConfigAbility allow-list.
	 *
	 * Deliberately iterates `allowed_string_keys()` / `allowed_object_keys()` /
	 * `allowed_array_keys()` at route-registration time instead of hardcoding
	 * a duplicate list. This keeps the REST schema in sync with whatever
	 * modules have registered via `intelligence_config_string_keys` (and
	 * friends) — the same live allow-list that the ability validates against
	 * at runtime.
	 *
	 * See: drift-prevention comment on
	 * `Intelligence_UpdateConfigAbility::allowed_string_keys()`.
	 *
	 * @return array REST args schema.
	 */
	private static function config_put_args(): array {
		$args = array();

		foreach ( Intelligence_UpdateConfigAbility::allowed_string_keys() as $key ) {
			$args[ $key ] = array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			);
		}

		foreach ( Intelligence_UpdateConfigAbility::allowed_object_keys() as $key ) {
			// Object values (e.g. `context_servers`) are sanitized recursively
			// by the ability; no per-field sanitize_callback here.
			$args[ $key ] = array( 'type' => 'object' );
		}

		foreach ( Intelligence_UpdateConfigAbility::allowed_array_keys() as $key ) {
			// Subscriptions schema — currently the only array key, but kept
			// generic so additional array-typed keys inherit reasonable
			// validation. The ability re-validates per-item structure at
			// runtime in either case.
			$args[ $key ] = array(
				'type'  => 'array',
				'items' => array(
					'type'       => 'object',
					'properties' => array(
						'provider' => array( 'type' => 'string' ),
						'type'     => array( 'type' => 'string' ),
						'target'   => array( 'type' => 'string' ),
					),
				),
			);
		}

		// Always allow `agent_slug` so callers can target a specific agent
		// without knowing about the allow-list machinery.
		$args['agent_slug'] = array(
			'type'              => 'string',
			'sanitize_callback' => 'sanitize_text_field',
		);

		return $args;
	}

	private static function search_args(): array {
		return array(
			'q'               => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'sources'         => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'limit'           => array(
				'type'              => 'integer',
				'default'           => 20,
				'sanitize_callback' => 'absint',
			),
			'per_source'      => array(
				'type'              => 'integer',
				'default'           => 10,
				'sanitize_callback' => 'absint',
			),
			'agent_slug'      => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'server'          => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'after'           => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'before'          => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'since'           => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'until'           => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'timeframe'       => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'idempotency_key' => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'continuation'    => array(
				'type'      => 'string',
				'minLength' => 43,
				'maxLength' => 43,
				'pattern'   => '^[A-Za-z0-9_-]{43}$',
			),
			'wait'            => array(
				'type'    => 'integer',
				'default' => 5,
				'minimum' => 0,
				'maximum' => 20,
			),
			'must'            => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'exclude'         => array(
				'type'              => 'string',
				'sanitize_callback' => 'sanitize_text_field',
			),
			'exclude_bots'    => array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
			'demote_bots'     => array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
			'debug_plan'      => array(
				'type'              => 'boolean',
				'sanitize_callback' => 'rest_sanitize_boolean',
			),
		);
	}

	private static function search_operation_status_args(): array {
		return array(
			'wait' => array(
				'type'    => 'integer',
				'default' => 0,
				'minimum' => 0,
				'maximum' => 20,
			),
		);
	}
}
