package agent

import (
	"context"
	"io"
	"log/slog"
	"net/http"
	"os"
	"testing"

	"github.com/josephmcgarvey/hyperlocal-control/agent/internal/state"
)

func TestVerifyTranslatesWhatTheServerSaysAboutThisIdentity(t *testing.T) {
	cases := []struct {
		name   string
		status int
		want   Credential
	}{
		// A deleted device leaves its token behind with nothing to
		// authenticate as, which is what reaches the agent as a 401. Telling
		// that apart from a revocation is the whole point of this command:
		// one should re-enrol automatically and the other must not.
		{name: "deleted device", status: http.StatusUnauthorized, want: CredentialRejected},
		{name: "revoked device", status: http.StatusForbidden, want: CredentialRevoked},
		{name: "awaiting approval", status: http.StatusConflict, want: CredentialPending},
		{name: "member of the network", status: http.StatusOK, want: CredentialValid},
	}

	for _, test := range cases {
		t.Run(test.name, func(t *testing.T) {
			cp := newControlPlane(t)
			cp.status = test.status

			instance := newAgent(t, cp, &fakeApplier{}, &fakeFirewall{})

			got, err := instance.Verify(context.Background())
			if err != nil {
				t.Fatalf("Verify() error = %v", err)
			}

			if got != test.want {
				t.Errorf("Verify() = %v, want %v", got, test.want)
			}
		})
	}
}

func TestVerifyDoesNotCondemnAnIdentityItCouldNotCheck(t *testing.T) {
	cp := newControlPlane(t)
	instance := newAgent(t, cp, &fakeApplier{}, &fakeFirewall{})

	// Closing the server is the hotel-wifi case. An unreachable control plane
	// must never read as a bad identity: the installers re-enrol on a rejection,
	// so answering "rejected" here would discard a working enrollment every
	// time the network hiccuped.
	cp.server.Close()

	got, err := instance.Verify(context.Background())
	if got != CredentialUnknown {
		t.Errorf("Verify() = %v, want %v", got, CredentialUnknown)
	}

	if err == nil {
		t.Error("Verify() error = nil, want the transport failure to be reported")
	}
}

func TestVerifyReportsRejectedWhenNoIdentityIsHeld(t *testing.T) {
	store, err := state.NewStore(t.TempDir())
	if err != nil {
		t.Fatalf("NewStore() error = %v", err)
	}

	instance, err := New(store, Options{
		Interface: "wg0",
		Applier:   &fakeApplier{},
		Firewall:  &fakeFirewall{},
		Logger:    slog.New(slog.NewTextHandler(io.Discard, nil)),
	})
	if err != nil {
		t.Fatalf("New() error = %v", err)
	}

	got, err := instance.Verify(context.Background())
	if err != nil {
		t.Fatalf("Verify() error = %v", err)
	}

	// Not a rejection in spirit, but the caller's next move is identical, and
	// having one answer for "needs an identity" keeps the installers simple.
	if got != CredentialRejected {
		t.Errorf("Verify() = %v, want %v", got, CredentialRejected)
	}
}

func TestUninstallRemovesTheTunnelTheRulesAndTheIdentity(t *testing.T) {
	cp := newControlPlane(t)
	applier := &fakeApplier{}
	fw := &fakeFirewall{}
	instance := newAgent(t, cp, applier, fw)

	report, err := instance.Uninstall(context.Background())
	if err != nil {
		t.Fatalf("Uninstall() error = %v", err)
	}

	if applier.closes != 1 {
		t.Errorf("tunnel closed %d times, want 1", applier.closes)
	}

	if fw.closes != 1 {
		t.Errorf("firewall closed %d times, want 1", fw.closes)
	}

	// Surrendering the credential lets the control plane retire it now rather
	// than carry a live token for a machine that has gone.
	if cp.logouts != 1 {
		t.Errorf("logout called %d times, want 1", cp.logouts)
	}

	want := UninstallReport{
		CredentialSurrendered: true,
		TunnelRemoved:         true,
		RulesRemoved:          true,
		IdentityForgotten:     true,
	}

	if report != want {
		t.Errorf("Uninstall() report = %+v, want %+v", report, want)
	}

	if instance.State().Enrolled() {
		t.Error("the agent still reports an identity in memory after uninstalling")
	}
}

func TestUninstallForgetsTheIdentityEvenWithNoServerToTell(t *testing.T) {
	cp := newControlPlane(t)
	applier := &fakeApplier{}
	fw := &fakeFirewall{}
	instance := newAgent(t, cp, applier, fw)

	statePath := instance.store.Path()

	if _, err := os.Stat(statePath); err != nil {
		t.Fatalf("expected a state file to start from: %v", err)
	}

	// A machine being decommissioned may never reach the control plane again.
	// Refusing to clean up locally because of that is how an uninstall leaves
	// a configured, unmanaged machine behind.
	cp.server.Close()

	report, err := instance.Uninstall(context.Background())
	if err != nil {
		t.Fatalf("Uninstall() error = %v", err)
	}

	// The credential could not be surrendered, and the report must say so
	// rather than let the command announce a clean sweep.
	if report.CredentialSurrendered {
		t.Error("report claims the credential was surrendered to a server that was not there")
	}

	if !report.IdentityForgotten {
		t.Error("report does not record the identity as forgotten")
	}

	if _, err := os.Stat(statePath); !os.IsNotExist(err) {
		t.Errorf("state file still present at %s (stat error = %v)", statePath, err)
	}

	if applier.closes != 1 {
		t.Errorf("tunnel closed %d times, want 1", applier.closes)
	}

	if fw.closes != 1 {
		t.Errorf("firewall closed %d times, want 1", fw.closes)
	}
}
