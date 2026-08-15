#!/usr/bin/env bash
#
# Install the hyperlocal agent on a Linux machine, enrol it, and start it as a
# service.
#
#   sudo ./install.sh --server https://control.example --token hl_...
#
# Re-running is safe: an already-enrolled device keeps its identity, and only
# the binary and service definition are refreshed.

set -euo pipefail

# Overridable so the script can be exercised against a scratch prefix, and so a
# machine with a different layout does not have to be argued with.
PREFIX="${PREFIX:-/usr/local}"
BINARY_DEST="${BINARY_DEST:-$PREFIX/bin/hyperlocal-agent}"
UNIT_DEST="${UNIT_DEST:-/etc/systemd/system/hyperlocal-agent.service}"
STATE_DIR="${STATE_DIR:-/var/lib/hyperlocal-agent}"

SERVER=""
TOKEN=""
SSH_USER="${SUDO_USER:-$(id -un)}"
INTERFACE=wg0
BINARY_SRC=""

usage() {
    cat <<'USAGE'
Usage: sudo ./install.sh --server URL [--token TOKEN] [options]

  --server URL      Control plane base URL (required)
  --token TOKEN     Enrollment token. Omit if this device is already enrolled.
  --ssh-user NAME   SSH user to advertise (default: the invoking user)
  --interface NAME  WireGuard interface name (default: wg0)
  --binary PATH     Use this binary instead of ./hyperlocal-agent
USAGE
}

while [[ $# -gt 0 ]]; do
    case "$1" in
        --server) SERVER="$2"; shift 2 ;;
        --token) TOKEN="$2"; shift 2 ;;
        --ssh-user) SSH_USER="$2"; shift 2 ;;
        --interface) INTERFACE="$2"; shift 2 ;;
        --binary) BINARY_SRC="$2"; shift 2 ;;
        -h|--help) usage; exit 0 ;;
        *) echo "unknown option: $1" >&2; usage; exit 1 ;;
    esac
done

if [[ $EUID -ne 0 && -z "${ALLOW_UNPRIVILEGED:-}" ]]; then
    echo "This needs root: it installs a service and configures a network interface." >&2
    exit 1
fi

if [[ -z "$SERVER" ]]; then
    echo "--server is required" >&2
    exit 1
fi

# Prefer an explicitly named binary, then one next to this script.
if [[ -z "$BINARY_SRC" ]]; then
    for candidate in ./hyperlocal-agent "$(dirname "$0")/hyperlocal-agent" "$(dirname "$0")/../../bin/hyperlocal-agent"; do
        if [[ -x "$candidate" ]]; then
            BINARY_SRC="$candidate"
            break
        fi
    done
fi

if [[ ! -x "${BINARY_SRC:-}" ]]; then
    echo "Could not find the hyperlocal-agent binary. Pass --binary PATH." >&2
    exit 1
fi

OS="$(uname -s)"

echo "==> Checking prerequisites"
if ! command -v wg >/dev/null 2>&1; then
    echo "    wireguard-tools is not installed. Install it first:" >&2

    if [[ "$OS" == "Darwin" ]]; then
        echo "      brew install wireguard-tools" >&2
    else
        echo "      apt install wireguard-tools    # or dnf/pacman equivalent" >&2
    fi

    exit 1
fi

if [[ "$OS" == "Darwin" ]]; then
    # macOS has no kernel WireGuard; tunnels are userspace wireguard-go
    # processes on utun devices.
    if ! command -v wireguard-go >/dev/null 2>&1; then
        echo "    wireguard-go is not installed. macOS has no kernel WireGuard:" >&2
        echo "      brew install wireguard-go" >&2
        exit 1
    fi

    # pf only consults the agent's anchor if the main ruleset references it.
    if ! grep -q "anchor \"hyperlocal\"" /etc/pf.conf 2>/dev/null; then
        echo "    WARNING: /etc/pf.conf does not reference the hyperlocal anchor, so"
        echo "             policy will not be enforced. Add these two lines:"
        echo "               anchor \"hyperlocal\""
        echo "               load anchor \"hyperlocal\" from \"/etc/pf.anchors/hyperlocal\""
        echo "             then: sudo pfctl -f /etc/pf.conf -e"
    fi
