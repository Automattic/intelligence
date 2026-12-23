# Extending Intelligence

Intelligence implements behavior as WordPress abilities. WP-CLI commands, REST routes, MCP tools, and Data Machine chat/pipeline tools are thin wrappers that call those abilities, so new behavior should start as an ability.

## Abilities

All abilities are registered with `wp_register_ability()` from `inc/abilities/register.php`. With the MCP Adapter active, they appear as MCP tools; with Data Machine active, each one is also a chat and pipeline tool (through the `datamachine_tools` filter).

**Search and read** (`intelligence-search` category)

| Ability | Purpose |
|---|---|
| `intelligence/search` | Federated search across the wiki, agent memory, context-server providers, and first-party abilities. |
| `intelligence/read` | Hydrate a ref (URL, `<source>:<id>`, `wiki:`, or `memory:`) into full content. |
| `intelligence/explain` | Provider-specific context for a ref through a declared resolver and adapter. |
| `intelligence/patterns` | Find repeated actionable patterns in a bounded, filtered set of search results. Read-only. |
| `intelligence/youtube` | Search YouTube, list channel uploads, and read video details. |

**Wiki** (`intelligence-wiki` category)

| Ability | Purpose |
|---|---|
| `intelligence/wiki-tree` | Full parent/child tree. |
| `intelligence/wiki-read` | Read one article by slug, path, or ID. |
| `intelligence/wiki-list` | Paginated list with agent, pipeline, and status filters. |
| `intelligence/wiki-search` | Full-text wiki search with snippets. |
| `intelligence/wiki-create` | Create an article. |
| `intelligence/wiki-update` | Replace an article's content. |
| `intelligence/wiki-upsert` | Create or update idempotently by title and parent, or by slug. |
| `intelligence/wiki-add-document` | Create or update an article from a media library file. See [Wiki](wiki.md#documents). |
| `intelligence/wiki-append` | Append markdown to an article. |
| `intelligence/wiki-patch` | Find and replace one unique string. |
| `intelligence/wiki-replace-section` | Replace the body under one heading. |
| `intelligence/wiki-delete` | Trash an article. |
| `intelligence/wiki-move` | Reparent an article. |
| `intelligence/wiki-move-batch` | Reparent many articles with per-item errors. |
| `intelligence/wiki-observe` | Append an immutable dated [observation](glossary.md). |
| `intelligence/wiki-chronology` | Time-bucketed view of pages. |
| `intelligence/wiki-timeline` | Distilled timeline events for a root. |
| `intelligence/wiki-import` | Import from a registered adapter (Obsidian, markdown folder, OKF). |
| `intelligence/wiki-brain-list` | List brains and whether their roots have content. |
| `intelligence/wiki-brain-retrieve` | Search articles and graph context inside one brain root. |
| `intelligence/wiki-brain-recent-signals` | Recent article, chronology, and graph signals for one root. |
| `intelligence/wiki-graph-search-entities` | Search graph entities in one root. |
| `intelligence/wiki-graph-related-entities` | Relations touching one entity. |

**Agent and config**

| Ability | Purpose |
|---|---|
| `intelligence/discover` | Connect to context servers and discover team, role, and subscriptions. |
| `intelligence/update-config` | Update per-agent config: team, role, subscriptions, and context servers. |
| `intelligence/provision-agent` | Enable Intelligence on a Data Machine agent (`agent`, else the current user's agent, else a newly created one) and save its Intelligence config. Requires Data Machine. |

Destructive wiki abilities accept `preview: true` to stage the change as a pending action instead of applying it. Data Machine stages it, and Agents API stores it and applies it once when someone accepts it.

Callers inside PHP should use `Intelligence_Ability_Invoker`, which resolves the ability, runs it, and turns missing abilities and `WP_Error` results into one envelope shape.

### Adding an ability

- Accept and return JSON-compatible arrays.
- Preserve source identifiers so `search` results can be passed to `read`.
- Report a missing optional provider as an unavailable state, never a fatal error.
- Check permissions in the ability's permission callback, and keep domain helpers transport-agnostic.

## REST routes

All routes are under `/wp-json/intelligence/v1`.

| Method | Route | Purpose |
|---|---|---|
| `GET`, `POST` | `/search` | `intelligence/search`. `GET` takes `q`, `sources`, `limit`, `since`, `until`, `continuation`, `wait`, and more. |
| `GET`, `DELETE` | `/search/operations/<operation_id>` | Read or cancel a background remote search. |
| `POST` | `/read` | `intelligence/read`. |
| `GET` | `/frontend` | Frontend route contract. See [Frontend contracts](frontend-contracts.md). |
| `GET`, `PUT` | `/config` | Read or update config (`manage_options`). |
| `POST` | `/provision-agent` | `intelligence/provision-agent` (`manage_options`). |
| `GET`, `POST` | `/sources` | List or add source subscriptions. |
| `GET` | `/sources/inventory` | Live source inventory (same data as `wp intelligence sources list`). |
| `DELETE` | `/sources/<id>` | Remove a subscription. |
| `GET`, `PUT` | `/memory` | Read or write agent memory. |
| `GET`, `POST` | `/wiki` | List or create articles. |
| `GET`, `PUT`, `DELETE` | `/wiki/<id>` | Read, update, or trash one article. |
| `POST` | `/wiki/<id>/move`, `/wiki/<id>/append`, `/wiki/<id>/patch`, `/wiki/<id>/replace-section` | Incremental edits. |
| `POST` | `/wiki/move-batch`, `/wiki/import` | Batch move and import. |
| `GET` | `/wiki/tree`, `/wiki/search`, `/wiki/chronology`, `/wiki/timeline` | Navigation and history. |
| `GET` | `/wiki/brains`, `/wiki/brains/<root>` | Brain list and status. |
| `GET` | `/wiki/graph`, `/wiki/graph/<root>`, `/wiki/graph/<root>/analytics` | Graph data. |
| `GET`, `POST` | `/wiki/review-items`, `/wiki/review-items/<action_id>` | Review queue. See [Brains](brains.md#review-queue). |
| `GET` | `/youtube/search`, `/youtube/channel/<channel_id>`, `/youtube/video/<video_id>` | YouTube. |

Abilities registered with `show_in_rest` are also reachable through the core Abilities API REST endpoints.

## Hooks

| Hook | Use |
|---|---|
| `intelligence_wiki_roots` | Register wiki roots. |
| `intelligence_wiki_brains` | Register code-defined brains. |
| `intelligence_wiki_brain_manifest_paths` | Point Intelligence at brain bundle `manifest.json` files a plugin ships. |
| `intelligence_wiki_root_declaration_paths` | Point Intelligence at standalone root declaration JSON files. |
| `intelligence_wiki_import_adapters` | Add wiki import adapters. |
| `intelligence_wiki_document_text` | Supply the text of a file added with `wiki-add-document`. See [Wiki](wiki.md#documents). |
| `intelligence_okf_import_document` | Normalize OKF documents before import. |
| `intelligence_search_operator_translators` | Add provider-specific search operator translators. See [Search and read contracts](search-read-contracts.md#operator-translators). |
| `intelligence_federated_search_server_timeout`, `intelligence_federated_search_total_timeout` | Adjust remote search time budgets. |
| `intelligence_patterns_noise_patterns`, `intelligence_patterns_is_noise` | Add noise rules to `patterns`. |
| `intelligence_config_string_keys` | Add config keys accepted by `wp intelligence config set` and `PUT /config`. |
| `intelligence_wiki_visibility` | Make the wiki `public` or `private`. See [Wiki](wiki.md#visibility). |
| `intelligence_private_wiki_viewable`, `intelligence_wiki_post_type_args` | Adjust private-wiki access and post type args. |
| `intelligence_wiki_review_capability` | Capability for the review queue. |
| `intelligence_frontend_mode`, `intelligence_frontend_section_prefix`, `intelligence_frontend_private_surface_readable` | Frontend route mode and access. |
| `intelligence_host_has_shell`, `intelligence_host_has_writable_content_directory` | Host capability signals. Both default to `false`. |
| `intelligence_disallow_command_servers` | Turn stdio command servers off (or back on). Defaults to `true` under `DISALLOW_FILE_MODS` or `INTELLIGENCE_DISALLOW_COMMAND_SERVERS`. |
| `intelligence_streamable_http_reject_unsafe_urls` | Allow Streamable HTTP MCP servers on private or local addresses. |
| `intelligence_mcp_max_response_bytes` | Largest single MCP message read from any transport. Default 16 MiB. |

## Bootstrap

`intelligence.php` hooks `intelligence_bootstrap()` on `plugins_loaded` at priority 20. Load order matters: helpers, then the wiki post type and roots, brains and graph classes, wiki format and blocks, sources and config, context client, search, read, explain, abilities, optional Data Machine handlers, and finally REST controllers.

- **WordPress older than 7.0:** bootstrap stops and an admin notice is shown.
- **Data Machine missing:** handlers, tools, directives, system tasks, and pending actions are skipped. Wiki, search, read, and config keep working; config is stored in a WordPress option.
- **Host shell or disk not reported:** local process and disk features stay off.

Three patterns keep optional dependencies safe:

1. Pure helpers load unconditionally.
2. Effectful adapters load only after checking for the framework class (for example, Data Machine's fetch and upsert handler base classes).
3. Classes that implement another plugin's interface are required inside that plugin's filter callback (for example, the sources directive inside `datamachine_directives`).

WP-CLI commands are registered from `inc/cli/register.php` whenever WP-CLI runs. System tasks are registered from `inc/wiki/register-system-tasks.php` at file load, before bootstrap, because Data Machine may build its task registry at the same `plugins_loaded` priority.

Place new modules after the modules they depend on, and register lazily when a dependency is optional.

## Data Machine integration

| Integration | Source | Purpose |
|---|---|---|
| Ability tools | `inc/abilities/*` | Every ability is a chat and pipeline tool. |
| MCP fetch step | `inc/handlers/class-mcp-fetch-handler.php` | Fetch pipeline input from a context server. Packets carry `metadata.source_type = mcp`. |
| MCP packet projection | `inc/handlers/class-intelligence-mcp-packet-projector.php` | Compact MCP packets before they enter prompts; stored packets stay unchanged. |
| `wiki_upsert` step | `inc/handlers/class-wiki-upsert-handler.php` | Write wiki pages from pipelines through `intelligence/wiki-upsert`. |
| Sources directive | `inc/directives/class-sources-directive.php` | Add configured source subscriptions to AI request context. |
| Composable `AGENTS.md` sections | `inc/sections/register.php` | Add live Intelligence state to Data Machine's generated agent files; regenerated when `intelligence_subscriptions_updated` or `intelligence_config_updated` fires. |
| System tasks | `inc/wiki/register-system-tasks.php` | `wiki_maintain`, `wiki_graph_extract`, `wiki_graph_maintain`, `wiki_source_refresh`, `wiki_brain_refill`, `wiki_generated_page_decision`, `wiki_timeline_materialize`. |
| Bundle wiki extras | `inc/wiki/register-bundle-extras-import.php` | Import a brain bundle's `wiki/` folder on install; export the root's pages on bundle export. |
| Config projection policy | `inc/class-intelligence-agent-config-projection-policy.php` | Keep context servers and auth references out of bundle tracking while preserving local values. |

New system tasks must take an explicit root, state whether they write, and keep enough metadata for review and undo.
