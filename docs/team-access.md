# Giving developers access to a server

This document covers letting other people reach a machine on your network —
remote developers reaching an on-premises server, for example — without
exposing that machine to the internet and without sharing credentials.

Two distinctions decide most of the design, and both are easy to get backwards.

**A developer needs a device, not an account.** Panel roles — `admin`,
`operator`, `viewer` — are for people who administer the network: approving
devices, editing policy, changing settings. Somebody who only needs to reach a
server over SSH needs their *machine* enrolled as a device and needs no login at
all. Giving each developer an operator account would let all of them approve
devices and rewrite your access rules.

**You almost certainly do not need a relay.** A relay exists for the case where
neither machine can accept an incoming connection. A developer's laptop
initiates the connection, which works from behind any NAT however restrictive,
so all that is required is that the server can be reached. Set up a relay only
if the server itself cannot accept a connection — see
[`getting-started.md`](getting-started.md), Part 5.

## What each layer is responsible for

Hyperlocal decides **which machines can reach which ports**. It does not decide
who may log in once they get there. Those are separate, and deliberately so.

| Question | Decided by |
|---|---|
| Can this machine reach port 22 at all? | Your ACL rules |
| May this person log in once it can? | `sshd` on the server, as usual |

A developer therefore needs both: a device on the network, and an account on the
server. Neither substitutes for the other.

---

## One-time setup

**Perform these steps in:** the admin panel, and on your router.

### 1. Make the server reachable

Forward **UDP 51827** to the server on your router. That is the port the agent
listens on; nothing else needs to be exposed.

