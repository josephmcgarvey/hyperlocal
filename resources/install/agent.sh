#!/bin/sh
#
# Hyperlocal agent installer for Linux and macOS.
#
# Served by the control plane, which substitutes its own URL below, so a machine
# needs one command and no prior knowledge of where anything lives:
#
#   curl -fsSL __SERVER_URL__/install | sudo sh
#
# With no token it prints a short code to type into the panel. Pass
# --token hl_… instead to join without anyone at a keyboard.
#
# POSIX sh on purpose: it is piped into whatever /bin/sh is, which on Debian is
# dash, so bash-isms would fail on exactly the machines this is meant to serve.
#
# Unlike agent/scripts/install.sh in the repository, this script is
# self-contained. It downloads the binary and embeds the service definitions,
# because a piped script has no checkout to read sibling files from.

set -eu

SERVER="__SERVER_URL__"
TOKEN=""
SSH_USER="${SUDO_USER:-$(id -un)}"
INTERFACE="wg0"
PREFIX="${PREFIX:-/usr/local}"
BIN="${PREFIX}/bin/hyperlocal-agent"
STATE_DIR="${STATE_DIR:-/var/lib/hyperlocal-agent}"
LISTEN_PORT="${LISTEN_PORT:-}"

say()  { echo "==> $*"; }
warn() { echo "    warning: $*" >&2; }
die()  { echo "error: $*" >&2; exit 1; }

while [ $# -gt 0 ]; do
    case "$1" in
        --token)     TOKEN="${2:-}"; shift 2 ;;
        --ssh-user)  SSH_USER="${2:-}"; shift 2 ;;
        --interface) INTERFACE="${2:-}"; shift 2 ;;
        --server)    SERVER="${2:-}"; shift 2 ;;
        -h|--help)
            echo "usage: install --token TOKEN [--ssh-user NAME] [--interface NAME]"
            exit 0
            ;;
        *) die "unknown option: $1" ;;
    esac
done

[ "$(id -u)" -eq 0 ] || die "run this with sudo: it installs a system service"

# Keep the port an existing install listens on. A second server behind the same
# router is moved to its own forwarded port, and an upgrade that put it back on
# the default would silently cut it off from every machine outside the building.
if [ -z "$LISTEN_PORT" ]; then
    LISTEN_PORT="$(sed -n \
        -e 's/.*--listen-port \([0-9][0-9]*\).*/\1/p' \
        -e 's/.*--listen-port<\/string><string>\([0-9][0-9]*\)<.*/\1/p' \
        /etc/systemd/system/hyperlocal-agent.service \
        /Library/LaunchDaemons/com.mcgstrategic.hyperlocal-agent.plist 2>/dev/null | head -n 1)"
    LISTEN_PORT="${LISTEN_PORT:-51827}"
fi

# ---------------------------------------------------------------------------
# Which build to fetch
# ---------------------------------------------------------------------------

os="$(uname -s)"
arch="$(uname -m)"

case "$arch" in
    x86_64|amd64)  arch="amd64" ;;
    aarch64|arm64) arch="arm64" ;;
    *) die "unsupported architecture: $arch" ;;
esac

case "$os" in
    Linux)  platform="linux-$arch" ;;
    Darwin) platform="darwin-$arch" ;;
    *) die "unsupported operating system: $os" ;;
esac

say "Installing the Hyperlocal agent for $platform"

# ---------------------------------------------------------------------------
# WireGuard
# ---------------------------------------------------------------------------

if [ "$os" = "Darwin" ]; then
    # macOS has no kernel WireGuard, so wireguard-go carries the tunnel and wg
    # only configures it. Both are needed; having wg alone is not enough.
    #
    # Homebrew installs outside the system paths, and sudo does not always pass
    # the caller's PATH through, so look for both where Homebrew puts them.
    PATH="/opt/homebrew/bin:/usr/local/bin:$PATH"

    if command -v wg >/dev/null 2>&1 && command -v wireguard-go >/dev/null 2>&1; then
        say "WireGuard tools already present"
    else
        brew=""
        for candidate in /opt/homebrew/bin/brew /usr/local/bin/brew; do
            if [ -x "$candidate" ]; then
                brew="$candidate"
                break
            fi
        done

        [ -n "$brew" ] || die "Homebrew is not installed; install it from https://brew.sh, then run this again"

        # Homebrew refuses to run as root, so drop back to the invoking user.
        [ -n "${SUDO_USER:-}" ] && [ "$SUDO_USER" != "root" ] \
            || die "run this with sudo from your own account, or first run: brew install wireguard-tools wireguard-go"

        say "Installing wireguard-tools and wireguard-go via Homebrew"
        sudo -u "$SUDO_USER" "$brew" install wireguard-tools wireguard-go

        command -v wg >/dev/null 2>&1 || die "wg is still missing after installing wireguard-tools"
        command -v wireguard-go >/dev/null 2>&1 || die "wireguard-go is still missing after installing it"
    fi
