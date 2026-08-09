# Reaching a home server without exposing SSH

The goal: reach a dev machine at home from anywhere, and close the SSH port on
your router.

## Why this is a security win

An exposed SSH port announces itself. Anyone scanning gets a banner, a version
string, and an unlimited number of password attempts. Your logs fill with it.

WireGuard is silent. It does not reply to a packet that is not cryptographically
authenticated by a known peer, so a port scan gets nothing back and cannot tell
the port from a closed one. There is no login prompt to attack, because there is
no conversation until you have already proved possession of a key.

## Which setup you need

**If your router can forward a UDP port**, you do not need the relay. Forward UDP
41641 to the dev server and the laptop can always reach it, because the laptop
always initiates. Skip to [Setup](#setup) and leave relaying switched off.

**If it cannot** — most often because your ISP puts you behind carrier-grade NAT
— switch relaying on. Check by comparing your router's WAN address against
`curl ifconfig.me` from inside the house. If they differ, there is no public
address to forward from, and the relay is what will connect you.

Your dynamic IP is handled either way: the agent heartbeats every minute and the
control plane records the address it observed, so a changed IP propagates on the
next poll. It is dynamic DNS without the DNS.

## Setup

### 1. Network and policy

Create a network, then an ACL rule permitting only what you need:

| Field | Value |
|---|---|
| Sources | `tag:laptops` |
| Destinations | `tag:servers` |
| Protocol | TCP |
| Ports | 22 |

Tag the dev server `servers` and the laptop `laptops`. Traffic matching no rule
is denied, and the agent installs nftables rules enforcing the port narrowing —
so the laptop can reach SSH and nothing else.

### 2. Enrol both machines

Mint a reusable enrollment token with two uses, then on each machine:

```bash
tailnet-agent enroll --server https://your-control-plane --token tnc_... --ssh-user you
```

Approve both devices in the panel.

### 3. Run the agent

On the dev server, as a service:

```ini
[Unit]
Description=Tailnet agent
After=network-online.target

[Service]
ExecStart=/usr/local/bin/tailnet-agent run --apply --interval 1m
Restart=always

[Install]
WantedBy=multi-user.target
```

`run`, not `sync`. A relayed peer needs the agent resident, because the agent is
the thing proxying its packets — a one-shot `sync` exits and takes the relay
path with it. With a direct connection `sync` on a timer is enough, but `run` is
the right default.

### 4. Optional: the relay

Only if you cannot forward a port. On a machine with a public address:

```bash
TAILNET_RELAY_SECRET=$(openssl rand -base64 32) \
  tailnet-relay --listen 0.0.0.0:3478 --health 127.0.0.1:3479
```

Then in **System settings**, set the relay endpoint, the health URL and the same
shared secret; and on the network, switch on *Use a relay when a direct
connection fails*.

Devices never receive the shared secret. Each is issued a token derived from its
own public key, so a device can register as itself and nothing else.

The agent tries direct first, falls back to the relay if no handshake appears,
and re-tests the direct path every ten minutes.

### 5. Verify, then close the port

From outside your home network:

```bash
ssh you@100.100.0.2        # the tailnet address, not the public one
```

**Do not close SSH on the router until this has survived a disconnect and
reconnect from outside the house.** Locking yourself out of a machine you can
only reach by walking to it is an irritating way to learn that lesson.

Once it holds:

- Remove the port 22 forward on your router.
- If you forwarded UDP 41641 for WireGuard, keep that.
- Optionally bind `sshd` to the tailnet address only, so it is not listening on
  your LAN either: `ListenAddress 100.100.0.2`.

## What is enforced, and what is not

**Enforced.** Which devices can reach each other at all — cryptographically, by
WireGuard's peer set. A device not in your peer map has no key and no tunnel.
And, since the agent installs them, the protocol and port restrictions your ACL
specifies.

**Not enforced by this system.** Anything inside a permitted flow. If policy
grants TCP 22, whatever is listening on 22 is on its own — keep SSH keys, not
passwords.

## Troubleshooting

| Symptom | Cause |
|---|---|
| `waiting for an operator to approve this device` | Approve it in the panel |
| Tunnel up, but nothing connects | Check the ACL actually grants the port you need; `nft list table inet tailnet` shows what the agent installed |
| Never handshakes, no relay configured | No reachable endpoint — forward a UDP port or enable the relay |
| Works, then stops after roaming | Expected briefly: the agent re-detects and falls back within a poll or two |

`tailnet-agent status` reports what the agent believes, without printing the
private key or credential.
