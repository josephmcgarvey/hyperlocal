# Architecture

This document describes how the system is put together and what actually
crosses the wire between its parts. It is a reference rather than a procedure:
no step here is performed on any machine. For the procedures, see
[`getting-started.md`](getting-started.md), [`install.md`](install.md) and
[`deployment.md`](deployment.md).

The protocol details in this document are taken from the source. Where a
constant is named, it is the constant the program compiles in.

---

## 1. The parts, and which machine each one runs on

| Component | Runs on | Language | Speaks |
|---|---|---|---|
| Control plane | A managed PHP platform or a VPS you administer | Laravel 13, PostgreSQL 16 | HTTPS, on `/api/v1` |
| Admin panel | The same machine as the control plane | Filament 5, served at `/` | HTTPS, to a browser |
| Agent | Every machine that joins the network | Go, no third-party dependencies | HTTPS to the control plane; UDP to peers |
| WireGuard | Every machine that joins the network | Kernel module, `wireguard-go`, or the Windows tunnel service | UDP 51827, encrypted |
| Relay | A server with a public address, only if one is needed | Go | UDP 3478 |

The division of labour is the single most important thing to understand about
this system:

> **The control plane distributes configuration. It never carries traffic.**

Every packet between two of your machines travels directly between those two
machines, encrypted end to end by WireGuard. The control plane is told which
machines exist and which are allowed to talk to each other. It is never given
the traffic itself, and it never holds a private key.

### Figure 1 — the two planes

```mermaid
flowchart TB
    CP["<b>Control plane</b><br/>Laravel · PostgreSQL<br/><i>compiles ACL policy into<br/>a per-device peer map</i>"]

    subgraph devices [" "]
        direction LR
        A["<b>Laptop</b><br/>agent + WireGuard<br/>nftables / pf / netsh"]
        B["<b>Dev server</b><br/>agent + WireGuard<br/>nftables"]
        C["<b>iPad</b><br/>WireGuard app only<br/><i>no agent</i>"]
    end

    A -- "HTTPS /api/v1 · bearer token<br/>heartbeat + peer-map · every 60 s" --> CP
    B -- "HTTPS /api/v1 · bearer token<br/>heartbeat + peer-map · every 60 s" --> CP

    A <== "WireGuard · UDP 51827<br/>encrypted end to end" ==> B
    B <== "WireGuard · UDP 51827<br/>encrypted end to end" ==> C
```

The double lines are traffic. The single lines are configuration. They never
touch: no arrow carries data from one device to another by way of the control
plane.

The iPad in this figure has no link to the control plane at all, because it runs
no agent. Its configuration was exported once, as a QR code, and it has held a
snapshot ever since. That is the whole reason an agentless device does not
follow policy changes: nothing on it is asking for them. See
[`install.md`](install.md), "Devices that cannot run the agent".

---

## 2. What the control plane knows, and what it cannot know

The control plane stores, for each device: a hostname, an operating system, an
architecture, an allocated address, an agent version, a set of observed
endpoints, an SSH username, and one or more **public** WireGuard keys.

It does not store, and cannot derive, any device's private key. The key pair is
generated on the device that will use it — by the agent at activation, or by
your browser for an agentless device — and only the public half is ever
transmitted. A control plane that has been fully compromised discloses the shape
of your network. It does not disclose your traffic, and it cannot decrypt a
captured packet.

The enrollment token is stored as a SHA-256 hash. The plaintext is displayed
once, at creation, and is never recoverable afterwards.

---

## 3. Joining a network: the device-code flow

A machine joins by asking to join and having a person approve it. The exchange
is RFC 8628 — the same shape as authorising a television on a streaming
service — implemented in `app/Models/DeviceActivation.php` and
`agent/internal/agent/agent.go`.

Two separate codes are involved, and the separation is the point:

- The **device code** (`hla_` + 48 random characters) is what authenticates the
  agent. It is stored hashed, is never returned in any response, and is never
  shown to a person.
- The **user code** (8 characters from a 25-character alphabet, roughly 37 bits)
  is what a person reads off the terminal and types into the panel. It is short
  because a person has to type it, and it is safe for it to be short because it
  does not authenticate anything on its own.

### Figure 2 — the join sequence

