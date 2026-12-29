# Wiki Internals

How the wiki is stored, converted, rendered, and projected into a graph. For day-to-day use, see [Wiki](wiki.md).

## Storage

`Intelligence_Wiki_Post_Type` registers `wiki` as a hierarchical post type. Each article stores raw markdown in `post_content`; hierarchy is the normal WordPress `post_parent` chain, so a path such as `acme/backlog/report-43` is a chain of slugs.

| File (`inc/wiki/`) | Responsibility |
|---|---|
| `class-intelligence-wiki-post-type.php` | Registers the hierarchical `wiki` post type. |
| `class-intelligence-wiki-format.php` | Declares markdown as the wiki content format and calls Data Machine for conversion. |
| `class-intelligence-wiki-roots.php` | Filter-backed registry of top-level roots (`intelligence_wiki_roots`). |
| `class-intelligence-wiki-post-path-resolver.php` | Resolves slug paths and auto-creates missing parent stubs. |
| `class-intelligence-wiki-provenance.php` | Stores source lineage, source visibility, and freshness metadata on demand. |
| `class-intelligence-wiki-public-read-policy.php` | Decides which wiki data public surfaces may expose. |
| `class-intelligence-wiki-private-access.php` | Closes front-end, feed, and core REST paths when the wiki is private. |
| `class-intelligence-wiki-template.php` | Registers the server-rendered wiki blocks (`intelligence/wiki-tree`, `wiki-breadcrumbs`, `wiki-children`, `wiki-backlinks`, `wiki-semantic-graph`). It does not register page templates. |
| `class-intelligence-wiki-wikilink-render.php` | Renders `[[slug]]` wikilinks as links at display time. |
| `class-intelligence-wiki-linkgraph.php` | Registers a `wikilink` extractor and resolver with Data Machine's link graph (backlinks, orphans). |
| `class-intelligence-wiki-frontmatter.php` | Adds Data Machine agent and pipeline provenance to Markdown Database Integration frontmatter. |
| `class-intelligence-wiki-observation-frontmatter.php` | Adds observation metadata (source, observed date, claim kind) to frontmatter for observation entries. |

Provenance and freshness metadata are written when needed; there is no migration.

## Content format

```text
Abilities, CLI, and pipelines speak markdown
        |
        v
wp_posts.post_content stores markdown for post_type=wiki
        |
        v
Data Machine converts at editor and render boundaries
        |
        v
Markdown Database Integration (optional) mirrors the same bytes to .md files
```

| Edge | Shape | Owner |
|---|---|---|
| Agent, CLI, or pipeline write | Markdown | Intelligence wiki abilities and `wiki_upsert` |
| Stored `post_content` | Markdown | Intelligence policy, declared through the `datamachine_post_content_format` filter |
| Front-end and REST render | HTML | Data Machine content-format conversion |
| Block editor save | Blocks converted back to markdown | Data Machine, called from Intelligence's wiki insert hook |
| Files on disk | Same markdown bytes | Markdown Database Integration (optional) |

Rules:

- Keep wiki abilities markdown-native; never store a mix of blocks and markdown.
- Convert only through Data Machine's content-format API. Intelligence does not depend on Blocks Engine or another converter directly; `tests/dependencies/no-bfb-bootstrap-dependency-smoke.php` keeps the retired converters out.
- Markdown Database Integration is an optional projection, not a converter. The database stays canonical inside a live site; frontmatter only makes exported files self-contained.

With Markdown Database Integration active, files mirror the hierarchy:

```text
wp-content/markdown/wiki/
  personal/projects/intelligence.md
  acme/incidents/cache-warmup-latency.md
```

## Upsert

`intelligence/wiki-upsert` is the idempotent write primitive. It finds an article by explicit slug or by the title slug within the parent, creates it if missing, updates it when content changed, and returns `no_change` otherwise. Slash parent paths auto-create missing stubs.

With Data Machine active, `inc/handlers/class-wiki-upsert-handler.php` registers a `wiki_upsert` pipeline step that wraps the same ability. `inc/wiki/class-intelligence-wiki-upsert-schema.php` defines the provenance and freshness schema, and `inc/handlers/class-wiki-upsert-settings.php` defines the step settings. The `fixed_parent_path` setting mounts the step at a path; the AI's `parent_path` is joined under that mount and cannot escape it.

A representative AI tool call for a step mounted at `acme`:

```json
{
  "title": "Project Status",
  "parent_path": "projects/intelligence",
  "content": "## Current state\n\n..."
}
```

## Graph

The wiki has two graph layers:

1. **Link graph.** `Intelligence_Wiki_Linkgraph` feeds wikilinks into Data Machine's link graph, which powers the `intelligence/wiki-backlinks` block and orphan reports.
2. **Knowledge graph.** Root-scoped entities and relations extracted from pages and stored in Intelligence's own tables (`Intelligence_Wiki_Graph_Tables`). Key classes:

| Class | Role |
|---|---|
| `Intelligence_Wiki_Graph_Schema` | Entity types and relation predicates allowed for a root. |
| `Intelligence_Wiki_Graph_Extractor` | Builds extraction envelopes and validates candidate payloads. |
| `Intelligence_Wiki_Graph_Canonicalizer` | Merges entity aliases into canonical entities. |
| `Intelligence_Wiki_Graph_Write_Policy` | Decides which facts are written automatically and which are staged for review. |
| `Intelligence_Wiki_Graph_Store` | Reads and writes graph rows and builds visual graph responses. |

Use the CLI to inspect or run extraction. These commands need a brain for the root:

```bash
wp intelligence wiki graph view --root=acme --limit=25
wp intelligence wiki graph analytics --root=acme --stale-days=14
wp intelligence wiki graph extract --root=acme --limit=5 --dry-run
wp intelligence wiki graph run --root=acme --dry-run --auto-write --stage-exceptions
```

Abilities `intelligence/wiki-graph-search-entities` and `intelligence/wiki-graph-related-entities` expose graph lookups to agents, and `GET /intelligence/v1/wiki/graph/<root>` serves visual graph data.

### Relation metadata

Relations can carry optional `metadata`, separate from source provenance, for focused views such as decision alignment and timelines:

| Field | Purpose |
|---|---|
| `alignment` | `green`, `amber`, or `red` alignment signal. |
| `status` | Relation state, such as active or resolved. |
| `detail` | Why the relation exists. |
| `occurred_at` | Event timestamp for timeline views. |
| `resolved_at` | When a decision or tension was resolved. |
| `domain` | Brain-defined grouping label. |
| `actor` | Brain-defined actor label. |
| `role` | Brain-defined actor role. |

Metadata is stored with the relation's provenance and returned as top-level fields in visual graph responses. Source trust still comes from `provenance.url`, `provenance.quote`, and `provenance.evidence_snippet`.

## Safety

- Frontmatter and link-graph integrations hook filters and do nothing when the other plugin is absent.
- Maintenance and graph extraction are root-scoped; there is no whole-wiki auto-maintainer.
- Destructive structural changes are staged as pending actions, which Agents API stores and applies once accepted, and use system-task undo where available.
