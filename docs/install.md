# Installing the agent

This document is the platform reference for the agent. It describes what the
agent does on each operating system, and how to install it using the supplied
scripts. For a step-by-step walkthrough that assumes no prior knowledge, read
[`getting-started.md`](getting-started.md) instead.

For the specific case of reaching a machine at home and closing the SSH port on
your router, see [`home-server.md`](home-server.md). For letting other people
reach a server, see [`team-access.md`](team-access.md). For guidance on where to
host the control plane and the relay, see [`deployment.md`](deployment.md). For
what the agent is actually doing while it runs, see
[`architecture.md`](architecture.md).

Each section below names the machine on which its steps are performed. Unless
stated otherwise, the machine is the client that is joining the network.

## The one-line install

**Perform this step on:** each client machine.

The control plane serves an installer with its own address already in it, so a
machine needs one command and no prior setup. Create an enrollment token in the
panel first if you want an unattended install, then on the machine:

```bash
curl -fsSL https://your-control-plane/install | sudo sh
```

```zsh
# macOS, from your own account without sudo; also installs Homebrew
curl -fsSL https://your-control-plane/install/mac | zsh
```

```powershell
# Windows, from an elevated PowerShell
irm https://your-control-plane/install.ps1 | iex
```

The shell installer is also served at `/install.sh`, but use `/install`: some
hosts, Laravel Cloud among them, refuse any path ending in `.sh` with a 403
before the request reaches the control plane.

There is nothing to paste in. The machine prints a short code:

```
To add this machine, open:

    https://your-control-plane/activate

and enter this code:

    UYTU-9W7Y

Waiting for approval — this code expires in 15 minutes.
```

Open that page, type the code, and choose the network and tags the machine
joins with. It is connected within a few seconds. The code is short enough to
read aloud, and drawn from an alphabet with no characters that look alike, so
it can be relayed to somebody sitting at the machine.

Because the operator chooses the network and tags at approval, a machine still
cannot place itself into a policy group — the same guarantee an enrollment
token gives, decided at approval rather than at minting.

Approve only a machine you are expecting. An activation request is
unauthenticated, so everything the panel shows about it — hostname, operating
system, address — is what the machine claimed, not something verified.

### Unattended installs

For a machine with nobody at a keyboard, pass a token instead and it joins
without waiting:

```bash
curl -fsSL https://your-control-plane/install | sudo sh -s -- --token hl_YOURTOKEN
```

```powershell
$env:HYPERLOCAL_TOKEN = 'hl_YOURTOKEN'; irm https://your-control-plane/install.ps1 | iex
```

Either way, the script installs WireGuard if it is missing, downloads the agent
build matching the machine, registers the service, opens UDP 51827 if `ufw` is
active, and on macOS adds the packet-filter anchor the agent's rules load into.
Re-running it on a machine that is already enrolled upgrades in place, keeping
the device's identity, address and keys.

For this to work an administrator must fill in **Administration → System
settings → Agents**: the repository that publishes the builds, and a read-only
access token for it. The token stays on the control plane — the panel resolves
each download on the device's behalf, so no device ever holds a credential for
your repository. Pin **Release tag** to hold a fleet at one version, or leave it
blank to track the newest release.

Enable **Approve devices automatically** on the network as well, and a new
machine goes from nothing to a working tunnel with no panel step at all.

The rest of this document covers installing from a checkout, which is what you
want when building the agent yourself.

## Keeping agents up to date

**Perform this step on:** each machine.

Re-run the installer with no token. The device keeps its identity, address and
keys; only the binary and the service definition are replaced.

```bash
curl -fsSL https://your-control-plane/install | sudo sh
```

To see which machines are behind, open **Administration → Agent health**. It
names the version being served, counts the devices behind it, shows the spread
across the fleet, and lists each machine that still needs the installer run on
it, with its network, address and version. That list is the work queue, and it
empties as you work through it.

Nothing has to be configured for that: the version being served is read from the
release the download endpoint hands out, so the comparison is against what
devices would actually get. **Check for a new release** on that page re-reads it
immediately, since the lookup is cached for an hour.

Set **Minimum agent version** under **Administration → System settings → Agents**
to override it. A version typed there wins over the release on offer, which is
what you want mid-rollout, when a release is known bad, or when a release
contains nothing for the agent — a relay-only release still moves the tag, and
would otherwise flag a fleet that needs no attention.

