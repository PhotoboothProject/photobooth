# News

Updates, announcements and release notes from the Photobooth team.

## Photobooth 5 beta 1 (2027)

The first public beta of Photobooth 5 is out. It brings the work we've been sharing through `dev` since v4.5.1 in September 2024 into a release you can install and test. [Download Photobooth 5 beta 1](https://github.com/PhotoboothProject/photobooth/releases/tag/v5.0.0-beta1)

### Capture and design

The collage editor lets you preview a layout before choosing it. You can adjust slots and placeholders, rotate or resize the live preview, and drag photo and collage captions into place on the test pages. Use Rembg to remove backgrounds or upload your own backgrounds for chroma capture.

You can save an event’s look as a theme and export it with its custom layouts, assets, and CSS. The start screen has configurable fonts, text placement, and its own QR code. When the booth is idle, it can show a screensaver using photos or videos you provide, or pictures from the gallery.

### Gallery, sharing, and printing

The gallery can use thumbnails and close itself after a period of inactivity. Guests can send a photo to several email addresses using the on-screen keyboard or open it by scanning the photo’s QR code. FTP and SFTP uploads run in the background while the booth keeps taking pictures. If a connection drops, you can retry uploads from the debug panel. If you enable AI styles, guests can apply the styles you’ve selected from the gallery.

Choose a printer in the admin panel on Linux or Windows, let guests pick how many copies to print, and see the print count in the gallery when a print limit is set. On Linux, you can check CUPS errors and re-enable a paused printer from the booth. Hardware photo buttons are supported, and the Remote Buzzer works with chroma capture as well.

### Setup and maintenance

The Linux Setup Wizard handles kiosk startup and permissions, can install a specific release into its own subfolder, and warns before updating if an installed go2rtc version can leave the camera locked. The welcome page shows the detected go2rtc version. The debug panel shows local network addresses as QR codes, and Turkish is available as an interface language. [Full changelog](changelog.md)

You'll need PHP 8.4.1 or newer and Node.js 24 or newer. To try the beta alongside your current installation, start the Linux Setup Wizard with `--subfolder=photobooth-test`, then choose `v5.0.0-beta1` under **Select Release / Tag**. For a scripted install, pass `--tag=v5.0.0-beta1` as well. [Setup Wizard](install/setup_wizard.md)

