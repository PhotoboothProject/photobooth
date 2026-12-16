# Photobooth agent guide

Follow this guide. If [AGENTS.local.md](AGENTS.local.md) exists, read and follow it too. Local instructions take precedence over conflicting defaults in this guide.

## Scope

- Implementer: Load [photobooth-coding](.agents/skills/photobooth-coding/SKILL.md) when available. Follow the plan and update it before deviating. Keep scope and compatibility unless the task changes them. Update tests for behavior changes. Run plan checks and report commands and results.
- Checker: Review against the plan. Stay read-only unless fixes are requested. Report blockers first and name concrete missing test cases. Load `photobooth-code-review` when available.
- See [recommended skills](.agents/docs/recommend-skills.md) for public sources and installation.

## Local workflow

- See [README.md](README.md) for setup, Docker, watchers, and callback helpers.
- For host setup, use `npm install` and `php bin/composer install`. Check [package.json](package.json) and [composer.json](composer.json) for runtime requirements and scripts.
- Source JS and Sass live in `assets/js/` and `assets/sass/`. Rebuild with `npm run build:gulp`. Leave generated `resources/js/` and `resources/css/` untouched. Translation JSON lives in `resources/lang/`. Sort English changes with `npm run format:lang`.
- Preserve user data and private files. Keep credentials and private keys out of Git and logs.
- Read [code patterns](.agents/docs/code-patterns.md) for admin, configuration, path, platform, or UI changes.

## Checks

- Read [test best practices](.agents/docs/test-best-practices.md) when writing tests or choosing QA checks.
- Prefer read-only checks during review. `composer cgl` and `ddev qa` can rewrite PHP. The full build runs source formatters, writes `HEAD`, and removes `welcome/.skip_welcome`. `ddev pre-commit` runs the full build and QA.

## Pull requests

- Use [.github/pull_request_template.md](.github/pull_request_template.md) when creating or updating a PR.
- Update relevant docs when behavior or configuration changes. Document user-facing changes in [docs/changelog.md](docs/changelog.md) when appropriate.
