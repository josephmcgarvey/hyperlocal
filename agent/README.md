# hyperlocal-agent

The device-side agent. It enrols a machine, generates and owns its WireGuard
private key locally, polls the control plane for compiled configuration, applies
it, and reports heartbeats and `tmux` sessions.

Standard library only — no third-party dependencies.

## Build

```bash
go build -C agent -o ../bin/hyperlocal-agent ./cmd/hyperlocal-agent
go test ./...    # from the agent directory
```

## Use

```bash
# Enrol. The key pair is generated here; only the public half is transmitted.
hyperlocal-agent enroll --server https://control.example --token hl_... --ssh-user dev

# One cycle: heartbeat, report tmux, apply any new peer map.
hyperlocal-agent sync --apply

# Stay running and poll.
hyperlocal-agent run --apply --interval 1m

hyperlocal-agent status       # what the agent knows, minus the secrets
hyperlocal-agent verify       # ask the control plane whether this identity still works
hyperlocal-agent rotate-key   # new key pair, registered with the control plane
hyperlocal-agent logout       # surrender this credential
hyperlocal-agent uninstall    # remove the service, tunnel, rules and identity
```

**`--apply` is opt-in.** Without it the agent runs in dry-run and only prints
the configuration it would install, so running it on a workstation cannot
reconfigure that machine's networking by accident. `uninstall` is the one
exception: a rehearsed teardown would leave everything in place, so it always
acts for real.

`verify` answers in its exit status as well as in words, because the installers
branch on it: `0` the identity works or is awaiting approval, `3` it is not
recognised and the machine must enrol again, `4` the device was revoked on
purpose, `1` the control plane could not be reached and nothing was decided. The
distinction between `3` and `4` is what stops an installer quietly overturning a
revocation, and `1` is what stops a flaky network costing a machine its
enrollment.

## What it stores

`state.json`, in `--state-dir` (default `/var/lib/hyperlocal-agent` as root, or
`~/.local/state/hyperlocal-agent` otherwise). It holds the WireGuard private key
and the bearer credential, so both the file and its directory are forced to
owner-only — including when the directory already existed — and writes are
atomic so an interrupted save cannot leave an unusable credential.

Neither the private key nor the bearer token is ever logged or printed.

## Direct connections and the relay

The agent prefers a direct path and falls back to the relay only when one does
not work. It decides by handshake, not by whether an endpoint looks plausible: a
peer's advertised LAN address is well-formed and unreachable from anywhere else,
so configuring it produces a tunnel that never carries a packet. Only a
completed handshake proves a path.

A peer gets one poll to prove itself. If nothing has come back after that, the
agent routes it through the relay and **keeps it there** — a relayed tunnel
produces perfectly healthy handshakes of its own, and reading those as proof the
direct endpoint works would switch back to an address that never worked. Every
ten minutes the decision is dropped so direct gets another chance.

Relaying requires `run`, not `sync`. The agent is the thing proxying a relayed
peer's packets, so a one-shot `sync` exits and takes the path with it.

## How configuration is applied

`wg syncconf`, not `wg setconf`. `syncconf` reconciles the running peer set with
the supplied one in a single transaction; `setconf` tears the peer set down and
rebuilds it, dropping every live session on each poll.

Addresses are assigned with the network's pool prefix rather than `/32`, so the
kernel installs a route covering the whole network.

The agent skips reapplying when the revision has not changed, and acknowledges
each revision as `applied` or `failed` — so a device stuck on a bad
configuration is visible to an operator rather than silently diverging.

If the kernel WireGuard module is unavailable, the agent falls back to
`wireguard-go` when it is installed.

It also installs an nftables ruleset, in its own `inet hyperlocal` table,
enforcing
the protocol and port narrowing the control plane compiled. Only traffic on the
tunnel is policed; the rest of the machine's firewall is left alone. The rules
are reapplied on every poll, so a ruleset flushed by a reboot or another tool is
restored rather than silently failing open.

## Proving a tunnel

`scripts/tunnel-demo.sh` builds two network namespaces that share nothing but a
bridge, enrols an agent in each, and lets you verify that traffic between them
flows only through the tunnel:

```bash
export HYPERLOCAL_TOKEN=hl_...        # reusable, at least 2 uses
sudo ./agent/scripts/tunnel-demo.sh up
# approve both devices, then sync --apply in each namespace and ping across
sudo ./agent/scripts/tunnel-demo.sh down
```

## Notes for anyone extending this

`tmux list-sessions -F` output cannot be tab-delimited: tmux sanitises control
characters when expanding a format and rewrites every tab to an underscore, so
a tab-delimited format silently parses as a single field and every session is
dropped. The format uses `|` with the path last, split with a bound so a
delimiter inside a path is treated as data.
