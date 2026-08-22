# Hyperlocal

Hyperlocal is a self-hosted control plane for private device networking. It
allows you to register development machines, control their membership of a
private network, and reach them over SSH and persistent `tmux` sessions.

If you are installing this for the first time, read
[`docs/getting-started.md`](docs/getting-started.md), which is a step-by-step
walkthrough written for a reader with no prior knowledge of private networking.
[`BUILD_PLAN.md`](BUILD_PLAN.md) documents the product brief and the delivery
phases, and [`docs/api-v1.md`](docs/api-v1.md) documents the agent protocol.

## Architecture

[`docs/architecture.md`](docs/architecture.md) explains how the whole system
fits together, with diagrams of the two planes, the device-code join sequence,
how a direct path is chosen over a relayed one, and the relay's wire format.

The control plane is deliberately not in the data path:

| Layer | Responsibility |
|---|---|
| **Laravel + Filament** | Users, devices, enrollment, IP allocation, ACL policy, audit, API, operator UI |
| **WireGuard on each device** | Encrypted peer-to-peer traffic |
| **Device agent** ([Go](agent/README.md)) | Owns the WireGuard config, reports heartbeats and `tmux` metadata |
| **Relay** ([Go](agent/cmd/hyperlocal-relay)) | NAT traversal fallback and STUN; configured and monitored by Laravel, never proxied through it |

No WireGuard cryptography and no packet forwarding happen in PHP.

## Current status

**Phases 1–5 are implemented.** An operator can create a network, mint a one-use
enrollment token, enrol devices with the agent, have them receive stable private
addresses, compile ACL policy into per-device peer maps, and watch the agents
apply real WireGuard configuration — with copyable SSH and `tmux` commands in
the admin panel.

This has been verified end to end: two agents in separate network namespaces,
sharing only a bridge, established a WireGuard tunnel from compiled policy and
passed IPv4 and IPv6 traffic. See [`agent/scripts/tunnel-demo.sh`](agent/scripts/tunnel-demo.sh).

NAT traversal is in place: agents fall back to a relay when no direct path
works, and the relay answers STUN so a device can discover its own public
address. This was verified between two network namespaces with **no route
between them** — a real WireGuard handshake and sustained traffic over the relay,
0% packet loss.

Machines are added with one command, which the control plane serves with its
own address baked in:

```bash
curl -fsSL https://your-control-plane/install.sh | sudo sh
```

The machine prints a short code; type it into **Network → Activate a device**
and choose the network and tags it joins with. Pass `--token hl_...` instead
for a machine with nobody at a keyboard.

Tablets, phones and routers cannot run the agent. Those are added from
**Network → Add a device by QR code**, which generates the key pair in your
browser and hands the device a WireGuard configuration to scan.

See [`docs/deployment.md`](docs/deployment.md) for hosting options,
[`docs/install.md`](docs/install.md) for getting machines onto the network,
[`docs/home-server.md`](docs/home-server.md) for reaching a home machine
without exposing SSH, and [`docs/team-access.md`](docs/team-access.md) for
giving other people access to a server.

**Platform support:** Linux and macOS are fully supported. Windows works, with
the outbound half of ACL policy not enforced — see the install guide for why.

## Requirements

The control plane requires PHP 8.5 with `pdo_pgsql`, PostgreSQL 16, Node.js 24
and Composer.

Building the agent requires Go 1.22 or newer, as declared in `agent/go.mod`.
Running the agent additionally requires `wireguard-tools` on Linux,
`wireguard-tools` and `wireguard-go` on macOS, or
[WireGuard for Windows](https://www.wireguard.com/install/) on Windows.

## Setup

```bash
composer install
npm install
cp .env.example .env && php artisan key:generate

php artisan migrate --seed
npm run build
```

Create the first operator:

```bash
php artisan make:filament-user
```

Then sign in at the site root.

`migrate --seed` builds a demo network (`10.99.0.0/24`) with three devices and
prints a one-use enrollment token. It also creates
`admin@hyperlocal.test`, `operator@hyperlocal.test` and
`viewer@hyperlocal.test`, all with the password `password` — development only.

> `php artisan migrate:fresh` **drops every table**, including operator accounts.

## Operator roles

| Role | Can |
|---|---|
| `admin` | Everything, including system settings, operator management and deleting devices |
| `operator` | Run the network: approve, revoke and rotate devices, edit ACL policy |
| `viewer` | Read only |

Every model exposed in the panel has a policy. Filament 5 denies access to a
model with no policy, so a new resource needs one before it will appear.

## Tests

Tests run against PostgreSQL, not SQLite: the schema uses native `inet`, `cidr`
and `jsonb` columns, and the address allocator's `SELECT … FOR UPDATE` behaviour
cannot be exercised on SQLite. Create the test database once:

```bash
sudo -u postgres createdb -O hyperlocal_app hyperlocal_control_testing
```

Then:

```bash
composer test          # or: php artisan test
./vendor/bin/pint      # formatting
npm run build
```

There are three suites. `Unit` covers pure logic, `Feature` runs inside a
transaction, and `Integration` commits its data so that forked processes can
contend for the same address pool, which verifies the allocator under real
concurrency.

The agent has its own suite:

```bash
cd agent && go test ./...
```

## Scheduled maintenance

Run by `hyperlocal-control-scheduler`:

| Command | Cadence | Why |
|---|---|---|
| `hyperlocal:expire-device-keys` | every 15 min | Revokes lapsed keys so expiry actually removes a device from peer maps |
| `hyperlocal:prune-idempotency-keys` | hourly | Stored responses contain issued credentials; dropped once no retry is plausible |
| `hyperlocal:prune-audit-events` | daily | Retention window, deleted in batches |
| `sanctum:prune-expired` | daily | Expired tokens are refused at auth, but the rows linger |

## Security notes

- Only public WireGuard keys are stored. Agents generate private keys locally.
- Enrollment tokens and device credentials are stored as SHA-256 hashes; each
  plaintext is shown exactly once.
- Traffic between devices is denied unless policy permits it.
- Address allocation takes a row lock on the network and is backed by a
  `unique (network_id, ipv4_address)` constraint.
- The audit trail is append-only and strips secrets centrally, by attribute name
  and by value shape.
- `APP_DEBUG=true` is set for development and returns stack traces in API error
  responses. Turn it off, and serve behind a production web server rather than
  `artisan serve`, before exposing this beyond a development machine.

## Local operations

```bash
sudo systemctl status hyperlocal-control hyperlocal-control-queue hyperlocal-control-scheduler
sudo systemctl restart hyperlocal-control
journalctl -u hyperlocal-control -f
```

## Licence

Copyright (c) 2026 Joseph McGarvey. All rights reserved. This software is
proprietary; see [`LICENSE`](LICENSE). Third-party dependencies keep their own
licences and are unaffected.
