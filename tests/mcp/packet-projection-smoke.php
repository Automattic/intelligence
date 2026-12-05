<?php
/**
 * Smoke tests for the Intelligence MCP DataPacket prompt projector.
 *
 *   php tests/mcp/packet-projection-smoke.php
 *
 * Verifies that the Intelligence-side projector compacts MCP-origin
 * canonical DataPackets into smaller prompt-facing copies without
 * mutating the canonical packet itself, and that non-MCP packets pass
 * through untouched.
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

// Minimal WP filter shim (mirrors data-machine smoke-test pattern).
$intelligence_test_filters = array();

if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( string $hook, callable $callback, int $priority = 10, int $accepted_args = 1 ): void {
		global $intelligence_test_filters;
		$intelligence_test_filters[ $hook ][ $priority ][] = array(
			'callback'      => $callback,
			'accepted_args' => $accepted_args,
		);
	}
}

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook, $value, ...$args ) {
		global $intelligence_test_filters;
		if ( empty( $intelligence_test_filters[ $hook ] ) ) {
			return $value;
		}

		ksort( $intelligence_test_filters[ $hook ] );
		foreach ( $intelligence_test_filters[ $hook ] as $callbacks ) {
			foreach ( $callbacks as $filter ) {
				$accepted_args = max( 1, (int) $filter['accepted_args'] );
				$filter_args   = array_slice( array_merge( array( $value ), $args ), 0, $accepted_args );
				$value         = $filter['callback']( ...$filter_args );
			}
		}

		return $value;
	}
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $flags = 0 ) {
		return json_encode( $data, $flags );
	}
}

require_once __DIR__ . '/../../inc/handlers/class-intelligence-mcp-packet-projector.php';

\Intelligence\Handlers\Intelligence_MCP_Packet_Projector::register();

$failed = 0;
$total  = 0;

function assert_projection( string $name, bool $condition, string $detail = '' ): void {
	global $failed, $total;
	++$total;
	if ( $condition ) {
		echo "  [PASS] $name\n";
		return;
	}

	echo "  [FAIL] $name" . ( '' !== $detail ? " - $detail" : '' ) . "\n";
	++$failed;
}

echo "Intelligence MCP DataPacket prompt projection smoke\n";

/*
 * --------------------------------------------------------------------
 * Case 1: Wiki / WordPress.com style search result with `matching_content`
 * array containing <em>-highlighted snippets and a duplicate `mcp_raw_item`.
 * --------------------------------------------------------------------
 */
$acme_raw_item = array(
	'id'               => 12345,
	'title'            => 'WordPress.com plans',
	'url'              => 'https://wordpress.com/support/plans/',
	'date'             => '2025-04-01T12:00:00Z',
	'matching_content' => array(
		'WordPress.com offers <em>several plans</em> for users.',
		'<em>WordPress.com</em> Business plan unlocks plugins.',
	),
);
$acme_body     = wp_json_encode( $acme_raw_item );

$acme_canonical = array(
	'type'     => 'fetch',
	'data'     => array(
		'title' => 'WordPress.com plans',
		'body'  => $acme_body,
	),
	'metadata' => array(
		'source_type'     => 'mcp',
		'item_identifier' => 'mcp_example_acme_search_12345',
		'mcp_server'      => 'example',
		'mcp_provider'    => 'acme',
		'mcp_tool'        => 'search',
		'mcp_url'         => 'https://wordpress.com/support/plans/',
		'mcp_raw_item'    => $acme_raw_item,
	),
);
$canonical_before = $acme_canonical;

$projected = apply_filters(
	'datamachine_ai_project_data_packet',
	$acme_canonical,
	$acme_canonical,
	array( 'job_id' => 1 )
);

