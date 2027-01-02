#!/usr/bin/env bash
#
# Update an existing BIMoblak installation as the owner of the checkout.
#
#   cd /var/www/bimoblak.com
#   bash bin/deploy.sh            # after updating the code manually
#   bash bin/deploy.sh --pull     # pause jobs before git pull --ff-only
#
# Successful runs also start enabled app timers left inactive by an earlier failure.
#
# Settings: APP_USER=www-data, PHP_BIN=/usr/bin/php, PHP_FPM=php<version>-fpm,
# COMPOSER=composer, APP_NAME=bimoblak, TIMER_WAIT_SECONDS=14400,
# WORKERS="..." (optional service names), APP_URL (default App.fullBaseUrl).

set -euo pipefail
umask 0027

APP_USER="${APP_USER:-www-data}"
PHP_BIN="${PHP_BIN:-/usr/bin/php}"
COMPOSER_BIN="${COMPOSER:-composer}"
# Composer interprets an exported COMPOSER as an alternative composer.json.
unset COMPOSER
APP_NAME="${APP_NAME:-bimoblak}"
TIMER_WAIT_SECONDS="${TIMER_WAIT_SECONDS:-14400}"
DO_PULL=0
DO_COMPOSER=1
DO_RESTART=1
DO_CHECK=1
DO_SMOKE=1

usage() {
    sed -n '3,/^$/p' "$0" | sed 's/^# \{0,1\}//'
    cat <<'EOF'
Options:
  --pull           git pull --ff-only before installing dependencies
  --no-composer    skip composer install
  --no-restart     leave timers, services and PHP-FPM alone
  --no-check       skip the HTTP check of /login
  --no-smoke       skip the read-only CakePHP installation check
  -h, --help       show this help
EOF
}

for arg in "$@"; do
    case "$arg" in
        --pull) DO_PULL=1 ;;
        --no-composer) DO_COMPOSER=0 ;;
        --no-restart) DO_RESTART=0 ;;
        --no-check) DO_CHECK=0 ;;
        --no-smoke) DO_SMOKE=0 ;;
        -h|--help) usage; exit 0 ;;
        *) echo "Unknown option: $arg" >&2; usage >&2; exit 64 ;;
    esac
done

step() { printf '\n==> %s\n' "$*"; }
fail() { echo "ERROR: $*" >&2; exit 1; }
as_app() { sudo -u "$APP_USER" -- "$PHP_BIN" "$@"; }
cake() { as_app bin/cake.php "$@"; }
property() { systemctl show -p "$1" --value "$2"; }

cd "$(dirname "${BASH_SOURCE[0]}")/.."
[[ $(id -u) != 0 && $(id -un) != "$APP_USER" ]] || fail "Run as the deploy user."
[[ -f bin/cake.php && -f composer.json && -f config/app_local.php ]] ||
    fail "Expected an installed BIMoblak application in $PWD."
[[ -x "$PHP_BIN" ]] || fail "Set PHP_BIN to the PHP executable."
[[ "$TIMER_WAIT_SECONDS" =~ ^[0-9]+$ ]] || fail "Invalid TIMER_WAIT_SECONDS."
if (( DO_PULL )); then
    [[ -e .git ]] || fail "--pull requires a Git checkout. Update the archive manually."
fi
if (( DO_COMPOSER )); then
    command -v "$COMPOSER_BIN" >/dev/null || fail "Composer not found."
fi
if (( DO_CHECK )); then
    command -v curl >/dev/null || fail "curl not found."
fi

# Lock the installation directory, without leaving a file in the checkout.
exec 9<.
flock -n 9 || fail "Another deployment is running."
STOPPED=()
INACTIVE_TIMERS=()
on_exit() {
    local status=$?
    if (( status != 0 )); then
        echo "Deployment failed (exit $status)." >&2
        if (( ${#STOPPED[@]} )); then
            echo "Retry after fixing the problem. Enabled timers resume on success." >&2
            echo "For any units still stopped after recovery, the original start command is:" >&2
            printf '  sudo systemctl start %s\n' "${STOPPED[*]}" >&2
        fi
    fi
}
trap on_exit EXIT

pause_if_running() {
    local unit="$1" state
    state=$(property ActiveState "$unit")
    case "$state" in
        active|activating|reloading)
            sudo systemctl stop "$unit"
            STOPPED+=("$unit")
            echo "Paused $unit"
            ;;
        inactive|failed)
            if [[ "$unit" == *.timer ]]; then
                INACTIVE_TIMERS+=("$unit")
            fi
            ;;
    esac
}

pause_jobs() {
    local units unit state type deadline announced
    local -a services=() workers=() jobs=()
    units=$(systemctl list-unit-files --no-legend --no-pager)
    # All timers must be stopped before waiting for any job.
    while read -r unit _; do
        [[ "$unit" == "$APP_NAME.service" || "$unit" == "$APP_NAME.timer" || "$unit" == "$APP_NAME"-* ]] || continue
        case "$unit" in
            *@.timer|*@.service) continue ;;
            *.timer) pause_if_running "$unit" ;;
            *.service) services+=("$unit") ;;
        esac
    done <<< "$units"

    for unit in "${services[@]}"; do
        type=$(property Type "$unit")
        if [[ "$type" == oneshot ]]; then
            jobs+=("$unit")
        elif [[ -z "${WORKERS:-}" ]]; then
            workers+=("$unit")
        fi
    done
    if [[ -n "${WORKERS:-}" ]]; then
        read -ra workers <<< "$WORKERS"
    fi
    for unit in "${workers[@]}"; do
        unit="${unit%.service}.service"
        type=$(property Type "$unit")
        [[ "$type" != oneshot ]] || continue
        pause_if_running "$unit"
    done

    # A running oneshot stays "activating". Never interrupt a delivery or scan.
    deadline=$((SECONDS + 10#$TIMER_WAIT_SECONDS))
    for unit in "${jobs[@]}"; do
        announced=0
        while true; do
            state=$(property ActiveState "$unit")
            case "$state" in
                inactive|failed) break ;;
                active) [[ $(property SubState "$unit") != exited ]] || break ;;
            esac
            (( SECONDS < deadline )) || fail "Timed out waiting for $unit ($state)."
            if (( ! announced )); then
                echo "Waiting for $unit ($state). Check progress with: systemctl status $unit"
                announced=1
            fi
            sleep 1
        done
    done
}

