<?php
/**
 * Smoke test unified source inventory without WordPress bootstrap.
 *
 * Run with: php tests/cli/source-inventory-smoke.php
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

$using_fixture_sources      = ! class_exists( 'Intelligence_Sources' );
$using_fixture_abilities    = ! class_exists( 'Intelligence_Search_Abilities' );

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value ) {
		unset( $hook );
		return $value;
	}
}

if ( ! class_exists( 'Intelligence_Config' ) ) {
	class Intelligence_Config {
		public static function allows_privileged_servers( string $agent_slug = '' ): bool {
			unset( $agent_slug );
			return true;
		}
		public static function resolve_slug( string $agent_slug = '' ): string {
			return '' !== $agent_slug ? $agent_slug : 'fixture-agent';
		}
	}
}

if ( ! class_exists( 'Intelligence_Sources' ) ) {
	class Intelligence_Sources {
		public static function configured_subscriptions( string $agent_slug = '' ): array {
			unset( $agent_slug );
			return array(
				array(
					'provider' => 'fixture-provider',
					'type'     => 'channel',
					'target'   => 'fixture-channel',
				),
			);
		}

		public static function label_for( string $source ): string {
			return ucwords( str_replace( '-', ' ', $source ) );
		}
	}
}

if ( ! class_exists( 'Intelligence_Search_Abilities' ) ) {
	class Intelligence_Search_Abilities {
		public static function discover(): array {
			return array(
				array(
					'id'    => 'intelligence/fixture-search',
					'slug'  => 'fixture-search',
					'label' => 'Fixture Search',
				),
			);
		}
	}
}

if ( ! class_exists( 'Intelligence_Context_Client' ) ) {
	class Intelligence_Context_Client {
		public static function all_server_configs( string $agent_slug = '' ): array {
			unset( $agent_slug );
			return ! empty( $GLOBALS['source_inventory_test_owners'] )
				? array(
					'fixture-server' => array(
						'provider_owners'  => array( 'fixture-provider' ),
						'search_provider_aliases' => array( 'fixture-scope' => 'fixture-provider' ),
					),
				)
				: array( 'fixture-server' => array() );
		}

		public static function connect_all( callable $callback, string $agent_slug = '', string $server_key = '' ): array {
			unset( $agent_slug, $server_key );
			return array(
				'results' => array(
					'fixture-server' => $callback( null, array( 'fixture-provider' ), 'fixture-server' ),
				),
				'servers' => array(
					'fixture-server' => array( 'success' => true ),
				),
			);
		}

		public static function load_provider( $client, string $provider, float $timeout, int $retries, string $agent_slug, string $server_key ): array {
			unset( $client, $provider, $timeout, $retries, $agent_slug, $server_key );
			return array( 'error' => 'No load-provider tool configured.' );
		}
	}
}

if ( ! class_exists( 'Intelligence_Read_Url_Matchers' ) ) {
	class Intelligence_Read_Url_Matchers {
		public static function all_resolvers(): array {
			return array(
				array( 'provider' => 'fixture-provider' ),
			);
		}
	}
}

if ( ! class_exists( 'Intelligence_Source_Inventory' ) ) {
	require_once __DIR__ . '/../../inc/class-intelligence-source-inventory.php';
}

function source_inventory_assert( bool $condition, string $message ): void {
	if ( ! $condition ) {
		fwrite( STDERR, "FAIL: {$message}\n" );
		exit( 1 );
	}
}

$GLOBALS['source_inventory_test_owners'] = true;
source_inventory_assert(
	array( 'fixture-server' => array( 'fixture-provider' ) ) === Intelligence_Source_Inventory::execution_plan( array( 'fixture-scope' ) ),
	'execution plan resolves a configured user-facing alias to its owned provider'
);
$GLOBALS['source_inventory_test_owners'] = false;

$inventory = Intelligence_Source_Inventory::get();
$rows      = $inventory['rows'] ?? array();
$by_id     = array();
foreach ( $rows as $row ) {
	$by_id[ $row['id'] ] = $row;
}

source_inventory_assert( isset( $by_id['wiki'] ), 'inventory includes local wiki lane' );
source_inventory_assert( isset( $by_id['memory'] ), 'inventory includes local memory lane' );

if ( $using_fixture_sources ) {
	source_inventory_assert( isset( $by_id['subscription/fixture-provider/channel/fixture-channel'] ), 'inventory includes configured subscriptions' );
	source_inventory_assert( false === $by_id['subscription/fixture-provider/channel/fixture-channel']['search'], 'configured subscription is not searchable when its provider cannot load tools' );
	source_inventory_assert( 'load-failed' === $by_id['subscription/fixture-provider/channel/fixture-channel']['status'], 'configured subscription visibly reports provider load failure' );
	source_inventory_assert( true === $by_id['subscription/fixture-provider/channel/fixture-channel']['read'], 'subscription read resolver capability is reported' );
}

if ( $using_fixture_abilities ) {
	source_inventory_assert( isset( $by_id['ability/fixture-search'] ), 'inventory includes first-party search abilities' );
}

echo "Source inventory smoke passed\n";
