#!/bin/bash

export LC_ALL=C
export LANG=C

# Initial Variables
LOGFILE="/var/log/photobooth_install.log"
SILENT=false
UPDATE=false
SKIP_AUTO_UPDATE=false
SKIP_WEBSERVER=false
SKIP_PHP=false
SKIP_NODE=false
SKIP_PYTHON=false
PHOTOBOOTH_FOUND=false
INSTALLFOLDERPATH=""
PHOTOBOOTH_SUBFOLDER=""
CUSTOM_SUBFOLDER=""

# Webbrowser
WEBBROWSER="unknown"

# GitHub
GIT_INSTALLED=false
BRANCH="dev"
RELEASE_TAG=""
REMOTE_BRANCH_API="https://api.github.com/repos/PhotoboothProject/photobooth/branches"
REMOTE_RELEASES_API="https://api.github.com/repos/PhotoboothProject/photobooth/releases?per_page=20"
REMOTE_BRANCH_SHA=""

# OS environment
FORCE_RASPBERRY_PI=false
RUNNING_ON_PI=false
HAS_SYSTEMD=$([[ -x "$(command -v systemctl)" && "$(ps -p 1 -o comm=)" == "systemd" ]] && echo true || echo false)
LOCAL_ARCH=$(uname -m)
OS_CODENAME="unknown"

# PHP
PHP_VERSION="8.4"
DEBIAN=(
    "bullseye"
    "bookworm"
    "trixie"
)

# Node.js
NODEJS_MAJOR="24"
NODEJS_MINOR="0"

# Packages
COMMON_PACKAGES=(
    "gphoto2"
    "libimage-exiftool-perl"
    "nodejs"
    "python3"
    "rsync"
    "udisks2"
)

function refresh_php_packages() {
    APACHE_PACKAGES=(
        "apache2"
        "libapache2-mod-php${PHP_VERSION}"
    )

    PHP_PACKAGES=(
        "php${PHP_VERSION}"
        "php${PHP_VERSION}-cli"
        "php${PHP_VERSION}-curl"
        "php${PHP_VERSION}-gd"
        "php${PHP_VERSION}-xml"
        "php${PHP_VERSION}-zip"
        "php${PHP_VERSION}-mbstring"
    )

    REMBG_PACKAGES=(
        "python3"
        "python3-pip"
        "python3-venv"
        "php${PHP_VERSION}-curl"
    )
}

EXTRA_PACKAGES=(
    "git"
    "jq"
    "curl"
    "gcc"
    "g++"
    "make"
    "lsb-release"
    "ca-certificates"
)

# go2rtc
# Skip upstream 1.9.9+: exec handler rewrite breaks gphoto2 camera release (Device is busy, AlexxIT/go2rtc#2910)
DEFAULT_GO2RTC_VERSION="1.11.4-photobooth"
GO2RTC_VERSIONS=("1.11.4-photobooth" "1.9.8" "1.9.7" "1.9.6" "1.9.4" "1.9.2")
GO2RTC_UPDATE_ONLY=false
GO2RTC_EXTRA_PACKAGES=(
    "ffmpeg"
    "fswebcam"
)

# gphoto2 webcam
GPHOTO2_WEBCAM_EXTRA_PACKAGES=(
    "ffmpeg"
    "v4l2loopback-dkms"
    "v4l-utils"
    "python3"
    "python3-gphoto2"
    "python3-psutil"
    "python3-zmq"
)

# rembg
refresh_php_packages

REMBG_PIP_PACKAGES=(
    "rembg[cpu,cli]"
    "pillow"
    "filetype"
    "watchdog"
    "aiohttp"
)

# Logging and helpers

function log() {
    echo "$(date '+%Y-%m-%d %H:%M:%S') - $*" >>"$LOGFILE"
}

function log_command_output() {
    local label="$1"
    local output="$2"
    local line=""
    [[ -n "$output" ]] || return 0
    log "${label}:"
    while IFS= read -r line; do
        log "  $line"
    done <<<"$output"
}

function confirm() {
    local title=$1
    local message=$2
    local height=${3:-10}
    local width=${4:-60}
    echo "$(date '+%Y-%m-%d %H:%M:%S') - $1: $2" >>"$LOGFILE"
    if [ "$SILENT" = true ]; then
        echo "$title: $message"
        sleep 2
    else
        whiptail --title "$title" --msgbox "$message" "$height" "$width"
    fi
}

function info() {
    local title=$1
    local message=$2
    local rendered_message="${message//\\n/$'\n'}"
    echo "$(date '+%Y-%m-%d %H:%M:%S') - $1: $2" >>"$LOGFILE"
    if [ "$SILENT" = true ]; then
        printf '%s: %s\n' "$title" "$rendered_message"
    elif ! { printf '%s: %s\n' "$title" "$rendered_message" > /dev/tty; } 2>/dev/null; then
        printf '%s: %s\n' "$title" "$rendered_message"
    fi
    sleep 1
}

function warn() {
    local title="Warning"
    local message=$1
    local height=${2:-10}
    local width=${3:-60}
    info "$title" "$message" "$height" "$width"
}

function error() {
    local title="Error"
    local message=$1
    local height=${2:-10}
    local width=${3:-60}
    info "$title" "$message" "$height" "$width"
}

function print_logo() {
    local logo="
               %@@@@.
              @@   @@*
           @@@@@@@@@@@@@@@@@@@@@@
          @@%%%%%%%%%%%%%%%%%%%%%@
          @@       @@@@@@       @@
          @@    @@        @@    @@
          @@  @@            @@  @@
          @@  @@            @@  @@
          @@    @@        @@    @@
          @@       @@@@@@       @@
          @@%%%%%%%%%%%%%%%%%%%%%@

            P H O T O B O O T H

          @@%%%%%%%%%%%%%%%%%%%%%@
"

    if [ "$SILENT" = true ] || ! { printf '%s\n' "$logo" > /dev/tty; } 2>/dev/null; then
        echo "$logo"
    fi
    sleep 2
}

function show_help() {
    echo "Photobooth Setup Wizard"
    echo ""
    echo "Adjust your setup for Photobooth. Available options:"
    echo ""
    echo "  --branch=<branch>           Specify the Git branch to use for installation or updates."
    echo "  --tag=<tag>                 Specify a Git release/tag to install or update to (overrides --branch)."
    echo "  --php=<version>             Set the PHP version for the setup (e.g., --php=8.3)."
    echo "  --silent                    Run the Photobooth Setup Wizard in silent mode"
    echo "                              for automated installation or updates."
    echo "  --username=\"<username>\"     Required if --silent is used."
    echo "                              Provide a username for installation or updates."
    echo "  --subfolder=<name>          Install or update in /var/www/html/<name> instead of the default path."
    echo "  --raspberry                 Skip automatic Raspberry Pi detection and enable Raspberry Pi specific configuration."
    echo "  --wayland                   Skip automatic Wayland detection and enable Wayland configuration."
    echo "  --update                    Requires --silent to update Photobooth if installed already."
    echo "  --skip-webserver            Skip web server setup"
    echo "                              (if already configured or e.g. Nginx is used as Webserver)."
    echo "  --skip-php                  Skip PHP installation"
    echo "                              (if already configured for used Webserver)."
    echo "  --skip-node                 Skip Node.js and npm installation"
    echo "                              (if already installed as required)."
    echo "  --skip-python               Skip python3 installation"
    echo "                              (if already installed as required)."
    echo "  --skip-auto-update          Skip automatic updates for Photobooth Setup Wizard."
    echo ""
    echo "Examples:"
    echo "  $0 --silent --branch=dev --php=8.3 --username=\"photobooth\" --update"
    echo "  $0 --branch=stable4 --skip-webserver"
    echo "  $0 --tag=<tag> --skip-webserver"
    echo ""
    echo "For more information, refer to the documentation at"
    echo "https://photoboothproject.github.io"
    exit 0
}

function photobooth_installed() {
    local search_paths=("/var/www/html/photobooth" "/var/www/html")
    if [[ -n "$CUSTOM_SUBFOLDER" ]]; then
        if [[ -L "/var/www/html/${CUSTOM_SUBFOLDER}" ]]; then
            error "Target subfolder '/var/www/html/${CUSTOM_SUBFOLDER}' is a symlink; refusing to modify it."
            return 1
        fi
        search_paths=("/var/www/html/${CUSTOM_SUBFOLDER}")
    fi

    for full_path in "${search_paths[@]}"; do
        if [[ -d "$full_path" && -f "$full_path/lib/configsetup.inc.php" ]]; then
            PHOTOBOOTH_FOUND=true
            INSTALLFOLDERPATH="$full_path"
            PHOTOBOOTH_SUBFOLDER="${INSTALLFOLDERPATH#/var/www/html}"
            return 0
        fi
    done

    return 1
}

function check_installfolderpath() {
    if [[ -z "$INSTALLFOLDERPATH" ]]; then
        if ! photobooth_installed; then
            error "INSTALLFOLDERPATH is not defined or empty!"
            return 1
        fi
    fi

    return 0
}

function is_wayland_env() {
    if [ "${WAYLAND_ENV:-}" = "true" ]; then
        return 0
    fi

    local conf="/etc/lightdm/lightdm.conf"

    if [ -f "$conf" ]; then
        session=$(grep -E "^user-session=" "$conf" | cut -d= -f2)

        case "$session" in
            rpd-labwc|LXDE-pi-labwc|rpd-wayfire|LXDE-pi-wayfire)
                return 0
                ;;
        esac
    fi

    # Fallback: check if wayfire or labwc is running
    if pgrep wayfire >/dev/null || pgrep labwc >/dev/null; then
        return 0
    else
        return 1
    fi
}

function install_system_icon() {
    local icon_root="/usr/share/icons/hicolor"
    local icon_dir="$icon_root/scalable/apps"
    local icon_file="$icon_dir/photobooth.svg"
    local icon_url="https://github.com/PhotoboothProject/photobooth/raw/refs/heads/dev/resources/img/favicon.svg"
    local local_file=""

    if [[ ! -s "$icon_file" ]] && check_installfolderpath; then
        local_file="$INSTALLFOLDERPATH/resources/img/favicon.svg"
        if [[ ! -s "$local_file" && -s "$INSTALLFOLDERPATH/resources/img/favicon-96x96.png" ]]; then
            local_file="$INSTALLFOLDERPATH/resources/img/favicon-96x96.png"
            icon_dir="$icon_root/96x96/apps"
            icon_file="$icon_dir/photobooth.png"
        fi
    fi

    if [[ -s "$icon_file" ]]; then
        info "System Icon" "Photobooth icon exists already."
        return 0
    fi

    mkdir -p "$icon_dir" || return 1

    # Prefer local file over download
    if [[ -s "$local_file" ]]; then
        cp "$local_file" "$icon_file" || return 1
        info "System Icon" "Copied Photobooth icon."
    elif command -v wget >/dev/null 2>&1; then
        if wget -qO "$icon_file" "$icon_url" && [[ -s "$icon_file" ]]; then
            info "System Icon" "Downloaded Photobooth icon."
        else
            rm -f "$icon_file"
            error "Failed to download icon!"
            return 1
        fi
    else
        error "wget not available and no local icon found!"
        return 1
    fi

    chmod 644 "$icon_file"

    if command -v update-icon-caches >/dev/null 2>&1; then
        update-icon-caches /usr/share/icons/hicolor > /dev/null 2>&1
    fi

    info "System Icon" "Photobooth system icon installed successfully"
    return 0
}

function install_package() {
    local package=$1
    local cmd_output=""

    if dpkg-query -W -f='${Status}' "$package" 2>/dev/null | grep -q "ok installed"; then
        info "Package installation" "${package} is already installed."
        return 0
    else
        info "[Package]" "Installing missing package: ${package}"

        # Handle PHP versioned packages with fallback
        if [[ "$package" =~ ^php[0-9]+\.[0-9]+(-|$) ]] || [[ "$package" =~ ^libapache2-mod-php[0-9]+\.[0-9]+$ ]]; then
            local pkg_generic
            pkg_generic=$(echo "$package" | sed -E "s/[0-9]+\.[0-9]+-/-/; s/[0-9]+\.[0-9]+$//")

            if cmd_output=$(apt-get -qq install -y "$package" 2>&1); then
                info "Package installation" "Successfully installed ${package}."
                return 0
            else
                log_command_output "apt-get install ${package} output" "$cmd_output"
                warn "Package ${package} not available, falling back to ${pkg_generic}..."
                if cmd_output=$(apt-get -qq install -y "$pkg_generic" 2>&1); then
                    info "Package installation" "Successfully installed ${pkg_generic}."
                    return 0
                else
                    log_command_output "apt-get install ${pkg_generic} output" "$cmd_output"
                    error "Failed to install ${package} and fallback ${pkg_generic}."
                    return 1
                fi
            fi
        else
            # Regular package install
            if cmd_output=$(apt-get -qq install -y "$package" 2>&1); then
                info "Package installation" "Successfully installed ${package}."
                return 0
            else
                log_command_output "apt-get install ${package} output" "$cmd_output"
                warn "Failed to install ${package}."
                return 1
            fi
        fi
    fi
}

function install_packages() {
    local packages=("$@")
    for package in "${packages[@]}"; do
        if ! install_package "$package"; then
            error "Aborting package installation due to failure: ${package}."
            return 1
        fi
    done
    return 0
}

function remove_package() {
    local package=$1
    if dpkg-query -W -f='${Status}' "$package" 2>/dev/null | grep -q "ok installed"; then
        info "Package uninstall" "Removing package: ${package}"
        if apt-get -qq remove -y "$package" >/dev/null 2>&1; then
            info "Package uninstall" "Successfully removed ${package}."
            return 0
        else
            error "Failed to remove ${package}."
            return 1
        fi
    else
        info "Package uninstall" "${package} is not installed."
        return 0
    fi
}

function remove_packages() {
    local packages=("$@")
    for package in "${packages[@]}"; do
        if ! remove_package "$package"; then
            error "Aborting package removal due to failure: ${package}."
            return 1
        fi
    done
    return 0
}

function test_command() {
    local cmd="$1"
    eval "$cmd" &>/dev/null
    local status=$?

    if [[ -f "test.mjpeg" ]]; then
        info "go2rtc installation" "Deleting existing test.mjpeg file."
        rm test.mjpeg
    fi

    return $status
}

function add_source_list() {
    local source_entry="$1"
    local source_file="$2"
    if grep -Fxq "$source_entry" "$source_file" 2>/dev/null; then
        info "Source list" "Source list entry already exists: $source_entry"
    else
        echo "$source_entry" >>"$source_file"
        info "Source list" "Added source list entry: $source_entry"
    fi
}

function ensure_add_apt_repository() {
    local cmd_output=""
    if ! command -v add-apt-repository >/dev/null 2>&1; then
        info "Setup" "add-apt-repository not found. Installing software-properties-common..."
        if ! cmd_output=$(apt-get update -y 2>&1); then
            log_command_output "apt-get update output" "$cmd_output"
            error "Failed to update package lists (needed for software-properties-common)."
            return 1
        fi
        if ! cmd_output=$(apt-get install -y --no-install-recommends software-properties-common 2>&1); then
            log_command_output "apt-get install software-properties-common output" "$cmd_output"
            error "Failed to install software-properties-common."
            return 1
        fi
        info "Setup" "Installed software-properties-common successfully."
    fi
    return 0
}

function add_apt_repository_once() {
    local repo="$1"
    local allow_failure="${2:-false}"
    local clean_repo="${repo#ppa:}"
    local cmd_output=""

    if [[ -z "$repo" ]]; then
        error "No repository provided to add_apt_repository_once"
        return 1
    fi

    # Check if repository already exists (classic .list and deb822 .sources)
    if grep -q "$clean_repo" /etc/apt/sources.list /etc/apt/sources.list.d/*.list /etc/apt/sources.list.d/*.sources 2>/dev/null; then
        info "Add apt repository" "Repository '$repo' is already added."
        return 0
    fi
    if grep -q "^deb .*$repo" /etc/apt/sources.list /etc/apt/sources.list.d/*.list 2>/dev/null; then
        info "Add apt repository" "Repository '$repo' is already added."
        return 0
    fi

    if ! ensure_add_apt_repository; then
        return 1
    fi

    info "Add apt repository" "Adding repository: $repo"
    if cmd_output=$(add-apt-repository -y "$repo" 2>&1); then
        info "Add apt repository" "Successfully added repository: $repo"
        return 0
    else
        log_command_output "add-apt-repository ${repo} output" "$cmd_output"
        if [[ "$allow_failure" == true ]]; then
            warn "Failed to add repository: $repo"
        else
            error "Failed to add repository: $repo"
        fi
        return 1
    fi
}

# Environment detection

# Photobooth Setup Wizard update
function self_update() {
    local all_args=("$@")

    local curr_date
    curr_date="$(date +%Y%m%d%H%M%S)"

    local script_name="install-photobooth.sh"
    local script_remote_url="https://raw.githubusercontent.com/PhotoboothProject/photobooth/refs/heads/dev/$script_name"
    local script_temp_file="/tmp/$script_name"
    local script_backup_file="/tmp/${script_name}.bak_${curr_date}"
    local script_abs_path
    script_abs_path="$(realpath "$0")"

    info "Photobooth Setup Wizard" "Checking for Photobooth Setup Wizard updates..."

    if ! wget -q -O "$script_temp_file" "$script_remote_url"; then
        confirm "Error" "Unable to download the latest Photobooth Setup Wizard."
        return 1
    fi

    if ! cmp -s "$script_temp_file" "$script_abs_path"; then
        confirm "Photobooth Setup Wizard" "Updated Photobooth Setup Wizard found!"

        if ! whiptail --title "Photobooth Setup Wizard" \
            --yesno "Update Photobooth Setup Wizard to latest version?" \
            12 60; then
            info "Photobooth Setup Wizard" "Skipping Photobooth Setup Wizard update."
            sleep 2
            return 0
        fi

        info "Photobooth Setup Wizard" "Updating the Photobooth Setup Wizard..."
        if ! cp "$script_abs_path" "$script_backup_file"; then
            confirm "Photobooth Setup Wizard" "Failed to create a backup of $script_abs_path. Update aborted."
            return 1
        fi
        info "Photobooth Setup Wizard" "Backup created: $script_backup_file"

        if mv -f "$script_temp_file" "$script_abs_path"; then
            if ! chmod +x "$script_abs_path"; then
                confirm "Photobooth Setup Wizard" "Failed to add execution permission to $script_abs_path. Update aborted."
                return 1
            fi
            confirm "Photobooth Setup Wizard" "Photobooth Setup Wizard updated successfully."
            info "Photobooth Setup Wizard" "Restarting Photobooth Setup Wizard..."
            sleep 2

            exec "$script_abs_path" "${all_args[@]}"
        else
            confirm "Photobooth Setup Wizard" "Failed to update Photobooth Setup Wizard!"
            return 1
        fi
    else
        info "Photobooth Setup Wizard" "No updates available."
        rm -f "$script_temp_file"
    fi
}

function detect_os_codename() {
    local os=""

    if command -v lsb_release >/dev/null 2>&1; then
        os=$(lsb_release -sc 2>/dev/null)
    elif [[ -r /etc/os-release ]]; then
        # Try VERSION_CODENAME first
        os=$(grep -E '^VERSION_CODENAME=' /etc/os-release | cut -d= -f2)
        if [[ -z "$os" ]]; then
            # Extract from VERSION string as fallback
            os=$(grep -E '^VERSION=' /etc/os-release | sed -E 's/.*\((.*)\).*/\1/')
        fi
    fi

    if [[ -n "$os" ]]; then
        echo "$os"
    fi
}


# Check if running on Raspberry Pi
function detect_pi() {
    if [ "$FORCE_RASPBERRY_PI" = false ]; then
        local pi_model
        if [ ! -f /proc/device-tree/model ]; then
            no_raspberry 2
        else
            pi_model=$(tr -d '\0' </proc/device-tree/model)
            if [[ $pi_model != Raspberry* ]]; then
                no_raspberry 3
            else
                RUNNING_ON_PI=true
            fi
        fi
    else
        RUNNING_ON_PI=true
    fi
}

function no_raspberry() {
    info "WARNING" "This script is intended to run on a Raspberry Pi.\nRunning the script on other devices running Debian or a Debian-based distribution is possible, but Raspberry Pi-specific features will be missing!"
    sleep 2
    RUNNING_ON_PI=false
}

