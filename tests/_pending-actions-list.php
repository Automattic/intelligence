<?php
/**
 * Lists `$GLOBALS['intel_pending_actions']` the way Agents API returns them, for smokes that can't load it.
 *
 * review-items-smoke.php covers the real store.
 *
 * @package Intelligence\Tests
 */

namespace AgentsAPI\AI\Approvals;

function agents_list_pending_actions( array $input ): array {
	$filters = $input['filters'];
	$rows    = array_filter(
		$GLOBALS['intel_pending_actions'] ?? array(),
		static fn( array $row ): bool => $filters['kind'] === $row['kind'] && $filters['status'] === $row['status']
	);

	return array( 'actions' => array_slice( array_values( $rows ), $filters['offset'], $filters['limit'] ) );
}
