<?php
/**
 * Corpus REST controller.
 *
 * Read-only inspection endpoints for corpus configuration, status, and audit
 * surfaces. The controller is a routing shim; corpus semantics stay in the
 * corpus model and governance abilities.
 *
 * @package Intelligence\Api
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Rest_Corpus_Controller {

	private const NAMESPACE = 'intelligence/v1';

	public static function register_routes(): void {
		register_rest_route(
			self::NAMESPACE,
			'/corpora',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'list_corpora' ),
				'permission_callback' => array( self::class, 'can_read' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/corpora/(?P<slug>[a-zA-Z0-9_-]+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_corpus' ),
				'permission_callback' => array( self::class, 'can_read' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/corpora/status',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'status' ),
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/corpora/audit',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'audit' ),
				'permission_callback' => array( self::class, 'can_manage' ),
			)
		);
	}

	public static function can_read(): bool {
		return Intelligence_Capabilities::can_read();
	}

	public static function can_manage(): bool {
		return current_user_can( 'manage_options' );
	}

	public static function list_corpora( WP_REST_Request $request ): WP_REST_Response {
		$result = Intelligence_Corpus_List_Ability::execute(
			array(
				'agent_slug' => (string) ( $request->get_param( 'agent_slug' ) ?? '' ),
			)
		);

		return new WP_REST_Response( $result );
	}

	public static function get_corpus( WP_REST_Request $request ): WP_REST_Response {
		$result = Intelligence_Corpus_Get_Ability::execute(
			array(
				'slug'       => (string) ( $request->get_param( 'slug' ) ?? '' ),
				'agent_slug' => (string) ( $request->get_param( 'agent_slug' ) ?? '' ),
			)
		);

		return new WP_REST_Response( $result, ! empty( $result['success'] ) ? 200 : 404 );
	}

	public static function status( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response(
			Intelligence_CorpusStatusAbility::execute(
				array(
					'corpus'            => (string) $request->get_param( 'corpus' ),
					'include_documents' => (bool) $request->get_param( 'include_documents' ),
					'limit'             => (int) $request->get_param( 'limit' ),
				)
			)
		);
	}

	public static function audit( WP_REST_Request $request ): WP_REST_Response {
		return new WP_REST_Response(
			Intelligence_CorpusAuditAbility::execute(
				array(
					'corpus' => (string) $request->get_param( 'corpus' ),
					'type'   => (string) $request->get_param( 'type' ),
					'limit'  => (int) $request->get_param( 'limit' ),
				)
			)
		);
	}
}