# Detect a single user under /home
# Prints the username if exactly one exists, returns 0
# Prints nothing and returns 1 otherwise
function detect_single_home_user() {
    local user_dirs=()

    for dir in /home/*; do
        [[ -d "$dir" ]] && user_dirs+=("$(basename "$dir")")
    done

    if [[ ${#user_dirs[@]} -eq 1 ]]; then
        echo "${user_dirs[0]}"
        return 0
    fi

    return 1
}

function check_username() {
    while true; do
        if [ -z "$USERNAME" ]; then
            local detected_user
            detected_user=$(detect_single_home_user)
            if [[ -n "$detected_user" ]]; then
                USERNAME="$detected_user"
                info "Setup Wizard" "Automatically detected username: $USERNAME"
            fi
        fi

        if [ -z "$USERNAME" ] && [ "$SILENT" = false ]; then
            if ! USERNAME=$(whiptail --title "Welcome to Photobooth Setup Wizard" \
                --inputbox "Enter your username to proceed:" \
                8 50 "$(who -m | awk '{ print $1 }')" \
                --cancel-button Exit --ok-button Proof \
                3>&1 1>&2 2>&3); then
                if whiptail --title "Photobooth Setup Wizard" \
                    --yesno "Are you sure you want to exit?" \
                    8 50; then
                    exit 0
                else
                    continue
                fi
            fi
        fi

        if [ -n "$USERNAME" ]; then
            if id "$USERNAME" &>/dev/null; then
                break
            else
                if [ "$SILENT" = true ]; then
                    confirm "Invalid Username" "Error: The username '$USERNAME' does not exist. Continuing without a defined user."
                    USERNAME=""
                    break
                else
                    confirm "Invalid Username" "The username '$USERNAME' does not exist. Please try again."
                    USERNAME=""
                fi
            fi
        else
            if [ "$SILENT" = true ]; then
                confirm "Setup Wizard" "Username not defined. Ignoring..."
                break
            else
                confirm "Setup Wizard" "Username cannot be empty. Please try again."
            fi
        fi
    done
}

function check_webserver() {
    local servers=("apache2" "nginx" "lighttpd")
    local installed_but_not_running=false

    for server in "${servers[@]}"; do
        if dpkg-query -W -f='${Status}' "$server" 2>/dev/null | grep -q "ok installed"; then
            if [[ "$HAS_SYSTEMD" == true ]] && systemctl is-active --quiet "$server"; then
                info "Webserver Check" "$server is installed and running."
                case $server in
                    apache2) return 1 ;;
                    nginx) return 2 ;;
                    lighttpd) return 3 ;;
                esac
            else
                info "Webserver Check" "$server is installed but not running (or systemctl unavailable)."
                installed_but_not_running=true
            fi
        fi
    done

    if [[ "$installed_but_not_running" == true ]]; then
        info "Webserver Check" "One or more webservers are installed but not running."
        return 4
    fi

    info "Webserver Check" "No webserver is installed and running."
    return 0
}

function prepare_php_environment() {
    local ppa_failed=false
    if detected_os=$(detect_os_codename) && [[ $detected_os ]]; then
        OS_CODENAME="$detected_os"
        info "OS Detection" "Detected distribution codename: $OS_CODENAME"
    else
        confirm "Warning" "Could not detect OS codename."
    fi
    info "PHP preparation" "Detected OS: $OS_CODENAME"

    # Add PHP repository based on OS
    if [[ "${DEBIAN[*]}" =~ $OS_CODENAME ]]; then
        info "PHP preparation" "Adding Sury PHP repository for Debian."
        local php_gpg_tmp
        if ! php_gpg_tmp="$(mktemp)"; then
            error "Failed to create temporary file for Sury PHP GPG key."
            return 1
        fi
        if ! wget -qO "$php_gpg_tmp" https://packages.sury.org/php/apt.gpg >/dev/null 2>&1 || [[ ! -s "$php_gpg_tmp" ]]; then
            rm -f "$php_gpg_tmp"
            error "Failed to download Sury PHP GPG key."
            return 1
        fi
        if command -v gpg >/dev/null 2>&1 && ! gpg --batch --show-keys "$php_gpg_tmp" >/dev/null 2>&1; then
            rm -f "$php_gpg_tmp"
            error "Downloaded Sury PHP GPG key is invalid."
            return 1
        fi
        if ! chown root:root "$php_gpg_tmp" || ! chmod 0644 "$php_gpg_tmp"; then
            rm -f "$php_gpg_tmp"
            error "Failed to set permissions on Sury PHP GPG key."
            return 1
        fi
        if ! mv "$php_gpg_tmp" /etc/apt/trusted.gpg.d/php.gpg; then
            rm -f "$php_gpg_tmp"
            error "Failed to install Sury PHP GPG key."
            return 1
        fi
        if ! echo "deb https://packages.sury.org/php/ $OS_CODENAME main" | tee /etc/apt/sources.list.d/php.list >/dev/null 2>&1; then
            error "Failed to write Sury PHP repository list."
            return 1
        fi
    elif [[ "$OS_CODENAME" == "mantic" ]]; then
        info "PHP preparation" "No source lists available for 'mantic'."
    else
        if [[ "$OS_CODENAME" == "jammy" ]]; then
            info "PHP preparation" "Checking for 'jammy-updates' in sources list."
            add_source_list "deb http://archive.ubuntu.com/ubuntu/ jammy-updates main restricted" /etc/apt/sources.list
        fi

        if ! ensure_add_apt_repository; then
            error "Failed to install software-properties-common (needed for add-apt-repository)."
            return 2
        fi

        info "PHP preparation" "Adding Ondrej PHP PPA."
        if ! add_apt_repository_once "ppa:ondrej/php" true; then
            warn "Could not add Ondrej PHP PPA for '$OS_CODENAME'. Checking distribution PHP packages..."
            ppa_failed=true
        fi
    fi

    local update_output=""
    local update_rc=0
    local remove_output=""
    if update_output=$(apt-get -qq update 2>&1); then
        update_rc=0
    else
        update_rc=$?
    fi

    if [[ "$update_output" == *"ondrej/php"* && "$update_output" == *"does not have a Release file"* ]]; then
        info "PHP preparation" "PPA ondrej/php is not valid for $OS_CODENAME, removing..."
        if ! remove_output=$(add-apt-repository -y --remove ppa:ondrej/php 2>&1); then
            log_command_output "add-apt-repository --remove ppa:ondrej/php output" "$remove_output"
        fi
        rm -f /etc/apt/sources.list.d/ondrej-ubuntu-php*.list /etc/apt/sources.list.d/ondrej-ubuntu-php*.sources
        if update_output=$(apt-get -qq update 2>&1); then
            update_rc=0
        else
            update_rc=$?
        fi
    fi

    if (( update_rc != 0 )); then
        log_command_output "apt-get update output" "$update_output"
        error "Update after adding repositories failed."
        return 1
    fi

    if [[ "${ppa_failed:-false}" == true ]] \
        && ! apt-cache show "php${PHP_VERSION}" >/dev/null 2>&1 \
        && ! apt-cache show php >/dev/null 2>&1; then
        error "Failed to add Ondrej PHP PPA and no distribution PHP package is available."
        return 1
    fi

    info "PHP preparation" "PHP preparation completed successfully."
    return 0
}

function detect_installed_php_version() {
    if [[ -x "/usr/bin/php${PHP_VERSION}" ]]; then
        echo "$PHP_VERSION"
        return 0
    fi

    if command -v php >/dev/null 2>&1; then
        local detected_version
        detected_version="$(php -r 'echo PHP_MAJOR_VERSION . "." . PHP_MINOR_VERSION;' 2>/dev/null || true)"
        if [[ -n "$detected_version" && -x "/usr/bin/php${detected_version}" ]]; then
            echo "$detected_version"
            return 0
        fi
    fi

    return 1
}

function set_php_version_cli() {
    local version="$1"

    if [[ -z "$version" ]]; then
        error "No PHP version provided to set_php_version_cli" >&2
        return 1
    fi

    local php_bin="/usr/bin/php${version}"

    if [[ ! -x "$php_bin" ]]; then
        error "$php_bin not found (is php${version} installed?)" >&2
        return 1
    fi

    local priority
    priority=$(echo "$version" | tr -d '.')

    update-alternatives --install /usr/bin/php php "$php_bin" "$priority" >/dev/null 2>&1 || warn "Failed to install PHP via update-alternatives."
    if ! update-alternatives --set php "$php_bin" >/dev/null 2>&1; then
        error "Failed to set default PHP CLI version."
        return 1
    fi

    info "PHP CLI" "CLI php now points to: $(php -v | head -n1)"
    return 0
}

function set_php_version_apache() {
    local version="$1"

    if [[ -z "$version" ]]; then
        error "No PHP version provided." >&2
        return 1
    fi

    a2dismod -f php* >/dev/null 2>&1 || true

    if a2enmod "php${version}" >/dev/null 2>&1; then
        confirm "Apache Webserver" "Apache is now configured to use PHP ${version} "
        if [[ "$HAS_SYSTEMD" == true ]]; then
            if systemctl is-active --quiet apache2; then
                if ! systemctl restart apache2 &>/dev/null; then
                    confirm "Apache Webserver" "Failed to restart Apache Webserver. Please reboot to apply."
                fi
            fi
        fi
        return 0
    else
        error "Could not enable php${version} for Apache" >&2
        return 1
    fi
}

# Change defaults for install / update

function is_valid_release_tag() {
    local tag="$1"
    [[ -n "$tag" && "$tag" =~ ^[A-Za-z0-9._-]+$ && "$tag" != -* && "$tag" != *..* ]]
}

function uses_legacy_node() {
    if [[ -n "$RELEASE_TAG" ]]; then
        [[ "$RELEASE_TAG" == v4.* || "$RELEASE_TAG" == 4.* ]]
    else
        [[ "$BRANCH" == "stable4" ]]
    fi
}

function set_branch() {
    local new_branch
    if new_branch=$(whiptail --title "Set Git Branch" \
        --inputbox "Enter the branch you want to use (e.g., dev):" 10 50 "$BRANCH" 3>&1 1>&2 2>&3); then
        if [[ -z "$new_branch" ]]; then
            confirm "Invalid Branch" "Branch name cannot be empty."
        else
            BRANCH="$new_branch"
            RELEASE_TAG=""
            info "Git Branch" "Branch set to $BRANCH (release/tag cleared)"
        fi
    else
        info "Git Branch" "No changes made to branch."
    fi
}

function prompt_custom_release_tag() {
    local new_tag
    if new_tag=$(whiptail --title "Set Release / Tag" \
        --inputbox "Enter the release tag you want to use (e.g., vX.Y.Z):" 10 60 "$RELEASE_TAG" 3>&1 1>&2 2>&3); then
        if [[ -z "$new_tag" ]]; then
            RELEASE_TAG=""
            info "Release / Tag" "Release/tag cleared. Using branch $BRANCH."
        elif is_valid_release_tag "$new_tag"; then
            RELEASE_TAG="$new_tag"
            info "Release / Tag" "Release tag set to $RELEASE_TAG"
        else
            confirm "Invalid Tag" "Invalid release tag '$new_tag'. Use letters, digits, '.', '_' or '-'."
        fi
    else
        info "Release / Tag" "No changes made to release/tag."
    fi
}

function fetch_github_releases() {
    local json_data
    if ! json_data=$(curl -fsSL "$REMOTE_RELEASES_API" 2>/dev/null) || [[ -z "$json_data" ]]; then
        return 1
    fi

    if command -v jq >/dev/null 2>&1; then
        printf '%s' "$json_data" | jq -r '.[] | select(.draft | not) | select(.tag_name != null and .tag_name != "") | "\(.tag_name)\t\(.prerelease)"' 2>/dev/null
        return $?
    fi

    if command -v python3 >/dev/null 2>&1; then
        printf '%s' "$json_data" | python3 -c 'import json, sys
for r in json.load(sys.stdin):
    if not r.get("draft") and r.get("tag_name"):
        print(r["tag_name"] + "\t" + str(bool(r.get("prerelease", False))).lower())' 2>/dev/null
        return $?
    fi

    return 2
}

function set_release_tag() {
    local releases_raw tag prerelease desc choice
    local menu_options=("None" "Use branch ($BRANCH)")

    if releases_raw=$(fetch_github_releases) && [[ -n "$releases_raw" ]]; then
        while IFS=$'\t' read -r tag prerelease; do
            [[ -z "$tag" ]] && continue
            is_valid_release_tag "$tag" || continue
            desc="$tag"
            if [[ "$prerelease" == "true" ]]; then
                desc="$tag (pre-release)"
            fi
            menu_options+=("$tag" "$desc")
        done <<< "$releases_raw"
    else
        info "Release / Tag" "Could not load GitHub releases automatically; falling back to manual input."
        prompt_custom_release_tag
        return 0
    fi

    menu_options+=("Custom" "Enter a release tag manually")

    if choice=$(whiptail --title "Select Release / Tag" \
        --menu "Choose a release (pre-releases included) or keep using a branch:" 20 70 10 \
        "${menu_options[@]}" 3>&1 1>&2 2>&3); then
        case "$choice" in
            None)
                RELEASE_TAG=""
                info "Release / Tag" "Release/tag cleared. Using branch $BRANCH."
                ;;
            Custom)
                prompt_custom_release_tag
                ;;
            *)
                RELEASE_TAG="$choice"
                info "Release / Tag" "Release tag set to $RELEASE_TAG"
                ;;
        esac
    else
        info "Release / Tag" "No changes made to release/tag."
    fi
}

function set_php_version() {
    local new_php_version
    if new_php_version=$(whiptail --title "Set PHP Version" \
        --inputbox "Enter the PHP version you want to use (e.g., 8.4, 8.6):" 10 50 "$PHP_VERSION" 3>&1 1>&2 2>&3); then
        PHP_VERSION="$new_php_version"
        refresh_php_packages
        info "PHP Version" "PHP version set to $PHP_VERSION"
    else
        info "PHP Version" "No changes made to PHP version."
    fi
}

function toggle_skip_webserver() {
    if whiptail --title "Web Server Setup" \
        --yesno "Current value: Skip web server setup = $SKIP_WEBSERVER\n\nToggle this option?" 10 50; then
        SKIP_WEBSERVER=$([ "$SKIP_WEBSERVER" = true ] && echo false || echo true)
        info "Web Server Setup" "Skip web server setup toggled to $SKIP_WEBSERVER"
    else
        info "Web Server Setup" "No changes made."
    fi
}

function toggle_skip_php() {
    if whiptail --title "PHP Setup" \
        --yesno "Current value: Skip PHP setup = $SKIP_PHP\n\nToggle this option?" 10 50; then
        SKIP_PHP=$([ "$SKIP_PHP" = true ] && echo false || echo true)
        info "PHP Setup" "Skip PHP setup toggled to $SKIP_PHP"
    else
        info "PHP Setup" "No changes made."
    fi
}

function toggle_skip_node() {
    if whiptail --title "Node.js Setup" \
        --yesno "Current value: Skip Node.js and npm setup = $SKIP_NODE\n\nToggle this option?" 10 50; then
        SKIP_NODE=$([ "$SKIP_NODE" = true ] && echo false || echo true)
        info "Node.js Setup" "Skip Node.js and npm setup toggled to $SKIP_NODE"
    else
        info "Node.js Setup" "No changes made."
    fi
}

function toggle_skip_python() {
    if whiptail --title "Python3 Setup" \
        --yesno "Current value: Skip Python3 setup = $SKIP_PYTHON\n\nToggle this option?" 10 50; then
        SKIP_PYTHON=$([ "$SKIP_PYTHON" = true ] && echo false || echo true)
        info "Python3 Setup" "Skip Python3 setup toggled to $SKIP_PYTHON"
    else
        info "Python3 Setup" "No changes made."
    fi
}

function detect_browser() {
    local browser=""

    if update-alternatives --query x-www-browser &>/dev/null; then
        browser=$(update-alternatives --display x-www-browser \
            | grep 'currently' | awk -F/ '{print $4}')
    fi

    case "$browser" in
        chromium-browser|chromium|google-chrome|google-chrome-stable|google-chrome-beta)
            WEBBROWSER="$browser"
            CHROME_FLAGS=true
            ;;
        firefox|firefox-esr)
            WEBBROWSER="$browser"
            CHROME_FLAGS=false
            ;;
        *)
            for b in chromium chromium-browser google-chrome google-chrome-stable google-chrome-beta firefox firefox-esr; do
                if command -v "$b" >/dev/null; then
                    WEBBROWSER="$b"
                    [[ "$b" =~ chrome|chromium ]] && CHROME_FLAGS=true || CHROME_FLAGS=false
                    return
                fi
            done

            WEBBROWSER="unknown"
            CHROME_FLAGS=false
            ;;
    esac
}

# Returns the kiosk flag to be used
function setup_kiosk_browser() {
    local kiosk_flag="${1:---kiosk http://localhost}"
    echo "$kiosk_flag"
}

# Returns the full Chrome command flags including kiosk
# Usage: setup_chrome_flags <local_env> [kiosk_flag] [chrome_default_flags]
function setup_chrome_flags() {
    local local_env="${1:-default}"
    local kiosk_flag="${2:-$(setup_kiosk_browser "--kiosk http://localhost")}"
    local chrome_default_flags="${3:---noerrdialogs --disable-infobars --disable-features=Translate --no-first-run --check-for-update-interval=31536000 --touch-events=enabled --password-store=basic}"

    local flags=""

    case "$local_env" in
        pi-wayland)
            flags="$chrome_default_flags --ozone-platform=wayland --start-maximized"
            ;;
        pi)
            flags="$chrome_default_flags --use-gl=egl"
            ;;
        *)
            flags="$chrome_default_flags"
            ;;
    esac

    echo "$flags $kiosk_flag"
}

function browser_shortcut() {
    local flags=""
    local shortcut="$1"
    local local_env="default"

    if [[ -z "$shortcut" ]]; then
        confirm "Browser Shortcut" "Error: Shortcut path is required! Cannot create shortcut!"
        return 1
    fi

    if ! photobooth_installed; then
        confirm "Browser Shortcut" "Error: Photobooth not installed!"
        return 1
    fi

    mkdir -p "$(dirname "$shortcut")" || {
        confirm "Browser Shortcut" "Error: Could not create $(dirname "$shortcut")"
        return 1
    }

    detect_browser
    if [ "$WEBBROWSER" = "unknown" ]; then
        confirm "Browser Shortcut" "No browser detected. Browser shortcut cannot proceed."
        return 2
    fi

    if [ "$CHROME_FLAGS" = true ]; then
        if [ "$RUNNING_ON_PI" = true ] && is_wayland_env; then
            local_env="pi-wayland"
        elif [ "$RUNNING_ON_PI" = true ]; then
            local_env="pi"
        fi
        flags="$(setup_chrome_flags "$local_env")"
    else
        flags="$(setup_kiosk_browser)"
    fi

    cat >"$shortcut" <<EOF
[Desktop Entry]
Version=1.3
Terminal=false
Type=Application
Name=Photobooth
Exec=$WEBBROWSER $flags$PHOTOBOOTH_SUBFOLDER
Icon=photobooth
StartupNotify=false
EOF

    if ! chmod 644 "$shortcut"; then
        confirm "Browser Shortcut" "Error: Failed to set permissions on browser shortcut!"
        return 3
    fi

    return 0
}

function browser_desktop_shortcut() {
    local shortcut="$1"
    local username="$2"

    if [[ -z "$shortcut" ]]; then
        confirm "Desktop Shortcut" "Error: Shortcut path is required! Can not create desktop shortcut!"
        return 1
    fi

    if [ -z "$username" ]; then
        local detected_user
        detected_user=$(detect_single_home_user)
        if [[ -n "$detected_user" ]]; then
            username="$detected_user"
            info "Desktop Shortcut" "Automatically detected username: $username"
        else
            confirm "Desktop Shortcut" "Error: A username is required! Can not create desktop shortcut!"
            return 1
        fi
    fi

    if [ -d "/home/$username/Desktop" ]; then
        if browser_shortcut "$shortcut"; then
            chmod +x "$shortcut"
            chown "$username:$username" "$shortcut"
            confirm "Desktop Shortcut Created" "Photobooth desktop shortcut has been created."
            return 0
        else
            confirm "Desktop Shortcut" "Failed to create Photobooth desktop shortcut."
            return 1
        fi
    else
        confirm "Desktop Shortcut" "Desktop directory not found for user $username."
        return 1
    fi
}

function browser_autostart() {
    if ! browser_shortcut "/etc/xdg/autostart/photobooth.desktop"; then
        return $?
    fi
    info "Autostart Shortcut" "Photobooth autostart entry created."
    return 0
}

# Permissions

function set_private_acl() {
    if ! check_installfolderpath; then
        return 1
    fi

    local folder="$INSTALLFOLDERPATH/private"

    if [ ! -d "$folder" ]; then
        warn "Folder $folder does not exist."
        return 1
    fi

    setfacl -d -m u::rwx "$folder" >/dev/null 2>&1 || \
        warn "Failed to set default ACL for owner on $folder"
    setfacl -d -m g::rwx "$folder" >/dev/null 2>&1 || \
        warn "Failed to set default ACL for group on $folder"
    setfacl -d -m o::r   "$folder" >/dev/null 2>&1 || \
        warn "Failed to set default ACL for others on $folder"

    setfacl -R -m u::rwx "$folder" >/dev/null 2>&1 || \
        warn "Failed to apply ACL for owner recursively on $folder"
    setfacl -R -m g::rwx "$folder" >/dev/null 2>&1 || \
        warn "Failed to apply ACL for group recursively on $folder"
    setfacl -R -m o::r   "$folder" >/dev/null 2>&1 || \
        warn "Failed to apply ACL for others recursively on $folder"

    info "ACL Setup" "Default and recursive ACLs applied to $folder"
    return 0
}

function general_permissions() {
    info "Permissions" "Setting general permissions."

    if ! check_installfolderpath; then
        return 1
    fi

    chown -R www-data:www-data "$INSTALLFOLDERPATH"/ >/dev/null 2>&1 || warn "Failed to set ownership for $INSTALLFOLDERPATH"

    chmod 2775 "$INSTALLFOLDERPATH/private" >/dev/null 2>&1 || warn "Failed to set permissions and setgid bit on $INSTALLFOLDERPATH/private"

    if set_private_acl; then
        info "Permissions" "ACLs successfully applied"
    else
        warn "Failed to apply ACLs"
    fi

    gpasswd -a www-data plugdev >/dev/null 2>&1 || warn "Failed to add www-data to plugdev group"
    gpasswd -a www-data video >/dev/null 2>&1 || warn "Failed to add www-data to video group"
    if [ -n "$USERNAME" ]; then
        gpasswd -a "$USERNAME" www-data >/dev/null 2>&1 || warn "Failed to add $USERNAME to www-data group!"
    else
        warn "No username defined! Can not add user to www-data group!"
    fi

    info "Permissions" "Fixing permissions on cache folder."
    mkdir -p "/var/www/.cache" >/dev/null 2>&1 || warn "Failed to create /var/www/.cache directory"
    chown -R www-data:www-data "/var/www/.cache" >/dev/null 2>&1 || warn "Failed to set ownership for /var/www/.cache"

    info "Permissions" "Fixing permissions on npm folder."
    mkdir -p "/var/www/.npm" >/dev/null 2>&1 || warn "Failed to create /var/www/.npm directory"
    chown -R www-data:www-data "/var/www/.npm" >/dev/null 2>&1 || warn "Failed to set ownership for /var/www/.npm"

    info "Permissions" "Disabling camera automount."
    if [[ -f /usr/lib/gvfs/gvfs-gphoto2-volume-monitor ]]; then
        chmod -x /usr/lib/gvfs/gvfs-gphoto2-volume-monitor >/dev/null 2>&1 || warn "Failed to disable camera automount"
    else
        info "Permissions" "gvfs-gphoto2-volume-monitor not found, skipping."
    fi

    # Allow www-data to mount/unmount USB drives (required for sync-to-drive and move2usb)
    info "Permissions" "Setting up USB mount permissions for www-data."
    create_polkit_usb_rule || warn "Failed to create polkit USB rule"
    install_usb_sudoers || warn "Failed to install USB sudoers rule"
    disable_automount || info "Permissions" "No desktop automount config found to adjust."

    return 0
}

function gpio_permission() {
    if [ "$RUNNING_ON_PI" = false ]; then
        return
    fi

    local boot_config
    info "Remote Buzzer GPIO Configuration" "Removing deprecated GPIO settings and configuration"

    if [ -f '/boot/firmware/config.txt' ]; then
        boot_config="/boot/firmware/config.txt"
    else
        boot_config="/boot/config.txt"
    fi

    usermod -a -G gpio www-data >/dev/null 2>&1 || warn "Failed to add www-data to gpio group"

    sed -i '/# Photobooth/,/# Photobooth End/d' "$boot_config" >/dev/null 2>&1 || warn "Failed to remove old Photobooth GPIO configuration"

    # Remove old artifacts from the node-rpio library, if present
    if [ -f '/etc/udev/rules.d/20-photobooth-gpiomem.rules' ]; then
        info "Remote Buzzer Update" "Old artifacts from the node-rpio library detected. Removing obsolete configuration."
        rm -f /etc/udev/rules.d/20-photobooth-gpiomem.rules >/dev/null 2>&1 || warn "Failed to remove old udev rules"
        sed -i '/dtoverlay=gpio-no-irq/d' "$boot_config" >/dev/null 2>&1 || warn "Failed to remove dtoverlay from $boot_config"
    fi

    # Update artifacts in the user configuration for the new implementation
    if [ -f "$INSTALLFOLDERPATH/config/my.config.inc.php" ]; then
        sed -i "/'remotebuzzer'[[:space:]]*=>/,/^[[:space:]]*[])]/s/'enabled'[[:space:]]*=>/'usebuttons' =>/" "$INSTALLFOLDERPATH/config/my.config.inc.php" >/dev/null 2>&1 || warn "Failed to update remotebuzzer configuration in my.config.inc.php"
    fi

    info "Remote Buzzer GPIO Configuration" "Setup complete. Reboot your Raspberry Pi to apply the changes."

    return 0
}

function remove_gpio_permission() {
    if [ "$RUNNING_ON_PI" = false ]; then
        return
    fi

    local boot_config
    info "Remote Buzzer GPIO Feature" "Removing GPIO access for www-data user."

    if [ -f "/boot/firmware/config.txt" ]; then
        boot_config="/boot/firmware/config.txt"
    elif [ -f "/boot/config.txt" ]; then
        boot_config="/boot/config.txt"
    else
        error "Could not find a valid Raspberry Pi boot config file."
        return 1
    fi

    if groups www-data | grep -q "\bgpio\b"; then
        if gpasswd -d www-data gpio >/dev/null 2>&1; then
            info "Remote Buzzer GPIO Feature" "Successfully removed www-data user from the gpio group."
        else
            warn "Failed to remove www-data user from the gpio group."
        fi
    else
        info "Remote Buzzer GPIO Feature" "www-data user is not a member of the gpio group. No action needed."
    fi

    # Remove old artifacts from the node-rpio library, if present
    if [ -f '/etc/udev/rules.d/20-photobooth-gpiomem.rules' ]; then
        info "Remote Buzzer Update" "Old artifacts from the node-rpio library detected. Removing obsolete configuration."
        rm -f /etc/udev/rules.d/20-photobooth-gpiomem.rules >/dev/null 2>&1 || warn "Failed to remove old udev rules"
        sed -i '/dtoverlay=gpio-no-irq/d' "$boot_config" >/dev/null 2>&1 || warn "Failed to remove dtoverlay from $boot_config"
    fi

    # Remove configuration required for the onoff library
    info "Remote Buzzer GPIO Configuration" "GPIO settings removed in $boot_config"
    sed -i '/# Photobooth/,/# Photobooth End/d' "$boot_config" >/dev/null 2>&1 || warn "Failed to clean old Photobooth GPIO configuration."

    return 0
}

function setup_printer_groups() {
    if gpasswd -a www-data lp >/dev/null 2>&1; then
        info "Printer Group Setup" "Added www-data to lp group."
    else
        warn "Failed to add www-data to lp group."
        return 1
    fi

    if gpasswd -a www-data lpadmin >/dev/null 2>&1; then
        info "Printer Group Setup" "Added www-data to lpadmin group."
    else
        warn "Failed to add www-data to lpadmin group."
        return 2
    fi

    # Install root-owned wrappers for CUPS queue enable and read-only error log access
    local cups_enable_wrapper="/usr/local/sbin/photobooth-cupsenable"
    local cups_enable_tmp
    cups_enable_tmp="$(mktemp)"
    cat >"$cups_enable_tmp" <<'EOF'
#!/bin/bash
set -euo pipefail
if [[ $# -ne 1 ]] || [[ ! "$1" =~ ^[A-Za-z0-9_][A-Za-z0-9_.-]*$ ]]; then
    echo "Invalid printer name" >&2
    exit 2
fi
exec /usr/sbin/cupsenable "$1"
EOF
    chown root:root "$cups_enable_tmp"
    chmod 0755 "$cups_enable_tmp"
    if ! mv "$cups_enable_tmp" "$cups_enable_wrapper"; then
        rm -f "$cups_enable_tmp"
        warn "Failed to install CUPS enable wrapper."
        return 3
    fi

    local cups_log_wrapper="/usr/local/sbin/photobooth-cups-log"
    local cups_log_tmp
    cups_log_tmp="$(mktemp)"
    cat >"$cups_log_tmp" <<'EOF'
#!/bin/sh
set -eu
log_file="/var/log/cups/error_log"
if [ ! -f "$log_file" ]; then
    exit 0
fi
exec tail -c 65536 "$log_file"
EOF
    chown root:root "$cups_log_tmp"
    chmod 0755 "$cups_log_tmp"
    if ! mv "$cups_log_tmp" "$cups_log_wrapper"; then
        rm -f "$cups_log_tmp"
        warn "Failed to install CUPS log wrapper."
        return 3
    fi

    # Allow www-data to invoke both fixed wrapper paths via sudo without password
    local cups_sudoers_file="/etc/sudoers.d/photobooth-cups"
    local cups_sudoers_tmp
    local visudo_output
    if ! command -v visudo >/dev/null 2>&1; then
        warn "visudo not found; skipping CUPS sudoers rule."
        return 3
    fi
    if ! cups_sudoers_tmp="$(mktemp)"; then
        warn "Failed to create temporary CUPS sudoers file."
        return 3
    fi
    if ! cat >"$cups_sudoers_tmp" <<'EOF' || [[ ! -s "$cups_sudoers_tmp" ]]; then
www-data ALL=(root) NOPASSWD: /usr/local/sbin/photobooth-cupsenable
www-data ALL=(root) NOPASSWD: /usr/local/sbin/photobooth-cups-log ""
EOF
        rm -f "$cups_sudoers_tmp"
        warn "Failed to write temporary CUPS sudoers file."
        return 3
    fi
    if ! chown root:root "$cups_sudoers_tmp" || ! chmod 0440 "$cups_sudoers_tmp"; then
        rm -f "$cups_sudoers_tmp"
        warn "Failed to set permissions on temporary CUPS sudoers file."
        return 3
    fi
    if ! visudo_output="$(visudo -cf "$cups_sudoers_tmp" 2>&1)"; then
        rm -f "$cups_sudoers_tmp"
        warn "Invalid CUPS sudoers rule ($visudo_output); skipping."
        return 3
    fi
    if ! mv "$cups_sudoers_tmp" "$cups_sudoers_file"; then
        rm -f "$cups_sudoers_tmp"
        warn "Failed to install CUPS sudoers rule."
        return 3
    fi

    return 0
}

function remove_printer_groups() {
    if groups www-data | grep -q "\blp\b"; then
        if gpasswd -d www-data lp >/dev/null 2>&1; then
            info "Printer Group Removal" "Removed www-data from lp group."
        else
            warn "Failed to remove www-data from lp group."
            return 1
        fi
    else
        info "Printer Group Removal" "www-data is not a member of lp group. No action needed."
    fi

    if groups www-data | grep -q "\blpadmin\b"; then
        if gpasswd -d www-data lpadmin >/dev/null 2>&1; then
            info "Printer Group Removal" "Removed www-data from lpadmin group."
        else
            warn "Printer Group Removal" "Failed to remove www-data from lpadmin group."
            return 2
        fi
    else
        info "www-data is not a member of lpadmin group. No action needed."
    fi

    rm -f /etc/sudoers.d/photobooth-cups /etc/sudoers.d/022_www-data-cups >/dev/null 2>&1 || warn "Failed to remove CUPS sudoers rule."
    rm -f /usr/local/sbin/photobooth-cupsenable /usr/local/sbin/photobooth-cups-log >/dev/null 2>&1 || warn "Failed to remove CUPS wrappers."

    return 0
}

function install_wwwdata_sudoers() {
    local sudoers_file="/etc/sudoers.d/020_www-data-shutdown"
    local sudoers_tmp
    local visudo_output

    if ! command -v visudo >/dev/null 2>&1; then
        error "visudo not found; cannot validate sudoers rule for $sudoers_file."
        return 1
    fi

    if ! sudoers_tmp="$(mktemp)"; then
        error "Failed to create temporary sudoers file for $sudoers_file."
        return 1
    fi

    if ! cat >"$sudoers_tmp" <<'EOF' || [[ ! -s "$sudoers_tmp" ]]; then
# Photobooth buttons for www-data to shutdown or reboot the system
www-data ALL=(ALL) NOPASSWD: /sbin/shutdown
www-data ALL=(ALL) NOPASSWD: /sbin/reboot
EOF
        rm -f "$sudoers_tmp"
        error "Failed to write temporary sudoers file for $sudoers_file."
        return 1
    fi

    if ! chown root:root "$sudoers_tmp" || ! chmod 0440 "$sudoers_tmp"; then
        rm -f "$sudoers_tmp"
        error "Failed to set permissions on temporary sudoers file for $sudoers_file."
        return 1
    fi

    if ! visudo_output="$(visudo -cf "$sudoers_tmp" 2>&1)"; then
        rm -f "$sudoers_tmp"
        error "Invalid sudoers file created for $sudoers_file: $visudo_output"
        return 1
    fi

    if ! mv "$sudoers_tmp" "$sudoers_file"; then
        rm -f "$sudoers_tmp"
        error "Failed to install sudoers rule at $sudoers_file."
        return 1
    fi

    info "Setup" "Installed sudoers rule for www-data at $sudoers_file"
    return 0
}

function install_usb_sudoers() {
    local wrapper_file="/usr/local/sbin/photobooth-usb-mount"
    local sudoers_file="/etc/sudoers.d/021_www-data-usb-sync"
    local wrapper_tmp
    local sudoers_tmp
    local visudo_output

    sudoers_tmp="$(mktemp)"
    cat >"$sudoers_tmp" <<'EOF'
# Photobooth USB Sync - passwordless mount/umount wrapper for www-data (sync-to-drive.js, remotebuzzer-server.js move2usb).
# Use together with Polkit rules for udisksctl; this covers sudo fallbacks in the Node scripts.
www-data ALL=(root) NOPASSWD: /usr/local/sbin/photobooth-usb-mount *
EOF
    if ! chown root:root "$sudoers_tmp" || ! chmod 0440 "$sudoers_tmp"; then
        rm -f "$sudoers_tmp"
        error "Failed to set permissions on temporary USB sudoers file."
        return 1
    fi

    if ! visudo_output="$(visudo -cf "$sudoers_tmp" 2>&1)"; then
        error "Invalid sudoers file created for $sudoers_file: $visudo_output"
        rm -f "$sudoers_tmp"
        return 1
    fi

    wrapper_tmp="$(mktemp)"
    cat >"$wrapper_tmp" <<'EOF'
#!/bin/bash
set -euo pipefail

usage() {
    echo "Usage: $0 {mount <dev> <label>|umount <dev>}" >&2
    exit 2
}

is_usb_device() {
    local dev="$1"
    lsblk -no SUBSYSTEMS "$dev" 2>/dev/null | grep -Eq '(^|:)usb(:|$)'
}

resolve_device() {
    local raw_dev="$1"
    if [[ ! "$raw_dev" =~ ^/dev/[A-Za-z0-9._-]+$ ]]; then
        echo "Invalid device path: $raw_dev" >&2
        exit 2
    fi
    local real_dev
    real_dev="$(readlink -f -- "$raw_dev")"
    if [[ ! "$real_dev" =~ ^/dev/[A-Za-z0-9._-]+$ ]]; then
        echo "Invalid resolved device path: $real_dev" >&2
        exit 2
    fi
    echo "$real_dev"
}

validate_label() {
    local label="$1"
    if [[ -z "$label" ]] || [[ "$label" == "." ]] || [[ "$label" == ".." ]] || [[ "$label" == *"/"* ]]; then
        echo "Invalid mount label: $label" >&2
        exit 2
    fi
    if [[ ! "$label" =~ ^[A-Za-z0-9._-]([A-Za-z0-9._\ -]*[A-Za-z0-9._-])?$ ]]; then
        echo "Invalid characters in mount label: $label" >&2
        exit 2
    fi
}

if [[ $# -lt 2 ]]; then
    usage
fi

action="$1"
dev="$(resolve_device "$2")"

case "$action" in
    mount)
        if [[ $# -ne 3 ]]; then
            usage
        fi
        if [[ ! -b "$dev" ]]; then
            echo "Not a block device: $dev" >&2
            exit 2
        fi
        if ! is_usb_device "$dev"; then
            echo "Refusing to mount non-USB device: $dev" >&2
            exit 2
        fi
        label="$3"
        validate_label "$label"
        mountpoint="/media/$label"
        if [[ -L "$mountpoint" ]]; then
            echo "Mountpoint must not be a symlink: $mountpoint" >&2
            exit 2
        fi
        if mountpoint -q -- "$mountpoint"; then
            echo "Mountpoint already mounted: $mountpoint" >&2
            exit 2
        fi
        mkdir -p -- "$mountpoint"
        fstype="$(lsblk -n -o FSTYPE "$dev" 2>/dev/null | head -n1 | tr -d '[:space:]' || true)"
        if [[ "$fstype" == "vfat" || "$fstype" == "exfat" ]]; then
            uid="${SUDO_UID:-$(id -u www-data)}"
            gid="${SUDO_GID:-$(id -g www-data)}"
            if [[ ! "$uid" =~ ^[0-9]+$ ]] || [[ ! "$gid" =~ ^[0-9]+$ ]]; then
                echo "Invalid uid/gid" >&2
                exit 2
            fi
            exec mount -o "nosuid,nodev,umask=0000,uid=${uid},gid=${gid}" -- "$dev" "$mountpoint"
        else
            exec mount -o "nosuid,nodev" -- "$dev" "$mountpoint"
        fi
        ;;
    umount)
        if [[ $# -ne 2 ]]; then
            usage
        fi
        if [[ -b "$dev" ]]; then
            if ! is_usb_device "$dev"; then
                echo "Refusing to unmount non-USB device: $dev" >&2
                exit 2
            fi
        else
            target="$(findmnt -n -o TARGET --source "$dev" 2>/dev/null | head -n1 || true)"
            if [[ -z "$target" || "$target" != /media/* ]]; then
                echo "Refusing to unmount unknown or non-/media target for: $dev" >&2
                exit 2
            fi
        fi
        exec umount -- "$dev"
        ;;
    *)
        usage
        ;;
esac
EOF
    if ! chown root:root "$wrapper_tmp" || ! chmod 0755 "$wrapper_tmp"; then
        rm -f "$wrapper_tmp" "$sudoers_tmp"
        error "Failed to set permissions on USB mount wrapper."
        return 1
    fi
    if ! mv "$wrapper_tmp" "$wrapper_file"; then
        rm -f "$wrapper_tmp" "$sudoers_tmp"
        error "Failed to install USB mount wrapper at $wrapper_file."
        return 1
    fi
    if ! mv "$sudoers_tmp" "$sudoers_file"; then
        rm -f "$sudoers_tmp" "$wrapper_file"
        error "Failed to move USB sudoers rule to $sudoers_file."
        return 1
    fi

    info "Setup" "Installed USB sudoers rule for www-data at $sudoers_file"
    rm -f /etc/sudoers.d/020_www-data-usb 2>/dev/null || true
    return 0
}

function create_polkit_usb_rule() {
    local PKLA_DIR="/etc/polkit-1/localauthority/50-local.d"
    local RULES_DIR="/etc/polkit-1/rules.d"

    if [[ -d "$PKLA_DIR" ]]; then
        cat >"$PKLA_DIR/photobooth.pkla" <<EOF
[Allow www-data to mount drives with udisks2]
Identity=unix-user:www-data
Action=org.freedesktop.udisks2.filesystem-mount*;org.freedesktop.udisks2.filesystem-unmount*
ResultAny=yes
ResultInactive=yes
ResultActive=yes
EOF
        return 0

    elif [[ -d "$RULES_DIR" ]]; then
        cat >"$RULES_DIR/photobooth.rules" <<'EOF'
polkit.addRule(function(action, subject) {
    if (subject.user == "www-data" &&
        (action.id.indexOf("org.freedesktop.udisks2.filesystem-mount") == 0 ||
         action.id.indexOf("org.freedesktop.udisks2.filesystem-unmount") == 0)) {
        return polkit.Result.YES;
    }
});
EOF
        return 0

    else
        return 1
    fi
}

function remove_polkit_usb_rule() {
    local PKLA_FILE="/etc/polkit-1/localauthority/50-local.d/photobooth.pkla"
    local RULES_FILE="/etc/polkit-1/rules.d/photobooth.rules"
    local LEGACY_RULES_FILE="/etc/polkit-1/rules.d/50-photobooth-udisks.rules"
    local SUDOERS_FILE_LEGACY="/etc/sudoers.d/020_www-data-usb"
    local SUDOERS_FILE="/etc/sudoers.d/021_www-data-usb-sync"
    local WRAPPER_FILE="/usr/local/sbin/photobooth-usb-mount"
    local REMOVED=false

    [[ -f "$PKLA_FILE" ]] && rm -f "$PKLA_FILE" && REMOVED=true
    [[ -f "$RULES_FILE" ]] && rm -f "$RULES_FILE" && REMOVED=true
    [[ -f "$LEGACY_RULES_FILE" ]] && rm -f "$LEGACY_RULES_FILE" && REMOVED=true
    [[ -f "$SUDOERS_FILE_LEGACY" ]] && rm -f "$SUDOERS_FILE_LEGACY" && REMOVED=true
    [[ -f "$SUDOERS_FILE" ]] && rm -f "$SUDOERS_FILE" && REMOVED=true
    [[ -f "$WRAPPER_FILE" ]] && rm -f "$WRAPPER_FILE" && REMOVED=true

    $REMOVED && return 0 || return 1
}

function disable_automount() {
    local configured=false
    local pcmanfm_conf=""

    if [[ -f "/etc/xdg/pcmanfm/default/pcmanfm.conf" ]]; then
        pcmanfm_conf="/etc/xdg/pcmanfm/default/pcmanfm.conf"
        if ! grep -q "^\[volume\]" "$pcmanfm_conf"; then
            echo "[volume]" >>"$pcmanfm_conf"
        fi
        for key in mount_on_startup mount_removable autorun; do
            if grep -q "^$key=" "$pcmanfm_conf"; then
                sed -i "s/^$key=.*/$key=0/" "$pcmanfm_conf"
            else
                echo "$key=0" >>"$pcmanfm_conf"
            fi
        done
        configured=true
        info "Auto mount Disable" "System default adjusted."
    fi

    if [ -z "$USERNAME" ]; then
        local detected_user
        detected_user=$(detect_single_home_user)
        if [[ -n "$detected_user" ]]; then
            USERNAME="$detected_user"
            info "Auto mount Disable" "Automatically detected username: $USERNAME"
        else
            warn "Auto mount Disable" "No username detected."
        fi
    fi

    if [ -n "$USERNAME" ]; then
        local xdg_config="${XDG_CONFIG_HOME:-/home/$USERNAME/.config}"
        local config_base="$xdg_config/pcmanfm"
        local profile_folder=""

        if [[ -d "$config_base" ]]; then
            profile_folder=$(find "$config_base" -mindepth 1 -maxdepth 1 -type d | head -n 1)
        fi

        if [[ -n "$profile_folder" ]]; then
            pcmanfm_conf="$profile_folder/pcmanfm.conf"
            if [[ -f "$pcmanfm_conf" ]]; then
                if ! grep -q "^\[volume\]" "$pcmanfm_conf"; then
                    echo "[volume]" >>"$pcmanfm_conf"
                fi
                for key in mount_on_startup mount_removable autorun; do
                    if grep -q "^$key=" "$pcmanfm_conf"; then
                        sed -i "s/^$key=.*/$key=0/" "$pcmanfm_conf"
                    else
                        echo "$key=0" >>"$pcmanfm_conf"
                    fi
                done
                chown "$USERNAME:$USERNAME" "$pcmanfm_conf" 2>/dev/null
                configured=true
                info "Auto mount Disable" "User config adjusted."
            fi
        fi
    fi

    if $configured; then
        return 0
    else
        return 1
    fi
}

