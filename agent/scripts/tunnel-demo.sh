#!/usr/bin/env bash
#
# Stand up two network namespaces, enrol an agent in each against a running
# control plane, and prove a real WireGuard tunnel between them.
#
# The namespaces stand in for two separate machines: they share nothing but a
# bridge acting as "the internet", so traffic between them can only flow through
# the tunnel the agent configures.
#
# Usage:  sudo ./agent/scripts/tunnel-demo.sh [up|down]
#
# Requires: wireguard-tools, a control plane listening on 0.0.0.0, and a
# reusable enrollment token in $HYPERLOCAL_TOKEN.

set -euo pipefail

BRIDGE=br-tn
HOST_IP=10.200.0.1
SERVER=${HYPERLOCAL_SERVER:-http://${HOST_IP}:8000}
STATE_ROOT=${HYPERLOCAL_STATE_ROOT:-/tmp/hyperlocal-demo}
AGENT=${HYPERLOCAL_AGENT:-./bin/hyperlocal-agent}

down() {
    ip netns del tna 2>/dev/null || true
    ip netns del tnb 2>/dev/null || true
    ip link del "$BRIDGE" 2>/dev/null || true
    rm -rf "$STATE_ROOT"
    echo "torn down"
}

up() {
    if [[ -z "${HYPERLOCAL_TOKEN:-}" ]]; then
        echo "set HYPERLOCAL_TOKEN to a reusable enrollment token with at least 2 uses" >&2
        exit 1
    fi

    down

    ip link add "$BRIDGE" type bridge
    ip addr add "${HOST_IP}/24" dev "$BRIDGE"
    ip link set "$BRIDGE" up

    local index=10
    for ns in tna tnb; do
        local tag=${ns#tn}

        ip netns add "$ns"
        ip link add "veth-$tag" type veth peer name "veth-$tag-br"
        ip link set "veth-$tag" netns "$ns"
        ip link set "veth-$tag-br" master "$BRIDGE" up

        ip netns exec "$ns" ip addr add "10.200.0.${index}/24" dev "veth-$tag"
        ip netns exec "$ns" ip link set "veth-$tag" up
        ip netns exec "$ns" ip link set lo up
        ip netns exec "$ns" ip route add default via "$HOST_IP"

        index=$((index + 1))
    done

    for ns in tna tnb; do
        ip netns exec "$ns" "$AGENT" enroll \
            --server "$SERVER" \
            --token "$HYPERLOCAL_TOKEN" \
            --state-dir "$STATE_ROOT/$ns" \
            --ssh-user dev
    done

    echo
    echo "Approve both devices in the admin panel, then run:"
    echo "  sudo ip netns exec tna $AGENT sync --apply --state-dir $STATE_ROOT/tna"
    echo "  sudo ip netns exec tnb $AGENT sync --apply --state-dir $STATE_ROOT/tnb"
    echo "  sudo ip netns exec tna ping <the other device's hyperlocal address>"
}

case "${1:-up}" in
    up) up ;;
    down) down ;;
    *) echo "usage: $0 [up|down]" >&2; exit 1 ;;
esac
