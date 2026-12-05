# Glossary

Terms used across the Intelligence docs. "Operator" refers only to search operators such as `--from` or `--in-channel`; people are "users" or "maintainers".

| Term | Meaning |
|---|---|
| **Backfill window** | One date range of a query set's history, such as one month. A query set with a `backfill` contract (`since`, optional `until`, `interval`, `direction`) expands into windows that are queued newest first by default. See [Brains](brains.md#coverage-planning-and-refill). |
| **Brain** | A Data Machine agent that owns one wiki root and keeps it current. Its definition lives in `agent_config.intelligence_wiki_brain` and declares sources, workflows (`generate`, `graph`, `maintain`), and graph config. See [Brains](brains.md). |
| **Bridge** | `bin/mcp-bridge.mjs`, a small Node.js process that keeps stdio MCP servers warm and lets several PHP requests share them over a local TCP port. Used only when the host reports shell access; otherwise each request starts its own stdio process. See [Context servers](context-servers.md#stdio-servers-and-the-bridge). |
| **Context server** | An MCP server registered in Intelligence config under a key (for example `example`). A context server that exposes a load-provider tool contributes one or more providers to federated search and read. See [Context servers](context-servers.md). |
| **Continuation** | An opaque token returned when remote search is still running in the background. Pass it back to resume the same search without starting a new one. Requires Agents API. See [Search and read contracts](search-read-contracts.md#remote-search-operations). |
| **Corpus** | The body of content a brain produces and maintains: the wiki subtree under its root, plus its graph facts. |
| **Graph** | Root-scoped entities and relations extracted from wiki pages (people, projects, decisions, and so on), stored in Intelligence graph tables with provenance. Inspect with `wp intelligence wiki graph`. See [Wiki internals](wiki-internals.md#graph). |
| **Observation** | An immutable, dated wiki entry that records one thing learned from one source. Written by the `intelligence/wiki-observe` ability under `observations/YYYY/MM/DD/`. |
| **Provenance** | Source records attached to a generated wiki page: provider, source ID, URL, title, fetch time, confidence, and source visibility. Search and read results carry the same data under `access.provenance`. |
| **Query set** | One search a brain runs against one source: a slug, a `source_profile`, a `query`, an optional `topic`, and an optional `backfill` contract. The `sources` list in a brain definition is a list of query sets. |
| **Refill** | Queuing the next unprocessed backfill windows of a brain's query sets into its Data Machine fetch flow. Runs on demand (`wiki brain <root> refill`) or from the `wiki_brain_refill` system task. Already-queued windows are skipped. |
| **Root** | A top-level wiki page that scopes one area of the wiki, such as `personal` or `acme`. Roots are registered through the `intelligence_wiki_roots` filter or brain definitions. Maintenance and graph work stay inside one root. |
| **Saturation** | When a backfill window returns a full (capped) page of results, Intelligence assumes it has more and splits it into smaller child windows at run time. |
| **Source lane** | A brain's grouping of query sets by source (for example, all `github` query sets). Lanes are inferred from each query set's `source_profile` unless declared. |
| **Source profile** | A dotted ID such as `github.search-issues` naming a provider and the kind of fetch to run. The part before the dot is the provider (the query set's `source`). |