function set_usb_sync() {
    if whiptail --title "USB Sync" \
        --yesno "Setup USB Sync policy?\n\nInstalls Polkit rules for udisksctl and a sudoers wrapper for mount/umount as www-data.\nAlso tries to disable desktop auto-mount to avoid permission conflicts.\nUSB Sync is enabled in the Admin panel." \
        12 60; then

        create_polkit_usb_rule || warn "Polkit USB rule could not be created; udisksctl may still need manual policy."
        install_usb_sudoers || warn "USB sudoers rule could not be installed; sudo mount fallbacks may fail."
        if disable_automount; then
            confirm "USB Sync" "USB Sync policy and auto-mount adjustments applied."
        else
            confirm "USB Sync" "USB Sync Polkit/sudoers applied; no pcmanfm volume config found to adjust auto-mount."
        fi

    else
        if remove_polkit_usb_rule; then
            confirm "USB Sync" "USB Sync policy removed."
        else
            confirm "USB Sync" "No USB Sync policy file found to remove."
        fi
    fi
}

# UI
function hide_mouse() {
    if is_wayland_env; then
        if [ -f "/usr/share/icons/PiXflat/cursors/left_ptr" ]; then
            mv /usr/share/icons/PiXflat/cursors/left_ptr /usr/share/icons/PiXflat/cursors/left_ptr.bak
            confirm "Hide mouse" "Mouse cursor hidden for Wayland by backing up 'left_ptr' icon."
        elif [ -f "/usr/share/icons/PiXtrix/cursors/left_ptr" ]; then
            mv /usr/share/icons/PiXtrix/cursors/left_ptr /usr/share/icons/PiXtrix/cursors/left_ptr.bak
            confirm "Hide mouse" "Mouse cursor hidden for Wayland by backing up 'left_ptr' icon."
        else
            confirm "Hide mouse" "Cursor already hidden or 'left_ptr' icon not found."
        fi
    else

        local lxde_autostart_file="/etc/xdg/lxsession/LXDE-pi/autostart"
        if [ ! -f "$lxde_autostart_file" ]; then
            confirm "Hide mouse" "Aborting. LXDE-pi autostart not found."
            return 1
        fi

        if ! install_package "unclutter"; then
            confirm "Hide mouse" "Aborting. Can not install unclutter."
            return 2
        fi

        # Remove existing Photobooth-related configurations to avoid duplicates
        sed -i '/# Photobooth/,/# Photobooth End/d' "$lxde_autostart_file"

        # Append new settings to autostart
        cat >>"$lxde_autostart_file" <<EOF
# Photobooth
# Turn off display power management system
@xset -dpms
# Turn off screen blanking
@xset s noblank
# Turn off screen saver
@xset s off
# Hide mouse cursor after 3 seconds of inactivity
@unclutter -idle 3
# Photobooth End
EOF

        confirm "Hide mouse" "Mouse cursor hidden and power management settings applied in LXDE autostart."
    fi

    return 0
}

function restore_mouse() {
    if is_wayland_env; then
        # Restore the cursor icon in Wayland
        if [ -f "/usr/share/icons/PiXflat/cursors/left_ptr.bak" ]; then
            mv /usr/share/icons/PiXflat/cursors/left_ptr.bak /usr/share/icons/PiXflat/cursors/left_ptr
            confirm "Show mouse" "Mouse cursor restored for Wayland by restoring 'left_ptr' icon."
        elif [ -f "/usr/share/icons/PiXtrix/cursors/left_ptr.bak" ]; then
            mv /usr/share/icons/PiXtrix/cursors/left_ptr.bak /usr/share/icons/PiXtrix/cursors/left_ptr
            confirm "Show mouse" "Mouse cursor restored for Wayland by restoring 'left_ptr' icon."
        else
            confirm "Show mouse" "Backup of 'left_ptr' icon not found. Mouse cursor may already be restored."
        fi
    else
        if ! remove_package "unclutter"; then
            confirm "Show mouse" "Failed to uninstall unclutter!"
        fi

        local lxde_autostart_file="/etc/xdg/lxsession/LXDE-pi/autostart"
        if [ ! -f "$lxde_autostart_file" ]; then
            confirm "Show mouse" "Aborting. LXDE-pi autostart not found."
            return 1
        fi

        # Remove Photobooth-specific entries from LXDE autostart
        sed -i '/# Photobooth/,/# Photobooth End/d' /etc/xdg/lxsession/LXDE-pi/autostart
        confirm "Show mouse" "Mouse cursor settings restored in LXDE autostart."
    fi

    return 0
}


function apache_webserver() {
    info "Webserver" "Installing Apache Webserver and dependencies..."

    if ! install_packages "${APACHE_PACKAGES[@]}"; then
        error "Failed to install required apache2 packages. Aborting Apache Webserver installation."
        return 1
    fi

    if [[ "$HAS_SYSTEMD" == true ]] && ! systemctl is-active --quiet "apache2"; then
        if ! systemctl enable --now apache2 &>/dev/null; then
            warn "Failed to enable and start Apache Webserver."
            return 2
        fi
    fi

    info "Webserver" "Apache Webserver installed and running successfully."

    return 0
}

function configure_nodejs_version() {
    if uses_legacy_node; then
        NODEJS_MAJOR="20"
        NODEJS_MINOR="15"
    else
        NODEJS_MAJOR="24"
        NODEJS_MINOR="0"
    fi
}

