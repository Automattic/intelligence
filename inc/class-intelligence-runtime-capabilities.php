<?php
/**
 * Runtime capability probes for optional Intelligence integrations.
 *
 * @package Intelligence
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Runtime_Capabilities {

	/**
	 * Error code for a Data Machine-only feature requested without Data Machine.
	 */
	public const DATA_MACHINE_REQUIRED = 'intelligence_data_machine_required';

	/**
	 * Return the capabilities available to this request.
	 *
	 * Optional integration probes never invoke an autoloader. Intelligence must
	 * be able to bootstrap on a WordPress-only install.
	 *
	 * @return array{core:bool,agents_api:bool,data_machine:bool}
	 */
	public static function all(): array {
		return array(
			'core'         => class_exists( 'WP_Ability', false ),
			'agents_api'   => defined( 'AGENTS_API_LOADED' )
				|| defined( 'AGENTS_API_PLUGIN_FILE' ),
			'data_machine' => defined( 'DATAMACHINE_VERSION' )
				|| class_exists( '\\DataMachine\\Core\\Database\\Agents\\Agents', false )
				|| function_exists( 'datamachine_mcp_connect' ),
		);
	}

	/**
	 * Whether the Data Machine orchestration adapter is available.
	 *
	 * @return bool
	 */
	public static function has_data_machine(): bool {
		return self::all()['data_machine'];
	}

	/**
	 * Standard message for a Data Machine-only feature on a site without it.
	 *
	 * Core features (wiki read/write, search, read, sources, config, discover)
	 * never use this; brains, pipelines, scheduling, agent provisioning and
	 * review queues do.
	 *
	 * @param string $feature Human-readable feature name.
	 * @return string
	 */
	public static function data_machine_required_message( string $feature ): string {
		return sprintf( '%s requires Data Machine. Install and activate Data Machine to use it.', $feature );
	}

	/**
	 * Standard rejected-mutation envelope for a Data Machine-only feature.
	 *
	 * @param string $feature Human-readable feature name.
	 * @return array{success:bool,outcome:string,retry_safe:bool,error_code:string,message:string}
	 */
	public static function data_machine_required_response( string $feature ): array {
		return array(
			'success'    => false,
			'outcome'    => 'rejected',
			'retry_safe' => true,
			'error_code' => self::DATA_MACHINE_REQUIRED,
			'message'    => self::data_machine_required_message( $feature ),
		);
	}
}
