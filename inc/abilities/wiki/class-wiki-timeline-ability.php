<?php
/**
 * Wiki Timeline Ability — intelligence/wiki-timeline
 *
 * @package Intelligence\Abilities\Wiki
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

class Intelligence_Wiki_Timeline_Ability extends Intelligence_Wiki_Ability_Base {

	public const NAME      = 'intelligence/wiki-timeline';
	public const TOOL_NAME = 'wiki_timeline';

	protected static function config(): array {
		return array(
			'label'               => __( 'Wiki Timeline', 'intelligence' ),
			'description'         => __( 'Distilled timeline events derived from wiki pages, provenance, and graph context.', 'intelligence' ),
			'capability'          => Intelligence_Capabilities::read_capability(),
			'permission_callback' => array( 'Intelligence_Wiki_Public_Read_Policy', 'can_use_public_read_ability' ),
			'input_schema'        => array(
				'type'                 => 'object',
				'additionalProperties' => false,
				'properties'           => array(
					'root'           => array( 'type' => 'string' ),
					'since'          => array( 'type' => 'string' ),
					'until'          => array( 'type' => 'string' ),
					'group'          => array(
						'type' => 'string',
						'enum' => array( 'day', 'week', 'month' ),
					),
					'event_type'     => array( 'type' => 'string' ),
					'min_importance' => array( 'type' => 'number' ),
					'limit'          => array( 'type' => 'integer' ),
					'materialize'    => array( 'type' => 'boolean' ),
				),
			),
			'output_schema'       => array(
				'type'       => 'object',
				'properties' => array(
					'success' => array( 'type' => 'boolean' ),
					'range'   => array( 'type' => 'object' ),
					'filters' => array( 'type' => 'object' ),
					'buckets' => array( 'type' => 'array' ),
					'total'   => array( 'type' => 'integer' ),
				),
			),
			'annotations'         => array(
				'readonly'    => true,
				'destructive' => false,
				'idempotent'  => true,
			),
			'tool'                => array(
				'description' => 'Read distilled timeline events for a wiki brain. Optionally materialize deterministic candidates for a root before reading.',
				'parameters'  => array(
					'root'           => array( 'type' => 'string' ),
					'since'          => array( 'type' => 'string' ),
					'until'          => array( 'type' => 'string' ),
					'group'          => array(
						'type' => 'string',
						'enum' => array( 'day', 'week', 'month' ),
					),
					'event_type'     => array( 'type' => 'string' ),
					'min_importance' => array( 'type' => 'number' ),
					'limit'          => array( 'type' => 'integer' ),
				),
			),
		);
	}

	public static function execute( array $input ): array {
		if ( ! class_exists( 'Intelligence_Wiki_Timeline_Store' ) ) {
			require_once dirname( __DIR__, 2 ) . '/wiki/class-intelligence-wiki-timeline-store.php';
		}

		$materialized = null;
		$skipped      = false;
		if ( ! empty( $input['materialize'] ) ) {
			if ( self::can_materialize() ) {
				$materialized = Intelligence_Wiki_Timeline_Store::materialize_from_wiki( $input );
				if ( empty( $materialized['success'] ) ) {
					return $materialized;
				}
			} else {
				$skipped = true;
			}
		}

		$result = Intelligence_Wiki_Timeline_Store::query_events( $input );
		if ( null !== $materialized ) {
			$result['materialized'] = array(
				'scanned' => (int) $materialized['scanned'],
				'written' => (int) $materialized['written'],
			);
		} elseif ( $skipped ) {
			$result['materialized'] = array(
				'skipped' => true,
				'reason'  => 'requires_write_capability',
			);
		}
		return $result;
	}

	/**
	 * Materialization writes timeline rows, so it needs a write-capable
	 * principal; read-only callers just read stored events.
	 */
	private static function can_materialize(): bool {
		if ( defined( 'WP_CLI' ) && WP_CLI ) {
			return true;
		}

		return function_exists( 'current_user_can' ) && current_user_can( 'edit_pages' );
	}
}
