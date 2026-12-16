<?php
/**
 * Loads the real wiki_upsert pipeline handler on top of the write-path harness.
 *
 * Data Machine handler base classes are stubbed; `intelligence/wiki-upsert`
 * dispatches to the real ability, which takes the direct WordPress write.
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Core\Steps {
	if ( ! trait_exists( 'HandlerRegistrationTrait' ) ) {
		trait HandlerRegistrationTrait {
			protected static function registerHandler( ...$args ) {}
		}
	}
}

namespace DataMachine\Core\Steps\Upsert\Handlers {
	if ( ! class_exists( 'UpsertHandler' ) ) {
		abstract class UpsertHandler {
			public function __construct() {}

			protected function errorResponse( string $message, array $data = array() ): array {
				return array(
					'success' => false,
					'error'   => $message,
				) + $data;
			}
		}
	}
}

namespace {
	require_once __DIR__ . '/_write-path-harness.php';

	if ( ! class_exists( 'WP_Ability' ) ) {
		class WP_Ability {
			private $callback;
			public function __construct( callable $callback ) { $this->callback = $callback; }
			public function execute( array $input ) { return ( $this->callback )( $input ); }
		}
	}

	function wp_get_ability( string $name ) {
		if ( 'intelligence/wiki-upsert' === $name ) {
			return new WP_Ability(
				static function ( array $input ) {
					$GLOBALS['__ability_inputs'][] = $input;
					return Intelligence_Wiki_Upsert_Ability::execute( $input );
				}
			);
		}
		return null;
	}

	require_once dirname( __DIR__, 2 ) . '/inc/ability/class-intelligence-ability-invoker.php';
	require_once dirname( __DIR__, 2 ) . '/inc/handlers/class-wiki-upsert-handler.php';

	class Write_Path_Upsert_Handler_For_Test extends \Intelligence\Handlers\WikiUpsertHandler {
		public function run( array $parameters, array $handler_config ): array {
			return $this->executeUpsert( $parameters, $handler_config );
		}
	}

	function wpw_handler_run( array $parameters, array $handler_config ): array {
		$GLOBALS['__ability_inputs'] = array();
		return ( new Write_Path_Upsert_Handler_For_Test() )->run( $parameters, $handler_config );
	}

	function wpw_last_ability_input(): array {
		$inputs = $GLOBALS['__ability_inputs'] ?? array();
		return empty( $inputs ) ? array() : (array) end( $inputs );
	}
}
