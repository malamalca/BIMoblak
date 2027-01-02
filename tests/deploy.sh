#!/usr/bin/env bash
# Run with bash tests/deploy.sh. Use real PHP for URL lookup, simulate server commands.
set -euo pipefail

root=$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)
work=$(mktemp -d)
cleanup() {
    rm -f -- "$work"/{trace,log,composer.json,composer.lock,bin/cake.php,bin/deploy.sh}
    rm -f -- "$work"/config/{app_local,bootstrap,paths}.php "$work/vendor/autoload.php"
    rmdir -- "$work"/{bin,config,vendor,.git} "$work"
}
trap cleanup EXIT
mkdir "$work"/{bin,config,vendor,.git}
cp "$root/bin/deploy.sh" "$work/bin/"
touch "$work"/{bin/cake.php,composer.json,composer.lock}
cp "$root/config/paths.php" "$work/config/"
export TEST_AUTOLOAD=$(cd "$root" && php -r 'echo realpath("vendor/autoload.php");')
echo '<?php require getenv("TEST_AUTOLOAD");' > "$work/vendor/autoload.php"
cat > "$work/config/bootstrap.php" <<'PHP'
<?php
require __DIR__ . '/paths.php';
Cake\Core\Configure::write(require __DIR__ . '/app_local.php');
PHP
cat > "$work/config/app_local.php" <<'PHP'
<?php
return [
    'Cache' => ['default' => ['path' => CACHE]],
    'App' => ['fullBaseUrl' => 'https://example.test/'],
];
PHP

export TRACE="$work/trace" APP_NAME=bimoblak APP_USER=www-data WORKERS=""
export PHP_BIN="$BASH" PHP_FPM=php8.5-fpm COMPOSER=composer APP_URL=""
export TIMER_WAIT_SECONDS=60
id() { echo 1234; }
flock() { [[ "$SCENARIO" != locked ]]; }
sleep() { :; }
git() { [[ $(umask) == 0027 ]] || return 1; echo "git $*" >> "$TRACE"; }
composer() { echo "composer $*" >> "$TRACE"; }
curl() {
    echo "curl $*" >> "$TRACE"
    if [[ "$SCENARIO" == unhealthy ]]; then echo 503; else echo 200; fi
}
sudo() {
    if [[ $1 == find ]]; then
        [[ "$2 $3" == "vendor -xdev" ]] || return 2
        echo "$*" >> "$TRACE"
        return
    fi
    if [[ $1 == systemctl ]]; then
        shift
        systemctl "$@"
        return
    fi
    [[ "$1 $2 $3 $4" == "-u www-data -- $PHP_BIN" ]] || return 2
    shift 4
    if [[ "$1" == -r && "$2" == 'require "vendor/autoload.php";' ]]; then
        echo 'check autoload as www-data' >> "$TRACE"
        [[ "$SCENARIO" != unreadable ]] || return 1
        php "$@"
        return
    fi
    if [[ "$1" == -r ]]; then
        echo 'read app URL' >> "$TRACE"
        php "$@"
        return
    fi
    echo "$*" >> "$TRACE"
    if [[ "$SCENARIO" == smoke && "$2" == smoke_check ]]; then return 1; fi
    if [[ "$SCENARIO" == broken_jobs && "$*" == *"smoke_check --scope systemd"* ]]; then return 1; fi
    [[ "$SCENARIO" != failed || "$2" != migrations ]]
}
systemctl() {
    echo "$*" >> "$TRACE"
    case "$*" in
        list-unit-files*)
            [[ "$SCENARIO" != unavailable ]] || return 1
            printf '%s\n' other.timer bimoblak-cde-scan.timer bimoblak-cleanup.timer \
                bimoblak-cde-notify.timer bimoblak-cde-verify.timer bimoblak-cde-scan.service bimoblak.service
            ;;
        "show -p Type --value bimoblak.service") echo simple ;;
        "show -p Type --value bimoblak-cde-scan.service") echo oneshot ;;
        "show -p ActiveState --value bimoblak-cde-notify.timer") echo inactive ;;
        "show -p ActiveState --value bimoblak-cde-verify.timer") echo inactive ;;
        "show -p UnitFileState --value bimoblak-cde-notify.timer") echo disabled ;;
        "show -p UnitFileState --value bimoblak-cde-verify.timer") echo masked ;;
        "show -p UnitFileState --value bimoblak-cde-scan.timer") echo enabled ;;
        "show -p UnitFileState --value bimoblak-cleanup.timer") echo enabled-runtime ;;
        "show -p ActiveState --value bimoblak-cde-scan.service")
            if [[ $(grep -Fxc "$*" "$TRACE") == 1 ]]; then echo activating; else echo inactive; fi ;;
        "show -p ActiveState "*)
            if [[ "$SCENARIO" == recovery ]]; then echo inactive; else echo active; fi ;;
        "is-active --quiet php8.5-fpm"|"reload php8.5-fpm"|stop\ *|start\ *) ;;
        *) echo "Unexpected: $*" >&2; return 2 ;;
    esac
}
export -f id flock sleep git composer curl sudo systemctl