Devices behind the expected version are also badged on the device list, and a
filter there shows only those. The badge clears when the agent next heartbeats
with its new version, usually within a minute of upgrading. An agent that is
behind says so in its own log too, once per version rather than once per poll:

```
WARN this agent is behind the version the control plane is serving running=0.6.0 available=0.7.0
```

A device with no version reported is never badged. That is not an oversight:
anything joined by exported configuration runs no agent and will never report
one, and flagging those daily would teach you to ignore the badge that matters.

Version comparison tolerates what agents actually report. A release stamps
`v0.4.0`, a build two commits past that tag stamps `v0.4.0-2-g5694680-dirty`,
and a local build stamps `dev`. The leading `v` and anything after the first
hyphen are ignored, so a build past a tag does not count as behind it, and a
`dev` build is never flagged.

## Devices that cannot run the agent

A tablet, a phone or a router speaks WireGuard but has nowhere to put a daemon.
Add one from **Network → Add a device by QR code**: choose the network and tags,
and the panel registers the device and shows a configuration to scan with the
WireGuard app.

The key pair is generated in your browser and only the public half is sent, so
the control plane holds nothing that could build a tunnel — the same guarantee
that applies to agent machines, arrived at differently.

Such a device is an ordinary peer. It appears in the other machines' peer maps,
which is what makes their firewalls grant it, and it is bound by their policy
exactly as an agent machine is. Without a rule permitting it, the tunnel comes
up and carries nothing.

What it does not get is what the agent provides:

| | Agent machines | Exported configuration |
|---|---|---|
| Peer map updates | Every poll | A snapshot; export again after a policy change |
| Outbound policy on the device | Enforced | Not enforced |
| Key rotation | Automatic | Manual |
| Heartbeats, endpoint discovery, relay fallback | Yes | No |

The outbound gap matters less than it looks, for the same reason it does not
much matter on Windows: what a peer accepts is decided by that peer's own
inbound rules, which it enforces itself.

Set `AllowedIPs` to the network's range rather than `0.0.0.0/0` unless you
intend all of the device's traffic to go through the tunnel. The exported
configuration already does this.

## Platform support

The agent runs on Linux, macOS and Windows. The mechanism it uses to establish
the tunnel and to enforce policy differs on each platform.

The Linux builds are statically linked and carry no libc dependency, so they run
on distributions far older than the machine that built them — Ubuntu 20.04 and
back. A build that reports `GLIBC_2.34 not found` predates this and is fixed by
downloading the current one.

| Platform | Tunnel | Inbound policy | Outbound policy |
|---|---|---|---|
| **Linux** | Kernel WireGuard, or `wireguard-go` | nftables | nftables |
| **macOS** | `wireguard-go` on a `utun` device | pf anchor | pf anchor |
| **Windows** | WireGuard for Windows tunnel service | Windows Firewall | **Not enforced** |

One entry in that table requires explanation.

**Windows does not enforce the outbound half of your ACL.** Windows Firewall
always gives an explicit block rule precedence over an explicit allow rule.
Consequently the rule structure that nftables expresses directly, in which the
private range is blocked and specific flows are then permitted, cannot be
constructed on Windows: a blanket block rule would take precedence over every
allow rule and would disable the tunnel entirely. Inbound policy does not require
that structure, because Windows already blocks unsolicited inbound traffic by
default, so adding allow rules for the permitted flows leaves everything else
refused.

The practical effect is smaller than it appears. Outbound restriction is defence
in depth: what a peer will accept is determined by that peer's own inbound rules,
which it enforces itself. A Windows machine communicating with a Linux peer is
therefore still held to your policy, enforced at the Linux end. Only
communication between two Windows machines is constrained in the inbound
direction alone.

macOS enforces both directions, because pf resolves rules on a last-match-wins
basis in the same way that nftables does. The agent blocks the interface and then
adds pass rules below that block, which override it.

Peer isolation itself is absolute on all three platforms, because it is enforced
cryptographically rather than by a firewall. A machine that does not appear in
your peer map holds no key for your machines and cannot establish a tunnel to
them.

## Build the binaries

**Perform these steps on:** any machine with Go 1.26 or newer installed. This is
commonly the control plane server.