elif command -v wg >/dev/null 2>&1; then
    say "WireGuard tools already present"
else
    say "Installing wireguard-tools"
    if command -v apt-get >/dev/null 2>&1; then
        # A failing update used to skip the install silently: one stale entry in
        # sources.list, such as Linode's retired Longview repository, is enough
        # to fail it. The packages already listed are usually new enough.
        apt-get update -qq || warn "apt-get update failed; trying the install anyway. Remove the failing entry from /etc/apt/sources.list.d to fix it."
        apt-get install -y wireguard-tools
    elif command -v dnf >/dev/null 2>&1; then
        dnf install -y wireguard-tools
    elif command -v pacman >/dev/null 2>&1; then
        pacman -Sy --noconfirm wireguard-tools
    else
        die "no supported package manager found; install wireguard-tools yourself"
    fi
    command -v wg >/dev/null 2>&1 || die "wg is still missing after installing wireguard-tools"
fi

if [ "$os" = "Linux" ] && ! command -v nft >/dev/null 2>&1; then
    warn "nftables is not installed, so port-level policy will not be enforced here"
fi

# ---------------------------------------------------------------------------
# The binary
# ---------------------------------------------------------------------------

say "Downloading the agent from $SERVER"

tmp="$(mktemp)"
trap 'rm -f "$tmp"' EXIT

url="$SERVER/agent/download/$platform"
[ -n "$TOKEN" ] && url="$url?token=$TOKEN"

curl -fsSL "$url" -o "$tmp" || die "could not download the agent from $SERVER"

# Refuse anything that is not a program. A misconfigured download once handed
# back GitHub's JSON description of the file, which was installed and then
# failed on every line with "not found". ELF on Linux; Mach-O, thin or
# universal, on a Mac.
magic="$(head -c 4 "$tmp" | od -An -tx1 | tr -d ' \n')"
case "$magic" in
    7f454c46|cffaedfe|cefaedfe|cafebabe) ;;
    *) die "the download from $url is not an agent program (it starts: $(head -c 60 "$tmp" | tr -d '\n')). Check the release settings under System settings, Agents." ;;
esac

chmod 0755 "$tmp"
# /usr/local/bin does not exist on a fresh Apple Silicon Mac, where Homebrew
# lives under /opt/homebrew instead, and BSD install fails writing its temporary
# file into a missing directory.
install -d -m 0755 "$(dirname "$BIN")"
install -m 0755 "$tmp" "$BIN"

mkdir -p "$STATE_DIR"
chmod 0700 "$STATE_DIR"

# ---------------------------------------------------------------------------
# macOS packet filter
# ---------------------------------------------------------------------------
#
# pf consults the agent's rules only if the main ruleset references its anchor.
# The repository script warns and leaves this to the reader; here it is done,
# since an unattended install has nobody to read the warning.

if [ "$os" = "Darwin" ]; then
    if grep -q 'anchor "hyperlocal"' /etc/pf.conf 2>/dev/null; then
        say "pf already references the hyperlocal anchor"
    else
        say "Adding the hyperlocal anchor to /etc/pf.conf"
        cp /etc/pf.conf "/etc/pf.conf.hyperlocal-backup.$(date +%s)"
        printf '\nanchor "hyperlocal"\nload anchor "hyperlocal" from "/etc/pf.anchors/hyperlocal"\n' >> /etc/pf.conf
        pfctl -f /etc/pf.conf -e 2>/dev/null || warn "could not reload pf; run: sudo pfctl -f /etc/pf.conf -e"
    fi
fi

# ---------------------------------------------------------------------------
# Enrol
# ---------------------------------------------------------------------------

# An identity outranks a token — but only an identity the control plane still
# honours. Deleting a device in the panel leaves the machine holding one that can
# never authenticate again, and simply keeping it is how a machine ends up
# installed, running and permanently unable to rejoin. `verify` asks the server
# which case this is, and reports the answer in its exit status.
identity="none"

if [ -f "$STATE_DIR/state.json" ]; then
    # `|| probe=$?` because `set -e` would otherwise abort here: a non-zero exit
    # is this command's answer, not a failure to run it.
    probe=0
    "$BIN" verify --server "$SERVER" --state-dir "$STATE_DIR" || probe=$?

    case "$probe" in
        0) identity="valid" ;;
        3) identity="rejected" ;;
        4) identity="revoked" ;;
        *) identity="unknown" ;;
    esac
fi

if [ "$identity" = "valid" ]; then
    say "Already enrolled, keeping this device's identity"
    if [ -n "$TOKEN" ]; then
        say "Ignoring --token: this machine has already joined"
    fi
elif [ "$identity" = "unknown" ]; then
    # The control plane could not be reached, so nothing is known about this
    # identity. Keep it: throwing away a working enrollment because the network
    # was down once is far worse than leaving the question to the next run.
    warn "could not reach the control plane to check this identity, so it has been left alone"