function check_nodejs() {
    local node_version major minor target_label
    local -a ver
    configure_nodejs_version
    target_label="${RELEASE_TAG:-$BRANCH}"
    node_version=$(node -v 2>/dev/null || echo "0")
    IFS=. read -r -a ver <<<"${node_version#v}"
    major=${ver[0]:-}
    minor=${ver[1]:-0}

    if uses_legacy_node; then
        info "Node.js" "Legacy target '${target_label}' requires Node.js v$NODEJS_MAJOR.x (>= v$NODEJS_MAJOR.$NODEJS_MINOR)."
    else
        info "Node.js" "Node.js on Photobooth requires v$NODEJS_MAJOR.$NODEJS_MINOR or newer."
    fi
    info "Node.js" "Found Node.js $node_version."

    if [[ -z "$node_version" || "$node_version" == "0" ]]; then
        info "Node.js" "Node.js is not installed."
        return 2
    fi

    minor="${minor%%[-+]*}"
    if [[ ! "$major" =~ ^[0-9]+$ || ! "$minor" =~ ^[0-9]+$ ]]; then
        warn "Could not parse Node.js version '$node_version'."
        return 1
    fi

    # Legacy 4.x targets (stable4 / v4.*) depend on native onoff/epoll@4.0.2 and require Node.js 20.x.
    if uses_legacy_node && (( 10#$major > 10#$NODEJS_MAJOR )); then
        warn "Legacy target '${target_label}' requires Node.js v$NODEJS_MAJOR.x; switching from $node_version."
        return 3
    fi

    # Accept the target LTS release and newer major versions without downgrading
    if (( 10#$major > 10#$NODEJS_MAJOR )) || (( 10#$major == 10#$NODEJS_MAJOR && 10#$minor >= 10#$NODEJS_MINOR )); then
        info "Node.js" "Node.js $node_version matches our requirements."
        return 0
    else
        warn "Node.js version too low. Update required."
        return 1
    fi
}

function update_nodejs() {
    local nodesource_gpg="/etc/apt/keyrings/nodesource.gpg"
    local nodesource_list="/etc/apt/sources.list.d/nodesource.list"
    local nodesource_pin="/etc/apt/preferences.d/nodesource"
    local nodesource_key_tmp=""
    local nodesource_gpg_tmp=""
    local nodesource_list_tmp=""
    local nodesource_pin_tmp=""
    local nodesource_gpg_bak=""
    local nodesource_list_bak=""
    local nodesource_pin_bak=""
    local pkg=""
    local bin=""
    local installed_node_ver=""
    local installed_major=""
    local installed_minor=""
    local cmd_output=""
    local nodesource_update_failed=false
    local -a installed_ver_parts=()
    local -a pkgs_to_purge=()

    info "Node.js" "Configuring NodeSource repository for Node.js ${NODEJS_MAJOR}.x."
    if ! cmd_output=$(apt-get -qq install -y ca-certificates curl gnupg 2>&1); then
        log_command_output "apt-get install NodeSource prerequisites output" "$cmd_output"
        error "Failed to install prerequisites for NodeSource repository."
        return 1
    fi
    if ! install -d -m 0755 /etc/apt/keyrings /etc/apt/preferences.d; then
        error "Failed to create APT keyring/preferences directories."
        return 1
    fi
    if ! nodesource_key_tmp="$(mktemp)" \
        || ! nodesource_gpg_tmp="$(mktemp)" \
        || ! nodesource_list_tmp="$(mktemp)" \
        || ! nodesource_pin_tmp="$(mktemp)"; then
        rm -f "${nodesource_key_tmp:-}" "${nodesource_gpg_tmp:-}" "${nodesource_list_tmp:-}" "${nodesource_pin_tmp:-}"
        error "Failed to create temporary files for NodeSource repository setup."
        return 1
    fi
    if ! curl -fsSL https://deb.nodesource.com/gpgkey/nodesource-repo.gpg.key -o "$nodesource_key_tmp" >/dev/null 2>&1 \
        || [[ ! -s "$nodesource_key_tmp" ]] \
        || ! gpg --batch --yes --dearmor -o "$nodesource_gpg_tmp" "$nodesource_key_tmp" >/dev/null 2>&1 \
        || ! gpg --batch --show-keys "$nodesource_gpg_tmp" >/dev/null 2>&1 \
        || ! chown root:root "$nodesource_gpg_tmp" \
        || ! chmod 0644 "$nodesource_gpg_tmp"; then
        rm -f "$nodesource_key_tmp" "$nodesource_gpg_tmp" "$nodesource_list_tmp" "$nodesource_pin_tmp"
        error "Failed to download or verify NodeSource GPG key."
        return 1
    fi
    rm -f "$nodesource_key_tmp"

    if ! printf 'deb [signed-by=%s] https://deb.nodesource.com/node_%s.x nodistro main\n' "$nodesource_gpg" "$NODEJS_MAJOR" > "$nodesource_list_tmp" \
        || ! chown root:root "$nodesource_list_tmp" \
        || ! chmod 0644 "$nodesource_list_tmp"; then
        rm -f "$nodesource_gpg_tmp" "$nodesource_list_tmp" "$nodesource_pin_tmp"
        error "Failed to prepare NodeSource repository list."
        return 1
    fi

    # Pin NodeSource nodejs above distro packages (e.g. Ubuntu 26.04 ships 22.x while stable4 needs 20.x).
    if ! printf 'Package: nodejs\nPin: origin deb.nodesource.com\nPin-Priority: 1001\n' > "$nodesource_pin_tmp" \
        || ! chown root:root "$nodesource_pin_tmp" \
        || ! chmod 0644 "$nodesource_pin_tmp"; then
        rm -f "$nodesource_gpg_tmp" "$nodesource_list_tmp" "$nodesource_pin_tmp"
        error "Failed to prepare NodeSource APT pin file."
        return 1
    fi

    if [[ -f "$nodesource_gpg" ]]; then
        if ! nodesource_gpg_bak="$(mktemp)" || ! cp -p "$nodesource_gpg" "$nodesource_gpg_bak"; then
            rm -f "$nodesource_gpg_tmp" "$nodesource_list_tmp" "$nodesource_pin_tmp" "${nodesource_gpg_bak:-}"
            error "Failed to back up existing NodeSource GPG key."
            return 1
        fi
    fi
    if [[ -f "$nodesource_list" ]]; then
        if ! nodesource_list_bak="$(mktemp)" || ! cp -p "$nodesource_list" "$nodesource_list_bak"; then
            rm -f "$nodesource_gpg_tmp" "$nodesource_list_tmp" "$nodesource_pin_tmp" "${nodesource_gpg_bak:-}" "${nodesource_list_bak:-}"
            error "Failed to back up existing NodeSource repository list."
            return 1
        fi
    fi
    if [[ -f "$nodesource_pin" ]]; then
        if ! nodesource_pin_bak="$(mktemp)" || ! cp -p "$nodesource_pin" "$nodesource_pin_bak"; then
            rm -f "$nodesource_gpg_tmp" "$nodesource_list_tmp" "$nodesource_pin_tmp" "${nodesource_gpg_bak:-}" "${nodesource_list_bak:-}" "${nodesource_pin_bak:-}"
            error "Failed to back up existing NodeSource APT pin file."
            return 1
        fi
    fi

    if mv "$nodesource_gpg_tmp" "$nodesource_gpg" \
        && mv "$nodesource_list_tmp" "$nodesource_list" \
        && mv "$nodesource_pin_tmp" "$nodesource_pin"; then
        if ! cmd_output=$(apt-get -qq update 2>&1); then
            log_command_output "apt-get update (NodeSource) output" "$cmd_output"
            nodesource_update_failed=true
        fi
    else
        nodesource_update_failed=true
    fi

    if [[ "$nodesource_update_failed" == true ]]; then
        rm -f "$nodesource_gpg_tmp" "$nodesource_list_tmp" "$nodesource_pin_tmp"
        if [[ -n "$nodesource_gpg_bak" && -f "$nodesource_gpg_bak" ]]; then
            mv "$nodesource_gpg_bak" "$nodesource_gpg" || rm -f "$nodesource_gpg_bak"
        else
            rm -f "$nodesource_gpg"
        fi
        if [[ -n "$nodesource_list_bak" && -f "$nodesource_list_bak" ]]; then
            mv "$nodesource_list_bak" "$nodesource_list" || rm -f "$nodesource_list_bak"
        else
            rm -f "$nodesource_list"
        fi
        if [[ -n "$nodesource_pin_bak" && -f "$nodesource_pin_bak" ]]; then
            mv "$nodesource_pin_bak" "$nodesource_pin" || rm -f "$nodesource_pin_bak"
        else
            rm -f "$nodesource_pin"
        fi
        error "Failed to configure NodeSource repository or run apt-get update."
        return 1
    fi
    rm -f "${nodesource_gpg_bak:-}" "${nodesource_list_bak:-}" "${nodesource_pin_bak:-}"

    info "Node.js update" "Removing old Node.js packages if installed."
    while IFS= read -r pkg; do
        [[ -n "$pkg" ]] && pkgs_to_purge+=("$pkg")
    done < <(dpkg-query -W -f='${Status} ${Package}\n' nodejs nodejs-doc npm 'libnode[0-9]*' libnode-dev 2>/dev/null | awk '$1 != "hold" && $3 != "not-installed" {print $4}' | sort -u)
    if [[ "${#pkgs_to_purge[@]}" -gt 0 ]]; then
        if ! cmd_output=$(apt-get -qq purge -y "${pkgs_to_purge[@]}" 2>&1); then
            log_command_output "apt-get purge Node.js output" "$cmd_output"
            error "Failed to purge old Node.js packages: ${pkgs_to_purge[*]}."
            return 1
        fi
        if ! cmd_output=$(apt-get -qq autoremove --purge -y 2>&1); then
            log_command_output "apt-get autoremove Node.js output" "$cmd_output"
            warn "apt-get autoremove reported an error after purging old Node.js packages."
        fi
    fi
    for bin in node npm npx; do
        if [[ -e "/usr/local/bin/$bin" || -L "/usr/local/bin/$bin" ]] && ! dpkg -S "/usr/local/bin/$bin" >/dev/null 2>&1; then
            rm -f "/usr/local/bin/$bin"
        fi
    done

    info "Node.js" "Installing Node.js v${NODEJS_MAJOR}.x."
    if ! cmd_output=$(apt-get -qq install -y nodejs 2>&1); then
        log_command_output "apt-get install nodejs output" "$cmd_output"
        error "Failed to install Node.js."
        return 1
    fi

    hash -r
    installed_node_ver="$(/usr/bin/node -v 2>/dev/null || node -v 2>/dev/null || echo "")"
    IFS=. read -r -a installed_ver_parts <<<"${installed_node_ver#v}"
    installed_major="${installed_ver_parts[0]:-}"
    installed_minor="${installed_ver_parts[1]:-0}"
    installed_minor="${installed_minor%%[-+]*}"
    if [[ ! "$installed_major" =~ ^[0-9]+$ || ! "$installed_minor" =~ ^[0-9]+$ ]] \
        || { uses_legacy_node && (( 10#$installed_major != 10#$NODEJS_MAJOR || 10#$installed_minor < 10#$NODEJS_MINOR )); } \
        || { ! uses_legacy_node && (( 10#$installed_major < 10#$NODEJS_MAJOR || (10#$installed_major == 10#$NODEJS_MAJOR && 10#$installed_minor < 10#$NODEJS_MINOR) )); }; then
        error "Installed Node.js version '${installed_node_ver:-unknown}' does not match required v${NODEJS_MAJOR}.${NODEJS_MINOR}."
        return 1
    fi

    info "Node.js" "Node.js updated successfully to $installed_node_ver."
    return 0
}

function proof_npm() {
    local min_major=9
    local min_minor=6
    local min_patch=5
    local attempt npm_version npm_core npm_major npm_minor npm_patch is_prerelease

    for attempt in 1 2; do
        npm_version=$(npm -v 2>/dev/null)
        npm_core="${npm_version%%+*}"
        is_prerelease=false
        if [[ "$npm_core" == *-* ]]; then
            is_prerelease=true
            npm_core="${npm_core%%-*}"
        fi
        IFS=. read -r npm_major npm_minor npm_patch _ <<<"$npm_core"
        npm_patch="${npm_patch:-0}"

        if [[ "$attempt" -eq 1 ]]; then
            info "npm" "Found npm version: ${npm_version:-not found}"
        fi

        if [[ "$npm_major" =~ ^[0-9]+$ && "$npm_minor" =~ ^[0-9]+$ && "$npm_patch" =~ ^[0-9]+$ ]] \
            && { (( 10#$npm_major > min_major )) \
                || (( 10#$npm_major == min_major && 10#$npm_minor > min_minor )) \
                || (( 10#$npm_major == min_major && 10#$npm_minor == min_minor && 10#$npm_patch > min_patch )) \
                || { (( 10#$npm_major == min_major && 10#$npm_minor == min_minor && 10#$npm_patch == min_patch )) && [[ "$is_prerelease" == false ]]; }; }; then
            if [[ "$attempt" -eq 1 ]]; then
                info "npm" "npm version matches our requirements."
            else
                info "npm" "npm version updated successfully to $npm_version."
            fi
            return 0
        fi

        if [[ "$attempt" -eq 1 ]]; then
            local fallback_npm_spec="npm@11"
            if uses_legacy_node; then
                fallback_npm_spec="npm@10"
            fi
            warn "npm version '${npm_version:-unknown}' does not meet the requirements (>= ${min_major}.${min_minor}.${min_patch}). Attempting to update..."
            # NodeSource nodejs bundles npm; upgrading the distro npm package would conflict with it.
            if ! dpkg-query -W -f='${Version}\n' nodejs 2>/dev/null | grep -q 'nodesource'; then
                apt-get -qq --only-upgrade install npm >/dev/null 2>&1 || warn "[WARN] Failed to upgrade npm with apt-get."
            fi
            npm install "${fallback_npm_spec}" -g >/dev/null 2>&1 || warn "[WARN] Failed to upgrade npm globally to ${fallback_npm_spec}."
            hash -r
        fi
    done

    warn "Failed to meet npm version requirements even after attempting updates."
    confirm "npm Update Error" "npm version requirements were not met. Installation may fail."
    return 1
}

function check_npm() {
    if command -v npm &>/dev/null; then
        info "npm" "npm is installed."
    else
        warn "npm is not installed. Attempting to install..."
        if ! apt-get -qq update >/dev/null 2>&1; then
            warn "Failed to run apt-get update."
            confirm "npm Installation Error" "npm could not be installed. Installation of Photobooth may fail."
            return 1
        fi
        if ! apt-get -qq install -y npm >/dev/null 2>&1; then
            warn "Failed to install npm via apt-get."
            confirm "npm Installation Error" "npm could not be installed. Installation of Photobooth may fail."
            return 1
        fi
    fi

    if ! proof_npm; then
        return 1
    fi

    return 0
}

function check_python() {
    PYTHON_VERSION=$(python3 --version 2>&1 || echo "Python not found")
    info "Python" "Python version: $PYTHON_VERSION"

    if [[ "$PYTHON_VERSION" == "Python not found" ]]; then
        error "Python3 is not installed. Please install Python3 to ensure compatibility."
        return 2
    fi

    PYTHON_MAJOR_VERSION=$(python3 -c "import sys; print(sys.version_info.major)" 2>/dev/null)
    PYTHON_MINOR_VERSION=$(python3 -c "import sys; print(sys.version_info.minor)" 2>/dev/null)

    if [[ -z "$PYTHON_MAJOR_VERSION" || -z "$PYTHON_MINOR_VERSION" ]]; then
        error "Unable to detect Python version."
        return 3
    fi

    if [ "$PYTHON_MAJOR_VERSION" -eq 3 ] && [ "$PYTHON_MINOR_VERSION" -ge 12 ]; then
        info "Python" "Python version is 3.12 or newer. Installing python3-setuptools (python3-distutils was removed)..."

        if apt-get -qq install python3-setuptools -y >/dev/null 2>&1; then
            info "Python" "python3-setuptools installed successfully."
        else
            warn "Installation of python3-setuptools failed. Photobooth installation might continue, but could encounter issues."
        fi
    else
        info "Python" "Python version is older than 3.12. No need to install distutils separately."
    fi

    return 0
}

# Printer setup
function restart_cups() {
    if /etc/init.d/cups restart >/dev/null 2>&1; then
        info "CUPS Service" "Restarted CUPS service successfully."
        return 0
    else
        warn "Failed to restart the CUPS service."
        return 2
    fi
}

function cups_enable_remote_any() {
    if cupsctl --remote-any >/dev/null 2>&1; then
        info "CUPS Remote Print" "Enabled printing from any address."
        restart_cups
        return $?
    else
        warn "Failed to enable printing from any address."
        return 1
    fi
}

function cups_disable_remote_any() {
    if cupsctl --no-remote-any >/dev/null 2>&1; then
        info "CUPS Remote Print" "Disabled printing from any address."
        restart_cups
        return $?
    else
        warn "Failed to disable printing from any address."
        return 1
    fi
}

function cups_enable_share() {
    if cupsctl --share-printers >/dev/null 2>&1; then
        info "CUPS Printer Sharing" "Enabled printer sharing."
        restart_cups
        return $?
    else
        warn "Failed to enable printer sharing."
        return 1
    fi
}

function cups_disable_share() {
    if cupsctl --no-share-printers >/dev/null 2>&1; then
        info "CUPS Printer Sharing" "Disabled printer sharing."
        restart_cups
        return $?
    else
        warn "Failed to disable printer sharing."
        return 1
    fi
}

function cups_enable_remote_admin() {
    if cupsctl --remote-admin >/dev/null 2>&1; then
        info "CUPS Remote Admin" "Enabled remote administration."
        restart_cups
        return $?
    else
        warn "Failed to enable remote administration."
        return 1
    fi
}

function cups_disable_remote_admin() {
    if cupsctl --no-remote-admin >/dev/null 2>&1; then
        info "CUPS Remote Admin" "Disabled remote administration."
        restart_cups
        return $?
    else
        warn "Failed to disable remote administration."
        return 1
    fi
}

function update_php_ini() {
    local php_ini=$1
    local bu_date
    bu_date=$(date +%Y%m%d%H%M%S)

    # If no path provided OR file doesn't exist --> auto-detect
    if [ -z "$php_ini" ] || [ ! -f "$php_ini" ]; then
        if [ ! -f "$php_ini" ]; then
            warn "The file '$php_ini' does not exist. Trying to auto-detect..."
        fi
        local php_version
        php_version=$(php -r 'echo PHP_MAJOR_VERSION.".".PHP_MINOR_VERSION;')
        local php_base="/etc/php/$php_version"
        local candidates=(
            "$php_base/apache2/php.ini"
            "$php_base/fpm/php.ini"
        )

        for candidate in "${candidates[@]}"; do
            if [ -f "$candidate" ]; then
                php_ini="$candidate"
                info "PHP INI Update" "Auto-detected php.ini at '$php_ini'."
                break
            fi
        done

        if [ -z "$php_ini" ] || [ ! -f "$php_ini" ]; then
            warn "Could not locate php.ini (checked apache2 and fpm)."
            return 2
        fi
    fi

    local php_ini_bak=$php_ini$bu_date.bak

    if ! cp "$php_ini" "$php_ini_bak"; then
        error "Failed to create a backup of '$php_ini'."
        return 3
    fi
    info "PHP INI Update" "Backup of PHP INI created at '$php_ini_bak'."

    if sed -i 's/^upload_max_filesize =.*/upload_max_filesize = 64M/' "$php_ini"; then
        info "PHP INI Update" "Updated upload_max_filesize to 64M in '$php_ini'."
    else
        warn "Failed to update upload_max_filesize in '$php_ini'."
        return 4
    fi

    if sed -i 's/^post_max_size =.*/post_max_size = 64M/' "$php_ini"; then
        info "PHP INI Update" "Updated post_max_size to 64M in '$php_ini'."
    else
        warn "Failed to update post_max_size in '$php_ini'."
        return 5
    fi

    if [[ "$HAS_SYSTEMD" == true ]]; then
        if [[ "$php_ini" == *"/apache2/"* ]]; then
            systemctl restart apache2 && info "PHP INI Update" "Restarted Apache2."
        elif [[ "$php_ini" == *"/fpm/"* ]]; then
            systemctl restart php"$php_version"-fpm && info "PHP INI Update" "Restarted PHP-FPM."
        else
            warn "No service restart performed."
        fi
    fi

    return 0
}

# Preview
function setup_go2rtc_gphoto2() {
    GO2RTC_YAML_STREAM="photobooth: exec:gphoto2 --capture-movie --stdout#killsignal=2"
    GO2RTC_CAPTURE_CMD="gphoto2"
    GO2RTC_CAPTURE_ARGS="--set-config output=Off --capture-image-and-download --filename=\$1"
    GO2RTC_NOTE="don't forget to add --filename=%s."
}

function setup_go2rtc_rpicam() {
    local codec_format="$1"

    GO2RTC_YAML_STREAM="photobooth: exec:rpicam-vid -t 0 $codec_format --width 2304 --height 1296 -o -#killsignal=2"
    GO2RTC_CAPTURE_CMD="rpicam-still"
    GO2RTC_CAPTURE_ARGS="-n -q 100 -o \$1"
    GO2RTC_NOTE="don't forget to add -o %s."
}

function setup_go2rtc_libcamera() {
    local codec_format="$1"

    GO2RTC_YAML_STREAM="photobooth: exec:libcamera-vid -t 0 $codec_format --width 2304 --height 1296 -o -#killsignal=2"
    GO2RTC_CAPTURE_CMD="libcamera-still"
    GO2RTC_CAPTURE_ARGS="-n -q 100 -o \$1"
    GO2RTC_NOTE="don't forget to add -o %s."
}

function setup_go2rtc_fswebcam() {
    GO2RTC_CAPTURE_CMD="sleep 1;fswebcam"
    GO2RTC_CAPTURE_ARGS="--no-banner -d /dev/video0 -r 1280x720 \$1"
    GO2RTC_NOTE="don't forget to add %s."
    GO2RTC_YAML_STREAM="photobooth: exec:ffmpeg -hide_banner -v error -f v4l2 -input_format mjpeg -video_size 1280x720 -i /dev/video0 -c copy -f mjpeg -#killsignal=2"
}

function ask_go2rtc_version() {
    local options=()
    GO2RTC_VERSION=''
    while true; do
        for i in "${!GO2RTC_VERSIONS[@]}"; do
            options+=("$((i + 1))" "${GO2RTC_VERSIONS[i]}")
        done

        if CHOICE=$(whiptail --title "Select go2rtc Version" \
        --menu "Available go2rtc versions:" 20 60 10 \
        "${options[@]}" 3>&1 1>&2 2>&3); then
            GO2RTC_VERSION=${GO2RTC_VERSIONS[$((CHOICE - 1))]}
            info "Selected go2rtc version: $GO2RTC_VERSION"
            return 0
        else
            error "No go2rtc version selected. Aborting setup."
            return 1
        fi
    done
}

function detect_go2rtc_version() {
    local bin="" output="" go2rtc_ver=""

    if [[ -x /usr/local/bin/go2rtc ]]; then
        bin="/usr/local/bin/go2rtc"
    elif [[ -x /usr/bin/go2rtc ]]; then
        bin="/usr/bin/go2rtc"
    elif command -v go2rtc >/dev/null 2>&1; then
        bin="go2rtc"
    else
        return 1
    fi

    output=$("$bin" -version 2>&1 || true)
    go2rtc_ver=$(printf '%s\n' "$output" | grep -oP '(?:version=|go2rtc version )v?\K[0-9]+\.[0-9]+\.[0-9]+(?:[-+][A-Za-z0-9._-]+)?' | head -n 1 || true)
    if [[ -z "$go2rtc_ver" ]]; then
        return 1
    fi

    printf '%s\n' "$go2rtc_ver"
    return 0
}

function is_buggy_go2rtc_version() {
    local version="$1" core major minor patch

    if [[ -z "$version" || "$version" == *-photobooth ]]; then
        return 1
    fi

    core="${version#v}"
    core="${core%%[-+]*}"
    IFS=. read -r major minor patch _ <<< "$core"
    if [[ ! "$major" =~ ^[0-9]+$ || ! "$minor" =~ ^[0-9]+$ || ! "$patch" =~ ^[0-9]+$ ]]; then
        return 1
    fi

    (( 10#$major > 1 || (10#$major == 1 && (10#$minor > 9 || (10#$minor == 9 && 10#$patch >= 9))) ))
}

function check_go2rtc_buggy_version() {
    local installed_version
    if ! installed_version=$(detect_go2rtc_version); then
        return 0
    fi

    if ! is_buggy_go2rtc_version "$installed_version"; then
        return 0
    fi

    warn "Detected buggy upstream go2rtc ${installed_version} (AlexxIT/go2rtc#2910). Switch to 1.11.4-photobooth or 1.9.8."

    if [ "$SILENT" = true ]; then
        return 0
    fi

    if whiptail --title "Buggy go2rtc version detected" \
        --yesno "Installed go2rtc version ${installed_version} has a known camera release bug (upstream 1.9.9+, AlexxIT/go2rtc#2910).\n\nRecommended: 1.11.4-photobooth (patched fork) or 1.9.8.\n\nDo you want to switch go2rtc version now?" \
        14 72; then
        if ask_go2rtc_version; then
            if install_go2rtc "$LOCAL_ARCH" "$GO2RTC_VERSION" true; then
                confirm "go2rtc" "go2rtc switched to ${GO2RTC_VERSION}."
            else
                confirm "go2rtc" "Failed to switch go2rtc version. Check logs or see FAQ: go2rtc Troubleshooting."
            fi
        else
            confirm "go2rtc" "No version selected. See FAQ: go2rtc Troubleshooting to switch later."
        fi
    else
        confirm "go2rtc" "Keeping go2rtc ${installed_version}. You can switch later via '4 go2rtc -> 5 update or downgrade go2rtc only' (see FAQ: go2rtc Troubleshooting)."
    fi
}

function install_go2rtc() {
    local arch="${1:-}"
    local go2rtc_version="${2:-$DEFAULT_GO2RTC_VERSION}"
    local go2rtc_update_only="${3:-false}"

    if [ -z "$arch" ]; then
        arch="$(uname -m)"
    fi

    info "Install go2rtc" "Starting installation of go2rtc version ${go2rtc_version}..."

    local os
    local file
    local install_bin=false
    local installed_version
    local is_zip=false

    if [[ "$HAS_SYSTEMD" == true ]] && [[ -f /etc/systemd/system/go2rtc.service ]] && systemctl is-active --quiet go2rtc.service; then
        if ! systemctl stop go2rtc.service &>/dev/null; then
            error "Failed to stop go2rtc service."
            return 5
        fi
    fi

    if [[ -x /usr/local/bin/go2rtc || -x /usr/bin/go2rtc ]] || command -v go2rtc &>/dev/null; then
        installed_version=$(detect_go2rtc_version || true)
        if [[ -n "$installed_version" && "$installed_version" == "$go2rtc_version" ]]; then
            if [[ -f /etc/sudoers.d/020_www-data-systemctl ]]; then
                chown root:root /etc/sudoers.d/020_www-data-systemctl >/dev/null 2>&1 || warn "Failed to set owner on /etc/sudoers.d/020_www-data-systemctl."
                chmod 0440 /etc/sudoers.d/020_www-data-systemctl >/dev/null 2>&1 || warn "Failed to set permissions on /etc/sudoers.d/020_www-data-systemctl."
            fi
            info "Install go2rtc" "go2rtc version ${go2rtc_version} already installed."
            return 0
        fi
        if [[ -n "$installed_version" ]]; then
            info "Install go2rtc" "Found go2rtc version: $installed_version. Updating to version: $go2rtc_version"
        else
            warn "Install go2rtc" "Found go2rtc binary, but could not detect its version. Reinstalling version: $go2rtc_version"
        fi
    else
        if [[ "$go2rtc_update_only" == true ]]; then
            error "go2rtc not installed. Cannot update!"
            return 1
        fi
        info "Install go2rtc" "Installing go2rtc version: $go2rtc_version"
    fi

    local is_tar_gz=false
    if [[ "$OSTYPE" =~ linux ]]; then
        os="linux"
        # Use unpacked tar.gz release assets for -photobooth builds to avoid UPX startup overhead.
        if [[ "$go2rtc_version" == *-photobooth ]]; then
            is_tar_gz=true
        fi
    elif [[ "$OSTYPE" =~ darwin ]]; then
        if [[ "$go2rtc_version" == *-photobooth ]]; then
            os="darwin"
            is_tar_gz=true
        else
            os="mac"
            is_zip=true
        fi
    else
        error "Unsupported OS for go2rtc: $OSTYPE"
        return 2
    fi

    case "$arch" in
        x86_64|amd64) goarch="amd64" ;;
        i386)
            if [[ "$is_tar_gz" == true ]]; then
                goarch="386"
            else
                goarch="i386"
            fi
            ;;
        armv7l|arm) goarch="arm" ;;
        armv6l) goarch="armv6" ;;
        aarch64|arm64) goarch="arm64" ;;
        mips|mipsel)
            if [[ "$is_tar_gz" == true ]]; then
                goarch="mipsle"
            else
                goarch="mipsel"
            fi
            ;;
        *)
            error "Unsupported go2rtc architecture: $arch"
            return 3
            ;;
    esac

    extension=""
    if [[ "$is_zip" == true ]]; then
        extension=".zip"
    elif [[ "$is_tar_gz" == true ]]; then
        extension=".tar.gz"
    fi
    file="go2rtc_${os}_${goarch}${extension}"

    go2rtc_repo="AlexxIT/go2rtc"
    if [[ "$go2rtc_version" == *-photobooth ]]; then
        go2rtc_repo="reloxx13/go2rtc"
    fi

    install_bin=true

    if [[ "$install_bin" == true ]]; then
        mkdir -p /usr/local/bin
        if [[ "$is_zip" == true ]]; then
            if ! wget -qO /tmp/go2rtc.zip "https://github.com/${go2rtc_repo}/releases/download/v${go2rtc_version}/${file}" &>/dev/null; then
                error "Failed to download go2rtc zip file."
                return 4
            fi
            if ! unzip -p /tmp/go2rtc.zip go2rtc >/usr/local/bin/go2rtc; then
                error "Failed to unzip go2rtc binary."
                return 4
            fi
            rm /tmp/go2rtc.zip
        elif [[ "$is_tar_gz" == true ]]; then
            if ! wget -qO /tmp/go2rtc.tar.gz "https://github.com/${go2rtc_repo}/releases/download/v${go2rtc_version}/${file}" &>/dev/null; then
                error "Failed to download go2rtc tar.gz archive."
                return 4
            fi
            if ! tar -xzOf /tmp/go2rtc.tar.gz > /usr/local/bin/go2rtc; then
                error "Failed to extract go2rtc binary."
                rm -f /tmp/go2rtc.tar.gz
                return 4
            fi
            rm -f /tmp/go2rtc.tar.gz
        else
            if ! wget -qO /usr/local/bin/go2rtc "https://github.com/${go2rtc_repo}/releases/download/v${go2rtc_version}/${file}" &>/dev/null; then
                error "Failed to download go2rtc binary."
                return 4
            fi
        fi
        chmod +x /usr/local/bin/go2rtc
        info "Install go2rtc" "go2rtc binary installed successfully."
    fi

    if [[ -f /etc/systemd/system/go2rtc.service ]]; then
        if [[ "$HAS_SYSTEMD" == true ]]; then
            if ! systemctl start go2rtc.service &>/dev/null; then
                error "Failed to start go2rtc service."
                return 5
            fi
            if ! systemctl enable go2rtc.service &>/dev/null; then
                error "Failed to enable go2rtc service."
            fi
            info "Install go2rtc" "go2rtc service started and enabled."
        else
            mkdir -p /etc/systemd/system/multi-user.target.wants
            if [[ ! -L /etc/systemd/system/multi-user.target.wants/go2rtc.service ]]; then
                ln -s /etc/systemd/system/go2rtc.service /etc/systemd/system/multi-user.target.wants/go2rtc.service
                info "Install go2rtc" "Created symlink for go2rtc.service (systemctl not available)."
            fi
        fi
    fi

    local go2rtc_sudoers_file="/etc/sudoers.d/020_www-data-systemctl"
    if [[ -f "$go2rtc_sudoers_file" ]]; then
        if ! chown root:root "$go2rtc_sudoers_file" || ! chmod 0440 "$go2rtc_sudoers_file"; then
            error "Failed to repair permissions on $go2rtc_sudoers_file."
            return 6
        fi
    else
        info "Install go2rtc" "Creating $go2rtc_sudoers_file"
        if ! command -v visudo >/dev/null 2>&1; then
            error "visudo not found; cannot validate sudoers rule for $go2rtc_sudoers_file."
            return 6
        fi
        local go2rtc_sudoers_tmp
        local visudo_output
        if ! go2rtc_sudoers_tmp="$(mktemp)"; then
            error "Failed to create temporary sudoers file for $go2rtc_sudoers_file."
            return 6
        fi
        if ! cat >"$go2rtc_sudoers_tmp" <<'EOF' || [[ ! -s "$go2rtc_sudoers_tmp" ]]; then
# Control streaming software
www-data ALL=(ALL) NOPASSWD: /usr/bin/systemctl start go2rtc.service, /usr/bin/systemctl stop go2rtc.service
EOF
            rm -f "$go2rtc_sudoers_tmp"
            error "Failed to write temporary sudoers file for $go2rtc_sudoers_file."
            return 6
        fi
        if ! chown root:root "$go2rtc_sudoers_tmp" || ! chmod 0440 "$go2rtc_sudoers_tmp"; then
            rm -f "$go2rtc_sudoers_tmp"
            error "Failed to set permissions on temporary sudoers file for $go2rtc_sudoers_file."
            return 6
        fi
        if ! visudo_output="$(visudo -cf "$go2rtc_sudoers_tmp" 2>&1)"; then
            rm -f "$go2rtc_sudoers_tmp"
            error "Invalid sudoers file created for $go2rtc_sudoers_file: $visudo_output"
            return 6
        fi
        if ! mv "$go2rtc_sudoers_tmp" "$go2rtc_sudoers_file"; then
            rm -f "$go2rtc_sudoers_tmp"
            error "Failed to install sudoers rule at $go2rtc_sudoers_file."
            return 6
        fi
    fi

    info "Install go2rtc" "go2rtc installation complete!"
    return 0
}

function uninstall_go2rtc() {
    info "go2rtc" "Uninstalling the camera streaming service..."

    if [[ -f /etc/systemd/system/go2rtc.service ]]; then
        if [[ "$HAS_SYSTEMD" == true ]]; then
            if systemctl is-active --quiet go2rtc.service; then
                systemctl stop go2rtc.service > /dev/null 2>&1 || error "Failed to stop go2rtc.service"
            fi
            systemctl disable go2rtc.service &>/dev/null || error "Failed to disable go2rtc.service"
            systemctl daemon-reload &>/dev/null || error "Failed to reload systemd daemon"
        else
            # Remove symlink for chroot / systemd not available
            SYMLINK="/etc/systemd/system/multi-user.target.wants/go2rtc.service"
            if [[ -L "$SYMLINK" ]]; then
                rm -f "$SYMLINK" && info "Removed symlink $SYMLINK"
            fi
        fi

        rm -f /etc/systemd/system/go2rtc.service || error "Failed to remove /etc/systemd/system/go2rtc.service"
    fi

    rm -f /etc/go2rtc.yaml || error "Failed to remove /etc/go2rtc.yaml"
    rm -f /usr/local/bin/go2rtc || error "Failed to remove /usr/local/bin/go2rtc"
    rm -f /usr/local/bin/capture || error "Failed to remove /usr/local/bin/capture"
    rm -f /etc/sudoers.d/020_www-data-systemctl || error "Failed to remove /etc/sudoers.d/020_www-data-systemctl"

    info "go2rtc" "Uninstallation complete!"
}

function go2rtc_config() {
    local backend="$1"
    local codec_format="$2"
    local create_capture_wrapper=true create_go2rtc_cfg=true

    if [[ -z "$backend" ]]; then
        error "go2rtc config" "No backend specified (gphoto2, rpicam, libcamera, fswebcam)."
        return 1
    fi
    if [[ -z "$codec_format" ]]; then
        codec_format=""
    fi

    case "$backend" in
        gphoto2)
            setup_go2rtc_gphoto2
            ;;
        rpicam)
            setup_go2rtc_rpicam "$codec_format"
            ;;
        libcamera)
            setup_go2rtc_libcamera "$codec_format"
            ;;
        fswebcam)
            setup_go2rtc_fswebcam
            ;;
        *)
            error "go2rtc config" "Unknown backend: $backend"
            return 1
            ;;
    esac

    if [[ -f "/etc/go2rtc.yaml" ]]; then
        if [[ "$SILENT" == true ]]; then
            create_go2rtc_cfg=true
            info "go2rtc config" "Silent mode: Recreating go2rtc configuration at /etc/go2rtc.yaml"
        else
            if ! whiptail --yesno "go2rtc configuration file exists. Recreate it?" 10 60; then
                create_go2rtc_cfg=false
                error "Skipping go2rtc configuration..."
            fi
        fi
    fi

    if [[ "$create_go2rtc_cfg" == true ]]; then
        info "go2rtc config" "Creating go2rtc configuration at /etc/go2rtc.yaml"
        cat >/etc/go2rtc.yaml <<EOF
---
streams:
  $GO2RTC_YAML_STREAM
log:
  exec: trace
EOF
    fi

    if [[ ! -f /etc/systemd/system/go2rtc.service ]]; then
        info "go2rtc service" "Creating go2rtc systemd service."
        cat >/etc/systemd/system/go2rtc.service <<EOF
[Unit]
Description=go2rtc streaming software
[Service]
User=www-data
ExecStart=/usr/local/bin/go2rtc -config /etc/go2rtc.yaml
KillMode=process
KillSignal=SIGINT
[Install]
WantedBy=multi-user.target
EOF
        if [[ "$HAS_SYSTEMD" == true ]]; then
            systemctl daemon-reload > /dev/null 2>&1
            if systemctl enable --now go2rtc.service > /dev/null 2>&1; then
                info "go2rtc service" "go2rtc service is now active."
            else
                error "Failed to enable or start go2rtc service."
            fi
        else
            mkdir -p /etc/systemd/system/multi-user.target.wants
            ln -sf /etc/systemd/system/go2rtc.service /etc/systemd/system/multi-user.target.wants/go2rtc.service
            info "go2rtc service" "Systemd not available. Created symlink for future enablement."
        fi
    fi

    if [[ -f "/usr/local/bin/capture" ]]; then
        if [[ "$SILENT" == true ]]; then
            create_capture_wrapper=true
            info "go2rtc wrapper" "Silent mode: Recreating go2rtc capture script."
        else
            if ! whiptail --yesno "Capture script exists. Recreate it?" 10 60; then
                create_capture_wrapper=false
                error "Skipping capture script..."
            fi
        fi
    fi

    if [[ "$create_capture_wrapper" == true ]]; then
        info "go2rtc wrapper" "Creating capture script."
        cat >/usr/local/bin/capture <<EOF
#!/bin/bash
if [[ \$1 =~ -h|--help ]]; then
  cat <<HELP
This script stops go2rtc, runs $GO2RTC_CAPTURE_CMD and starts go2rtc again.
You can use it in your photobooth as capture command.
Usage:
    capture <filename> [or all required $GO2RTC_CAPTURE_CMD arguments]
In photobooth, usually 'capture %s' is enough. But if you want to use a more complex command,
$GO2RTC_NOTE
HELP
  exit 0
fi
if [[ \$# -eq 1 ]]; then
    args="$GO2RTC_CAPTURE_ARGS"
elif [[ \$# -gt 1 ]]; then
    args="\$@"
fi
if systemctl cat go2rtc.service >/dev/null; then
    HAS_GO2RTC=1
fi
[[ -n "\$HAS_GO2RTC" ]] && sudo systemctl stop go2rtc.service
$GO2RTC_CAPTURE_CMD \$args
[[ -n "\$HAS_GO2RTC" ]] && nohup sudo systemctl start go2rtc.service >/dev/null 2>&1 &

EOF
        chmod +x /usr/local/bin/capture
    fi

    info "go2rtc" "Configuration complete!"
    return 0
}

function add_cameracontrol_cronjob() {
    if ! check_installfolderpath; then
        return 1
    fi

    local cron_job="@reboot /usr/bin/python3 \"$INSTALLFOLDERPATH/api/cameracontrol.py\" -b"
    local current_crontab

    current_crontab=$(sudo -u www-data crontab -l 2>/dev/null)

    if echo "$current_crontab" | grep -qF "$cron_job"; then
        info "Cron job" "Cron job already exists."
    else
        if (echo "$current_crontab"; echo "$cron_job") | sudo -u www-data crontab -; then
            info "Cron job" "Cron job added to start cameracontrol.py at boot in bsm mode as www-data user"
        else
            error "Failed to add cron job."
            return 1
        fi
    fi

    return 0
}

function remove_cameracontrol_cronjob() {
    local current_crontab
    current_crontab=$(sudo -u www-data crontab -l 2>/dev/null) || return 1

    [[ -z "$current_crontab" ]] && return 2

    echo "$current_crontab" | grep -v -E '/var/www/html/api/cameracontrol.py|/var/www/html/photobooth/api/cameracontrol.py' | sudo -u www-data crontab - >/dev/null 2>&1 || return 3

    return 0
}

function create_ffmpeg_webcam_service() {
    if ! check_installfolderpath; then
        return 1
    fi

    if ! cat >/etc/systemd/system/ffmpeg-webcam.service <<EOF
[Unit]
Description=ffmpeg webcam service
After=network.target

[Service]
Type=simple
Restart=on-failure
ExecStart=/usr/bin/python3 "$INSTALLFOLDERPATH/api/cameracontrol.py" --forceRecreateCam
ExecStop=/usr/bin/python3 "$INSTALLFOLDERPATH/api/cameracontrol.py" --exit

[Install]
WantedBy=multi-user.target
EOF
    then
        return 1
    fi

    if [[ "$HAS_SYSTEMD" == true ]]; then
        if ! systemctl daemon-reload >/dev/null 2>&1; then
            return 2
        fi
        if ! systemctl enable --now ffmpeg-webcam.service >/dev/null 2>&1; then
            return 3
        fi
    else
        mkdir -p /etc/systemd/system/multi-user.target.wants
        if ! ln -sf /etc/systemd/system/ffmpeg-webcam.service \
                    /etc/systemd/system/multi-user.target.wants/ffmpeg-webcam.service; then
            return 4
        fi
    fi

    return 0
}

function remove_ffmpeg_webcam_service() {
    if [[ -f /etc/systemd/system/ffmpeg-webcam.service ]]; then
        if [[ "$HAS_SYSTEMD" == true ]]; then
            if ! systemctl disable --now ffmpeg-webcam.service >/dev/null 2>&1; then
                return 1
            fi
            if ! rm -f /etc/systemd/system/ffmpeg-webcam.service >/dev/null 2>&1; then
                return 2
            fi
            if ! systemctl daemon-reload >/dev/null 2>&1; then
                return 3
            fi
        else
            local symlink="/etc/systemd/system/multi-user.target.wants/ffmpeg-webcam.service"
            if [[ -L "$symlink" ]] && ! rm -f "$symlink"; then
                return 4
            fi
            if ! rm -f /etc/systemd/system/ffmpeg-webcam.service; then
                return 5
            fi
        fi
    fi

    if [[ -f /usr/ffmpeg-webcam.sh ]]; then
        if ! rm -f /usr/ffmpeg-webcam.sh >/dev/null 2>&1; then
            return 6
        fi
    fi

    return 0
}

function setup_gphoto_webcam() {
    if ! mkdir -p /etc/modules-load.d /etc/modprobe.d >/dev/null 2>&1; then
        return 1
    fi

    if ! echo "v4l2loopback" >/etc/modules-load.d/v4l2loopback.conf; then
        return 2
    fi

    if ! cat >/etc/modprobe.d/v4l2loopback.conf <<EOF
options v4l2loopback exclusive_caps=1 card_label="GPhoto2 Webcam"
blacklist bcm2835-isp
EOF
    then
        return 3
    fi

    if ! modprobe v4l2loopback exclusive_caps=1 card_label="GPhoto2 Webcam" >/dev/null 2>&1; then
        return 4
    fi

    if lsmod | grep -q "bcm2835-isp"; then
        if rmmod bcm2835-isp; then
            info "gphoto2 webcam" "Removed bcm2835-isp kernel module."
        else
            return 5
        fi
    else
        info "gphoto2 webcam" "bcm2835-isp kernel module is not currently loaded."
    fi

    return 0
}

function remove_gphoto_webcam() {
    local error_count=0

    info "gphoto2 webcam" "Removing gphoto2 webcam setup..."

    if [[ -f /etc/modprobe.d/v4l2loopback.conf ]]; then
        if rm /etc/modprobe.d/v4l2loopback.conf; then
            info "gphoto2 webcam" "Removed v4l2loopback configuration file."
        else
            error "Failed to remove v4l2loopback configuration file."
            ((error_count++))
        fi
    else
        info "gphoto2 webcam" "No v4l2loopback configuration file found to remove."
    fi

    if lsmod | grep -q "v4l2loopback"; then
        if rmmod v4l2loopback; then
            info "gphoto2 webcam" "Removed v4l2loopback kernel module."
        else
            error "Failed to remove v4l2loopback module. It might still be in use."
            ((error_count++))
        fi
    else
        info "gphoto2 webcam" "v4l2loopback kernel module is not currently loaded."
    fi

    remove_ffmpeg_webcam_service
    case $? in
        0)
            info "FFmpeg webcam service" "FFmpeg services cleaned successfully."
            ;;
        1)
            error "Failed to disable the FFmpeg webcam service."
            ((error_count++))
            ;;
        2)
            error "Failed to remove the FFmpeg webcam service file."
            ((error_count++))
            ;;
        3)
            error "Failed to reload the systemd daemon."
            ((error_count++))
            ;;
        4)
            error "Failed to remove the FFmpeg webcam symlink (non-systemd)."
            ((error_count++))
            ;;
        5)
            error "Failed to remove the FFmpeg webcam service file (non-systemd)."
            ((error_count++))
            ;;
        6)
            error "Failed to remove the ffmpeg-webcam.sh script."
            ((error_count++))
            ;;
    esac

    remove_cameracontrol_cronjob
    case $? in
        0)
            info "Cron job" "Cron job removed successfully."
            ;;
        1)
            error "Failed to retrieve the crontab."
            ((error_count++))
            ;;
        2)
            info "Cron job" "No existing cron job to remove."
            ;;
        3)
            error "Failed to update the crontab."
            ((error_count++))
            ;;
    esac

    info "gphoto2 webcam" "gphoto2 webcam setup removal completed."
    return $error_count
}

# Rembg
function rembg_install() {
    local script_dir="/var/www/rembg"
    local venv_dir="$script_dir/rembg_venv"

    mkdir -p "$script_dir"
    chown -R www-data:www-data "$script_dir"

    info "Rembg" "Installing dependencies..."
    if command -v apt >/dev/null 2>&1; then
        if ! install_packages "${REMBG_PACKAGES[@]}"; then
            return 1
        fi
    else
        error "Rembg: Unsupported package manager."
        return 2
    fi

    rm -rf "${venv_dir:?}"

    info "Rembg" "Creating virtual environment..."
    sudo -u www-data bash -lc 'python3 -m venv "$1"' _ "$venv_dir" || return 3

    local venv_py="$venv_dir/bin/python"

    info "Rembg" "Upgrading pip..."
    sudo -u www-data bash -lc "'$venv_py' -m pip install --upgrade pip >/dev/null 2>&1" || return 4

    info "Rembg" "Installing Python dependencies..."
    local pkg
    for pkg in "${REMBG_PIP_PACKAGES[@]}"; do
        sudo -u www-data bash -lc "'$venv_py' -m pip install \"$pkg\" >/dev/null 2>&1" || return 5
    done

    info "Rembg" "Installing systemd service..."
    cat >/etc/systemd/system/rembg.service <<EOF
[Unit]
Description=Rembg Background Removal Service
After=network.target

[Service]
Type=simple
User=www-data
WorkingDirectory=$script_dir
ExecStart=$venv_dir/bin/rembg s --host 0.0.0.0 --port 7000 --log_level info
Restart=always
RestartSec=3

[Install]
WantedBy=multi-user.target
EOF

    if [[ "$HAS_SYSTEMD" == true ]]; then
        systemctl daemon-reload >/dev/null 2>&1
        systemctl enable rembg.service >/dev/null 2>&1 || return 6
        systemctl start rembg.service >/dev/null 2>&1 || return 7

    else
        local symlink="/etc/systemd/system/multi-user.target.wants/rembg.service"

        if [[ -L "$symlink" ]]; then
            rm -f "$symlink" && info "Rembg" "Removed old symlink: $symlink"
        fi

        if [[ -d "/etc/systemd/system/multi-user.target.wants" ]]; then
            ln -s ../rembg.service "$symlink" \
            && info "Rembg" "Created symlink: $symlink"
        else
            info "Rembg" "Symlink directory missing, skipping manual enable."
        fi
    fi

    confirm "Rembg Installation" "Rembg installed successfully."
    return 0
}

function rembg_remove() {
    local script_dir="/var/www/rembg"

    if [[ "$HAS_SYSTEMD" == true ]]; then
        if systemctl is-active --quiet rembg.service 2>/dev/null; then
            systemctl stop rembg.service >/dev/null 2>&1 || true
        fi

        if systemctl is-enabled --quiet rembg.service 2>/dev/null; then
            systemctl disable rembg.service >/dev/null 2>&1 || true
        fi
        systemctl daemon-reload >/dev/null 2>&1

    else
        local SYMLINK="/etc/systemd/system/multi-user.target.wants/rembg.service"

        [[ -L "$SYMLINK" ]] && rm -f "$SYMLINK"
    fi

    rm -f /etc/systemd/system/rembg.service
    rm -rf "${script_dir:?}"
    if [[ -n "$INSTALLFOLDERPATH" && -d "$INSTALLFOLDERPATH/rembg" ]]; then
        rm -rf "${INSTALLFOLDERPATH:?}/rembg"
    fi

    confirm "Rembg Removal" "Rembg and its service were removed."
    return 0
}

# Installation / update functions

function check_git_install() {
    if photobooth_installed; then
        if ! cd "$INSTALLFOLDERPATH"; then
            confirm "GitHub check" "Failed to navigate to $INSTALLFOLDERPATH. Please check the path."
            GIT_INSTALLED=false
            return 1
        fi
        if [ "$(sudo -u www-data git rev-parse --is-inside-work-tree 2>/dev/null)" = true ]; then
            info "GitHub check" "Photobooth installed via git."
            GIT_INSTALLED=true
            return 0
        else
            info "GitHub check" "Not a git Installation."
            GIT_INSTALLED=false
            return 2
        fi
    else
        info "GitHub check" "Photobooth installation not found."
        GIT_INSTALLED=false
        return 3
    fi
}

function check_remote_sha() {
    local json_data
    local commit_sha=""

    if [[ -n "$RELEASE_TAG" ]]; then
        local ls_output peeled_sha direct_sha
        ls_output=$(git ls-remote --tags https://github.com/PhotoboothProject/photobooth.git "refs/tags/${RELEASE_TAG}" "refs/tags/${RELEASE_TAG}^{}" 2>/dev/null)
        peeled_sha=$(printf '%s\n' "$ls_output" | awk -v ref="refs/tags/${RELEASE_TAG}^{}" '$2 == ref { print $1; exit }')
        direct_sha=$(printf '%s\n' "$ls_output" | awk -v ref="refs/tags/${RELEASE_TAG}" '$2 == ref { print $1; exit }')
        commit_sha="${peeled_sha:-$direct_sha}"
        if [[ -z "$commit_sha" ]]; then
            info "Error" "Failed to retrieve remote tag data for ${RELEASE_TAG}."
            return 1
        fi
        REMOTE_BRANCH_SHA="$commit_sha"
        return 0
    fi

    json_data=$(curl -fsSL "${REMOTE_BRANCH_API}/${BRANCH}" 2>/dev/null)
    if [[ -z "$json_data" ]]; then
        info "Error" "Failed to retrieve remote branch data."
        return 1
    fi

    commit_sha=$(echo "$json_data" | grep -oP '"sha":\s*"\K[0-9a-f]{40}' | head -n 1)
    if [[ -z "$commit_sha" ]]; then
        info "Error" "Failed to retrieve the latest commit SHA."
        return 2
    fi

    REMOTE_BRANCH_SHA="$commit_sha"
    return 0
}

function check_photobooth_version() {
    if [ "$PHOTOBOOTH_FOUND" = true ]; then
        local version="Unknown"
        local git_hash=""
        local update_available=""

        if cd "$INSTALLFOLDERPATH" >/dev/null 2>&1; then

            if [ -f "package.json" ]; then
                version=$(grep -oP '(?<="version": ")[^"]*' package.json 2>/dev/null || echo "Unknown")
            else
                confirm "Warning" "package.json not found. Unable to retrieve the version."
            fi

            if [ "$GIT_INSTALLED" = true ]; then
                git_hash=$(sudo -u www-data git log --pretty=format:'%h' -n 1 2>/dev/null)
                if [ -n "$git_hash" ]; then
                    version="$version (Git: $git_hash)"

                    local target_label="branch ${BRANCH}"
                    if [[ -n "$RELEASE_TAG" ]]; then
                        target_label="release tag ${RELEASE_TAG}"
                    fi
                    if check_remote_sha; then
                        if [[ "$REMOTE_BRANCH_SHA" == "$git_hash"* ]]; then
                            update_available="No updates available compared with the selected ${target_label}."
                        else
                            update_available="Update available on the selected ${target_label}."
                        fi
                    else
                        update_available="Unable to fetch latest changes for the selected ${target_label}."
                    fi
                fi
            fi

            confirm "Photobooth Version" "Photobooth detected.\nVersion: $version\n$update_available"
        else
            confirm "Error" "Failed to access the installation folder: $INSTALLFOLDERPATH."
            return 2
        fi
    else
        confirm "Error" "Photobooth not detected. Please install Photobooth."
        return 3
    fi

    return 0
}

function add_git_remote() {
    info "GitHub remote" "Checking needed remote information..."
    if sudo -u www-data git config remote.photoboothproject.url >/dev/null; then
        info "GitHub remote" "photoboothproject remote exist already"
    else
        info "GitHub remote" "Adding photoboothproject remote..."
        if ! sudo -u www-data git remote add photoboothproject https://github.com/PhotoboothProject/photobooth.git; then
            error "Adding photoboothproject remote failed."
            confirm "GitHub remote Error" "Failed to add the Photobooth remote repository."
            return 1
        fi
    fi
    return 0
}

function do_git_clone() {
    if [[ -z "$INSTALLFOLDERPATH" ]]; then
        error "INSTALLFOLDERPATH is not defined or empty!"
        confirm "Error" "The target installation path is missing.\nPlease define INSTALLFOLDERPATH first."
        return 1
    fi

    mkdir -p "$INSTALLFOLDERPATH"
    chown www-data:www-data "$INSTALLFOLDERPATH"

    info "GitHub clone" "Cloning the Photobooth repository..."
    if ! sudo -u www-data git -C "$INSTALLFOLDERPATH" clone --quiet https://github.com/PhotoboothProject/photobooth "$INSTALLFOLDERPATH" >/dev/null; then
        error "Failed to clone the Photobooth repository."
        confirm "Error: git clone failed" "Failed to clone the Photobooth repository.\nPlease check your network connection and permissions, then retry."
        return 1
    fi
    info "GitHub clone" "Repository cloned successfully."
    return 0
}

function start_git_install() {
    if [[ -z "$INSTALLFOLDERPATH" ]]; then
        error "INSTALLFOLDERPATH is not defined or empty!"
        confirm "Error" "The target installation path is missing.\nPlease define INSTALLFOLDERPATH first."
        return 1
    fi

    cd "$INSTALLFOLDERPATH" || { error "Failed to navigate to $INSTALLFOLDERPATH"; return 1; }

    add_git_remote >/dev/null 2>&1

    info "GitHub installation" "Installing/Updating Photobooth via git."
    sudo -u www-data git config core.fileMode false >/dev/null 2>&1
    if [[ -n "$RELEASE_TAG" ]]; then
        if ! is_valid_release_tag "$RELEASE_TAG"; then
            error "Invalid release tag: $RELEASE_TAG."
            return 2
        fi
        info "GitHub installation" "Checking out release tag: $RELEASE_TAG"
        if ! sudo -u www-data git fetch photoboothproject --force "refs/tags/${RELEASE_TAG}:refs/tags/${RELEASE_TAG}" >/dev/null 2>&1; then
            error "Failed to fetch the release tag: $RELEASE_TAG."
            return 2
        fi
        if ! sudo -u www-data git checkout --detach "refs/tags/${RELEASE_TAG}" >/dev/null 2>&1; then
            error "Failed to checkout the release tag: $RELEASE_TAG."
            return 2
        fi
    else
        sudo -u www-data git fetch photoboothproject "$BRANCH" >/dev/null 2>&1
        if ! sudo -u www-data git checkout photoboothproject/"$BRANCH" >/dev/null 2>&1; then
            error "Failed to fetch or checkout the branch: $BRANCH."
            return 2
        fi
    fi

    if ! sudo -u www-data git submodule update --init >/dev/null 2>&1; then
        error "Failed to update Git submodules."
        return 2
    fi

    if [ -f "0001-backup-changes.patch" ]; then
        info "GitHub installation" "Attempting to reapply local changes..."
        if sudo -u www-data git am --whitespace=nowarn "0001-backup-changes.patch" >/dev/null 2>&1; then
            info "GitHub installation" "Local changes reapplied successfully."
            sudo -u www-data git reset --soft HEAD^ >/dev/null 2>&1
        else
            error "Failed to reapply local changes."
            sudo -u www-data git am --abort >/dev/null 2>&1
        fi

        sudo -u www-data mv "0001-backup-changes.patch" "$INSTALLFOLDERPATH/private/$(date +%Y%m%d%H%M%S)-backup-changes.patch" >/dev/null 2>&1
    fi

    info "GitHub installation" "Preparing for npm installation and build. This may take up to 15 minutes."

    mkdir -p /var/www/.npm /var/www/.cache >/dev/null 2>&1
    chown www-data:www-data /var/www/.npm /var/www/.cache >/dev/null 2>&1

    if ! sudo -u www-data npm install >/dev/null 2>&1; then
        error "npm installation failed."
        return 3
    fi

    if ! sudo -u www-data npm run build >/dev/null 2>&1; then
        error "npm build process failed."
        return 3
    fi

    info "GitHub installation" "Photobooth installation completed successfully."
    return 0
}

function fix_git_modules() {
    local PHOTOBOOTH_SUBMODULES=(
        'vendor/rpihotspot'
        'vendor/Seriously'
    )

    if [[ -z "$INSTALLFOLDERPATH" ]]; then
        error "INSTALLFOLDERPATH is not defined or empty!"
        confirm "Error" "The target installation path is missing.\nPlease define INSTALLFOLDERPATH first."
        return 1
    fi

    cd "$INSTALLFOLDERPATH" || {
        error "Failed to change directory to $INSTALLFOLDERPATH"
        return 1
    }

    sudo -u www-data git config --global --add safe.directory "$INSTALLFOLDERPATH" >/dev/null 2>&1

    for submodule in "${PHOTOBOOTH_SUBMODULES[@]}"; do
        if [ -d "${INSTALLFOLDERPATH}/${submodule}" ]; then
            if grep -q "$submodule" "./.gitmodules"; then
                info "GitHub submodules" "Adding global safe.directory: ${INSTALLFOLDERPATH}/${submodule}"
                sudo -u www-data git config --global --add safe.directory "$INSTALLFOLDERPATH/$submodule" >/dev/null 2>&1
            else
                warn "${INSTALLFOLDERPATH}/${submodule} does not belong to our modules anymore."
                rm -rf "${INSTALLFOLDERPATH:?}/$submodule"
            fi
        fi
    done

    if ! sudo -u www-data git submodule foreach --recursive git reset --hard >/dev/null 2>&1; then
        error "Failed to reset submodules."
        return 2
    fi

    if ! sudo -u www-data git submodule deinit -f . >/dev/null 2>&1; then
        error "Failed to deinitialize submodules."
        return 3
    fi

    if ! sudo -u www-data git submodule update --init --recursive >/dev/null 2>&1; then
        error "Failed to update submodules."
        return 4
    fi

    info "GitHub submodules" "Submodules fixed successfully."
    return 0
}

function commit_git_changes() {
    local backupbranch

    if [[ -z "$INSTALLFOLDERPATH" ]]; then
        error "INSTALLFOLDERPATH is not defined or empty!"
        confirm "Error" "The target installation path is missing.\nPlease define INSTALLFOLDERPATH first."
        return 1
    fi

    chown -R www-data:www-data "$INSTALLFOLDERPATH"/ >/dev/null 2>&1 || warn "Failed to set ownership for $INSTALLFOLDERPATH"

    cd "$INSTALLFOLDERPATH" || {
        error "Failed to change directory to $INSTALLFOLDERPATH"
        return 1
    }

    fix_git_modules
    case $? in
        0)
            info "GitHub submodules" "Submodules fixed successfully."
            ;;
        1)
            error "Failed to access the installation folder. Check directory permissions."
            return 2
            ;;
        2)
            error "Failed to reset submodules. Ensure the Git repository is intact."
            return 2
            ;;
        3)
            error "Failed to deinitialize submodules. Check Git configuration."
            return 2
            ;;
        4)
            error "Failed to update submodules. Verify Git submodule setup."
            return 2
            ;;
        *)
            error "An unexpected error occurred while fixing submodules."
            return 2
            ;;
    esac

    if [ -z "$(sudo -u www-data git config user.name)" ]; then
        warn "Git user.name not set! Setting it to 'Photobooth'."
        sudo -u www-data git config user.name "Photobooth" >/dev/null 2>&1
    fi

    if [ -z "$(sudo -u www-data git config user.email)" ]; then
        warn "Git user.email not set! Setting it to 'Photobooth@localhost'."
        sudo -u www-data git config user.email "Photobooth@localhost" >/dev/null 2>&1
    fi

    info "Photobooth GitHub Update" "Git user.name: $(sudo -u www-data git config user.name)"
    info "Photobooth GitHub Update" "Git user.email: $(sudo -u www-data git config user.email)"

    if [ "$(sudo -u www-data git status --porcelain)" = "" ]; then
        info "Photobooth GitHub Update" "No uncommitted changes detected."
    else
        backupbranch="backup-$(date +%Y%m%d%H%M%S)"
        if [ "$SILENT" = false ]; then
            if ! whiptail --title "Uncommitted Changes Detected" \
                --yesno "Uncommitted changes detected. Do you want to commit and keep them in a backup branch?\n\nNOTE: Changes will be kept in a local branch named '$backupbranch'." \
                12 60; then
                error "Uncommitted changes detected. Update aborted."
                return 4
            fi
        fi
        info "Photobooth GitHub Update" "Commiting changes and backing them up."

        sudo -u www-data git add --all >/dev/null 2>&1
        if ! sudo -u www-data git commit -a -m "backup changes" >/dev/null 2>&1; then
            error "Failed to commit changes."
            return 3
        fi

        GITHUB_PATCH=true
        if [ "$SILENT" = false ]; then
            if ! whiptail --title "Local changes" \
                --yesno "Local changes committed successfully!\nDo you want to reapply local changes after Update (if possible)?" \
                12 60; then
                GITHUB_PATCH=false
            fi
        fi
        if [ "$GITHUB_PATCH" = true ]; then
            info "Photobooth GitHub Update" "Creating patch and trying to reapply after Update."
            if ! sudo -u www-data git format-patch -1 >/dev/null 2>&1; then
                warn "Failed to create patch for changes. Proceeding without patch."
            fi
        fi

        if ! sudo -u www-data git checkout -b "$backupbranch" >/dev/null 2>&1; then
            error "Failed to create backup branch: $backupbranch"
            return 5
        fi
        info "Photobooth GitHub Update" "Backup branch created: $backupbranch"
    fi

    return 0
}

