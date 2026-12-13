# Search and Read Contracts

Search and read are paired public primitives. Search finds candidate references across local and remote work sources; read hydrates one reference into content an agent or human can use.

Source code lives in `inc/search/`, `inc/read/`, and `inc/class-intelligence-context-client.php`.

## Module map

| Module | Source paths | Responsibility |
| --- | --- | --- |
| Search result value object | `class-intelligence-search-result.php` | Represents normalized search results returned by local, remote, and ability-backed searchers. |
| Normalization | `class-intelligence-search-normalizer.php` | Converts provider-specific records into the canonical result shape. |
| Time windows | `class-intelligence-search-window.php` | Encodes date/window constraints that can be applied across providers where supported. |
| Local search | `class-intelligence-search-local.php` | Searches local wiki, memory, and other WordPress-backed stores. |
| Remote search | `class-intelligence-search-remote.php` | Searches MCP/context-server providers through resolved tools. |
| Ability search | `class-intelligence-search-abilities.php` | Includes search surfaces exposed by other WordPress abilities. |
| Provider tool resolution | `class-intelligence-provider-tool-resolver.php` | Discovers and selects provider tools for remote search/read operations. |
| Operator translation | `class-intelligence-search-operator-translator.php`, `translators/class-intelligence-slack-search-translator.php` | Rewrites Intelligence's canonical operators into provider-native syntax. |
| Orchestration | `class-intelligence-search.php` | Coordinates local, remote, and ability-backed search. |
| Read envelopes | `class-intelligence-read-envelope.php` | Normalizes hydrated content and metadata. |
| Remote operations | `class-intelligence-search-remote-workflow.php`, `class-intelligence-search-continuations.php` | Background remote search and resumable continuations (Agents API). |
| Result sets | `class-intelligence-search-result-sets.php` | Named saved result sets used by `search --save` and `search-set`. |
| Ref parsing | `class-intelligence-read-ref-parser.php` | Parses refs such as `wiki:projects/intelligence` and URLs. |
| Resolvers | `class-intelligence-bundled-read-resolvers.php`, `class-intelligence-read-url-matchers.php` | Declares built-in ref and URL resolver behavior. |
| Local/remote read | `class-intelligence-read-local.php`, `class-intelligence-read-remote.php`, `class-intelligence-read.php` | Hydrates refs from WordPress stores or remote context providers. |

## Search request shape

`intelligence/search` takes a JSON object. The CLI and `GET /search` map their flags onto the same fields:

```bash
wp intelligence search "query" --in=wiki,github --since=30d
```

```json
{
  "query": "query",
  "sources": ["wiki", "github"],
  "since": "30d",
  "limit": 20
}
```

Other fields: `per_source`, `include_remote`, `include_abilities`, `server`, `after`, `before`, `until`, `timeframe`, `operators` (canonical names such as `from`, `channel`, `thread`, `has`, `state`, `is`, `mentions`), `must`, `exclude`, `exclude_bots`, `demote_bots`, `debug_plan`, `exhaustive`, `max_pages`, `idempotency_key`, `continuation`, and `wait`.

## Search result shape

Consumers should treat search results as references to be read later. A representative normalized result is:

```json
{
  "ref": "wiki:projects/intelligence",
  "title": "Intelligence",
  "excerpt": "Local-first, self-hostable work intelligence for WordPress...",
  "source": "wiki",
  "url": "https://example.com/wiki/projects/intelligence",
  "score": 0.82,
  "access": {
    "principal": {
      "type": "wp-user",
      "id": "42",
      "auth_context": "wordpress"
    },
    "source_visibility": "public",
    "provenance": [
      {
        "provider": "wiki",
        "source_id": "projects/intelligence",
        "url": "https://example.com/wiki/projects/intelligence",
        "source_visibility": "public"
      }
    ],
    "diagnostics": []
  },
  "metadata": {
    "type": "wiki",
    "updated_at": "2026-05-21T00:00:00Z"
  }
}
```

Important contract details:

- `ref` is the durable handoff to the read primitive.
- `source` identifies the provider or local store.
- `metadata` may contain provider-specific fields, but callers should not require a provider-specific field unless they also constrain `source`.
- `access` is the provider-neutral permission/provenance contract. Providers may add provider-specific fields under `metadata`, but permission-aware UI and retrieval logic should use `access.principal`, `access.source_visibility`, `access.provenance`, and `access.diagnostics`.
- Results from unavailable optional providers should be omitted or reported as partial failures by the caller; provider absence should not crash the plugin.

Canonical `access.source_visibility` values are `public`, `private-site`, `internal`, `source-restricted`, and `unknown`.

`private-site` describes site/runtime-level private source material. Privacy enforcement should continue to flow through WordPress-native access controls: authenticated principal context, roles/caps, post visibility/status, REST or ability permission callbacks, and source visibility provenance.

