<?php
/**
 * Intelligence uninstall.
 *
 * Removes plugin-owned options, transients, tables, scheduled work, and the
 * Intelligence config on Data Machine agent records. Wiki posts are kept; see
 * Intelligence_Uninstaller for the rationale.
 *
 * @package Intelligence
 */

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/inc/class-intelligence-uninstaller.php';

Intelligence_Uninstaller::uninstall();
