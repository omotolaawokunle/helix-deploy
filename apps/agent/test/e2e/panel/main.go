// Panel plays Laravel and the public proxy for run.sh. It accepts every token that starts
// with "token-" once, and has no other checks, so it is of no use for anything else.
package main

import (
	"crypto/ecdsa"
	"crypto/ed25519"
	"crypto/elliptic"
	"crypto/rand"
	"crypto/tls"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/json"
	"encoding/pem"
	"fmt"
	"log"
	"math/big"
	"net/http"
	"net/http/httputil"
	"net/url"
	"os"
	"strings"
	"sync"
	"time"

	"github.com/omotolaawokunle/helix-deploy/apps/agent/internal/protocol"
)

const host = "panel.test"

var (
	mu     sync.Mutex
	tokens = map[string]bool{}
	agents = map[string]ed25519.PublicKey{}
)

func main() {
	secret := os.Getenv("HELIX_GATEWAY_SECRET")
	certificate, err := createCertificate("/ca/ca.pem")
	if err != nil {
		log.Fatal(err)
	}

	public := http.NewServeMux()
	public.HandleFunc("POST /api/v1/agent/enroll", enroll)
	public.Handle("/agent/", httputil.NewSingleHostReverseProxy(&url.URL{Scheme: "http", Host: "gateway:8090"}))
	server := &http.Server{Addr: ":443", Handler: public, TLSConfig: &tls.Config{Certificates: []tls.Certificate{certificate}}}
	go func() { log.Fatal(server.ListenAndServeTLS("", "")) }()

	internal := http.NewServeMux()
	internal.HandleFunc("POST /api/internal/agents/{id}/authorize", func(w http.ResponseWriter, r *http.Request) {
		mu.Lock()
		key, ok := agents[r.PathValue("id")]
		mu.Unlock()
		if !ok || r.Header.Get("Authorization") != "Bearer "+secret {
			w.WriteHeader(http.StatusNotFound)
			return
		}
		_ = json.NewEncoder(w).Encode(map[string][]byte{"public_key": key})
	})
	log.Fatal(http.ListenAndServe(":8000", internal))
}

func enroll(w http.ResponseWriter, r *http.Request) {
	var req struct {
		Token     string `json:"token"`
		PublicKey []byte `json:"public_key"`
		Signature []byte `json:"signature"`
	}
	err := json.NewDecoder(r.Body).Decode(&req)
	if err != nil || !protocol.VerifyEnroll(req.PublicKey, req.Token, req.Signature) {
		w.WriteHeader(http.StatusUnprocessableEntity)
		return
	}

	mu.Lock()
	defer mu.Unlock()
	if !strings.HasPrefix(req.Token, "token-") {
		w.WriteHeader(http.StatusUnauthorized)
		return
	}
	if tokens[req.Token] {
		w.WriteHeader(http.StatusConflict)
		return
	}
	tokens[req.Token] = true
	// The first agent is ...0001, the second ...0002.
	id := fmt.Sprintf("00000000-0000-4000-8000-%012d", len(tokens))
	agents[id] = req.PublicKey
	_ = json.NewEncoder(w).Encode(map[string]string{"agent_id": id, "connect_url": "wss://" + host + "/agent/v1/connect"})
}

func createCertificate(caFile string) (tls.Certificate, error) {
	key, err := ecdsa.GenerateKey(elliptic.P256(), rand.Reader)
	if err != nil {
		return tls.Certificate{}, err
	}
	template := &x509.Certificate{
		SerialNumber:          big.NewInt(1),
		Subject:               pkix.Name{CommonName: host},
		DNSNames:              []string{host},
		NotBefore:             time.Now().Add(-time.Hour),
		NotAfter:              time.Now().Add(24 * time.Hour),
		IsCA:                  true,
		BasicConstraintsValid: true,
		KeyUsage:              x509.KeyUsageCertSign | x509.KeyUsageDigitalSignature,
	}
	der, err := x509.CreateCertificate(rand.Reader, template, template, &key.PublicKey, key)
	if err != nil {
		return tls.Certificate{}, err
	}
	data := pem.EncodeToMemory(&pem.Block{Type: "CERTIFICATE", Bytes: der})
	return tls.Certificate{Certificate: [][]byte{der}, PrivateKey: key}, os.WriteFile(caFile, data, 0o644)
}
