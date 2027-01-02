<?php
/**
 * Shape hydrated JSON tables for the stack chart renderer.
 *
 * @package Intelligence\Read
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

final class Intelligence_Chart_Data {

	/** Join series on their original labels before shortening date labels for display. */
	public static function shape( array $items, array $options ): array|WP_Error {
		$labels = array();
		$series = array();
		$merged = count( $items ) > 1;
		if ( $merged && count( $options['y'] ?? array() ) > 1 ) {
			return new WP_Error( 'chart_invalid_y', 'Choose only one numeric column with y when merging refs.' );
		}
		foreach ( $items as $item ) {
			$ref   = $item['ref'] ?? '';
			$table = self::table( $item['body'] ?? '' );
			if ( null === $table ) {
				return new WP_Error( 'chart_not_tabular', sprintf( 'Read body is not tabular JSON: %s', $ref ) );
			}

			[ $columns, $rows ] = $table;
			$x                  = $options['x'] ?? null;
			$numeric            = array();
			foreach ( $columns as $column ) {
				$cells = array();
				foreach ( $rows as $row ) {
					if ( null !== ( $row[ $column ] ?? null ) ) {
						$cells[] = $row[ $column ];
					}
				}
				if ( $cells && count( $cells ) === count( array_filter( $cells, array( self::class, 'is_number' ) ) ) ) {
					$numeric[] = $column;
				} elseif ( null === $x && array_filter( $cells, 'is_string' ) ) {
					$x = $column;
				}
			}

			$numeric = array_values( array_diff( $numeric, array( $x ) ) );
			$y       = $options['y'] ?? $numeric;
			if ( ! $y || array_diff( $y, $numeric ) ) {
				return new WP_Error( 'chart_no_numeric_column', sprintf( 'No matching numeric column for %s. Check the data or choose one with y.', $ref ) );
			}
			if ( null === $x || ! in_array( $x, $columns, true ) ) {
				return new WP_Error( 'chart_invalid_x', sprintf( 'No matching label column for %s. Choose one with x.', $ref ) );
			}
			if ( $merged ) {
				$y = array_slice( $y, 0, 1 );
			}

			$seen  = array();
			$keyed = array();
			foreach ( $rows as $row ) {
				$label = $row[ $x ] ?? null;
				if ( ! is_string( $label ) && ! self::is_number( $label ) ) {
					continue;
				}
				$label = (string) $label;
				// Repeated labels align by occurrence, without dropping or adding values.
				$occurrence     = $seen[ $label ] ?? 0;
				$seen[ $label ] = $occurrence + 1;
				$key            = $occurrence . ':' . $label;
				$labels[ $key ] = $label;
				$keyed[ $key ]  = $row;
			}

			foreach ( $y as $column ) {
				$points = array();
				foreach ( $keyed as $key => $row ) {
					$value          = $row[ $column ] ?? null;
					$points[ $key ] = null === $value ? null : $value + 0;
				}
				if ( ! array_filter( $points, array( self::class, 'is_number' ) ) ) {
					return new WP_Error( 'chart_no_values', sprintf( 'No values with labels in column %s for %s.', $column, $ref ) );
				}
				$series[] = array(
					'label'  => $options['labels'][ count( $series ) ] ?? ( $merged ? $ref : $column ),
					'points' => $points,
				);
			}
		}

		if ( count( array_filter( $labels, array( self::class, 'is_date' ) ) ) === count( $labels ) ) {
			asort( $labels, SORT_STRING );
			$labels = array_map( static fn( string $date ): string => gmdate( 'M j', (int) strtotime( $date . ' UTC' ) ), $labels );
		}
		$keys = array_keys( $labels );
		return array(
			'labels' => array_values( $labels ),
			'series' => array_map(
				static fn( array $entry ): array => array(
					'label'  => $entry['label'],
					'values' => array_map( static fn( string $key ) => $entry['points'][ $key ] ?? null, $keys ),
				),
				$series
			),
		);
	}

	/** Decode column/row objects, positional pairs, or records without losing JSON object identity. */
	private static function table( string $body ): ?array {
		$data    = json_decode( $body );
		$columns = array();
		if ( $data instanceof stdClass && isset( $data->columns, $data->rows ) ) {
			if ( ! is_array( $data->columns ) ) {
				return null;
			}
			foreach ( $data->columns as $column ) {
				if ( ! is_string( $column->name ?? null ) || '' === $column->name || in_array( $column->name, $columns, true ) ) {
					return null;
				}
				$columns[] = $column->name;
			}
			$data = $data->rows;
		} elseif ( $data instanceof stdClass ) {
			$data = $data->data ?? null;
		}
		if ( ! is_array( $data ) || ! $data ) {
			return null;
		}
		if ( ! $columns && $data[0] instanceof stdClass ) {
			$rows = array();
			foreach ( $data as $row ) {
				if ( ! $row instanceof stdClass ) {
					return null;
				}
				$rows[]   = (array) $row;
				$columns += (array) $row;
			}
			return array( array_map( 'strval', array_keys( $columns ) ), $rows );
		}

		$columns = $columns ? $columns : array( 'label', 'value' );
		$rows    = array();
		foreach ( $data as $row ) {
			if ( ! is_array( $row ) || count( $row ) !== count( $columns ) ) {
				return null;
			}
			$rows[] = array_combine( $columns, $row );
		}
		return array( $columns, $rows );
	}

	/** Ignore non-finite values; the renderer accepts only real numbers. */
	private static function is_number( mixed $value ): bool {
		return is_numeric( $value ) && is_finite( (float) $value );
	}

	/** Recognize unambiguous ISO calendar dates, not relative dates or numeric labels. */
	private static function is_date( string $label ): bool {
		return 1 === preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/D', $label, $parts )
			&& checkdate( (int) $parts[2], (int) $parts[3], (int) $parts[1] );
	}
}
