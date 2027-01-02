<?php
/**
 * Exercise the public chart ability with real WordPress and Data Machine.
 *
 * @package Intelligence\Tests
 */

use DataMachine\Abilities\Media\GDRenderer;

require_once ABSPATH . 'wp-admin/includes/plugin.php';
require_once ABSPATH . 'wp-admin/includes/file.php';
foreach ( array( 'data-machine/data-machine.php', 'intelligence/intelligence.php' ) as $chart_plugin ) {
	$chart_activation = activate_plugin( $chart_plugin );
	if ( is_wp_error( $chart_activation ) ) {
		throw new RuntimeException( esc_html( $chart_activation->get_error_message() ) );
	}
}
if ( ! wp_get_ability( 'intelligence/chart' ) ) {
	intelligence_bootstrap();
}
$chart_ability = wp_get_ability( 'intelligence/chart' );
if ( ! $chart_ability || ! wp_get_ability( 'datamachine/render-image-template' ) ) {
	throw new RuntimeException( 'Both real chart and render abilities must be registered.' );
}
require_once dirname( __DIR__ ) . '/fixtures/chart-reads.php';

$chart_assert = static function ( bool $condition, string $message ): void {
	if ( ! $condition ) {
		throw new RuntimeException( esc_html( $message ) );
	}
};
wp_set_current_user( 0 );
$chart_assert( is_wp_error( $chart_ability->execute( array( 'ref' => 'example:daily-active' ) ) ), 'Anonymous readers must be denied.' );
$chart_admin = get_users( array(
	'role'   => 'administrator',
	'number' => 1,
) )[0];
wp_set_current_user( $chart_admin->ID );

foreach ( array(
	'example:notes'     => 'chart_not_tabular',
	'example:text-only' => 'chart_no_numeric_column',
) as $chart_ref => $chart_error ) {
	$chart_result = $chart_ability->execute( array( 'ref' => $chart_ref ) );
	$chart_assert( is_wp_error( $chart_result ) && $chart_error === $chart_result->get_error_code(), 'Unexpected error for ' . $chart_ref );
}
$chart_assert(
	Intelligence_Read_Envelope::error( 'example:unreadable', 'Source refused the read.' ) === $chart_ability->execute( array( 'ref' => 'example:unreadable' ) ),
	'Read errors must pass through unchanged.'
);

// phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged -- Builds with FreeType symbols can still fail the real call.
$chart_has_text = function_exists( 'imagettfbbox' ) && false !== @imagettfbbox( 12, 0, ( new GDRenderer() )->get_font( 'body' ), 'Example' );
$chart_render   = static function ( array $input ) use ( $chart_ability, $chart_assert ): array {
	$result = $chart_ability->execute( $input );
	$chart_assert( ! is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_message() : '' );
	$chart_assert( ! empty( $result['success'] ) && is_file( $result['path'] ), 'Expected a rendered file.' );
	return $result;
};

$chart_uploads   = trailingslashit( wp_upload_dir()['basedir'] );
$chart_published = count( list_files( $chart_uploads ) ?: array() );
$chart_result = $chart_render( array( 'ref' => 'example:daily-active' ) );
try {
	$chart_assert( count( list_files( $chart_uploads ) ?: array() ) === $chart_published, 'Charts of internal data must not be published to uploads.' );
	$chart_assert( array( 'May 2', 'May 3' ) === $chart_result['labels'], 'Date labels must be shortened and ordered oldest first.' );
	$chart_assert( array( 179, 160 ) === $chart_result['series'][0]['values'], 'Numeric strings must become numbers and follow date order.' );
} finally {
	wp_delete_file( $chart_result['path'] );
}

$chart_result = $chart_render(
	array(
		'refs'   => array( 'example:daily-active', 'example:daily-new' ),
		'labels' => array( 'Active', 'New' ),
		'type'   => 'line',
	)
);
try {
	$chart_assert( array( 'May 1', 'May 2', 'May 3' ) === $chart_result['labels'], 'Expected all labels in the merged series.' );
	$chart_assert( array( 'Active', 'New' ) === array_column( $chart_result['series'], 'label' ), 'Expected the supplied series names.' );
	$chart_assert( array( array( null, 179, 160 ), array( 28, 34, null ) ) === array_column( $chart_result['series'], 'values' ), 'Missing values must stay gaps.' );
} finally {
	wp_delete_file( $chart_result['path'] );
}

$chart_result = $chart_render(
	array(
		'ref'   => 'example:orders',
		'table' => true,
		'width' => 800,
	)
);
try {
	$chart_assert( array( 'a', 'b' ) === $chart_result['labels'], 'Column and row envelopes must preserve category order.' );
	$chart_assert( array( 3, 5.5 ) === $chart_result['series'][0]['values'], 'Column and row envelopes must preserve fractional values.' );
	$chart_assert( in_array( 'Source result truncated: example:orders.', $chart_result['warnings'], true ), 'Expected a truncation warning.' );
	$chart_image = imagecreatefrompng( $chart_result['path'] );
	$chart_assert( $chart_image && 800 === imagesx( $chart_image ), 'Expected a PNG with the requested width.' );
	if ( $chart_has_text && $chart_image ) {
		// The amber text is used only by the truncation notice in the dark theme.
		$chart_amber = false;
		for ( $chart_y = 0; $chart_y < 140 && ! $chart_amber; ++$chart_y ) {
			for ( $chart_x = 0; $chart_x < 500; ++$chart_x ) {
				if ( 0xffcd88 === imagecolorat( $chart_image, $chart_x, $chart_y ) ) {
					$chart_amber = true;
					break;
				}
			}
		}
		$chart_assert( $chart_amber, 'The truncation notice must be drawn on the image.' );
	} else {
		echo "[SKIP] Drawn-text assertion requires working FreeType.\n";
	}
} finally {
	wp_delete_file( $chart_result['path'] );
}

$chart_result = $chart_render(
	array(
		'ref'     => 'example:visits',
		'x'       => 'day',
		'y'       => array( 'online', 'in_person' ),
		'stacked' => true,
		'table'   => true,
		'theme'   => 'light',
	)
);
try {
	$chart_assert( array( 'Monday', 'Tuesday', 'Wednesday' ) === $chart_result['labels'], 'Record labels must remain in source order.' );
	$chart_assert( array( 'online', 'in_person' ) === array_column( $chart_result['series'], 'label' ), 'Stacked series must follow the selected column order.' );
	$chart_assert( array( array( 23, 35, 31 ), array( 36, 41, 24 ) ) === array_column( $chart_result['series'], 'values' ), 'Stacked series must retain their original values.' );
	$chart_assert( 0600 === ( fileperms( $chart_result['path'] ) & 0777 ), 'The chart file must be readable only by its owner.' );
} finally {
	wp_delete_file( $chart_result['path'] );
}

echo "Chart ability behavior passed.\n";
