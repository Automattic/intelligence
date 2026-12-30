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

		$renderer = wp_get_ability( 'datamachine/render-image-template' );
		if ( ! $renderer ) {
			return new WP_Error( 'chart_renderer_unavailable', 'Data Machine’s render-image-template ability is unavailable.' );
		}
		if ( ! function_exists( 'imagecreatetruecolor' ) || ! function_exists( 'imagettfbbox' ) ) {
			return new WP_Error( 'chart_renderer_unavailable', 'The chart renderer requires PHP GD with FreeType.' );
		}

		$result = self::render( $renderer, self::stack( $chart, $input, (bool) $warnings ) );
		if ( is_wp_error( $result ) ) {
			return 'template_not_found' === $result->get_error_code()
				? new WP_Error( 'chart_renderer_unavailable', 'Data Machine’s stack chart is unavailable. Update Data Machine.' )
				: $result;
		}
		if ( ! empty( $result['dropped_fields'] ) ) {
			if ( ! empty( $result['file_paths'][0] ) ) {
				wp_delete_file( $result['file_paths'][0] );
			}
			return new WP_Error( 'chart_block_dropped', 'Data Machine could not draw the stack chart. Update Data Machine if the chart block is unavailable.', $result['warnings'] ?? array() );
		}
		if ( empty( $result['file_paths'][0] ) ) {
			return new WP_Error( 'chart_render_failed', 'Data Machine returned no chart image.' );
		}

		return array(
			'success'  => true,
			'path'     => $result['file_paths'][0],
			'warnings' => array_merge( $warnings, $result['warnings'] ?? array() ),
		) + $chart;
	}

	/** Keep the renderer's publication copy outside uploads; only return its temporary PNG. */
	private static function render( WP_Ability $renderer, array $stack ): array|WP_Error {
		$directory = trailingslashit( sys_get_temp_dir() ) . 'intelligence-chart-' . wp_generate_uuid4();
		// phpcs:ignore WordPress.WP.AlternativeFunctions.file_system_operations_mkdir -- The temporary directory must be created with owner-only access.
		if ( ! mkdir( $directory, 0700 ) ) {
			return new WP_Error( 'chart_storage_failed', 'Could not create private chart staging.' );
		}
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-base.php';
		require_once ABSPATH . 'wp-admin/includes/class-wp-filesystem-direct.php';
		$filesystem = new WP_Filesystem_Direct( null );
		$uploads    = static function ( array $upload ) use ( $directory ): array {
			$upload['basedir'] = $directory;
			$upload['path']    = $directory;
			return $upload;
		};
		add_filter( 'upload_dir', $uploads, PHP_INT_MAX );
		try {
			$result = $renderer->execute( array(
				'template_id' => 'stack',
				'data'        => $stack,
			) );
			if ( ! is_wp_error( $result ) && ! empty( $result['file_paths'][0] ) && ! $filesystem->chmod( $result['file_paths'][0], 0600 ) ) {
				wp_delete_file( $result['file_paths'][0] );
				return new WP_Error( 'chart_storage_failed', 'Could not protect the temporary chart image.' );
			}
			return $result;
		} finally {
			remove_filter( 'upload_dir', $uploads, PHP_INT_MAX );
			$filesystem->rmdir( $directory, true );
		}
	}

	/** Use the same labels and raw values for the chart, optional table and response. */
	private static function stack( array $chart, array $input, bool $truncated ): array {
		$light    = 'light' === ( $input['theme'] ?? 'dark' );
		$color    = $light ? '#182630' : '#f0f4f8';
		$muted    = $light ? '#465b69' : '#b8c5d1';
		$rule     = $light ? '#d5dee6' : '#425364';
		$format   = $input['value_format'] ?? 'number';
		$currency = 'compact' === $format ? '' : '$';
		$text     = array(
			'type'  => 'text',
			'color' => $color,
			'fit'   => true,
			'wrap'  => false,
		);
		$blocks   = array(
			array(
				'type'  => 'row',
				'items' => array(
					$text + array(
						'text' => $input['title'] ?? 'Data chart',
						'size' => 38,
						'font' => 'heading',
					),
				),
			),
			array(
				'type'        => 'chart',
				'kind'        => $input['type'] ?? 'bar',
				'stacked'     => $input['stacked'] ?? false,
				'height'      => 340,
				'size'        => 18,
				'gap_before'  => 28,
				'format'      => $format,
				'currency'    => $currency,
				'color'       => $color,
				'muted_color' => $muted,
				'rule_color'  => $rule,
			) + $chart,
		);
		if ( ! empty( $input['table'] ) ) {
			$columns = array(
				array(
					'key'   => 'label',
					'label' => 'Label',
					'bold'  => true,
				),
			);
			$rows    = array_map( static fn( string $label ): array => array( 'label' => $label ), $chart['labels'] );
			foreach ( $chart['series'] as $i => $series ) {
				$key       = 'series_' . $i;
				$columns[] = array(
					'key'    => $key,
					'label'  => $series['label'],
					'align'  => 'right',
					'format' => $format,
				);
				foreach ( $series['values'] as $j => $value ) {
					$rows[ $j ][ $key ] = $value;
				}
			}
			$blocks[] = array(
				'type'        => 'table',
				'columns'     => $columns,
				'rows'        => $rows,
				'gap_before'  => 24,
				'currency'    => $currency,
				'color'       => $color,
				'muted_color' => $muted,
				'rule_color'  => $rule,
			);
		}
		$notes = array();
		if ( ! empty( $input['subtitle'] ) ) {
			$notes[] = array(
				'text'       => $input['subtitle'],
				'color'      => $muted,
				'size'       => 22,
				'gap_before' => 6,
			) + $text;
		}
		if ( $truncated ) {
			$notes[] = array(
				'text'       => 'Partial data: source result truncated',
				'color'      => $light ? '#854000' : '#ffcd88',
				'size'       => 22,
				'gap_before' => 12,
			) + $text;
		}
		array_splice( $blocks, 1, 0, $notes );

		return array(
			'width'      => $input['width'] ?? 1080,
			'height'     => 'auto',
			'background' => $light ? '#eaf0f5' : '#101922',
			'padding'    => 34,
			'blocks'     => array(
				array(
					'type'         => 'card',
					'background'   => $light ? '#ffffff' : '#1c2936',
					'border_color' => $rule,
					'padding'      => 36,
					'blocks'       => $blocks,
				),
			),
		);
	}
}