```mermaid
sequenceDiagram
    autonumber
    participant Agent as Agent<br/>(joining machine)
    participant CP as Control plane
    participant Op as Operator<br/>(browser)

    Note over Agent: generates an X25519 key pair —<br/>the private half never leaves this machine

    Agent->>CP: POST /api/v1/activations<br/>{hostname, os, arch, public_key, ssh_user, agent_version}
    CP-->>Agent: 201 {device_code, user_code, verification_uri,<br/>expires_in: 900, interval: 5}

    Note over Agent: prints the user code and waits

    loop every 5 s, for at most 15 minutes
        Agent->>CP: POST /api/v1/activations/poll {device_code}
        CP-->>Agent: 202 {status: "pending"}
    end

    Op->>CP: types the user code into the panel and approves
    Note over CP: allocates an address inside the network CIDR,<br/>creates the device, records the public key,<br/>mints a per-device bearer token

    Agent->>CP: POST /api/v1/activations/poll {device_code}
    CP-->>Agent: 200 {status: "approved",<br/>data: {device, credential: {token, expires_at}}}

    Note over Agent: stores the token, configures WireGuard,<br/>begins the steady-state loop
```

Responses from the poll endpoint are distinguished by status code rather than
by a field the agent has to interpret: `202` while the request is still pending,
`403 {"status":"denied"}` when an operator rejected it, `410
{"status":"expired"}` once the fifteen minutes have elapsed, and `200` with the
credential once it is approved. The agent stops polling on anything but `202`.

A device code buys exactly one credential. A second poll after the credential
has been issued is answered `410`, not with a second token, so a captured device
code cannot be replayed into a duplicate credential.

An **enrollment token** is the alternative to this flow and skips the approval
step: `POST /api/v1/enrollments/claim` with a token minted in the panel returns
a device and a credential immediately. It suits unattended installs. The
device-code flow suits people, and is what the one-line installer uses.

---

## 4. Steady state: heartbeat and peer map

Once activated, the agent runs one loop, by default **once a minute**
(`agent/internal/agent/agent.go`). Every request carries the device's bearer
token, and middleware rejects any request whose token belongs to a different
device than the one in the path — a device can never read another device's
configuration.

| Endpoint | Method | Purpose |
|---|---|---|
| `/api/v1/devices/{id}/heartbeat` | POST | Reports liveness, agent version, and the endpoints on which this machine can currently be reached |
| `/api/v1/devices/{id}/peer-map` | GET | Retrieves the compiled configuration for this device |
| `/api/v1/devices/{id}/peer-map/ack` | POST | Confirms which revision was applied, or reports why it failed |
| `/api/v1/devices/{id}/keys/rotate` | POST | Registers a new public key and retires the old one |
| `/api/v1/devices/{id}/logout` | POST | Revokes this device's own credential |

A heartbeat that lists endpoints **replaces** the stored set rather than adding
to it, so an address a machine no longer holds stops being advertised to its
peers. A heartbeat that mentions no endpoints at all changes nothing, which is
what lets a minimal agent report liveness without discarding what is known.

**Liveness is measured by the control plane's clock, not the device's.** A
heartbeat that arrives and authenticates is proof the device is alive whatever
it believes the time to be. Taking the device's word for it, and refusing
anything older than the last heartbeat stored, meant a machine whose clock ran
behind had every heartbeat rejected for ever: offline in the panel, tunnel
carrying traffic, nothing saying why. The device's timestamp is still read, and
the difference recorded, so a wrong clock is something an operator can see and
fix rather than a device that silently disappears.

The response also tells the agent whether it is behind the version being served.
That comparison stays here rather than in the agent: versions come from `git
describe`, need normalising before they mean anything, and one implementation
beats three platforms each deciding for themselves. There is no self-update, so
all an outdated agent does with the answer is say so in its log.

### The peer map

The peer map is the compiled output of your ACL rules, computed by
`app/Services/PeerMap/PeerMapCompiler.php` and cached as an immutable revision.
A new revision is minted only when the compiled result actually differs from the
previous one, so a device that has already applied revision 41 does no work when
nothing has changed.

The response contains:

