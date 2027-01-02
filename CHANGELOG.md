# Changelog

## [2.3.2] - 2027-01-02

### Changed
- delegate rendering to Data Machine

## [2.3.1] - 2027-01-02

### Fixed
- report a failed tree query instead of an empty wiki

## [2.3.0] - 2027-01-02

### Added
- Turn a data ref into a chart image

## [2.2.0] - 2026-12-30

### Added
- Read a network's wiki from the site that holds it

## [2.1.0] - 2026-12-30

### Added
- Return a wiki article's modification time in UTC

## [2.0.4] - 2026-12-29

### Fixed
- give bots the parameters of Intelligence's tools

## [2.0.3] - 2026-12-29

### Fixed
- mark abilities that only look things up as read-only

## [2.0.2] - 2026-12-28

### Fixed
- leave recurring tasks off while the wiki is unused

## [2.0.1] - 2026-12-24

### Fixed
- list review items from the Agents API store

## [2.0.0] - 2026-12-24

### Changed
- decide staged wiki changes through the Agents API store and resolver

## [1.6.0] - 2026-12-23

### Added
- limit an article to certain people or roles

## [1.5.0] - 2026-12-23

### Added
- require WordPress 7.0

## [1.4.0] - 2026-12-22

### Added
- add a media library file to the wiki

## [1.3.0] - 2026-12-22

### Added
- show which person and bot made each change

## [1.2.0] - 2026-12-22

### Added
- add a capability for reading a private wiki only

## [1.1.6] - 2026-12-17

### Changed
- Harden wiki read surfaces, context-server trust, and wiki write paths

## [1.1.5] - 2026-12-16

### Fixed
- gate command servers, restrict transports and agent access, enforce wiki read policy on core surfaces and confine wiki writes

## [1.1.4] - 2026-12-16

### Fixed
- dedicated wiki taxonomies, extension-less bin entry points, stdin bridge credentials, content backfill and hydration host allowlist

## [1.1.3] - 2026-12-16

### Fixed
- enforce read policy, write confinement and input validation across wiki, import and bridge paths

## [1.1.2] - 2026-12-15

### Fixed
- apply source and status read policy to public wiki results

## [1.1.1] - 2026-12-15

### Fixed
- limit public knowledge-graph reads to published pages

## [1.1.0] - 2026-12-13

### Added
- make agent conversation history searchable and readable

## [1.0.1] - 2026-12-05

### Fixed
- enable Intelligence on an existing agent without renaming it or overwriting SOUL.md

## [1.0.0] - 2026-12-05

First public release.

### Added
- Wiki: hierarchical markdown articles stored as native WordPress posts, with source provenance, freshness metadata, nested paths, import, chronology, and timeline views.
- Federated search and read across the local wiki, agent memory, first-party abilities, and MCP context servers, with provider diagnostics (`sources doctor`).
- Every feature exposed as a WordPress ability, available through WP-CLI, REST, MCP clients, and Data Machine chat and pipelines.
- Source-restricted provenance enforced on every wiki read path.
- Optional brains (requires Data Machine): agent-owned wiki roots with scheduled ingestion, coverage planning and refill, graph extraction, and review queues.
