<?php
/**
 * Shared CLI result encoding and progress output.
 *
 * @package Intelligence\Cli
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_CLI_Output {

	/**
	 * Encode a CLI result with readable formatting and URLs.
	 *
	 * @param mixed $value Result to encode.
	 * @return string|false Encoded JSON, or false on failure.
	 */
	public static function encode_json( $value ) {
		return wp_json_encode( $value, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );
	}

	/**
	 * Emit progress without contaminating stdout's result stream.
	 *
	 * @param string $message Progress message.
	 */
	public static function progress( string $message ): void {
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_fwrite -- CLI stream output is not a filesystem operation.
		fwrite( STDERR, $message . PHP_EOL );
	}
}
