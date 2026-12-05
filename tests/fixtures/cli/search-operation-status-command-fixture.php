<?php
/** Bootstrap an isolated WP-CLI command-dispatch fixture. */

require_once __DIR__ . '/search-operation-status-command-functions.php';
require_once __DIR__ . '/search-operation-status-command-wp-error.php';
require_once __DIR__ . '/search-operation-status-command-source-inventory.php';
require_once __DIR__ . '/search-operation-status-command-provider-diagnostics.php';
require_once __DIR__ . '/search-operation-status-command-search-ability.php';
require_once __DIR__ . '/search-operation-status-command-remote-workflow.php';

require_once dirname( __DIR__, 3 ) . '/inc/cli/class-intelligence-command.php';
require_once dirname( __DIR__, 3 ) . '/inc/cli/register.php';
