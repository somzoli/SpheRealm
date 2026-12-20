#!/usr/bin/env bash
# Updates an installed panel: ./deploy.sh
#
# Gets the new version from git, then brings the packages, the assets, the database, the
# permissions, the caches and the services up to date. The panel shows a maintenance page
# meanwhile. The data is kept; init.sh is only for the first installation.
#
#   --no-pull       use the files as they are
#   --no-services   leave the systemd services alone
set -euo pipefail

step() { printf '\n\033[1m== %s\033[0m\n' "$*"; }
fail() { printf '%s\n' "$*" >&2; exit 1; }

# Started as root, everything but git runs as the owner of the files, so they stay writable for the panel.
as_owner() {
    if [ "$(id -u)" -eq 0 ] && [ "$OWNER" != root ]; then
        runuser -u "$OWNER" -- env HOME="$TOOL_HOME" "$@"
    else
        "$@"
    fi
}

artisan() { as_owner "$PHP" artisan "$@"; }

finish() {
    local code=$?
    rm -rf "$TOOL_HOME"
    if [ "$code" -ne 0 ] && [ "$DOWN" = 1 ]; then
        printf '\n%s\n' "The update failed, so the panel stays in maintenance mode. Fix the problem above and run ./deploy.sh again, or open the panel as it is: php artisan up" >&2
    fi
}

main() {
    local pull=1 services=1 argument before
    for argument in "$@"; do
        case "$argument" in
            --no-pull) pull=0 ;;
            --no-services) services=0 ;;
            -h|--help) sed -n '2,10s/^# \{0,1\}//p' "${BASH_SOURCE[0]}"; exit 0 ;;
            *) fail "Unknown option: $argument" ;;
        esac
    done

    cd "$(dirname "${BASH_SOURCE[0]}")"
    OWNER="$(ls -ld . | awk '{print $3}')"
    PHP="${PHP_BINARY:-$(command -v php || true)}"
    DOWN="${DEPLOY_DOWN:-0}"
    [ -f .env ] || fail "There is no .env: this panel is not installed yet, see Install in README.md."
    [ -n "$PHP" ] || fail "php was not found."
    for argument in git composer npm; do
        command -v "$argument" >/dev/null || fail "$argument was not found."
    done

    TOOL_HOME="$(mktemp -d)" # npm and composer keep their caches in the home directory
    [ "$(id -u)" -ne 0 ] || chown "$OWNER" "$TOOL_HOME"
    trap finish EXIT

    if [ "$pull" = 1 ]; then
        step "New version"
        [ -z "$(git_ status --porcelain --untracked-files=no)" ] || {
            git_ status --short --untracked-files=no
            fail "These files were changed here. Commit or undo the changes (git stash), or use --no-pull."
        }
        git_ fetch
        git_ merge-base --is-ancestor HEAD '@{upstream}' ||
            fail "This copy has commits of its own (or no upstream branch), so it cannot be updated automatically."
        before="$(git_ rev-parse HEAD)"
        maintenance_on
        git_ merge --ff-only '@{upstream}'
        git_ --no-pager log --oneline "$before..HEAD"
        if [ "$(id -u)" -eq 0 ] && [ "$OWNER" != root ]; then
            chown -Rh --from=root "$OWNER" .
        fi
        # Go on with the script of the new version.
        rm -rf "$TOOL_HOME"
        trap - EXIT
        [ "$services" = 1 ] && set -- --no-pull || set -- --no-pull --no-services
        DEPLOY_DOWN=1 exec bash ./deploy.sh "$@"
    fi
    maintenance_on

    step "PHP packages"
    as_owner rm -f bootstrap/cache/config.php bootstrap/cache/events.php bootstrap/cache/routes-*.php # of the old version
    as_owner composer install --no-dev --no-interaction --optimize-autoloader

    step "JavaScript packages and assets"
    as_owner npm ci --include=dev --no-audit --no-fund
    as_owner npm run build

    step "Database"
    artisan migrate --force
    artisan optimize:clear

    step "Permissions"
    artisan shield:generate --all --option=permissions --panel=admin --no-interaction

    step "Caches"
    [ -e public/storage ] || artisan storage:link
    artisan optimize

    artisan up
    DOWN=0

    step "Android app"
    artisan agents:android --if-changed || echo "The Android app was not built, the panel works without it. See Android in README.md."

    if [ "$services" = 1 ]; then
        step "Services"
        ./install-services.sh || fail "The panel is updated, but its services are not. Fix the problem above and run ./install-services.sh"
    fi
    step "Done: $(git_ log -1 --format='%h %s')"
}

git_() { git -c safe.directory="$PWD" "$@"; }

maintenance_on() {
    if [ "$DOWN" != 1 ] && [ -f vendor/autoload.php ]; then
        artisan down --retry=30
    fi
    DOWN=1
}

main "$@"
