# Intelligence Tests

Most coverage is kept as standalone smoke scripts under `tests/**/*-smoke.php`. Each smoke runs in its own PHP process, which avoids global helper collisions between scripts.

## Run locally

```bash
composer install
php tests/run-standalone-smokes.php
```

Run one smoke directly:

```bash
php tests/wiki/frontend-contracts-smoke.php
```

The runner skips the `wordpress_test_paths` (which need a booted WordPress) and the `test_path_excludes` globs from `homeboy.json`. Smokes that need Data Machine or Agents API get checkouts of the revisions pinned in `homeboy.json` `validation_dependencies`, exported as `<SLUG>_PATH` (for example `AGENTS_API_PATH`). An existing environment variable or a `.homeboy-dependencies/<slug>` checkout takes precedence; otherwise the pinned revision is fetched into a cache directory.

The runner puts its cached, SHA-512-verified WP-CLI 2.12.0 shim first on `PATH`. Set `INTELLIGENCE_SMOKE_WP_CLI` to the path of a WP-CLI executable or `.phar` to override it. If the verified phar cannot be obtained and no override is set, the runner uses host `wp` only if `wp --version` succeeds. It logs the selected path and version to STDERR, or stops with a warning if no usable WP-CLI is available.

`tests/wiki/frontend-contracts-smoke.php` reads `docs/frontend-contracts.md`, so keep its "Dedicated mode" and "Embedded section mode" wording when editing that page.

## CI (Homeboy)

CI runs the same smokes through Homeboy's WordPress extension (`host-smoke` backend), with `homeboy.json` as the single source for dependency revisions:

```bash
homeboy review lint intelligence --path /path/to/intelligence
homeboy review test intelligence --path /path/to/intelligence
```

The cross-plugin remote-search gate, `tests/integration/remote-workflow-fanout-smoke.php`, gets its Agents API checkout from the pinned `agents-api` validation dependency, so `homeboy review test intelligence` runs it without extra setup. The conversation source round-trip smoke, `tests/read/conversation-source-smoke.php`, uses the same pinned checkout to exercise the upstream session abilities. Set `AGENTS_API_PATH` to run either smoke directly.