If you're upgrading a test booth, we'd like to hear whether your existing settings still work and how your camera and printer behave. If something breaks, please include your Photobooth version, operating system, and the steps to reproduce it. [Report an issue](https://github.com/PhotoboothProject/photobooth/issues)

Thanks to everyone who tested the development builds and sent feedback. Happy New Year!

The Photobooth team

---

## December 2025

2025 brought more polish, smarter tools, and plenty of community-driven wins. We folded in long-requested features, hardened the setup path, and smoothed rough edges across capture, printing, and theming so the booth feels faster and friendlier. Here’s what landed.

- **Custom collage refresh.** Simplified, customizable collage flow with a new 2+1 layout, per-slot placeholders, and clearer guidance so layouts can be built without hand-editing JSON.
- **Documentation cleanup.** Streamlined navigation, refreshed guides, and general restructuring for easier browsing and search.
- **New Setup Wizard.** The whiptail-based wizard now logs stdout/stderr, avoids screen flashing, and guides kiosk/autostart and permission setup with saner defaults.
- **Background magic.** Native rembg integration with advanced controls, logging, safer installation, and improved compositing.
- **Look & feel.** Theme management (with documentation), custom CSS, collage color presets, virtual keyboard layouts and colors, Git version indicator, clearer admin hints, and uploadable keying backgrounds.
- **Collages & media.** New layout enum, rotation range control, video preview sizing, safer placeholders, automatic background/frame toggles, preview caching, gallery dimension caching, optional result blur, iOS preview fixes, and custom `stage.start.php` support.
- **Printing & sharing.** Copy prompts and print-limit endpoint, longer timeouts, multi-print fixes, queued message timing improvements, multi-recipient email with virtual keyboard support, higher minimum JPEG quality, configurable email fields, and Turkish language support.
- **Hardware & inputs.** Hardware photo button support, improved USB HID hardware-button handling, hardware keyboard for admin PIN entry, remote buzzer on chroma, support for all input types, IP whitelisting, and refreshed keypad interactions.
- **Setup & reliability.** Tailwind v4 and PHP 8.4 upgrades, more robust `install_rembg`, hardened USB sync, resettable box info, safer uploads and video backgrounds, cached IP/host resolution, tighter collage defaults, and smoother installer updates.
- **Bug fixes.** More resilient selfie and chroma previews, loader cleanup, proper hiding of video backgrounds during capture, validated PHP PPAs/flags/permissions, fixed multi-print casting and deprecations, explicit rotate errors, stronger rembg typing/logging/error handling, corrected stop-second timing, fixed collage/theme paths and placeholder limits, iOS preview fixes, admin tooltip/label and default path corrections, and extensive documentation/link cleanups.
and many doc/link cleanups.

Thank you for all the contributions, testing, and thoughtful feedback that shaped these releases. Keep sharing what you build and what you need. We’ll keep pushing Photobooth forward. See you in 2026!


---

## December 2024

Hey together!

This year almost comes to an end.

I am glad to see the community is growing every day and I am proud about the support and help from everyone! It's kind of special and unique seeing user helping each other like done in our community!

I am happy about all the contributions made to the project - especially Benjamin Kott helped a lot reworking and improving the source of Photobooth! With the improved source and code quality Photobooth runs always stable on latest development version!

There's still work left before Photobooth v5 can be released as a stable release, due to changes in private life I haven't had the time needed for it.

Photobooth stays feature complete for this year in latest development source, only dependencies updates will be applied.

I hope everyone can enjoy the Christmas days and have a good start into the new year 2025!

Best regards

Andi

---

## 17 September 2024

Photobooth v4.5.1 has been released.

The release keeps Photobooth v4 compatible with latest Photobooth installer and allows automated installation tests via GitHub actions.

Besides that only dependencies have been updated to latest version.

The changed Onoff library should be able to handle the changed GPIO sysfs on latest PiOS kernel.

We're still working on rewriting the Photobooth source for the upcoming v5 release - there's still some work left before the new version can be released.

The current development version runs nicely and stable for most user! We are always happy about feedback and helping hands!

New feature have been added already and the UI got an overhaul in a lot of places.

Like always: The full Changelog can be found [here](changelog.md).

If you're running latest development version already: there's no need to install Photobooth v4.5!

Your Photobooth-Team

---

## 09 January 2024

It's been a while, but here's some news outside of our Community on Telegram.

Actually the source code of Photobooth is rewritten in almost all sections of Photobooth and there's still some work left before Photobooth v5 can be released.

Photobooth v4.4.0 was released! This release is meant as bugfix-release to fix some known bugs, retain Windows compatibility and to keep compatibility with the changed install steps on latest development version.
A few new features have made it inside this release, but more to come with the upcoming Photobooth v5!

And don't worry! The current development version runs nicely and stable for most user! We are always happy about feedback and helping hands!

Like always: The full Changelog can be found [here](changelog.md).

Your Photobooth-Team

---

## 24 December 2022

Hey everyone!

Photobooth again was improved a lot this year and a lot of user wishes have been added to the project.

Thanks to everyone for being part of this community, your feedback and your help to make Photobooth such a great OpenSource Project!

We hope you have a safe and relaxing christmas time!

Your Photobooth-Team

---

## 06 December 2022

Photobooth v4.3.1 released!

Build dependencies have been updated and the process of taking an image was improved to optimize the timings between the single actions.
The visible countdown now is independent of the time we need to take an image, the defined offset will be respected now.
Also we now don't wait for the cheese message to end, the picture will be taken without waiting for it.
A small bug was fixed, where the shutter animation was started twice if an cheese image is used.

Like always: The full Changelog can be found [here](changelog.md).

Enjoy Photobooth v4.3.1!

---

## 28 November 2022

Photobooth v4.3.0 released!

Some minor bugs have been fixed, build dependencies have been updated, new Features have been added.

Like always: The full Changelog can be found [here](changelog.md).

Enjoy Photobooth v4.3.0!

---

## 16 October 2022

Photobooth v4.2.0 released today!

Some minor bugs have been fixed, PHPMailer and build dependencies have been updated.

The full Changelog can be found [here](changelog.md).

Enjoy Photobooth v4.2.0!

---

## 30 September 2022

We're proud to release Photobooth v4.1.0!

Some bugs have been fixed, some new features have made it's way into the new version and some code have been cleaned.

Logging is added to save and reset actions via Adminpanel for easier debugging.

The full Changelog can be found [here](changelog.md).

Enjoy Photobooth v4.1.0!

---

## 10 September 2022

We're proud to release Photobooth v4.0.0 with the code switch to PhotoboothProject which contains a lot of Bugfixes and user-wishes could be integrated.

Photobooth v4.0.0 comes in a new _**modern squared**_ look!
