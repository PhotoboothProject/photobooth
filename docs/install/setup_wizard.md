# Photobooth Setup Wizard

To make the installation and optional feature setup as simple as possible, we have created the "Photobooth Setup Wizard" for you. It can setup your Raspberry Pi, Computer or Laptop as a full blown Photobooth.

This means:

- Photobooth and all needed packages and dependencies get installed and the automatic camera mount is disabled on installation.
- Optional permissions can be set/unset
- Shortcuts and autostart in kiosk mode can be setup/removed
- ...

## Running the Photobooth Setup Wizard

Download latest Setup Wizard and execute it:
```bash
wget -O install-photobooth.sh https://raw.githubusercontent.com/PhotoboothProject/photobooth/dev/install-photobooth.sh
sudo bash install-photobooth.sh
```

On Photobooth installation by default Apache is used for an easy and no-hassle setup.

- Adjust your installation setup if needed: `1 Installation configuration`
- To install a specific release or pre-release (see [GitHub Releases](https://github.com/PhotoboothProject/photobooth/releases)), select `2 Select Release / Tag` in `Installation configuration` (choose from the latest GitHub releases or `Custom` for manual entry), or pass `--tag=<tag>` on the command line (overrides `--branch`).
- To install into a separate subfolder (e.g., `/var/www/html/photobooth-test`) without touching an existing `/var/www/html/photobooth` installation, pass `--subfolder=<name>`:
  ```bash
  sudo bash install-photobooth.sh --subfolder=photobooth-test
  ```
- For an unattended release installation into a subfolder:
  ```bash
  sudo bash install-photobooth.sh --silent --username="$USER" --tag=<tag> --subfolder=photobooth-test
  ```
- To get to know all options you can simply run `sudo bash install-photobooth.sh --help`.

Before updating Photobooth, the wizard checks the installed go2rtc version and warns if it can leave the camera locked. In interactive mode, you can switch to a fixed version before the update continues.
