# Installing the agent

Getting Linux and Windows machines onto the network.

For the specific case of reaching a home server and closing off SSH, see
[`home-server.md`](home-server.md). For where to host the control plane and
relay, see [`deployment.md`](deployment.md).

## Platform support

| Platform | Tunnel | Inbound policy | Outbound policy | tmux reporting |
|---|---|---|---|---|
| **Linux** | Kernel WireGuard, or `wireguard-go` | nftables | nftables | Yes |
| **macOS** | `wireguard-go` on a `utun` device | pf anchor | pf anchor | Yes |
| **Windows** | WireGuard for Windows tunnel service | Windows Firewall | **Not enforced** | n/a |

One of those needs explaining.

**Windows does not enforce the outbound half of your ACL.** Windows Firewall
gives an explicit block precedence over an explicit allow, so the "block the
private range, then permit these flows" shape that nftables expresses directly
cannot be built — a blanket block would swallow every allow and cut the tunnel
off entirely. Inbound needs no such trick, because Windows already blocks
unsolicited inbound by default, so adding allows for the granted flows leaves
everything else refused.

This matters less than it sounds. Outbound narrowing is defence in depth: what a
peer will accept is decided by that peer's own inbound rules, which it enforces
itself. A Windows machine talking to a Linux peer is still held to the policy —
by the Linux end. Two Windows machines talking to each other are constrained
inbound only.

macOS enforces both directions, because pf is last-match-wins like nftables:
block the interface, then let the passes below override it.

## Build

```bash
cd agent
make release          # every platform, into ../dist
```

Or for the machine you are on:

```bash
make                  # ../bin/tailnet-agent and ../bin/tailnet-relay
```

## Before you start

Mint an enrollment token in the admin panel under **Enrollment tokens**. Set the
use count to the number of machines you are installing — the plaintext is shown
once and cannot be recovered, so copy it then.

Give the token the tags your ACL rules reference. Tags come from the token
rather than from the machine, so a device cannot assign itself into a policy
group.

## Linux

Install `wireguard-tools` first:

```bash
sudo apt install wireguard-tools      # or dnf / pacman
```

Then:

```bash
sudo ./agent/scripts/install.sh \
    --server https://your-control-plane \
    --token tnc_... \
    --ssh-user youruser
```

That installs the binary to `/usr/local/bin`, creates `/var/lib/tailnet-agent`
with owner-only permissions, enrols the device, and starts a systemd service.

Useful options: `--interface` for a tunnel name other than `wg0`, `--binary` to
point at a specific build, and `PREFIX=` to install somewhere other than
`/usr/local`. On a machine without systemd the script does everything else and
tells you the command to run.

```bash
systemctl status tailnet-agent
journalctl -u tailnet-agent -f
tailnet-agent status
```

## macOS

Install the tools with Homebrew:

```bash
brew install wireguard-tools wireguard-go
```

macOS has no kernel WireGuard, so tunnels are userspace `wireguard-go`
processes on `utun` devices. The kernel picks the utun number, and the agent
reads back whichever it was given.

pf only consults the agent's rules if the main ruleset references its anchor.
Add these two lines to `/etc/pf.conf`:

```
anchor "tailnet"
load anchor "tailnet" from "/etc/pf.anchors/tailnet"
```

Then enable pf:

```bash
sudo pfctl -f /etc/pf.conf -e
```

The install script warns if this is missing rather than silently leaving the
machine unenforced.

```bash
sudo ./agent/scripts/install.sh \
    --server https://your-control-plane \
    --token tnc_... \
    --ssh-user youruser
```

That installs a launchd daemon running as root, which is needed to create a
utun and load pf rules.

```bash
sudo launchctl list | grep tailnet
tail -f /var/log/tailnet-agent.log
wg show
```

## Windows

Install [WireGuard for Windows](https://www.wireguard.com/install/) first. It
provides the signed kernel driver plus `wireguard.exe` and `wg.exe`, which the
agent drives. Make sure `C:\Program Files\WireGuard` is on `PATH`.

The agent is a command-line tool rather than a graphical installer, so it is
run from a shell. Double-clicking the `.exe` opens a console, prints its usage
and closes again — expected, not a fault.

From an **elevated** PowerShell prompt:

```powershell
.\agent\scripts\install.ps1 `
    -Server https://your-control-plane `
    -Token tnc_... `
    -SshUser youruser
```

That installs to `C:\Program Files\Tailnet Agent`, locks
`C:\ProgramData\tailnet-agent` down to SYSTEM and Administrators, enrols, and
registers a startup task running as SYSTEM.

```powershell
Get-ScheduledTask -TaskName TailnetAgent
wg show
& 'C:\Program Files\Tailnet Agent\tailnet-agent.exe' status
```

**Why a scheduled task rather than a service.** A Windows service must implement
the Service Control Manager protocol, which would mean pulling in
`golang.org/x/sys` and a Windows-only code path. A startup task running as
SYSTEM gets the same result — privileged, automatic, restarted on failure —
without the dependency. If you would rather have a real service, `sc.exe` plus a
wrapper like NSSM works, or the SCM protocol can be added.

## Approving devices

New devices land in **pending** and receive no configuration until approved. The
Devices list shows a badge with the count waiting.

Approve them, then the agents pick up their peer maps within a poll.

## Checking it worked

On any device:

```
tailnet-agent status
```

Then from one machine to another, using the private addresses shown in the panel:

```bash
ping 100.100.0.3
ssh you@100.100.0.3
```

If nothing connects, work down this list:

| Check | Command |
|---|---|
| Is the device approved? | The panel, or the agent log saying it is waiting |
| Is there a tunnel? | `wg show` — look for a recent handshake |
| Does policy permit it? | The ACL rules; traffic matching no rule is denied |
| Is the firewall the problem? | Linux: `nft list table inet tailnet`; macOS: `pfctl -a tailnet -sr` |
| Is it relayed? | Agent log: "relaying peers with no direct path" |

A peer with no handshake and no relay means no reachable path — either forward a
UDP port at one end, or enable the relay.

## Upgrading

Re-run the install script without `--token`. The device keeps its identity,
address and keys; only the binary and service definition are replaced.

## Removing a device

Revoke it in the panel — that destroys its credentials immediately and keeps its
address reserved so it is not handed to something else. Then on the machine:

```bash
sudo systemctl disable --now tailnet-agent                              # Linux
sudo launchctl unload /Library/LaunchDaemons/com.mcgstrategic.tailnet-agent.plist  # macOS
Unregister-ScheduledTask -TaskName TailnetAgent                         # Windows
```
