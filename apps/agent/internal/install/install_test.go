package install

import (
	"io"
	"net/http"
	"net/http/httptest"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"testing"
)

func TestHandler(t *testing.T) {
	dir := t.TempDir()
	for _, arch := range architectures {
		if err := os.WriteFile(filepath.Join(dir, "helix-agent-linux-"+arch), []byte("agent for "+arch), 0o600); err != nil {
			t.Fatal(err)
		}
	}
	if err := os.WriteFile(filepath.Join(dir, "other"), nil, 0o600); err != nil {
		t.Fatal(err)
	}
	h, err := Handler("https://Panel.example.com/", dir)
	if err != nil {
		t.Fatal(err)
	}

	code, script := get(h, "/agent/install.sh")
	if code != http.StatusOK || !strings.Contains(script, "\nPANEL='https://panel.example.com'\n") || strings.Contains(script, "{{") {
		t.Errorf("script: %d\n%s", code, script)
	}
	check := exec.Command("sh", "-n")
	check.Stdin = strings.NewReader(script)
	if out, err := check.CombinedOutput(); err != nil {
		t.Errorf("the script is not valid: %v\n%s", err, out)
	}

	if code, body := get(h, "/agent/v1/download/linux/arm64"); code != http.StatusOK || body != "agent for arm64" {
		t.Errorf("download: %d %q", code, body)
	}
	for _, path := range []string{"/agent/v1/download/linux/other", "/agent/v1/download/linux/..%2fother", "/agent/v1/download/linux/", "/agent/"} {
		if code, _ := get(h, path); code != http.StatusNotFound {
			t.Errorf("%s: %d, want 404", path, code)
		}
	}
}

func TestHandlerWithoutAgents(t *testing.T) {
	if _, err := Handler("https://panel.example.com", t.TempDir()); err == nil {
		t.Error("no error")
	}
}

func TestQuote(t *testing.T) {
	const s = `https://a'b$(id)"c`
	out, err := exec.Command("sh", "-c", "printf %s "+quote(s)).Output()
	if err != nil || string(out) != s {
		t.Errorf("got %s, %v", out, err)
	}
}

func get(h http.Handler, path string) (int, string) {
	w := httptest.NewRecorder()
	h.ServeHTTP(w, httptest.NewRequest("GET", path, nil))
	body, _ := io.ReadAll(w.Body)
	return w.Code, string(body)
}
