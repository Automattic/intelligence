# Intelligence CLI

Every `wp intelligence` command validates its arguments and then calls the same ability used by REST, MCP, and Data Machine. Run `wp help intelligence <command>` for the full flag list; this page maps the commands and common workflows.

On a WordPress Studio site, use `studio wp` in place of `wp`.

## Command groups

| Command | Purpose |
|---|---|
| `wp intelligence` | Search, read, explain, patterns, setup, discovery, config, and sources. |
| `wp intelligence wiki` | Wiki article editing, navigation, structure, import, chronology, timeline, and dedupe. |
| `wp intelligence wiki brain` | Inspect, plan, refill, and install brains. Needs Data Machine. |
| `wp intelligence wiki graph` | View, analyze, and extract a root's knowledge graph. |
| `wp intelligence youtube` | YouTube search, channel uploads, and video details. |
| `wp intelligence mcp` | Context-server status and tool inspection. |

## Search and read

`search` finds refs; `read` turns refs into full content.

```bash
wp intelligence search "code reviews" --local
wp intelligence search "state of the word" --in=youtube
wp intelligence search "old docs" --after=2024-01-01 --until=1y --format=json
```

These need a configured context server that exposes the named provider:

```bash
wp intelligence search "blocks slow" --in=slack --from=@jdoe --in-channel=#team-updates --since=14d
wp intelligence search "incident review" --in=github --exhaustive --max-pages=5 --limit=100 --save=incident-review
wp intelligence search-set facets incident-review --meta=team,priority
wp intelligence search-set union incident-review,follow-up --dedupe-meta=external_id --format=json
```

| Flag | Meaning |
|---|---|
| `--in=<sources>` | Comma-separated sources, such as `wiki,memory,github`. |
| `--local` | Search only the wiki and memory. |
| `--server=<key>` | Restrict remote search to one context server. |
| `--since`, `--after`, `--until` | Date bounds. Accepts `YYYY-MM-DD` or relative values like `14d` and `1y`. |
| `--from`, `--in-channel` | Search operators, translated per provider. |
| `--exhaustive`, `--max-pages`, `--limit` | Page through providers that support it. |
| `--save=<name>` | Save results as a named result set for `search-set`. |
| `--debug-plan`, `--verbose` | Show how the query was planned and dispatched. |

`search-set list|show|union|facets|delete` inspects and combines saved result sets.

When remote providers miss the inline deadline and Agents API is active, `search` returns an operation ID. Check on it without starting a new search:

```bash
wp intelligence search-status <operation-id> --wait=60
```

`--wait` polls for up to 60 seconds; omit it to check once.

Read accepts URLs, local refs (`wiki:<path>`, `memory:<file>`), and provider refs such as `github:<id>`:

```bash
wp intelligence read wiki:notes/getting-started
wp intelligence read memory:MEMORY.md --section="Current Work"
wp intelligence read https://github.com/example-org/example-repo/issues/1
wp intelligence read wiki:foo wiki:bar --format=markdown
```

Pass `--source=<slug>` when a URL is not covered by a registered matcher.

`explain` asks a provider for context about a ref; pass adapter input as JSON with `--adapter-context` (`--context` is reserved by WP-CLI). `patterns` finds repeated, actionable items across a filtered set of search results and is read-only:

```bash
wp intelligence explain github:123 --source=github --adapter-context='{"include":"timeline"}'
wp intelligence patterns "flaky test" --in=github --since=30d --format=json   # needs a configured source
```

## Setup, config, and sources

| Command | Notes |
|---|---|
| `wp intelligence setup [--agent=<slug>]` | Enables Intelligence on `--agent`, else on the current user's existing agent: sets the `intelligence_kit` flag and saves `--team`, `--role`, `--organization` and `--context-server`/`--context-server-key`. The agent's slug, name, `SOUL.md` and `USER.md` are left unchanged. If the user has no agent, creates `intelligence-<username>` (`--username` defaults to the current login, `--name` to the username) with the Intelligence `SOUL.md`/`USER.md` scaffold. Requires Data Machine. |
| `wp intelligence config get` | Show config. |
| `wp intelligence config set` | Update config. Flags come from the live allow-list, plus `--context-server=<json>` and `--context-server-key=<key>` to add one named context server. |
| `wp intelligence discover` | Ask configured context servers for providers and subscriptions. Supports `--server`, `--dry-run`, and `--no-merge`. |
| `wp intelligence sources list` | Everything search and read can reach right now: local sources, subscriptions, first-party abilities, and context-server providers. |
| `wp intelligence sources doctor [--provider=<slug>] [--no-tools]` | Diagnose a provider. Checks its search and read tools unless `--no-tools` is passed. |
| `wp intelligence sources subscriptions` | Saved subscriptions only. A subscription is configuration, not proof that content is reachable. |