function install_or_update_photobooth() {
    local update=${1:-$GIT_INSTALLED}
    local setup_apache=true
    local exit_code=0
    BACKUPFOLDER="photobooth-backup-$(date +%Y%m%d%H%M%S)"

    if [ "$update" = true ]; then
        check_photobooth_version
        check_go2rtc_buggy_version
        info "Photobooth installation" "Trying to update your Photobooth.\nUpdating requirements first if needed..."
    elif [[ -n "$CUSTOM_SUBFOLDER" ]]; then
        INSTALLFOLDER="$CUSTOM_SUBFOLDER"
        INSTALLFOLDERPATH="/var/www/html/$INSTALLFOLDER"
        PHOTOBOOTH_SUBFOLDER="/$INSTALLFOLDER"
        info "Photobooth Installation" "Installing in custom subfolder $INSTALLFOLDERPATH."
    else
        if [ "$SILENT" = false ]; then
            if whiptail --title "Photobooth Installation" \
                --yesno "Is Photobooth the only website on this system?\n\nNOTE: If typing yes, the whole /var/www/html folder will be renamed to /var/www/$BACKUPFOLDER if it exists!" \
                10 60; then
                INSTALLFOLDER="html"
                INSTALLFOLDERPATH="/var/www/html"
                info "Photobooth Installation" "Installing in root directory."
            else
                INSTALLFOLDER="photobooth"
                INSTALLFOLDERPATH="/var/www/html/$INSTALLFOLDER"
                info "Photobooth Installation" "Installing in subfolder."
            fi
        else
            # Silent mode: default to root directory
            INSTALLFOLDER="html"
            INSTALLFOLDERPATH="/var/www/html"
            info "Photobooth Installation" "Silent mode enabled. Installing in root directory."
        fi
    fi

    if [[ -z "$INSTALLFOLDERPATH" ]]; then
        confirm "Error" "The target installation path is missing.\nPlease define INSTALLFOLDERPATH first."
        return 1
    fi

    if install_packages "${EXTRA_PACKAGES[@]}"; then
        info "Photobooth installation" "All extra packages installed successfully."
    else
        confirm "Package installation" "Installation process stopped due to an error."
        return 1
    fi

    if [ "$SKIP_PHP" = true ]; then
        info "Photobooth installation" "Skipping PHP setup."
        sleep 2
    else
        if ! prepare_php_environment; then
            confirm "PHP environment" "System preparation for PHP failed. Exiting."
            return 1
        fi

        if install_packages "${PHP_PACKAGES[@]}"; then
            info "Photobooth installation" "All PHP packages installed successfully."
        else
            confirm "PHP Package installation" "Installation process stopped due to an error."
            return 1
        fi
        local effective_php_version
        if ! effective_php_version="$(detect_installed_php_version)"; then
            confirm "PHP CLI" "Failed to detect installed PHP version."
            return 1
        fi
        if [[ "$effective_php_version" != "$PHP_VERSION" ]]; then
            info "PHP Version" "Requested PHP ${PHP_VERSION} not available; using installed PHP ${effective_php_version}."
            PHP_VERSION="$effective_php_version"
            refresh_php_packages
            if ! install_packages "${PHP_PACKAGES[@]}"; then
                confirm "PHP Package installation" "Installation process stopped due to an error."
                return 1
            fi
        fi
        if ! set_php_version_cli "$PHP_VERSION"; then
            confirm "PHP CLI" "Failed to setup PHP CLI for ${PHP_VERSION}."
            return 1
        fi
    fi

    if [ "$SKIP_WEBSERVER" = true ]; then
        info "Photobooth installation" "Skipping Apache Webserver setup."
        sleep 2
    else
        check_webserver
        case $? in
            1)
                info "Webserver" "Apache2 is installed and running."
                setup_apache=true
                ;;
            2)
                confirm "Webserver" "Nginx is installed and running. Please configure your Webserver manually if needed."
                setup_apache=false
                ;;
            3)
                confirm "Webserver" "Lighttpd is installed and running. Please configure your Webserver manually if needed."
                setup_apache=false
                ;;
            4)
                if [ "$SILENT" = false ]; then
                    if ! whiptail --title "Webserver" \
                        --yesno "One or more webservers are installed but not running. Continue installing Apache webserver?" \
                        12 60; then
                        return 1
                    fi
                 fi
                info "Webserver" "One or more webservers are installed but not running. Continuing."
                setup_apache=true
                ;;
            0)
                info "Webserver" "No webserver detected."
                setup_apache=true
                ;;
            *)
                confirm "Webserver" "Unexpected result while checking web server."
                return 1
            ;;
        esac

        if [[ "$setup_apache" = true ]]; then
            apache_webserver
            case $? in
                0)
                    info "Photobooth installation" "Apache Webserver installed and running successfully."
                    ;;
                1)
                    confirm "Photobooth installation" "Failed to install Apache Webserver packages. Further actions are halted. Check logs for details."
                    return 1
                    ;;
                2)
                    confirm "Photobooth installation" "Apache service could not be enabled or started. Ignoring..."
                    ;;
                *)
                    confirm "Photobooth installation" "An unknown error occurred during Apache Webserver installation."
                    return 1
                    ;;
            esac
            if ! set_php_version_apache "$PHP_VERSION"; then
                confirm "Apache Webserver" "Failed to setup PHP ${PHP_VERSION} for Apache."
                return 1
            fi
        fi
    fi

    if install_packages "${COMMON_PACKAGES[@]}"; then
        info "Photobooth installation" "All common packages installed successfully."
    else
        confirm "Package installation" "Installation process stopped due to an error."
        return 1
    fi

   if [ "$SKIP_NODE" = true ]; then
        info "Photobooth installation" "Skipping Node.js and npm setup."
        sleep 2
    else
        check_nodejs
        case $? in
            0)
                info "Photobooth installation" "Node.js is ready for use."
                ;;
            1|3)
                if ! update_nodejs; then
                    confirm "Node.js" "Failed to install required Node.js v${NODEJS_MAJOR}.x. Further actions are halted."
                    exit_code=1
                fi
                ;;
            2)
                info "Node.js" "Node.js is not installed. Installing..."
                if ! update_nodejs; then
                    confirm "Node.js" "Failed to install Node.js. Further actions are halted."
                    exit_code=1
                fi
                ;;
            *)
                confirm "Node.js" "An unknown error occurred while checking Node.js. Further actions are halted."
                exit_code=1
                ;;
        esac

        if [[ $exit_code -eq 1 ]]; then
            confirm "Photobooth installation" "Stopping the script due to errors in Node.js handling."
            return 1
        fi
        info "Photobooth installation" "Node.js setup completed successfully."

        if check_npm; then
            info "Photobooth installation" "npm is ready."
        else
            warn "npm check failed. Proceeding with caution."
        fi
    fi

   if [ "$SKIP_PYTHON" = true ]; then
        info "Photobooth installation" "Skipping Python3 setup."
        sleep 2
    else
        check_python
        case $? in
            0)
                info "Photobooth installation" "Python environment ready for installation."
                ;;
            2)
                error "Python3 not installed. Please install it manually."
                ;;
            3)
                error "Python version detection failed. Continuing installation might cause issues."
                ;;
        esac
    fi

    chown www-data:www-data /var/www

    if [ "$update" = true ]; then
        commit_git_changes
        case $? in
            0)
                info "Git changes" "Commit process completed successfully."
                ;;
            1)
                confirm "Git changes" "Failed to access installation directory. Check directory permissions."
                return 1
                ;;
            2)
                confirm "Git changes" "Submodule fixing failed. Review submodule configuration."
                return 1
                ;;
            3)
                confirm "Git changes" "Failed to commit changes."
                return 1
                ;;
            4)
                confirm "Git changes" "Uncommitted changes detected. Update aborted by user."
                return 1
                ;;
            5)
                confirm "Git changes" "Failed to create backup branch."
                return 1
                ;;
            *)
                confirm "Git changes" "An unexpected error occurred during the commit process."
                return 1
                ;;
        esac
    else
        if [ -d "$INSTALLFOLDERPATH" ]; then
            info "Photobooth installation" "${INSTALLFOLDERPATH} found. Creating backup as ${BACKUPFOLDER}."
            if ! mv "$INSTALLFOLDERPATH" "/var/www/$BACKUPFOLDER"; then
                confirm "Backup" "Failed to create backup at /var/www/${BACKUPFOLDER}!"
                return 1
            fi
        else
            info "Photobooth installation" "$INSTALLFOLDERPATH not found. Proceeding with a fresh installation."
        fi

        if ! do_git_clone; then
            return 1
        fi
    fi

    local git_install_rc=0
    start_git_install
    git_install_rc=$?
    case $git_install_rc in
        0)
            info "Photobooth installation" "Photobooth installation completed successfully."
            ;;
        1)
            confirm "Installation Error" "General failure during installation. Check logs for details."
            return 1
            ;;
        2)
            confirm "Git Error" "Git operations failed. Verify repository access and branch or tag details."
            return 1
            ;;
        3)
            confirm "npm Error" "npm installation or build failed. Ensure npm is correctly configured."
            return 1
            ;;
        *)
            confirm "Unexpected Error" "An unexpected error occurred. Exit code: $git_install_rc"
            return 1
            ;;
    esac

    general_permissions

    if [ "$update" = true ]; then
        fix_git_modules
        case $? in
            0)
                info "GitHub submodules" "Submodules fixed successfully."
                ;;
            1)
                confirm "GitHub submodules" "Failed to access the installation folder. Check directory permissions."
                return 1
                ;;
            2)
                confirm "GitHub submodules" "Failed to reset submodules. Ensure the Git repository is intact."
                return 1
                ;;
            3)
                confirm "GitHub submodules" "Failed to deinitialize submodules. Check Git configuration."
                return 1
                ;;
            4)
                confirm "GitHub submodules" "Failed to update submodules. Verify Git submodule setup."
                return 1
                ;;
            *)
                confirm "GitHub submodules" "An unexpected error occurred while fixing submodules."
                return 1
                ;;
        esac

        confirm "Photobooth Update" "Update done!"
    else
        confirm "Photobooth installation" "Installation done!"
    fi

    return 0
}

