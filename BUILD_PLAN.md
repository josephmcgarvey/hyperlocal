# Claude Project Brief: Hyperlocal

## Mission

Build a private, self-hosted device networking control plane for development machines. The main operator workflow is registering computers, controlling their private network membership, and quickly connecting over SSH to persistent `tmux` sessions.

This repository is already scaffolded. Continue from the existing code; do not recreate the Laravel project.

## Installed foundation

- Laravel 13 (`13.24.0` at bootstrap time)
- PHP 8.5 with PostgreSQL, mbstring, XML, curl, zip, bcmath, and intl extensions
- Filament 5 admin panel at the site root
- PostgreSQL 16
- Node.js 24 LTS, npm, Vite, and Tailwind CSS 4
- Database-backed queues, cache, and sessions
- PostgreSQL database and local `.env` are configured
- Systemd services run the web app, queue worker, and scheduler
- Public development URL: `https://passage-vaporetto.exe.xyz/`

## Important architectural boundary

Do not try to send user traffic through Laravel or implement WireGuard cryptography in PHP.

Use this split:

1. **Laravel/Filament control plane**: users, devices, enrollment, IP allocation, ACL policy, audit logs, configuration, API, and operator UI.
2. **WireGuard data plane on each device**: encrypted peer-to-peer traffic.
3. **Small device agent**: a separate Go binary is preferred. It enrolls a machine, owns WireGuard configuration, reports heartbeats/endpoints, applies peer maps, and reports `tmux` session metadata.
4. **Optional relay/coordination services**: implement STUN/DERP-like relay behavior in Go or deploy a proven relay. Laravel should configure and monitor it, not process UDP packets.

A fully Tailscale-client-compatible server is a major protocol-compatibility project. For the first usable release, build a custom agent and documented API. If compatibility with official Tailscale clients becomes mandatory, evaluate integrating Headscale behind the Laravel admin interface rather than reimplementing an evolving protocol blindly.

## Product goals

- Privately connect Linux, macOS, and later Windows development computers.
- Assign stable private IPv4 and optional IPv6 addresses.
- Prefer direct WireGuard connections and support relay fallback later.
- Authenticate device enrollment with short-lived, one-use tokens.
- Revoke a device and rotate credentials safely.
- Define groups, tags, and least-privilege network ACLs.
- Show online state, last heartbeat, endpoints, addresses, agent version, OS, and key expiry.
- Make SSH plus persistent `tmux` workflows first-class.
- Keep a complete audit trail of security-sensitive actions.

## Suggested domain model

Use UUID/ULID identifiers where practical and PostgreSQL-native `inet`, `cidr`, and `jsonb` columns when they provide value.

### Core tables

- `users`: Filament operators.
- `networks`: name, slug, IPv4/IPv6 pools, DNS settings, relay settings, key rotation policy.
- `devices`: network, owner, hostname, display name, OS, architecture, status, assigned addresses, agent version, last_seen_at, revoked_at.
- `device_keys`: device, key type, public key, expiry, replacement/revocation metadata. Never store client private keys.
- `device_endpoints`: device, endpoint address, type, priority, observed_at.
- `enrollment_tokens`: hashed token, network, reusable flag, usage limits, tags, expiry, consumed_at.
- `groups`: network-scoped device/user grouping.
- `group_memberships`.
- `tags` and `device_tag`.
- `acl_rules`: ordered allow/deny rules with sources, destinations, protocols, ports, enabled state, and comments.
- `peer_map_revisions`: immutable generated network configuration revisions.
- `device_peer_map_acks`: device acknowledgement and applied revision.
- `tmux_sessions`: device, session name, window count, attached state, working directory if available, observed_at.
- `audit_events`: actor, action, subject type/id, request metadata, before/after JSON, timestamp.
- `system_settings`: encrypted or structured application settings; secrets should use Laravel encrypted casts or an external secret store.

Do not expose database models directly as the wire protocol. Use explicit API resources and versioned DTOs.

## Initial API shape

Version all agent endpoints under `/api/v1`.

- `POST /api/v1/enrollments/claim`
- `POST /api/v1/devices/{device}/heartbeat`
- `GET /api/v1/devices/{device}/peer-map`
- `POST /api/v1/devices/{device}/peer-map/ack`
- `POST /api/v1/devices/{device}/keys/rotate`
- `POST /api/v1/devices/{device}/tmux-sessions`
- `POST /api/v1/devices/{device}/logout`

Use per-device credentials, request rate limits, replay protection, and idempotency keys where appropriate. Hash bearer/enrollment tokens in the database. Return a private key only if the server must generate it, and preferably never do so: the agent should generate private keys locally.

## Filament admin panel

Create resources/pages for:

- Dashboard: online devices, stale devices, expiring keys, failed agent jobs, and recent audit events.
- Networks.
- Devices with actions for revoke, approve, reissue enrollment, rotate server-side credential, and copy SSH command.
- Enrollment tokens with one-time plaintext display after creation.
- Groups and tags.
- ACL policy with validation and an effective-policy preview.
- DNS and relay configuration.
- Audit log (read-only).
- System health and agent-version overview.

The device page should prominently show:

- `ssh <user>@<private-ip>`
- `ssh -t <user>@<private-ip> 'tmux new-session -A -s <session>'`
- Last reported `tmux` sessions with a copyable attach command.