If WordPress cannot bootstrap, check what is broken without loading WordPress:

```bash
php wp-content/plugins/intelligence/bin/retrieval-availability --wordpress-path=/path/to/wordpress --format=json
```

Pass `--wp-command='studio wp'` when your WP-CLI command is not `wp --path=<path>`. The script reports bootstrap and database-config file status only; it does not contact providers.

## Wiki

See [Wiki](wiki.md) for the full model.

```bash
wp intelligence wiki create "Article Title" --parent=notes --file=body.md
wp intelligence wiki read article-slug
wp intelligence wiki update article-slug --file=updated.md
wp intelligence wiki upsert "Article Title" --parent=acme/topic --file=body.md
wp intelligence wiki add-document 123 --parent=handbook
wp intelligence wiki append running-log --content="- new entry"
wp intelligence wiki patch article --find-file=before.md --replace-file=after.md
wp intelligence wiki replace-section article --heading="## Status" --file=status.md
wp intelligence wiki delete article-slug
wp intelligence wiki list --format=table
wp intelligence wiki tree --status=any
wp intelligence wiki search "git sync"
wp intelligence wiki move article --parent=new-parent
wp intelligence wiki move-batch --file=moves.json
wp intelligence wiki chronology --since=30d --parent=acme
wp intelligence wiki timeline --root=acme --since=3m
wp intelligence wiki timeline --root=acme --materialize
wp intelligence wiki dedupe acme --threshold=0.85
wp intelligence wiki import --source=obsidian --from=/path/to/vault
```

`dedupe` only previews duplicates. `import` previews by default; pass `--apply` to write.

## Wiki graph

Root-scoped graph tools. A root needs extracted graph data (usually from a brain) before `view` and `analytics` return anything.

```bash
wp intelligence wiki graph view --root=acme --limit=50
wp intelligence wiki graph analytics --root=acme --stale-days=14
wp intelligence wiki graph extract --root=acme --limit=5 --dry-run
wp intelligence wiki graph run --root=acme --dry-run --auto-write --stage-exceptions
```

`extract --dry-run` builds the extraction input without writing. Add `--ai` for a review-only candidate payload, or use `--fixture=<path> --write` (without `--dry-run`) to store a validated payload. `run` extracts with the configured AI provider (or `--fixture`) and applies the write policy; `--dry-run` previews its decisions.

## Wiki brains

Needs Data Machine and at least one brain. See [Brains](brains.md).

```bash
wp intelligence wiki brain                                   # list
wp intelligence wiki brain acme [--format=json]              # inspect one
wp intelligence wiki brain acme validate
wp intelligence wiki brain acme plan --limit=5
wp intelligence wiki brain acme enqueue <query-set> --flow=<flow-id>
wp intelligence wiki brain acme refill --flow=<flow-id> --limit=5
wp intelligence wiki brain acme refresh-sources --dry-run
wp intelligence wiki brain acme install --dry-run
wp intelligence wiki brain agents
wp intelligence wiki brain workflow status acme
wp intelligence wiki brain workflow run acme generate|graph|maintain
wp intelligence wiki brain coverage plan --root=acme
wp intelligence wiki brain refill --all --limit=25 --per-root=5
wp intelligence wiki brain validate --all
```

## YouTube

Uses the YouTube Data API.

```bash
wp intelligence youtube search "State of the Word" --order=date --max=10
wp intelligence youtube channel <channel_id> --max=50
wp intelligence youtube video <video_id> --format=json
```

## MCP

Low-level context-server tools. For normal queries, use `search --in=<provider>`.

```bash
wp intelligence mcp list                   # configured servers (no connection)
wp intelligence mcp status [--server=<key>] # reachability and provider list
wp intelligence mcp tools <server-key> --provider=<provider>
wp intelligence mcp inspect <server-key> <tool> --provider=<provider>
wp intelligence mcp exec <direct-server-key> <tool> --params='<json>'
wp intelligence mcp exec <two-step-server-key> <provider> <tool> --params='<json>'
```

`mcp exec` checks `--params` against the tool's input schema before calling it.

Stdio servers can run behind `bin/mcp-bridge.mjs`, a Node.js bridge that keeps them warm between requests. See [Context servers](context-servers.md#stdio-servers-and-the-bridge).
