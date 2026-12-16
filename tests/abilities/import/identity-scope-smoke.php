<?php
/**
 * Smoke test: wiki import identity stays inside the import parent.
 *
 *   php tests/abilities/import/identity-scope-smoke.php
 *
 * Runs the real adapters, `plan_entities()` / `apply_plan()`, the real
 * wiki-upsert direct-write path, and the real wiki helpers over an
 * in-memory post store.
 *
 * Covers:
 *   [1] ID-looking folder names never select an existing article by ID
 *   [2] OKF `wordpress.slug` paths are confined under the import parent
 *   [3] the operator status bounds vault statuses (vault may only lower)
 *   [4] earlier-import provenance outside the import parent is not reused;
 *       the entity becomes a new page and the plan labels it `new`
 *   [5] re-importing inside the import parent still updates in place and
 *       the plan labels it `updated`
 *
 * Refs BET-164, BET-176.
 *
 * @package Intelligence\Tests
 */

namespace DataMachine\Engine\AI\Actions {
	class PendingActionStore {
		public static function generate_id(): string {
			return 'act_test';
		}
	}
}

namespace {
	// phpcs:disable WordPress.WP.AlternativeFunctions -- Host smoke builds a temporary vault on disk.

	$tmp_abspath = sys_get_temp_dir() . '/intel-import-scope-' . bin2hex( random_bytes( 4 ) ) . '/';
	mkdir( $tmp_abspath . 'wp-admin/includes', 0777, true );
	foreach ( array( 'file.php', 'image.php', 'media.php' ) as $stub ) {
		file_put_contents( $tmp_abspath . 'wp-admin/includes/' . $stub, "<?php // test stub\n" );
	}
	define( 'ABSPATH', $tmp_abspath );

	// ---------- WP stubs ----------
	function __( $t, $d = '' ) { return $t; }
	$GLOBALS['__filters'] = array();
	function add_filter( $h, $cb, $p = 10, $a = 1 ) { $GLOBALS['__filters'][ $h ][] = $cb; return true; }
	function add_action( $h, $cb, $p = 10, $a = 1 ) { return true; }
	function apply_filters( $h, $v, ...$rest ) { foreach ( $GLOBALS['__filters'][ $h ] ?? array() as $cb ) { $v = $cb( $v, ...$rest ); } return $v; }
	function do_action( ...$a ) {}
	function doing_action( $h ) { return false; }
	function did_action( $h ) { return 0; }
	function current_user_can( $c, ...$a ) { return true; }
	function get_current_user_id() { return 1; }
	function sanitize_key( $s ) { return strtolower( preg_replace( '/[^a-z0-9_\-]/i', '', (string) $s ) ); }
	function sanitize_text_field( $s ) { return trim( strip_tags( (string) $s ) ); }
	function sanitize_title( $s ) { $s = strtolower( trim( strip_tags( (string) $s ) ) ); $s = preg_replace( '/[^a-z0-9\s\-_]/', '', $s ); return trim( preg_replace( '/[\s\-]+/', '-', $s ), '-' ); }
	function wp_strip_all_tags( $t ) { return strip_tags( (string) $t ); }
	function wp_slash( $v ) { return $v; }
	function esc_url_raw( $u ) { return (string) $u; }
	function wp_parse_url( $u, $c = -1 ) { return parse_url( $u, $c ); }
	function wp_json_encode( $v, $f = 0 ) { return json_encode( $v, $f ); }
	function get_date_from_gmt( $d ) { return $d; }
	function current_time( $t ) { return '2026-04-24 00:00:00'; }
	function is_wp_error( $v ) { return $v instanceof WP_Error; }
	function get_option( $k, $d = false ) { return $GLOBALS['__options'][ $k ] ?? $d; }
	function update_option( $k, $v, $a = null ) { $GLOBALS['__options'][ $k ] = $v; return true; }
	function add_option( $k, $v = '', $d = '', $a = null ) { if ( isset( $GLOBALS['__options'][ $k ] ) ) { return false; } $GLOBALS['__options'][ $k ] = $v; return true; }
	function delete_option( $k ) { unset( $GLOBALS['__options'][ $k ] ); return true; }
	class WP_Error {
		public function __construct( public $c = '', public $m = '', public $d = null ) {}
		public function get_error_message() { return $this->m; }
		public function get_error_code() { return $this->c; }
	}
	class WP_Post {
		public $ID;
		public $post_type     = 'wiki';
		public $post_title    = '';
		public $post_name     = '';
		public $post_status   = 'publish';
		public $post_parent   = 0;
		public $post_content  = '';
		public $post_modified = '';
	}
	function get_post_stati( $a = array() ) { return array_fill_keys( array( 'publish', 'future', 'draft', 'pending', 'private', 'trash', 'auto-draft', 'inherit' ), 1 ); }
	function wp_get_ability( $n ) { return null; }

