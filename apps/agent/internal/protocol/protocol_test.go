package protocol

import (
	"crypto/ed25519"
	"encoding/base64"
	"errors"
	"reflect"
	"strings"
	"testing"
)

// The exact text matters: the panel is written in another language.
func TestMessages(t *testing.T) {
	zero := 0
	tests := []struct {
		message Message
		json    string
	}{
		{&Challenge{Protocols: []int{1}, Nonce: "bm9uY2U="}, `{"type":"challenge","protocols":[1],"nonce":"bm9uY2U="}`},
		{&Hello{Protocol: 1, AgentID: "a", AgentVersion: "0.1.0", Signature: []byte{255, 0}}, `{"type":"hello","protocol":1,"agent_id":"a","agent_version":"0.1.0","signature":"/wA="}`},
		{&Welcome{SessionID: "s"}, `{"type":"welcome","session_id":"s"}`},
		{&Exec{ID: "c", Script: "true", User: "deploy", TimeoutMS: 30000}, `{"type":"exec","id":"c","script":"true","user":"deploy","timeout_ms":30000}`},
		{&Exec{ID: "c", Script: "cat", User: "deploy", TimeoutMS: 1, Stdin: []byte("in")}, `{"type":"exec","id":"c","script":"cat","user":"deploy","timeout_ms":1,"stdin":"aW4="}`},
		{&Resume{ID: "c"}, `{"type":"resume","id":"c","after":0}`},
		{&Cancel{ID: "c"}, `{"type":"cancel","id":"c"}`},
		{&Release{ID: "c"}, `{"type":"release","id":"c"}`},
		{&Accepted{ID: "c"}, `{"type":"accepted","id":"c","duplicate":false}`},
		{&Output{ID: "c", Seq: 1, Stream: "stdout", Data: []byte("hi")}, `{"type":"output","id":"c","seq":1,"stream":"stdout","data":"aGk="}`},
		{&Exit{ID: "c", Seq: 2, Outcome: "exited", ExitCode: &zero, DurationMS: 5}, `{"type":"exit","id":"c","seq":2,"outcome":"exited","exit_code":0,"duration_ms":5,"truncated":false}`},
		{&Exit{ID: "c", Seq: 2, Outcome: "timed_out", Signal: 15, DurationMS: 5, Truncated: true}, `{"type":"exit","id":"c","seq":2,"outcome":"timed_out","signal":15,"duration_ms":5,"truncated":true}`},
		{&Rejected{ID: "c", Request: "exec", Code: "busy", Message: "m"}, `{"type":"rejected","id":"c","request":"exec","code":"busy","message":"m"}`},
	}

	for _, tt := range tests {
		got, err := Marshal(tt.message)
		if err != nil || string(got) != tt.json {
			t.Errorf("Marshal = %s, %v\nwant      %s", got, err, tt.json)
		}
		back, err := Unmarshal([]byte(tt.json))
		if err != nil || !reflect.DeepEqual(back, tt.message) {
			t.Errorf("Unmarshal(%s) = %+v, %v", tt.json, back, err)
		}
	}
}

func TestUnmarshalOtherMessages(t *testing.T) {
	if m, err := Unmarshal([]byte(`{"new":{"a":1},"id":"c","type":"cancel"}`)); err != nil || m.(*Cancel).ID != "c" {
		t.Errorf("unknown field: %v, %v", m, err)
	}
	for _, data := range []string{`{"type":"dance"}`, `{}`, `null`} {
		if _, err := Unmarshal([]byte(data)); !errors.Is(err, ErrUnknownType) {
			t.Errorf("%s: %v, want ErrUnknownType", data, err)
		}
	}
	for _, data := range []string{``, `[]`, `{"type":"cancel"`, `{"type":"cancel","id":5}`, `{"type":"exec","stdin":"%"}`} {
		if _, err := Unmarshal([]byte(data)); err == nil {
			t.Errorf("%s: no error", data)
		}
	}
}