# Menu
function configure_mouse() {
    while true; do
        if ! CHOICE=$(whiptail --title "Mouse Configuration" \
            --menu "Choose an option:" 15 60 3 --cancel-button Back --ok-button Select \
            "1" "Hide Mouse Cursor" \
            "2" "Restore Mouse Cursor" 3>&1 1>&2 2>&3); then
            break
        fi

        case $CHOICE in
            1)
                hide_mouse
                ;;
            2)
                restore_mouse
                ;;
            *)
                confirm "Invalid Option" "Please select a valid option."
                ;;
        esac
    done
}

function printer_setup() {
    while true; do
       MENU_OPTIONS=("1" "Enable printing from any address")
       MENU_OPTIONS+=("2" "Disable printing from any address")
       MENU_OPTIONS+=("3" "Enable printer sharing")
       MENU_OPTIONS+=("4" "Disable printer sharing")
       MENU_OPTIONS+=("5" "Enable remote administration")
       MENU_OPTIONS+=("6" "Disable remote administration")
       MENU_OPTIONS+=("7" "Grant Photobooth permissions for print")
       MENU_OPTIONS+=("8" "Remove Photobooth permissions for print")

        if ! CHOICE=$(whiptail --title "Photobooth Printer Setup" \
            --menu "Choose an option:" 20 60 10 \
            --cancel-button Back --ok-button Select \
            "${MENU_OPTIONS[@]}" 3>&1 1>&2 2>&3); then
            break
        fi

        case $CHOICE in
            1)
                cups_enable_remote_any
                case $? in
                   0)
                       confirm "Printer Setup" "Enabled printing from any address with success."
                       ;;
                   1)
                       confirm "Printer Setup" "Failed to enable printing from any address."
                       ;;
                   2)
                       confirm "Printer Setup" "Failed to restart the CUPS service."
                       ;;
                   *)
                       confirm "Printer Setup" "An unknown error occurred during setup to print from any address."
                       ;;
               esac
               ;;
            2)
                cups_disable_remote_any
                case $? in
                   0)
                       confirm "Printer Setup" "Disabled printing from any address with success."
                       ;;
                   1)
                       confirm "Printer Setup" "Failed to disable printing from any address."
                       ;;
                   2)
                       confirm "Printer Setup" "Failed to restart the CUPS service."
                       ;;
                   *)
                       confirm "Printer Setup" "An unknown error occurred during setup to disable print from any address."
                       ;;
               esac
               ;;
            3)
                cups_enable_share
                case $? in
                   0)
                       confirm "Printer Setup" "Enabled printer sharing with success."
                       ;;
                   1)
                       confirm "Printer Setup" "Failed to enable printer sharing."
                       ;;
                   2)
                       confirm "Printer Setup" "Failed to restart the CUPS service."
                       ;;
                   *)
                       confirm "Printer Setup" "An unknown error occurred during printer sharing."
                       ;;
               esac
               ;;
            4)
                cups_disable_share
                case $? in
                   0)
                       confirm "Printer Setup" "Disabled printer sharing with success."
                       ;;
                   1)
                       confirm "Printer Setup" "Failed to disable printer sharing."
                       ;;
                   2)
                       confirm "Printer Setup" "Failed to restart the CUPS service."
                       ;;
                   *)
                       confirm "Printer Setup" "An unknown error occurred during disabling printer sharing."
                       ;;
               esac
               ;;
            5)
                cups_enable_remote_admin
                case $? in
                   0)
                       confirm "Printer Setup" "Enabled remote administration with success."
                       ;;
                   1)
                       confirm "Printer Setup" "Failed to enable remote administration."
                       ;;
                   2)
                       confirm "Printer Setup" "Failed to restart the CUPS service."
                       ;;
                   *)
                       confirm "Printer Setup" "An unknown error occurred during remote administration setup."
                       ;;
               esac
               ;;
            6)
                cups_disable_remote_admin
                case $? in
                   0)
                       confirm "Printer Setup" "Disabled remote administration with success."
                       ;;
                   1)
                       confirm "Printer Setup" "Failed to disable remote administration."
                       ;;
                   2)
                       confirm "Printer Setup" "Failed to restart the CUPS service."
                       ;;
                   *)
                       confirm "Printer Setup" "An unknown error occurred during setup to disable remote administration."
                       ;;
               esac
               ;;
            7)
                setup_printer_groups
                case $? in
                    0)
                        confirm "Printer Setup" "Printer groups setup completed successfully."
                        ;;
                    1)
                        confirm "Printer Setup" "Failed to add www-data to lp group."
                        ;;
                    2)
                        confirm "Printer Setup" "Failed to add www-data to lpadmin group."
                        ;;
                    3)
                        confirm "Printer Setup" "Failed to install CUPS sudoers rule."
                        ;;
                   *)
                        confirm "Printer Setup" "An unknown error occurred during group setup."
                        ;;
                esac
                ;;
            8)
                remove_printer_groups
                case $? in
                    0)
                        confirm "Printer Setup" "Printer groups removed without errors."
                        ;;
                    1)
                        confirm "Printer Setup" "Error: Failed to remove www-data from lp group."
                        ;;
                    2)
                        confirm "Printer Setup" "Error: Failed to remove www-data from lpadmin group."
                        ;;
                    *)
                        confirm "Printer Setup" "Unknown error occurred during printer group removal."
                        ;;
                esac
                ;;
            *)
                confirm "Error" "Invalid option. Please try again."
                ;;
        esac
    done
}

