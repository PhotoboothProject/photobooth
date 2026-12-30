# Custom Icons

Photobooth provides a unified icon picker in the admin panel for `event.symbol` and all 44 single UI icon settings (`icons.take_custom` and `userinterface:icons_*`).

## Supported sources

- **Font Awesome Free (offline):** All bundled classic Font Awesome icons (`solid`, `regular`, `brands`) are available locally under **Classic (FA)** and mapped into the topic categories.
- **Lucide (offline):** Local stroke icons (including UI icons such as arrows, chevrons, QR, trash, printer, and loaders) are bundled via `lucide` and work without internet access.
- **Iconify (cached locally on save):** When refreshing the catalog, Photobooth fetches metadata from `api.iconify.design` (alongside `lucide.dev/api/categories` and `lucide.dev/api/tags` for Lucide). When you save your configuration in the admin panel, Photobooth downloads and sanitizes every selected Iconify SVG once from `api.iconify.design` into `private/cache/event-icons/iconify/` and renders it inline so selected icons stay permanently available offline (even after browser restarts or cleared caches). The default `icons.ai` SVG (`reicon:sparkle-filled`) is also bundled under `resources/icons/`.
- **Custom uploads (offline):** Upload your own `.svg`, `.png`, `.jpg`, `.jpeg`, `.webp`, `.gif`, or `.avif` file (max 8 MB) directly in the picker. Files are stored under `private/images/event-symbols/`.

## Categories and style filter

The picker uses a single shared modal across all icon fields:

- Use the **category row** to filter by topic (`All`, `Event/Party`, `Photo/Media`, `Love`, `Food/Drink`, `Nature/Weather`, `Music`, `People`, `Time/Place`, `Tools`, `Classic (FA)`, `Custom images`).
- Use the **style row** below it to narrow the current category by `All styles`, `Solid / Filled`, `Outline / Regular`, `Duotone`, or `Brands`.
- You can also enter an identifier directly (for example `camera`, `fa-solid fa-house`, or `iconify:mdi:camera`).

## Offline booths

Opening the admin panel never blocks on external HTTP requests. If the cached icon catalog is missing or older than 24 hours, the picker opens immediately with cached or fallback icons and refreshes in the background.

If your booth has no internet connection during setup, choose **Font Awesome**, **Lucide**, or **uploaded images**. Any Iconify icon you select and save while online (as well as the bundled default `icons.ai` = `iconify:reicon:sparkle-filled`) continues to render inline without internet access. If you edit or restore `config/my.config.inc.php` manually without `private/cache/`, open the admin panel once while online and click **Save** to cache the selected Iconify SVGs locally.

## Exceptions and spinners

- `icons.password_toggle` and `icons.slideshow_toggle` remain plain text inputs because they store Font Awesome class pairs used by `.toggleClass()`.
- When `icons.slideshow_play` uses a non-Font Awesome icon, the slideshow toggle guard keeps the configured icon visible without trying to toggle FA classes.
- Spinner settings (`icons.admin_save`, `icons.mail_submit`, `icons.spinner`) automatically spin for Lucide, Iconify, and uploaded image icons via CSS.

## Security headers for custom SVG uploads

Uploaded SVG files are sanitized server-side (DTD/entities, `<script>`, `<foreignObject>`, `<use>`, nested `<svg>`, event handlers, and external URLs are stripped or rejected). For Apache, Photobooth writes a `.htaccess` file in `private/images/event-symbols/`. On **Nginx**, add equivalent headers for that location:

```nginx
location ^~ /private/images/event-symbols/ {
    autoindex off;
    add_header X-Content-Type-Options "nosniff" always;
    add_header Content-Security-Policy "sandbox" always;
}
```
