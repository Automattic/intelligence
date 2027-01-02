<?php
/**
 * Chart images from hydrated data refs.
 *
 * @package Intelligence\Abilities
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/../read/class-intelligence-chart-data.php';

final class Intelligence_Chart_Ability {

	/** Register the public chart ability. */
	public static function register(): void {
		$register = static function (): void {
			$string = array( 'type' => 'string' );
			$list   = array(
				'type'  => 'array',
				'items' => $string,
			);
			Intelligence_Ability_Registration::ability(
				'intelligence/chart',
				array(
					'label'               => __( 'Chart a Data Ref', 'intelligence' ),
					'description'         => __( 'Read tabular JSON refs and render a chart image. Returns a local PNG path, plotted labels and series, and any warnings.', 'intelligence' ),
					'category'            => 'intelligence-search',
					'input_schema'        => array(
						'type'       => 'object',
						'properties' => array(
							'ref'          => $string,
							'refs'         => $list,
							'source'       => $string,
							'agent_slug'   => $string,
							'server'       => $string,
							'extra'        => array( 'type' => 'object' ),
							'x'            => $string + array( 'description' => 'Column for the category labels.' ),
							'y'            => $list + array( 'description' => 'Numeric columns to plot; use one column when merging refs.' ),
							'labels'       => $list + array( 'description' => 'Series names in plotting order.' ),
							'type'         => $string + array( 'enum' => array( 'bar', 'line' ) ),
							'stacked'      => array( 'type' => 'boolean' ),
							'title'        => $string,
							'subtitle'     => $string,
							'value_format' => $string + array( 'enum' => array( 'number', 'currency', 'percent', 'compact' ) ),
							'table'        => array( 'type' => 'boolean' ),
							'theme'        => $string + array( 'enum' => array( 'dark', 'light' ) ),
							'width'        => array(
								'type'    => 'integer',
								'minimum' => 1,
								'maximum' => 8192,
							),
						),
					),
					'output_schema'       => array(
						'type'       => 'object',
						'properties' => array(
							'success'  => array( 'type' => 'boolean' ),
							'path'     => $string,
							'warnings' => $list,
							'labels'   => $list,
							'series'   => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array(
										'label'  => $string,
										'values' => array(
											'type'  => 'array',
											'items' => array( 'type' => array( 'number', 'null' ) ),
										),
									),
								),
							),
							'error'    => $string,
						),
					),
					'execute_callback'    => array( self::class, 'execute' ),
					'permission_callback' => array( Intelligence_Capabilities::class, 'can_read' ),
					'meta'                => array(
						'show_in_rest' => true,
						'mcp'          => array( 'public' => true ),
					),
				)
			);
		};
		if ( doing_action( 'wp_abilities_api_init' ) || did_action( 'wp_abilities_api_init' ) ) {
			$register();
		} else {
			add_action( 'wp_abilities_api_init', $register );
		}
	}

	/** Read, shape and render one chart, preserving read failures as-is. */
	public static function execute( array $input ): array|WP_Error {
		$read     = Intelligence_ReadAbility::execute( $input );
		$items    = $read['items'] ?? array( $read );
		$warnings = array();
		foreach ( $items as $item ) {
			if ( empty( $item['success'] ) ) {
				return $item;
			}
			if ( ! empty( $item['metadata']['truncated'] ) ) {
				$warnings[] = sprintf( 'Source result truncated: %s.', $item['ref'] );
			}
		}
		$chart = Intelligence_Chart_Data::shape( $items, $input );
		if ( is_wp_error( $chart ) ) {
			return $chart;
		}

		$renderer = wp_has_ability( 'datamachine/render-chart' ) ? wp_get_ability( 'datamachine/render-chart' ) : null;
		if ( ! $renderer ) {
			return new WP_Error( 'chart_renderer_unavailable', 'Data Machine’s render-chart ability is unavailable. Update Data Machine.' );
		}

		// Source data may be internal, so the renderer must not publish a copy.
		$render_input = $chart + array( 'output' => 'private' );
		foreach ( array( 'type', 'stacked', 'title', 'subtitle', 'value_format', 'table', 'theme', 'width' ) as $field ) {
			if ( isset( $input[ $field ] ) ) {
				$render_input[ $field ] = $input[ $field ];
			}
		}
		// Keep the default series name in the response but out of the legend.
		if ( 1 === count( $chart['series'] ) && ! isset( $input['labels'][0] ) ) {
			$render_input['series'][0]['label'] = '';
		}
		if ( $warnings ) {
			$render_input['note'] = 'Partial data: source result truncated';
		}

		$result = $renderer->execute( $render_input );
		if ( is_wp_error( $result ) ) {
			return $result;
		}
		$paths = is_array( $result ) ? ( $result['file_paths'] ?? null ) : null;
		$path  = is_array( $paths ) ? ( $paths[0] ?? null ) : null;
		if ( ! is_string( $path ) || '' === $path ) {
			return new WP_Error( 'chart_render_failed', 'Data Machine returned no chart image.' );
		}

		$render_warnings = $result['warnings'] ?? array();
		if ( ! empty( $result['dropped_fields'] ) ) {
			wp_delete_file( $path );
			return new WP_Error( 'chart_block_dropped', 'Data Machine could not draw the chart.', $render_warnings );
		}

		return array(
			'success'  => true,
			'path'     => $path,
			'warnings' => array_merge( $warnings, is_array( $render_warnings ) ? array_filter( $render_warnings, 'is_string' ) : array() ),
		) + $chart;
	}
}