`unknown` preserves old/unannotated data without pretending it is public. Generated wiki content should pass the most restrictive source visibility it used so public surfaces do not downgrade private or internal source material into public citations.

## Conversation history

Use `wp intelligence search planning --in=conversations` (or pass `sources: ["conversations"]` to `intelligence/search`) to search the calling principal’s conversation history in the current site workspace. The source requires the Agents API conversation search ability and a searchable store, such as its opt-in table backend. `wp intelligence sources doctor --provider=conversations` reports whether the source is configured.

Each hit carries a `conversation:<session_id>#<sequence>` ref. Pass it to `intelligence/read` to get the matched message, up to three preceding messages, and up to five following messages. The JSON body lists the messages in order, starting at `metadata.first_sequence`. Only the conversation owner can read the ref. Conversation hits appear in the initial search response but are not persisted in remote search continuations.

## Read request shape

`intelligence/read` takes one `ref` or a list of `refs`. A ref can be a URL, a local ref (`wiki:<path>`, `memory:<file>`), or a provider ref (`<source>:<id>`). Optional fields are `source`, `agent_slug`, `server`, and `extra`.

```bash
wp intelligence read wiki:projects/intelligence
wp intelligence read https://example.com/issues/1
```

```json
{ "ref": "wiki:projects/intelligence" }
```

```json
{ "refs": ["https://example.com/issues/1", "wiki:projects/intelligence"] }
```

## Read envelope shape

A representative read envelope is:

```json
{
  "ref": "wiki:projects/intelligence",
  "title": "Intelligence",
  "content": "# Intelligence\n\n...",
  "content_type": "text/markdown",
  "source": "wiki",
  "url": "https://example.com/wiki/projects/intelligence",
  "access": {
    "principal": {
      "type": "wp-user",
      "id": "42",
      "auth_context": "wordpress"
    },
    "source_visibility": "public",
    "provenance": []
  },
  "metadata": {
    "resolved_by": "local",
    "freshness": "current"
  }
}
```

Read implementers should preserve enough metadata for agents to cite provenance and decide whether content is stale.

## Access and provenance contract

Search results, single read envelopes, and search-backed fallback read envelopes carry an additive `access` object:

```json
{
  "access": {
    "principal": {
      "type": "wp-user|agent|service|unknown",
      "id": "provider-neutral principal id",
      "label": "optional display label",
      "auth_context": "wordpress|agents-api|datamachine|provider-specific context"
    },
    "source_visibility": "public|private-site|internal|source-restricted|unknown",
    "provenance": [
      {
        "provider": "source slug",
        "source_id": "provider-local id",
        "url": "canonical source URL",
        "title": "source title",
        "section": "source or article section",
        "source_visibility": "public|private-site|internal|source-restricted|unknown",
        "fetched_at": "ISO-8601 timestamp",
        "principal": {
          "type": "agent",
          "id": "runtime-principal"
        }
      }
    ],
    "diagnostics": [
      {
        "severity": "warning",
        "code": "wiki_source_visibility_restricted",
        "message": "Wiki article cites source-restricted material and requires an authorized principal."
      }
    ]
  }
}
```

Contract rules:

- `principal` identifies the principal/auth context used to fetch or hydrate content when available. It must not contain credentials, tokens, cookies, or raw session data.
- `source_visibility` is the aggregate visibility for the item. When provenance records disagree, consumers should treat the most restrictive value as authoritative.
- `provenance[]` is provider-neutral source lineage. Providers can carry richer details under `metadata`, but frontend citations should be built from this contract when possible.
- `diagnostics[]` explains permission, partial-result, or source-availability issues without embedding private content snippets.
- Enforcement remains WordPress-native: search/read code should combine source visibility with the current authenticated principal, WordPress roles/caps, post visibility/status, and REST or ability permission callbacks.

- Intelligence stamps the current WordPress principal when available and accepts provider-supplied principal metadata through normalized fields. It does not infer sensitive tool arguments from ambient client context; integrations should pass explicit principal metadata.

Frontend handling:

- Show citations only when the current surface is allowed to expose the cited source visibility.
- Treat `source-restricted`, `internal`, and `private-site` as non-public citations unless the current principal is authorized for the source.
- For permission-denied reads, show the diagnostic message and avoid rendering body/snippet content from the denied item.
- For partial results, render available results with a compact diagnostics affordance so users can see which providers or sources were omitted.

## Provider diagnostics shape

Search, read, and source diagnostics expose an additive provider contract for machine consumers. Existing fields such as search `stats` and source doctor `rows` remain available for compatibility.

Representative failed-read shape:

