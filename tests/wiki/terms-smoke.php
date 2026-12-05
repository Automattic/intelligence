<?php
/** Generic wiki taxonomy contract. Run: php tests/wiki/terms-smoke.php */
define( 'ABSPATH', __DIR__ );
class WP_Error {
	public function __construct( private string $code, private string $message ) {}
	public function get_error_code() { return $this->code; }
	public function get_error_message() { return $this->message; }
}
function is_wp_error( $v ) { return $v instanceof WP_Error; }
$GLOBALS['taxonomies'] = array();
function register_taxonomy( $name, $type ) { $GLOBALS['taxonomies'][$name] = $type; }
function is_object_in_taxonomy( $type, $name ) { return ( $GLOBALS['taxonomies'][$name] ?? '' ) === $type; }
function get_taxonomy( $name ) { return (object) array( 'cap' => (object) array( 'assign_terms' => 'assign_test', 'manage_terms' => 'manage_test' ) ); }
$GLOBALS['caps'] = array( 'assign_test' => true );
function current_user_can( $cap ) { return ! empty( $GLOBALS['caps'][$cap] ); }
function get_term_by( $field, $value, $tax ) {
	foreach ( $GLOBALS['terms'] as $term ) {
		if ( $term->taxonomy === $tax && ( 'id' === $field ? $term->term_id == $value : $term->slug === $value ) ) { return $term; }
	}
	return false;
}
function wp_insert_term( $slug, $tax ) {
	$id = count( $GLOBALS['terms'] ) + 1;
	$GLOBALS['terms'][] = (object) array( 'term_id' => $id, 'taxonomy' => $tax, 'slug' => $slug, 'name' => $slug );
	return array( 'term_id' => $id );
}
function wp_set_object_terms( $id, $terms, $tax, $append ) {
	$GLOBALS['assigned'][$id][$tax] = $append ? array_values( array_unique( array_merge( $GLOBALS['assigned'][$id][$tax] ?? array(), $terms ) ) ) : $terms;
	return $terms;
}
function get_object_taxonomies( $type ) { return array_keys( $GLOBALS['taxonomies'] ); }
function wp_get_object_terms( $id, $taxes ) {
	return array_values( array_filter( $GLOBALS['terms'], static fn( $t ) => in_array( $t->term_id, $GLOBALS['assigned'][$id][$t->taxonomy] ?? array(), true ) ) );
}
require dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-helpers.php';
function check( $value, $message ) { if ( ! $value ) { throw new Exception( $message ); } }
register_taxonomy( 'wiki_test_terms', 'wiki' );
$GLOBALS['terms'] = array();
wp_insert_term( 'alpha', 'wiki_test_terms' );
wp_insert_term( 'beta', 'wiki_test_terms' );
$h = 'Intelligence_Wiki_Helpers';
$alpha = $h::normalize_terms( 'wiki_test_terms:alpha', true );
check( array( 'wiki_test_terms' => array( 1 ) ) === $alpha, 'shorthand resolves IDs' );
check( $alpha === $h::normalize_terms( '{"wiki_test_terms":["alpha"]}', true ), 'JSON matches shorthand' );
check( $alpha === $h::normalize_terms( array( 'wiki_test_terms' => array( '1' ) ), true ), 'numeric strings resolve IDs' );
check( 'invalid_taxonomy' === $h::normalize_terms( array( 'not_registered' => array( 'alpha' ) ) )->get_error_code(), 'unregistered taxonomy rejected' );
check( 'term_not_found' === $h::normalize_terms( array( 'wiki_test_terms' => array( 'missing' ) ), true )->get_error_code(), 'missing term rejected' );
$GLOBALS['caps']['assign_test'] = false;
check( 'terms_forbidden' === $h::normalize_terms( array( 'wiki_test_terms' => array( 'alpha' ) ), true )->get_error_code(), 'assignment gated' );
check( ! is_wp_error( $h::normalize_terms( array( 'wiki_test_terms' => array( 'alpha' ) ) ) ), 'queries do not require assignment cap' );
$GLOBALS['caps']['assign_test'] = true;
check( 'terms_forbidden' === $h::normalize_terms( array( 'wiki_test_terms' => array( 'missing' ) ), true, true )->get_error_code(), 'creation gated' );
$GLOBALS['caps']['manage_test'] = true;
$missing = $h::normalize_terms( array( 'wiki_test_terms' => array( 'missing' ) ), true, true );
check( 2 === count( $GLOBALS['terms'] ), 'validation does not create terms' );
$h::apply_terms( 10, $alpha, 'replace' );
$h::apply_terms( 10, array( 'wiki_test_terms' => array( 2 ) ), 'merge' );
check( array( 1, 2 ) === $GLOBALS['assigned'][10]['wiki_test_terms'], 'merge keeps terms' );
$h::apply_terms( 10, array( 'wiki_test_terms' => array( 2 ) ), 'replace' );
check( array( 2 ) === $GLOBALS['assigned'][10]['wiki_test_terms'], 'replace removes old terms' );
check( array( 'taxonomy' => 'wiki_test_terms', 'id' => 2, 'slug' => 'beta', 'name' => 'beta' ) === $h::article_terms( 10 )[0], 'output contract' );
$h::apply_terms( 10, $missing, 'merge' );
check( 3 === count( $GLOBALS['terms'] ), 'opted-in creation applies' );
$query = $h::terms_query( $alpha );
check( 'AND' === $query['relation'] && array( 1 ) === $query[0]['terms'], 'AND tax query' );
$h::apply_terms( 10, array( 'wiki_test_terms' => array() ), 'replace' );
check( array() === $h::article_terms( 10 ), 'empty list clears taxonomy' );
echo "wiki terms smoke: passed\n";
