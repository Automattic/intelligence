<?php
/**
 * Plugin Name: Intelligence
 * Plugin URI: https://github.com/Automattic/intelligence
 * Description: Agent-maintained wiki and federated search across your knowledge sources, native to WordPress. Abilities surface as MCP tools, CLI commands, REST endpoints, and chat tools.
 * Version: 2.2.0
 * Author: Chris Huber
 * Author URI: https://automattic.com
 * License: GPL v2 or later
 * License URI: https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain: intelligence
 * Requires at least: 7.0
 * Tested up to: 7.2
 * Requires PHP: 8.1
 * Update URI: https://github.com/Automattic/intelligence
 *
 * @package Intelligence
 * @since 1.0.0
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'INTELLIGENCE_VERSION', '2.2.0' );
define( 'INTELLIGENCE_PLUGIN_FILE', __FILE__ );
define( 'INTELLIGENCE_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );

// Another site of this network holds the wiki: only read it from there.
require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-network-wiki.php';
$intelligence_wiki_site = Intelligence_Network_Wiki::site_id();
if ( $intelligence_wiki_site > 0 ) {
	Intelligence_Network_Wiki::register( $intelligence_wiki_site );
	return;
}

// Advertise canonical Intelligence abilities to Data Machine bundle validation
// without requiring Data Machine classes or changing Intelligence's own runtime.
require_once INTELLIGENCE_PLUGIN_DIR . 'inc/class-intelligence-agent-bundle-capabilities.php';
require_once INTELLIGENCE_PLUGIN_DIR . 'inc/class-intelligence-agent-config-projection-policy.php';

// Composer autoloader (php-mcp-client, etc.).
$intelligence_autoloader = INTELLIGENCE_PLUGIN_DIR . 'vendor/autoload.php';
if ( file_exists( $intelligence_autoloader ) ) {
	require_once $intelligence_autoloader;
}

/**
 * Bootstrap the Intelligence.
 *
 * Needs WordPress 7.0 for the Abilities API and the AI client. Data Machine and Agents API are optional.
 *
 * @since 1.0.0
 */
