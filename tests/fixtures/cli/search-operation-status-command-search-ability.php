<?php
/** Search ability shim for the isolated WP-CLI command-dispatch fixture. */

class Intelligence_SearchAbility {
	public static function execute( array $input ): array {
		return array(
			'success'          => true,
			'query'            => (string) ( $input['query'] ?? 'needle' ),
			'results'          => array(),
			'stats'            => array(),
			'remote_operation' => array(
				'id'            => 'operation-pending',
				'status'        => 'running',
				'reconnectable' => true,
			),
		);
	}
}
