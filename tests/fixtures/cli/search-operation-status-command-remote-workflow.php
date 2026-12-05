<?php
/** Remote workflow shim for the isolated WP-CLI command-dispatch fixture. */

class Intelligence_Search_Remote_Workflow {
	public static int $status_calls = 0;

	public static function status( string $operation_id ): array {
		++self::$status_calls;
		$terminal = 1 < self::$status_calls;
		return array(
			'success'   => true,
			'results'   => array(),
			'stats'     => array(),
			'operation' => array(
				'id'            => $operation_id,
				'status'        => $terminal ? 'succeeded' : 'running',
				'reconnectable' => ! $terminal,
			),
		);
	}
}