```json
{
  "revision": 41,
  "policy": "default-deny",
  "compiled_at": "2026-08-22T14:03:11Z",
  "self":    { "id": "...", "addresses": { "ipv4": "10.99.0.3" }, "public_key": "..." },
  "network": { "slug": "home", "ipv4_cidr": "10.99.0.0/24", "dns": null },
  "relay":   { "address": "relay.example.com:3478", "token": "..." },
  "peers":   [ { "hostname": "dev-server", "public_key": "...", "addresses": {...},
                 "endpoints": [...], "access": { "outbound": [...], "inbound": [...] } } ]
}
```

Three things about this payload are worth stating explicitly.

**Traffic matching no rule is denied.** `peers` is an empty array rather than an
absent key, and `policy` names the semantics — `default-deny` — so an agent
receiving nothing can distinguish "you may talk to no one" from "the map failed
to load".

**Two devices appear in each other's peer list when policy permits traffic in
either direction.** A WireGuard tunnel cannot exist one-way, so direction,
protocol and ports are carried separately in `access.outbound` and
`access.inbound` and enforced by the agent's local firewall. A pair permitted in
neither direction is omitted entirely, and no tunnel is established at all.

**The relay token is added per response, not compiled into the revision.** It is
an HMAC of that one device's public key and has no business being persisted in a
payload shared by every device on the network.

### Applying the map

The agent writes two things on the local machine, on every revision change:

1. **A WireGuard configuration**, applied through `wg` on Linux and macOS or the
   tunnel service on Windows.
2. **A firewall policy**, replacing the whole of its own table and nothing else:
   an nftables table named `hyperlocal` on Linux, a pf anchor named
   `hyperlocal` on macOS, and a netsh rule group named `Hyperlocal` on Windows.
   The rest of the machine's firewall is untouched, and removing the agent
   removes exactly its own table.

It then acknowledges the revision so the panel can show which devices are
actually running the current policy, as opposed to which have merely been sent
it.

---

## 5. Choosing a path: direct first, relay only as a fallback

WireGuard needs a UDP address to send to. Deciding which address is the part of
this system with the most ways to be subtly wrong, so the logic is explicit
(`agent/internal/wgconf/config.go` and `agent/internal/agent/agent.go`).

### Figure 3 — path selection

```mermaid
flowchart TD
    S["A peer appears in the map"] --> Q1{"Does the peer advertise<br/>an address on a subnet<br/>this machine is also on?"}

    Q1 -- yes --> LAN["<b>Use that address.</b><br/>Two machines on one LAN must not<br/>hairpin through their public address"]
    Q1 -- no --> Q2{"Does the peer advertise<br/>any usable endpoint?"}

    Q2 -- yes --> PUB["<b>Use the highest-priority endpoint</b><br/>— normally the address the control<br/>plane observed the peer arriving from"]
    Q2 -- no --> REL

    PUB --> Q3{"Has a handshake completed<br/>within <code>directTimeout</code> = 3 min?"}
    Q3 -- yes --> OK["<b>Direct path.</b> Nothing else happens"]
    Q3 -- no --> REL["<b>Relay this peer</b><br/>set the endpoint to a loopback socket<br/>the agent forwards through the relay"]

    REL --> RETRY["Every <code>directRetryInterval</code> = 10 min,<br/>forget this decision and re-test the direct path"]
    RETRY --> Q1

    LAN --> OK
```

Two details in this figure exist because of bugs that were found by running it:

**Interfaces that are not real paths are excluded outright.** Docker bridges,
`virbr`, `veth`, `vmnet`, `utun`, and other virtual interfaces are filtered out
of the same-subnet test. Docker hands every host the same private ranges, so
without this filter two unrelated machines both believe they share `172.18.0.0/16`
and each tries to reach the other at an address that is its own bridge.

**The relay decision is deliberately sticky.** A relayed tunnel produces
perfectly healthy handshakes — over the relay. Reading those as proof that the
direct path works would leave a peer relayed for ever. The agent therefore
discards its relay decisions every ten minutes and re-tests, rather than
inferring from a healthy handshake that nothing needs re-testing.

### The listening port

The agent listens on **UDP 51827** by default, and tests that it can bind that
port at startup. This is neither WireGuard's conventional 51820 nor Tailscale's
41641: a machine that also runs Tailscale would otherwise find one of the two
programs unable to bind, with no message saying so.

For the same class of reason, the recommended address pool is `10.99.0.0/24`
rather than anything inside `100.64.0.0/10`. Tailscale claims that entire range
and installs a `ts-input` chain that drops packets for it arriving on any other
interface — including ours.

