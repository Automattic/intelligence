<?php
/** Provider diagnostics shim for the isolated WP-CLI command-dispatch fixture. */

class Intelligence_Provider_Diagnostics {
	public static function from_search_response( array $response ): array {
		unset( $response );
		return array();
	}

	public static function attach( array $response, array $diagnostics ): array {
		unset( $diagnostics );
		return $response;
	}
}
