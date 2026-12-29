---
name: photobooth-coding
description: Implement features, fix bugs, or refactor application code in Photobooth. Trace the normal entry point, preserve existing configuration and platform behavior, and verify the changed path.
---

# Photobooth coding

Read and follow `AGENTS.md` and any `AGENTS.local.md`. Local rules override conflicting project defaults. Read any plan. Check working tree before editing. Preserve unrelated changes and local config. Follow task authorization for Git and remote actions.

## Choose the working skill

Load the closest catalog skill. Add others when relevant and available. Continue if a skill is unavailable and report resulting coverage gaps.

- **`lean-build`** for features or integrations. Reuse a design that covers the full behavior.
- **`surgical-patch`** for confirmed defects or narrow changes. Fix the owning layer.
- **`safe-refactor`** for behavior-preserving structural changes. Establish a baseline first.
- **`diagnosing-bugs`** for unclear causes. Find the failing boundary before fixing.
- **`test-audit`** for adding, changing, or removing tests. Prefer one relevant regression test.
- **`subagent-workflow`** when delegation is requested or required.

## Implement in Photobooth

1. Identify expected behavior, normal entry point, callers, and owning layer. Trace all affected layers before editing.
2. For config, trace `src/Configuration/Section/`, the field in `lib/configsetup.inc.php`, and its runtime consumer. Keep stored keys for admin-only moves. Give new options compatible defaults. Preserve applicable authorization, CSRF, and stale-form checks.
3. Edit frontend sources in `assets/js/` or `assets/sass/` and relevant templates. Use `npm run build:gulp` (or `npm run build:sass` / `npm run tw:admin` for Sass/admin Tailwind) for generated assets. Target PHP 8.4.1+ and Node 24+ (`composer.json`, `package.json`). Reuse helpers for public URLs, filesystem paths, and platform checks. See [supported platforms](../../../docs/install/supported_platformscand_cameras.md) for OS-dependent commands or hardware.
4. Read [code patterns](../../docs/code-patterns.md) and [test best practices](../../docs/test-best-practices.md) when present and relevant.
5. Run relevant `AGENTS.md` checks (`php bin/composer` if `composer` is absent; `composer phpunit` covers `tests/Unit/`, `tests/js/*.test.cjs` runs via `node --test`). Check user-visible changes in DDEV (`https://photobooth.ddev.site:9443/`, HTTP `:9080`) and visible Chrome when output matters. If `ddev` is unavailable in the host `PATH`, run available local checks and report the gap. Rerun the original failure case after a fix. Use `photobooth-code-review` for requested final reviews. Reuse valid results.
6. Update docs for changed behavior or settings. Add a changelog entry for new or user-facing changes when needed. Report changes, actual results, and material platform, device, or browser gaps.

## Learned gotchas

- **Overlay placement & stage exclusivity:** Mount `.sidenav` drawers directly under `<body>` (outside `.stage`), never inside `.stage--result` (cascade overrides `position: fixed`). Never activate two `.stage` elements (e.g. loader and result) at once; deactivate the current stage and restore it afterwards.
- **Re-rendering results:** Calling `api.renderPic()` triggers configured side effects (`print.auto`, `commands.post_photo`). Pass `{ skipAutoPrint: true, skipPostCommand: true }` when swapping variants of an already processed photo.
- **Admin form helpers:** `AdminInput::renderInput()` already escapes values with `htmlspecialchars()`; do not pre-escape with `htmlentities()`. Field `note` hints are only rendered for checkboxes.
- **Config registration & theming:** New configuration sections must be appended in `PhotoboothConfiguration.php` or Symfony Config strips them silently. Mark event-specific fields with `'data-theme-field' => 'true'` so Layout Themes save and switch them automatically.
- **CLI workers & asset paths:** Dynamic image endpoints in config (such as `api/randomImg.php?dir=...`) may omit the leading slash and cannot be fetched via HTTP in CLI workers; resolve them locally with path validation. Guard `PHP_BINARY` with `PHP_SAPI === 'cli'` and pass `bypass_shell => true` for detached Windows `proc_open`.
- **Single-source JSON validation:** Never trust client-supplied base URLs with stored secrets, and always verify HTTP error codes, `res.ok`, and JSON payload field names between JS callers and API handlers.