elif [ "$identity" = "revoked" ]; then
    # Revocation is a decision somebody made. Re-enrolling here would quietly
    # overturn it, and an installer is the wrong place to overrule an operator.
    warn "this device has been revoked; delete it in the panel first if you intend this machine to rejoin"
elif [ -n "$TOKEN" ]; then
    if [ "$identity" = "rejected" ]; then
        say "The control plane does not recognise this machine, so it is enrolling again"
        rm -f "$STATE_DIR/state.json"
    fi

    say "Enrolling with $SERVER"
    "$BIN" enroll --server "$SERVER" --token "$TOKEN" \
        --ssh-user "$SSH_USER" --state-dir "$STATE_DIR"
else
    if [ "$identity" = "rejected" ]; then
        say "The control plane does not recognise this machine, so it is enrolling again"
        rm -f "$STATE_DIR/state.json"
    fi

    # No token and no usable identity: ask to be let in instead. The agent prints
    # a short code and waits for an operator to approve it in the panel, so
    # nothing secret has to be copied onto this machine.
    "$BIN" activate --server "$SERVER" --ssh-user "$SSH_USER" --state-dir "$STATE_DIR"
fi

# ---------------------------------------------------------------------------
# Service
# ---------------------------------------------------------------------------

say "Installing the service"

if [ "$os" = "Darwin" ]; then
    plist="/Library/LaunchDaemons/com.mcgstrategic.hyperlocal-agent.plist"

    cat > "$plist" <<PLIST
<?xml version="1.0" encoding="UTF-8"?>
<!DOCTYPE plist PUBLIC "-//Apple//DTD PLIST 1.0//EN" "http://www.apple.com/DTDs/PropertyList-1.0.dtd">
<plist version="1.0">
<dict>
    <key>Label</key><string>com.mcgstrategic.hyperlocal-agent</string>
    <key>ProgramArguments</key>
    <array>
        <string>$BIN</string>
        <string>run</string>
        <string>--apply</string>
        <string>--interval</string><string>1m</string>
        <string>--interface</string><string>$INTERFACE</string>
        <string>--listen-port</string><string>$LISTEN_PORT</string>
        <string>--state-dir</string><string>$STATE_DIR</string>
    </array>
    <key>RunAtLoad</key><true/>
    <key>KeepAlive</key><true/>
    <key>UserName</key><string>root</string>
    <key>EnvironmentVariables</key>
    <dict>
        <!-- launchd's default PATH leaves out Homebrew, where wg and
             wireguard-go live, and the agent runs both by name. -->
        <key>PATH</key><string>/opt/homebrew/bin:/usr/local/bin:/usr/bin:/bin:/usr/sbin:/sbin</string>
    </dict>
    <key>StandardOutPath</key><string>/var/log/hyperlocal-agent.log</string>
    <key>StandardErrorPath</key><string>/var/log/hyperlocal-agent.log</string>
</dict>
</plist>
PLIST

    launchctl unload "$plist" 2>/dev/null || true
    launchctl load -w "$plist"
else
    cat > /etc/systemd/system/hyperlocal-agent.service <<UNIT
[Unit]
Description=Hyperlocal agent
Documentation=$SERVER
After=network-online.target
Wants=network-online.target

[Service]
Type=simple
ExecStart=$BIN run --apply --interval 1m --interface $INTERFACE --listen-port $LISTEN_PORT --state-dir $STATE_DIR
Restart=always
RestartSec=5
AmbientCapabilities=CAP_NET_ADMIN

[Install]
WantedBy=multi-user.target
UNIT

    if command -v systemctl >/dev/null 2>&1; then
        systemctl daemon-reload
        systemctl enable hyperlocal-agent

        # restart, not `enable --now`. The latter starts a stopped unit and
        # leaves a running one alone, so upgrading in place would swap the
        # binary on disk while the old process kept running — an upgrade that
        # silently does nothing. restart covers both cases.
        systemctl restart hyperlocal-agent
    else
        warn "systemctl not found. Start the agent yourself with:"
        echo "      $BIN run --apply --state-dir $STATE_DIR"
    fi
fi

# ---------------------------------------------------------------------------
# Host firewall
# ---------------------------------------------------------------------------
#
# A router port forward does not help if the host drops the packet after
# delivery, and that failure is invisible: WireGuard answers nothing it cannot
# authenticate, so it looks exactly like no route at all.

if command -v ufw >/dev/null 2>&1 && ufw status 2>/dev/null | grep -q "^Status: active"; then
    say "Allowing UDP $LISTEN_PORT through ufw"
    ufw allow "$LISTEN_PORT/udp" >/dev/null
fi

echo
say "Installed."
"$BIN" status --state-dir "$STATE_DIR" || true
