# Photobooth

<img src="resources/img/logo/banner.png" alt="Photobooth banner" width="640">

A self-hosted Photobooth web interface for Linux and Windows (often called a photo box).

This branch (`dev`) tracks Photobooth 5 (`5.0.0-dev`). For Photobooth 4, use the `stable4` branch.

Andre Rinas originally built Photobooth for the Raspberry Pi ([original source](https://github.com/andreknieriem/photobooth)). In 2019, Andreas Blaesius took over maintenance, and community contributors expanded the project to what it is today.

The full changelog is available in [docs/changelog.md](docs/changelog.md) and at [photoboothproject.github.io](https://photoboothproject.github.io).

[![Chat on Telegram](https://img.shields.io/badge/Chat%20on-Telegram-blue.svg)](https://t.me/PhotoboothGroup)
[![Translate on Crowdin](https://img.shields.io/badge/Translate%20on-Crowdin-green.svg)](https://crowdin.com/project/photobooth)
[![Release](https://img.shields.io/github/v/release/PhotoboothProject/photobooth?include_prereleases)](https://github.com/PhotoboothProject/photobooth/releases)
[![License](https://img.shields.io/github/license/PhotoboothProject/photobooth)](LICENSE)
[![PHP](https://img.shields.io/badge/PHP-%3E%3D8.4.1-777BB4.svg)](composer.json)
[![Node.js](https://img.shields.io/badge/Node.js-%3E%3D24.0.0-339933.svg)](package.json)

[![Lint](https://github.com/PhotoboothProject/photobooth/actions/workflows/linters.yaml/badge.svg)](https://github.com/PhotoboothProject/photobooth/actions/workflows/linters.yaml)
[![gulp-sass](https://github.com/PhotoboothProject/photobooth/actions/workflows/gulp_sass.yml/badge.svg)](https://github.com/PhotoboothProject/photobooth/actions/workflows/gulp_sass.yml)
[![Build](https://github.com/PhotoboothProject/photobooth/actions/workflows/build.yml/badge.svg)](https://github.com/PhotoboothProject/photobooth/actions/workflows/build.yml)
[![Installer Tests](https://github.com/PhotoboothProject/photobooth/actions/workflows/installer.yaml/badge.svg)](https://github.com/PhotoboothProject/photobooth/actions/workflows/installer.yaml)
[![Docker Tests](https://github.com/PhotoboothProject/photobooth/actions/workflows/docker.yaml/badge.svg)](https://github.com/PhotoboothProject/photobooth/actions/workflows/docker.yaml)
[![Docs](https://github.com/PhotoboothProject/photobooth/actions/workflows/publish_docs.yml/badge.svg)](https://github.com/PhotoboothProject/photobooth/actions/workflows/publish_docs.yml)

## :camera: Screenshots

<img src="resources/img/screenshots/start.png" alt="Photobooth 5 start screen" width="800">

## :gear: Supported platforms and cameras

| Hardware platform | Software platform | Supported cameras |
| ----------------- | ----------------- | ----------------- |
| Raspberry Pi 3 / 4 / 5 | Raspberry Pi OS 64bit Bookworm / Trixie | [Camera Modules](https://www.raspberrypi.com/documentation/accessories/camera.html), [gphoto2 DSLR](http://www.gphoto.org/proj/libgphoto2/support.php), webcam *1 |
| Generic PC | Debian / Ubuntu | [gphoto2 DSLR](http://www.gphoto.org/proj/libgphoto2/support.php), webcam *1 |
| Generic PC | Windows | [digiCamControl](http://digicamcontrol.com/), webcam *1 |

*1 Webcam capture works via third-party tools such as [fswebcam](https://www.sanslogic.co.uk/fswebcam/) on Linux; otherwise browser webcam access requires `http://localhost`.

## :gear: Prerequisites

| Software | Required version | Note |
| -------- | ---------------- | ---- |
| Node.js | >= 24.0.0 | Tested with Node.js 24 LTS. Newer releases work without downgrading. Versions below 24 are not supported (legacy `stable4` still uses Node.js 20 for GPIO dependencies). |
| npm | >= 9.6.5 | |
| PHP | >= 8.4.1 | Required extensions: `curl`, `fileinfo`, `gd`, `mbstring`, `xml`, `zip`. |
| Web server | Apache or Nginx | The Linux Setup Wizard installs Apache by default. |

## :heart_eyes: Features

All routes work at root (for example `http://localhost/admin`) and in subfolder installs (for example `http://localhost/photobooth/admin`).

### Pages and offline docs

- Start screen, standalone gallery at `/gallery` (PhotoSwipe v5), and standalone slideshow at `/slideshow`.
- Touch-friendly public QR viewer at `/view.php?image=<filename>`.
- Login page at `/login` to protect the admin panel, start screen, and manual.
- Offline manual at `/manual` and FAQ at `/faq`.
- Admin panel at `/admin`, disk usage at `/admin/diskusage`, and debug panel at `/admin/debug` (includes network interface QR codes and CUPS printer status on Linux).
- Test pages at `/test` for health checks, camera previews, and live photo/collage caption positioning.

### Capture, previews, and backgrounds

- Photo, video, and collage capture with customizable collage layouts, slots, placeholders, and per-layout captions.
- Image processing with GD, post-capture filters, optional Polaroid framing, and date-formatted or random filenames.
- Live preview options including rotation, sizing, and go2rtc URL streams.
- Chroma keying with uploaded private backgrounds and an optional built-in Rembg background removal service.
- Drag-and-drop caption positioning with live previews on the photo and collage test pages.
- Configurable capture and print commands.

### Sharing, storage, and AI styles

- QR codes with optional captions on the result screen, in the gallery, and on the start screen.
- Direct downloads from the gallery, configurable thumbnails and image sizes, and optional inactivity auto-close.
- Email sharing to multiple recipients with a configurable on-screen keyboard.
- Background FTP/SFTP upload and delete queue with exponential backoff retries, SSH key authentication for SFTP, and a manual **Start FTP upload** action in the admin menu ([remote storage guide](docs/faq/remote-storage.md)).
- Optional background USB sync and manual Move2USB ([USB sync guide](docs/faq/usb-sync.md)).
- Optional AI styles for photos and collages with sample previews, pinning, sorting, and an optional gallery button. Supported providers: Gemini, OpenAI, OpenAI-compatible gateways, OpenRouter, Replicate, and Dry Run ([AI styles guide](docs/faq/ai-themes.md)).

### Themes, icons, and interface

- Themes grouped by category with ZIP export/import, including custom collage layouts, captions, and assets ([theme guide](docs/customizing/themes.md)).
- Unified icon picker for `event.symbol` and 44 single UI icon settings with bundled Font Awesome Free and Lucide icons, locally cached Iconify icons, and custom SVG/image uploads ([custom icons guide](docs/faq/icons.md)).
- Custom CSS in Admin -> User Interface and support for a custom `stage.start.php`.
- Start-screen text placement grid, central font and color settings, and optional event symbol.
- Idle screensaver using an image, video, local folder, or the gallery ([screensaver guide](docs/faq/screensaver.md)).
- Multi-language support managed on [Crowdin](https://crowdin.com/project/photobooth).

### Printing and booth controls

- Printer selection on Linux and Windows using `{printer}` in the print command, plus guest copy counts and print limits with start-page unlock.
- Optional frames, text, and side-by-side QR codes on prints, auto-print with delay, configurable status timing, and keyboard print triggers.
- Linux CUPS queue status, error logs, and printer re-enable controls from the debug panel, print settings, or admin menu.
- Remote buzzer and hardware trigger support via local browser hotkeys, Linux USB HID input devices (`/dev/input/...`), Socket.io, and HTTP requests, including rotary navigation commands and chroma capture ([remote button guide](docs/faq/remote-button.md)). Direct Raspberry Pi GPIO (`onoff`/`epoll`) is only available on `stable4`.

## :wrench: Installation and troubleshooting

Install Photobooth on Linux using the Setup Wizard:

```bash
wget -O install-photobooth.sh https://raw.githubusercontent.com/PhotoboothProject/photobooth/dev/install-photobooth.sh
sudo bash install-photobooth.sh
```

The wizard installs `dev` by default. Pass `--tag=<tag>` to install a specific release or beta, and `--subfolder=<name>` to install side by side without touching an existing setup.

After installing, open `http://localhost` (or `http://localhost/<subfolder>`), check `/test/healthcheck.php` for missing PHP extensions or version issues, and open `/admin` to configure your camera and event settings. On the start screen, a hidden shortcut in the bottom-right corner (`ui.admin_shortcut`) opens `/login` when clicked six times within 5 seconds.

The admin panel starts in **Basic View**. To see more settings (such as FTP/SFTP or experimental options), switch **General -> Admin Options** (`adminpanel[view]`) to **Advanced View** or **Expert View**.

Platform and update guides:

- [Setup Wizard](docs/install/setup_wizard.md)
- [Manual Debian / Raspberry Pi OS install](docs/install/install-debian.md) and [Nginx PHP config](docs/install/install-nginx.md)
- [Windows install](docs/install/install-windows.md) (WSL is recommended; digiCamControl is no longer maintained)
- [Updating on Linux](docs/update/update-linux.md)

More documentation is at [photoboothproject.github.io](https://photoboothproject.github.io/).

If you run into problems, check the [FAQ](https://photoboothproject.github.io/faq/) before opening an issue.

For local testing with Docker:

```bash
docker compose up --build
```

### Local development with DDEV

DDEV runs the same stack as `docker compose` (PHP 8.4, Apache, Node.js 24) without touching your host PHP or Node.js setup.

1. Install [DDEV](https://ddev.readthedocs.io/en/stable/) and Docker, then run `ddev start` in the repository root.
2. On first start, DDEV installs npm packages and runs `npm run build`. Rerun manually with `ddev build` when needed.
3. Open `http://photobooth.ddev.site:9080` (HTTPS: `https://photobooth.ddev.site:9443`).
4. Container commands: `ddev composer <cmd>`, `ddev npm <cmd>`, `ddev qa` (cgl, lint, phpstan, phpunit), and `ddev pre-commit` (eslint, full build, QA).
5. The GET request helper starts on port `9100` (`ddev getserver` to restart), and the asset watcher starts automatically (`ddev npm run watch:gulp` or `watch:lint` to run manually).

After `ddev start`, open the site, take a test photo, check the gallery and slideshow, and run `ddev qa`. If assets look stale, run `ddev build`.

## :mag: Changelog

See [docs/changelog.md](docs/changelog.md) or [photoboothproject.github.io](https://photoboothproject.github.io).

## :warning: Security

Photobooth is not hardened against targeted attacks. It executes user-defined commands (for example to take photos or print) and can replace its own files for updates. Do not run Photobooth on an untrusted network, and do not expose it directly to the internet without substantial hardening. See [SECURITY.md](SECURITY.md) for reporting guidelines.

## :copyright: License

Photobooth source code is licensed under the MIT License ([LICENSE](LICENSE)).

Once built, Photobooth includes third-party code and icon assets (including REICON, Iconify, and Lucide) covered by their own licenses. See [LICENSE_NOTICE](LICENSE_NOTICE) and the LICENSE files shipped with dependencies.

## :tada: Donation

We do not accept money directly. Contributions, bug reports, and feedback in [Telegram](https://t.me/PhotoboothGroup) help the project most.

If you still want to donate, consider supporting the [seal station Norddeich](https://seehundstation-norddeich.de) ([PayPal](https://paypal.me/seehundstation)) or [DKMS](https://www.dkms.de/) ([PayPal](https://www.paypal.com/DE/fundraiser/charity/3847251)).

## :mortar_board: Tutorials

- [Raspberry Pi Weddingphotobooth (German)](https://www.andrerinas.de/tutorials/raspberry-pi-einen-dslr-weddingphotobooth-erstellen.html)
- [Raspberry Pi Fotobox für Hochzeiten und Geburtstage (German)](https://www.dennis-henss.de/2020/01/25/raspberry-pi-fotobox-fuer-hochzeiten-und-geburtstage)
- [Raspberry Pi Photobooth in a classic vintage plate camera](https://florianmuller.com/raspberry-pi-photobooth-in-a-classic-vintage-plate-camera)

## :clap: Contributors and thanks to

- [dimsemenov](https://github.com/dimsemenov/photoswipe)
- [t0k4rt](https://github.com/t0k4rt/phpqrcode)
- [nihilor](https://github.com/nihilor/photobooth)
- [vrs01](https://github.com/vrs01)
- [F4bsi](https://github.com/F4bsi)
- [got-x](https://github.com/got-x)
- [RaphaelKunis](https://github.com/RaphaelKunis)
- [andi34](https://github.com/andi34)
- [Norman-Sch](https://github.com/Norman-Sch)
- [marcogracklauer](https://github.com/marcogracklauer)
- [dnks23](https://github.com/dnks23)
- [tobiashaas](https://github.com/tobiashaas)
- Martin Kaiser-Kaplaner
- [MoJou90](https://github.com/MoJou90)
- [Reinhard Reberning](https://www.reinhard-rebernig.at/website/websites/fotokasterl)
- [Steffen Musch](https://github.com/Nie-Oh)
- [flighter18](https://github.com/flighter18)
- [thymon13](https://github.com/thymon13)
- [vdubuk](https://github.com/vdubuk)
- [msmedien](https://github.com/msmedien)
- [sualko](https://github.com/sualko)
- [rawbertl](https://github.com/rawbertl)
- [jacques42](https://github.com/jacques42)
- [poldixd](https://github.com/poldixd)
- [TheVaan](https://github.com/TheVaan)
- [Andreas Remdt](https://andreasremdt.com)
- [philippselle](https://github.com/philippselle)
- [Natalie Stroud](https://github.com/stroudn1)
- [jarettrude](https://github.com/jarettrude)
- [alzo425](https://github.com/alzo425)
- [KH404](https://github.com/KH404)
- [joiyco](https://github.com/joiyco)
- [EccoB](https://github.com/EccoB)
- [couz74](https://github.com/couz74)
- [thatonedude3470](https://github.com/thatonedude3470)
- [Christian Tarne](https://github.com/Metropo)
- [DeNeD1](https://github.com/DeNeD1)
- [DIY89](https://github.com/DIY89)
- [mhellmeier](https://github.com/mhellmeier)
- [Uwe Pieper](https://github.com/up-87)
- [s-dinda](https://github.com/s-dinda)
- [Moarqi](https://github.com/Moarqi)
- [kreativmonkey](https://github.com/kreativmonkey)
- [Khaos66](https://github.com/Khaos66)
- [DJ DT-Sommer](https://dt-sommer.jimdofree.com)
- [ledsi](https://github.com/ledsi)
- [vucubcaquix](https://github.com/vucubcaquix)
- [Spike-78](https://github.com/Spike-78)
- [Mathias Fiege](https://www.webpension.de/)
- [Guillaume Roure](https://github.com/Ippephyx)
- [Francesco Miccolis](https://github.com/fmiccolis)
- [reloxx13](https://github.com/reloxx13)
- [benjaminkott](https://github.com/benjaminkott)
- [cfmjk](https://github.com/cfmjk)
- [dadav](https://github.com/dadav)
- [flacoonb](https://github.com/flacoonb)
- [paaaaaaul0101](https://github.com/paaaaaaul0101)
- [lix0st](https://github.com/lix0st)
- [huebim](https://github.com/huebim)
- [dasGOLE](https://github.com/dasGOLE)
- [nbosb](https://github.com/nbosb)
- [Raukze](https://github.com/Raukze)
- [Styne13](https://github.com/Styne13)
- [wikijm](https://github.com/wikijm)
- [CheatingBoy6890](https://github.com/CheatingBoy6890)
- [marcel-hofer](https://github.com/marcel-hofer)
- [danielh84](https://github.com/danielh84)
- [modularTaco](https://github.com/modularTaco)
- [kugelzucker](https://github.com/kugelzucker)
- [sapk](https://github.com/sapk)
- [Benni0](https://github.com/Benni0)
- [Cano707](https://github.com/Cano707)
- [DominicWindisch](https://github.com/DominicWindisch)
- [JCTRoth](https://github.com/JCTRoth)
- [jnsw](https://github.com/jnsw)
- [kopytjuk](https://github.com/kopytjuk)
- [phl25](https://github.com/phl25)
- [mmrrqq](https://github.com/mmrrqq)
- [marco-117](https://github.com/marco-117)
- [gambijul](https://github.com/gambijul)
- [fossil74](https://github.com/fossil74)
- [anthonykovari](https://github.com/anthonykovari)
- [dtxe](https://github.com/dtxe)
- [MrMaavin](https://github.com/MrMaavin)
- [alifakbxr](https://github.com/alifakbxr)
