<?php
/**
 * Wiki Source Refresh Task.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use DataMachine\Engine\AI\System\Tasks\SystemTask;

require_once __DIR__ . '/class-intelligence-wiki-generation-disposition-contract.php';

class Intelligence_Wiki_Source_Refresh_Task extends SystemTask {

	/**
	 * @return string
	 */
	public function getTaskType(): string {
		return 'wiki_source_refresh';
	}

	/**
	 * {@inheritDoc}
	 */
	public static function getTaskMeta(): array {
		return array(
			'label'           => 'Wiki Source Refresh',
			'description'     => 'Refresh one existing source-backed wiki page from its stored source URL through a durable Data Machine job. Batch scheduling should use TaskScheduler::scheduleBatch so each source URL is an individual retryable job.',
			'setting_key'     => null,
			'default_enabled' => true,
			'trigger'         => 'On demand via wiki brain refresh-sources CLI',
			'trigger_type'    => 'manual_or_background',
			'supports_run'    => false,
		);
	}

	/**
	 * Build a direct workflow for refreshing one source URL.
	 *
	 * @param array $params Task params.
	 * @return array<string,mixed>
	 */
	public function getWorkflow( array $params ): array {
		$root        = sanitize_title( (string) ( $params['root'] ?? $params['root_path'] ?? '' ) );
		$source_url  = esc_url_raw( (string) ( $params['source_url'] ?? '' ) );
		$post_id     = absint( $params['post_id'] ?? 0 );
		$post_title  = sanitize_text_field( (string) ( $params['post_title'] ?? '' ) );
		$patch       = self::source_fetch_config( $source_url );
		$source_date = $post_id > 0 ? (string) get_post_meta( $post_id, '_datamachine_original_date_gmt', true ) : '';

		if ( '' === $root || empty( $patch ) ) {
			return array(
				'steps' => array(
					array(
						'step_type'          => 'system_task',
						'flow_step_settings' => array(
							'task_type' => $this->getTaskType(),
							'params'    => $params,
						),
					),
				),
			);
		}

		$prompt        = sprintf(
			"You are refreshing an existing generated wiki article under the `%s` root from one exact source URL. Use the fetched source body and structured source context as authoritative. Write a concise durable wiki page that reflects the current source state, resolution, closing pull requests, dates, and source link. Use the wiki_upsert tool once for the existing topic; the workflow pins source_url, provenance, freshness, and generated-page identity.\n\n%s",
			$root,
			Intelligence_Wiki_Generation_Disposition_Contract::prompt_contract()
		);
		$user_message  = sprintf(
			"Refresh source URL: %s\nExisting wiki post ID: %d\nExisting wiki title: %s",
			$source_url,
			$post_id,
			'' !== $post_title ? $post_title : '(unknown)'
		);
		$upsert_config = array_filter(
			array(
				'fixed_parent_path'       => $root,
				'fixed_slug'              => $post_id > 0 ? (string) $post_id : '',
				'fixed_source_url'        => $source_url,
				'fixed_original_date_gmt' => $source_date,
			)
		);

		return array(
			'steps' => array(
				array(
					'step_type'       => 'fetch',
					'label'           => 'Fetch source URL',
					'handler_slugs'   => array( 'mcp' ),
					'handler_configs' => array( 'mcp' => $patch ),
				),
				array(
					'step_type'             => 'ai',
					'label'                 => 'Refresh wiki article',
					'system_prompt'         => $prompt,
					'user_message'          => $user_message,
					'enabled_tools'         => array( 'wiki_upsert', 'defer_item', 'reject_source' ),
					'completion_assertions' => Intelligence_Wiki_Generation_Disposition_Contract::completion_assertions(),
				),
				array(
					'step_type'       => 'upsert',
					'label'           => 'Upsert refreshed wiki article',
					'handler_slugs'   => array( 'wiki_upsert' ),
					'handler_configs' => array( 'wiki_upsert' => $upsert_config ),
				),
			),
		);
	}

	/**
	 * This task is routed through getWorkflow(); direct system_task execution is invalid.
	 *
	 * @param int   $jobId  Job ID.
	 * @param array $params Task params.
	 */
	public function executeTask( int $jobId, array $params ): void {
		unset( $params );
		// @phpstan-ignore-next-line Runtime SystemTask exposes failJob(); older CI dependency stubs may not.
		$this->failJob( $jobId, 'wiki_source_refresh must run through its generated workflow.' );
	}

	/**
	 * Build MCP fetch handler config for one exact source URL.
	 *
	 * @param string $url Source URL.
	 * @return array<string,mixed>
	 */
	public static function source_fetch_config( string $url ): array {
		$url = esc_url_raw( $url );
		if ( '' === $url ) {
			return array();
		}

		$parts  = wp_parse_url( $url );
		$scheme = strtolower( (string) ( $parts['scheme'] ?? '' ) );
		$host   = strtolower( (string) ( $parts['host'] ?? '' ) );
		if ( '' === $host || ! in_array( $scheme, array( 'http', 'https' ), true ) ) {
			return array();
		}

		/**
		 * Resolve an exact source URL to an MCP fetch handler config.
		 *
		 * Core owns the workflow shape, while provider plugins own server/provider
		 * routing for their private context servers.
		 *
		 * @param array<string,mixed> $config Existing fetch config.
		 * @param string              $url    Source URL.
		 */
		return self::normalize_source_fetch_config( apply_filters( 'intelligence_wiki_source_fetch_config', array(), $url ) );
	}

	/**
	 * Keep malformed third-party filter values from reaching workflow config.
	 *
	 * @param mixed $config Filtered fetch config.
	 * @return array<string,mixed>
	 */
	private static function normalize_source_fetch_config( $config ): array {
		return is_array( $config ) ? $config : array();
	}
}
