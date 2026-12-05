<?php
/**
 * Intelligence — Ability Registration
 *
 * Registers all abilities via wp_register_ability(). Once registered,
 * each ability is automatically available across all surfaces:
 *
 * - MCP tools (via wordpress/mcp-adapter — no extra code needed)
 * - WP-CLI commands (via inc/cli/)
 * - REST API endpoints (via Abilities API)
 * - Data Machine chat + pipeline tools (each ability registers its own
 *   `datamachine_tools` filter entry; no separate wrapper layer)
 *
 * Register once, surface everywhere.
 *
 * @package Intelligence\Abilities
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

require_once __DIR__ . '/class-search-ability.php';
require_once __DIR__ . '/class-read-ability.php';
require_once __DIR__ . '/class-explain-ability.php';
require_once __DIR__ . '/class-patterns-ability.php';
require_once __DIR__ . '/class-corpus-status-ability.php';
require_once __DIR__ . '/class-corpus-audit-ability.php';
require_once __DIR__ . '/class-update-config-ability.php';
require_once __DIR__ . '/class-corpus-list-ability.php';
require_once __DIR__ . '/class-corpus-get-ability.php';
require_once __DIR__ . '/class-agent-provision-ability.php';
require_once __DIR__ . '/class-discover-ability.php';
// Wiki abilities are registered as granular per-verb abilities (one
// WP_Ability per verb) to match the WP core Abilities API contract -
// static schemas, coherent annotations, tree/list/search/move/upsert/
// observe/chronology/read/create/update/delete each surface as their
// own tool. See inc/abilities/wiki/register.php.
require_once __DIR__ . '/wiki/register.php';
require_once __DIR__ . '/class-corpus-retrieve-ability.php';
// Wiki import subsystem — one ability + adapter filter. Loaded after
// wiki/register.php because the import dispatcher delegates per-entity
// writes to `intelligence/wiki-upsert` and `intelligence/wiki-observe`.
require_once __DIR__ . '/import/register.php';
require_once __DIR__ . '/class-youtube-ability.php';

/**
 * Register semantic ability categories.
 *
 * Splitting a flat "intelligence" category into domain-scoped categories
 * lets Data Machine pipeline AI steps allowlist just the surface they
 * need via `tool_categories`, keeping blast radius small. The wiki
 * generator pipeline, for example, only needs `intelligence-wiki`
 * (and optionally `intelligence-search` for context lookups); it has
 * no reason to see `intelligence-config` or `intelligence-agent`.
 *
 * @since 1.0.0
 */
add_action( 'wp_abilities_api_categories_init', function () {
	$categories = array(
		'intelligence-wiki'       => array(
			'label'       => __( 'Intelligence — Wiki', 'intelligence' ),
			'description' => __( 'Wiki article CRUD, search, and hierarchy operations. The surface a domain brain pipeline needs to author and maintain wiki content.', 'intelligence' ),
		),
		'intelligence-search'     => array(
			'label'       => __( 'Intelligence — Search', 'intelligence' ),
			'description' => __( 'Retrieval surfaces: federated search across local + remote + ability lanes, first-party search abilities (YouTube), and tool-schema discovery.', 'intelligence' ),
		),
		'intelligence-agent'      => array(
			'label'       => __( 'Intelligence — Agent', 'intelligence' ),
			'description' => __( 'Agent lifecycle — provisioning, renaming, discovery of agent-owned resources.', 'intelligence' ),
		),
		'intelligence-config'     => array(
			'label'       => __( 'Intelligence — Config', 'intelligence' ),
			'description' => __( 'Agent configuration mutations. Kept separate from intelligence-agent so pipelines can grant narrow write access.', 'intelligence' ),
		),
		'intelligence-corpus'     => array(
			'label'       => __( 'Intelligence — Corpus', 'intelligence' ),
			'description' => __( 'Retrievable corpus configuration and inspection surfaces.', 'intelligence' ),
		),
		'intelligence-governance' => array(
			'label'       => __( 'Intelligence — Governance', 'intelligence' ),
			'description' => __( 'Corpus governance, index status, and scrubbed audit inspection surfaces.', 'intelligence' ),
		),
	);

	foreach ( $categories as $slug => $meta ) {
		wp_register_ability_category( $slug, $meta );
	}
} );

new Intelligence_SearchAbility();
Intelligence_Corpus_Retrieve_Ability::register();
Intelligence_Corpus_Retrieve_Ability::register_tool();
new Intelligence_ReadAbility();
new Intelligence_Explain_Ability();
new Intelligence_Patterns_Ability();
new Intelligence_CorpusStatusAbility();
new Intelligence_CorpusAuditAbility();
new Intelligence_UpdateConfigAbility();
new Intelligence_Corpus_List_Ability();
new Intelligence_Corpus_Get_Ability();
new Intelligence_AgentProvisionAbility();
new Intelligence_DiscoverAbility();
new Intelligence_YouTubeAbility();
