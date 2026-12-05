<?php
/**
 * WordPress option stubs for standalone path-lock tests.
 *
 * @package Intelligence\Tests
 */

function add_option( string $key, $value = '', string $_deprecated = '', bool $_autoload = false ): bool {
	if ( isset( $GLOBALS['__gwp_options'][ $key ] ) ) {
		return false;
	}
	$GLOBALS['__gwp_options'][ $key ] = $value;
	return true;
}

function get_option( string $key, $default = false ) {
	return $GLOBALS['__gwp_options'][ $key ] ?? $default;
}

function delete_option( string $key ): bool {
	unset( $GLOBALS['__gwp_options'][ $key ] );
	return true;
}
