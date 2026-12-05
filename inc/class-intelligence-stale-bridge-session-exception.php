<?php
/**
 * Intelligence stale MCP bridge session exception.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

if ( ! class_exists( 'Intelligence_Stale_Bridge_Session_Exception', false ) ) {
	/**
	 * Signals that a long-lived MCP bridge needs to be restarted and retried.
	 */
	class Intelligence_Stale_Bridge_Session_Exception extends RuntimeException {}
}
