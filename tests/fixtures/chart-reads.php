<?php
/**
 * Invented source reads for chart tests and the CLI documentation examples.
 *
 * Load with WP-CLI's global --require flag on a throwaway WordPress site.
 *
 * @package Intelligence\Tests
 */

$register_chart_reads = static function (): void {
	add_filter(
		'intelligence_pre_read_ref',
		static function ( $result, string $ref ) {
			$bodies = array(
				'example:daily-active' => '{"message":"OK","data":[["2026-05-03","160"],["2026-05-02","179"]]}',
				'example:daily-new'    => '[["2026-05-01",28],["2026-05-02",34]]',
				'example:orders'       => '{"columns":[{"name":"label","type":"varchar(1)"},{"name":"n","type":"integer"}],"rows":[["a",3],["b","5.5"]]}',
				'example:visits'       => '[{"day":"Monday","in_person":36,"online":23},{"day":"Tuesday","in_person":41,"online":35},{"day":"Wednesday","in_person":24,"online":31}]',
				'example:notes'        => '{"message":"Not a table"}',
				'example:text-only'    => '[["a","blue"],["b","green"]]',
			);
			if ( 'example:crowded' === $ref ) {
				$bodies[ $ref ] = wp_json_encode( array_map( static fn( int $n ): array => array( 'Category ' . $n, $n ), range( 1, 101 ) ) );
			}
			if ( 'example:unreadable' === $ref ) {
				return Intelligence_Read_Envelope::error( $ref, 'Source refused the read.' );
			}
			return isset( $bodies[ $ref ] ) ? Intelligence_Read_Envelope::build(
				array(
					'ref'         => $ref,
					'source'      => 'example',
					'body'        => $bodies[ $ref ],
					'body_format' => 'json',
					'metadata'    => array( 'truncated' => in_array( $ref, array( 'example:orders', 'example:visits' ), true ) ),
				)
			) : $result;
		},
		10,
		2
	);
};

if ( ! function_exists( 'add_action' ) ) {
	WP_CLI::add_wp_hook( 'init', $register_chart_reads );
} elseif ( did_action( 'init' ) ) {
	$register_chart_reads();
} else {
	add_action( 'init', $register_chart_reads );
}
