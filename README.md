# Hyperlocal

**A self-hosted alternative to Tailscale.** Hyperlocal gives your machines
stable private addresses and encrypted peer-to-peer tunnels, with one command
to add a machine and a web panel to decide who may talk to whom. You run the
whole thing — there is no third party in the middle, and no account to create.

```bash
# on the machine you want to add
curl -fsSL https://your-control-plane/install.sh | sudo sh
```

That prints a short code. Type it into the panel, approve it, and the machine
has a permanent address like `10.99.0.3` reachable from anywhere:

```bash
ssh you@10.99.0.3
```

No port forwarding, no exposed SSH, no VPN client to launch.

**New here?** [`docs/getting-started.md`](docs/getting-started.md) is a complete
walkthrough written for a reader with no prior knowledge of private networking.
[`docs/architecture.md`](docs/architecture.md) explains how the system works,
with diagrams.

---

## What it does

- **Stable private addresses.** Every machine gets one, allocated from a range
  you choose, and keeps it.
- **Direct encrypted tunnels.** WireGuard, peer to peer. Traffic never passes
  through the control plane.
- **Works behind NAT.** Agents discover their own public address over STUN and
  fall back to a relay when no direct path exists.
- **Policy you can read.** ACL rules compile into per-device configuration.
  Traffic matching no rule is denied.
- **Devices that cannot run an agent.** Tablets, phones and routers join by
  scanning a QR code; the key pair is generated in your browser.
- **An audit trail.** Append-only, with secrets stripped centrally.

## How it works

The control plane distributes configuration and is deliberately **not** in the
data path:

| Layer | Responsibility |
|---|---|
| **Laravel + Filament** | Users, devices, enrollment, IP allocation, ACL policy, audit, API, operator UI |
| **WireGuard on each device** | Encrypted peer-to-peer traffic |
| **Device agent** ([Go](agent/README.md)) | Owns the WireGuard config, reports heartbeats and `tmux` metadata |
| **Relay** ([Go](agent/cmd/hyperlocal-relay)) | NAT traversal fallback and STUN; configured and monitored by Laravel, never proxied through it |

No WireGuard cryptography and no packet forwarding happen in PHP.
[`docs/architecture.md`](docs/architecture.md) covers the protocol in detail.

## Requirements