```json
{
  "success": false,
  "ref": "docs:example",
  "resolved": {
    "source": "docs",
    "tool": "",
    "via": "source-id"
  },
  "error": "Provider `docs` is not available on the connected server.",
  "providers": [
    {
      "provider": "docs",
      "label": "Docs",
      "kind": "mcp_provider",
      "source_mode": "live",
      "configured": true,
      "indexed": false,
      "searchable": false,
      "readable": false,
      "status": "not_exposed",
      "servers": ["example"],
      "subscriptions": [],
      "capabilities": {},
      "diagnostics": [
        {
          "severity": "warning",
          "code": "read_provider_unavailable",
          "provider": "docs",
          "server": "example",
          "message": "Provider `docs` is not available on the connected server."
        }
      ]
    }
  ],
  "diagnostics": [
    {
      "severity": "warning",
      "code": "read_provider_unavailable",
      "provider": "docs",
      "server": "example",
      "message": "Provider `docs` is not available on the connected server.",
      "next_commands": ["wp intelligence sources doctor --tools"]
    }
  ]
}
```

Canonical `status` values are `available`, `configured_only`, `discovered`, `not_configured`, `not_exposed`, `load_failed`, `timed_out`, `unreachable`, `no_search_tool`, `no_read_tool`, `resolver_missing`, and `unknown`. Search provider rows also include an `outcome`: `searched`, `searched_zero`, `not_searched`, `failed`, or `timed_out`. `outcome` is omitted from source inventory and read responses because it describes a search execution. For one provider reached through multiple servers, outcomes aggregate deterministically: any result-bearing search wins, then a successful zero-hit search, then timeout, failure, skip, and unknown. This separates a successful zero-hit search from an unavailable or timed-out provider without interpreting `stats.*.error`.

Canonical `source_mode` values are `indexed`, `live`, `hybrid`, `ability`, and `local`.

Diagnostics distinguish a provider that was searched and returned zero results from a provider that was unavailable before search. CLI JSON rebuilds this contract from the existing search response, so `search --format=json` retains failures reported under `stats` alongside local hits. Provider names, server keys, tool capability counts, and bounded error strings are acceptable; private content snippets should not appear in diagnostics.

Remote search gives each context server a bounded end-to-end request budget, including connection and provider discovery. Unscoped search also caps the aggregate remote lane. The defaults are 10 seconds per server and 30 seconds total; integrations may adjust them with `intelligence_federated_search_server_timeout` and `intelligence_federated_search_total_timeout`. A server that times out contributes a `<server>:status` stat with `timed_out: true` and `failure_class: timeout_budget`, while results from healthy local and remote lanes remain available. An explicit `--server` search uses at least the 20-second provider-operation budget.

For two-step MCP servers, empty, mismatched, or transiently unavailable provider discovery may use provider slugs from configured source subscriptions during broad search. This fallback never adds unconfigured provider slugs and does not alter explicit filters or a healthy non-empty provider enum. Abnormal discovery adds bounded typed metadata under `stats.*.discovery`, including enum/tool state, `discovered_providers`, and `fallback_configured_providers`; the same object is retained under the canonical provider's `capabilities.discovery` in JSON. Healthy discovery omits this metadata.

Bulk read envelopes preserve each item-local `diagnostics[]` and add diagnostic code counts under `stats.diagnostics`.

## Remote search operations

When Agents API and Action Scheduler are available, remote search runs in the background: one branch per discovered `server/provider` target. Local wiki and memory results come back in the first response; remote results are normalized and ranked as their branches finish. Without Agents API, Intelligence uses a bounded synchronous remote search instead.

An incomplete response for a signed-in user contains `remote_operation`:

| Field | Meaning |
|---|---|
| `id` / `continuation` | Opaque token for this operation. |
| `run_id` | Workflow run ID. |
| `status` | Current state. |
| `reconnectable`, `cancelable` | What the caller may do next. |
| `wait` | Reconnect count and budget state for the last wait. |

The continuation is bound to the current user session and expires after 15 minutes. Resume it with:

```http
GET /wp-json/intelligence/v1/search?continuation=<token>&wait=10
GET /wp-json/intelligence/v1/search/operations/<operation_id>
DELETE /wp-json/intelligence/v1/search/operations/<operation_id>
```

or from the CLI with `wp intelligence search-status <operation-id> --wait=60`.

- Search watches remote work for five seconds by default.
- `wait=0` reads status only and never advances provider work.
- Positive waits share one 20-second budget across bounded reconnect attempts.
- Finished responses, including cancellations, are cached for five minutes.
- Anonymous public searches cannot be resumed.

## Operator translators

Operator translators let Intelligence maintain a canonical search vocabulary while adapting to provider syntax. The Slack translator is bundled and self-registers in bootstrap through `Intelligence_Slack_Search_Translator::register()`.

When adding a provider-specific translator:

1. Implement the translator in `inc/search/translators/`.
2. Register it through the `intelligence_search_operator_translators` filter.
3. Declare the provider slugs it supports.
4. Rewrite only the operators that provider supports; leave unsupported constraints explicit so callers can degrade predictably.
