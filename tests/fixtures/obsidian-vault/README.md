# Fixture Vault

Synthetic Obsidian vault used by `tests/abilities/import/*-smoke.php`. Contains:

- nested folders (`projects/`, `people/`, `daily/`)
- frontmatter with tags, aliases, status
- wikilinks (resolved + unresolved + collisions — two notes titled "Meeting Notes")
- `![[image.png]]` embed + `![](path/to/pdf)` standard markdown
- a daily note `2026-04-24.md`
- a `.canvas` file
- `.obsidian/` and `.trash/` dirs that MUST be skipped
