---
name: photobooth-code-review
description: Review Photobooth PRs, branches, or local diffs. Trace changes through the app and verify findings with DDEV, tests, or the browser when needed.
---

# Photobooth code review

Read the applicable `AGENTS.md` and the review plan, if available. For a full review, inspect the entire diff against the correct base. For a follow-up review, inspect new changes and open findings against the current code. For a PR, record the base, head, existing review comments, and available CI results. Check which results apply to the current head.

## Existing skills

Load these skills from the session catalog as applicable. If a skill is unavailable, continue with the remaining guidance and report any resulting coverage gap.

- **`ponytail:ponytail-review`** for the technical review and prioritizing confirmed findings.
- **`test-audit`** when tests change or a finding needs a focused regression test.
- **`diagnosing-bugs`** when the cause of an observed failure is unclear.
- **`verify-and-stop`** for verification-only work or focused checks after a requested fix.
- **`superpowers:receiving-code-review`** when assessing or addressing existing review feedback.
- **`subagent-workflow`** when delegation is requested or required by the applicable instructions. Assign ownership of the browser session before delegating browser checks.
- **`lat-md`** when an existing project graph is relevant to the diff. Read the relevant project documentation directly if there is no graph.

## Photobooth checks

- **Configuration and admin:** Trace changed settings from `lib/configsetup.inc.php` and the labels and help in `resources/lang/` through `api/admin.php` and `ConfigurationService` to the code that uses them. For new keys, check what defaults existing configurations receive. When moving a setting in the admin UI, check its section, translation keys, and form field name separately.
- **Start screen and other UI:** Trace changes from `template/` or `assets/` to the rendered page. Check relevant settings, states, and viewports in DDEV and a visible Chrome session. For an overlay that should preserve the layout, compare existing element positions with the overlay shown and hidden. Decode the rendered QR code locally when its contents are in scope.
- **Capture, printing, and upload:** Follow the normal entry point through to its output. Check authorization and input validation at public entry points. Use existing local test data or demo mode where they cover the scenario. Report missing hardware or service coverage when it matters to the finding.
- **Platform compatibility:** Read `docs/install/supported_platformscand_cameras.md` and look for assumptions in the changed code that could break on another supported operating system. Trace relevant platform branches and fallbacks. Depending on the diff, check paths and filenames, shell syntax and quoting, external commands and their options, and process or device access. Check native Windows and WSL separately where they take different code paths. Name the affected platform and concrete failure scenario in each finding. Use focused runtime checks or relevant CI results when inspection leaves a compatibility question unresolved. State which checks are still missing.
- **Changelog:** For new features and user-facing behavior changes, check whether `docs/changelog.md` describes the change under the appropriate development or release heading. Check existing entries beyond the diff too. Report a missing or inaccurate entry as a finding. Update the Markdown source when fixes are requested.
- **Verification:** Use the relevant repository checks from `AGENTS.md` and the CI workflows. Use the dry run for PHP style checks during review. Review frontend changes in `assets/` and verify the output after the prescribed build. Distinguish pre-existing failures and local differences from regressions introduced by the PR.

## Report

- Write in the language of the request. List blockers first, then remaining confirmed findings by severity. Give a file and line, concrete scenario, and impact for each finding. Report any coverage gaps and the commands actually run, with results.
- **Contributor PRs:** For confirmed open findings, suggest a comment at the relevant line where useful. Check existing comments to avoid duplicates. Recommend **Request changes** for findings that should block merging, and explain the impact and how to reproduce the failure. For other findings, suggest a comment when useful.
- Provide findings for review-only requests. When fixes are requested, address confirmed findings in the agreed checkout and repeat the affected checks. Follow the current task's authorization for commits, pushes, PR comments, submitted reviews, and merges.