| Component | Needs |
|---|---|
| Control plane | PHP 8.5 with `pdo_pgsql`, PostgreSQL 16, Node.js 24, Composer |
| Building the agent | Go 1.22 or newer |
| Running the agent | `wireguard-tools` (Linux), `wireguard-tools` + `wireguard-go` (macOS), or [WireGuard for Windows](https://www.wireguard.com/install/) |

**Platform support:** Linux and macOS are fully supported. Windows works, with
the outbound half of ACL policy not enforced — see
[`docs/install.md`](docs/install.md) for why.

## Running it locally

**1. Create the database.** The application does not create it for you, and
`php artisan migrate` fails without it:

```bash
sudo -u postgres createuser hyperlocal_app --pwprompt
sudo -u postgres createdb hyperlocal_control -O hyperlocal_app
```

**2. Install and configure.**

```bash
composer install
npm install
cp .env.example .env
php artisan key:generate
```

Then set `DB_PASSWORD` in `.env` to whatever you chose above. The other
defaults already match the database you just created.

**3. Migrate and seed.**

```bash
php artisan migrate --seed
```

**4. Start it.** This runs the web server, queue worker, log tailer and Vite
together:

```bash
composer dev
```

Sign in at http://localhost:8000 as `admin@hyperlocal.test` with the password
`password`.

The seed builds a `development` network on `10.99.0.0/24` with three devices,
creates `admin@`, `operator@` and `viewer@hyperlocal.test` — all with the
password `password`, development only — and prints a one-use enrollment token.

For a real operator account instead:

```bash
php artisan make:filament-user
```

`composer setup` runs steps 2 and 3 as one command, but only once database
credentials already work — it migrates before you get a chance to edit `.env`.

> `php artisan migrate:fresh` **drops every table**, including operator accounts.

## Deploying it for real

[`docs/deployment.md`](docs/deployment.md) covers the two supported
arrangements: a single VPS you administer, or a managed PHP platform with the
relay on a small separate server. The relay needs a public address and a raw
UDP port, which is why it cannot live on a typical PHP host.

**Agent binaries.** The control plane serves the installer, which downloads the
agent from a GitHub release. Under **System settings → Agents**, set the release
repository and a fine-grained token with `Contents: Read-only`. Build and
publish them with:

```bash
cd agent && make release      # writes dist/ for every supported platform
```

Until that is configured, `/install.sh` runs but the agent download returns
`424` with a message saying so.

## Adding machines

```bash
# Linux and macOS
curl -fsSL https://your-control-plane/install.sh | sudo sh

# Windows, from an elevated PowerShell
irm https://your-control-plane/install.ps1 | iex
```

The machine prints a short code; type it into **Network → Activate a device**
and choose the network and tags it joins with. For a machine with nobody at a
keyboard, pass an enrollment token instead — `--token hl_...`, or
`$env:HYPERLOCAL_TOKEN` on Windows.

Tablets, phones and routers are added from **Network → Add a device by QR
code**, which generates the key pair in your browser and never sends the private
half anywhere.

See [`docs/install.md`](docs/install.md) for the platform reference,
[`docs/home-server.md`](docs/home-server.md) for reaching a home machine without
exposing SSH, and [`docs/team-access.md`](docs/team-access.md) for giving other
people access to a server.

## Project layout

| Path | What is in it |
|---|---|
| `app/` | Control plane: models, policies, Filament resources, `/api/v1` controllers, ACL compiler |
| `agent/` | Go agent and relay, no third-party dependencies |
| `resources/install/` | The installer scripts served at `/install.sh` and `/install.ps1` |
| `docs/` | Everything above, in depth |
| `tests/` | `Unit`, `Feature` and `Integration` suites |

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
cd agent && go test ./...
```

`Unit` covers pure logic, `Feature` runs inside a transaction, and `Integration`
commits its data so that forked processes can contend for the same address pool,
which verifies the allocator under real concurrency.

Two end-to-end demonstrations run without any cloud:
[`agent/scripts/tunnel-demo.sh`](agent/scripts/tunnel-demo.sh) builds a tunnel
between two network namespaces from compiled policy and passes IPv4 and IPv6
traffic; the relay path has been verified the same way between namespaces with
**no route between them**, with a real handshake and 0% packet loss.

## Scheduled maintenance

Run by the scheduler; on a VPS install that is `hyperlocal-control-scheduler`:

| Command | Cadence | Why |
|---|---|---|
| `hyperlocal:expire-device-keys` | every 15 min | Revokes lapsed keys so expiry actually removes a device from peer maps |
| `hyperlocal:prune-idempotency-keys` | hourly | Stored responses contain issued credentials; dropped once no retry is plausible |
| `hyperlocal:prune-audit-events` | daily | Retention window, deleted in batches |
| `sanctum:prune-expired` | daily | Expired tokens are refused at auth, but the rows linger |

## Security notes

- Only public WireGuard keys are stored. Agents generate private keys locally,
  and the control plane never sees a private key.
- Enrollment tokens and device credentials are stored as SHA-256 hashes; each
  plaintext is shown exactly once.
- Traffic between devices is denied unless policy permits it.
- Address allocation takes a row lock on the network and is backed by a
  `unique (network_id, ipv4_address)` constraint.
- The audit trail is append-only and strips secrets centrally, by attribute name
  and by value shape.
- The agent replaces only its own firewall table and leaves the rest of the
  machine's rules alone — which also means it does **not** close ports on your
  public interface. That remains your job.
- `APP_DEBUG=true` is set for development and returns stack traces in API error
  responses. Turn it off, and serve behind a production web server rather than
  `artisan serve`, before exposing this beyond a development machine.

## Status

Phases 1–5 of [`BUILD_PLAN.md`](BUILD_PLAN.md) are implemented and in daily use:
networks, enrollment, the agent protocol, ACL compilation, real WireGuard
configuration, NAT traversal and the relay. `BUILD_PLAN.md` also records what
remains on the roadmap.

## Licence

Released under the MIT Licence — see [`LICENSE`](LICENSE).
Copyright (c) 2026 Joseph McGarvey.

Third-party dependencies keep their own licences, recorded in `composer.lock`
and `package-lock.json`, and are unaffected.
