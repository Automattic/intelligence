<?php
/**
 * Smoke test for markdown-folder frontmatter title/status round-tripping.
 *
 *   php tests/wiki/markdown-folder-frontmatter-smoke.php
 *
 * @package Intelligence\Tests
 */

if ( ! defined( 'ABSPATH' ) ) {
	define( 'ABSPATH', dirname( __DIR__, 2 ) . '/' );
}

require_once dirname( __DIR__, 2 ) . '/inc/abilities/import/adapters/class-markdown-folder-adapter.php';

function intel_mff_assert( bool $condition, string $message, string $detail = '' ): void {
	if ( $condition ) {
		echo "  [PASS] {$message}\n";
		return;
	}
	echo "  [FAIL] {$message}\n";
	if ( '' !== $detail ) {
		echo "         {$detail}\n";
	}
	exit( 1 );
}

function intel_mff_cleanup( string $dir ): void {
	if ( '' === $dir || ! is_dir( $dir ) ) {
		return;
	}
	$entries = scandir( $dir );
	if ( ! is_array( $entries ) ) {
		return;
	}
	foreach ( $entries as $entry ) {
		if ( '.' === $entry || '..' === $entry ) {
			continue;
		}
		$path = $dir . '/' . $entry;
		if ( is_dir( $path ) ) {
			intel_mff_cleanup( $path );
		} else {
			unlink( $path );
		}
	}
	rmdir( $dir );
}

echo "Markdown folder frontmatter smoke\n";

$root = sys_get_temp_dir() . '/intelligence-markdown-folder-frontmatter-' . bin2hex( random_bytes( 4 ) );
mkdir( $root . '/editor', 0777, true );
file_put_contents(
	$root . '/editor/page-performance.md',
	"---\ntitle: \"Page Performance\"\nstatus: \"private\"\n---\n\nPerformance notes.\n"
);
mkdir( $root . '/growth', 0777, true );
file_put_contents(
	$root . '/growth/index.md',
	"---\ntitle: \"Growth\"\nstatus: \"publish\"\n---\n\n"
);

$result = Intelligence_Markdown_Folder_Adapter::extract( $root, array( 'default_status' => 'publish' ) );
intel_mff_cleanup( $root );

intel_mff_assert( 2 === count( $result['entities'] ?? array() ), 'two markdown entities extracted' );
$entities = array();
foreach ( $result['entities'] as $entity ) {
	$entities[ $entity['source_id'] ] = $entity;
}

$entity = $entities['editor/page-performance.md'] ?? array();
intel_mff_assert( 'Page Performance' === ( $entity['title'] ?? '' ), 'frontmatter title wins over filename' );
intel_mff_assert( 'private' === ( $entity['status'] ?? '' ), 'frontmatter status wins over default status' );
intel_mff_assert( "Performance notes.\n" === ( $entity['content'] ?? '' ), 'frontmatter is stripped from imported body' );
intel_mff_assert( 'editor' === ( $entity['parent_path'] ?? '' ), 'relative directory remains parent path' );

$index = $entities['growth/index.md'] ?? array();
intel_mff_assert( 'Growth' === ( $index['title'] ?? '' ), 'index.md frontmatter title is preserved' );
intel_mff_assert( '' === ( $index['parent_path'] ?? '' ), 'index.md targets its folder parent path' );
intel_mff_assert( 'growth' === ( $index['slug'] ?? '' ), 'index.md writes to the folder slug' );

echo "Markdown folder frontmatter smoke passed.\n";
