// Package relayreport sends the relay's own statistics to the control plane.
//
// The control plane used to reach inward for them, polling an HTTP endpoint on
// the relay through a reverse proxy, authenticated by an unguessable path. That
// needs the relay's health port reachable by the web server, a proxy rule that
// survives the panel regenerating it, and a secret in a URL — three fragile
// things stacked up, and on a containerised host the first one alone is enough
// to defeat it.
//
// Reporting outward needs none of them. The relay already holds a secret shared
// with the control plane, and it can already reach it: one signed POST on a
// timer replaces the lot, and the health port can stay on loopback for good.
package relayreport

import (
	"bytes"
	"context"
	"crypto/hmac"
	"crypto/sha256"
	"encoding/base64"
	"encoding/json"
	"fmt"
	"log/slog"
	"net/http"
	"strings"
	"time"
)

// SignatureHeader carries the HMAC of the request body.
//
// The secret itself is never sent. A bearer token would be simpler, but it
// would put a long-lived credential on the wire on every report, and this one
// also authorises every device's relay session.
const SignatureHeader = "X-Hyperlocal-Signature"

// Path is where reports are posted, relative to the control plane's base URL.
const Path = "/api/v1/relay/health"

// DefaultInterval is how often the relay reports.
//
// Frequent enough that the panel notices an outage promptly, rare enough to be
// invisible: one small POST a minute.
const DefaultInterval = time.Minute

// Stats is whatever the relay chooses to report. Shaped by the caller so this
// package does not depend on the server's internals.
type Stats any

// Reporter posts statistics to the control plane on a timer.
type Reporter struct {
	// BaseURL is the control plane, e.g. https://hyperlocal.example.com.
	BaseURL string

	// Secret is the relay's shared secret, used to sign reports.
	Secret string

	// Interval between reports. Zero means DefaultInterval.
	Interval time.Duration

	// Client is injectable so the reporter can be tested without a network.
	Client *http.Client

	Log *slog.Logger
}

// Run reports until the context is cancelled.
//
// A failure to report is logged and otherwise ignored: the relay's job is
// forwarding packets, and it must not stop doing that because a status page is
// unreachable.
func (r *Reporter) Run(ctx context.Context, stats func() Stats) {
	interval := r.Interval
	if interval <= 0 {
		interval = DefaultInterval
	}

	client := r.Client
	if client == nil {
		client = &http.Client{Timeout: 10 * time.Second}
	}

	ticker := time.NewTicker(interval)
	defer ticker.Stop()

	// Report at once rather than after the first interval, so a relay that has
	// just started shows up straight away.
	r.send(ctx, client, stats())

	for {
		select {
		case <-ctx.Done():
			return
		case <-ticker.C:
			r.send(ctx, client, stats())
		}
	}
}

func (r *Reporter) send(ctx context.Context, client *http.Client, stats Stats) {
	body, err := json.Marshal(map[string]any{
		"reported_at": time.Now().UTC().Format(time.RFC3339),
		"stats":       stats,
	})
	if err != nil {
		r.Log.Warn("could not encode a relay report", "error", err)

		return
	}

	url := strings.TrimRight(r.BaseURL, "/") + Path

	request, err := http.NewRequestWithContext(ctx, http.MethodPost, url, bytes.NewReader(body))
	if err != nil {
		r.Log.Warn("could not build a relay report", "error", err)

		return
	}

	request.Header.Set("Content-Type", "application/json")
	request.Header.Set("Accept", "application/json")
	request.Header.Set(SignatureHeader, Sign(body, r.Secret))

	response, err := client.Do(request)
	if err != nil {
		r.Log.Warn("could not report to the control plane", "error", err)

		return
	}

	defer response.Body.Close()

	if response.StatusCode >= 300 {
		r.Log.Warn("the control plane rejected a relay report", "status", response.StatusCode, "url", url)

		return
	}

	r.Log.Debug("reported to the control plane", "url", url)
}

// Sign returns the signature for a request body.
func Sign(body []byte, secret string) string {
	mac := hmac.New(sha256.New, []byte(secret))
	mac.Write(body)

	return base64.StdEncoding.EncodeToString(mac.Sum(nil))
}

// Verify reports whether a signature authorises a body. Used by the tests, and
// documents for the control plane exactly what it has to recompute.
func Verify(body []byte, secret, signature string) bool {
	expected, err := base64.StdEncoding.DecodeString(signature)
	if err != nil {
		return false
	}

	mac := hmac.New(sha256.New, []byte(secret))
	mac.Write(body)

	return hmac.Equal(mac.Sum(nil), expected)
}

// DescribeTarget renders where reports are going, for the startup log.
func DescribeTarget(baseURL string) string {
	return fmt.Sprintf("%s%s", strings.TrimRight(baseURL, "/"), Path)
}