assert_projection( 'canonical mcp packet unchanged after projection', $canonical_before === $acme_canonical );
assert_projection( 'projected body removed when JSON decoded', ! array_key_exists( 'body', $projected['data'] ) );
assert_projection( 'projected matching_content is array', isset( $projected['data']['matching_content'] ) && is_array( $projected['data']['matching_content'] ) );
assert_projection(
	'em tags stripped from snippet entries',
	isset( $projected['data']['matching_content'][0] )
		&& false === stripos( $projected['data']['matching_content'][0], '<em>' )
		&& false === stripos( $projected['data']['matching_content'][0], '</em>' )
);
assert_projection(
	'em tags stripped from second snippet entry',
	isset( $projected['data']['matching_content'][1] )
		&& false === stripos( $projected['data']['matching_content'][1], '<em>' )
);
assert_projection( 'projected url promoted from decoded body', 'https://wordpress.com/support/plans/' === ( $projected['data']['url'] ?? '' ) );
assert_projection( 'projected date promoted from decoded body', '2025-04-01T12:00:00Z' === ( $projected['data']['date'] ?? '' ) );
assert_projection( 'mcp_raw_item stripped from projected metadata', ! array_key_exists( 'mcp_raw_item', $projected['metadata'] ) );
assert_projection( 'item_identifier preserved', 'mcp_example_acme_search_12345' === $projected['metadata']['item_identifier'] );
assert_projection( 'mcp_server provenance preserved', 'example' === $projected['metadata']['mcp_server'] );
assert_projection( 'mcp_provider provenance preserved', 'acme' === $projected['metadata']['mcp_provider'] );
assert_projection( 'mcp_tool provenance preserved', 'search' === $projected['metadata']['mcp_tool'] );
assert_projection( 'flat mcp_url provenance preserved', 'https://wordpress.com/support/plans/' === $projected['metadata']['mcp_url'] );
assert_projection( 'source_type preserved', 'mcp' === $projected['metadata']['source_type'] );

$canonical_bytes = strlen( wp_json_encode( $acme_canonical, JSON_UNESCAPED_UNICODE ) );
$projected_bytes = strlen( wp_json_encode( $projected, JSON_UNESCAPED_UNICODE ) );
assert_projection(
	'projected packet smaller than canonical packet',
	$projected_bytes < $canonical_bytes,
	"canonical=$canonical_bytes projected=$projected_bytes"
);

/*
 * --------------------------------------------------------------------
 * Case 2: Plain-text MCP body (no JSON). Body must be preserved as-is,
 * but the duplicate `mcp_raw_item` mirror must still be stripped.
 * --------------------------------------------------------------------
 */
$plain_canonical = array(
	'type'     => 'fetch',
	'data'     => array(
		'title' => 'Trac comment',
		'body'  => "This is a plain-text comment from Trac.\nNo JSON here.",
	),
	'metadata' => array(
		'source_type'     => 'mcp',
		'item_identifier' => 'mcp_wporg_trac_get-ticket_99999',
		'mcp_server'      => 'wporg',
		'mcp_provider'    => 'trac',
		'mcp_tool'        => 'get-ticket',
		'mcp_raw_item'    => array(
			'id'   => 99999,
			'body' => "This is a plain-text comment from Trac.\nNo JSON here.",
		),
	),
);
$plain_before = $plain_canonical;
$plain_projected = apply_filters( 'datamachine_ai_project_data_packet', $plain_canonical, $plain_canonical, array() );

assert_projection( 'plain canonical unchanged', $plain_before === $plain_canonical );
assert_projection( 'plain body preserved', "This is a plain-text comment from Trac.\nNo JSON here." === ( $plain_projected['data']['body'] ?? '' ) );
assert_projection( 'plain projection strips mcp_raw_item', ! array_key_exists( 'mcp_raw_item', $plain_projected['metadata'] ) );
assert_projection( 'plain projection keeps item_identifier', 'mcp_wporg_trac_get-ticket_99999' === $plain_projected['metadata']['item_identifier'] );

/*
 * --------------------------------------------------------------------
 * Case 3: Non-MCP packet must pass through untouched.
 * --------------------------------------------------------------------
 */
$non_mcp = array(
	'type'     => 'fetch',
	'data'     => array(
		'title' => 'RSS item',
		'body'  => '<rss>not mcp</rss>',
	),
	'metadata' => array(
		'source_type'  => 'rss',
		'mcp_raw_item' => array( 'should' => 'survive — not an mcp packet' ),
	),
);
$non_mcp_before    = $non_mcp;
$non_mcp_projected = apply_filters( 'datamachine_ai_project_data_packet', $non_mcp, $non_mcp, array() );

assert_projection( 'non-mcp canonical unchanged', $non_mcp_before === $non_mcp );
assert_projection( 'non-mcp projected unchanged', $non_mcp === $non_mcp_projected );
assert_projection(
	'non-mcp metadata not touched',
	isset( $non_mcp_projected['metadata']['mcp_raw_item']['should'] )
		&& 'survive — not an mcp packet' === $non_mcp_projected['metadata']['mcp_raw_item']['should']
);