function intelligence_bootstrap(): void {
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/class-intelligence-runtime-capabilities.php';

	// WordPress checks the plugin header on activation, but not when WordPress or the plugin files change later.
	if ( ! is_wp_version_compatible( '7.0' ) ) {
		add_action( 'admin_notices', 'intelligence_wordpress_version_notice' );
		return;
	}

	// Platform checks and fail-closed host capability extension hooks.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/class-intelligence-environment.php';

	// Ability Invoker — the single helper every Intelligence caller uses
	// to resolve + execute WP Abilities API abilities. Centralizes the
	// function_exists / wp_get_ability / method_exists / is_wp_error
	// dance and returns a uniform envelope. Pure utility, no side effects —
	// loaded unconditionally so downstream requires can depend on it.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/ability/class-intelligence-ability-invoker.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/class-intelligence-capabilities.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/class-intelligence-access-provenance.php';

	// Pending actions: staged changes that wait for a decision in the Agents API store.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/class-intelligence-pending-actions.php';
	Intelligence_Pending_Actions::register();

	// Wiki post type — hierarchical knowledge base for LLM wiki pattern.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-post-type.php';
	Intelligence_Wiki_Post_Type::register();

	// Wiki taxonomies — wiki_category/wiki_tag, registered with the post type,
	// plus the one-time migration off the shared core category/post_tag.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-taxonomies.php';
	Intelligence_Wiki_Taxonomies::register();

	// Wiki attribution — records the person and the authenticated bot behind
	// every article change, and keeps both with WordPress revisions.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-attribution.php';
	Intelligence_Wiki_Attribution::register();

	// Wiki root metadata — filter-backed conventions for top-level scopes.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-roots.php';

	// Wiki provenance/freshness metadata — generated page source lineage and
	// stale-page queue helpers. No migrations; metadata is written on demand.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-provenance.php';

	// Wiki brain definitions — domain roots plus workflow/source coverage metadata.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-public-read-policy.php';
	// Private wiki visibility — 404s /wiki/ front-end, feed, embed, and core
	// REST reads for visitors who cannot view the private corpus.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-private-access.php';
	Intelligence_Wiki_Private_Access::register();
	// Attachments, comments, child pages, and author lists of wiki posts follow the same read policy.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-related-access.php';
	Intelligence_Wiki_Related_Access::register();
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/frontend/class-intelligence-frontend-contracts.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-brains.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-brain-backfill-saturation.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-normalizer.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-projector.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-search.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-row-formatter.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-quality.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-tables.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-relation-payload.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-entity-candidates.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-reader.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-temporal-analytics.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-store.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-page-lifecycle.php';
	Intelligence_Wiki_Graph_Page_Lifecycle::register();
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-canonicalizer.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-schema.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-write-policy.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-graph-extractor.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/register-bundled-brains.php';
	Intelligence_Wiki_Brain_Backfill_Saturation::register();

	// Bundle extras → wiki import bridge. Listens for DM's
	// `datamachine_bundle_install_succeeded` action (DM #1828) and
	// auto-imports any `wiki/` subtree the bundle carried, under the
	// installed brain's declared root. No-ops when the agent isn't a
	// wiki brain or the bundle didn't ship a `wiki/` extra. Loaded
	// here (post-brain registration) so the wiki-import ability is
	// already in scope by the time the action fires during a CLI-run
	// `wp datamachine agents install`.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/register-bundle-extras-import.php';

	// Wiki content-format policy. Intelligence declares that wiki stores
	// markdown; Data Machine owns the generic conversion substrate.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-format.php';
	Intelligence_Wiki_Format::register();

	// One-time, batched pass that applies the same content allowlist to
	// wiki pages and revisions stored before write-time sanitising.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-content-backfill.php';
	Intelligence_Wiki_Content_Backfill::register();

	// Wiki render blocks — generic server-rendered wiki data surfaces for themes.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-template.php';
	Intelligence_Wiki_Template::register();

	// Wikilink render filter — turns `[[slug]]` into `<a>` in rendered
	// wiki content at display time. Self-contained (own slug resolver);
	// does not build or query a link graph.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-wikilink-render.php';
	Intelligence_Wiki_Wikilink_Render::register();

	// Wiki linkgraph bridge — registers a `wikilink` extractor + resolver
	// against Data Machine's `datamachine_link_extractors` /
	// `datamachine_link_resolvers` filters (DM 0.72.0 / #1146). Populates
	// the wiki backlinks block and the audit/orphan/opportunities tools
	// with wiki content. Filters never fire when DM is absent — safe to
	// register unconditionally (composition-by-filter; see AGENTS.md).
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-linkgraph.php';
	Intelligence_Wiki_Linkgraph::register();

	// Wiki frontmatter provenance — contributes DM agent + pipeline into
	// MDI-written .md files via the `markdown_db_frontmatter` filter.
	// No-ops when MDI or DM is absent — safe to register unconditionally.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-frontmatter.php';
	Intelligence_Wiki_Frontmatter::register();

	// Wiki observation frontmatter — contributes observation-atom metadata
	// (source, observed_on, claim_kind, references, etc.) into MDI-mirrored
	// `.md` files for wiki posts flagged as observations. No-ops for
	// concept entries and when MDI is absent.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-observation-frontmatter.php';
	Intelligence_Wiki_Observation_Frontmatter::register();

	// Source registry — must load before abilities and tools.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/class-intelligence-config-values.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/class-intelligence-config-redaction.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/class-intelligence-sources.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/class-intelligence-provider-diagnostics.php';

	// Central config accessor — Data Machine agent records when available, or
	// the existing single-site WordPress option on a core-only install.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/class-intelligence-config.php';

	// Corpus configuration model — source/provider agnostic AI knowledge-base
	// definitions stored in the agent's Intelligence config.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/class-intelligence-corpus-config.php';

	// Shared MCP client for context server connections.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/class-intelligence-context-client.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/class-intelligence-mcp-response.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/class-intelligence-datamachine-mcp-adapter.php';
	if ( Intelligence_Runtime_Capabilities::has_data_machine() ) {
		Intelligence_DataMachine_MCP_Adapter::register();
	}

	// Search subsystem — unified value object, generic normalizer, time window,
	// local + remote + abilities searchers, orchestrator.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/corpus/class-intelligence-corpus-governance.php';
	Intelligence_Corpus_Governance::register();
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/search/class-intelligence-search-result.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/search/class-intelligence-search-normalizer.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/search/class-intelligence-search-result-sets.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/search/class-intelligence-search-window.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/search/class-intelligence-search-local.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/search/class-intelligence-provider-tool-resolver.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/search/class-intelligence-search-operator-translator.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/search/class-intelligence-provider-health.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/search/class-intelligence-search-remote-workflow.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/search/class-intelligence-search-continuations.php';
	Intelligence_Search_Remote_Workflow::register();
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/search/class-intelligence-search-remote-concurrency.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/search/class-intelligence-search-remote.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/search/class-intelligence-search-abilities.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/search/class-intelligence-search.php';

	// Built-in operator translators. The search core is provider-agnostic;
	// each translator declares its provider slug(s) via the
	// `intelligence_search_operator_translators` filter and rewrites the
	// canonical operator vocabulary into the provider's native query
	// syntax. Self-registers on require — keeps the bootstrap declarative.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/search/translators/class-intelligence-slack-search-translator.php';
	Intelligence_Slack_Search_Translator::register();

	// Read subsystem — unified hydration verb paired with search.
	// The envelope, ref parser, and resolver declarations are pure data —
	// loaded unconditionally. Local/remote/orchestrator depend on the
	// resolver from the search subsystem above.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/read/class-intelligence-read-envelope.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/read/class-intelligence-read-ref-parser.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/read/class-intelligence-bundled-read-resolvers.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/read/class-intelligence-read-url-matchers.php';
	Intelligence_Bundled_Read_Resolvers::register();
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/read/class-intelligence-read-local.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/read/class-intelligence-read-hydration.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/read/class-intelligence-read-remote.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/read/class-intelligence-read.php';

	// Explain subsystem — deterministic, provider-neutral interpretation of refs.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/explain/class-intelligence-explain-envelope.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/explain/class-intelligence-explain.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/class-intelligence-source-inventory.php';

	// Register abilities — auto-exposed via mcp-adapter, REST, CLI.
	// Each ability also registers itself as a Data Machine chat/pipeline
	// tool via the `datamachine_tools` filter (no separate BaseTool
	// wrapper layer; DM's filter is a no-op when DM is inactive).
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/abilities/register.php';

	// MCP Fetch Handler — registers MCP as a Data Machine pipeline data source.
	// Only when DM's handler infrastructure is available.
	if ( Intelligence_Runtime_Capabilities::has_data_machine() && class_exists( '\DataMachine\Core\Steps\Fetch\Handlers\FetchHandler' ) ) {
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/handlers/class-mcp-fetch-settings.php';
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/handlers/class-mcp-fetch-contract.php';
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/handlers/class-mcp-fetch-handler.php';
		new \Intelligence\Handlers\MCPFetchHandler();

		// MCP DataPacket prompt projection — compacts MCP-origin packets
		// before Data Machine serializes them into AI prompts. Canonical
		// storage/retry/replay packets stay untouched. Discovery/shape
		// based: keys off `metadata.source_type === 'mcp'` (set by every
		// MCPFetchHandler-produced packet) so any MCP server gets the
		// same compaction without provider-specific code.
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/handlers/class-intelligence-mcp-packet-projector.php';
		\Intelligence\Handlers\Intelligence_MCP_Packet_Projector::register();
	}

	// Wiki Upsert Handler — registers wiki_upsert as a Data Machine upsert
	// step handler. Wraps the `intelligence/wiki` upsert action so pipelines
	// can build and maintain knowledge-graph articles idempotently.
	if ( Intelligence_Runtime_Capabilities::has_data_machine() && class_exists( '\DataMachine\Core\Steps\Upsert\Handlers\UpsertHandler' ) ) {
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-upsert-schema.php';
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/class-intelligence-wiki-generation-disposition-contract.php';
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/handlers/class-wiki-upsert-settings.php';
		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/handlers/class-wiki-upsert-handler.php';
		Intelligence_Wiki_Generation_Disposition_Contract::register();
		new \Intelligence\Handlers\WikiUpsertHandler();
	}

	// Wiki Maintain System Task — root-scoped structural sweep over a wiki
	// subtree: detects stub leaves and exact-duplicate-title pairs, asks AI
	// for a per-issue decision, applies via wiki_move / wp_trash_post, and
	// records reversible effects via SystemTask::supportsUndo(). The task is
	// a scanner/repair primitive for each domain brain's maintain workflow,
	// not a global whole-wiki auto-maintainer. Generated/shared roots such as
	// `woocommerce/` and `acme/` should be maintained by their own
	// domain agents through root-scoped flows with root-specific rubrics.
	//
	// The `datamachine_tasks` filter for this task is registered at
	// MODULE level (see below, after intelligence_bootstrap), not in
	// here. DM's SystemAgentServiceProvider warms TaskRegistry::load()
	// at `plugins_loaded:20`, the same priority as this bootstrap, so a
	// filter registered inside the bootstrap function would lose the
	// race when DM happens to boot first (alphabetical plugin order
	// puts data-machine before intelligence on disk).
	//
	// The class file is required lazily inside the filter callback —
	// DM's TaskScheduler does `new $handler_class()` per-job, and
	// autoload is not configured for Intelligence's WP-style classes,
	// so the require_once must happen before that constructor call.

	// Agent scaffolding — SOUL.md template for Intelligence agents.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/agent/identity.php';

	// Sources content generation (used by SourcesDirective).
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/context/register.php';

	// Sources directive — injects subscriptions into AI context from DB at runtime.
	//
	// Register the directive lazily: the class file is only required when Data
	// Machine actually fires `datamachine_directives` at request-build time.
	// This keeps Intelligence from resolving `DataMachine\Engine\AI\Directives\
	// DirectiveInterface` at `plugins_loaded` via the `implements` clause on
	// SourcesDirective — any perturbation in DM's autoloader (stale opcache,
	// mid-deploy, DM absent on a managed host) would otherwise fatal Intelligence
	// at boot. Deferring to the filter callback means the interface is only
	// resolved inside DM's own request pipeline, by which point DM is guaranteed
	// loaded. Mirrors the composition contract in AGENTS.md: Intelligence is a
	// soft consumer of DM, never parse-time coupled to its class tree.
	add_filter(
		'datamachine_directives',
		function ( array $directives ): array {
			require_once INTELLIGENCE_PLUGIN_DIR . 'inc/directives/class-sources-directive.php';
			$directives[] = array(
				'class'    => \Intelligence\Directives\SourcesDirective::class,
				'priority' => 22,
				'modes'    => array( 'all' ),
			);
			return $directives;
		}
	);

	// Composable file sections — contribute intelligence section to AGENTS.md.
	// Deferred to datamachine_sections action to avoid load-order issues with data-machine core.
	add_action( 'datamachine_sections', function () {
		if ( ! function_exists( 'datamachine_agents_md_enabled' ) || ! datamachine_agents_md_enabled() ) {
			return;
		}

		require_once INTELLIGENCE_PLUGIN_DIR . 'inc/sections/register.php';
	} );

	// Keep AGENTS.md on disk in sync with live Intelligence state. The section
	// callback (inc/sections/register.php) renders configured sources from DB
	// config, so any subscription or config change needs to invalidate the
	// composable file. DM's ComposableFileInvalidation wires these to a
	// 60-second debounced regenerate_all() on `init`.
	add_filter( 'datamachine_composable_invalidation_hooks', function ( array $hooks ): array {
		if ( ! function_exists( 'datamachine_agents_md_enabled' ) || ! datamachine_agents_md_enabled() ) {
			return $hooks;
		}

		$hooks[] = 'intelligence_subscriptions_updated';
		$hooks[] = 'intelligence_config_updated';
		return $hooks;
	} );

	// Environment detection — override WP-CLI command prefix for Studio.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/sections/environment.php';

	// REST API — unified controller wrapping all abilities.
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/api/class-intelligence-rest-response-helper.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/api/class-intelligence-rest-wiki-controller.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/api/class-intelligence-rest-corpus-controller.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/api/class-intelligence-rest-sources-controller.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/api/class-intelligence-rest-memory-controller.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/api/class-intelligence-rest-youtube-controller.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/api/class-intelligence-rest-controller.php';
	Intelligence_Rest_Controller::register();
}
// @phpstan-ignore-next-line WordPress accepts a priority argument here.
add_action( 'plugins_loaded', 'intelligence_bootstrap', 20 );

require_once INTELLIGENCE_PLUGIN_DIR . 'inc/wiki/register-system-tasks.php';

/**
 * Stop bridge processes and scheduled work started by this install.
 *
 * @since 1.1.5
 */
function intelligence_deactivate(): void {
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/class-intelligence-environment.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/class-intelligence-context-bridge-manager.php';
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/class-intelligence-uninstaller.php';
	Intelligence_Uninstaller::deactivate();
}
register_deactivation_hook( __FILE__, 'intelligence_deactivate' );

/**
 * Register WP-CLI commands (always available when WP-CLI is running).
 *
 * @since 1.0.0
 */
if ( defined( 'WP_CLI' ) ) {
	require_once INTELLIGENCE_PLUGIN_DIR . 'inc/cli/register.php';
}

/**
 * Admin notice when WordPress is too old.
 *
 * @since 1.0.0
 */
function intelligence_wordpress_version_notice(): void {
	echo '<div class="notice notice-error"><p>';
	echo '<strong>Intelligence</strong> requires WordPress 7.0 or later. Please update WordPress.';
	echo '</p></div>';
}
