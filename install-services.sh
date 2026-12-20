#!/usr/bin/env bash
# Installs, updates and restarts the systemd services of the panel: the scheduler and the
# remote access gateway. Safe to run again. Used by init.sh and deploy.sh.
#
# Optional variables: APP_USER (owner of storage/ by default), PHP_BINARY, NODE_BINARY
set -euo pipefail

main() {
    local dir unit_dir php node user service file new
    dir="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)"
    unit_dir="${SYSTEMD_DIR:-/etc/systemd/system}"

    if ! command -v systemctl >/dev/null; then
        echo "systemd is not available here, the services were not installed."
        echo "Keep these running some other way: php artisan schedule:work, npm run gateway"
        return 0
    fi

    # Looked up before sudo, which has a PATH of its own.
    php="${PHP_BINARY:-$(command -v php || true)}"
    node="${NODE_BINARY:-$(command -v node || true)}"
    [ -n "$php" ] || { echo "php was not found, set PHP_BINARY." >&2; return 1; }
    [ -n "$node" ] || { echo "node was not found, set NODE_BINARY." >&2; return 1; }

    if [ "$(id -u)" -ne 0 ] && [ -z "${SYSTEMD_DIR:-}" ]; then
        command -v sudo >/dev/null || { echo "Run this as root: $dir/install-services.sh" >&2; return 1; }
        echo "Installing the services needs root."
        exec sudo env PHP_BINARY="$php" NODE_BINARY="$node" APP_USER="${APP_USER:-}" bash "$dir/install-services.sh"
    fi

    user="${APP_USER:-$(ls -ld "$dir/storage" | awk '{print $3}')}"
    if [ "$user" = root ] && id www-data >/dev/null 2>&1; then
        user=www-data
    fi
    if [ "$(id -u)" -eq 0 ] && command -v runuser >/dev/null; then
        for file in "$php" "$node"; do
            runuser -u "$user" -- test -x "$file" || { echo "$user cannot run $file, install it for every user." >&2; return 1; }
        done
        runuser -u "$user" -- test -w "$dir/storage/logs" || { echo "$user cannot write to $dir/storage: chown -R $user $dir/storage $dir/bootstrap/cache" >&2; return 1; }
    fi

    for service in spherealm-scheduler spherealm-gateway; do
        file="$unit_dir/$service.service"
        new="$(sed -e "s|@DIR@|$dir|g" -e "s|@USER@|$user|g" -e "s|@PHP@|$php|g" -e "s|@NODE@|$node|g" "$dir/systemd/$service.service")"
        if [ -f "$file" ] && [ "$(cat "$file")" != "$new" ]; then
            cp "$file" "$file.bak"
            echo "$file was replaced, the old one is $file.bak"
        fi
        printf '%s\n' "$new" > "$file"
    done

    systemctl daemon-reload
    systemctl enable spherealm-scheduler spherealm-gateway
    systemctl restart spherealm-scheduler spherealm-gateway
    echo "The services are installed and run as $user. State: systemctl status spherealm-scheduler spherealm-gateway"
}

main "$@"
