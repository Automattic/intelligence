<?php
/**
 * Intelligence REST YouTube Controller
 *
 * Unified REST endpoints for YouTube video catalog under /intelligence/v1/youtube.
 * Delegates all business logic to Intelligence_YouTubeAbility::execute().
 *
 * GET  /intelligence/v1/youtube/search?q=       — search videos by query
 * GET  /intelligence/v1/youtube/channel/{id}     — list videos from a channel
 * GET  /intelligence/v1/youtube/video/{id}       — get video details
 *
 * All read-only endpoints — YouTube is a data source, not a publish target.
 *
 * @package Intelligence\Api
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-intelligence-rest-response-helper.php';

class Intelligence_Rest_YouTube_Controller {

	private const NAMESPACE = 'intelligence/v1';

	/**
	 * Register YouTube REST routes.
	 */
	public static function register_routes(): void {
		// Search videos.
		register_rest_route(
			self::NAMESPACE,
			'/youtube/search',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'search_videos' ),
				'permission_callback' => array( self::class, 'can_read' ),
				'args'                => array(
					'q'           => array(
						'type'              => 'string',
						'required'          => true,
						'description'       => 'Search query.',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'max_results' => array(
						'type'              => 'integer',
						'default'           => 25,
						'sanitize_callback' => 'absint',
					),
					'order'       => array(
						'type'              => 'string',
						'default'           => 'relevance',
						'enum'              => array( 'relevance', 'date', 'rating', 'viewCount', 'title' ),
						'sanitize_callback' => 'sanitize_text_field',
					),
					'after'       => array(
						'type'              => 'string',
						'description'       => 'Only videos published after this date (RFC 3339).',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'before'      => array(
						'type'              => 'string',
						'description'       => 'Only videos published before this date (RFC 3339).',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'page_token'  => array(
						'type'              => 'string',
						'description'       => 'Pagination token from a previous response.',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		// List channel videos.
		register_rest_route(
			self::NAMESPACE,
			'/youtube/channel/(?P<channel_id>[a-zA-Z0-9_-]+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'channel_videos' ),
				'permission_callback' => array( self::class, 'can_read' ),
				'args'                => array(
					'max_results' => array(
						'type'              => 'integer',
						'default'           => 25,
						'sanitize_callback' => 'absint',
					),
					'order'       => array(
						'type'              => 'string',
						'default'           => 'date',
						'enum'              => array( 'date', 'relevance', 'rating', 'viewCount', 'title' ),
						'sanitize_callback' => 'sanitize_text_field',
					),
					'after'       => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'before'      => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
					'page_token'  => array(
						'type'              => 'string',
						'sanitize_callback' => 'sanitize_text_field',
					),
				),
			)
		);

		// Single video details.
		register_rest_route(
			self::NAMESPACE,
			'/youtube/video/(?P<video_id>[a-zA-Z0-9_-]+)',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( self::class, 'get_video' ),
				'permission_callback' => array( self::class, 'can_read' ),
			)
		);
	}

	// -- Permission callbacks ------------------------------------------------

	public static function can_read(): bool {
		return Intelligence_Capabilities::can_read();
	}

	// -- Handlers ------------------------------------------------------------

	/**
	 * Search YouTube for videos.
	 */
	public static function search_videos( WP_REST_Request $request ): WP_REST_Response {
		$input = array(
			'action'      => 'search',
			'query'       => $request->get_param( 'q' ),
			'max_results' => (int) $request->get_param( 'max_results' ),
			'order'       => $request->get_param( 'order' ),
		);

		if ( ! empty( $request->get_param( 'after' ) ) ) {
			$input['published_after'] = $request->get_param( 'after' );
		}
		if ( ! empty( $request->get_param( 'before' ) ) ) {
			$input['published_before'] = $request->get_param( 'before' );
		}
		if ( ! empty( $request->get_param( 'page_token' ) ) ) {
			$input['page_token'] = $request->get_param( 'page_token' );
		}

		$result = Intelligence_YouTubeAbility::execute( $input );

		if ( empty( $result['success'] ) ) {
			return Intelligence_Rest_Response_Helper::error( (string) $result['message'], 400 );
		}

		$response = new WP_REST_Response( $result['videos'] );
		$response->header( 'X-YouTube-Total', $result['total_results'] ?? 0 );

		if ( ! empty( $result['next_page_token'] ) ) {
			$response->header( 'X-YouTube-NextPage', $result['next_page_token'] );
		}
		if ( ! empty( $result['prev_page_token'] ) ) {
			$response->header( 'X-YouTube-PrevPage', $result['prev_page_token'] );
		}

		return $response;
	}

	/**
	 * List videos from a YouTube channel.
	 */
	public static function channel_videos( WP_REST_Request $request ): WP_REST_Response {
		$input = array(
			'action'      => 'channel',
			'channel_id'  => $request->get_param( 'channel_id' ),
			'max_results' => (int) $request->get_param( 'max_results' ),
			'order'       => $request->get_param( 'order' ),
		);

		if ( ! empty( $request->get_param( 'after' ) ) ) {
			$input['published_after'] = $request->get_param( 'after' );
		}
		if ( ! empty( $request->get_param( 'before' ) ) ) {
			$input['published_before'] = $request->get_param( 'before' );
		}
		if ( ! empty( $request->get_param( 'page_token' ) ) ) {
			$input['page_token'] = $request->get_param( 'page_token' );
		}

		$result = Intelligence_YouTubeAbility::execute( $input );

		if ( empty( $result['success'] ) ) {
			return Intelligence_Rest_Response_Helper::error( (string) $result['message'], 400 );
		}

		$response = new WP_REST_Response( $result['videos'] );
		$response->header( 'X-YouTube-Total', $result['total_results'] ?? 0 );
		$response->header( 'X-YouTube-Channel', $result['channel_title'] ?? '' );

		if ( ! empty( $result['next_page_token'] ) ) {
			$response->header( 'X-YouTube-NextPage', $result['next_page_token'] );
		}

		return $response;
	}

	/**
	 * Get detailed information about a specific video.
	 */
	public static function get_video( WP_REST_Request $request ): WP_REST_Response {
		$result = Intelligence_YouTubeAbility::execute( array(
			'action'   => 'video',
			'video_id' => $request->get_param( 'video_id' ),
		) );

		if ( empty( $result['success'] ) ) {
			$status = str_contains( $result['message'] ?? '', 'No video found' ) ? 404 : 400;
			return Intelligence_Rest_Response_Helper::error( (string) $result['message'], $status );
		}

		return new WP_REST_Response( $result['video'] );
	}
}
