<?php
/** WP_Error shim for the isolated WP-CLI command-dispatch fixture. */

class WP_Error {
	public function __construct( private string $message ) {}

	public function get_error_message(): string {
		return $this->message;
	}
}