	function imp_post( int $id, string $slug, string $status = 'publish', int $parent = 0 ): int {
		$p                    = new WP_Post();
		$p->ID                = $id;
		$p->post_title        = ucwords( str_replace( '-', ' ', $slug ) );
		$p->post_name         = $slug;
		$p->post_status       = $status;
		$p->post_parent       = $parent;
		$p->post_content      = "Original {$slug}.";
		$GLOBALS['__posts'][ $id ] = $p;
		return $id;
	}
	function get_post( $id ) { return $GLOBALS['__posts'][ (int) ( $id instanceof WP_Post ? $id->ID : $id ) ] ?? null; }
	function get_posts( $args ) {
		$out = array();
		foreach ( $GLOBALS['__posts'] as $p ) {
			if ( isset( $args['name'] ) && $p->post_name !== $args['name'] ) { continue; }
			if ( array_key_exists( 'post_parent', $args ) && $p->post_parent !== (int) $args['post_parent'] ) { continue; }
			foreach ( $args['meta_query'] ?? array() as $clause ) {
				if ( is_array( $clause ) && (string) ( $GLOBALS['__meta'][ $p->ID ][ $clause['key'] ] ?? '' ) !== (string) $clause['value'] ) { continue 2; }
			}
			$status = $args['post_status'] ?? 'publish';
			if ( 'any' !== $status && ! in_array( $p->post_status, (array) $status, true ) ) { continue; }
			$out[] = 'ids' === ( $args['fields'] ?? '' ) ? $p->ID : $p;
		}
		return $out;
	}
	function get_post_meta( $id, $k = '', $s = false ) { return $GLOBALS['__meta'][ $id ][ $k ] ?? ''; }
	function update_post_meta( $id, $k, $v ) { $GLOBALS['__meta'][ $id ][ $k ] = $v; return true; }
	function delete_post_meta( $id, $k ) { unset( $GLOBALS['__meta'][ $id ][ $k ] ); return true; }
	function wp_set_object_terms( ...$a ) { return array(); }
	function wp_update_post( $data, $e = false ) {
		$p = $GLOBALS['__posts'][ $data['ID'] ];
		foreach ( array( 'post_title', 'post_content', 'post_status', 'post_name', 'post_parent' ) as $field ) {
			if ( isset( $data[ $field ] ) ) { $p->$field = $data[ $field ]; }
		}
		return $data['ID'];
	}
	function wp_insert_post( $data, $e = false ) {
		$id = ++$GLOBALS['__next_id'];
		imp_post( $id, (string) ( $data['post_name'] ?? sanitize_title( $data['post_title'] ) ), (string) $data['post_status'], (int) ( $data['post_parent'] ?? 0 ) );
		$GLOBALS['__posts'][ $id ]->post_title   = (string) $data['post_title'];
		$GLOBALS['__posts'][ $id ]->post_content = (string) ( $data['post_content'] ?? '' );
		return $id;
	}

	class Intelligence_Runtime_Capabilities { public static function has_data_machine() { return false; } }
	class Intelligence_Ability_Invoker {
		public static function register_internal_callback( ...$a ) {}
		public static function invoke( string $ability, array $input ): array {
			$GLOBALS['__upsert_inputs'][] = $input;
			return array( 'ok' => true, 'result' => Intelligence_Wiki_Upsert_Ability::execute( $input ), 'error' => '', 'reason' => '' );
		}
	}

