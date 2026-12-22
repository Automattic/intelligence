# Frontend Contracts

Intelligence core supports reusable frontend contracts for WordPress-native knowledge surfaces. Themes and companion plugins own presentation; core owns portable route contracts, REST payloads, permission helpers, and render primitives.

## Route Modes

Dedicated mode mounts knowledge surfaces at top-level paths:

| Surface | Default path | Core REST contract |
| --- | --- | --- |
| Wiki | `/wiki/` | `GET /intelligence/v1/wiki`, `GET /intelligence/v1/wiki/tree`, `GET /intelligence/v1/wiki/search` |
| Brains | `/brains/` | `GET /intelligence/v1/wiki/brains` |
| Knowledge graph | `/knowledge-graph/` | `GET /intelligence/v1/wiki/graph` |
| Timeline | `/timeline/` | `GET /intelligence/v1/wiki/timeline`, `GET /intelligence/v1/wiki/chronology` |
| Review | `/review/` | `GET /intelligence/v1/wiki/brains`, `GET /intelligence/v1/wiki/timeline` |
| Search | `/search/` | `GET|POST /intelligence/v1/search`, `POST /intelligence/v1/read` |

Embedded section mode mounts the same surfaces under a private section prefix for installs that add Intelligence to an existing WordPress site, for example `/intelligence/wiki/`, `/intelligence/knowledge-graph/`, and `/intelligence/search/`.

Configure mode and prefix with:

- Option/filter `intelligence_frontend_mode`: `dedicated` or `embedded`.
- Option/filter `intelligence_frontend_section_prefix`: prefix without slashes. Empty prefix keeps dedicated routes at the site root.

The review queue itself is served by `/intelligence/v1/wiki/review-items`; see [Brains](brains.md#review-queue).

Themes can read the resolved contract from `Intelligence_Frontend_Contracts::contract()` or `GET /intelligence/v1/frontend`.

## Contract Shape

The frontend contract response is JSON-compatible and intentionally presentation-neutral:

```json
{
  "mode": "embedded",
  "section_prefix": "intelligence",
  "base_path": "/intelligence/",
  "visibility": "private",
  "permissions": {
    "can_view_private_surface": true,
    "view_capability": "read",
    "edit_capability": "edit_pages",
    "manage_capability": "manage_options"
  },
  "rest_namespace": "intelligence/v1",
  "surfaces": {
    "wiki": {
      "id": "wiki",
      "label": "Wiki",
      "path": "/intelligence/wiki/",
      "rest_routes": [
        { "route": "/intelligence/v1/wiki" },
        { "route": "/intelligence/v1/wiki/tree" }
      ],
      "blocks": ["intelligence/wiki-tree"]
    }
  },
  "navigation": [
    { "id": "wiki", "label": "Wiki", "path": "/intelligence/wiki/" }
  ]
}
```

The response may grow additively. Consumers should key by `surfaces.<id>` and ignore unknown fields.

## Privacy And Permissions

Frontend knowledge surfaces use WordPress-native privacy and runtime controls instead of a separate Intelligence privacy shell. The reusable helper is `Intelligence_Frontend_Contracts::can_view_private_surface()`. By default, it requires `current_user_can( 'read' )`, matching authenticated WordPress site membership. Sites can refine this with `intelligence_frontend_private_surface_readable`.

The privacy model leans on:

- WordPress users, roles, and capabilities.
- Private content/status and normal WordPress post visibility behavior.
- REST permission callbacks and authenticated sessions/application credentials.
- Runtime/deployment controls such as proxy protection where the host provides it.

Read-only wiki data still uses `Intelligence_Wiki_Public_Read_Policy` for public/private wiki visibility. The frontend helper answers whether the current visitor may enter frontend knowledge surfaces; the wiki public-read policy answers whether a given wiki data endpoint can expose public wiki data to anonymous readers. With private visibility, `/wiki/` permalinks still render for people who can `read_private_pages` or hold an Intelligence read capability and 404 for everyone else; see [Wiki visibility](wiki.md#visibility).

## Render Primitives

Core provides reusable server-rendered blocks that work in full-site themes and embedded sections:

- `intelligence/wiki-tree`
- `intelligence/wiki-breadcrumbs`
- `intelligence/wiki-children`
- `intelligence/wiki-backlinks`
- `intelligence/wiki-semantic-graph`

Core does not register archive/single templates, site chrome, browser UI, or visual styling. Themes consume the same contracts and render them with their own presentation.

## Boundary

Core owns:

- Portable surface IDs, paths, REST pairings, and navigation contracts.
- Frontend-safe REST payloads for search/read, wiki navigation, brains, graph, timeline, and navigation.
- Capability helpers and generic render blocks.

Brain bundles and companion plugins own:

- Domain roots, source policy, auth references, workflows, and prompts.

Themes own:

- Dedicated-mode layouts, embedded-section layouts, navigation chrome, CSS, JavaScript, and site-specific visual hierarchy.

Provider details and site-specific presentation stay outside Intelligence core.