function manage_permissions() {
    local SUDOERS_FILE="/etc/sudoers.d/020_www-data-shutdown"

    if ! photobooth_installed; then
        confirm "Photobooth detection" "Photobooth not found. Some options won't be available."
    fi

    while true; do
        if [ -f "$SUDOERS_FILE" ]; then
            MENU_OPTIONS=("1" "Remove reboot/shutdown permissions")
        else
            MENU_OPTIONS=("1" "Grant reboot/shutdown permissions")
        fi
        if [ "$PHOTOBOOTH_FOUND" = true ]; then
            MENU_OPTIONS+=("2" "Fix general permissions")
            MENU_OPTIONS+=("3" "Adjust PHP Upload limit to 64 MB")
            MENU_OPTIONS+=("4" "USB Sync policy")
            if [ "$RUNNING_ON_PI" = true ]; then
               MENU_OPTIONS+=("5" "Add GPIO permission for www-data")
               MENU_OPTIONS+=("6" "Remove GPIO permission for Remotebuzzer Server")
            fi
        fi

        if ! CHOICE=$(whiptail --title "Photobooth Permissions" \
            --menu "Choose an option:" 20 60 10 \
            --cancel-button Back --ok-button Select \
            "${MENU_OPTIONS[@]}" 3>&1 1>&2 2>&3); then
            break
        fi

        case $CHOICE in
            1)
                if [ -f "$SUDOERS_FILE" ]; then
                    info "Reboot/shutdown" "Removing reboot/shutdown permissions..."
                    if rm -f "$SUDOERS_FILE"; then
                        confirm "Reboot/shutdown" "Reboot/shutdown permissions have been removed successfully."
                    else
                        confirm "Reboot/shutdown" "Failed to remove permissions."
                    fi
                else
                    info "Reboot/shutdown" "Granting reboot/shutdown permissions..."
                    if install_wwwdata_sudoers; then
                        confirm "Reboot/shutdown" "Reboot/shutdown permissions have been granted successfully."
                    else
                        confirm "Reboot/shutdown" "Failed to grant permissions."
                    fi
                fi
                ;;
            2)
                general_permissions
                confirm "General permissions" "Permission adjustments complete."
                ;;
            3)
                update_php_ini "/etc/php/$PHP_VERSION/apache2/php.ini"
                case $? in
                    0)
                        confirm "PHP INI Update" "PHP INI updated successfully."
                        ;;
                    1)
                        confirm "PHP INI Update" "Error: No PHP INI file path provided."
                        ;;
                    2)
                        confirm "PHP INI Update" "Error: PHP INI file does not exist."
                        ;;
                    3)
                        confirm "PHP INI Update" "Error: Failed to create a backup of the PHP INI file."
                        ;;
                    4)
                        confirm "PHP INI Update" "Error: Failed to update upload_max_filesize."
                        ;;
                    5)
                        confirm "PHP INI Update" "Error: Failed to update post_max_size."
                        ;;
                    6)
                        confirm "PHP INI Update" "Error: Failed to restart Apache2 Webserver."
                        ;;
                    *)
                        confirm "PHP INI Update" "An unknown error occurred."
                        ;;
                esac
                ;;
            4)
                set_usb_sync
                ;;
            5)
                gpio_permission
                confirm "GPIO permissions" "GPIO permission adjustments complete. Please reboot your device to take effect."
                ;;
            6)
                remove_gpio_permission
                confirm "GPIO permissions" "GPIO permission removed. Please reboot your device to take effect."
                ;;
            *)
                confirm "Error" "Invalid option. Please try again."
                ;;
        esac
    done
}

function configure_shortcuts() {
    local MENU_OPTIONS=()
    local autostart_shortcut="/etc/xdg/autostart/photobooth.desktop"
    local desktop_shortcut=""

    if [ -z "$USERNAME" ]; then
        local detected_user
        detected_user=$(detect_single_home_user)
        if [[ -n "$detected_user" ]]; then
            USERNAME="$detected_user"
        fi
    fi

    if [ -n "$USERNAME" ]; then
        desktop_shortcut="/home/$USERNAME/Desktop/photobooth.desktop"
    fi

    photobooth_installed

    detect_browser

    if [ -z "$desktop_shortcut" ] && [ ! -f "$autostart_shortcut" ]; then
        if [ "$WEBBROWSER" = "unknown" ]; then
            confirm "Photobooth Configuration" "No browser detected. Browser configuration cannot proceed."
            return
        fi

        if [ "$PHOTOBOOTH_FOUND" = false ]; then
            confirm "Photobooth Configuration" "No Photobooth installation detected. Browser configuration cannot proceed."
            return
        fi
    fi

    while true; do
        if [ -n "$desktop_shortcut" ]; then
            if [ -f "$desktop_shortcut" ]; then
                MENU_OPTIONS=(
                    "1" "Remove Photobooth Desktop Shortcut"
                )
            elif [ "$WEBBROWSER" != "unknown" ] && [ "$PHOTOBOOTH_FOUND" = true ]; then
                MENU_OPTIONS=(
                    "1" "Create Photobooth Desktop Shortcut ($WEBBROWSER)"
                )
            fi
        fi

        if [ -f "$autostart_shortcut" ]; then
            MENU_OPTIONS+=(
                "2" "Disable Browser Autostart"
            )
        elif [ -d "/etc/xdg/autostart" ] && [ "$WEBBROWSER" != "unknown" ] && [ "$PHOTOBOOTH_FOUND" = true ]; then
            MENU_OPTIONS+=(
                "2" "Enable Autostart in Kiosk Mode ($WEBBROWSER)"
            )
        fi

        if ! CHOICE=$(whiptail --title "Photobooth Configuration" \
             --menu "Choose an option:" 15 60 4 \
             --cancel-button Back --ok-button Select \
            "${MENU_OPTIONS[@]}" 3>&1 1>&2 2>&3); then
            break
        fi

        case $CHOICE in
            1)
                if [ -f "$desktop_shortcut" ]; then
                    if rm -f "$desktop_shortcut"; then
                        confirm "Desktop Shortcut" "Desktop Shortcut removed successfully."
                    else
                        confirm "Desktop Shortcut" "Failed to remove Desktop Shortcut!"
                    fi
                else
                    browser_desktop_shortcut "$desktop_shortcut" "$USERNAME"
                fi
                ;;
            2)
                if [ -f "$autostart_shortcut" ]; then
                    if rm -f "$autostart_shortcut"; then
                        confirm "Autostart Disabled" "Browser autostart in kiosk mode has been disabled."
                    else
                        confirm "Autostart Disabled" "Failed to disable browser autostart in kiosk mode!"
                    fi
                elif [ -d "/etc/xdg/autostart" ]; then
                    if browser_autostart; then
                        confirm "Autostart Enabled" "Browser autostart in kiosk mode has been enabled."
                    else
                        confirm "Failed to enable Autostart" "Browser autostart in kiosk mode could not be created."
                    fi
                fi
                ;;
            *)
                confirm "Invalid Option" "Please select a valid option."
                ;;
        esac
    done
}

function go2rtc_setup() {
    local codec_format="--codec mjpeg"
    local test_cmd=''
    local backend=''

    while true; do
        MENU_OPTIONS=(
            "1" "Install go2rtc and service for gphoto2" \
            "2" "Install go2rtc and service for rpicam-apps" \
            "3" "Install go2rtc and service for libcamera-apps" \
            "4" "Install go2rtc and service for fswebcam" \
            "5" "Update or downgrade go2rtc only" \
            "6" "Uninstall go2rtc and the related services" \
        )

        if ! CHOICE=$(whiptail --title "go2rtc setup" \
            --menu "Choose an option:" 20 60 10 \
            --ok-button Select --cancel-button Back \
            "${MENU_OPTIONS[@]}" 3>&1 1>&2 2>&3); then
            break
        fi

        case $CHOICE in
            1)
                info "go2rtc installation" "Installing service to set up a MJPEG stream for gphoto2."
                test_cmd="gphoto2 --capture-movie=5s"
                backend="gphoto2"
                ;;
            2)
                info "go2rtc installation" "Installing service to set up a MJPEG stream for rpicam-apps."
                test_cmd="rpicam-vid -t 5000 $codec_format -o test.mjpeg"
                backend="rpicam"
                ;;
            3)
                info "go2rtc installation" "Installing service to set up a MJPEG stream for libcamera-apps."
                test_cmd="libcamera-vid -t 5000 $codec_format -o test.mjpeg"
                backend="libcamera"
                ;;
            4)
                info "go2rtc installation" "Installing service to set up a MJPEG stream for fswebcam."
                if ! install_packages "${GO2RTC_EXTRA_PACKAGES[@]}"; then
                    confirm "go2rtc installation" "Dependency installation failed. Stopping setup."
                    continue
                fi
                test_cmd="fswebcam -d /dev/video0 -r 1280x720 test.jpg"
                backend="fswebcam"
                ;;
            5)
                info "go2rtc installation" "Updating or downgrading go2rtc."
                GO2RTC_UPDATE_ONLY=true
                ;;
            6)
                info "go2rtc" "Uninstalling go2rtc and related services."
                uninstall_go2rtc
                confirm "go2rtc" "go2rtc and configuration uninstalled."
                continue
                ;;
            *)
                confirm "Invalid Option" "Please select a valid option."
                ;;
        esac

        if [[ -n "$test_cmd" ]]; then
            if ! test_command "$test_cmd"; then
                if ! whiptail --title "Command Test Failed" \
                    --yesno "The preview generation test failed:\n\n$test_cmd\n\nDo you want to continue anyway?" \
                    12 70; then
                    test_cmd=''
                    confirm "go2rtc installation" "Test failed. Stopping setup."
                    continue
                fi
            fi
            test_cmd=''
        fi

        if ! ask_go2rtc_version; then
            confirm "go2rtc" "No version selected. Setup aborted."
            GO2RTC_UPDATE_ONLY=false
            continue
        fi
        remove_gphoto_webcam
        install_go2rtc "$LOCAL_ARCH" "$GO2RTC_VERSION" "$GO2RTC_UPDATE_ONLY"
        case $? in
            0)
                if [ "$GO2RTC_UPDATE_ONLY" = false ]; then
                    go2rtc_config "$backend" "$codec_format"
                fi
                sed -i 's/--libav-format h264/--codec mjpeg/g' /etc/go2rtc.yaml
                confirm "go2rtc installation" "Installation completed successfully."
                ;;
            1)
                confirm "go2rtc installation" "go2rtc not installed. Cannot update!"
                ;;
            2)
                confirm "go2rtc installation" "Unsupported OS detected. Installation failed."
                ;;
            3)
                confirm "go2rtc installation" "Unsupported architecture detected. Installation failed."
                ;;
            4)
                confirm "go2rtc installation" "Failed to download or extract go2rtc binary."
                ;;
            5)
                confirm "go2rtc installation" "Failed to start go2rtc service."
                ;;
            6)
                confirm "go2rtc installation" "Failed to install or validate go2rtc sudoers rule."
                ;;
            *)
                confirm "go2rtc installation" "An unknown error occurred during installation."
                ;;
        esac

        GO2RTC_UPDATE_ONLY=false
    done
}

function gphoto2_webcam_setup() {
    while true; do
        if [ "$PHOTOBOOTH_FOUND" = true ]; then
            MENU_OPTIONS=(
                "1" "Install gphoto2 webcam with service" \
                "2" "Install gphoto2 webcam with cronjob" \
            )
        fi

        MENU_OPTIONS+=(
            "3" "Uninstall gphoto2 webcam" \
        )

        if ! CHOICE=$(whiptail --title "gphoto2 webcam setup" \
            --menu "Choose an option:" 20 60 10 \
            --ok-button Select --cancel-button Back \
            "${MENU_OPTIONS[@]}" 3>&1 1>&2 2>&3); then
            break
        fi

        case $CHOICE in
            1)
                info "go2rtc" "Uninstalling go2rtc and related services if installed."
                uninstall_go2rtc
                info "go2rtc" "go2rtc and configuration uninstalled."
                remove_gphoto_webcam
                info "gphoto2 webcam" "Installing gphoto2 webcam and needed service."
                if ! install_packages "${GPHOTO2_WEBCAM_EXTRA_PACKAGES[@]}"; then
                    confirm "gphoto2 webcam" "Dependency installation failed. Stopping setup."
                    continue
                fi
                setup_gphoto_webcam
                case $? in
                    0)
                        info "gphoto2 webcam" "GPhoto2 preview set up successfully."
                        ;;
                    1)
                        confirm "gphoto2 webcam" "Failed to create necessary directories."
                        continue
                        ;;
                    2)
                        confirm "gphoto2 webcam" "Failed to write to modules-load.d."
                        continue
                        ;;
                    3)
                        confirm "gphoto2 webcam" "Failed to write to modprobe.d."
                        continue
                        ;;
                    4)
                        confirm "gphoto2 webcam" "Failed to load the kernel module."
                        continue
                        ;;
                    5)
                        confirm "gphoto2 webcam" "Failed to remove bcm2835-isp module. It might still be in use."
                        continue
                        ;;
                esac

                create_ffmpeg_webcam_service
                case $? in
                    0)
                        info "FFmpeg webcam service" "FFmpeg webcam service created successfully."
                        ;;
                    1)
                        confirm "FFmpeg webcam service" "Failed to create the FFmpeg webcam service file."
                        continue
                        ;;
                    2)
                        confirm "FFmpeg webcam service" "Failed to reload the systemd daemon."
                        continue
                        ;;
                    3)
                        confirm "FFmpeg webcam service" "Failed to enable/start the FFmpeg webcam service."
                        continue
                        ;;
                    4)
                        confirm "FFmpeg webcam service" "Failed to create symlink for FFmpeg webcam service (non-systemd)."
                        continue
                        ;;
                esac

                confirm "gphoto2 webcam" "Installed gphoto2 webcam and needed FFmpeg webcam service successfully. Please reboot to take effect."
                ;;
            2)
                info "go2rtc" "Uninstalling go2rtc and related services if installed."
                uninstall_go2rtc
                info "go2rtc" "go2rtc and configuration uninstalled."
                remove_gphoto_webcam
                info "gphoto2 webcam" "Installing gphoto2 webcam and needed cronjob."
                if ! install_packages "${GPHOTO2_WEBCAM_EXTRA_PACKAGES[@]}"; then
                    confirm "gphoto2 webcam" "Dependency installation failed. Stopping setup."
                    continue
                fi
                setup_gphoto_webcam
                case $? in
                    0)
                        info "gphoto2 webcam" "GPhoto2 preview set up successfully."
                        ;;
                    1)
                        confirm "gphoto2 webcam" "Failed to create necessary directories."
                        continue
                        ;;
                    2)
                        confirm "gphoto2 webcam" "Failed to write to modules-load.d."
                        continue
                        ;;
                    3)
                        confirm "gphoto2 webcam" "Failed to write to modprobe.d."
                        continue
                        ;;
                    4)
                        confirm "gphoto2 webcam" "Failed to load the kernel module."
                        continue
                        ;;
                    5)
                        confirm "gphoto2 webcam" "Failed to remove bcm2835-isp module. It might still be in use."
                        continue
                        ;;
                esac

                if add_cameracontrol_cronjob; then
                    info "Cron job" "Cron job setup successfully."
                    sleep 2
                    confirm "gphoto2 webcam" "Installed gphoto2 webcam and needed cronjob successfully. Please reboot to take effect."
                else
                    confirm "Cron job" "Failed to set up the cron job."
                fi
                ;;
            3)
                info "gphoto2 webcam" "Uninstalling gphoto2 webcam and related services / cronjob if installed."
                if remove_gphoto_webcam; then
                    confirm "gphoto2 webcam" "gphoto2 webcam and related services / cronjob uninstalled successfully."
                else
                    confirm "gphoto2 webcam" "Failed to completely remove gphoto2 webcam setup. Some components may still remain."
                fi
                ;;
            *)
                confirm "Invalid Option" "Please select a valid option."
                ;;
        esac
    done
}

function show_install_configuration() {
    while true; do
        MENU_OPTIONS=(
            "1" "Set Git Branch (current: $BRANCH)" \
            "2" "Select Release / Tag (current: ${RELEASE_TAG:-none})" \
            "3" "Set PHP Version (current: $PHP_VERSION)" \
            "4" "Skip Webserver setup (current: $SKIP_WEBSERVER)" \
            "5" "Skip PHP setup (current: $SKIP_PHP)" \
            "6" "Skip Node.js and npm setup (current: $SKIP_NODE)" \
            "7" "Skip Python3 setup (current: $SKIP_PYTHON)" \
        )

        if ! CHOICE=$(whiptail --title "Installation configuration" \
            --menu "Choose an option to configure:" 20 70 10 \
            --ok-button Select --cancel-button Back \
            "${MENU_OPTIONS[@]}" 3>&1 1>&2 2>&3); then
            break
        fi

        case $CHOICE in
            1)
                set_branch
                ;;
            2)
                set_release_tag
                ;;
            3)
                set_php_version
                ;;
            4)
                toggle_skip_webserver
                ;;
            5)
                toggle_skip_php
                ;;
            6)
                toggle_skip_node
                ;;
            7)
                toggle_skip_python
                ;;
            *)
                info "Installation configuration" "Invalid choice, please try again."
                ;;
        esac
    done
}

function misc_menu() {
    while true; do
        MENU_OPTIONS=(
            "1" "Autostart and shortcut"
            "2" "Mouse cursor"
            "3" "Printer Setup"
        )

        if ! CHOICE=$(whiptail --title "Photobooth Misc" \
            --menu "Choose an option:" 20 60 10 \
            --cancel-button Back --ok-button Select \
            "${MENU_OPTIONS[@]}" 3>&1 1>&2 2>&3); then
            break
        fi

        case $CHOICE in
            1)
                configure_shortcuts
                ;;
            2)
                configure_mouse
                ;;
            3)
                if dpkg-query -W -f='${Status}' "cups" 2>/dev/null | grep -q "ok installed"; then
                    printer_setup
                else
                    confirm "Printer Setup" "CUPS must be installed first."
                fi
                ;;
            *)
                confirm "Invalid Option" "Please select a valid option."
                ;;
        esac
    done
}

