<?php
/**
 * Shared REST response helpers.
 *
 * @package Intelligence\Api
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Rest_Response_Helper {

	/**
	 * Build a standard REST error envelope.
	 *
	 * @param string $message Error message.
	 * @param int    $status  HTTP status code.
	 * @param array  $extra   Extra payload fields.
	 * @return WP_REST_Response
	 */
	public static function error( string $message, int $status = 400, array $extra = array() ): WP_REST_Response {
		return new WP_REST_Response(
			array_merge(
				array( 'error' => $message ),
				$extra
			),
			$status
		);
	}
}
