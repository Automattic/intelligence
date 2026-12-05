<?php
/** Durable, bounded run recorder owned by Intelligence remote search. */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Intelligence_Search_Workflow_Recorder implements \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Run_Recorder {
	private const INDEX_OPTION = 'intelligence_remote_search_workflow_run_index';
	private const RUN_PREFIX   = 'intelligence_remote_search_workflow_run_';
	private const INDEX_LIMIT  = 100;

	/**
	 * Persist a new workflow run.
	 *
	 * @param \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Run_Result $result Run result.
	 * @return string Persisted run id.
	 */
	public function start( \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Run_Result $result ) {
		$this->save( $result );
		return $result->get_run_id();
	}

	public function update( \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Run_Result $result ) {
		$this->save( $result );
		return true;
	}

	public function find( string $run_id ): ?\AgentsAPI\AI\Workflows\WP_Agent_Workflow_Run_Result {
		$stored = get_option( self::run_key( $run_id ), null );
		return is_array( $stored ) ? \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Run_Result::from_array( $stored ) : null;
	}

	public function recent( array $args = array() ): array {
		$limit = max( 1, (int) ( $args['limit'] ?? 20 ) );
		$runs  = array();
		foreach ( array_slice( $this->index(), -$limit, null, true ) as $run_id => $_updated_at ) {
			$run = $this->find( (string) $run_id );
			if ( null !== $run ) {
				$runs[] = $run;
			}
		}
		return $runs;
	}

	private function save( \AgentsAPI\AI\Workflows\WP_Agent_Workflow_Run_Result $result ): void {
		$run_id = $result->get_run_id();
		// Request-controller operation mappings have no shorter expiry, so each
		// authoritative record remains addressable independently of the browse index.
		update_option( self::run_key( $run_id ), $result->to_array(), false );
		$index            = $this->index();
		$index[ $run_id ] = time();
		if ( count( $index ) > self::INDEX_LIMIT ) {
			$index = array_slice( $index, -self::INDEX_LIMIT, null, true );
		}
		update_option( self::INDEX_OPTION, $index, false );
	}

	private function index(): array {
		$index = get_option( self::INDEX_OPTION, array() );
		return is_array( $index ) ? $index : array();
	}

	private static function run_key( string $run_id ): string {
		return self::RUN_PREFIX . hash( 'sha256', $run_id );
	}
}
