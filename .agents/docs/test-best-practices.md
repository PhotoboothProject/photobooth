# Photobooth test best practices

Use `test-audit` for new, changed, or reviewed tests. Pick the smallest check that catches the regression through a real entry point.

- **PHP configuration and compatibility:** Follow [ConfigurationServiceTest](../../tests/Unit/Service/ConfigurationServiceTest.php). Test writes under a temporary project root. Assert values or file contents. Restore globals and caches. Cover defaults for existing configs when relevant.
- **Paths and external commands:** Use data providers for path variants as in [PathUtilityTest](../../tests/Unit/Utility/PathUtilityTest.php). Use controlled fixtures for command construction or discovery as in [PrintManagerServiceTest](../../tests/Unit/Service/PrintManagerServiceTest.php). Keep expectations portable and report platform skips.
- **Browser behavior:** Run [theme save](../../tests/browser/theme-save-order.html) and [screensaver folder](../../tests/browser/screensaver-folder.html) separately. Fixtures load production JS and control external responses. PHPUnit discovers only `tests/Unit`. Use the DDEV app in visible Chrome for layout, actual admin save/reload, or PHP requests.
- **Hardware and media:** Use demo inputs or isolated fixtures. Check actual output. Command success alone is insufficient. Report material camera, printer, or platform gaps.

## Run relevant checks

- PHP: `composer phpunit` or `composer phpunit -- --filter ConfigurationServiceTest` for focused checks. Run `composer phpstan` and `composer cgl:ci` as relevant. Lint new PHP files with `composer lint -- lint`.
- Frontend: `npm run eslint` for JS, scoped formatting, and `npm run build:gulp` after asset changes. Match applicable CI in the [build workflow](../../.github/workflows/build.yml), [pre-commit workflow](../../.github/workflows/linters.yaml), [Sass workflow](../../.github/workflows/gulp_sass.yml), and [FAQ workflow](../../.github/workflows/build-faq.yml).
