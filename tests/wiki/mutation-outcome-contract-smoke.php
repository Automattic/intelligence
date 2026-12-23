<?php
/**
 * Contract coverage for caller-visible wiki write outcomes.
 *
 * Run: php tests/wiki/mutation-outcome-contract-smoke.php
 */

define( 'ABSPATH', __DIR__ );

function __( string $text, string $domain = '' ): string { return $text; }

class WP_Error {
	private string $code;
	private string $message;
	private array $data;
	public function __construct( string $code, string $message, array $data = array() ) { $this->code = $code; $this->message = $message; $this->data = $data; }
	public function get_error_code(): string { return $this->code; }
	public function get_error_message(): string { return $this->message; }
	public function get_error_data( string $code = '' ): array { return $this->data; }
}
function is_wp_error( $value ): bool { return $value instanceof WP_Error; }
class WP_Post { public int $ID; public int $post_parent = 0; public string $post_title = 'Article'; public string $post_content = ''; public string $post_name = 'article'; public string $post_modified = ''; }
$GLOBALS['wiki_mutation_posts'] = array();
$GLOBALS['wiki_mutation_error'] = null;
function get_post( int $id ) { return $GLOBALS['wiki_mutation_posts'][ $id ] ?? null; }
function wp_update_post( array $data, bool $wp_error = false ) {
	if ( $GLOBALS['wiki_mutation_error'] ) { return $GLOBALS['wiki_mutation_error']; }
	$post = get_post( (int) $data['ID'] );
	foreach ( $data as $key => $value ) { if ( property_exists( $post, $key ) ) { $post->$key = $value; } }
	return $post->ID;
}
function wp_insert_post( array $data, bool $wp_error = false ) { return $GLOBALS['wiki_mutation_error'] ?: 1; }
function wp_trash_post( int $id ) { return $GLOBALS['wiki_mutation_error'] ?: get_post( $id ); }
function get_posts( array $args ): array { return array(); }
function wp_strip_all_tags( string $value ): string { return strip_tags( $value ); }
class Intelligence_Wiki_Helpers {
	public static function is_withheld( int $post_id ): bool { return false; }
	public static function resolve_article_id( string $slug ) { return isset( $GLOBALS['wiki_mutation_posts'][ (int) $slug ] ) ? (int) $slug : new WP_Error( 'not_found', 'Not found' ); }
	public static function format_article( $post ): array { return array( 'id' => $post->ID, 'title' => $post->post_title ); }
	public static function sanitize_write_status( string $status ): ?string { return $status; }
	public static function resolve_write_parent( string $parent ) { return 0; }
	public static function resolve_create_status( array $input ): string { return 'publish'; }
}
abstract class Intelligence_Wiki_Ability_Base {
}

require_once dirname( __DIR__, 2 ) . '/inc/wiki/class-intelligence-wiki-public-read-policy.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-append-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-update-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-patch-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-replace-section-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-create-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-move-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-delete-ability.php';
require_once dirname( __DIR__, 2 ) . '/inc/abilities/wiki/class-wiki-upsert-ability.php';

function outcome_assert( bool $condition, string $message ): void { if ( ! $condition ) { throw new RuntimeException( $message ); } }
function outcome_seed( int $id, string $content ): void { $post = new WP_Post(); $post->ID = $id; $post->post_content = $content; $GLOBALS['wiki_mutation_posts'][ $id ] = $post; }

$update_config = ( new ReflectionMethod( Intelligence_Wiki_Update_Ability::class, 'config' ) )->invoke( null );
outcome_assert( true === $update_config['annotations']['idempotent'] && true === $update_config['annotations']['destructive'], 'wiki update registers idempotent destructive annotations' );
outcome_assert( array( 'rejected', 'committed', 'unknown' ) === $update_config['output_schema']['properties']['outcome']['enum'], 'wiki update registers all durable outcomes in its output schema' );

$unknown = new WP_Error( 'mdi_after_state_not_observed', 'Post-commit observation failed' );
$cases = array(
	array( 'append', static fn() => Intelligence_Wiki_Append_Ability::execute( array( 'slug' => '1', 'content' => 'next' ) ), 'base' ),
	array( 'update', static fn() => Intelligence_Wiki_Update_Ability::execute( array( 'slug' => '1', 'title' => 'Changed' ) ), 'base' ),
	array( 'patch', static fn() => Intelligence_Wiki_Patch_Ability::execute( array( 'slug' => '1', 'find' => 'base', 'replace' => 'next' ) ), 'base' ),
	array( 'replace-section', static fn() => Intelligence_Wiki_Replace_Section_Ability::execute( array( 'slug' => '1', 'heading' => '## Section', 'content' => 'next' ) ), "## Section\nbase" ),
	array( 'create', static fn() => Intelligence_Wiki_Create_Ability::execute( array( 'title' => 'New', 'content' => 'body' ) ), 'base' ),
	array( 'move', static fn() => Intelligence_Wiki_Move_Ability::execute( array( 'slug' => '1', 'parent' => '0' ) ), 'base' ),
	array( 'delete', static fn() => Intelligence_Wiki_Delete_Ability::execute( array( 'slug' => '1' ) ), 'base' ),
);

