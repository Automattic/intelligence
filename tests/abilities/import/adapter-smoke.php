<?php
/**
 * Smoke tests for the wiki-import adapters.
 *
 * Pure PHP — no WordPress, no PHPUnit. Validates:
 *
 *   [1]  markdown-folder adapter: detect(), walks folder, strips
 *        frontmatter, derives title from H1 + filename fallback,
 *        computes parent_path from directory, skips .git etc.
 *   [2]  obsidian adapter: detect() via `.obsidian/` dir + falls back
 *        to markdown-folder detect; parses YAML frontmatter; rewrites
 *        wikilinks (path-aware + alias + unresolved→stub); enumerates
 *        attachments with path rewriting; daily-note detection;
 *        canvas file → entity; skips `.obsidian/` and `.trash/`.
 *   [3]  collision handling — two notes titled "Meeting Notes" in
 *        different folders resolve to the same-folder candidate.
 *   [4]  inline tag extraction — frontmatter + #tag, flattens nested,
 *        ignores #tags inside code blocks.
 *   [5]  OKF adapter: parses OKF JSON resources and preserves wordpress /
 *        intelligence metadata blocks in entity frontmatter.
 *
 *   php tests/abilities/import/adapter-smoke.php
 *
 * @package Intelligence\Tests
 * @since   0.11.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', __DIR__ );
}

$__imp_filter_calls = array();

if ( ! function_exists( 'apply_filters' ) ) {
	function apply_filters( string $hook, $value, ...$args ) { // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedFunctionFound -- Test shim for pure PHP smoke coverage.
		$GLOBALS['__imp_filter_calls'][] = $hook;
		if ( 'intelligence_okf_import_document' === $hook && is_array( $value ) && 'OKF Brain Root' === ( $value['title'] ?? '' ) ) {
			$value['wordpress']['status'] = 'draft';
		}
		return $value;
	}
}

require_once dirname( __DIR__, 2 ) . '/../inc/abilities/import/adapters/class-import-adapter-interface.php';
require_once dirname( __DIR__, 2 ) . '/../inc/abilities/import/adapters/class-markdown-folder-adapter.php';
require_once dirname( __DIR__, 2 ) . '/../inc/abilities/import/adapters/class-obsidian-adapter.php';
require_once dirname( __DIR__, 2 ) . '/../inc/abilities/import/adapters/class-okf-adapter.php';

function imp_assert( bool $cond, string $message ): void {
	if ( $cond ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	exit( 1 );
}

$VAULT = dirname( __DIR__, 2 ) . '/fixtures/obsidian-vault';
$OKF   = dirname( __DIR__, 2 ) . '/fixtures/okf-corpus';

echo "=== wiki-import adapter-smoke ===\n";
echo "vault: {$VAULT}\n";

// =====================================================================
echo "\n[1] markdown-folder detect + extract — baseline walk\n";
imp_assert( Intelligence_Markdown_Folder_Adapter::detect( $VAULT ), 'md folder detects a vault with .md files' );
imp_assert( ! Intelligence_Markdown_Folder_Adapter::detect( '/nonexistent/path/xyz' ), 'md folder rejects bad paths' );

$r = Intelligence_Markdown_Folder_Adapter::extract( $VAULT );
imp_assert( is_array( $r['entities'] ), 'extract returns entities array' );
imp_assert( count( $r['entities'] ) >= 6, 'found at least 6 .md files' );

$titles = array_column( $r['entities'], 'title' );
imp_assert( in_array( 'Vault Index', $titles, true ), 'H1 drives title for Index.md' );
// markdown-folder is the baseline — it does NOT skip .trash/. Only the
// Obsidian subclass knows about the Obsidian-specific skip list. The
// test at step [9] verifies .trash is skipped via the Obsidian extract.
imp_assert( in_array( 'Should not import', $titles, true ), 'baseline md-folder walks .trash/ — skip list is Obsidian-specific' );

// =====================================================================
echo "\n[2] obsidian detect — `.obsidian/` presence + fallback\n";
imp_assert( Intelligence_Obsidian_Adapter::detect( $VAULT ), 'detects `.obsidian/` dir' );

// =====================================================================
echo "\n[3] obsidian extract — frontmatter parsed, wikilinks rewritten\n";
$r = Intelligence_Obsidian_Adapter::extract( $VAULT );
imp_assert( is_array( $r['entities'] ), 'extract returns entities' );
$entities_by_id = array();
foreach ( $r['entities'] as $ent ) {
	$entities_by_id[ $ent['source_id'] ] = $ent;
}

$studio = $entities_by_id['projects/Studio.md'] ?? null;
imp_assert( null !== $studio, 'projects/Studio.md discovered' );
imp_assert( 'Studio' === $studio['title'], 'frontmatter title preserved' );
imp_assert( 'projects' === $studio['parent_path'], 'parent_path = projects' );
imp_assert( in_array( 'project', $studio['tags'], true ), 'tag from frontmatter array' );
imp_assert( in_array( 'tool', $studio['tags'], true ), 'second tag from frontmatter array' );
// Wikilinks: `[[Meeting Notes]]` inside projects/Studio.md should resolve
// to the same-folder "Meeting Notes", not the people/ one.
imp_assert( str_contains( $studio['content'], '[[meeting-notes]]' ), 'wikilink rewritten to slug (same-folder)' );

// =====================================================================
echo "\n[4] wikilink collision — path-aware resolution\n";
$index = $entities_by_id['Index.md'] ?? null;
imp_assert( null !== $index, 'Index.md discovered' );
// Index is at root — Meeting Notes is ambiguous, shallowest-path wins:
// there are two at equal depth (projects/ and people/), deterministic
// tiebreak picks the first by uksort order (alphabetical).
imp_assert( str_contains( $index['content'], '[[meeting-notes]]' ), 'ambiguous wikilink still resolves to a slug' );
imp_assert( str_contains( $index['content'], '[[nonexistent-note]]' ), 'unresolved link rewritten as stub slug' );
imp_assert( count( $index['wikilinks_unresolved'] ) >= 1, 'unresolved links are surfaced' );
imp_assert( 'Nonexistent Note' === $index['wikilinks_unresolved'][0]['target'], 'unresolved target recorded' );

// Alias resolution — [[Mentor]] resolves to Alice's slug via aliases.
imp_assert( str_contains( $index['content'], '[[alice]]' ), 'alias [[Mentor]] → alice slug' );

// =====================================================================
echo "\n[5] attachments — `![[…]]` and `![](…)` enumerated + rewritten\n";
imp_assert( count( $studio['attachments'] ) === 2, 'two attachments on Studio (png + pdf)' );
$target_filenames = array_column( $studio['attachments'], 'target_filename' );
// target_filename is now derived from the VAULT-RELATIVE PATH (not just
// the basename) so two attachments named `chart.png` in different folders
// don't collide and cross-wire during the final str_replace URL rewrite.
// Fixtures live at tests/fixtures/obsidian-vault/attachments/{diagram.png,report.pdf}.
imp_assert( in_array( 'attachments-diagram.png', $target_filenames, true ), 'diagram.png → attachments-diagram.png (path-derived)' );
imp_assert( in_array( 'attachments-report.pdf', $target_filenames, true ), 'report.pdf → attachments-report.pdf (path-derived)' );
imp_assert( str_contains( $studio['content'], 'attachments/attachments-diagram.png' ), 'embed link rewritten to attachments/<target>' );
imp_assert( str_contains( $studio['content'], 'attachments/attachments-report.pdf' ), 'standard md image rewritten' );

// =====================================================================
echo "\n[6] tag extraction — frontmatter + inline #tags, ignores code blocks\n";
$alice = $entities_by_id['people/Alice.md'] ?? null;
imp_assert( null !== $alice, 'Alice.md discovered' );
imp_assert( in_array( 'person', $alice['tags'], true ), 'frontmatter tag' );
imp_assert( in_array( 'mentor', $alice['tags'], true ), 'inline tag extracted' );
imp_assert( ! in_array( 'not-a-tag', $alice['tags'], true ), 'tag inside code block is IGNORED' );

$idx_tags = $index['tags'];
imp_assert( in_array( 'architecture', $idx_tags, true ), 'inline #architecture' );
imp_assert( in_array( 'coding-python', $idx_tags, true ), 'nested #coding/python flattened to coding-python' );

// =====================================================================
echo "\n[7] daily-note detection — routes through wiki-observe path\n";
$daily = $entities_by_id['daily/2026-04-24.md'] ?? null;
imp_assert( null !== $daily, 'daily/2026-04-24.md discovered' );
imp_assert( true === $daily['is_daily_note'], 'is_daily_note=true' );
imp_assert( '2026-04-24' === $daily['observed_on'], 'observed_on = filename date' );

// =====================================================================
echo "\n[8] canvas file — becomes its own entity, raw JSON in frontmatter\n";
$canvas = null;
foreach ( $r['entities'] as $ent ) {
	if ( ! empty( $ent['is_canvas'] ?? false ) ) {
		$canvas = $ent;
		break;
	}
}
imp_assert( null !== $canvas, 'canvas entity produced' );
imp_assert( str_contains( $canvas['source_id'], '.canvas' ), 'source_id points at .canvas' );
imp_assert( isset( $canvas['frontmatter']['_canvas_raw'] ), 'raw JSON preserved in frontmatter meta' );
imp_assert( str_contains( $canvas['content'], 'Obsidian canvas file' ), 'placeholder body mentions canvas' );
// Canvas entities MUST NOT get a forced "canvas" tag — the is_canvas
// entity flag + _intelligence_import_canvas_json post meta are the
// classifiers. Forcing a tag would pollute the native post_tag
// vocabulary with importer-specific metadata terms.
imp_assert( array() === ( $canvas['tags'] ?? array() ), 'canvas carries no forced tags' );

// =====================================================================
echo "\n[9] .obsidian/ and .trash/ directories are skipped\n";
foreach ( $r['entities'] as $ent ) {
	imp_assert( ! str_contains( $ent['source_id'], '.obsidian/' ), 'no .obsidian/ entries' );
	imp_assert( ! str_contains( $ent['source_id'], '.trash/' ), 'no .trash/ entries' );
}

// =====================================================================
echo "\n[10] source_hash stable for identical content\n";
$r2    = Intelligence_Obsidian_Adapter::extract( $VAULT );
$studio2 = null;
foreach ( $r2['entities'] as $ent ) {
	if ( 'projects/Studio.md' === $ent['source_id'] ) {
		$studio2 = $ent;
		break;
	}
}
imp_assert( null !== $studio2, 'Studio re-discovered on second extract' );
imp_assert( $studio['source_hash'] === $studio2['source_hash'], 'source_hash is deterministic for unchanged content' );

// =====================================================================
echo "\n[11] discover() counts match extract()\n";
$disc = Intelligence_Obsidian_Adapter::discover( $VAULT );
imp_assert( $disc['notes'] === count( array_filter( $r['entities'], static fn( $e ) => empty( $e['is_canvas'] ) ) ),
	'discover.notes matches extract note count' );
imp_assert( 1 === $disc['canvas'], 'one canvas file discovered' );
imp_assert( $disc['attachments'] >= 2, 'at least 2 attachments (png + pdf)' );

// =====================================================================
echo "\n[12] stats.attachments in extract counts across entities\n";
imp_assert( $r['stats']['attachments'] >= 2, 'stats.attachments >= 2' );
imp_assert( 1 === $r['stats']['canvas'], 'stats.canvas = 1' );

// =====================================================================
echo "\n[13] OKF extract — resource parsing and metadata preservation\n";
imp_assert( Intelligence_OKF_Adapter::detect( $OKF ), 'okf adapter detects fixture corpus' );
$disc = Intelligence_OKF_Adapter::discover( $OKF );
imp_assert( 2 === $disc['notes'], 'discover counts OKF documents' );

$okf_result = Intelligence_OKF_Adapter::extract( $OKF, array( 'default_parent_path' => 'import-root' ) );
imp_assert( 2 === count( $okf_result['entities'] ), 'extract returns two OKF entities' );

$okf_by_source = array();
foreach ( $okf_result['entities'] as $ent ) {
	$okf_by_source[ $ent['source_id'] ] = $ent;
}

$root = $okf_by_source['okf-fixture-root'] ?? null;
imp_assert( null !== $root, 'intelligence.source_id maps to source_id' );
imp_assert( 'OKF Brain Root' === $root['title'], 'OKF title maps to entity title' );
imp_assert( str_contains( $root['content'], 'OKF resource payload' ), 'resource.markdown maps to content' );
imp_assert( 'import-root/brains' === $root['parent_path'], 'wordpress.parent_path composes with import parent' );
imp_assert( 'okf-brain-root' === $root['slug'], 'wordpress.slug maps to entity slug' );
imp_assert( 'draft' === $root['status'], 'OKF import document filter can normalize document before mapping' );
imp_assert( in_array( 'brain', $root['tags'], true ), 'OKF tags map to post_tag terms' );
imp_assert( 'intelligence/wiki-page' === $root['frontmatter']['okf_type'], 'OKF type preserved in frontmatter' );
imp_assert( '2026-06-17T12:00:00Z' === $root['frontmatter']['okf_timestamp'], 'OKF timestamp preserved in frontmatter' );
imp_assert( 'fixture-brain' === $root['frontmatter']['intelligence']['brain'], 'intelligence metadata block preserved' );
imp_assert( 'draft' === $root['frontmatter']['wordpress']['status'], 'filtered wordpress metadata block preserved' );
imp_assert( in_array( 'intelligence_okf_import_document', $GLOBALS['__imp_filter_calls'], true ), 'OKF import filter fired' );

$topic = $okf_by_source['topics/imports.okf'] ?? null;
imp_assert( null !== $topic, 'relative path falls back to source_id' );
imp_assert( 'import-root/topics' === $topic['parent_path'], 'directory parent path is used when metadata omits parent' );
imp_assert( in_array( 'imports', $topic['tags'], true ), 'comma-separated tags are normalized' );

echo "\n=== adapter-smoke: ALL PASS ===\n";