---

## 6. The relay, and what it can and cannot see

The relay is required only when neither of two machines can accept an incoming
connection, which in practice means an internet provider using carrier-grade
NAT. Most networks never need it, and **relaying is switched off per network by
default**: routing your traffic through a third machine is a deliberate choice
rather than something the system arranges quietly on your behalf. When it is
switched off, `relay` is `null` in the peer map and no device attempts to use
one.

The relay listens on a single UDP port and serves two protocols on it.

### Figure 4 — one port, two protocols, and a relayed tunnel

```mermaid
flowchart LR
    subgraph deviceA ["Device A"]
        WGA["WireGuard<br/>UDP 51827"]
        RCA["agent's relay client<br/><i>loopback socket per relayed peer</i>"]
        WGA -- "peer Endpoint =<br/>127.0.0.1:xxxxx" --> RCA
    end

    subgraph relay ["Relay · UDP 3478"]
        R["session table<br/>public key → source address<br/><code>SessionTTL</code> = 2 min"]
    end

    subgraph deviceB ["Device B"]
        RCB["agent's relay client"]
        WGB["WireGuard<br/>UDP 51827"]
        RCB -- "127.0.0.1:yyyyy" --> WGB
    end

    RCA -- "<code>0x03</code> Forward<br/>{dest key, sealed payload}" --> R
    R -- "<code>0x04</code> Deliver<br/>{source key, sealed payload}" --> RCB
```

**WireGuard does not know a relay is involved.** For each relayed peer the agent
opens a loopback UDP socket and sets that peer's `Endpoint` to it. WireGuard
talks to what it believes is a local address; the agent wraps what it receives,
sends it to the relay, and unwraps what comes back. Because WireGuard adopts
whatever address it last received a valid packet from, a direct path that starts
working later is picked up automatically — the relay simply stops being used,
with nothing having to tear it down.

### The relay wire format

Five one-byte message types (`agent/internal/relayproto/protocol.go`):

| Byte | Message | Carries |
|---|---|---|
| `0x01` | Register | This device's 32-byte public key and a 32-byte HMAC |
| `0x02` | Register acknowledgement | The public address the relay saw the registration arrive from |
| `0x03` | Forward | A destination public key and a payload of at most 1500 bytes |
| `0x04` | Deliver | A source public key and the payload |
| `0x05` | Keepalive | This device's public key, sent every 30 seconds |
| `0x06` | Unregistered | Nothing — the relay holds no session for the sender |

Registration is authenticated by an HMAC-SHA256 of the device's own public key
under a secret shared between the control plane and the relay. The **device
never learns that secret** — it is given only the HMAC computed for its own key.
If a device held the secret it could mint a token for any key, register as
another device, and black-hole that device's traffic. Verification is a
constant-time comparison, so a wrong token discloses nothing about the right
one.

Sessions expire after `SessionTTL` = 2 minutes without traffic; the 30-second
keepalive refreshes both the session and the NAT mapping that lets the relay
send back.

A keepalive *refreshes* a session and cannot create one, so the relay answers
a keepalive or a forward from a session it does not hold with `0x06`, and the
device re-registers on hearing it. Devices also re-register every five minutes
regardless, because that answer is a datagram and can be lost. Without this a
relay restart left every relayed device talking to a table it had fallen out
of, indefinitely, while both ends still looked healthy.

### Packet size

Relaying costs 33 bytes on top of WireGuard's own encapsulation, which is what
sets the tunnel's MTU:

```
payload                      1420
+ WireGuard header and tag    +32 → 1452
+ relay envelope              +33 → 1485
+ UDP                          +8 → 1493
+ IPv4                        +20 → 1513   over a 1500-byte path
```

WireGuard's usual 1420 therefore does not fit once a packet is relayed, and the
ICMP that would normally teach the sender arrives at the agent's relay socket
rather than at WireGuard, so path MTU discovery never hears about it. Small
packets cross and large ones disappear.

The agent sets **MTU 1280** on the interface instead — the minimum any IPv6
path must carry, so it needs no assumptions about the route and survives the
relay, an IPv6 outer header, and a PPPoE hop offering only 1492. The relay-safe
ceiling is 1407; 1280 trades 9% of payload for a size that works everywhere.
Override it with `--mtu` if you know your paths.