To build for every supported platform at once, producing the binaries in
`../dist`:

```bash
cd agent
make release
```

To build only for the machine you are currently on, producing
`../bin/hyperlocal-agent` and `../bin/hyperlocal-relay`:

```bash
make
```

## Before you install

**Perform these steps in:** the admin panel, in a browser.

Create an enrollment token under **Enrollment tokens**. Set the use count to the
number of machines you are installing. The token's plaintext value is displayed
once, immediately after you save the record, and cannot be recovered afterwards,
so copy it at that point.

Apply to the token whichever tags your ACL rules reference. Tags are applied by
the token rather than declared by the machine, which means that a device cannot
assign itself into a policy group that you did not intend it to join.

## Linux

**Perform these steps on:** each Linux client machine.

Install the WireGuard userspace tools first.

```bash
sudo apt install wireguard-tools      # or dnf, or pacman
```

### If the tunnel handshakes but carries nothing

Check the network's address pool against what else runs on these machines.
Tailscale installs a firewall rule dropping packets sourced from
`100.64.0.0/10` that arrive on any interface other than its own, so a pool
inside that range produces a tunnel which handshakes and then passes no
traffic. Packets reach the interface — `tcpdump` sees them — and are discarded
before the service they were addressed to, which is indistinguishable from the
far end refusing them.

Use a pool outside `100.64.0.0/10` when any machine runs Tailscale, or remove
Tailscale from those machines.

If small exchanges work and anything larger stalls — SSH connects and then hangs
at key exchange, a file copy sits at zero — that is packet size rather than
policy. The agent sets the tunnel to an MTU of 1280, which leaves room for the
relay's envelope on top of WireGuard's own; a tunnel built before that, or one
given a larger MTU by hand, loses full-size packets over the relay while
handshakes and keepalives cross perfectly well. Check with `ip link show wg0`,
and pass `--mtu` only if you know your paths carry more.

### If the agent cannot receive

The agent listens on UDP **51827**. Two things commonly take a port out from
under it, and neither announces itself — the other process receives the
handshakes, cannot authenticate them, and drops them, so both ends look
configured and no traffic passes.

**Another VPN already holds the port.** Tailscale defaults to 41641 and
WireGuard to 51820, which is why neither is used here. If something else has
51827, the agent says so at startup and names the remedy; run it with
`--listen-port` on a free port, or find the owner with `ss -lunp | grep 51827`.
The port a machine listens on is advertised to its peers, so changing it on one
machine is enough — the others retarget at their next poll.

**A host firewall drops it.** Permit inbound UDP on the port the agent
listens on. Forwarding the port on your router is not sufficient on its own,
because the host will still drop the packet after the router has delivered it.

```bash
sudo ufw status                  # skip the next line if this reports inactive
sudo ufw allow 51827/udp
```

The agent never opens that port for you and never blocks it either: the rules it
installs govern the tunnel interface alone, and every chain begins by accepting
anything that did not arrive on it. Opening the port belongs to whatever
firewall owns the machine — ufw, firewalld, a hosting panel, or a cloud
firewall. Watch for more than one: a managed firewall silently dropping tunnel
traffic looks exactly like a tunnel that is not working, because the agent's own
rules say the traffic is allowed and they are both true.

### Which machines need the port open

Not all of them. WireGuard is peer-to-peer, and a machine behind NAT reaches out
and is answered through its own mapping, which `PersistentKeepalive` holds open.
One side of each pair has to be reachable, or the relay carries it.

| Machine | Open the port? |
|---|---|
| A server with a stable public address | **Yes.** It becomes a direct peer for everything, with no relay hop |
| A laptop or workstation behind NAT | No. Nothing could forward to it anyway |
| Several servers behind the same router | **Yes, each on its own port.** See below |

### Several servers behind one router

A port forward points at exactly one machine, and the control plane advertises
each machine at the router's public address plus that machine's listen port.
Two servers left on the default port are therefore both advertised as
`public-address:51827`. Machines outside the building send the second server's
handshakes to the first, which cannot authenticate them and drops them without
a word. Machines inside the building reach both servers over the local network,
so the fault shows only from outside.

To confirm it, run `sudo wg show` on a machine outside the building. The
affected server's peer shows the shared public address on port 51827 and no
recent `latest handshake`.

