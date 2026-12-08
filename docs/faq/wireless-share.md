# AirDrop & Quick Share (Wireless Share)

Photobooth supports direct offline photo transfers to **Android (Quick Share)** and **iPhone / iPad (AirDrop)** via a local companion HTTP daemon.

## Architecture

- **Photobooth Frontend & Admin:** Configures settings under **Admin Panel -> AirDrop & Quick Share**, renders Share buttons on the Result screen and PhotoSwipe gallery, and displays optional setup guide videos.
- **PHP Proxy (`api/wirelessShare.php`):** Enforces CSRF and Admin toggles (`enabled`, `quickshare_enabled`, `airdrop_enabled`), releases the PHP session lock before blocking radio calls, and proxies requests to the configured `daemon_url` (default: `http://127.0.0.1:8788`).
- **Companion Daemon (`photobooth-wireless-share-daemon`):** Runs as a separate service (GPLv3 due to `open-quickshare`) exposing `rqs_lib` (Quick Share) and the optional `owly` CLI (AirDrop) over localhost HTTP.

## Hardware Prerequisites

1. **Android Quick Share:** Bluetooth Low Energy (BLE) + Wi-Fi adapter (or shared local Wi-Fi network for mDNS).
2. **Apple AirDrop (`owly`):** Dedicated secondary USB Wi-Fi dongle supporting active monitor/AWDL injection alongside your primary `wlan0` network connection (for example, Realtek RTL8812BU / RTL8822BU adapters such as TP-Link Archer T3U Nano), plus BLE for AirDrop wake-up.

## Companion Daemon Setup

Install and start the companion daemon separately on your Raspberry Pi or Linux host from the [photobooth-wireless-share-daemon](https://github.com/PhotoboothProject/photobooth-wireless-share-daemon) repository (or your local daemon checkout):

```bash
bash scripts/install.sh --systemd
curl -s http://127.0.0.1:8788/api/health
```

## Enabling in Photobooth

1. Open [http://localhost/admin](http://localhost/admin).
2. Expand **AirDrop & Quick Share** (below **QR Code**).
3. Enable **Enable wireless photo sharing** and set your **Broadcast device name**.
4. Choose whether to enable Android Quick Share, iPhone AirDrop, or both (when only one is enabled, the modal skips platform selection automatically).
5. Optionally adjust video paths (`quickshare_video`, `airdrop_video`) and guest-facing texts, then click **Save**.

## Troubleshooting

- **"Wireless share service is not running":** Verify the systemd service is active (`sudo systemctl status photobooth-share.service`) and listening on `127.0.0.1:8788`.
- **AirDrop Polkit error over SSH / `systemd` (`io.github.t4t5.Owly.acquire`):** Install `/etc/polkit-1/rules.d/50-owly-photobooth.rules` allowing `action.id.indexOf("io.github.t4t5.Owly.") === 0` for your daemon user (`scripts/install.sh` creates this automatically).
- **AirDrop without BLE hardware:** Uncheck **Prefer Bluetooth LE (Quick Share & AirDrop)** in Admin settings so `owly` runs with `--no-ble` (note: guests with iPhones in Samsung/manual discovery mode may need to trigger visibility/Rescan manually).
- **Guide video does not play:** Ensure your `.mp4` files use H.264 (`yuv420p`) encoding and check the relative path under `private/videos/wireless-share/`.
