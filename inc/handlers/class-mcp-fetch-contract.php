<?php
/**
 * MCP Fetch Handler Contract
 *
 * Centralizes the provider-neutral field names, status values, and failure
 * mappings that define the MCP fetch handler's normalization contract.
 *
 * @package Intelligence\Handlers
 */

namespace Intelligence\Handlers;

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class MCPFetchContract {

	public const SOURCE_TYPE = 'mcp';

	public const FAILURE_MISSING_SOURCE_CONTENT       = 'missing_source_content';
	public const FAILURE_PROVIDER_ACCESS              = 'mcp_provider_access_forbidden';
	public const FAILURE_FETCH_FAILED                 = 'mcp_fetch_failed';
	public const FAILURE_CLASS_AUTH_ACCESS            = 'auth_access';
	public const FAILURE_CLASS_MISSING_TOOL           = 'missing_tool';
	public const FAILURE_CLASS_BAD_PARAMS             = 'bad_params';
	public const FAILURE_CLASS_TIMEOUT_TRANSPORT      = 'timeout_transport';
	public const FAILURE_CLASS_EMPTY_RESPONSE         = 'empty_response';
	public const FAILURE_CLASS_PROVIDER_EXCEPTION     = 'provider_exception';
	public const FAILURE_CLASS_MISSING_SOURCE_CONTENT = 'missing_source_content';

	public const PAGINATION_OFFSET_LIMIT = 'offset_limit';

	public const STATUS_USABLE                 = 'usable';
	public const STATUS_MISSING_SOURCE_CONTENT = 'missing_source_content';
	public const STATUS_METADATA_ONLY          = 'metadata_only';
	public const STATUS_HYDRATION_FAILED       = 'hydration_failed';
	public const STATUS_UNHYDRATED             = 'unhydrated';

	public const STOP_REASON_SINGLE_CALL          = 'single_call';
	public const STOP_REASON_ERROR                = 'error';
	public const STOP_REASON_EMPTY_RESPONSE       = 'empty_response';
	public const STOP_REASON_COLLECTOR_FULL       = 'collector_full';
	public const STOP_REASON_NO_NATIVE_PAGE_PARAM = 'no_native_page_param';
	public const STOP_REASON_SHORT_PAGE           = 'short_page';
	public const STOP_REASON_SAFETY_BUDGET        = 'safety_budget_reached';

	public static function diagnosticResultKeys(): array {
		return array( 'pages_fetched', 'raw_item_count', 'stop_reason', 'collector' );
	}

	public static function sourceContentFields(): array {
		return array(
			'body',
			'content',
			'text',
			'message',
			'description',
			'summary',
			'source_context',
			'context',
		);
	}

	public static function unusableSourceStatuses(): array {
		return array(
			self::STATUS_MISSING_SOURCE_CONTENT,
			self::STATUS_METADATA_ONLY,
			self::STATUS_HYDRATION_FAILED,
			self::STATUS_UNHYDRATED,
		);
	}

	public static function sourceStatusMetadataFields(): array {
		return array( 'source_content_status', 'hydration_status', 'content_status' );
	}

	public static function metadataFields(): array {
		return array(
			'url',
			'html_url',
			'permalink',
			'source_url',
			'id',
			'number',
			'state',
			'status',
			'component',
			'priority',
			'severity',
			'version',
			'owner',
			'reporter',
			'created',
			'modified',
			'milestone',
			'keywords',
			'author',
			'user',
			'creator',
			'created_at',
			'updated_at',
			'date',
			'timestamp',
			'labels',
			'tags',
			'type',
			'channel',
			'repo',
		);
	}

	public static function itemTitleFields(): array {
		return array( 'title', 'name', 'subject', 'headline', 'summary' );
	}

	public static function itemIdentifierFields(): array {
		return array( 'id', 'url', 'html_url', 'permalink', 'guid' );
	}

	public static function singleItemIdentifierFields(): array {
		return array( 'id', 'url', 'html_url', 'permalink' );
	}

	public static function objectTitleFields(): array {
		return array( 'title', 'name', 'subject' );
	}

	public static function singleItemFields(): array {
		return array(
			'id',
			'url',
			'html_url',
			'permalink',
			'title',
			'name',
			'subject',
			'headline',
			'summary',
			'description',
			'body',
			'content',
			'text',
		);
	}

	public static function resultListFields(): array {
		return array( 'items', 'results', 'tickets', 'messages', 'posts', 'issues', 'pull_requests', 'data' );
	}

	public static function sourceUrlFields(): array {
		return array( 'url', 'html_url', 'permalink', 'source_url', 'link' );
	}

	public static function itemSourceUrlFields(): array {
		return array( 'url', 'html_url', 'permalink', 'source_url' );
	}

	public static function itemDateFields(): array {
		return array( 'created', 'created_at', 'date', 'timestamp', 'modified', 'updated_at' );
	}

	public static function readBodyFields(): array {
		return array( 'content_text', 'content', 'body', 'text' );
	}

	public static function readDateFields(): array {
		return array( 'date', 'published_at', 'created_at', 'createdAt', 'timestamp' );
	}

	public static function sourceContextWrappers(): array {
		return array( 'result', 'data', 'item' );
	}

	public static function hydrationSignalFields(): array {
		return array( 'snippet', 'matching_content', 'excerpt' );
	}

	public static function sourceContextScalarLabels(): array {
		return array(
			'html_url'     => 'URL',
			'url'          => 'API URL',
			'state'        => 'State',
			'stateReason'  => 'State reason',
			'state_reason' => 'State reason',
			'closed_at'    => 'Closed at',
			'closedAt'     => 'Closed at',
			'merged_at'    => 'Merged at',
			'mergedAt'     => 'Merged at',
		);
	}

	public static function sourceContextSignalKeys(): array {
		return array( 'html_url', 'url' );
	}

	public static function closingPullRequestFields(): array {
		return array(
			'closedByPullRequestsReferences',
			'closed_by_pull_requests_references',
			'closing_pull_requests',
		);
	}

	public static function failureReasonPatterns(): array {
		return array(
			self::FAILURE_MISSING_SOURCE_CONTENT => array( 'missing source content', 'missing usable source content' ),
			self::FAILURE_PROVIDER_ACCESS        => array(
				'access forbidden',
				'forbidden',
				'unauthorized',
				'permission denied',
				'authentication',
			),
		);
	}

	public static function failureClassPatterns(): array {
		return array(
			self::FAILURE_CLASS_AUTH_ACCESS       => array(
				'access forbidden',
				'forbidden',
				'unauthorized',
				'permission denied',
				'authentication',
			),
			self::FAILURE_CLASS_MISSING_TOOL      => array( 'tool not found', 'unknown tool', 'missing tool' ),
			self::FAILURE_CLASS_BAD_PARAMS        => array( 'invalid params', 'invalid arguments', 'bad params', 'missing required' ),
			self::FAILURE_CLASS_TIMEOUT_TRANSPORT => array(
				'timeout',
				'timed out',
				'etimedout',
				'econnreset',
				'econnrefused',
				'socket hang up',
				'premature close',
			),
			self::FAILURE_CLASS_EMPTY_RESPONSE    => array( 'empty response', 'no data returned', 'no tools returned' ),
		);
	}

	public static function plainTextErrorPattern(): string {
		return '/^(tool not found|provider not found|unknown tool|unknown provider|failed to load provider|error:)\b/i';
	}
}
