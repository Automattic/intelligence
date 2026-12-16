<?php
/**
 * Smoke tests for Intelligence_Wiki_Import_Ability.
 *
 * Validates the dispatcher behavior without actually hitting WordPress:
 *
 *   [1]  missing source/path → structured failure
 *   [2]  unknown source key → lists registered adapters in the error
 *   [3]  non-directory path → rejected before adapter call
 *   [4]  empty vault → "nothing to import"
 *   [5]  plan_entities classifies new vs updated vs no_change vs
 *        observation given stubbed existing posts + hashes
 *   [6]  stage_preview envelope returned when preview=true + DM stubs
 *        provide PendingActionHelper
 *   [7]  apply_plan dispatches to wiki-upsert for regular notes and
 *        wiki-observe for daily notes, stamps source_id/hash meta,
 *        and assigns post_tag terms
 *
 *   php tests/abilities/import/ability-smoke.php
 */

namespace DataMachine\Engine\AI\Actions {
	class PendingActionStore {
		public static function generate_id(): string {
			return 'act_' . bin2hex( random_bytes( 8 ) );
		}
	}
	class PendingActionHelper {
		public static function stage( array $args ): array {
			$GLOBALS['__staged'] = $args;
			return array(
				'staged'    => true,
				'action_id' => $args['action_id'] ?? PendingActionStore::generate_id(),
				'kind'      => $args['kind'] ?? '',
				'summary'   => $args['summary'] ?? '',
				'preview'   => $args['preview_data'] ?? array(),
			);
		}
	}
}
namespace DataMachine\Abilities\Content {
	class CanonicalDiffPreview {
		public static function build( array $args ): array {
			return array( 'type' => $args['diff_type'] ?? 'edit', 'summary' => $args['summary'] ?? '' );
		}
	}
}

namespace {

// phpcs:disable WordPress.WP.AlternativeFunctions.file_system_operations_file_put_contents -- Host smoke writes temporary WordPress include stubs outside a WP runtime.

// Create a temp tree with empty wp-admin/includes stubs so
// upload_attachments() can require_once them without fataling.
$tmp_abspath = sys_get_temp_dir() . '/intel-abspath-' . bin2hex( random_bytes( 4 ) ) . '/';
mkdir( $tmp_abspath . 'wp-admin/includes', 0777, true );
foreach ( array( 'file.php', 'image.php', 'media.php' ) as $stub ) {
	file_put_contents( $tmp_abspath . 'wp-admin/includes/' . $stub, "<?php // test stub\n" );
}
if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', $tmp_abspath );
}

// ---------- WP stubs ----------
if ( ! function_exists( '__' ) ) { function __( $t, $_d = '' ) { return $t; } }
if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( $hook, $value ) {
		foreach ( $GLOBALS['__filters'][ $hook ] ?? array() as $cb ) {
			$value = $cb( $value );
		}
		return $value;
	}
}
if ( ! function_exists( 'add_filter' ) ) {
	function add_filter( $hook, $cb, $prio = 10, $args = 1 ) {
		$GLOBALS['__filters'][ $hook ][] = $cb;
		return true;
	}
}
if ( ! function_exists( 'add_action' ) ) {
	function add_action( $hook, $cb, $prio = 10 ) { $GLOBALS['__actions'][ $hook ][] = $cb; return true; }
}
if ( ! function_exists( 'doing_action' ) ) { function doing_action( $h ) { return false; } }
if ( ! function_exists( 'did_action' ) ) { function did_action( $h ) { return 0; } }
if ( ! function_exists( 'wp_register_ability' ) ) { function wp_register_ability( $s, $c ) {} }
if ( ! function_exists( 'current_user_can' ) ) { function current_user_can( $c ) { return true; } }
if ( ! function_exists( 'sanitize_key' ) ) {
	function sanitize_key( $s ) { return strtolower( preg_replace( '/[^a-z0-9_]/i', '', (string) $s ) ?? '' ); }
}
if ( ! function_exists( 'get_posts' ) ) {
	function get_posts( $args ) { return $GLOBALS['__existing_posts'] ?? array(); }
}
if ( ! function_exists( 'get_post_meta' ) ) {
	function get_post_meta( $id, $key, $single = false ) {
		return $GLOBALS['__post_meta'][ $id ][ $key ] ?? '';
	}
}
if ( ! function_exists( 'update_post_meta' ) ) {
	function update_post_meta( $id, $key, $value ) {
		$GLOBALS['__post_meta'][ $id ][ $key ] = $value;
		return true;
	}
}
if ( ! function_exists( 'wp_set_object_terms' ) ) {
	function wp_set_object_terms( $id, $terms, $tax, $append = false ) {
		$GLOBALS['__assigned_terms'][ $id ][ $tax ] = $terms;
		return array( 1 );
	}
}
// Media upload stubs — upload_attachments() dispatches to these for
// attachment sideloading.
$standalone_wp_stubs = ! function_exists( 'wp_insert_post' );
if ( $standalone_wp_stubs && ! function_exists( 'wp_tempnam' ) ) {
	function wp_tempnam( $n ) { return tempnam( sys_get_temp_dir(), 'intel_' ); }
}
if ( $standalone_wp_stubs && ! function_exists( 'media_handle_sideload' ) ) {
	function media_handle_sideload( $file, $parent_item = 0 ) {
		$GLOBALS['__sideloaded'][] = $file;
		return 5000 + count( $GLOBALS['__sideloaded'] );
	}
}
if ( $standalone_wp_stubs && ! function_exists( 'wp_get_attachment_url' ) ) {
	function wp_get_attachment_url( $id ) { return "http://example.test/attachment/{$id}"; }
}

