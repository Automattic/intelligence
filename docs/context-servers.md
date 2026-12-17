# Context Servers

A context server is an MCP server that Intelligence connects to for remote search and read. You register it under a key in Intelligence config; Intelligence then routes `search --in=<provider>` and `read <provider>:<id>` through it.

Intelligence core ships no context servers, setup scripts, or credentials. Companion plugins or your own config provide them.

## Two server shapes

| Shape | How it works | Used by |
|---|---|---|
| **Provider server** | Exposes a load-provider tool (the provider list comes from its `provider` enum) and an execute-tool tool. Each provider (for example `github` or `slack`) becomes a search and read source. | `search`, `read`, `discover`, `sources`, pipelines |
| **Direct server** | A plain MCP server with its own tools and no load-provider tool. It cannot answer federated search. | `wp intelligence mcp exec`, MCP fetch pipeline steps |

## Example: connect a provider server

This example assumes an MCP server at `https://mcp.example.com/mcp` that exposes `load_provider` and `execute_tool` tools.

```bash
# 1. Register it under the key "example".
wp intelligence config set --context-server-key=example --context-server='{
  "transport": "streamable-http",
  "url": "https://mcp.example.com/mcp",
  "load_provider_tool": "load_provider",
  "execute_tool_tool": "execute_tool",
  "server_label": "Example MCP"
}'

# 2. Confirm it is reachable and see its providers.
wp intelligence mcp status --server=example

# 3. Discover team, role, and subscriptions from its providers.
wp intelligence discover --server=example --dry-run
wp intelligence discover --server=example

# 4. Check what is now searchable, and diagnose one provider.
wp intelligence sources list
wp intelligence sources doctor --provider=github

# 5. Search and read through it.
wp intelligence search "deploy checklist" --in=github --since=90d
wp intelligence read https://github.com/example-org/example-repo/issues/42
```

`config set --context-server` adds or replaces one named server and leaves the others alone. Without Data Machine, config is stored in the `intelligence_config` option; with Data Machine, it is stored per agent (use `--agent=<slug>` to choose one).

## Config keys

| Key | Default | Meaning |
|---|---|---|
| `transport` | `stdio` | `stdio` or `streamable-http`. |
| `url` | — | Endpoint for `streamable-http`. |
| `headers` | `{}` | Extra HTTP headers for `streamable-http`. |
| `command`, `args` | — | Process to start for `stdio`, for example `"command": "npx", "args": ["-y", "example-mcp-server"]`. |
| `proxy`, `proxy_url` | — | Proxy environment for `stdio`, or a proxy URL for `streamable-http`. |
| `auth_provider` | — | Name of a Data Machine auth provider (from the `datamachine_auth_providers` filter). Its token is sent as `Authorization: Bearer` for HTTP, or passed to the stdio process as `JWT_TOKEN`. |
| `load_provider_tool`, `execute_tool_tool` | — | Tool names for provider servers. Leave empty for a direct server. |
| `provider_aliases` | `{}` | Map Intelligence source slugs to the server's provider names. |
| `search_provider_aliases` | `{}` | Map user-facing `--in` scopes to provider names. |
| `auth_url`, `provider_dashboard_url` | — | Links shown when auth is missing. |
| `server_label` | `Context Server` | Display name. |
| `hydration_hosts` | host of `url` | Hosts that MCP fetch steps may read full content from for result items. Either a list (`["example.com", "*.example.org"]`) or a map from provider slug (or `*`) to a list. `*.domain` matches subdomains only. IPs, ports, and paths are rejected. Stdio servers hydrate nothing unless this key is set. |

The `intelligence_streamable_http_headers` and `intelligence_bridge_spawn_env` filters let plugins adjust headers and process environment at connect time.

Streamable HTTP requests do not follow redirects (a 3xx answer is a connection error; configure the final URL) and reject private or local addresses unless the server uses a `proxy_url`. Hosts that serve MCP from a private address can allow it with the `intelligence_streamable_http_reject_unsafe_urls` filter. Every transport stops reading a single MCP message at 16 MiB; adjust the limit with `intelligence_mcp_max_response_bytes`. The `intelligence_provider_hydration_hosts` filter adjusts the resolved hydration host list per server and provider.

## Auth safety

- Never put real tokens, cookies, or secrets in docs, committed config, issues, or pull requests. Use placeholders such as `https://mcp.example.com/mcp`.
- Prefer `auth_provider` over hard-coded `headers`, so credentials stay in Data Machine and out of exported agent bundles.
- Intelligence's config projection policy keeps `context_servers` and auth references out of bundle tracking while preserving local values.

## Stdio servers and the bridge

