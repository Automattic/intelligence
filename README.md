# Intelligence

An agent-maintained wiki and federated search across your knowledge sources, native to WordPress.

## What you get

- **A wiki** — hierarchical markdown articles stored as native WordPress posts (`wiki` post type), with source provenance and freshness metadata.
- **Federated search and read** — one `search` / `read` surface over the local wiki, agent memory, first-party abilities, and any MCP context servers you connect.
- **Brains (optional)** — agent-owned wiki subtrees that fill themselves from your sources on a schedule, with graph extraction and root-scoped maintenance.

Every feature is a WordPress ability, so the same behavior is available from WP-CLI, REST, MCP clients, and Data Machine chat and pipelines.

## Requirements

| Dependency | Required? | What it unlocks |
|---|---|---|
| WordPress 7.0+ | Required | Everything. Without it the plugin shows an admin notice and stays inactive. |
| PHP 8.1+ | Required | — |
| [Data Machine](https://github.com/Extra-Chill/data-machine) | Optional | Brains, agents and agent provisioning, agent memory, pipelines/flows (including the `wiki_upsert` step), scheduled refill and maintenance, review queues (pending actions, including wiki `preview=true` edits), AGENTS.md sections, and markdown/block conversion in the editor. The wiki (read and write), federated search/read, context servers, CLI, REST and abilities all work without it. |
| [Agents API](https://github.com/Automattic/agents-api) | Optional | Background remote search with resumable continuations, brain-scoped frontend chat, and approving staged wiki changes (0.58.0 or later). |
| [MCP Adapter](https://github.com/WordPress/mcp-adapter) | Optional | Exposes Intelligence abilities as MCP tools to Claude, Cursor, and other MCP clients. |
| [Markdown Database Integration](https://github.com/Automattic/markdown-database-integration) | Optional | Mirrors wiki posts to `.md` files on disk, with provenance frontmatter. |

Host shell features, such as the warm stdio MCP bridge and disk-backed memory, stay off until the host opts in through the `intelligence_host_has_shell` filter; a coding-agent host integration such as [WP Coding Agents](https://github.com/Extra-Chill/wp-coding-agents) does this for you. Managed hosts normally leave it off.

## Quick start (5 minutes)

These steps need only WordPress and Intelligence; no Data Machine. On a [WordPress Studio](https://developer.wordpress.com/studio/) site, run `studio wp` instead of `wp`.

```bash
# 1. Install and activate.
git clone https://github.com/Automattic/intelligence.git wp-content/plugins/intelligence
cd wp-content/plugins/intelligence && composer install --no-dev && cd -
wp plugin activate intelligence

# 2. Create a wiki page, then read it back by ref.
wp intelligence wiki create "Getting Started" --content="# Getting Started

Intelligence stores this page as markdown."
wp intelligence read wiki:getting-started

# 3. Search locally (wiki, plus agent memory when Data Machine is active).
wp intelligence search "markdown" --local
```

Add `--parent=<slug-path>` to nest a page; missing intermediate pages in a multi-segment path such as `notes/meetings` are created as empty stubs. See [Wiki](docs/wiki.md) for editing, moving, and importing pages.

## Connect a source

Remote sources come from MCP **context servers**. The example below needs a reachable MCP server at a URL you control; replace the URL and tool names with your server's values.

```bash
# Register a context server under the key "example".
wp intelligence config set --context-server-key=example \
  --context-server='{"transport":"streamable-http","url":"https://mcp.example.com/mcp","load_provider_tool":"load_provider","execute_tool_tool":"execute_tool"}'

# Discover the server's providers and subscriptions.
wp intelligence discover --server=example

# Check what is searchable and diagnose anything missing.
wp intelligence sources list
wp intelligence sources doctor --provider=github

# Search one provider, or several sources at once.
wp intelligence search "release blockers" --in=github
wp intelligence search "release blockers" --in=wiki,github --since=30d
```

See [Context servers](docs/context-servers.md) for transports, auth, and direct servers.

## Use from AI clients

- **MCP clients** — install the MCP Adapter. Intelligence abilities such as `intelligence/search`, `intelligence/read`, and `intelligence/wiki-upsert` appear as MCP tools.
- **REST** — `GET|POST /wp-json/intelligence/v1/search`, `POST /wp-json/intelligence/v1/read`, and the `/wp-json/intelligence/v1/wiki/*` routes. Requests need an authenticated user (for example, an application password).
- **Data Machine chat and pipelines** — with Data Machine active, every ability is registered as a chat/pipeline tool, and `wiki_upsert` is available as a pipeline step.

See [Extending](docs/extending.md) for the full list of abilities and REST routes.

## Brains (optional, needs Data Machine)

A brain is a Data Machine agent that owns one wiki root and keeps it filled from your sources. A brain is declared in the agent's `agent_config.intelligence_wiki_brain` block. This is the smallest useful definition:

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

Intelligence fills in the agent slug, workflows, pipelines, backfill windows, and graph config. Intelligence core ships no brains; companion plugins or bundle URLs provide them. These commands need an installed brain bundle and a configured source:

```bash
wp intelligence wiki brain                                   # list brains
wp intelligence wiki brain acme install --owner=1            # install a plugin-provided brain bundle
wp intelligence wiki brain acme plan --limit=5               # preview the next backfill windows
wp intelligence wiki brain acme refill --flow=<flow-id> --limit=5
```

See [Brains](docs/brains.md).

## Concepts

| Term | Meaning |
|---|---|
| Root | A top-level wiki page that scopes one area of the wiki, such as `personal` or `acme`. |
| Brain | An agent-owned root with sources, workflows, and graph config. |
| Context server | An MCP server that exposes remote providers (GitHub, Slack, docs) to search and read. |
| Ref | A durable pointer returned by `search` and accepted by `read`, such as `wiki:notes/getting-started`. |
| Provenance | The source records behind a generated wiki page. |

More terms are in the [Glossary](docs/glossary.md).

## Architecture

```text
AI client (MCP, REST, WP-CLI, Data Machine chat)
        |
        v
WordPress abilities  ──  Intelligence: wiki, search/read, context servers, brains
        |                Data Machine (optional): agents, memory, pipelines, scheduling
        v
WordPress storage: wiki posts, post meta, options, graph tables
```

- **Intelligence** owns the wiki, search/read contracts, context-server configuration, and brain definitions.
- **Data Machine** owns the agent runtime, memory, pipelines, scheduling, pending actions, and content-format conversion.
- **Companion plugins** own organization-specific sources, auth, and brain bundles.
- **Themes** own wiki layout and styling; Intelligence ships server-rendered wiki blocks only.

Details are in [Architecture](docs/architecture.md).

## Documentation

**Using**

- [Wiki](docs/wiki.md) — pages, paths, upsert, visibility, import.
- [CLI](docs/cli.md) — command reference.
- [Context servers](docs/context-servers.md) — connect remote sources.
- [Brains](docs/brains.md) — agent-owned roots, refill, maintenance, review.

**Extending**

- [Extending](docs/extending.md) — abilities, REST routes, hooks, Data Machine integration.
- [Search and read contracts](docs/search-read-contracts.md) — result, envelope, diagnostics, and remote-search shapes.
- [Frontend contracts](docs/frontend-contracts.md) — route modes, frontend REST payloads, blocks.
- [Wiki internals](docs/wiki-internals.md) — storage, content format, graph.

**Reference**

- [Architecture](docs/architecture.md)
- [Glossary](docs/glossary.md)
- [Docs index](docs/README.md)

## Contributing and tests

Issues and pull requests are welcome at https://github.com/Automattic/intelligence. Most tests are standalone PHP smoke scripts:

```bash
composer install
php tests/run-standalone-smokes.php
```

See [tests/README.md](tests/README.md) for details.

## License

GPL v2 or later.
