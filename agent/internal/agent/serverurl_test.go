package agent

import (
	"context"
	"net/http"
	"net/http/httptest"
	"testing"
)

func savedServerURL(t *testing.T, instance *Agent) string {
	t.Helper()

	loaded, err := instance.store.Load()
	if err != nil {
		t.Fatalf("Load() error = %v", err)
	}

	return loaded.ServerURL
}

// A control plane that moves to a new domain keeps answering on the old one
// for a while. Every device has to end up on the new address on its own, since
// the alternative is a person editing state.json on every machine.
func TestFollowsTheControlPlaneToItsNewAddress(t *testing.T) {
	oldCP := newControlPlane(t)
	newCP := newControlPlane(t)
	oldCP.advertise = newCP.server.URL

	instance := newAgent(t, oldCP, &fakeApplier{}, &fakeFirewall{})

	instance.syncOnce(context.Background())

	if got := savedServerURL(t, instance); got != newCP.server.URL {
		t.Fatalf("saved server = %q, want the new address %q", got, newCP.server.URL)
	}

	beforeOld, beforeNew := oldCP.beats, newCP.beats
	instance.syncOnce(context.Background())

	if oldCP.beats != beforeOld || newCP.beats != beforeNew+1 {
		t.Errorf("the next heartbeat went to the old address (old %d→%d, new %d→%d)",
			beforeOld, oldCP.beats, beforeNew, newCP.beats)
	}
}

// Moving before the new address recognises this device would strand it on a
// server that rejects it, so the move waits until the credential works there.
func TestStaysWhereItIsUntilTheNewAddressAcceptsIt(t *testing.T) {
	refusing := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		w.WriteHeader(http.StatusUnauthorized)
		w.Write([]byte(`{"message":"Unauthenticated."}`))
	}))
	t.Cleanup(refusing.Close)

	cp := newControlPlane(t)
	cp.advertise = refusing.URL

	instance := newAgent(t, cp, &fakeApplier{}, &fakeFirewall{})

	instance.syncOnce(context.Background())

	if got := savedServerURL(t, instance); got != cp.server.URL {
		t.Errorf("saved server = %q, want it left at %q", got, cp.server.URL)
	}
}

// A device still waiting for approval is recognised all the same, and should
// move with everything else.
func TestAPendingDeviceMovesToo(t *testing.T) {
	oldCP := newControlPlane(t)
	newCP := newControlPlane(t)
	newCP.status = http.StatusConflict
	oldCP.advertise = newCP.server.URL

	instance := newAgent(t, oldCP, &fakeApplier{}, &fakeFirewall{})

	instance.syncOnce(context.Background())

	if got := savedServerURL(t, instance); got != newCP.server.URL {
		t.Errorf("saved server = %q, want %q", got, newCP.server.URL)
	}
}

// An older control plane says nothing about its address, and that must not be
// read as an instruction to forget it.
func TestAnUnadvertisedAddressChangesNothing(t *testing.T) {
	cp := newControlPlane(t)

	instance := newAgent(t, cp, &fakeApplier{}, &fakeFirewall{})

	instance.syncOnce(context.Background())

	if got := savedServerURL(t, instance); got != cp.server.URL {
		t.Errorf("saved server = %q, want %q", got, cp.server.URL)
	}
}

func TestOnlyWebAddressesAreAcceptedAndNeverADowngrade(t *testing.T) {
	cases := []struct {
		current, next string
		ok            bool
	}{
		{"https://old.example", "https://new.example", true},
		{"http://127.0.0.1:8000", "http://127.0.0.1:9000", true},
		{"http://127.0.0.1:8000", "https://new.example", true},
		{"https://old.example", "http://new.example", false},
		{"https://old.example", "ftp://new.example", false},
		{"https://old.example", "new.example", false},
		{"https://old.example", "https://", false},
	}

	for _, c := range cases {
		reason := unacceptableServer(c.current, c.next)

		if (reason == "") != c.ok {
			t.Errorf("unacceptableServer(%q, %q) = %q, want accepted=%v", c.current, c.next, reason, c.ok)
		}
	}
}
