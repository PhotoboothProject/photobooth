# Photobooth code patterns

## Config and admin

- Types/defaults: [src/Configuration/Section/](../../src/Configuration/Section/). Register new sections in [PhotoboothConfiguration](../../src/Configuration/PhotoboothConfiguration.php) (else Symfony Config strips silently). [ConfigurationService](../../src/Service/ConfigurationService.php) migrates/validates; runtime fallbacks can differ.
- Admin moves: keep stored key + form name. [_getSettings.php](../../admin/components/_getSettings.php) derives label/help keys from section + setting name (move both). `data-theme-field` only for theme settings.
- Saves: [api/admin.php](../../api/admin.php). Preserve CSRF + revision checks. [AdminInput](../../src/Utility/AdminInput.php) `renderInput()` calls `htmlspecialchars()`; do not pre-escape with `htmlentities()`.

## Paths and platforms

- Target PHP 8.4.1+, Node 24+ (`composer.json`, `package.json`). Use [PathUtility](../../src/Utility/PathUtility.php): `getAbsolutePath()` for files, `getPublicPath()` for URLs (keeps subfolder installs working).
- OS/device changes: check [supported platforms](../../docs/install/supported_platformscand_cameras.md), reuse [Environment](../../src/Environment.php), keep placeholders + quoting at process boundary.

## UI

- [api/settings.php](../../api/settings.php) goes to browser: no server-only secrets. Build JS URLs from `environment.publicFolders.api`.
- Custom UI CSS served via [api/customCss.php](../../api/customCss.php); URLs inside `ui.custom_css` relative to `api/`.
- Trace config -> template -> JS/Sass. Check overlay positions shown/hidden, usual + small kiosk viewports.

## Capture, print, upload, AI

- [capture.php](../../api/capture.php) writes temp media. Trace [core.js](../../assets/js/core.js) -> [applyEffects.php](../../api/applyEffects.php) / [applyVideoEffects.php](../../api/applyVideoEffects.php). Collages: keep base + per-shot filenames (previews/retakes).
- Print limits: [print.php](../../api/print.php), [printDB.php](../../api/printDB.php), [PrintManagerService](../../src/Service/PrintManagerService.php). History, counter, lock are separate; `queued` does not add copies to history. Check exact limit + unlock.
- FTP/SFTP queue: [remoteStorageUpload.php](../../api/remoteStorageUpload.php), [remoteStorageAdmin.php](../../api/remoteStorageAdmin.php), [RemoteStorageQueueService](../../src/Service/RemoteStorageQueueService.php), [RemoteStorageService](../../src/Service/RemoteStorageService.php). Keep timeout, retry, delete flags aligned across photos, collages, AI results, originals.
- AI styles/gallery: [api/ai/](../../api/ai/), [galleryAi.php](../../api/galleryAi.php), [GalleryAiService](../../src/Service/GalleryAiService.php). Keep CSRF, active-theme filter, usage counters aligned.
