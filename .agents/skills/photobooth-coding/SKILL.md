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
3. Edit frontend sources in `assets/js/` or `assets/sass/` and relevant templates. Use the repo build for generated assets. Reuse helpers for public URLs, filesystem paths, and platform checks. See [supported platforms](../../../docs/install/supported_platformscand_cameras.md) for OS-dependent commands or hardware.
4. Read [code patterns](../../docs/code-patterns.md) and [test best practices](../../docs/test-best-practices.md) when present and relevant.
5. Run relevant `AGENTS.md` checks. Check user-visible changes in DDEV and visible Chrome when output matters. Rerun the original failure case after a fix. Use `photobooth-code-review` for requested final reviews. Reuse valid results.
6. Update docs for changed behavior or settings. Add a changelog entry for new or user-facing changes when needed. Report changes, actual results, and material platform, device, or browser gaps.
