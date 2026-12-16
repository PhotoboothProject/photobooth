# Photobooth code patterns

## Configuration and admin

- Define types and defaults in [configuration sections](../../src/Configuration/Section/). [ConfigurationService](../../src/Service/ConfigurationService.php) migrates old config and validates against the schema. Runtime fallbacks can differ from stored values.
- When moving a setting, keep its stored key and form name. [The admin renderer](../../admin/components/_getSettings.php) derives label and help keys from section and setting name. Move those keys too. Reserve `data-theme-field` for theme settings.
- Follow the save path in [api/admin.php](../../api/admin.php). Preserve CSRF and revision checks. Match the renderer's escaping contract. Admin text inputs receive escaped values from [configsetup.inc.php](../../lib/configsetup.inc.php).

## Paths and platforms

- Use [PathUtility](../../src/Utility/PathUtility.php) for path handling. Use `getAbsolutePath()` for project files and `getPublicPath()` for URLs, including subdirectory installs.
- Check [supported platforms](../../docs/install/supported_platformscand_cameras.md) for process or device changes. Reuse [Environment](../../src/Environment.php) for platform checks. Preserve command placeholders and quoting at the process boundary.

## UI

- Trace config to its PHP template and JS or Sass consumer. Check rendered layout, input, or async behavior when affected.
- Compare element positions with overlays shown and hidden. Check kiosk features at the usual viewport and a smaller one.
