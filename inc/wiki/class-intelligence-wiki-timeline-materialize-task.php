<?php
/**
 * Wiki Timeline Materialize Task.
 *
 * @package Intelligence\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once dirname( __DIR__ ) . '/class-intelligence-flags.php';

use DataMachine\Engine\AI\System\Tasks\SystemTask;

/**
	 * Deterministically refreshes wiki timeline events for one or more roots.
 */
class Intelligence_Wiki_Timeline_Materialize_Task extends SystemTask {

	public function getTaskType(): string {
		return 'wiki_timeline_materialize';
	}

	public function requiresAgentContext(): bool {
		return false;
	}

	public static function getTaskMeta(): array {
		return array(
			'label'           => 'Wiki Timeline Materialize',
			'description'     => 'Deterministically refreshes root-scoped wiki timeline events from sourced wiki pages. Pass root=all to materialize every configured wiki brain root.',
			'setting_key'     => null,
			'default_enabled' => true,
			'trigger'         => 'Scheduled background timeline refresh or on-demand CLI run',
			'trigger_type'    => 'manual_or_background',
			'supports_run'    => true,
		);
	}

	/**
	 * Refresh timeline materialization for one root.
	 *
	 * Params:
	 * - root: required wiki root slug, or all for every configured brain root.
	 * - limit: optional max wiki pages to scan. Defaults to 100.
	 * - reset: optional truthy flag to clear existing root events before writing.
	 *
	 * @param int   $jobId  Data Machine job ID.
	 * @param array $params Task params.
	 */
	public function executeTask( int $jobId, array $params ): void {
		if ( ! class_exists( 'Intelligence_Wiki_Timeline_Store' ) ) {
			require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-timeline-store.php';
		}

		$root = sanitize_title( (string) ( $params['root'] ?? '' ) );
		if ( '' === $root ) {
			// @phpstan-ignore-next-line Runtime SystemTask exposes failJob(); older CI dependency stubs may not.
			$this->failJob( $jobId, 'wiki_timeline_materialize requires a root parameter, or root=all.' );
			return;
		}

		if ( 'all' === $root ) {
			if ( ! class_exists( 'Intelligence_Wiki_Brains' ) ) {
				require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-brains.php';
			}

			$results = array();
			$success = true;
			foreach ( array_keys( Intelligence_Wiki_Brains::all() ) as $brain_root ) {
				$result                 = self::materialize_root( (string) $brain_root, $params );
				$results[ $brain_root ] = $result;
				$success                = $success && ! empty( $result['success'] );
			}

			$payload = array(
				'success'      => $success,
				'root'         => 'all',
				'root_count'   => count( $results ),
				'results'      => $results,
				'completed_at' => current_time( 'mysql' ),
			);

			if ( ! $success ) {
				// @phpstan-ignore-next-line Runtime SystemTask exposes failJob(); older CI dependency stubs may not.
				$this->failJob( $jobId, 'One or more wiki timeline roots failed to materialize.' );
				return;
			}

			// @phpstan-ignore-next-line Runtime SystemTask exposes completeJob(); older CI dependency stubs may not.
			$this->completeJob( $jobId, $payload );
			return;
		}

		$result = self::materialize_root( $root, $params );
		if ( empty( $result['success'] ) ) {
			// @phpstan-ignore-next-line Runtime SystemTask exposes failJob(); older CI dependency stubs may not.
			$this->failJob( $jobId, (string) ( $result['message'] ?? 'Timeline materialization failed.' ) );
			return;
		}

		// @phpstan-ignore-next-line Runtime SystemTask exposes completeJob(); older CI dependency stubs may not.
		$this->completeJob( $jobId, $result );
	}

	/**
	 * Materialize one wiki brain root.
	 *
	 * @param string $root   Wiki root slug.
	 * @param array  $params Task params.
	 * @return array<string,mixed>
	 */
	private static function materialize_root( string $root, array $params ): array {
		$root = sanitize_title( $root );

		$reset   = Intelligence_Flags::truthy( $params['reset'] ?? false );
		$deleted = 0;
		if ( $reset ) {
			$deleted = Intelligence_Wiki_Timeline_Store::delete_root_events( $root );
		}

		$result = Intelligence_Wiki_Timeline_Store::materialize_from_wiki(
			array(
				'root'  => $root,
				'limit' => max( 1, min( 500, (int) ( $params['limit'] ?? 100 ) ) ),
			)
		);

		$result['root']    = $root;
		$result['reset']   = $reset;
		$result['deleted'] = $deleted;

		return $result;
	}
}
