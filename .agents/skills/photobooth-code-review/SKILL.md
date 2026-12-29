---
name: photobooth-code-review
description: Review Photobooth PRs, branches, or local diffs. Trace changes through the app and verify findings with DDEV, tests, or the browser when needed.
---

# Photobooth code review

Read and follow `AGENTS.md` and any `AGENTS.local.md`. Local rules override conflicting project defaults. Read any review plan. Full review covers the entire diff against the correct base. Follow-ups cover new changes and open findings against current code. Record PR base, head, comments, and available CI. Confirm results match the reviewed head.

## Existing skills

Load applicable catalog skills. Continue if one is unavailable. Report resulting coverage gaps.

- **`ponytail:ponytail-review`** for the technical review and prioritizing confirmed findings.
- **`test-audit`** for changed tests or a focused regression test.
- **`diagnosing-bugs`** when an observed failure's cause is unclear.
- **`verify-and-stop`** for verification-only work or checks after a requested fix.
- **`superpowers:receiving-code-review`** to assess or address review feedback.
- **`subagent-workflow`** when delegation is requested or required. Assign browser session ownership before delegating.
- **`lat-md`** for a relevant project graph. Read project docs directly if none exists.

## Photobooth checks

- **Configuration and admin:** Trace settings from `lib/configsetup.inc.php` and labels/help in `resources/lang/` through `api/admin.php` and `ConfigurationService` to their consumer. Check new defaults against existing configs. For admin moves, check section, translation keys, and form name separately.
- **Start screen and other UI:** Trace `template/` or `assets/` changes to the rendered page. Use DDEV and visible Chrome for relevant settings, states, and viewports. Compare element positions with overlays shown and hidden when layout should stay fixed. Decode the rendered QR code locally when contents are in scope.
- **Capture, printing, and upload:** Follow normal entry point to output. Check authorization and input validation at public boundaries. Use local test data or demo mode where adequate. Report material hardware or service gaps.
- **Platform compatibility:** Read `docs/install/supported_platformscand_cameras.md`. Trace OS assumptions, branches, and fallbacks. Check affected paths, filenames, shell syntax, quoting, external commands/options, processes, and devices. Check native Windows and WSL separately if code paths differ. Name affected platform and failure case. Use focused runtime or CI evidence for unresolved compatibility. Report missing checks.
- **Changelog:** Check `docs/changelog.md` for new features and user-facing changes under the correct development or release heading. Include entries outside the diff. Report missing or inaccurate entries. Fix Markdown source when authorized.
- **Verification:** Follow relevant `AGENTS.md` and CI checks. Use read-only checks matching `.github/workflows/build.yml` (PHP 8.4/8.5/8.6, Node 24, Python 3.11), `.github/workflows/gulp_sass.yml`, and `.github/workflows/linters.yaml` (`pre-commit`: `check-yaml`, `end-of-file-fixer`, `trailing-whitespace`, `black`, `shellcheck`). Report unavailable tools (e.g. `ddev` missing from host `PATH`) as coverage gaps:
  - **PHP:** `composer lint`, `composer cgl:ci` (dry-run), `composer phpstan`, `composer phpunit` (`tests/Unit/` only; use `php bin/composer` if needed, or `php -l` per changed file if `tools/` vendor packages are missing).
  - **JS/CSS/Lang:** `npm run eslint`, `npx prettier --check` on changed `assets/js/` and `assets/sass/`, `node --test tests/js/*.test.cjs` when touching JS tests/server code. Verify JSON key sort order in `resources/lang/*.json` read-only (do **not** run `node scripts/sort-json.js` or `npm run format:lang` during review-only checks: `sort-json.js` always overwrites the file in place). Avoid mutating `npm run format`, `npm run build`, and `composer cgl` during review-only checks; run `npm run build:gulp` (or `npm run build:sass` / `npm run tw:admin`) only when verifying built output and confirm no unexpected diffs remain in `resources/`.
  - **Shell/Installer:** `bash -n install-photobooth.sh` (and `shellcheck` if installed) when installer/scripts change.
  - **Git hygiene:** Confirm `git status --porcelain` stays clean after verification (ignore unrelated pre-existing local changes).
  - Review frontend sources in `assets/` and verify built output. Distinguish baseline failures and local differences from PR regressions.

## Report

- Match request language. List blockers first, then confirmed findings by severity. Give file and line, scenario, and impact per finding. Report coverage gaps and commands actually run, with results.
- **Contributor PRs:** Suggest inline comments for useful, confirmed open findings. Check existing comments for duplicates. Recommend **Request changes** for merge blockers, with impact and reproduction. For non-blockers, suggest comments when useful.
- Review-only tasks report findings. For requested fixes, fix confirmed findings in the agreed checkout and rerun affected checks. Follow task authorization for commits, pushes, PR comments, submitted reviews, and merges.
