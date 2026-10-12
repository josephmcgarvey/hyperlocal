package relayreport

import (
	"context"
	"encoding/json"
	"io"
	"log/slog"
	"net/http"
	"net/http/httptest"
	"testing"
	"time"
)

func quietLogger() *slog.Logger {
	return slog.New(slog.NewTextHandler(io.Discard, nil))
}

const secret = "relay-shared-secret"

// received is one report as the control plane saw it.
type received struct {
	body      []byte
	signature string
}

// collector stands in for the control plane.
func collector(t *testing.T, reports chan<- received, status int) *httptest.Server {
	t.Helper()

	return httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.URL.Path != Path {
			t.Errorf("posted to %s, want %s", r.URL.Path, Path)
		}

		body, _ := io.ReadAll(r.Body)

		select {
		case reports <- received{body: body, signature: r.Header.Get(SignatureHeader)}:
		default:
		}

		w.WriteHeader(status)
	}))
}

func TestItReportsImmediatelyRatherThanAfterTheFirstInterval(t *testing.T) {
	reports := make(chan received, 4)
	server := collector(t, reports, http.StatusNoContent)
	defer server.Close()

	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()

	reporter := &Reporter{BaseURL: server.URL, Secret: secret, Interval: time.Hour, Log: quietLogger()}

	go reporter.Run(ctx, func() Stats { return map[string]any{"sessions": 2} })

	select {
	case report := <-reports:
		var decoded struct {
			ReportedAt string         `json:"reported_at"`
			Stats      map[string]any `json:"stats"`
		}

		if err := json.Unmarshal(report.body, &decoded); err != nil {
			t.Fatalf("the report was not JSON: %v", err)
		}

		if decoded.Stats["sessions"] != float64(2) {
			t.Errorf("stats = %v, want the relay's own counters", decoded.Stats)
		}

		if decoded.ReportedAt == "" {
			t.Error("the report carried no timestamp, so the control plane cannot judge its age")
		}

	case <-time.After(5 * time.Second):
		// An interval of an hour: anything arriving proves it did not wait.
		t.Fatal("a freshly started relay did not report")
	}
}

// The secret authorises every device's relay session, so it is never sent. The
// control plane recomputes the signature instead.
func TestReportsAreSignedAndTheSecretIsNotSent(t *testing.T) {
	reports := make(chan received, 4)
	server := collector(t, reports, http.StatusNoContent)
	defer server.Close()

	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()

	reporter := &Reporter{BaseURL: server.URL, Secret: secret, Interval: time.Hour, Log: quietLogger()}

	go reporter.Run(ctx, func() Stats { return map[string]any{"sessions": 1} })

	report := <-reports

	if report.signature == "" {
		t.Fatal("the report was not signed")
	}

	if !Verify(report.body, secret, report.signature) {
		t.Error("the signature does not verify under the shared secret")
	}

	if Verify(report.body, "the-wrong-secret", report.signature) {
		t.Error("the signature verified under the wrong secret")
	}

	if string(report.body) != "" && contains(report.body, secret) {
		t.Error("the shared secret appeared in the request body")
	}
}

// Forwarding packets is the relay's job. A status page being unreachable, or
// rejecting it, must not interfere with that.
func TestItKeepsGoingWhenTheControlPlaneRejectsAReport(t *testing.T) {
	reports := make(chan received, 4)
	server := collector(t, reports, http.StatusUnauthorized)
	defer server.Close()

	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()

	reporter := &Reporter{
		BaseURL:  server.URL,
		Secret:   secret,
		Interval: 50 * time.Millisecond,
		Log:      quietLogger(),
	}

	go reporter.Run(ctx, func() Stats { return map[string]any{} })

	for i := range 2 {
		select {
		case <-reports:
		case <-time.After(5 * time.Second):
			t.Fatalf("stopped reporting after %d rejections", i)
		}
	}
}

func TestItSurvivesAnUnreachableControlPlane(t *testing.T) {
	ctx, cancel := context.WithCancel(context.Background())
	defer cancel()

	// Nothing is listening here.
	reporter := &Reporter{
		BaseURL:  "http://127.0.0.1:1",
		Secret:   secret,
		Interval: 50 * time.Millisecond,
		Log:      quietLogger(),
	}

	done := make(chan struct{})

	go func() {
		reporter.Run(ctx, func() Stats { return map[string]any{} })
		close(done)
	}()

	time.Sleep(200 * time.Millisecond)
	cancel()

	select {
	case <-done:
	case <-time.After(5 * time.Second):
		t.Fatal("Run() did not return after cancellation")
	}
}

func TestAMalformedSignatureDoesNotVerify(t *testing.T) {
	body := []byte(`{"stats":{}}`)

	for name, signature := range map[string]string{
		"empty":          "",
		"not base64":     "!!!not-base64!!!",
		"right shape":    Sign(body, "another-secret"),
		"truncated":      Sign(body, secret)[:10],
		"someone else's": Sign([]byte(`{"stats":{"sessions":9}}`), secret),
	} {
		if Verify(body, secret, signature) {
			t.Errorf("%s signature verified", name)
		}
	}
}

func contains(haystack []byte, needle string) bool {
	return len(needle) > 0 && len(haystack) >= len(needle) && indexOf(haystack, needle) >= 0
}

func indexOf(haystack []byte, needle string) int {
	for i := 0; i+len(needle) <= len(haystack); i++ {
		if string(haystack[i:i+len(needle)]) == needle {
			return i
		}
	}

	return -1
}
