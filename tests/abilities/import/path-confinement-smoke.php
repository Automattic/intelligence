<?php
/**
 * Smoke test: wiki importers stay inside the vault and only sideload media.
 *
 * Covers:
 *   [1] the shared guard rejects sibling-prefix paths (`/tmp/v-x` for `/tmp/v`)
 *   [2] markdown-folder skips symlinked files/dirs that resolve outside the vault
 *   [3] obsidian skips outside symlinks and collects only allowed media embeds
 *   [4] okf skips outside symlinks and confines `resource.path` reads
 *   [5] the ability confines network-facing imports to allowed import roots
 *   [6] attachment sideload accepts only allowlisted, confined media
 *
 *   php tests/abilities/import/path-confinement-smoke.php
 *
 * @package Intelligence\Tests
 */

// phpcs:disable WordPress.WP.AlternativeFunctions -- Host smoke builds a temporary vault on disk.

$tmp_abspath = sys_get_temp_dir() . '/intel-confine-abspath-' . bin2hex( random_bytes( 4 ) ) . '/';
mkdir( $tmp_abspath . 'wp-admin/includes', 0777, true );
foreach ( array( 'file.php', 'image.php', 'media.php' ) as $stub ) {
	file_put_contents( $tmp_abspath . 'wp-admin/includes/' . $stub, "<?php // test stub\n" );
}
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $tmp_abspath );
}

