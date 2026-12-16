<?php
/**
 * Intelligence REST Sources Controller
 *
 * REST endpoints for Intelligence source discovery and subscription
 * management under /intelligence/v1/sources.
 *
 * GET    /intelligence/v1/sources              — list subscriptions
 * GET    /intelligence/v1/sources/inventory    — list all search/read lanes
 * POST   /intelligence/v1/sources              — add subscription
 * DELETE /intelligence/v1/sources/(?P<id>[\d]+) — remove subscription by index
 *
 * @package Intelligence\Api
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-intelligence-rest-response-helper.php';

class Intelligence_Rest_Sources_Controller {

	private const NAMESPACE = 'intelligence/v1';

	/**
	 * Register sources REST routes.
	 */
	public static function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/sources',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( self::class, 'list_sources' ),
					'permission_callback' => array( self::class, 'can_read' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( self::class, 'add_source' ),
					'permission_callback' => array( self::class, 'can_manage' ),
					'args'                => array(
						'provider' => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
							'description'       => 'Provider slug (e.g. slack, github, linear).',
						),
						'type'     => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
							'description'       => 'Subscription type (e.g. channel, user, keyword, repo).',
						),
						'target'   => array(
							'type'              => 'string',
							'required'          => true,
							'sanitize_callback' => 'sanitize_text_field',
							'description'       => 'Target identifier (e.g. team-updates, WordPress/gutenberg).',
						),
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/sources/inventory',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'source_inventory' ),
				'permission_callback' => array( self::class, 'can_read' ),
				'args'                => array(
					'agent'    => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
						'description'       => 'Agent slug. Auto-resolved if omitted.',
					),
					'server'   => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
						'description'       => 'Optional context server key.',
					),
					'provider' => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
						'description'       => 'Optional provider/source slug filter.',
					),
					'kind'     => array(
						'type'              => 'string',
						'required'          => false,
						'sanitize_callback' => 'sanitize_text_field',
						'description'       => 'Optional comma-separated kind filter: local, subscription, mcp-provider, ability.',
					),
					'no_tools' => array(
						'type'        => 'boolean',
						'required'    => false,
						'description' => 'Skip loading provider tools for faster availability-only inventory.',
					),
				),
			)
		);

		// Delete by index (position in the subscriptions array).
		register_rest_route(
			self::NAMESPACE,
			'/sources/(?P<id>[\d]+)',
			array(
				'methods'             => WP_REST_Server::DELETABLE,
				'callback'            => array( self::class, 'remove_source' ),
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);
	}

	// -- Permission callbacks ------------------------------------------------

	public static function can_read(): bool {
		return Intelligence_Capabilities::can_read();
	}

	public static function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	// -- Handlers ------------------------------------------------------------

	/**
	 * List all data source subscriptions.
	 */
	public static function list_sources( WP_REST_Request $request ): WP_REST_Response {
		unset( $request );
		$subscriptions = Intelligence_Sources::configured_subscriptions();

		// Add index as a virtual "id" for deletion reference.
		$result = array();
		foreach ( $subscriptions as $index => $sub ) {
			$sub['id'] = $index;
			$result[]  = $sub;
		}

		return new WP_REST_Response( $result );
	}

	/**
	 * List every available search/read lane: local, subscriptions, abilities,
	 * and MCP-backed providers.
	 */
	public static function source_inventory( WP_REST_Request $request ): WP_REST_Response {
		$agent_slug = (string) $request->get_param( 'agent' );
		if ( ! Intelligence_Config::can_access_agent_slug( $agent_slug ) ) {
			return Intelligence_Rest_Response_Helper::error( 'You are not allowed to use this agent.', 403 );
		}

		$result = Intelligence_Source_Inventory::get(
			$agent_slug,
			array(
				'server'      => (string) $request->get_param( 'server' ),
				'provider'    => (string) $request->get_param( 'provider' ),
				'kind'        => (string) $request->get_param( 'kind' ),
				'check_tools' => ! (bool) $request->get_param( 'no_tools' ),
			)
		);

		return new WP_REST_Response( $result );
	}

	/**
	 * Add a new subscription.
	 */
	public static function add_source( WP_REST_Request $request ): WP_REST_Response {
		$provider = $request->get_param( 'provider' );
		$type     = $request->get_param( 'type' );
		$target   = $request->get_param( 'target' );

		if ( null === Intelligence_Config_Values::subscription( compact( 'provider', 'type', 'target' ) ) ) {
			return Intelligence_Rest_Response_Helper::error( 'Invalid subscription: provider and type must be slugs, target a plain identifier.', 400 );
		}

		$added = Intelligence_Sources::add_subscription( $provider, $type, $target );

		if ( ! $added ) {
			return Intelligence_Rest_Response_Helper::error( 'Subscription already exists.', 409 );
		}

		return new WP_REST_Response(
			array(
				'message'  => "Added {$provider} {$type}: {$target}",
				'provider' => $provider,
				'type'     => $type,
				'target'   => $target,
			),
			201
		);
	}

	/**
	 * Remove a subscription by index.
	 *
	 * The "id" is the 0-based index in the subscriptions array, as returned
	 * by the list endpoint. Since subscriptions don't have persistent IDs
	 * (they're stored as a flat array in config), index-based deletion is
	 * the pragmatic approach. The client should re-fetch after deletion.
	 */
	public static function remove_source( WP_REST_Request $request ): WP_REST_Response {
		$index         = (int) $request->get_param( 'id' );
		$subscriptions = Intelligence_Sources::configured_subscriptions();

		if ( ! isset( $subscriptions[ $index ] ) ) {
			return Intelligence_Rest_Response_Helper::error( "Subscription at index {$index} not found.", 404 );
		}

		$sub     = $subscriptions[ $index ];
		$removed = Intelligence_Sources::remove_subscription(
			$sub['provider'],
			$sub['type'],
			$sub['target']
		);

		if ( ! $removed ) {
			return Intelligence_Rest_Response_Helper::error( 'Failed to remove subscription.', 500 );
		}

		return new WP_REST_Response( array(
			'message' => "Removed {$sub['provider']} {$sub['type']}: {$sub['target']}",
		) );
	}
}
