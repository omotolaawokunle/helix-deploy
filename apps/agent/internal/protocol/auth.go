package protocol

import (
	"crypto/ed25519"
	"crypto/rand"
	"encoding/base64"
	"errors"
	"fmt"
	"net"
	"net/url"
	"strings"
)

const nonceSize = 32

// NewNonce returns a random value for a Challenge.
func NewNonce() string {
	nonce := make([]byte, nonceSize)
	_, _ = rand.Read(nonce) // Never fails; see its documentation.
	return base64.StdEncoding.EncodeToString(nonce)
}

// SignConnect proves to the gateway that the agent has its key. Origin is the panel the
// agent wants to talk to, as returned by Origin.
func SignConnect(key ed25519.PrivateKey, origin, agentID, nonce string) ([]byte, error) {
	// Sign nothing but what a nonce looks like, whatever the other side sends.
	if raw, err := base64.StdEncoding.Strict().DecodeString(nonce); err != nil || len(raw) != nonceSize || strings.ContainsAny(nonce, "\r\n") {
		return nil, errors.New("the nonce is not valid")
	}
	return ed25519.Sign(key, connectPayload(origin, agentID, nonce)), nil
}

// VerifyConnect checks a signature made by SignConnect.
func VerifyConnect(key ed25519.PublicKey, origin, agentID, nonce string, signature []byte) bool {
	return len(key) == ed25519.PublicKeySize &&
		ed25519.Verify(key, connectPayload(origin, agentID, nonce), signature)
}

func connectPayload(origin, agentID, nonce string) []byte {
	return []byte(strings.Join([]string{"helix-agent-connect-v1", origin, agentID, nonce}, "\n"))
}

// SignEnroll proves to Laravel that the agent has the private key for the public key it
// enrols with.
func SignEnroll(key ed25519.PrivateKey, token string) []byte {
	return ed25519.Sign(key, enrollPayload(token, key.Public().(ed25519.PublicKey)))
}

// VerifyEnroll checks a signature made by SignEnroll.
func VerifyEnroll(key ed25519.PublicKey, token string, signature []byte) bool {
	return len(key) == ed25519.PublicKeySize && ed25519.Verify(key, enrollPayload(token, key), signature)
}

func enrollPayload(token string, key ed25519.PublicKey) []byte {
	return []byte(strings.Join([]string{"helix-agent-enroll-v1", token, base64.StdEncoding.EncodeToString(key)}, "\n"))
}

// Origin returns the scheme, host and port of a panel's URL in the one form that both
// sides sign: lower case, without the default port and without a path.
//
// It refuses URLs without TLS, unless they are for this machine.
func Origin(panelURL string) (string, error) {
	u, err := url.Parse(panelURL)
	if err != nil {
		return "", fmt.Errorf("panel URL: %w", err)
	}

	scheme, host, port := strings.ToLower(u.Scheme), strings.ToLower(u.Hostname()), u.Port()
	if host == "" || u.User != nil {
		return "", fmt.Errorf("panel URL %q is not like https://panel.example.com", u.Redacted())
	}
	switch {
	case scheme == "https":
	case scheme == "http" && isLoopback(host):
	default:
		return "", fmt.Errorf("panel URL %q does not use https", u.Redacted())
	}

	if port == map[string]string{"https": "443", "http": "80"}[scheme] {
		port = ""
	}
	switch {
	case port != "":
		host = net.JoinHostPort(host, port)
	case strings.Contains(host, ":"): // IPv6
		host = "[" + host + "]"
	}
	return scheme + "://" + host, nil
}

// CheckConnectURL makes sure that the address for the WebSocket is on the panel with this
// origin, so that enrolling cannot send an agent elsewhere.
func CheckConnectURL(connectURL, origin string) error {
	// The same rules as for the panel, with the names that WebSocket URLs use.
	scheme, rest, _ := strings.Cut(connectURL, "://")
	httpScheme, ok := map[string]string{"wss": "https", "ws": "http"}[strings.ToLower(scheme)]
	if !ok {
		return fmt.Errorf("connect URL %q does not start with wss://", connectURL)
	}
	connectOrigin, err := Origin(httpScheme + "://" + rest)
	if err != nil {
		return fmt.Errorf("connect URL: %w", err)
	}
	if connectOrigin != origin {
		return fmt.Errorf("connect URL is on %s, but the panel is %s", connectOrigin, origin)
	}
	return nil
}

func isLoopback(host string) bool {
	return host == "localhost" || net.ParseIP(host).IsLoopback()
}