`wg setconf` and `wg syncconf` accept only keys, ports and peers, so the MTU is
never written into the configuration they are handed. Linux and macOS set it
with `ip link set mtu` and `ifconfig mtu`; only the Windows tunnel service,
which reads a wg-quick-style file, takes it from the configuration itself.

**The relay is a dumb pipe and is not a trusted component.** Everything it
forwards is already WireGuard-encrypted; it moves sealed envelopes it cannot
open. It has no database, never contacts the control plane, and learns nothing
beyond which public keys are currently online and what addresses they arrive
from. That is why it is safe to run one on a host you do not fully control.

### STUN on the same port

The relay also answers STUN Binding Requests on the same UDP port — a
deliberately small slice of RFC 5389: Binding Request, Binding Success Response,
and `XOR-MAPPED-ADDRESS`. That is the whole of what "what does my address look
like from out there?" requires, and implementing it here means the system does
not depend on a third party's STUN server being reachable.

Sharing one port is unambiguous rather than a heuristic: STUN's magic cookie is
`0x2112A442` in bytes 4–7 and the two most significant bits of a STUN message
are always zero, so no relay frame — which begins with a type byte of `0x01`
through `0x05` — can be mistaken for one.

### How the panel knows the relay is alive

The relay **reports to the control plane**, rather than the control plane
reaching in for it. Once a minute it posts its counters to
`POST /api/v1/relay/health`, signed with an HMAC-SHA256 of the request body
under the shared secret it already holds. The secret never travels; the control
plane recomputes the signature with its own copy. A report carries the time it
was made and is refused if it is more than five minutes old, which bounds how
long a captured report could be replayed to keep a dead relay looking alive.

A report stands for a little over three minutes — three missed reports — after
which the relay is shown as having gone quiet. Expiry is the whole mechanism:
there is no stored row to go stale and claim a dead relay is fine.

The direction matters. Polling required the relay's health port to be reachable
from a web server, a proxy rule that survived the panel regenerating it, and a
secret embedded in a URL path. On a containerised host the web server's loopback
is not the host's, so the proxy could not reach the relay at all, and the
resulting failures looked like a firewall problem, then a certificate problem,
then a routing problem. Reporting outward needs no proxy, no public port and no
secret in a URL.

The HTTP endpoint on port **3479** still exists for anyone with shell access to
the relay, and defaults to `127.0.0.1`. It must never be exposed, because
`/sessions` on that port is a roster of every device currently online, its
public key and its traffic. Nothing reads it remotely.

---

## 7. Where each secret lives

| Secret | Generated on | Stored where | Ever transmitted? |
|---|---|---|---|
| WireGuard private key | The device that uses it | That device only | No |
| WireGuard public key | The device that uses it | Control plane, and every peer permitted to reach it | Yes |
| Enrollment token | Control plane | As a SHA-256 hash | Shown once at creation |
| Activation device code | Control plane | As a hash | Returned once, to the agent that asked |
| Device bearer token | Control plane | Hashed, by Sanctum | Returned once, at activation |
| Relay shared secret | You | Control plane (encrypted) and the relay host | Never to a device |
| Relay device token | Control plane, per response | Nowhere — recomputed each time | Yes, to that one device |

### Post-quantum protection

The agent and the relay reach the control plane over HTTPS, and are built with
Go 1.26, which offers the hybrid `X25519MLKEM768` key exchange by default. A
control plane or edge proxy that supports it, as Cloudflare does, negotiates
it, so the bearer tokens, public keys and policy the agent sends and receives
are protected against traffic recorded now and decrypted by a future quantum
computer.

The tunnel itself is not yet protected that way. WireGuard's handshake uses
Curve25519 and has no place for ML-KEM; its only post-quantum measure is an
optional pre-shared key per pair of peers, which Hyperlocal does not set yet.

---

## 8. Reading further

- [`api-v1.md`](api-v1.md) — every endpoint, with request and response bodies.
- [`install.md`](install.md) — installing the agent, and exporting a
  configuration for a device that cannot run one.
- [`deployment.md`](deployment.md) — hosting the control plane and the relay.
- [`../BUILD_PLAN.md`](../BUILD_PLAN.md) — the phases this system was built in,
  and what remains on the roadmap.