// ---------- WP stubs ----------
function __( $text, $domain = '' ) {
	unset( $domain );
	return $text;
}
function apply_filters( $hook, $value ) {
	foreach ( $GLOBALS['__filters'][ $hook ] ?? array() as $callback ) {
		$value = $callback( $value );
	}
	return $value;
}
function add_filter( $hook, $callback ) {
	$GLOBALS['__filters'][ $hook ][] = $callback;
	return true;
}
function add_action( ...$args ) {
	unset( $args );
	return true;
}
function doing_action( $hook ) {
	unset( $hook );
	return false;
}
function did_action( $hook ) {
	unset( $hook );
	return 0;
}
function current_user_can( $capability ) {
	unset( $capability );
	return true;
}
function sanitize_key( $key ) {
	return strtolower( (string) preg_replace( '/[^a-z0-9_]/i', '', (string) $key ) );
}
function get_posts( $args ) {
	unset( $args );
	return array();
}
function get_post_meta( $id, $key, $single = false ) {
	unset( $single );
	return $GLOBALS['__post_meta'][ $id ][ $key ] ?? '';
}
function update_post_meta( $id, $key, $value ) {
	$GLOBALS['__post_meta'][ $id ][ $key ] = $value;
	return true;
}
function wp_set_object_terms( ...$args ) {
	unset( $args );
	return array( 1 );
}
function wp_tempnam( $name ) {
	unset( $name );
	return tempnam( sys_get_temp_dir(), 'intel_' );
}
function wp_delete_file( $file ) {
	@unlink( $file ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
}
function media_handle_sideload( $file ) {
	$GLOBALS['__sideloaded'][] = $file['name'];
	@unlink( $file['tmp_name'] ); // phpcs:ignore WordPress.PHP.NoSilencedErrors.Discouraged
	return 5000 + count( $GLOBALS['__sideloaded'] );
}
function wp_get_attachment_url( $id ) {
	return "http://example.test/attachment/{$id}";
}
/**
 * Permissive double: reports the extension's MIME type for anything an
 * unfiltered_html administrator could upload, including markup and script.
 */
function wp_check_filetype_and_ext( $file, $filename ) {
	unset( $file );
	$types = array(
		'png'  => 'image/png',
		'pdf'  => 'application/pdf',
		'html' => 'text/html',
		'htm'  => 'text/html',
		'svg'  => 'image/svg+xml',
		'js'   => 'application/javascript',
		'xml'  => 'application/xml',
		'txt'  => 'text/plain',
	);
	$ext   = strtolower( pathinfo( $filename, PATHINFO_EXTENSION ) );
	return array(
		'ext'             => isset( $types[ $ext ] ) ? $ext : false,
		'type'            => $types[ $ext ] ?? false,
		'proper_filename' => false,
	);
}
function is_wp_error( $value ) {
	return $value instanceof WP_Error;
}
class WP_Error {
	public function get_error_message() {
		return 'error';
	}
}
class Intelligence_Ability_Invoker {
	public static function invoke( string $ability, array $input ): array {
		$GLOBALS['__invoked'][] = array( $ability, $input );
		return array(
			'ok'     => true,
			'result' => array(
				'success' => true,
				'action'  => 'created',
				'article' => array( 'id' => 100 + count( $GLOBALS['__invoked'] ) ),
			),
			'error'  => '',
			'reason' => '',
		);
	}
}

$repo = dirname( __DIR__, 3 );
require_once $repo . '/inc/abilities/wiki/class-wiki-ability-base.php';
require_once $repo . '/inc/abilities/import/adapters/class-import-adapter-interface.php';
require_once $repo . '/inc/abilities/import/adapters/class-markdown-folder-adapter.php';
require_once $repo . '/inc/abilities/import/adapters/class-obsidian-adapter.php';
require_once $repo . '/inc/abilities/import/adapters/class-okf-adapter.php';
require_once $repo . '/inc/abilities/import/class-wiki-import-ability.php';

function confine_assert( bool $cond, string $message ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

function confine_contains_secret( array $entities ): bool {
	foreach ( $entities as $entity ) {
		if ( str_contains( (string) ( $entity['content'] ?? '' ), 'SECRET-OUTSIDE-VAULT' ) ) {
			return true;
		}
	}
	return false;
}

// ---------- Build the vault ----------
$base = sys_get_temp_dir() . '/intel-confine-' . bin2hex( random_bytes( 4 ) );
mkdir( $base );
$base  = (string) realpath( $base );
$vault = $base . '/v';
$evil  = $base . '/v-evil';
mkdir( $vault );
mkdir( $evil );
mkdir( $base . '/secret-dir' );

$png = base64_decode( 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNkYPhfDwAChwGA60e6kgAAAABJRU5ErkJggg==' ); // phpcs:ignore WordPress.PHP.DiscouragedPHPFunctions.obfuscation_base64_decode -- 1x1 PNG fixture.

file_put_contents( $base . '/secret.txt', "SECRET-OUTSIDE-VAULT\n" );
file_put_contents( $base . '/secret-dir/inner.md', "# Inner\nSECRET-OUTSIDE-VAULT\n" );
file_put_contents( $base . '/outside.json', json_encode( array( 'type' => 'note', 'title' => 'Outside', 'resource' => 'SECRET-OUTSIDE-VAULT' ) ) );
file_put_contents( $evil . '/sib.png', $png );

file_put_contents( $vault . '/a.md', "# Alpha\nhi ![[evil.html]] ![[x.svg]] ![[app.js]] ![[pic.png]] ![](../v-evil/sib.png)\n" );
file_put_contents( $vault . '/evil.html', "<p>markup</p>\n" );
file_put_contents( $vault . '/x.svg', "<svg xmlns=\"http://www.w3.org/2000/svg\"/>\n" );
file_put_contents( $vault . '/app.js', "void 0;\n" );
file_put_contents( $vault . '/pic.png', $png );
file_put_contents( $vault . '/doc.json', json_encode( array( 'type' => 'note', 'title' => 'Doc', 'resource' => array( 'path' => 'outside-ref.txt' ) ) ) );
symlink( $base . '/secret.txt', $vault . '/config.md' );
symlink( $base . '/secret.txt', $vault . '/outside-ref.txt' );
symlink( $base . '/outside.json', $vault . '/outside.json' );
symlink( $base . '/secret-dir', $vault . '/linked' );
symlink( $vault . '/a.md', $vault . '/inside.md' );

// =====================================================================
echo "\n[1] guard rejects sibling-prefix paths\n";
confine_assert( ! Intelligence_Import_Path_Guard::is_within( '/tmp/v-evil/x.md', '/tmp/v' ), '/tmp/v-evil is not inside /tmp/v' );
confine_assert( Intelligence_Import_Path_Guard::is_within( '/tmp/v/x.md', '/tmp/v' ), '/tmp/v/x.md is inside /tmp/v' );
confine_assert( null === Intelligence_Import_Path_Guard::confine( $evil . '/sib.png', $vault ), 'sibling vault file is not confined to the vault' );
confine_assert( null === Intelligence_Import_Path_Guard::confine( $vault . '/config.md', $vault ), 'outside symlink target is rejected' );
confine_assert( null !== Intelligence_Import_Path_Guard::confine( $vault . '/inside.md', $vault ), 'in-vault symlink target is allowed' );

// =====================================================================
echo "\n[2] markdown-folder skips outside symlinks\n";
$md     = Intelligence_Markdown_Folder_Adapter::extract( $vault );
$md_ids = array_column( $md['entities'], 'source_id' );
confine_assert( in_array( 'a.md', $md_ids, true ), 'regular note imported' );
confine_assert( in_array( 'inside.md', $md_ids, true ), 'in-vault symlinked note imported' );
confine_assert( ! in_array( 'config.md', $md_ids, true ), 'symlink to outside file imports nothing' );
confine_assert( ! in_array( 'linked/inner.md', $md_ids, true ), 'symlinked outside directory is not walked' );
confine_assert( ! confine_contains_secret( $md['entities'] ), 'no outside content reaches entities' );

// =====================================================================
echo "\n[3] obsidian skips outside symlinks and non-media embeds\n";
$obs     = Intelligence_Obsidian_Adapter::extract( $vault );
$obs_ids = array_column( $obs['entities'], 'source_id' );
confine_assert( ! in_array( 'config.md', $obs_ids, true ), 'symlink to outside file imports nothing' );
confine_assert( ! in_array( 'linked/inner.md', $obs_ids, true ), 'symlinked outside directory is not walked' );
confine_assert( ! confine_contains_secret( $obs['entities'] ), 'no outside content reaches entities' );

$alpha = null;
foreach ( $obs['entities'] as $entity ) {
	if ( 'a.md' === $entity['source_id'] ) {
		$alpha = $entity;
	}
}
confine_assert( is_array( $alpha ), 'alpha note extracted' );
$attached = array_map( 'basename', array_column( $alpha['attachments'], 'local_path' ) );
confine_assert( array( 'pic.png' ) === $attached, '.png embed collected; html/svg/js and sibling-vault embeds skipped' );
confine_assert( str_contains( $alpha['content'], '![[evil.html]]' ), 'skipped html embed left as plain text' );
confine_assert( str_contains( $alpha['content'], '![](../v-evil/sib.png)' ), 'sibling-vault image ref left untouched' );
$discover = Intelligence_Obsidian_Adapter::discover( $vault );
confine_assert( 1 === $discover['attachments'], 'discover counts only allowlisted media (svg excluded)' );

// =====================================================================
echo "\n[4] okf skips outside symlinks and confines resource.path\n";
$okf     = Intelligence_OKF_Adapter::extract( $vault );
$titles  = array_column( $okf['entities'], 'title' );
confine_assert( ! in_array( 'Outside', $titles, true ), 'symlinked outside OKF document imports nothing' );
confine_assert( in_array( 'Doc', $titles, true ), 'in-vault OKF document imported' );
confine_assert( ! confine_contains_secret( $okf['entities'] ), 'resource.path symlink to outside file is not read' );

// =====================================================================
echo "\n[5] ability confines network-facing import paths\n";
add_filter(
	'intelligence_wiki_import_adapters',
	static function ( $adapters ) {
		$adapters['markdown-folder'] = array( 'extract' => array( Intelligence_Markdown_Folder_Adapter::class, 'extract' ) );
		return $adapters;
	}
);
$r = Intelligence_Wiki_Import_Ability::execute( array( 'source' => 'markdown-folder', 'path' => $vault, 'preview' => false ) );
confine_assert( false === $r['success'], 'path outside allowed import roots is rejected' );
confine_assert( str_contains( (string) $r['message'], 'outside the allowed import directories' ), 'rejection explains the import directory restriction' );
confine_assert( empty( $GLOBALS['__invoked'] ), 'nothing written for a rejected path' );

$GLOBALS['__filters']['intelligence_wiki_import_allowed_roots'] = array(
	static function ( $roots ) use ( $vault ) {
		$roots[] = $vault;
		return $roots;
	},
);
$r = Intelligence_Wiki_Import_Ability::execute( array( 'source' => 'markdown-folder', 'path' => $evil, 'preview' => false ) );
confine_assert( false === $r['success'], 'sibling-prefix directory of an allowed root is rejected' );

$r = Intelligence_Wiki_Import_Ability::execute( array( 'source' => 'markdown-folder', 'path' => $vault, 'preview' => false ) );
confine_assert( true === $r['success'], 'path inside an allowed import root imports' );

unset( $GLOBALS['__filters']['intelligence_wiki_import_allowed_roots'] );
$GLOBALS['__invoked'] = array();
$r                    = Intelligence_Wiki_Import_Ability::execute_trusted( array( 'source' => 'markdown-folder', 'path' => $vault, 'preview' => false ) );
confine_assert( true === $r['success'], 'trusted server-side entry point may import any readable directory' );
$r = Intelligence_Wiki_Import_Ability::execute( array( 'source' => 'markdown-folder', 'path' => $vault, 'preview' => false ) );
confine_assert( false === $r['success'], 'trusted flag does not persist past the trusted call' );

// =====================================================================
echo "\n[6] sideload accepts only allowlisted, confined media\n";
$GLOBALS['__sideloaded'] = array();
$attachments             = array();
foreach ( array( 'evil.html', 'x.svg', 'app.js', 'pic.png' ) as $name ) {
	$attachments[] = array(
		'local_path'      => $vault . '/' . $name,
		'target_filename' => $name,
	);
}
$attachments[] = array(
	'local_path'      => $evil . '/sib.png',
	'target_filename' => 'sib.png',
);
$attachments[] = array(
	'local_path'      => $vault . '/evil.html',
	'target_filename' => 'renamed.png',
);
$plan = array(
	array(
		'entity'         => array(
			'source_id'   => 'a.md',
			'source_hash' => 'h',
			'title'       => 'Alpha',
			'content'     => 'body',
			'parent_path' => '',
			'status'      => 'publish',
			'attachments' => $attachments,
		),
		'existing_id'    => null,
		'classification' => 'new',
	),
);
Intelligence_Wiki_Import_Ability::apply_plan( 'obsidian', $plan, array(), $vault );
confine_assert( array( 'pic.png' ) === $GLOBALS['__sideloaded'], 'only the .png inside the vault is sideloaded' );

/**
 * Remove a temp tree without following symlinks.
 *
 * @param string $path Path to remove.
 */
function confine_rm( string $path ): void {
	if ( is_link( $path ) || is_file( $path ) ) {
		unlink( $path );
		return;
	}
	if ( ! is_dir( $path ) ) {
		return;
	}
	foreach ( scandir( $path ) as $entry ) {
		if ( '.' !== $entry && '..' !== $entry ) {
			confine_rm( $path . '/' . $entry );
		}
	}
	rmdir( $path );
}
confine_rm( $base );
confine_rm( $tmp_abspath );

echo "\n=== path-confinement-smoke: ALL PASS ===\n";
