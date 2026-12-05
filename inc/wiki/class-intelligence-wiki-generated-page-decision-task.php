<?php
/**
 * Wiki Generated Page Decision Task.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use DataMachine\Engine\AI\Actions\PendingActionStore;
use DataMachine\Engine\AI\Actions\ResolvePendingActionAbility;
use DataMachine\Engine\AI\System\Tasks\SystemTask;

class Intelligence_Wiki_Generated_Page_Decision_Task extends SystemTask {

	private const PENDING_ACTION_KIND = 'intelligence_wiki_generated_page_decision';

	public function getTaskType(): string {
		return 'wiki_generated_page_decision';
	}

	public function requiresAgentContext(): bool {
		return false;
	}

	public static function getTaskMeta(): array {
		return array(
			'label'           => 'Wiki Generated Page Decision',
			'description'     => 'Deterministically resolves safe generated-page PendingActions. Ambiguous merge/create decisions remain pending for human or future AI adjudication.',
			'setting_key'     => null,
			'default_enabled' => true,
			'trigger'         => 'On demand via CLI or scheduled wiki maintenance flow',
			'trigger_type'    => 'manual_or_background',
			'supports_run'    => true,
		);
	}

	/**
	 * Resolve safe generated-page pending decisions.
	 *
	 * Params:
	 * - limit: max pending rows to inspect, default 50.
	 * - apply: truthy to accept safe decisions; default dry-run.
	 *
	 * @param int   $jobId  Data Machine job ID.
	 * @param array $params Task params.
	 */
	public function executeTask( int $jobId, array $params ): void {
		if ( ! class_exists( PendingActionStore::class ) || ! class_exists( ResolvePendingActionAbility::class ) ) {
			// @phpstan-ignore-next-line Runtime SystemTask exposes failJob(); older CI dependency stubs may not.
			$this->failJob( $jobId, 'Data Machine PendingAction classes are unavailable.' );
			return;
		}

		if ( ! class_exists( 'Intelligence_Wiki_Upsert_Ability' ) ) {
			require_once INTELLIGENCE_PLUGIN_DIR . 'inc/abilities/wiki/class-wiki-upsert-ability.php';
		}

		$limit = max( 1, min( 200, (int) ( $params['limit'] ?? 50 ) ) );
		$apply = ! empty( $params['apply'] ) && ! in_array( (string) $params['apply'], array( '0', 'false', 'no' ), true );
		// @phpstan-ignore-next-line Runtime Data Machine exposes PendingActionStore::list(); older CI dependency stubs may not.
		$rows = PendingActionStore::list(
			array(
				'kind'   => self::PENDING_ACTION_KIND,
				'status' => 'pending',
				'limit'  => $limit,
			)
		);

		$results = array(
			'inspected' => 0,
			'accepted'  => 0,
			'safe'      => array(),
			'pending'   => array(),
			'errors'    => array(),
			'dry_run'   => ! $apply,
		);

		foreach ( $rows as $row ) {
			++$results['inspected'];

			$action_id = (string) ( $row['action_id'] ?? '' );
			$decision  = self::classifyPendingAction( $row );
			$entry     = array_merge( array( 'action_id' => $action_id ), $decision );

			if ( 'update' !== (string) ( $decision['action'] ?? '' ) ) {
				$results['pending'][] = $entry;
				continue;
			}

			$results['safe'][] = $entry;
			if ( ! $apply ) {
				continue;
			}

			$resolved = ResolvePendingActionAbility::execute(
				array(
					'action_id' => $action_id,
					'decision'  => 'accepted',
					'resolver'  => 'system:wiki-generated-page-decision',
				)
			);
			if ( is_wp_error( $resolved ) ) {
				$resolved = array(
					'success' => false,
					'error'   => $resolved->get_error_message(),
				);
			}

			if ( ! empty( $resolved['success'] ) ) {
				++$results['accepted'];
				continue;
			}

			$results['errors'][] = array(
				'action_id' => $action_id,
				'error'     => (string) ( $resolved['error'] ?? 'Failed to resolve pending action.' ),
			);
		}

		// @phpstan-ignore-next-line Runtime SystemTask exposes completeJob(); older CI dependency stubs may not.
		$this->completeJob( $jobId, $results );
	}

	/**
	 * Classify one generated-page PendingAction using wiki_upsert's safe rules.
	 *
	 * @param array $row PendingAction payload.
	 * @return array<string,mixed>
	 */
	public static function classifyPendingAction( array $row ): array {
		$apply_input = isset( $row['apply_input'] ) && is_array( $row['apply_input'] ) ? $row['apply_input'] : array();
		$input       = isset( $apply_input['input'] ) && is_array( $apply_input['input'] ) ? $apply_input['input'] : array();
		$candidates  = isset( $apply_input['candidates'] ) && is_array( $apply_input['candidates'] ) ? $apply_input['candidates'] : array();

		if ( empty( $input ) || empty( $candidates ) ) {
			return array(
				'action' => 'manual_review',
				'reason' => 'missing_input_or_candidates',
			);
		}

		$identity    = isset( $apply_input['identity'] ) && is_array( $apply_input['identity'] ) ? $apply_input['identity'] : array();
		$title       = (string) ( $input['title'] ?? '' );
		$target_path = self::targetPathFromPendingAction( $input, $identity );

		return Intelligence_Wiki_Upsert_Ability::classify_generated_page_candidates( $candidates, $title, $target_path );
	}

	private static function targetPathFromPendingAction( array $input, array $identity ): string {
		$identity_path = self::normalizePath( (string) ( $identity['target_path'] ?? '' ) );
		if ( '' !== $identity_path ) {
			return $identity_path;
		}

		$config_path = self::normalizePath( (string) ( $input['generated_page']['target_path'] ?? '' ) );
		if ( '' !== $config_path ) {
			return $config_path;
		}

		$parent = trim( (string) ( $input['parent'] ?? '' ), '/' );
		$slug   = trim( (string) ( $input['slug'] ?? '' ), '/' );
		if ( '' === $slug || is_numeric( $slug ) ) {
			$slug = sanitize_title( (string) ( $input['title'] ?? '' ) );
		}

		return self::normalizePath( trim( $parent . '/' . $slug, '/' ) );
	}

	private static function normalizePath( string $path ): string {
		$parts = array_values( array_filter( array_map(
			static fn( string $part ): string => sanitize_title( $part ),
			explode( '/', trim( $path, '/' ) )
		) ) );

		return implode( '/', $parts );
	}
}
