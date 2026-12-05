<?php
/**
 * Smoke tests for MCP fetch JSON error normalization.
 *
 *   php tests/mcp/fetch-error-normalization-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

if ( ! function_exists( 'wp_json_encode' ) ) {
	function wp_json_encode( $data, $flags = 0 ) {
		return json_encode( $data, $flags );
	}
}

final class MCP_Fetch_Normalization_Test_Shim {
	public function normalize( string $text, string $server_key = 'wporg', string $provider = 'trac', string $tool = 'get-ticket' ): array {
		$decoded = json_decode( $text, true );

		if ( null === $decoded ) {
			$error = $this->plain_text_error( $text );
			if ( null !== $error ) {
				return array( 'error' => $error );
			}

			return array( 'items' => array( $this->build_item( $tool, $text, $server_key, $provider, $tool ) ) );
		}

		if ( is_array( $decoded ) && isset( $decoded['result'] ) && is_array( $decoded['result'] ) ) {
			$decoded = $decoded['result'];
		}

		if ( is_array( $decoded ) && array_key_exists( 'error', $decoded ) ) {
			$error = $decoded['error'];
			if ( is_array( $error ) ) {
				$error = wp_json_encode( $error, JSON_UNESCAPED_SLASHES );
			}
			return array( 'error' => (string) $error );
		}

		if ( is_array( $decoded ) && array_values( $decoded ) === $decoded ) {
			return $this->normalize_item_list( $decoded, $server_key, $provider, $tool );
		}

		if ( is_array( $decoded ) ) {
			if ( $this->looks_like_single_item( $decoded ) ) {
				return array( 'items' => array( $this->build_item( $decoded['title'] ?? $decoded['summary'] ?? $tool, $text, $server_key, $provider, $tool, $decoded ) ) );
			}

			$list = $this->get_result_list_field( $decoded );
			if ( null !== $list ) {
				return $this->normalize_item_list( $list, $server_key, $provider, $tool );
			}

			return array( 'items' => array( $this->build_item( $decoded['title'] ?? $tool, $text, $server_key, $provider, $tool, $decoded ) ) );
		}

		return array( 'items' => array( $this->build_item( $tool, $text, $server_key, $provider, $tool ) ) );
	}

	private function build_item( string $title, string $content, string $server_key, string $provider, string $tool, array $raw = array() ): array {
		$metadata = array(
			'mcp_server'   => $server_key,
			'mcp_provider' => $provider,
			'mcp_tool'     => $tool,
		);

		foreach ( array( 'component', 'priority', 'severity', 'version', 'owner', 'reporter', 'created', 'modified', 'milestone', 'keywords', 'labels', 'user' ) as $field ) {
			if ( isset( $raw[ $field ] ) ) {
				$value                      = $raw[ $field ];
				$metadata[ "mcp_{$field}" ] = $this->metadata_value_to_string( $value );
			}
		}

		if ( ! empty( $raw ) ) {
			$metadata['mcp_raw_item'] = $this->bound_raw_item_metadata( $raw );
		}

		return array(
			'title'    => $title,
			'content'  => $content,
			'metadata' => $metadata,
		);
	}

	private function plain_text_error( string $text ): ?string {
		$trimmed = trim( $text );
		if ( preg_match( '/^(tool not found|provider not found|unknown tool|unknown provider|failed to load provider|error:)\b/i', $trimmed ) ) {
			return $trimmed;
		}

		return null;
	}

	private function metadata_value_to_string( $value ): string {
		if ( is_scalar( $value ) || null === $value ) {
			return (string) $value;
		}

		if ( is_array( $value ) ) {
			$parts = array();
			foreach ( $value as $item ) {
				if ( is_scalar( $item ) || null === $item ) {
					$parts[] = (string) $item;
					continue;
				}

				if ( is_array( $item ) ) {
					$label = $item['name'] ?? $item['login'] ?? $item['title'] ?? $item['id'] ?? null;
					if ( null !== $label && ! is_array( $label ) ) {
						$parts[] = (string) $label;
					}
				}
			}

			return implode( ', ', array_filter( $parts, static fn( $part ) => '' !== $part ) );
		}

		return '';
	}

	private function bound_raw_item_metadata( $value, int $depth = 0 ) {
		if ( $depth >= 4 ) {
			return is_scalar( $value ) || null === $value ? $value : '[truncated]';
		}

		if ( is_string( $value ) ) {
			return strlen( $value ) > 2000 ? substr( $value, 0, 1997 ) . '...' : $value;
		}

		if ( is_scalar( $value ) || null === $value ) {
			return $value;
		}

		if ( ! is_array( $value ) ) {
			return '[unsupported]';
		}

		$bounded = array();
		$count   = 0;
		foreach ( $value as $key => $item ) {
			if ( $count >= 50 ) {
				$bounded['__truncated'] = true;
				break;
			}

			$bounded[ $key ] = $this->bound_raw_item_metadata( $item, $depth + 1 );
			++$count;
		}

		return $bounded;
	}

	private function looks_like_single_item( array $item ): bool {
		foreach ( array( 'id', 'url', 'html_url', 'permalink', 'title', 'name', 'subject', 'headline', 'summary', 'description', 'body', 'content', 'text' ) as $field ) {
			if ( isset( $item[ $field ] ) && ! is_array( $item[ $field ] ) ) {
				return true;
			}
		}

		return false;
	}

	private function get_result_list_field( array $decoded ): ?array {
		foreach ( array( 'items', 'results', 'tickets', 'messages', 'posts', 'issues', 'pull_requests', 'data' ) as $field ) {
			$value = $decoded[ $field ] ?? null;
			if ( is_array( $value ) && array_values( $value ) === $value ) {
				return $value;
			}
		}

		return null;
	}

	private function normalize_item_list( array $items, string $server_key, string $provider, string $tool ): array {
		$normalized = array();

		foreach ( $items as $item ) {
			if ( ! is_array( $item ) ) {
				$normalized[] = $this->build_item( $tool, (string) $item, $server_key, $provider, $tool );
				continue;
			}

			$title = $item['title']
				?? $item['name']
				?? $item['subject']
				?? $item['headline']
				?? $item['summary']
				?? '';

			$content = $item['body']
				?? $item['content']
				?? $item['text']
				?? $item['message']
				?? $item['description']
				?? $item['summary']
				?? wp_json_encode( $item, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES );

			$normalized[] = $this->build_item( $title, $content, $server_key, $provider, $tool, $item );
		}

		return array( 'items' => $normalized );
	}
}

$pass     = 0;
$fail     = 0;
$failures = array();

function smoke_assert( $label, $cond, $detail = '' ) {
	global $pass, $fail, $failures;
	if ( $cond ) {
		$pass++;
		echo "  ✓ {$label}\n";
		return;
	}
	$fail++;
	$failures[] = array( 'label' => $label, 'detail' => $detail );
	echo "  ✗ {$label}" . ( $detail ? "\n      {$detail}" : '' ) . "\n";
}

$shim = new MCP_Fetch_Normalization_Test_Shim();

echo "[1] top-level JSON error returns error envelope\n";
$result = $shim->normalize( '{"error":"Ticket 1 not found: 403"}' );
smoke_assert( 'top-level error is exposed', 'Ticket 1 not found: 403' === ( $result['error'] ?? null ), json_encode( $result ) );
smoke_assert( 'top-level error is not packaged as items', ! isset( $result['items'] ), json_encode( $result ) );

echo "\n[2] result-unwrapped JSON error returns error envelope\n";
$result = $shim->normalize( '{"result":{"error":"bad upstream"}}' );
smoke_assert( 'unwrapped error is exposed', 'bad upstream' === ( $result['error'] ?? null ), json_encode( $result ) );

echo "\n[3] ordinary object still normalizes as an item\n";
$result = $shim->normalize( '{"title":"Ticket 1","status":"closed"}' );
smoke_assert( 'object has one item', 1 === count( $result['items'] ?? array() ), json_encode( $result ) );
smoke_assert( 'object title preserved', 'Ticket 1' === ( $result['items'][0]['title'] ?? null ), json_encode( $result ) );
smoke_assert( 'object does not become error', ! isset( $result['error'] ), json_encode( $result ) );

echo "\n[4] list outputs still normalize as items\n";
$result = $shim->normalize( '[{"title":"A"},{"title":"B"}]' );
smoke_assert( 'array has two items', 2 === count( $result['items'] ?? array() ), json_encode( $result ) );

echo "\n[4b] list item summary becomes title\n";
$result = $shim->normalize( '[{"summary":"Ticket summary"}]' );
smoke_assert( 'summary list item has one item', 1 === count( $result['items'] ?? array() ), json_encode( $result ) );
smoke_assert( 'summary list item title preserved', 'Ticket summary' === ( $result['items'][0]['title'] ?? null ), json_encode( $result ) );

echo "\n[5] object with list field still normalizes as items\n";
$result = $shim->normalize( '{"tickets":[{"summary":"Ticket summary"}]}' );
smoke_assert( 'list field has one item', 1 === count( $result['items'] ?? array() ), json_encode( $result ) );
smoke_assert( 'list field item summary becomes title', 'Ticket summary' === ( $result['items'][0]['title'] ?? null ), json_encode( $result ) );

echo "\n[6] single object with nested array stays one item\n";
$result = $shim->normalize( '{"id":"1","summary":"Ticket summary","comments":[{"author":"ryan","text":"first comment"}]}' );
smoke_assert( 'single object has one item', 1 === count( $result['items'] ?? array() ), json_encode( $result ) );
smoke_assert( 'single object summary becomes title', 'Ticket summary' === ( $result['items'][0]['title'] ?? null ), json_encode( $result ) );
smoke_assert( 'nested comments remain raw metadata', isset( $result['items'][0]['metadata']['mcp_raw_item']['comments'] ), json_encode( $result ) );

echo "\n[7] unknown nested array does not become result list\n";
$result = $shim->normalize( '{"meta":[{"title":"not the item"}],"note":"wrapper without known list key"}' );
smoke_assert( 'unknown nested array has one item', 1 === count( $result['items'] ?? array() ), json_encode( $result ) );
smoke_assert( 'unknown nested array is preserved in raw metadata', isset( $result['items'][0]['metadata']['mcp_raw_item']['meta'] ), json_encode( $result ) );

echo "\n[7b] Trac Report 43 ticket fields survive list-wrapper normalization\n";
$result   = $shim->normalize( wp_json_encode( array(
	'tickets' => array(
		array(
			'id'        => 12345,
			'summary'   => 'Trac ticket summary',
			'component' => 'Build/Test Tools',
			'priority'  => 'normal',
			'severity'  => 'normal',
			'version'   => '6.8',
			'owner'     => 'example-owner',
			'reporter'  => 'reporter-user',
			'created'   => '2026-04-28T12:00:00Z',
			'modified'  => '2026-04-29T12:00:00Z',
			'url'       => 'https://core.trac.wordpress.org/ticket/12345',
		),
	),
) ) );
$ticket   = $result['items'][0] ?? array();
$metadata = $ticket['metadata'] ?? array();
smoke_assert( 'Trac wrapper has one item', 1 === count( $result['items'] ?? array() ), json_encode( $result ) );
smoke_assert( 'Trac ticket summary becomes title', 'Trac ticket summary' === ( $ticket['title'] ?? null ), json_encode( $result ) );
foreach ( array( 'component', 'priority', 'severity', 'version', 'owner', 'reporter', 'created', 'modified' ) as $field ) {
	smoke_assert( "Trac {$field} promoted", isset( $metadata[ "mcp_{$field}" ] ), json_encode( $metadata ) );
}
smoke_assert( 'Trac raw payload preserved', 12345 === ( $metadata['mcp_raw_item']['id'] ?? null ), json_encode( $metadata ) );

echo "\n[7c] GitHub nested metadata fields normalize without array conversion warnings\n";
$result = $shim->normalize( wp_json_encode( array(
	'items' => array(
		array(
			'id'     => 110500,
			'title'  => 'Cancellation feature list: WordPress.com plans',
			'labels' => array(
				array( 'name' => '[Status] Needs Review' ),
				array( 'name' => 'Plans' ),
			),
			'user'   => array(
				'login' => 'example-user',
			),
		),
	),
) ), 'example', 'github', 'search-issues' );
$github_metadata = $result['items'][0]['metadata'] ?? array();
smoke_assert( 'GitHub labels become readable metadata', '[Status] Needs Review, Plans' === ( $github_metadata['mcp_labels'] ?? null ), json_encode( $github_metadata ) );
smoke_assert( 'GitHub user object becomes readable metadata', 'example-user' === ( $github_metadata['mcp_user'] ?? null ), json_encode( $github_metadata ) );

echo "\n[8] plain text still normalizes as a single item\n";
$result = $shim->normalize( 'not json text' );
smoke_assert( 'plain text has one item', 1 === count( $result['items'] ?? array() ), json_encode( $result ) );
smoke_assert( 'plain text content preserved', 'not json text' === ( $result['items'][0]['content'] ?? null ), json_encode( $result ) );

echo "\n[8b] plain text provider errors return error envelope\n";
$result = $shim->normalize( 'Tool not found: search', 'example', 'github', 'search' );
smoke_assert( 'plain text tool error is exposed', 'Tool not found: search' === ( $result['error'] ?? null ), json_encode( $result ) );
smoke_assert( 'plain text tool error is not packaged as item', ! isset( $result['items'] ), json_encode( $result ) );

echo "\n[9] production source contains generic error-envelope guard\n";
$handler_source  = (string) file_get_contents( dirname( __DIR__, 2 ) . '/inc/handlers/class-mcp-fetch-handler.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Host smoke reads source text outside a WP runtime.
$contract_source = (string) file_get_contents( dirname( __DIR__, 2 ) . '/inc/handlers/class-mcp-fetch-contract.php' ); // phpcs:ignore WordPress.WP.AlternativeFunctions.file_get_contents_file_get_contents -- Host smoke reads source text outside a WP runtime.
smoke_assert(
	'production normalizer checks decoded error key',
	false !== strpos( $handler_source, 'array_key_exists( \'error\', $decoded )' ),
	'guard missing from class-mcp-fetch-handler.php'
);
smoke_assert(
	'production normalizer checks plain text MCP errors',
	false !== strpos( $handler_source, 'plainTextError' ),
	'plain text error guard missing from class-mcp-fetch-handler.php'
);
smoke_assert(
	'production normalizer detects single item objects',
	false !== strpos( $handler_source, 'looksLikeSingleItem' ),
	'looksLikeSingleItem helper missing from class-mcp-fetch-handler.php'
);
smoke_assert(
	'production normalizer uses named result-list fields',
	false !== strpos( $handler_source, 'getResultListField' ),
	'getResultListField helper missing from class-mcp-fetch-handler.php'
);
smoke_assert(
	'production normalizer preserves bounded raw MCP item metadata',
	false !== strpos( $handler_source, 'mcp_raw_item' ) && false !== strpos( $handler_source, 'boundRawItemMetadata' ),
	'bounded raw metadata preservation missing from class-mcp-fetch-handler.php'
);
smoke_assert(
	'production normalizer promotes Trac triage fields',
	false !== strpos( $contract_source, "'component'" ) && false !== strpos( $contract_source, "'priority'" ) && false !== strpos( $contract_source, "'severity'" ),
	'Trac triage field promotion missing from class-mcp-fetch-contract.php'
);
smoke_assert(
	'production normalizer stringifies nested MCP metadata values safely',
	false !== strpos( $handler_source, 'metadataValueToString' ),
	'nested metadata stringifier missing from class-mcp-fetch-handler.php'
);

echo "\n{$pass} passed, {$fail} failed\n";
if ( smoke_failure_count() > 0 ) {
	echo "\nFailures:\n";
	foreach ( smoke_failures() as $f ) {
		echo "  - {$f['label']}" . ( $f['detail'] ? ": {$f['detail']}" : '' ) . "\n";
	}
	exit( 1 );
}

function smoke_failure_count(): int {
	global $fail;
	return $fail;
}

function smoke_failures(): array {
	global $failures;
	return $failures;
}
