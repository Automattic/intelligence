# Intelligence Wiki

The Intelligence wiki is a hierarchical WordPress `wiki` post type used as the agent's long-term knowledge base. Users, agents, and pipelines write durable knowledge here; generated domain wikis live under scoped roots such as `acme/`. For storage and graph internals, see [Wiki internals](wiki-internals.md).

## Storage Model

Wiki articles store **raw markdown** in `post_content`.

Read and write commands work with markdown, not block markup. When Data Machine is active, it converts block-editor saves to markdown and renders markdown to HTML on the front end.

Practical consequences:

- `wp intelligence wiki read <slug>` emits raw markdown by default.
- `create`, `update`, `append`, `patch`, `replace-section`, and `upsert` accept markdown.

## CRUD And Editing

Core article operations:

```bash
wp intelligence wiki create "Shared Wikis" --parent=architecture --file=shared-wikis.md
wp intelligence wiki read architecture/shared-wikis
wp intelligence wiki read architecture/shared-wikis --verbose
wp intelligence wiki update architecture/shared-wikis --file=updated.md
wp intelligence wiki delete architecture/shared-wikis
```

Incremental edit operations:

```bash
wp intelligence wiki append running-log --content="- shipped the fix"
wp intelligence wiki patch projects/intelligence --find-file=before.md --replace-file=after.md
wp intelligence wiki replace-section projects/intelligence --heading="## Status" --file=status.md
```

`patch` requires the find string to appear exactly once. `replace-section` requires a full ATX heading line such as `## Status` and replaces only the body under that heading.

## Navigation And Discovery

Use the local wiki commands when you already know the answer should be in the wiki:

```bash
wp intelligence wiki list
wp intelligence wiki list --format=table
wp intelligence wiki tree --status=any
wp intelligence wiki search "git sync"
wp intelligence wiki chronology --since=30d --parent=acme
wp intelligence wiki timeline --root=acme --since=3m
```

`chronology` lists pages by date. `timeline` reads distilled events for one root; add `--materialize` to build events from existing pages first.

Use top-level federated search when you need to search beyond the wiki:

```bash
wp intelligence search "git sync" --in=wiki,memory,slack,github   # slack and github need a configured context server
wp intelligence read wiki:acme/backlog/report-43-overview
```

The search/read companion model is: `search` finds relevant refs, then `read` hydrates selected refs into full content.

## Visibility

The `intelligence_wiki_visibility` option (filterable through the `intelligence_wiki_visibility` filter) controls who can read the wiki. Supported values are `private` (default) and `public`; any other value is private. A wiki becomes world-readable only when a site sets `public` deliberately: `wp option update intelligence_wiki_visibility public`.

| Surface | `public` | `private` |
| --- | --- | --- |
| wp-admin list and editor (`edit_pages`, via `capability_type => page`) | Available | Available |
| Front-end `/wiki/` singular and archive URLs | Everyone | Logged-in users who can `read_private_pages` or hold the Intelligence read or wiki read capability; 404 for everyone else |
| Core REST `/wp/v2/wiki` | Everyone (published) | Same principals as the front end; 401 for everyone else |
| Core search, core sitemaps, nav-menu picker, oEmbed | Included | Excluded |
| Wiki feeds, embeds, `?p=&post_type=wiki`, `?wiki=<slug>`, `?post_type=wiki` | Everyone | 404 unless authorized |
| Wiki taxonomies (`wiki_category`, `wiki_tag`): term archives, `/wp/v2/wiki-categories`, `/wp/v2/wiki-tags`, term search, taxonomy sitemaps | Everyone | Same principals as the front end; 404 or 401 for everyone else, and left out of term queries and sitemaps |
| Wiki read abilities (read, search, list, tree, timeline, chronology, brain retrieve, brain recent signals, graph search and related), also over MCP, and the REST graph and chronology routes | Public read policy | Intelligence read or wiki read capability (or `edit_pages`) |
| Every other Intelligence ability and REST route, including federated search and `wiki-brain-list` | Public read policy where a surface supports it, otherwise the Intelligence read capability | Intelligence read capability (or `edit_pages`) |

