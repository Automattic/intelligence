# Brains

A brain is a Data Machine agent that owns one wiki root and keeps it filled from your sources. It declares which sources to search, how far back to go, which workflows run, and how graph facts are extracted. Everything a brain writes stays under its root.

Brains require [Data Machine](https://github.com/Extra-Chill/data-machine). Intelligence core ships no brains: companion plugins or bundle URLs provide them.

## Minimal definition

A brain is the `agent_config.intelligence_wiki_brain` block of a Data Machine agent. This is the smallest useful definition:

```json
{
  "bundle_type": "wiki_brain",
  "root": "acme",
  "sources": [
    {
      "slug": "acme-github",
      "source_profile": "github.search-issues",
      "query": "repo:example-org/acme architecture",
      "backfill": { "since": "2023-01-01" }
    }
  ]
}
```

`bundle_type` must be `wiki_brain` and `root` is required. Each `sources` entry is a [query set](glossary.md): a slug, a [source profile](glossary.md), a search `query`, and an optional `backfill` start date.

Inside a Data Machine bundle, the block sits in the bundle's `manifest.json`:

```json
{
  "bundle_slug": "acme-wiki",
  "bundle_version": "1.0.0",
  "agent": {
    "slug": "acme-wiki",
    "agent_config": {
      "intelligence_wiki_brain": { "bundle_type": "wiki_brain", "root": "acme", "sources": [] }
    }
  }
}
```

## Defaults

`Intelligence_Wiki_Brain_Normalizer` fills these values only when the definition leaves them out. Anything you declare wins. Maps merge key by key; a declared list replaces the default list. Declared slugs are never rewritten.

| Key | Default |
|---|---|
| `slug` | the root |
| `agent` | `<root>-wiki` |
| `display_title` | the root's registered title, or the root slug |
| `workflows.generate` | runner `pipeline`, status `active`, pipeline `<root>-history`, flow `<root>-history-queue` (only when no flow is declared), and refill `{enabled: true, limit: 8, stale_after_days: 14, min_queue_depth: 0}` |
| `workflows.maintain` | task `wiki_maintain`, runner `system_task`, status `active`, scoped to the root, `dry_run` and `stage_pending_actions` on |
| `workflows.graph` | task `wiki_graph_extract`, runner `pipeline`, status `active`, pipeline `<root>-graph`, flow `<root>-graph-queue`, `params.limit` `5`. Setting `runner` to `system_task` drops the flow and pipeline slugs. |
| `workflows.refresh`, `workflows.indexes`, `workflows.audit` | status `planned` |
| query set `topic` | `general` |
| query set `source` | the provider part of `source_profile` (`github.search-issues` → `github`) |
| query set `status` / `priority` | `active` / `50` |
| query set `backfill` | when `since` is set: `until` `today`, `interval` `month`, `direction` `newest-first` |
| `source_coverage.source_lanes` | one lane per query-set source that has no declared lane |
| `graph_config` | enabled, `confidence_floor` `0.75`, the standard decision-graph entity types and relation predicates (see `Intelligence_Wiki_Brain_Normalizer::default_graph_config()`) |

## Full form (overrides)

Declare any key to override its default. `sources` is shorthand for `source_coverage.query_sets`; when both contain the same slug, the `source_coverage.query_sets` entry wins.

```json
{
  "bundle_type": "wiki_brain",
  "root": "acme",
  "agent": "acme-maintainer",
  "display_title": "Acme Engineering",
  "source_coverage": {
    "source_lanes": {
      "github": { "source_profile": "github.search-issues", "mcp_server": "example" }
    },
    "query_sets": {
      "acme-github": {
        "source_profile": "github.search-issues",
        "topic": "architecture",
        "query": "repo:example-org/acme architecture",
        "priority": 80,
        "backfill": { "since": "2023-01-01", "interval": "week" }
      }
    }
  },
  "workflows": {
    "generate": {
      "flow_slug": "acme-ingest",
      "background": { "refill": { "limit": 4, "stale_after_days": 7 } }
    },
    "graph": { "params": { "limit": 10 } }
  },
  "graph_config": { "confidence_floor": 0.85 }
}
```

Query sets also accept `mode` (`search`, `list`, or `fetch`; non-search modes need a `tool`), `params`, `pagination`, `lane`, `flow`, `status` (`active`, `planned`, `paused`, `retired`), and `description`.

## Where brains come from

`Intelligence_Wiki_Brains::all()` reads the `intelligence_wiki_brains` filter, keyed by root, and normalizes each entry. Intelligence feeds that filter from two places:

1. **Plugin-provided bundles** — `manifest.json` files returned by the `intelligence_wiki_brain_manifest_paths` filter. These win over installed agents for the same root.
2. **Installed Data Machine agents** — any agent whose config has `intelligence_wiki_brain.bundle_type = wiki_brain`.

Plugins can also add code-defined brains to `intelligence_wiki_brains` directly.

## Install a brain

For a bundle a plugin provides through `intelligence_wiki_brain_manifest_paths`, install its agent by root:

```bash
wp intelligence wiki brain acme install --dry-run --format=json
wp intelligence wiki brain acme install --owner=1
```

For a bundle on disk or at a URL, use Data Machine's installer and review the diff first:

```bash
wp datamachine agents diff <bundle-path-or-url> --format=json
wp datamachine agents install <bundle-path-or-url> --dry-run --format=json
wp datamachine agents install <bundle-path-or-url> --owner=<user> --yes
```

After install, configure the context servers the brain's sources need (see [Context servers](context-servers.md)), then check the flows, schedules, and `wiki_upsert` roots before running anything.

A bundle may carry a `wiki/` folder of markdown pages. When a brain bundle is installed, Intelligence imports that folder under the brain's root; when a brain agent is exported, Intelligence adds the root's pages to the bundle's `wiki/` folder. Bundles must not contain secrets, user memory, or run history.

## Inspect brains

These commands need at least one installed brain.

```bash
wp intelligence wiki brain                      # list brains
wp intelligence wiki brain acme                 # workflows, query sets, coverage holes, queue candidates
wp intelligence wiki brain acme --format=json
wp intelligence wiki brain agents               # which Data Machine agent owns each brain
wp intelligence wiki brain acme validate        # validate generated source-window queue patches
wp intelligence wiki brain workflow status acme
```

## Coverage planning and refill

The coverage planner expands each query set's `backfill` into windows and skips windows already recorded as processed in Data Machine. It orders work by window first, then query-set priority, so all query sets cover recent months before any one of them walks deep history.

```bash
wp intelligence wiki brain acme plan --limit=5 --format=json
wp intelligence wiki brain acme enqueue acme-github --flow=<flow-id>
wp intelligence wiki brain acme refill --flow=<flow-id> --limit=5
wp intelligence wiki brain refill --all --limit=25 --per-root=5 --dry-run
```

`enqueue` queues one query set, `refill` queues the next windows for one root, and `refill --all` applies global and per-root caps across every brain. Data Machine also runs the `wiki_brain_refill` system task every five minutes across all brains whose generate workflow has refill enabled (up to 100 windows per tick). Turn it off with the Data Machine setting `wiki_brain_refill_enabled`. A matching `wiki_graph_maintain` tick (setting `wiki_graph_maintain_enabled`) maintains graph data on the same schedule.

When a window returns a full page of results, it is treated as saturated and split into smaller child windows at run time.

`wp intelligence wiki brain acme refresh-sources --dry-run` queues refreshes for existing pages from their stored source URLs.

## Workflows

Each brain has three active workflow families:

| Workflow | Runs | Writes |
|---|---|---|
| `generate` | A Data Machine pipeline that fetches query-set windows and writes pages through `wiki_upsert`. | Wiki pages with provenance under the root. |
| `graph` | `wiki_graph_extract`, through a pipeline or system task. | Graph entities and relations for the root. |
| `maintain` | The `wiki_maintain` system task. | Staged structural fixes (moves, trash, stubs) as pending actions. |

Dispatch one by hand:

```bash
wp intelligence wiki brain workflow run acme maintain --dry-run
wp intelligence wiki brain workflow run acme graph
```

Generate pipelines mount `wiki_upsert` at the brain root, so prompts pass `parent_path` relative to the root: `architecture`, not `acme/architecture`.

## Maintenance

`wiki_maintain` is a Data Machine system task, not a `wp intelligence` subcommand. It scans one root for stub leaves, duplicate titles, and hierarchy problems:

```bash
wp datamachine system run wiki_maintain --param=root_path:acme --param=dry_run:1
```

Always pass `root_path` and start with `dry_run=1`. Related tools:

```bash
wp intelligence wiki dedupe acme                 # preview semantic duplicates (read-only)
wp intelligence wiki timeline --root=acme --materialize
wp intelligence wiki graph analytics --root=acme
```

Other system tasks registered by Intelligence: `wiki_graph_maintain`, `wiki_source_refresh`, `wiki_generated_page_decision`, and `wiki_timeline_materialize`.

The recurring tasks (`wiki_brain_refill`, `wiki_graph_maintain`, `wiki_generated_page_decision` and `wiki_timeline_materialize`) are off by default while the site has no wiki articles and no brains, and start once either exists. A brain added in code must be registered before `init` priority 5 to count. Each task's `<task>_enabled` Data Machine setting overrides the default.

## Review queue

Maintenance and graph extraction stage risky changes as pending actions in the Agents API store. Frontends review them through Intelligence's REST contract instead of calling Data Machine or Agents API directly:

```http
GET  /wp-json/intelligence/v1/wiki/review-items?root=acme&limit=50
GET  /wp-json/intelligence/v1/wiki/review-items/<action_id>?root=acme
POST /wp-json/intelligence/v1/wiki/review-items/<action_id>
Content-Type: application/json

{ "root": "acme", "decision": "accept", "note": "Evidence supports the change." }
```

Decisions are `accept`, `reject`, and `keep_pending`. `accept` and `reject` resolve the pending action through Agents API. Only the person the action was raised for, or someone with `manage_options`, can decide it, and they also need permission for the change itself, such as `edit_post` on the article. An accepted change is applied once. Access defaults to `edit_pages`; change it with the `intelligence_wiki_review_capability` filter.

Each item has a stable shape:

```json
{
  "id": "act_...",
  "kind": "wiki_graph_exception",
  "review_type": "graph_fact",
  "status": "pending",
  "title": "Stage wiki graph exception for acme",
  "root": "acme",
  "proposed_action": { "action": "accept_graph_fact", "reasons": ["risky_predicate"] },
  "source_evidence": { "canonical_source_id": "github:example-org/acme#123" },
  "confidence": 0.78,
  "risk": { "level": "high", "reasons": ["risky_predicate"] },
  "affected": { "pages": [123], "entities": ["entity-a", "entity-b"] },
  "rollback_notes": "Accepted graph facts are written through the wiki graph store.",
  "reviewer_actions": ["accept", "reject", "keep_pending"],
  "created_at": "2026-06-06T00:00:00Z",
  "summary": "Short reviewer summary",
  "preview": { "type": "wiki_graph_exception", "summary": "Short preview" }
}
```

| Pending action kind | Review type | Source |
|---|---|---|
| `intelligence_wiki_generated_page_decision` | `generated_page` | Ambiguous generated page creation or update. |
| `intelligence_wiki_private_identifier_review` | `audit_finding` | Generated text that needs a safety review. Can only be rejected. |
| `wiki_maintain_mutation` | `wiki_structure` | Moves, trash, dedupe, and stub creation from `wiki_maintain`. |
| `wiki_graph_exception` | `graph_fact` | Graph relations that need a decision. |

The `wiki_generated_page_decision` and `wiki_graph_maintain` tasks decide clear cases themselves. Those actions are recorded as decided by `system:wiki-generated-page-decision`, `system:wiki-graph-maintain`, or `system:wiki-graph-maintain-ai-review`. An AI review's `reason`, `evidence`, and `consulted_agent` are kept under `review` in the action's stored result, or with the error in the job's result when applying the change fails.

Without Data Machine's and Agents API's pending-action abilities, the endpoints return a structured unavailable error.

## Choosing the right tool

| Need | Use |
|---|---|
| List brains | `wp intelligence wiki brain` |
| Inspect one brain's workflows and sources | `wp intelligence wiki brain <root>` |
| Read a known page | `wp intelligence read wiki:<root>/<path>` |
| Search inside the wiki | `wp intelligence wiki search <query>` |
| Search the wiki plus remote sources | `wp intelligence search <query> --in=wiki,<providers>` |
| See a root's history | `wp intelligence wiki chronology --parent=<root>` |
| List pages a pipeline generated | `wp intelligence wiki list --agent=<agent> --pipeline=<pipeline>` |
| Scan and repair one root | `wp datamachine system run wiki_maintain --param=root_path:<root> --param=dry_run:1` |

Generated pages carry freshness metadata (last checked, stale reason, refresh priority, new source since update) so refresh workflows can revisit stale pages instead of regenerating everything.

## Safety rules

- Keep every operation scoped to one root. A brain must not reorganize another root.
- Run structural changes as dry runs first, and stage destructive changes as pending actions.
- Treat auto-created parent stubs as placeholders until someone reviews them.
- Use [Wiki](wiki.md) commands to read and edit brain pages; use broad `wp intelligence search` when you do not know which root owns a topic.
