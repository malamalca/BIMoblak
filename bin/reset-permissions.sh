#!/usr/bin/env bash
# Ubuntu, dedicated BIMoblak checkout. Run as the SSH user who owns the code.
set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."
deploy=$(id -un)
group=$(id -gn)
if [[ $EUID == 0 || $deploy == www-data || ! -f bin/cake.php || ! -f config/app.php ||
      ! -f bin/deploy.sh || -L tmp || -L logs || -L .git ]]; then
    echo "Expected the deploy user and a BIMoblak installation with local tmp, logs and .git." >&2
    exit 1
fi

exec 9<.
flock -n 9 || { echo "Deployment in progress." >&2; exit 1; }
sudo -v
# Do not follow symlinks or change ownership of runtime data to the deploy user.
code_files() {
    sudo find . -xdev \( -path ./.git -o -path ./tmp -o -path ./logs \) -prune -o "$@"
}
code_files -exec chown -h "$deploy:www-data" {} +
code_files -type d -exec chmod 2750 {} +
# Keep the two Git entry points executable so a reset does not block the next pull.
code_files -type f \( \
    \( -path ./bin/cake -o -path ./bin/deploy.sh \) -exec chmod 0750 {} + -o \
    -exec chmod 0640 {} + \
\)
if [[ -d vendor/bin ]]; then
    sudo find vendor/bin -type f -exec chmod 0750 {} +
fi
if [[ -e .git ]]; then
    sudo chown -hR "$deploy:$group" .git
    sudo chmod -R u+rwX,go-rwx .git
fi

# Git needs to stat the two tracked .gitkeep files. Only www-data needs the contents.
sudo mkdir -p tmp logs
sudo chown -hR www-data:www-data tmp logs
sudo -u www-data find tmp logs -type d -exec chmod 0700 {} \;
sudo -u www-data find tmp logs -type f -exec chmod 0600 {} +
sudo chgrp "$group" tmp logs
sudo chmod 0750 tmp logs

sudo -u www-data test -r webroot/index.php
sudo -u www-data test ! -w config
for file in config/app_local.php config/oauth_local.php; do
    if [[ -f "$file" ]]; then
        sudo -u www-data test -r "$file"
        sudo -u www-data test ! -w "$file"
    fi
done
sudo -u www-data test -w tmp
sudo -u www-data test -w logs
echo "Permissions OK ($PWD, deploy user $deploy)"