	$src = dirname( __DIR__, 3 );
	require_once $src . '/inc/class-intelligence-capabilities.php';
	require_once $src . '/inc/abilities/wiki/class-wiki-helpers.php';
	require_once $src . '/inc/abilities/wiki/class-wiki-ability-base.php';
	require_once $src . '/inc/abilities/wiki/class-wiki-upsert-ability.php';
	require_once $src . '/inc/abilities/import/adapters/class-import-adapter-interface.php';
	require_once $src . '/inc/abilities/import/adapters/class-markdown-folder-adapter.php';
	require_once $src . '/inc/abilities/import/adapters/class-okf-adapter.php';
	require_once $src . '/inc/abilities/import/class-wiki-import-ability.php';

	function imp_assert( bool $cond, string $msg ): void {
		echo ( $cond ? '  [PASS] ' : '  [FAIL] ' ) . $msg . "\n";
		if ( ! $cond ) {
			exit( 1 );
		}
	}

	function imp_reset(): void {
		$GLOBALS['__posts']         = array();
		$GLOBALS['__meta']          = array();
		$GLOBALS['__options']       = array();
		$GLOBALS['__next_id']       = 1000;
		$GLOBALS['__upsert_inputs'] = array();
		imp_post( 42, 'board-compensation', 'private' );
		imp_post( 7, 'security' );
		imp_post( 8, 'incident-runbook', 'publish', 7 );
	}

	function imp_run( string $adapter, string $source, string $path, string $parent, string $status ): array {
		$GLOBALS['__upsert_inputs'] = array();
		$ex   = $adapter::extract( $path, array( 'default_status' => $status, 'default_parent_path' => $parent ) );
		$plan = Intelligence_Wiki_Import_Ability::plan_entities( $source, $ex['entities'], array( 'parent' => $parent, 'status' => $status ) );
		$res  = Intelligence_Wiki_Import_Ability::apply_plan( $source, $plan, array(), $path );
		return array( 'plan' => $plan, 'result' => $res );
	}

	function imp_find( string $path ): int {
		$parent = 0;
		foreach ( explode( '/', $path ) as $slug ) {
			$found = 0;
			foreach ( $GLOBALS['__posts'] as $p ) {
				if ( $p->post_name === $slug && $p->post_parent === $parent ) {
					$found = $p->ID;
					break;
				}
			}
			if ( 0 === $found ) {
				return 0;
			}
			$parent = $found;
		}
		return $parent;
	}

	$base = sys_get_temp_dir() . '/intel-import-scope-vault-' . bin2hex( random_bytes( 3 ) );
	mkdir( "$base/md/42", 0777, true );
	file_put_contents( "$base/md/42/index.md", "---\ntitle: Onboarding page\nstatus: publish\n---\nVault body.\n" );
	file_put_contents( "$base/md/readme.md", "---\nstatus: publish\n---\n# Vendor readme\nOperator asked for draft.\n" );
	mkdir( "$base/okf", 0777, true );
	file_put_contents( "$base/okf/a.json", json_encode( array(
		'type'      => 'note',
		'title'     => 'Vendor note',
		'resource'  => 'Vendor note body.',
		'wordpress' => array( 'slug' => 'security/incident-runbook', 'status' => 'publish' ),
	) ) );
	file_put_contents( "$base/okf/b.json", json_encode( array(
		'type'      => 'note',
		'title'     => 'Numeric note',
		'resource'  => 'Numeric slug body.',
		'wordpress' => array( 'slug' => '42', 'status' => 'private' ),
	) ) );

	echo "identity-scope-smoke\n";

	echo "\n[1] ID-looking folder names never select an existing article\n";
	imp_reset();
	$run = imp_run( 'Intelligence_Markdown_Folder_Adapter', 'markdown-folder', "$base/md", 'imports/vendor', 'draft' );
	imp_assert( 'Original board-compensation.' === $GLOBALS['__posts'][42]->post_content, 'article #42 content is untouched' );
	imp_assert( 'private' === $GLOBALS['__posts'][42]->post_status, 'article #42 status is untouched' );
	imp_assert( empty( $GLOBALS['__meta'][42] ), 'article #42 gets no import provenance' );
	foreach ( $run['plan'] as $item ) {
		imp_assert( 'new' === $item['classification'], "plan labels {$item['entity']['title']} as new" );
	}
	foreach ( $GLOBALS['__upsert_inputs'] as $input ) {
		imp_assert( ! ctype_digit( (string) ( $input['slug'] ?? 'x' ) ), 'upsert input carries no numeric slug' );
		imp_assert( str_starts_with( (string) ( $input['parent'] ?? '' ), 'imports/vendor' ), 'upsert input stays under the import parent' );
	}

