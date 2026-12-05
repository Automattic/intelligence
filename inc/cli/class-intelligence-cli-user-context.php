<?php
/**
 * Intelligence CLI user context.
 *
 * @package Intelligence\Cli
 */

if ( ! defined( 'ABSPATH' ) || ! defined( 'WP_CLI' ) ) {
	return;
}

class Intelligence_CLI_User_Context {

	/**
	 * Establish a user for an Intelligence command before it invokes auth.
	 *
	 * WP-CLI normally applies its global --user option itself. Preserve that
	 * explicit authority when it is already available, then only provide a
	 * local-development fallback for user-zero CLI bootstraps.
	 *
	 * @return void
	 */
	public static function establish(): void {
		if ( self::current_user_id() > 0 ) {
			return;
		}

		if ( ! self::is_local() ) {
			self::warn_user_required();
			return;
		}

		$configured_user = self::configured_user_id();
		if ( $configured_user > 0 ) {
			wp_set_current_user( $configured_user );
			return;
		}

		$admin_id = self::unique_administrator_id();
		if ( $admin_id > 0 ) {
			wp_set_current_user( $admin_id );
			return;
		}

		self::warn_user_required();
	}

	/**
	 * Check whether automatic local owner selection is permitted.
	 *
	 * @return bool
	 */
	private static function is_local(): bool {
		return ( function_exists( 'wp_get_environment_type' ) && 'local' === wp_get_environment_type() )
			|| ( class_exists( 'Intelligence_Environment' ) && Intelligence_Environment::is_studio() );
	}

	/**
	 * Resolve WP-CLI's existing global --user configuration, if supplied.
	 *
	 * @return int
	 */
	private static function configured_user_id(): int {
		$config = \WP_CLI::get_config();
		$user   = is_array( $config ) ? ( $config['user'] ?? '' ) : '';
		if ( ! is_scalar( $user ) || '' === trim( (string) $user ) || ! function_exists( 'get_user_by' ) ) {
			return 0;
		}

		$value = trim( (string) $user );
		$field = is_numeric( $value ) ? 'id' : ( is_email( $value ) ? 'email' : 'login' );
		$found = get_user_by( $field, $value );

		return $found ? (int) $found->ID : 0;
	}

	/**
	 * Return the sole eligible administrator, never an arbitrary first result.
	 *
	 * @return int
	 */
	private static function unique_administrator_id(): int {
		if ( ! function_exists( 'get_users' ) || ! function_exists( 'user_can' ) ) {
			return 0;
		}

		$eligible = array();
		foreach (
			get_users(
				array(
					'role'   => 'administrator',
					'fields' => array( 'ID' ),
				)
			) as $admin
		) {
			$user_id = (int) ( is_object( $admin ) ? ( $admin->ID ?? 0 ) : $admin );
			if ( $user_id > 0 && user_can( $user_id, 'manage_options' ) ) {
				$eligible[] = $user_id;
			}
		}

		return 1 === count( $eligible ) ? $eligible[0] : 0;
	}

	/**
	 * Return the current user ID without assuming a complete WordPress bootstrap.
	 *
	 * @return int
	 */
	private static function current_user_id(): int {
		return function_exists( 'get_current_user_id' ) ? (int) get_current_user_id() : 0;
	}

	/**
	 * Tell an operator how to establish authority when no safe default exists.
	 *
	 * @return void
	 */
	private static function warn_user_required(): void {
		\WP_CLI::warning( 'Intelligence could not safely choose a WordPress user. Re-run with the global --user=<id|login|email> option, for example: wp --user=admin intelligence <command>.' );
	}
}