If a port 22 forward is already in place, leave it for now. Removing it is a
cutover with an order that matters — see
[Closing port 22 on your router](#closing-port-22-on-your-router) below.

### 2. Create a tag for the people who need access

Navigate to **Policy → Tags** and create a tag named `Developers` with the slug
`developers`. Tags are how a rule refers to a group of machines without naming
each one.

### 3. Create the access rule

Navigate to **Policy → ACL rules** and select **New**.

| Field | Value |
|---|---|
| Network | Your network |
| Position | `20` |
| Action | Allow |
| Sources | `tag:developers` |
| Destinations | `tag:servers` |
| Protocol | TCP |
| Ports | `22` |

That permits machines tagged `developers` to reach SSH on machines tagged
`servers`, and nothing else. Rules apply in one direction, so this does not let
the server reach developers' laptops.

### 4. Leave automatic approval off

On the network, leave **Approve devices automatically** disabled. Every machine
then waits for you to approve it, which is the point at which you decide what it
joins as.

---

## Adding a developer

### 1. Send them this

Everything below can be pasted into a message as it stands. It contains no
secret, so it is safe to send over chat or email.

> Install the agent by running one command. On Linux or macOS:
>
> ```bash
> curl -fsSL https://hyperlocal-production-6av4he.laravel.cloud/install.sh | sudo sh
> ```
>
> On Windows, from a PowerShell window opened as Administrator:
>
> ```powershell
> irm https://hyperlocal-production-6av4he.laravel.cloud/install.ps1 | iex
> ```
>
> It will print a short code and wait, like this:
>
> ```
> To add this machine, open:
>
>     https://hyperlocal-production-6av4he.laravel.cloud/admin/activate
>
> and enter this code:
>
>     UYTU-9W7Y
>
> Waiting for approval — this code expires in 15 minutes.
> ```
>
> Send me that code and leave the window open. Once I approve it the command
> finishes on its own and you are connected. Also send me your SSH public key,
> which is usually the contents of `~/.ssh/id_ed25519.pub`.

Substitute your own control plane address if it differs from the one above.

### 2. Approve the code

**Perform this step in:** the admin panel.

Navigate to **Network → Activate a device**, type the code they sent, and choose
the network and the `developers` tag. The machine connects within a few seconds.

Because you choose the tag at approval, the machine cannot place itself into a
policy group. What the panel shows about a waiting machine — its hostname and
operating system — is what that machine claimed, since an activation request is
unauthenticated by necessity. Approve only a code you were expecting.

### 3. Make sure they have an account on the server

**Perform these steps on:** the server.

Hyperlocal does not manage logins, so whatever you already use continues to
work unchanged. If your accounts and keys are managed by RunCloud, leave that
exactly as it is: RunCloud writes to `authorized_keys` through its own agent,
which Hyperlocal never touches.

Only if you are creating an account from scratch:

```bash
sudo adduser --disabled-password --gecos "" alice
sudo install -d -m 0700 -o alice -g alice /home/alice/.ssh
printf '%s\n' 'ssh-ed25519 AAAA... alice@laptop' \
  | sudo tee /home/alice/.ssh/authorized_keys > /dev/null
sudo chown alice:alice /home/alice/.ssh/authorized_keys
sudo chmod 600 /home/alice/.ssh/authorized_keys
```

`--disabled-password` leaves the account with no password, so the key is the
only way in.

### 4. Tell them how to connect

The only thing that changes for them is the address. Their key, their username
and their SSH client configuration are all unaffected — they are reaching the
same `sshd` on the same port, over a different path.

The server's private address is shown on its page in the panel.

```bash
ssh alice@10.99.0.5
```

The device page also offers a command that attaches to a persistent `tmux`
session, creating it if it does not exist, which is worth using on a connection
that moves between networks:

```bash
ssh -t alice@10.99.0.5 'tmux new-session -A -s main'
```

---

## Closing port 22 on your router

If developers currently reach the server through a port forward, the migration
is a cutover rather than a rebuild. Their accounts, keys and commands all stay
the same; only the address they connect to changes.

Do it in this order. Each step is reversible until the last one.

### 1. Enrol everybody first, while the old path still works

Add every developer's machine as above and confirm each one connects over the
tunnel **before** changing anything on the router. The forwarded port is what
lets you fix a mistake, so it is the last thing to remove, not the first.

### 2. Have each person verify from where they actually work

A connection that works from the office proves less than one from the place
they will be using it. Ask each developer to reach the server over the tunnel
from home, and to reconnect after dropping the network, before you proceed.

### 3. Check what else uses that forward

Anything else pointed at port 22 on that address will stop working. Backups,
deployment scripts, `rsync` jobs and CI runners are the usual candidates. Each
either needs its own enrolled device, or a different route in.

Management by RunCloud is not affected: its agent connects outbound from the
server, so it does not rely on an inbound port.

### 4. Remove the forward

Delete the port 22 forward on your router. Keep the UDP 51827 forward.

**Do not block port 22 on the server itself.** SSH over the tunnel still
arrives at port 22 — it simply arrives on the tunnel interface rather than from
the internet. Closing it on the host would break the thing you just built. What
you are removing is the route from the public internet to that port, not the
port.

### 5. Confirm it is actually closed

From a machine that is not on your network and not enrolled:

```bash
nc -vz your-public-address 22
```

A timeout or refusal is what you want. If it still connects, the forward is
still in place somewhere.

### Keeping a way back in

The server is on your premises, so physical access is the fallback. If it were
not, you would want a second path — another enrolled machine on the same LAN, or
a temporary forward you can re-add — before removing the only one you have.

---

## Removing a developer

**Perform this step in:** the admin panel.

Navigate to **Network → Devices** and revoke their machine. Its credentials stop
working immediately and its address stays reserved, so it is not reissued to
another machine. Nothing on the server needs to change and no other developer is
affected.

Removing their account on the server is still worth doing, but it is no longer
what stands between them and the machine — they can no longer reach it at all.

A revoked device can then be deleted outright, which an admin may do from the
same list. Deleting removes the record and releases the address back to the
pool; revoking alone keeps both, so that the address is never handed to a
different machine while former peers might still have it cached. Deletion is
therefore worth leaving until you are sure that machine is gone for good. The
audit trail of what the device did is kept either way.

Enrollment tokens can be deleted the same way once they are spent — revoked,
expired, or out of uses. A token that could still be used is not deletable,
because an agent may be holding the plaintext and the record is the only
account of what it was issued for.

This is the main operational advantage over distributing SSH keys directly:
revocation is one action in one place, rather than an audit of every
`authorized_keys` file on every machine.

---

## Scoping access more narrowly

The rule above lets everybody tagged `developers` reach every machine tagged
`servers`. When that becomes too broad, add tags rather than widening the rule.

| Goal | How |
|---|---|
| One person, one server | Tag that server `alice-only` and write a rule from `device:<id>` to `tag:alice-only` |
| Contractors on a subset | Tag those servers `shared`, tag the contractors `contractors`, and write one rule between them |
| A service on another port | Add a rule with the same selectors and a different port; rules accumulate |

Selectors are validated against the network when a rule is saved, so a rule
naming a tag that does not exist is rejected rather than silently matching
nothing.

## What this does and does not protect

**It removes the public attack surface.** With no port forwarded to SSH, the
server does not answer anything that is not cryptographically authenticated by
a known peer. A port scan cannot distinguish it from a closed port, and there
is no login prompt to attack.

**It does not secure what is inside a permitted flow.** Once a developer's
machine may reach port 22, everything from that point is `sshd`'s business. Keep
using keys rather than passwords, and keep the server patched.

**It binds access to a machine, not a person.** A device's credential lives on
that machine. Someone who takes the laptop takes the access, which is why device
revocation matters and why full-disk encryption on developer laptops is worth
insisting on.