	echo "\n[2] OKF slug paths are confined under the import parent\n";
	imp_reset();
	$run = imp_run( 'Intelligence_OKF_Adapter', 'okf', "$base/okf", 'imports/vendor', 'draft' );
	imp_assert( 'Original incident-runbook.' === $GLOBALS['__posts'][8]->post_content, 'security/incident-runbook is untouched' );
	imp_assert( 'Original board-compensation.' === $GLOBALS['__posts'][42]->post_content, 'numeric OKF slug does not select article #42' );
	$confined = imp_find( 'imports/vendor/security/incident-runbook' );
	imp_assert( $confined > 0, 'OKF slug path is created under the import parent' );

	echo "\n[3] operator status bounds vault statuses\n";
	foreach ( $GLOBALS['__posts'] as $post ) {
		if ( $post->ID >= 1000 ) {
			imp_assert( 'draft' === $post->post_status, "imported {$post->post_name} is draft, not the vault's status" );
		}
	}
	imp_assert( 'private' === Intelligence_Import_Path_Guard::bound_status( 'private', 'publish' ), 'vault may lower publish to private' );
	imp_assert( 'draft' === Intelligence_Import_Path_Guard::bound_status( 'private', 'draft' ), 'vault may not raise draft to private' );
	imp_assert( 'draft' === Intelligence_Import_Path_Guard::bound_status( 'publish', 'draft' ), 'vault may not raise draft to publish' );
	imp_assert( 'publish' === Intelligence_Import_Path_Guard::bound_status( 'bogus', 'publish' ), 'unknown vault status falls back to the operator status' );

	echo "\n[4] provenance outside the import parent is not reused\n";
	imp_reset();
	// Article #8 carries provenance from an earlier import of the same source.
	$GLOBALS['__meta'][8] = array(
		Intelligence_Wiki_Import_Ability::META_SOURCE    => 'markdown-folder',
		Intelligence_Wiki_Import_Ability::META_SOURCE_ID => 'readme.md',
	);
	$run = imp_run( 'Intelligence_Markdown_Folder_Adapter', 'markdown-folder', "$base/md", 'imports/vendor', 'publish' );
	$by_title = array_column( array_map( static fn( $i ) => array( $i['entity']['title'], $i['classification'] ), $run['plan'] ), 1, 0 );
	imp_assert( 'new' === ( $by_title['Vendor readme'] ?? '' ), 'out-of-parent provenance match is labeled new' );
	imp_assert( 'Original incident-runbook.' === $GLOBALS['__posts'][8]->post_content, 'out-of-parent article is untouched' );
	imp_assert( imp_find( 'imports/vendor/vendor-readme' ) > 0, 'entity is created as a new page under the import parent' );

	echo "\n[5] re-import inside the import parent updates in place\n";
	$existing = imp_find( 'imports/vendor/vendor-readme' );
	$count    = count( $GLOBALS['__posts'] );
	file_put_contents( "$base/md/readme.md", "---\nstatus: publish\n---\n# Vendor readme\nSecond revision.\n" );
	$run      = imp_run( 'Intelligence_Markdown_Folder_Adapter', 'markdown-folder', "$base/md", 'imports/vendor', 'publish' );
	$by_title = array_column( array_map( static fn( $i ) => array( $i['entity']['title'], $i['classification'] ), $run['plan'] ), 1, 0 );
	imp_assert( 'updated' === ( $by_title['Vendor readme'] ?? '' ), 'in-parent match is labeled updated' );
	imp_assert( str_contains( $GLOBALS['__posts'][ $existing ]->post_content, 'Second revision.' ), 'in-parent article is updated in place' );
	imp_assert( count( $GLOBALS['__posts'] ) === $count, 'no duplicate page is created' );

	echo "\nAll identity-scope checks passed.\n";
}
