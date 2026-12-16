<?php
/**
 * Wiki Import Subsystem Loader
 *
 * Registers the `intelligence/wiki-import` ability, its DM pipeline
 * tool binding, the `wiki_import` PendingAction handler, and the
 * core adapters (`obsidian`, `markdown-folder`, `okf`) on the
 * `intelligence_wiki_import_adapters` filter.
 *
 * Third-party adapters hook the same filter with zero changes here.
 *
 * @package Intelligence\Abilities\Import
 * @since   0.11.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/adapters/class-import-adapter-interface.php';
require_once __DIR__ . '/adapters/class-import-path-guard.php';
require_once __DIR__ . '/adapters/class-markdown-folder-adapter.php';
require_once __DIR__ . '/adapters/class-obsidian-adapter.php';
require_once __DIR__ . '/adapters/class-okf-adapter.php';
require_once __DIR__ . '/class-wiki-import-ability.php';
require_once __DIR__ . '/class-pending-wiki-import-handler.php';

// Ability + DM pipeline tool registration.
Intelligence_Wiki_Import_Ability::register();
Intelligence_Wiki_Import_Ability::register_tool();

// DM PendingActionStore handler for kind=wiki_import.
Intelligence_Pending_Wiki_Import_Handler::register();

/**
 * Register the core adapters.
 *
 * Match the data-liberation-agent adapter shape: each adapter exposes
 * `detect`/`discover`/`extract`. Third-party adapters hook the same
 * filter; first-party ones live here for discoverability.
 */
add_filter(
	'intelligence_wiki_import_adapters',
	static function ( $adapters ): array {
		if ( ! is_array( $adapters ) ) {
			$adapters = array();
		}

		$adapters['markdown-folder'] = array(
			'label'    => __( 'Markdown folder', 'intelligence' ),
			'detect'   => array( Intelligence_Markdown_Folder_Adapter::class, 'detect' ),
			'discover' => array( Intelligence_Markdown_Folder_Adapter::class, 'discover' ),
			'extract'  => array( Intelligence_Markdown_Folder_Adapter::class, 'extract' ),
		);

		$adapters['obsidian'] = array(
			'label'    => __( 'Obsidian vault', 'intelligence' ),
			'detect'   => array( Intelligence_Obsidian_Adapter::class, 'detect' ),
			'discover' => array( Intelligence_Obsidian_Adapter::class, 'discover' ),
			'extract'  => array( Intelligence_Obsidian_Adapter::class, 'extract' ),
		);

		$adapters['okf'] = array(
			'label'    => __( 'OKF bundle import', 'intelligence' ),
			'detect'   => array( Intelligence_OKF_Adapter::class, 'detect' ),
			'discover' => array( Intelligence_OKF_Adapter::class, 'discover' ),
			'extract'  => array( Intelligence_OKF_Adapter::class, 'extract' ),
		);

		return $adapters;
	}
);