## Security requirements

- Default deny between devices until policy permits traffic.
- Never log private keys, raw enrollment tokens, bearer tokens, or sensitive request bodies.
- Store only public WireGuard keys on the server.
- Enrollment tokens must be short-lived, hashed, scope-limited, and preferably one-use.
- Add device credential rotation, revocation, and key expiry from the start.
- Use database transactions and row locks for address allocation and enrollment claims.
- Validate that allocated addresses remain inside the network pool and cannot collide.
- Add authorization policies for every Filament resource and mutation endpoint.
- Add rate limits to authentication, enrollment, heartbeat, and key operations.
- Record audit events for login, token creation/use, device approval/revocation, ACL changes, and settings changes.
- Keep `APP_DEBUG=true` only during development. Before broader exposure, disable debug and use a production web server.

## Delivery phases

### Phase 1: management skeleton

1. Add migrations, enums/value objects, models, factories, policies, and tests for networks, devices, enrollments, groups/tags, ACLs, and audit events.
2. Build Filament resources and dashboard.
3. Implement robust private-IP allocation.
4. Add a system settings page.

### Phase 2: enrollment and agent protocol

1. Build the versioned enrollment and heartbeat API.
2. Implement per-device API authentication and token rotation.
3. Define OpenAPI documentation and publish sample payloads.
4. Build a minimal Go agent that enrolls, reports host details, and polls configuration.

### Phase 3: WireGuard peer maps

1. Have the agent create and own its WireGuard private key locally.
2. Register public keys and observed endpoints.
3. Compile ACL policy into device-specific peer maps.
4. Apply WireGuard configuration atomically on agents.
5. Add revision acknowledgement, retries, and rollback behavior.

### Phase 4: developer workflow

1. Report `tmux list-sessions` metadata from opted-in devices.
2. Add copyable SSH/tmux commands in Filament.
3. Add optional SSH user/config metadata per device.
4. Add connectivity diagnostics and latency history.

### Phase 5: NAT traversal and relay

1. Add endpoint discovery/STUN.
2. Add a relay service only after direct peer connectivity is stable.
3. Monitor relay health and usage in Laravel.
4. Do not implement packet relaying in PHP.

## Testing expectations

- Use Pest/PHPUnit feature tests for all API and Filament authorization behavior.
- Test concurrent enrollment claims and concurrent address allocation.
- Test token hashing, expiry, one-use behavior, revocation, and replay rejection.
- Test ACL compilation with explicit allow/deny fixtures.
- Test that one device can never retrieve another device's credential or unauthorized peer map.
- Add contract tests shared with the Go agent fixtures.
- Run before commits:

```bash
composer test
./vendor/bin/pint --test
npm run build
```

## Local operations

```bash
cd /home/exedev/hyperlocal-control

# Create the first Filament operator interactively
php artisan make:filament-user

# Database
php artisan migrate
php artisan migrate:fresh --seed   # destructive; development only

# Tests and formatting
composer test
./vendor/bin/pint

# Assets
npm run dev
npm run build

# Services
sudo systemctl status hyperlocal-control hyperlocal-control-queue hyperlocal-control-scheduler
sudo systemctl restart hyperlocal-control hyperlocal-control-queue hyperlocal-control-scheduler
journalctl -u hyperlocal-control -f
```

## Definition of the first usable milestone

A user can create a network and one-use enrollment token in Filament, enroll two Linux devices using the custom agent, receive unique private addresses, apply generated WireGuard peer configurations, SSH directly between the devices according to an explicit ACL, see both devices online in Filament, and copy a command that attaches to a named persistent `tmux` session.

## Roadmap

### Mobile devices

Shipped: **exported WireGuard configuration**. A tablet, phone or router is
registered from the panel, the key pair is generated in the operator's browser,
and the device imports a configuration by QR code. It becomes an ordinary peer:
it appears in the other machines' peer maps, so their firewalls grant it, and
it is bound by their policy exactly as an agent machine is.

What it does not get is what the agent provides. The configuration is a
snapshot, so a policy change means exporting again; nothing on the device
enforces the outbound half of a rule; and there is no heartbeat, no endpoint
discovery, no key rotation and no relay fallback. For a device that only ever
dials out — an iPad running a terminal — none of that is in the way.

### A native mobile agent

The gap above closes with an app that hosts a real tunnel and talks to
`/api/v1` as the Go agent does.

On iOS the tunnel has to live in a Network Extension: a separate process, in
native code, holding an Apple entitlement, under a memory cap that a scripting
runtime will not fit inside. That rules out carrying the tunnel in PHP, but it
does not rule out NativePHP. SuperNative supports **native plugins**, so the
shape is a plugin that ships a `NEPacketTunnelProvider` around `wireguard-go`,
with the PHP side doing enrollment, status and settings — which is the part
where writing PHP is actually worth something.

Worth attempting once SuperNative's plugin API has settled; it is new enough
that building against it now would mean tracking a moving target. The pieces
that do not move are the same either way: the Apple entitlement, and
distribution through the App Store or MDM.

Android has no equivalent restriction. `VpnService` is available to an ordinary
app, so an Android agent is the easier of the two and a reasonable first
target.
