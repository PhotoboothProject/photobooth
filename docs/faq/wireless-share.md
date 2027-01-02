# AirDrop & Quick Share (Wireless Share)

Photobooth sends photos offline to Android phones (Quick Share) and iPhones or iPads (AirDrop) through a local HTTP daemon.

## Architecture

- Photobooth frontend and admin configure settings under **Admin Panel -> AirDrop & Quick Share**, render Share buttons on the result screen and PhotoSwipe gallery, and show optional setup videos.
- `api/wirelessShare.php` enforces CSRF on `POST` requests, checks admin toggles (`enabled`, plus `quickshare_enabled`/`airdrop_enabled` for their respective actions), releases the PHP session lock before blocking radio calls, and proxies requests via `allow_url_fopen` to a loopback-only `daemon_url` (`127.0.0.1`, `::1`, or `localhost`, default `http://127.0.0.1:8788`).
- `photobooth-wireless-share-daemon` runs as a separate service (GPLv3 because of `open-quickshare`). It exposes `rqs_lib` for Quick Share and the optional `owly` CLI for AirDrop over localhost HTTP.

## Hardware prerequisites

- **Android Quick Share:** Bluetooth Low Energy (BLE) and a Wi-Fi adapter (or a shared local Wi-Fi network for mDNS).
- **Apple AirDrop (`owly`):** A dedicated second USB Wi-Fi dongle with active monitor/AWDL injection alongside your primary `wlan0` connection (for example Realtek RTL8812BU or RTL8822BU adapters such as the TP-Link Archer T3U Nano), plus BLE for AirDrop wake-up.

## Companion daemon setup

You can install it via the optional **Wireless Share Setup** menu in `install-photobooth.sh` (choose Android Quick Share, iOS AirDrop, or both; requires Debian/Ubuntu `apt` and a non-root user, installs build tools, Rust via `rustup`, enables `bluetooth.service` if present, installs `owly` via `.deb` on `amd64` or source build on `arm64`, and builds the companion daemon), or manually on your Raspberry Pi or Linux host from [photobooth-wireless-share-daemon](https://github.com/thetechnikfreak/photobooth-wireless-share-daemon):

```bash
sudo apt-get update && sudo apt-get install -y git curl build-essential protobuf-compiler libdbus-1-dev pkg-config
# Install Rust >= 1.85 (or >= 1.88 if building owly for AirDrop) via rustup if missing
git clone https://github.com/thetechnikfreak/photobooth-wireless-share-daemon.git
cd photobooth-wireless-share-daemon
bash scripts/install.sh --systemd
curl -s http://127.0.0.1:8788/api/health
```

## Enable in Photobooth

1. Open [http://localhost/admin](http://localhost/admin).
2. Expand **AirDrop & Quick Share** (below **QR Code**).
3. Enable **Enable wireless photo sharing** and set your **Broadcast device name**.
4. Enable Android Quick Share, iPhone AirDrop, or both. When only one is active, the modal skips platform selection.
5. Optionally adjust `ble_compress` (`off` keeps original quality, `on_demand` retries compressed up to 950 KB over BLE if Wi-Fi upgrade fails, `always` compresses before sending), video paths (`quickshare_video`, `airdrop_video`), and guest texts, then save.

## Troubleshooting

- **"Wireless share service is not running."** Check `sudo systemctl status photobooth-share.service` and confirm it listens on `127.0.0.1:8788`.
- **AirDrop Polkit error over SSH or `systemd` (`io.github.t4t5.Owly.acquire`):** Install `/etc/polkit-1/rules.d/50-owly-photobooth.rules` allowing `action.id.indexOf("io.github.t4t5.Owly.") === 0` for your daemon user (`scripts/install.sh` and `install-photobooth.sh` create this automatically on Debian 12+/Ubuntu; Debian 11 uses `.pkla` and requires manual polkit configuration).
- **AirDrop without BLE hardware:** Uncheck **Prefer Bluetooth LE (Quick Share & AirDrop)** in Admin settings so `owly` runs with `--no-ble`. Guests on iPhone may need to keep AirDrop open on **Everyone for 10 Minutes** and tap **Rescan** manually.
- **Guide video does not play:** Encode `.mp4` files as H.264 (`yuv420p`) and verify the relative path under one of the scanned folders (`private/videos/wireless-share/`, `private/videos/`, `private/`, or `resources/videos/`).
- **BLE cache permissions across users:** Photobooth creates `var/run/photobooth-ws-cache` with mode `0750` and cached files with `0640`. Run the companion daemon as the same user or in the web server's group so it can read cached BLE files.