`stdio` servers run as local processes, so they only start when the host reports shell access. A plugin or mu-plugin turns this on:

```php
add_filter( 'intelligence_host_has_shell', '__return_true' );
```

Without it, stdio servers fail with `command_servers_unavailable`; use a `streamable-http` server instead. Command servers also stay off when `DISALLOW_FILE_MODS` or the `INTELLIGENCE_DISALLOW_COMMAND_SERVERS` constant is true; the `intelligence_disallow_command_servers` filter overrides both.

Saving `command`, `args`, `env` or `proxy` through `PUT /config`, `intelligence/update-config` or agent provisioning requires `manage_network_options` on multisite (`manage_options` on a single site); WP-CLI is always allowed. `proxy` accepts only `HTTP_PROXY`, `HTTPS_PROXY`, `NO_PROXY` and `ALL_PROXY` (any case), plus the `http`/`https` URL aliases. `env` and spawn-environment names that change how a program or its runtime loads (`PATH`, `LD_*`, `DYLD_*`, `NODE_OPTIONS`, `BASH_ENV`, `PYTHON*` and similar) are rejected on save and dropped at spawn time.

The same rule applies when config is used, not only when Intelligence saves it. For a Data Machine agent, `command`, `args`, `env`, `proxy`, `proxy_url` and `auth_provider` are honoured only when the agent owner holds `manage_network_options` on multisite (`manage_options` on a single site). Otherwise those fields are ignored and listed under `restricted_fields`, whoever runs the request, WP-CLI included. Having access to an agent, including owning it, does not lift this. The `intelligence_agent_allows_privileged_servers` filter can override the decision for each agent.

On multisite, adding an `auth_provider`, or changing where a server that uses one points, also requires `manage_network_options`. Config responses show credentials as `[redacted]`. Saving that placeholder back keeps the stored value only while the server still has the same `transport`, `url`, `host`, `command`, `args` and `proxy`. If any of those change, the stored credential is dropped and has to be entered again.

With shell access, Intelligence starts `bin/mcp-bridge.mjs` (Node.js) per server key. The bridge listens on a local TCP port, starts one upstream MCP process per connected PHP client, and keeps a few processes warm so later requests skip the startup cost. If the bridge cannot start, Intelligence falls back to a direct stdio process for that request.

| Bridge flag | Default | Meaning |
|---|---|---|
| `--command`, `--args` | — | Upstream server command. |
| `--port` | OS-assigned | Listener port. |
| `--max-clients` | `8` | Concurrent client limit. |
| `--admission-wait` | `30000` ms | How long a client waits for a free slot. |
| `--idle-timeout` | `90` s | Close a silent connection. |
| `--exit-idle` | `900` s | Exit the bridge when no clients connect. |
| `--warm` | `3` | Upstream processes kept ready. |
| `--state-dir` | `~/.intelligence` | Where the state file (PID, port, and client auth token) is written. |
| `--max-frame-bytes` | `16777216` | Largest single upstream message; a longer line closes that connection. |

Intelligence starts and manages the bridge for you; you do not need to run it by hand. Use the `intelligence_bridge_state_dir` filter to move its state directory.

The bridge binds to `127.0.0.1` only. Each bridge generates a random client auth token at launch and records it in an owner-only (`0600`) state file inside a `0700` state directory. Every client must send `{"intelligence_bridge_auth":"<token>"}` as its first line, or the bridge closes the connection before starting an upstream process. Credentials such as `JWT_TOKEN` and `intelligence_bridge_spawn_env` values, and the configured proxy URLs, reach the bridge as a one-line JSON payload on its stdin (`--child-env-stdin`), never through its command-line arguments or its own environment. The bridge sets them only in each upstream MCP process's spawn environment. The direct stdio fallback sets them only in its child's environment.

The PHP entrypoints in `bin/` (`direct-stdio-launcher`, `retrieval-availability`) have no `.php` extension, so web servers do not hand them to PHP; run them as `php bin/<name>`. They also exit under any non-CLI PHP SAPI, and `bin/.htaccess` denies HTTP access on Apache. Development-only paths (`tests/`, `scripts/`, `.github/`) are `export-ignore`d and do not ship in the release zip.

## Writing an integration plugin

A companion plugin that connects an organization's sources typically:

1. Registers a named `context_servers` entry (through `intelligence/update-config` or `config set`).
2. Registers a Data Machine auth provider and points `auth_provider` at it.
3. Runs `wp intelligence discover --server=<key>` to add default subscriptions.
4. Optionally ships brain bundles through `intelligence_wiki_brain_manifest_paths` (see [Brains](brains.md)).
