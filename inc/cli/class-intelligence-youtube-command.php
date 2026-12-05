<?php
/**
 * Intelligence — WP-CLI YouTube Command
 *
 * CLI surface for the intelligence/youtube ability. Search and catalog
 * YouTube videos via the YouTube Data API v3.
 *
 * @package Intelligence\Cli
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_YouTube_Command {

	/**
	 * Search YouTube for videos.
	 *
	 * ## OPTIONS
	 *
	 * <query>
	 * : Search query (e.g. "WordCamp keynote").
	 *
	 * [--max=<number>]
	 * : Maximum results to return. Default: 25. Max: 50.
	 *
	 * [--order=<order>]
	 * : Sort order.
	 * ---
	 * default: relevance
	 * options:
	 *   - relevance
	 *   - date
	 *   - rating
	 *   - viewCount
	 *   - title
	 * ---
	 *
	 * [--after=<date>]
	 * : Only return videos published after this date (RFC 3339, e.g. 2020-01-01T00:00:00Z).
	 *
	 * [--before=<date>]
	 * : Only return videos published before this date (RFC 3339).
	 *
	 * [--page=<token>]
	 * : Pagination token from a previous response.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence youtube search "WordCamp keynote"
	 *     wp intelligence youtube search "State of the Word" --order=date --max=10
	 *     wp intelligence youtube search "WordPress" --after=2024-01-01T00:00:00Z
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function search( $args, $assoc_args ) {
		$format = $assoc_args['format'] ?? 'text';

		$input = array(
			'action' => 'search',
			'query'  => $args[0],
		);

		if ( isset( $assoc_args['max'] ) ) {
			$input['max_results'] = (int) $assoc_args['max'];
		}

		if ( isset( $assoc_args['order'] ) ) {
			$input['order'] = $assoc_args['order'];
		}

		if ( isset( $assoc_args['after'] ) ) {
			$input['published_after'] = $assoc_args['after'];
		}

		if ( isset( $assoc_args['before'] ) ) {
			$input['published_before'] = $assoc_args['before'];
		}

		if ( isset( $assoc_args['page'] ) ) {
			$input['page_token'] = $assoc_args['page'];
		}

		$result = Intelligence_YouTubeAbility::execute( $input );

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( ! $result['success'] ) {
			WP_CLI::error( $result['message'] );
			return;
		}

		self::render_video_list( $result, "Search: \"{$result['query']}\"" );
	}

	/**
	 * List videos from a YouTube channel.
	 *
	 * ## OPTIONS
	 *
	 * <channel_id>
	 * : YouTube channel ID (starts with UC...).
	 *
	 * [--max=<number>]
	 * : Maximum results to return. Default: 25. Max: 50.
	 *
	 * [--order=<order>]
	 * : Sort order.
	 * ---
	 * default: date
	 * options:
	 *   - date
	 *   - relevance
	 *   - rating
	 *   - viewCount
	 *   - title
	 * ---
	 *
	 * [--after=<date>]
	 * : Only return videos published after this date (RFC 3339).
	 *
	 * [--before=<date>]
	 * : Only return videos published before this date (RFC 3339).
	 *
	 * [--page=<token>]
	 * : Pagination token from a previous response.
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence youtube channel UCrJjEq_RDc07k4fus2ILXxQ
	 *     wp intelligence youtube channel UCrJjEq_RDc07k4fus2ILXxQ --max=50 --order=date
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function channel( $args, $assoc_args ) {
		$format = $assoc_args['format'] ?? 'text';

		$input = array(
			'action'     => 'channel',
			'channel_id' => $args[0],
		);

		if ( isset( $assoc_args['max'] ) ) {
			$input['max_results'] = (int) $assoc_args['max'];
		}

		if ( isset( $assoc_args['order'] ) ) {
			$input['order'] = $assoc_args['order'];
		}

		if ( isset( $assoc_args['after'] ) ) {
			$input['published_after'] = $assoc_args['after'];
		}

		if ( isset( $assoc_args['before'] ) ) {
			$input['published_before'] = $assoc_args['before'];
		}

		if ( isset( $assoc_args['page'] ) ) {
			$input['page_token'] = $assoc_args['page'];
		}

		$result = Intelligence_YouTubeAbility::execute( $input );

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( ! $result['success'] ) {
			WP_CLI::error( $result['message'] );
			return;
		}

		$header = $result['channel_title']
			? "Channel: {$result['channel_title']} ({$result['channel_id']})"
			: "Channel: {$result['channel_id']}";

		self::render_video_list( $result, $header );
	}

	/**
	 * Get detailed information about a YouTube video.
	 *
	 * ## OPTIONS
	 *
	 * <video_id>
	 * : YouTube video ID (the 11-character ID from the URL).
	 *
	 * [--format=<format>]
	 * : Output format.
	 * ---
	 * default: text
	 * options:
	 *   - text
	 *   - json
	 * ---
	 *
	 * ## EXAMPLES
	 *
	 *     wp intelligence youtube video <video_id>
	 *     wp intelligence youtube video <video_id> --format=json
	 *
	 * @param array $args       Positional arguments.
	 * @param array $assoc_args Named arguments.
	 */
	public function video( $args, $assoc_args ) {
		$format = $assoc_args['format'] ?? 'text';

		$result = Intelligence_YouTubeAbility::execute( array(
			'action'   => 'video',
			'video_id' => $args[0],
		) );

		if ( 'json' === $format ) {
			WP_CLI::log( (string) wp_json_encode( $result, JSON_PRETTY_PRINT ) );
			return;
		}

		if ( ! $result['success'] ) {
			WP_CLI::error( $result['message'] );
			return;
		}

		$v = $result['video'];

		WP_CLI::log( '' );
		WP_CLI::log( "  # {$v['title']}" );
		WP_CLI::log( '  ' . str_repeat( '─', 60 ) );
		WP_CLI::log( "  URL:       {$v['url']}" );
		WP_CLI::log( "  Channel:   {$v['channel_title']} ({$v['channel_id']})" );
		WP_CLI::log( "  Published: {$v['published_at']}" );
		WP_CLI::log( "  Duration:  {$v['duration']}" );
		WP_CLI::log( '  Views:     ' . number_format( $v['view_count'] ) );
		WP_CLI::log( '  Likes:     ' . number_format( $v['like_count'] ) );
		WP_CLI::log( '  Comments:  ' . number_format( $v['comment_count'] ) );
		WP_CLI::log( '  Captions:  ' . ( $v['has_captions'] ? 'Yes' : 'No' ) );
		WP_CLI::log( "  Quality:   {$v['definition']}" );

		if ( ! empty( $v['tags'] ) ) {
			$tags = implode( ', ', array_slice( $v['tags'], 0, 15 ) );
			if ( count( $v['tags'] ) > 15 ) {
				$tags .= ', ...';
			}
			WP_CLI::log( "  Tags:      {$tags}" );
		}

		if ( ! empty( $v['description'] ) ) {
			WP_CLI::log( '' );
			WP_CLI::log( '  Description:' );
			// Indent description lines and cap at 20 lines for terminal readability.
			$lines     = explode( "\n", $v['description'] );
			$max_lines = 20;
			foreach ( array_slice( $lines, 0, $max_lines ) as $line ) {
				WP_CLI::log( "  {$line}" );
			}
			if ( count( $lines ) > $max_lines ) {
				WP_CLI::log( '  ... (' . ( count( $lines ) - $max_lines ) . ' more lines)' );
			}
		}

		WP_CLI::log( '' );
	}

	// ------------------------------------------------------------------
	// Render helpers
	// ------------------------------------------------------------------

	/**
	 * Render a list of videos in text format.
	 *
	 * @param array  $result API result with 'videos', 'count', 'total_results', pagination tokens.
	 * @param string $header Header line to display.
	 */
	private static function render_video_list( array $result, string $header ): void {
		WP_CLI::log( '' );
		WP_CLI::log( "  {$header}" );
		WP_CLI::log( "  Showing {$result['count']} of ~{$result['total_results']} results" );
		WP_CLI::log( '  ' . str_repeat( '─', 60 ) );

		foreach ( $result['videos'] as $i => $video ) {
			$num  = $i + 1;
			$date = substr( $video['published_at'], 0, 10 );

			WP_CLI::log( '' );
			WP_CLI::log( "  {$num}. {$video['title']}" );
			WP_CLI::log( "     {$video['url']}" );
			WP_CLI::log( "     {$video['channel_title']}  •  {$date}" );
		}

		if ( ! empty( $result['next_page_token'] ) ) {
			WP_CLI::log( '' );
			WP_CLI::log( "  → Next page: --page={$result['next_page_token']}" );
		}

		WP_CLI::log( '' );
	}
}