With `private`, the post type is registered with `public => false`, `exclude_from_search => true`, and `show_in_nav_menus => false`. It stays `publicly_queryable`, so WordPress still parses `/wiki/...` permalinks, and it keeps `show_ui`/`show_in_menu` so the admin menu stays visible. `Intelligence_Wiki_Private_Access` then closes the public paths: unauthorized main queries for the wiki return no rows and resolve to a 404, `/wp/v2/wiki` routes return an authorization error, and the wiki is dropped from core sitemaps and oEmbed. Authorized private views render with the theme's normal wiki templates and blocks, and send `noindex` robots and no-cache headers.

Use `intelligence_private_wiki_viewable` to change who may view the private wiki (it receives the default `read_private_pages` / Intelligence read or wiki read capability decision). Use `intelligence_wiki_post_type_args` to adjust registration args.

### One wiki for a multisite network

On a multisite network, one site can hold the wiki that the others read. Name it with a network option, then activate Intelligence on the sites that should read it:

```bash
wp network meta update 1 intelligence_wiki_site 12   # The ID of the site that holds the wiki.
wp plugin activate intelligence --url=https://example.com
```

On those sites Intelligence only offers `intelligence/wiki-tree` and `intelligence/wiki-read`, answered by the site that holds the wiki. That site's roles, visibility, and reader lists apply to the person asking, whatever their role on the site they ask. The other sites get no wiki, screens, or URLs of their own, and pages can't be changed through them.

Without the option every site uses its own wiki. Any wiki pages a reading site already has stay in its database, out of view until the option is removed.

### Wiki readers

The `intelligence_read_wiki` capability lets someone read a private wiki without the rest of Intelligence. No role has it by default; grant it to a user or role with WordPress:

```php
get_user_by( 'login', 'sam' )->add_cap( 'intelligence_read_wiki' );
```

It opens the published wiki: the front end, `/wp/v2/wiki`, the wiki read abilities, and the graph and chronology routes in the table above. Drafts, private-status articles, password-protected content, and articles citing restricted sources stay hidden. Federated search and read, connected sources, corpus, memory, explain, patterns, YouTube, and all writes still need their own capabilities. `wiki-brain-list` also stays on `intelligence_read`, because its article counts include articles a wiki reader cannot open.

### Limiting an article to certain people

An article can carry a list of user IDs and role slugs that may read it. A person who matches a listed user or a listed role can read it, if they may read the wiki at all: the list narrows access and never opens a private wiki or a restricted source. Administrators (`manage_options`) and the article's author can always read it. An article without a list behaves as described above. Lists apply to `public` wikis too.

People who can edit the article set the list with `readers`, on the `intelligence/wiki-create` and `intelligence/wiki-update` abilities or on core REST:

```bash
curl -X POST https://example.com/wp-json/wp/v2/wiki/123 \
  -u user:app-password -H 'Content-Type: application/json' \
  -d '{"readers":{"users":[7,12],"roles":["editor"]}}'
```

The submitted list replaces the stored one, and `{"users":[],"roles":[]}` removes the limit. An unknown user ID or role rejects the whole write with an error naming it. Only people who may edit the article see `readers` in responses (in core REST, with `context=edit`).

For everyone else the article looks like one that does not exist, on every surface: abilities, REST, search and its counts, trees, graph, backlinks, revisions, feeds, sitemaps, embeds, exports, templates, and federated search. That includes editors who are not on the list, who cannot edit or delete it either. Pages below a limited article keep their own access and do not name the parent. Attachments and comments follow the article. A file's direct upload URL is served by the web server and is not covered.

When a bot acts for someone, both the bot's user and that person must be allowed to read the article, so an update cannot widen an article the person cannot read. The check runs on every request: a removed user or role loses access on the next read. WP-CLI, cron, and queue runs without a user act as the system and still see the article. Pages showing a limited article are sent with no-cache headers.

### Wiki taxonomies