run() {
    export SCENARIO="$1"
    shift
    : > "$TRACE"
    bash "$work/bin/deploy.sh" "$@" > "$work/log" 2>&1
}
error() { cat "$work/log" "$TRACE" >&2; echo "Failed: $*" >&2; exit 1; }
absent() { if grep -Eq "$1" "$TRACE"; then error "$1"; fi; }
ordered() {
    local previous=0 item line
    for item in "$@"; do
        line=$(grep -nF -m1 -- "$item" "$TRACE" | cut -d: -f1) || error "missing $item"
        (( line > previous )) || error "order $item"
        previous=$line
    done
}

run normal --pull || error normal
ordered 'stop bimoblak-cde-scan.timer' 'stop bimoblak-cleanup.timer' \
    'stop bimoblak.service' 'ActiveState --value bimoblak-cde-scan.service' \
    'git pull --ff-only' 'composer install --no-dev' 'chgrp -h -- 1234' 'chmod 2750' \
    'check autoload as www-data' 'bin/cake.php migrations migrate --no-lock' \
    'cache clear_all' 'schema_cache clear' 'smoke_check --scope app' 'reload php8.5-fpm' 'https://example.test/login' \
    'start bimoblak-cde-scan.timer bimoblak-cleanup.timer bimoblak.service' \
    'smoke_check --scope systemd --unit-prefix bimoblak'
[[ $(grep -c 'ActiveState --value bimoblak-cde-scan.service' "$TRACE") == 2 ]] || error wait
absent '^(start|stop) .*bimoblak-(cde-scan.service|cde-notify.timer|cde-verify.timer)| other.timer'
run recovery || error recovery
ordered 'bin/cake.php smoke_check' 'https://example.test/login' 'start bimoblak-cde-scan.timer bimoblak-cleanup.timer'
absent '^stop |^start .*([.]service|cde-notify.timer|cde-verify.timer)| other.timer'
for scenario in locked unavailable timeout; do
    if TIMER_WAIT_SECONDS=0 run "$scenario" --pull; then error "$scenario"; fi
    absent '^git pull|^composer|migrations|^start '
done
grep -q 'Timed out waiting' "$work/log" || error timeout
if run unreadable; then error unreadable; fi
ordered 'composer install' 'chmod 0640' 'check autoload as www-data'
absent 'migrations|cache clear|^reload|^start |^curl'
grep -q 'Cannot load Composer dependencies as www-data' "$work/log" || error unreadable
if run failed; then error migrations; fi
absent 'cache clear|^reload|^start |^curl'
grep -q 'sudo systemctl start bimoblak-cde-scan.timer' "$work/log" || error recovery
if run smoke --no-check; then error smoke; fi
ordered 'schema_cache clear' 'bin/cake.php smoke_check'
absent '^reload|^start |^curl'
if run broken_jobs; then error systemd; fi
ordered 'start bimoblak-cde-scan.timer' 'smoke_check --scope systemd'
if grep -q 'original start command' "$work/log"; then error 'jobs already resumed'; fi
run normal --no-smoke || error skip
absent 'smoke_check'
ordered 'schema_cache clear' 'https://example.test/login'
APP_URL=https://override.test run normal --no-restart || error override
absent 'read app URL|^start |^stop |UnitFileState'
ordered 'https://override.test/login'
if run unhealthy; then error HTTP; fi
absent '^start '
grep -q 'HTTP 503' "$work/log" || error HTTP
rmdir "$work/.git"
if run archive --pull; then error archive; fi
mkdir "$work/.git"
absent '.'
rmdir "$work/.git"
run archive --no-restart --no-check --no-composer || error archive
mkdir "$work/.git"
ordered 'chgrp -h -- 1234' 'chmod 0750' 'check autoload as www-data' 'migrations migrate' 'cache clear_all' 'schema_cache clear'
absent '^git|^composer|^curl|^list-unit-files|^reload'
echo 'Deploy tests passed.'