elif ! command -v nft >/dev/null 2>&1; then
    # Only a warning: the tunnel works without it, but the ACL's port
    # restrictions will not be enforced on this machine.
    echo "    WARNING: nftables is not installed, so port-level policy will not"
    echo "             be enforced here. Peer-level isolation still applies."
fi

echo "==> Installing $BINARY_DEST"
install -d -m 0755 "$(dirname "$BINARY_DEST")"
install -m 0755 "$BINARY_SRC" "$BINARY_DEST"

echo "==> Preparing $STATE_DIR"
install -d -m 0700 "$STATE_DIR"

if [[ -n "$TOKEN" ]]; then
    echo "==> Enrolling"
    "$BINARY_DEST" enroll \
        --server "$SERVER" \
        --token "$TOKEN" \
        --ssh-user "$SSH_USER" \
        --state-dir "$STATE_DIR"
else
    echo "==> No token given, assuming this device is already enrolled"
fi

echo "==> Installing the service"

if [[ "$OS" == "Darwin" ]]; then
    PLIST_SRC="$(dirname "$0")/../deploy/hyperlocal-agent.plist"
    PLIST_DEST=/Library/LaunchDaemons/com.mcgstrategic.hyperlocal-agent.plist

    sed -e "s|<string>/usr/local/bin/hyperlocal-agent</string>|<string>$BINARY_DEST</string>|" \
        "$PLIST_SRC" > "$PLIST_DEST"
    chmod 0644 "$PLIST_DEST"

    launchctl unload "$PLIST_DEST" 2>/dev/null || true
    launchctl load -w "$PLIST_DEST"

    echo
    echo "Installed. This device's address and status:"
    "$BINARY_DEST" status --state-dir "$STATE_DIR"
    echo
    echo "Approve it in the admin panel if it is still pending, then:"
    echo "  sudo launchctl list | grep hyperlocal"
    echo "  tail -f /var/log/hyperlocal-agent.log"
    exit 0
fi

UNIT_SRC="$(dirname "$0")/../deploy/hyperlocal-agent.service"

if [[ -f "$UNIT_SRC" ]]; then
    # The packaged unit carries the default paths so it is readable and usable
    # on its own; rewrite ExecStart so a custom prefix is actually honoured.
    sed -e "s|^ExecStart=.*|ExecStart=$BINARY_DEST run --apply --interval 1m --interface $INTERFACE --state-dir $STATE_DIR|" \
        "$UNIT_SRC" > "$UNIT_DEST"
    chmod 0644 "$UNIT_DEST"
else
    cat > "$UNIT_DEST" <<UNIT
[Unit]
Description=Hyperlocal agent
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
ExecStart=$BINARY_DEST run --apply --interval 1m --interface $INTERFACE --state-dir $STATE_DIR
Restart=always
RestartSec=5
AmbientCapabilities=CAP_NET_ADMIN

[Install]
WantedBy=multi-user.target
UNIT
fi

if command -v systemctl >/dev/null 2>&1; then
    systemctl daemon-reload
    systemctl enable --now hyperlocal-agent
else
    # Not every machine runs systemd. Everything else is already in place, so
    # say what remains rather than failing at the last step.
    echo "    systemctl not found. Start the agent yourself with:"
    echo "      $BINARY_DEST run --apply --state-dir $STATE_DIR"
fi

echo
echo "Installed. This device's address and status:"
"$BINARY_DEST" status --state-dir "$STATE_DIR"
echo
echo "Approve it in the admin panel if it is still pending, then:"
echo "  systemctl status hyperlocal-agent"
echo "  journalctl -u hyperlocal-agent -f"