step "BIMoblak ($PWD)"
if (( DO_RESTART )); then
    PHP_FPM="${PHP_FPM:-php$("$PHP_BIN" -r 'echo PHP_MAJOR_VERSION, ".", PHP_MINOR_VERSION;')-fpm}"
    step "Pause timers and wait for jobs"
    pause_jobs
fi

if (( DO_PULL )); then
    git pull --ff-only
fi
if [[ -e .git ]]; then
    git log -1 --format='%h %ad %s' --date=short
fi
if (( DO_COMPOSER )); then
    step "Production dependencies"
    [[ -f composer.lock ]] || fail "Missing composer.lock."
    "$COMPOSER_BIN" install --no-dev --prefer-dist --optimize-autoloader \
        --no-interaction --no-progress --no-scripts
fi

# Composer can move extracted packages into vendor with a different group or mode.
# Restore the installation's read-only policy, including on a --no-composer retry.
step "Check dependency permissions"
[[ -d vendor && ! -L vendor && -f vendor/autoload.php ]] || fail "Expected a local Composer installation in vendor."
app_gid=$(id -g "$APP_USER")
sudo find vendor -xdev \( -type d -o -type f \) ! -gid "$app_gid" -exec chgrp -h -- "$app_gid" {} +
sudo find vendor -xdev \
    \( -type d ! -perm 2750 -exec chmod 2750 {} + \) -o \
    \( -type f -path 'vendor/bin/*' ! -perm 0750 -exec chmod 0750 {} + \) -o \
    \( -type f ! -path 'vendor/bin/*' ! -perm 0640 -exec chmod 0640 {} + \)
as_app -r 'require "vendor/autoload.php";' || fail "Cannot load Composer dependencies as $APP_USER."

step "Database and caches"
# No development schema dump in config/Migrations (read-only for www-data).
cake migrations migrate --no-lock
cake cache clear_all
cake schema_cache clear

if (( DO_SMOKE )); then
    step "smoke_check"
    cake smoke_check --scope app
fi

if (( DO_RESTART )); then
    step "Reload PHP"
    if systemctl is-active --quiet "$PHP_FPM"; then
        sudo systemctl reload "$PHP_FPM"
    elif systemctl is-active --quiet apache2; then
        sudo systemctl reload apache2
    else
        fail "Neither $PHP_FPM nor apache2 is active. Check PHP_FPM."
    fi
fi

if (( DO_CHECK )); then
    if [[ -z "${APP_URL:-}" ]]; then
        step "Read App.fullBaseUrl"
        APP_URL=$(as_app -r '
            require "vendor/autoload.php";
            require "config/bootstrap.php";
            echo Cake\Core\Configure::read("App.fullBaseUrl");
        ')
    fi
    [[ "$APP_URL" == https://* || "$APP_URL" == http://* ]] || fail "Set APP_URL or use --no-check."
    url="${APP_URL%/}/login"
    step "Check $url"
    status=$(curl -sS -o /dev/null -w '%{http_code}' --max-time 20 -- "$url")
    [[ "$status" == 200 ]] || fail "HTTP $status instead of 200. Check logs/error.log."
fi

# A failed deploy may have stopped timers before this run started. Check their
# current enablement only after all checks pass. Never start an idle service.
resume=("${STOPPED[@]}")
for timer in "${INACTIVE_TIMERS[@]}"; do
    state=$(property UnitFileState "$timer")
    case "$state" in
        enabled|enabled-runtime)
            echo "Restoring enabled timer $timer"
            resume+=("$timer")
            ;;
    esac
done
if (( ${#resume[@]} )); then
    step "Resume services and timers"
    sudo systemctl start "${resume[@]}"
    STOPPED=()
fi
if (( DO_SMOKE )); then
    step "Check services and timers"
    cake smoke_check --scope systemd --unit-prefix "$APP_NAME"
fi
step "Done"
