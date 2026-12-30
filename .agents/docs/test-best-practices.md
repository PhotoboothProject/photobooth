# Photobooth test best practices

Use `test-audit` for new/changed/reviewed tests. Smallest check through real entry point.

- **PHP config/compat:** Follow [ConfigurationServiceTest](../../tests/Unit/Service/ConfigurationServiceTest.php). Temp project root, assert values/files, restore globals/caches, test defaults vs. old configs.
- **Paths/commands:** Data providers like [PathUtilityTest](../../tests/Unit/Utility/PathUtilityTest.php). Controlled fixtures like [PrintManagerServiceTest](../../tests/Unit/Service/PrintManagerServiceTest.php). Keep portable; report platform skips.
- **Browser/JS:** Run fixtures in [tests/browser/](../../tests/browser/) (e.g. [theme-save-order.html](../../tests/browser/theme-save-order.html), [screensaver-folder.html](../../tests/browser/screensaver-folder.html), AI, gallery, collage preview, debug panel, download). Node tests: `node --test tests/js/*.test.cjs` (e.g. [remotebuzzer-server.test.cjs](../../tests/js/remotebuzzer-server.test.cjs)). PHPUnit runs `tests/Unit` only. Layout/admin save/PHP requests: DDEV (`https://photobooth.ddev.site:9443/`, HTTP `:9080`) in visible Chrome; report if `ddev` missing from `PATH`.
- **Hardware/media:** Demo inputs / isolated fixtures. Verify real output (exit 0 not enough). Report camera/printer/platform gaps.

## Checks

- **PHP:** `composer phpunit` (`-- --filter ConfigurationServiceTest` to scope; `php bin/composer` if `composer` absent), `composer phpstan`, `composer cgl:ci`, `composer lint` (fallback `php -l <file>` if `tools/` missing).
- **Frontend/lang:** `npm run eslint`, `npx prettier --check`, `node --test tests/js/*.test.cjs`, `npm run build:gulp` (`build:sass` / `tw:admin` as needed). `scripts/sort-json.js` writes in place: check JSON key order read-only on review.
- **CI refs:** [build.yml](../../.github/workflows/build.yml), [linters.yaml](../../.github/workflows/linters.yaml), [gulp_sass.yml](../../.github/workflows/gulp_sass.yml), [build-faq.yml](../../.github/workflows/build-faq.yml).
