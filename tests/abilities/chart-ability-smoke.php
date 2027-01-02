<?php
/**
 * Exercise the public chart ability with real WordPress and Data Machine.
 *
 * @package Intelligence\Tests
 */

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
if ( ! $chart_ability || ! wp_get_ability( 'datamachine/render-chart' ) ) {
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

$chart_result = $chart_ability->execute( array( 'ref' => 'example:crowded' ) );
$chart_assert(
	is_wp_error( $chart_result ) && 'invalid_chart_data' === $chart_result->get_error_code() && str_contains( $chart_result->get_error_message(), 'Chart is too crowded' ),
	'Expected Data Machine’s crowded chart error and message.'
);

$chart_render_input = array();
$chart_capture      = static function ( string $name, array $input ) use ( &$chart_render_input ): void {
	if ( 'datamachine/render-chart' === $name ) {
		$chart_render_input = $input;
	}
};
add_action( 'wp_before_execute_ability', $chart_capture, 10, 2 );

$chart_render = static function ( array $input ) use ( $chart_ability, $chart_assert ): array {
	$result = $chart_ability->execute( $input );
	$chart_assert( ! is_wp_error( $result ), is_wp_error( $result ) ? $result->get_error_message() : '' );
	$chart_assert( ! empty( $result['success'] ) && is_file( $result['path'] ), 'Expected a rendered file.' );
	return $result;
};

$chart_uploads   = trailingslashit( wp_upload_dir()['basedir'] );
$chart_published = list_files( $chart_uploads );
$chart_result    = $chart_render( array( 'ref' => 'example:daily-active' ) );
try {
	$chart_assert( list_files( $chart_uploads ) === $chart_published, 'Charts of internal data must not be published to uploads.' );
	$chart_assert( array( '2026-05-02', '2026-05-03' ) === $chart_result['labels'], 'Date labels must remain full and be ordered oldest first.' );
	$chart_assert( $chart_result['labels'] === $chart_render_input['labels'], 'Data Machine must receive the full date labels.' );
	$chart_assert( 'value' === $chart_result['series'][0]['label'] && '' === $chart_render_input['series'][0]['label'], 'Keep the default name in the response but not the legend.' );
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
	$chart_assert( array( '2026-05-01', '2026-05-02', '2026-05-03' ) === $chart_result['labels'], 'Expected all full dates in the merged series.' );
	$chart_assert( array( 'Active', 'New' ) === array_column( $chart_result['series'], 'label' ), 'Expected the supplied series names.' );
	$chart_assert( array( array( null, 179, 160 ), array( 28, 34, null ) ) === array_column( $chart_result['series'], 'values' ), 'Missing values must stay gaps.' );
} finally {
	wp_delete_file( $chart_result['path'] );
}

$chart_result = $chart_render(
	array(
		'ref'    => 'example:orders',
		'labels' => array( 'Orders' ),
		'table'  => true,
		'width'  => 800,
	)
);
try {
	$chart_assert( array( 'a', 'b' ) === $chart_result['labels'], 'Column and row envelopes must preserve category order.' );
	$chart_assert( array( 3, 5.5 ) === $chart_result['series'][0]['values'], 'Column and row envelopes must preserve fractional values.' );
	$chart_assert( in_array( 'Source result truncated: example:orders.', $chart_result['warnings'], true ), 'Expected a truncation warning.' );
	$chart_image = imagecreatefrompng( $chart_result['path'] );
	$chart_assert( $chart_image && 800 === imagesx( $chart_image ), 'Expected a PNG with the requested width.' );
	$chart_assert( 'Orders' === $chart_render_input['series'][0]['label'], 'An explicitly named single series must keep its legend entry.' );
	$chart_assert( 'Partial data: source result truncated' === $chart_render_input['note'], 'Truncation must be sent to the renderer as a note.' );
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

remove_action( 'wp_before_execute_ability', $chart_capture );
echo "Chart ability behavior passed.\n";
