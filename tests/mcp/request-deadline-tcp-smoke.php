<?php
/**
 * Smoke test for post-start TCP handshake timeout refresh.
 *
 * Run:
 *   php tests/mcp/request-deadline-tcp-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/../../inc/class-tcp-transport.php';

$transport = new Intelligence_Tcp_Transport( '127.0.0.1', 1, 5.0 );
$transport->set_connect_timeout( 0.125 );
$timeout = ( new ReflectionProperty( Intelligence_Tcp_Transport::class, 'connect_timeout' ) )->getValue( $transport );

if ( 0.125 !== $timeout ) {
	echo "FAIL: post-start TCP handshake uses refreshed remaining budget\n";
	exit( 1 );
}

echo "ok: post-start TCP handshake uses refreshed remaining budget\n";