if ( ! function_exists( 'is_wp_error' ) ) { function is_wp_error( $v ) { return $v instanceof \WP_Error; } }
if ( ! class_exists( 'WP_Error' ) ) {
	class WP_Error {
		private string $code; private string $msg;
		public function __construct( $c = '', $m = '' ) { $this->code = $c; $this->msg = $m; }
		public function get_error_message() { return $this->msg; }
	}
}

// ---------- Stub Intelligence_Ability_Invoker ----------
// The dispatcher in class-wiki-import-ability.php calls
// Intelligence_Ability_Invoker::invoke() directly (no defensive
// class_exists guards; the invoker contract is required). The invoker envelope shape is
// { ok: bool, result: mixed, error: string|null, reason: string|null }.
//
// We intercept the two abilities this importer actually dispatches
// (intelligence/wiki-upsert and intelligence/wiki-observe) and record
// the inputs globally so tests can assert on them.
class Intelligence_Ability_Invoker {
	public static function invoke( string $ability, array $input ): array {
		if ( 'intelligence/wiki-upsert' === $ability ) {
			$GLOBALS['__upsert_calls'][] = $input;
			$id = count( $GLOBALS['__upsert_calls'] ) + 100;
			if ( function_exists( 'wp_insert_post' ) ) {
				$post_id = wp_insert_post(
					array(
						'post_title'   => (string) ( $input['title'] ?? 'Imported page' ),
						'post_status'  => 'publish',
						'post_type'    => 'wiki',
						'post_content' => (string) ( $input['content'] ?? '' ),
					),
					true
				);
				if ( ! is_wp_error( $post_id ) ) {
					$id = (int) $post_id;
				}
			}
			return array(
				'ok'     => true,
				'result' => array(
					'success' => true,
					'action'  => 'created',
					'message' => "created {$input['title']}",
					'article' => array(
						'id'    => $id,
						'title' => $input['title'],
						'slug'  => strtolower( preg_replace( '/[^a-z0-9]+/i', '-', $input['title'] ) ),
						'path'  => 'path',
					),
				),
				'error'  => null,
				'reason' => null,
			);
		}
		if ( 'intelligence/wiki-observe' === $ability ) {
			$GLOBALS['__observe_calls'][] = $input;
			$id = 200 + count( $GLOBALS['__observe_calls'] );
			if ( function_exists( 'wp_insert_post' ) ) {
				$post_id = wp_insert_post(
					array(
						'post_title'   => (string) ( $input['title'] ?? 'Observed note' ),
						'post_status'  => 'publish',
						'post_type'    => 'wiki',
						'post_content' => (string) ( $input['content'] ?? '' ),
					),
					true
				);
				if ( ! is_wp_error( $post_id ) ) {
					$id = (int) $post_id;
				}
			}
			return array(
				'ok'     => true,
				'result' => array(
					'success' => true,
					'action'  => 'observed',
					'message' => "observed {$input['title']}",
					'article' => array( 'id' => $id, 'title' => $input['title'] ),
				),
				'error'  => null,
				'reason' => null,
			);
		}
		return array(
			'ok'     => false,
			'result' => null,
			'error'  => "Unexpected ability invoked in smoke: {$ability}",
			'reason' => 'not_registered',
		);
	}
}