Give every server after the first its own port, and forward that port to it.

1. **On the second server,** run the installer again with a new port. The
   device keeps its identity, address and keys.

   ```bash
   curl -fsSL https://your-control-plane/install | sudo LISTEN_PORT=51828 sh
   ```

   The installer opens the new port in `ufw` when `ufw` is active. Later runs
   of the installer, such as upgrades, keep the port the server already uses,
   so `LISTEN_PORT` is needed only when you change it.

2. **On the router,** forward UDP 51828 to that server's LAN address. Leave
   the existing 51827 forward as it is.

3. **On a machine outside the building,** wait about a minute for the next
   poll, then check that the peer now shows port 51828 with a recent handshake:

   ```bash
   sudo wg show
   nc -vz <server tunnel address> <service port>
   ```

Use 51829 for a third server, 51830 for a fourth, and so on, each with its own
forward.

Outbound UDP on that port has to be permitted everywhere, which it normally is.
Guest and corporate networks that allow only 80 and 443 are the exception, and
the relay does not currently dodge that, since it listens on 3478.

Then run the install script, substituting your control plane URL, your enrollment
token and the account you connect over SSH as.

```bash
sudo ./agent/scripts/install.sh \
    --server https://your-control-plane \
    --token hl_... \
    --ssh-user youruser
```

The script installs the binary to `/usr/local/bin`, creates
`/var/lib/hyperlocal-agent` with owner-only permissions, enrols the device, and
starts a systemd service.

Several options are available. Use `--interface` to give the tunnel a name other
than `wg0`, `--binary` to point the script at a specific build, and `PREFIX=` to
install somewhere other than `/usr/local`. On a machine without systemd the
script performs every other step and then prints the command you should run to
start the agent yourself.

Confirm that the installation succeeded with the following commands.

```bash
systemctl status hyperlocal-agent
journalctl -u hyperlocal-agent -f
hyperlocal-agent status
```

## macOS

**Perform these steps on:** each macOS client machine, as a user with
administrator rights.

### 1. Run the setup command

Open Terminal on the Mac and run this from your own account, **without**
`sudo`:

```bash
curl -fsSL https://your-control-plane/install/mac | zsh
```

The command does everything in order:

1. Asks for your Mac password once. The account must be an administrator.
2. Installs Homebrew if it is missing. The first install also downloads the
   Xcode Command Line Tools, which can take several minutes.
3. Adds Homebrew to your PATH in `~/.zprofile`, so `brew` and `wg` work in
   every new Terminal window.
4. Runs the agent installer, which installs WireGuard, the agent and its
   service.
5. Prints a short registration code and waits.

