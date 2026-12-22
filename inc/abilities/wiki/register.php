<?php
/**
 * Wiki Abilities Loader
 *
 * Loads the per-verb wiki abilities plus the shared base class, then
 * registers each ability on `wp_abilities_api_init` and each as a
 * pipeline- and chat-mode tool via `datamachine_tools`.
 *
 * The Abilities API itself (WP 6.9+) is required by the plugin header
 * and re-gated in `intelligence.php` before this file is required, so
 * there is no `class_exists( 'WP_Ability' )` guard here — if we've
 * loaded this file, `wp_register_ability()` is guaranteed to be defined.
 *
 * @package Intelligence\Abilities\Wiki
 * @since   0.9.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

// Shared scaffolding — must load before any subclass.
require_once __DIR__ . '/class-wiki-ability-base.php';

// Shared ability helpers (identity resolution, formatting, observations).
require_once dirname( __DIR__, 2 ) . '/wiki/class-intelligence-wiki-roots.php';
require_once dirname( __DIR__, 2 ) . '/wiki/class-intelligence-wiki-public-read-policy.php';
require_once dirname( __DIR__, 2 ) . '/wiki/class-intelligence-wiki-provenance.php';
require_once dirname( __DIR__, 2 ) . '/wiki/class-intelligence-wiki-graph-store.php';
require_once dirname( __DIR__, 2 ) . '/wiki/class-intelligence-wiki-timeline-store.php';
require_once dirname( __DIR__, 2 ) . '/wiki/class-intelligence-wiki-graph-canonicalizer.php';
require_once dirname( __DIR__, 2 ) . '/wiki/class-intelligence-wiki-graph-schema.php';
require_once dirname( __DIR__, 2 ) . '/wiki/class-intelligence-wiki-upsert-schema.php';
require_once dirname( __DIR__, 2 ) . '/wiki/class-intelligence-wiki-brain-mode.php';
require_once dirname( __DIR__, 2 ) . '/wiki/class-intelligence-wiki-brain-frontend-routing.php';
require_once dirname( __DIR__, 2 ) . '/wiki/class-intelligence-wiki-document-text.php';
require_once __DIR__ . '/class-wiki-helpers.php';

// Per-verb ability subclasses.
require_once __DIR__ . '/class-wiki-tree-ability.php';
require_once __DIR__ . '/class-wiki-read-ability.php';
require_once __DIR__ . '/class-wiki-list-ability.php';
require_once __DIR__ . '/class-wiki-search-ability.php';
require_once __DIR__ . '/class-wiki-create-ability.php';
require_once __DIR__ . '/class-wiki-update-ability.php';
require_once __DIR__ . '/class-wiki-append-ability.php';
require_once __DIR__ . '/class-wiki-patch-ability.php';
require_once __DIR__ . '/class-wiki-replace-section-ability.php';
require_once __DIR__ . '/class-wiki-delete-ability.php';
require_once __DIR__ . '/class-wiki-move-ability.php';
require_once __DIR__ . '/class-wiki-move-batch-ability.php';
require_once __DIR__ . '/class-wiki-upsert-ability.php';
require_once __DIR__ . '/class-wiki-add-document-ability.php';
require_once __DIR__ . '/class-wiki-observe-ability.php';
require_once __DIR__ . '/class-wiki-chronology-ability.php';
require_once __DIR__ . '/class-wiki-timeline-ability.php';
require_once dirname( __DIR__, 2 ) . '/wiki/class-intelligence-wiki-brains.php';
require_once __DIR__ . '/class-wiki-brain-list-ability.php';
require_once __DIR__ . '/class-wiki-brain-retrieve-ability.php';
require_once __DIR__ . '/class-wiki-brain-recent-signals-ability.php';
require_once __DIR__ . '/class-wiki-graph-search-entities-ability.php';
require_once __DIR__ . '/class-wiki-graph-related-entities-ability.php';

// DM PendingActionStore handlers — depends on every destructive verb
// class existing, so load after the per-verb requires above.
require_once __DIR__ . '/class-wiki-action-handlers.php';

/**
 * Register the `wiki_default_status` config key with Intelligence_Config's
 * central allow-list. Consumed by Intelligence_Wiki_Helpers::resolve_create_status().
 */
