#!/bin/sh
# Installs the SpheRealm agent: sudo sh install.sh
# Removes it: sudo sh install.sh uninstall
set -eu

fail() { echo "$*" >&2; exit 1; }

PACKAGE="$(cd "$(dirname "$0")" && pwd -P)"
case "$(uname -s)" in
    Linux) BASE=/opt/spherealm-agent; SYSTEM=linux ;;
    Darwin) BASE=/Library/SpheRealmAgent; SYSTEM=macos ;;
    *) fail "This system is not supported." ;;
esac
[ "$(id -u)" -eq 0 ] || fail "Run this as root: sudo sh $PACKAGE/install.sh"

if [ "${1:-}" = uninstall ]; then
    read -r AGENT PYTHON < "$BASE/current" || fail "The agent is not installed."
    exec "$BASE/runtimes/$PYTHON/python/bin/python3" -I -B "$BASE/versions/$AGENT/main.py" uninstall
fi

MACHINE="$(uname -m)"
[ "$MACHINE" != arm64 ] || MACHINE=aarch64
TARGET="$(cat "$PACKAGE/target")"
[ "$TARGET" = "$SYSTEM-$MACHINE" ] || fail "This package is for $TARGET, but this computer is $SYSTEM-$MACHINE. Download the right one in the panel."
if [ "$SYSTEM" = linux ] && ! command -v systemctl >/dev/null; then
    fail "The agent needs systemd."
fi

read -r AGENT PYTHON < "$PACKAGE/versions"
folder() { # one that is there already is fine, whatever the mkdir of this system says
    [ -d "$1" ] || mkdir "$1" || fail "The folder $1 cannot be created. If something else has this name, move it away."
}
unpack() { # archive, folder
    rm -rf "$2.new"
    folder "$2.new"
    tar --no-same-owner --no-same-permissions -xzf "$1" -C "$2.new"
    # Files unpacked from a download inherit its quarantine, and Gatekeeper stops this Python
    # then, because it is not notarized. The panel has checked its checksum.
    [ "$SYSTEM" != macos ] || /usr/bin/xattr -dr com.apple.quarantine "$2.new"
    rm -rf "$2"
    mv "$2.new" "$2"
}
umask 022
[ -d /opt ] || [ "$SYSTEM" = macos ] || folder /opt
folder "$BASE"
folder "$BASE/versions"
folder "$BASE/runtimes"
unpack "$PACKAGE/python.tar.gz" "$BASE/runtimes/$PYTHON"
unpack "$PACKAGE/agent.tar.gz" "$BASE/versions/$AGENT"
exec "$BASE/runtimes/$PYTHON/python/bin/python3" -I -B "$BASE/versions/$AGENT/main.py" install "$PACKAGE"
