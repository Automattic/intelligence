# Intelligence Architecture

Intelligence is the knowledge layer for an agent running on WordPress. Its required runtime is WordPress 7.0+, which includes the Abilities API and the AI client; it defines generic wiki, search, read hydration, and context-server contracts. Data Machine is an optional adapter for orchestration, not a bootstrap dependency.

The short version:

| Layer | Owns | Does not own |
|---|---|---|
| Intelligence | Domain wiki, federated search/read, context-server contracts, brain definitions and graph | Generic AI loop, job scheduler, content converter, workspace/GitHub runtime, organization-specific setup scripts and brain bundles |
| Data Machine | Agent runtime, memory substrate, pipelines, scheduled flows, AI execution, content-format conversion | Intelligence-specific wiki/domain opinions |
| Host integration | Shell and writable-disk capability signals for a co-located coding-agent runtime | Agent memory semantics or wiki policy |
| Markdown Database Integration (MDI) | Optional storage-only markdown file projection | Intelligence conversion, runtime, or wiki behavior |

## Layer Map

```text
External context and tools
  MCP context servers (GitHub, Slack, docs, ...) and first-party abilities (YouTube)
        |
        v
Intelligence plugin
  - Federated search/read orchestration
  - Wiki CPT, wiki abilities, wiki_upsert handler
  - Brain definitions, coverage planning, refill, and bundle wiki import
  - Root-scoped knowledge graph
  - Public context-server contracts
  - Wiki metadata/frontmatter projection policy
        |
        v
Data Machine substrate
  - Agent runtime and AI execution
  - Memory store and system prompt assembly
  - Pipelines, flows, jobs, Action Scheduler
  - Ability/tool policy and pipeline tool calling
  - Content-format conversion (markdown, HTML, blocks)
        |
        v
WordPress platform
  - Abilities API, REST, CLI, CPTs, post meta, options
  - Standard WordPress rendering and editor surfaces

Optional local/runtime layers
  Host integration: shell and writable-disk capability signals
  MDI: storage-only projection of final post_content bytes to markdown files
```

## What Intelligence Owns

Intelligence owns the opinionated work-intelligence layer on top of WordPress. When Data Machine is present, it composes through its generic seams:

- **Wiki/domain layer:** the `wiki` post type, hierarchical wiki commands, root conventions, provenance/freshness metadata, wiki maintenance primitives, and wiki-specific render/save policy.
- **Brains:** brain definitions, coverage planning and refill, workflow dispatch, graph extraction, and install of brain agents from Data Machine bundles supplied by companion plugins or bundle URLs. See [Brains](brains.md).
- **Federated search/read:** local search across wiki/memory, remote MCP provider search, first-party ability search, and `read` hydration for refs and URLs.
- **Context-server contracts:** named MCP server configuration, provider/tool discovery, and auth-provider hooks without shipping source-specific setup scripts.
- **Wiki pipeline surface:** the `wiki_upsert` handler/tool and import hooks that let Data Machine flows generate or maintain domain wiki content.
- **Portability metadata:** optional frontmatter projection for wiki provenance and observation metadata when a storage layer exposes a frontmatter filter.

Intelligence is intentionally narrow at the substrate boundary. It declares policies like "wiki articles store markdown" or "this brain writes under `acme/`"; it does not reimplement the machinery that enforces those policies.

## What Data Machine Owns

Data Machine is the optional agent substrate Intelligence uses for generation and orchestration:

- **Agent runtime:** conversation loop, tool execution, provider/model routing, system prompt assembly, and AI execution.
- **Memory substrate:** memory stores, compaction/synthesis tasks, and host-specific backing-store selection.
- **Pipelines and scheduling:** flows, pipelines, jobs, fan-out, Action Scheduler integration, scheduled system tasks, and reversible task effects.
- **Tool and ability policy:** tool source discovery, ability-native tool execution, handler/pipeline tool policies, and chat/pipeline tool surfaces.
- **Content-format conversion:** markdown, HTML, and block conversion through Data Machine's content-format layer. Data Machine owns the conversion libraries.

Intelligence gates Data Machine operations behind `Intelligence_Runtime_Capabilities::has_data_machine()` (or a probe for the specific Data Machine class it calls) and returns one consistent "<feature> requires Data Machine" result (`intelligence_data_machine_required`) when it is absent. Core wiki reads and writes, search, read, sources, config and discover remain WordPress-native: wiki writes use core post APIs, and `wiki-upsert` delegates to `datamachine/upsert-post` only when Data Machine is active. Only Data Machine features such as `preview=true` staging, generated-page review queues, brains, pipelines and scheduling refuse without it.

## Host Capability Signals

Intelligence assumes no shell and no writable content directory. A host integration that runs a co-located coding-agent runtime, such as WP Coding Agents, opts in through the `intelligence_host_has_shell` and `intelligence_host_has_writable_content_directory` filters. Both fail closed.

When the host reports those capabilities, Intelligence enables:

- disk-backed memory and disk projection boundaries;
- host-side MCP bridge process management.

Without them, Intelligence still works through WordPress, Data Machine, REST, MCP, and the memory path selected by Agents API/Data Machine. Managed hosts normally report neither, so that is the expected state rather than an error.

## What MDI Owns

Markdown Database Integration is optional. It is a storage-only projection layer that can persist final WordPress `post_content` bytes as markdown files and rebuild the database from those files.

Intelligence may hook MDI's frontmatter extension points to project extra metadata into `.md` files, such as Data Machine provenance or observation fields. Those hooks are optional and defensive: if MDI is not active, the filters never fire and Intelligence behavior is unchanged.

Intelligence must not depend on MDI internals for conversion, rendering, routing, or runtime behavior. MDI persists the final content shape that Intelligence and Data Machine have already decided.

## Managed Host vs Local-First Behavior

Intelligence is designed to run in two practical environments.

### Local-first Studio install

```text
WordPress Studio site
  + Data Machine
  + Intelligence
  + a host integration that reports shell and disk capabilities
  + optional MDI
  + local coding runtime: Claude Code, OpenCode, Studio Code, etc.
```

Local installs can use the filesystem and shell. That enables disk-backed memory, git-syncable markdown files, local MCP bridge processes, and coding-agent worktrees.

### Managed WordPress host

```text
Managed WordPress site
  + Data Machine
  + Intelligence
  - no local shell/runtime bridge
  - no assumed writable plugin/theme filesystem
```

Managed hosts use WordPress-native storage. Configuration, wiki content, memory, and pipeline state live in backing stores selected by their owning substrates and are exposed through REST/MCP/CLI surfaces where available. Intelligence should degrade toward database-backed behavior instead of requiring a host filesystem.

## Boundary Rules

Use these rules when changing Intelligence:

| If the change is about... | It probably belongs in... |
|---|---|
| Generic wiki roots, brain definitions, graph, search/read contracts, context-server contracts | Intelligence |
| Organization-specific setup, private bundles, source-specific brain policy | Companion plugins or private repositories |
| AI loop behavior, memory store contracts, tool execution, scheduled jobs, content-format conversion | Data Machine |
| Shell and writable-disk availability on a host | The host integration, through Intelligence's capability filters |
| Raw HTML/markdown/block conversion internals | Block Format Bridge or html-to-blocks-converter, consumed through Data Machine |
| Persisting final WordPress content to markdown files | Markdown Database Integration |

The preferred integration style is policy through generic seams: Intelligence declares a domain policy through a Data Machine or WordPress filter, and the substrate owns execution.

## Related Docs

- [Wiki internals](wiki-internals.md)
- [Extending](extending.md)
- [Glossary](glossary.md)
- [Project README](../README.md)