add_filter(
	'intelligence_config_string_keys',
	static function ( array $keys ): array {
		if ( ! in_array( 'wiki_default_status', $keys, true ) ) {
			$keys[] = 'wiki_default_status';
		}
		return $keys;
	}
);

Intelligence_Wiki_Brain_Mode::register();
Intelligence_Wiki_Brain_Frontend_Routing::register();

/**
 * Register every per-verb wiki ability and its corresponding pipeline tool.
 *
 * Kept as a single flat list (rather than a loop over ability classes) so
 * missing or mis-named classes surface as loud "class not found" fatals
 * at bootstrap rather than silently skipping a verb.
 */
Intelligence_Wiki_Tree_Ability::register();
Intelligence_Wiki_Read_Ability::register();
Intelligence_Wiki_List_Ability::register();
Intelligence_Wiki_Search_Ability::register();
Intelligence_Wiki_Create_Ability::register();
Intelligence_Wiki_Update_Ability::register();
Intelligence_Wiki_Append_Ability::register();
Intelligence_Wiki_Patch_Ability::register();
Intelligence_Wiki_Replace_Section_Ability::register();
Intelligence_Wiki_Delete_Ability::register();
Intelligence_Wiki_Move_Ability::register();
Intelligence_Wiki_Move_Batch_Ability::register();
Intelligence_Wiki_Upsert_Ability::register();
Intelligence_Wiki_Add_Document_Ability::register();
Intelligence_Wiki_Observe_Ability::register();
Intelligence_Wiki_Chronology_Ability::register();
Intelligence_Wiki_Timeline_Ability::register();
Intelligence_Wiki_Brain_List_Ability::register();
Intelligence_Wiki_Brain_Retrieve_Ability::register();
Intelligence_Wiki_Brain_Recent_Signals_Ability::register();
Intelligence_Wiki_Graph_Search_Entities_Ability::register();
Intelligence_Wiki_Graph_Related_Entities_Ability::register();

Intelligence_Wiki_Tree_Ability::register_tool();
Intelligence_Wiki_Read_Ability::register_tool();
Intelligence_Wiki_List_Ability::register_tool();
Intelligence_Wiki_Search_Ability::register_tool();
Intelligence_Wiki_Create_Ability::register_tool();
Intelligence_Wiki_Update_Ability::register_tool();
Intelligence_Wiki_Append_Ability::register_tool();
Intelligence_Wiki_Patch_Ability::register_tool();
Intelligence_Wiki_Replace_Section_Ability::register_tool();
Intelligence_Wiki_Delete_Ability::register_tool();
Intelligence_Wiki_Move_Ability::register_tool();
Intelligence_Wiki_Move_Batch_Ability::register_tool();
Intelligence_Wiki_Upsert_Ability::register_tool();
Intelligence_Wiki_Add_Document_Ability::register_tool();
Intelligence_Wiki_Observe_Ability::register_tool();
Intelligence_Wiki_Chronology_Ability::register_tool();
Intelligence_Wiki_Timeline_Ability::register_tool();
Intelligence_Wiki_Brain_List_Ability::register_tool();
Intelligence_Wiki_Brain_Retrieve_Ability::register_tool();
Intelligence_Wiki_Brain_Recent_Signals_Ability::register_tool();
Intelligence_Wiki_Graph_Search_Entities_Ability::register_tool();
Intelligence_Wiki_Graph_Related_Entities_Ability::register_tool();

// Register the six destructive verbs as kinds on DM's
// `datamachine_pending_action_handlers` filter so `preview: true` staging
// can be resolved by `agents/resolve-pending-action`.
Intelligence_Wiki_Action_Handlers::register();
Intelligence_Wiki_Upsert_Ability::register_pending_action_handlers();
