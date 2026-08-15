# Reaching a home server without exposing SSH

This document describes how to reach a development machine at your home from any
location, and then close the SSH port on your router.

Two machines are involved throughout, and each step names which one it applies
to. **The dev server** is the machine at home that you want to reach. **The
laptop** is the machine you connect from. Some steps are performed in the admin
panel instead, in a browser on either machine.

## Why this improves your security

An exposed SSH port announces its own presence. Anyone who scans the address
receives a banner and a version string, and may then make an unlimited number of
password attempts. Your logs fill with the results.

WireGuard behaves differently. It does not reply to a packet that has not been
cryptographically authenticated by a known peer, so a port scan receives no
response at all and cannot distinguish the port from a closed one. There is no
login prompt to attack, because no conversation begins until the other party has
already proved possession of a key.

## Determining which setup you need

**If your router can forward a UDP port,** you do not need the relay. Forward UDP
port `41641` to the dev server, and the laptop will always be able to reach it,
because the laptop is always the party that initiates the connection. Continue to
[Setup](#setup) below and leave relaying switched off.

**If your router cannot forward a UDP port** — most commonly because your
internet provider places its customers behind carrier-grade NAT — switch relaying
on. To determine which case applies, run `curl ifconfig.me` on the dev server and
compare the address it returns with the WAN address shown on your router's status
page. If the two addresses differ, there is no public address to forward from,
and the relay is what will connect you.

A dynamic IP address is handled correctly in either case. The agent heartbeats
every minute and the control plane records the address it observed the request
arriving from, so a changed address propagates at the next poll. The effect is
that of dynamic DNS, without the DNS.

## Setup

### 1. Create the network and the policy

**Perform this step in:** the admin panel.

Create a network, then create an ACL rule permitting only the traffic you
require.

| Field | Value |
|---|---|
| Sources | `tag:laptops` |
| Destinations | `tag:servers` |
| Protocol | TCP |
| Ports | 22 |

Tag the dev server `servers` and the laptop `laptops`. Traffic that matches no
rule is denied, and the agent installs nftables rules that enforce the port
restriction, so the laptop can reach SSH on the dev server and nothing else.

### 2. Enrol both machines

**Perform this step in:** the admin panel, and then on both the dev server and
the laptop.

Create a reusable enrollment token with two uses, then run the following command
on each machine, substituting your control plane URL and the token value.

```bash
hyperlocal-agent enroll --server https://your-control-plane --token hl_... --ssh-user you
```

Return to the admin panel and approve both devices.

### 3. Run the agent as a service

**Perform this step on:** the dev server.

Create the following systemd service unit so that the agent runs continuously.

```ini
[Unit]
Description=Hyperlocal agent
After=network-online.target

[Service]
ExecStart=/usr/local/bin/hyperlocal-agent run --apply --interval 1m
Restart=always

[Install]
WantedBy=multi-user.target
```

Note that the command is `run` rather than `sync`. A relayed peer requires the
agent to remain resident, because the agent is the process proxying its packets,
whereas a one-shot `sync` exits and takes the relay path with it. Where the
connection is direct, running `sync` on a timer is sufficient, but `run` is the
correct default in either case.

### 4. Set up the relay, if you need one

**Perform this step on:** a machine with a public address, and then in the admin
panel.

Complete this step only if you determined above that your router cannot forward a
UDP port.

On the machine with the public address, start the relay.

```bash
HYPERLOCAL_RELAY_SECRET=$(openssl rand -base64 32) \
  hyperlocal-relay --listen 0.0.0.0:3478 --health 127.0.0.1:3479
```

Then, in the admin panel, open **System settings** and enter the relay endpoint,
the health URL and the same shared secret. Finally, open your network and enable
*Use a relay when a direct connection fails*.

Devices never receive the shared secret itself. Each device is issued a token
derived from its own public key, which means that a device can register with the
relay as itself and as nothing else.

The agent attempts a direct connection first, falls back to the relay if no
handshake appears, and re-tests the direct path every ten minutes.

### 5. Verify the connection, then close the port

**Perform this step on:** the laptop, from outside your home network.

Connect to the dev server using its private address rather than its public one.

```bash
ssh you@100.100.0.2
```

**Do not close SSH on the router until this connection has survived a disconnect
and reconnect from outside the house.** If the tunnel proves unreliable after you
have removed the port forward, the only remaining way to reach the machine is to
walk to it.

Once the connection has proved reliable, make the following changes.

- Remove the port 22 forward on your router.
- If you forwarded UDP port `41641` for WireGuard, keep that forward in place.
- Optionally, bind `sshd` to the private address only, so that it is not
  listening on your local network either, by setting
  `ListenAddress 100.100.0.2`.

## What is enforced, and what is not

**Enforced.** Which devices can reach each other at all is enforced
cryptographically, by WireGuard's peer set: a device that is not in your peer map
holds no key and can build no tunnel. The protocol and port restrictions your ACL
specifies are also enforced, because the agent installs them as local firewall
rules.

**Not enforced by this system.** Anything that happens inside a permitted flow.
If your policy grants TCP port 22, whatever is listening on port 22 is
responsible for its own security, so continue to use SSH keys rather than
passwords.

## Troubleshooting

| Symptom | Cause and remedy |
|---|---|
| The agent reports `waiting for an operator to approve this device` | The device has not been approved. Approve it in the admin panel |
| The tunnel is established, but nothing connects | Confirm that the ACL grants the port you need. `nft list table inet hyperlocal` shows the rules the agent installed |
| No handshake ever appears, and no relay is configured | There is no reachable endpoint. Forward a UDP port, or enable the relay |
| The connection works, then stops after the machine changes network | This is expected briefly. The agent re-detects the path and falls back within one or two polls |

Run `hyperlocal-agent status` on either machine to see what the agent believes
its configuration to be. The command does not print the private key or the device
credential.