foreach ( $cases as $case ) {
	list( $name, $execute, $content ) = $case;
	outcome_seed( 1, $content );
	$GLOBALS['wiki_mutation_error'] = $unknown;
	$result = $execute();
	outcome_assert( false === $result['success'], "$name reports failure for an ambiguous write" );
	outcome_assert( 'unknown' === $result['outcome'] && false === $result['retry_safe'], "$name marks ambiguity unknown and unsafe to retry" );
	outcome_assert( 'mdi_after_state_not_observed' === $result['error_code'], "$name preserves the storage error code" );
}

$GLOBALS['wiki_mutation_error'] = null;
outcome_seed( 1, "## Section\nbase" );
foreach ( array(
	static fn() => Intelligence_Wiki_Append_Ability::execute( array( 'slug' => '1', 'content' => 'next' ) ),
	static fn() => Intelligence_Wiki_Patch_Ability::execute( array( 'slug' => '1', 'find' => 'base', 'replace' => 'next' ) ),
	static fn() => Intelligence_Wiki_Replace_Section_Ability::execute( array( 'slug' => '1', 'heading' => '## Section', 'content' => 'next' ) ),
) as $execute ) {
	$result = $execute();
	outcome_assert( 'committed' === $result['outcome'] && false === $result['retry_safe'], 'non-idempotent committed write is explicitly unsafe to repeat' );
}

$explicit = new WP_Error( 'storage', 'Rejected', array( 'mutation_outcome' => array( 'outcome' => 'rejected', 'retry_safe' => true, 'error_code' => 'storage_rejected' ) ) );
$result = Intelligence_Wiki_Mutation_Outcome::from_update_result( $explicit );
outcome_assert( 'rejected' === $result['outcome'] && true === $result['retry_safe'] && 'storage_rejected' === $result['error_code'], 'adapter preserves the future storage outcome payload' );

$committed = new WP_Error( 'storage', 'Committed after observer failure', array( 'mutation_outcome' => array( 'outcome' => 'committed', 'retry_safe' => false, 'error_code' => 'storage_committed', 'operation_id' => 'persist-123' ) ) );
$result = Intelligence_Wiki_Mutation_Outcome::from_update_result( $committed, true );
outcome_assert( true === $result['success'] && false === $result['retry_safe'] && 'storage_committed' === $result['error_code'] && 'persist-123' === $result['operation_id'], 'committed storage payload keeps its safety and metadata' );
outcome_assert( false !== strpos( (string) json_encode( $result ), 'storage_committed' ), 'committed outcome serializes storage metadata' );

$result = Intelligence_Wiki_Mutation_Outcome::from_update_result( 1, false );
outcome_assert( 'committed' === $result['outcome'] && false === $result['retry_safe'], 'non-idempotent committed mutations are not retry safe by default' );

$delegated = Intelligence_Wiki_Mutation_Outcome::from_delegated_result( array( 'success' => true, 'mutation_outcome' => array( 'outcome' => 'committed', 'retry_safe' => false, 'error_code' => 'delegate_committed', 'operation_id' => 'delegate-1' ) ), true );
outcome_assert( 'delegate_committed' === $delegated['error_code'] && false === $delegated['retry_safe'] && 'delegate-1' === $delegated['operation_id'], 'delegated upsert outcomes preserve committed metadata' );

$post_effect_failure = new ReflectionMethod( Intelligence_Wiki_Upsert_Ability::class, 'post_effect_failure' );
$result = $post_effect_failure->invoke( null, array( 'success' => true, 'outcome' => 'committed', 'retry_safe' => true ), 'freshness', new WP_Error( 'freshness_write_failed', 'Freshness persistence failed' ) );
outcome_assert( false === $result['success'] && 'unknown' === $result['outcome'] && false === $result['retry_safe'], 'upsert reports unknown when a committed post-effect fails' );
outcome_assert( 'freshness' === $result['operation'] && 'freshness_write_failed' === $result['error_code'] && true === $result['recovery_required'], 'upsert preserves post-effect recovery metadata' );

echo "wiki mutation-outcome-contract-smoke: ALL PASS\n";