/*
 * --------------------------------------------------------------------
 * Case 4: Single-object JSON body (Slack-ish message). Generic fields
 * promoted, raw body dropped, provenance retained.
 * --------------------------------------------------------------------
 */
$slack_raw = array(
	'channel'    => 'C123',
	'ts'         => '1700000000.000100',
	'user'       => 'U999',
	'text'       => 'Hello team — shipping the projector today.',
	'permalink'  => 'https://example.slack.com/archives/C123/p1700000000000100',
	'created_at' => '2024-11-14T20:00:00Z',
);
$slack_canonical = array(
	'type'     => 'fetch',
	'data'     => array(
		'title' => 'Slack message',
		'body'  => wp_json_encode( $slack_raw ),
	),
	'metadata' => array(
		'source_type'     => 'mcp',
		'item_identifier' => 'mcp_example_slack_messages_C123_1700000000.000100',
		'mcp_server'      => 'example',
		'mcp_provider'    => 'slack',
		'mcp_tool'        => 'messages',
		'mcp_raw_item'    => $slack_raw,
	),
);
$slack_projected = apply_filters( 'datamachine_ai_project_data_packet', $slack_canonical, $slack_canonical, array() );

assert_projection( 'slack body removed when JSON decoded', ! array_key_exists( 'body', $slack_projected['data'] ) );
assert_projection( 'slack text promoted', 'Hello team — shipping the projector today.' === ( $slack_projected['data']['text'] ?? '' ) );
assert_projection( 'slack permalink promoted', 'https://example.slack.com/archives/C123/p1700000000000100' === ( $slack_projected['data']['permalink'] ?? '' ) );
assert_projection( 'slack created_at promoted', '2024-11-14T20:00:00Z' === ( $slack_projected['data']['created_at'] ?? '' ) );
assert_projection( 'slack mcp_raw_item stripped', ! array_key_exists( 'mcp_raw_item', $slack_projected['metadata'] ) );

/*
 * --------------------------------------------------------------------
 * Case 5: Sequential JSON array body — list shape becomes matching_content.
 * --------------------------------------------------------------------
 */
$list_canonical = array(
	'type'     => 'fetch',
	'data'     => array(
		'title' => 'List of snippets',
		'body'  => wp_json_encode( array(
			'<em>first</em> match line',
			'second match line',
			'<em>third</em> match line',
		) ),
	),
	'metadata' => array(
		'source_type' => 'mcp',
		'mcp_server'  => 'wporg',
		'mcp_tool'    => 'search',
	),
);
$list_projected = apply_filters( 'datamachine_ai_project_data_packet', $list_canonical, $list_canonical, array() );

assert_projection( 'list body decoded into matching_content', isset( $list_projected['data']['matching_content'] ) && is_array( $list_projected['data']['matching_content'] ) );
assert_projection( 'list body removed', ! array_key_exists( 'body', $list_projected['data'] ) );
assert_projection( 'list snippets em-stripped', 'first match line' === ( $list_projected['data']['matching_content'][0] ?? '' ) );
assert_projection( 'list snippets without em untouched', 'second match line' === ( $list_projected['data']['matching_content'][1] ?? '' ) );
assert_projection( 'list snippets em-stripped on third', 'third match line' === ( $list_projected['data']['matching_content'][2] ?? '' ) );

/*
 * --------------------------------------------------------------------
 * Case 6: Malformed JSON body must NOT be dropped — projector falls back
 * conservatively and leaves body as-is.
 * --------------------------------------------------------------------
 */
$broken_canonical = array(
	'type'     => 'fetch',
	'data'     => array(
		'title' => 'Broken',
		'body'  => '{"id":1,"title":"unterminated',
	),
	'metadata' => array(
		'source_type' => 'mcp',
		'mcp_server'  => 'custom',
		'mcp_tool'    => 'broken',
	),
);
$broken_projected = apply_filters( 'datamachine_ai_project_data_packet', $broken_canonical, $broken_canonical, array() );
assert_projection( 'broken JSON body preserved verbatim', '{"id":1,"title":"unterminated' === ( $broken_projected['data']['body'] ?? '' ) );

echo "\n$total assertions, $failed failures\n";
if ( $failed > 0 ) {
	exit( 1 );
}
