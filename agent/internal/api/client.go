package api

import (
	"bytes"
	"context"
	"encoding/json"
	"errors"
	"fmt"
	"io"
	"net/http"
	"net/url"
	"strings"
	"time"
)

// Client talks to the control plane.
type Client struct {
	baseURL    string
	token      string
	deviceID   string
	httpClient *http.Client
}

// Error is a non-success response from the control plane.
type Error struct {
	StatusCode int
	Message    string
	Body       string
}

func (e *Error) Error() string {
	if e.Message != "" {
		return fmt.Sprintf("control plane returned %d: %s", e.StatusCode, e.Message)
	}

	return fmt.Sprintf("control plane returned %d", e.StatusCode)
}

// ErrNotApproved means the device is authenticated but not yet a member of the
// network. It is expected after enrolling and is not a failure.
var ErrNotApproved = errors.New("device is not approved for network membership")

// New builds a client for the given base URL. Pass an empty token to enroll.
func New(baseURL, token, deviceID string) *Client {
	return &Client{
		baseURL:  strings.TrimRight(baseURL, "/"),
		token:    token,
		deviceID: deviceID,
		httpClient: &http.Client{
			Timeout: 30 * time.Second,
		},
	}
}

// WithCredential returns a copy authenticated as the given device.
func (c *Client) WithCredential(token, deviceID string) *Client {
	clone := *c
	clone.token = token
	clone.deviceID = deviceID

	return &clone
}

// Enroll claims an enrollment token.
//
// The idempotency key lets a retry after a lost response return the original
// credential instead of burning the token's only use.
func (c *Client) Enroll(ctx context.Context, req EnrollRequest, idempotencyKey string) (*EnrollResponse, error) {
	headers := map[string]string{}
	if idempotencyKey != "" {
		headers["Idempotency-Key"] = idempotencyKey
	}

	var out EnrollResponse

	if err := c.do(ctx, http.MethodPost, "/api/v1/enrollments/claim", req, &out, headers); err != nil {
		return nil, err
	}

	return &out, nil
}

// Heartbeat reports liveness.
func (c *Client) Heartbeat(ctx context.Context, req HeartbeatRequest) (HeartbeatResult, error) {
	var out heartbeatEnvelope

	if err := c.do(ctx, http.MethodPost, c.devicePath("heartbeat"), req, &out, nil); err != nil {
		return HeartbeatResult{}, err
	}

	return HeartbeatResult{
		LatestVersion: out.Meta.LatestAgentVersion,
		Outdated:      out.Meta.AgentOutdated,
	}, nil
}

// PeerMap fetches the configuration to apply.
func (c *Client) PeerMap(ctx context.Context) (*PeerMap, error) {
	var out peerMapEnvelope

	err := c.do(ctx, http.MethodGet, c.devicePath("peer-map"), nil, &out, nil)

	var apiErr *Error
	if errors.As(err, &apiErr) && apiErr.StatusCode == http.StatusConflict {
		return nil, ErrNotApproved
	}

	if err != nil {
		return nil, err
	}

	return &out.Data, nil
}

// AckPeerMap reports the outcome of applying a revision.
func (c *Client) AckPeerMap(ctx context.Context, req AckRequest) error {
	return c.do(ctx, http.MethodPost, c.devicePath("peer-map/ack"), req, nil, nil)
}

// RotateKey registers a new public key.
func (c *Client) RotateKey(ctx context.Context, publicKey string) error {
	return c.do(ctx, http.MethodPost, c.devicePath("keys/rotate"), RotateKeyRequest{PublicKey: publicKey}, nil, nil)
}

// ReportTmux replaces the reported tmux session list.
func (c *Client) ReportTmux(ctx context.Context, sessions []TmuxSession) error {
	if sessions == nil {
		sessions = []TmuxSession{}
	}

	return c.do(ctx, http.MethodPost, c.devicePath("tmux-sessions"), TmuxRequest{Sessions: sessions}, nil, nil)
}

// Logout surrenders this agent's credential.
func (c *Client) Logout(ctx context.Context) error {
	return c.do(ctx, http.MethodPost, c.devicePath("logout"), nil, nil, nil)
}

func (c *Client) devicePath(suffix string) string {
	return "/api/v1/devices/" + url.PathEscape(c.deviceID) + "/" + suffix
}

func (c *Client) do(ctx context.Context, method, path string, in, out any, headers map[string]string) error {
	var body io.Reader

	if in != nil {
		encoded, err := json.Marshal(in)
		if err != nil {
			return fmt.Errorf("encoding request: %w", err)
		}

		body = bytes.NewReader(encoded)
	}

	req, err := http.NewRequestWithContext(ctx, method, c.baseURL+path, body)
	if err != nil {
		return fmt.Errorf("building request: %w", err)
	}

	req.Header.Set("Accept", "application/json")

	if in != nil {
		req.Header.Set("Content-Type", "application/json")
	}

	if c.token != "" {
		req.Header.Set("Authorization", "Bearer "+c.token)
	}

	for name, value := range headers {
		req.Header.Set(name, value)
	}

	resp, err := c.httpClient.Do(req)
	if err != nil {
		return fmt.Errorf("%s %s: %w", method, path, err)
	}
	defer resp.Body.Close()

	// Responses are small; the cap stops a misbehaving server exhausting memory.
	raw, err := io.ReadAll(io.LimitReader(resp.Body, 8<<20))
	if err != nil {
		return fmt.Errorf("reading response: %w", err)
	}

	if resp.StatusCode >= 400 {
		return &Error{
			StatusCode: resp.StatusCode,
			Message:    messageFrom(raw),
			Body:       string(raw),
		}
	}

	if out == nil {
		return nil
	}

	if err := json.Unmarshal(raw, out); err != nil {
		return fmt.Errorf("decoding response: %w", err)
	}

	return nil
}

// messageFrom pulls the human-readable message out of an error body.
func messageFrom(raw []byte) string {
	var payload struct {
		Message string `json:"message"`
	}

	if err := json.Unmarshal(raw, &payload); err != nil {
		return ""
	}

	return payload.Message
}

// StartActivation begins a device-code join and returns both codes.
func (c *Client) StartActivation(ctx context.Context, req StartActivationRequest) (*StartActivationResponse, error) {
	var out StartActivationResponse

	if err := c.do(ctx, http.MethodPost, "/api/v1/activations", req, &out, nil); err != nil {
		return nil, err
	}

	return &out, nil
}

// PollActivation asks whether an activation has been approved yet.
//
// Waiting is the normal case, so a pending answer is not an error: the control
// plane returns 202 with a body saying so, which decodes like any other
// success. Only the terminal outcomes arrive as HTTP errors, and they are
// turned back into statuses here so the caller has one thing to switch on.
func (c *Client) PollActivation(ctx context.Context, deviceCode string) (*PollActivationResponse, error) {
	var out PollActivationResponse

	err := c.do(ctx, http.MethodPost, "/api/v1/activations/poll",
		map[string]string{"device_code": deviceCode}, &out, nil)

	var apiErr *Error
	if errors.As(err, &apiErr) {
		switch apiErr.StatusCode {
		case http.StatusForbidden:
			return &PollActivationResponse{Status: "denied"}, nil
		case http.StatusGone:
			return &PollActivationResponse{Status: "expired"}, nil
		}
	}

	if err != nil {
		return nil, err
	}

	return &out, nil
}