Enter the code under **Network → Activate a device** in the panel, choosing the
network and tags, and the machine connects within a few seconds. To join
without the code, pass a token: `… | zsh -s -- --token hl_…`, as described
under [Unattended installs](#unattended-installs).

Do not run it with `sudo`: Homebrew refuses to install as root, so the command
stops and says so.

#### Doing the same steps by hand

If Homebrew is already set up, or you would rather run each step yourself,
install Homebrew without `sudo`:

```bash
/bin/bash -c "$(curl -fsSL https://raw.githubusercontent.com/Homebrew/install/HEAD/install.sh)"
```

Then run the commands from its **Next steps** section. On an Apple Silicon Mac
those put `/opt/homebrew/bin` on your PATH:

```bash
echo 'eval "$(/opt/homebrew/bin/brew shellenv)"' >> ~/.zprofile
eval "$(/opt/homebrew/bin/brew shellenv)"
```

Then run the agent installer with `sudo`, from your own account rather than a
root shell. It installs WireGuard with Homebrew as your user, then prints the
registration code:

```bash
curl -fsSL https://your-control-plane/install | sudo sh
```

What the installer does on a Mac:

- Installs `wireguard-tools` and `wireguard-go` with Homebrew if either is
  missing, and stops with an explanation if Homebrew itself is not installed.
  Both are needed: macOS has no kernel WireGuard, so `wireguard-go` carries the
  tunnel on a `utun` device and `wg` configures it.
- Downloads the agent build for the Mac's architecture — Apple Silicon or Intel.
- Adds the `hyperlocal` anchor to `/etc/pf.conf`, keeping a timestamped backup
  of the original, and reloads and enables the packet filter. The packet filter
  consults the agent's rules only if the main ruleset references that anchor.
- Installs a launchd daemon at
  `/Library/LaunchDaemons/com.mcgstrategic.hyperlocal-agent.plist` that runs
  as `root`, which creating a utun device and loading pf rules both require.
  The daemon is given a PATH that includes `/opt/homebrew/bin` and
  `/usr/local/bin`: launchd's default PATH omits both, and the agent runs `wg`
  and `wireguard-go` by name.

A Mac set up with an installer from before December 2026 has a daemon without
that PATH, and logs `starting wireguard-go … is it installed?` even though it
is. Run the installer again to replace the daemon; the device keeps its
identity, address and keys.

### 2. Confirm that it worked

```bash
sudo launchctl list | grep hyperlocal
tail -f /var/log/hyperlocal-agent.log
sudo wg show
sudo pfctl -a hyperlocal -sr
```

If the WireGuard step fails, install it yourself with
`brew install wireguard-tools wireguard-go` and run the installer again; it
skips that step once both are present.

If the installer warned that it could not reload pf, run
`sudo pfctl -f /etc/pf.conf -e` yourself. Until then the tunnel works but the
Mac enforces none of your policy.

### Installing from a checkout

To install a build you made yourself, install Homebrew, then run
`brew install wireguard-tools wireguard-go` — the checkout installer does not
fetch them — and add the anchor to
`/etc/pf.conf` by hand:

```
anchor "hyperlocal"
load anchor "hyperlocal" from "/etc/pf.anchors/hyperlocal"
```

then run `sudo pfctl -f /etc/pf.conf -e` and the checkout installer:

```bash
sudo ./agent/scripts/install.sh \
    --server https://your-control-plane \
    --token hl_... \
    --ssh-user youruser
```

It checks for the anchor and warns if it is absent rather than leaving the
machine silently unenforced.

## Windows

**Perform these steps on:** each Windows client machine, in an elevated
PowerShell prompt.

Install [WireGuard for Windows](https://www.wireguard.com/install/) first. It
provides the signed kernel driver together with `wireguard.exe` and `wg.exe`,
both of which the agent invokes. Ensure that `C:\Program Files\WireGuard` is
present on the system `PATH`.

The agent is a command-line program rather than a graphical installer, so it must
be run from a shell. Double-clicking the executable opens a console window,
prints usage information and closes again. This is the expected behaviour and
does not indicate a fault.

From an **elevated** PowerShell prompt, run the install script.

```powershell
.\agent\scripts\install.ps1 `
    -Server https://your-control-plane `
    -Token hl_... `
    -SshUser youruser
```

The script installs the agent to `C:\Program Files\Hyperlocal Agent`, restricts
`C:\ProgramData\hyperlocal-agent` to the SYSTEM account and Administrators,
enrols the device, and registers a startup task that runs as SYSTEM.

Confirm that the installation succeeded with the following commands.

```powershell
Get-ScheduledTask -TaskName HyperlocalAgent
wg show
& 'C:\Program Files\Hyperlocal Agent\hyperlocal-agent.exe' status
```

### Why a scheduled task rather than a Windows service

A Windows service must implement the Service Control Manager protocol, which
would require adding a dependency on `golang.org/x/sys` and maintaining a
Windows-only code path. A startup task running as SYSTEM produces the same
outcome — the agent is privileged, starts automatically, and is restarted on
failure — without that dependency. If you would prefer a genuine service, you can
register one using `sc.exe` together with a wrapper such as NSSM, or the Service
Control Manager protocol can be implemented in the agent.

## Approving devices

**Perform this step in:** the admin panel.

A newly enrolled device is placed in the **pending** state and receives no
configuration until it is approved. The Devices list displays a badge showing how
many devices are waiting.

Approve each device you recognise. The corresponding agents collect their peer
maps at their next poll.

Each device arrives named after its own hostname, and that name is what the
panel lists it by. Rename it to whatever you will recognise in six months —
the hostname stays visible beneath, and search matches either. The hostname
itself cannot be edited: it is what the machine calls itself, and it is how its
own logs and your ACL selectors refer to it, so changing it here would only make
the panel disagree with the device.

## Checking that it worked

**Perform these steps on:** any two client machines.

First, ask the agent what it believes its own configuration to be.

```
hyperlocal-agent status
```

Then, from one machine, contact another using the private addresses shown in the
admin panel.

```bash
ping 10.99.0.3
ssh you@10.99.0.3
```

If nothing connects, work down the following list.

| Check | How to check it |
|---|---|
| Is the device approved? | The admin panel, or the agent log reporting that it is waiting |
| Is there a tunnel? | `wg show` — look for a recent handshake |
| Does policy permit the traffic? | The ACL rules; traffic matching no rule is denied |
| Is the local firewall the problem? | Linux: `nft list table inet hyperlocal`; macOS: `pfctl -a hyperlocal -sr` |
| Is the connection being relayed? | The agent log, which reports "relaying peers with no direct path" |

A peer that has produced no handshake and is not being relayed has no reachable
path. Either forward a UDP port at one end, or enable the relay.

## Upgrading the agent

**Perform this step on:** each client machine.

Run the install script again, omitting `--token`, exactly as
[Keeping agents up to date](#keeping-agents-up-to-date) describes for the hosted
installer. The device retains its identity, its address and its keys; only the
binary and the service definition are replaced.

## Removing a device

**Perform the first step in:** the admin panel. **Perform the second on:** the
machine being removed.

### Revoke or delete?

The two are not interchangeable, and the difference decides whether the machine
can ever rejoin by itself.

| | What it does | What the machine's agent sees |
|---|---|---|
| **Revoke** | Destroys the credential and keeps the address reserved, so it is never reissued | `verify` reports `revoked`, and the installer refuses to re-enrol — undoing a revocation has to be a deliberate act |
| **Delete** | Removes the record entirely and frees the address | `verify` reports `rejected`, and re-running the installer enrols the machine again as a new device |

Revoke a machine you want kept out. Delete one you are decommissioning, or one
you intend to re-enrol from scratch.

### Then uninstall on the machine itself

```bash
sudo hyperlocal-agent uninstall                                          # Linux and macOS
```

```powershell
& 'C:\Program Files\Hyperlocal Agent\hyperlocal-agent.exe' uninstall    # Windows, elevated
```

That removes the service, the tunnel, the firewall rules this agent installed,
and the machine's identity, and surrenders the credential if the control plane
can still be reached. It prints only the steps that actually succeeded, so read
its output rather than assuming a clean sweep.

Two things it deliberately does not do:

- **It ignores `--apply`.** There is no useful rehearsal of a teardown, so
  `uninstall` always acts for real.
- **It leaves its own binary behind,** and says where. Windows holds a lock on a
  running executable, so a process cannot delete the file it is executing from.

Remove the binary afterwards if you want the machine completely clean:

```bash
sudo rm -rf /usr/local/bin/hyperlocal-agent /var/lib/hyperlocal-agent   # Linux and macOS
```

```powershell
Remove-Item 'C:\Program Files\Hyperlocal Agent' -Recurse -Force          # Windows
Remove-Item 'C:\ProgramData\hyperlocal-agent' -Recurse -Force
```

WireGuard itself is left installed; remove it through your package manager or
Apps & features if you want it gone too.

## Re-registering a machine

**Perform this step on:** the machine rejoining.

Re-run the install script. Nothing else is needed, and in particular you do not
have to find and delete the state file by hand.

The installer asks the control plane what it makes of the identity the machine is
already holding, by running `hyperlocal-agent verify`, and acts on the answer:

| `verify` says | Exit code | What the installer does |
|---|---|---|
| The device is a member, or is waiting for approval | `0` | Keeps the identity. A token passed alongside it is redundant and is ignored |
| The identity is not recognised | `3` | Discards it and enrols again, by token if one was given and by activation code otherwise |
| The device was revoked | `4` | Keeps the identity and warns. Delete the device in the panel first if you mean it to rejoin |
| The control plane could not be reached | `1` | Keeps the identity and warns. A network problem must never cost a machine a working enrollment |

This is why deleting a device in the panel is enough to let its machine rejoin.
Earlier versions kept any identity a state file contained, which left a deleted
device's machine installed, running and permanently unable to re-enrol — the
state file had to be deleted by hand, and nothing said so.

`verify` is also useful on its own when a machine looks enrolled but carries no
peers:

```bash
sudo hyperlocal-agent verify
```