The wiki has its own taxonomies, the hierarchical `wiki_category` and the flat `wiki_tag`, and does not share the site's core `category` and `post_tag`. They follow the wiki visibility like the post type does: with `private` they are not `public` (no sitemaps, nav menus, or tag cloud) but stay queryable and in REST behind the same gate. Use `intelligence_wiki_taxonomy_args` to adjust their registration args. The `terms` input of wiki abilities, REST, and CLI takes `wiki_category` and `wiki_tag`; the older `category` and `post_tag` names map to them.

Earlier versions assigned wiki pages to core categories and tags. A one-time migration copies those assignments to matching wiki terms (same name and slug, category hierarchy preserved), detaches the wiki pages from the core terms, and recounts them. The default category core assigned automatically is detached but not copied. The migration runs in batches on WP-Cron until the `intelligence_wiki_terms_migration_version` option is stored, and can be run or previewed directly:

```bash
wp intelligence wiki migrate-terms --dry-run
wp intelligence wiki migrate-terms
```

After switching visibility, flush permalinks (Settings > Permalinks, or `wp rewrite flush`) if `/wiki/` URLs do not resolve.

## Presentation Boundary

Intelligence owns the `wiki` post type, wiki data model, content format policy, abilities, REST surfaces, graph/provenance behavior, and generic server-rendered wiki blocks.

Themes own archive/single page layout, navigation, frontend styling, browser interactivity, and site-specific wiki chrome. Intelligence core intentionally does not register wiki archive/single templates, enqueue frontend wiki CSS/JS, or mutate rendered navigation output.

The `intelligence/wiki-tree`, `intelligence/wiki-breadcrumbs`, `intelligence/wiki-children`, `intelligence/wiki-backlinks`, and `intelligence/wiki-semantic-graph` blocks remain available as reusable data/render primitives for theme-owned templates.

## Parent Paths And Stubs

Write-side wiki commands accept parent refs as numeric IDs, slugs, or slash paths.

Slug paths can auto-create missing intermediate nodes as empty stubs:

```bash
wp intelligence wiki create "REST API" --parent=acme/components
wp intelligence wiki upsert "Report 43 Overview" --parent=acme/backlog --file=report-43.md
wp intelligence wiki move report-43-overview --parent=acme/backlog
```

If `acme` or `acme/backlog` does not exist, Intelligence creates those parent nodes as marked wiki stubs. Re-running the same command is idempotent: existing path segments are reused.

Numeric IDs keep fail-fast semantics. If you pass `--parent=123`, that exact post must exist.

## Upsert

`upsert` is the automation-friendly write path. It finds an existing article by explicit `--slug` or by derived title slug within the parent scope, creates it if missing, updates when content changed, and returns `no_change` when the stored markdown already matches.

```bash
wp intelligence wiki upsert "Jane's Priorities" --parent=people/jane-doe --file=priorities.md
wp intelligence wiki upsert "Briefing 2026-04-17" --slug=briefings/2026-04-17 --content="..."
wp intelligence wiki upsert "Daily 2026-04-19" --slug=daily/2026-04-19 --status=private --file=today.md
```

Slug parent refs and slash parent paths auto-create missing intermediate pages as stubs, so generators can write deep trees without creating every parent first. Pipelines call the same behavior through the `intelligence/wiki-upsert` ability and the `wiki_upsert` Data Machine step.

Every wiki write (create, update, append, patch, replace-section, move, move-batch, delete, upsert, add-document, observe) works on plain WordPress. With Data Machine active, `upsert` hands the final post write to `datamachine/upsert-post`. Passing `preview=true` to a write ability has Data Machine stage the edit for review in the Agents API pending action store; without Data Machine that one option returns `intelligence_data_machine_required` and nothing is written.

## Documents

`add-document` turns a media library file into one searchable article containing the file's full text and a link to the file. Text from a PDF has a `## Page N` heading before each page, so any passage can be traced to its page in the source.

```bash
wp intelligence wiki add-document 123 --parent=handbook --terms='wiki_category:policies'
```

