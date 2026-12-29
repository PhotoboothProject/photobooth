# Upload photos with FTP or SFTP

Photobooth shows the local result as soon as it is ready and uploads the photo and thumbnail in the background. The kiosk checks the queue when it opens, after a capture, and every 30 seconds while it stays open. The FTP or SFTP server can be on the same local network as Photobooth.

## Connect to the server

1. Switch the Admin Panel to Advanced View and open **FTP Server**.
2. Enable remote storage. Choose FTP or SFTP in `type` and enter the server's host name or IP address in `host`, for example `ftp.example.com`. Enter the host without a protocol or path.
3. Set `port` to the port your server uses. The usual ports are 21 for FTP and 22 for SFTP. Enter the server account's `username` and `password`. For SFTP, you can instead set `private_key` to an SSH private key file stored **outside the webroot** (for example `/etc/photobooth/id_ed25519` with `chmod 600`, readable only by the web server user such as `www-data`) and optionally `passphrase` if the key is encrypted. Do not place SSH keys inside `private/`, because that directory is served publicly over HTTP. When `private_key` is set, password authentication is not used as a fallback.
4. Set `path` relative to the server root (`/`). On chrooted FTP/SFTP accounts this is the account root; on non-chrooted SFTP accounts use the full path (for example `/home/user/photobooth/%title%`). The default is `photobooth/%title%`. For a separate folder per event, keep `%title%` in the path and fill in `title`. The event name appears in the gallery, and Photobooth uses its slug in the path. For example, `My Event` becomes `my-event`.
   - Security note: SFTP host-key fingerprint pinning is not yet configurable, and plain FTP sends credentials and photos unencrypted. Use SFTP over untrusted networks.
5. Click **Test connection**, then save the settings. The test uses the values currently in the form and shows the destination folder and an example QR link. Write access is checked during an upload. Take a test photo to confirm that the server receives both the photo and thumbnail.

Photobooth creates missing folders and writes photos to `<path>/images` and thumbnails to `<path>/thumbs`. If **Keep original images in tmp folder** is enabled, it also uploads the original files from `data/tmp/` to `<path>/originals`, including each shot in a collage. The gallery and photo QR codes use the processed images. Video outputs and chroma captures hidden by `keying.show_all` stay on Photobooth.

AI results use the same queue and QR upload status. This includes the finished AI photo or collage and its thumbnail, plus the unprocessed AI photo or individual AI collage shots if original retention is enabled.

## Let guests download their photos

Set `url` to the web address that serves the destination folder, for example `https://example.com/photobooth/%title%`. This is the address guests open in their browsers. A local address works if their phones can reach it. Leave `url` empty to use the standard Photobooth QR setting.

In Expert View, set `qr_link` to choose what the QR opens. Photobooth appends it to `url` and replaces `%file%` with the filename.

| `qr_link` | Opens |
| --- | --- |
| `/images/%file%` (default) | The image file directly |
| `/?photo=%file%` | The photo in the bundled gallery's viewer |
| Empty | The gallery without a photo selected |

For `My Event` and `photo.jpg`, the default remote QR opens `https://example.com/photobooth/my-event/images/photo.jpg`. If the result QR is visible, an icon shows whether the queued upload is pending, complete, or failed. Guests can scan while it is pending and reload once the file is available. With `/?photo=%file%`, the bundled gallery sends `Cache-Control: no-store` while the requested photo is missing. Video, GIF, video-collage and video-frame QR codes use `qr[url]`.

### Set up the online gallery

Enable `create_webpage` to upload the gallery. The remote web server needs PHP to run it. The default `template_location` is `resources/template/index.php`. For a custom gallery, point it to your PHP template. To override the generated gallery settings, use `template_config_location` with a PHP file that returns an array. The default is `private/template/config.inc.php`.

Photobooth leaves an existing gallery in place when its remote `index.php` and `config.inc.php` are present. If it was installed with an older template, update the remote `index.php` before using `/?photo=%file%`.

## Check or retry uploads

Open **Admin → Debug → Remote storage queue** to see jobs, attempts, errors, and the next connection attempt. Detailed transfer errors also appear in **Remote storage log**.

- **Retry all** resumes pending work and requeues failed jobs for the active destination. It is disabled when there are no pending or failed jobs that can run.
- **Start FTP upload** in the Admin menu (after login) compares local `images/`, `thumbs/`, and (when original retention is enabled) raw `tmp/` originals against the active remote folder and queues only missing files, including previously uploaded files removed on the server. Rendered framed collages in `tmp/` and orphaned originals without a matching gallery image and thumbnail are skipped.
- The retry icon reruns just that row, including a completed job that is still listed. The status shows `retry` immediately and then updates from the queue. Retrying a completed photo upload writes the photo and thumbnail again. Retrying an original uploads just the original.
- After a connection failure, Photobooth waits 30 seconds before trying again. The delay doubles after each connection failure up to `retry_max_delay_minutes`, which defaults to 15 and accepts 1 to 60. Kiosk tabs and new captures share the delay for that destination. A successful remote operation resets it.
- `timeout` sets the FTP/SFTP connection and upload timeout in seconds (default 30, range 5 to 60). Increase it if uploads fail with timeout errors against slow or sleeping NAS drives.
- `retry_automatic` is on by default. Turn it off to hold the queue after a connection failure until a manual retry. File errors have up to three attempts. Connection failures preserve those attempts.

If a job is blocked after a destination change, restore the original protocol, host, port, username and path to run it. Photobooth remembers the original destination after a finished upload leaves the table so it can still route a later remote deletion there.

## Delete photos or reset the queue

Deleting a photo or collage locally cancels its pending uploads. With `delete` enabled, Photobooth queues removal of the copies that may already be on the server.

Resetting media in the admin panel clears the local captures, queue and retry state. Existing remote files stay in place. A transfer already in progress can finish after the reset. It won't reappear in the queue.

## Upgrade an existing setup

Photobooth migrates the old FTP/SFTP settings when it loads the configuration. Any new settings you already entered take precedence.

| Old setting | New setting |
| --- | --- |
| `baseURL` | `host` |
| `baseFolder` + `folder` + title folder | `path`, for example `<baseFolder>/<folder>/%title%` |
| `website` + `urlTemplate` | `url`, for example `<website>/<folder>/%title%` |
| `useForQr` disabled | Empty `url` so QR codes keep using the standard Photobooth target |
| `useForQr` enabled with `qr.append_filename` disabled | Empty `qr_link` so QR codes keep opening the gallery |

After upgrading, check the destination and example QR link in **Test connection** and confirm the result with a fresh photo.
