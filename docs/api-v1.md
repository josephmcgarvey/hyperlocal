# Agent API v1

The versioned HTTP interface between a device agent and the control plane. All
paths are prefixed with `/api/v1`. Every request and response is JSON; send
`Accept: application/json`.

Peer maps are compiled from ACL policy — see [Peer maps](#peer-maps). Applying
that configuration on the device is the agent's job.

This document is the endpoint reference. For how the endpoints fit together —
the join sequence, the steady-state loop, and what the agent does with a peer
map once it has one — read [`architecture.md`](architecture.md).

## Authentication

Two different credentials are involved.

| Credential | Used by | Lifetime | Storage |
|---|---|---|---|
| **Enrollment token** | An agent that has not yet enrolled | Short, operator-chosen | SHA-256 hash only |
| **Device bearer token** | An enrolled agent, on every other call | `networks.key_rotation_days` | SHA-256 hash only (Sanctum) |

Neither is recoverable once issued. An enrollment token's plaintext is displayed
once at creation; a device bearer token is returned once, by the claim endpoint.

Authenticated calls send:

```
Authorization: Bearer <device token>
```

A credential is confined to its own device. Presenting device A's token against
device B's URL returns **403**, as does using a signed-in operator's browser
session in place of a device token.

### WireGuard keys

The agent generates its WireGuard key pair locally and transmits **only the
public half**. The server has no column that could hold a private key, and no
endpoint returns one.

## Rate limits

| Limiter | Applies to | Limit |
|---|---|---|
| `enrollment` | `POST /enrollments/claim` | 10/minute and 60/hour per IP |
| `agent` | every authenticated route | 120/minute per device |

Exceeding a limit returns **429**.

## Idempotency

`POST /enrollments/claim` accepts an `Idempotency-Key` header. A repeated request
with the same key returns the stored response verbatim, with
`Idempotent-Replay: true`, without consuming another use of the token. Use it:
without it, an agent that loses the response to a successful claim cannot retry,
because the one-use token is already spent.

Only successful responses are replayed, so a rejected request can be corrected
and retried.

---

## `POST /enrollments/claim`

This endpoint exchanges an enrollment token for a device record, a set of
addresses and a credential. It is unauthenticated, because the token in the
request body is itself the credential.

**Request**

```json
{
  "token": "hl_...",
  "hostname": "workstation",
  "public_key": "<base64 32-byte WireGuard public key>",
  "display_name": "Main Workstation",
  "os": "linux",
  "os_version": "24.04",
  "arch": "amd64",
  "agent_version": "0.1.0",
  "ssh_user": "dev"
}
```

`token`, `hostname` and `public_key` are required. `hostname` must be a valid DNS
label; `ssh_user` a valid POSIX username; `public_key` must be unique across all
devices.

**`201 Created`**

```json
{
  "data": {
    "device": {
      "id": "01kzhj9evan9jhgjnk18bjr8hw",
      "hostname": "e2e-laptop",
      "status": "pending",
      "addresses": { "ipv4": "10.99.0.4", "ipv6": "fd7a:115c:a1e0::1" },
      "network": { "id": "01kzhj8b62ara7a4a9pfjr314c" },
      "enrolled_at": "2026-08-08T20:51:03+00:00",
      "approved_at": null
    },
    "credential": {
      "token": "1|g6TlkJi6oUCqRQyVqcAAQbhMAmOBisZ3Cwhp...",
      "expires_at": "2027-02-04T20:51:03+00:00",
      "type": "Bearer"
    }
  }
}
```

Store `credential.token` immediately; it is never shown again.

Devices land in `pending` unless the network has `auto_approve_devices` set. A
pending device may heartbeat but receives no peer map until an operator approves
it.

**Errors**

| Status | Meaning |
|---|---|
| `422` | Token unknown, expired, revoked, consumed, or out of uses — **all reported identically**, so the endpoint cannot be used to probe which tokens exist. Also returned for validation failures. |
| `409` | The network's address pool is exhausted. Retrying verbatim will work once an operator widens the pool. |
| `429` | Rate limited. |

A failed claim is atomic: the token is not consumed and no address is allocated.
Every rejection is recorded in the audit trail with its real reason.

---

## `POST /activations`

Begin a device-code activation: the way a machine joins when nobody wants to
copy a secret onto it.

Unauthenticated, necessarily — a machine that has not joined has nothing to
authenticate with. What it receives grants nothing on its own.

**Request**

```json
{
  "public_key": "<base64 32-byte WireGuard public key>",
  "hostname": "laptop",
  "os": "linux",
  "arch": "amd64",
  "agent_version": "0.4.0",
  "ssh_user": "dev"
}
```

Only `public_key` is required. The key pair is generated on the device before
anything is sent, so approval can register the public half without a second
exchange.

**`201 Created`**

```json
{
  "data": {
    "device_code": "hla_...",
    "user_code": "UYTU-9W7Y",
    "verification_uri": "https://control.example/activate",
    "expires_in": 900,
    "interval": 5
  }
}
```

The two codes are different lengths on purpose. `device_code` is the secret the
agent proves itself with and is stored as a SHA-256 hash. `user_code` is typed
by a person, so it is short and drawn from an alphabet with no characters that
look alike — which is only safe because it is not what authenticates the agent.

`interval` is the shortest polling interval the agent should use, and the rate
limiter enforces it.

---

## `POST /activations/poll`

Ask whether an activation has been approved, and collect the credential once it
has.

```json
{ "device_code": "hla_..." }
```

| Status | Meaning |
|---|---|
| `202` | Still pending. Keep waiting; the body repeats `user_code` and `interval` |
| `200` | Approved. The body carries the device and its credential, exactly as the claim endpoint returns them |
| `403` | An operator denied it |
| `410` | Expired, already collected, or never issued — all reported identically |

The credential is returned **once**. Any later poll with the same device code is
answered as though the activation were gone, so a device code cannot be replayed
into a second credential.

An unknown code is answered the same way as an expired one, so the endpoint
cannot be used to discover which activations exist.

---

## `POST /devices/{device}/heartbeat`

Report liveness and connectivity.

```json
{
  "reported_at": "2026-08-08T20:51:17+00:00",
  "agent_version": "0.2.0",
  "os_version": "24.04",
  "endpoints": [
    { "address": "192.168.1.50", "port": 51827, "type": "local", "priority": 0 }
  ]
}
```

Every field is optional. The `endpoints` array is capped at 16 entries, and each
entry's `type` must be one of `local`, `observed`, `stun` or `relay`.

The server also records the address it observed the request arriving from, as an
`observed` endpoint — an agent behind NAT cannot know that address itself.

**A heartbeat replaces the device's endpoints rather than adding to them.**
What it does not mention is no longer true, and is removed. Accumulating
instead meant a device that changed its listen port kept an endpoint for the
old one, at the same priority as the new, and a peer could be handed an address
nothing had listened on for days. A heartbeat carrying no `endpoints` at all is
not such a claim and changes nothing.

### Liveness is measured by the server's clock

`reported_at` does not decide when the device was last seen. A heartbeat that
arrives and authenticates is proof the device is alive, whatever it believes the
time to be, so `last_seen_at` and the endpoints' `observed_at` are stamped with
the control plane's clock.

It used to be the other way round, and a heartbeat older than the one already
stored was refused. A device whose clock ran behind therefore had every
heartbeat rejected for ever — it showed as offline while its tunnel carried
traffic perfectly well, and nothing said why. A machine holding local time in a
hardware clock the operating system reads as UTC does exactly that.

`reported_at` is still read, and the difference from the server's clock is
recorded as `clock_skew_seconds`: negative when the device is behind, positive
when ahead. It is reported rather than acted on.

Returns `200` with the device representation, and a `meta` block:

```json
{
  "data": { "…": "the device" },
  "meta": {
    "latest_agent_version": "0.7.0",
    "agent_outdated": true,
    "clock_skew_seconds": -1814400
  }
}
```

| Field | Meaning |
|---|---|
| `latest_agent_version` | The version the control plane is serving, or `null` if it cannot tell |
| `agent_outdated` | Whether this agent is behind that version |
| `clock_skew_seconds` | How far this device's clock is from the control plane's, or `null` if it reported no time |

The control plane decides whether an agent is behind, rather than shipping
version arithmetic to every platform and hoping they agree: versions come from
`git describe` and need normalising before they can be compared. The agent only
logs what it is told, once per version — there is no self-update.

---

## `GET /devices/{device}/peer-map`

Fetch the compiled configuration to apply.

```json
{
  "data": {
    "revision": 1,
    "policy": "default-deny",
    "compiled_at": "2026-08-08T20:51:17+00:00",
    "self": {
      "id": "01kzhj9evan9jhgjnk18bjr8hw",
      "addresses": { "ipv4": "10.99.0.4", "ipv6": "fd7a:115c:a1e0::1" },
      "public_key": "mymEl5aD+4TUXZHzlZKI/LZNqRDhyNcRTvkmCOd9OMQ="
    },
    "network": {
      "slug": "development",
      "ipv4_cidr": "10.99.0.0/24",
      "ipv6_cidr": "fd7a:115c:a1e0::/48",
      "dns": { "search_domains": ["dev.hyperlocal.internal"] }
    },
    "peers": [
      {
        "id": "01kzhk9bfk7r9aytkd876rt097",
        "hostname": "server",
        "public_key": "5tZ0Z1w...=",
        "addresses": { "ipv4": "10.99.0.2", "ipv6": null },
        "allowed_ips": ["10.99.0.2/32"],
        "endpoints": [{ "address": "192.168.1.50", "port": 51827, "type": "local" }],
        "access": {
          "outbound": [{ "protocol": "tcp", "ports": [22] }],
          "inbound": []
        }
      }
    ]
  }
}
```

### Peer maps

`peers` contains only the devices this device has a permitted relationship with.
A revision holds every device's map; an agent is served **only its own slice**.

**`access` is directional, the tunnel is not.** WireGuard peering cannot exist
one-way, so a peer appears when traffic is permitted in *either* direction, and
`access.outbound` / `access.inbound` describe what is actually allowed. The
agent enforces direction, protocol and ports with local firewall rules. A pair
permitted in neither direction is omitted entirely, so no tunnel is built.

`policy: "default-deny"` describes what happens to a flow matching no rule. It
does not mean the map is empty.

A peer is also omitted when it has not registered a public key, since it cannot
be configured as a WireGuard peer.

Returns **409** with `status: "pending"` when the device has not been approved.

### Revisions

`revision` increments only when the compiled configuration actually changes. The
compilation timestamp is excluded from the comparison, so repeated polling of
unchanged policy returns the same revision number and the agent can skip
reapplying. Acknowledge with `POST /peer-map/ack`.

### How rules are evaluated

For a given source/destination pair, rules are walked in ascending `position`:

1. Every matching `allow` contributes its protocol and ports.
2. The first matching `deny` ends evaluation — grants collected before it stand,
   and no later rule can add to them.
3. A pair matching no rule at all is denied.

So a broad `deny * → *` acts as a stop rule for everything ordered below it,
while narrow allows placed above it still apply. Access is never granted by
omission.

Selectors are `*`, `tag:<slug>`, `group:<slug>` or `device:<id>`. They are
validated against the network when saved, so a selector naming something that
does not exist is rejected rather than silently matching nothing.

---

## `POST /devices/{device}/peer-map/ack`

Report whether a revision was applied.

```json
{ "revision": 1, "status": "applied" }
```

`status` is `applied` or `failed`; `error` is required when `failed`. One
acknowledgement is kept per device and revision — re-acknowledging replaces the
previous result. Returns **404** for a revision belonging to another network.

---

## `POST /devices/{device}/keys/rotate`

Register a newly generated public key and retire the current one.

```json
{ "public_key": "<base64 32-byte WireGuard public key>" }
```

Returns `201` with `{ "data": { "public_key": "...", "expires_at": "..." } }`.
The previous key is marked revoked and linked to its replacement. A key already
registered to any device is rejected with **422**.

---

## `POST /devices/{device}/tmux-sessions`

Replace the reported tmux session list.

```json
{
  "sessions": [
    {
      "name": "main",
      "windows": 3,
      "attached": true,
      "working_directory": "/home/dev/app",
      "last_activity_at": "2026-08-08T20:44:00+00:00"
    }
  ]
}
```

`sessions` must be present; send `[]` to clear. Sessions are keyed by name per
device, so this is an upsert plus a prune — a session that stops being reported
has ended and is removed.

```json
{
  "data": [
    {
      "name": "main",
      "windows": 3,
      "attached": true,
      "working_directory": "/home/dev/app",
      "attach_command": "ssh -t dev@10.99.0.4 'tmux new-session -A -s main'"
    }
  ]
}
```

---

## `POST /devices/{device}/logout`

Delete the credential presented on this request. Other credentials issued to the
same device keep working, and the device, its address and its keys are untouched
— that is revocation, which is an operator decision.

Returns `200` with `{ "message": "Credential revoked." }`.

---

## `POST /relay/health`

Posted by the **relay**, not by a device, so it carries no bearer token. The
credential is an HMAC-SHA256 of the exact request body under the relay's shared
secret, base64-encoded, in `X-Hyperlocal-Signature`. The secret never travels:
the control plane recomputes the signature with its own copy and compares in
constant time.

```json
{
  "reported_at": "2026-10-12T18:04:11Z",
  "stats": {
    "sessions": 3,
    "packets_relayed": 1842,
    "bytes_relayed": 2310144,
    "packets_dropped": 36,
    "stun_requests": 12,
    "registrations_ok": 5,
    "registrations_rejected": 0
  }
}
```

Returns `204` with no body.

| Status | Meaning |
|---|---|
| `401` | The signature did not verify, or no shared secret is configured |
| `422` | `reported_at` is missing, or more than five minutes old, or `stats` is absent |

The signature is computed over the raw bytes sent, so a body altered in transit
does not verify. `reported_at` bounds replay: a captured report cannot be
resubmitted indefinitely to keep a dead relay looking alive. A report stands for
a little over three minutes, after which the relay is shown as having gone quiet.

This direction is deliberate. The control plane used to poll the relay, which
needed its health port reachable from a web server, a proxy rule, and a secret
in a URL path — and on a containerised host the proxy could not reach the relay
at all. See [`architecture.md`](architecture.md).

---

## Worked example

```bash
BASE=https://passage-vaporetto.exe.xyz
PUBKEY=$(wg genkey | wg pubkey)   # or: openssl rand -base64 32

RESP=$(curl -s -X POST $BASE/api/v1/enrollments/claim \
  -H 'Content-Type: application/json' -H 'Accept: application/json' \
  -H "Idempotency-Key: $(uuidgen)" \
  -d "{\"token\":\"hl_...\",\"hostname\":\"laptop\",\"os\":\"linux\",
       \"arch\":\"amd64\",\"public_key\":\"$PUBKEY\",\"ssh_user\":\"dev\"}")

DEVICE=$(echo "$RESP" | jq -r .data.device.id)
TOKEN=$(echo "$RESP" | jq -r .data.credential.token)

curl -s -X POST $BASE/api/v1/devices/$DEVICE/heartbeat \
  -H "Authorization: Bearer $TOKEN" -H 'Content-Type: application/json' \
  -d '{"endpoints":[{"address":"192.168.1.50","port":51827}]}'

curl -s $BASE/api/v1/devices/$DEVICE/peer-map -H "Authorization: Bearer $TOKEN"
```

## Audit trail

These actions are recorded: enrollment token created, used, revoked and
rejected; device enrolled, approved, revoked, key rotated, credential rotated
and logged out; ACL, network and settings changes; operator sign-in, sign-out
and failed sign-in.

Secrets are stripped centrally before an event is written — by attribute name
and by value shape — so no token plaintext, password or private key can reach
the log even if a caller passes one in.