# Wireless Share Setup Menu
function wireless_share_ensure_rust() {
    local target_user="$1"
    local user_home="$2"
    local min_minor="$3"
    local rust_ok=false
    local rust_ver=""

    # shellcheck disable=SC2016
    rust_ver=$(runuser -u "$target_user" -- env HOME="$user_home" USER="$target_user" LOGNAME="$target_user" CARGO_HOME="$user_home/.cargo" RUSTUP_HOME="$user_home/.rustup" bash -c 'if [[ -f "$HOME/.cargo/env" ]]; then source "$HOME/.cargo/env"; fi; if command -v rustc >/dev/null 2>&1; then rustc --version; fi' 2>/dev/null || true)
    if [[ "$rust_ver" =~ rustc\ ([0-9]+)\.([0-9]+)\. ]]; then
        if (( 10#${BASH_REMATCH[1]} > 1 || (10#${BASH_REMATCH[1]} == 1 && 10#${BASH_REMATCH[2]} >= min_minor) )); then
            rust_ok=true
        fi
    fi

    if [[ "$rust_ok" == true ]]; then
        return 0
    fi

    info "Wireless Share" "Installing or updating Rust toolchain (stable, >= 1.$min_minor) for $target_user..."
    # shellcheck disable=SC2016
    if ! runuser -u "$target_user" -- env HOME="$user_home" USER="$target_user" LOGNAME="$target_user" CARGO_HOME="$user_home/.cargo" RUSTUP_HOME="$user_home/.rustup" bash -c 'set -o pipefail; if [[ -x "$HOME/.cargo/bin/rustup" ]]; then "$HOME/.cargo/bin/rustup" toolchain install stable && "$HOME/.cargo/bin/rustup" default stable; else curl --proto "=https" --tlsv1.2 -sSf https://sh.rustup.rs | sh -s -- -y --default-toolchain stable --profile minimal; fi' >>"${LOGFILE:-/dev/null}" 2>&1; then
        confirm "Wireless Share" "Failed to install or update Rust toolchain (>= 1.$min_minor) for '$target_user'. Check ${LOGFILE:-logs}."
        return 1
    fi

    # shellcheck disable=SC2016
    rust_ver=$(runuser -u "$target_user" -- env HOME="$user_home" USER="$target_user" LOGNAME="$target_user" CARGO_HOME="$user_home/.cargo" RUSTUP_HOME="$user_home/.rustup" bash -c 'if [[ -f "$HOME/.cargo/env" ]]; then source "$HOME/.cargo/env"; fi; if command -v rustc >/dev/null 2>&1; then rustc --version; fi' 2>/dev/null || true)
    if [[ "$rust_ver" =~ rustc\ ([0-9]+)\.([0-9]+)\. ]] && (( 10#${BASH_REMATCH[1]} > 1 || (10#${BASH_REMATCH[1]} == 1 && 10#${BASH_REMATCH[2]} >= min_minor) )); then
        return 0
    fi

    confirm "Wireless Share" "Rust toolchain is still below 1.$min_minor after update ('$rust_ver'). Check ${LOGFILE:-logs}."
    return 1
}

function wireless_share_install_owly() {
    local target_user="$1"
    local user_home="$2"
    local owly_repo="https://github.com/t4t5/owly.git"
    local owly_dir="$user_home/owly"
    local arch=""
    local deb_url=""
    local tmp_deb=""
    local asset_digest=""

    if command -v owly >/dev/null 2>&1; then
        info "Wireless Share" "owly is already installed; keeping existing installation."
    else
        if command -v dpkg >/dev/null 2>&1; then
            arch=$(dpkg --print-architecture 2>/dev/null || true)
        fi

        if [[ "$arch" == "amd64" ]]; then
            local release_json=""
            release_json=$(curl -fsSL "https://api.github.com/repos/t4t5/owly/releases/latest" 2>>"${LOGFILE:-/dev/null}" || true)
            if command -v jq >/dev/null 2>&1 && [[ -n "$release_json" ]]; then
                deb_url=$(printf '%s' "$release_json" | jq -r '.assets[] | select(.name | test("^owly_.*_amd64\\.deb$")) | .browser_download_url' 2>/dev/null | head -n 1 || true)
                asset_digest=$(printf '%s' "$release_json" | jq -r '.assets[] | select(.name | test("^owly_.*_amd64\\.deb$")) | (.digest // "")' 2>/dev/null | head -n 1 || true)
            else
                deb_url=$(printf '%s' "$release_json" | grep -oE 'https://github\.com/t4t5/owly/releases/download/[^"]+/owly_[^"]+_amd64\.deb' | head -n 1 || true)
            fi
            if [[ "$deb_url" == https://github.com/t4t5/owly/releases/download/* ]]; then
                info "Wireless Share" "Downloading owly release package ($arch)..."
                tmp_deb=$(mktemp /tmp/owly-XXXXXX.deb)
                if curl -fsSL -o "$tmp_deb" "$deb_url" >>"${LOGFILE:-/dev/null}" 2>&1; then
                    if [[ "$asset_digest" == sha256:* ]]; then
                        local expected_hash="${asset_digest#sha256:}"
                        local actual_hash=""
                        actual_hash=$(sha256sum "$tmp_deb" | awk '{print $1}')
                        if [[ "$actual_hash" != "$expected_hash" ]]; then
                            rm -f "$tmp_deb"
                            confirm "Wireless Share" "SHA-256 verification failed for downloaded owly package."
                            return 1
                        fi
                    fi
                    chmod 0644 "$tmp_deb"
                    if DEBIAN_FRONTEND=noninteractive apt-get install -y "$tmp_deb" >>"${LOGFILE:-/dev/null}" 2>&1; then
                        rm -f "$tmp_deb"
                    else
                        rm -f "$tmp_deb"
                        return 1
                    fi
                else
                    rm -f "$tmp_deb"
                    return 1
                fi
            fi
        fi

        if ! command -v owly >/dev/null 2>&1; then
            info "Wireless Share" "Fetching owly into $owly_dir..."
            if [[ -d "$owly_dir/.git" ]]; then
                if ! runuser -u "$target_user" -- env HOME="$user_home" USER="$target_user" LOGNAME="$target_user" git -C "$owly_dir" pull --ff-only >>"${LOGFILE:-/dev/null}" 2>&1; then
                    return 1
                fi
            elif [[ -e "$owly_dir" ]]; then
                confirm "Wireless Share" "$owly_dir already exists but is not a git repository. Move or remove it and retry."
                return 1
            else
                if ! runuser -u "$target_user" -- env HOME="$user_home" USER="$target_user" LOGNAME="$target_user" git clone "$owly_repo" "$owly_dir" >>"${LOGFILE:-/dev/null}" 2>&1; then
                    return 1
                fi
            fi

            info "Wireless Share" "Building owly (owlyd + owly-cli) as $target_user (this can take several minutes on a Pi)..."
            # shellcheck disable=SC2016
            if ! runuser -u "$target_user" -- env HOME="$user_home" USER="$target_user" LOGNAME="$target_user" CARGO_HOME="$user_home/.cargo" RUSTUP_HOME="$user_home/.rustup" bash -c 'if [[ -f "$HOME/.cargo/env" ]]; then source "$HOME/.cargo/env"; fi; cd "$1" && cargo build --release --locked -p owlyd -p owly-cli' _ "$owly_dir" >>"${LOGFILE:-/dev/null}" 2>&1; then
                return 1
            fi

            info "Wireless Share" "Installing owly binaries..."
            local owly_cli_src="$owly_dir/target/release/owly"
            local owlyd_src="$owly_dir/target/release/owlyd"
            if [[ ! -f "$owly_cli_src" || -L "$owly_cli_src" || ! -f "$owlyd_src" || -L "$owlyd_src" ]]; then
                return 1
            fi
            install -D -m 0755 "$owly_cli_src" /usr/bin/owly || return 1
            install -D -m 0755 "$owlyd_src" /usr/lib/owly/owlyd || return 1
            if [[ -f "$owly_dir/packaging/install.sh" && ! -L "$owly_dir/packaging/install.sh" ]]; then
                # Stage only packaging files, metadata, and the two release binaries (avoid copying huge cargo target/)
                local tmp_owly_stage=""
                tmp_owly_stage=$(mktemp -d /tmp/owly-stage-XXXXXX)
                mkdir -p "$tmp_owly_stage/target/release" || { rm -rf "$tmp_owly_stage"; return 1; }
                cp -a "$owly_dir/packaging" "$owly_dir/README.md" "$owly_dir/LICENSE" "$tmp_owly_stage/" || { rm -rf "$tmp_owly_stage"; return 1; }
                cp "$owly_cli_src" "$owlyd_src" "$tmp_owly_stage/target/release/" || { rm -rf "$tmp_owly_stage"; return 1; }
                chown -R root:root "$tmp_owly_stage"
                if ! sh "$tmp_owly_stage/packaging/install.sh" owly >>"${LOGFILE:-/dev/null}" 2>&1; then
                    rm -rf "$tmp_owly_stage"
                    return 1
                fi
                rm -rf "$tmp_owly_stage"
            fi
        fi
    fi

    if [[ "${HAS_SYSTEMD:-false}" == true ]]; then
        systemctl daemon-reload >>"${LOGFILE:-/dev/null}" 2>&1 || return 1
        if systemctl list-unit-files owlyd.service >/dev/null 2>&1; then
            systemctl enable --now owlyd.service >>"${LOGFILE:-/dev/null}" 2>&1 || return 1
        fi
    fi
    if command -v nmcli >/dev/null 2>&1; then
        nmcli general reload conf >>"${LOGFILE:-/dev/null}" 2>&1 || true
    fi

    return 0
}

function wireless_share_install() {
    local mode="${1:-both}"
    local repo_url="https://github.com/thetechnikfreak/photobooth-wireless-share-daemon.git"
    local target_user="${USERNAME:-}"
    local user_home=""
    local daemon_dir=""
    local photobooth_dir="${INSTALLFOLDERPATH:-}"
    local wifi_iface=""
    local bin_src=""
    local video_dest_dir=""
    local svc_file="/etc/systemd/system/photobooth-share.service"
    local polkit_rule="/etc/polkit-1/rules.d/50-owly-photobooth.rules"
    local build_deps=("git" "curl" "build-essential" "protobuf-compiler" "libdbus-1-dev" "pkg-config")
    local min_rust_minor=85
    local mode_label="Android Quick Share + iOS AirDrop"
    local enable_hint="Enable Quick Share and AirDrop"
    local want_ios=false
    local prompt_extra=""
    local vids=()

    case "$mode" in
        android)
            mode_label="Android Quick Share"
            enable_hint="Enable Quick Share (disable AirDrop if unused)"
            prompt_extra="Needs Bluetooth LE (and Wi-Fi)."
            vids=("quickshare.mp4")
            ;;
        ios)
            want_ios=true
            min_rust_minor=88
            mode_label="iOS AirDrop"
            enable_hint="Enable AirDrop (disable Quick Share if unused)"
            prompt_extra="Installs owly and needs a second USB Wi-Fi dongle with monitor/AWDL injection (+ BLE recommended)."
            vids=("airdrop.mp4")
            ;;
        both)
            want_ios=true
            min_rust_minor=88
            vids=("quickshare.mp4" "airdrop.mp4")
            prompt_extra="Installs owly and needs Bluetooth LE plus a second USB Wi-Fi dongle with monitor/AWDL injection for AirDrop."
            ;;
        *)
            return 1
            ;;
    esac

    if ! whiptail --title "Wireless Share Setup" \
        --yesno "Mode: $mode_label\n\nThis installs the external companion daemon (GPLv3 due to open-quickshare) from:\n  $repo_url\n\nIt installs missing build dependencies, Rust (via rustup, >= 1.$min_rust_minor), and builds locally.\n$prompt_extra\n\nContinue?" 16 72; then
        return 0
    fi

    if [[ -z "$target_user" || "$target_user" == "root" ]]; then
        confirm "Wireless Share" "A non-root user is required to build photobooth-wireless-share-daemon."
        return 1
    fi

    if ! command -v apt-get >/dev/null 2>&1; then
        confirm "Wireless Share" "Unsupported package manager (apt-get required)."
        return 1
    fi

    if ! command -v runuser >/dev/null 2>&1; then
        confirm "Wireless Share" "runuser is required to build as '$target_user'."
        return 1
    fi

    user_home=$(getent passwd "$target_user" | cut -d: -f6)
    if [[ -z "$user_home" || ! -d "$user_home" ]]; then
        confirm "Wireless Share" "Could not determine home directory for user '$target_user'."
        return 1
    fi
    daemon_dir="$user_home/photobooth-wireless-share-daemon"

    if [[ -z "$photobooth_dir" ]]; then
        if [[ -n "${CUSTOM_SUBFOLDER:-}" ]]; then
            photobooth_dir="/var/www/html/${CUSTOM_SUBFOLDER%/}"
        else
            photobooth_dir="/var/www/html"
        fi
    fi
    photobooth_dir="${photobooth_dir%/}"
    video_dest_dir="$photobooth_dir/private/videos/wireless-share"

    info "Wireless Share" "Installing build dependencies..."
    apt-get update -qq >>"${LOGFILE:-/dev/null}" 2>&1 || true
    if ! install_packages "${build_deps[@]}"; then
        return 1
    fi

    if ! wireless_share_ensure_rust "$target_user" "$user_home" "$min_rust_minor"; then
        return 1
    fi

    if [[ "${HAS_SYSTEMD:-false}" == true ]] && systemctl list-unit-files bluetooth.service >/dev/null 2>&1; then
        info "Wireless Share" "Enabling bluetooth.service..."
        systemctl enable --now bluetooth.service >>"${LOGFILE:-/dev/null}" 2>&1 || true
    fi

    if [[ "$want_ios" == true ]]; then
        if ! wireless_share_install_owly "$target_user" "$user_home"; then
            return 1
        fi
    fi

    info "Wireless Share" "Fetching companion daemon into $daemon_dir..."
    if [[ -d "$daemon_dir/.git" ]]; then
        if ! runuser -u "$target_user" -- env HOME="$user_home" USER="$target_user" LOGNAME="$target_user" git -C "$daemon_dir" pull --ff-only >>"${LOGFILE:-/dev/null}" 2>&1; then
            return 1
        fi
    elif [[ -e "$daemon_dir" ]]; then
        confirm "Wireless Share" "$daemon_dir already exists but is not a git repository. Move or remove it and retry."
        return 1
    else
        if ! runuser -u "$target_user" -- env HOME="$user_home" USER="$target_user" LOGNAME="$target_user" git clone "$repo_url" "$daemon_dir" >>"${LOGFILE:-/dev/null}" 2>&1; then
            return 1
        fi
    fi

    info "Wireless Share" "Building photobooth-share release binary as $target_user (this can take several minutes on a Pi)..."
    # shellcheck disable=SC2016
    if ! runuser -u "$target_user" -- env HOME="$user_home" USER="$target_user" LOGNAME="$target_user" CARGO_HOME="$user_home/.cargo" RUSTUP_HOME="$user_home/.rustup" bash -c 'if [[ -f "$HOME/.cargo/env" ]]; then source "$HOME/.cargo/env"; fi; cd "$1" && cargo build --release' _ "$daemon_dir" >>"${LOGFILE:-/dev/null}" 2>&1; then
        return 1
    fi

    bin_src="$daemon_dir/target/release/photobooth-share"
    if [[ ! -f "$bin_src" || -L "$bin_src" || ! -x "$bin_src" ]]; then
        return 1
    fi

    info "Wireless Share" "Installing binary, guide videos, Polkit rule, and systemd unit..."
    install -m 0755 "$bin_src" /usr/local/bin/photobooth-share || return 1

    if [[ -d "$photobooth_dir" ]]; then
        install -d -o www-data -g www-data -m 0755 "$video_dest_dir" || return 1
        local vid
        for vid in "${vids[@]}"; do
            if [[ -f "$daemon_dir/assets/$vid" && ! -L "$daemon_dir/assets/$vid" ]]; then
                install -o www-data -g www-data -m 0644 "$daemon_dir/assets/$vid" "$video_dest_dir/$vid" || return 1
            fi
        done
    fi

    if [[ "$want_ios" == true ]]; then
        if [[ -d /etc/polkit-1/rules.d ]]; then
            cat >"$polkit_rule" <<EOF || return 1
polkit.addRule(function(action, subject) {
    if (action.id.indexOf("io.github.t4t5.Owly.") === 0 && subject.user === "${target_user}") {
        return polkit.Result.YES;
    }
});
EOF
            chmod 0644 "$polkit_rule" || return 1
        else
            warn "Polkit rules directory /etc/polkit-1/rules.d missing (e.g. Debian 11 uses .pkla); configure owly authorization manually."
        fi
    fi

    usermod -a -G www-data "$target_user" >>"${LOGFILE:-/dev/null}" 2>&1 || true

    if [[ -d /sys/class/net/wlan1 ]]; then
        wifi_iface="wlan1"
    else
        local net_if=""
        for net_if in /sys/class/net/wlx*; do
            if [[ -e "$net_if" ]]; then
                wifi_iface=$(basename "$net_if")
                break
            fi
        done
    fi

    cat >"$svc_file" <<EOF || return 1
[Unit]
Description=Photobooth Wireless Share Daemon (Quick Share + AirDrop)
After=network-online.target bluetooth.target
Wants=bluetooth.target

[Service]
Type=simple
User=${target_user}
SupplementaryGroups=www-data
WorkingDirectory=${photobooth_dir}
Environment="RQS_DEVICE_NAME=Photobooth"
Environment="BIND_ADDR=127.0.0.1:8788"
Environment="PREFER=ble"
Environment="RQS_WIFI_IFACE=${wifi_iface}"
Environment="PHOTOS_DIR=${photobooth_dir}/data/images"
Environment="THUMBS_DIR=${photobooth_dir}/data/thumbs"
ExecStart=/usr/local/bin/photobooth-share
Restart=on-failure
RestartSec=3

[Install]
WantedBy=multi-user.target
EOF
    chmod 0644 "$svc_file" || return 1

    if [[ "${HAS_SYSTEMD:-false}" == true ]]; then
        systemctl daemon-reload >>"${LOGFILE:-/dev/null}" 2>&1 || return 1
        systemctl enable photobooth-share.service >>"${LOGFILE:-/dev/null}" 2>&1 || return 1
        systemctl restart photobooth-share.service >>"${LOGFILE:-/dev/null}" 2>&1 || return 1
    else
        local symlink="/etc/systemd/system/multi-user.target.wants/photobooth-share.service"
        if [[ -d /etc/systemd/system/multi-user.target.wants ]]; then
            rm -f "$symlink"
            ln -s ../photobooth-share.service "$symlink"
        fi
    fi

    confirm "Wireless Share" "$mode_label installed.\n\nVerify with:\n  curl -s http://127.0.0.1:8788/api/health\n\nAdmin Panel -> AirDrop & Quick Share:\n  $enable_hint"
    return 0
}

function wireless_share_remove() {
    local target_user="${USERNAME:-}"
    local user_home=""
    local daemon_dir=""
    local owly_dir=""
    local photobooth_dir="${INSTALLFOLDERPATH:-}"
    local video_dest_dir=""
    local owly_path=""

    if ! whiptail --title "Wireless Share Removal" \
        --yesno "Remove photobooth-share, owly (if installed from checkout), systemd units, Polkit rule, and guide videos?" 10 68; then
        return 0
    fi

    if [[ -z "$photobooth_dir" ]]; then
        if [[ -n "${CUSTOM_SUBFOLDER:-}" ]]; then
            photobooth_dir="/var/www/html/${CUSTOM_SUBFOLDER%/}"
        else
            photobooth_dir="/var/www/html"
        fi
    fi
    photobooth_dir="${photobooth_dir%/}"
    video_dest_dir="$photobooth_dir/private/videos/wireless-share"

    if [[ "${HAS_SYSTEMD:-false}" == true ]]; then
        local svc
        for svc in photobooth-share.service owlyd.service; do
            if systemctl is-active --quiet "$svc" 2>/dev/null; then
                systemctl stop "$svc" >/dev/null 2>&1 || true
            fi
            if systemctl is-enabled --quiet "$svc" 2>/dev/null; then
                systemctl disable "$svc" >/dev/null 2>&1 || true
            fi
        done
        rm -f /etc/systemd/system/photobooth-share.service
        systemctl daemon-reload >/dev/null 2>&1 || true
    else
        rm -f /etc/systemd/system/multi-user.target.wants/photobooth-share.service /etc/systemd/system/photobooth-share.service /etc/systemd/system/multi-user.target.wants/owlyd.service
    fi

    rm -f /usr/local/bin/photobooth-share /etc/polkit-1/rules.d/50-owly-photobooth.rules
    rm -f "$video_dest_dir/quickshare.mp4" "$video_dest_dir/airdrop.mp4"

    if [[ -n "$target_user" && "$target_user" != "root" ]]; then
        user_home=$(getent passwd "$target_user" | cut -d: -f6)
        daemon_dir="${user_home:+$user_home/photobooth-wireless-share-daemon}"
        owly_dir="${user_home:+$user_home/owly}"
    fi

    local removed_msg="Wireless Share daemon removed."
    if [[ -n "$owly_dir" && -f "$owly_dir/packaging/install.sh" && ! -L "$owly_dir/packaging/install.sh" ]]; then
        local tmp_owly_list=""
        tmp_owly_list=$(mktemp /tmp/owly-list-XXXXXX)
        cp "$owly_dir/packaging/install.sh" "$tmp_owly_list"
        chown root:root "$tmp_owly_list"
        while IFS= read -r owly_path; do
            case "$owly_path" in
                /usr/bin/owly|/usr/lib/owly/*|/usr/libexec/owly/*|/usr/lib/systemd/system/owly*|/usr/share/dbus-1/*/*owly*|/usr/share/polkit-1/*/*owly*|/usr/lib/NetworkManager/*/*owly*|/usr/lib/udev/rules.d/*owly*|/usr/share/licenses/owly/*|/usr/share/doc/owly/*)
                    [[ ! -L "$owly_path" ]] && rm -f "$owly_path"
                    ;;
            esac
        done < <(sh "$tmp_owly_list" --list owly 2>/dev/null || true)
        rm -f "$tmp_owly_list"
        if [[ "${HAS_SYSTEMD:-false}" == true ]]; then
            systemctl daemon-reload >/dev/null 2>&1 || true
        fi
    elif command -v dpkg-query >/dev/null 2>&1 && dpkg-query -W -f='${Status}' owly 2>/dev/null | grep -q "install ok installed"; then
        removed_msg="$removed_msg\n\nNote: owly was installed via apt/dpkg. Remove it with:\n  sudo apt-get remove owly"
    fi

    local kept=""
    [[ -n "$daemon_dir" && -d "$daemon_dir" ]] && kept="$kept\n  $daemon_dir"
    [[ -n "$owly_dir" && -d "$owly_dir" ]] && kept="$kept\n  $owly_dir"
    if [[ -n "$kept" ]]; then
        removed_msg="$removed_msg\n\nSource checkout(s) kept:$kept"
    fi
    confirm "Wireless Share" "$removed_msg"
    return 0
}

function wireless_share_setup_menu() {
    while true; do
        local choice

        choice=$(whiptail --title "Wireless Share Setup" \
            --menu "Optional companion daemon (GPLv3, external repos):" 20 68 10 \
            --ok-button Select --cancel-button Back \
            "1" "Install Android Quick Share" \
            "2" "Install iOS AirDrop (includes owly)" \
            "3" "Install both (Android + iOS)" \
            "4" "Remove Wireless Share" \
            3>&1 1>&2 2>&3)

        local status=$?
        [[ $status -ne 0 ]] && return 0

        case "$choice" in
            1)
                if ! wireless_share_install "android"; then
                    confirm "Wireless Share" "Android Quick Share installation failed. Check ${LOGFILE:-logs} and try again."
                fi
                ;;
            2)
                if ! wireless_share_install "ios"; then
                    confirm "Wireless Share" "iOS AirDrop installation failed. Check ${LOGFILE:-logs} and try again."
                fi
                ;;
            3)
                if ! wireless_share_install "both"; then
                    confirm "Wireless Share" "Wireless Share installation failed. Check ${LOGFILE:-logs} and try again."
                fi
                ;;
            4)
                wireless_share_remove
                ;;
        esac
    done
}

# Rembg Setup Menu
function rembg_setup_menu() {
    while true; do
        local choice

        choice=$(whiptail --title "Rembg Setup" \
            --menu "Choose an option:" 20 60 10 \
            --ok-button Select --cancel-button Back \
            "1" "Install rembg (background removal)" \
            "2" "Remove rembg" \
            3>&1 1>&2 2>&3)

        local status=$?
        [[ $status -ne 0 ]] && return 0

        case "$choice" in
            1)
                if ! rembg_install; then
                    confirm "Rembg" "Installation failed. Check logs and try again."
                fi
                ;;
            2)
                if ! rembg_remove; then
                    confirm "Rembg" "Removal failed."
                fi
                ;;
        esac
    done
}

function start_page() {
    if photobooth_installed; then
        check_git_install
    fi

    install_system_icon || warn "Failed to install Photobooth system icon"

    while true; do
        MENU_OPTIONS=(
            "1" "Installation configuration"
        )

        if [ "$PHOTOBOOTH_FOUND" = false ]; then
            MENU_OPTIONS+=(
                "2" "Start Installation"
            )
        else
            MENU_OPTIONS+=(
                "2" "Update Photobooth"
            )
        fi

        MENU_OPTIONS+=(
            "3" "Photobooth version"
            "4" "go2rtc"
            "5" "gphoto2 webcam"
            "6" "Permissions"
            "7" "Rembg Setup"
            "8" "Misc"
            "9" "Wireless Share Setup"
        )

        if ! CHOICE=$(whiptail --title "Photobooth Setup Wizard" \
            --menu "Choose an option:" 20 60 10 \
            --cancel-button Exit --ok-button Select \
            "${MENU_OPTIONS[@]}" 3>&1 1>&2 2>&3); then
            if whiptail --title "Exit Setup" \
                --yesno "Are you sure you want to exit?" \
                8 50; then
                exit 0
            else
                continue
            fi
        fi

        case $CHOICE in
            1)
                show_install_configuration
                ;;
            2)
                if [ "$PHOTOBOOTH_FOUND" = false ]; then
                    install_or_update_photobooth false
                else
                    if [ "$GIT_INSTALLED" = true ]; then
                        install_or_update_photobooth "$GIT_INSTALLED"
                    else
                        confirm "Photobooth Update" "Can not update Photobooth. Photobooth must be installed via git."
                    fi
                fi

                if photobooth_installed; then
                    check_git_install
                fi
                check_photobooth_version
                ;;
            3)
                check_photobooth_version
                ;;
            4)
                go2rtc_setup
                ;;
            5)
                gphoto2_webcam_setup
                ;;
            6)
                manage_permissions
                ;;
            7)
                rembg_setup_menu
                ;;
            8)
                misc_menu
                ;;
            9)
                wireless_share_setup_menu
                ;;
            *)
                confirm "Invalid Option" "Please select a valid option."
                ;;
        esac
    done
}

# Argument parsing

if [ "$UID" != 0 ]; then
    error "Only root is allowed to execute the Photobooth Setup Wizard.\n\nForgot sudo?"
    exit 1
fi

log "############ Photobooth Setup Wizard started"

for arg in "$@"; do
    case $arg in
        --help)
            show_help
            ;;
        --silent)
            SILENT=true
            SKIP_AUTO_UPDATE=true
            ;;
        --branch=*)
            BRANCH="${arg#*=}"
            RELEASE_TAG=""
            ;;
        --tag)
            error "Option --tag requires '=' syntax: --tag=<tag>."
            exit 1
            ;;
        --tag=*)
            RELEASE_TAG="${arg#*=}"
            if ! is_valid_release_tag "$RELEASE_TAG"; then
                error "Invalid --tag value '$RELEASE_TAG'. Use letters, digits, '.', '_' or '-'."
                exit 1
            fi
            info "Setup" "Release tag set to $RELEASE_TAG"
            ;;
        --php=*)
            PHP_VERSION="${arg#*=}"
            refresh_php_packages
            info "Setup" "PHP set to v$PHP_VERSION"
            ;;
        --raspberry)
            FORCE_RASPBERRY_PI=true
            RUNNING_ON_PI=true
            ;;
        --username=*)
            USERNAME="${arg#*=}"
            ;;
        --subfolder)
            error "Option --subfolder requires '=' syntax: --subfolder=<name>."
            exit 1
            ;;
        --subfolder=*)
            CUSTOM_SUBFOLDER="${arg#*=}"
            if [[ ! "$CUSTOM_SUBFOLDER" =~ ^[A-Za-z0-9][A-Za-z0-9._-]*$ ]]; then
                error "Invalid --subfolder value '$CUSTOM_SUBFOLDER'. Use a single folder name with letters, digits, '.', '_' or '-'."
                exit 1
            fi
            if [[ "$CUSTOM_SUBFOLDER" == "html" ]]; then
                error "Invalid --subfolder value 'html'. Omit --subfolder to install directly in /var/www/html."
                exit 1
            fi
            if [[ -L "/var/www/html/${CUSTOM_SUBFOLDER}" ]]; then
                error "Target subfolder '/var/www/html/${CUSTOM_SUBFOLDER}' is a symlink; refusing to continue."
                exit 1
            fi
            info "Setup" "Target subfolder set to /var/www/html/$CUSTOM_SUBFOLDER"
            ;;
        --update)
            UPDATE=true
            ;;
        --skip-webserver)
            SKIP_WEBSERVER=true
            ;;
        --skip-php)
            SKIP_PHP=true
            ;;
        --skip-node)
            SKIP_NODE=true
            ;;
        --skip-python)
            SKIP_PYTHON=true
            ;;
        --skip-auto-update)
            SKIP_AUTO_UPDATE=true
            ;;
        --wayland)
            WAYLAND_ENV=true
            ;;
        *)
            info "Photobooth Setup Wizard" "Unknown option: $arg"
            confirm "Usage"  "Execute $0 --help for a list of available options."
            ;;
    esac
done

if [ "$SILENT" = true ]; then
    info "Photobooth Setup Wizard" "Running Photobooth Setup Wizard in silent mode."
else
    info "Photobooth Setup Wizard" "Running Photobooth Setup Wizard in interactive mode. Use --silent for automated options."
    if [ "$UPDATE" = true ]; then
        confirm "Warning"  "--update can only be used in silent mode.\n\nExecute $0 --help for a list of available options."
        UPDATE=false
    fi
fi

print_logo

if [ "$SKIP_AUTO_UPDATE" = true ]; then
    info "Photobooth Setup Wizard" "Skipping update of Photobooth Setup Wizard."
    sleep 2
else
    self_update "$@"
fi

if detected_os=$(detect_os_codename) && [[ $detected_os ]]; then
    OS_CODENAME="$detected_os"
    info "OS Detection" "Detected distribution codename: $OS_CODENAME"
else
    confirm "Warning" "Could not detect OS codename."
fi

detect_pi
check_username

if [ "$SILENT" = true ]; then
    if photobooth_installed; then
        check_git_install
    fi

    if [ "$PHOTOBOOTH_FOUND" = false ]; then
        if [ "$UPDATE" = true ]; then
            confirm "Photobooth Update" "Can not update Photobooth. Photobooth must be installed via git."
            exit 1
        fi
    else
        if [ "$UPDATE" = false ]; then
            confirm "Photobooth Installation" "Photobooth installed already. Trying to update Photobooth."
            UPDATE=true
        fi

        if [ "$GIT_INSTALLED" = false ]; then
            confirm "Photobooth Update" "Can not update Photobooth. Photobooth must be installed via git."
            exit 1
        fi
    fi

    install_or_update_photobooth "$UPDATE" || exit 1
    photobooth_installed
    check_photobooth_version
    install_system_icon || warn "Failed to install Photobooth system icon"
    exit
else
    # Non-silent mode: whiptail only
    # Preserve terminal for interactive menus
    exec 3>&1 4>&2
fi

detect_browser
start_page