func TestOrigin(t *testing.T) {
	for in, want := range map[string]string{
		"https://panel.example.com":            "https://panel.example.com",
		"HTTPS://Panel.Example.com:443/a/?b#c": "https://panel.example.com",
		"https://panel.example.com:8443/":      "https://panel.example.com:8443",
		"https://[2001:DB8::1]":                "https://[2001:db8::1]",
		"https://[2001:db8::1]:8443":           "https://[2001:db8::1]:8443",
		"http://localhost:8085":                "http://localhost:8085",
		"http://127.0.0.1:80":                  "http://127.0.0.1",
		"http://[::1]:8085":                    "http://[::1]:8085",
	} {
		if got, err := Origin(in); got != want || err != nil {
			t.Errorf("Origin(%s) = %q, %v, want %q", in, got, err, want)
		}
	}
	for _, in := range []string{"", "panel.example.com", "http://panel.example.com", "http://localhost.example.com", "http://10.0.0.1", "ftp://localhost", "https://", "https://user:secret@panel.example.com", "://"} {
		if got, err := Origin(in); err == nil {
			t.Errorf("Origin(%q) = %q, want an error", in, got)
		} else if strings.Contains(err.Error(), "secret") {
			t.Errorf("the error shows the password: %v", err)
		}
	}
}

func TestSignConnect(t *testing.T) {
	public, private, _ := ed25519.GenerateKey(nil)
	const origin, agent = "https://panel.example.com", "agent-1"
	nonce := NewNonce()
	if nonce == NewNonce() {
		t.Fatal("two nonces are the same")
	}

	signature, err := SignConnect(private, origin, agent, nonce)
	if err != nil {
		t.Fatal(err)
	}
	if !ed25519.Verify(public, []byte("helix-agent-connect-v1\n"+origin+"\n"+agent+"\n"+nonce), signature) {
		t.Error("the signature does not cover what the protocol says")
	}
	if !VerifyConnect(public, origin, agent, nonce, signature) {
		t.Error("a correct signature was refused")
	}

	other, _, _ := ed25519.GenerateKey(nil)
	for name, ok := range map[string]bool{
		"key":       VerifyConnect(other, origin, agent, nonce, signature),
		"no key":    VerifyConnect(nil, origin, agent, nonce, signature),
		"origin":    VerifyConnect(public, "https://evil.example.com", agent, nonce, signature),
		"agent":     VerifyConnect(public, origin, "agent-2", nonce, signature),
		"nonce":     VerifyConnect(public, origin, agent, NewNonce(), signature),
		"signature": VerifyConnect(public, origin, agent, nonce, nil),
	} {
		if ok {
			t.Errorf("accepted with another %s", name)
		}
	}

	for _, bad := range []string{"", "short", "bm9uY2U=", nonce + "\n", "anything\nelse"} {
		if _, err := SignConnect(private, origin, agent, bad); err == nil {
			t.Errorf("signed the nonce %q", bad)
		}
	}
}

// Laravel has to check these, so the exact bytes matter.
func TestSignEnroll(t *testing.T) {
	key := ed25519.NewKeyFromSeed([]byte("0123456789abcdef0123456789abcdef"))
	public := key.Public().(ed25519.PublicKey)

	signature := SignEnroll(key, "token")
	if !ed25519.Verify(public, []byte("helix-agent-enroll-v1\ntoken\n"+base64.StdEncoding.EncodeToString(public)), signature) {
		t.Error("the signature does not cover what PROTOCOL.md says")
	}
	if !VerifyEnroll(public, "token", signature) {
		t.Error("a correct signature was refused")
	}
	if VerifyEnroll(public, "other", signature) {
		t.Error("a signature for another token was accepted")
	}
	if VerifyEnroll(nil, "token", signature) {
		t.Error("accepted without a key")
	}
}
