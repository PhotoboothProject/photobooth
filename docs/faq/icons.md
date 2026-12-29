# Custom Icons

Photobooth provides a unified icon picker in the admin panel for `event.symbol` and all 44 single UI icon settings (`icons.take_custom` and `userinterface:icons_*`).

## Supported sources

- **Font Awesome Free (offline):** All bundled classic Font Awesome icons (`solid`, `regular`, `brands`) are available locally under **Classic (FA)** and mapped into the topic categories.
- **Lucide (offline):** Local stroke icons (including UI icons such as arrows, chevrons, QR, trash, printer, and loaders) are bundled via `lucide` and work without internet access.
- **Iconify (online):** Event and UI icons in `iconify:<prefix>:<name>` format (for example `iconify:reicon:sparkle-filled`) are fetched from `api.iconify.design` / `api.simplesvg.com` at runtime.
- **Custom uploads (offline):** Upload your own `.svg`, `.png`, `.jpg`, `.jpeg`, `.webp`, `.gif`, or `.avif` file (max 8 MB) directly in the picker. Files are stored under `private/images/event-symbols/`.

## Categories and style filter

The picker uses a single shared modal across all icon fields:

- Use the **category row** to filter by topic (`Event/Party`, `Photo/Media`, `Love`, `Food/Drink`, `Nature/Weather`, `Music`, `People`, `Time/Place`, `Tools`, `Classic (FA)`, `Custom images`).
- Use the **style row** below it to narrow the current category by `Solid / Filled`, `Outline / Regular`, `Duotone`, or `Brands`.
- You can also enter an identifier directly (for example `camera`, `fa-solid fa-house`, or `iconify:mdi:camera`).

## Offline booths

Opening the admin panel never blocks on external HTTP requests. If the cached icon catalog is missing or older than 24 hours, the picker opens immediately with cached or fallback icons and refreshes in the background.

If your booth has no internet connection, choose **Font Awesome**, **Lucide**, or **uploaded images**. Note that the default `icons.ai` value (`iconify:reicon:sparkle-filled`) loads via Iconify; switch it to a local icon such as `sparkles` (Lucide) or `fa fa-wand-magic-sparkles` (Font Awesome) for offline setups.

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
