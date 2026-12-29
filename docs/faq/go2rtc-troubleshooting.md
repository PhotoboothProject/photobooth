# go2rtc Troubleshooting

## Initial notes

- make sure your camera is supported by one of the following libraries:
  - `gphoto2`
  - `rpicam-apps`
  - `fswebcam`

- make sure your camera is working on Photobooth **without** setting up go2rtc for preview
  - **if not tested:** uninstall go2rtc while running the [Photobooth Setup Wizard](https://photoboothproject.github.io/install/setup_wizard) again (4  go2rtc --> 6 Uninstall go2rtc and the related services).

- make sure you can access [http://localhost:1984/api/stream.mjpeg?src=photobooth](http://localhost:1984/api/stream.mjpeg?src=photobooth) and having the stream available.

If your camera is supported in general but not having a preview available please check go2rtc for errors.

Access go2rtc via [http://localhost:1984](http://localhost:1984) and, maybe, adjust the config if needed.

---

## About the `capture` wrapper used to capture images

`capture` is simply a wrapper and accepts exactly the same parameters as `gphoto2` / `rpicam-apps` / `fswebcam`. The only difference is that the wrapper does the following:

**1 Stops Go2rtc**

**2 executes `gphoto2` / `rpicam-still` / `fswebcam` with the corresponding parameters.**

If only `%s` is passed, it uses by default the following arguments:

- on `gphoto2`: `--set-config output=Off --capture-image-and-download --filename=%s`
- on `rpicam-still`: `-n -q 100 -o %s`
- on `fswebcam`: `--no-banner -d /dev/video0 -r 1280x720 %s`

**Note:** `%s` gets replaced by Photobooth with the corresponding path and filename.

Run `capture --help` inside your terminal to get information about the usage of the `capture` wrapper.

**3 Restarts go2rtc**

That means: anything that works with the command `gphoto2` / `rpicam-still` / `fswebcam` will also work with capture, and the word can simply be replaced.

What’s not covered there is a timing issue related to previewing via go2rtc.

### When to configure preview start and stop commands

If you use `capture %s` for photos, you can leave both preview command fields empty. The wrapper stops go2rtc during capture and starts it again afterward.

If you want **Stop** in the Live Preview test to stop the go2rtc stream, set both fields under **Commands** in the Expert admin view.

| Field | Command |
| --- | --- |
| Command to generate a live preview | `sudo -n systemctl start go2rtc.service` |
| Command to kill live preview | `sudo -n systemctl stop go2rtc.service` |

With only the stop command set, **Start** cannot bring go2rtc back up. Stopping the service also disconnects other devices watching its streams. These commands apply when go2rtc runs on the same machine as Photobooth. The Setup Wizard grants the web server user permission to run both commands when it installs go2rtc.

---

## Problem Solving: go2rtc Preview via gphoto2

### Error: could not claim the USB Device

Another process is using the camera. That's what the log says. Therefore, it can't record.

If you're using `gphoto2` this issue is generally addressed inside the troubleshooting for gphoto2, but could also happen because of timing problems.

The preview is created using gphoto2 and streamed by go2rtc. In some rare cases, the preview may not be fully stopped when the capture is triggered. Usually, it's just milliseconds that cause problems. Continue reading on [Delay capture](#delay-capture) to know how to fix possible timing issues.

### Error: Device is busy

If the preview is running, the camera may be busy when trying to capture an image. This can lead to errors like "Device is busy" or "Could not claim the USB device". There is a bug in upstream go2rtc starting with version 1.9.9 ([AlexxIT/go2rtc#2910](https://github.com/AlexxIT/go2rtc/issues/2910)) where active `exec:` streams are not gracefully stopped with `#killsignal` on shutdown, which can keep the camera locked.

The health check on Photobooth’s welcome page shows the installed go2rtc version when it can read it. You can also check it from the terminal:

```bash
go2rtc -version
```

(Alternatively open [http://localhost:1984/api](http://localhost:1984/api) and check the `version` field.)

If you are running upstream `1.9.9` or newer (without the `-photobooth` suffix), switch to `1.11.2-photobooth` (fork build [`reloxx13/go2rtc v1.11.2-photobooth`](https://github.com/reloxx13/go2rtc/releases/tag/v1.11.2-photobooth), includes [AlexxIT/go2rtc#2911](https://github.com/AlexxIT/go2rtc/pull/2911), [#2912](https://github.com/AlexxIT/go2rtc/pull/2912), [#2810](https://github.com/AlexxIT/go2rtc/pull/2810), [#2917](https://github.com/AlexxIT/go2rtc/pull/2917), [#2926](https://github.com/AlexxIT/go2rtc/pull/2926), [#2928](https://github.com/AlexxIT/go2rtc/pull/2928), [#2594](https://github.com/AlexxIT/go2rtc/pull/2594), [#2884](https://github.com/AlexxIT/go2rtc/pull/2884), [#2769](https://github.com/AlexxIT/go2rtc/pull/2769), and [#2771](https://github.com/AlexxIT/go2rtc/pull/2771)) or downgrade to upstream version `1.9.8` as a workaround:

```text
sudo bash install-photobooth.sh
choose 4 go2rtc
choose 5 update or downgrade go2rtc only
choose 1.11.2-photobooth (or 1.9.8)
```

#### Delay capture

We can use a tiny pause between stopping the preview and starting the capture to work around this:
```bash
sudo wget -O /usr/local/bin/capture https://raw.githubusercontent.com/PhotoboothProject/photobooth/refs/heads/dev/scripts/capture-gphoto2
sudo chmod +x /usr/local/bin/capture
```
The wrapper waits half a second after stopping the preview, then gives `gphoto2` up to 10 seconds to finish. It restarts go2rtc even if the capture times out.

Now try again!

Didn’t work? Then continue...

#### Force the camera to exit Live View

It may be necessary to manually take the camera out of Live View mode. Adjust the capture command (this doesn't work with all cameras!):
```bash
capture --set-config movie=0 --trigger-capture --wait-event-and-download=FILEADDED --filename=%s
```
Now try again!

Didn’t work? Then continue...

#### More alternative capture commands

```bash
capture --trigger-capture --wait-event-and-download=FILEADDED --filename=%s
```
Or:
```bash
capture --wait-event=300ms --capture-image-and-download --filename=%s
```
For some cameras, this can also noticeably speed up the capture process.

Now try again!

Didn’t work? Then continue...

#### Set the default go2rtc config correctly

Open [http://localhost/admin/captureconfig.php](http://localhost/admin/captureconfig.php) (or [http://localhost/photobooth/admin/captureconfig.php](http://localhost/photobooth/admin/captureconfig.php)) to apply the default suggested configuration automatically.

Then try again.

#### Capture frame directly from preview

Another alternative, without starting or stopping the preview, is to pull a frame directly from go2rtc.

Open [http://localhost/admin/wgetcaptureconfig.php](http://localhost/admin/wgetcaptureconfig.php) (or [http://localhost/photobooth/admin/wgetcaptureconfig.php](http://localhost/photobooth/admin/wgetcaptureconfig.php)) to apply the adjusted configuration.

Then try again.

---

## Adjusting the go2rtc configuration

It might be needed to update the go2rtc configuration for personal needs or because of camera specific needed changes.

To allow adjustments of the config via web interface adjust the permissions:

```bash
sudo chmod 755 /etc/go2rtc.yaml
```

Access go2rtc via [http://localhost:1984](http://localhost:1984).


**Alternative:**

Open the corresponding configuration file with root privileges:

```bash
sudo nano /etc/go2rtc.yaml
```

Make your changes and save them, after that restart go2rtc to apply:

```bash
sudo systemctl stop go2rtc
sudo systemctl start go2rtc
```

The full configuration documentation can be found [here](https://github.com/AlexxIT/go2rtc?tab=readme-ov-file#configuration) inside the go2rtc GitHub repository.

### Faster preview-to-photo switch (`gphoto2` with `1.11.2-photobooth`)

On Linux, `1.11.2-photobooth` skips the remaining `#killtimeout` wait after `gphoto2` exits when no live process-group descendants remain (while still sending a final group `SIGKILL` before reaping). With a direct `exec:gphoto2` command, `#killtimeout=500ms` already exits quickly and keeps a `SIGKILL` fallback if `gphoto2` hangs.

```yaml
streams:
  photobooth: exec:gphoto2 --capture-movie --stdout#killsignal=2#killtimeout=500ms
```

If you wrap `gphoto2` in a shell script or want `systemd` alone to handle hangs, you can set `#killtimeout=-1` and lower `TimeoutStopSec` in `/etc/systemd/system/go2rtc.service` (for example from `5s` to `2s`), then reload and restart:

```bash
sudo systemctl daemon-reload
sudo systemctl restart go2rtc.service
```

Remove `log: exec: trace` after troubleshooting to avoid unnecessary journal writes on Raspberry Pi SD cards.

On a Raspberry Pi 3B with a Canon EOS 650D, switching to an unpacked `1.11.2-photobooth` binary reduced `go2rtc` startup until `/api` responds from ~1.15 s (UPX) to ~179 ms, and stopping `go2rtc.service` without waiting out the grace timer dropped to ~58-118 ms.

---

## Camera specific notes

While setting up go2rtc using the Photobooth Setup Wizard we're creating a default configuration which covers a wide range of devices. It might be, that your camera does not work out of the box with the default configuration and requires some extra work to be used on Photobooth. You're always welcome to contribute camera specific notes not listed below.

Dont forget to restart go2rtc after changing the configuration!

```bash
sudo systemctl stop go2rtc
sudo systemctl start go2rtc
```

### Raspberry Pi Camera Modules

- Default preview width and height match the Pi Camera v3. You might need to adjust the width and height inside the go2rtc configuration to matching values for your camera module.

### Canon EOS 500D

- Camera Mode must be set to **P**

If still having trouble accessing the preview please adjust the go2rtc configuration:

```
streams:
  photobooth:
    - "exec:gphoto2 --capture-movie --stdout#input=mjpeg#video=h264#encoder=h264_v4l2m2m#fps=25#bitrate=2M"

log:
  exec: trace
```

### Canon EOS EOS40D

```
streams:
photobooth:
- "exec:gphoto2 --capture-movie --stdout#input=mjpeg#fps=8#scale=640:480#pause-on-snapshot=true"

log:
exec: trace
```