// The base class stage_preview() guards on DM classes — we provided stubs
// at the top of this file. Load the base + the dispatcher.
require_once dirname( __DIR__, 2 ) . '/../inc/abilities/wiki/class-wiki-ability-base.php';
require_once dirname( __DIR__, 2 ) . '/../inc/abilities/import/adapters/class-import-adapter-interface.php';
require_once dirname( __DIR__, 2 ) . '/../inc/abilities/import/adapters/class-markdown-folder-adapter.php';
require_once dirname( __DIR__, 2 ) . '/../inc/abilities/import/adapters/class-obsidian-adapter.php';
require_once dirname( __DIR__, 2 ) . '/../inc/abilities/import/adapters/class-okf-adapter.php';
require_once dirname( __DIR__, 2 ) . '/../inc/abilities/import/class-wiki-import-ability.php';

function imp_assert( bool $cond, string $message ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

function imp_seed_existing_import_post( string $source, string $source_id, string $hash ): int {
	if ( function_exists( 'wp_insert_post' ) ) {
		$post_id = wp_insert_post(
			array(
				'post_title'   => 'Existing imported page',
				'post_name'    => 'existing-imported-page-' . substr( md5( $source_id ), 0, 8 ),
				'post_status'  => 'publish',
				'post_type'    => 'wiki',
				'post_content' => 'Existing content.',
			),
			true
		);

		if ( is_wp_error( $post_id ) ) {
			throw new RuntimeException( $post_id->get_error_message() );
		}

		update_post_meta( (int) $post_id, Intelligence_Wiki_Import_Ability::META_SOURCE, $source );
		update_post_meta( (int) $post_id, Intelligence_Wiki_Import_Ability::META_SOURCE_ID, $source_id );
		update_post_meta( (int) $post_id, Intelligence_Wiki_Import_Ability::META_HASH, $hash );
		return (int) $post_id;
	}

	$GLOBALS['__existing_posts'] = array( 42 );
	$GLOBALS['__post_meta'][42][ Intelligence_Wiki_Import_Ability::META_HASH ] = $hash;
	return 42;
}

$VAULT = dirname( __DIR__, 2 ) . '/fixtures/obsidian-vault';
$OKF   = dirname( __DIR__, 2 ) . '/fixtures/okf-corpus';

echo "=== wiki-import ability-smoke ===\n";

// Register the two core adapters via the live filter surface.
add_filter( 'intelligence_wiki_import_adapters', static function ( $adapters ) {
	$adapters['markdown-folder'] = array(
		'label'    => 'Markdown folder',
		'detect'   => array( \Intelligence_Markdown_Folder_Adapter::class, 'detect' ),
		'discover' => array( \Intelligence_Markdown_Folder_Adapter::class, 'discover' ),
		'extract'  => array( \Intelligence_Markdown_Folder_Adapter::class, 'extract' ),
	);
	$adapters['obsidian'] = array(
		'label'    => 'Obsidian vault',
		'detect'   => array( \Intelligence_Obsidian_Adapter::class, 'detect' ),
		'discover' => array( \Intelligence_Obsidian_Adapter::class, 'discover' ),
		'extract'  => array( \Intelligence_Obsidian_Adapter::class, 'extract' ),
	);
	$adapters['okf'] = array(
		'label'    => 'OKF bundle import',
		'detect'   => array( \Intelligence_OKF_Adapter::class, 'detect' ),
		'discover' => array( \Intelligence_OKF_Adapter::class, 'discover' ),
		'extract'  => array( \Intelligence_OKF_Adapter::class, 'extract' ),
	);
	return $adapters;
} );

// Network-facing imports are confined to configured import directories;
// allow the fixture tree and the system temp dir for this smoke.
add_filter( 'intelligence_wiki_import_allowed_roots', static function ( $roots ) {
	$roots[] = dirname( __DIR__, 2 ) . '/fixtures';
	$roots[] = sys_get_temp_dir();
	return $roots;
} );

// =====================================================================
echo "\n[1] missing source/path → failure\n";
$r = Intelligence_Wiki_Import_Ability::execute( array() );
imp_assert( false === $r['success'], 'no input → success=false' );
imp_assert( str_contains( $r['message'], 'source' ) && str_contains( $r['message'], 'path' ), 'message names the required keys' );

// =====================================================================
echo "\n[2] unknown source key lists registered adapters\n";
$r = Intelligence_Wiki_Import_Ability::execute( array( 'source' => 'bogus', 'path' => $VAULT ) );
imp_assert( false === $r['success'], 'unknown source → failure' );
imp_assert( str_contains( $r['message'], 'obsidian' ), 'obsidian listed among registered sources' );
imp_assert( str_contains( $r['message'], 'markdown-folder' ), 'markdown-folder listed too' );
imp_assert( str_contains( $r['message'], 'okf' ), 'okf listed too' );

// =====================================================================
echo "\n[3] non-directory path rejected before adapter call\n";
$r = Intelligence_Wiki_Import_Ability::execute( array( 'source' => 'obsidian', 'path' => '/nonexistent/xyz123' ) );
imp_assert( false === $r['success'], 'bad path → failure' );
imp_assert( str_contains( $r['message'], 'readable directory' ), 'message mentions the path constraint' );

// =====================================================================
echo "\n[4] empty vault → nothing to import\n";
$tmp = sys_get_temp_dir() . '/intelligence-empty-vault-' . bin2hex( random_bytes( 4 ) );
mkdir( $tmp );
$r = Intelligence_Wiki_Import_Ability::execute( array( 'source' => 'markdown-folder', 'path' => $tmp ) );
imp_assert( false === $r['success'], 'empty vault → failure' );
imp_assert( str_contains( $r['message'], 'nothing to import' ), 'message is helpful' );
rmdir( $tmp );

// =====================================================================
echo "\n[5] plan_entities classifies correctly\n";
$GLOBALS['__existing_posts'] = array();
$GLOBALS['__post_meta']      = array();

// Seed an existing post by returning it from get_posts, and pre-populate
// its hash. The dispatcher's find_existing_post calls get_posts — we key
// the stub by `source_id` through a capture closure on next call.
$r        = Intelligence_Obsidian_Adapter::extract( $VAULT );
$entities = $r['entities'];

// Plain baseline — no existing posts, everything is "new" or
// "observation" (for daily notes).
$plan = Intelligence_Wiki_Import_Ability::plan_entities( 'obsidian', $entities );
$by_class = array();
foreach ( $plan as $p ) {
	$by_class[ $p['classification'] ] = ( $by_class[ $p['classification'] ] ?? 0 ) + 1;
}
imp_assert( ( $by_class['new'] ?? 0 ) >= 5, 'most entities are new on first run' );
imp_assert( ( $by_class['observation'] ?? 0 ) >= 1, 'daily note classified as observation' );

// Seed an existing post — same hash → no_change; different hash → updated.
$studio_hash = '';
foreach ( $entities as $ent ) {
	if ( 'projects/Studio.md' === $ent['source_id'] ) {
		$studio_hash = $ent['source_hash'];
	}
}
$existing_id = imp_seed_existing_import_post( 'obsidian', 'projects/Studio.md', $studio_hash );
$plan        = Intelligence_Wiki_Import_Ability::plan_entities( 'obsidian', array_filter( $entities, static fn( $e ) => 'projects/Studio.md' === $e['source_id'] ) );
imp_assert( 'no_change' === $plan[0]['classification'], 'same hash → no_change' );

update_post_meta( $existing_id, Intelligence_Wiki_Import_Ability::META_HASH, 'different-hash' );
$plan = Intelligence_Wiki_Import_Ability::plan_entities( 'obsidian', array_filter( $entities, static fn( $e ) => 'projects/Studio.md' === $e['source_id'] ) );
imp_assert( 'updated' === $plan[0]['classification'], 'different hash → updated' );

$GLOBALS['__existing_posts'] = array();  // reset

// =====================================================================
echo "\n[6] preview=true stages via DM envelope\n";
$r = Intelligence_Wiki_Import_Ability::execute( array(
	'source'  => 'obsidian',
	'path'    => $VAULT,
	'preview' => true,
) );
imp_assert( true === $r['success'], 'success=true on preview' );
imp_assert( ! empty( $r['is_preview'] ), 'is_preview flag' );
imp_assert( ! empty( $r['staged'] ), 'envelope.staged' );
imp_assert( str_contains( $r['summary'] ?? '', 'obsidian' ), 'summary mentions source' );
imp_assert( 'wiki_import' === $GLOBALS['__staged']['kind'], 'staged kind=wiki_import' );

// apply_input retains the original invocation
imp_assert( 'obsidian' === $GLOBALS['__staged']['apply_input']['source'], 'stashed source' );
imp_assert( $VAULT === $GLOBALS['__staged']['apply_input']['path'], 'stashed path' );

// =====================================================================
echo "\n[7] apply_plan dispatches to upsert + observe, stamps meta/tags\n";
$GLOBALS['__upsert_calls']     = array();
$GLOBALS['__observe_calls']    = array();
$GLOBALS['__post_meta']        = array();
$GLOBALS['__assigned_terms']   = array();

$plan = Intelligence_Wiki_Import_Ability::plan_entities( 'obsidian', $entities );
$r    = Intelligence_Wiki_Import_Ability::apply_plan( 'obsidian', $plan );
imp_assert( true === $r['success'], 'apply_plan success' );
imp_assert( count( $GLOBALS['__upsert_calls'] ) >= 5, 'multiple upsert dispatches' );
imp_assert( count( $GLOBALS['__observe_calls'] ) === 1, 'one observe dispatch for the daily note' );

// Check that `wiki-observe` got the YYYY-MM-DD date.
imp_assert( '2026-04-24' === $GLOBALS['__observe_calls'][0]['observed_on'], 'observe got observed_on from filename' );
imp_assert( 'other' === $GLOBALS['__observe_calls'][0]['claim_kind'], 'claim_kind defaulted to other' );

// Meta: at least one post got source_id + hash + source stamped.
$had_source_meta       = false;
$posts_with_source_meta = array();
foreach ( $GLOBALS['__post_meta'] as $pid => $keys ) {
	if ( isset( $keys[ Intelligence_Wiki_Import_Ability::META_SOURCE_ID ] ) ) {
		$had_source_meta = true;
		imp_assert( 'obsidian' === $keys[ Intelligence_Wiki_Import_Ability::META_SOURCE ], 'source meta stamped' );
		imp_assert( '' !== $keys[ Intelligence_Wiki_Import_Ability::META_HASH ], 'hash meta stamped' );
		break;
	}
}
if ( ! $had_source_meta && function_exists( 'get_posts' ) ) {
	$posts_with_source_meta = get_posts( array(
		'post_type'      => 'wiki',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'meta_query'     => array(
			array(
				'key'     => Intelligence_Wiki_Import_Ability::META_SOURCE_ID,
				'compare' => 'EXISTS',
			),
		),
	) );
	if ( ! empty( $posts_with_source_meta ) ) {
		$pid             = (int) $posts_with_source_meta[0];
		$had_source_meta = true;
		imp_assert( 'obsidian' === get_post_meta( $pid, Intelligence_Wiki_Import_Ability::META_SOURCE, true ), 'source meta stamped' );
		imp_assert( '' !== get_post_meta( $pid, Intelligence_Wiki_Import_Ability::META_HASH, true ), 'hash meta stamped' );
	}
}
imp_assert( $had_source_meta, 'at least one post has source_id meta' );

// Tags: at least one post got post_tag terms assigned. The importer
// uses the native WordPress tag taxonomy — no custom wiki_tag
// taxonomy — because the wiki CPT already declares post_tag support.
$had_tag_assign = false;
foreach ( $GLOBALS['__assigned_terms'] as $pid => $taxes ) {
	// Must be post_tag specifically — assert no wiki_tag taxonomy sneaks in.
	imp_assert( ! isset( $taxes['wiki_tag'] ), 'no wiki_tag taxonomy used' );
	if ( isset( $taxes['post_tag'] ) && ! empty( $taxes['post_tag'] ) ) {
		$had_tag_assign = true;
	}
}

if ( ! $had_tag_assign && ! empty( $posts_with_source_meta ) && function_exists( 'wp_get_object_terms' ) ) {
	foreach ( $posts_with_source_meta as $post_id ) {
		$terms = wp_get_object_terms( (int) $post_id, 'post_tag', array( 'fields' => 'ids' ) );
		if ( ! is_wp_error( $terms ) && ! empty( $terms ) ) {
			$had_tag_assign = true;
			break;
		}
	}
}
imp_assert( $had_tag_assign, 'post_tag terms assigned to at least one post' );

// =====================================================================
echo "\n[8] adapters() returns registered sources\n";
$adapters = Intelligence_Wiki_Import_Ability::adapters();
imp_assert( isset( $adapters['obsidian'] ), 'obsidian registered' );
imp_assert( isset( $adapters['markdown-folder'] ), 'markdown-folder registered' );
imp_assert( isset( $adapters['okf'] ), 'okf registered' );

// =====================================================================
echo "\n[9] okf preview stages metadata-preserving import plan\n";
$r = Intelligence_Wiki_Import_Ability::execute( array(
	'source'  => 'okf',
	'path'    => $OKF,
	'preview' => true,
	'parent'  => 'brain-root',
) );
imp_assert( true === $r['success'], 'okf preview succeeds' );
imp_assert( ! empty( $r['is_preview'] ), 'okf preview flag' );
imp_assert( 'okf' === $GLOBALS['__staged']['apply_input']['source'], 'okf stashed source' );
imp_assert( 'brain-root' === $GLOBALS['__staged']['apply_input']['parent'], 'okf stashed parent' );

$okf_entities = Intelligence_OKF_Adapter::extract( $OKF, array( 'default_parent_path' => 'brain-root' ) )['entities'];
$okf_plan     = Intelligence_Wiki_Import_Ability::plan_entities( 'okf', $okf_entities );
$r            = Intelligence_Wiki_Import_Ability::apply_plan( 'okf', $okf_plan );
imp_assert( true === $r['success'], 'okf apply_plan succeeds' );

$had_okf_meta = false;
foreach ( $GLOBALS['__post_meta'] as $pid => $keys ) {
	if ( 'okf' !== ( $keys[ Intelligence_Wiki_Import_Ability::META_SOURCE ] ?? '' ) ) {
		continue;
	}
	$had_okf_meta = true;
	imp_assert( isset( $keys['_intelligence_frontmatter_wordpress'] ), 'wordpress metadata block stamped' );
	imp_assert( isset( $keys['_intelligence_frontmatter_intelligence'] ), 'intelligence metadata block stamped' );
	break;
}
if ( ! $had_okf_meta && function_exists( 'get_posts' ) ) {
	$okf_posts = get_posts( array(
		'post_type'      => 'wiki',
		'post_status'    => 'any',
		'posts_per_page' => -1,
		'fields'         => 'ids',
		'meta_query'     => array(
			array(
				'key'     => Intelligence_Wiki_Import_Ability::META_SOURCE,
				'value'   => 'okf',
				'compare' => '=',
			),
		),
	) );
	if ( ! empty( $okf_posts ) ) {
		$pid          = (int) $okf_posts[0];
		$had_okf_meta = true;
		imp_assert( '' !== get_post_meta( $pid, '_intelligence_frontmatter_wordpress', true ), 'wordpress metadata block stamped' );
		imp_assert( '' !== get_post_meta( $pid, '_intelligence_frontmatter_intelligence', true ), 'intelligence metadata block stamped' );
	}
}
imp_assert( $had_okf_meta, 'okf source meta stamped' );

echo "\n=== ability-smoke: ALL PASS ===\n";

}  // end global namespace
