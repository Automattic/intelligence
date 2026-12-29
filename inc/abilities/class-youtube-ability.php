<?php
/**
 * YouTube Ability
 *
 * Search and catalog YouTube videos via the YouTube Data API v3.
 * Actions: search, channel, video.
 *
 * This is a data-gathering ability — it discovers and lists video URLs
 * and metadata. Transcription and wiki synthesis are separate concerns.
 *
 * Requires a YouTube Data API key from a Data Machine auth provider
 * registered under `youtube`. Set with:
 *   wp datamachine auth connect youtube --api-key=AIza...
 *
 * @package Intelligence\Abilities
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_YouTubeAbility {

	private static bool $registered = false;

	/**
	 * YouTube Data API v3 base URL.
	 */
	private const API_BASE = 'https://www.googleapis.com/youtube/v3';

	public function __construct() {
		if ( ! class_exists( 'WP_Ability' ) || self::$registered ) {
			return;
		}

		$this->register();
		self::$registered = true;
	}

	/**
	 * Resolve the YouTube auth provider from Data Machine's registry.
	 *
	 * Goes through `datamachine_auth_providers` so any test override or
	 * future provider swap (e.g. per-environment API keys) flows through
	 * the same code path admins and chat tools already use.
	 *
	 * @return object|null Provider instance, or null if DM/auth unavailable.
	 */
	private static function auth_provider() {
		$providers = apply_filters( 'datamachine_auth_providers', array() );
		$provider  = $providers['youtube'] ?? null;

		return is_object( $provider ) && method_exists( $provider, 'get_api_key' ) ? $provider : null;
	}

	private function register(): void {
		$register = function () {
			if ( class_exists( 'Intelligence_Ability_Invoker' ) ) {
				Intelligence_Ability_Invoker::register_internal_callback( 'intelligence/youtube', array( self::class, 'execute' ) );
			}

			require_once __DIR__ . '/class-intelligence-ability-registration.php';
			Intelligence_Ability_Registration::ability(
				'intelligence/youtube',
				array(
					'label'               => __( 'YouTube', 'intelligence' ),
					'description'         => __( 'Search and catalog YouTube videos. Actions: search (query videos), channel (list channel uploads), video (get video details).', 'intelligence' ),
					'category'            => 'intelligence-search',
					'input_schema'        => array(
						'type'       => 'object',
						'required'   => array( 'action' ),
						'properties' => array(
							'action'           => array(
								'type'        => 'string',
								'description' => 'Action to perform.',
								'enum'        => array( 'search', 'channel', 'video' ),
							),
							'query'            => array(
								'type'        => 'string',
								'description' => 'Search query (for search action).',
							),
							'channel_id'       => array(
								'type'        => 'string',
								'description' => 'YouTube channel ID (for channel action). Starts with UC...',
							),
							'video_id'         => array(
								'type'        => 'string',
								'description' => 'YouTube video ID (for video action). The 11-char ID from the URL.',
							),
							'max_results'      => array(
								'type'        => 'integer',
								'description' => 'Maximum number of results to return. Default: 25. Max: 50 per page.',
							),
							'page_token'       => array(
								'type'        => 'string',
								'description' => 'Pagination token from a previous response to fetch the next page.',
							),
							'order'            => array(
								'type'        => 'string',
								'description' => 'Sort order for search results. Default: relevance.',
								'enum'        => array( 'relevance', 'date', 'rating', 'viewCount', 'title' ),
							),
							'published_after'  => array(
								'type'        => 'string',
								'description' => 'Only return videos published after this date. RFC 3339 format (e.g. 2020-01-01T00:00:00Z).',
							),
							'published_before' => array(
								'type'        => 'string',
								'description' => 'Only return videos published before this date. RFC 3339 format.',
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success' => array( 'type' => 'boolean' ),
							'message' => array( 'type' => 'string' ),
						),
					),
					'execute_callback'    => array( self::class, 'execute' ),
					'permission_callback' => array( Intelligence_Capabilities::class, 'can_read' ),
					'meta'                => array(
						'show_in_rest' => true,
						'mcp'          => array( 'public' => true ),
						'annotations'  => array(
							'readonly'    => true,
							'destructive' => false,
							'idempotent'  => true,
						),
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
	 * Execute a YouTube action.
	 *
	 * @param array $input Input parameters.
	 * @return array Result with success, message, and action-specific data.
	 */
	public static function execute( array $input ): array {
		$action = $input['action'] ?? '';

		return match ( $action ) {
			'search'  => self::search( $input ),
			'channel' => self::channel( $input ),
			'video'   => self::video( $input ),
			default   => array(
				'success' => false,
				'message' => "Invalid action '{$action}'. Use: search, channel, video.",
			),
		};
	}

	// ------------------------------------------------------------------
	// Actions
	// ------------------------------------------------------------------

	/**
	 * Search YouTube for videos matching a query.
	 *
	 * @param array $input Must contain 'query'. Optional: 'max_results', 'order', 'page_token', 'published_after', 'published_before'.
	 * @return array
	 */
	private static function search( array $input ): array {
		$query = trim( $input['query'] ?? '' );
		if ( empty( $query ) ) {
			return array(
				'success' => false,
				'message' => 'Query is required for search.',
			);
		}

		$api_key = self::get_api_key();
		if ( is_wp_error( $api_key ) ) {
			return array(
				'success' => false,
				'message' => $api_key->get_error_message(),
			);
		}

		$max_results = min( (int) ( $input['max_results'] ?? 25 ), 50 );
		$order       = $input['order'] ?? 'relevance';

		$params = array(
			'part'       => 'snippet',
			'q'          => $query,
			'type'       => 'video',
			'maxResults' => $max_results,
			'order'      => $order,
			'key'        => $api_key,
		);

		if ( ! empty( $input['page_token'] ) ) {
			$params['pageToken'] = $input['page_token'];
		}

		// Accept canonical date names (`after` / `before`) alongside the
		// provider-style `published_after` / `published_before`. Lets the
		// federated-search dispatcher pass a single canonical window
		// without knowing about YouTube specifics.
		$after  = $input['published_after'] ?? $input['after'] ?? '';
		$before = $input['published_before'] ?? $input['before'] ?? '';

		if ( '' !== $after ) {
			$params['publishedAfter'] = self::format_rfc3339( (string) $after );
		}

		if ( '' !== $before ) {
			$params['publishedBefore'] = self::format_rfc3339( (string) $before );
		}

		$response = self::api_request( 'search', $params );

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'message' => $response->get_error_message(),
			);
		}

		$videos = array();
		foreach ( $response['items'] ?? array() as $item ) {
			$videos[] = self::format_search_result( $item );
		}

		return array(
			'success'         => true,
			'query'           => $query,
			'videos'          => $videos,
			'count'           => count( $videos ),
			'total_results'   => $response['pageInfo']['totalResults'] ?? 0,
			'next_page_token' => $response['nextPageToken'] ?? null,
			'prev_page_token' => $response['prevPageToken'] ?? null,
			'message'         => sprintf( 'Found %d video(s) for "%s".', count( $videos ), $query ),
		);
	}

	/**
	 * Normalize an arbitrary date string to the RFC 3339 format the
	 * YouTube Data API requires for publishedAfter/publishedBefore.
	 *
	 * Accepts ISO-8601, human dates, or numeric timestamps. Returns the
	 * original string unchanged on parse failure so we never silently
	 * drop a value the caller supplied on purpose.
	 *
	 * @param string $value Raw date input.
	 * @return string
	 */
	private static function format_rfc3339( string $value ): string {
		$value = trim( $value );
		if ( '' === $value ) {
			return '';
		}
		if ( is_numeric( $value ) ) {
			return gmdate( 'Y-m-d\TH:i:s\Z', (int) $value );
		}
		$ts = strtotime( $value );
		return false === $ts ? $value : gmdate( 'Y-m-d\TH:i:s\Z', $ts );
	}

	/**
	 * List videos from a YouTube channel.
	 *
	 * Uses search.list with channelId filter to get channel uploads.
	 *
	 * @param array $input Must contain 'channel_id'. Optional: 'max_results', 'page_token', 'order'.
	 * @return array
	 */
	private static function channel( array $input ): array {
		$channel_id = trim( $input['channel_id'] ?? '' );
		if ( empty( $channel_id ) ) {
			return array(
				'success' => false,
				'message' => 'channel_id is required. YouTube channel IDs start with UC...',
			);
		}

		$api_key = self::get_api_key();
		if ( is_wp_error( $api_key ) ) {
			return array(
				'success' => false,
				'message' => $api_key->get_error_message(),
			);
		}

		$max_results = min( (int) ( $input['max_results'] ?? 25 ), 50 );
		$order       = $input['order'] ?? 'date';

		$params = array(
			'part'       => 'snippet',
			'channelId'  => $channel_id,
			'type'       => 'video',
			'maxResults' => $max_results,
			'order'      => $order,
			'key'        => $api_key,
		);

		if ( ! empty( $input['page_token'] ) ) {
			$params['pageToken'] = $input['page_token'];
		}

		if ( ! empty( $input['published_after'] ) ) {
			$params['publishedAfter'] = $input['published_after'];
		}

		if ( ! empty( $input['published_before'] ) ) {
			$params['publishedBefore'] = $input['published_before'];
		}

		$response = self::api_request( 'search', $params );

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'message' => $response->get_error_message(),
			);
		}

		$videos = array();
		foreach ( $response['items'] ?? array() as $item ) {
			$videos[] = self::format_search_result( $item );
		}

		// Try to get channel title from the first result.
		$channel_title = '';
		if ( ! empty( $videos ) ) {
			$channel_title = $response['items'][0]['snippet']['channelTitle'] ?? '';
		}

		return array(
			'success'         => true,
			'channel_id'      => $channel_id,
			'channel_title'   => $channel_title,
			'videos'          => $videos,
			'count'           => count( $videos ),
			'total_results'   => $response['pageInfo']['totalResults'] ?? 0,
			'next_page_token' => $response['nextPageToken'] ?? null,
			'prev_page_token' => $response['prevPageToken'] ?? null,
			'message'         => sprintf(
				'Found %d video(s) from channel %s.',
				count( $videos ),
				$channel_title ? $channel_title : $channel_id
			),
		);
	}

	/**
	 * Get detailed information about a specific video.
	 *
	 * Uses videos.list to get full metadata including duration, view count,
	 * description, tags, and caption availability.
	 *
	 * @param array $input Must contain 'video_id'.
	 * @return array
	 */
	private static function video( array $input ): array {
		$video_id = trim( $input['video_id'] ?? '' );
		if ( empty( $video_id ) ) {
			return array(
				'success' => false,
				'message' => 'video_id is required. This is the 11-character ID from the YouTube URL.',
			);
		}

		$api_key = self::get_api_key();
		if ( is_wp_error( $api_key ) ) {
			return array(
				'success' => false,
				'message' => $api_key->get_error_message(),
			);
		}

		$params = array(
			'part' => 'snippet,contentDetails,statistics',
			'id'   => $video_id,
			'key'  => $api_key,
		);

		$response = self::api_request( 'videos', $params );

		if ( is_wp_error( $response ) ) {
			return array(
				'success' => false,
				'message' => $response->get_error_message(),
			);
		}

		if ( empty( $response['items'] ) ) {
			return array(
				'success' => false,
				'message' => "No video found with ID: {$video_id}",
			);
		}

		$item    = $response['items'][0];
		$snippet = $item['snippet'] ?? array();
		$details = $item['contentDetails'] ?? array();
		$stats   = $item['statistics'] ?? array();

		$video = array(
			'video_id'      => $video_id,
			'url'           => "https://www.youtube.com/watch?v={$video_id}",
			'title'         => $snippet['title'] ?? '',
			'description'   => $snippet['description'] ?? '',
			'channel_id'    => $snippet['channelId'] ?? '',
			'channel_title' => $snippet['channelTitle'] ?? '',
			'published_at'  => $snippet['publishedAt'] ?? '',
			'tags'          => $snippet['tags'] ?? array(),
			'duration'      => self::format_duration( $details['duration'] ?? '' ),
			'duration_raw'  => $details['duration'] ?? '',
			'has_captions'  => ( $details['caption'] ?? 'false' ) === 'true',
			'definition'    => $details['definition'] ?? '',
			'view_count'    => (int) ( $stats['viewCount'] ?? 0 ),
			'like_count'    => (int) ( $stats['likeCount'] ?? 0 ),
			'comment_count' => (int) ( $stats['commentCount'] ?? 0 ),
			'thumbnail'     => $snippet['thumbnails']['high']['url']
				?? $snippet['thumbnails']['medium']['url']
				?? $snippet['thumbnails']['default']['url']
				?? '',
		);

		return array(
			'success' => true,
			'video'   => $video,
			'message' => "Video: {$video['title']} ({$video['duration']})",
		);
	}

	// ------------------------------------------------------------------
	// API helpers
	// ------------------------------------------------------------------

	/**
	 * Make a request to the YouTube Data API v3.
	 *
	 * @param string $endpoint API endpoint (e.g. 'search', 'videos').
	 * @param array  $params   Query parameters.
	 * @return array|\WP_Error Decoded JSON response or WP_Error.
	 */
	private static function api_request( string $endpoint, array $params ): array|\WP_Error {
		$url = self::API_BASE . '/' . $endpoint . '?' . http_build_query( $params );

		$response = wp_remote_get( $url, array(
			'timeout' => 15,
			'headers' => array(
				'Accept' => 'application/json',
			),
		) );

		if ( is_wp_error( $response ) ) {
			return new \WP_Error(
				'youtube_api_error',
				'YouTube API request failed: ' . $response->get_error_message()
			);
		}

		$code = wp_remote_retrieve_response_code( $response );
		$body = wp_remote_retrieve_body( $response );
		$data = json_decode( $body, true );

		if ( 200 !== $code ) {
			$error_message = $data['error']['message'] ?? "HTTP {$code}";
			$error_reason  = $data['error']['errors'][0]['reason'] ?? 'unknown';

			return new \WP_Error(
				'youtube_api_error',
				sprintf( 'YouTube API error (%s): %s', $error_reason, $error_message )
			);
		}

		if ( null === $data ) {
			return new \WP_Error( 'youtube_api_error', 'Failed to decode YouTube API response.' );
		}

		return $data;
	}

	/**
	 * Get the YouTube Data API key from Data Machine's auth provider.
	 *
	 * @return string|\WP_Error API key or error.
	 */
	private static function get_api_key(): string|\WP_Error {
		$provider = self::auth_provider();

		if ( null === $provider ) {
			return new \WP_Error(
				'youtube_auth_unavailable',
				'YouTube auth provider is not registered. Ensure Data Machine is active and a plugin has registered the youtube auth provider.'
			);
		}

		$get_api_key = array( $provider, 'get_api_key' );
		if ( ! is_callable( $get_api_key ) ) {
			return new \WP_Error( 'youtube_auth_unavailable', 'YouTube auth provider cannot provide an API key.' );
		}

		$api_key = $get_api_key();

		if ( '' === $api_key ) {
			return new \WP_Error(
				'youtube_no_api_key',
				'YouTube Data API key not configured. Set it with: wp datamachine auth connect youtube --api-key=YOUR_KEY'
			);
		}

		return $api_key;
	}

	// ------------------------------------------------------------------
	// Formatters
	// ------------------------------------------------------------------

	/**
	 * Format a search result item into a consistent video structure.
	 *
	 * @param array $item YouTube search result item.
	 * @return array Formatted video data.
	 */
	private static function format_search_result( array $item ): array {
		$snippet  = $item['snippet'] ?? array();
		$video_id = $item['id']['videoId'] ?? '';

		return array(
			'video_id'      => $video_id,
			'url'           => $video_id ? "https://www.youtube.com/watch?v={$video_id}" : '',
			'title'         => $snippet['title'] ?? '',
			'description'   => $snippet['description'] ?? '',
			'channel_id'    => $snippet['channelId'] ?? '',
			'channel_title' => $snippet['channelTitle'] ?? '',
			'published_at'  => $snippet['publishedAt'] ?? '',
			'thumbnail'     => $snippet['thumbnails']['high']['url']
				?? $snippet['thumbnails']['medium']['url']
				?? $snippet['thumbnails']['default']['url']
				?? '',
		);
	}

	/**
	 * Convert ISO 8601 duration (PT1H23M45S) to human-readable format.
	 *
	 * @param string $iso_duration ISO 8601 duration string.
	 * @return string Human-readable duration (e.g. "1:23:45").
	 */
	private static function format_duration( string $iso_duration ): string {
		if ( empty( $iso_duration ) ) {
			return '';
		}

		preg_match( '/PT(?:(\d+)H)?(?:(\d+)M)?(?:(\d+)S)?/', $iso_duration, $matches );

		$hours   = (int) ( $matches[1] ?? 0 );
		$minutes = (int) ( $matches[2] ?? 0 );
		$seconds = (int) ( $matches[3] ?? 0 );

		if ( $hours > 0 ) {
			return sprintf( '%d:%02d:%02d', $hours, $minutes, $seconds );
		}

		return sprintf( '%d:%02d', $minutes, $seconds );
	}
}