The `intelligence/wiki-add-document` ability does the same with `attachment_id` and optional `title`, `parent`, `status` and `terms`, which mean what they do for `upsert`. It requires `edit_pages` and permission to read the attachment.

The text comes from the first of these that applies:

1. **The `intelligence_wiki_document_text` filter.** It receives `null`, the attachment ID, the file path and the MIME type. Return the full text as markdown, a `WP_Error` to stop, or `null` to continue. Add `## Page N` headings if the source has pages.
2. **Plain text and markdown files** are read directly and must be UTF-8.
3. **PDF files** are sent to the AI model configured on the site through WordPress core's AI client. The model transcribes five pages at a time. The whole file goes to that provider with each request.

Files can be up to 20 MB, and PDFs up to 200 pages. If any page range fails, is cut short or is missing pages, or no configured model can read PDFs, the command returns an error and writes nothing. A model transcription can still contain mistakes; the page headings and source link are there for checking it.

The article's provenance records the attachment ID, the file's SHA-256 hash and how the text was extracted (`filter`, `text-file` or `ai-model`). Adding an unchanged file again returns the existing article as it is, ignoring any other options. If the file behind the attachment has changed, the article's text is replaced. A new document is refused when an unrelated article already has the same title and parent.

The article follows normal [wiki visibility](#visibility), but the file does not: media library files can usually be opened by anyone who has the direct URL, even when the wiki is private.

## Structure Operations

Move one article:

```bash
wp intelligence wiki move open-questions --parent=strategy
wp intelligence wiki move 15 --parent=0
```

Move many articles:

```bash
wp intelligence wiki move-batch --file=moves.json
```

`moves.json` is a JSON array of objects:

```json
[
  { "slug": "old-thing", "parent": "acme/components" },
  { "slug": "other-thing", "parent": "0" }
]
```

Batch moves apply per-item error handling, so one bad row does not abort the whole batch.

## Import And Migration

Import markdown vaults or folders through registered adapters:

```bash
wp intelligence wiki import --source=obsidian --from=/path/to/vault
wp intelligence wiki import --source=markdown-folder --from=/notes --status=private --apply
wp intelligence wiki import --source=okf --from=/path/to/okf-bundle --parent=<brain-root>
```

### OKF bundle import

`source=okf` imports a directory of `.json` or `.okf` documents through the same preview/apply flow as the existing wiki import adapters. Intelligence consumes these OKF-compatible bundles as an ingress format; it does not define or own the generic OKF storage profile. Each OKF document maps one wiki page with these top-level fields: `type`, `title`, `description`, `resource`, `tags`, and `timestamp`.

The adapter accepts markdown content from `resource` as a string, or from `resource.markdown`, `resource.content`, `resource.text`, or `resource.body`. WordPress runtime metadata is preserved under the OKF `wordpress` object and Intelligence metadata is preserved under `intelligence`; both blocks are written into import frontmatter metadata so round trips can keep the original runtime context.

The `intelligence_okf_import_document` filter lets other plugins normalize OKF documents before Intelligence maps them to wiki pages. Intelligence imports OKF; it does not export it.

`--preview` is the default and stages the import as a pending action. Pass `--apply` to write directly.

## Who Made Each Change

Every article, and every entry in its history, shows the WordPress person who made the change and the bot, if one was acting for them.

- Reads and lists return `last_editor`: `person` (`id`, `name`) and, when a bot made the change, `bot` (`slug`, `label`). `person` is `null` for changes made without a signed-in user, such as scheduled maintenance.
- The per-change history is part of the article read, under the same read policy: pass `include_history` to `intelligence/wiki-read`, add `?include_history=1` to `GET /intelligence/v1/wiki/<id>`, or run `wp intelligence wiki read <slug> --history`. It returns the newest 100 entries.
- Readers without private read access never see a login or email. A person whose display name is their login or an email appears as "Wiki contributor".

The bot comes only from the authenticated Agents API principal, never from input. `agent_id` and `agent_slug` select a scope and do not affect the credit. Without Agents API, or when a person edits directly (including in the WordPress editor), no bot is credited.

The bot is stored in the revisioned post meta `_intelligence_wiki_bot`, which is not available through REST. WordPress stores no revision when a post is created, so the first edit also saves the original version, credited to its creator. If revisions are disabled or limited, the history covers only what WordPress keeps. Changes made before this was recorded show only the person.

## Provenance And Freshness

Generated wiki articles can carry source provenance, source visibility, principal metadata, and freshness metadata. `intelligence/wiki-upsert` accepts source records and freshness state, and wiki reads and listings expose that metadata.

Source provenance records support a provider-neutral `source_visibility` value: `public`, `private-site`, `internal`, `source-restricted`, or `unknown`. Public wiki reads are allowed for ordinary public pages, but generated pages citing restricted source visibility require an authenticated principal with the relevant WordPress capability so private/internal source material is not downgraded into public wiki output.

The same per-item decision (`Intelligence_Wiki_Public_Read_Policy::can_read_wiki_post_sources()`) applies on every wiki read path: direct read, local and wiki search, list, brain retrieval, graph entity search, graph related entities, the REST wiki routes (list, search, read, graph, analytics), `wp intelligence wiki graph view`, and bundle export. Unauthorized principals never see a restricted page, its snippet, or graph entities/relations derived from it (a relation is hidden when its page, subject, or object entity is restricted). List-shaped responses keep permitted items and report a bounded `omitted` count with a `wiki_source_restricted_omitted` diagnostic that carries no item identity. Integrations that scope restricted sources by group can narrow or widen the decision with the `intelligence_wiki_restricted_sources_readable` filter (`$readable, $sources, $post_id`); it is evaluated on every request, so revoked membership takes effect on the next read.

This is a WordPress-native privacy contract. It relies on roles/caps, post visibility/status, REST and ability permission callbacks, authenticated principal context, and source visibility provenance.

The read-only result abilities `corpus-retrieve` (including results supplied through `intelligence_corpus_retrieve_results`), `wiki-brain-recent-signals`, `wiki-tree`, `wiki-timeline`, and `wiki-chronology` pass every returned page through `Intelligence_Wiki_Public_Read_Policy::filter_wiki_results()`, which pairs the source decision with a published-only status allowlist for principals that cannot read non-public statuses. Timeline events are withheld when any of their `source_page_ids` fails the same check, and `wiki-timeline` only honors `materialize` for principals that can `edit_pages` (or WP-CLI). On human surfaces the source decision applies in both visibility modes: restricted pages are dropped from front-end wiki queries (a singular view resolves to a 404), `/wp/v2/wiki/<id>` returns an authorization error, and the page is not oEmbed-able.

Provenance records capture source lineage such as provider, source ID, URL, title, section, fetched timestamp, verification timestamp, confidence, and status.

Freshness metadata captures refresh state such as last checked time, last source update time, source queries, topic IDs, stale reason, refresh priority, and whether new source material exists since the article was last updated.

Use provenance and freshness to answer:

- Which source material produced this page?
- Which generated pages should be revisited first?
- Which root or pipeline produced this article?

## Scoped Domain Roots

Top-level roots are the boundary between personal working notes and generated/shared domain brains.

Roots are registered through the `intelligence_wiki_roots` filter. Typical root shapes:

| Root | Type | Purpose |
|---|---|---|
| `personal/` | personal | A user's personal working notes. |
| `<domain>/` (for example `acme/`) | domain | Generated/shared domain wiki maintained by its own [brain](brains.md). |

Prefer root-scoped commands for domain work:

```bash
wp intelligence wiki list --format=table
wp intelligence wiki chronology --parent=acme --since=1y
wp intelligence wiki brain acme
wp intelligence wiki graph view --root=acme --limit=25
wp intelligence wiki dedupe acme
```

`wiki brain` and `wiki graph` need an installed brain for the root; see [Brains](brains.md). `wiki dedupe` previews likely duplicate pages and never writes.

Broad `wp intelligence search` is still useful when you do not know which root owns a topic, or when the answer may live in Slack, GitHub, Trac, Notion, or memory instead of the wiki.
